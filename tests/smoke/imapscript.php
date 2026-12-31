<?php

/*
 * An IMAP server that says what it is told to say. It takes a script on stdin
 * (one line, base64 of a serialized array), prints its port, serves one
 * connection after another until stdin is closed, and then prints what was
 * said (serialized: [hrtime, connection, 'C', 'C literal' or 'S', bytes]).
 *
 *   greeting   what to say first
 *   tls        true: TLS from the start
 *   pem        optional: write the certificate (for "localhost") to this file
 *   on         command (without its arguments) => replies: the first time the
 *              first one, and so on; the last one is used from then on.
 *              LITERAL is what to say when the client announces a literal.
 *
 * A reply is a string (%t is the tag; '' is silence) or a list of strings and
 * of READ (take a line from the client), TLS (start it), DROP (hang up) and
 * PAUSE <seconds> (ends early when the client hangs up).
 */
$script = unserialize(base64_decode(fgets(STDIN)), ['allowed_classes' => false]);
$srv = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr) ?: exit("$errstr\n");
if (isset($script['pem'])) {
    makeCertificate($script['pem']);
}
echo substr(strrchr(stream_socket_get_name($srv, false), ':'), 1), "\n";

$log = [];
$used = [];
for ($n = 1; ; $n++) {
    do {
        [$r, $w, $e] = [[$srv, STDIN], null, null];
        stream_select($r, $w, $e, 60) || exit(1);
    } while (!in_array($srv, $r, true) && !feof(STDIN) && fgets(STDIN) !== false);
    if (!in_array($srv, $r, true)) {
        break;
    }
    serve(stream_socket_accept($srv));
}
echo serialize($log);

function serve($c): void
{
    global $script;
    stream_set_timeout($c, 20);
    if (!empty($script['tls']) && !startTls($c)) {
        return;
    }
    if (!say($c, $script['greeting'], '*')) {
        return;
    }
    while (($line = hear($c)) !== null) {
        [$tag, $cmd] = explode(' ', rtrim($line), 2) + [1 => ''];
        while (preg_match('/\{(\d+)(\+?)\}\r\n$/', $line, $m)) {
            if (!$m[2]) {
                $go = $script['on']['LITERAL'] ?? ["+ go\r\n"];
                $say = nextReply('LITERAL', $go);
                if (!say($c, $say, $tag)) {
                    return;
                }
                if (!str_starts_with(is_array($say) ? $say[0] : $say, '+')) {
                    continue 2;
                }
            }
            for ($data = ''; strlen($data) < $m[1] && !feof($c);) {
                $data .= fread($c, $m[1] - strlen($data));
            }
            note('C literal', $data);
            $line = hear($c);
            if ($line === null) {
                return;
            }
        }
        preg_match('/^(UID )?\S*/i', $cmd, $m);
        $name = strtoupper($m[0]);
        if (!say($c, nextReply($name, $script['on'][$name] ?? ["%t OK done\r\n"]), $tag) || $name === 'LOGOUT') {
            return;
        }
    }
}

function nextReply(string $name, array $replies): string|array
{
    global $used;
    $used[$name] = ($used[$name] ?? -1) + 1;

    return $replies[min($used[$name], count($replies) - 1)];
}

/** @return bool false when the connection is over */
function say($c, string|array $reply, string $tag): bool
{
    foreach ((array) $reply as $part) {
        if ($part === 'DROP') {
            note('S', '(hangs up)');

            return false;
        }
        if ($part === 'READ') {
            if (hear($c) === null) {
                return false;
            }
        } elseif ($part === 'TLS') {
            if (!startTls($c)) {
                return false;
            }
        } elseif (preg_match('/^PAUSE ([\d.]+)$/', $part, $m)) {
            note('S', "(pauses for $m[1] s)");
            [$r, $w, $e] = [[$c], null, null];
            stream_select($r, $w, $e, 0, (int) ($m[1] * 1000000));
        } elseif ($part === '') {
            note('S', '(says nothing)');
        } else {
            $part = str_replace('%t', $tag, $part);
            note('S', $part);
            @fwrite($c, $part);
        }
    }

    return true;
}

function hear($c): ?string
{
    $line = fgets($c);
    if ($line === false) {
        return null;
    }
    note('C', $line);

    return $line;
}

function note(string $who, string $bytes): void
{
    global $log, $n;
    $log[] = [hrtime(true), $n, $who, $bytes];
}

function startTls($c): bool
{
    global $script;
    if (!isset($script['pem'])) {
        $script['pem'] = tempnam(sys_get_temp_dir(), 'tln_pem');
        register_shutdown_function(fn () => unlink($script['pem']));
        makeCertificate($script['pem']);
    }
    note('S', '(starts TLS)');
    stream_context_set_option($c, 'ssl', 'local_cert', $script['pem']);

    return @stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true;
}

function makeCertificate(string $file): void
{
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 2);
    openssl_x509_export($cert, $a);
    openssl_pkey_export($key, $b);
    file_put_contents($file, $a.$b);
}
