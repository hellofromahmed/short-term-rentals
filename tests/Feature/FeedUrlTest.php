<?php

namespace Tests\Feature;

use App\Casts\FeedUrl;
use App\Models\Feed;
use App\Models\Property;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionParameter;
use SensitiveParameter;
use Tests\TestCase;

class FeedUrlTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://calendar.example.test/secret-token.ics';

    public function test_the_url_is_stored_encrypted_with_a_matching_hash_on_create_and_update(): void
    {
        $feed = Feed::factory()->create(['url' => '  '.self::URL."\n"]);

        $this->assertStoredUrl($feed, self::URL);

        $feed->update(['url' => "\t https://calendar.example.test/new-token.ics "]);

        $this->assertStoredUrl($feed, 'https://calendar.example.test/new-token.ics');
    }

    public function test_hashing_a_url_ignores_surrounding_whitespace(): void
    {
        $feed = Feed::factory()->create(['url' => self::URL]);

        $this->assertSame($feed->url_hash, Feed::hashUrl(' '.self::URL.' '));
        $this->assertTrue(Feed::where('url_hash', Feed::hashUrl(self::URL))->sole()->is($feed));
    }

    public function test_a_2048_character_url_round_trips(): void
    {
        $url = str_pad('https://calendar.example.test/a%20b.ics?key=%C3%A9&x=', 2048, 'a');

        $feed = Feed::factory()->create(['url' => $url]);

        $this->assertSame($url, $feed->fresh()->url);
        $this->assertStoredUrl($feed, $url);
    }

    #[DataProvider('duplicateUrls')]
    public function test_a_property_cannot_have_the_same_url_twice(string $duplicate): void
    {
        $feed = Feed::factory()->create(['url' => self::URL]);

        try {
            Feed::factory()->for($feed->property)->create(['url' => $duplicate]);
            $this->fail('The duplicate URL was accepted.');
        } catch (UniqueConstraintViolationException $exception) {
            $this->assertStringNotContainsString('secret-token', (string) $exception);
            $this->assertSame(1, $feed->property->feeds()->count());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function duplicateUrls(): array
    {
        return [
            'identical' => [self::URL],
            'surrounding whitespace' => [" \t".self::URL."\r\n"],
        ];
    }

    public function test_a_feed_cannot_be_updated_to_the_url_of_another_feed_on_the_property(): void
    {
        $first = Feed::factory()->create(['url' => self::URL]);
        $second = Feed::factory()->for($first->property)->create();

        $first->update(['url' => self::URL]);

        $this->expectException(UniqueConstraintViolationException::class);

        $second->update(['url' => self::URL]);
    }

    public function test_two_properties_can_have_the_same_url(): void
    {
        foreach (Property::factory()->count(2)->create() as $property) {
            $property->feeds()->create(['url' => self::URL]);
        }

        $this->assertSame(2, Feed::where('url_hash', Feed::hashUrl(self::URL))->count());
    }

    #[DataProvider('invalidUrls')]
    public function test_null_blank_and_non_string_urls_are_rejected(mixed $url): void
    {
        $feed = Feed::factory()->create(['url' => self::URL]);

        try {
            $feed->update(['url' => $url]);
            $this->fail('The URL was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('A feed URL must be a non-blank string.', $exception->getMessage());
            $this->assertStoredUrl($feed, self::URL);
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidUrls(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'spaces' => ['   '],
            'other whitespace' => ["\n\t"],
            'array holding a URL' => [[self::URL]],
        ];
    }

    public function test_a_feed_without_a_url_cannot_be_saved(): void
    {
        $property = Property::factory()->create();

        $this->expectException(QueryException::class);

        $property->feeds()->create([]);
    }

    public function test_a_blank_url_cannot_be_hashed(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Feed::hashUrl('   ');
    }

    public function test_no_query_binding_contains_the_url(): void
    {
        $bindings = [];
        DB::listen(function (QueryExecuted $query) use (&$bindings): void {
            array_push($bindings, ...$query->bindings);
        });

        $feed = Feed::factory()->create(['url' => self::URL]);
        $feed->update(['url' => self::URL.'?v=2']);
        Feed::where('url_hash', Feed::hashUrl(self::URL))->get();

        $this->assertNotEmpty($bindings);

        foreach ($bindings as $binding) {
            $this->assertStringNotContainsString('secret-token', (string) $binding);
        }
    }

    public function test_url_parameters_are_marked_sensitive(): void
    {
        $parameters = [
            new ReflectionParameter([Feed::class, 'hashUrl'], 'url'),
            (new ReflectionMethod(FeedUrl::class, 'set'))->getParameters()[2],
        ];

        foreach ($parameters as $parameter) {
            $this->assertNotEmpty($parameter->getAttributes(SensitiveParameter::class), $parameter->getName());
        }
    }

    public function test_the_url_hash_is_not_mass_assignable(): void
    {
        $hash = Feed::hashUrl(self::URL);

        $inputs = [
            ['url' => self::URL, 'url_hash' => 'forged'],
            ['url_hash' => 'forged', 'url' => self::URL],
        ];

        foreach ($inputs as $input) {
            $feed = new Feed($input);
            $this->assertSame($hash, $feed->url_hash);

            $feed->fill(['url_hash' => 'forged']);
            $this->assertSame($hash, $feed->url_hash);
        }
    }

    public function test_the_url_and_hash_are_not_serialised(): void
    {
        $feed = Feed::factory()->create(['url' => self::URL]);
        $property = $feed->property->load('feeds');

        foreach ([$feed->toArray(), $property->toArray()['feeds'][0]] as $array) {
            $this->assertArrayNotHasKey('url', $array);
            $this->assertArrayNotHasKey('url_hash', $array);
        }

        foreach ([$feed->toJson(), $property->toJson()] as $json) {
            $this->assertStringNotContainsString('url', $json);
            $this->assertStringNotContainsString('secret-token', $json);
        }
    }

    private function assertStoredUrl(Feed $feed, string $url): void
    {
        $row = DB::table('feeds')->find($feed->id);

        $this->assertStringNotContainsString('calendar.example.test', $row->url);
        $this->assertSame($url, Crypt::decryptString($row->url));
        $this->assertSame(hash('sha256', $url), $row->url_hash);
        $this->assertSame($row->url_hash, Feed::hashUrl($url));
    }
}
