<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\SiteCheck;

/**
 * The templates in scripts/webserver/ serve pages and assets and nothing else.
 * This reads their patterns; tests/smoke/webserver.sh runs the real servers.
 */
class ServerTemplatesTest extends TestCase
{
    private const ASSET_TYPES = ['css', 'js', 'png', 'svg', 'gif', 'jpg', 'jpeg', 'webp', 'ico', 'woff2'];

    private static function template(string $file): string
    {
        $path = dirname(__DIR__)."/scripts/webserver/$file";
        self::assertFileExists($path);

        return file_get_contents($path);
    }

    /** @return list<string> the first group of every match, of which there must be $count */
    private static function find(string $regex, string $text, int $count): array
    {
        self::assertSame($count, preg_match_all($regex, $text, $m), "matches of $regex");

        return $m[1];
    }

    /** What a server does with a clean path: 'php', 'file' or '404' */
    private static function answer(string $server, string $path): string
    {
        switch ($server) {
            case 'apache':
                $conf = self::template('apache.conf');
                [$blocked] = self::find('/^\s*RedirectMatch 404 "([^"]+)"$/m', $conf, 1);
                [$php] = self::find('/<FilesMatch "([^"]*php[^"]*)">\s*SetHandler "proxy:unix:/', $conf, 1);
                if (preg_match("#$blocked#", $path)) {
                    return '404';
                }

                return $path === '/' || preg_match("#$php#", $path) ? 'php' : 'file';
            case 'nginx':
                $conf = self::template('nginx.conf');
                [$page, $asset] = self::find('/^\s*location ~ (\S+) \{/m', $conf, 2);
                self::find('/^\s*location = \/ \{ (index index\.php;) \}/m', $conf, 1);
                self::find('/^\s*location \/ \{ (return 404;) \}/m', $conf, 1);
                self::find('/^\s*(location) /m', $conf, 4);
                break;
            default:
                $conf = self::template('Caddyfile');
                [$page, $asset] = self::find('/^\s*@\w+ path_regexp (\S+)$/m', $conf, 2);
                self::find('/^\s*(handle)\b/m', $conf, 3);
                self::find('/^\s*handle \{\s*(respond 404)\s*\}/m', $conf, 1);
        }
        if ($path === '/' || preg_match("#$page#", $path)) {
            return 'php';
        }

        return preg_match("#$asset#", $path) ? 'file' : '404';
    }

    private static function assertAllAnswer(string $expected, string $path): void
    {
        foreach (['apache', 'nginx', 'caddy'] as $server) {
            self::assertSame($expected, self::answer($server, $path), "$server: $path");
        }
    }

    /** @return list<string> every file of the web root, as a URL path */
    private static function webRootFiles(): array
    {
        $root = dirname(__DIR__).'/public_html';
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $files[] = substr($f->getPathname(), strlen($root));
        }

