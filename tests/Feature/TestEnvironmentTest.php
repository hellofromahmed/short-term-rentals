<?php

namespace Tests\Feature;

use SimpleXMLElement;
use Tests\TestCase;

class TestEnvironmentTest extends TestCase
{
    public function test_every_phpunit_variable_wins_over_an_exported_one(): void
    {
        $server = $this->phpunitVariables('server');

        foreach ($this->phpunitVariables('env') as $name => $env) {
            $this->assertSame('true', (string) $env['force'], "<env> {$name} needs force=\"true\".");
            $this->assertArrayHasKey($name, $server, "{$name} needs a <server> entry.");
            $this->assertSame(
                (string) $env['value'],
                (string) $server[$name]['value'],
                "The <env> and <server> values of {$name} differ.",
            );
        }
    }

    public function test_a_cached_config_is_never_loaded(): void
    {
        $env = $this->phpunitVariables('env');

        $this->assertArrayHasKey('APP_CONFIG_CACHE', $env, 'phpunit.xml must set APP_CONFIG_CACHE.');

        $path = base_path((string) $env['APP_CONFIG_CACHE']['value']);

        $this->assertSame($path, $this->app->getCachedConfigPath());
        $this->assertFileDoesNotExist($path);
    }

    /**
     * @return array<string, SimpleXMLElement>
     */
    private function phpunitVariables(string $element): array
    {
        $variables = [];

        foreach (simplexml_load_file(base_path('phpunit.xml'))->php->{$element} as $variable) {
            $variables[(string) $variable['name']] = $variable;
        }

        return $variables;
    }
}
