<?php
/*
 * Minimal POP3, IMAP and SMTP servers for smoke-testing Telaen.
 * Not a real mail server: one user, no TLS, any password.
 *
 *   php mailsim.php <pop3-port> <imap-port> <smtp-port> <fixture-dir> <spool-dir>
 *
 * Messages sent through SMTP are written to <spool-dir>/NNN.eml.
 */
error_reporting(E_ALL);
[, $pop3Port, $imapPort, $smtpPort, $fixtures, $spool] = $argv;

$box = ['INBOX' => [], 'Archive' => []];
$nextUid = 1;
foreach (glob($fixtures.'/*.eml') as $f) {
    $box['INBOX'][] = ['uid' => $nextUid++, 'flags' => [], 'raw' => file_get_contents($f)];
}

$listeners = [];
foreach (['pop3' => $pop3Port, 'imap' => $imapPort, 'smtp' => $smtpPort] as $proto => $port) {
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
            $conns[(int) $sock] = ['sock' => $sock, 'proto' => $proto, 'buf' => '', 'sel' => null,
                'dele' => [], 'literal' => null, 'data' => null];
            send($sock, ['pop3' => '+OK mailsim POP3 ready', 'imap' => '* OK mailsim IMAP4rev1 ready',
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
            if ($c['literal'] !== null) {     // IMAP APPEND literal
                if (strlen($c['buf']) < $c['literal']['n'] + 2) {
                    break;
                }
                $raw = substr($c['buf'], 0, $c['literal']['n']);
                $c['buf'] = (string) substr($c['buf'], $c['literal']['n'] + 2);
                $box[$c['literal']['box']][] = ['uid' => $nextUid++, 'flags' => $c['literal']['flags'], 'raw' => $raw];
                send($c['sock'], $c['literal']['tag'].' OK APPEND completed');
                $c['literal'] = null;
                continue;
            }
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
        case 'USER':
        case 'PASS':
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

/* ---------------- IMAP ---------------- */

function imapSet(string $set, array $msgs, bool $byUid): array
{
    $hits = [];
    $max = $byUid ? ($msgs ? end($msgs)['uid'] : 0) : count($msgs);
    foreach (explode(',', $set) as $part) {
        [$lo, $hi] = array_pad(explode(':', $part, 2), 2, null);
        $lo = $lo === '*' ? $max : (int) $lo;
        $hi = $hi === null ? $lo : ($hi === '*' ? $max : (int) $hi);
        if ($lo > $hi) {
            [$lo, $hi] = [$hi, $lo];
        }
        foreach ($msgs as $i => $m) {
            $key = $byUid ? $m['uid'] : $i + 1;
            if ($key >= $lo && $key <= $hi) {
                $hits[$i] = true;
            }
        }
    }
    ksort($hits);
    return array_keys($hits);
}

function imapStr(string $arg): string
{
    $arg = trim($arg);
    if (strlen($arg) >= 2 && $arg[0] === '"') {
        return stripcslashes(substr($arg, 1, -1));
    }
    return $arg;
}

function do_imap(array &$c, string $line): bool
{
    global $box, $nextUid;
    $s = $c['sock'];
    if (!preg_match('/^(\S+)\s+(UID\s+)?(\S+)\s*(.*)$/i', $line, $m)) {
        send($s, '* BAD cannot parse');
        return true;
    }
    [, $tag, $uidPrefix, $cmd, $args] = $m;
    $byUid = $uidPrefix !== '';
    $cmd = strtoupper($cmd);
    $sel = $c['sel'];
    switch ($cmd) {
        case 'CAPABILITY':
            send($s, '* CAPABILITY IMAP4rev1');
            send($s, "$tag OK CAPABILITY completed");
            break;
        case 'LOGIN':
        case 'NOOP':
        case 'SUBSCRIBE':
        case 'CHECK':
            send($s, "$tag OK $cmd completed");
            break;
        case 'LOGOUT':
            send($s, '* BYE mailsim signing off');
            send($s, "$tag OK LOGOUT completed");
            return false;
        case 'LIST':
        case 'LSUB':
            foreach (array_keys($box) as $name) {
                send($s, "* $cmd (\\HasNoChildren) \".\" \"$name\"");
            }
            send($s, "$tag OK $cmd completed");
            break;
        case 'SELECT':
        case 'EXAMINE':
            $name = imapStr($args);
            $name = strcasecmp($name, 'INBOX') ? $name : 'INBOX';
            if (!isset($box[$name])) {
                send($s, "$tag NO no such mailbox");
                break;
            }
            $c['sel'] = $name;
            send($s, '* '.count($box[$name]).' EXISTS');
            send($s, '* 0 RECENT');
            send($s, '* FLAGS (\\Answered \\Flagged \\Deleted \\Seen \\Draft)');
            send($s, '* OK [UIDVALIDITY 1] UIDs valid');
            send($s, '* OK [UIDNEXT '.$nextUid.'] Predicted next UID');
            send($s, "$tag OK [READ-WRITE] $cmd completed");
            break;
        case 'CREATE':
            $name = imapStr($args);
            if (isset($box[$name])) {
                send($s, "$tag NO mailbox exists");
            } else {
                $box[$name] = [];
                send($s, "$tag OK CREATE completed");
            }
            break;
        case 'DELETE':
            $name = imapStr($args);
            if (!isset($box[$name]) || $name === 'INBOX') {
                send($s, "$tag NO cannot delete");
            } else {
                unset($box[$name]);
                send($s, "$tag OK DELETE completed");
            }
            break;
        case 'APPEND':
            if (!preg_match('/^("(?:[^"\\\\]|\\\\.)*"|\S+)\s*(?:\(([^)]*)\))?\s*(?:"[^"]*")?\s*\{(\d+)\+?\}$/', $args, $am)) {
                send($s, "$tag BAD APPEND syntax");
                break;
            }
            $name = imapStr($am[1]);
            if (!isset($box[$name])) {
                send($s, "$tag NO [TRYCREATE] no such mailbox");
                break;
            }
            $flags = $am[2] === '' ? [] : preg_split('/\s+/', trim($am[2]));
            $c['literal'] = ['tag' => $tag, 'box' => $name, 'flags' => $flags, 'n' => (int) $am[3]];
            send($s, '+ Ready for literal data');
            break;
        case 'EXPUNGE':
        case 'CLOSE':
            if ($sel === null) {
                send($s, "$tag BAD no mailbox selected");
                break;
            }
            for ($i = count($box[$sel]) - 1; $i >= 0; $i--) {
                if (in_array('\\Deleted', $box[$sel][$i]['flags'], true)) {
                    array_splice($box[$sel], $i, 1);
                    if ($cmd === 'EXPUNGE') {
                        send($s, '* '.($i + 1).' EXPUNGE');
                    }
                }
            }
            if ($cmd === 'CLOSE') {
                $c['sel'] = null;
            }
            send($s, "$tag OK $cmd completed");
            break;
        case 'COPY':
            if ($sel === null || !preg_match('/^(\S+)\s+(.+)$/', $args, $cm)) {
                send($s, "$tag BAD COPY");
                break;
            }
            $to = imapStr($cm[2]);
            if (!isset($box[$to])) {
                send($s, "$tag NO [TRYCREATE] no such mailbox");
                break;
            }
            foreach (imapSet($cm[1], $box[$sel], $byUid) as $i) {
                $copy = $box[$sel][$i];
                $copy['uid'] = $nextUid++;
                $box[$to][] = $copy;
            }
            send($s, "$tag OK COPY completed");
            break;
        case 'STORE':
            if ($sel === null || !preg_match('/^(\S+)\s+([+-]?)FLAGS(?:\.SILENT)?\s+\(?([^)]*)\)?$/i', $args, $sm)) {
                send($s, "$tag BAD STORE");
                break;
            }
            $flags = preg_split('/\s+/', trim($sm[3]), -1, PREG_SPLIT_NO_EMPTY);
            foreach (imapSet($sm[1], $box[$sel], $byUid) as $i) {
                $cur = $box[$sel][$i]['flags'];
                $cur = match ($sm[2]) {
                    '+' => array_values(array_unique(array_merge($cur, $flags))),
                    '-' => array_values(array_udiff($cur, $flags, 'strcasecmp')),
                    default => $flags,
                };
                $box[$sel][$i]['flags'] = $cur;
                send($s, '* '.($i + 1).' FETCH (FLAGS ('.implode(' ', $cur).'))');
            }
            send($s, "$tag OK STORE completed");
            break;
        case 'FETCH':
            if ($sel === null || !preg_match('/^(\S+)\s+(.+)$/', $args, $fm)) {
                send($s, "$tag BAD FETCH");
                break;
            }
            $items = strtoupper($fm[2]);
            foreach (imapSet($fm[1], $box[$sel], $byUid) as $i) {
                $msg = &$box[$sel][$i];
                $parts = [];
                $lits = [];
                if ($byUid || str_contains($items, 'UID')) {
                    $parts[] = 'UID '.$msg['uid'];
                }
                if (str_contains($items, 'RFC822.SIZE')) {
                    $parts[] = 'RFC822.SIZE '.strlen($msg['raw']);
                }
                if (preg_match('/BODY(\.PEEK)?\[HEADER\.FIELDS \(([^)]*)\)\]/', $items, $hm)) {
                    $want = array_map('strtolower', preg_split('/\s+/', trim($hm[2])));
                    $out = '';
                    foreach (preg_split('/\r\n(?![ \t])/', rtrim(headerOf($msg['raw']))) as $h) {
                        if (in_array(strtolower(strtok($h, ':')), $want, true)) {
                            $out .= $h."\r\n";
                        }
                    }
                    $lits[] = ['BODY[HEADER.FIELDS ('.$hm[2].')]', $out."\r\n"];
                } elseif (str_contains($items, 'RFC822.HEADER')) {
                    $lits[] = ['RFC822.HEADER', headerOf($msg['raw'])];
                } elseif (preg_match('/BODY(\.PEEK)?\[TEXT\]/', $items, $bm)) {
                    $lits[] = ['BODY[TEXT]', bodyOf($msg['raw'])];
                    if (empty($bm[1]) && !in_array('\\Seen', $msg['flags'], true)) {
                        $msg['flags'][] = '\\Seen';
                    }
                } elseif (preg_match('/BODY(\.PEEK)?\[\]|RFC822(?!\.)/', $items, $bm)) {
                    $lits[] = [str_contains($items, 'BODY') ? 'BODY[]' : 'RFC822', $msg['raw']];
                    if (empty($bm[1]) && !in_array('\\Seen', $msg['flags'], true)) {
                        $msg['flags'][] = '\\Seen';
                    }
                }
                if (str_contains($items, 'FLAGS')) {
                    $parts[] = 'FLAGS ('.implode(' ', $msg['flags']).')';
                }
                $out = '* '.($i + 1).' FETCH ('.implode(' ', $parts);
                foreach ($lits as [$name, $data]) {
                    $out .= ($out[-1] === '(' ? '' : ' ').$name.' {'.strlen($data)."}\r\n".$data;
                }
                send($s, $out.')');
                unset($msg);
            }
            send($s, "$tag OK FETCH completed");
            break;
        default:
            send($s, "$tag BAD unknown command $cmd");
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
