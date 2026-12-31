<?php

/*
 * A server that has one TLS version only. It prints its port, serves one
 * connection and prints "used" if the client went on to talk over TLS.
 *
 *   php tlssim.php <imap|pop3|smtp> <ssl|starttls> <1.1|1.2|1.3> <pem>
 */
[, $protocol, $security, $version, $pem] = $argv;
$context = stream_context_create(['ssl' => ['local_cert' => $pem, 'ciphers' => 'DEFAULT:@SECLEVEL=0', 'security_level' => 0]]);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context)
    ?: exit("$errstr\n");
echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1), "\n";
$c = stream_socket_accept($server, 10);
stream_set_timeout($c, 10);
$say = fn (string $line) => fwrite($c, "$line\r\n");
$greeting = ['imap' => '* OK ready', 'pop3' => '+OK ready', 'smtp' => '220 ready'][$protocol];
if ($security === 'starttls') {
    $say($greeting);
    while (($line = fgets($c)) !== false) {
        [$first, $second] = explode(' ', strtoupper(rtrim($line)), 2) + [1 => ''];
        if ($protocol === 'imap' && $second === 'STARTTLS') {
            $say("$first OK go");
            break;
        }
        if ($protocol === 'pop3' && $first === 'STLS' || $protocol === 'smtp' && $first === 'STARTTLS') {
            $say($protocol === 'pop3' ? '+OK go' : '220 go');
            break;
        }
        match ($protocol) {
            'imap' => $say("* CAPABILITY IMAP4rev1 STARTTLS\r\n$first OK done"),
            'pop3' => $say('+OK'),
            'smtp' => $say("250-tlssim\r\n250 STARTTLS"),
        };
    }
}
$method = [
    '1.1' => STREAM_CRYPTO_METHOD_TLSv1_1_SERVER,
    '1.2' => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER,
    '1.3' => STREAM_CRYPTO_METHOD_TLSv1_3_SERVER,
][$version];
$tls = @stream_socket_enable_crypto($c, true, $method) === true;
if ($tls && $security === 'ssl') {
    $say($greeting);
}
echo $tls && fgets($c) !== false ? "used\n" : "refused\n";
fclose($c);
