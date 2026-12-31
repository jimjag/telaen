<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\VCard;

class VCardTest extends TestCase
{
    private function build(): VCard
    {
        // the same calls addressbook.php makes
        $b = new VCard();
        $b->fn('Ann Lee');
        $b->email('ann@example.com', 'internet', 'pref');
        $b->tel('555-1', 'pref', 'voice');
        $b->tel('', 'cell', 'voice');
        $b->x_work('Acme');
        $b->note('hi');
        $b->adr('', 'pref', 'home');
        $b->adr('PO 1', 'pobox');
        $b->adr('Suite 2', 'extendedaddress');
        $b->adr('1 Main St', 'streetaddress');
        $b->adr('Springfield', 'locality');
        $b->adr('IL', 'region');
        $b->adr('62701', 'postalcode');
        $b->adr('USA', 'country');
        $b->rev('20200101T000000Z');

        return $b;
    }

    public function testAValueThatEndsInAnEqualsSignDoesNotTakeTheNextLine(): void
    {
        $v = new VCard(false, "BEGIN:VCARD\nVERSION:3.0\nX_WORK:Acme=\nNOTE:met\nEND:VCARD\n");
        $this->assertSame(['Acme='], $v->x_work);
        $this->assertSame(['met'], $v->note);
    }

    public function testQuotedPrintableLinesThatBreakWithAnEqualsSignAreJoined(): void
    {
        $v = new VCard(false, "BEGIN:VCARD\nVERSION:2.1\nNOTE;ENCODING=QUOTED-PRINTABLE:one=\ntwo=\nthree\nFN:Ann\nEND:VCARD\n");
        $this->assertSame('onetwothree', $v->note[0]);
        $this->assertSame(['Ann'], $v->fn);
    }

    public function testParsesVersion3File(): void
    {
        $v = new VCard(__DIR__.'/fixtures/vcard-3.0.vcf');
        $this->assertCount(1, $v);
        $this->assertSame(['Forrest Gump'], $v->fn);
        $this->assertSame(['Shrimp Man'], $v->title);
        $this->assertSame('Gump', $v->n[0]['lastname']);
        $this->assertSame('Forrest', $v->n[0]['firstname']);
        $this->assertNull($v->n[0]['suffixes']);
        $this->assertSame(
            [
                ['value' => '(111) 555-1212', 'type' => ['work', 'voice']],
                ['value' => '(404) 555-1212', 'type' => ['home', 'voice']],
                ['value' => '(404) 555-1213', 'type' => ['home', 'type=voice']],
            ],
            $v->tel
        );
        $this->assertSame(
            ['pobox' => '', 'extendedaddress' => 'apartment 1', 'streetaddress' => '100 Waters Edge',
                'locality' => 'Baytown', 'region' => 'LA', 'postalcode' => '30314',
                'country' => 'United States of America', 'type' => ['work']],
            $v->adr[1]
        );
        $this->assertSame([['value' => 'forrestgump@example.com', 'type' => ['pref', 'internet']]], $v->email);
        $this->assertSame([], $v->nope);
        $this->assertTrue(isset($v->fn));
        $this->assertSame(
            ['version', 'n', 'fn', 'org', 'title', 'photo', 'tel', 'adr', 'label', 'email', 'agent', 'rev'],
            $v->getKeyList()
        );
    }

    public function testParsesVersion21QuotedPrintable(): void
    {
        $v = new VCard(__DIR__.'/fixtures/vcard-2.1.vcf');
        $this->assertSame("100 Waters Edge\r\nBaytown, LA 30314\r\nUnited States of America", $v->label[0]['value']);
        $this->assertSame('quoted-printable', $v->label[0]['encoding']);
        $this->assertSame(['pref', 'internet', 'home'], $v->email[0]['type']);
    }

    public function testBuildsCardTheWayTheAddressBookDoes(): void
    {
        $expected = "BEGIN:VCARD\nVERSION:3.0\nFN:Ann Lee\nEMAIL;TYPE=INTERNET,PREF:ann@example.com\n"
            ."TEL;TYPE=PREF,VOICE:555-1\nTEL;TYPE=CELL,VOICE:\nX_WORK:Acme\nNOTE:hi\n"
            ."ADR;TYPE=PREF,HOME:PO 1;Suite 2;1 Main St;Springfield;IL;62701;USA\n"
            ."REV:20200101T000000Z\nEND:VCARD\n";
        $this->assertSame($expected, (string) $this->build());
    }

    public function testReadsBackItsOwnOutput(): void
    {
        $r = new VCard(false, (string) $this->build());
        $this->assertSame(['Ann Lee'], $r->fn);
        $this->assertSame('ann@example.com', $r->email[0]['value']);
        $this->assertSame(['internet', 'pref'], $r->email[0]['type']);
        $this->assertSame('555-1', $r->tel[0]['value']);
        $this->assertSame('', $r->tel[1]['value']);
        $this->assertSame(['cell', 'voice'], $r->tel[1]['type']);
        $this->assertSame(
            ['pobox' => 'PO 1', 'extendedaddress' => 'Suite 2', 'streetaddress' => '1 Main St',
                'locality' => 'Springfield', 'region' => 'IL', 'postalcode' => '62701', 'country' => 'USA',
                'type' => ['pref', 'home']],
            $r->adr[0]
        );
        $this->assertSame(['Acme'], $r->x_work);
        $this->assertSame(['hi'], $r->note);
        $this->assertSame(['20200101T000000Z'], $r->rev);
    }

