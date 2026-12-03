<?php

use App\Http\Middleware\EnsureSystemReady;
use App\Http\Middleware\HandleImpersonation;
use App\Http\Middleware\NotImpersonating;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

/*
 * Application bootstrap: route files, middleware setup and exception
 * rendering for BROMS.
 */
return Application::configure(basePath: dirname(__DIR__))
    // web.php (which requires documents.php, monitoring.php and system.php),
    // console.php (closure commands and the schedule) and Laravel's /up
    // health check.
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // "Act as" another user (App\Services\Impersonation): re-checked on
        // every request, before anything else looks at the signed-in user;
        // route middleware "not-impersonating" blocks routes while acting.
        $middleware->web(append: [
            HandleImpersonation::class,
        ]);
        // Short name used on routes: ->middleware('not-impersonating').
        $middleware->alias([
            NotImpersonating::ALIAS => NotImpersonating::class,
        ]);
        // Blocked while acting before a rate limit counts the request.
        $middleware->prependToPriorityList(ThrottleRequests::class, NotImpersonating::class);
        // ...but only after the act-as visit itself was re-checked, so an idle
        // or revoked visit stops (and is logged) on a blocked route too,
        // instead of showing "Turned off while acting".
        $middleware->prependToPriorityList(NotImpersonating::class, HandleImpersonation::class);
        // Production setup unfinished: admins go to the setup wizard,
        // everyone else sees "BROMS is being set up".
        $middleware->web(append: [
            EnsureSystemReady::class,
        ]);
        // The service worker re-registers a rotated push subscription without
        // a page (so without a CSRF token). The route needs the session and
        // only swaps an endpoint the signed-in user already owns.
        $middleware->validateCsrfTokens(except: ['push/resubscribe']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Errors come back as JSON instead of an HTML error page for api/*
        // URLs (there are no api routes today) and for requests that ask for
        // JSON, so page scripts get a message they can show.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
