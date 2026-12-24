<?php

namespace Tests;

use App\Ical\FeedTargetPolicy;
use Closure;

/**
 * Lets a test reach a fake server on loopback: any port, and the addresses the closure allows.
 */
class LoopbackFeedTargetPolicy extends FeedTargetPolicy
{
    /**
     * @param  Closure(string): bool  $allows
     */
    public function __construct(private Closure $allows)
    {
        //
    }

    public function allowsPort(int $port): bool
    {
        return true;
    }

    public function allowsAddress(#[\SensitiveParameter] string $ip): bool
    {
        return ($this->allows)($ip);
    }
}
