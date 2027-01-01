<?php

namespace Tests\Unit\Ical;

use App\Ical\SyncInterval;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SyncIntervalTest extends TestCase
{
    #[DataProvider('validIntervals')]
    public function test_gives_the_cron_expression_for_a_valid_interval(mixed $minutes, string $cron): void
    {
        $this->assertSame($cron, SyncInterval::cron($minutes));
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function validIntervals(): array
    {
        return [
            '5' => ['5', '*/5 * * * *'],
            '6' => ['6', '*/6 * * * *'],
            '10' => ['10', '*/10 * * * *'],
            '12' => ['12', '*/12 * * * *'],
            '15' => ['15', '*/15 * * * *'],
            '15 as the config default' => [15, '*/15 * * * *'],
            '20' => ['20', '*/20 * * * *'],
            '30' => ['30', '*/30 * * * *'],
            '60' => ['60', '0 * * * *'],
        ];
    }

    #[DataProvider('invalidIntervals')]
    public function test_gives_nothing_for_an_invalid_interval(mixed $minutes): void
    {
        $this->assertNull(SyncInterval::cron($minutes));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidIntervals(): array
    {
        return [
            'empty' => [''],
            'null' => [null],
            'boolean' => [true],
            'zero' => ['0'],
            'below five' => ['1'],
            'not a divisor' => ['7'],
            'above sixty' => ['90'],
            'negative' => ['-15'],
            'decimal' => ['7.5'],
            'decimal of a valid value' => ['15.0'],
            'unit suffix' => ['15m'],
            'leading zero' => ['05'],
            'cron expression' => ['*/15 * * * *'],
        ];
    }
}
