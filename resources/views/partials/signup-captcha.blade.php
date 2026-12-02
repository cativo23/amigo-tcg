{{-- Cloudflare Turnstile, only when a site key is configured. Rendered
     explicitly from Alpine so it also appears after in-app navigation; the
     token goes to the component's captchaToken and is checked on submit
     (App\Support\SignupGuard). A refused attempt resets the widget, since a
     token works once. --}}
@php($turnstileSiteKey = config('services.turnstile.site_key'))
@if (! $turnstileSiteKey && config('services.turnstile.secret_key'))
    <p class="mt-4 text-sm" role="alert" style="color: var(--ink)">{{ __('Signup is not available right now. Please try again later.') }}</p>
@elseif ($turnstileSiteKey)
    <div class="mt-4" data-turnstile wire:ignore
         x-data="{
             widget: null,
             failed: false,
             render() {
                 if (this.widget !== null || ! this.$refs.box) return
                 this.widget = window.turnstile.render(this.$refs.box, {
                     sitekey: @js($turnstileSiteKey),
                     theme: 'auto',
                     callback: (token) => { this.$wire.captchaToken = token },
                     'expired-callback': () => { this.$wire.captchaToken = null },
                     'error-callback': () => { this.failed = true },
                 })
             },
             load() {
                 if (window.turnstile) { this.render(); return }
                 let script = document.querySelector('script[data-turnstile-api]')
                 if (script && script.dataset.turnstileFailed !== undefined) {
                     script.remove()
                     script = null
                 }
                 if (! script) {
                     script = document.createElement('script')
                     script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit'
                     script.async = true
                     script.dataset.turnstileApi = ''
                     document.head.appendChild(script)
                 }
                 script.addEventListener('load', () => this.render())
                 script.addEventListener('error', () => { script.dataset.turnstileFailed = ''; this.failed = true })
             },
         }"
         x-init="load()"
         x-on:signup-captcha-reset.window="if (widget !== null) window.turnstile.reset(widget)">
        <div x-ref="box"></div>
        <p x-show="failed" role="alert" class="mt-2 text-sm" style="display: none; color: var(--ink)">
            {{ __('The check that you’re a person could not load. Allow challenges.cloudflare.com for this page, or try another browser.') }}
        </p>
    </div>
@endif
<x-input-error :messages="$errors->get('captcha')" class="mt-2" />
