<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Horizon\SupervisorOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\TestCase;

class HorizonTest extends TestCase
{
    public function test_every_environment_gets_fixed_worker_counts(): void
    {
        $supervisors = $this->supervisors();

        $this->assertSame(['sync', 'conflicts'], array_keys($supervisors));
        $this->assertSame([3, 3, 'default'], $this->pool($supervisors['sync']));
        $this->assertSame([1, 1, 'conflicts'], $this->pool($supervisors['conflicts']));

        foreach ($supervisors as $supervisor) {
            $this->assertSame('redis', $supervisor->connection);
            $this->assertFalse($supervisor->balancing());
            $this->assertSame(96, $supervisor->memory);
            $this->assertSame(3, $supervisor->maxTries);
        }
    }

    public function test_every_job_is_on_a_worked_queue_and_ends_before_its_worker_and_retry_after(): void
    {
        $byQueue = [];

        foreach ($this->supervisors() as $supervisor) {
            $byQueue[$supervisor->queue] = $supervisor->timeout;
        }

        $jobs = glob(app_path('Jobs/*.php'));
        $this->assertNotEmpty($jobs);

        foreach ($jobs as $file) {
            $job = new ReflectionClass('App\\Jobs\\'.basename($file, '.php'));
            $this->assertTrue($job->implementsInterface(ShouldQueue::class));
            $queue = ($job->getAttributes(Queue::class)[0] ?? null)?->newInstance()->queue ?? 'default';
            $timeout = $job->getAttributes(Timeout::class)[0]->newInstance()->timeout;

            $this->assertArrayHasKey($queue, $byQueue, $job->getName());
            $this->assertLessThan($byQueue[$queue], $timeout, $job->getName());
            $this->assertLessThan(config('queue.connections.redis.retry_after'), $byQueue[$queue]);
        }
    }

    public function test_workers_are_started_with_a_memory_limit_and_without_trace_arguments(): void
    {
        foreach ($this->supervisors() as $supervisor) {
            $command = $supervisor->toWorkerCommand();

            $this->assertStringContainsString(' -d memory_limit=128M ', $command);
            $this->assertStringContainsString(' -d zend.exception_ignore_args=1 ', $command);
            $this->assertStringContainsString(' artisan horizon:work redis ', $command);
            $this->assertStringContainsString(' --timeout=60 ', $command);
            $this->assertStringContainsString(' --memory=96 ', $command);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedRequests(): array
    {
        return [
            'another host' => ['local', 'http://rebound.example.test'],
            'an address of the network' => ['local', 'http://192.168.1.20:8000'],
            'a name that starts like localhost' => ['local', 'http://localhost.example.test'],
            'production' => ['production', 'http://localhost:8000'],
            'staging' => ['staging', 'http://127.0.0.1:8000'],
            'testing' => ['testing', 'http://localhost:8000'],
        ];
    }

    #[DataProvider('refusedRequests')]
    public function test_every_dashboard_route_is_forbidden(string $environment, string $origin): void
    {
        $this->app['env'] = $environment;
        // Otherwise a POST or DELETE is refused for its missing token, which would prove nothing.
        $this->withoutMiddleware(PreventRequestForgery::class);
        $routes = collect(Router::getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => str_starts_with((string) $route->getName(), 'horizon.'));

        $this->assertContains('horizon.retry-jobs.show', $routes->map->getName());

        foreach ($routes as $route) {
            $url = $origin.'/'.preg_replace('/\{[^}]+\}/', 'x', $route->uri());

            $this->call($route->methods()[0], $url)->assertForbidden();
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function localOrigins(): array
    {
        return [
            'localhost' => ['http://localhost:8000'],
            'IPv4' => ['http://127.0.0.1:8000'],
            'IPv6' => ['http://[::1]:8000'],
        ];
    }

    #[DataProvider('localOrigins')]
    public function test_the_dashboard_opens_in_local_for_a_local_host(string $origin): void
    {
        $this->app['env'] = 'local';

        $this->get($origin.'/horizon')->assertOk()->assertSee('Horizon');
    }

    public function test_the_metrics_are_recorded_every_five_minutes(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->sole(fn ($event): bool => str_contains((string) $event->command, 'horizon:snapshot'));

        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    /**
     * @return array<string, SupervisorOptions>
     */
    private function supervisors(): array
    {
        $plan = new ProvisioningPlan('test', config('horizon.environments'), config('horizon.defaults'));

        $this->assertSame(['*'], $plan->environments());

        return $plan->toSupervisorOptions()['*']->all();
    }

    /**
     * @return array{int, int, string}
     */
    private function pool(SupervisorOptions $supervisor): array
    {
        return [$supervisor->minProcesses, $supervisor->maxProcesses, $supervisor->queue];
    }
}
