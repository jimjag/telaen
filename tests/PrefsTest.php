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

    /** Stored version => whether it serves 2.0.0.dev, 2.0.0 and 2.1 */
    public static function versions(): array
    {
        return [
            '2.0.0.dev' => ['2.0.0.dev', true, true, false],
            '2.0.0' => ['2.0.0', true, true, false],
            '2.1' => ['2.1', true, false, true],
            '1.3.2' => ['1.3.2', true, false, false],
            'two numbers' => ['1.6', true, false, false],
            'one number' => ['2', true, false, false],
            'empty' => ['', true, false, false],
            'none' => [null, true, false, false],
        ];
    }

    #[DataProvider('versions')]
    public function testSameRelease($theirs, bool $dev, bool $release, bool $next): void
    {
        $this->assertSame($dev, Telaen::sameRelease($theirs, '2.0.0.dev'));
        $this->assertSame($release, Telaen::sameRelease($theirs, '2.0.0'));
        $this->assertSame($next, Telaen::sameRelease($theirs, '2.1'));
    }

    private const TYPED = [
        'real-name' => 'Pat O\'Neil & "Sons" &copy;',
        'reply-to' => 'pat.o\'neil@example.com',
        'signature' => "Pat O'Neil\r\n<pat@example.com> & co",
    ];

    public static function layers(): array
    {
        return ['never saved' => [0], 'saved once' => [1], 'saved three times' => [3]];
    }

    /** Each save by an earlier version escaped the three values once more */
    #[DataProvider('layers')]
    public function testValuesSavedEscapedAreReadAsTyped(int $layers): void
    {
        $saved = self::TYPED;
        for ($i = 0; $i < $layers; $i++) {
            $saved = array_map('htmlspecialchars', $saved);
        }
        $this->tln->savePrefs($saved);
        $this->tln->loadPrefs('bob@example.com');
        $this->assertSame(self::TYPED, array_intersect_key($this->tln->prefs, self::TYPED));
        // and stay so
        $this->tln->savePrefs($this->tln->prefs);
        $this->tln->loadPrefs('bob@example.com');
        $this->assertSame(self::TYPED, array_intersect_key($this->tln->prefs, self::TYPED));
    }

    public function testValuesSavedAsTypedAreNotDecoded(): void
    {
        $this->tln->savePrefs(['signature' => 'a &amp; b', 'raw_text' => true]);
        $this->tln->loadPrefs('bob@example.com');
        $this->assertSame('a &amp; b', $this->tln->prefs['signature']);
    }

    public function testTheConfigsDefaultsAreNotDecoded(): void
    {
        $this->tln->config['default_preferences']['signature_default'] = 'a &amp; b';
        // a new user
        $this->tln->loadPrefs('bob@example.com');
        $this->assertSame('a &amp; b', $this->tln->prefs['signature']);
        $this->tln->savePrefs($this->tln->prefs);
        $this->tln->loadPrefs('bob@example.com');
        $this->assertSame('a &amp; b', $this->tln->prefs['signature']);
        // an old file without a signature of its own
        $this->tln->savePrefs(['real-name' => 'Bob']);
        $this->tln->loadPrefs('bob@example.com');
        $this->assertSame('a &amp; b', $this->tln->prefs['signature']);
    }
}
