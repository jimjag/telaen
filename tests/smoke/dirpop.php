<?php

/*
 * A POP3 server over a directory, for what a real one does not do on request.
 * Each file is a message, named <n>.<unique id>, so an id can be given to
 * another one. The directory is read again for each session. With a file named
 * .retr-deletes in it, RETR removes the message, as some servers do.
 *
 *   php dirpop.php <port> <directory>
 */
[, $port, $dir] = $argv;
$srv = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr) ?: exit("$errstr\n");
while ($c = @stream_socket_accept($srv, 60)) {
    clearstatcache();
    $files = array_values(array_filter(scandir($dir), fn ($f) => $f[0] != '.'));
    $del = [];
    fwrite($c, "+OK ready\r\n");
    while (($line = fgets($c)) !== false) {
        [$cmd, $n, $lines] = array_pad(explode(' ', rtrim($line)), 3, '');
        $text = fn () => file_get_contents("$dir/".$files[$n - 1]);
        $reply = function (array|string $lines) use ($c) {
            $all = is_array($lines) ? implode('', array_map(fn ($l) => "$l\r\n", $lines)) : $lines;
            fwrite($c, "+OK\r\n".preg_replace('/^\./m', '..', $all).".\r\n");
        };
        switch ($cmd) {
            case 'CAPA':
                $reply(['UIDL', 'TOP']);
                break;
            case 'UIDL':
                $reply(array_map(fn ($f, $i) => ($i + 1).' '.explode('.', $f)[1], $files, array_keys($files)));
                break;
            case 'LIST':
                $reply(array_map(fn ($f, $i) => ($i + 1).' '.filesize("$dir/$f"), $files, array_keys($files)));
                break;
            case 'TOP':
                [$head, $body] = explode("\r\n\r\n", $text(), 2);
                preg_match_all('/.*\n/', $body, $m);
                $reply("$head\r\n\r\n".implode('', array_slice($m[0], 0, (int) $lines)));
                break;
            case 'RETR':
                $reply($text());
                if (is_file("$dir/.retr-deletes")) {
                    $del[] = $n;
                }
                break;
            case 'DELE':
                $del[] = $n;
                fwrite($c, "+OK\r\n");
                break;
            case 'QUIT':
                foreach ($del as $n) {
                    unlink("$dir/".$files[$n - 1]);
                }
                fwrite($c, "+OK\r\n");
                break 2;
            default:
                fwrite($c, "+OK\r\n");
        }
    }
    fclose($c);
}
