<?php

namespace Tests\Unit\Ical;

use App\Ical\CalendarParser;
use App\Ical\FeedImportException;
use App\Ical\ParsedCalendar;
use DateTimeZone;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\BuildsCalendars;

class CalendarParserTest extends TestCase
{
    use BuildsCalendars;

    #[DataProvider('stays')]
    public function test_reads_the_first_night_and_checkout_day(
        string $lines,
        string $startsOn,
        string $endsOn,
        string $propertyTimezone = 'Europe/Athens',
    ): void {
        $calendar = $this->parse(self::calendar(self::vevent('UID:a@example.test', $lines)), $propertyTimezone);

        $this->assertSame([], $calendar->skipped);
        $this->assertSame([$startsOn, $endsOn], [$calendar->events[0]->startsOn, $calendar->events[0]->endsOn]);
        $this->assertSame(0, $calendar->unknownTimezones);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function stays(): array
    {
        $zoned = fn (string $zone): string => "DTSTART;TZID={$zone}:20270120T230000\n"
            ."DTEND;TZID={$zone}:20270122T230000";

        return [
            'date values' => [
                "DTSTART;VALUE=DATE:20270120\nDTEND;VALUE=DATE:20270123", '2027-01-20', '2027-01-23',
            ],
            'dates without VALUE' => ["DTSTART:20270120\nDTEND:20270123", '2027-01-20', '2027-01-23'],
            'UTC shifting a day' => [
                "DTSTART:20270120T120000Z\nDTEND:20270122T100000Z", '2027-01-21', '2027-01-22', 'Pacific/Auckland',
            ],
            'IANA TZID' => [$zoned('Europe/London'), '2027-01-21', '2027-01-23'],
            'Windows TZID' => [$zoned('Eastern Standard Time'), '2027-01-21', '2027-01-23'],
            'floating' => [
                "DTSTART:20270120T230000\nDTEND:20270122T230000", '2027-01-20', '2027-01-22',
            ],
            'all-day without end' => ['DTSTART;VALUE=DATE:20270120', '2027-01-20', '2027-01-21'],
            'timed without end' => ['DTSTART:20270120T150000', '2027-01-20', '2027-01-21'],
            'timed same day' => ["DTSTART:20270120T100000\nDTEND:20270120T180000", '2027-01-20', '2027-01-21'],
            'timed ending at its start' => [
                "DTSTART:20270120T100000\nDTEND:20270120T100000", '2027-01-20', '2027-01-21',
            ],
            'all-day duration' => ["DTSTART;VALUE=DATE:20270120\nDURATION:P3D", '2027-01-20', '2027-01-23'],
            'timed duration over midnight' => [
                "DTSTART:20270120T230000\nDURATION:PT26H", '2027-01-20', '2027-01-22',
            ],
            'first allowed year' => ['DTSTART;VALUE=DATE:19700101', '1970-01-01', '1970-01-02'],
            'last allowed year' => ['DTSTART;VALUE=DATE:21001230', '2100-12-30', '2100-12-31'],
            'lone EXDATE' => [
                "DTSTART;VALUE=DATE:20270120\nEXDATE;VALUE=DATE:20270120", '2027-01-20', '2027-01-21',
            ],
            'tentative and transparent' => [
                "DTSTART;VALUE=DATE:20270120\nSTATUS:TENTATIVE\nTRANSP:TRANSPARENT", '2027-01-20', '2027-01-21',
            ],
        ];
    }

    #[DataProvider('unusableDates')]
    public function test_skips_an_event_with_unusable_dates(string $lines): void
    {
        $calendar = $this->parse(self::calendar(self::vevent('UID:a@example.test', $lines)));

        $this->assertSame([], $calendar->events);
        $this->assertSame(['bad_dates' => 1], $calendar->skipped);
        $this->assertSame(['a@example.test'], $calendar->presentUids);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableDates(): array
    {
        $date = 'DTSTART;VALUE=DATE:20270120';
        $time = 'DTSTART:20270120T120000';

        return [
            'no start' => ['SUMMARY:x'],
            'all-day end equals start' => ["{$date}\nDTEND;VALUE=DATE:20270120"],
            'all-day end before start' => ["{$date}\nDTEND;VALUE=DATE:20270119"],
            'timed end before start' => ["{$time}\nDTEND:20270120T110000"],
            '30 February' => ['DTSTART;VALUE=DATE:20270230'],
            'junk' => ['DTSTART:tomorrow'],
            'hour 25' => ['DTSTART:20270120T250000'],
            'VALUE that does not match' => ['DTSTART;VALUE=DATE:20270120T120000'],
            'two starts' => ["{$date}\n{$date}"],
            'two ends' => ["{$date}\nDTEND;VALUE=DATE:20270121\nDTEND;VALUE=DATE:20270122"],
            'before 1970' => ['DTSTART;VALUE=DATE:19691231'],
            'after 2100' => ['DTSTART;VALUE=DATE:21010101'],
            'checkout after 2100' => ['DTSTART;VALUE=DATE:21001231'],
            'duration past 2100' => ["{$date}\nDURATION:P4000W"],
            'date start, timed end' => ["{$date}\nDTEND:20270121T120000"],
            'timed start, date end' => ["{$time}\nDTEND;VALUE=DATE:20270121"],
            'date start, time duration' => ["{$date}\nDURATION:PT2H"],
            'negative duration' => ["{$date}\nDURATION:-P1D"],
            'negative timed duration' => ["{$time}\nDURATION:-PT1H"],
            'huge duration' => ["{$date}\nDURATION:P999999999999999D"],
            'large duration' => ["{$date}\nDURATION:P99999999999D"],
            'huge weeks' => ["{$date}\nDURATION:P9999999999W"],
            'junk duration' => ["{$date}\nDURATION:soon"],
        ];
    }

    #[DataProvider('unknownTimezones')]
    public function test_reads_an_unknown_timezone_as_property_time(string $zone): void
    {
        $calendar = $this->parse(self::calendar(self::vevent(
            'UID:a@example.test',
            "DTSTART;TZID={$zone}:20270120T233000",
            "DTEND;TZID={$zone}:20270122T100000",
        )));

        $this->assertSame('2027-01-20', $calendar->events[0]->startsOn);
        $this->assertSame('2027-01-22', $calendar->events[0]->endsOn);
        $this->assertSame(1, $calendar->unknownTimezones);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownTimezones(): array
    {
        return [
            'unknown name' => ['Mars/Base'],
            '60 KB name' => [str_repeat('x', 60_000)],
            'NUL byte' => ["Europe/\0London"],
            'path' => ['../../etc/passwd'],
            'impossible offset' => ['GMT+9999'],
        ];
    }

    public function test_resolves_a_custom_timezone_from_its_definition(): void
    {
        $definition = "BEGIN:VTIMEZONE\nTZID:Custom\nX-LIC-LOCATION:Asia/Tokyo\nEND:VTIMEZONE";

        $calendar = $this->parse(self::calendar($definition, self::vevent(
            'UID:a@example.test',
            'DTSTART;TZID=Custom:20270121T030000',
            'DTEND;TZID=Custom:20270123T030000',
        )));

        $this->assertSame('2027-01-20', $calendar->events[0]->startsOn);
        $this->assertSame(0, $calendar->unknownTimezones);
    }

    #[DataProvider('recurrences')]
    public function test_skips_every_event_of_a_recurring_uid(string $line): void
    {
        $calendar = $this->parse(self::calendar(
            self::stay('a@example.test', '20270120', '20270122', $line),
            self::stay('a@example.test', '20270127', '20270129', 'STATUS:CANCELLED'),
        ));

        $this->assertSame([], $calendar->events);
        $this->assertSame(['recurring' => 2], $calendar->skipped);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function recurrences(): array
    {
        return [
            'RRULE' => ['RRULE:FREQ=WEEKLY'],
            'RDATE' => ['RDATE;VALUE=DATE:20270210'],
            'RECURRENCE-ID' => ['RECURRENCE-ID;VALUE=DATE:20270120'],
        ];
    }

    public function test_collapses_identical_events_and_prefers_an_active_one(): void
    {
        $cancelled = self::stay('b@example.test', '20270201', '20270203', 'STATUS:cancelled');
        $active = self::stay('b@example.test', '20270210', '20270212');

        $calendar = $this->parse(self::calendar(
            self::stay('a@example.test', '20270120', '20270122'),
            self::stay('a@example.test', '20270120', '20270122'),
            $cancelled,
            $active,
            self::stay('c@example.test', '20270301', '20270303'),
            self::stay('c@example.test', '20270301', '20270303', 'STATUS:CANCELLED'),
        ));

        $this->assertSame([], $calendar->skipped);
        $this->assertSame(
            ['2027-01-20', '2027-02-10', '2027-03-01'],
            array_column($calendar->events, 'startsOn'),
        );
    }

    #[DataProvider('conflictingDuplicates')]
    public function test_skips_a_uid_whose_active_events_disagree(string $second, string $reason): void
    {
        $calendar = $this->parse(self::calendar(self::stay('a@example.test', '20270120', '20270122'), $second));

        $this->assertSame([], $calendar->events);
        $this->assertSame([$reason => 2], $calendar->skipped);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function conflictingDuplicates(): array
    {
        return [
            'different dates' => [self::stay('a@example.test', '20270120', '20270123'), 'conflicting'],
            'one unusable' => [self::stay('a@example.test', '20270230', '20270302'), 'bad_dates'],
        ];
    }

    #[DataProvider('unidentifiableEvents')]
    public function test_skips_an_event_without_a_usable_uid(string $lines): void
    {
        $calendar = $this->parse(self::calendar(
            self::vevent($lines, 'DTSTART;VALUE=DATE:20270120'),
            self::stay('good@example.test', '20270201', '20270202'),
        ));

        $this->assertTrue($calendar->hasEventWithoutId);
        $this->assertSame(['without_id' => 1], $calendar->skipped);
        $this->assertSame(['good@example.test'], $calendar->presentUids);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unidentifiableEvents(): array
    {
        return [
            'missing' => ['SUMMARY:x'],
            'twice' => ["UID:a@example.test\nUID:a@example.test"],
            'a date' => ['UID;VALUE=DATE:20270120'],
            'empty' => ['UID:'],
            'whitespace' => ['UID:   '],
            'not UTF-8' => ["UID:\xC3\x28"],
        ];
    }

    #[DataProvider('uidLengths')]
    public function test_accepts_a_uid_of_at_most_512_bytes(string $uid, bool $isUsable): void
    {
        $calendar = $this->parse(self::calendar(self::stay($uid, '20270120', '20270122')));

        $this->assertSame($isUsable ? [$uid] : [], array_column($calendar->events, 'uid'));
        $this->assertSame($isUsable ? [] : ['long_id' => 1], $calendar->skipped);
        $this->assertFalse($calendar->hasEventWithoutId);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function uidLengths(): array
    {
        return [
            '512 bytes' => [str_repeat('a', 512), true],
            '513 bytes' => [str_repeat('a', 513), false],
            '512 bytes of multibyte text' => [str_repeat('é', 256), true],
            '514 bytes of multibyte text' => [str_repeat('é', 257), false],
        ];
    }

    #[DataProvider('writtenUids')]
    public function test_keeps_the_unescaped_uid_as_a_string(string $written, string $uid): void
    {
        $calendar = $this->parse(self::calendar(self::stay($written, '20270120', '20270122')));

        $this->assertSame([$uid], $calendar->presentUids);
        $this->assertSame($uid, $calendar->events[0]->uid);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function writtenUids(): array
    {
        return [
            'numeric' => ['12345', '12345'],
            'zero' => ['0', '0'],
            'escaped comma' => ['a\,b', 'a,b'],
            'bare comma and semicolon' => ['a,b;c', 'a,b;c'],
            'trailing space' => ['a ', 'a '],
        ];
    }

    #[DataProvider('brokenFeeds')]
    public function test_rejects_a_broken_feed(string $contents, string $message): void
    {
        try {
            $this->parse($contents);
            $this->fail('The feed was accepted.');
        } catch (FeedImportException $exception) {
            $this->assertSame($message, $exception->getMessage());
            $this->assertNull($exception->getPrevious());
            $this->assertFalse($exception->isDatabaseFailure());
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function brokenFeeds(): array
    {
        $event = self::stay('a@example.test', '20270120', '20270122');
        $good = self::calendar($event);
        $envelope = 'The feed is not exactly one complete calendar.';
        $unreadable = 'The feed could not be read as a calendar.';
        $longLine = 'The feed has a line longer than 64 KiB.';
        $nested = 'The feed has an event inside another component.';
        $badName = 'The feed has a component with an invalid name.';
        $badTimezone = 'The feed has a timezone definition with an unusable ID.';
        $half = str_repeat('x', 33_000);
        $quotedPrintable = 'The feed uses quoted-printable encoding, which is not supported.';

        return [
            'empty' => ['', 'The feed is empty.'],
            'whitespace' => [" \r\n\t\n", 'The feed is empty.'],
            'HTML' => ['<html><body>Sign in</body></html>', $envelope],
            'truncated between events' => ["BEGIN:VCALENDAR\n{$event}\n", $envelope],
            'truncated in an event' => ["BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:a@example.test\n", $envelope],
            'trailing content' => [$good.'<html>', $envelope],
            'two calendars' => [$good.$good, $envelope],
            'folded end in the middle' => [
                self::calendar("END:VCAL\n ENDAR", $event), $envelope,
            ],
            'garbage line' => [self::calendar('this is not a property', $event), $unreadable],
            'event never closed' => [self::calendar('BEGIN:VEVENT'), $unreadable],
            'too many bytes' => [str_repeat('a', CalendarParser::MAX_BYTES + 1), 'The feed is larger than 1 MiB.'],
            'too many lines' => [self::withLines(30_001), 'The feed has more than 30,000 lines.'],
            'long line' => [self::calendar(self::lineOf(65_537)), $longLine],
            'long folded line' => [self::calendar("X-A:{$half}\n {$half}"), $longLine],
            'long line folded with a tab' => [self::calendar("X-A:{$half}\n\t{$half}"), $longLine],
            'long line folded over a blank line' => [self::calendar("X-A:{$half}\n\n {$half}"), $longLine],
            'too many semicolons' => [
                self::withSemicolons(20_001), 'The feed has more than 20,000 semicolons.',
            ],
            'quoted-printable hiding an event' => [
                self::calendar(
                    self::vevent('UID:a', 'DTSTART:20270120', 'SUMMARY;ENCODING=QUOTED-PRINTABLE:abc='),
                    "BEGIN:VEVENT=\nUID:b=\nDTSTART:20270201\nEND:VEVENT",
                ),
                $quotedPrintable,
            ],
            'quoted-printable hiding an end date' => [
                self::calendar(self::vevent(
                    'UID:a',
                    'DTSTART:20270120',
                    'SUMMARY;ENCODING=QUOTED-PRINTABLE:abc=',
                    'DTEND:20270125',
                )),
                $quotedPrintable,
            ],
            'quoted-printable without a parameter name' => [
                self::calendar(self::vevent('UID:a', 'SUMMARY;QUOTED-PRINTABLE:abc')), $quotedPrintable,
            ],
            'quoted-printable in lowercase on the calendar' => [
                self::calendar('x-a;encoding="quoted-printable":abc', $event), $quotedPrintable,
            ],
            'component with a trailing space' => [
                self::calendar("BEGIN:VEVENT \nUID:a\nEND:VEVENT "), $badName,
            ],
            'component with a trailing tab' => [self::calendar("BEGIN:VEVENT\t\nUID:a\nEND:VEVENT\t"), $badName],
            'component with a group prefix' => [self::calendar("BEGIN:g.VEVENT\nUID:a\nEND:g.VEVENT"), $badName],
            'nested component with a bad name' => [
                self::calendar("BEGIN:X-WRAP\nBEGIN:VEVENT \nEND:VEVENT \nEND:X-WRAP"), $badName,
            ],
            'long timezone ID' => [self::calendar(self::timezoneNamed(str_repeat('a', 256))), $badTimezone],
            'timezone ID of commas' => [self::calendar(self::timezoneNamed(str_repeat(',', 15_000))), $badTimezone],
            'two timezone IDs' => [self::calendar("BEGIN:VTIMEZONE\nTZID:a\nTZID:b\nEND:VTIMEZONE"), $badTimezone],
            'too many timezone names' => [
                self::calendar(...self::eventsInTimezones(101)),
                'The feed names more than 100 different timezones.',
            ],
            'too many events' => [
                self::calendar(...array_fill(0, 2_001, self::vevent('UID:a'))),
                'The feed has more than 2,000 events.',
            ],
            'too many timezones' => [
                self::calendar(...array_fill(0, 51, "BEGIN:VTIMEZONE\nTZID:a\nEND:VTIMEZONE")),
                'The feed has more than 50 timezone definitions.',
            ],
            'event in an event' => [self::calendar("BEGIN:VEVENT\n{$event}\nEND:VEVENT"), $nested],
            'event in another component' => [self::calendar("BEGIN:X-WRAP\n{$event}\nEND:X-WRAP"), $nested],
        ];
    }

    #[DataProvider('feedsAtTheLimits')]
    public function test_accepts_a_feed_at_the_limits(string $contents): void
    {
        $this->assertInstanceOf(ParsedCalendar::class, $this->parse($contents));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function feedsAtTheLimits(): array
    {
        $good = self::calendar(self::stay('a@example.test', '20270120', '20270122'));
        $padded = self::calendar(...array_fill(0, 17, self::lineOf(60_000)));
        $fold = str_repeat('x', 32_766);

        return [
            'bytes' => [
                substr($padded, 0, -strlen("END:VCALENDAR\n"))
                    .self::lineOf(CalendarParser::MAX_BYTES - strlen($padded) - 1)."\nEND:VCALENDAR\n",
            ],
            'lines with a final newline' => [self::withLines(30_000)],
            'lines without a final newline' => [rtrim(self::withLines(30_000))],
            'line length' => [self::calendar(self::lineOf(65_536))],
            'folded line length' => [self::calendar("X-A:{$fold}\n {$fold}")],
            'semicolons' => [self::withSemicolons(20_000)],
            'timezone ID length' => [self::calendar(self::timezoneNamed(str_repeat(',', 127)))],
            'timezone names' => [self::calendar(...self::eventsInTimezones(100), ...self::eventsInTimezones(100))],
            'events' => [self::calendar(...array_fill(0, 2_000, self::vevent('UID:a')))],
            'timezones' => [self::calendar(...array_fill(0, 50, "BEGIN:VTIMEZONE\nTZID:a\nEND:VTIMEZONE"))],
            'byte order mark' => ["\xEF\xBB\xBF".$good],
            'lowercase envelope' => [
                str_replace(['BEGIN:VCALENDAR', 'END:VCALENDAR'], ['begin:vcalendar', 'end:vcalendar'], $good),
            ],
            'CRLF and blank lines around' => ["\r\n".str_replace("\n", "\r\n", $good)."\r\n\r\n"],
        ];
    }

    public function test_reads_lowercase_components_and_ignores_extension_components(): void
    {
        $calendar = $this->parse(self::calendar(
            "begin:vevent\nuid:a\ndtstart:20270120\nend:vevent",
            "BEGIN:X-VENDOR-2\nX-A:1\nEND:X-VENDOR-2",
        ));

        $this->assertSame(['a'], $calendar->presentUids);
        $this->assertSame('2027-01-20', $calendar->events[0]->startsOn);
    }

    public function test_leaves_no_parser_frames_on_a_quoted_printable_rejection(): void
    {
        $ignoreArguments = ini_set('zend.exception_ignore_args', '0');

        try {
            $this->parse(self::calendar(self::vevent('UID;ENCODING=QUOTED-PRINTABLE:secret-marker')));
            $this->fail('The feed was accepted.');
        } catch (FeedImportException $exception) {
            $classes = array_column($exception->getTrace(), 'class');

            $this->assertSame([], preg_grep('/^Sabre|StrictMimeDirParser/', $classes));
            $this->assertNull($exception->getPrevious());
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArguments);
        }
    }

    #[DataProvider('heavyBrokenFeeds')]
    public function test_frees_the_document_of_a_rejected_feed(string $contents): void
    {
        $parser = Container::getInstance()->make(CalendarParser::class);
        $timezone = new DateTimeZone('Europe/Athens');
        $reject = function () use ($parser, $contents, $timezone): void {
            try {
                $parser->parse($contents, $timezone);
                $this->fail('The feed was accepted.');
            } catch (FeedImportException) {
            }
        };
        // Once first, so that classes and lookup tables are already loaded.
        $reject();
        // Without the automatic collector, only what the parser frees itself is freed.
        gc_disable();

        try {
            $before = memory_get_usage();

            $reject();

            $this->assertLessThan(1_000_000, memory_get_usage() - $before);
        } finally {
            gc_enable();
        }
    }

    public function test_frees_the_document_of_an_accepted_feed(): void
    {
        $definitions = $events = [];

        foreach (range(1, CalendarParser::MAX_TIMEZONES) as $i) {
            $location = str_repeat('x', 18_000);
            $definitions[] = "BEGIN:VTIMEZONE\nTZID:Zone-{$i}\nX-LIC-LOCATION:{$location}\nEND:VTIMEZONE";
            $events[] = self::vevent("UID:{$i}", "DTSTART;TZID=Zone-{$i}:20270120T100000");
        }

        $contents = self::calendar(...$definitions, ...$events, ...array_fill(0, 20_000, 'X-A:1'));
        $parser = Container::getInstance()->make(CalendarParser::class);
        $timezone = new DateTimeZone('Europe/Athens');
        // Once first, so that classes and lookup tables are already loaded.
        $parser->parse($contents, $timezone);
        gc_disable();

        try {
            $before = memory_get_usage();

            $calendar = $parser->parse($contents, $timezone);

            $this->assertCount(CalendarParser::MAX_TIMEZONES, $calendar->events);
            unset($calendar);
            $this->assertLessThan(100_000, memory_get_usage() - $before);
        } finally {
            gc_enable();
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function heavyBrokenFeeds(): array
    {
        $lines = str_repeat("X-A:1\n", 20_000);

        return [
            'rejected after parsing' => [self::calendar($lines."BEGIN:X-WRAP\nBEGIN:VEVENT\nEND:VEVENT\nEND:X-WRAP")],
            'syntax error at the end' => [self::calendar($lines.'not a property')],
        ];
    }

    private static function timezoneNamed(string $id): string
    {
        return "BEGIN:VTIMEZONE\nTZID:{$id}\nEND:VTIMEZONE";
    }

    /**
     * @return list<string> One event for each of this many unknown timezone names.
     */
    private static function eventsInTimezones(int $count): array
    {
        return array_map(
            fn (int $i): string => self::vevent("UID:{$i}", "DTSTART;TZID=Zone-{$i}:20270120T100000"),
            range(1, $count),
        );
    }

    private static function lineOf(int $bytes): string
    {
        return 'X-A:'.str_repeat('x', $bytes - 4);
    }

    /**
     * A valid calendar with this many semicolons, each starting a parameter.
     */
    private static function withSemicolons(int $count): string
    {
        $lines = array_fill(0, intdiv($count, 10), 'X-A'.str_repeat(';B=c', 10).':1');

        return self::calendar(...$lines, ...array_fill(0, $count % 10, 'X-A;B=c:1'));
    }

    /**
     * A valid calendar with this many lines, ending in a newline.
     */
    private static function withLines(int $count): string
    {
        return self::calendar(...array_fill(0, $count - 3, 'X-A:1'));
    }

    private function parse(string $contents, string $propertyTimezone = 'Europe/Athens'): ParsedCalendar
    {
        $parser = Container::getInstance()->make(CalendarParser::class);

        return $parser->parse($contents, new DateTimeZone($propertyTimezone));
    }
}
