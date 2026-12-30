<?php

namespace Tests\Feature;

use App\Conflicts\ConflictDetector;
use App\Conflicts\ConflictEmailException;
use App\Conflicts\ConflictNotifier;
use App\Jobs\SendConflictEmail;
use App\Mail\ConflictsFound;
use App\Models\Booking;
use App\Models\Conflict;
use App\Models\Feed;
use App\Models\Property;
use ArrayObject;
use Closure;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Process\Process;
use Tests\BuildsCalendars;
use Tests\TestCase;

class ConflictEmailTest extends TestCase
{
    use BuildsCalendars;
    use RefreshDatabase;

    private Property $property;

    private Feed $first;

    private Feed $second;

    private ?Process $server = null;

    private ?string $certificate = null;

    private ?string $received = null;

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

    protected function tearDown(): void
    {
        $this->server?->stop();

        foreach (array_filter([$this->certificate, $this->received]) as $file) {
            unlink($file);
        }

        parent::tearDown();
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
        $other = $this->conflictElsewhere();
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

        $this->travel(60)->minutes();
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
        // Marking bumps `updated_at`, so wait again, and past the hour: only `notified_at` may hold
        // the row back.
        $this->travel(61)->minutes();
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
        $attempts = 0;
        Event::listen(MessageSending::class, function () use (&$attempts): void {
            $attempts++;
        });

        $this->notify();

        foreach ([0, 60, 300] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->artisan('queue:work', ['--once' => true, '--sleep' => 0, '--queue' => 'conflicts'])
                ->assertSuccessful();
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

        // Each failed attempt gave the hour back, and giving the job up holds the property.
        $this->assertSame(3, $attempts);
        $this->assertSame(now()->toDateTimeString(), $this->emailedAt());
        $this->travel(59)->minutes();
        $this->notify();
        $this->assertDatabaseCount('jobs', 0);

        // Sent an hour later, once the server is back.
        $this->travel(1)->minutes();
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
        $this->assertNull($this->emailedAt());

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
        $worker = config('horizon.defaults.conflicts.timeout');
        $this->assertSame(3, $payload['maxTries']);
        $this->assertSame('60,300', $payload['backoff']);
        $this->assertSame(30, $payload['timeout']);
        $this->assertTrue($payload['failOnTimeout']);
        $this->assertLessThan($worker, $payload['timeout']);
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

    public function test_a_property_gets_no_second_email_for_an_hour(): void
    {
        $this->conflict();
        $this->travel(31)->minutes();
        $this->notify();
        $this->assertSame(now()->toDateTimeString(), $this->emailedAt());
        $second = $this->conflict(['2027-03-01', '2027-03-05'], ['2027-03-03', '2027-03-08']);
        $third = $this->conflict(['2027-04-01', '2027-04-05'], ['2027-04-03', '2027-04-08']);

        $this->travel(59)->minutes();
        $this->artisan('conflict:notify')->expectsOutput('Properties to email: 0.')->assertSuccessful();
        SendConflictEmail::dispatchSync($this->property->id);

        $this->assertCount(1, $this->sent());
        $this->assertNull($second->fresh()->notified_at);
        $this->assertNull($third->fresh()->notified_at);

        $this->travel(1)->minutes();
        $this->notify();

        $this->assertCount(2, $this->sent());
        $this->assertSame(4, substr_count($this->sent()[1]->getTextBody(), ': check-in '));
        $this->assertNotNull($second->fresh()->notified_at);
        $this->assertNotNull($third->fresh()->notified_at);
    }

    public function test_one_property_s_hour_does_not_limit_another(): void
    {
        $this->property->forceFill(['conflicts_emailed_at' => now()->addMinutes(31)])->save();
        $this->conflict();
        $other = $this->conflictElsewhere();
        $this->travel(31)->minutes();

        $this->notify();

        $this->assertCount(1, $this->sent());
        $this->assertNotNull($other->fresh()->notified_at);
    }

    public function test_the_hour_is_taken_before_sending_so_a_second_run_sends_nothing(): void
    {
        $this->conflict();
        $this->travel(31)->minutes();
        $claimed = [];
        Event::listen(MessageSending::class, function () use (&$claimed): void {
            $claimed[] = $this->emailedAt();

            // Stands in for a second worker. Once only, or a failure here would not end.
            if (count($claimed) === 1) {
                app(ConflictNotifier::class)->notify($this->property->id);
            }
        });

        app(ConflictNotifier::class)->notify($this->property->id);

        $this->assertSame([now()->toDateTimeString()], $claimed);
        $this->assertCount(1, $this->sent());
    }

    public function test_a_send_that_throws_does_not_use_the_hour(): void
    {
        $conflict = $this->conflict();
        $this->travel(31)->minutes();
        $this->breakTheMailServer();

        try {
            app(ConflictNotifier::class)->notify($this->property->id);
            $this->fail('The send should have thrown.');
        } catch (RuntimeException) {
            $this->assertNull($this->emailedAt());
        }

        config(['mail.default' => 'array']);
        app(ConflictNotifier::class)->notify($this->property->id);

        $this->assertCount(1, $this->sent());
        $this->assertNotNull($conflict->fresh()->notified_at);
    }

    public function test_no_hour_is_taken_for_an_address_that_has_just_been_replaced(): void
    {
        $this->conflict();
        $this->travel(31)->minutes();
        // Replaced right after the property was read, before the hour is taken.
        Property::retrieved(function (): void {
            DB::table('properties')->where('id', $this->property->id)->update(['email' => 'new@example.com']);
        });

        app(ConflictNotifier::class)->notify($this->property->id);

        $this->assertCount(0, $this->sent());
        $this->assertNull($this->emailedAt());
    }

    public function test_a_failed_send_does_not_give_back_an_hour_taken_since(): void
    {
        $this->conflict();
        $this->travel(31)->minutes();
        Event::listen(MessageSending::class, function (): void {
            $this->travel(1)->seconds();
            $this->property->forceFill(['conflicts_emailed_at' => now()])->save();

            throw new RuntimeException('The send failed.');
        });

        try {
            app(ConflictNotifier::class)->notify($this->property->id);
            $this->fail('The send should have thrown.');
        } catch (RuntimeException) {
            $this->assertSame(now()->toDateTimeString(), $this->emailedAt());
        }
    }

    public function test_an_hour_that_nothing_gave_back_stays_taken(): void
    {
        // What a worker killed during a send leaves behind.
        $conflict = $this->conflict();
        $this->travel(31)->minutes();
        $this->property->forceFill(['conflicts_emailed_at' => now()])->save();

        $this->travel(59)->minutes();
        SendConflictEmail::dispatchSync($this->property->id);

        $this->assertCount(0, $this->sent());
        $this->assertNull($conflict->fresh()->notified_at);

        $this->travel(1)->minutes();
        $this->notify();

        $this->assertCount(1, $this->sent());
    }

    public function test_nothing_to_say_does_not_use_the_hour(): void
    {
        SendConflictEmail::dispatchSync($this->property->id);

        $this->assertNull($this->emailedAt());
    }

    public function test_a_send_that_could_not_be_recorded_keeps_the_hour(): void
    {
        $conflict = $this->conflict();
        $this->travel(31)->minutes();
        $update = 'update '.DB::getQueryGrammar()->wrapTable('conflicts');
        DB::beforeExecuting(function (string $query) use ($update): void {
            if (str_starts_with($query, $update)) {
                throw new RuntimeException('The database went away.');
            }
        });

        try {
            app(ConflictNotifier::class)->notify($this->property->id);
            $this->fail('Recording the send should have thrown.');
        } catch (RuntimeException) {
            $this->assertSame(now()->toDateTimeString(), $this->emailedAt());
        }

        app(ConflictNotifier::class)->notify($this->property->id);

        $this->assertCount(1, $this->sent());
        $this->assertNull($conflict->fresh()->notified_at);
    }

    public function test_an_hour_that_cannot_be_written_leaks_neither_address_nor_content(): void
    {
        $this->conflict();
        $this->travel(31)->minutes();
        $this->breakTheMailServer();
        config(['queue.default' => 'database']);
        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event;
        });
        $update = 'update '.DB::getQueryGrammar()->wrapTable('properties');
        $updates = 0;
        DB::beforeExecuting(function (string $query) use ($update, &$updates): void {
            // Two attempts take the hour and give it back; the third cannot, and nor can `failed()`.
            if (str_starts_with($query, $update) && ++$updates >= 6) {
                throw new RuntimeException('host@example.com check-in');
            }
        });

        $this->notify();

        foreach ([0, 60, 300] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->artisan('queue:work', ['--once' => true, '--sleep' => 0, '--queue' => 'conflicts'])
                ->assertSuccessful();
        }

        $this->assertSame(7, $updates);
        $everything = var_export(DB::table('failed_jobs')->sole(), true);

        foreach ($logged as $event) {
            $context = $event->context;
            $context['exception'] = (string) ($context['exception'] ?? '');
            $everything .= $event->message.var_export($context, true);
        }

        $this->assertStringContainsString('Releasing the conflict email hour failed.', $everything);
        $this->assertStringContainsString('Holding conflict emails for an hour failed.', $everything);
        $this->assertStringNotContainsString('host@example.com', $everything);
        $this->assertStringNotContainsString('check-in', $everything);
    }

