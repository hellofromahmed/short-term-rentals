<?php

namespace Tests\Feature\Api;

use App\Models\Feed;
use App\Models\Property;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;

class ApiErrorTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.debug', true);
    }

    public function test_the_link_is_never_flashed_to_the_session(): void
    {
        $handler = app(ExceptionHandler::class);

        // Collision wraps the handler in the console.
        while (! $handler instanceof Handler) {
            $handler = (new ReflectionProperty($handler, 'appExceptionHandler'))->getValue($handler);
        }

        $this->assertContains('url', (new ReflectionProperty(Handler::class, 'dontFlash'))->getValue($handler));
    }

    #[DataProvider('unknownPaths')]
    public function test_not_found_has_a_fixed_message(string $uri): void
    {
        $this->getJson($uri)->assertNotFound()->assertExactJson(['message' => 'Not Found']);

        $this->assertSame([], $this->logged);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownPaths(): array
    {
        return [
            'unknown property' => ['api/properties/999'],
            'unknown feed' => ['api/feeds/999'],
            'unknown property feeds' => ['api/properties/999/feeds'],
            'not a number' => ['api/properties/url-marker'],
            'a number with a suffix' => ['api/feeds/1a'],
            'unknown path' => ['api/url-marker'],
        ];
    }

    public function test_a_wrong_method_has_a_fixed_message_and_its_header(): void
    {
        $this->putJson('api/properties')
            ->assertMethodNotAllowed()
            ->assertHeader('Allow')
            ->assertExactJson(['message' => 'Method Not Allowed']);
    }

    public function test_a_body_that_is_too_large_has_a_fixed_message(): void
    {
        $this->call('POST', 'api/properties', server: ['CONTENT_LENGTH' => '999999999999'])
            ->assertStatus(413)
            ->assertExactJson(['message' => 'Content Too Large']);
    }

    public function test_errors_are_json_without_an_accept_header(): void
    {
        $this->post('api/properties')->assertUnprocessable()->assertJsonValidationErrors(['name', 'timezone']);
        $this->get('api/feeds/999')->assertNotFound()->assertExactJson(['message' => 'Not Found']);
    }

    #[DataProvider('failures')]
    public function test_an_unexpected_error_says_and_logs_nothing_of_it(Closure $fail, string $class): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        $property = Property::factory()->create();
        Feed::creating($fail);

        try {
            $this->postJson("api/properties/{$property->id}/feeds", ['url' => self::URL])
                ->assertInternalServerError()
                ->assertExactJson(['message' => 'Server Error']);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }

        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString('An API request failed.', $this->logged[0]);
        $this->assertStringContainsString(class_basename($class), $this->logged[0]);

        $secrets = ['url-marker', 'calendar.example.test', 'host-marker', 'no_such_table', 'insert'];

        foreach ([...$secrets, Feed::hashUrl(self::URL)] as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, $this->logged[0]);
        }
    }

    /**
     * @return array<string, array{Closure, class-string}>
     */
    public static function failures(): array
    {
        return [
            'any error' => [
                fn () => throw new RuntimeException('Failed for '.self::URL),
                RuntimeException::class,
            ],
            // A real failed query, whose message holds the SQL and its values.
            'query error' => [
                fn () => DB::table('no_such_table')->insert([
                    'url' => self::URL,
                    'url_hash' => Feed::hashUrl(self::URL),
                    'email' => 'host-marker@example.com',
                ]),
                QueryException::class,
            ],
        ];
    }
}
