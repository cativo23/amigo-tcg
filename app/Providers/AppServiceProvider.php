<?php

namespace App\Providers;

use App\Support\Captcha\CaptchaVerifier;
use App\Support\Captcha\PassThroughCaptchaVerifier;
use App\Support\Captcha\TurnstileVerifier;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The secret alone turns the check on, so a missing site key can
        // never switch it off: the form then has no widget to answer and says
        // signup is unavailable. With no secret there is no check (local,
        // tests, CI).
        $this->app->bind(CaptchaVerifier::class, function (): CaptchaVerifier {
            $secret = config('services.turnstile.secret_key');

            return is_string($secret) && $secret !== ''
                ? new TurnstileVerifier($secret)
                : new PassThroughCaptchaVerifier;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Caps every tcgdex API call this app's queue makes (catalog
        // sync/import, pricing refresh) to a safe combined rate, regardless
        // of how many Horizon workers run in parallel — tcgdex treats
        // concurrent bursts as failures even though a single ad-hoc request
        // succeeds instantly.
        //
        // Split into two separate budgets (2/sec + 1/sec = the same 3/sec
        // ceiling tcgdex needs) rather than one shared 'tcgdex' bucket.
        // Horizon's queue priority ('default', 'imports', 'refresh',
        // config/horizon.php) only controls which job gets popped first —
        // a single shared rate-limit bucket is queue-blind, so a large
        // 'imports' backlog could exhaust the whole budget before the
        // nightly refresh or a 'default' job gets a turn. 'tcgdex-default'
        // (used on 'default' and 'refresh') is its own reserved slice, so
        // it keeps real throughput no matter how much 'imports' work is
        // pending. Jobs wait for a slot (App\Jobs\Middleware\WaitForRateLimit).
        RateLimiter::for('tcgdex-default', fn () => Limit::perSecond(2));
        RateLimiter::for('tcgdex-imports', fn () => Limit::perSecond(1));

        // The account deck endpoints, per signed-in user.
        RateLimiter::for('deck-sync', fn (Request $request) => Limit::perMinute((int) config('decks.limits.per_minute'))
            ->by((string) ($request->user()->id ?? $request->ip())));

        if ($this->app->isProduction()) {
            // Always generate URLs (including Breeze's password-reset
            // links) from the configured APP_URL, never from a possibly
            // spoofed request Host header — closes the host-header
            // injection half of the trustProxies finding independent of
            // whatever else shares the Traefik network.
            URL::forceRootUrl(config('app.url'));
            URL::forceScheme('https');
        }

        // The reset email in the app's own branded layout. The link is the
        // one Laravel builds by default, so the reset flow is unchanged.
        ResetPassword::toMailUsing(function (object $notifiable, string $token): MailMessage {
            /** @var CanResetPassword $notifiable */
            $url = url(route('password.reset', [
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ], false));
            $data = [
                'url' => $url,
                'minutes' => config('auth.passwords.'.config('auth.defaults.passwords').'.expire') ?? 60,
            ];

            return (new MailMessage)
                ->subject('Reset your '.config('brand.name').' password')
                ->view(['mail.reset-password', 'mail.reset-password-text'], $data);
        });

        // The verification email in the same branded layout. The link is the
        // signed one Laravel builds by default.
        VerifyEmail::toMailUsing(function (object $notifiable, string $url): MailMessage {
            return (new MailMessage)
                ->subject('Confirm your '.config('brand.name').' email address')
                ->view(['mail.verify-email', 'mail.verify-email-text'], [
                    'url' => $url,
                    'minutes' => (int) config('auth.verification.expire', 60),
                ]);
        });

        // Livewire re-runs only a fixed list of route middleware on its
        // update requests; adding the verification check keeps a component
        // already open on a gated page from acting for an unverified member.
        Livewire::addPersistentMiddleware([EnsureEmailIsVerified::class]);

        // super-admin passes every gate and permission check, present or
        // future, without needing its own explicit permission list kept
        // in sync as new ones are added — see PermissionSeeder's
        // docblock for why that list is deliberately never seeded.
        Gate::before(function (?Authenticatable $user, string $ability) {
            return $user?->hasRole('super-admin') ? true : null;
        });
    }
}
