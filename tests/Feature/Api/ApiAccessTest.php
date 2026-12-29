<?php

namespace Tests\Feature\Api;

use App\Models\Conflict;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

class ApiAccessTest extends ApiTestCase
{
    public function test_every_api_route_refuses_a_missing_or_wrong_token(): void
    {
        $conflict = Conflict::factory()->create();
        $feed = $conflict->bookingA->feed;
        $ids = ['{property}' => [$feed->property_id, 999999], '{feed}' => [$feed->id, 999999]];
        $before = $this->rows();

        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RegisteredRoute $route): bool => str_starts_with($route->uri(), 'api/'));
        $this->assertGreaterThanOrEqual(10, $routes->count());

        $headers = [null, 'Bearer wrong', 'Bearer '.self::TOKEN.'x', 'Basic '.self::TOKEN, self::TOKEN];

        $fill = fn (string $uri, int $which): string => preg_replace_callback(
            '/\{\w+\}/',
            fn (array $match): string => (string) $ids[$match[0]][$which],
            $uri,
        );

        foreach ($routes as $route) {
            foreach ($route->methods() as $method) {
                foreach ([0, 1] as $which) {
                    $uri = $fill($route->uri(), $which);

                    foreach ($headers as $header) {
                        // Only the token is under test, not the limit.
                        Cache::flush();
                        $this->flushHeaders();

                        $sent = $header === null ? [] : ['Authorization' => $header];
                        $response = $this->json($method, $uri, [], $sent);

                        $response->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');

                        if ($method !== 'HEAD') {
                            $response->assertExactJson(['message' => 'Unauthorized']);
                        }
                    }
                }
            }
        }

        $this->assertSame($before, $this->rows());
    }

    #[DataProvider('unusableTokens')]
    public function test_an_unusable_configured_token_refuses_every_request(?string $configured, string $sent): void
    {
        config()->set('api.token', $configured);

        $this->withToken($sent)->getJson('api/properties')->assertUnauthorized();
    }

    /**
     * @return array<string, array{?string, string}>
     */
    public static function unusableTokens(): array
    {
        return [
            'not set' => [null, ''],
            'empty' => ['', ''],
            '31 characters' => [str_repeat('a', 31), str_repeat('a', 31)],
        ];
    }

    public function test_a_token_of_32_characters_is_accepted(): void
    {
        config()->set('api.token', str_repeat('a', 32));

        $this->withToken(str_repeat('a', 32))->getJson('api/properties')->assertOk();
    }

    #[DataProvider('tokens')]
    public function test_the_61st_request_in_a_minute_is_refused(string $token, int $status): void
    {
        $this->freezeTime();
        $this->withToken($token);

        for ($i = 0; $i < 60; $i++) {
            $this->getJson('api/properties')->assertStatus($status);
        }

        $this->getJson('api/properties')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After')
            ->assertExactJson(['message' => 'Too Many Requests']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->getJson('api/properties')
            ->assertStatus($status);

        $this->travel(61)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->getJson('api/properties')
            ->assertStatus($status);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function tokens(): array
    {
        return ['right' => [self::TOKEN, 200], 'wrong' => ['wrong', 401]];
    }

    public function test_no_other_origin_is_allowed(): void
    {
        $this->getJson('api/properties', ['Origin' => 'https://other.example.test'])
            ->assertOk()
            ->assertHeaderMissing('Access-Control-Allow-Origin');

        $this->options('api/properties', [], [
            'Origin' => 'https://other.example.test',
            'Access-Control-Request-Method' => 'GET',
        ])->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    /**
     * @return list<int>
     */
    private function rows(): array
    {
        $tables = ['properties', 'feeds', 'bookings', 'conflicts'];

        return array_map(fn (string $table): int => DB::table($table)->count(), $tables);
    }
}
