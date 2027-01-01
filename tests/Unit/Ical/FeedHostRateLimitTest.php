<?php

namespace Tests\Unit\Ical;

use App\Ical\FeedHostRateLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FeedHostRateLimitTest extends TestCase
{
    #[DataProvider('values')]
    public function test_only_a_whole_number_from_1_to_1000_is_accepted(mixed $value, ?int $limit): void
    {
        $this->assertSame($limit, FeedHostRateLimit::parse($value));
    }

    /**
     * @return array<string, array{mixed, int|null}>
     */
    public static function values(): array
    {
        return [
            'the default' => [10, 10],
            'from the environment' => ['10', 10],
            'the smallest' => ['1', 1],
            'the largest' => ['1000', 1000],
            'empty' => ['', null],
            'zero' => ['0', null],
            'negative' => ['-1', null],
            'negative integer' => [-1, null],
            'text' => ['ten', null],
            'fraction' => ['1.5', null],
            'trailing text' => ['10s', null],
            'trailing newline' => ["10\n", null],
            'over the largest' => ['1001', null],
            'far too large' => ['100000000000000000000', null],
            'missing' => [null, null],
            'boolean' => [true, null],
        ];
    }
}