    #[DataProvider('openConflictCounts')]
    public function test_says_there_may_be_more_at_the_cap_on_open_conflicts(int $open, bool $says): void
    {
        $this->openConflicts($open);
        // Neither may be counted: a resolved conflict, and one of another property.
        $this->conflict()->update(['resolved_at' => now()]);
        $this->conflictElsewhere();
        $this->travel(31)->minutes();

        SendConflictEmail::dispatchSync($this->property->id);

        $body = $this->sent()[0]->getTextBody();
        $this->assertSame($says, str_contains($body, 'There may be more double bookings that are not listed.'));
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function openConflictCounts(): array
    {
        return ['below the cap' => [999, false], 'at the cap' => [1000, true]];
    }

    public function test_says_once_that_new_double_bookings_are_not_checked(): void
    {
        $this->pauseChecks();

        $this->notify();

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame("Double bookings not checked: Ann's flat", $sent[0]->getSubject());
        $this->assertSame(
            "New double bookings at Ann's flat are not being checked, because it has more than 10,000 "
            ."upcoming bookings.\nChecking starts again at the first calendar sync that finds 10,000 or fewer.",
            trim(str_replace("\r\n", "\n", $sent[0]->getTextBody())),
        );
        $this->assertNotNull($this->property->fresh()->checks_paused_notified_at);
        $this->assertSame(now()->toDateTimeString(), $this->emailedAt());

        $this->travel(2)->hours();
        $this->artisan('conflict:notify')->expectsOutput('Properties to email: 0.')->assertSuccessful();
        SendConflictEmail::dispatchSync($this->property->id);

        $this->assertCount(1, $this->sent());
    }

    public function test_the_notice_goes_in_the_same_email_as_waiting_conflicts(): void
    {
        $this->pauseChecks();
        $this->conflict();
        $this->travel(31)->minutes();

        $this->notify();

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame("Double booking: Ann's flat", $sent[0]->getSubject());
        $body = str_replace("\r\n", "\n", $sent[0]->getTextBody());
        $this->assertStringContainsString("These stays at Ann's flat overlap:\n", $body);
        $this->assertStringContainsString(
            "feed:list shows.\n\nNew double bookings at Ann's flat are not being checked",
            $body,
        );
        $this->assertNotNull($this->property->fresh()->checks_paused_notified_at);
    }

    public function test_a_notice_alone_says_nothing_about_more_conflicts(): void
    {
        $this->openConflicts(1000);
        Conflict::query()->update(['notified_at' => now()]);
        $this->pauseChecks();

        $this->notify();

        $body = $this->sent()[0]->getTextBody();
        $this->assertStringContainsString('are not being checked', $body);
        $this->assertStringNotContainsString('may be more', $body);
        $this->assertStringNotContainsString('overlap', $body);
    }

    public function test_no_notice_for_a_property_back_under_the_limit(): void
    {
        $this->property->forceFill(['checks_paused_at' => now()])->save();

        $this->notify();

        $this->assertCount(0, $this->sent());
        $this->assertNull($this->emailedAt());
        $this->assertNull($this->property->fresh()->checks_paused_notified_at);
    }

    public function test_the_notice_waits_for_the_hour(): void
    {
        $this->pauseChecks();
        $this->property->forceFill(['conflicts_emailed_at' => now()])->save();

        $this->travel(59)->minutes();
        SendConflictEmail::dispatchSync($this->property->id);
        $this->assertCount(0, $this->sent());

        $this->travel(1)->minutes();
        $this->notify();
        $this->assertCount(1, $this->sent());
    }

    public function test_the_notice_waits_for_an_address(): void
    {
        $this->property->update(['email' => null]);
        $this->pauseChecks();
        $this->notify();
        $this->assertCount(0, $this->sent());

        $this->property->update(['email' => 'new@example.com']);
        $this->notify();

        $this->assertSame('new@example.com', $this->sent()[0]->getTo()[0]->getAddress());
    }

    public function test_a_notice_that_could_not_be_sent_stays_untold(): void
    {
        $this->pauseChecks();
        $this->breakTheMailServer();

        try {
            app(ConflictNotifier::class)->notify($this->property->id);
            $this->fail('The send should have thrown.');
        } catch (RuntimeException) {
            $this->assertNull($this->property->fresh()->checks_paused_notified_at);
        }
    }

    #[DataProvider('changesWhileSending')]
    public function test_a_notice_overtaken_while_sending_stays_untold(string $column): void
    {
        $this->pauseChecks();
        Event::listen(MessageSending::class, function () use ($column): void {
            $this->travel(1)->seconds();
            $this->property->forceFill([
                $column => $column === 'email' ? 'new@example.com' : now(),
            ])->save();
        });

        $this->notify();

        $this->assertCount(1, $this->sent());
        $this->assertNull($this->property->fresh()->checks_paused_notified_at);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function changesWhileSending(): array
    {
        return ['the address changed' => ['email'], 'a new pause began' => ['checks_paused_at']];
    }

    public function test_a_name_adds_no_header_to_a_notice(): void
    {
        $this->property->update(['name' => "Flat\r\nBcc: other@example.com"]);
        $this->pauseChecks();

        $this->notify();

        $email = $this->sent()[0];
        $this->assertSame('Double bookings not checked: Flat Bcc: other@example.com', $email->getSubject());
        $this->assertSame([], $email->getBcc());
        $this->assertDoesNotMatchRegularExpression('/^Bcc:/mi', $email->toString());
    }

    public function test_a_server_that_is_not_local_and_offers_no_tls_is_sent_nothing_but_the_greeting(): void
    {
        $this->useStubServer('plain', '127.1');
        $conflict = $this->conflict();
        $this->travel(31)->minutes();

        $this->assertSendFails();

        $this->assertSame(['EHLO'], $this->commandsReceived());
        $this->assertNull($conflict->fresh()->notified_at);
        $this->assertNull($this->emailedAt());
    }

    public function test_a_server_that_is_not_local_and_rejects_ehlo_gets_no_helo(): void
    {
        $this->useStubServer('reject-ehlo', '127.1');
        $this->conflict();
        $this->travel(31)->minutes();

        $this->assertSendFails();

        $this->assertSame(['EHLO'], $this->commandsReceived());
    }

    #[DataProvider('badCertificates')]
    public function test_a_certificate_that_cannot_be_checked_stops_the_send(
        string $mode,
        string $name,
        bool $trusted,
    ): void {
        $logged = $this->recordLogs();
        $this->useStubServer($mode, 'LOCALHOST', $name);

        if ($trusted) {
            $this->trustTheStubCertificate();
        }

        $conflict = $this->conflict();
        $this->travel(31)->minutes();

        // Through the job, to see what it logs.
        try {
            $this->notify();
            $this->fail('The email was sent.');
        } catch (ConflictEmailException) {
            $this->server->wait();
        }

        $this->assertSame($mode === 'starttls' ? ['EHLO', 'STARTTLS'] : [], $this->commandsReceived());
        $this->assertNull($conflict->fresh()->notified_at);
        $this->assertNotEmpty($logged);
        $log = json_encode($logged->getArrayCopy());
        $this->assertStringNotContainsStringIgnoringCase('localhost', $log);
        $this->assertStringNotContainsString('fake-password', $log);
        $this->assertStringNotContainsString('host@example.com', $log);
    }

    /**
     * @return array<string, array{string, string, bool}> mode, certificate name, whether it is trusted
     */
    public static function badCertificates(): array
    {
        return [
            'untrusted after STARTTLS' => ['starttls', 'localhost', false],
            'wrong name after STARTTLS' => ['starttls', 'wrong.example.test', true],
            'untrusted with implicit TLS' => ['implicit', 'localhost', false],
            'wrong name with implicit TLS' => ['implicit', 'wrong.example.test', true],
        ];
    }

    #[DataProvider('tlsModes')]
    public function test_sends_over_tls_to_a_server_with_a_valid_certificate(string $mode, array $before): void
    {
        $this->useStubServer($mode, 'LOCALHOST');
        $this->trustTheStubCertificate();
        $conflict = $this->conflict();
        $this->travel(31)->minutes();

        $this->notify();

        $lines = $this->linesReceived();
        $this->assertSame($before, array_values(array_filter(
            $this->commandsReceived(),
            fn (string $command): bool => $command !== 'tls>',
        )));
        $this->assertContains('tls> RCPT TO:<host@example.com>', $lines);
        $this->assertContains('tls> DATA', $lines);
        $this->assertNotNull($conflict->fresh()->notified_at);
    }

    /**
     * @return array<string, array{string, list<string>}> mode and the commands sent in the clear
     */
    public static function tlsModes(): array
    {
        return [
            'STARTTLS' => ['starttls', ['EHLO', 'STARTTLS']],
            'implicit TLS' => ['implicit', []],
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('localServerSettings')]
    public function test_a_local_server_without_tls_is_sent_the_email(array $settings): void
    {
        $this->useStubServer('plain', '127.0.0.1', settings: $settings);
        $conflict = $this->conflict();
        $this->travel(31)->minutes();

        $this->notify();

        $this->assertContains('RCPT TO:<host@example.com>', $this->linesReceived());
        $this->assertNotNull($conflict->fresh()->notified_at);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function localServerSettings(): array
    {
        return [
            'default' => [[]],
            'certificate checks off' => [['verify_peer' => false]],
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('serversWithCertificateChecksOff')]
    public function test_sends_nothing_with_certificate_checks_off_for_a_server_that_is_not_local(array $settings): void
    {
        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = [$event->level, $event->message, $event->context];
        });
        $this->useStubServer('plain', '127.1', settings: $settings);
        $conflict = $this->conflict();
        $this->travel(31)->minutes();

        $this->notify();

        $this->assertSame([[
            'warning',
            'Conflict emails are not sent with certificate checks off for a mail server that is not local.',
            ['property_id' => $this->property->id],
        ]], $logged);
        $this->assertNull($conflict->fresh()->notified_at);
        $this->assertNull($this->emailedAt());
        $this->assertSame([], $this->linesReceived());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function serversWithCertificateChecksOff(): array
    {
        return [
            'setting' => [['verify_peer' => false]],
            'implicit TLS on 465' => [['port' => 465, 'verify_peer' => false]],
            'URL' => [['url' => 'smtp://mail.example.test:587?verify_peer=0']],
            'host replaced by the URL' => [['url' => 'smtp://mailpit:1025?host=mail.example.test&verify_peer=0']],
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('serversByWhetherTlsIsRequired')]
    public function test_requires_tls_unless_the_server_is_local(
        array $settings,
        bool $required,
        string $environment = 'testing',
    ): void {
        $this->app['env'] = $environment;
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => 'mail.example.test', 'port' => 587, ...$settings],
        ]);
        // Stops the send before a connection is made.
        Event::listen(MessageSending::class, fn (): bool => false);
        $this->conflict();
        $this->travel(31)->minutes();

        $this->notify();

        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(EsmtpTransport::class, $transport);
        $this->assertSame($required, $transport->isTlsRequired());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool, 2?: string}>
     */
    public static function serversByWhetherTlsIsRequired(): array
    {
        return [
            'port 587' => [[], true],
            'port 25' => [['port' => 25], true],
            'port 465' => [['port' => 465], true],
            'turned off by the URL' => [['url' => 'smtp://mail.example.test:587?require_tls=false'], true],
            'STARTTLS turned off by the URL' => [['url' => 'smtp://mail.example.test:587?auto_tls=0'], true],
            'mailpit host replaced by the URL' => [['url' => 'smtp://mailpit:1025?host=mail.example.test'], true],
            'local host replaced by the URL' => [
                ['host' => '127.0.0.1', 'url' => 'smtp://mail.example.test:587'],
                true,
            ],
            'private address' => [['host' => '192.168.1.10'], true],
            'other loopback address' => [['host' => '127.0.0.2'], true],
            'local name in another letter case' => [['host' => 'LOCALHOST'], true],
            'mailpit in production' => [['host' => 'mailpit'], true, 'production'],
            'mailpit in staging' => [['host' => 'mailpit'], true, 'staging'],
            'mailpit in testing' => [['host' => 'mailpit', 'port' => 1025], false],
            'mailpit in local' => [['host' => 'mailpit', 'port' => 1025], false, 'local'],
            '127.0.0.1' => [['host' => '127.0.0.1'], false, 'production'],
            'localhost' => [['host' => 'localhost'], false, 'production'],
            'IPv6 loopback' => [['host' => '[::1]'], false, 'production'],
            'local with certificate checks off' => [['host' => '127.0.0.1', 'verify_peer' => false], false],
        ];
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
     * Starts `tests/Fixtures/mail/smtp-server.php` and makes it the whole `smtp` mailer.
     *
     * @param  array<string, mixed>  $settings
     */
    private function useStubServer(
        string $mode,
        string $host,
        string $certificateName = 'localhost',
        array $settings = [],
    ): void {
        $this->certificate = tempnam(sys_get_temp_dir(), 'smtp-certificate-');
        $this->received = tempnam(sys_get_temp_dir(), 'smtp-received-');
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $request = openssl_csr_new(['commonName' => $certificateName], $key);
        openssl_x509_export(openssl_csr_sign($request, null, $key, days: 2), $certificate);
        openssl_pkey_export($key, $privateKey);
        file_put_contents($this->certificate, $certificate.$privateKey);

        $this->server = new Process(
            [PHP_BINARY, base_path('tests/Fixtures/mail/smtp-server.php'), $mode, $this->received, $this->certificate],
            timeout: 30,
        );
        $this->server->start();
        $this->server->waitUntil(fn (string $type, string $output): bool => str_contains($output, "\n"));

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'scheme' => $mode === 'implicit' ? 'smtps' : 'smtp',
                'host' => $host,
                'port' => (int) $this->server->getOutput(),
                'username' => 'fake-user',
                'password' => 'fake-password',
                'timeout' => 5,
                ...$settings,
            ],
        ]);
    }

