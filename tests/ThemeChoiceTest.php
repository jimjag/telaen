<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;

class ThemeChoiceTest extends TestCase
{
    use TempDir;

    private string $site;
    private string $cwd;

    // "orig" is a folder an upgrade or the Finder left behind, with no template in it.
    // "halfway" has its template in the web folder, where it no longer counts.
    protected function setUp(): void
    {
        $this->site = self::makeTempDir('theme');
        foreach (['include/themes/default/login.tpl', 'include/themes/second/login.tpl',
            'include/themes/orig/.DS_Store', 'public_html/inc/themes/halfway/login.tpl'] as $file) {
            mkdir(dirname("$this->site/$file"), 0700, true);
            touch("$this->site/$file");
        }
        $this->cwd = getcwd();
        chdir("$this->site/public_html");
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        self::removeTree($this->site);
    }

    public function testThemeOfASessionThatIsGoneFallsBack(): void
    {
        $auth = ['thm_lang_inited' => true, 'tid' => 'orig', 'lid' => 'en_US'];
        $this->assertSame(['default', 'default'], $this->chosen('default', $auth));
    }

    public function testConfiguredThemeThatIsGoneFallsBack(): void
    {
        $this->assertSame(['default', 'default'], $this->chosen('orig', []));
    }

    public function testConfiguredThemeIsFoundByItsTemplates(): void
    {
        $this->assertSame(['second', 'second'], $this->chosen('second', []));
    }

    public function testTemplatesInTheWebFolderDoNotMakeATheme(): void
    {
        $this->assertSame(['default', 'default'], $this->chosen('halfway', []));
    }

    public function testUserCanPickAThemeThatHasTemplates(): void
    {
        $this->assertSame(['second', 'second'], $this->chosen('default', [], 'second'));
    }

    public function testUserCannotPickAThemeWithoutTemplates(): void
    {
        $this->assertSame(['second', 'second'], $this->chosen('second', [], 'halfway'));
    }

    /** @return array{string, string} the theme shown and the one the session keeps */
    private function chosen(string $configured, array $auth, ?string $tem = null): array
    {
        defined('I_AM_TELAEN') || define('I_AM_TELAEN', 'test');
        $TLN = new class {
            public array $config = [
                'default_language' => 'en_US',
                'allow_user_change_theme' => true,
                'allow_user_change_language' => true,
                'themes' => ['default' => 'Default', 'second' => 'Second', 'halfway' => 'Halfway'],
            ];

            public static function loadLang(string $dir, string $lang): array
            {
                return [];
            }
        };
        $TLN->config['default_theme'] = $configured;
        require __DIR__.'/../include/user_tl.php';

        return [$themez, $auth['tid']];
    }
}
