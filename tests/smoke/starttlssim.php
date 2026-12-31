<?php

/*
 * An IMAP or POP3 server with STARTTLS, whose only password is "secret".
 * With "inject" it follows the STARTTLS OK, in the same write, with clear text
 * replies that would accept any password. With "badtls" it answers the TLS
 * handshake in clear text and goes on in the clear. The certificate is made at
 * start and written to <pem>, and what the client sends in clear to <pem>.sent.
 *
 *   php starttlssim.php <port> <imap|pop3> <pem> [inject|badtls]
 */
[, $port, $proto, $pem] = $argv;
$mode = $argv[4] ?? '';
$inject = $mode === 'inject';
$key = openssl_pkey_new(['private_key_bits' => 2048]);
openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 1), $cert);
openssl_pkey_export($key, $private);
file_put_contents($pem, $cert.$private);

$srv = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create(['ssl' => ['local_cert' => $pem]])) ?: exit("$errstr\n");
while ($c = @stream_socket_accept($srv, 60)) {
    @fwrite($c, $proto === 'imap' ? "* OK [CAPABILITY IMAP4rev1 STARTTLS] ready\r\n" : "+OK ready\r\n");
    while (($line = fgets($c)) !== false) {
        file_put_contents("$pem.sent", $line, FILE_APPEND);
        $word = explode(' ', rtrim($line));
        if ($proto === 'imap') {
            $tag = array_shift($word);
        }
        $cmd = strtoupper($word[0] ?? '');
        if ($cmd === 'STARTTLS' || $cmd === 'STLS') {
            // Telaen asks for CAPABILITY twice and then logs in, as A0002 to A0004
            fwrite($c, $proto === 'imap'
                ? "$tag OK begin TLS\r\n".($inject ? "* CAPABILITY IMAP4rev1\r\nA0002 OK done\r\n"
                    ."* CAPABILITY IMAP4rev1\r\nA0003 OK done\r\nA0004 OK logged in\r\n" : '')
                : "+OK begin TLS\r\n".($inject ? "+OK\r\n+OK logged in\r\n" : ''));
            if ($mode === 'badtls') {
                fwrite($c, "no TLS here\r\n");
                fread($c, 8192);    // the client's hello
                continue;
            }
            if (@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
                break;
            }
            continue;
        }
        $good = trim($word[$proto === 'imap' ? 2 : 1] ?? '', '"') === 'secret';
        if ($proto === 'pop3') {
            fwrite($c, $cmd === 'PASS' && !$good ? "-ERR wrong password\r\n" : "+OK\r\n");
        } elseif ($cmd === 'CAPABILITY') {
            fwrite($c, "* CAPABILITY IMAP4rev1\r\n$tag OK done\r\n");
        } elseif ($cmd === 'LOGIN') {
            fwrite($c, "$tag ".($good ? 'OK logged in' : 'NO wrong password')."\r\n");
        } else {
            fwrite($c, "$tag OK done\r\n");
        }
    }
    fclose($c);
}