    private function trustTheStubCertificate(): void
    {
        $stream = Mail::mailer()->getSymfonyTransport()->getStream();
        $stream->setStreamOptions(array_replace_recursive(
            $stream->getStreamOptions(),
            ['ssl' => ['cafile' => $this->certificate]],
        ));
    }

    /**
     * Calls the notifier itself, because a job that is given up holds the hour.
     */
    private function assertSendFails(): void
    {
        try {
            app(ConflictNotifier::class)->notify($this->property->id);
            $this->fail('The email was sent.');
        } catch (TransportExceptionInterface) {
            // The stub server ends when the connection is closed, so its log is then complete.
            $this->server->wait();
        }
    }

    /**
     * @return list<string>
     */
    private function linesReceived(): array
    {
        return file($this->received, FILE_IGNORE_NEW_LINES);
    }

    /**
     * @return list<string> the first word of each line
     */
    private function commandsReceived(): array
    {
        return array_map(fn (string $line): string => strtok($line, ' '), $this->linesReceived());
    }

    /**
     * @return ArrayObject<int, array{string, array<string, mixed>}>
     */
    private function recordLogs(): ArrayObject
    {
        $logged = new ArrayObject([]);
        Event::listen(function (MessageLogged $event) use ($logged): void {
            $logged[] = [$event->message, $event->context];
        });

        return $logged;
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

    /**
     * A conflict of another property. Its dates are fixed, because the factory's follow the real
     * clock and could have ended by the time this class travels to.
     */
    private function conflictElsewhere(): Conflict
    {
        $booking = Booking::factory()->create(['starts_on' => '2027-02-01', 'ends_on' => '2027-02-05']);

        return Conflict::factory()->create(['booking_a_id' => $booking->id]);
    }

    private function emailedAt(): ?string
    {
        return DB::table('properties')->where('id', $this->property->id)->value('conflicts_emailed_at');
    }

    /**
     * Puts the property over the upcoming booking limit and marks it, as detection does. The stays
     * have the same dates in one feed, so none of them conflict.
     */
    private function pauseChecks(): void
    {
        $this->insertBookings(Feed::factory()->for($this->property)->create(), 10001);
        $this->property->forceFill(['checks_paused_at' => now()])->save();
    }

    /**
     * One long stay overlapping that many others, each pair recorded as a conflict.
     */
    private function openConflicts(int $count): void
    {
        $long = $this->booking($this->first, '2027-02-01', '2027-06-01');
        $this->insertBookings($this->second, $count);

        $rows = Booking::query()->where('feed_id', $this->second->id)->pluck('id')
            ->map(fn (int $id): array => [
                'booking_a_id' => $long->id,
                'booking_b_id' => $id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        foreach ($rows->chunk(500) as $chunk) {
            Conflict::query()->insert($chunk->all());
        }
    }

    private function insertBookings(Feed $feed, int $count): void
    {
        $rows = [];

        for ($index = 0; $index < $count; $index++) {
            $rows[] = [
                'feed_id' => $feed->id,
                'uid' => "{$index}@example.test",
                'starts_on' => '2027-03-01',
                'ends_on' => '2027-03-02',
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            Booking::query()->insert($chunk);
        }
    }

    public function test_calendars_that_change_their_event_ids_are_emailed_about_once(): void
    {
        $download = 0;
        $this->fakeCalendars(function () use (&$download): string {
            return 'download-'.++$download;
        });
        $this->syncAndNotify();
        $this->travel(15)->minutes();
        $this->syncAndNotify();
        $this->assertCount(0, $this->sent());

        $this->travel(15)->minutes();
        $this->syncAndNotify();
        $this->assertCount(1, $this->sent());

        // Past the hour between emails, several times over.
        for ($sync = 0; $sync < 12; $sync++) {
            $this->travel(15)->minutes();
            $this->syncAndNotify();
        }

        $this->assertCount(1, $this->sent());
        // Each sync replaced both bookings.
        $this->assertDatabaseCount('bookings', 30);
        $this->assertSame(1, Conflict::query()->whereNull('resolved_at')->count());
    }

    public function test_event_ids_that_alternate_are_not_emailed_about_again(): void
    {
        $uid = 'x';
        $this->fakeCalendars(function () use (&$uid): string {
            return $uid;
        });
        $this->syncAndNotify();
        $this->travel(31)->minutes();
        $this->notify();
        $this->assertCount(1, $this->sent());

        foreach (['y', 'x'] as $uid) {
            $this->travel(61)->minutes();
            $this->syncAndNotify();
            $this->travel(61)->minutes();
            $this->notify();
        }

        $this->assertCount(1, $this->sent());
    }

    public function test_a_new_link_with_new_event_ids_is_not_emailed_about_again(): void
    {
        $uid = 'before';
        $this->fakeCalendars(function () use (&$uid): string {
            return $uid;
        });
        $this->syncAndNotify();
        $this->travel(31)->minutes();
        $this->notify();
        $this->assertCount(1, $this->sent());

        $this->artisan('feed:update', ['feed' => (string) $this->first->id])
            ->expectsQuestion('Feed URL', 'https://calendar.example.test/new-link.ics')
            ->assertSuccessful();
        $uid = 'after';
        $this->travel(61)->minutes();
        $this->syncAndNotify();
        $this->travel(61)->minutes();
        $this->notify();

        $this->assertCount(1, $this->sent());
        $this->assertDatabaseCount('bookings', 4);
    }

    private function notify(): void
    {
        $this->artisan('conflict:notify')->assertSuccessful();
    }

    /**
     * Every download of either calendar holds one stay, overlapping the other's.
     *
     * @param  Closure(): string  $uid  asked on each download
     */
    private function fakeCalendars(Closure $uid): void
    {
        $second = $this->second->url;

        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => Http::response(self::calendar($request->url() === $second
            ? self::stay($uid(), '20270203', '20270208')
            : self::stay($uid(), '20270201', '20270205'))));
    }

    /**
     * Syncs every feed, which detects conflicts, and then does what the scheduler asks.
     */
    private function syncAndNotify(): void
    {
        $this->artisan('feed:sync')->assertSuccessful();
        $this->notify();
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
