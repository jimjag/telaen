<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Replies that are damaged on the way must neither hang Telaen nor give it half a message */
class ImapBrokenReplyTest extends TestCase
{
    private const OK = "%t OK done\r\n";
    private const FETCH = "* 1 FETCH (UID 2 RFC822.SIZE 9 FLAGS ())\r\n";
    private const LIMIT = 8;

    /** @return string[] what the last call returned, and what changed or went wrong */
    private function call(array $call, string $command, string|array $reply): array
    {
        $text = ImapTranscript::playLimited([
            'server' => [
                'greeting' => "* OK ready\r\n",
                'on' => [$command => [$reply]] + [
                    'CAPABILITY' => ["* CAPABILITY IMAP4rev1\r\n".self::OK],
                    'LOGIN' => ["%t OK [CAPABILITY IMAP4rev1] in\r\n"],
                    'SELECT' => ["* 3 EXISTS\r\n* OK [UIDVALIDITY 7] ok\r\n".self::OK],
                    'UID FETCH' => [self::FETCH.self::OK],
                ],
            ],
            'calls' => [['connect', 'bob', 'secret'], $call],
            'client' => ['timeout' => 1],
        ], self::LIMIT);
        preg_match_all('/^(?:=>|   ).*/m', strstr($text, "== $call[0]("), $m);

        return $m[0];
    }

    #[DataProvider('controlCharacters')]
    public function testControlCharacterIsDropped(array $call, string $command, string $line): void
    {
        $reply = fn (string $line) => "$line\r\n* LIST () \"/\" INBOX\r\n* 2 FETCH (UID 5 RFC822.SIZE 9 FLAGS ())\r\n".self::OK;
        $clean = $this->call($call, $command, $reply(str_replace('^', '', $line)));
        $this->assertStringStartsWith('=> [', end($clean));
        foreach (["\x01", "\x1F", "\x7F", "\x01\x02 \x7F"] as $bytes) {
            $this->assertSame($clean, $this->call($call, $command, $reply(str_replace('^', $bytes, $line))));
        }
    }

    public static function controlCharacters(): array
    {
        $fetch = [['messages', 'inbox'], 'UID FETCH'];
        $list = [['folders'], 'LIST'];

        return [
            'FETCH, nothing else' => [...$fetch, '* 1 FETCH (^)'],
            'FETCH, before a name' => [...$fetch, '* 1 FETCH (^UID 4 FLAGS (\Seen))'],
            'FETCH, before a value' => [...$fetch, '* 1 FETCH (UID ^4 FLAGS ^(\Seen))'],
            'FETCH, in a list' => [...$fetch, '* 1 FETCH (UID 4 FLAGS (^\Seen ^))'],
            'LIST, instead of the name' => [...$list, '* LIST () "/" ^'],
            'LIST, before the name' => [...$list, '* LIST () "/" ^Foo'],
            'LIST, before the rest' => [...$list, '* LIST ^(^\Noselect) ^"/" Foo'],
        ];
    }

    public function testControlCharacterInLiteralIsKept(): void
    {
        $this->assertSame(['=> "<01><7F>x<01>"'], $this->call(['message', 'inbox', 4], 'UID FETCH',
            "* 1 FETCH (UID 4 BODY[] \x01{4}\r\n\x01\x7Fx\x01)\r\n".self::OK));
    }

    #[DataProvider('cutOff')]
    public function testReplyCutOffAtLiteral(array $call, string $command, array $reply): void
    {
        $name = str_replace('UID ', '', $command);
        $this->assertSame(['=> false', "   error: \"$name: Connection error\"", '   not connected'], $this->call($call, $command, $reply));
    }

    public static function cutOff(): array
    {
        $fetch = [['message', 'inbox', 7], 'UID FETCH'];
        $announce = "* 1 FETCH (UID 7 BODY[] {50}\r\n";

        return [
            'closed' => [...$fetch, [$announce, 'DROP']],
            'silent' => [...$fetch, [$announce, 'READ']],
            'after an empty literal' => [...$fetch, ["* 1 FETCH (UID 7 BODY[] {0}\r\n", 'DROP']],
            'after data that looks like a literal' => [...$fetch, [$announce."x {3}\r\n", 'DROP']],
            'after a whole literal that looks like one' => [...$fetch, ["* 1 FETCH (UID 7 BODY[] {7}\r\nx {0}\r\n", 'DROP']],
            'folder list' => [['folders'], 'LIST', ["* LIST () \"/\" INBOX\r\n* LIST () \"/\" {5}\r\n", 'DROP']],
            'stalled for too long' => [...$fetch, self::stalled('3.5', 20)],
        ];
    }

