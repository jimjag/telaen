<?php
namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\Telaen;

class PrefsTest extends TestCase
{
    use TempDir;

    private string $dir;
    private Telaen $tln;

    protected function setUp(): void
    {
        $this->dir = self::makeTempDir('prefs');
        $this->tln = new Telaen();
        $this->tln->config = ['default_preferences' => ['timezone_default' => '-0000']];
        $this->tln->userdatafolder = $this->dir;
    }

    protected function tearDown(): void
    {
        self::removeTree($this->dir);
    }

    public static function timeZones(): array
    {
        return [
            'the default, which the list has as +0000' => ['-0000', '+0000'],
            'saved as a number' => [-300, '-0300'],
            'a half hour saved as a number' => [530, '+0530'],
            'zero saved as a number' => [0, '+0000'],
            'as 1.x saved it' => ['-1200', '-1200'],
            // the form had nothing selected, so the browser sent the first of the list
            '-1200 saved as a number' => [-1200, '+0000'],
        ];
    }

    #[DataProvider('timeZones')]
    public function testASavedTimeZoneIsReadAsTheListWritesIt($saved, string $zone): void
    {
        $this->tln->savePrefs(['timezone' => $saved]);
        $this->tln->loadPrefs('bob@example.com');
        $this->assertSame($zone, $this->tln->prefs['timezone']);
    }

    public function testANewUsersTimeZoneIsInTheList(): void
    {
        $this->tln->loadPrefs('bob@example.com');
        $this->assertSame('+0000', $this->tln->prefs['timezone']);
    }
}
