<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\Installer;
use Telaen\SiteCheck;

/** --verify asks a running site for what it must serve and what it must refuse */
class SiteCheckTest extends TestCase
{
    use TempDir;

    private const ASSETS = [
        'inc/themes/default/telaen.css' => 'body {}',
        'inc/themes/default/telaen.js' => '"use strict";',
        'inc/themes/default/images/telaen-mark.svg' => '<svg/>',
        'inc/vendor/bootstrap/bootstrap.min.css' => 'p {}',
    ];

    /** A web server; server.json says how it misbehaves */
    private const ROUTER = <<<'ROUTER'
        <?php
        $set = json_decode(file_get_contents(__DIR__.'/server.json'), true);
        $uri = $_SERVER['REQUEST_URI'];
        file_put_contents(__DIR__.'/requests', json_encode([$_SERVER['REQUEST_METHOD'], $uri, getallheaders()])."\n",
            FILE_APPEND);
        $path = rawurldecode($uri);
        $inside = str_starts_with($path, $set['prefix']);
        $path = $inside ? substr($path, strlen($set['prefix'])) : $path;
        foreach ($set['answers'] as $regex => [$status, $headers, $body]) {
            if (preg_match($regex, $path)) {
                http_response_code($status);
                header('Content-Type: text/html');
                array_map('header', $headers);
                echo str_replace('{uri}', $uri, $body);
                return;
            }
        }
        $allowed = preg_match('~^([a-z_]+\.php)?$|^inc/(themes|vendor)/.+\.(css|js|png|svg|woff2)$~D', $path);
        if (!$inside || $set['rules'] && !$allowed) {
            http_response_code(404);
        } elseif ($path === '' || preg_match('~^index\.php(/|$)~', $path)) {
            foreach ($set['assets'] as $asset) {
                echo str_ends_with($asset, '.js') ? "<script src=\"$asset\"></script>\n" : "<link href=\"$asset\">\n";
            }
            echo '<a href="http://elsewhere.invalid/">x</a><input type="password" name="f_pass">';
        } elseif (is_file(__DIR__."/site/public_html/$path")) {
            $types = ['css' => 'text/css', 'js' => 'text/javascript', 'svg' => 'image/svg+xml'];
            header('Content-Type: '.($types[pathinfo($path, PATHINFO_EXTENSION)] ?? 'text/plain'));
            if ($set['nosniff']) {
                header('X-Content-Type-Options: nosniff');
            }
            readfile(__DIR__."/site/public_html/$path");
        } else {
            http_response_code(404);
        }
        ROUTER;

    /** Every path asked of the site, with nothing left over in its web root */
    private const ASKED = [
        '/inc', '/inc/themes', '/inc/themes/default', '/inc/vendor',
        '/inc/config/configv2.php', '/inc/config/configv2.php~', '/inc/config/configv2.php.bak',
        '/inc/config/configv2.php.old', '/inc/config/configv2.php.orig', '/inc/config/configv2.php.save',
        '/inc/config/configv2.php.new', '/inc/config/configv2.php.txt', '/inc/config/.configv2.php.swp',
        '/inc/config/.configv2.php.swo', '/inc/config/%23configv2.php%23', '/inc/config/configv2.bak',
        '/inc/config/configv2.old', '/inc/config/configv2.inc', '/inc/config/configv2-default.php',
        '/inc/config/config.php', '/inc/config/config.php~', '/inc/config/config.php.bak',
        '/inc/config/config.php.old', '/inc/config/.config.php.swp', '/inc/config/config.inc.php',
        '/inc/config/config.security.php', '/inc/config/config.security.php.bak',
        '/inc/config/config.languages.php', '/inc/config.php', '/inc/config.php.bak',
        '/inc/init.php', '/inc/preinit.php', '/inc/langs/en_US.php', '/inc/news/news.system.php',
        '/inc/themes/default/config.php', '/inc/themes/default/login.tpl', '/inc/vendor/bootstrap/LICENSE',
        '/inc/vendor/tinymce/license.md', '/inc/vendor/fonts/OFL.txt', '/inc/vendor/VENDOR.md',
        '/docs/UPGRADE.txt', '/extra/x.php', '/output/x.log', '/patches/x.patch', '/.htaccess', '/.user.ini',
        '/configv2.php.bak', '/configv2.php.old', '/configv2.php~', '/index.php/x',
        '/include/config/configv2.php', '/include/config/configv2-default.php', '/composer.json', '/.git/config',
        '/public_html/index.php',
    ];

