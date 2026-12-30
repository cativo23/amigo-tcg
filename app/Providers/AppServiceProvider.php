<?php

namespace App\Providers;

use App\Support\Captcha\CaptchaVerifier;
use App\Support\Captcha\PassThroughCaptchaVerifier;
use App\Support\Captcha\TurnstileVerifier;
use App\Support\Cast;
use App\Support\PhpRedisMemory;
use App\Support\RedisMemory;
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

        $this->app->bind(RedisMemory::class, PhpRedisMemory::class);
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
        // Split into two budgets rather than one shared 'tcgdex' bucket:
        // 'tcgdex-default' for the 'default' and 'refresh' queues (the
        // nightly refresh) and a smaller 'tcgdex-imports' for a set
        // import's per-card syncs. Jobs wait in place for a slot
        // (App\Jobs\Middleware\WaitForRateLimit) and every worker takes
        // 'imports' before 'refresh' (config/horizon.php), so while an
        // import runs the workers wait on its 1/sec bucket and the refresh
        // pauses; tcgdex then sees 1/sec, never more than 2/sec from the
        // queue. The split keeps an import's syncs on their own slower
        // rate, so a large set never runs at the refresh's speed.
        RateLimiter::for('tcgdex-default', fn () => Limit::perSecond(2));
        RateLimiter::for('tcgdex-imports', fn () => Limit::perSecond(1));

        // The account deck endpoints, per signed-in user.
        RateLimiter::for('deck-sync', fn (Request $request) => Limit::perMinute(config()->integer('decks.limits.per_minute'))
            ->by((string) ($request->user()->id ?? $request->ip())));

        if ($this->app->isProduction()) {
            // Always generate URLs (including Breeze's password-reset
            // links) from the configured APP_URL, never from a possibly
            // spoofed request Host header — closes the host-header
            // injection half of the trustProxies finding independent of
            // whatever else shares the Traefik network.
            URL::forceRootUrl(config()->string('app.url'));
            URL::forceScheme('https');
        }

        // The reset email in the app's own branded layout. The link is the
        // one Laravel builds by default, so the reset flow is unchanged.
        ResetPassword::toMailUsing(function (mixed $notifiable, string $token): MailMessage {
            /** @var CanResetPassword $notifiable */
            $url = url(route('password.reset', [
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ], false));
            $data = [
                'url' => $url,
                'minutes' => Cast::int(config('auth.passwords.'.config()->string('auth.defaults.passwords').'.expire'), 60),
            ];

            return (new MailMessage)
                ->subject('Reset your '.config()->string('brand.name').' password')
                ->view(['mail.reset-password', 'mail.reset-password-text'], $data);
        });

        // The verification email in the same branded layout. The link is the
        // signed one Laravel builds by default.
        VerifyEmail::toMailUsing(function (mixed $notifiable, string $url): MailMessage {
            return (new MailMessage)
                ->subject('Confirm your '.config()->string('brand.name').' email address')
                ->view(['mail.verify-email', 'mail.verify-email-text'], [
                    'url' => $url,
                    'minutes' => Cast::int(config('auth.verification.expire'), 60),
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
