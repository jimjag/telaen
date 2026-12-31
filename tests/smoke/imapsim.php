<?php

/*
 * An IMAP server whose capabilities change at login. It says so only when
 * asked, or in the login reply ("announce"), or refuses to tell ("refuse").
 * Every folder has one message, with UID 2; "readonly" makes them read-only,
 * and "keep" refuses UID EXPUNGE. UID COPY never answers with COPYUID. Each
 * command goes to the log, without its tag.
 *
 *   php imapsim.php <port> <log> <capabilities before login> <and after> [mode]
 */
[, $port, $log, $before, $after] = $argv;
$mode = $argv[5] ?? '';
$srv = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr) ?: exit("$errstr\n");
while ($c = @stream_socket_accept($srv, 60)) {
    $in = false;
    fwrite($c, "* OK ready\r\n");
    while (($line = fgets($c)) !== false) {
        [$tag, $cmd] = explode(' ', rtrim($line), 2) + [1 => ''];
        file_put_contents($log, "$cmd\n", FILE_APPEND);
        $reply = 'OK';
        switch (preg_replace('/^(UID )?(\S+).*/', '$1$2', $cmd)) {
            case 'CAPABILITY':
                if ($in && $mode === 'refuse') {
                    $reply = 'NO';
                } else {
                    fwrite($c, '* CAPABILITY '.($in ? $after : $before)."\r\n");
                }
                break;
            case 'AUTHENTICATE':    // only with the password in the same line
            case 'LOGIN':
                $in = true;
                $reply = $mode === 'announce' ? "OK [CAPABILITY $after]" : 'OK';
                break;
            case 'LIST':
                fwrite($c, "* LIST () \"/\" INBOX\r\n* LIST () \"/\" Trash\r\n");
                break;
            case 'SELECT':
                fwrite($c, "* 1 EXISTS\r\n");
                $reply = $mode === 'readonly' ? 'OK [READ-ONLY]' : 'OK [READ-WRITE]';
                break;
            case 'UID FETCH':
                fwrite($c, "* 1 FETCH (UID 2)\r\n");
                break;
            case 'UID EXPUNGE':
                $reply = $mode === 'keep' ? 'NO' : 'OK';
                break;
            case 'LOGOUT':
                fwrite($c, "* BYE\r\n$tag OK done\r\n");
                break 2;
        }
        fwrite($c, "$tag $reply done\r\n");
    }
    fclose($c);
}
