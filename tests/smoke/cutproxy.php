<?php

/*
 * Forwards a port, and drops the connection in the middle of a reply:
 * as soon as the server sends the marker, everything before it is passed on
 * and both sides are closed. Given a delay, it instead holds back the first
 * reply with the marker in it for that many seconds.
 *
 *   php cutproxy.php <listen-port> <server-port> <marker> [delay]
 */
[, $listen, $target, $marker] = $argv;
$delay = (float) ($argv[4] ?? 0);
$late = null;       // [when, client, data] being held back
$held = false;
$srv = stream_socket_server("tcp://127.0.0.1:$listen", $errno, $errstr) ?: exit("$errstr\n");
$pairs = [];    // client id => [client, server]
while (true) {
    $read = [$srv];
    foreach ($pairs as $p) {
        array_push($read, ...$p);
    }
    $w = $e = null;
    stream_select($read, $w, $e, $late ? 0 : null, $late ? 50000 : null);
    if ($late && microtime(true) >= $late[0]) {
        if (is_resource($late[1])) {
            @fwrite($late[1], $late[2]);
        }
        $late = null;
    }
    foreach ($read as $r) {
        if ($r === $srv) {
            $c = stream_socket_accept($srv);
            $pairs[(int) $c] = [$c, stream_socket_client("tcp://127.0.0.1:$target")];
            continue;
        }
        foreach ($pairs as $id => [$c, $s]) {
            if ($r !== $c && $r !== $s) {
                continue;
            }
            $data = fread($r, 65536);
            if ($late && $r === $s && $late[1] === $c && $data !== '' && $data !== false) {
                $late[2] .= $data;      // replies stay in order
                break;
            }
            $cut = $r === $s ? strpos((string) $data, $marker) : false;
            if ($cut !== false && $delay) {
                if (!$held) {
                    [$held, $late] = [true, [microtime(true) + $delay, $c, $data]];
                    break;
                }
                $cut = false;
            }
            if ($cut !== false) {
                fwrite($c, substr($data, 0, $cut));
            }
            if ($data === '' || $data === false || $cut !== false) {
                fclose($c);
                fclose($s);
                unset($pairs[$id]);
            } else {
                @fwrite($r === $c ? $s : $c, $data);
            }
            break;
        }
    }
}
