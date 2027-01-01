<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Smarty\Smarty;
use Telaen\Session;
use Telaen\Telaen;

/** The folder list, unread counts and quota that every page shows */
class RailTest extends MailTestCase
{
    private const NOW = 1800000000;
    private const OK = "%t OK done\r\n";
    private const LOST = ['' => ['n' => null, 'at' => self::NOW]];
    private const LIST = "* LIST () \"/\" INBOX\r\n* LIST (\\Sent) \"/\" Sent\r\n* LIST (\\Trash) \"/\" Bin\r\n"
        ."* LIST (\\Junk) \"/\" Junk\r\n* LIST (\\Drafts) \"/\" Drafts\r\n".self::OK;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        defined('I_AM_TELAEN') || define('I_AM_TELAEN', 'test');
        if (!function_exists('extended_name')) {
            eval('function extended_name($folder) { return $folder == "inbox" ? "The Inbox" : $folder; }');
        }
    }

    /** An IMAP user with unread mail in Work (2), 2024 (1) and the inbox (5), none of it listed yet */
    private function fresh(): Telaen
    {
        foreach (['Work' => 2, '2024' => 1, 'Drafts' => 0, 'Sent' => 0, 'Junk' => 0] as $folder => $n) {
            $this->server->createFolder((string) $folder);
            for ($i = 0; $i < $n; $i++) {
                $this->server->append((string) $folder, "Subject: x$i\r\n\r\ntext\r\n");
            }
        }

        return $this->open(IMAP, [], true);
    }

    /** @return array{mixed, string[]} What $do returned, and PHP's messages, those hidden with @ too */
    private static function listen(callable $do): array
    {
        $heard = [];
        set_error_handler(function ($no, $text) use (&$heard) {
            $heard[] = $text;

            return true;
        });
        try {
            return [$do(), $heard];
        } finally {
            restore_error_handler();
        }
    }

    public function testPop3CountsAreTheStoredOnes(): void
    {
        $t = $this->open(POP3, [], true);
        $t->mailCreateBox('Work');
        $msg = self::bySubject($t)['Mail 1'];
        $this->assertTrue($t->mailMoveMsg($msg, 'Work'));
        $t->tdb->syncMessages();
        $this->assertSame([['inbox' => 4, 'spam' => 0, 'trash' => 0, 'drafts' => 0, 'sent' => 0, 'Work' => 1], []],
            $t->railCounts('inbox', ['Work' => ['n' => 9, 'at' => self::NOW]], self::NOW));
    }

    public function testFoldersNeverListedAreAskedFor(): void
    {
        $t = $this->fresh();
        self::bySubject($t);
        $this->assertSame(0, (int) $t->tdb->folders['Work']['unread']);
        [$counts, $cache] = $t->railCounts('inbox', [], self::NOW);
        $this->assertSame(5, $counts['inbox']);
        $this->assertSame([2, 1, 0], [$counts['Work'], $counts['2024'], $counts['drafts']]);
        $this->assertSame(['n' => 2, 'at' => self::NOW], $cache['Work']);
        $this->assertSame(['n' => 1, 'at' => self::NOW], $cache['2024']);
        $this->assertArrayNotHasKey('inbox', $cache, 'reading changes it');
    }

    public function testTheOpenFolderUsesTheStoredCount(): void
    {
        $t = $this->fresh();
        $msg = self::bySubject($t, 'Work')['x0'];
        $this->assertTrue($t->mailSetFlag($msg, 'seen', '+'));
        [$counts, $cache] = $t->railCounts('Work', ['Work' => ['n' => 2, 'at' => self::NOW]], self::NOW);
        $this->assertSame(1, $counts['Work']);
        $this->assertArrayNotHasKey('Work', $cache, 'or the old number would come back in the next folder');
        $t->tdb->updateFolderField('2024', 'unread', 6);
        $this->assertSame(6, $t->railCounts('2024', [], self::NOW)[0]['2024']);
    }

    public function testFreshCacheIsNotAskedAgain(): void
    {
        $t = $this->fresh();
        $t->mailDisconnect();
        $cache = [];
        foreach (array_keys($t->tdb->folders) as $i => $name) {
            $cache[$name] = ['n' => 70 + $i, 'at' => self::NOW - 599];
        }
        unset($cache['inbox']);
        [$counts, $kept] = $t->railCounts('inbox', $cache + ['Gone' => ['n' => 3, 'at' => self::NOW]], self::NOW);
        $this->assertFalse($t->mailConnected());
        $this->assertSame(array_column($cache, 'n'), array_values(array_diff_key($counts, ['inbox' => 0])));
        $this->assertSame($cache, $kept, 'and a folder that is gone is dropped');
    }

    public function testOldCacheIsAskedAgain(): void
    {
        $t = $this->fresh();
        $old = ['Work' => ['n' => 9, 'at' => self::NOW - 600], '2024' => ['n' => 9, 'at' => self::NOW - 599]];
        [$counts, $cache] = $t->railCounts('inbox', $old, self::NOW);
        $this->assertSame([2, 9], [$counts['Work'], $counts['2024']]);
        $this->assertSame(['n' => 2, 'at' => self::NOW], $cache['Work']);
        $this->assertSame($old['2024'], $cache['2024']);
    }

    public function testFolderKeptOnlyHereUsesTheStoredCount(): void
    {
        $t = $this->fresh();
        $t->tdb->updateFolderField('Work', 'prefix', Telaen::NOT_ON_SERVER);
        $t->tdb->updateFolderField('Work', 'unread', 7);
        [$counts, $cache] = $t->railCounts('inbox', [], self::NOW);
        $this->assertSame(7, $counts['Work']);
        $this->assertArrayNotHasKey('Work', $cache);
    }

    public function testFolderThatFailsIsLeftOut(): void
    {
        $t = $this->fresh();
        $this->server->deleteFolder('Work');
        [[$counts, $cache], $heard] = self::listen(fn () => $t->railCounts('inbox', [], self::NOW));
        $this->assertArrayNotHasKey('Work', $counts);
        $this->assertSame([1, 0], [$counts['2024'], $counts['drafts']]);
        $this->assertSame([], $heard);

        // it is not asked for again before the refresh time is over
        $this->assertSame(['n' => null, 'at' => self::NOW], $cache['Work']);
        $this->server->createFolder('Work');
        $t->mailDisconnect();
        $this->assertSame([$counts, $cache], $t->railCounts('inbox', $cache, self::NOW + 599));
        $this->assertFalse($t->mailConnected());
        $this->assertSame(0, $t->railCounts('inbox', $cache, self::NOW + 600)[0]['Work']);
    }

    public function testServerThatIsStopped(): void
    {
        $t = $this->fresh();
        self::bySubject($t);
        $t->config['log_errors'] = true;
        $t->mailDisconnect();       // one that is open can outlive the server
        self::tearDownAfterClass();
        try {
            [$result, $heard] = self::listen(fn () => $t->railCounts('inbox', [], self::NOW));
            $this->assertFalse($t->mailConnected());
            $this->assertSame([['inbox' => 5], self::LOST], $result);
            $this->assertSame([], $heard);
        } finally {
            self::setUpBeforeClass();
        }

        // it runs again, but is not asked before the refresh time is over
        $t->mail_port = self::$dvPort;
        $cache = $result[1] + ['2024' => ['n' => 4, 'at' => self::NOW]];
        $this->assertSame([['inbox' => 5, '2024' => 4], $cache], $t->railCounts('inbox', $cache, self::NOW + 599), 'known counts stay');
        $this->assertFalse($t->mailConnected());
        $again = $t->railCounts('inbox', $cache, self::NOW + 600);
        $this->assertTrue($t->mailConnected());
        $this->assertArrayNotHasKey('', $again[1]);
    }

    public function testOpenFolderThatWasNeverListed(): void
    {
        $t = $this->fresh();
        $this->assertArrayNotHasKey('inbox', $t->railCounts('inbox', [], self::NOW)[0]);
        $this->assertArrayNotHasKey('Work', $t->railCounts('Work', [], self::NOW)[0]);
        self::bySubject($t, 'drafts');
        $this->assertSame(0, $t->railCounts('drafts', [], self::NOW)[0]['drafts'], 'an empty folder that was listed');
    }

    public function testServerThatIsSlow(): void
    {
        $slow = fn (string $box) => ['PAUSE 2.7', "* STATUS $box (UNSEEN 4)\r\n".self::OK];
        [[$counts, $cache], $heard, $sent] = $this->asked(['STATUS' => [$slow('Junk'), $slow('Bin'), $slow('Drafts')]]);
        $this->assertSame(['spam' => 4, 'trash' => 4], $counts);
        $this->assertSame(['spam', 'trash'], array_keys($cache), 'the others are asked for next time');
        $this->assertSame([], $heard);
        $this->assertCount(2, preg_grep('/^STATUS/', $sent));
    }

    public function testServerThatIsSilent(): void
    {
        [$result, $heard, $sent] = $this->asked(['STATUS' => ['']], function (Telaen $t) {
            stream_set_timeout(self::socket($t), 1);
        });
        $this->assertSame([[], self::LOST], $result);
        $this->assertSame([], $heard);
        $this->assertCount(1, preg_grep('/^STATUS/', $sent));
    }

    private static function socket(Telaen $t)
    {
        $client = (new \ReflectionProperty($t, '_imap'))->getValue($t);
        $imap = (new \ReflectionProperty($client, 'imap'))->getValue($client);

        return (new \ReflectionProperty($imap, 'socket'))->getValue($imap);
    }

    /** @return array{array, string[], string[]} What railCounts() returned, PHP's messages, and the commands sent */
    private function asked(array $on, ?callable $before = null): array
    {
        $t = $this->fresh();
        $t->config['log_errors'] = true;
        (new \ReflectionProperty($t, '_imap_system'))->setValue($t, null);      // as in a new request
        $sent = $this->scripted($t, $on + ['LIST' => [self::LIST]], function () use ($t, $before, &$result, &$heard) {
            $t->mailConnect();
            $before && $before($t);
            [$result, $heard] = self::listen(fn () => $t->railCounts('inbox', [], self::NOW));
        });

        return [$result, $heard, array_values(preg_grep('/^(STATUS|LOGIN|LIST)/', $sent))];
    }

    #[DataProvider('oddServers')]
    public function testOddServer(array $status, array $expected, int $asked): void
    {
        [[$counts, $cache], $heard, $sent] = $this->asked(['STATUS' => $status]);
        $this->assertSame($expected, $counts);
        // a lost connection says nothing about the folder
        $this->assertCount($asked === 6 ? 6 : count($expected) + 1, $cache);
        $this->assertSame($asked === 6 ? null : self::LOST[''], $cache[''] ?? null);
        $this->assertSame($expected, array_filter(array_map(fn ($c) => $c['n'], $cache), is_int(...)));
        $this->assertSame([], $heard);
        $this->assertCount($asked, preg_grep('/^STATUS/', $sent), implode("\n", $sent));
        $this->assertCount(1, preg_grep('/^LOGIN/', $sent), 'connected again');
    }

    public static function oddServers(): array
    {
        // asked in this order: spam, trash, drafts, sent, then the others
        $says = fn (string $box, string $list) => "* STATUS $box ($list)\r\n".self::OK;

        return [
            'refuses' => [["%t NO not now\r\n"], [], 6],
            'does not know the command' => [["%t BAD what\r\n"], [], 6],
            'leaves out UNSEEN' => [[$says('Junk', 'MESSAGES 3')], [], 6],
            'answers for another folder' => [[$says('Elsewhere', 'UNSEEN 3')], [], 6],
            'refuses the first' => [["%t NO not now\r\n", $says('Bin', 'UNSEEN 4'), "%t NO not now\r\n"], ['trash' => 4], 6],
            'hangs up at the first' => [['DROP'], [], 1],
            'hangs up part-way' => [[$says('Junk', 'UNSEEN 4'), ["* STATUS Bin (UNS", 'DROP']], ['spam' => 4], 2],
            'says BYE' => [[$says('Junk', 'UNSEEN 4'), ["* BYE enough\r\n", 'DROP']], ['spam' => 4], 2],
        ];
    }

    #[DataProvider('oddListings')]
    public function testServerThatDoesNotListItsFolders(string|array $list, array $kept): void
    {
        [$result, $heard, $sent] = $this->asked(['LIST' => [$list], 'STATUS' => ["* STATUS Junk (UNSEEN 4)\r\n".self::OK]]);
        $this->assertSame([[], $kept], $result);
        $this->assertSame([], $heard);
        $this->assertSame([], preg_grep('/^STATUS/', $sent));
        $this->assertLessThanOrEqual(3, count($sent), implode("\n", $sent));     // one login, two ways to list
    }

    public static function oddListings(): array
    {
        return ['refuses' => ["%t NO not now\r\n", []], 'hangs up' => [["* LIST () \"/\" IN", 'DROP'], self::LOST]];
    }

    /** Writing to it makes PHP raise a notice, also one hidden with @ reaches the error handler of the pages */
    public function testConnectionThatWasReset(): void
    {
        [$result, $heard] = $this->asked(['XGO' => ['DROP']], function (Telaen $t) {
            $raw = self::socket($t);
            for ($i = 0; $i < 2; $i++) {
                fwrite($raw, "X XGO\r\n");
                usleep(100000);
            }
            $this->assertTrue($t->mailConnected());
            $this->assertNotSame([], self::listen(fn () => fwrite($raw, "X\r\n"))[1], 'the connection was not reset');
        });
        $this->assertSame([[], self::LOST], $result);
        $this->assertSame([], $heard);
    }

    public function testFolders(): void
    {
        $t = $this->open(POP3, [], true);
        foreach (['work', '<u>x', 'Boat', 'archive', '2024', 'A & B'] as $name) {
            $t->mailCreateBox($name);
        }
        self::bySubject($t);
        $rows = $t->railFolders('work', ['inbox' => 5, 'work' => 0, '2024' => 3]);
        $this->assertSame(['inbox', 'sent', 'drafts', 'spam', 'trash', '2024', '<u>x', 'A & B', 'archive', 'Boat', 'work'],
            array_column($rows, 'name'));
        $this->assertSame([
            'name' => 'inbox', 'display' => extended_name('inbox'), 'system' => true, 'current' => false,
            'count' => 5, 'unread' => 5, 'link' => 'process.php?folder=inbox',
        ], $rows[0]);
        $this->assertNull($rows[1]['unread']);
        $this->assertSame([
            'name' => '2024', 'display' => '2024', 'system' => false, 'current' => false,
            'count' => 0, 'unread' => 3, 'link' => 'process.php?folder=2024',
        ], $rows[5]);
        $this->assertSame(['<u>x', 'process.php?folder=%3Cu%3Ex'], [$rows[6]['display'], $rows[6]['link']]);
        $this->assertSame('process.php?folder=A+%26+B', $rows[7]['link']);
        $this->assertSame(['work'], array_column(array_filter($rows, fn ($r) => $r['current']), 'name'));
        $this->assertSame([true], array_column(array_filter($t->railFolders('2024', []), fn ($r) => $r['name'] === '2024'), 'current'));
    }

    #[DataProvider('quotas')]
    public function testQuota(int $used, int $limit, array $expected): void
    {
        $this->assertSame(array_combine(['enabled', 'percent', 'used', 'limit', 'exceeded'], $expected), Telaen::quotaState($used, $limit));
    }

    public static function quotas(): array
    {
        $mb = 1048576;

        return [
            'nothing used' => [0, 4 * $mb, [true, 0, '0b', '4M', false]],
            'one byte' => [1, 4 * $mb, [true, 1, '1b', '4M', false]],
            'half' => [2 * $mb, 4 * $mb, [true, 50, '2M', '4M', false]],
            'one byte left' => [4 * $mb - 1, 4 * $mb, [true, 100, '4M', '4M', false]],
            'exactly the limit' => [4 * $mb, 4 * $mb, [true, 100, '4M', '4M', true]],
            'over' => [9 * $mb, 4 * $mb, [true, 100, '9M', '4M', true]],
            'no limit' => [9 * $mb, 0, [false, 0, '9M', '0b', false]],
        ];
    }

    #[DataProvider('protocols')]
    public function testTheTemplateFunction(int $protocol): void
    {
        $t = $protocol == IMAP ? $this->fresh() : $this->open(POP3, [], true);
        $msg = self::bySubject($t)['Mail 1'];
        $t->mailDisconnect();
        $_SESSION = [];
        [$smarty, $TLN, $AuthSession] = [new Smarty(), $t, new Session('x')];
        [$folder, $quota_limit] = ['inbox', 1048576];
        $auth = &$AuthSession->Load('telaen_sess');
        $smarty->setCompileDir($this->home.'ct');
        require __DIR__.'/../public_html/inc/rail.php';

        // what pages do between init.php and display()
        $t->tdb->delMessage($msg);
        $auth['movedspam'] = true;
        unset($TLN, $AuthSession);
        file_put_contents($this->home.'shell.tpl', '{tl_rail}');
        $page = "string:{include file='$this->home/shell.tpl'}{foreach \$smFolders as \$f}{\$f.name}={\$f.unread} {/foreach}{\$smQuota.percent}";
        [$html, $heard] = self::listen(fn () => $smarty->fetch($page));
        $this->assertSame([], $heard);
        // this server has no trash folder
        $this->assertStringStartsWith($protocol == IMAP
            ? 'inbox=4 sent=0 drafts=0 spam=0 trash= 2024=1 Work=2 ' : 'inbox=4 sent=0 drafts=0 spam=0 trash=0 ', $html);
        $this->assertStringEndsWith(' 1', $html);
        $this->assertFalse($t->mailConnected());
        $this->assertTrue($_SESSION['telaen_sess']['movedspam'], 'what the page put in the session is kept');
        $this->assertSame($protocol == IMAP ? ['n' => 2, 'at' => $t->now()] : null, $_SESSION['telaen_sess']['unseen']['Work'] ?? null);
    }
}