    /** A server for what php -S cannot do; its argument says which */
    private const RAW = <<<'RAW'
        <?php
        $s = stream_socket_server('tcp://127.0.0.1:0');
        echo substr(strrchr(stream_socket_get_name($s, false), ':'), 1), "\n";
        $mode = $argv[1];
        $chunked = fn (string $type, string $body) => "HTTP/1.1 200 OK\r\nContent-Type: $type\r\n"
            ."X-Content-Type-Options: nosniff\r\nTransfer-Encoding: chunked\r\n\r\n"
            .implode('', array_map(fn ($c) => dechex(strlen($c))."\r\n$c\r\n", str_split($body, 3)))."0\r\n\r\n";
        while ($c = stream_socket_accept($s, 10)) {
            $first = (string) fgets($c);
            while (!in_array(fgets($c), ["\r\n", false], true));
            $home = str_starts_with($first, 'GET / ');
            $login = "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n<input name=\"f_pass\">";
            if ($mode === 'silent') {
                sleep(8);
            } elseif ($mode === 'trickle') {
                fwrite($c, "HTTP/1.1 200 OK\r\nX: ");
                for ($i = 0; $i < 40 && @fwrite($c, 'a'); $i++) {
                    usleep(200000);
                }
            } elseif ($mode === 'flood') {
                fwrite($c, "HTTP/1.1 200 OK\r\n");
                for ($i = 0; $i < 100000 && @fwrite($c, 'X: '.str_repeat('a', 1000)."\r\n"); $i++);
            } elseif ($mode === 'slow') {
                usleep($home ? 0 : 300000);
                @fwrite($c, $home ? $login : "HTTP/1.1 404 Not Found\r\n\r\n");
            } elseif ($mode === 'chunked') {
                $path = explode(' ', $first)[1];
                fwrite($c, "HTTP/1.1 103 Early Hints\r\nLink: </x>\r\n\r\n");
                fwrite($c, match ($path) {
                    '/' => $chunked('text/html', '<link href="inc/themes/default/telaen.css"><input name="f_pass">'),
                    '/inc/themes/default/telaen.css' => $chunked('text/css', 'body {}'),
                    default => "HTTP/1.1 404 Not Found\r\n\r\n",
                });
            } elseif ($home) {
                // and hangs up on the rest
                fwrite($c, $login);
            }
            fclose($c);
        }
        RAW;

    private string $dir;
    private string $site;
    private string $out = '';
    private $server = null;

    protected function setUp(): void
    {
        $this->dir = realpath(self::makeTempDir('verify'));
        $this->site = "$this->dir/site";
        foreach (self::ASSETS as $file => $text) {
            $this->put($file, $text);
        }
        $this->put('index.php', '<?php');
    }

    protected function tearDown(): void
    {
        $this->stop();
        self::removeTree($this->dir);
    }

    private function put(string $file, string $text = 'x'): void
    {
        $path = "$this->site/public_html/$file";
        is_dir(dirname($path)) || mkdir(dirname($path), 0755, true);
        file_put_contents($path, $text);
    }

