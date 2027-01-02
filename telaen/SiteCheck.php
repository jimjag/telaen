<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/

namespace Telaen;

/**
 * What a running site answers to somebody who is not logged in, for
 * scripts/install.php --verify. It uses nothing of Composer, nor of cURL.
 */
final class SiteCheck
{
    /** Paths a server must refuse, whether or not a file is there */
    public const PRIVATE_PATHS = [
        // folders that every copy has: without the rules, a server sends these on to the name with a /
        'inc', 'inc/themes', 'inc/themes/default', 'inc/vendor',
        // the settings, and what editors and upgrades call copies of them
        'inc/config/configv2.php', 'inc/config/configv2.php~', 'inc/config/configv2.php.bak',
        'inc/config/configv2.php.old', 'inc/config/configv2.php.orig', 'inc/config/configv2.php.save',
        'inc/config/configv2.php.new', 'inc/config/configv2.php.txt', 'inc/config/.configv2.php.swp',
        'inc/config/.configv2.php.swo', 'inc/config/#configv2.php#', 'inc/config/configv2.bak',
        'inc/config/configv2.old', 'inc/config/configv2.inc', 'inc/config/configv2-default.php',
        // the settings of 1.x
        'inc/config/config.php', 'inc/config/config.php~', 'inc/config/config.php.bak',
        'inc/config/config.php.old', 'inc/config/.config.php.swp', 'inc/config/config.inc.php',
        'inc/config/config.security.php', 'inc/config/config.security.php.bak',
        'inc/config/config.languages.php', 'inc/config.php', 'inc/config.php.bak',
        'inc/init.php', 'inc/preinit.php', 'inc/langs/en_US.php', 'inc/news/news.system.php',
        'inc/themes/default/config.php', 'inc/themes/default/login.tpl', 'inc/vendor/bootstrap/LICENSE',
        'inc/vendor/tinymce/license.md', 'inc/vendor/fonts/OFL.txt', 'inc/vendor/VENDOR.md',
        'docs/UPGRADE.txt', 'extra/x.php', 'output/x.log', 'patches/x.patch', '.htaccess', '.user.ini',
        'configv2.php.bak', 'configv2.php.old', 'configv2.php~',
        // a page with more after its name: a server without the rules may run it
        'index.php/x'];

    /** Paths that are there only if the web root is a folder too high */
    public const ABOVE_WEB_ROOT = ['include/config/configv2.php', 'include/config/configv2-default.php',
        'composer.json', '.git/config', 'public_html/index.php'];

    private const MOST_FILES = 1000;

    private const MOST_HEADERS = 65536;

    /** When the whole run is to be over */
    private float $until = 0;

    /**
     * @param string $web The web root of this copy, for the names of the other files to ask for
     * @param float $each The seconds one request may take
     * @param float $all The seconds the whole run may take
     */
    public function __construct(
        private string $web,
        private \Closure $problem,
        private \Closure $warning,
        private \Closure $say,
        private float $each = 20,
        private float $all = 300,
    ) {}

    /** @throws \InvalidArgumentException if the address is not one to ask */
    public function run(string $url): void
    {
        [$base, $scheme, $host, $path] = self::address($url);
        $this->until = microtime(true) + $this->all;

        if ($scheme === 'http' && !preg_match('/^(localhost|127(\.\d+){3}|\[::1\])$/iD', $host)) {
            ($this->warning)("$base is not https, so passwords cross the network as they are");
        }
        // the web root may be above what the address gives, so ask from those places too
        $tops = [$base];
        if ($path !== '/') {
            $origin = substr($base, 0, -strlen($path));
            // "..": nginx serves a folder up from an alias whose location has no / at the end
            array_push($tops, "$origin/", $origin.rtrim($path, '/').'../');
            if (preg_match('~^(.*/)public_html/~i', $path, $m)) {
                ($this->warning)("$base names public_html, which should itself be the root of the web server");
                $tops[] = $origin.$m[1];
            }
        }
        $page = $this->loginPage($base);
        if ($page !== null) {
            $this->assets($base, $page);
            $this->refusals(array_values(array_unique($tops)));
        }
        ($this->say)("Only $scheme was asked.");
    }

