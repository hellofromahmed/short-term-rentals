<?php

namespace Tests\Feature;

use Laravel\Boost\Mcp\ToolRegistry;
use Laravel\Boost\Mcp\Tools\BrowserLogs;
use Laravel\Boost\Mcp\Tools\RecordRule;
use Laravel\Boost\Mcp\Tools\Tinker;
use Laravel\Boost\Rules\RuleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BoostConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        ToolRegistry::clearCache();
    }

    protected function tearDown(): void
    {
        ToolRegistry::clearCache();

        parent::tearDown();
    }

    public function test_boost_settings_are_pinned(): void
    {
        $this->assertFalse(config('boost.rules.enabled'));
        $this->assertFalse(config('boost.rules.scoped_guidelines'));
        $this->assertFalse(config('boost.browser_logs_watcher'));
        $this->assertFalse(config('boost.tinker_tool_enabled'));
        $this->assertFalse(config('boost.enforce_tests'));
        $this->assertSame([], config('boost.executable_paths'));
        $this->assertSame(['infer-conventions'], config('boost.skills.exclude'));
    }

    /**
     * @param  class-string  $tool
     */
    #[DataProvider('excludedTools')]
    public function test_risky_tools_are_not_allowed(string $tool): void
    {
        $this->assertContains($tool, config('boost.mcp.tools.exclude'));
        $this->assertFalse(ToolRegistry::isToolAllowed($tool));
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function excludedTools(): array
    {
        return [
            'record-rule' => [RecordRule::class],
            'tinker' => [Tinker::class],
            'browser-logs' => [BrowserLogs::class],
        ];
    }

    public function test_record_rule_does_not_register(): void
    {
        $tool = new RecordRule(new RuleRepository(base_path('.ai/rules')));

        $this->assertFalse($tool->shouldRegister());
    }

    public function test_generated_guidelines_contain_each_project_marker_once(): void
    {
        $guidelines = file_get_contents(base_path('CLAUDE.md'));

        $markers = [
            'Code must run on PHP 8.4.',
            'Sail is the default way to run this application.',
            'Check-only roles run only `vendor/bin/pint --test`.',
            'Use only fake data locally.',
        ];

        foreach ($markers as $marker) {
            $this->assertSame(1, substr_count($guidelines, $marker), $marker);
        }
    }

    public function test_generated_guidelines_do_not_contradict_the_project(): void
    {
        $guidelines = file_get_contents(base_path('CLAUDE.md'));

        $banned = [
            'running on PHP 8.5',
            'You MUST execute all commands through Sail',
            'Always prefix PHP, Artisan, Composer, and Node commands',
            'Do not run `vendor/bin/sail bin pint --test',
            '## Project Rules',
            '.ai/rules',
            'browser-logs',
        ];

        foreach ($banned as $text) {
            $this->assertStringNotContainsString($text, $guidelines);
        }
    }
}
