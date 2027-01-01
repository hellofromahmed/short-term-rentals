<?php

namespace Tests\Unit;

use App\Conflicts\NotifyDelay;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NotifyDelayTest extends TestCase
{
    #[DataProvider('values')]
    public function test_reads_the_waiting_period(mixed $value, int $minutes): void
    {
        $this->assertSame($minutes, NotifyDelay::minutes($value));
    }

    /**
     * @return array<string, array{mixed, int}>
     */
    public static function values(): array
    {
        return [
            'number' => [45, 45],
            'numeric string' => ['45', 45],
            'zero' => ['0', 0],
            'negative' => ['-5', 0],
            'empty' => ['', 30],
            'text' => ['soon', 30],
            'missing' => [null, 30],
        ];
    }
}
