<?php

namespace Telaen\Tests;

/**
 * What is played against ImapClient; the transcripts are in fixtures/imap/.
 * "bug-..." is behaviour that is wrong, written down as it is.
 */
class ImapScenarios
{
    private const IN = ['connect', 'bob', 'secret'];
    private const OUT = ['close'];
    private const OK = '%t OK done'."\r\n";
    private const SELECTED = "* FLAGS (\\Answered \\Flagged \\Deleted \\Seen \\Draft)\r\n* 3 EXISTS\r\n* 0 RECENT\r\n"
        ."* OK [UNSEEN 2] first\r\n* OK [UIDVALIDITY 7] ok\r\n* OK [UIDNEXT 10] ok\r\n"
        ."* OK [PERMANENTFLAGS (\\Answered \\Flagged \\Deleted \\Seen \\Draft \\*)] ok\r\n";
    private const SELECT = self::SELECTED."%t OK [READ-WRITE] done\r\n";
    private const READONLY = self::SELECTED."%t OK [READ-ONLY] done\r\n";

    /** @return array<string, array{server: array, calls: list<array>, client: array, trusted: bool}> */
    public static function all(): array
    {
        return self::greeting() + self::login() + self::tls() + self::folders() + self::status() + self::select() + self::listing()
            + self::message() + self::flags() + self::copy() + self::expunge() + self::append() + self::injection()
            + self::lost() + self::bugs();
    }

    /**
     * @param list<array> $calls method and arguments
     * @param array $on see smoke/imapscript.php
     */
    private static function s(array $calls, array $on = [], string|array $greeting = '* OK ready', array $more = []): array
    {
        return [
            'server' => [
                'greeting' => is_array($greeting) ? $greeting : ($greeting === '' ? '' : "$greeting\r\n"),
                'tls' => $more['tls'] ?? false,
                'on' => array_map(fn ($r) => (array) $r, $on) + [
                    'CAPABILITY' => [self::caps('IMAP4rev1')],
                    'LOGIN' => ["%t OK [CAPABILITY IMAP4rev1 UIDPLUS] in\r\n"],
                    'SELECT' => [self::SELECT],
                    'LIST' => ["* LIST () \"/\" INBOX\r\n".self::OK],
                    'LOGOUT' => ["* BYE\r\n%t OK bye\r\n"],
                ],
            ],
            'calls' => $calls,
            'client' => $more['client'] ?? [],
            'trusted' => $more['trusted'] ?? false,
        ];
    }

    /** Log in, make the calls and log out */
    private static function in(array $calls, array $on = []): array
    {
        return self::s([self::IN, ...$calls, self::OUT], $on);
    }

    private static function caps(string $caps): string
    {
        return "* CAPABILITY $caps\r\n%t OK done\r\n";
    }

    /** Log in to a server that has these capabilities before the login and after it */
    private static function auth(string $caps, array $on = [], string $password = 'secret', string $user = 'bob'): array
    {
        return self::s([['connect', $user, $password], ['loginRefused'], self::OUT], $on + ['CAPABILITY' => self::caps($caps)]);
    }

    private static function greeting(): array
    {
        $calls = [self::IN, ['loginRefused'], ['connected'], ['folders'], self::OUT];

        return [
            'greeting-ok' => self::s($calls),
            'greeting-capability' => self::s($calls, [], '* OK [CAPABILITY IMAP4rev1 LOGINDISABLED AUTH=PLAIN SASL-IR] ready'),
            'greeting-preauth' => self::s($calls, [], '* PREAUTH welcome'),
            'greeting-bye' => self::s($calls, [], '* BYE too busy'),
            'greeting-wrong-protocol' => self::s($calls, [], '220 mail ESMTP'),
            'greeting-empty-line' => self::s($calls, [], ["\r\n"]),
            'greeting-hangs-up' => self::s($calls, [], ['DROP']),
            'greeting-silent' => self::s($calls, [], '', ['client' => ['timeout' => 1]]),
            'greeting-capability-refused' => self::s($calls, ['CAPABILITY' => "%t BAD what?\r\n"]),
            'connect-no-user' => self::s([['connect', '', 'secret'], ['loginRefused'], ['connected'], self::OUT]),
            'connect-no-password' => self::s([['connect', 'bob', ''], ['loginRefused'], ['connected'], self::OUT]),
            'connect-no-host' => self::s([self::IN, ['loginRefused']], [], '', ['client' => ['host' => '']]),
            'connect-default-timeout' => self::s([self::IN, self::OUT], [], '* OK ready', ['client' => ['timeout' => 0]]),
            'connect-negative-timeout' => self::s([self::IN, self::OUT], [], '* OK ready', ['client' => ['timeout' => -1]]),
            'connect-no-server' => self::s([self::IN, ['loginRefused'], ['connected'], self::OUT], [], '', ['client' => ['port' => 1]]),
            'connect-before-anything' => self::s([['connected'], ['error'], ['loginRefused'], self::OUT, ['capabilities'],
                ['folders'], ['systemFolders'], ['messages', 'inbox'], ['message', 'inbox', 1],
                ['append', 'inbox', 'x'], ['expunge', 'inbox', [1]], ['expunge', 'inbox']]),
            'connect-again' => self::s([self::IN, ['uidValidity', 'inbox'], self::OUT, ['connected'], self::IN,
                ['headers', 'inbox', []], ['message', 'inbox', 2], self::OUT, self::OUT]),
            'connect-again-after-refusal' => self::s([['connect', 'bob', 'wrong'], ['loginRefused'], self::IN, ['loginRefused'], self::OUT],
                ['LOGIN' => ["%t NO no\r\n", self::OK]]),
        ];
    }

