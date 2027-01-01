<?php

namespace Tests\Feature;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\TestCase;

/**
 * A feed URL typed where it does not belong must reach neither the output nor the log. The console
 * kernel is run as `artisan` runs it, because it logs and prints exceptions itself.
 */
class FeedArgumentsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://calendar.example.test/url-marker.ics?s=1';

    #[DataProvider('commandsWithAnExtraArgument')]
    public function test_an_extra_argument_is_neither_printed_nor_logged(string $command): void
    {
        Http::preventStrayRequests();
        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.var_export($event->context, true);
        });
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL);

        $exitCode = $this->app->make(Kernel::class)->handle(new StringInput($command.' '.self::URL), $output);

        $this->assertSame(1, $exitCode);
        $this->assertStringNotContainsString('url-marker', $output->fetch());
        $this->assertStringNotContainsString('url-marker', implode("\n", $logged));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function commandsWithAnExtraArgument(): array
    {
        return [
            'list' => ['feed:list'],
            'add' => ['feed:add 1'],
            'sync' => ['feed:sync 1'],
            'update' => ['feed:update 1'],
            'remove' => ['feed:remove 1'],
        ];
    }
}
