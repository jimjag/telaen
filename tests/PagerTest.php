<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\Telaen_core;

/** The page numbers under a list */
class PagerTest extends TestCase
{
    /** @return array<string, array{int, int, string}> Page, number of pages, and the list: [n] is the current one */
    public static function pages(): array
    {
        return [
            'no page' => [1, 0, ''],
            'one page' => [1, 1, ''],
            'both of two' => [2, 2, '1 [2]'],
            'the first of eight' => [1, 8, '[1] 2 3 … 8'],
            'no gap at the start' => [3, 8, '1 2 [3] 4 5 … 8'],
            'the fourth of eight' => [4, 8, '1 2 3 [4] 5 6 … 8'],
            'a gap on both sides' => [5, 9, '1 … 3 4 [5] 6 7 … 9'],
            'no gap at the end' => [6, 8, '1 … 4 5 [6] 7 8'],
            'the last of eight' => [8, 8, '1 … 6 7 [8]'],
            'past the end' => [99, 8, '1 … 6 7 [8]'],
            'before the start' => [0, 8, '[1] 2 3 … 8'],
        ];
    }

    #[DataProvider('pages')]
    public function testPagesThatAreListed(int $page, int $total, string $expected): void
    {
        $list = array_map(
            fn ($p) => isset($p['gap']) ? '…' : ($p['current'] ? "[{$p['n']}]" : (string) $p['n']),
            Telaen_core::pageList($page, $total, 'x')
        );
        $this->assertSame($expected, implode(' ', $list));
    }

    public function testAnEntryHasItsNumberAndLink(): void
    {
        $this->assertSame([
            ['n' => 1, 'link' => 'messages.php?folder=a%2Bb&pag=1', 'current' => true],
            ['n' => 2, 'link' => 'messages.php?folder=a%2Bb&pag=2', 'current' => false],
            ['n' => 3, 'link' => 'messages.php?folder=a%2Bb&pag=3', 'current' => false],
            ['gap' => true],
            ['n' => 5, 'link' => 'messages.php?folder=a%2Bb&pag=5', 'current' => false],
        ], Telaen_core::pageList(1, 5, 'messages.php?folder=a%2Bb&pag='));
    }
}
