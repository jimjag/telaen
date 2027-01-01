<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;
use Telaen\Telaen;
use Telaen\VCard;

/** The addresses of a message that can be added to the address book or blocked */
class ContactListsTest extends TestCase
{
    private static function message(array $headers): array
    {
        return ['uidl' => 'x', 'headers' => $headers];
    }

    private static function card(string $name, string $mail): string
    {
        $v = new VCard();
        $v->fn($name);
        $v->email($mail, 'internet', 'pref');

        return strval($v);
    }

    private static function filter(int $type, int $field, string $match): array
    {
        return ['type' => $type, 'field' => $field, 'match' => $match, 'moveto' => ''];
    }

    /** @return array{0: string[], 1: int[]} The addresses and the indexes, which must be their places */
    private static function columns(array $list): array
    {
        return [array_column($list, 'mail'), array_column($list, 'index')];
    }

    public function testNewContactsComeFromAllThreeHeadersInOrder(): void
    {
        $list = (new Telaen())->newContacts(self::message([
            'from' => 'Ann Lee <ann@example.com>', 'to' => 'bob@example.com', 'cc' => 'Cy <cy@example.com>',
        ]), []);
        $this->assertSame([['ann@example.com', 'bob@example.com', 'cy@example.com'], [0, 1, 2]], self::columns($list));
        $this->assertSame('Ann Lee', $list[0]['name']);
    }

    public function testKnownContactIsLeftOut(): void
    {
        $list = (new Telaen())->newContacts(self::message([
            'from' => 'Ann <ANN@example.com>', 'to' => 'bob@example.com, Dee <dee@example.com>',
        ]), ['Ann' => self::card('Ann', 'ann@Example.com')]);
        $this->assertSame([['bob@example.com', 'dee@example.com'], [0, 1]], self::columns($list));
    }

    public function testCardThatCannotBeReadHidesNobody(): void
    {
        $list = (new Telaen())->newContacts(self::message(['from' => 'ann@example.com']), [
            'Broken' => 'no card',
            'Array' => [],
            'Charset' => "BEGIN:VCARD\nFN:Cat\nNOTE;CHARSET=x-none:y\nEMAIL;TYPE=INTERNET:cat@evil.example\nEND:VCARD\n",
            'Two' => self::card('One', 'one@example.com').self::card('Two', 'two@example.com'),
        ]);
        $this->assertSame([['ann@example.com'], [0]], self::columns($list));
    }

    public function testAddressInTwoHeadersAppearsOnce(): void
    {
        $list = (new Telaen())->newContacts(self::message([
            'from' => 'Ann <ann@example.com>', 'cc' => 'Other Name <Ann@Example.com>, cy@example.com',
        ]), []);
        $this->assertSame([['ann@example.com', 'cy@example.com'], [0, 1]], self::columns($list));
        $this->assertSame('Ann', $list[0]['name']);
    }

    public function testInvalidAddressIsLeftOut(): void
    {
        $t = new Telaen();
        $msg = self::message(['from' => 'No One <not-an-address>, ann@example.com']);
        $this->assertSame([['ann@example.com'], [0]], self::columns($t->newContacts($msg, [])));
        $this->assertSame([['ann@example.com'], [0]], self::columns($t->blockable($msg, [])));
    }

    public function testOnlySendersCanBeBlocked(): void
    {
        $list = (new Telaen())->blockable(self::message([
            'from' => 'ann@example.com, cy@example.com', 'to' => 'bob@example.com', 'cc' => 'dee@example.com',
        ]), []);
        $this->assertSame([['ann@example.com', 'cy@example.com'], [0, 1]], self::columns($list));
    }

    public function testBlockedSenderIsLeftOut(): void
    {
        $msg = self::message(['from' => 'Ann <ann@example.com>, cy@example.com']);
        $t = new Telaen();
        $this->assertSame([['cy@example.com'], [0]],
            self::columns($t->blockable($msg, [self::filter(FL_TYPE_DELETE, FL_FIELD_FROM, 'ANN@example.com')])));
        // a filter that does something else with it does not block it
        $this->assertSame([['ann@example.com', 'cy@example.com'], [0, 1]], self::columns($t->blockable($msg, [
            self::filter(FL_TYPE_MOVE, FL_FIELD_FROM, 'ann@example.com'),
            self::filter(FL_TYPE_DELETE, FL_FIELD_SUBJECT, 'cy@example.com'),
        ])));
    }

    public function testMessageWithoutThoseHeaders(): void
    {
        $t = new Telaen();
        $this->assertSame([], $t->newContacts(self::message([]), []));
        $this->assertSame([], $t->blockable(self::message([]), []));
    }
}
