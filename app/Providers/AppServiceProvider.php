<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\WorkerCommandString;

class AppServiceProvider extends ServiceProvider
{
    /** The dashboard answers to these names only. An IPv6 host is written in brackets. */
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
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
     * Per address, and counted before the token is checked, which slows guessing.
     */
    private function limitApiRequests(): void
    {
        RateLimiter::for('api', fn (Request $request): Limit => Limit::perMinute(60)->by($request->ip()));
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