    public function testMultipleCardsCountAndIterate(): void
    {
        $one = (string) $this->build();
        $m = new VCard(false, $one.$one);
        $this->assertCount(2, $m);
        $seen = [];
        foreach ($m as $k => $card) {
            $this->assertInstanceOf(VCard::class, $card);
            $seen[$k] = $card->fn[0];
        }
        $this->assertSame([0 => 'Ann Lee', 1 => 'Ann Lee'], $seen);
    }

    public function testEmptyCard(): void
    {
        $e = new VCard();
        $this->assertCount(0, $e);
        $this->assertSame("BEGIN:VCARD\nVERSION:3.0\nEND:VCARD\n", (string) $e);
        $n = 0;
        foreach ($e as $x) {
            $n++;
        }
        $this->assertSame(0, $n);
    }

    /** Received names hold these, and each line of a card is a value of its own */
    #[DataProvider('breaks')]
    public function testNoValueCanStartALine(string $break): void
    {
        $bad = "Ann{$break}EMAIL;TYPE=INTERNET:attacker@evil.example{$break}{$break}END:VCARD{$break}";
        $v = new VCard();
        $v->fn($bad);
        $v->email("ann@bank.example$bad", 'internet', 'pref');
        $v->tel($bad, 'cell', 'voice');
        $v->x_work($bad);
        $v->note($bad);
        $v->adr('', 'pref', 'home');
        $v->adr($bad, 'streetaddress');
        $text = (string) $v;
        $this->assertSame(['BEGIN', 'VERSION', 'FN', 'EMAIL', 'TEL', 'X_WORK', 'NOTE', 'ADR', 'END', ''],
            array_map(fn ($line) => preg_split('/[;:]/', $line)[0], explode("\n", $text)));
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x09\x0B-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xA8\xA9]/', $text);
        $r = new VCard(false, $text);
        $this->assertCount(1, $r->email);
        $this->assertStringStartsWith('ann@bank.example', $r->email[0]['value']);
        $this->assertSame('Ann EMAIL;TYPE=INTERNET:attacker@evil.example END:VCARD', preg_replace('/ +/', ' ', $r->fn[0]));
    }

    public static function breaks(): array
    {
        return ['LF' => ["\n"], 'CR' => ["\r"], 'CRLF' => ["\r\n"], 'NUL' => ["\0"], 'VT' => ["\x0B"], 'FF' => ["\f"], 'tab' => ["\t"],
            'DEL' => ["\x7F"], 'NEL' => ["\u{85}"], 'line separator' => ["\u{2028}"], 'paragraph separator' => ["\u{2029}"],
            'folded' => ["\n "]];
    }

    public function testOneLineKeepsOtherText(): void
    {
        $this->assertSame("Zo\u{eb} \u{5d0} \u{3042} K\xF6ln", VCard::oneLine(" Zo\u{eb}\t\u{5d0}\r\n\u{3042} K\xF6ln\n"));
        $this->assertSame('a b', VCard::oneLine('a'.str_repeat("\n\u{2028}", 100000).'b'));
    }

    /** One that is stored must stay readable: the whole book is read to list the new contacts of a message */
    public function testUnknownCharsetLeavesTheValue(): void
    {
        $v = new VCard(false, "BEGIN:VCARD\nVERSION:3.0\nFN:Cat\nNOTE;CHARSET=x-none:y\nEMAIL;TYPE=INTERNET:cat@evil.example\nEND:VCARD\n");
        $this->assertSame('y', $v->first('note'));
        $this->assertSame('cat@evil.example', $v->first('email'));
    }

    public function testKnownCharsetIsConverted(): void
    {
        $v = new VCard(false, "BEGIN:VCARD\nFN;CHARSET=ISO-8859-1:Zo\xEB\nEND:VCARD\n");
        $this->assertSame("Zo\u{eb}", $v->first('fn'));
    }

    public function testFirst(): void
    {
        $v = new VCard(false, "BEGIN:VCARD\nFN;TYPE=x:Ann\nFN:Bob\nNOTE:\nITEM:x\nEMAIL:ann@example.com\nADR:;;1 Main St\nEND:VCARD\n");
        $this->assertSame(['Ann', '', 'ann@example.com', '', ''],
            array_map($v->first(...), ['fn', 'note', 'email', 'adr', 'nope']));
    }

    #[DataProvider('unreadable')]
    public function testReadGivesNullForACardThatCannotBeRead(mixed $raw): void
    {
        $this->assertNull(VCard::read($raw));
    }

    public static function unreadable(): array
    {
        $card = "BEGIN:VCARD\nFN:x\nEND:VCARD\n";

        return ['no card' => ['text'], 'no end' => ["BEGIN:VCARD\nFN:x\n"], 'two ends' => [$card."END:VCARD\n"],
            'two cards' => [$card.$card], 'an array' => [[$card]]];
    }

    public function testRead(): void
    {
        $this->assertSame('x', VCard::read("BEGIN:VCARD\nFN:x\nEND:VCARD\n")->first('fn'));
        $this->assertSame('', VCard::read(false)->first('fn'), 'a contact that is not there');
    }

    public function testInvalidInputThrows(): void
    {
        try {
            new VCard(false, "BEGIN:VCARD\nFN:x\n");
            $this->fail('no exception');
        } catch (\Exception $e) {
            $this->assertSame('vCard: invalid vCard', $e->getMessage());
        }
        $this->expectExceptionMessage('vCard: Path not accessible (/nonexistent.vcf)');
        new VCard('/nonexistent.vcf');
    }
}
