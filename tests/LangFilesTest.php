<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LangFilesTest extends TestCase
{
    private const DIR = __DIR__.'/../include/langs';

    // the non-ASCII letters each language may use, where its file has been converted from another charset
    private const LETTERS = [
        'de_DE' => 'äöüÄÖÜß',
        'es_ES' => 'áéíñóúüÁÉÍÑÓÚÜ¿¡',
        'fr_FR' => 'àâçèéêëîïôùûüÀÂÇÈÉÊËÎÏÔÙÛÜ',
        'hu_HU' => 'áéíóöőúüűÁÉÍÓÖŐÚÜŰ',
        'is_IS' => 'áéíóúýðþæöÁÉÍÓÚÝÐÞÆÖ',
        'it_IT' => 'àèéìòùÀÈÉÌÒÙ',
        'nb_NO' => 'æøåéÆØÅÉ',
        'pl_PL' => 'ąćęłńóśźżĄĆĘŁŃÓŚŹŻ',
        'tr_TR' => 'çğıöşüâîûÇĞİÖŞÜÂÎÛ',
    ];

    public static function languages(): array
    {
        $names = [];
        foreach (glob(self::DIR.'/*.php') as $file) {
            $name = basename($file, '.php');
            $names[$name] = [$name];
        }
        return $names;
    }

    private static function read(string $name): array
    {
        $lang = [];
        require self::DIR."/$name.php";
        return $lang;
    }

    /** "key: value" for each string that $bad accepts */
    private static function find(string $name, callable $bad): array
    {
        $found = [];
        foreach (self::read($name) as $key => $value) {
            if ($bad($value, $key)) {
                $found[] = "$key: $value";
            }
        }
        return $found;
    }

    private static function assertNone(string $name, string $what, callable $bad): void
    {
        self::assertSame([], self::find($name, $bad), $what);
    }

    #[DataProvider('languages')]
    public function testFileIsUtf8(string $name): void
    {
        $this->assertTrue(mb_check_encoding(file_get_contents(self::DIR."/$name.php"), 'UTF-8'));
    }

    #[DataProvider('languages')]
    public function testDeclaresUtf8(string $name): void
    {
        $this->assertSame('UTF-8', self::read($name)['default_char_set']);
    }

    #[DataProvider('languages')]
    public function testHasNoKeyThatEnglishLacks(string $name): void
    {
        $this->assertSame([], array_keys(array_diff_key(self::read($name), self::read('en_US'))));
    }

    // a byte before the opening tag lands in every download
    #[DataProvider('languages')]
    public function testPrintsNothing(string $name): void
    {
        ob_start();
        self::read($name);
        $this->assertSame('', ob_get_clean());
    }

    #[DataProvider('languages')]
    public function testSetsNothingButLang(string $name): void
    {
        $vars = (static function (string $file): array {
            require $file;
            unset($file);
            return array_keys(get_defined_vars());
        })(self::DIR."/$name.php");
        $this->assertSame(['lang'], $vars);
    }

    #[DataProvider('languages')]
    public function testBackslashes(string $name): void
    {
        $quota = self::read($name)['quota_exceeded'] ?? '\n';
        $this->assertStringContainsString('\n', $quota);
        self::assertNone($name, 'stray backslash', fn ($v, $k) => str_contains(
            $k === 'quota_exceeded' ? str_replace('\n', '', $v) : $v,
            '\\'
        ));
    }

    #[DataProvider('languages')]
    public function testEntities(string $name): void
    {
        self::assertNone($name, 'broken entity', fn ($v) => preg_match('/&(?!(?:[a-z]+|#\d+);)|(?<!&)\b(?:lt|gt);|＆/iu', $v));
    }

    #[DataProvider('languages')]
    public function testTags(string $name): void
    {
        self::assertNone($name, 'broken tag', function ($v) {
            preg_match_all('/<[^>]*>?/u', $v, $tags);
            return preg_grep('/^<(?:\/?b|br(?: \/)?)>$/i', $tags[0], PREG_GREP_INVERT)
                || preg_match_all('/<b>/i', $v) !== preg_match_all('/<\/b>/i', $v);
        });
    }

    #[DataProvider('languages')]
    public function testNoStrayPunctuation(string $name): void
    {
        self::assertNone($name, 'stray punctuation', fn ($v) => preg_match('/^\s*(?:\?|\.\.|。)/u', $v)
            || substr_count($v, '"') % 2
            || substr_count($v, '[') !== substr_count($v, ']')
            || substr_count($v, '«') !== substr_count($v, '»'));
    }

    #[DataProvider('languages')]
    public function testNoSwallowedSourceLine(string $name): void
    {
        self::assertNone($name, 'source line in a string', fn ($v) => preg_match('/\w+_\w+\s*=|\$lang/', $v));
    }

    #[DataProvider('languages')]
    public function testNoWronglyConvertedText(string $name): void
    {
        self::assertNone($name, 'control or private use character', fn ($v) => preg_match('/[\p{Cc}\p{Co}\x{FFFD}]/u', str_replace("\t", '', $v)));
        if (isset(self::LETTERS[$name])) {
            $other = '/[^\x00-\x7F'.self::LETTERS[$name].'„“”«»’–—…]/u';
            self::assertNone($name, 'character the language does not use', fn ($v) => preg_match($other, $v));
        }
    }

    #[DataProvider('languages')]
    public function testCharacterRangesKeepTheirHyphen(string $name): void
    {
        self::assertNone($name, 'hyphen missing', fn ($v, $k) => $k === 'error_invalid_name' && preg_match('/\b(?:az|AZ)\b/', $v));
    }

    public function testCatalanApostrophesKeepTheirVowel(): void
    {
        self::assertNone('ca_ES', 'letter missing after an apostrophe', fn ($v) => preg_match('/(?<!\p{L})[dlmnst]\'(?![aàeèéiíoòóuúh])/iu', $v));
    }
}