    /** @return array{string, string, string, string} the address with a / at its end, its scheme, host and path */
    private static function address(string $url): array
    {
        $ok = preg_match('~^(https?)://([a-z0-9._-]+|\[[0-9a-f:.]+\])(:[0-9]{1,5})?(/[a-z0-9/._\~%-]*)?$~iD',
            $url, $m, PREG_UNMATCHED_AS_NULL);
        $port = $ok && $m[3] !== null ? (int) substr($m[3], 1) : null;
        $path = rtrim(preg_replace('~/index\.php$~D', '', $m[4] ?? ''), '/').'/';
        if (!$ok || ($port !== null && ($port < 1 || $port > 65535)) || preg_match('~/(\.|%2e){1,2}/~i', $path)) {
            // not repeated: it may hold a password
            throw new \InvalidArgumentException(
                '--verify takes an address such as https://webmail.example.com/, without a user name, ? or #');
        }
        $scheme = strtolower($m[1]);

        return ["$scheme://$m[2]$m[3]$path", $scheme, $m[2], $path];
    }

    /**
     * Without it the refusals would mean nothing: a server that finds nothing refuses everything
     */
    private function loginPage(string $base): ?string
    {
        $answer = $this->get($base, 262144);
        if (is_string($answer)) {
            $hint = str_contains($answer, 'certificate verify failed')
                ? ' (for an authority of your own: php -d openssl.cafile=FILE scripts/install.php ...)' : '';
            $why = "cannot ask $base: $answer$hint";
        } elseif ($answer['status'] >= 300 && $answer['status'] < 400) {
            $why = "$base redirects to ".($answer['headers']['location'] ?? 'nowhere').'; give --verify the address itself';
        } elseif ($answer['status'] === 503) {
            $why = "$base answers 503; --check and the PHP error log say why";
        } elseif ($answer['status'] !== 200) {
            $why = "$base answers {$answer['status']}";
        } elseif (!str_contains($answer['body'], 'name="f_pass"')) {
            $why = "$base is not the login page of Telaen";
        } else {
            return $answer['body'];
        }
        ($this->problem)("$why; nothing else was asked");

        return null;
    }

    /** The files of inc/ that the login page names */
    private function assets(string $base, string $page): void
    {
        preg_match_all('~(?:href|src)="(inc/[^"?#]+)~', $page, $found);
        $assets = array_unique(preg_grep(Installer::ASSET, $found[1]));
        if (!preg_grep('~\.css$~D', $assets)) {
            ($this->problem)("the login page at $base names no style sheet of inc/");
        }
        $loaded = 0;
        $bare = false;
        foreach ($assets as $asset) {
            $url = $base.self::encode($asset);
            $answer = $this->get($url, 4194304);
            if (is_string($answer)) {
                ($this->problem)("cannot ask $url: $answer");
                continue;
            }
            if ($answer['status'] !== 200) {
                ($this->problem)("$url answers {$answer['status']}; the login page needs it");
                continue;
            }
            // under nosniff a browser refuses a style sheet or a script of another type
            $type = strtolower(trim(explode(';', $answer['headers']['content-type'] ?? '')[0]));
            $wrong = match (pathinfo($asset, PATHINFO_EXTENSION)) {
                'css' => $type !== 'text/css',
                'js' => !str_contains($type, 'javascript'),
                default => $type === 'text/html',
            };
            if ($wrong) {
                ($this->problem)("$url is served as ".($type === '' ? 'no type' : $type));
                continue;
            }
            $loaded++;
            $bare = $bare || !str_contains($answer['headers']['x-content-type-options'] ?? '', 'nosniff');
            $here = "$this->web/$asset";
            if (is_file($here) && $answer['body'] !== @file_get_contents($here)) {
                ($this->warning)("$url is not the file that is here; is the site another release?");
            }
        }
        if ($bare) {
            ($this->warning)('the files of inc/ come without X-Content-Type-Options: nosniff, '
                .'so the server may not use the rules that --server prints');
        }
        ($this->say)("$loaded files of the login page load.");
    }

