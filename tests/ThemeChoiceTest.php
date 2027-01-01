<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;

class ThemeChoiceTest extends TestCase
{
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
