<?php

namespace Tests\Feature;

use App\Conflicts\ConflictDetector;
use App\Conflicts\ConflictEmailException;
use App\Jobs\SendConflictEmail;
use App\Mail\ConflictsFound;
use App\Models\Booking;
use App\Models\Conflict;
use App\Models\Feed;
use App\Models\Property;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class ConflictEmailTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    private Feed $first;

    private Feed $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-10 12:00:00');
        $this->property = Property::factory()->create([
            'name' => "Ann's flat",
            'timezone' => 'Europe/Athens',
            'email' => 'host@example.com',
        ]);
        $this->first = Feed::factory()->for($this->property)->create();
        $this->second = Feed::factory()->for($this->property)->create();
    }

    public function test_sends_one_email_with_labelled_dates_earliest_night_first(): void
    {
        // Stored latest first, and the second calendar's stay first, so neither ID order is used.
        $this->conflict(['2027-03-01', '2027-03-05'], ['2027-03-03', '2027-03-08']);
        $this->conflict(['2027-02-03', '2027-02-08'], ['2027-02-01', '2027-02-05'], reversed: true);
        $this->travel(31)->minutes();

        $this->notify();

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('host@example.com', $sent[0]->getTo()[0]->getAddress());
        $this->assertSame("Double booking: Ann's flat", $sent[0]->getSubject());
        $body = str_replace("\r\n", "\n", $sent[0]->getTextBody());
        $this->assertStringContainsString("These stays at Ann's flat overlap:\n", $body);
        $this->assertStringContainsString(
            "Calendar {$this->first->id}: check-in 2027-02-03, check-out 2027-02-08\n"
            ."Calendar {$this->second->id}: check-in 2027-02-01, check-out 2027-02-05\n"
            ."\n"
            ."Calendar {$this->first->id}: check-in 2027-03-01, check-out 2027-03-05\n"
            ."Calendar {$this->second->id}: check-in 2027-03-03, check-out 2027-03-08\n",
            $body,
        );
        $this->assertStringNotContainsString('more', $body);
        $this->assertNull($sent[0]->getHtmlBody());
        $this->assertSame(2, Conflict::query()->whereNotNull('notified_at')->count());
    }

    public function test_lists_fifty_and_summarises_the_rest_per_pair_of_calendars(): void
    {
        $third = Feed::factory()->for($this->property)->create();
        $long = $this->booking($this->first, '2027-02-01', '2027-06-01');

        // 53 nights against the second calendar, then 2 against the third.
        foreach (range(0, 54) as $night) {
            $day = now()->setDate(2027, 2, 2)->addDays($night);
            $other = $this->booking(
                $night < 53 ? $this->second : $third,
                $day->toDateString(),
                $day->copy()->addDay()->toDateString(),
            );
            Conflict::factory()->create(['booking_a_id' => $long->id, 'booking_b_id' => $other->id]);
        }

        $this->travel(31)->minutes();

        $this->notify();

        $body = $this->sent()[0]->getTextBody();
        $this->assertSame(100, substr_count($body, ': check-in '));
        // The 50th night is listed, the 51st is not.
        $this->assertStringContainsString('check-in 2027-03-23', $body);
        $this->assertStringNotContainsString('check-in 2027-03-24', $body);
        $this->assertStringContainsString('5 more not listed above:', $body);
        $this->assertStringContainsString(
            "Calendar {$this->first->id} and calendar {$this->second->id}: 3 more, "
            .'overlapping nights from 2027-03-24 to 2027-03-26',
            $body,
        );
        $this->assertStringContainsString(
            "Calendar {$this->first->id} and calendar {$third->id}: 2 more, "
            .'overlapping nights from 2027-03-27 to 2027-03-28',
            $body,
        );
        $this->assertSame(55, Conflict::query()->whereNotNull('notified_at')->count());
    }

    public function test_no_feed_text_reaches_the_email_and_a_name_adds_no_header(): void
    {
        $this->property->update(['name' => "Flat\r\nBcc: other@example.com"]);
        $conflict = $this->conflict();
        $conflict->bookingA->update(['uid' => "uid-marker\r\nBcc: uid@example.com"]);
        $this->travel(31)->minutes();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->notify();

        $email = $this->sent()[0];
        $this->assertSame('Double booking: Flat Bcc: other@example.com', $email->getSubject());
        $this->assertSame([], $email->getBcc());
        $raw = $email->toString();
        $this->assertDoesNotMatchRegularExpression('/^Bcc:/mi', $raw);
        $this->assertStringNotContainsString('uid-marker', $raw);
        $this->assertStringNotContainsString('calendar.example.test', $raw);
        $this->assertStringNotContainsString('uid', implode(' ', $queries));
        $this->assertStringNotContainsString('url', implode(' ', $queries));
    }

    public function test_each_property_gets_its_own_email(): void
    {
        $this->conflict();
        $other = Conflict::factory()->create();
        $other->bookingA->feed->property->update(['name' => 'Other place', 'email' => 'other@example.com']);
        $this->travel(31)->minutes();

        $this->notify();

        $subjects = [];

        foreach ($this->sent() as $email) {
            $subjects[$email->getTo()[0]->getAddress()] = $email->getSubject();
            $this->assertSame(2, substr_count($email->getTextBody(), ': check-in '));
        }

        $this->assertSame(
            ['host@example.com' => "Double booking: Ann's flat", 'other@example.com' => 'Double booking: Other place'],
            $subjects,
        );
    }

    public function test_a_young_conflict_is_left_out_until_it_is_old_enough(): void
    {
        Mail::fake();
        $old = $this->conflict(['2027-02-01', '2027-02-05'], ['2027-02-03', '2027-02-08']);
        $this->travel(20)->minutes();
        $young = $this->conflict(['2027-03-01', '2027-03-05'], ['2027-03-03', '2027-03-08']);
        $this->travel(10)->minutes();

        $this->notify();

        Mail::assertSent(ConflictsFound::class, fn (ConflictsFound $mail): bool => count($mail->listed) === 1
            && $mail->summaries === []);
        $this->assertNotNull($old->fresh()->notified_at);
        $this->assertNull($young->fresh()->notified_at);

        $this->travel(20)->minutes();
        $this->notify();

        Mail::assertSentCount(2);
        $this->assertNotNull($young->fresh()->notified_at);
    }

    public function test_sends_nothing_again(): void
    {
        Mail::fake();
        $this->conflict();
        $this->travel(31)->minutes();

        $this->notify();
        // Marking bumps `updated_at`, so wait again: only `notified_at` may hold the row back.
        $this->travel(31)->minutes();
        $this->notify();
        SendConflictEmail::dispatchSync($this->property->id);

        Mail::assertSentCount(1);
    }

    public function test_emails_a_reopened_conflict_again_after_the_waiting_period(): void
    {
        Mail::fake();
        $booking = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->booking($this->second, '2027-02-03', '2027-02-08');
        $detector = app(ConflictDetector::class);
        $detector->detect($this->property->id);
        $this->travel(31)->minutes();
        $this->notify();
        $booking->update(['cancelled_at' => now()]);
        $detector->detect($this->property->id);
        $booking->update(['cancelled_at' => null]);
        $this->travel(1)->hours();
        $detector->detect($this->property->id);

        $this->travel(29)->minutes();
        $this->notify();
        Mail::assertSentCount(1);
        $this->travel(1)->minutes();
        $this->notify();
        Mail::assertSentCount(2);
    }

    public function test_a_property_without_an_address_is_sent_nothing_until_it_has_one(): void
    {
        Mail::fake();
        $this->property->update(['email' => null]);
        $conflict = $this->conflict();
        $this->travel(31)->minutes();

        $this->notify();
        SendConflictEmail::dispatchSync($this->property->id);

        Mail::assertNothingSent();
        $this->assertNull($conflict->fresh()->notified_at);

        $this->artisan('property:email', ['property' => (string) $this->property->id, 'email' => 'new@example.com'])
            ->assertSuccessful();
        $this->notify();

        Mail::assertSent(ConflictsFound::class, fn (ConflictsFound $mail): bool => $mail->hasTo('new@example.com'));
    }

    #[DataProvider('outOfDate')]
    public function test_does_not_email_a_conflict_that_no_longer_holds(string $change): void
    {
        Mail::fake();
        $conflict = $this->conflict(['2027-01-11', '2027-01-15'], ['2027-01-13', '2027-01-18']);
        $this->travel(31)->minutes();

        match ($change) {
            // Without touching `updated_at`, or the waiting period alone would hold the row back.
            'resolved' => DB::table('conflicts')->where('id', $conflict->id)->update(['resolved_at' => now()]),
            'ended' => $this->travelTo('2027-01-15 12:00:00'),
            // Already the 15th in Auckland, still the 14th in UTC.
            'ended in the property timezone' => $this->property->update(['timezone' => 'Pacific/Auckland'])
                && $this->travelTo('2027-01-14 12:00:00'),
            'cancelled' => $conflict->bookingB->update(['cancelled_at' => now()]),
            'moved apart' => $conflict->bookingB->update(['starts_on' => '2027-01-15']),
            'made identical' => $conflict->bookingB->update(['starts_on' => '2027-01-11', 'ends_on' => '2027-01-15']),
            'same calendar' => $conflict->bookingB->forceFill(['feed_id' => $this->first->id])->save(),
        };
        $this->notify();
        SendConflictEmail::dispatchSync($this->property->id);

        Mail::assertNothingSent();
        $this->assertNull($conflict->fresh()->notified_at);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function outOfDate(): array
    {
        return [
            'resolved' => ['resolved'],
            'ended' => ['ended'],
            'ended in the property timezone' => ['ended in the property timezone'],
            'cancelled' => ['cancelled'],
            'moved apart' => ['moved apart'],
            'made identical' => ['made identical'],
            'same calendar' => ['same calendar'],
        ];
    }

    public function test_a_pair_reopened_while_sending_stays_unsent(): void
    {
        $reopened = $this->conflict(['2027-02-01', '2027-02-05'], ['2027-02-03', '2027-02-08']);
        $other = $this->conflict(['2027-03-01', '2027-03-05'], ['2027-03-03', '2027-03-08']);
        $this->travel(31)->minutes();
        // What resolving and re-opening leaves behind: a newer `updated_at`.
        Event::listen(MessageSending::class, function () use ($reopened): void {
            $this->travel(5)->seconds();
            $reopened->touch();
        });

        $this->notify();

        $this->assertNull($reopened->fresh()->notified_at);
        $this->assertNotNull($other->fresh()->notified_at);
    }

    public function test_an_address_changed_while_sending_leaves_the_conflicts_unsent(): void
    {
        $conflict = $this->conflict();
        $this->travel(31)->minutes();
        Event::listen(MessageSending::class, function (): void {
            Property::query()->whereKey($this->property->id)->update(['email' => 'new@example.com']);
        });

        $this->notify();

        $this->assertCount(1, $this->sent());
        $this->assertNull($conflict->fresh()->notified_at);
    }

    public function test_a_failed_send_stays_unsent_and_leaks_neither_address_nor_content(): void
    {
        $conflict = $this->conflict();
        $this->travel(31)->minutes();
        $this->breakTheMailServer();
        config(['queue.default' => 'database']);
        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event;
        });

        $this->notify();

        foreach ([0, 60, 300] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->artisan('queue:work', ['--once' => true, '--sleep' => 0])->assertSuccessful();
        }

        $this->assertNull($conflict->fresh()->notified_at);
        $failed = DB::table('failed_jobs')->sole();
        $this->assertStringStartsWith(ConflictEmailException::class, $failed->exception);
        $everything = var_export($failed, true);

        foreach ($logged as $event) {
            $context = $event->context;
            // The object the worker reports, printed the way the log file prints it.
            $context['exception'] = (string) ($context['exception'] ?? '');
            $everything .= $event->message.var_export($context, true);
        }

        $this->assertStringContainsString('Sending a conflict email failed.', $everything);
        $this->assertStringNotContainsString('host@example.com', $everything);
        $this->assertStringNotContainsString('check-in', $everything);

        // The next run sends it once the server is back.
        config(['mail.default' => 'array', 'queue.default' => 'sync']);
        $this->notify();

        $this->assertCount(1, $this->sent());
        $this->assertNotNull($conflict->fresh()->notified_at);
    }

    public function test_one_job_waits_per_property(): void
    {
        config(['queue.default' => 'database']);
        $this->conflict();
        Conflict::factory()->create();
        $this->travel(31)->minutes();

        $this->notify();
        $this->notify();

        $this->assertDatabaseCount('jobs', 2);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('mailersThatCanLogAddresses')]
    public function test_refuses_a_mailer_that_can_log_addresses(string $mailer, array $settings = []): void
    {
        $conflict = $this->conflict();
        $this->travel(31)->minutes();
        config([
            'mail.default' => $mailer,
            'mail.mailers.nested' => ['transport' => 'roundrobin', 'mailers' => ['array', 'failover']],
        ]);
        config($settings);
        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event;
        });
        Event::listen(MessageSending::class, fn () => $this->fail('Nothing may be sent.'));

        $this->notify();

        $this->assertNull($conflict->fresh()->notified_at);
        $this->assertCount(1, $logged);
        $this->assertSame('warning', $logged[0]->level);
        $this->assertSame(
            'Conflict emails are not sent with a log, failover or roundrobin mailer, '
            .'which can write addresses to the log. Set MAIL_MAILER.',
            $logged[0]->message,
        );
        $this->assertSame(['property_id' => $this->property->id], $logged[0]->context);

        // Sent once the mailer is changed.
        Event::forget(MessageSending::class);
        config(['mail.default' => 'array']);
        $this->notify();

        $this->assertCount(1, $this->sent());
        $this->assertNotNull($conflict->fresh()->notified_at);
    }

    /**
     * @return array<string, array{0: string, 1?: array<string, mixed>}>
     */
    public static function mailersThatCanLogAddresses(): array
    {
        return [
            'log' => ['log'],
            'failover ending in log' => ['failover'],
            'log two levels down' => ['nested'],
            'failover starting with log' => ['failover', ['mail.mailers.failover.mailers' => ['log', 'array']]],
            'transport in another letter case' => ['log', ['mail.mailers.log.transport' => 'Log']],
            'smtp with a log URL' => ['smtp', ['mail.mailers.smtp.url' => 'log://default']],
            'smtp with a log driver in the URL' => [
                'smtp',
                ['mail.mailers.smtp.url' => 'smtp://mail.example.test?driver=log'],
            ],
            'failover member with a log URL' => ['failover', [
                'mail.mailers.failover.mailers' => ['array', 'smtp'],
                'mail.mailers.smtp.url' => 'log://default',
            ]],
            'roundrobin member with a log URL' => ['roundrobin', [
                'mail.mailers.roundrobin.mailers' => ['array', 'smtp'],
                'mail.mailers.smtp.url' => 'log://default',
            ]],
            'failover without log' => ['failover', ['mail.mailers.failover.mailers' => ['array']]],
            'roundrobin without log' => ['roundrobin', ['mail.mailers.roundrobin.mailers' => ['array']]],
            'chain two levels down without log' => ['nested', ['mail.mailers.failover.mailers' => ['array']]],
            'chain transport in another letter case' => ['failover', [
                'mail.mailers.failover.transport' => 'Failover',
                'mail.mailers.failover.mailers' => ['array'],
            ]],
            'smtp turned into a failover by the URL' => [
                'smtp',
                ['mail.mailers.smtp.url' => 'smtp://mail.example.test?driver=failover&mailers[]=array'],
            ],
            'smtp turned into a roundrobin by the URL' => [
                'smtp',
                ['mail.mailers.smtp.url' => 'smtp://mail.example.test?driver=roundrobin&mailers[]=array'],
            ],
        ];
    }

    public function test_a_mail_server_with_log_in_its_name_is_not_refused(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.url' => 'smtp://log.example.test:25']);
        // Stops the send before a connection is made.
        Event::listen(MessageSending::class, fn (): bool => false);
        $conflict = $this->conflict();
        $this->travel(31)->minutes();

        $this->notify();

        $this->assertNotNull($conflict->fresh()->notified_at);
    }

    public function test_an_empty_mail_url_leaves_the_other_mail_settings_in_use(): void
    {
        $smtp = $this->sendWithMailSettings([
            'MAIL_URL' => '',
            'MAIL_HOST' => 'mail.example.test',
            'MAIL_PORT' => '1025',
        ]);

        $this->assertSame('mail.example.test', $smtp['host']);
        $this->assertSame('1025', $smtp['port']);
    }

    public function test_a_mail_url_is_used(): void
    {
        $smtp = $this->sendWithMailSettings([
            'MAIL_URL' => 'smtp://user:secret@mail.example.test:2525',
            'MAIL_HOST' => 'unused.example.test',
            'MAIL_PORT' => '1025',
        ]);

        $this->assertSame('mail.example.test', $smtp['host']);
        $this->assertSame(2525, $smtp['port']);
    }

    public function test_the_mailer_is_smtp_when_none_is_named(): void
    {
        $mail = $this->mailConfigWith(['MAIL_MAILER' => null]);

        $this->assertSame('smtp', $mail['default']);
    }

    public function test_the_job_and_the_mail_server_are_limited_below_the_worker(): void
    {
        config(['queue.default' => 'database']);

        SendConflictEmail::dispatch($this->property->id);

        $payload = json_decode(DB::table('jobs')->value('payload'), true);
        preg_match('/--timeout=(\d+)/', file_get_contents(base_path('compose.yaml')), $worker);
        $this->assertSame(3, $payload['maxTries']);
        $this->assertSame('60,300', $payload['backoff']);
        $this->assertSame(30, $payload['timeout']);
        $this->assertTrue($payload['failOnTimeout']);
        $this->assertLessThan((int) $worker[1], $payload['timeout']);
        $this->assertSame(10, config('mail.mailers.smtp.timeout'));
        $this->assertSame(90, config('queue.connections.redis.retry_after'));
        $uniqueFor = (new ReflectionClass(SendConflictEmail::class))->getAttributes(UniqueFor::class)[0];
        $this->assertSame([900], $uniqueFor->getArguments());
    }

    public function test_the_scheduler_asks_every_five_minutes(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->sole(fn ($event): bool => str_contains((string) $event->command, 'conflict:notify'));

        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(5, $event->expiresAt);
    }

    /**
     * A transport whose error quotes the recipient and the message, as an SMTP server's can.
     */
    private function breakTheMailServer(): void
    {
        Mail::extend('broken', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new RuntimeException('Rejected host@example.com: '.$message->toString());
            }

            public function __toString(): string
            {
                return 'broken';
            }
        });
        config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'broken']]);
    }

    /**
     * Sends a conflict email through the `smtp` mailer of `config/mail.php`, as read with these
     * environment variables. No connection is made.
     *
     * @param  array<string, string>  $environment
     * @return array<string, mixed> what the SMTP transport was built from
     */
    private function sendWithMailSettings(array $environment): array
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => $this->mailConfigWith($environment)['mailers']['smtp'],
        ]);
        $built = [];
        Mail::extend('smtp', function (array $config) use (&$built): ArrayTransport {
            $built = $config;

            return Mail::mailer('array')->getSymfonyTransport();
        });
        $conflict = $this->conflict();
        $this->travel(31)->minutes();

        $this->notify();

        $this->assertNotNull($conflict->fresh()->notified_at);

        return $built;
    }

    /**
     * @param  array<string, ?string>  $environment  null removes the variable
     * @return array<string, mixed>
     */
    private function mailConfigWith(array $environment): array
    {
        $before = [];

        foreach (array_keys($environment) as $name) {
            $before[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
        }

        try {
            foreach ($environment as $name => $value) {
                $this->setEnvironmentVariable($name, $value, $value, $value ?? false);
            }

            return require config_path('mail.php');
        } finally {
            foreach ($before as $name => $values) {
                $this->setEnvironmentVariable($name, ...$values);
            }
        }
    }

    private function setEnvironmentVariable(string $name, ?string $env, ?string $server, string|false $process): void
    {
        $_ENV[$name] = $env;
        $_SERVER[$name] = $server;

        if ($env === null) {
            unset($_ENV[$name]);
        }

        if ($server === null) {
            unset($_SERVER[$name]);
        }

        putenv($process === false ? $name : "{$name}={$process}");
    }

    private function notify(): void
    {
        $this->artisan('conflict:notify')->assertSuccessful();
    }

    /**
     * @return list<Email>
     */
    private function sent(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $message) => $message->getOriginalMessage())
            ->all();
    }

    /**
     * @param  array{string, string}  $first  the stay in the first calendar
     * @param  array{string, string}  $second  the stay in the second calendar
     * @param  bool  $reversed  give the second calendar's booking the lower ID
     */
    private function conflict(
        array $first = ['2027-02-01', '2027-02-05'],
        array $second = ['2027-02-03', '2027-02-08'],
        bool $reversed = false,
    ): Conflict {
        $sides = [[$this->first, $first], [$this->second, $second]];

        [$a, $b] = array_map(
            fn (array $side): Booking => $this->booking($side[0], ...$side[1]),
            $reversed ? array_reverse($sides) : $sides,
        );

        return Conflict::factory()->create(['booking_a_id' => $a->id, 'booking_b_id' => $b->id]);
    }

    private function booking(Feed $feed, string $startsOn, string $endsOn): Booking
    {
        return Booking::factory()->for($feed)->create(['starts_on' => $startsOn, 'ends_on' => $endsOn]);
    }
}