    private static function login(): array
    {
        $plain = ['AUTHENTICATE' => [["+ \r\n", 'READ', "%t OK [CAPABILITY IMAP4rev1 UIDPLUS] in\r\n"]]];
        $cram = ['AUTHENTICATE' => [['+ '.base64_encode('<1896.697170952@example.com>')."\r\n", 'READ', self::OK]]];
        $login = ['AUTHENTICATE' => [['+ '.base64_encode('Username:')."\r\n", 'READ', '+ '.base64_encode('Password:')."\r\n", 'READ', self::OK]]];
        $all = [];
        foreach ([
            'no' => "%t NO wrong password\r\n",
            'no-with-code' => "%t NO [AUTHENTICATIONFAILED] Invalid credentials\r\n",
            'no-without-text' => "%t NO\r\n",
            'bad' => "%t BAD syntax\r\n",
            'bye' => ["* BYE go away\r\n", 'DROP'],
            'hangs-up' => ['DROP'],
            'unknown-result' => "%t MAYBE later\r\n",
        ] as $how => $reply) {
            $all["login-$how"] = self::auth('IMAP4rev1', ['LOGIN' => [$reply]]);
            $all["auth-plain-ir-$how"] = self::auth('IMAP4rev1 AUTH=PLAIN SASL-IR', ['AUTHENTICATE' => [$reply]]);
            $all["auth-plain-$how"] = self::auth('IMAP4rev1 AUTH=PLAIN', ['AUTHENTICATE' => [["+ \r\n", 'READ', ...(array) $reply]]]);
        }
        $odd = "p\"w\\d {5} (*%";
        $eight = "gr\xC3\xBC\xC3\x9Fe\r\nA99 DELETE INBOX";

        return $all + [
            'login-odd-password' => self::auth('IMAP4rev1', [], $odd, 'bob smith@example.com'),
            'login-literal' => self::auth('IMAP4rev1', [], $eight, "b\xC3\xB6b"),
            'login-literal-plus' => self::auth('IMAP4rev1 LITERAL+', [], $eight, "b\xC3\xB6b"),
            'login-literal-minus' => self::auth('IMAP4rev1 LITERAL-', [], $eight, "b\xC3\xB6b"),
            'login-literal-minus-4096' => self::auth('IMAP4rev1 LITERAL-', [], str_repeat("\xC3\xB6", 2048)),
            'login-literal-minus-4097' => self::auth('IMAP4rev1 LITERAL-', [], str_repeat("\xC3\xB6", 2048).'x'),
            'login-literal-minus-long' => self::auth('IMAP4rev1 LITERAL-', [], str_repeat("\xC3\xB6", 2049)),
            'login-literal-in-literal' => self::auth('IMAP4rev1', [], "\xC3\xB6{4}\r\nA99 NOOP"),
            'login-literal-cr-and-lf' => self::auth('IMAP4rev1', [], "p\nw", "b\rb"),
            'login-literal-nul' => self::auth('IMAP4rev1', [], "p\0w", 'bob'),
            'login-literal-refused' => self::auth('IMAP4rev1', ['LITERAL' => "%t NO too big\r\n"], $eight),
            'login-literal-hangs-up' => self::auth('IMAP4rev1', ['LITERAL' => [['DROP']]], $eight),
            'login-untagged-capability' => self::s([self::IN, ['copy', 'inbox', 2, 'Trash'], self::OUT],
                ['LOGIN' => "* CAPABILITY IMAP4rev1 UIDPLUS\r\n%t OK in\r\n", 'UID FETCH' => "* 1 FETCH (UID 2)\r\n".self::OK]),
            'login-capability-not-told' => self::s([self::IN, ['copy', 'inbox', 2, 'Trash'], ['copy', 'inbox', 2, 'Trash'], self::OUT],
                ['CAPABILITY' => [self::caps('IMAP4rev1'), self::caps('IMAP4rev1'), self::caps('IMAP4rev1 UIDPLUS')],
                    'LOGIN' => self::OK, 'UID FETCH' => "* 1 FETCH (UID 2)\r\n".self::OK]),
            'login-preferred-to-auth-login' => self::auth('IMAP4rev1 AUTH=LOGIN', $login),
            'login-disabled-second-time' => self::auth('', ['CAPABILITY' => [self::caps('IMAP4rev1'), self::caps('IMAP4rev1 LOGINDISABLED')]]),
            'login-only-unsupported-auth' => self::auth('IMAP4rev1 AUTH=XOAUTH2 AUTH=GSSAPI AUTH=DIGEST-MD5'),
            'auth-login' => self::auth('IMAP4rev1 AUTH=LOGIN LOGINDISABLED', $login, "p\xC3\xB6"),
            'auth-login-not-offered' => self::auth('IMAP4rev1 LOGINDISABLED', ['AUTHENTICATE' => "%t NO not here\r\n"]),
            'auth-login-user-refused' => self::auth('IMAP4rev1 AUTH=LOGIN LOGINDISABLED', ['AUTHENTICATE' => [["+ \r\n", 'READ', "%t NO who?\r\n"]]]),
            'auth-login-password-refused' => self::auth('IMAP4rev1 AUTH=LOGIN LOGINDISABLED',
                ['AUTHENTICATE' => [["+ \r\n", 'READ', "+ \r\n", 'READ', "%t NO wrong\r\n"]]]),
            'auth-plain' => self::auth('IMAP4rev1 AUTH=PLAIN', $plain, "p\xC3\xB6"),
            'auth-plain-capability-in-ok' => self::s([self::IN, ['expunge', 'inbox', [2]], self::OUT], $plain + ['CAPABILITY' => self::caps('IMAP4rev1 AUTH=PLAIN')]),
            'auth-plain-ir' => self::auth('IMAP4rev1 AUTH=PLAIN SASL-IR',
                ['AUTHENTICATE' => "%t OK [CAPABILITY IMAP4rev1 UIDPLUS] in\r\n"], "p\xC3\xB6"),
            'auth-plain-ir-ok-without-text' => self::auth('IMAP4rev1 AUTH=PLAIN SASL-IR', ['AUTHENTICATE' => "%t OK\r\n"]),
            'auth-plain-empty-answer' => self::auth('IMAP4rev1 AUTH=PLAIN', ['AUTHENTICATE' => "\r\n"]),
            'auth-plain-ir-long' => self::auth('IMAP4rev1 AUTH=PLAIN SASL-IR', [], str_repeat('long', 300)),
            // a tagged OK has ended the command: nothing more may be sent for it
            'auth-plain-ok-instead-of-ready' => self::auth('IMAP4rev1 AUTH=PLAIN', ['AUTHENTICATE' => [["%t OK\r\n", 'READ', "%t OK\r\n"]]]),
            'auth-login-ok-instead-of-ready' => self::auth('IMAP4rev1 AUTH=LOGIN LOGINDISABLED',
                ['AUTHENTICATE' => [["+ \r\n", 'READ', "%t OK\r\n", 'READ', "%t OK\r\n"]]]),
            'capability-auth-alone' => self::auth('IMAP4rev1 AUTH'),
            'capability-auth-and-plain' => self::auth('IMAP4rev1 AUTH AUTH=PLAIN', $plain),
            'auth-plain-not-ready' => self::auth('IMAP4rev1 AUTH=PLAIN', ['AUTHENTICATE' => "%t NO not now\r\n"]),
            'auth-plain-capability-lower-case' => self::auth('imap4rev1 auth=plain sasl-ir'),
            'auth-plain-preferred-to-login' => self::auth('IMAP4rev1 AUTH=LOGIN AUTH=PLAIN', $plain),
            'auth-digest-md5-not-disabled' => self::auth('IMAP4rev1 AUTH=PLAIN AUTH=DIGEST-MD5=x', $plain),
            'auth-cram-md5' => self::auth('IMAP4rev1 AUTH=PLAIN AUTH=CRAM-MD5 AUTH=DIGEST-MD5', $cram, 'tanstaaftanstaaf', 'tim'),
            'auth-cram-md5-64' => self::auth('IMAP4rev1 AUTH=CRAM-MD5', $cram, str_repeat('k', 64)),
            'auth-cram-md5-long-password' => self::auth('IMAP4rev1 AUTH=CRAM-MD5', $cram, str_repeat('k', 65)),
            'auth-cram-md5-underscore' => self::auth('IMAP4rev1 AUTH=CRAM_MD5', $cram),
            'auth-cram-md5-not-ready' => self::auth('IMAP4rev1 AUTH=CRAM-MD5', ['AUTHENTICATE' => "%t NO not now\r\n"]),
            'auth-cram-md5-refused' => self::auth('IMAP4rev1 AUTH=CRAM-MD5', ['AUTHENTICATE' => [["+ eA==\r\n", 'READ', "%t NO wrong\r\n"]]]),
            'auth-cram-md5-challenge-not-base64' => self::auth('IMAP4rev1 AUTH=CRAM-MD5', ['AUTHENTICATE' => [["+ !?\r\n", 'READ', self::OK]]]),
        ];
    }

