<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A server may send replies and items that Telaen did not ask for; they must not change what it gets */
class ImapUnaskedTest extends TestCase
{
    private const OK = "%t OK done\r\n";
    private const MESSAGES = '[2: ["size": 100, "flags": "\SEEN"]]';

    /** @return string[] what the call returned, and PHP's messages */
    private function call(array $call, string $command, string $reply): array
    {
        $scenario = [
            'server' => [
                'greeting' => "* OK ready\r\n",
                'on' => [$command => [$reply]] + [
                    'CAPABILITY' => ["* CAPABILITY IMAP4rev1\r\n".self::OK],
                    'LOGIN' => ["%t OK [CAPABILITY IMAP4rev1 LIST-EXTENDED LIST-STATUS SPECIAL-USE] in\r\n"],
                    'SELECT' => ["* 3 EXISTS\r\n* OK [UIDVALIDITY 7] ok\r\n".self::OK],
                    'LOGOUT' => ["* BYE\r\n".self::OK],
                ],
            ],
            'calls' => [['connect', 'bob', 'secret'], $call, ['close']],
            'client' => [],
        ];
        $text = ImapTranscript::playLimited($scenario, 3);
        preg_match_all('/^(?:=>|   PHP:) .*/m', $text, $m);
        $this->assertSame('=> true', array_shift($m[0]), $text);
        $this->assertSame('=> null', array_pop($m[0]), $text);

        return $m[0];
    }

    #[DataProvider('atSelect')]
    public function testAtSelect(string $line): void
    {
        $this->assertSame(['=> 7'], $this->call(['uidValidity', 'inbox'], 'SELECT',
            "* 3 EXISTS\r\n$line\r\n* OK [UIDVALIDITY 7] ok\r\n".self::OK));
    }

    public static function atSelect(): array
    {
        return [
            'FETCH without a UID' => ['* 2 FETCH (FLAGS (\Seen))'],
            'FETCH with nothing' => ['* 2 FETCH'],
            'FETCH without a list' => ['* 2 FETCH x'],
            'VANISHED with a control character' => ["* VANISHED \x01"],
        ];
    }

    #[DataProvider('atFetch')]
    public function testAtFetch(string $line): void
    {
        $this->assertSame(['=> '.self::MESSAGES], $this->call(['messages', 'inbox'], 'UID FETCH',
            "$line\r\n* 1 FETCH (UID 2 RFC822.SIZE 100 FLAGS (\\Seen))\r\n".self::OK));
    }

    public static function atFetch(): array
    {
        return [
            'VANISHED with a control character' => ["* VANISHED \x01"],
            'BODY is a string' => ['* 1 FETCH (BODY "x" UID 2)'],
            'BODY is NIL' => ['* 1 FETCH (BODY NIL UID 2)'],
            'HEADER.FIELDS is a list' => ['* 1 FETCH (BODY[HEADER.FIELDS (DATE)] (a b) UID 2)'],
            'BODYSTRUCTURE of one part' => ['* 1 FETCH (BODYSTRUCTURE ("message") UID 2)'],
            'MODSEQ is empty' => ['* 1 FETCH (MODSEQ () UID 2)'],
            'ANNOTATION without a value' => ['* 1 FETCH (ANNOTATION (/comment) UID 2)'],
            'INTERNALDATE is a list' => ['* 1 FETCH (INTERNALDATE (a b) UID 2)'],
        ];
    }

    #[DataProvider('atList')]
    public function testAtList(array $call, string $line, string $result): void
    {
        $this->assertSame(["=> $result"], $this->call($call, 'LIST',
            "* LIST () \"/\" INBOX\r\n$line\r\n* LIST (\\Sent) \"/\" Verzonden\r\n".self::OK));
    }

    public static function atList(): array
    {
        return [
            'STATUS' => [['systemFolders'], '* STATUS (a) (b c)', '["sent": "Verzonden"]'],
            'MYRIGHTS' => [['systemFolders'], '* MYRIGHTS (a) b', '["sent": "Verzonden"]'],
            'LSUB' => [['folders'], '* LSUB () "/" Subscribed', '["INBOX", "Verzonden"]'],
        ];
    }

    #[DataProvider('atMessage')]
    public function testAtMessage(string $items, string $result): void
    {
        $this->assertSame(["=> $result"], $this->call(['message', 'inbox', 2], 'UID FETCH', "* 1 FETCH (UID 2 $items)\r\n".self::OK));
    }

    public static function atMessage(): array
    {
        return [
            'RFC822.TEXT after the message' => ['BODY[] "whole" RFC822.TEXT "text"', '"whole"'],
            'RFC822.TEXT instead of the message' => ['RFC822.TEXT "text"', 'false'],
            'RFC822 is the message under its old name' => ['RFC822 "whole"', '"whole"'],
        ];
    }
}
