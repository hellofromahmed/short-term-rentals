<?php

namespace App\Ical;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * How a sync attempt ended, and the one log line that says so.
 */
enum SyncOutcome: string
{
    case Imported = 'imported';
    case Failed = 'failed';
    /** The feed was removed, or its link replaced, during the attempt. */
    case Discarded = 'discarded';
    /** The job was given up after a timeout or too many attempts. */
    case Stopped = 'stopped';

    public const LOG_MESSAGE = 'Feed sync finished.';

    /**
     * Never throws: a log that cannot be written must not change what happens to the sync.
     *
     * @param  int|null  $startedAt  `hrtime(true)` when the attempt started, or null if unknown
     * @param  string|null  $reason  only a FeedImportException message, which holds no URL or feed text
     */
    public function log(int $feedId, ?int $startedAt, ?string $reason = null): void
    {
        $context = [
            'feed_id' => $feedId,
            'result' => $this->value,
            'duration_ms' => $startedAt === null ? null : intdiv(hrtime(true) - $startedAt, 1_000_000),
        ];

        if ($reason !== null) {
            $context['reason'] = $reason;
        }

        $level = match ($this) {
            self::Imported, self::Discarded => 'info',
            self::Failed, self::Stopped => 'warning',
        };

        try {
            Log::log($level, self::LOG_MESSAGE, $context);
        } catch (Throwable) {
            // There is nowhere left to report it.
        }
    }
}
