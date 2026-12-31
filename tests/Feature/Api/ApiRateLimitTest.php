<?php

namespace Tests\Feature\Api;

use App\Exceptions\RedisConnectionFailureReporter;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Facades\File;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use UnderflowException;

class ApiRateLimitTest extends ApiTestCase
{
    private string $cachePath;

    protected function setUp(): void
    {
        parent::setUp();

        // The Redis failure reporter keeps its once a minute mark in the file store.
        $this->cachePath = sys_get_temp_dir().'/api-rate-limit-test-'.bin2hex(random_bytes(8));
        config(['cache.stores.file.path' => $this->cachePath, 'cache.stores.file.lock_path' => $this->cachePath]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->cachePath);

        parent::tearDown();
    }

    #[DataProvider('addressPairs')]
    public function test_which_addresses_share_an_allowance(string $first, string $second, bool $shared): void
    {
        $this->assertSame($shared, $this->limitKey($first) === $this->limitKey($second));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function addressPairs(): array
    {
        return [
            'same /64' => ['2001:db8:1:2::1', '2001:db8:1:2:ffff:ffff:ffff:ffff', true],
            'same /64, written differently' => ['2001:DB8:1:2::1', '2001:0db8:0001:0002:0000:0000:0000:0009', true],
            'neighbouring /64' => ['2001:db8:1:2::1', '2001:db8:1:3::1', false],
            'IPv4' => ['192.0.2.1', '192.0.2.2', false],
            'mapped, dotted' => ['::ffff:192.0.2.1', '::ffff:192.0.2.2', false],
            'mapped, hex' => ['::ffff:c000:201', '::ffff:c000:202', false],
            'mapped, uppercase' => ['::FFFF:C000:201', '::FFFF:C000:202', false],
            'mapped, two spellings of one' => ['::FFFF:C000:201', '::ffff:192.0.2.1', true],
            'zone ID' => ['fe80::1%eth0', 'fe80::2%eth1', true],
            'loopback and unspecified' => ['::1', '::', false],
            'bracketed /64' => ['[2001:db8:1:2::1]', '[2001:db8:1:2::2]', true],
            'bracketed keeps its own key' => ['[2001:db8:1:2::1]', '2001:db8:1:2::1', false],
        ];
    }

    public function test_a_64_shares_the_60_requests(): void
    {
        $this->freezeTime();
        $this->withToken('wrong');

        for ($i = 1; $i <= 60; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::'.dechex($i)])
                ->getJson('api/properties')
                ->assertUnauthorized();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2:abcd::1'])
            ->getJson('api/properties')
            ->assertTooManyRequests();

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:3::1'])
            ->getJson('api/properties')
            ->assertUnauthorized();
    }

    #[DataProvider('unusableAddresses')]
    public function test_requests_without_a_usable_address_share_a_limited_allowance(?string $address): void
    {
        $this->freezeTime();
        $this->withToken('wrong')->withServerVariables(['REMOTE_ADDR' => $address]);

        for ($i = 0; $i < 60; $i++) {
            $this->getJson('api/properties')->assertUnauthorized();
        }

        $this->getJson('api/properties')->assertTooManyRequests();
        $this->assertSame($this->limitKey(null), $this->limitKey($address));
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function unusableAddresses(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'unix socket' => ['unix:'],
            'not an address' => ['garbage'],
            'with a port' => ['1.2.3.4:80'],
            'empty brackets' => ['[]'],
            'zone ID only' => ['%eth0'],
        ];
    }

    #[DataProvider('unusualAddresses')]
    public function test_a_bracketed_or_zoned_address_keeps_its_own_key(string $address, string $key): void
    {
        $this->assertSame($this->limitKey($key), $this->limitKey($address));
        $this->assertNotSame($this->limitKey(null), $this->limitKey($address));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unusualAddresses(): array
    {
        return [
            'bracketed IPv6' => ['[2001:db8:1:2::1]', '[2001:db8:1:2::]'],
            'bracketed with a zone ID' => ['[fe80::1%eth0]', '[fe80::]'],
            'zone ID' => ['fe80::1%eth0', 'fe80::'],
            'bracketed IPv4' => ['[192.0.2.1]', '[192.0.2.1]'],
        ];
    }

    /**
     * @param  class-string<ThrottleRequests>  $expected
     */
    #[DataProvider('stores')]
    public function test_the_middleware_follows_the_store_of_the_limiter(
        string $default,
        ?string $limiter,
        string $expected,
    ): void {
        config(['cache.default' => $default, 'cache.limiter' => $limiter]);

        $this->assertSame($expected, app(ThrottleRequests::class)::class);
    }

    /**
     * @return array<string, array{string, ?string, class-string<ThrottleRequests>}>
     */
    public static function stores(): array
    {
        return [
            'redis' => ['redis', null, ThrottleRequestsWithRedis::class],
            'array' => ['array', null, ThrottleRequests::class],
            'database' => ['database', null, ThrottleRequests::class],
            'redis for the limiter only' => ['array', 'redis', ThrottleRequestsWithRedis::class],
            'redis for everything but the limiter' => ['redis', 'array', ThrottleRequests::class],
        ];
    }

    public function test_a_redis_store_counts_on_the_default_connection_and_refuses_with_a_429(): void
    {
        $this->freezeSecond();
        $this->withToken('wrong');
        $connection = $this->fakeRedis();
        $connection->shouldReceive('eval')
            ->once()
            ->withArgs(fn (string $script, int $keys, string $key): bool => $key === md5('api127.0.0.1'))
            ->andReturn([null, now()->getTimestamp() + 30, -1]);

        $this->getJson('api/properties')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', '30')
            ->assertHeader('X-RateLimit-Remaining', '0')
            ->assertExactJson(['message' => 'Too Many Requests']);
    }

    public function test_an_unreachable_redis_refuses_with_a_500(): void
    {
        $this->withToken('wrong');
        $this->fakeRedis()->shouldReceive('eval')->once()->andThrow(self::connectionRefused());

        $this->getJson('api/properties')
            ->assertInternalServerError()
            ->assertExactJson(['message' => 'Server Error']);

        $this->assertCount(1, $this->logged);
        $this->assertStringStartsWith(RedisConnectionFailureReporter::MESSAGE, $this->logged[0]);
    }

    public function test_the_health_check_is_not_limited(): void
    {
        $this->get('up')
            ->assertOk()
            ->assertHeaderMissing('X-RateLimit-Limit')
            ->assertHeaderMissing('X-RateLimit-Remaining');
    }

    private function limitKey(?string $address): string
    {
        $limiter = app(RateLimiter::class)->limiter('api');

        return $limiter(new Request(server: ['REMOTE_ADDR' => $address]))->key;
    }

    /**
     * Makes the limiter use a Redis store, with a mock in place of Redis.
     */
    private function fakeRedis(): MockInterface
    {
        config(['cache.default' => 'redis']);

        $connection = Mockery::mock(Connection::class);
        $this->mock(RedisFactory::class)
            ->shouldReceive('connection')
            ->withNoArgs()
            ->andReturn($connection);

        return $connection;
    }

    /**
     * phpredis is not on every machine that runs the tests, so a class of the same name stands in
     * for its exception where it is missing.
     */
    private static function connectionRefused(): \Throwable
    {
        if (! class_exists('RedisException', false)) {
            class_alias(UnderflowException::class, 'RedisException');
        }

        return new \RedisException('Connection refused');
    }
}
