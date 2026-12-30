<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starts the session only for a visitor who already holds the session
 * cookie, for the public pages a stranger reads and nothing more.
 *
 * Every anonymous visit used to store a session and set a cookie it never
 * used, about 1,600 a day. Without the cookie the request still gets a
 * session object, unstarted and empty, so the layouts, the auth guard and
 * the error bag read it as a guest and nothing writes or saves it. A member,
 * or a visitor in the middle of a form, sends the cookie and gets the full
 * session as before. Anything that writes or logs in keeps the stock
 * StartSession; this one is attached to public read routes only.
 *
 * It wraps StartSession instead of extending it: a route that excludes
 * StartSession also excludes every subclass of it.
 */
final class StartSessionForMembers
{
    public function __construct(
        private readonly StartSession $starter,
        private readonly SessionManager $manager,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $config = $this->manager->getSessionConfig();

        if (empty($config['driver']) || $this->isReturningMember($request, $config['cookie'])) {
            /** @var Response $response StartSession hands back what the rest of the pipeline returned */
            $response = $this->starter->handle($request, $next);

            return $response;
        }

        $request->setLaravelSession($this->starter->getSession($request));

        return $next($request);
    }

    /**
     * A session cookie, or the remember-me cookie of a member whose session
     * expired: they get a fresh session whose token the page can then use.
     */
    private function isReturningMember(Request $request, string $sessionCookie): bool
    {
        return $request->cookies->has($sessionCookie)
            || $request->cookies->has(Auth::guard('web')->getRecallerName());
    }
}
