<?php
/*
 * Forwards a port, and drops the connection in the middle of a reply:
 * as soon as the server sends the marker, everything before it is passed on
 * and both sides are closed.
 *
 *   php cutproxy.php <listen-port> <server-port> <marker>
 */
[, $listen, $target, $marker] = $argv;
$srv = stream_socket_server("tcp://127.0.0.1:$listen", $errno, $errstr) ?: exit("$errstr\n");
$pairs = [];    // client id => [client, server]
while (true) {
    $read = [$srv];
    foreach ($pairs as $p) {
        array_push($read, ...$p);
    }
    $w = $e = null;
    stream_select($read, $w, $e, null);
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
            $cut = $r === $s ? strpos((string) $data, $marker) : false;
            if ($cut !== false) {
                fwrite($c, substr($data, 0, $cut));
            }
            if ($data === '' || $data === false || $cut !== false) {
                fclose($c);
                fclose($s);
                unset($pairs[$id]);
            } else {
                fwrite($r === $c ? $s : $c, $data);
            }
            break;
        }
    }
}
