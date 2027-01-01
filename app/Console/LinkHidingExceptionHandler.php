<?php

namespace App\Console;

use Illuminate\Foundation\Exceptions\Handler;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Exception\RuntimeException;
use Throwable;

/**
 * A feed URL is a secret, but Symfony's errors repeat what was typed: an unknown command or option,
 * or one argument too many. Such an error that holds a link is replaced, on screen and in the log.
 */
class LinkHidingExceptionHandler extends Handler
{
    public function report(Throwable $e): void
    {
        parent::report($this->hideLink($e));
    }

    public function renderForConsole($output, Throwable $e): void
    {
        parent::renderForConsole($output, $this->hideLink($e));
    }

    /**
     * The whole message goes, because Symfony cuts an option at `=`, so a part of the link could be
     * anywhere in it. The replacement has no previous exception, which would bring the link back.
     */
    private function hideLink(Throwable $e): Throwable
    {
        if (! $e instanceof ExceptionInterface || preg_match('#(https?|webcals?)://#i', $e->getMessage()) !== 1) {
            return $e;
        }

        return new RuntimeException('A link was typed where it does not belong. It is not shown or logged.');
    }
}
