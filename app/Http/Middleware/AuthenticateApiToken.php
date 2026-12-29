<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets through requests that carry the bearer token of `config('api.token')`.
 *
 * It must not implement `AuthenticatesRequests`: Laravel would then run it before the throttle, and
 * wrong tokens would not be counted.
 */
class AuthenticateApiToken
{
    private const MIN_TOKEN_LENGTH = 32;

    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('api.token');
        $given = $request->bearerToken();

        if (
            ! is_string($expected)
            || strlen($expected) < self::MIN_TOKEN_LENGTH
            || $given === null
            || ! hash_equals($expected, $given)
        ) {
            return response()->json(['message' => 'Unauthorized'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        return $next($request);
    }
}
