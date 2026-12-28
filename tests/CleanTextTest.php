<?php
namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;
use Telaen\Telaen_core;

class CleanTextTest extends TestCase
{
    public function testKeepsWhatPeopleType(): void
    {
        $post = ['a' => ' Zoë – "C:\\dir" 日本 ', 'b' => "one\r\n\ttwo é\n", 'n' => '7', 'x' => ['array']];
        $this->assertSame(
            ['a' => 'Zoë – "C:\\dir" 日本', 'x' => ''],
            Telaen_core::pullFromArray($post, ['a', 'x', 'missing'], 'str')
        );
        $this->assertSame(['b' => "one\r\n\ttwo é\n"], Telaen_core::pullFromArray($post, ['b'], 'str', true));
        $this->assertSame(['n' => 7], Telaen_core::pullFromArray($post, ['n'], 1));
    }

    public function testOneLineFieldsCannotCarryASecondLine(): void
    {
        $this->assertSame('one Bcc: two', Telaen_core::cleanText("one\r\nBcc: two\0"));
        $this->assertSame("a\r\nb", Telaen_core::cleanText("a\r\nb\0\x1b", true));
        $this->assertTrue(mb_check_encoding(Telaen_core::cleanText("bad \xff byte"), 'UTF-8'));
    }
}
