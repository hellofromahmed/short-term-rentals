<?php

/*
 * Router for a fake feed server on loopback: `php -S 127.0.0.1:<port> feed-server.php`.
 *
 * It appends the path of every request it receives to the file in FEED_SERVER_LOG.
 */

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

file_put_contents(getenv('FEED_SERVER_LOG'), "{$path}\n", FILE_APPEND);

$calendar = "BEGIN:VCALENDAR\nVERSION:2.0\nEND:VCALENDAR\n";

header('Content-Type: text/calendar');

switch ($path) {
    case '/redirect':
        header('Location: '.$_GET['to'], true, 302);
        break;
    case '/encoded':
        header('Content-Encoding: gzip');
        echo gzencode($calendar);
        break;
    case '/large':
        echo str_repeat('a', 1_048_577);
        break;
    default:
        echo $calendar;
}
