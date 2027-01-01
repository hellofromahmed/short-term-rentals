<?php

namespace App\Conflicts;

use App\Mail\ConflictsFound;
use App\Models\Booking;
use App\Models\Conflict;
use App\Models\Property;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Mail\Transport\LogTransport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use stdClass;
use Symfony\Component\Mailer\Transport\RoundRobinTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Throwable;

/**
 * Emails a host about the conflicts they have not been told about. The database is the to-do list:
 * an open conflict without `notified_at` is still to be sent.
 *
 * It is sent first and marked afterwards. A crash in between sends the same email again, which is
 * better than a double booking the host never hears of.
 *
 * A property is sent at most one email an hour. The hour is taken before sending, so two runs cannot
 * both send, and given back if the send throws. A worker killed during a send keeps it, because the
 * email may have gone out. The same email says when new double bookings are not being checked.
 *
 * Over SMTP to a server that is not local, it is sent only with TLS and certificate checks. This is
 * done here, so any other way of sending mail must do the same.
 *
 * A conflict is waiting once `updated_at` is old enough. For an unsent row that is when it was
 * opened or re-opened: the detector's `upsert` sets `updated_at` and leaves open pairs untouched.
 * A pair that replaced one with the same feeds and dates takes over that one's `updated_at` and
 * `notified_at` instead.
 */
class ConflictNotifier
{
    private const MINUTES_BETWEEN_EMAILS = 60;

    /** Matched exactly, with no DNS lookup. An IPv6 host is written in brackets. */
    private const LOCAL_MAIL_HOSTS = ['127.0.0.1', 'localhost', '[::1]'];

    public function __construct(private ConflictDetector $detector)
    {
        //
    }

    /**
     * The IDs of the properties with an address, a free hour and either a waiting conflict or a
     * pause in checking that the host has not been told about.
     *
     * @return Collection<int, int>
     */
    public function propertiesToNotify(): Collection
    {
        $waiting = $this->waiting($this->cutoff())->select('booking_a_id');

        return Property::query()
            ->whereNotNull('email')
            ->where(fn (Builder $properties) => $this->whereHourIsFree($properties))
            ->where(fn (Builder $properties) => $properties
                ->whereHas('bookings', fn (Builder $bookings) => $bookings->whereIn('bookings.id', $waiting))
                ->orWhere(fn (Builder $paused) => $paused
                    ->whereNotNull('checks_paused_at')
                    ->whereNull('checks_paused_notified_at')))
            ->orderBy('id')
            ->pluck('id');
    }

    /**
     * Sends one email with every waiting conflict of the property that still holds, and the notice
     * that checking is paused, if there is either and the hour is free.
     */
    public function notify(int $propertyId): void
    {
        $property = Property::query()->find($propertyId);

        if ($property === null || $property->email === null) {
            return;
        }

        $cutoff = $this->cutoff();
        $conflicts = $this->stillHolding($property, $cutoff);

        // Asked again, because detection only updates the pause after a successful sync.
        $pausedAt = $property->checks_paused_notified_at === null
            && $property->checks_paused_at !== null
            && $this->detector->isOverBookingLimit($property)
                ? $property->checks_paused_at
                : null;

        if ($conflicts->isEmpty() && $pausedAt === null) {
            return;
        }

        if ($this->mailerCanLogAddresses()) {
            // The conflicts stay unsent, so they go out once the mailer is changed.
            Log::warning(
                'Conflict emails are not sent with a log, failover or roundrobin mailer, '
                .'which can write addresses to the log. Set MAIL_MAILER.',
                ['property_id' => $property->id],
            );

            return;
        }

        if (! $this->requireSecureMailConnection()) {
            Log::warning(
                'Conflict emails are not sent with certificate checks off for a mail server that is not local.',
                ['property_id' => $property->id],
            );

            return;
        }

        $email = ConflictsFound::about(
            $property->name,
            $conflicts,
            checksPaused: $pausedAt !== null,
            mayBeMore: $this->openConflictCount($property) >= ConflictDetector::MAX_OPEN_CONFLICTS,
        );
        $takenAt = $this->takeHour($property->id, $property->email);

        if ($takenAt === null) {
            return;
        }

        try {
            Mail::to($property->email)->send($email);
        } catch (Throwable $exception) {
            $this->releaseHour($property->id, $takenAt);

            throw $exception;
        }

        $this->markNotified($property->id, $property->email, $conflicts->pluck('id')->all(), $cutoff, $pausedAt);
    }

