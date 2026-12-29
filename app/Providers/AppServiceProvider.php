<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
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
}
