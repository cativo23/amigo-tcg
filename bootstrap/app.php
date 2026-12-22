<?php

use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\StartSessionForMembers;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Traefik is the only way in, and it reaches the app over a Docker
        // network, so only private and loopback peers are proxies. Their
        // X-Forwarded-* headers are honoured (https URLs, signed links);
        // the client is the right-most forwarded address that is not one of
        // them, which is the one Traefik wrote. Trusting '*' would trust
        // every address and take the left-most entry, which a client can
        // write itself, so every per-IP limit could be dodged.
        $middleware->trustProxies(at: [
            '10.0.0.0/8',
            '172.16.0.0/12',
            '192.168.0.0/16',
            '127.0.0.1',
            '::1',
        ]);

        // The priority list sorts by exact class name, so the session starter
        // for public pages must be placed beside StartSession or it would run
        // after the middleware that reads the session.
        $middleware->appendToPriorityList(StartSession::class, StartSessionForMembers::class);

        $middleware->web(append: [EnsureAccountIsActive::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        Integration::handles($exceptions);
    })->create();
