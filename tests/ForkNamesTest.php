<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;

/** The IMAP code is Telaen's own fork: only comments and documents may name the project it came from */
class ForkNamesTest extends TestCase
{
    private const NAME = '/r(ound)?cube/i';

    public function testNoFileOrCodeHasTheOldName(): void
    {
        $root = dirname(__DIR__);
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            fn ($f) => $f->getFilename()[0] !== '.' && $f->getPathname() !== "$root/vendor"
        ), \RecursiveIteratorIterator::SELF_FIRST);
        $seen = $found = [];
        foreach ($files as $path => $file) {
            $path = substr($path, strlen($root) + 1);
            $seen[] = $path;
            if (preg_match(self::NAME, $file->getFilename())) {
                $found[] = $path;
            }
            if ($file->isFile() && !preg_match('/(?<!\.php)\.(md|txt|eml)$/', $path)) {
                foreach (self::namesIn($path, file_get_contents($file->getPathname())) as $name) {
                    $found[] = "$path: $name";
                }
            }
        }
        $this->assertSame([], $found);
        $this->assertContains('telaen/ImapConnection.php', $seen);
        $this->assertContains('public_html/inc/init.php', $seen);
    }

    public function testNamesAreFoundButCommentsAreNot(): void
    {
        $old = 'r'.'cube';
        $code = "<?php // $old\n/** $old */ class {$old}_a { const B_".strtoupper($old)." = 1; public \$$old; function x$old() { define('$old', new \\$old\\y); } }";
        $this->assertCount(6, self::namesIn('a.php', $code));
        $this->assertCount(1, self::namesIn('a.js', "var {$old}Mail;"));
        $this->assertSame([], self::namesIn('a.php', "<?php // $old\n/* $old */"));
    }

    /** @return string[] */
    private static function namesIn(string $path, string $code): array
    {
        if (!preg_match(self::NAME, $code)) {
            return [];
        }
        $texts = [$code];
        if (str_contains($path, '.php')) {
            $code = array_filter(\PhpToken::tokenize($code), fn ($t) => !$t->is([T_COMMENT, T_DOC_COMMENT]));
            $texts = array_column($code, 'text');
        }

        return array_values(preg_grep(self::NAME, $texts));
    }
}