    private static function tls(): array
    {
        $calls = [self::IN, ['loginRefused'], ['capabilities'], self::OUT];
        $with = fn (string $how, bool $verify = false) => ['client' => ['security' => $how, 'verify' => $verify]];
        $caps = ['CAPABILITY' => [self::caps('IMAP4rev1 STARTTLS LOGINDISABLED'), self::caps('IMAP4rev1 AUTH=PLAIN SASL-IR')]];
        $start = $caps + ['STARTTLS' => [["%t OK go\r\n", 'TLS']]];

        return [
            'tls-ssl' => self::s($calls, [], '* OK ready', $with('ssl') + ['tls' => true]),
            'tls-ssl-certificate-refused' => self::s($calls, [], '* OK ready', $with('ssl', true) + ['tls' => true]),
            'tls-starttls' => self::s($calls, $start, '* OK ready', $with('starttls')),
            'tls-starttls-other-auth-before' => self::s($calls, ['CAPABILITY' => [self::caps('IMAP4rev1 STARTTLS AUTH=LOGIN AUTH=CRAM-MD5'), self::caps('IMAP4rev1 AUTH=PLAIN SASL-IR')]] + $start,
                '* OK ready', $with('starttls')),
            'tls-trusted-certificate' => self::s($calls, [], '* OK ready', ['client' => ['security' => 'ssl', 'host' => 'localhost'], 'tls' => true, 'trusted' => true]),
            // no greeting: the client has left before the server could say it
            'tls-trusted-certificate-of-other-host' => self::s($calls, [], [], $with('ssl', true) + ['tls' => true, 'trusted' => true]),
            'tls-starttls-trusted-certificate-of-other-host' => self::s($calls, $start, '* OK ready', $with('starttls', true) + ['trusted' => true]),
            'tls-starttls-certificate-refused' => self::s($calls, $start, '* OK ready', $with('starttls', true)),
            'tls-starttls-not-offered' => self::s($calls, [], '* OK ready', $with('starttls')),
            'tls-starttls-refused' => self::s($calls, $caps + ['STARTTLS' => "%t NO not now\r\n"], '* OK ready', $with('starttls')),
            'tls-starttls-plain-text-refused' => self::s($calls, $caps + ['STARTTLS' => [["%t OK go\r\n* CAPABILITY IMAP4rev1\r\nA0003 OK added on the way\r\n", 'TLS']]],
                '* OK ready', $with('starttls')),
        ];
    }

    private static function folders(): array
    {
        $list = fn (string ...$lines) => ['LIST' => implode("\r\n", $lines)."\r\n".self::OK];

        return [
            'capabilities' => self::in([['capabilities'], ['capabilities'], ['capabilities'], ['capabilities'], ['capabilities']],
                ['CAPABILITY' => [self::caps('IMAP4rev1'), self::caps('IMAP4rev1'), "* OK hello\r\n* capability IMAP4rev1  idle x=Y \r\n* 4 EXISTS\r\n%t OK done\r\n",
                    "%t OK nothing to say\r\n", "%t NO I will not tell\r\n", "* CAPABILITY IMAP4rev1\r\n%t BAD\r\n", self::caps('IMAP4rev1 UIDPLUS')]]),
            'folders' => self::in([['folders'], ['systemFolders']], $list('* LIST (\HasNoChildren) "/" INBOX',
                '* LIST (\HasChildren \Noselect) "/" Lists', '* LIST (\NonExistent) "/" Gone', '* LIST () "/" Lists/php',
                '* LIST () "/" "Pi&AOg-ces d\'&AOk-t&AOk-"', '* LIST () "/" "a \\"b\\" \\\\c"', "* LIST () \"/\" {9}\r\n&- (x){3}x",
                '* LIST () NIL Flat', '* LIST (\Sent) "." Verzonden', '* LIST (\Trash \HasNoChildren) "/" Bin')),
            'folders-odd-replies' => self::in([['folders']], $list('* list (\noselect) "/" low', '* LIST () "/" inbox', '* LIST () "/" Slash/',
                '* LSUB () "/" Subscribed', '* 5 EXISTS', '* OK still here', 'no star', '* LIST () "/" 12', '* LIST () "/" INBOX', '* LIST () "/" INBOX',
                '* LIST () "" NoDelimiter',
                '* LIST () "/" Items', '* LIST () "/" INDEX', '* LIST () "/" InBar', '* LIST () "/" inboy', '* LIST () "/" iNbOx', '* MYRIGHTS INBOX lrs', '* STATUS INBOX (MESSAGES 1)')),
            'list-literal-ends-with-brace' => self::in([['folders']], $list("* LIST () \"/\" {3}\r\n{a}", '* LIST () "/" Next', '* LIST () "/" Last')),
            'list-literal-holds-line-end' => self::in([['folders']], $list("* LIST () \"/\" {4}\r\na\r\nb", "* LIST () \"/\" {3}\r\n{1}",
                "* LIST () \"/\" {3}\r\n{b} (\"CHILDINFO\" (\"SUBSCRIBED\"))", "* LIST () \"/\" {0}\r\n", '* LIST () "/" Next', "* LIST () \"/\" {3}\r\n{c}")),
            // NIL is in any case (RFC 3501, 9), but a folder may be called Nil
            'folders-named-nil' => self::in([['folders']], $list('* LIST () "/" Nil', '* LIST () nil Mail', '* LIST () "/" nil', '* LIST () "/" Next')),
            'folders-none' => self::in([['folders'], ['systemFolders']], ['LIST' => self::OK]),
            'folders-refused' => self::in([['folders'], ['systemFolders']], ['LIST' => "%t NO not today\r\n"]),
            'folders-bad' => self::in([['folders'], ['folders']], ['LIST' => ["* BAD what?\r\n", "* LIST () \"/\" INBOX\r\n".self::OK]]),
            'bug-folders-attributes-add-up' => self::in([['folders'], ['createFolder', 'Lists'], ['folders']],
                ['LIST' => ["* LIST (\\Noselect) \"/\" Lists\r\n".self::OK, "* LIST () \"/\" Lists\r\n".self::OK]]),
            'system-folders-by-name' => self::in([['systemFolders']], $list('* LIST () "/" INBOX', '* LIST () "/" "Sent Messages"',
                '* LIST () "/" "deleted items"', '* LIST () "/" DRAFTS', '* LIST () "/" "Junk E-mail"', '* LIST () "/" Trash')),
            'system-folders-prefix' => self::in([['systemFolders', 'INBOX.'], ['systemFolders']],
                $list('* LIST () "." INBOX', '* LIST () "." INBOX.Sent', '* LIST () "." INBOX.Trash', '* LIST () "." Drafts')),
            'system-folders-list-status' => self::s([['connect', 'bob', 'secret'], ['systemFolders'], ['folders'], self::OUT], [
                'LOGIN' => "%t OK [CAPABILITY IMAP4rev1 LIST-EXTENDED LIST-STATUS SPECIAL-USE] in\r\n",
                'LIST' => ["* LIST (\\Junk) \"/\" Rubbish\r\n* STATUS Rubbish (MESSAGES 2 UNSEEN)\r\n* STATUS Rubbish\r\n* MYRIGHTS INBOX lrs\r\n* LIST (\\Drafts) \"/\" Concepts\r\n".self::OK,
                    "* LIST () \"/\" Rubbish\r\n* LIST () \"/\" Concepts\r\n".self::OK],
            ]),
            'system-folders-list-extended-only' => self::s([['connect', 'bob', 'secret'], ['systemFolders'], self::OUT],
                ['LOGIN' => "%t OK [CAPABILITY IMAP4rev1 LIST-EXTENDED SPECIAL-USE] in\r\n"]),
            'system-folders-list-status-only' => self::s([['connect', 'bob', 'secret'], ['systemFolders'], self::OUT],
                ['LOGIN' => "%t OK [CAPABILITY IMAP4rev1 LIST-STATUS SPECIAL-USE] in\r\n"]),
            'create-and-delete-folder' => self::in([['createFolder', "Pi\xC3\xA8ces d'\xC3\xA9t\xC3\xA9 & \"co\" \\ x"], ['createFolder', 'Plain'],
                ['createFolder', 'InBox'], ['createFolder', ''], ['deleteFolder', 'Plain'], ['deleteFolder', "Pi\xC3\xA8ces"]]),
            'create-folder-odd-characters' => self::in(array_map(fn ($c) => ['createFolder', "x$c"], [...str_split(' "%()*[\\]{}&~'), "\x7F", '{20}'])),
            'create-folder-refused' => self::in([['createFolder', 'Lists']], ['CREATE' => "%t NO [ALREADYEXISTS] It exists\r\n"]),
            'create-folder-subscribe-refused' => self::in([['createFolder', 'Lists']], ['SUBSCRIBE' => "%t NO sorry\r\n"]),
            'delete-folder-refused' => self::in([['deleteFolder', 'Lists'], ['deleteFolder', 'Lists']],
                ['UNSUBSCRIBE' => ["%t NO not subscribed\r\n", self::OK], 'DELETE' => [self::OK, "%t NO [CANNOT] never\r\n"]]),
            'delete-folder-unselect' => self::in([['uidValidity', 'Old'], ['deleteFolder', 'Other'], ['deleteFolder', 'Old']],
                ['LOGIN' => "%t OK [CAPABILITY IMAP4rev1 UNSELECT] in\r\n"]),
            'delete-folder-no-unselect' => self::in([['uidValidity', 'Old'], ['deleteFolder', 'Old']]),
            'delete-folder-then-made-again' => self::in([['uidValidity', 'Old'], ['deleteFolder', 'Old'], ['createFolder', 'Old'], ['message', 'Old', 2]],
                ['UID FETCH' => "* 1 FETCH (UID 2 BODY[] {3}\r\nabc)\r\n".self::OK]),
            'delete-folder-refused-then-used' => self::in([['uidValidity', 'Old'], ['deleteFolder', 'Old'], ['message', 'Old', 2]],
                ['LOGIN' => "%t OK [CAPABILITY IMAP4rev1 UNSELECT] in\r\n", 'DELETE' => "%t NO [INUSE] busy\r\n",
                    'UID FETCH' => "* 1 FETCH (UID 2 BODY[] {3}\r\nabc)\r\n".self::OK]),
        ];
    }

