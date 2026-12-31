<?php

namespace Telaen\Tests;

use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\Telaen;

class AddressTest extends TestCase
{
    /** @return list<array{name: string, mail: string}> the first address as each of the two parsers reads it */
    private static function parsed(string $header): array
    {
        $t = new Telaen();

        return [$t->getNames($header)[0], $t->getFirstOfNames($header)[0]];
    }

    private function assertAddress(string $mail, string $header): void
    {
        foreach (self::parsed($header) as $a) {
            $this->assertSame($mail, $a['mail'], $header);
        }
    }

    public static function symbols(): array
    {
        $cases = [];
        foreach (str_split("!#$%&'*+-/=?^_`{|}~.") as $c) {
            $cases[$c] = [$c];
        }

        return $cases;
    }

    #[DataProvider('symbols')]
    public function testEverySymbolPhpMailerAllows(string $c): void
    {
        $addresses = $c === '.' ? ["a{$c}b@example.com"] : ["a{$c}b@example.com", "{$c}b@example.com", "a{$c}@example.com"];
        foreach ($addresses as $address) {
            $this->assertTrue(PHPMailer::validateAddress($address), $address);
            // one quote in front of a bare address is left over from a quoted list
            $this->assertAddress($address[0] === "'" ? substr($address, 1) : $address, $address);
            $this->assertAddress($address, "Pat <$address>");
        }
    }

    public static function wholeAddresses(): array
    {
        return array_map(fn ($a) => [$a], [
            "pat.o'neil@example.com",
            'a&b@example.com',
            'bounce+u=example.com@list.org',
            "o'@example.com",
            "'bob'@example.com",
            "'pat.o'neil@example.com",
            "andr\u{e9}.b@example.com",
            "jos\u{e9}@example.com",
            "andr\u{e0}@example.com",       // ends in the byte of a no-break space
            "bob@m\u{fc}nchen.de",
            '"x@y.org"@example.com',
            '"a(b)"@example.com',
            '"a,b;c"@example.com',
            '"john".doe@example.com',
            'john."q@x.org"@example.com',
        ]);
    }

    #[DataProvider('wholeAddresses')]
    public function testNothingIsCutOff(string $address): void
    {
        $this->assertAddress($address, $address);
        $this->assertAddress($address, "Pat <$address>");
    }

    public static function notOneAddress(): array
    {
        return array_map(fn ($a) => [$a], [
            'b@d@example.org',
            'a@example.org b@example.org',
            'a@example.org mailto:b@example.org',
            '"a@example.org" "b@example.org"',
            '"a@example.org"x@example.com',
        ]);
    }

    /** What cannot be read as one address stays as it is, so it cannot be sent to */
    #[DataProvider('notOneAddress')]
    public function testTextThatIsNotOneAddressIsNotCutDownToOne(string $text): void
    {
        foreach (self::parsed($text) as $a) {
            $this->assertFalse(PHPMailer::validateAddress($a['mail']), $a['mail']);
            $this->assertStringContainsString('example', $a['mail']);
        }
    }

    public function testAQuotedAddressAfterANameIsFound(): void
    {
        $this->assertAddress('bob@example.com', 'Bob "bob@example.com"');
    }

    public function testAReceiptIsAskedForByTheWholeAddress(): void
    {
        $t = new Telaen();
        $t->prefs['timezone'] = '+0000';
        $msg = $t->parseHeaders("Date: Mon, 02 Mar 2020 10:00:00 +0000\r\n"
            ."Disposition-Notification-To: pat.o'neil@example.com\r\n");
        $this->assertSame("pat.o'neil@example.com", $msg['headers']['x-receipt-to']);
    }

    public static function strayBackslashes(): array
    {
        return array_map(fn ($a) => [$a], [
            'a\b@example.com',
            'CORP\bob@example.com',
            'bob@example.com\\',
        ]);
    }

    /** Taking it out would make another address of it */
    #[DataProvider('strayBackslashes')]
    public function testABackslashStaysInAnAddressSoThatItIsRefused(string $address): void
    {
        $this->assertFalse(PHPMailer::validateAddress($address));
        $this->assertAddress($address, $address);
        $this->assertAddress($address, "Pat <$address>");
        $this->assertAddress($address, "$address <>");
    }

    public function testALoneBackslashIsNotARecipient(): void
    {
        $this->assertCount(1, (new Telaen())->getNames('bob@example.com, \\'));
    }

