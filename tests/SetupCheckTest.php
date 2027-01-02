<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;
use Telaen\SetupCheck;

/** A site that is set up by half is refused, and the checks need no web request */
class SetupCheckTest extends TestCase
{
    use TempDir;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = self::makeTempDir('setup');
        foreach (['web', 'data', 'vendor', 'include/config', 'include/themes/default', 'include/themes/second'] as $sub) {
            mkdir("$this->dir/$sub", 0700, true);
        }
        foreach (['vendor/autoload.php', 'include/config/configv2.php', 'include/themes/default/login.tpl',
            'include/themes/second/login.tpl'] as $file) {
            touch("$this->dir/$file");
        }
    }

    protected function tearDown(): void
    {
        foreach (['data', 'include/config/configv2.php'] as $path) {
            @chmod("$this->dir/$path", 0700);
        }
        self::removeTree($this->dir);
    }

    public function testACompleteSiteHasNoProblems(): void
    {
        $this->assertSame([], $this->installation());
        $this->assertSame([], $this->settings());
    }

    public function testMissingSettingsFile(): void
    {
        unlink("$this->dir/include/config/configv2.php");
        $this->assertOneProblem('include/config/configv2.php', $this->installation());
    }

    public function testSettingsFileThatCannotBeRead(): void
    {
        $this->needsFilePermissions();
        chmod("$this->dir/include/config/configv2.php", 0);
        $this->assertOneProblem('include/config/configv2.php', $this->installation());
    }

    public function testMissingExtension(): void
    {
        $this->assertOneProblem('nosuchextension', $this->installation(['mbstring', 'nosuchextension']));
    }

    public function testExtensionsAreThoseComposerAsksFor(): void
    {
        $composer = json_decode(file_get_contents(dirname(__DIR__).'/composer.json'), true);
        $asked = preg_grep('/^ext-/', array_keys($composer['require']));
        $this->assertSame(
            array_values($asked),
            array_map(fn ($name) => "ext-$name", SetupCheck::EXTENSIONS)
        );
    }

    public function testMissingVendor(): void
    {
        unlink("$this->dir/vendor/autoload.php");
        $this->assertOneProblem('composer install', $this->installation());
    }

    public function testShippedPlaceholderIsRefused(): void
    {
        defined('I_AM_TELAEN') || define('I_AM_TELAEN', 'test');
        $config = [];
        include __DIR__.'/../include/config/configv2-default.php';
        mkdir("$this->dir/web/ChangeMe!");
        $this->assertOneProblem('temporary_directory', $this->settings($config));
    }

    public function testDataFolderNotSet(): void
    {
        foreach (['', null, false] as $value) {
            $this->assertOneProblem('temporary_directory', $this->settings(['temporary_directory' => $value]));
        }
    }

    public function testDataFolderThatDoesNotExist(): void
    {
        $this->assertOneProblem('does not exist', $this->settings(['temporary_directory' => "$this->dir/nowhere/"]));
        $this->assertOneProblem('does not exist', $this->settings(['temporary_directory' => "$this->dir/vendor/autoload.php/"]));
    }

    public function testDataFolderWithoutItsSlash(): void
    {
        // user folder names are joined straight onto it, so they are beside it now
        $problems = $this->settings(['temporary_directory' => "$this->dir/data"]);
        $this->assertOneProblem("add a / to the end of temporary_directory $this->dir/data", $problems);
        $this->assertStringContainsString("move the user folders into it", $problems[0]);
        $this->assertStringContainsString("names that begin 'data'", $problems[0]);
    }

    public function testDataFolderThatCannotBeWritten(): void
    {
        $this->needsFilePermissions();
        // read only, and writable but closed to search
        foreach ([0500, 0600] as $mode) {
            chmod("$this->dir/data", $mode);
            $this->assertOneProblem('cannot write', $this->settings());
        }
    }

    public function testRelativeDataFolderIsLookedForFromTheWebRoot(): void
    {
        mkdir("$this->dir/web/local");
        $this->assertSame([], $this->settings(['temporary_directory' => 'local/']));
        $this->assertSame([], $this->settings(['temporary_directory' => '../data/']));
        $this->assertOneProblem('does not exist', $this->settings(['temporary_directory' => './data/']));
    }

    public function testAThemeWithoutTemplatesFallsBackToDefault(): void
    {
        foreach (['second', 'gone', '', null] as $theme) {
            $this->assertSame([], $this->settings(['default_theme' => $theme]));
        }
    }

    public function testNoThemeWithTemplates(): void
    {
        unlink("$this->dir/include/themes/default/login.tpl");
        $this->assertSame([], $this->settings(['default_theme' => 'second']));
        foreach (['default', 'gone', '', null] as $theme) {
            $this->assertOneProblem('default_theme', $this->settings(['default_theme' => $theme]));
        }
    }

    public function testChecksNeedNoComposer(): void
    {
        $code = 'require $argv[1]; echo json_encode(['
            .'Telaen\SetupCheck::installation($argv[2]."/include", $argv[2]."/vendor"), '
            .'Telaen\SetupCheck::settings(["temporary_directory" => $argv[2]."/data/", "default_theme" => "default"], '
            .'$argv[2]."/include", $argv[2]."/web")]);';
        $pipes = [];
        $child = proc_open(
            [PHP_BINARY, '-r', $code, dirname(__DIR__).'/telaen/SetupCheck.php', $this->dir],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($child), $out);
        $this->assertSame('[[],[]]', $out);
    }

    public function testShippedSettingsSayWhetherErrorsAreShown(): void
    {
        defined('I_AM_TELAEN') || define('I_AM_TELAEN', 'test');
        $config = [];
        include __DIR__.'/../include/config/configv2-default.php';
        $this->assertFalse($config['display_all_errors'] ?? null);
        $this->assertArrayHasKey('systemNews', $config);
    }

    private function installation(array $extensions = SetupCheck::EXTENSIONS): array
    {
        return SetupCheck::installation("$this->dir/include", "$this->dir/vendor", $extensions);
    }

    private function settings(array $changed = []): array
    {
        $config = $changed + ['temporary_directory' => "$this->dir/data/", 'default_theme' => 'default'];

        return SetupCheck::settings($config, "$this->dir/include", "$this->dir/web");
    }

    private function assertOneProblem(string $named, array $problems): void
    {
        $this->assertCount(1, $problems, implode("\n", $problems));
        $this->assertStringContainsString($named, $problems[0]);
    }

    private function needsFilePermissions(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root may read and write anything');
        }
    }
}