    private static function status(): array
    {
        $say = fn (string ...$replies) => ['STATUS' => array_map(fn ($r) => "$r\r\n".self::OK, $replies)];
        $lists = ['unseen', 'Lists'];

        return [
            'status-unseen' => self::in([$lists, ['unseen', 'inbox']], $say('* STATUS Lists (UNSEEN 3)', '* STATUS INBOX (UNSEEN 0)')),
            'status-refused' => self::in([['unseen', 'Gone'], ['folders']], ['STATUS' => "%t NO [NONEXISTENT] no such folder\r\n"]),
            'status-odd-replies' => self::in([$lists, $lists, $lists, $lists, ['unseen', 'lists'], $lists, $lists], ['STATUS' => [self::OK, ...$say('* STATUS Other (UNSEEN 9)', '* STATUS Lists (MESSAGES 4)',
                '* STATUS Lists (UNSEEN)', '* status lists (unseen 2 messages 5)', '* STATUS Lists (UNSEEN 3', '* STATUS Lists (UNSEEN 99999999999999999999)')['STATUS']]]),
            'status-folder-names' => self::in([['unseen', "Pi\xC3\xA8ces d'\xC3\xA9t\xC3\xA9"], ['unseen', 'a "b" \c'], ['unseen', 'A (x)']],
                $say('* STATUS "Pi&AOg-ces d\'&AOk-t&AOk-" (UNSEEN 4)', '* STATUS "a \"b\" \\\\c" (UNSEEN 5)', "* STATUS {5}\r\nA (x) (UNSEEN 6)")),
            'status-lost' => self::in([$lists, ['connected'], $lists, ['imap->status', 'Lists', ['UNSEEN']]], ['STATUS' => [['DROP']]]),
            'status-not-done' => self::in(array_fill(0, 5, $lists), ['STATUS' => ["* STATUS Lists (UNSEEN 3)\r\n%t NO [INUSE] busy\r\n", "%t BAD what?\r\n",
                "* STATUS Lists (UNSEEN 3)\r\n* BAD what?\r\n", "* STATUS Lists (UNSEEN 3)\r\n%t PERHAPS\r\n", "* STATUS Lists (UNSEEN 3)\r\n* BYE down for repair\r\n"]]),
            'status-among-other-replies' => self::in([$lists, $lists], $say(
                "* 5 EXISTS\r\n* LIST () \"/\" {27}\r\n\r\n* STATUS Lists (UNSEEN 8)\r\n* STATUS Lists (UNSEEN 3)\r\n* STATUS Other (UNSEEN 9)\r\n* STATUS Lists (MESSAGES 4)",
                "* STATUS Lists (UNSEEN 3)\r\n* STATUS Lists (UNSEEN 2)")),
            // the folder that is open stays open
            'status-below-client' => self::in([['message', 'Old', 2], ['imap->status', 'Lists', ['UNSEEN', 'MESSAGES']], ['imap->status', 'Lists', ['UNSEEN']],
                ['imap->status', "\xFF", ['UNSEEN']], ['imap->status', "\xFF", ['UNSEEN']], ['imap->fetch', 'Old', 2, ['UID']]],
                ['LITERAL' => ["+ go\r\n", "%t NO too big\r\n"]] + $say('* STATUS Lists (unseen 3 Messages 4)', '* STATUS Lists ()', "* STATUS {1}\r\n\xFF (UNSEEN 1)")),
        ];
    }

    private static function select(): array
    {
        $two = [['uidValidity', 'inbox'], ['messages', 'inbox'], ['setFlag', 'inbox', 2, 'seen', true]];

        return [
            'select' => self::in([['uidValidity', 'inbox'], ['uidValidity', 'INBOX'], ['uidValidity', "\xC3\x89t\xC3\xA9"], ['uidValidity', 'a b'], ['uidValidity', '']]),
            // a refused SELECT leaves no folder selected (RFC 3501, 6.3.1)
            'select-refused-then-the-one-before' => self::in([['message', 'Old', 2], ['message', 'Gone', 2], ['message', 'Old', 2]],
                ['SELECT' => [self::SELECT, "%t NO no such folder\r\n", self::SELECT], 'UID FETCH' => "* 1 FETCH (UID 2 BODY[] {3}\r\nabc)\r\n".self::OK]),
            'select-refused' => self::in($two, ['SELECT' => "%t NO [NONEXISTENT] no such folder\r\n"]),
            'select-refused-without-text' => self::in([['uidValidity', 'inbox'], ['uidValidity', 'inbox']], ['SELECT' => ["%t NO first\r\n", "%t NO\r\n"]]),
            'select-bad' => self::in($two, ['SELECT' => "%t BAD what?\r\n"]),
            'select-untagged-bad' => self::in($two, ['SELECT' => ["* BAD what?\r\n%t OK done\r\n", self::SELECT]]),
            'select-bare' => self::in($two, ['SELECT' => self::OK]),
            'select-empty-folder' => self::in([['messages', 'inbox'], ['message', 'inbox', 1]],
                ['SELECT' => "* 0 EXISTS\r\n* OK [UIDVALIDITY 3] x\r\n".self::OK]),
            'select-lower-case-and-extra' => self::in($two, ['SELECT' => "* 1 exists\r\n* ok [uidvalidity 4294967295] x\r\n* OK [HIGHESTMODSEQ 90060115194045007] x\r\n"
                ."* OK [NOMODSEQ] x\r\n* OK [UNKNOWN 5] x\r\n* OK [UIDNEXT ten] x\r\n* 1 FETCH (UID 2 FLAGS (\\Seen))\r\n* VANISHED (EARLIER) 5:7\r\n* STATUS x (MESSAGES 1)\r\n%t ok [read-write] done\r\n"]),
            'select-fetch-without-uid' => self::in([['uidValidity', 'inbox']], ['SELECT' => "* 1 FETCH (FLAGS (\\Seen))\r\n".self::OK]),
            'select-odd-codes' => self::in([['uidValidity', 'inbox'], ['uidValidity', 'inbox'], ['setFlag', 'inbox', 2, 'seen', true]],
                ['SELECT' => ["* OK [UIDVALIDITY] x\r\n".self::OK, "* OK [UIDVALIDITY -5] x\r\n* OK [HIGHESTMODSEQ none] x\r\n* OK [PERMANENTFLAGS (\\Deleted] x\r\n* OK [\r\n".self::OK]]),
            'select-renumbered' => self::in([['uidValidity', 'inbox'], ['uidValidity', 'inbox']],
                ['SELECT' => [self::SELECT, str_replace('UIDVALIDITY 7', 'UIDVALIDITY 8', self::SELECT)]]),
            'select-nothing-kept-from-other-folder' => self::in([['uidValidity', 'A'], ['uidValidity', 'B'], ['messages', 'B']], ['SELECT' => [self::SELECT, self::OK]]),
            'select-permanent-flags-of-other-folder' => self::in([['setFlag', 'A', 2, 'answered', true], ['setFlag', 'B', 2, 'answered', true]],
                ['SELECT' => ["* OK [PERMANENTFLAGS (\\Seen)] ok\r\n".self::OK, self::OK]]),
            'select-read-only-then-no-code' => self::in([['uidValidity', 'inbox'], ['setFlag', 'Other', 2, 'seen', true], ['setFlag', 'Third', 2, 'seen', true]],
                ['SELECT' => [self::READONLY, "%t OK\r\n", self::OK]]),
        ];
    }

