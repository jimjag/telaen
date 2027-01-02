<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;
use Telaen\Telaen;

/** Settings, languages, news, the PHP includes and the licences stay out of the web root */
class LayoutTest extends TestCase
{
    use TempDir;

    public function testPrivateFilesAreOutsideTheWebRoot(): void
    {
        $root = dirname(__DIR__);
        $moved = [
            'config/configv2-default.php', 'config/config.php.default', 'config/config.languages.php.default',
            'config/config.security.php.default', 'langs/en_US.php', 'langs/todo/sv_SE.php',
            'news/news.system.php.default', 'preinit.php', 'init.php', 'errorhandler.php', 'folder_list.php',
            'rail.php', 'send.php', 'user_tl.php',
        ];
        foreach ($moved as $file) {
            $this->assertFileExists("$root/include/$file");
            $this->assertFileDoesNotExist("$root/public_html/inc/$file");
        }
    }

    public function testLicencesAreOutsideTheWebRoot(): void
    {
        $root = dirname(__DIR__);
        $licences = [
            'VENDOR.md', 'bootstrap/LICENSE', 'bootstrap-icons/LICENSE', 'fonts/OFL.txt',
            'tinymce/license.md', 'tinymce/notices.txt',
        ];
        foreach ($licences as $file) {
            $this->assertFileExists("$root/include/licenses/$file");
            $this->assertFileDoesNotExist("$root/public_html/inc/vendor/$file");
        }
    }

    public function testSettingsAreNotReadFromTheWebRoot(): void
    {
        defined('I_AM_TELAEN') || define('I_AM_TELAEN', 'test');
        $dir = self::makeTempDir('layout');
        mkdir("$dir/web/inc/config", 0700, true);
        mkdir("$dir/include/config", 0700, true);
        file_put_contents("$dir/include/config/layout-default.php", "<?php\n\$config['a'] = 'default';\n\$config['b'] = 'default';\n");
        file_put_contents("$dir/include/config/layout.php", "<?php\n\$config['b'] = 'local';\n");
        file_put_contents("$dir/web/inc/config/layout.php", "<?php\n\$config['a'] = 'web root';\n");
        $cwd = getcwd();
        chdir("$dir/web");
        try {
            $config = (new Telaen())->loadConfig('layout');
        } finally {
            chdir($cwd);
            self::removeTree($dir);
        }
        $this->assertSame(['a' => 'default', 'b' => 'local'], $config);
    }

    public function testNewsIsReadFromInclude(): void
    {
        defined('I_AM_TELAEN') || define('I_AM_TELAEN', 'test');
        $dir = self::makeTempDir('news');
        foreach (['web/inc/news', 'include/config', 'include/news'] as $sub) {
            mkdir("$dir/$sub", 0700, true);
        }
        copy(__DIR__.'/../include/config/configv2-default.php', "$dir/include/config/news-default.php");
        file_put_contents("$dir/include/news/news.system.php", "<?php\n\$systemNews = 'from include';\n");
        file_put_contents("$dir/web/inc/news/news.system.php", "<?php\n\$systemNews = 'from the web root';\n");
        $cwd = getcwd();
        chdir("$dir/web");
        try {
            $config = (new Telaen())->loadConfig('news');
        } finally {
            chdir($cwd);
            self::removeTree($dir);
        }
        $this->assertSame('from include', $config['systemNews']);
    }

    public function testShippedSettingsLoadWithoutWarnings(): void
    {
        defined('I_AM_TELAEN') || define('I_AM_TELAEN', 'test');
        $config = (new Telaen())->loadConfig();
        $this->assertArrayHasKey('temporary_directory', $config);
        $this->assertArrayHasKey('systemNews', $config);
    }
}
