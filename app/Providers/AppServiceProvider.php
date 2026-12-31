<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\WorkerCommandString;
use Symfony\Component\HttpFoundation\IpUtils;

class AppServiceProvider extends ServiceProvider
{
    /** The dashboard answers to these names only. An IPv6 host is written in brackets. */
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->countRequestsAtomicallyInRedis();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->hideTraceArgumentsInQueueWorkers();
        $this->limitHorizonWorkers();
        $this->restrictHorizonDashboard();
        $this->limitApiRequests();
    }

    /**
     * The stock middleware checks the count and then raises it, so requests sent at once can all pass
     * the check. With a Redis store, one script does both. Other stores keep the stock middleware.
     * The config is read when the middleware is resolved, so that tests can change the store.
     */
    private function countRequestsAtomicallyInRedis(): void
    {
        $this->app->bind(ThrottleRequests::class, function (Application $app): ThrottleRequests {
            $store = config('cache.limiter') ?? config('cache.default');

            return config("cache.stores.{$store}.driver") === 'redis'
                ? $app->make(ThrottleRequestsWithRedis::class)
                : $app->build(ThrottleRequests::class);
        });
    }

    /**
     * Counted before the token is checked, which slows guessing. An IPv4 address counts by itself,
     * also when written as IPv6. Other IPv6 addresses count by their /64, as one host can use any
     * address in it. Requests without a valid address share one allowance.
     */
    private function limitApiRequests(): void
    {
        RateLimiter::for('api', function (Request $request): Limit {
            $address = (string) $request->ip();

            return Limit::perMinute(60)->by($this->isIpAddress($address) ? IpUtils::anonymize($address, 0, 8) : '');
        });
    }

    /**
     * `IpUtils::anonymize()` throws on anything else. Like it, this takes brackets around the
     * address and a `%zone` after it, which `filter_var` refuses.
     */
    private function isIpAddress(string $address): bool
    {
        if (str_starts_with($address, '[') && str_ends_with($address, ']')) {
            $address = substr($address, 1, -1);
        }

        return filter_var(explode('%', $address, 2)[0], FILTER_VALIDATE_IP) !== false;
    }

    /**
     * A job timeout builds its exception on top of whatever was running, so the trace stored in
     * `failed_jobs` could hold a feed URL as an argument of a vendor method. Only a daemon worker
     * enforces timeouts, and only a daemon worker raises this event.
     */
    private function hideTraceArgumentsInQueueWorkers(): void
    {
        Event::listen(WorkerStarting::class, function (): void {
            ini_set('zend.exception_ignore_args', '1');
        });
    }

    /**
     * PHP `-d` flags given to `artisan horizon` do not reach the workers it starts, so they are
     * added to the command Horizon starts each worker with.
     */
    private function limitHorizonWorkers(): void
    {
        WorkerCommandString::$command = 'exec @php -d memory_limit=128M -d zend.exception_ignore_args=1 '
            .'artisan horizon:work';
    }

    /**
     * There are no accounts, so the dashboard is for local use only. The host check stops a web page
     * from reaching it through a name it points at this machine (DNS rebinding). It is not
     * authentication: any client that can reach the port can send any host.
     */
    private function restrictHorizonDashboard(): void
    {
        Horizon::auth(fn (Request $request): bool => $this->app->environment('local')
            && in_array($request->getHost(), self::LOCAL_HOSTS, true));
    }
}