    private static function listing(): array
    {
        $list = fn (string ...$lines) => ['UID FETCH' => implode("\r\n", $lines)."\r\n".self::OK];
        $head = "Subject: one\r\n\r\n";
        $many = "Subject: one\r\n two\r\nDate: Wed, 17 Jul 1996 02:23:25 -0700\r\nFrom: a@x\r\nTo: undisclosed-recipients:;\r\nCc: b@x\r\nReply-To: c@x\r\nno colon\r\n"
            ."Content-Type: text/plain; charset=utf-8; smime-type=x\r\nContent-Transfer-Encoding: 8bit\r\nIn-Reply-To: <1@x>\r\nMessage-ID: <2@x>\r\n"
            ."X-Priority: 1\r\nDisposition-Notification-To: d@x\r\nX-A: 1\r\nX-A: 2\r\nQ: 1\r\n\r\n";

        return [
            'messages' => self::in([['messages', 'inbox'], ['messages', 'inbox']], $list('* 3 FETCH (UID 9 RFC822.SIZE 300 FLAGS ())',
                '* 1 FETCH (UID 2 RFC822.SIZE 100 FLAGS (\Seen \Answered $Forwarded \Recent $MDNSent custom))',
                '* 2 FETCH (FLAGS (\Deleted \Flagged \Draft) RFC822.SIZE 200 UID 5)')),
            'messages-several-replies' => self::in([['messages', 'inbox']], $list('* 1 FETCH (UID 2)', '* 1 FETCH (RFC822.SIZE 100)', '* 1 FETCH (FLAGS (\Seen))',
                '* 2 FETCH (UID 5 RFC822.SIZE 200 FLAGS (\Seen \Flagged))', '* 2 FETCH (FLAGS ())', '* 3 FETCH (FLAGS (\Seen))', '* 4 EXISTS', '* 4 FETCH (UID 5 RFC822.SIZE 1 FLAGS (\Draft))')),
            'messages-flags-taken-away' => self::in([['messages', 'inbox']], $list('* 1 FETCH (UID 2 RFC822.SIZE 100 FLAGS (\Seen))', '* 1 FETCH (FLAGS ())',
                '* 2 FETCH (UID 3 RFC822.SIZE 200 FLAGS (\Seen \Draft))', '* 2 FETCH (FLAGS (\Flagged))')),
            'messages-odd-replies' => self::in([['messages', 'inbox']], $list('* 1 FETCH (UID 2 FLAGS (\sEEN SEEN $seen) RFC822.SIZE 12x)', '* 2 FETCH (UID 3)', '* 3 FETCH (UID 4 FLAGS NIL RFC822.SIZE NIL)',
                '* 4 FETCH (UID 5 FLAGS \Seen RFC822.SIZE "77")', '* 5 FETCH (UID 0 RFC822.SIZE 1)', '* 6 FETCH (UID x RFC822.SIZE 1)', '* 7 FETCH ()', '* 8 FETCH', '* 9 fetch (UID 10)',
                '* 10 FETCH (UID 11 RFC822.SIZE', '* 11 FETCH (UID 12 RFC822.SIZE {99} FLAGS ())', '* 12 FETCH (UID 13 FLAGS ("\\\\Seen" {8}', '\Flagged))', 'garbage', '* FETCH (UID 14)')),
            'messages-items-not-asked-for' => self::in([['messages', 'inbox']], $list(
                '* 1 FETCH (UID 2 MODSEQ (624140003) RFC822.SIZE 100 INTERNALDATE "17-Jul-1996 02:44:25 -0700" FLAGS (\Seen))',
                '* 2 FETCH (UID 5 ENVELOPE ("d" "s" NIL NIL NIL NIL NIL NIL NIL "<x>") BODYSTRUCTURE ("TEXT" "PLAIN" NIL NIL NIL "7BIT" 5 1) RFC822.SIZE 200)',
                '* 3 FETCH (UID 6 BODY ("TEXT" "PLAIN" NIL NIL NIL "7BIT" 5 1) ANNOTATION (/comment (value.priv "x")) X-NEW (a (b c)) RFC822.SIZE 300 FLAGS (\Draft))',
                '* VANISHED (EARLIER) 7:8', '* 4 FETCH (BODY[HEADER.FIELDS (SUBJECT DATE)] {'.strlen($many)."}\r\n$many UID 7 RFC822.SIZE 400 RFC822 \"raw\" RFC822.TEXT \"text\")",
                '* 5 FETCH (UID 8 BODYSTRUCTURE ("MESSAGE" "RFC822" NIL NIL NIL "7BIT" 5) BODY ("a" "b") RFC822.SIZE 500 FLAGS (\Seen))')),
            // RFC 3501 7.4.1: a UID FETCH may be told of expunges, and the later replies count from the new numbers
            'fetch-expunge-headers' => self::in([['headers', 'inbox', [1, 2, 3]]], $list('* 1 FETCH (UID 1 BODY[HEADER] "one")',
                '* 2 FETCH (UID 2 BODY[HEADER] "two")', '* 1 EXPUNGE', '* 2 FETCH (UID 3 BODY[HEADER] "three")')),
            'fetch-expunge-then-flags' => self::in([['messages', 'inbox']], $list('* 1 FETCH (UID 1 RFC822.SIZE 10 FLAGS ())',
                '* 2 FETCH (UID 2 RFC822.SIZE 20 FLAGS ())', '* 1 EXPUNGE', '* 1 FETCH (FLAGS (\Seen))', '* 2 FETCH (UID 3 RFC822.SIZE 30 FLAGS ())')),
            'fetch-expunge-several' => self::in([['messages', 'inbox']], $list('* 1 FETCH (UID 1 RFC822.SIZE 10 FLAGS ())',
                '* 2 FETCH (UID 2 RFC822.SIZE 20 FLAGS ())', '* 3 FETCH (UID 3 RFC822.SIZE 30 FLAGS ())', '* 2 EXPUNGE', '* 1 expunge', '* 5 EXPUNGE',
                '* 1 FETCH (FLAGS (\Seen))', '* 2 FETCH (UID 4 RFC822.SIZE 40 FLAGS ())')),
            'fetch-expunge-of-the-message' => self::in([['message', 'inbox', 2]], $list("* 1 FETCH (UID 2 BODY[] {5}\r\nhello)", '* 1 EXPUNGE')),
            'fetch-lower-case' => self::in([['messages', 'inbox'], ['headers', 'inbox', [2]], ['message', 'inbox', 2], ['message', 'inbox', 2]],
                ['UID FETCH' => ["* 1 fetch (uid 2 rfc822.size 30 flags (\\Seen))\r\n".self::OK,
                    "* 1 fetch (uid 2 body[header] {10}\r\nSubject: x)\r\n".self::OK,
                    "* 1 fetch (uid 2 body[] {5}\r\nhello)\r\n".self::OK,
                    "* 1 fetch (uid 2 body[] nil)\r\n".self::OK]]),
            // A00050 is not A0005
            'fetch-longer-tag' => self::in([['messages', 'inbox'], ['folders']],
                ['UID FETCH' => "* 1 FETCH (UID 2 RFC822.SIZE 9)\r\nA00050 OK other\r\n* 2 FETCH (UID 3 RFC822.SIZE 9)\r\n".self::OK]),
            'fetch-body-is-a-string' => self::in([['messages', 'inbox']], $list('* 1 FETCH (UID 2 BODY "x")')),
            'messages-long-line' => self::in([['messages', 'inbox']], $list('* 1 FETCH (UID 2 RFC822.SIZE 100 FLAGS ('.str_repeat('$keyword ', 1000).'\Seen))', '* 2 FETCH (UID 3 RFC822.SIZE 5 FLAGS ())')),
            'messages-refused' => self::in([['messages', 'inbox'], ['messages', 'inbox'], ['messages', 'inbox'], ['messages', 'inbox']], ['UID FETCH' => ["%t NO [UNAVAILABLE] later\r\n",
                "* 1 FETCH (UID 2 RFC822.SIZE 1 FLAGS ())\r\n%t BAD what?\r\n", "* BAD what?\r\n", "* 1 FETCH (UID 2)\r\n%t PERHAPS\r\n"]]),
            'headers' => self::in([['headers', 'inbox', []], ['headers', 'inbox', [9, 2, 3, 4, 7]], ['headers', "\xC3\x89t\xC3\xA9", [2]]], $list(
                '* 3 FETCH (UID 9 BODY[HEADER] {16}', "{$head})", "* 1 FETCH (BODY[HEADER] {16}\r\n$head UID 2)", '* 2 FETCH (UID 3 BODY[HEADER] "Subject: \"q\"")',
                '* 4 FETCH (UID 4 BODY[HEADER] NIL)', '* 5 FETCH (UID 7 FLAGS (\Seen))', '* 6 FETCH (UID 8 BODY[HEADER] {0}', ')', '* 7 FETCH (BODY[HEADER] "no uid")')),
            'headers-refused' => self::in([['headers', 'inbox', [2]]], ['UID FETCH' => "%t NO no\r\n"]),
            'headers-many' => self::in([['headers', 'inbox', range(1, 400)], ['headers', 'inbox', range(1, 799, 2)], ['headers', 'inbox', [3, 3, 1, 2]]]),
            'headers-like-replies' => self::in([['headers', 'inbox', [2]]], $list("* 1 FETCH (UID 2 BODY[HEADER] {43}\r\nA0004 OK done\r\n* 5 EXISTS\r\n)\r\n* BYE\r\n{3}\r\n)")),
        ];
    }

