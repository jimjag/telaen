<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;
use Telaen\Telaen_core;

class LangFallbackTest extends TestCase
{
    use TempDir;

    private const REAL = __DIR__.'/../public_html/inc/langs';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = self::makeTempDir('lang');
        file_put_contents($this->dir.'/en_US.php', "<?php\n\$lang = [];\n\$lang['a'] = 'English a';\n\$lang['b'] = 'English b';\n");
        file_put_contents($this->dir.'/xx.php', "<?php\n\$lang = [];\n\$lang['a'] = 'xx a';\n");
        file_put_contents($this->dir.'/yy.php', "<?php\n\$lang['b'] = 'yy b';\n");
    }

    protected function tearDown(): void
    {
        self::removeTree($this->dir);
    }

    public function testMissingStringsAreEnglish(): void
    {
        $this->assertSame(['a' => 'xx a', 'b' => 'English b'], Telaen_core::loadLang($this->dir, 'xx'));
    }

    public function testFileThatDoesNotResetTheArray(): void
    {
        $this->assertSame(['a' => 'English a', 'b' => 'yy b'], Telaen_core::loadLang($this->dir, 'yy'));
    }

    public function testEnglishIsItself(): void
    {
        $english = ['a' => 'English a', 'b' => 'English b'];
        $this->assertSame($english, Telaen_core::loadLang($this->dir, 'en_US'));
        $this->assertSame($english, Telaen_core::loadLang($this->dir, 'en_US'));
    }

    public function testGermanHasEveryKey(): void
    {
        $english = Telaen_core::loadLang(self::REAL, 'en_US');
        $german = Telaen_core::loadLang(self::REAL, 'de_DE');
        $this->assertNotEmpty($english);
        foreach (array_keys($english) as $key) {
            $this->assertNotEmpty($german[$key] ?? '', $key);
        }
        $this->assertSame('%d.%m.%Y - %H:%M', $german['date_format']);
        $this->assertNotSame($english['date_format'], $german['date_format']);
        $this->assertSame($english['load_remote_images'], $german['load_remote_images']);
    }

    public function testNewStrings(): void
    {
        $english = Telaen_core::loadLang(self::REAL, 'en_US');
        $new = [
            'remote_images_blocked' => 'Remote images in this message were not loaded.',
            'menu_title' => 'Menu',
            'select_all' => 'Select all',
            'select_one' => 'Select',
            'sort_by' => 'Sort',
            'search_in' => 'Search in',
            'more_actions' => 'More',
            'prev_month' => 'Previous month',
            'next_month' => 'Next month',
            'close_btn' => 'Close',
            'up_no_file' => 'Select a file first.',
            'up_too_big' => 'This file is too big. The limit is %s.',
            'drafts_extended' => 'Drafts',
        ];
        $this->assertSame($new, array_intersect_key(array_replace($new, $english), $new));
        $this->assertArrayNotHasKey('drafts_extened', $english);
    }
}
