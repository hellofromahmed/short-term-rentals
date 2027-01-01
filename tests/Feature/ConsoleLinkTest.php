<?php

namespace Tests\Feature;

use App\Console\LinkHidingExceptionHandler;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\TestCase;

/**
 * Symfony's own errors repeat what was typed, so a link typed in the wrong place must be hidden on
 * screen and in the log. The console kernel is run as `artisan` runs it.
 */
class ConsoleLinkTest extends TestCase
{
    private const HIDDEN = 'A link was typed where it does not belong. It is not shown or logged.';

    /**
     * The markers come before any `=`, where Symfony cuts an option.
     *
     * @param  list<string>  $arguments
     */
    #[DataProvider('mistypedLinks')]
    public function test_a_mistyped_link_is_neither_shown_nor_logged(array $arguments): void
    {
        [$screen, $logged] = $this->runArtisan($arguments);

        $this->assertStringContainsString($this->squash(self::HIDDEN), $this->squash($screen));
        $this->assertStringNotContainsString('zzmark', $this->squash($screen));
        $this->assertStringContainsString(self::HIDDEN, $logged);
        $this->assertStringNotContainsString('zzmark', $logged);
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function mistypedLinks(): array
    {
        $link = 'https://zzmark.example.test/zzmark.ics';

        return [
            'unknown option' => [['feed:list', '--'.$link]],
            'http' => [['feed:list', '--http://zzmark.example.test/a']],
            'upper case' => [['feed:list', '--HTTPS://zzmark.example.test/a']],
            'webcal' => [['feed:list', '--webcal://zzmark.example.test/a']],
            'webcal in upper case' => [['feed:list', '--WEBCAL://zzmark.example.test/a']],
            'webcals' => [['feed:list', '--webcals://zzmark.example.test/a']],
            'webcals in upper case' => [['feed:list', '--WEBCALS://zzmark.example.test/a']],
            'token in the query' => [['feed:list', '--'.$link.'?token=abc']],
            'argument too many' => [['inspire', $link]],
            'option before the command' => [['--'.$link, 'feed:list']],
            'command name with a port' => [['https://zzmark.example.test:443/zzmark.ics']],
            'webcal command name with a port' => [['webcal://zzmark.example.test:443/zzmark.ics']],
            'webcals command name with a port' => [['webcals://zzmark.example.test:8443/zzmark.ics']],
            'command name with a second colon' => [[$link.'?t=a:b=c']],
            'after a command group' => [['feed', $link]],
            'webcals after a command group' => [['feed', 'webcals://zzmark.example.test/zzmark.ics']],
            'after list' => [['list', $link]],
            'after help' => [['help', 'https://zzmark.example.test:443/zzmark.ics']],
            'verbose' => [['feed:list', '--'.$link, '-v']],
            'very verbose' => [['feed:list', '--'.$link, '-vvv']],
        ];
    }

    #[DataProvider('errorsWithoutALink')]
    public function test_an_error_without_a_link_is_unchanged(string $argument, string $message): void
    {
        [$screen, $logged] = $this->runArtisan(['feed:list', $argument]);

        $this->assertStringContainsString($this->squash($message), $this->squash($screen));
        $this->assertStringContainsString($message, $logged);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function errorsWithoutALink(): array
    {
        return [
            'unknown option' => ['--nope', 'The "--nope" option does not exist.'],
            'text that only names a scheme' => ['--https', 'The "--https" option does not exist.'],
        ];
    }

    public function test_an_unknown_command_without_a_link_is_unchanged(): void
    {
        [$screen, $logged] = $this->runArtisan(['nope:cmd']);

        $message = 'There are no commands defined in the "nope" namespace.';
        $this->assertStringContainsString($this->squash($message), $this->squash($screen));
        $this->assertStringContainsString($message, $logged);
    }

    /**
     * Bound before the providers register, so that Collision can still wrap it outside tests.
     */
    public function test_the_handler_is_bound_before_the_application_boots(): void
    {
        $this->assertInstanceOf(LinkHidingExceptionHandler::class, $this->app->make(ExceptionHandler::class));

        try {
            $fresh = require base_path('bootstrap/app.php');

            $this->assertInstanceOf(LinkHidingExceptionHandler::class, $fresh->make(ExceptionHandler::class));
        } finally {
            Application::setInstance($this->app);
        }
    }

    public function test_commands_and_scheduled_tasks_are_still_registered(): void
    {
        $commands = array_keys(Artisan::all());

        $expected = [
            'conflict:notify', 'feed:add', 'feed:list', 'feed:remove', 'feed:sync', 'feed:update', 'inspire',
            'property:add', 'property:email',
        ];

        foreach ($expected as $command) {
            $this->assertContains($command, $commands);
        }

        $scheduled = implode("\n", array_column($this->app->make(Schedule::class)->events(), 'command'));

        foreach (['feed:sync --queue', 'conflict:notify', 'queue:prune-failed --hours=168'] as $command) {
            $this->assertStringContainsString($command, $scheduled);
        }
    }

    /**
     * @param  list<string>  $arguments
     * @return array{string, string} what was printed, and everything logged with its exception
     */
    private function runArtisan(array $arguments): array
    {
        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.($event->context['exception'] ?? '');
        });
        $input = new ArgvInput(['artisan', ...$arguments]);
        $input->setInteractive(false);
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL);

        $this->assertSame(1, $this->app->make(Kernel::class)->handle($input, $output));

        return [$output->fetch(), implode("\n", $logged)];
    }

    /**
     * Without spaces and line breaks, which the error block adds wherever it wraps.
     */
    private function squash(string $text): string
    {
        return preg_replace('/\s+/', '', $text);
    }
}