    /**
     * Holds the property's emails for an hour from now, after a job for it was given up.
     */
    public function holdHour(int $propertyId): void
    {
        Property::query()->whereKey($propertyId)->toBase()->update(['conflicts_emailed_at' => now()]);
    }

    /**
     * @param  Builder<Property>  $properties
     */
    private function whereHourIsFree(Builder $properties): void
    {
        $properties
            ->whereNull('conflicts_emailed_at')
            ->orWhere('conflicts_emailed_at', '<=', now()->subMinutes(self::MINUTES_BETWEEN_EMAILS));
    }

    /**
     * One statement, so of two runs only one gets the hour, and no lock is held while sending.
     *
     * @return CarbonImmutable|null when it was taken, or null if it is not free
     */
    private function takeHour(int $propertyId, #[\SensitiveParameter] string $email): ?CarbonImmutable
    {
        $now = CarbonImmutable::now();

        $taken = Property::query()
            ->whereKey($propertyId)
            ->where('email', $email)
            ->where(fn (Builder $properties) => $this->whereHourIsFree($properties))
            ->toBase()
            ->update(['conflicts_emailed_at' => $now]);

        return $taken === 1 ? $now : null;
    }

    /**
     * Never throws, so that the send's own failure is the one reported. An hour that cannot be given
     * back only delays the next email.
     */
    private function releaseHour(int $propertyId, CarbonImmutable $takenAt): void
    {
        try {
            Property::query()
                ->whereKey($propertyId)
                ->where('conflicts_emailed_at', $takenAt)
                ->toBase()
                ->update(['conflicts_emailed_at' => null]);
        } catch (Throwable $exception) {
            // Never the message or the object, and not `report()`: either can hold the address.
            Log::error('Releasing the conflict email hour failed.', [
                'property_id' => $propertyId,
                'exception' => $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);
        }
    }

    private function openConflictCount(Property $property): int
    {
        return Conflict::query()
            ->whereNull('resolved_at')
            ->whereIn('booking_a_id', $property->bookings()->select('bookings.id'))
            ->count();
    }

    /**
     * The `log` transport puts the address and the message into the log files. `failover` and
     * `roundrobin` log the server's error for every member that fails, which can quote the address
     * or the SMTP username. The transport Laravel built is asked, because `MAIL_URL` can replace
     * the configured one. `failover` is a kind of `roundrobin`.
     */
    private function mailerCanLogAddresses(): bool
    {
        $transport = Mail::mailer()->getSymfonyTransport();

        return $transport instanceof LogTransport || $transport instanceof RoundRobinTransport;
    }

    /**
     * Makes the SMTP transport require TLS, unless its server is local. The transport Laravel built
     * is changed, because `MAIL_URL` can replace the host and every option. STARTTLS and the
     * certificate are only tried on connecting, so those failures are failed sends.
     *
     * @return bool false if certificate checks are off for a server that is not local
     */
    private function requireSecureMailConnection(): bool
    {
        $transport = Mail::mailer()->getSymfonyTransport();

        if (! $transport instanceof EsmtpTransport) {
            return true;
        }

        $stream = $transport->getStream();

        if (! $stream instanceof SocketStream) {
            return false;
        }

        if ($this->isLocalMailHost($stream->getHost())) {
            return true;
        }

        $ssl = $stream->getStreamOptions()['ssl'] ?? [];

        if (($ssl['verify_peer'] ?? true) !== true || ($ssl['verify_peer_name'] ?? true) !== true) {
            return false;
        }

        $transport->setRequireTls(true);

        return true;
    }

    /**
     * `mailpit` is the local inbox of Sail. Elsewhere the name could be any machine.
     */
    private function isLocalMailHost(string $host): bool
    {
        return in_array($host, self::LOCAL_MAIL_HOSTS, true)
            || ($host === 'mailpit' && app()->environment('local', 'testing'));
    }

    private function cutoff(): CarbonImmutable
    {
        return CarbonImmutable::now()->subMinutes(NotifyDelay::minutes(config('conflicts.notify_after_minutes')));
    }

    /**
     * @return Builder<Conflict>
     */
    private function waiting(CarbonImmutable $cutoff): Builder
    {
        return Conflict::query()
            ->whereNull('resolved_at')
            ->whereNull('notified_at')
            ->where('updated_at', '<=', $cutoff);
    }

    /**
     * Detection only runs after a successful sync, so an open row can be out of date. A pair that no
     * longer holds is left out and left unsent; resolving it is the detector's job.
     *
     * Only the booking columns needed are read, so no feed text reaches the email.
     *
     * @return Collection<int, array{id: int, a: stdClass, b: stdClass}>
     */
    private function stillHolding(Property $property, CarbonImmutable $cutoff): Collection
    {
        $rows = $this->waiting($cutoff)
            ->whereIn('booking_a_id', $property->bookings()->select('bookings.id'))
            ->toBase()
            ->get(['id', 'booking_a_id', 'booking_b_id']);

        $today = CarbonImmutable::now($property->timezone)->toDateString();

        $bookings = Booking::query()
            ->whereKey($rows->pluck('booking_a_id')->merge($rows->pluck('booking_b_id'))->unique()->all())
            ->whereNull('cancelled_at')
            ->where('ends_on', '>', $today)
            ->toBase()
            ->get(['id', 'feed_id', 'starts_on', 'ends_on'])
            ->keyBy('id');

        return $rows
            ->map(fn (stdClass $row): array => [
                'id' => $row->id,
                'a' => $bookings->get($row->booking_a_id),
                'b' => $bookings->get($row->booking_b_id),
            ])
            ->filter(fn (array $pair): bool => $pair['a'] !== null && $pair['b'] !== null
                && ConflictDetector::conflicts($pair['a'], $pair['b']))
            ->values();
    }

    /**
     * Marks nothing if the address changed while the email was on its way, so the new one is still
     * told. A pair re-opened in that time has a newer `updated_at` and stays unsent too, unless it
     * took over an older one, and so does a pause that began in that time.
     *
     * A pair recreated in that time would have a new row, which is not marked and so would be sent
     * once more. That needs detection to run during a send. It cannot, because both run on the
     * `conflicts` queue, which has exactly one worker process (`config/horizon.php`).
     *
     * @param  list<int>  $ids
     */
    private function markNotified(
        int $propertyId,
        #[\SensitiveParameter] string $email,
        array $ids,
        CarbonImmutable $cutoff,
        ?CarbonInterface $pausedAt,
    ): void {
        DB::transaction(function () use ($propertyId, $email, $ids, $cutoff, $pausedAt): void {
            // Locked first, as in conflict detection and `property:email`.
            $property = Property::query()->lockForUpdate()->find($propertyId);

            if ($property?->email !== $email) {
                return;
            }

            Conflict::query()
                ->whereKey($ids)
                ->where('updated_at', '<=', $cutoff)
                ->update(['notified_at' => now()]);

            if ($pausedAt !== null) {
                Property::query()
                    ->whereKey($propertyId)
                    ->where('checks_paused_at', $pausedAt)
                    ->toBase()
                    ->update(['checks_paused_notified_at' => now()]);
            }
        }, attempts: 3);
    }
}
