<?php

use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public string $email = '';

    /**
     * Send a password reset link to the provided email address.
     */
    public function sendPasswordResetLink(): void
    {
        $this->validate([
            'email' => ['required', 'string', 'email'],
        ]);

        // Per IP across addresses, so one network cannot walk a list of
        // addresses. Every request counts.
        $key = 'forgot:ip:'.request()->ip();

        if (RateLimiter::hit($key, 3600) > (int) config('amigotcg.signup.forgot_per_ip_hour')) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
            $this->addError('email', trans_choice('Too many requests from this network. Try again in :count minute.|Too many requests from this network. Try again in :count minutes.', $minutes));

            return;
        }

        // Accounts are stored lowercase, so the lookup is too. The answer is
        // the same whether or not an account uses the address, and whether
        // or not a link was sent a moment ago, so the form reveals neither.
        Password::sendResetLink(['email' => Str::lower($this->email)]);

        $this->reset('email');

        session()->flash('status', __('If an account uses that address, a link to reset its password is on its way. Check your inbox and spam folder.'));
    }
}; ?>

<div>
    <div class="mb-4 text-sm" style="color: var(--muted)">
        {{ __('Forgot your password? No problem. Just let us know your email address and we will email you a password reset link that will allow you to choose a new one.') }}
    </div>

    <!-- Session Status -->
    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form wire:submit="sendPasswordResetLink">
        <!-- Email Address -->
        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input wire:model="email" id="email" class="block mt-1 w-full" type="email" name="email" required autofocus />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <div class="flex items-center justify-end mt-4">
            <x-primary-button>
                {{ __('Email Password Reset Link') }}
            </x-primary-button>
        </div>
    </form>
</div>