    private static function message(): array
    {
        $mail = "Subject: x\r\n\r\nA0004 OK done\r\n)\r\n* BYE\r\nLAST {5}\r\n";
        $lit = fn (string $s) => '{'.strlen($s)."}\r\n$s";
        $get = [['message', 'inbox', 2]];
        $answer = fn (string $reply, string $end = self::OK) => ['UID FETCH' => $reply."\r\n".$end];
        $big = str_repeat("0123456789 abcdefghijklmnopqrstuvwxyz\r\n", 20000);

        return [
            'message' => self::in([...$get, ['message', 'inbox', 3]], $answer("* 1 FETCH (UID 2 BODY[] {$lit($mail)})")),
            'message-uid-last' => self::in($get, $answer("* 1 FETCH (BODY[] {$lit($mail)} UID 2)")),
            'message-big' => self::in($get, $answer("* 1 FETCH (UID 2 BODY[] {$lit($big)})")),
            'message-binary' => self::in($get, $answer('* 1 FETCH (UID 2 BODY[] '.$lit("\0\1\xFF\xC3\r\n\r \n").')')),
            'message-empty' => self::in($get, $answer("* 1 FETCH (UID 2 BODY[] {0}\r\n)")),
            'message-empty-quoted' => self::in($get, $answer('* 1 FETCH (UID 2 BODY[] "")')),
            'message-quoted' => self::in($get, $answer('* 1 FETCH (UID 2 BODY[] "a \"b\" \\\\c")')),
            'message-nil' => self::in($get, $answer('* 1 FETCH (UID 2 BODY[] NIL)')),
            'message-gone' => self::in($get, $answer('* 5 EXISTS')),
            'message-flags-after' => self::in($get, $answer("* 1 FETCH (UID 2 BODY[] {$lit($mail)})\r\n* 1 FETCH (FLAGS (\\Seen))")),
            'message-flags-before' => self::in($get, $answer("* 1 FETCH (FLAGS (\\Seen))\r\n* 7 FETCH (UID 8 FLAGS ())\r\n* 1 FETCH (UID 2 BODY[] {$lit($mail)})")),
            'message-in-two-replies' => self::in($get, $answer("* 1 FETCH (BODY[] {$lit($mail)})\r\n* 1 FETCH (UID 2)")),
            'message-other-uid-first' => self::in($get, $answer("* 1 FETCH (UID 1 BODY[] {5}\r\nwrong)\r\n* 2 FETCH (UID 2 BODY[] {5}\r\nright)")),
            'message-then-no' => self::in($get, $answer("* 1 FETCH (UID 2 BODY[] {$lit($mail)})", "%t NO partial\r\n")),
            'message-then-bye' => self::in([...$get, ['connected']], ['UID FETCH' => [["* 1 FETCH (UID 2 BODY[] {5}\r\nhello)\r\n* BYE shutting down\r\n", 'DROP']]]),
            'message-cut-in-literal' => self::in([...$get, ['message', 'inbox', 2], ['messages', 'inbox']], ['UID FETCH' => [["* 1 FETCH (UID 2 BODY[] {50}\r\nonly this", 'DROP']]]),
            'message-cut-after-literal' => self::in($get, ['UID FETCH' => [["* 1 FETCH (UID 2 BODY[] {5}\r\nhello", 'DROP']]]),
            'message-cut-before-the-end' => self::in($get, ['UID FETCH' => [["* 1 FETCH (UID 2 BODY[] {5}\r\nhello)\r\n", 'DROP']]]),
            'message-silent-in-literal' => self::s([self::IN, ...$get, ['connected'], self::OUT], ['UID FETCH' => "* 1 FETCH (UID 2 BODY[] {50}\r\nonly this"],
                '* OK ready', ['client' => ['timeout' => 1]]),
            'message-literal-too-short' => self::in($get, $answer("* 1 FETCH (UID 2 BODY[] {3}\r\nhello)")),
            'message-not-a-literal' => self::in($get, $answer('* 1 FETCH (UID 2 BODY[] {5x} hello)')),
        ];
    }

