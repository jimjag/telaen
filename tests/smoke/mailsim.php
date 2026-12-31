<?php

/*
 * Minimal POP3 and SMTP servers for smoke-testing Telaen.
 * Not a real mail server: one user, no TLS, and the password is "secret" for POP3.
 *
 *   php mailsim.php <pop3-port> <smtp-port> <fixture-dir> <spool-dir>
 *
 * Messages sent through SMTP are written to <spool-dir>/NNN.eml.
 */
error_reporting(E_ALL);
[, $pop3Port, $smtpPort, $fixtures, $spool] = $argv;

$box = ['INBOX' => []];
$nextUid = 1;
foreach (glob($fixtures.'/*.eml') as $f) {
    $box['INBOX'][] = ['uid' => $nextUid++, 'flags' => [], 'raw' => file_get_contents($f)];
}

$listeners = [];
foreach (['pop3' => $pop3Port, 'smtp' => $smtpPort] as $proto => $port) {
    $s = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
    if (!$s) {
        fwrite(STDERR, "listen $proto:$port failed: $errstr\n");
        exit(1);
    }
    $listeners[(int) $s] = [$s, $proto];
}
fwrite(STDERR, "mailsim ready\n");

$conns = [];   // id => state
while (true) {
    $read = array_column($listeners, 0);
    foreach ($conns as $c) {
        $read[] = $c['sock'];
    }
    $w = $e = null;
    if (!stream_select($read, $w, $e, null)) {
        continue;
    }
    foreach ($read as $r) {
        $id = (int) $r;
        if (isset($listeners[$id])) {
            $sock = stream_socket_accept($r);
            $proto = $listeners[$id][1];
            $conns[(int) $sock] = ['sock' => $sock, 'proto' => $proto, 'buf' => '',
                'dele' => [], 'data' => null];
            send($sock, ['pop3' => '+OK mailsim POP3 ready',
                'smtp' => '220 mailsim ESMTP'][$proto]);
            continue;
        }
        $chunk = fread($r, 65536);
        if ($chunk === '' || $chunk === false) {
            fclose($r);
            unset($conns[$id]);
            continue;
        }
        $conns[$id]['buf'] .= $chunk;
        while (isset($conns[$id])) {
            $c = &$conns[$id];
            $pos = strpos($c['buf'], "\n");
            if ($pos === false) {
                break;
            }
            $line = rtrim(substr($c['buf'], 0, $pos), "\r");
            $c['buf'] = (string) substr($c['buf'], $pos + 1);
            $keep = ('do_'.$c['proto'])($c, $line);
            if (!$keep) {
                fclose($c['sock']);
                unset($c);
                unset($conns[$id]);
                break;
            }
            unset($c);
        }
    }
}

function send($sock, string $line): void
{
    fwrite($sock, $line."\r\n");
}

function headerOf(string $raw): string
{
    $p = strpos($raw, "\r\n\r\n");
    return $p === false ? $raw : substr($raw, 0, $p + 4);
}

function bodyOf(string $raw): string
{
    $p = strpos($raw, "\r\n\r\n");
    return $p === false ? '' : substr($raw, $p + 4);
}

/* ---------------- POP3 ---------------- */

