<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\Telaen;
use Telaen\Telaen_core;

class SortTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        class_exists(Telaen_core::class);   // defines IMAP and POP3
    }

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

    private static function msg(string $uidl, int $date, int $size, string $subject, string $from, string $to): array
    {
        return ['uidl' => $uidl, 'date' => $date, 'size' => $size, 'subject' => $subject,
            'headers' => ['from' => $from, 'to' => $to]];
    }

    private static function mail(): array
    {
        return [
            self::msg('a', 300, 20, 'cherry', 'Zed <1@example.org>', 'bob <4@example.org>'),
            self::msg('b', 100, 100, 'Apple', 'alice@example.org', 'Carol <5@example.org>'),
            self::msg('c', 200, 3, 'banana', '"Mallory" <3@example.org>', 'Alice <6@example.org>'),
        ];
    }

    private static function order(int $protocol, string $folder, array $mail, string $by, string $order): string
    {
        $t = new Telaen();
        $t->mail_protocol = $protocol;

        return implode(array_column($t->mailSortMsgs($mail, $folder, $by, $order), 'uidl'));
    }

    public static function columns(): array
    {
        return [
            'date' => ['date', 'bca', 'inbox'],
            'size' => ['size', 'cab', 'inbox'],
            'subject' => ['subject', 'bca', 'inbox'],
            'from name' => ['fromname', 'bca', 'inbox'],
            'to name' => ['toname', 'cab', 'sent'],
        ];
    }

    #[DataProvider('columns')]
    public function testListOrder(string $by, string $ascending, string $folder): void
    {
        $this->assertSame($ascending, self::order(IMAP, $folder, self::mail(), $by, 'ASC'));
        $this->assertSame(strrev($ascending), self::order(IMAP, $folder, self::mail(), $by, 'DESC'));
    }

    #[DataProvider('columns')]
    public function testEqualValuesKeepTheirOrder(string $by, string $ascending, string $folder): void
    {
        $same = array_map(fn ($u) => self::msg($u, 100, 5, 'same', 'a@example.org', 'b@example.org'), ['c', 'a', 'b']);
        $this->assertSame('cab', self::order(IMAP, $folder, $same, $by, 'ASC'));
        $this->assertSame('cab', self::order(IMAP, $folder, $same, $by, 'DESC'));
    }

    public function testColumnWithoutAHeadingSortsByDate(): void
    {
        // only Sent has a To heading, and it has no From heading
        foreach (['inbox' => 'toname', 'work' => 'toname', 'sent' => 'fromname'] as $folder => $by) {
            $this->assertSame('bca', self::order(IMAP, $folder, self::mail(), $by, 'ASC'), "$folder $by");
            $this->assertSame('acb', self::order(IMAP, $folder, self::mail(), $by, 'DESC'), "$folder $by");
        }
    }

    public static function toHeaders(): array
    {
        return [
            'quoted name with separators' => ['"Smith, Ann; Dr" <a@example.org>, b@example.org', 'Smith, Ann; Dr'],
            'encoded Q name' => ['=?ISO-8859-1?Q?Ren=E9?= <r@example.org>, b@example.org', "Ren\u{e9}"],
            'encoded B name' => ['=?UTF-8?B?Wm/Dqw==?= <z@example.org>', "Zo\u{eb}"],
            'group' => ['Friends: a@example.org, b@example.org;', 'a@example.org'],
            'empty group' => ['undisclosed-recipients:;', 'undisclosed-recipients:'],
            'empty header' => ['', ''],
            'empty first address' => [', b@example.org', ''],
        ];
    }

    /** The list shows the first of getNames(); the sort reads it with getFirstOfNames() */
    #[DataProvider('toHeaders')]
    public function testSortNameIsTheListedName(string $header, string $name): void
    {
        $t = new Telaen();
        $this->assertSame($name, $t->getNames($header)[0]['name'] ?? '');
        $this->assertSame($name, $t->getFirstOfNames($header)[0]['name'] ?? '');
    }

    public function testOnlyThePop3InboxStaysAsTheServerHasIt(): void
    {
        $this->assertSame('abc', self::order(POP3, 'inbox', self::mail(), 'date', 'ASC'));
        $this->assertSame('bca', self::order(POP3, 'sent', self::mail(), 'date', 'ASC'));
        $this->assertSame('bca', self::order(POP3, 'spam', self::mail(), 'date', 'ASC'));
    }

    public function testUnknownColumnSortsByDate(): void
    {
        $this->assertSame('bca', self::order(IMAP, 'inbox', self::mail(), 'attach', 'ASC'));
        $this->assertSame('acb', self::order(IMAP, 'inbox', self::mail(), '', 'DESC'));
    }

    public function testDeletedRowsLeaveNoGapsAndMissingHeadersSort(): void
    {
        $mail = self::mail();
        unset($mail[1]);
        $mail[7] = ['uidl' => 'd', 'date' => 0, 'size' => 0, 'subject' => '', 'headers' => []];
        $this->assertSame('dca', self::order(IMAP, 'inbox', $mail, 'fromname', 'ASC'));
        $this->assertSame('dca', self::order(IMAP, 'sent', $mail, 'toname', 'ASC'));
        $this->assertSame([0, 1, 2], array_keys((new Telaen())->mailSortMsgs($mail, 'inbox', 'date', 'ASC')));
    }

    public function testAddressWithoutANameIsItsOwnName(): void
    {
        $t = new Telaen();
        foreach ([$t->getNames('MAILER-DAEMON'), $t->getFirstOfNames('MAILER-DAEMON')] as $names) {
            $this->assertSame([['name' => 'MAILER-DAEMON', 'mail' => 'MAILER-DAEMON']], $names);
        }
    }
}
