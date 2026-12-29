<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Sends requests with the token and collects what is logged.
 */
abstract class ApiTestCase extends TestCase
{
    use RefreshDatabase;

    protected const TOKEN = 'fake-api-token-fake-api-token-32';

    protected const URL = 'https://calendar.example.test/url-marker.ics?s=1';

    /** @var list<string> */
    protected array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config()->set('api.token', self::TOKEN);
        $this->withToken(self::TOKEN);
        Event::listen(function (MessageLogged $event): void {
            $this->logged[] = $event->message.' '.var_export($event->context, true);
        });
    }

    /**
     * No key anywhere is `url` or `url_hash` (but `errors.url`), and no string holds the link.
     */
    protected function assertHoldsNoLink(TestResponse $response): void
    {
        $data = $response->json() ?? [];
        unset($data['errors']['url']);

        $this->assertNoKeys($data, ['url', 'url_hash']);
        $this->assertStringNotContainsString('url-marker', (string) $response->getContent());
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $keys
     */
    protected function assertNoKeys(array $data, array $keys): void
    {
        foreach ($data as $key => $value) {
            $this->assertNotContains($key, $keys);

            if (is_array($value)) {
                $this->assertNoKeys($value, $keys);
            }
        }
    }
}
