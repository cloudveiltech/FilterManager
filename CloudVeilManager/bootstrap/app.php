<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'auth' => \Illuminate\Auth\Middleware\Authenticate::class,
            'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
            'auth.basic.once' => \App\Http\Middleware\AuthenticateOnceWithBasicAuth::class,
            'bindings' => \Illuminate\Routing\Middleware\SubstituteBindings::class,
            'can' => \Illuminate\Auth\Middleware\Authorize::class,
            'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
            'role' => \Zizaco\Entrust\Middleware\EntrustRole::class,
            'permission' => \Zizaco\Entrust\Middleware\EntrustPermission::class,
            'ability' => \Zizaco\Entrust\Middleware\EntrustAbility::class,
            'db.live' => \App\Http\Middleware\checkDBLive::class,
            'check.device_id' => \App\Http\Middleware\CheckAndUpdateDeviceId::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Send unhandled exceptions to Sentry (sentry-laravel 4.x, Laravel 11+).
        Integration::handles($exceptions);

        // Exceptions that should not be reported to Sentry or the log.
        $exceptions->dontReport([
            AuthenticationException::class,
            AuthorizationException::class,
            HttpException::class,
            \Illuminate\Database\Eloquent\ModelNotFoundException::class,
            \Illuminate\Session\TokenMismatchException::class,
            \Illuminate\Validation\ValidationException::class,
        ]);

        // 403 errors should be redirected to login. Policy/gate failures
        // (AuthorizationException) keep the default 403 response.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() == 403 && !($e->getPrevious() instanceof AuthorizationException)) {
                return redirect('/login?redirect=' . urlencode($request->fullUrl()));
            }
        });

        // Keep the existing JSON shape for unauthenticated API requests.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'Unauthenticated.'], 401);
            }

            return redirect()->guest(route('login'));
        });
    })->create();
