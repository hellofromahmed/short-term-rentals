<?php

namespace Tests\Feature;

use App\Exceptions\RedisConnectionFailureReporter;
use ErrorException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Throwable;
use UnderflowException;

class RedisConnectionFailureTest extends TestCase
{
    private const DNS_WARNING = 'Redis::connect(): php_network_getaddresses: getaddrinfo for redis failed: '
        .'Name or service not known';

    private string $cachePath;

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->cachePath = sys_get_temp_dir().'/redis-failure-test-'.bin2hex(random_bytes(8));
        config(['cache.stores.file.path' => $this->cachePath, 'cache.stores.file.lock_path' => $this->cachePath]);
        Event::listen(function (MessageLogged $event): void {
            $this->logged[] = $event;
        });
        $this->freezeSecond();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->cachePath);

        parent::tearDown();
    }

    /**
     * @return array<string, array{Throwable}>
     */
    public static function connectionFailures(): array
    {
        return [
            'DNS warning' => [new ErrorException(self::DNS_WARNING)],
            'DNS failure' => [self::redisException('php_network_getaddresses: getaddrinfo for redis failed')],
            'refused' => [self::redisException('Connection refused')],
            'gone away' => [self::redisException('Redis server redis:6379 went away')],
            'read error' => [self::redisException('read error on connection to redis:6379')],
        ];
    }

    #[DataProvider('connectionFailures')]
    public function test_writes_one_short_line_a_minute(Throwable $failure): void
    {
        report($failure);
        report($failure);
        $this->travel(59)->seconds();
        report(self::redisException('Connection refused'));

        $this->assertCount(1, $this->logged);
        $this->assertSame(RedisConnectionFailureReporter::MESSAGE, $this->logged[0]->message);
        $this->assertSame(['exception' => $failure::class], $this->logged[0]->context);

        $this->travel(2)->seconds();
        report($failure);

        $this->assertCount(2, $this->logged);
    }

    /**
     * @return array<string, array{Throwable}>
     */
    public static function otherFailures(): array
    {
        return [
            'another Redis error' => [self::redisException('WRONGTYPE Operation against a key')],
            'out of memory' => [self::redisException('OOM command not allowed when used memory > maxmemory')],
            'another host not resolving' => [new ErrorException(
                'stream_socket_client(): php_network_getaddresses: getaddrinfo for mailpit failed',
            )],
            'another exception' => [new RuntimeException('Connection refused')],
        ];
    }

    #[DataProvider('otherFailures')]
    public function test_reports_everything_else_as_usual(Throwable $failure): void
    {
        report($failure);
        report($failure);

        $this->assertCount(2, $this->logged);
        $this->assertSame($failure->getMessage(), $this->logged[0]->message);
        $this->assertSame($failure, $this->logged[0]->context['exception']);
    }

    public function test_still_writes_only_the_short_line_when_the_file_store_fails(): void
    {
        Cache::shouldReceive('store')->with('file')->andThrow(new RuntimeException('The disk is full.'));

        report(self::redisException('Connection refused'));

        $this->assertCount(1, $this->logged);
        $this->assertSame(RedisConnectionFailureReporter::MESSAGE, $this->logged[0]->message);
    }

    public function test_api_requests_during_an_outage_add_no_lines_of_their_own(): void
    {
        Route::get('api/redis-outage', fn () => throw self::redisException('Connection refused'));

        foreach (range(1, 2) as $attempt) {
            $this->getJson('api/redis-outage')
                ->assertInternalServerError()
                ->assertExactJson(['message' => 'Server Error']);
        }

        $this->assertCount(1, $this->logged);
        $this->assertSame(RedisConnectionFailureReporter::MESSAGE, $this->logged[0]->message);
    }

    /**
     * phpredis is in Sail, but not on every machine that runs the tests, so a class of the same name
     * stands in for its exception where it is missing.
     */
    private static function redisException(string $message): Throwable
    {
        if (! class_exists('RedisException', false)) {
            class_alias(UnderflowException::class, 'RedisException');
        }

        return new \RedisException($message);
    }
}
