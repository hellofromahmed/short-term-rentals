<?php

/*
 * A stub SMTP server on loopback for one connection:
 * `php smtp-server.php <mode> <log file> <certificate and key file>`.
 *
 * Modes: `plain` (no STARTTLS), `reject-ehlo`, `starttls` and `implicit`. It prints its port, then
 * appends every line it receives to the log file, with `tls> ` in front once TLS is on. It gives up
 * after a few seconds, so that a test cannot hang.
 */

[, $mode, $log, $certificate] = $argv;

$server = stream_socket_server('tcp://127.0.0.1:0', context: stream_context_create([
    'ssl' => ['local_cert' => $certificate],
]));
$address = stream_socket_get_name($server, false);
echo substr($address, strrpos($address, ':') + 1)."\n";

$client = @stream_socket_accept($server, 10);

if ($client === false) {
    exit;
}

stream_set_timeout($client, 5);
$prefix = '';
$startTls = static function () use ($client, &$prefix): void {
    if (@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        $prefix = 'tls> ';
    }
};
$reply = static function (string $lines) use ($client): void {
    @fwrite($client, $lines."\r\n");
};

if ($mode === 'implicit') {
    $startTls();
}

$reply('220 stub ESMTP');
$inData = false;

while (($line = @fgets($client)) !== false) {
    $line = rtrim($line, "\r\n");
    file_put_contents($log, $prefix.$line."\n", FILE_APPEND);

    if ($inData) {
        if ($line === '.') {
            $inData = false;
            $reply('250 OK');
        }

        continue;
    }

    $command = strtoupper(strtok($line, ' ') ?: '');

    if ($command === 'EHLO' && $mode === 'reject-ehlo') {
        $reply('502 Not implemented');
    } elseif ($command === 'EHLO') {
        $offer = $mode === 'starttls' && $prefix === '' ? "250-STARTTLS\r\n" : '';
        $reply("250-stub\r\n{$offer}250 AUTH PLAIN LOGIN");
    } elseif ($command === 'STARTTLS') {
        $reply('220 Go ahead');
        $startTls();
    } elseif ($command === 'AUTH') {
        $reply('235 OK');
    } elseif ($command === 'DATA') {
        $inData = true;
        $reply('354 Go ahead');
    } elseif ($command === 'QUIT') {
        $reply('221 Bye');

        break;
    } else {
        $reply('250 OK');
    }
}