function do_pop3(array &$c, string $line): bool
{
    global $box;
    $s = $c['sock'];
    $msgs = &$box['INBOX'];
    $a = preg_split('/\s+/', trim($line));
    $cmd = strtoupper($a[0]);
    $n = isset($a[1]) ? (int) $a[1] : 0;
    $alive = fn ($i) => isset($msgs[$i - 1]) && !isset($c['dele'][$i]);
    $dot = function (string $text) use ($s) {
        $text = preg_replace('/^\./m', '..', $text);
        if (!str_ends_with($text, "\r\n")) {
            $text .= "\r\n";
        }
        fwrite($s, $text.".\r\n");
    };
    switch ($cmd) {
        case 'CAPA':
            send($s, '+OK Capability list follows');
            $dot("USER\r\nTOP\r\nUIDL\r\n");
            break;
        case 'PASS':    // the only password, as in the test Dovecot
            send($s, ($a[1] ?? '') === 'secret' ? '+OK' : '-ERR wrong password');
            break;
        case 'USER':
        case 'NOOP':
            send($s, '+OK');
            break;
        case 'STAT':
            $cnt = $size = 0;
            foreach ($msgs as $i => $m) {
                if ($alive($i + 1)) {
                    $cnt++;
                    $size += strlen($m['raw']);
                }
            }
            send($s, "+OK $cnt $size");
            break;
        case 'LIST':
        case 'UIDL':
            $val = fn ($m) => $cmd === 'LIST' ? strlen($m['raw']) : 'uid'.$m['uid'];
            if ($n) {
                send($s, $alive($n) ? "+OK $n ".$val($msgs[$n - 1]) : '-ERR no such message');
                break;
            }
            send($s, '+OK');
            $out = '';
            foreach ($msgs as $i => $m) {
                if ($alive($i + 1)) {
                    $out .= ($i + 1).' '.$val($m)."\r\n";
                }
            }
            fwrite($s, $out.".\r\n");
            break;
        case 'RETR':
        case 'TOP':
            if (!$alive($n)) {
                send($s, '-ERR no such message');
                break;
            }
            $raw = $msgs[$n - 1]['raw'];
            if ($cmd === 'TOP') {
                $lines = explode("\r\n", bodyOf($raw));
                $raw = headerOf($raw).implode("\r\n", array_slice($lines, 0, (int) ($a[2] ?? 0)));
            }
            send($s, '+OK '.strlen($raw).' octets');
            $dot($raw);
            break;
        case 'DELE':
            if ($alive($n)) {
                $c['dele'][$n] = true;
                send($s, '+OK deleted');
            } else {
                send($s, '-ERR no such message');
            }
            break;
        case 'RSET':
            $c['dele'] = [];
            send($s, '+OK');
            break;
        case 'QUIT':
            foreach (array_keys($c['dele']) as $i) {
                unset($msgs[$i - 1]);
            }
            $msgs = array_values($msgs);
            send($s, '+OK bye');
            return false;
        default:
            send($s, '-ERR unknown command');
    }
    return true;
}

/* ---------------- SMTP ---------------- */

function do_smtp(array &$c, string $line): bool
{
    global $spool;
    $s = $c['sock'];
    if ($c['data'] !== null) {
        if ($line === '.') {
            $n = count(glob($spool.'/*.eml')) + 1;
            file_put_contents(sprintf('%s/%03d.eml', $spool, $n), $c['data']);
            $c['data'] = null;
            send($s, '250 queued');
        } else {
            $c['data'] .= (str_starts_with($line, '..') ? substr($line, 1) : $line)."\r\n";
        }
        return true;
    }
    if (!empty($c['auth'])) {       // AUTH LOGIN continuation lines
        $c['auth']--;
        send($s, $c['auth'] ? '334 UGFzc3dvcmQ6' : '235 authenticated');
        return true;
    }
    $cmd = strtoupper(strtok($line, ' '));
    switch ($cmd) {
        case 'EHLO':
            send($s, '250-mailsim');
            send($s, '250-AUTH LOGIN PLAIN');
            send($s, '250 8BITMIME');
            break;
        case 'AUTH':
            if (preg_match('/^AUTH\s+LOGIN\s*$/i', $line)) {
                $c['auth'] = 2;
                send($s, '334 VXNlcm5hbWU6');
            } elseif (preg_match('/^AUTH\s+LOGIN\s+\S+/i', $line)) {
                $c['auth'] = 1;
                send($s, '334 UGFzc3dvcmQ6');
            } else {
                send($s, '235 authenticated');
            }
            break;
        case 'DATA':
            $c['data'] = '';
            send($s, '354 go ahead');
            break;
        case 'QUIT':
            send($s, '221 bye');
            return false;
        default:
            send($s, '250 ok');
    }
    return true;
}
