<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;
use Telaen\Telaen;

/** What is remembered about read receipts outlives the message cache */
class ReceiptTest extends TestCase
{
    use TempDir;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = self::makeTempDir('receipt');
    }

    protected function tearDown(): void
    {
        self::removeTree($this->dir);
    }

    private function telaen(): Telaen
    {
        $t = new Telaen();
        $t->userdatafolder = $this->dir;

        return $t;
    }

    public function testAMarkIsKeptForTheMessageAndItsKind(): void
    {
        $msg = ['uidl' => 'one', 'message-id' => 'a@example.org'];
        $this->assertFalse($this->telaen()->hasReceiptMark($msg, 'asked'));
        $this->assertTrue($this->telaen()->markReceipt($msg, 'asked'));
        $this->assertTrue($this->telaen()->hasReceiptMark($msg, 'asked'));
        $this->assertFalse($this->telaen()->hasReceiptMark($msg, 'sent'));
        // the same message, listed under another id
        $this->assertTrue($this->telaen()->hasReceiptMark(['uidl' => 'two'] + $msg, 'asked'));
    }

    public function testMessagesWithoutAMessageIdAreToldApart(): void
    {
        $this->assertTrue($this->telaen()->markReceipt(['uidl' => 'one', 'message-id' => ''], 'sent'));
        $this->assertTrue($this->telaen()->hasReceiptMark(['uidl' => 'one', 'message-id' => ''], 'sent'));
        $this->assertFalse($this->telaen()->hasReceiptMark(['uidl' => 'two', 'message-id' => ''], 'sent'));
    }

    public function testAMarkThatCannotBeWrittenIsReported(): void
    {
        $t = $this->telaen();
        $t->userdatafolder = $this->dir.'/missing';
        $this->assertFalse(@$t->markReceipt(['uidl' => 'one', 'message-id' => ''], 'asked'));
    }

    public function testASubjectIsCutToOneShortLine(): void
    {
        $this->assertSame('a b c', Telaen::shortLine("a\r\n b\t\x00c"));
        $this->assertSame(str_repeat('é', 100), Telaen::shortLine(str_repeat('é', 300)));
        $this->assertSame('a?b', Telaen::shortLine("a\xffb"));     // the rest stays readable
    }
}
