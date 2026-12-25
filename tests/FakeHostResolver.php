<?php

namespace Tests;

use App\Ical\HostResolver;
use Closure;

/**
 * Stands in for DNS. A name that is not listed has no address.
 */
class FakeHostResolver extends HostResolver
{
    /** @var array<string, list<string>> */
    public array $hosts = ['calendar.example.test' => ['93.184.215.14']];

    /** @var list<string> the names asked for, in order */
    public array $asked = [];

    /** Runs on every lookup, before the answer is read. */
    public ?Closure $onResolve = null;

    public function resolve(#[\SensitiveParameter] string $host): array
    {
        $this->asked[] = $host;
        ($this->onResolve)?->__invoke($host);

        return $this->hosts[$host] ?? [];
    }
}