    #[DataProvider('cutOffLines')]
    public function testReplyCutOffInLine(array $call, string $command, array $reply): void
    {
        $result = $this->call($call, $command, $reply);
        $this->assertSame('=> false', $result[0]);
        $this->assertStringEndsWith(': Connection error"', $result[1]);
        $this->assertSame('   not connected', end($result));
    }

    public static function cutOffLines(): array
    {
        $list = "* LIST () \"/\" INBOX\r\n";
        $flag = [['setFlag', 'inbox', 2, 'seen', true], 'UID STORE'];
        $append = [['append', 'inbox', 'x'], 'APPEND'];
        $status = [['unseen', 'Lists'], 'STATUS'];

        return [
            'folders, closed' => [['folders'], 'LIST', [$list.'* OK still', 'DROP']],
            'messages, closed' => [['messages', 'inbox'], 'UID FETCH', [self::FETCH.'* OK still', 'DROP']],
            'messages, silent' => [['messages', 'inbox'], 'UID FETCH', [self::FETCH.'* OK still', 'READ']],
            'copy without UIDPLUS, closed' => [['copy', 'inbox', 2, 'Trash'], 'UID COPY', ['* OK still', 'DROP']],
            'setFlag, closed' => [...$flag, ['* OK still', 'DROP']],
            'setFlag, closed between CR and LF' => [...$flag, ["* OK still\r", 'DROP']],
            'status, closed' => [...$status, ['* STATUS Lists (UNSEEN 3)', 'DROP']],
            'status, closed before the last line' => [...$status, ["* STATUS Lists (UNSEEN 3)\r\n", 'DROP']],
            'status, closed in a literal' => [...$status, ["* STATUS {5}\r\nLis", 'DROP']],
            'status, silent' => [...$status, ["* STATUS Lists (UNSEEN 3)\r\n", 'READ']],
            'append, closed in the last line' => [...$append, ['%t OK do', 'DROP']],
        ];
    }

    #[DataProvider('statusLines')]
    public function testStatusLine(string $folder, string $line, int|false $unseen): void
    {
        $this->assertSame(['=> '.json_encode($unseen)], $this->call(['unseen', $folder], 'STATUS', "$line\r\n".self::OK));
    }