    /** @param string[] $tops The address of the site, then the places above it */
    private function refusals(array $tops): void
    {
        $base = $tops[0];
        // address => [the place it is asked from, whether it is there only if the web root is too high]
        $urls = [];
        foreach ([...self::PRIVATE_PATHS, ...$this->otherFiles()] as $path) {
            $urls[$base.self::encode($path)] = [$base, false];
        }
        foreach ($tops as $top) {
            // from higher up, public_html/index.php is the login page itself
            $paths = $top === $base ? self::ABOVE_WEB_ROOT : array_diff(self::ABOVE_WEB_ROOT, ['public_html/index.php']);
            foreach ($paths as $path) {
                $urls[$top.self::encode($path)] = [$top, true];
            }
        }
        $refused = $silent = 0;
        $above = false;
        $nothing = [];
        foreach ($urls as $url => [$top, $isAbove]) {
            if (microtime(true) >= $this->until) {
                ($this->problem)("verify took longer than $this->all seconds, so the rest was not asked");
                break;
            }
            $answer = $this->get($url, $isAbove ? 65536 : 0);
            if (is_string($answer)) {
                ($this->problem)("cannot ask $url: $answer");
                if (++$silent === 3) {
                    ($this->problem)('three requests got no answer, so the rest were not asked');
                    break;
                }
                continue;
            }
            if (in_array($answer['status'], [403, 404], true)) {
                $refused++;
                continue;
            }
            // a file, and not what the server says to any name there
            $isFile = $isAbove && $answer['status'] === 200
                && !self::alike($answer, $nothing[$top] ??= $this->get($top.'tln-no-such-file', 65536));
            if ($top === $base) {
                ($this->problem)("$url answers {$answer['status']}; it must answer 403 or 404");
            } elseif ($isFile) {
                // above the site there may be another one, with answers of its own
                ($this->problem)("$url is served");
            } else {
                $refused++;
                continue;
            }
            $above = $above || $isFile;
        }
        if ($above) {
            ($this->problem)('the web server serves a folder above public_html; it must serve public_html alone');
        }
        ($this->say)("$refused of ".count($urls).' private paths are refused.');
    }

    /** Whether an answer is only what the server says for a name that is not there */
    private static function alike(array $answer, array|string $nothing): bool
    {
        if (!is_array($nothing) || $nothing['status'] !== 200) {
            return false;
        }
        $login = fn (array $a) => str_contains($a['body'], 'name="f_pass"');

        return $answer['body'] === $nothing['body'] || ($login($answer) && $login($nothing));
    }

    /**
     * Every file of the web root that the server rules leave out
     * @return string[]
     */
    private function otherFiles(): array
    {
        if (!is_file("$this->web/index.php")) {
            ($this->problem)("$this->web holds no index.php, so the names of other files could not be taken from it");
            return [];
        }
        $root = realpath($this->web);
        $others = $seen = [];
        $folders = [''];
        // walked last, so that a link does not hide the path it leads to
        $linked = [];
        while ($folders || $linked) {
            $folder = $folders ? array_shift($folders) : array_shift($linked);
            $real = realpath("$this->web/$folder");
            // a link may lead back to a folder
            if ($real === false || isset($seen[$real])) {
                continue;
            }
            $seen[$real] = true;
            $entries = @scandir($real);
            // a folder may be listed and still not be entered
            if ($entries === false || !@file_exists("$real/.")) {
                ($this->problem)("public_html/$folder cannot be read, so its files were not asked for; "
                    .'run --verify as a user who can read it');
                continue;
            }
            foreach (array_diff($entries, ['.', '..']) as $name) {
                $path = ltrim("$folder/$name", '/');
                $isFolder = is_dir("$this->web/$path");
                $isLink = is_link("$this->web/$path");
                if ($isFolder && !$isLink) {
                    $folders[] = $path;
                } elseif ($isFolder && str_starts_with(realpath("$this->web/$path").'/', "$root/")) {
                    $linked[] = $path;
                } elseif ($isFolder) {
                    ($this->warning)("public_html/$path is a link out of public_html; what is in it was not asked for");
                }
                if ((!$isFolder || $isLink)
                    && !preg_match('~^[a-z_]+\.php$~D', $path) && !preg_match(Installer::ASSET, $path)) {
                    $others[] = $path;
                }
                if (count($others) > self::MOST_FILES) {
                    ($this->problem)('public_html holds more than '.self::MOST_FILES
                        .' files that are not pages or assets; not all were asked for');
                    break 2;
                }
            }
        }
        ($this->say)(count($others)." other files of $this->web were asked for; "
            .'files that only the server has were not.');

        return $others;
    }