    private static function flags(): array
    {
        $all = [];
        foreach (['seen', 'Deleted', 'ANSWERED', 'draft', 'flagged', 'forwarded'] as $flag) {
            array_push($all, ['setFlag', 'inbox', 2, $flag, true], ['setFlag', 'inbox', 2, $flag, false]);
        }
        $some = [['setFlag', 'inbox', 2, 'seen', true], ['setFlag', 'inbox', 2, 'forwarded', true]];
        $permanent = fn (string $flags) => ['SELECT' => "* OK [PERMANENTFLAGS $flags] ok\r\n%t OK [READ-WRITE] done\r\n"];

        return [
            'flags' => self::in([...$all, ['setFlag', 'Other', 2, 'seen', true]]),
            'flags-not-ours' => self::in([['setFlag', 'inbox', 2, 'MDNSENT', true], ['setFlag', 'inbox', 2, '*', true], ['setFlag', 'inbox', 2, '', false], ['setFlag', 'inbox', 2, '\Seen', true]]),
            'flags-permanent-without-keywords' => self::in($some, $permanent('(\Seen \Deleted)')),
            'flags-permanent-none' => self::in($some, $permanent('()')),
            'bug-flags-permanent-other-case' => self::in($some, $permanent('(\seen $forwarded)')),
            'flags-permanent-not-a-list' => self::in($some, $permanent('\Seen')),
            'flags-read-only' => self::in($some, ['SELECT' => self::READONLY]),
            'flags-refused' => self::in([...$some, ['setFlag', 'inbox', 2, 'seen', false]], ['UID STORE' => ["%t NO no\r\n", "%t BAD what?\r\n", "* 1 FETCH (FLAGS (\\Seen))\r\n".self::OK]]),
            'flags-no-such-folder' => self::in($some, ['SELECT' => "%t NO no such folder\r\n"]),
        ];
    }

    private static function copy(): array
    {
        $copy = ['copy', 'inbox', 2, "\xC3\x89t\xC3\xA9 1"];
        $there = ['UID FETCH' => "* 1 FETCH (UID 2)\r\n".self::OK];
        $done = "%t OK [COPYUID 1 2 9] done\r\n";

        return [
            'copy' => self::in([$copy, $copy], $there + ['UID COPY' => $done]),
            'copy-no-copyuid' => self::in([$copy, $copy, $copy], $there + ['UID COPY' => [$done, self::OK, "* OK [COPYUID 1 2 9] done\r\n".self::OK]]),
            'copy-no-uidplus' => self::in([$copy, $copy], $there + ['LOGIN' => self::OK]),
            'copy-message-gone' => self::in([$copy]),
            'copy-refused' => self::in([$copy, $copy], $there + ['UID COPY' => ["%t NO [TRYCREATE] no such folder\r\n", "%t NO [OVERQUOTA] full\r\n"]]),
            'copy-odd-copyuid' => self::in([$copy, $copy], $there + ['UID COPY' => ["%t OK [COPYUID 1 2] done\r\n", "%t OK [copyuid 1 2,4:5 9:11] done\r\n"]]),
            'copy-no-such-folder' => self::in([$copy], ['SELECT' => "%t NO no such folder\r\n"]),
        ];
    }

    private static function expunge(): array
    {
        $some = [['expunge', 'inbox', [6, 2, 5, 7]], ['expunge', 'inbox', [3]]];
        $late = ['CAPABILITY' => [self::caps('IMAP4rev1'), self::caps('IMAP4rev1'), self::caps('IMAP4rev1 UIDPLUS')], 'LOGIN' => self::OK];

        return [
            'expunge' => self::in([...$some, ['expunge', 'inbox'], ['expunge', 'inbox', []]], ['UID EXPUNGE' => "* 1 EXPUNGE\r\n".self::OK]),
            'expunge-refused' => self::in([...$some, ['expunge', 'inbox']], ['UID EXPUNGE' => ["%t NO no\r\n", "%t BAD what?\r\n"], 'EXPUNGE' => "%t NO no\r\n"]),
            'expunge-read-only' => self::in([...$some, ['expunge', 'inbox']], ['SELECT' => self::READONLY]),
            'expunge-no-uidplus' => self::in($some, ['LOGIN' => "%t OK [CAPABILITY IMAP4rev1] in\r\n"]),
            'expunge-uidplus-late' => self::in($some, $late),
            'expunge-uidplus-late-refused' => self::in($some, $late + ['UID EXPUNGE' => "%t NO no\r\n"]),
            'expunge-uidplus-late-no-such-folder' => self::in($some, $late + ['SELECT' => "%t NO no such folder\r\n"]),
            'expunge-uidplus-late-read-only' => self::in($some, $late + ['SELECT' => self::READONLY]),
            'expunge-uidplus-not-told' => self::in($some, ['CAPABILITY' => [self::caps('IMAP4rev1'), self::caps('IMAP4rev1'), "%t NO no\r\n"], 'LOGIN' => self::OK]),
            'expunge-no-such-folder' => self::in([...$some, ['expunge', 'inbox']], ['SELECT' => "%t NO no such folder\r\n"]),
        ];
    }

    private static function append(): array
    {
        $mail = "Subject: x\r\n\r\nbody\r\n";
        $append = ['append', 'Sent', $mail, ['seen']];
        $big = str_repeat("0123456789 abcdefghijklmnopqrstuvwxyz\r\n", 30000);
        $plus = ['LOGIN' => "%t OK [CAPABILITY IMAP4rev1 LITERAL+] in\r\n"];
        $minus = ['LOGIN' => "%t OK [CAPABILITY IMAP4rev1 LITERAL-] in\r\n"];

        return [
            'append' => self::in([$append, ['append', "\xC3\x89t\xC3\xA9 1", $mail], ['append', 'inbox', $mail, ['Draft', 'SEEN', 'forwarded', 'mdnsent', '\Seen', '*']]],
                ['APPEND' => ["%t OK [APPENDUID 1 9] done\r\n", self::OK, "* 4 EXISTS\r\n%t OK [APPENDUID 1 0] done\r\n"]]),
            'append-line-ends' => self::in([['append', 'Sent', "a\nb\rc\r\nd\r\r\ne"], ['append', 'Sent', "\r\r"], ['append', 'Sent', '0'], ['append', 'Sent', "\0\xFF{3}\n"]]),
            'append-like-commands' => self::in([['append', 'Sent', "{3}\r\nA99 LOGOUT\r\n{5}\r\n"]]),
            'append-literal-plus' => self::in([$append, ['append', 'Sent', $big]], $plus),
            'append-literal-minus' => self::in([$append], $minus),
            'append-big' => self::in([['append', 'Sent', $big]]),
            'append-nothing' => self::in([['append', 'Sent', ''], ['append', '', $mail]]),
            'append-long-refusal' => self::in([$append, $append], ['APPEND' => ['%t NO '.str_repeat('no ', 500)."\r\n"], 'LITERAL' => ["+ go\r\n", '%t NO '.str_repeat('no ', 500)."\r\n"]]),
            'append-empty-answer' => self::in([$append, $append], ['LITERAL' => "\r\n"]),
            'append-not-accepted' => self::in([$append, $append], ['LITERAL' => ["%t NO [TRYCREATE] no such folder\r\n", "%t BAD too big\r\n"]]),
            'append-refused' => self::in([$append, $append, $append], ['APPEND' => ["%t NO [OVERQUOTA] full\r\n", "%t BAD\r\n", "* BAD what?\r\n"]]),
            'append-ok-instead-of-ready' => self::s([self::IN, ['append', 'Sent', "A99 DELETE INBOX\r\n"], self::OUT],
                ['LITERAL' => "%t OK\r\n"], '* OK ready', ['client' => ['timeout' => 1]]),
            // A00040 is not A0004
            'append-longer-tag' => self::in([['append', 'Sent', $mail], ['folders']], ['APPEND' => "A00040 OK other\r\n%t NO real\r\n"]),
            'append-hangs-up' => self::in([$append, $append], ['APPEND' => [['DROP']]]),
            'append-hangs-up-at-literal' => self::in([$append], ['LITERAL' => [['DROP']]]),
        ];
    }

