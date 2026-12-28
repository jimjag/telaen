<?php
namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;
use Telaen\Telaen_core;

class SortTest extends TestCase
{
    public function testCaseInsensitiveSort(): void
    {
        $a = [['n' => 'bob'], ['n' => 'Alice'], ['n' => 'carol']];
        Telaen_core::arrayQsort2ic($a, 'n');
        $this->assertSame(['Alice', 'bob', 'carol'], array_column($a, 'n'));
        Telaen_core::arrayQsort2ic($a, 'n', 'DESC');
        $this->assertSame(['carol', 'bob', 'Alice'], array_column($a, 'n'));
    }

    public function testNaturalSort(): void
    {
        $a = [['n' => 'img12'], ['n' => 'img2'], ['n' => 'img1']];
        Telaen_core::arrayQsort2($a, 'n');
        $this->assertSame(['img1', 'img2', 'img12'], array_column($a, 'n'));
        Telaen_core::arrayQsort2($a, 'n', 'DESC');
        $this->assertSame(['img12', 'img2', 'img1'], array_column($a, 'n'));
    }

    public function testIntSort(): void
    {
        $a = [['s' => 10], ['s' => 9], ['s' => 100], ['s' => 9]];
        Telaen_core::arrayQsort2int($a, 's');
        $this->assertSame([9, 9, 10, 100], array_column($a, 's'));
        Telaen_core::arrayQsort2int($a, 's', 'DESC');
        $this->assertSame([100, 10, 9, 9], array_column($a, 's'));
    }

    public function testColumnNameWithQuoteAndNonArray(): void
    {
        // create_function() interpolated the column into code; a quote must be harmless now
        $a = [["o'k" => 2], ["o'k" => 1]];
        Telaen_core::arrayQsort2int($a, "o'k");
        $this->assertSame([1, 2], array_column($a, "o'k"));
        $x = 'not an array';
        Telaen_core::arrayQsort2($x, 'n');
        $this->assertSame('not an array', $x);
    }
}
