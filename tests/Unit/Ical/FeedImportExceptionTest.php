<?php

namespace Tests\Unit\Ical;

use App\Ical\FeedImportException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FeedImportExceptionTest extends TestCase
{
    #[DataProvider('codes')]
    public function test_only_a_failure_that_may_pass_is_retryable(int $code, bool $retryable): void
    {
        $exception = new FeedImportException('The sync failed.', $code);

        $this->assertSame($retryable, $exception->isRetryable());
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function codes(): array
    {
        return [
            'feed or property has to change' => [0, false],
            'database failure' => [FeedImportException::DATABASE_FAILURE, true],
            'download failure' => [FeedImportException::DOWNLOAD_FAILURE, true],
            'unexpected failure' => [FeedImportException::UNEXPECTED_FAILURE, true],
            'refused download' => [FeedImportException::REFUSED_DOWNLOAD, false],
        ];
    }
}
