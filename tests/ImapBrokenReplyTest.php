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

        return [
            'folders, closed' => [['folders'], 'LIST', [$list.'* OK still', 'DROP']],
            'messages, closed' => [['messages', 'inbox'], 'UID FETCH', [self::FETCH.'* OK still', 'DROP']],
            'messages, silent' => [['messages', 'inbox'], 'UID FETCH', [self::FETCH.'* OK still', 'READ']],
            'copy without UIDPLUS, closed' => [['copy', 'inbox', 2, 'Trash'], 'UID COPY', ['* OK still', 'DROP']],
            'setFlag, closed' => [...$flag, ['* OK still', 'DROP']],
            'setFlag, closed between CR and LF' => [...$flag, ["* OK still\r", 'DROP']],
            'append, closed in the last line' => [...$append, ['%t OK do', 'DROP']],
        ];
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
