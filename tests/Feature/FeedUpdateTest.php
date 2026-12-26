<?php

namespace Tests\Feature;

use App\Console\Commands\FeedUpdate;
use App\Ical\HostResolver;
use App\Models\Booking;
use App\Models\Conflict;
use App\Models\Feed;
use App\Models\Property;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\BuildsCalendars;
use Tests\TestCase;

class FeedUpdateTest extends TestCase
{
    use BuildsCalendars;
    use RefreshDatabase;

    private const OLD_URL = 'https://calendar.example.test/old-marker.ics?s=1';

    private const NEW_URL = 'https://calendar.example.test/new-marker.ics?s=2';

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

    public function test_replaces_the_url_and_clears_the_sync_status_but_keeps_the_feed_and_bookings(): void
    {
        $feed = $this->feed();
        $feed->update([
            'last_synced_at' => '2027-01-01 08:00:00',
            'last_error' => 'The feed server answered with HTTP status 404.',
            'etag' => '"abc"',
        ]);
        Booking::factory()->for($feed)->create();
        $bookings = DB::table('bookings')->get()->all();

        $this->artisan('feed:update', ['feed' => (string) $feed->id])
            ->expectsQuestion('Feed URL', '  '.self::NEW_URL.' ')
            ->expectsOutput("Feed {$feed->id} updated.")
            ->expectsOutput("To import from the new link now, run: feed:sync {$feed->id}")
            ->doesntExpectOutputToContain('marker')
            ->assertSuccessful();

        $row = DB::table('feeds')->sole();
        $this->assertSame($feed->id, $row->id);
        $this->assertStringNotContainsString('marker', $row->url);
        $this->assertSame(Feed::hashUrl(self::NEW_URL), $row->url_hash);
        $this->assertSame(self::NEW_URL, Feed::sole()->url);
        $this->assertNull($row->last_synced_at);
        $this->assertNull($row->last_error);
        $this->assertNull($row->etag);
        $this->assertEquals($bookings, DB::table('bookings')->get()->all());
    }

    public function test_accepts_an_integer_id(): void
    {
        // Tests hide PHP deprecations by default; this one must see them.
        $this->withoutDeprecationHandling();
        // MySQL does not reuse IDs between tests, so ID 1 is set here.
        $feed = $this->feed();
        DB::table('feeds')->where('id', $feed->id)->update(['id' => 1]);

        $this->artisan('feed:update', ['feed' => 1])
            ->expectsQuestion('Feed URL', self::NEW_URL)
            ->assertSuccessful();

        $this->assertSame(self::NEW_URL, Feed::query()->findOrFail(1)->url);
    }

    public function test_clears_an_error_written_while_the_prompt_was_open(): void
    {
        $feed = $this->feed();
        $this->whenTheFeedIsFirstLoaded(
            fn () => DB::table('feeds')->update(['last_error' => 'Written meanwhile.']),
        );

        $this->artisan('feed:update', ['feed' => (string) $feed->id])
            ->expectsQuestion('Feed URL', self::NEW_URL)
            ->assertSuccessful();

        $this->assertNull(DB::table('feeds')->value('last_error'));
    }

    public function test_fails_when_the_feed_was_removed_while_the_prompt_was_open(): void
    {
        $feed = $this->feed();
        $this->whenTheFeedIsFirstLoaded(fn () => DB::table('feeds')->delete());

        $this->artisan('feed:update', ['feed' => (string) $feed->id])
            ->expectsQuestion('Feed URL', self::NEW_URL)
            ->expectsOutput('No feed has that ID.')
            ->assertExitCode(1);

        $this->assertDatabaseCount('feeds', 0);
    }

    public function test_reads_the_url_piped_on_stdin(): void
    {
        $feed = $this->feed();

        [$exitCode, $output] = $this->runWithStdin($feed, self::NEW_URL."\n");

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString("Feed {$feed->id} updated.", Str::afterLast($output, '> '));
        $this->assertStringNotContainsString('marker', $output);
        $this->assertSame(self::NEW_URL, $feed->fresh()->url);
    }

    #[DataProviderExternal(FeedAddTest::class, 'missingInput')]
    public function test_fails_when_no_url_can_be_read(string $stdin, bool $interactive): void
    {
        $feed = $this->feed();

        [$exitCode, $output] = $this->runWithStdin($feed, $stdin, $interactive);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('No feed URL given.', $output);
        $this->assertSame(self::OLD_URL, $feed->fresh()->url);
    }

