<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;

class ThemeChoiceTest extends TestCase
{
    private string $site;
    private string $cwd;

    // "orig" is a folder an upgrade or the Finder left behind, with no template in it
    protected function setUp(): void
    {
        $this->site = sys_get_temp_dir().'/telaen-theme-'.bin2hex(random_bytes(6));
        mkdir("$this->site/inc/themes/default", 0700, true);
        mkdir("$this->site/inc/themes/orig", 0700, true);
        touch("$this->site/inc/themes/default/login.tpl");
        touch("$this->site/inc/themes/orig/.DS_Store");
        $this->cwd = getcwd();
        chdir($this->site);
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        unlink("$this->site/inc/themes/default/login.tpl");
        unlink("$this->site/inc/themes/orig/.DS_Store");
        foreach (['inc/themes/default', 'inc/themes/orig', 'inc/themes', 'inc', ''] as $dir) {
            rmdir("$this->site/$dir");
        }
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

    /** @return array{string, string} the theme shown and the one the session keeps */
    private function chosen(string $configured, array $auth): array
    {
        defined('I_AM_TELAEN') || define('I_AM_TELAEN', 'test');
        $TLN = new class {
            public array $config = [
                'default_language' => 'en_US',
                'allow_user_change_theme' => true,
                'allow_user_change_language' => true,
            ];

            public static function loadLang(string $dir, string $lang): array
            {
                return [];
            }
        };
        $TLN->config['default_theme'] = $configured;
        require __DIR__.'/../public_html/inc/user_tl.php';

        return [$themez, $auth['tid']];
    }
}
