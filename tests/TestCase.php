<?php

namespace Tests;

use App\Ical\HostResolver;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // No test looks a name up in real DNS.
        $this->app->singleton(HostResolver::class, FakeHostResolver::class);
    }
}