    #[DataProviderExternal(FeedAddTest::class, 'invalidUrls')]
    public function test_rejects_an_invalid_url_without_echoing_it(string $url, string $message): void
    {
        $feed = $this->feed();
        $before = DB::table('feeds')->get()->all();

        $this->artisan('feed:update', ['feed' => (string) $feed->id])
            ->expectsQuestion('Feed URL', $url)
            ->expectsOutput($message)
            ->doesntExpectOutputToContain('url-marker')
            ->assertExitCode(1);

        $this->assertEquals($before, DB::table('feeds')->get()->all());
    }

    #[DataProviderExternal(FeedAddTest::class, 'linksThatCouldNeverSync')]
    public function test_refuses_a_link_that_could_never_sync_and_changes_nothing(string $url): void
    {
        $feed = $this->feed();
        $before = DB::table('feeds')->get()->all();

        $this->artisan('feed:update', ['feed' => (string) $feed->id])
            ->expectsQuestion('Feed URL', $url)
            ->expectsOutput('The feed address is not allowed.')
            ->doesntExpectOutputToContain('url-marker')
            ->assertExitCode(1);

        $this->assertEquals($before, DB::table('feeds')->get()->all());
        $this->assertSame([], app(HostResolver::class)->asked);
    }

    public function test_refuses_the_link_of_another_feed_of_the_property_and_logs_nothing(): void
    {
        $feed = $this->feed();
        Feed::factory()->for($feed->property)->create(['url' => self::NEW_URL]);
        $before = DB::table('feeds')->orderBy('id')->get()->all();

        $this->artisan('feed:update', ['feed' => (string) $feed->id])
            ->expectsQuestion('Feed URL', self::NEW_URL)
            ->expectsOutput('This property already has that feed.')
            ->assertExitCode(1);

        $this->assertEquals($before, DB::table('feeds')->orderBy('id')->get()->all());
        $this->assertSame([], $this->logged);
    }

    public function test_accepts_the_link_of_a_feed_of_another_property(): void
    {
        $this->feed(self::NEW_URL);
        $feed = $this->feed();

        $this->artisan('feed:update', ['feed' => (string) $feed->id])
            ->expectsQuestion('Feed URL', self::NEW_URL)
            ->assertSuccessful();

        $this->assertSame(self::NEW_URL, $feed->fresh()->url);
    }

