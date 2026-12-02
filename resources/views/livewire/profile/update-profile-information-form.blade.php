<?php

use App\Support\VerificationResendLimiter;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Livewire\Component;

new class extends Component
{
    public string $name = '';
    public string $email = '';
    public string $username = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
        // ?? '' guards a pre-existing NULL username (the column is
        // nullable at the DB level; this typed string property would
        // otherwise fatal on assignment) — an empty starting value still
        // fails User::usernameRules()'s `required`, so the user must
        // pick a real one to save, rather than silently keeping NULL.
        $this->username = Auth::user()->username ?? '';
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)->ignore($user->id)],
            'username' => User::usernameRules($user->id),
        ]);

        $user->fill($validated);

        $emailChanged = $user->isDirty('email');

        if ($emailChanged) {
            // A change mails the new address, so it counts like a resend;
            // over the limit, the change is refused and nothing is saved.
            app(VerificationResendLimiter::class)->consume($user, (string) request()->ip(), 'email');
            $user->email_verified_at = null;
        }

        $user->save();

        if ($emailChanged) {
            $user->sendEmailVerificationNotification();
        }

        $this->dispatch('profile-updated', name: $user->name);
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function sendVerification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        app(VerificationResendLimiter::class)->send($user, (string) request()->ip());

        Session::flash('status', 'verification-link-sent');
    }
}; ?>

<section>
    <header>
        <h2 class="text-lg font-medium" style="color: var(--ink)">
            {{ __('Profile Information') }}
        </h2>

        <p class="mt-1 text-sm" style="color: var(--muted)">
            {{ __("Update your account's profile information and email address.") }}
        </p>
    </header>

    <form wire:submit="updateProfileInformation" class="mt-6 space-y-6">
        <div>
            <x-input-label for="name" :value="__('Name')" />
            <x-text-input wire:model="name" id="name" name="name" type="text" class="mt-1 block w-full" required autofocus autocomplete="name" />
            <x-input-error class="mt-2" :messages="$errors->get('name')" />
        </div>

        <div>
            <x-input-label for="username" :value="__('Username')" />
            <x-text-input wire:model="username" id="username" name="username" type="text" class="mt-1 block w-full" required autocomplete="username" />
            <x-input-error class="mt-2" :messages="$errors->get('username')" />
            <p class="mt-1 text-xs" style="color: var(--muted)">{{ __('This is your public gallery URL: ') }}{{ $username !== '' ? route('gallery.index', ['username' => $username]) : '' }}</p>
        </div>

        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input wire:model="email" id="email" name="email" type="email" class="mt-1 block w-full" required autocomplete="username" />
            <x-input-error class="mt-2" :messages="$errors->get('email')" />

            @if (! auth()->user()->hasVerifiedEmail())
                <div>
                    <p class="text-sm mt-2" style="color: var(--muted)">
                        {{ __('Your email address is unverified.') }}

                        <button wire:click.prevent="sendVerification" class="nw-link underline text-sm rounded-md">
                            {{ __('Click here to re-send the verification email.') }}
                        </button>
                    </p>
                    <x-input-error class="mt-2" :messages="$errors->get('resend')" />

                    @if (session('status') === 'verification-link-sent')
                        <p class="mt-2 font-medium text-sm" style="color: var(--signal-deep)">
                            {{ __('A new verification link has been sent to your email address.') }}
                        </p>
                    @endif
                </div>
            @endif
        </div>

        <div class="flex items-center gap-4">
            <x-primary-button>{{ __('Save') }}</x-primary-button>

            <x-action-message class="me-3" on="profile-updated">
                {{ __('Saved.') }}
            </x-action-message>
        </div>
    </form>
</section>
