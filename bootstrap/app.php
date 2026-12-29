<?php

use App\Console\LinkHidingExceptionHandler;
use App\Exceptions\RedisConnectionFailureReporter;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->report(
            fn (Throwable $exception) => app(RedisConnectionFailureReporter::class)->report($exception),
        );
    })->create();

// Not `withSingletons()`: that binds after the package providers have registered, which would throw
// away the handler Collision wraps around this one in the console.
$app->singleton(ExceptionHandler::class, LinkHidingExceptionHandler::class);

return $app;