    #[DataProvider('unknownFeedIds')]
    public function test_rejects_an_unknown_id_without_echoing_it_or_prompting(string $id): void
    {
        $this->feed();

        $this->artisan('feed:update', ['feed' => $id])
            ->expectsOutput('No feed has that ID.')
            ->doesntExpectOutputToContain('marker')
            ->assertExitCode(1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownFeedIds(): array
    {
        return [
            'unknown number' => ['999'],
            'number with a suffix' => ['1url-marker'],
            'a URL typed as the argument' => [self::NEW_URL],
        ];
    }

    public function test_a_url_typed_as_a_second_argument_is_not_echoed(): void
    {
        $this->expectExceptionObject(new RuntimeException(
            'Too many arguments to "feed:update" command, expected arguments "feed".',
        ));

        $this->artisan('feed:update 1 '.self::NEW_URL)->run();
    }

    public function test_takes_no_url_as_an_argument_or_option(): void
    {
        $command = Artisan::all()['feed:update'];

        $this->assertSame(['feed'], array_keys($command->getNativeDefinition()->getArguments()));
        $this->assertSame([], $command->getNativeDefinition()->getOptions());
    }

    #[DataProvider('unexpectedErrors')]
    public function test_an_unexpected_error_prints_and_logs_no_secret(Closure $fail, string $class): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        $feed = $this->feed();
        // `creating` never fires on an update.
        Feed::updating($fail);

        try {
            $this->artisan('feed:update', ['feed' => (string) $feed->id])
                ->expectsQuestion('Feed URL', self::NEW_URL)
                ->expectsOutput('The feed could not be updated because of an unexpected error.')
                ->doesntExpectOutputToContain('marker')
                ->assertExitCode(1);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }

        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString(class_basename($class), $this->logged[0]);
        $this->assertStringNotContainsString('marker', $this->logged[0]);
        $this->assertSame(self::OLD_URL, $feed->fresh()->url);
    }

    /**
     * @return array<string, array{Closure, class-string}>
     */
    public static function unexpectedErrors(): array
    {
        return [
            'any error' => [
                fn () => throw new RuntimeException('Failed for '.self::NEW_URL),
                RuntimeException::class,
            ],
            // A real failed query, whose message holds the URL.
            'query error' => [
                fn () => DB::table('no_such_table')->insert(['url' => self::NEW_URL]),
                QueryException::class,
            ],
        ];
    }

    public function test_a_new_link_with_the_same_uids_keeps_the_same_bookings(): void
    {
        $this->travelTo('2027-01-10 12:00:00');
        $contents = self::calendar(
            self::stay('a@example.test', '20270120', '20270122'),
            self::stay('b@example.test', '20270210', '20270212'),
        );
        Http::fake([self::OLD_URL => Http::response($contents), self::NEW_URL => Http::response($contents)]);
        $feed = $this->feed();
        $this->artisan('feed:sync', ['feed' => $feed->id])->assertSuccessful();
        $ids = Booking::query()->orderBy('id')->pluck('id')->all();

        $this->updateLink($feed);
        $this->artisan('feed:sync', ['feed' => $feed->id])->assertSuccessful();

        $this->assertCount(2, $ids);
        $this->assertSame($ids, Booking::query()->orderBy('id')->pluck('id')->all());
        $this->assertSame(0, Booking::query()->whereNotNull('cancelled_at')->count());
    }

    public function test_a_new_link_with_other_uids_cancels_the_old_future_bookings_and_their_conflicts(): void
    {
        $this->travelTo('2027-01-10 12:00:00');
        Http::fake([
            self::OLD_URL => Http::response(self::calendar(
                self::stay('past@example.test', '20270101', '20270103'),
                self::stay('old@example.test', '20270120', '20270125'),
            )),
            self::NEW_URL => Http::response(self::calendar(self::stay('new@example.test', '20270301', '20270303'))),
        ]);
        $feed = $this->feed();
        $other = Feed::factory()->for($feed->property)->create();
        Booking::factory()->for($other)->create(['starts_on' => '2027-01-22', 'ends_on' => '2027-01-28']);
        // The sync queues conflict detection, which tests run at once.
        $this->artisan('feed:sync', ['feed' => $feed->id])->assertSuccessful();
        $this->assertNull(Conflict::sole()->resolved_at);

        $this->updateLink($feed);
        $this->artisan('feed:sync', ['feed' => $feed->id])->assertSuccessful();

        $this->assertNotNull(Booking::query()->where('uid', 'old@example.test')->sole()->cancelled_at);
        $this->assertNull(Booking::query()->where('uid', 'past@example.test')->sole()->cancelled_at);
        $this->assertNull(Booking::query()->where('uid', 'new@example.test')->sole()->cancelled_at);
        $this->assertNotNull(Conflict::sole()->resolved_at);
    }

    /**
     * A test cannot type slowly, but it can change the row just after the command first loads it,
     * which is before the prompt.
     */
    private function whenTheFeedIsFirstLoaded(callable $change): void
    {
        $done = false;

        Feed::retrieved(function () use ($change, &$done): void {
            if (! $done) {
                $done = true;
                $change();
            }
        });
    }

    private function updateLink(Feed $feed): void
    {
        $this->artisan('feed:update', ['feed' => $feed->id])
            ->expectsQuestion('Feed URL', self::NEW_URL)
            ->assertSuccessful();
    }

    /**
     * Runs the command against a real input stream, which `artisan()` replaces with a mock.
     *
     * @return array{int, string}
     */
    private function runWithStdin(Feed $feed, string $stdin, bool $interactive = true): array
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $stdin);
        rewind($stream);
        $input = new ArrayInput(['feed' => (string) $feed->id]);
        $input->setStream($stream);
        $input->setInteractive($interactive);
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL);
        $command = $this->app->make(FeedUpdate::class);
        $command->setLaravel($this->app);

        return [$command->run($input, $output), $output->fetch()];
    }

    private function feed(string $url = self::OLD_URL): Feed
    {
        return Feed::factory()
            ->for(Property::factory()->state(['name' => 'Beach flat', 'timezone' => 'Europe/Athens']))
            ->create(['url' => $url]);
    }
}