    /** @return string its address, with no / at the end */
    private function serve(array $set = []): string
    {
        $this->stop();
        file_put_contents("$this->dir/router.php", self::ROUTER);
        file_put_contents("$this->dir/server.json", json_encode($set + ['rules' => true, 'nosniff' => true,
            'prefix' => '/', 'answers' => [], 'assets' => array_keys(self::ASSETS)]));
        $port = self::freePort();
        $this->server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $this->dir, "$this->dir/router.php"],
            [2 => ['file', "$this->dir/server.log", 'w']], $pipes);
        for ($i = 0; !($c = @stream_socket_client("tcp://127.0.0.1:$port")); $i++) {
            $this->assertLessThan(500, $i, 'the server did not start');
            usleep(10000);
        }
        fclose($c);

        return "http://127.0.0.1:$port";
    }

    private function stop(): void
    {
        if ($this->server) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
    }

    private static function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
        fclose($s);

        return $port;
    }

    /** @return string the address of a server of self::RAW */
    private function raw(string $mode): string
    {
        $this->stop();
        file_put_contents("$this->dir/raw.php", self::RAW);
        $this->server = proc_open([PHP_BINARY, "$this->dir/raw.php", $mode], [1 => ['pipe', 'w']], $pipes);

        return 'http://127.0.0.1:'.(int) fgets($pipes[1]).'/';
    }

    /** @return float the seconds it took; what was said is in $this->out */
    private function limited(string $url, float $each, float $all): float
    {
        $this->out = '';
        $note = fn (string $kind) => function (string $line) use ($kind) {
            $this->out .= "$kind$line\n";
        };
        $start = microtime(true);
        (new SiteCheck("$this->site/public_html", $note('problem: '), $note('warning: '), $note(''), $each, $all))
            ->run($url);

        return microtime(true) - $start;
    }

    private function verify(string $url, ?string $root = null): int
    {
        $streams = [fopen('php://memory', 'r+'), fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        $status = (new Installer($root ?? $this->site, ...$streams))->run(["--verify=$url"]);
        $this->out = stream_get_contents($streams[1], -1, 0).stream_get_contents($streams[2], -1, 0);

        return $status;
    }

    /** @return list<array{string, string, array<string, string>}> what the server was asked */
    private function requests(): array
    {
        $log = "$this->dir/requests";

        return is_file($log) ? array_map(fn ($line) => json_decode($line, true), file($log)) : [];
    }

    private function assertSaid(string $text): void
    {
        $this->assertStringContainsString($text, $this->out);
    }

    private function problems(): array
    {
        return array_values(preg_grep('/^problem: /', explode("\n", $this->out)));
    }

    public function testASiteWithTheRulesPasses(): void
    {
        $this->put('inc/config/configv2.php~');
        $this->put('inc/themes/mine/login.tpl');
        $this->assertSame(0, $this->verify($this->serve().'/'), $this->out);
        $this->assertSaid('No problems found.');
        $this->assertSaid('4 files of the login page load.');
        $this->assertStringNotContainsString('warning:', $this->out);

        $asked = array_column($this->requests(), 1);
        foreach (['/inc/config/configv2.php', '/inc/config/%23configv2.php%23', '/inc/config/configv2.php~',
            '/inc/themes/mine/login.tpl', '/include/config/configv2-default.php', '/composer.json', '/.git/config',
            '/index.php/x', '/inc/vendor/bootstrap/bootstrap.min.css'] as $path) {
            $this->assertContains($path, $asked);
        }
    }

    public function testNothingOfThisMachineIsSent(): void
    {
        $url = $this->serve();
        ini_set('from', 'admin@this-machine.invalid');
        ini_set('user_agent', 'something of php.ini');
        try {
            $this->verify($url);
        } finally {
            ini_restore('from');
            ini_restore('user_agent');
        }
        $this->assertNotEmpty($this->requests());
        foreach ($this->requests() as [$method, , $headers]) {
            $this->assertSame('GET', $method);
            // PHP sends the header empty once its address is taken away
            $this->assertSame('', $headers['From'] ?? '');
            unset($headers['From']);
            $this->assertSame(['Host' => substr($url, 7), 'User-Agent' => 'Telaen-verify', 'Connection' => 'close'],
                $headers);
        }
    }

    public function testAServerThatBlocksNothingFails(): void
    {
        $url = $this->serve(['rules' => false]);
        $this->put('inc/config/configv2.php~');
        $this->put('inc/themes/mine/login.tpl');
        $this->assertSame(1, $this->verify($url));
        $this->assertSaid("$url/inc/config/configv2.php~ answers 200");
        $this->assertSaid("$url/inc/themes/mine/login.tpl answers 200");
        $this->assertSaid("$url/index.php/x answers 200");
        $this->assertCount(3, $this->problems(), $this->out);
    }

    public function testAFolderThatRedirectsShowsThatThereAreNoRules(): void
    {
        // what nginx and Apache answer without rules, where a page with more after its name is not run
        $url = $this->serve(['rules' => false, 'answers' => [
            '~^index\.php/~' => [404, [], ''],
            '~^inc(/themes(/default)?|/vendor)?$~' => [301, ['Location: /x/'], ''],
        ]]);
        $this->assertSame(1, $this->verify($url));
        $this->assertSame(array_map(fn ($f) => "problem: $url/$f answers 301; it must answer 403 or 404",
            ['inc', 'inc/themes', 'inc/themes/default', 'inc/vendor']), $this->problems());
        $this->assertStringNotContainsString('above public_html', $this->out);
    }

    public function testAServerThatBlocksNothingFailsWithNothingToFind(): void
    {
        $url = $this->serve(['rules' => false, 'nosniff' => false]);
        $this->assertSame(1, $this->verify($url));
        $this->assertSame(["problem: $url/index.php/x answers 200; it must answer 403 or 404"], $this->problems());
    }

    public function testEveryOtherFileOfTheWebRootIsAskedFor(): void
    {
        $this->put('old copy#1/100%.zip');
        $this->put('Config.PHP');
        $this->assertSame(0, $this->verify($this->serve()), $this->out);
        $asked = array_column($this->requests(), 1);
        foreach (['/old%20copy%231/100%25.zip', '/Config.PHP'] as $path) {
            $this->assertContains($path, $asked);
        }
        $this->assertSaid('2 other files');
        $this->assertSaid('files that only the server has were not');
    }

    public function testALinkOutOfTheWebRootIsNotFollowed(): void
    {
        mkdir("$this->dir/elsewhere");
        file_put_contents("$this->dir/elsewhere/salary.xls", 'x');
        symlink("$this->dir/elsewhere", "$this->site/public_html/backup");
        $this->assertSame(0, $this->verify($this->serve()), $this->out);
        $asked = array_column($this->requests(), 1);
        $this->assertContains('/backup', $asked);
        $this->assertNotContains('/backup/salary.xls', $asked);
        $this->assertSaid('warning: public_html/backup is a link out of public_html');
    }

    public static function lockedFolders(): array
    {
        return ['not to be read' => [0000], 'not to be entered' => [0400]];
    }

    #[DataProvider('lockedFolders')]
    public function testAFolderThatCannotBeReadDoesNotPass(int $mode): void
    {
        $this->put('old/dump.sql');
        chmod("$this->site/public_html/old", $mode);
        try {
            if (@file_exists("$this->site/public_html/old/.")) {
                $this->markTestSkipped('needs a user that file permissions apply to');
            }
            $this->assertSame(1, $this->verify($this->serve()), $this->out);
            $this->assertSaid('problem: public_html/old cannot be read');
        } finally {
            chmod("$this->site/public_html/old", 0755);
        }
    }

    public function testNoWebRootToTakeNamesFromDoesNotPass(): void
    {
        $url = $this->serve();
        mkdir("$this->dir/empty/public_html", 0755, true);
        foreach (['nowhere', 'empty'] as $root) {
            $this->assertSame(1, $this->verify($url, "$this->dir/$root"), $this->out);
            $this->assertSaid('holds no index.php');
        }
    }

    public function testExactlyThesePathsAreAsked(): void
    {
        $this->assertSame(0, $this->verify($this->serve()), $this->out);
        $asked = array_column($this->requests(), 1);
        $expected = [...self::ASKED, '/', ...array_map(fn ($a) => "/$a", array_keys(self::ASSETS))];
        sort($asked);
        sort($expected);
        $this->assertSame($expected, $asked);
    }

    public function testALinkThatLoopsEnds(): void
    {
        symlink("$this->site/public_html", "$this->site/public_html/again");
        $this->assertSame(0, $this->verify($this->serve()), $this->out);
        // the link is one more name to ask for, and the login page one more request
        $this->assertCount(count(self::ASKED) + count(self::ASSETS) + 2, $this->requests());
    }

    public function testALinkDoesNotHideThePathItLeadsTo(): void
    {
        $this->put('inc/themes/mine/login.tpl');
        symlink("$this->site/public_html/inc", "$this->site/public_html/a");
        $this->assertSame(0, $this->verify($this->serve()), $this->out);
        $this->assertContains('/inc/themes/mine/login.tpl', array_column($this->requests(), 1));
    }

    public function testTooManyFilesToAskForDoNotPass(): void
    {
        for ($i = 0; $i <= 1000; $i++) {
            $this->put("many/$i.bak");
        }
        $this->assertSame(1, $this->verify($this->serve()));
        $this->assertSaid('more than 1000 files');
    }

    public static function brokenSites(): array
    {
        return [
            'not found, whatever is asked' => [[404, [], 'no'], 'answers 404'],
            'the same page, whatever is asked' => [[200, [], '<h1>Welcome</h1>'], 'is not the login page'],
            'a proxy that has no site behind it' => [[502, [], 'bad gateway'], 'answers 502'],
            'Telaen is not set up' => [[503, [], 'Telaen is not ready.'], '--check'],
            'a redirect' => [[301, ['Location: https://example.invalid/'], ''], 'redirects to https://example.invalid/'],
        ];
    }

    #[DataProvider('brokenSites')]
    public function testNothingMoreIsAskedWithoutALoginPage(array $answer, string $said): void
    {
        $this->assertSame(1, $this->verify($this->serve(['answers' => ['~~' => $answer]])));
        $this->assertSaid($said);
        $this->assertSaid('nothing else was asked');
        $this->assertCount(1, $this->requests());
    }

    public static function notRefusals(): array
    {
        return [
            [200, []], [204, []], [301, ['Location: /index.php']], [302, ['Location: /']], [400, []], [401, []],
            [500, []], [502, []],
        ];
    }

    #[DataProvider('notRefusals')]
    public function testOnly403And404Refuse(int $status, array $headers): void
    {
        $url = $this->serve(['answers' => ['~^docs/UPGRADE\.txt$~' => [$status, $headers, '']]]);
        $this->assertSame(1, $this->verify($url));
        $this->assertSame(["problem: $url/docs/UPGRADE.txt answers $status; it must answer 403 or 404"],
            $this->problems());
    }

    public function test403Refuses(): void
    {
        $this->assertSame(0, $this->verify($this->serve(['rules' => false,
            'answers' => ['~^(?!$|inc/(themes|vendor)/)~' => [403, [], '']]])), $this->out);
    }

    public function testAnAssetThatDoesNotLoadFails(): void
    {
        $url = $this->serve(['answers' => ['~telaen\.js$~' => [404, [], '']]]);
        $this->assertSame(1, $this->verify($url));
        $this->assertSaid("$url/inc/themes/default/telaen.js answers 404");
    }

    public function testAnAssetThatIsAPageFails(): void
    {
        $url = $this->serve(['answers' => ['~\.(css|js|svg)$~' => [200, [], '<h1>sorry</h1>']]]);
        $this->assertSame(1, $this->verify($url));
        $this->assertSaid('telaen.css is served as text/html');
        $this->assertSaid('telaen-mark.svg is served as text/html');
    }

    public function testALoginPageWithoutAStyleSheetFails(): void
    {
        $this->assertSame(1, $this->verify($this->serve(['assets' => []])));
        $this->assertSaid('no style sheet');
    }

    public function testAnotherReleaseAndNoNosniffOnlyWarn(): void
    {
        $url = $this->serve(['nosniff' => false,
            'answers' => ['~telaen\.css$~' => [200, ['Content-Type: text/css'], 'newer']]]);
        $this->assertSame(0, $this->verify($url), $this->out);
        $this->assertSaid('nosniff');
        $this->assertSaid('telaen.css is not the file that is here');
    }

    public function testASiteUnderAPath(): void
    {
        $url = $this->serve(['prefix' => '/mail/web/']);
        foreach (['/mail/web', '/mail/web/', '/mail/web/index.php'] as $path) {
            $this->assertSame(0, $this->verify($url.$path), "$path\n$this->out");
        }
        $outside = array_values(array_unique(preg_grep('~^/mail/web/~', array_column($this->requests(), 1),
            PREG_GREP_INVERT)));
        sort($outside);
        $expected = [];
        foreach (['/', '/mail/web../'] as $top) {
            foreach (['include/config/configv2.php', 'include/config/configv2-default.php', 'composer.json',
                '.git/config'] as $file) {
                $expected[] = $top.$file;
            }
        }
        sort($expected);
        $this->assertSame($expected, $outside);
    }

    public static function aboveAPath(): array
    {
        return [
            'an alias without its slash' => ['/webmail../include/config/configv2.php'],
            'the same, for another file' => ['/webmail../composer.json'],
            'the host root is the project folder' => ['/composer.json'],
        ];
    }

    #[DataProvider('aboveAPath')]
    public function testWhatIsAboveAPathIsCaught(string $leak): void
    {
        $url = $this->serve(['prefix' => '/webmail/',
            'answers' => ['~^'.preg_quote($leak).'$~' => [200, [], 'Direct access not permitted']]]);
        $this->assertSame(1, $this->verify("$url/webmail/"));
        $this->assertSame(["problem: $url$leak is served",
            'problem: the web server serves a folder above public_html; it must serve public_html alone'],
            $this->problems());
    }

    public static function otherSites(): array
    {
        return [
            'answers any name' => [[200, [], '<h1>Welcome</h1>']],
            'sends any name elsewhere' => [[301, ['Location: /webmail/'], '']],
            'shows the login page for any name' => [[200, [], '<p>{uri}</p><input name="f_pass">']],
        ];
    }

    #[DataProvider('otherSites')]
    public function testAnotherSiteAtTheHostRootDoesNotFail(array $answer): void
    {
        $url = $this->serve(['prefix' => '/webmail/', 'answers' => ['~^/(?!webmail/)~' => $answer]]);
        $this->assertSame(0, $this->verify("$url/webmail/"), $this->out);
    }

    public function testNoFolderAboveIsClaimedWhenEveryPathShowsTheLoginPage(): void
    {
        $url = $this->serve(['answers' => ['~^(?!$|inc/.+\.(css|js|svg)$)~' => [200, [], '<p>{uri}</p><input name="f_pass">']]]);
        $this->assertSame(1, $this->verify($url));
        $this->assertSaid("$url/composer.json answers 200");
        $this->assertStringNotContainsString('above public_html', $this->out);
    }

    public function testNoFolderAboveIsClaimedForAnotherPath(): void
    {
        $url = $this->serve(['answers' => ['~^docs/~' => [200, [], 'x']]]);
        $this->assertSame(1, $this->verify($url));
        $this->assertStringNotContainsString('above public_html', $this->out);
    }

    public function testAboveAnAddressThroughPublicHtmlIsAskedToo(): void
    {
        $url = $this->serve(['prefix' => '/telaen/public_html/']);
        $this->assertSame(0, $this->verify("$url/telaen/public_html/"), $this->out);
        $this->assertSaid('warning:');
        $this->assertContains('/telaen/composer.json', array_column($this->requests(), 1));

        $url = $this->serve(['prefix' => '/telaen/public_html/',
            'answers' => ['~^/telaen/composer\.json$~' => [200, [], '{}']]]);
        $this->assertSame(1, $this->verify("$url/telaen/public_html/"));
        $this->assertSaid("$url/telaen/composer.json is served");
        $this->assertSaid('a folder above public_html');
    }

    public function testAWebRootAFolderTooHighIsNamed(): void
    {
        $url = $this->serve(['answers' => ['~^include/config/~' => [200, [], 'Direct access not permitted']]]);
        $this->assertSame(1, $this->verify($url));
        $this->assertSaid('a folder above public_html');
        $this->assertStringNotContainsString('Direct access', $this->out);
    }

    public static function badAddresses(): array
    {
        $addresses = [
            '', 'webmail.example.com', 'ftp://127.0.0.1/', 'file:///etc/passwd', 'php://filter', 'https://',
            'https://me:secret@127.0.0.1/', 'https://me@127.0.0.1/', 'https://127.0.0.1/?x=1', 'https://127.0.0.1/#x',
            'https://127.0.0.1/a b', "https://127.0.0.1/\r\nCookie: a=b", 'https://127.0.0.1/a/../b',
            'https://127.0.0.1:0/', 'https://127.0.0.1:65536/', "https://127.0.0.1/\n",
        ];

        return array_map(fn ($a) => [$a], $addresses);
    }

    #[DataProvider('badAddresses')]
    public function testABadAddressIsNotAsked(string $url): void
    {
        $this->assertSame(2, $this->verify($url), $this->out);
        $this->assertSaid('--verify takes an address');
        $this->assertStringNotContainsString('secret', $this->out);
    }

    public function testNoAnswerIsNoRefusal(): void
    {
        $this->assertSame(1, $this->verify($this->raw('hangup')));
        $this->assertCount(3, preg_grep('/^problem: cannot ask /', $this->problems()), $this->out);
        $this->assertSaid('the rest were not asked');
        $this->assertSaid('0 of ');
    }

    public function testChunkedAnswersAreRead(): void
    {
        $this->assertSame(0, $this->verify($this->raw('chunked')), $this->out);
        $this->assertSaid('1 files of the login page load.');
        $this->assertStringNotContainsString('warning:', $this->out);
    }

    public static function endless(): array
    {
        return [
            'says nothing' => ['silent', 'no answer in time'],
            'one byte at a time' => ['trickle', 'no answer in time'],
            'headers without end' => ['flood', 'its headers are too long'],
        ];
    }

    #[DataProvider('endless')]
    public function testAnAnswerThatDoesNotEndIsGivenUp(string $mode, string $said): void
    {
        $this->assertLessThan(5, $this->limited($this->raw($mode), 1, 60), $this->out);
        $this->assertSaid($said);
    }

    public function testTheWholeRunHasALimit(): void
    {
        $this->assertLessThan(5, $this->limited($this->raw('slow'), 5, 1.5), $this->out);
        $this->assertSaid('problem: verify took longer than 1.5 seconds, so the rest was not asked');
    }

    public function testPlainHttpToAnotherNameWarns(): void
    {
        // another way to write 127.0.0.1
        $url = str_replace('127.0.0.1', '127.1', $this->serve());
        $this->assertSame(0, $this->verify($url), $this->out);
        $this->assertSaid('is not https');
        $this->assertSaid('Only http was asked.');
    }

    public function testNoServer(): void
    {
        $port = self::freePort();
        $this->assertSame(1, $this->verify("http://127.0.0.1:$port/"));
        $this->assertSaid("cannot ask http://127.0.0.1:$port/");
        $this->assertSaid('refused');
    }

    /** @return array{int, string} a TLS server's port, and its certificate */
    private function tlsServer(string $name): array
    {
        $this->stop();
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => $name], $key), null, $key, 2);
        openssl_x509_export($cert, $pem);
        openssl_pkey_export($key, $private);
        file_put_contents("$this->dir/pem", $pem.$private);
        $this->server = proc_open([PHP_BINARY, __DIR__.'/smoke/tlssim.php', 'imap', 'ssl', '1.3', "$this->dir/pem"],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        return [(int) fgets($pipes[1]), "$this->dir/pem"];
    }

    public function testAnUntrustedCertificateFails(): void
    {
        [$port] = $this->tlsServer('127.0.0.1');
        $this->assertSame(1, $this->verify("https://127.0.0.1:$port/"));
        $this->assertSaid('certificate verify failed');
        $this->assertSaid('openssl.cafile');
    }

    public static function names(): array
    {
        // the first shows that the certificate is trusted, so that only the name refuses the second
        return [['127.0.0.1', 'the answer is not HTTP'], ['other.invalid', 'did not match']];
    }

    #[DataProvider('names')]
    public function testTheCertificateMustBeForTheName(string $name, string $said): void
    {
        [$port, $pem] = $this->tlsServer($name);
        // openssl.cafile cannot be set from here
        exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-d', "openssl.cafile=$pem",
            dirname(__DIR__).'/scripts/install.php', "--verify=https://127.0.0.1:$port/"])), $out, $status);
        $this->out = implode("\n", $out);
        $this->assertSame(1, $status, $this->out);
        $this->assertSaid($said);
        $this->assertStringNotContainsString('openssl.cafile', $this->out);
    }
}
