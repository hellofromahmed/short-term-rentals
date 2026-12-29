<?php

namespace App\Http;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * How errors of `api/*` requests are logged and answered. Other requests and the console are left
 * as they are.
 */
class ApiErrors
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->dontFlash(['url']);

        // An API error can hold a feed link or a host's address, for example in the SQL of a failed
        // query. So only where it happened is logged, never the message or the object.
        $exceptions->report(function (Throwable $exception): ?bool {
            if (! request()->is('api/*')) {
                return null;
            }

            Log::error('An API request failed.', [
                'exception' => $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            return false;
        });

        // Fixed messages, also with debug on. The status and headers of an HTTP error are kept.
        $exceptions->render(function (Throwable $exception, Request $request): ?Response {
            if (
                ! $request->is('api/*')
                || $exception instanceof ValidationException
                || $exception instanceof HttpResponseException
                || $exception instanceof AuthenticationException
            ) {
                return null;
            }

            if (! $exception instanceof HttpExceptionInterface) {
                return response()->json(['message' => 'Server Error'], 500);
            }

            $status = $exception->getStatusCode();

            return response()->json(
                ['message' => Response::$statusTexts[$status] ?? 'Error'],
                $status,
                $exception->getHeaders(),
            );
        });
    }
}
