<?php

namespace App\Ical;

use DateTimeImmutable;
use DateTimeZone;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\Property;
use Sabre\VObject\Property\FlatText;
use Sabre\VObject\Reader;
use Sabre\VObject\TimeZoneUtil;
use Throwable;

/**
 * Turns the text of a feed into bookable dates. It treats the text as hostile and uses no database.
 */
class CalendarParser
{
    public const MAX_BYTES = 1_048_576;

    /** A final newline ends the last line. It does not count as another line. */
    public const MAX_LINES = 30_000;

    public const MAX_UNFOLDED_LINE_BYTES = 65_536;

    /**
     * sabre builds an object for every parameter, and each starts with a semicolon. Without a cap, a
     * file within the other limits can exhaust a 128 MB memory limit.
     */
    public const MAX_SEMICOLONS = 20_000;

    public const MAX_EVENTS = 2_000;

    public const MAX_TIMEZONES = 50;

    /** sabre rebuilds and compares every definition's TZID on each lookup of an unknown name. */
    public const MAX_TIMEZONE_ID_BYTES = 255;

    public const MAX_TIMEZONE_NAMES = 100;

    public const MAX_UID_BYTES = 512;

    private const FIRST_YEAR = 1970;

    private const LAST_YEAR = 2100;

    /** Longer than the whole year range, and short enough that date arithmetic cannot overflow. */
    private const MAX_DURATION_SECONDS = 200 * 366 * 86_400;

    /** @var array<string, DateTimeZone|null> */
    private array $timezones = [];

    private int $unknownTimezones = 0;

