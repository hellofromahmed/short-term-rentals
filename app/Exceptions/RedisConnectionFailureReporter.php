<?php

namespace App\Exceptions;

use ErrorException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RedisException;
use Throwable;

/**
 * While Redis is down, every Horizon process and scheduled command fails about once a second. Those
 * reports are replaced by one short line a minute, so that an outage does not fill the log.
 *
 * Only a failure to reach Redis is replaced. Any other Redis error is reported as usual.
 */
class RedisConnectionFailureReporter
{
    public const MESSAGE = 'Redis cannot be reached. Further reports of this are held back for a minute.';

    private const SECONDS_BETWEEN_LINES = 60;

    private const CONNECTION_FAILURES = [
        'Connection refused',
        'Connection timed out',
        'Operation timed out',
        'Connection closed',
        'Connection lost',
        'Connection reset by peer',
        'Broken pipe',
        'went away',
        'socket',
        'Error while reading',
        'read error on connection',
        'getaddrinfo',
        'Name or service not known',
        'Temporary failure in name resolution',
        'No route to host',
        'Host is unreachable',
        'Network is unreachable',
    ];

    /**
     * @return bool false if this took the report over, so that nothing else is logged for it
     */
    public function report(Throwable $exception): bool
    {
        if (! $this->isConnectionFailure($exception)) {
            return true;
        }

        if ($this->isFirstThisMinute()) {
            // The class only: the message can hold the host name and port.
            Log::error(self::MESSAGE, ['exception' => $exception::class]);
        }

        return false;
    }

    /**
     * A stopped Redis container no longer has a DNS name, and phpredis raises that as a warning
     * before it throws. Laravel turns the warning into an ErrorException, which names the method
     * that raised it, so that a failed lookup of any other host is not matched.
     */
    private function isConnectionFailure(Throwable $exception): bool
    {
        $isFromRedis = $exception instanceof RedisException
            || ($exception instanceof ErrorException && str_starts_with($exception->getMessage(), 'Redis::'));

        return $isFromRedis && Str::contains($exception->getMessage(), self::CONNECTION_FAILURES);
    }

    /**
     * The default cache store is Redis, so the file store keeps count. If that fails too, the line
     * is written each time rather than lost.
     */
    private function isFirstThisMinute(): bool
    {
        try {
            return Cache::store('file')->add('redis-connection-failure', true, self::SECONDS_BETWEEN_LINES);
        } catch (Throwable) {
            return true;
        }
    }
}
