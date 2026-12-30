<?php

use App\Console\LinkHidingExceptionHandler;
use App\Exceptions\RedisConnectionFailureReporter;
use App\Http\ApiErrors;
use App\Http\Middleware\AuthenticateApiToken;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Both run before route models are looked up, so a caller without the token cannot tell
        // which IDs exist, and the throttle comes first, so wrong tokens are counted.
        $middleware->api(prepend: ['throttle:api', AuthenticateApiToken::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // This one is first: the one in ApiErrors stops at every API error, so a Redis outage
        // would log a line for every API request.
        $exceptions->report(
            fn (Throwable $exception) => app(RedisConnectionFailureReporter::class)->report($exception),
        );

        ApiErrors::register($exceptions);
    })->create();

// Not `withSingletons()`: that binds after the package providers have registered, which would throw
// away the handler Collision wraps around this one in the console.
$app->singleton(ExceptionHandler::class, LinkHidingExceptionHandler::class);

return $app;
