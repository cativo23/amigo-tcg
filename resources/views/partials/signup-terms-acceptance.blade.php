{{-- Required on every signup form (App\Livewire\Concerns\AcceptsTerms):
     ticking it is the recorded acceptance of the terms version in force. --}}
<div class="mt-4">
    <label for="terms_accepted" class="inline-flex items-start gap-2 text-sm" style="color: var(--ink)">
        <input wire:model="terms_accepted" id="terms_accepted" name="terms_accepted" type="checkbox" required class="mt-1 rounded-sm shadow-xs" style="color: var(--chrome-bg); border-color: var(--hair)">
        <span>
            {{ __('I accept the') }}
            <a href="{{ route('terms') }}" class="underline" target="_blank" rel="noopener">{{ __('Terms of use') }}</a>
            {{ __('and have read the') }}
            <a href="{{ route('privacy') }}" class="underline" target="_blank" rel="noopener">{{ __('Privacy policy') }}</a>.
        </span>
    </label>
    <x-input-error :messages="$errors->get('terms_accepted')" class="mt-2" />
</div>
