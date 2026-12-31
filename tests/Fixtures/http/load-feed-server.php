<?php

/*
 * The fake feed server of the load run (compose.load.yaml). Every request gets the same calendar:
 * it never serves a file, echoes input or redirects. It logs the time and Host of each request.
 */
$host = preg_replace('/[^a-z0-9.:-]/i', '', $_SERVER['HTTP_HOST'] ?? '');

file_put_contents('php://stderr', sprintf("feed-request %.6F %s\n", microtime(true), $host));

header('Content-Type: text/calendar; charset=utf-8');

$lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Load test//EN'];

foreach (['0105' => '0108', '0201' => '0207', '0310' => '0312'] as $start => $end) {
    array_push(
        $lines,
        'BEGIN:VEVENT',
        "UID:{$start}@load.feeds.test",
        "DTSTART;VALUE=DATE:2030{$start}",
        "DTEND;VALUE=DATE:2030{$end}",
        'END:VEVENT',
    );
}

$lines[] = 'END:VCALENDAR';

echo implode("\r\n", $lines)."\r\n";
