<?php

namespace Tests\Feature;

use App\Console\Commands\FeedAdd;
use App\Ical\HostResolver;
use App\Models\Feed;
use App\Models\Property;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\TestCase;

class FeedAddTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://calendar.example.test/url-marker.ics?s=1';

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Event::listen(function (MessageLogged $event): void {
            $this->logged[] = $event->message.' '.var_export($event->context, true);
        });
    }

    public function test_stores_the_feed_encrypted_with_its_hash(): void
    {
        $property = Property::factory()->create();

        $this->artisan('feed:add', ['property' => (string) $property->id])
            ->expectsQuestion('Feed URL', '  '.self::URL.' ')
            ->expectsOutputToContain('added.')
            ->assertSuccessful();

        $row = DB::table('feeds')->sole();
        $this->assertStringNotContainsString('url-marker', $row->url);
        $this->assertSame(Feed::hashUrl(self::URL), $row->url_hash);
        $this->assertSame($property->id, $row->property_id);
        $this->assertSame(self::URL, Feed::sole()->url);
    }

    public function test_reads_the_url_piped_on_stdin(): void
    {
        $property = Property::factory()->create();

        [$exitCode, $output] = $this->runWithStdin($property, self::URL."\n");

        $this->assertSame(0, $exitCode);
        $this->assertSame('Feed '.Feed::sole()->id.' added.', trim(Str::afterLast($output, '> ')));
        $this->assertStringNotContainsString('url-marker', $output);
        $this->assertSame(self::URL, Feed::sole()->url);
    }

    #[DataProvider('missingInput')]
    public function test_fails_when_no_url_can_be_read(string $stdin, bool $interactive): void
    {
        $property = Property::factory()->create();

        [$exitCode, $output] = $this->runWithStdin($property, $stdin, $interactive);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('No feed URL given.', $output);
        $this->assertSame(0, Feed::count());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function missingInput(): array
    {
        return [
            'empty pipe' => ['', true],
            'blank line' => ["   \n", true],
            'no interaction' => [self::URL."\n", false],
        ];
    }

    public function test_accepts_a_url_of_2048_characters(): void
    {
        $property = Property::factory()->create();
        $url = str_pad('https://calendar.example.test/', 2048, 'a');

        $this->artisan('feed:add', ['property' => (string) $property->id])
            ->expectsQuestion('Feed URL', $url)
            ->assertSuccessful();

        $this->assertSame($url, Feed::sole()->url);
    }

    #[DataProvider('invalidUrls')]
    public function test_rejects_an_invalid_url_without_echoing_it(string $url, string $message): void
    {
        $property = Property::factory()->create();

        $this->artisan('feed:add', ['property' => (string) $property->id])
            ->expectsQuestion('Feed URL', $url)
            ->expectsOutput($message)
            ->doesntExpectOutputToContain('url-marker')
            ->assertExitCode(1);

        $this->assertSame(0, Feed::count());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidUrls(): array
    {
        $scheme = 'The feed URL must be an http:// or https:// URL.';

        return [
            'not a URL' => ['url-marker', $scheme],
            'ftp' => ['ftp://calendar.example.test/url-marker.ics', $scheme],
            'webcal' => ['webcal://calendar.example.test/url-marker.ics', $scheme],
            'over 2048 characters' => [
                'https://calendar.example.test/url-marker/'.str_repeat('a', 2048),
                'The feed URL must be at most 2048 characters.',
            ],
            // The length is checked before the form.
            'over 2048 characters and not a URL' => [
                str_repeat('url-marker', 205),
                'The feed URL must be at most 2048 characters.',
            ],
        ];
    }

    #[DataProvider('linksThatCouldNeverSync')]
    public function test_refuses_a_link_that_could_never_sync_and_stores_nothing(string $url): void
    {
        $property = Property::factory()->create();

        $this->artisan('feed:add', ['property' => (string) $property->id])
            ->expectsQuestion('Feed URL', $url)
            ->expectsOutput('The feed address is not allowed.')
            ->doesntExpectOutputToContain('url-marker')
            ->assertExitCode(1);

        $this->assertSame(0, Feed::count());
        $this->assertSame([], app(HostResolver::class)->asked);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function linksThatCouldNeverSync(): array
    {
        return [
            'leading hyphen' => ['http://-a.example.test/url-marker.ics'],
            'login' => ['https://user:password@calendar.example.test/url-marker.ics'],
            'port' => ['https://calendar.example.test:8443/url-marker.ics'],
            'port 0' => ['https://calendar.example.test:0/url-marker.ics'],
            'private address' => ['http://10.0.0.1/url-marker.ics'],
            'loopback IPv6 address' => ['http://[::1]/url-marker.ics'],
            'decimal address' => ['http://2130706433/url-marker.ics'],
            'trailing dot' => ['https://calendar.example.test./url-marker.ics'],
        ];
    }

    #[DataProvider('unknownPropertyIds')]
    public function test_rejects_an_unknown_property_and_lists_the_existing_ones(string $id): void
    {
        $property = Property::factory()->create(['name' => 'Beach <error>x</error>']);

        $this->artisan('feed:add', ['property' => $id])
            ->expectsOutput('No property has that ID.')
            ->expectsOutput("  {$property->id}  Beach <error>x</error>")
            ->doesntExpectOutputToContain('url-marker')
            ->assertExitCode(1);

        $this->assertSame(0, Feed::count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownPropertyIds(): array
    {
        return [
            'unknown number' => ['999'],
            'number with a suffix' => ['1url-marker'],
            'a URL typed as the argument' => [self::URL],
        ];
    }

    public function test_a_url_typed_as_a_second_argument_is_not_echoed(): void
    {
        $this->expectExceptionObject(new RuntimeException(
            'Too many arguments to "feed:add" command, expected arguments "property".',
        ));

        $this->artisan('feed:add 1 '.self::URL)->run();
    }

    public function test_rejects_a_duplicate_on_the_same_property_and_logs_nothing(): void
    {
        $feed = Feed::factory()->create(['url' => self::URL]);

        $this->artisan('feed:add', ['property' => (string) $feed->property_id])
            ->expectsQuestion('Feed URL', ' '.self::URL.'  ')
            ->expectsOutput('This property already has that feed.')
            ->assertExitCode(1);

        $this->assertSame(1, Feed::count());
        $this->assertSame([], $this->logged);
    }

    public function test_accepts_the_same_url_for_another_property(): void
    {
        Feed::factory()->create(['url' => self::URL]);
        $other = Property::factory()->create();

        $this->artisan('feed:add', ['property' => (string) $other->id])
            ->expectsQuestion('Feed URL', self::URL)
            ->assertSuccessful();

        $this->assertSame(1, $other->feeds()->count());
    }

    #[DataProvider('unexpectedErrors')]
    public function test_an_unexpected_error_prints_and_logs_no_secret(Closure $fail, string $class): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        $property = Property::factory()->create();
        Feed::creating($fail);

        try {
            $this->artisan('feed:add', ['property' => (string) $property->id])
                ->expectsQuestion('Feed URL', self::URL)
                ->expectsOutput('The feed could not be added because of an unexpected error.')
                ->doesntExpectOutputToContain('url-marker')
                ->assertExitCode(1);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }

        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString(class_basename($class), $this->logged[0]);
        $this->assertStringNotContainsString('url-marker', $this->logged[0]);
    }

    /**
     * @return array<string, array{Closure, class-string}>
     */
    public static function unexpectedErrors(): array
    {
        return [
            'any error' => [
                fn () => throw new RuntimeException('Failed for '.self::URL),
                RuntimeException::class,
            ],
            // A real failed query, whose message holds the URL, thrown from within create().
            'query error' => [
                fn () => DB::table('no_such_table')->insert(['url' => self::URL]),
                QueryException::class,
            ],
        ];
    }

    public function test_accepts_an_integer_property_id(): void
    {
        // Tests hide PHP deprecations by default; this one must see them.
        $this->withoutDeprecationHandling();

        // Arrange: one property. Nothing is downloaded, so no HTTP fake is needed.
        $property = Property::factory()->create();

        // Act: the ID is an integer, and the test answers the hidden prompt.
        $this->artisan('feed:add', ['property' => $property->id])
            ->expectsQuestion('Feed URL', self::URL)
            ->assertSuccessful();

        // Assert: the feed was stored for that property.
        $this->assertSame($property->id, Feed::sole()->property_id);
    }

    /**
     * Runs the command against a real input stream, which `artisan()` replaces with a mock.
     *
     * @return array{int, string}
     */
    private function runWithStdin(Property $property, string $stdin, bool $interactive = true): array
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $stdin);
        rewind($stream);
        $input = new ArrayInput(['property' => (string) $property->id]);
        $input->setStream($stream);
        $input->setInteractive($interactive);
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL);
        $command = $this->app->make(FeedAdd::class);
        $command->setLaravel($this->app);

        return [$command->run($input, $output), $output->fetch()];
    }
}