    public static function escapedNames(): array
    {
        $bob = 'bob@example.com';

        return [
            'comma' => ["\"Smith\\, John\" <$bob>", 'Smith, John', $bob],
            'apostrophe' => ["\"O\\'Brien\" <$bob>", "O'Brien", $bob],
            'quotes' => ["\"Bob \\\"B\\\" Smith\" <$bob>", 'Bob "B" Smith', $bob],
            'brackets in a comment' => ["$bob (Bob \\(Work\\))", 'Bob (Work)', $bob],
            'backslash' => ["\"C:\\\\temp\" <$bob>", 'C:\temp', $bob],
            'quoted address' => ["\"\\\"$bob\\\"\" <$bob>", "\"$bob\"", $bob],
            'quoted address in a name' => ["\"Bob \\\"$bob\\\"\" <r@example.org>", "Bob \"$bob\"", 'r@example.org'],
            'no address' => ['MAILER\-DAEMON', 'MAILER-DAEMON', 'MAILER-DAEMON'],
        ];
    }

    #[DataProvider('escapedNames')]
    public function testEscapesInNamesAreRead(string $header, string $name, string $mail): void
    {
        foreach (self::parsed($header) as $a) {
            $this->assertSame(['name' => $name, 'mail' => $mail], $a, $header);
        }
    }

    public static function replyLists(): array
    {
        return [
            'end of another' => ['joann@example.org, ann@example.org', 'joann@example.org, ann@example.org'],
            'end of one with a quote' => ["pat.o'neil@example.org, neil@example.org", "pat.o'neil@example.org, neil@example.org"],
            'another one\'s name' => ['"ann@example.org" <joann@work.example>, ann@example.org',
                '"ann@example.org" <joann@work.example>, ann@example.org'],
            'given twice' => ['ann@example.org, "Ann" <ann@example.org>', 'ann@example.org'],
        ];
    }

    #[DataProvider('replyLists')]
    public function testAReplyLeavesOutOnlyRepeats(string $list, string $cleaned): void
    {
        $this->assertSame($cleaned, (new Telaen())->clearNames($list));
    }

    public static function decorated(): array
    {
        $bob = 'bob@example.com';

        return [
            'comment after' => ["$bob (Bob)", $bob, 'Bob'],
            'comment before' => ["(Bob) $bob", $bob, $bob],
            'address in a comment before' => ["(old@example.org) $bob", $bob, $bob],
            'address in a comment after' => ["$bob (was old@example.org)", $bob, 'was old@example.org'],
            'nested comment' => ["$bob (was old@example.org (work))", $bob, 'was old@example.org (work)'],
            'words after' => ["$bob Bob", $bob, 'Bob'],
            'words before' => ["Bob $bob", $bob, $bob],
            'quoted name before' => ["\"Bob Smith\" $bob", $bob, $bob],
            'mailto' => ["mailto:$bob", $bob, $bob],
            'double quotes' => ["\"$bob\"", $bob, $bob],
            'single quotes' => ["'$bob'", $bob, $bob],
            'one stray quote in front' => ["'$bob", $bob, $bob],
            'stray quote, then words' => ["'$bob Bob", $bob, 'Bob'],
            'single quotes, then a comment' => ["'$bob' (Bob)", $bob, 'Bob'],
            'single quotes around all' => ["'$bob (Bob)'", $bob, 'Bob'],
            'dot at the end' => ["$bob.", $bob, $bob],
            'quotes and a dot' => ["'$bob'.", $bob, $bob],
            'IPv4 literal' => ['bob@[192.168.0.1]', 'bob@[192.168.0.1]', 'bob@[192.168.0.1]'],
            'IPv6 literal' => ['bob@[IPv6:2001:db8::1]', 'bob@[IPv6:2001:db8::1]', 'bob@[IPv6:2001:db8::1]'],
            'no domain' => ['MAILER-DAEMON', 'MAILER-DAEMON', 'MAILER-DAEMON'],
            'group' => ["Friends: $bob;", $bob, $bob],
        ];
    }

    #[DataProvider('decorated')]
    public function testWhatStandsAroundAnAddress(string $header, string $mail, string $name): void
    {
        foreach (self::parsed($header) as $a) {
            $this->assertSame(['name' => $name, 'mail' => $mail], $a, $header);
        }
    }
}