    /** Each asks for the command A99, which must never be sent as one */
    private static function injection(): array
    {
        $name = "x\r\nA99 DELETE INBOX\r\n";
        $uid = "2\r\nA99 DELETE INBOX";

        return [
            'injection-folder-name' => self::in([['uidValidity', $name], ['messages', $name], ['headers', $name, [2]], ['message', $name, 2], ['setFlag', $name, 2, 'seen', true],
                ['createFolder', $name], ['deleteFolder', $name], ['copy', $name, 2, $name], ['expunge', $name, [2]], ['append', $name, "x\r\n"], ['systemFolders', $name]],
                ['UID FETCH' => "* 1 FETCH (UID 2)\r\n".self::OK]),
            'injection-folder-name-quoted' => self::in([['uidValidity', 'x" (A99 DELETE INBOX) "\\'], ['createFolder', "x\0{3}\r\nA99 NOOP"], ['createFolder', '* % ] {12}'], ['createFolder', "\xFF\xC3A99"]]),
            'injection-status' => self::in([['unseen', "x\r\nA99 DELETE INBOX"]]),
            'injection-status-below-client' => self::in([['imap->status', "x\r\nA99 DELETE INBOX", ['UNSEEN']]]),
            'injection-uid-list' => self::in([['headers', 'inbox', ["2 (UID)\r\nA99 DELETE INBOX"]], ['headers', 'inbox', ['2', '3) (FLAGS']], ['headers', 'inbox', ["3\r\nA99 NOOP", "9\r\nA99 NOOP"]],
                ['expunge', 'inbox', [$uid]], ['expunge', 'inbox', ['*']], ['headers', 'inbox', ['1:*']], ['headers', 'inbox', ['x']]]),
            'injection-uid-list-uidplus-late' => self::in([['expunge', 'inbox', [$uid]]],
                ['CAPABILITY' => [self::caps('IMAP4rev1'), self::caps('IMAP4rev1'), self::caps('IMAP4rev1 UIDPLUS')], 'LOGIN' => self::OK]),
            'uid-negative' => self::in([['message', 'inbox', -1], ['setFlag', 'inbox', -1, 'seen', true], ['copy', 'inbox', -1, 'Trash'], ['expunge', 'inbox', [-3, 2]], ['message', 'inbox', 0]]),
            'injection-flag' => self::in([['setFlag', 'inbox', 2, "seen)\r\nA99 DELETE INBOX", true], ['setFlag', 'inbox', 2, 'Seen) (', true], ['setFlag', 'inbox', 2, "seen\n", false],
                ['append', 'Sent', "x\r\n", ["seen)\r\nA99 DELETE INBOX", "Seen\n", 'draft']]]),
            // ImapClient lets no other flag through, so this asks the class under it
            'injection-flag-below-client' => self::in([['imap->setFlag', 'INBOX', 2, "\\Seen)\r\nA99 DELETE INBOX", true], ['imap->setFlag', 'INBOX', 2, 'x) (', true], ['imap->setFlag', 'INBOX', 2, "x\x7F", true],
                ['imap->setFlag', 'INBOX', 2, 'x*', false], ['imap->setFlag', 'INBOX', "2 +FLAGS (x)\r\nA99 DELETE INBOX", 'SEEN', true], ['imap->setFlag', 'INBOX', 2, 'custom', true]]),
            'flag-characters-below-client' => self::in(array_map(fn ($c) => ['imap->setFlag', 'INBOX', 2, "x$c", true], [...str_split("\0\t\n\r\x1F (){\"*%\x7F"), '}'])),
            'injection-user-name' => self::auth('IMAP4rev1', [], $name, $name),
            'injection-user-name-quoted' => self::auth('IMAP4rev1', [], 'x" A99 "', 'bob" "A99\\'),
            'injection-auth-plain' => self::auth('IMAP4rev1 AUTH=PLAIN', ['AUTHENTICATE' => [["+ \r\n", 'READ', self::OK]]], $name, $name),
            'injection-auth-plain-ir' => self::auth('IMAP4rev1 AUTH=PLAIN SASL-IR', [], $name, $name),
        ];
    }

    /** The connection ends between two commands or in the middle of one */
    private static function lost(): array
    {
        $rest = [['connected'], ['messages', 'inbox'], ['headers', 'inbox', [2]], ['message', 'inbox', 2], ['setFlag', 'inbox', 2, 'seen', true], ['copy', 'inbox', 2, 'x'],
            ['expunge', 'inbox', [2]], ['expunge', 'inbox'], ['append', 'inbox', 'x'], ['folders'], ['systemFolders'], ['createFolder', 'x'], ['deleteFolder', 'x'], ['uidValidity', 'inbox'], ['capabilities']];

        return [
            'lost-after-select' => self::in([['message', 'inbox', 2], ...$rest], ['UID FETCH' => [['DROP']]]),
            'lost-in-a-list' => self::in([['folders'], ...$rest], ['LIST' => [["* LIST () \"/\" INBOX\r\n* LIST () \"/\" {9}\r\nSe", 'DROP']]]),
            'lost-bye-in-a-list' => self::in([['folders'], ['connected'], ['folders']], ['LIST' => [["* LIST () \"/\" INBOX\r\n* BYE down for repair\r\n", 'DROP']]]),
            'lost-bye-without-hanging-up' => self::in([['folders'], ['connected'], ['folders']], ['LIST' => "* BYE down for repair\r\n"]),
            'lost-tagged-bye' => self::in([['folders'], ['connected'], ['folders']], ['LIST' => "%t BYE down for repair\r\n"]),
            'lost-silent-server' => self::s([self::IN, ['folders'], ['connected'], ['folders'], self::OUT], ['LIST' => ''], '* OK ready', ['client' => ['timeout' => 1]]),
            'lost-at-logout' => self::in([], ['LOGOUT' => [['DROP']]]),
        ];
    }

    private static function bugs(): array
    {
        $list = fn (string ...$lines) => ['LIST' => implode("\r\n", $lines)."\r\n".self::OK];
        $fetch = fn (string $reply) => ['UID FETCH' => "$reply\r\n".self::OK];

        return [
            'bug-login-capability-not-last' => self::s([self::IN, ['copy', 'inbox', 2, 'Trash'], self::OUT],
                ['LOGIN' => "* CAPABILITY IMAP4rev1 UIDPLUS\r\n* OK hello\r\n%t OK in\r\n"] + $fetch('* 1 FETCH (UID 2)')),
            'bug-list-literal-ends-with-line-end' => self::in([['folders']], $list('* LIST () "/" Next', "* LIST () \"/\" {3}\r\na\r\n")),
            'bug-list-name-nil' => self::in([['folders']], $list('* LIST () "/" NIL')),
            'bug-list-name-missing' => self::in([['folders']], $list('* LIST () "/"')),
            'bug-list-name-is-a-list' => self::in([['folders']], $list('* LIST () "/" (a b)')),
            'bug-list-backslash-at-the-end' => self::in([['folders']], $list('* LIST () "/" "a\\')),
            'bug-fetch-flags-nested' => self::in([['messages', 'inbox']], $fetch('* 1 FETCH (UID 2 FLAGS ((\Seen)))')),
            'bug-fetch-flags-nil' => self::in([['messages', 'inbox']], $fetch('* 1 FETCH (UID 2 FLAGS (NIL))')),
            'bug-fetch-name-is-a-list' => self::in([['messages', 'inbox']], $fetch('* 1 FETCH ((UID) 2)')),
        ];
    }
}
