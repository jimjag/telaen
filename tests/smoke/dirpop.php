<?php
/*
 * A POP3 server over a directory, for what a real one does not do on request.
 * Each file is a message, named <n>.<unique id>, so an id can be given to
 * another one. The directory is read again for each session.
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
        [$cmd, $n] = array_pad(explode(' ', rtrim($line)), 2, '');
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
                $reply(strstr($text(), "\r\n\r\n", true)."\r\n\r\n");
                break;
            case 'RETR':
                $reply($text());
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
