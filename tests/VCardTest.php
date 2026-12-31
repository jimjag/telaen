<?php

namespace Telaen\Tests;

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