    private static function encode(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * One GET that sends no cookie or password and follows no redirect. The
     * certificate is checked, and no proxy is used.
     * @param int $most How much of the body to read
     * @return array{status:int, headers:array<string,string>, body:string}|string the answer, or why there is none
     */
    private function get(string $url, int $most = 0): array|string
    {
        preg_match('~^(https?)://(\[[^\]]+\]|[^/:]+)(:[0-9]+)?(/.*)$~D', $url, $m);
        [, $scheme, $host, $port, $path] = $m;
        $deadline = min(microtime(true) + $this->each, $this->until);
        $why = [];
        set_error_handler(function (int $number, string $message) use (&$why) {
            $why[] = preg_replace('~^\w+\(\): ~', '', $message);
            return true;
        });
        try {
            $socket = stream_socket_client(
                ($scheme === 'https' ? 'tls' : 'tcp')."://$host".($port ?: ($scheme === 'https' ? ':443' : ':80')),
                $number,
                $error,
                max(0.1, $deadline - microtime(true)),
                STREAM_CLIENT_CONNECT,
                stream_context_create(['ssl' => ['peer_name' => trim($host, '[]')]])
            );
            if ($socket === false) {
                return preg_replace('/\s+/', ' ', implode('; ', $why) ?: $error ?: 'no connection');
            }
            fwrite($socket, "GET $path HTTP/1.1\r\nHost: $host$port\r\nUser-Agent: Telaen-verify\r\n"
                ."Connection: close\r\n\r\n");
            $answer = self::answer($socket, $deadline, $most);
            fclose($socket);

            return $answer;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param resource $socket
     * @return array{status:int, headers:array<string,string>, body:string}|string
     */
    private static function answer($socket, float $deadline, int $most): array|string
    {
        $data = '';
        // false when the time is up, '' when no more will come
        $more = function () use ($socket, $deadline, &$data): bool|string {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return false;
            }
            stream_set_timeout($socket, (int) $left, (int) (fmod($left, 1) * 1000000));
            $piece = (string) fread($socket, 65536);
            if ($piece === '' && stream_get_meta_data($socket)['timed_out']) {
                return false;
            }
            $data .= $piece;

            return $piece === '' && feof($socket) ? '' : true;
        };
        do {
            while (!preg_match('~^(.*?)\r?\n\r?\n~s', $data, $head)) {
                if (strlen($data) > self::MOST_HEADERS) {
                    return 'its headers are too long';
                }
                $read = $more();
                if ($read === false) {
                    return 'no answer in time';
                }
                if ($read === '') {
                    return $data === '' ? 'it hung up without an answer' : 'the answer is not HTTP';
                }
            }
            $data = substr($data, strlen($head[0]));
            $lines = preg_split('~\r?\n~', $head[1]);
            if (!preg_match('~^HTTP/\S+ (\d{3})~', $lines[0], $m)) {
                return 'the answer is not HTTP';
            }
            $status = (int) $m[1];
            // 103 and its like come before the answer
        } while ($status < 200);
        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $name = strtolower($name);
            $headers[$name] = (isset($headers[$name]) ? "$headers[$name], " : '').trim($value);
        }
        $chunked = str_contains(strtolower($headers['transfer-encoding'] ?? ''), 'chunked');
        $length = $chunked || !isset($headers['content-length']) ? null : (int) $headers['content-length'];
        // chunks carry their sizes besides the body
        $wanted = $chunked ? 2 * $most : min($most, $length ?? $most);
        while ($most && strlen($data) < $wanted && !($chunked && str_ends_with($data, "0\r\n\r\n"))) {
            $read = $more();
            if ($read === false) {
                return 'no answer in time';
            }
            if ($read === '') {
                break;
            }
        }
        $body = $chunked ? self::dechunk($data) : $data;

        return ['status' => $status, 'headers' => $headers, 'body' => substr($body, 0, min($most, $length ?? $most))];
    }

    private static function dechunk(string $data): string
    {
        $body = '';
        $at = 0;
        while (preg_match('~\G([0-9a-f]{1,7})[^\n]*\n~i', $data, $m, 0, $at) && ($size = (int) hexdec($m[1])) > 0) {
            $body .= substr($data, $at + strlen($m[0]), $size);
            $at = min(strlen($data), $at + strlen($m[0]) + $size + 2);
        }
        return $body;
    }
}
