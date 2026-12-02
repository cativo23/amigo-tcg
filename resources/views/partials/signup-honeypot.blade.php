{{-- Off-screen and skipped by keyboard and screen readers: people never
     fill it, scripts that fill every field do (App\Support\SignupGuard). --}}
<div aria-hidden="true" style="position: absolute; left: -10000px; top: auto; width: 1px; height: 1px; overflow: hidden;">
    <label for="website">{{ __('Website') }}</label>
    <input wire:model="website" id="website" name="website" type="text" tabindex="-1" autocomplete="off">
</div>
