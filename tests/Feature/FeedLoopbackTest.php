<?php

namespace Tests\Feature;

use App\Ical\FeedFetcher;
use App\Ical\FeedImportException;
use App\Ical\FeedTargetPolicy;
use App\Ical\HostResolver;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\LoopbackFeedTargetPolicy;
use Tests\TestCase;

/**
 * What Http::fake skips: real cURL requests to a fake feed server, on loopback only. The names
 * end in `.test`, which real DNS does not resolve, so a request arrives only through the pin.
 */
class FeedLoopbackTest extends TestCase
{
    private const PROXY_VARIABLES = [
        'http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY',
        'no_proxy', 'NO_PROXY',
    ];

    private Process $server;

    private int $port;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();

        app(HostResolver::class)->hosts = [
            'feed.example.test' => ['127.0.0.1'],
            'other.example.test' => ['127.0.0.1'],
        ];
        $this->permit(fn (string $ip): bool => $ip === '127.0.0.1');
        $this->startServer();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        @unlink($this->log);

        parent::tearDown();
    }

    public function test_connects_to_the_pinned_address_also_after_a_redirect(): void
    {
        $next = "http://other.example.test:{$this->port}/calendar.ics";

        $body = $this->fetch('/redirect?to='.urlencode($next));

        $this->assertStringStartsWith('BEGIN:VCALENDAR', $body);
        $this->assertSame(['/redirect', '/calendar.ics'], $this->received());
    }

    public function test_ignores_proxy_environment_variables(): void
    {
        $previous = [];

        foreach (self::PROXY_VARIABLES as $name) {
            $previous[$name] = getenv($name);
        }

        try {
            foreach (self::PROXY_VARIABLES as $name) {
                // Nothing listens on port 1.
                putenv(str_starts_with(strtolower($name), 'no_') ? $name : "{$name}=http://127.0.0.1:1");
            }

            $this->assertStringStartsWith('BEGIN:VCALENDAR', $this->fetch('/calendar.ics'));
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }

    #[DataProvider('refusedResponses')]
    public function test_refuses_an_encoded_or_oversize_response(string $path, string $message): void
    {
        $this->assertFetchFails($path, $message);

        $this->assertSame([$path], $this->received());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedResponses(): array
    {
        return [
            'encoded' => ['/encoded', 'The feed could not be downloaded.'],
            'over 1 MiB' => ['/large', 'The feed is larger than 1 MiB.'],
        ];
    }

    /**
     * The policy accepts the resolved address, then answers otherwise for the connected one.
     */
    #[DataProvider('lateRefusals')]
    public function test_sends_nothing_when_the_connected_address_is_not_allowed(Closure $late): void
    {
        $checks = 0;
        $this->permit(function (string $ip) use (&$checks, $late): bool {
            if (++$checks === 1) {
                return true;
            }

            return $late();
        });

        $this->assertFetchFails('/calendar.ics', 'The feed could not be downloaded.');

        $this->assertSame(2, $checks);
        $this->assertSame([], $this->received());
    }

    /**
     * @return array<string, array{Closure}>
     */
    public static function lateRefusals(): array
    {
        return [
            'refuses' => [fn (): bool => false],
            'throws' => [fn (): bool => throw new RuntimeException('The check failed.')],
        ];
    }

    /**
     * Replaces the policy, as only a test or a console can.
     *
     * @param  Closure(string): bool  $allows
     */
    private function permit(Closure $allows): void
    {
        $this->app->instance(FeedTargetPolicy::class, new LoopbackFeedTargetPolicy($allows));
    }

    private function startServer(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $this->log = tempnam(sys_get_temp_dir(), 'feed-server-');
        $this->server = new Process(
            [PHP_BINARY, '-S', "127.0.0.1:{$this->port}", base_path('tests/Fixtures/http/feed-server.php')],
            env: ['FEED_SERVER_LOG' => $this->log],
        );
        $this->server->disableOutput();
        $this->server->start();

        for ($attempt = 0; $attempt < 200; $attempt++) {
            $connection = @fsockopen('127.0.0.1', $this->port);

            if ($connection !== false) {
                fclose($connection);

                return;
            }

            usleep(25_000);
        }

        $this->server->stop();
        $this->fail('The fake feed server did not start.');
    }

    /**
     * @return list<string> the paths the server received
     */
    private function received(): array
    {
        return file($this->log, FILE_IGNORE_NEW_LINES);
    }

    private function fetch(string $path): string
    {
        return app(FeedFetcher::class)->fetch("http://feed.example.test:{$this->port}{$path}");
    }

    private function assertFetchFails(string $path, string $message): void
    {
        try {
            $this->fetch($path);
            $this->fail('The download succeeded.');
        } catch (FeedImportException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }
}
