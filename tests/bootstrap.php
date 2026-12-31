<?php

require __DIR__.'/../vendor/autoload.php';

/*
 * phpunit.xml forces in-memory SQLite over whatever the shell exports. TEST_DB_CONNECTION=mysql is the only
 * way to run the tests on MySQL, and it never uses DB_DATABASE, because the tests erase the database.
 */
if (getenv('TEST_DB_CONNECTION') === 'mysql') {
    $database = [
        'DB_CONNECTION' => 'mysql',
        'DB_DATABASE' => getenv('TEST_DB_DATABASE') ?: 'testing',
    ];

    foreach ($database as $name => $value) {
        putenv("{$name}={$value}");
        $_ENV[$name] = $_SERVER[$name] = $value;
    }
}
