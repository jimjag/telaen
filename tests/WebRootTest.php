<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;

/** Nothing is under public_html unless a browser must request it */
class WebRootTest extends TestCase
{
    /** TinyMCE loads these by itself, so no file of ours names them */
    private const UNSEEN = [
        'inc/vendor/tinymce/themes/silver/theme.min.js',
        'inc/vendor/tinymce/models/dom/model.min.js',
        'inc/vendor/tinymce/icons/default/icons.min.js',
        'inc/vendor/tinymce/skins/ui/oxide/skin.min.css',
        'inc/vendor/tinymce/skins/ui/oxide/content.min.css',
    ];

    /** Named by the icon stylesheet for browsers without woff2, and not shipped */
    private const NOT_SHIPPED = ['inc/vendor/bootstrap-icons/fonts/bootstrap-icons.woff'];

    public function testEveryFileInTheWebRootIsRequestedByABrowser(): void
    {
        $tracked = self::tracked();
        $this->assertContains('index.php', $tracked);
        $named = [...self::pages($tracked), ...self::assets(), ...self::UNSEEN];
        $this->assertSame([], array_values(array_diff($tracked, $named)));
    }

    public function testEveryNamedFileExists(): void
    {
        $web = dirname(__DIR__).'/public_html';
        $named = array_diff([...self::assets(), ...self::UNSEEN], self::NOT_SHIPPED);
        $this->assertContains('inc/themes/default/editor.css', $named);
        $this->assertContains('inc/vendor/tinymce/plugins/lists/plugin.min.js', $named);
        $this->assertContains('inc/vendor/fonts/source-sans-3-greek-wght-normal.woff2', $named);
        $this->assertSame([], array_values(array_filter($named, fn ($file) => !is_file("$web/$file"))));
    }

    /** @return string[] */
    private static function tracked(): array
    {
        $root = dirname(__DIR__);
        if (!file_exists("$root/.git")) {
            self::markTestSkipped('only a git checkout says which files are shipped');
        }
        exec('git -C '.escapeshellarg("$root/public_html").' ls-files', $files, $status);
        self::assertSame(0, $status);

        return $files;
    }

    /**
     * @param string[] $tracked
     * @return string[] the top-level pages that another file links to or calls
     */
    private static function pages(array $tracked): array
    {
        $root = dirname(__DIR__);
        $texts = [];
        foreach (['include/themes/*/*.tpl', 'include/*.php', 'public_html/*.php', 'public_html/inc/themes/default/*.js'] as $pattern) {
            foreach (glob("$root/$pattern") as $file) {
                $texts[$file] = file_get_contents($file);
            }
        }

        return array_values(array_filter($tracked, function (string $page) use ($root, $texts) {
            if (!preg_match('/^[a-z_]+\.php$/', $page)) {
                return false;
            }
            unset($texts["$root/public_html/$page"]);

            return preg_grep('/(?<![\w.-])'.preg_quote($page, '/').'/', $texts) !== [];
        }));
    }

    /** @return string[] what templates, their stylesheets and the editor setup name, from public_html */
    private static function assets(): array
    {
        $root = dirname(__DIR__);
        $files = [];
        foreach (glob("$root/include/themes/*/*.tpl") as $template) {
            $theme = basename(dirname($template));
            preg_match_all('/"(\{\$smThemeUrl[^}]*\}|inc)\/([\w.\/-]+)/', file_get_contents($template), $found, PREG_SET_ORDER);
            foreach ($found as [, $base, $path]) {
                $files[] = ($base === 'inc' ? 'inc' : "inc/themes/$theme")."/$path";
            }
        }

        $setup = file_get_contents("$root/public_html/inc/themes/default/telaen.js");
        foreach (['base_url', 'suffix', 'plugins'] as $key) {
            self::assertSame(1, preg_match("/\\b$key: '([^']+)'/", $setup, $m), "no $key in the editor setup");
            $$key = $m[1];
        }
        foreach (explode(' ', $plugins) as $plugin) {
            $files[] = "$base_url/plugins/$plugin/plugin$suffix.js";
        }

        $files = array_values(array_unique($files));
        $todo = [...$files, ...self::UNSEEN];
        while ($todo) {
            $sheet = array_shift($todo);
            if (!str_ends_with($sheet, '.css') || !is_file("$root/public_html/$sheet")) {
                continue;
            }
            preg_match_all('/url\(\s*["\']?(?!data:)([^"\')?#]+)/', file_get_contents("$root/public_html/$sheet"), $found);
            foreach ($found[1] as $url) {
                $path = [];
                foreach (explode('/', dirname($sheet)."/$url") as $part) {
                    $part === '..' ? array_pop($path) : $path[] = $part;
                }
                $path = implode('/', $path);
                if (!in_array($path, $files, true)) {
                    $files[] = $todo[] = $path;
                }
            }
        }

        return $files;
    }
}