    public static function statusLines(): array
    {
        $names = [
            'quoted without need' => ['Lists', '"Lists"', 3],
            'literal without need' => ['Lists', "{5}\r\nLists", 3],
            'other case' => ['Lists', 'lists', false],
            'other case, quoted' => ['Lists', '"LISTS"', false],
            'INBOX in other case' => ['inbox', 'iNbOx', 3],
            'INBOX quoted, in other case' => ['inbox', '"inbox"', 3],
            'INBOX as a literal, in other case' => ['inbox', "{5}\r\nInbox", 3],
            'INBOX instead of the folder' => ['Lists', 'INBOX', false],
            'folder instead of INBOX' => ['inbox', 'Lists', false],
            'below INBOX in other case' => ['INBOX/a', 'inbox/a', false],
            'longer' => ['Lists', 'Lists2', false],
            'shorter' => ['Lists', 'List', false],
            'missing' => ['Lists', '', false],
            'empty' => ['Lists', '""', false],
            'empty literal' => ['Lists', "{0}\r\n", false],
            'NIL' => ['Lists', 'NIL', false],
            'folder called NIL' => ['NIL', 'NIL', 3],
            'folder called 0' => ['0', '0', 3],
            'a list' => ['Lists', '(Lists)', false],
            'quote not closed' => ['Lists', '"Lists', false],
            'quote not opened' => ['Lists', 'Lists"', false],
            'backslash before the last quote' => ['Lists', '"Lists\\"', false],
            'only a quote' => ['Lists', '"', false],
            'text after the quoted name' => ['Lists', '"Lists"x', false],
            'literal too short' => ['Lists', "{4}\r\nLists", false],
            'literal with a line end' => ['Lists', "{7}\r\nLists\r\n", false],
            'folder like a literal' => ['x{5}', '"x{5}"', 3],
            'folder with brackets' => ['a[b]', 'a[b]', 3],
            'folder like a reply' => ['Lists (UNSEEN 9)', '"Lists (UNSEEN 9)"', 3],
            'control character before it' => ['Lists', "\x01Lists", false],
        ];
        $items = [
            'zero' => ['(UNSEEN 0)', 0],
            'leading zeros' => ['(UNSEEN 007)', 7],
            '32 bits' => ['(UNSEEN 4294967295)', 4294967295],
            'the largest int' => ['(UNSEEN 9223372036854775807)', PHP_INT_MAX],
            'one more than that' => ['(UNSEEN 9223372036854775808)', false],
            'negative' => ['(UNSEEN -1)', false],
            'plus sign' => ['(UNSEEN +1)', false],
            'fraction' => ['(UNSEEN 1.5)', false],
            'exponent' => ['(UNSEEN 1e3)', false],
            'hexadecimal' => ['(UNSEEN 0x1F)', false],
            'text after the number' => ['(UNSEEN 3x)', false],
            'line feed after the number' => ["(UNSEEN 3\n)", false],
            'quoted number' => ['(UNSEEN "3")', false],
            'NIL' => ['(UNSEEN NIL)', false],
            'nothing' => ['()', false],
            'no list' => ['', false],
            'no parentheses' => ['UNSEEN 3', false],
            'only the last parenthesis' => ['UNSEEN 3)', false],
            'number first' => ['(3 UNSEEN)', false],
            'longer name' => ['(UNSEENX 3)', false],
            'after an item without a number' => ['(MESSAGES UNSEEN 3)', false],
            'after an unknown item' => ['(X-NEW 5 UNSEEN 3)', 3],
            'after a value that is no number' => ['(X-NEW NIL UNSEEN 3)', 3],
            'before an item without a number' => ['(UNSEEN 3 MESSAGES)', 3],
            'twice' => ['(UNSEEN 2 UNSEEN 3)', 3],
            'a list in the list' => ['((UNSEEN 3))', false],
            'two lists' => ['(UNSEEN 3) (UNSEEN 4)', false],
            'text after the list' => ['(UNSEEN 3) x', false],
            'space after the list' => ['(UNSEEN 3) ', 3],
        ];
        $all = ['other reply' => ['Lists', '* XSTATUS Lists (UNSEEN 3)', false], 'nothing after STATUS' => ['Lists', '* STATUS', false],
            'no star' => ['Lists', 'STATUS Lists (UNSEEN 3)', false], 'no space before the list' => ['Lists', '* STATUS Lists(UNSEEN 3)', false]];
        foreach ($names as $what => [$folder, $name, $unseen]) {
            $all["name: $what"] = [$folder, "* STATUS $name (UNSEEN 3)", $unseen];
        }
        foreach ($items as $what => [$list, $unseen]) {
            $all["items: $what"] = ['Lists', "* STATUS Lists $list", $unseen];
        }

        return $all;
    }

    public function testPauseInLine(): void
    {
        $this->assertSame(['=> ["INBOX", "Foo"]'], $this->call(['folders'], 'LIST',
            ["* LIST () \"/\" INBOX\r\n* OK st", 'PAUSE 1.5', "ill\r\n* LIST () \"/\" Foo\r\n%t O", 'PAUSE 1.5', "K done\r\n"]));
    }

    #[DataProvider('pauses')]
    public function testPauseInLiteral(int ...$after): void
    {
        $this->assertSame(['=> "'.str_replace("\r\n", '<0D><0A>', self::mail()).'"'],
            $this->call(['message', 'inbox', 7], 'UID FETCH', self::stalled('1.5', ...$after)));
    }

    public static function pauses(): array
    {
        return ['before the first byte' => [0], 'in the middle' => [20], 'twice' => [0, 20]];
    }

    private static function mail(): string
    {
        return "Subject: x\r\n\r\n".str_repeat("line of text\r\n", 10);
    }

    /** The mail with a pause at each of these offsets */
    private static function stalled(string $seconds, int ...$after): array
    {
        $mail = self::mail();
        $said = '* 1 FETCH (UID 7 BODY[] {'.strlen($mail)."}\r\n";
        $reply = [];
        $from = 0;
        foreach ($after as $at) {
            array_push($reply, $said.substr($mail, $from, $at - $from), "PAUSE $seconds");
            [$said, $from] = ['', $at];
        }
        $reply[] = substr($mail, $from).")\r\n".self::OK;

        return $reply;
    }
}