    /**
     * @throws FeedImportException
     */
    public function parse(#[\SensitiveParameter] string $contents, DateTimeZone $propertyTimezone): ParsedCalendar
    {
        $this->timezones = [];
        $this->unknownTimezones = 0;

        $calendar = null;
        $parsed = null;
        $failure = null;

        try {
            $calendar = $this->read($this->checkText($contents));
            $this->checkComponents($calendar);

            $parsed = $this->resolveEvents($calendar, $propertyTimezone);
        } catch (FeedImportException $exception) {
            // A new exception, so that no stack frame from sabre, holding feed text, goes with it.
            $failure = new FeedImportException($exception->getMessage(), $exception->getCode());
        } catch (Throwable) {
            $failure = new FeedImportException('The feed could not be read as a calendar.');
        } finally {
            // The document refers back to itself, so free it now instead of at the next collection.
            $calendar?->destroy();
        }

        // What is left of a document, whole or failed half way, is only reachable by the cycle collector.
        unset($calendar, $exception);
        gc_collect_cycles();

        return $parsed ?? throw $failure;
    }

    /**
     * Applies the limits and checks that the text is one whole calendar. sabre silently accepts
     * truncated and appended files.
     *
     * @return string The text without a byte order mark.
     */
    private function checkText(#[\SensitiveParameter] string $contents): string
    {
        if (strlen($contents) > self::MAX_BYTES) {
            throw new FeedImportException('The feed is larger than 1 MiB.');
        }

        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        if (trim($contents) === '') {
            throw new FeedImportException('The feed is empty.');
        }

        $lineCount = substr_count($contents, "\n") + (str_ends_with($contents, "\n") ? 0 : 1);

        if ($lineCount > self::MAX_LINES) {
            throw new FeedImportException('The feed has more than 30,000 lines.');
        }

        if (substr_count($contents, ';') > self::MAX_SEMICOLONS) {
            throw new FeedImportException('The feed has more than 20,000 semicolons.');
        }

        $this->checkLines(explode("\n", $contents));

        return $contents;
    }

    /**
     * The envelope is checked twice: on physical lines, and on unfolded lines as sabre reads them,
     * because a folded `END:VCALENDAR` makes sabre drop the rest of the file.
     *
     * @param  list<string>  $lines
     */
    private function checkLines(#[\SensitiveParameter] array $lines): void
    {
        $envelope = ['BEGIN:VCALENDAR' => 0, 'END:VCALENDAR' => 0];
        $unfoldedEnvelope = $envelope;
        $firstLine = null;
        $lastLine = null;
        $unfoldedLength = 0;
        $unfoldedStart = '';

        foreach ($lines as $line) {
            $line = rtrim($line, "\r");
            $isContinuation = $line !== '' && ($line[0] === ' ' || $line[0] === "\t");

            if ($isContinuation) {
                $unfoldedLength += strlen($line) - 1;

                if (strlen($unfoldedStart) <= 32) {
                    $unfoldedStart .= substr($line, 1, 32);
                }
            } else {
                $this->countEnvelopeLine($unfoldedEnvelope, $unfoldedStart);
                // sabre also ends a line at a line holding only "0".
                $unfoldedStart = $line === '0' ? '' : substr($line, 0, 33);

                if ($line !== '') {
                    $unfoldedLength = strlen($line);
                }
            }

            if ($unfoldedLength > self::MAX_UNFOLDED_LINE_BYTES) {
                throw new FeedImportException('The feed has a line longer than 64 KiB.');
            }

            if (trim($line) !== '') {
                $firstLine ??= strtoupper(substr($line, 0, 33));
                $lastLine = strtoupper(substr($line, 0, 33));
                $this->countEnvelopeLine($envelope, $line);
            }
        }

        $this->countEnvelopeLine($unfoldedEnvelope, $unfoldedStart);
        $once = ['BEGIN:VCALENDAR' => 1, 'END:VCALENDAR' => 1];

        if (
            $firstLine !== 'BEGIN:VCALENDAR'
            || $lastLine !== 'END:VCALENDAR'
            || $envelope !== $once
            || $unfoldedEnvelope !== $once
        ) {
            throw new FeedImportException('The feed is not exactly one complete calendar.');
        }
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function countEnvelopeLine(array &$counts, #[\SensitiveParameter] string $line): void
    {
        $line = strtoupper($line);

        if (isset($counts[$line])) {
            $counts[$line]++;
        }
    }

    private function read(#[\SensitiveParameter] string $contents): VCalendar
    {
        $parser = new StrictMimeDirParser($contents, Reader::OPTION_FORGIVING);
        $calendar = $parser->parse();

        if (! $calendar instanceof VCalendar) {
            throw new FeedImportException('The feed could not be read as a calendar.');
        }

        return $calendar;
    }

    /**
     * sabre ignores an event that is inside another component, so its booking would look removed.
     */
    private function checkComponents(#[\SensitiveParameter] VCalendar $calendar): void
    {
        if (count($calendar->select('VEVENT')) > self::MAX_EVENTS) {
            throw new FeedImportException('The feed has more than 2,000 events.');
        }

        $timezoneCount = 0;
        $pending = array_map(fn (Component $component): array => [$component, true], $calendar->getComponents());

        while ($pending !== []) {
            [$component, $isDirectChild] = array_pop($pending);

            // sabre would take `VEVENT ` or `g.VEVENT` for another component and ignore the event.
            if (! preg_match('/^[A-Z0-9-]+\z/', $component->name)) {
                throw new FeedImportException('The feed has a component with an invalid name.');
            }

            if ($component->name === 'VEVENT' && ! $isDirectChild) {
                throw new FeedImportException('The feed has an event inside another component.');
            }

            if ($component->name === 'VTIMEZONE') {
                if (++$timezoneCount > self::MAX_TIMEZONES) {
                    throw new FeedImportException('The feed has more than 50 timezone definitions.');
                }

                $this->checkTimezoneId($component);
            }

            foreach ($component->getComponents() as $child) {
                $pending[] = [$child, false];
            }
        }
    }

    private function checkTimezoneId(#[\SensitiveParameter] Component $definition): void
    {
        $ids = $definition->select('TZID');

        if (
            count($ids) > 1
            || ($ids !== [] && (! $ids[0] instanceof Property
                || strlen(implode(',', $ids[0]->getParts())) > self::MAX_TIMEZONE_ID_BYTES))
        ) {
            throw new FeedImportException('The feed has a timezone definition with an unusable ID.');
        }
    }

    private function resolveEvents(
        #[\SensitiveParameter] VCalendar $calendar,
        DateTimeZone $propertyTimezone,
    ): ParsedCalendar {
        $skipped = [];
        $groups = [];
        $hasEventWithoutId = false;
        $components = $calendar->select('VEVENT');

        foreach ($components as $component) {
            $uid = $this->uid($component);

            if ($uid === null) {
                $hasEventWithoutId = true;
                $skipped['without_id'] = ($skipped['without_id'] ?? 0) + 1;

                continue;
            }

            $groups[$uid][] = $component;
        }

        $events = [];
        $presentUids = [];

        foreach ($groups as $uid => $group) {
            // PHP turns a numeric array key into an integer.
            $uid = (string) $uid;
            $presentUids[] = $uid;

            $event = strlen($uid) > self::MAX_UID_BYTES
                ? 'long_id'
                : $this->resolveGroup($uid, $group, $calendar, $propertyTimezone);

            if ($event instanceof ParsedEvent) {
                $events[] = $event;
            } else {
                $skipped[$event] = ($skipped[$event] ?? 0) + count($group);
            }
        }

        return new ParsedCalendar(
            $events,
            $presentUids,
            $skipped,
            count($components),
            $hasEventWithoutId,
            $this->unknownTimezones,
        );
    }

    /**
     * The UID of an event, or null when it cannot identify a booking.
     */
    private function uid(#[\SensitiveParameter] Component $event): ?string
    {
        $properties = $event->select('UID');

        if (count($properties) !== 1 || ! $properties[0] instanceof FlatText) {
            return null;
        }

        // sabre splits on unescaped commas, so join the parts again.
        $uid = implode(',', $properties[0]->getParts());

        return trim($uid) === '' || ! mb_check_encoding($uid, 'UTF-8') ? null : $uid;
    }

    /**
     * @param  list<Component>  $group  The events that share the UID.
     * @return ParsedEvent|'recurring'|'bad_dates'|'conflicting' The event, or why it is skipped.
     */
    private function resolveGroup(
        #[\SensitiveParameter] string $uid,
        #[\SensitiveParameter] array $group,
        #[\SensitiveParameter] VCalendar $calendar,
        DateTimeZone $propertyTimezone,
    ): ParsedEvent|string {
        foreach ($group as $event) {
            if ($event->select('RRULE') || $event->select('RDATE') || $event->select('RECURRENCE-ID')) {
                return 'recurring';
            }
        }

        $stays = [];

        foreach ($group as $event) {
            if ($this->isCancelled($event)) {
                continue;
            }

            $dates = $this->dates($event, $calendar, $propertyTimezone);

            if ($dates === null) {
                return 'bad_dates';
            }

            $stays[implode('/', $dates)] = $dates;
        }

        if (count($stays) > 1) {
            return 'conflicting';
        }

        return $stays === [] ? new ParsedEvent($uid) : new ParsedEvent($uid, ...array_values($stays)[0]);
    }

    private function isCancelled(#[\SensitiveParameter] Component $event): bool
    {
        $status = $event->select('STATUS')[0] ?? null;

        return $status instanceof Property && strtoupper(implode(',', $status->getParts())) === 'CANCELLED';
    }

    /**
     * @return array{string, string}|null The first night and the checkout day, or null if unusable.
     */
    private function dates(
        #[\SensitiveParameter] Component $event,
        #[\SensitiveParameter] VCalendar $calendar,
        DateTimeZone $propertyTimezone,
    ): ?array {
        $starts = $event->select('DTSTART');
        $ends = $event->select('DTEND');
        $durations = $ends === [] ? $event->select('DURATION') : [];

        if (count($starts) !== 1 || count($ends) > 1 || count($durations) > 1) {
            return null;
        }

        $start = $this->moment($starts[0], $calendar, $propertyTimezone);

        if ($start === null) {
            return null;
        }

        [$startTime, $isAllDay, $usedFallback] = $start;
        $endTime = null;

        if ($ends !== []) {
            $end = $this->moment($ends[0], $calendar, $propertyTimezone);

            if ($end === null || $end[1] !== $isAllDay) {
                return null;
            }

            [$endTime, , $endUsedFallback] = $end;
            $usedFallback = $usedFallback || $endUsedFallback;
        } elseif ($durations !== []) {
            $endTime = $this->addDuration($startTime, $durations[0], $isAllDay);

            if ($endTime === null) {
                return null;
            }
        }

        if ($isAllDay) {
            $endTime ??= $startTime->modify('+1 day');

            if ($endTime <= $startTime) {
                return null;
            }
        } else {
            $endTime ??= $startTime;

            if ($endTime < $startTime) {
                return null;
            }

            $startTime = $startTime->setTimezone($propertyTimezone);
            $endTime = $endTime->setTimezone($propertyTimezone);

            // Arrival and departure on one day still block one night.
            if ($endTime->format('Y-m-d') === $startTime->format('Y-m-d')) {
                $endTime = $startTime->modify('+1 day');
            }
        }

        foreach ([$startTime, $endTime] as $date) {
            $year = (int) $date->format('Y');

            if ($year < self::FIRST_YEAR || $year > self::LAST_YEAR) {
                return null;
            }
        }

        if ($usedFallback) {
            $this->unknownTimezones++;
        }

        return [$startTime->format('Y-m-d'), $endTime->format('Y-m-d')];
    }

    /**
     * Reads a DATE or DATE-TIME strictly: sabre rolls 30 February forward and falls back to UTC.
     *
     * @return array{DateTimeImmutable, bool, bool}|null The time, whether it is a whole day, and
     *                                                   whether its timezone was unknown.
     */
    private function moment(
        #[\SensitiveParameter] mixed $property,
        #[\SensitiveParameter] VCalendar $calendar,
        DateTimeZone $propertyTimezone,
    ): ?array {
        if (! $property instanceof Property) {
            return null;
        }

        $pattern = '/^(\d{4})(\d{2})(\d{2})(?:T([01]\d|2[0-3])([0-5]\d)([0-5]\d|60)(Z?))?\z/';

        if (! preg_match($pattern, implode(',', $property->getParts()), $parts)) {
            return null;
        }

        $isAllDay = ! isset($parts[4]);
        $declaredType = isset($property['VALUE']) ? strtoupper((string) $property['VALUE']) : null;

        if (
            ($declaredType !== null && $declaredType !== ($isAllDay ? 'DATE' : 'DATE-TIME'))
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
        ) {
            return null;
        }

        $date = "{$parts[1]}-{$parts[2]}-{$parts[3]}";

        if ($isAllDay) {
            return [new DateTimeImmutable($date, new DateTimeZone('UTC')), true, false];
        }

        $timezone = $propertyTimezone;
        $usedFallback = false;

        if ($parts[7] === 'Z') {
            $timezone = new DateTimeZone('UTC');
        } elseif (isset($property['TZID'])) {
            $named = $this->timezone((string) $property['TZID'], $calendar);
            $timezone = $named ?? $propertyTimezone;
            $usedFallback = $named === null;
        }

        return [new DateTimeImmutable("{$date} {$parts[4]}:{$parts[5]}:{$parts[6]}", $timezone), false, $usedFallback];
    }

    /**
     * The timezone a TZID names, or null if it is unknown.
     */
    private function timezone(
        #[\SensitiveParameter] string $name,
        #[\SensitiveParameter] VCalendar $calendar,
    ): ?DateTimeZone {
        if (array_key_exists($name, $this->timezones)) {
            return $this->timezones[$name];
        }

        if (count($this->timezones) >= self::MAX_TIMEZONE_NAMES) {
            throw new FeedImportException('The feed names more than 100 different timezones.');
        }

        try {
            $timezone = in_array($name, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
                ? new DateTimeZone($name)
                : TimeZoneUtil::getTimeZone($name, $calendar, true);
        } catch (Throwable) {
            $timezone = null;
        }

        return $this->timezones[$name] = $timezone;
    }

    private function addDuration(
        DateTimeImmutable $start,
        #[\SensitiveParameter] mixed $property,
        bool $isAllDay,
    ): ?DateTimeImmutable {
        if (! $property instanceof Property) {
            return null;
        }

        try {
            $value = implode(',', $property->getParts());

            // A whole day cannot last a number of hours. Very long numbers would overflow.
            if (($isAllDay && str_contains($value, 'T')) || preg_match('/\d{11}/', $value)) {
                return null;
            }

            $duration = DateTimeParser::parseDuration($value);
            $seconds = $duration->d * 86_400 + $duration->h * 3_600 + $duration->i * 60 + $duration->s;

            return $seconds > self::MAX_DURATION_SECONDS ? null : $start->add($duration);
        } catch (Throwable) {
            return null;
        }
    }
}
