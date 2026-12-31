<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A folder name that is not known must not be guessed, nor sent to the server */
class ImapLookupTest extends TestCase
{
    private const OK = "%t OK done\r\n";
    private const NO = "%t NO not now\r\n";
    private const LIST = "* LIST () \"/\" INBOX\r\n* LIST (\\Junk) \"/\" Bulk\r\n* LIST () \"/\" spam\r\n".self::OK;
    private const PLAIN = "* LIST () \"/\" INBOX\r\n* LIST () \"/\" Bulk\r\n* LIST () \"/\" spam\r\n".self::OK;

    /** @return array{string, string[]} what the call returned, and the commands that it sent */
    private function call(array $call, array $on, string $caps = 'IMAP4rev1'): array
    {
        $text = ImapTranscript::play([
            'server' => [
                'greeting' => "* OK ready\r\n",
                'on' => $on + [
                    'CAPABILITY' => self::capabilities("* CAPABILITY $caps\r\n".self::OK),
                    'LOGIN' => ["%t OK [CAPABILITY $caps] in\r\n"],
                    'SELECT' => ["* 3 EXISTS\r\n* OK [UIDVALIDITY 7] ok\r\n".self::OK],
                    'UID FETCH' => ["* 1 FETCH (UID 2)\r\n".self::OK],
                ],
            ],
            'calls' => [['connect', 'bob', 'secret'], $call],
            'client' => [],
        ]);
        $text = strstr($text, "== $call[0](");
        $this->assertSame(1, preg_match('/^=> (.*)$/m', $text, $m));
        preg_match_all('/^C: A\d+ (.*)$/m', $text, $sent);

        return [$m[1], $sent[1]];
    }

    /** connect() asks twice */
    private static function capabilities(string $afterLogin): array
    {
        $before = "* CAPABILITY IMAP4rev1\r\n".self::OK;

        return [$before, $before, $afterLogin];
    }

    #[DataProvider('listings')]
    public function testSystemFolders(string $result, array $list, string $caps, array $capability = []): void
    {
        $this->assertSame($result, $this->call(['systemFolders'], ['LIST' => $list] + $capability, $caps)[0]);
    }

    public static function listings(): array
    {
        $plain = 'IMAP4rev1';
        $special = 'IMAP4rev1 LIST-EXTENDED LIST-STATUS SPECIAL-USE';
        $late = fn (string $reply) => ['CAPABILITY' => self::capabilities($reply)];
        $cut = ["* LIST () \"/\" INBOX\r\n* LIST () \"/\" sp", 'DROP'];

        return [
            'both answered' => ['["spam": "Bulk"]', [self::LIST, self::PLAIN], $special],
            'second refused' => ['false', [self::LIST, self::NO], $special],
            'second lost' => ['false', [self::LIST, $cut], $special],
            'second refused, no SPECIAL-USE' => ['false', [self::PLAIN, self::NO], $plain],
            'first lost' => ['false', [$cut], $plain],
            'first refused' => ['false', [self::NO, self::PLAIN], $special],
            'first refused, SPECIAL-USE only known after login' => ['false', [self::NO, self::PLAIN], $plain,
                $late("* CAPABILITY $special\r\n".self::OK)],
            'first refused, and it does not tell what it can do' => ['false', [self::NO, self::PLAIN], $plain, $late(self::NO)],
            'first refused, no SPECIAL-USE' => ['["spam": "spam"]', [self::NO, self::PLAIN], $plain],
        ];
    }

    #[DataProvider('emptyNames')]
    public function testEmptyNameIsNotSent(array $call): void
    {
        $this->assertSame(['false', []], $this->call($call, []));
    }

    public static function emptyNames(): array
    {
        return array_map(fn ($c) => [$c], [
            'copy to' => ['copy', 'inbox', 2, ''],
            'copy from' => ['copy', '', 2, 'Trash'],
            'createFolder' => ['createFolder', ''],
            'deleteFolder' => ['deleteFolder', ''],
            'append' => ['append', '', "x\r\n"],
            'setFlag' => ['setFlag', '', 2, 'deleted', true],
            'expunge' => ['expunge', ''],
            'messages' => ['messages', ''],
            'headers' => ['headers', '', [2]],
            'message' => ['message', '', 2],
            'uidValidity' => ['uidValidity', ''],
        ]);
    }
}
