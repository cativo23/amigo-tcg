<?php

declare(strict_types=1);

namespace App\Livewire\Gallery;

use App\Jobs\SendDiscordAlert;
use App\Models\User;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\PhotoReport;
use App\Modules\Collection\Services\PublicCollection;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The "Report photo" dialog on a public card page. The photos it may
 * report are the ones the page rendered (locked); on send the photo is
 * checked again as still public, since the collection may have been
 * hidden or the photo removed since the page loaded. Nothing about the
 * reporter's network address is stored: the hourly limit and the
 * "already reported" check live in the cache.
 */
final class ReportPhoto extends Component
{
    private const REPEAT_WINDOW_SECONDS = 86400;

    #[Locked]
    public int $ownerId;

    /** @var list<int> */
    #[Locked]
    public array $allowed = [];

    /** @var list<array{id: int, label: string}> */
    #[Locked]
    public array $photos = [];

    public ?int $itemId = null;

    public string $reason = '';

    public string $note = '';

    public string $email = '';

    /** '' while the form shows; then sent, duplicate or gone. */
    public string $status = '';

    /** @param list<array{id: int, label: string}> $photos */
    public function mount(int $ownerId, array $photos): void
    {
        $this->ownerId = $ownerId;
        $this->photos = $photos;
        $this->allowed = array_map(fn (array $photo): int => $photo['id'], $photos);
    }

    public function send(): void
    {
        $this->validate([
            'itemId' => ['required', 'integer', Rule::in($this->allowed)],
            'reason' => ['required', 'string', Rule::in(array_keys(PhotoReport::REASONS))],
            'note' => ['nullable', 'string', 'max:1000', 'required_if:reason,other'],
            'email' => ['nullable', 'string', 'email:rfc', 'max:255'],
        ], [
            'note.required_if' => 'Tell us what is wrong with the photo.',
            'reason.required' => 'Pick the reason that fits best.',
        ]);

        $item = $this->publicItem();

        if ($item === null) {
            $this->status = 'gone';

            return;
        }

        $ip = (string) request()->ip();
        $seenKey = 'photo-report:seen:'.hash('sha256', $ip.'|'.$item->id.'|'.$item->photo_path);

        // Claimed atomically, so two sends at once still store one report.
        if (! Cache::add($seenKey, true, self::REPEAT_WINDOW_SECONDS)) {
            $this->status = 'duplicate';

            return;
        }

        $limitKey = 'photo-report:ip:'.$ip;

        // Counted before compared, which the cache store does atomically.
        if (RateLimiter::hit($limitKey, 3600) > config()->integer('amigotcg.moderation.reports_per_ip_hour')) {
            // A refused report was not received, so it may be sent again later.
            Cache::forget($seenKey);
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($limitKey) / 60));
            $this->addError('form', trans_choice('Too many reports from your network. Try again in :count minute.|Too many reports from your network. Try again in :count minutes.', $minutes));

            return;
        }

        PhotoReport::create([
            'collection_item_id' => $item->id,
            'photo_path' => (string) $item->photo_path,
            'reason' => $this->reason,
            'note' => filled($this->note) ? $this->note : null,
            'reporter_email' => filled($this->email) ? $this->email : null,
            'reporter_user_id' => auth()->id(),
        ]);
        $waiting = PhotoReport::query()->open()->distinct()->count('collection_item_id');
        SendDiscordAlert::dispatch('Photo report: '.PhotoReport::REASONS[$this->reason].'. '.trans_choice(':count photo waiting|:count photos waiting', $waiting).'. '.route('staff.reports'));

        $this->reset('reason', 'note', 'email');
        $this->status = 'sent';
    }

    /** The copy, only while its photo is still shown on a public page. */
    private function publicItem(): ?CollectionItem
    {
        $owner = User::find($this->ownerId);

        // The owner never gets the control; nor may they report their own photo another way.
        if ($owner === null || $owner->isSuspended() || $owner->id === auth()->id()) {
            return null;
        }

        return CollectionItem::query()
            ->whereIn('collection_id', PublicCollection::for($owner)->collectionIds())
            ->whereKey($this->itemId)
            ->whereNotNull('photo_path')
            ->first();
    }

    public function render(): View
    {
        return view('livewire.gallery.report-photo', [
            'reasons' => PhotoReport::REASONS,
        ]);
    }
}
