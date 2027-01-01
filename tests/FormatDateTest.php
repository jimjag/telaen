<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;
use Telaen\Telaen_core;

class FormatDateTest extends TestCase
{
    private int $ts;

    protected function setUp(): void
    {
        // 5 Mar 2021, 07:04:09 local time
        $this->ts = mktime(7, 4, 9, 3, 5, 2021);
    }

    public function testFormatsUsedByTheLanguageFiles(): void
    {
        $this->assertSame('03/05/21 07:04', Telaen_core::formatDate('%m/%d/%y %H:%M', $this->ts));
        $this->assertSame('05.03.2021 - 07:04', Telaen_core::formatDate('%d.%m.%Y - %H:%M', $this->ts));
    }

    public function testEveryLanguageFileFormatIsSupported(): void
    {
        $n = 0;
        foreach (glob('../include/langs/*.php') as $file) {
            if (preg_match("/\\\$lang\['date_format'\]\s*=\s*'([^']*)'/", file_get_contents($file), $m)) {
                $n++;
                $this->assertStringNotContainsString('%', Telaen_core::formatDate($m[1], $this->ts), $file);
            }
        }
        $this->assertGreaterThan(20, $n);
    }

    public function testOtherSpecifiersLiteralsAndEdges(): void
    {
        $this->assertSame('09 Mar March Fri Friday 07 AM 5', Telaen_core::formatDate('%S %b %B %a %A %I %p %e', $this->ts));
        $this->assertSame('100% d\\m Y', Telaen_core::formatDate('100%% d\\m Y', $this->ts));
        $this->assertSame('%Q %', Telaen_core::formatDate('%Q %', $this->ts));
        $this->assertSame('', Telaen_core::formatDate('', $this->ts));
        // dates come back from SQLite as strings
        $this->assertSame('1970', Telaen_core::formatDate('%Y', '172800'));
    }
}
