<?php

/*
 * An SMTP server without STARTTLS that takes any password. It prints its port,
 * serves one connection and prints what it was sent.
 *
 *   php plainsmtp.php
 */
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr) ?: exit("$errstr\n");
echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1), "\n";
$c = stream_socket_accept($server, 10);
fwrite($c, "220 ready\r\n");
while ($c && ($line = fgets($c)) !== false) {
    echo $line;
    $command = strtoupper(strtok($line, " \r\n"));
    if ($command === 'AUTH') {
        foreach (['VXNlcm5hbWU6', 'UGFzc3dvcmQ6'] as $prompt) {
            fwrite($c, "334 $prompt\r\n");
            echo base64_decode(trim((string) fgets($c))), "\r\n";
        }
    }
    fwrite($c, match ($command) {
        'EHLO' => "250-plainsmtp\r\n250 AUTH LOGIN\r\n",
        'AUTH' => "235 authenticated\r\n",
        'STARTTLS' => "502 not offered\r\n",
        'QUIT' => "221 bye\r\n",
        default => "250 ok\r\n",
    });
    if ($command === 'QUIT') {
        break;
    }
}
