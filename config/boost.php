<?php

use Laravel\Boost\Mcp\Tools\BrowserLogs;
use Laravel\Boost\Mcp\Tools\RecordRule;
use Laravel\Boost\Mcp\Tools\Tinker;

/*
 * Project overrides for Laravel Boost; other keys keep the package defaults.
 * These are deliberately not read from the environment: .env differs between
 * machines, and both the generated CLAUDE.md and the tools offered to agents
 * must be the same everywhere. Each array here replaces the whole default.
 */
return [

    // Stops record-rule: hostile text in a log, row or page must not become a rule.
    'rules' => [
        'enabled' => false,
        'scoped_guidelines' => false,
    ],

    'browser_logs_watcher' => false,

    'tinker_tool_enabled' => false,

    'enforce_tests' => false,

    // Empty, so generated commands do not depend on one machine's paths.
    'executable_paths' => [],

    'skills' => [
        'exclude' => ['infer-conventions'],
    ],

    'mcp' => [
        'tools' => [
            'exclude' => [
                RecordRule::class,
                Tinker::class,
                BrowserLogs::class,
            ],
        ],
    ],

];