        return $files;
    }

    public function testEveryPageRunsAsPhp(): void
    {
        $pages = array_map('basename', glob(dirname(__DIR__).'/public_html/*.php'));
        $this->assertContains('index.php', $pages);
        self::assertAllAnswer('php', '/');
        foreach ($pages as $page) {
            self::assertAllAnswer('php', "/$page");
        }
    }

    public function testEveryBrowserFileIsServed(): void
    {
        $assets = preg_grep('#^/inc/(themes|vendor)/.+\.('.implode('|', self::ASSET_TYPES).')$#', self::webRootFiles());
        foreach (['css', 'js', 'png', 'svg', 'woff2'] as $type) {
            $this->assertNotEmpty(preg_grep("/\\.$type$/", $assets), "no .$type file found");
        }
        foreach ($assets as $path) {
            self::assertAllAnswer('file', $path);
        }
        // a local theme may bring other kinds of picture
        foreach (self::ASSET_TYPES as $type) {
            self::assertAllAnswer('file', "/inc/themes/mine-2/images/a.b_c.$type");
        }
    }

    public static function privatePaths(): array
    {
        $paths = [
            '/inc/config/configv2.php', '/inc/config/configv2.php~', '/inc/config/configv2.php.bak',
            '/inc/config/.configv2.php.swp', '/inc/config/#configv2.php#', '/inc/config/configv2-default.php',
            '/inc/config/config.php.default', '/inc/init.php', '/inc/preinit.php', '/inc/langs/en_US.php',
            '/inc/langs/todo/sv_SE.php', '/inc/news/news.system.php', '/inc/news/news.system.php.default',
            '/inc/themes/default/evil.php', '/inc/vendor/evil.php', '/inc/themes/default/login.tpl',
            '/inc/themes/old/default/login.tpl', '/inc/vendor/bootstrap/LICENSE', '/inc/vendor/tinymce/license.md',
            '/inc/vendor/tinymce/notices.txt', '/inc/vendor/fonts/OFL.txt', '/inc/vendor/VENDOR.md',
            '/inc/themes/default/telaen.css.bak', '/inc/themes/default/telaen.css~', '/inc/themes/default/LOGIN.CSS.TPL',
            '/inc/.cvsignore', '/inc/other/a.css', '/inc/a.css', '/inc/', '/inc/themes/',
            '/docs/UPGRADE.txt', '/docs/x.php', '/extra/x.php', '/output/x.log', '/patches/x.patch',
            '/.git/config', '/.htaccess', '/.user.ini', '/configv2.php.bak', '/configv2.php~', '/config2.php',
            '/Index.php', '/index.PHP', '/index.php/x', '/index.php/a.css', '/inc/themes/default/x.php/a',
            '/INC/themes/default/telaen.css', '/nothing', '/favicon.ico',
        ];

        return array_combine($paths, array_map(fn ($p) => [$p], $paths));
    }

    #[DataProvider('privatePaths')]
    public function testPrivatePathIsRefused(string $path): void
    {
        self::assertAllAnswer('404', $path);
    }

    public function testWhatVerifyAsksForIsRefused(): void
    {
        foreach ([...SiteCheck::PRIVATE_PATHS, ...SiteCheck::ABOVE_WEB_ROOT] as $path) {
            self::assertAllAnswer('404', "/$path");
        }
    }

    public function testApacheAlsoDeniesIncByFile(): void
    {
        $conf = self::template('apache.conf');
        [$block] = self::find('#<Directory "[^"]*/public_html/inc">(.*?)</Directory>#s', $conf, 1);
        $this->assertMatchesRegularExpression('/^\s*Require all denied\s*<FilesMatch/', $block);
        [$types] = self::find('#<FilesMatch "\\\\\.\(([^"]+)\)\$">\s*Require all granted#', $block, 1);
        [$blocked] = self::find('/^\s*RedirectMatch 404 "([^"]+)"$/m', $conf, 1);
        $this->assertStringContainsString("\\.($types)$", $blocked);
    }

    public function testBodyLimitsArePostMaxSize(): void
    {
        $bytes = fn (string $n) => (int) $n * 1024 * 1024;
        $pool = self::template('fpm-pool.conf');
        [$post] = self::find('/^php_admin_value\[post_max_size\] = (\d+)M$/m', $pool, 1);
        [$upload] = self::find('/^php_admin_value\[upload_max_filesize\] = (\d+)M$/m', $pool, 1);
        $this->assertLessThan((int) $post, (int) $upload);

        [$apache] = self::find('/^\s*LimitRequestBody (\d+)$/m', self::template('apache.conf'), 1);
        [$nginx] = self::find('/^\s*client_max_body_size (\d+)m;/m', self::template('nginx.conf'), 1);
        // MB would be a million bytes to Caddy, and less than PHP's 25M
        [$caddy] = self::find('/^\s*max_size (\d+)MiB$/m', self::template('Caddyfile'), 1);
        $this->assertSame($bytes($post), (int) $apache);
        // LimitRequestBody does not stop a request that goes to PHP-FPM
        [$declared] = self::find('/<If "%\{HTTP:Content-Length\} -gt (\d+)">\s*Redirect 413\s*<\/If>/', self::template('apache.conf'), 1);
        $this->assertSame($bytes($post), (int) $declared);
        $this->assertSame($bytes($post), $bytes($nginx));
        $this->assertSame($bytes($post), $bytes($caddy));
    }

    public function testEveryServerUsesTheSocketOfThePool(): void
    {
        $pool = self::template('fpm-pool.conf');
        [$socket] = self::find('/^listen = (\S+)$/m', $pool, 1);
        $this->assertStringContainsString("\"proxy:unix:$socket|fcgi://localhost/\"", self::template('apache.conf'));
        $this->assertStringContainsString("fastcgi_pass unix:$socket;", self::template('nginx.conf'));
        $this->assertStringContainsString("php_fastcgi unix/$socket {", self::template('Caddyfile'));
        $this->assertMatchesRegularExpression('/^security\.limit_extensions = \.php$/m', $pool);
    }

    // webserver.sh cannot see these: a clean-up or a long wait takes longer than its run
    public function testSessionsAreCleanedAndSlowPagesAreWaitedFor(): void
    {
        $pool = self::template('fpm-pool.conf');
        foreach (['gc_probability] = 1', 'gc_divisor] = 100', 'gc_maxlifetime] = 3600'] as $line) {
            self::find('/^(php_admin_value\[session\.'.preg_quote($line, '/').')$/m', $pool, 1);
        }
        self::find('/^\s*(ProxyTimeout 300)$/m', self::template('apache.conf'), 1);
        self::find('/^\s*(fastcgi_read_timeout 300s;)/m', self::template('nginx.conf'), 1);
    }

    public function testNoServerAddsItsOwnPagePolicy(): void
    {
        foreach (['apache.conf', 'nginx.conf', 'Caddyfile'] as $file) {
            // two policies would combine with the one PHP sends
            $this->assertStringNotContainsStringIgnoringCase('Content-Security-Policy', self::template($file), $file);
        }
    }
}
