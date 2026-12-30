<?php

declare(strict_types=1);

namespace App\Modules\Collection\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One visitor's report about the photo on one copy. Open while
 * `resolved_at` is null; staff decide it as removed or dismissed, and the
 * decided report is pruned after `amigotcg.moderation.keep_days`.
 *
 * @property int $id
 * @property int $collection_item_id
 * @property string $photo_path the photo the reporter saw, to tell a replaced one apart
 * @property string $reason
 * @property ?string $note
 * @property ?string $reporter_email
 * @property ?int $reporter_user_id
 * @property ?Carbon $resolved_at
 * @property ?int $resolved_by
 * @property ?string $resolution
 * @property ?Carbon $notified_at
 * @property Carbon $created_at
 * @property-read CollectionItem $item
 */
final class PhotoReport extends Model
{
    use Prunable;

    /** Reasons offered on the form, in the terms' order; the key is stored. */
    public const REASONS = [
        'minor' => 'It sexualises or endangers a minor',
        'sexual' => 'Sexual content or nudity',
        'hate_violence' => 'Hateful, harassing, threatening or graphic violence',
        'rights' => 'It is someone else’s photo or breaks someone’s rights',
        'personal_info' => 'It shares someone’s personal information',
        'spam_scam' => 'Spam, a scam or impersonation',
        'off_topic' => 'It is not a photo of cards or a collection',
        'other' => 'Something else, including illegal content',
    ];

    public const REMOVED = 'removed';

    public const DISMISSED = 'dismissed';

    protected $fillable = [
        'collection_item_id',
        'photo_path',
        'reason',
        'note',
        'reporter_email',
        'reporter_user_id',
        'resolved_at',
        'resolved_by',
        'resolution',
        'notified_at',
    ];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
            'notified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<CollectionItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(CollectionItem::class, 'collection_item_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('resolved_at');
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->where('resolved_at', '<', now()->subDays(config()->integer('amigotcg.moderation.keep_days')));
    }
}
