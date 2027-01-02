<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\Installer;

/** The installer writes the settings and the data folder, and nothing it should not */
class InstallerTest extends TestCase
{
    use TempDir;

    private string $dir;
    private string $site;
    private string $me;
    private string $out = '';
    private string $err = '';
    private int $umask;
    private $server = null;

    protected function setUp(): void
    {
        if (self::id('-u') === '0') {
            $this->markTestSkipped('needs a user that file permissions apply to');
        }
        $this->umask = umask(022);
        // no one else may write in any folder on the way to a settings file, which /tmp allows
        $this->dir = self::makeStrictDir();
        $this->site = "$this->dir/site";
        $this->me = self::id('-un');

        $source = dirname(__DIR__);
        foreach (['public_html/inc/themes/default', 'include/config', 'include/langs', 'include/themes/default',
            'vendor', 'scripts/webserver'] as $sub) {
            mkdir("$this->site/$sub", 0755, true);
        }
        mkdir("$this->dir/var", 0755);
        foreach (Installer::PAGES as $page) {
            touch("$this->site/public_html/$page");
        }
        foreach (['public_html/inc/themes/default/telaen.css', 'include/themes/default/login.tpl', 'vendor/autoload.php'] as $file) {
            touch("$this->site/$file");
        }
        foreach (['en_US', 'de_DE'] as $lang) {
            file_put_contents("$this->site/include/langs/$lang.php", "<?php\n");
        }
        copy("$source/include/config/configv2-default.php", "$this->site/include/config/configv2-default.php");
        foreach (glob("$source/scripts/webserver/*") as $file) {
            copy($file, "$this->site/scripts/webserver/".basename($file));
        }
    }

    protected function tearDown(): void
    {
        if ($this->server) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if (isset($this->dir)) {
            umask($this->umask);
            self::removeTree($this->dir);
        }
    }

    // The settings file

    public static function awkwardValues(): array
    {
        $values = [
            "it's", 'say "no"', '$HOME {$x} ${y}', 'back\\slash', 'ends with \\', "\\'", "two\nlines\r\n",
            '?> <?php exit;', "nul\0byte", "\xff\xfe not UTF-8", "', 'x' => system('id'), '", "tab\tand space ", '',
            true, false, 0, -1, null, ['a' => ["b'" => '?>'], 2 => []],
        ];

        return array_map(fn ($v) => [$v], $values);
    }

    #[DataProvider('awkwardValues')]
    public function testValuesReadBackUnchanged(mixed $value): void
    {
        $file = "$this->site/include/config/configv2.php";
        $this->installer()->writeSettings($file, ['webmail_title' => $value, "odd 'key'" => $value]);
        defined('I_AM_TELAEN') || define('I_AM_TELAEN', 'test');
        $config = [];
        include $file;
        $this->assertSame(['webmail_title' => $value, "odd 'key'" => $value], $config);
    }

    public function testASettingsFileIsNeverReplaced(): void
    {
        $config = "$this->site/include/config";
        file_put_contents("$this->dir/other", 'kept');
        file_put_contents("$config/file", 'kept');
        symlink("$this->dir/other", "$config/link");
        symlink("$this->dir/nowhere", "$config/dangling");
        foreach (['file', 'link', 'dangling'] as $name) {
            try {
                $this->installer()->writeSettings("$config/$name", ['a' => 'b']);
                $this->fail("$name was written over");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($name, $e->getMessage());
            }
        }
        $this->assertSame('kept', file_get_contents("$this->dir/other"));
        $this->assertSame('kept', file_get_contents("$config/file"));
        $this->assertFileDoesNotExist("$this->dir/nowhere");
        $this->assertSame(['configv2-default.php', 'dangling', 'file', 'link'], $this->entries($config));
    }

    public function testInstallWritesOnlyWhatDiffersFromTheDefaults(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $this->assertSame([
            'temporary_directory' => "$this->dir/var/telaen/",
            'redirects_are_relative' => true,
            'default_mail_server' => '127.0.0.1',
            'mailer_type' => 'smtp',
            'use_password_for_smtp' => false,
        ], $this->written());
    }

    public function testARemoteServerDefaultsToImapOverTls(): void
    {
        $answers = $this->answers(['mail_server' => 'mail.example.com', 'title' => "Bob's mail", 'language' => 'de_DE']);
        unset($answers['mail_protocol']);
        $this->assertSame(0, $this->install($answers), $this->out);
        $config = $this->written();
        unset($config['temporary_directory'], $config['redirects_are_relative']);
        $this->assertSame([
            'default_mail_server' => 'mail.example.com',
            'default_protocol' => 'imap',
            'default_port' => '993',
            'default_security' => 'ssl',
            'webmail_title' => "Bob's mail",
            'default_language' => 'de_DE',
            'mailer_type' => 'smtp',
            'smtp_server' => 'mail.example.com:587',
        ], $config);
    }

    public function testOneServerForEachDomain(): void
    {
        $answers = $this->answers(['mail_setup' => 'domain', 'mailer' => 'mail', 'domains' => [
            ['domain' => 'example.com', 'server' => 'imap.example.com'],
            ['domain' => 'example.org', 'server' => 'localhost', 'protocol' => 'pop3', 'login' => 'user',
                'folder_prefix' => 'INBOX.'],
        ]]);
        unset($answers['mail_server'], $answers['mail_protocol']);
        $this->assertSame(0, $this->install($answers), $this->out);
        $config = $this->written();
        $this->assertSame('ONE-FOR-EACH', $config['mail_server_type']);
        $this->assertSame([
            ['domain' => 'example.com', 'server' => 'imap.example.com', 'login_type' => '%user%@%domain%',
                'protocol' => 'imap', 'port' => '993', 'folder_prefix' => '', 'security' => 'ssl'],
            ['domain' => 'example.org', 'server' => 'localhost', 'login_type' => '%user%',
                'protocol' => 'pop3', 'port' => '110', 'folder_prefix' => 'INBOX.', 'security' => ''],
        ], $config['mail_servers']);
    }

    public static function modeMasks(): array
    {
        return [[0], [022], [077], [0277]];
    }

    #[DataProvider('modeMasks')]
    public function testModesDoNotDependOnTheUmask(int $mask): void
    {
        umask($mask);
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        umask(022);
        $this->assertSame(0640, fileperms("$this->site/include/config/configv2.php") & 07777);
        $this->assertSame(0700, fileperms("$this->dir/var/telaen") & 0777);
        $this->assertSame(['configv2-default.php', 'configv2.php'], $this->entries("$this->site/include/config"));
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $before = $this->snapshot();
        $this->assertSame(0, $this->install($this->answers(['title' => 'Another'])), $this->out);
        $this->assertStringContainsString('left as it is', $this->out);
        $this->assertSame($before, $this->snapshot());
    }

    public function testCheckChangesNothing(): void
    {
        $before = $this->snapshot();
        $this->assertSame(1, $this->check());
        $this->assertStringContainsString('include/config/configv2.php is missing', $this->out);
        $this->assertSame($before, $this->snapshot());

        $this->install($this->answers());
        $before = $this->snapshot();
        $this->assertSame(0, $this->check(), $this->out);
        $this->assertSame($before, $this->snapshot());
    }

    public function testReconfigureWritesBesideTheOldFile(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $old = file_get_contents("$this->site/include/config/configv2.php");
        $this->assertSame(0, $this->install($this->answers(['title' => 'Another']), '--reconfigure'), $this->out);
        $this->assertSame($old, file_get_contents("$this->site/include/config/configv2.php"));
        $this->assertSame('Another', $this->written('configv2.php.new')['webmail_title']);
        $this->assertSame(0640, fileperms("$this->site/include/config/configv2.php.new") & 07777);

        $this->assertSame(1, $this->install($this->answers(['title' => 'A third']), '--reconfigure'));
        $this->assertSame('Another', $this->written('configv2.php.new')['webmail_title']);
    }

    public function testReconfigureSaysThatTheDataStaysWhereItIs(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $this->assertSame(0, $this->install($this->answers(['data_folder' => "$this->dir/var/new"]), '--reconfigure'), $this->out);
        $this->assertStringContainsString("stays in $this->dir/var/telaen/", $this->out);
    }

    public function testReconfigureKeepsTheDataFolderUnlessAnotherIsGiven(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $answers = $this->answers();
        unset($answers['data_folder']);
        $this->assertSame(0, $this->install($answers, '--reconfigure'), $this->out);
        $this->assertSame("$this->dir/var/telaen/", $this->written('configv2.php.new')['temporary_directory']);
        $this->assertStringNotContainsString('stays in', $this->out);
    }

    public function testReconfigureSaysWhereTheUserFoldersAreWhenTheSlashWasMissing(): void
    {
        mkdir("$this->dir/var/telaen", 0700);
        $this->writeSettingsFile("\$config['temporary_directory'] = '$this->dir/var/telaen';");
        $this->install($this->answers(), '--reconfigure');
        $this->assertStringContainsString("move the user folders into $this->dir/var/telaen/", $this->out);
        $this->assertStringContainsString("names that begin 'telaen'", $this->out);
    }

    public function testALinkToSettingsInTheWebRoot(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        symlink("$this->site/include/config/configv2.php", "$this->site/public_html/configv2.php.bak");
        $this->assertSame(1, $this->check());
        $this->assertStringContainsString('public_html/configv2.php.bak holds settings', $this->out);
    }

    public function testCheckSaysWhenItCannotReadTheSettings(): void
    {
        $this->writeSettingsFile('');
        chmod("$this->site/include/config/configv2.php", 0);
        $this->assertSame(1, $this->check());
        $this->assertStringContainsString('run this as root', $this->out);
        $this->assertStringNotContainsString('is missing', $this->out);
    }

    // The data folder

    public static function refusedFolders(): array
    {
        return [
            'in the web root' => ['{site}/public_html/data', 'inside the web root'],
            'the web root' => ['{site}/public_html/', 'inside the web root'],
            'through ..' => ['{site}/include/../public_html/data', 'inside the web root'],
            'through a link' => ['{dir}/way/data', 'inside the web root'],
            'a link to the web root' => ['{dir}/way', 'inside the web root'],
            'through a link and ..' => ['{dir}/deep/../data', 'inside the web root'],
            'around the site' => ['{dir}', 'holds Telaen'],
            'the site' => ['{site}', 'holds Telaen'],
            'the root folder' => ['/', 'holds Telaen'],
            'relative' => ['data', 'absolute'],
            'placeholder' => ['{dir}/ChangeMe!', 'placeholder'],
            'temporary' => ['{dir}/tmp/telaen', 'temporary'],
            'temporary through a link' => ['{dir}/to-tmp/telaen', 'temporary'],
            'with ..' => ['{dir}/var/../var/telaen', 'without . and ..'],
            'a file' => ['{dir}/file', 'not a folder'],
            'a link to nowhere' => ['{dir}/dangling/data', 'leads nowhere'],
            'a line break' => ["{dir}/var/tel\naen", 'control'],
        ];
    }

    #[DataProvider('refusedFolders')]
    public function testDataFolderIsRefused(string $path, string $why): void
    {
        symlink("$this->site/public_html", "$this->dir/way");
        symlink("$this->site/public_html/inc", "$this->dir/deep");
        mkdir("$this->dir/tmp");
        symlink("$this->dir/tmp", "$this->dir/to-tmp");
        symlink("$this->dir/gone", "$this->dir/dangling");
        touch("$this->dir/file");
        $path = strtr($path, ['{dir}' => $this->dir, '{site}' => $this->site]);

        $refusal = $this->installer(['tmp_dirs' => ["$this->dir/tmp"]])->dataFolderRefusal($path);
        $this->assertStringContainsString($why, (string) $refusal, $path);

        $before = $this->snapshot();
        $this->assertSame(1, $this->install($this->answers(['data_folder' => $path]), system: ['tmp_dirs' => ["$this->dir/tmp"]]));
        $this->assertStringContainsString($why, $this->out);
        $this->assertSame($before, $this->snapshot());
    }

    public function testDataFolderIsRefusedWhateverTheCaseOfItsLetters(): void
    {
        if (!is_dir("$this->site/PUBLIC_HTML")) {
            $this->markTestSkipped('this file system tells the cases apart');
        }
        $this->assertStringContainsString('inside the web root',
            (string) $this->installer()->dataFolderRefusal("$this->site/PUBLIC_HTML/data"));
    }

    public function testTmpIsRefused(): void
    {
        $installer = new Installer($this->site, fopen('php://memory', 'r'), fopen('php://memory', 'w'),
            fopen('php://memory', 'w'));
        foreach (['/tmp/telaen', '/var/tmp/telaen'] as $path) {
            $this->assertStringContainsString('temporary', (string) $installer->dataFolderRefusal($path), $path);
        }
    }

    public function testTheParentOfTheDataFolderMustExist(): void
    {
        $this->assertSame(1, $this->install($this->answers(['data_folder' => "$this->dir/var/no/telaen"])));
        $this->assertStringContainsString('does not exist', $this->out);
        $this->assertDirectoryDoesNotExist("$this->dir/var/no");
        $this->assertFileDoesNotExist("$this->site/include/config/configv2.php");
    }

    public function testAFolderOfSomeoneElseIsNotTakenOver(): void
    {
        mkdir("$this->dir/var/theirs", 0755);
        touch("$this->dir/var/theirs/something");
        $before = $this->snapshot();
        $this->assertSame(1, $this->install($this->answers(['php_user' => 'nobody', 'data_folder' => "$this->dir/var/theirs"])));
        $this->assertStringContainsString('is not empty', $this->out);
        $this->assertSame($before, $this->snapshot());
    }

    public function testAnExistingFolderKeepsItsMode(): void
    {
        mkdir("$this->dir/var/telaen", 0755);
        touch("$this->dir/var/telaen/something");
        $this->assertSame(1, $this->install($this->answers()));
        $this->assertSame(0755, fileperms("$this->dir/var/telaen") & 0777);
        $this->assertStringContainsString("chmod 700 $this->dir/var/telaen", $this->out);
    }

    public function testAnEmptyFolderOfTheUserIsClosed(): void
    {
        mkdir("$this->dir/var/telaen", 0755);
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $this->assertSame(0700, fileperms("$this->dir/var/telaen") & 0777);
    }

    public function testWithoutRootTheCommandsForAnotherUserArePrinted(): void
    {
        $group = self::id('-gn', 'nobody');
        $this->assertSame(1, $this->install($this->answers(['php_user' => 'nobody'])));
        $this->assertDirectoryDoesNotExist("$this->dir/var/telaen");
        $this->assertStringContainsString("sudo install -d -m 700 -o nobody -g $group $this->dir/var/telaen", $this->out);
        $file = "$this->site/include/config/configv2.php";
        $this->assertSame(0600, fileperms($file) & 0777, 'not readable by a group it was not given to');
        $this->assertStringContainsString("sudo chgrp $group $file", $this->out);
        $this->assertStringContainsString("sudo chmod 640 $file", $this->out);
    }

    public function testAMissingSlashIsReportedNotAdded(): void
    {
        mkdir("$this->dir/var/telaen", 0700);
        $this->writeSettingsFile("\$config['temporary_directory'] = '$this->dir/var/telaen';");
        $before = $this->snapshot();
        $this->assertSame(1, $this->install($this->answers()));
        $this->assertStringContainsString("add a / to the end of temporary_directory $this->dir/var/telaen", $this->out);
        $this->assertSame($before, $this->snapshot());
    }

    public function testCheckRefusesADataFolderInTheWebRoot(): void
    {
        mkdir("$this->site/public_html/data", 0700);
        $this->writeSettingsFile("\$config['temporary_directory'] = '$this->site/public_html/data/';");
        $this->assertSame(1, $this->check());
        $this->assertStringContainsString('inside the web root', $this->out);
    }

    public function testCheckReportsADataFolderOthersCanRead(): void
    {
        mkdir("$this->dir/var/telaen", 0750);
        $this->writeSettingsFile("\$config['temporary_directory'] = '$this->dir/var/telaen/';");
        $this->assertSame(1, $this->check());
        $this->assertStringContainsString("chmod 700 $this->dir/var/telaen", $this->out);
        $this->assertSame(0750, fileperms("$this->dir/var/telaen") & 0777);
    }

    public function testCheckJudgesTheFolderForTheUserPhpRunsAs(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $this->assertSame(1, $this->command('--check', '--php-user=nobody'));
        $this->assertStringContainsString('PHP cannot write to temporary_directory', $this->out);
    }

    public function testSettingsThatOthersCanChangeAreNotRun(): void
    {
        $this->writeSettingsFile("file_put_contents('$this->dir/ran', 'x');");
        chmod("$this->site/include/config/configv2.php", 0666);
        $this->assertSame(1, $this->check());
        $this->assertStringContainsString('was not read', $this->out);
        $this->assertFileDoesNotExist("$this->dir/ran");
    }

    public function testSettingsThatDoNotLoadAreReported(): void
    {
        $this->writeSettingsFile('$config[ = ;');
        $this->assertSame(1, $this->check());
        $this->assertStringContainsString('does not load', $this->out);
    }

    public function testCheckReportsSettingsEveryoneCanRead(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        chmod("$this->site/include/config/configv2.php", 0644);
        $this->assertSame(0, $this->check(), $this->out);
        $this->assertStringContainsString("chmod o-rwx $this->site/include/config/configv2.php", $this->out);
    }

    // Answers

    public static function badAnswers(): array
    {
        return [
            'unknown key' => [['mail_sever' => 'x'], 'mail_sever'],
            'no server' => [['mail_server' => null], 'mail_server'],
            'server with a space' => [['mail_server' => 'a b'], 'mail_server'],
            'server with a line end' => [['mail_server' => "localhost\r\nQUIT"], 'mail_server'],
            'server with a path' => [['mail_server' => 'localhost/x'], 'mail_server'],
            'port zero' => [['mail_port' => 0], 'mail_port'],
            'port too high' => [['mail_port' => '70000'], 'mail_port'],
            'protocol' => [['mail_protocol' => 'ftp'], 'mail_protocol'],
            'security' => [['mail_security' => 'tls'], 'mail_security'],
            'login' => [['mail_login' => 'bob'], 'mail_login'],
            'mailer' => [['mailer' => 'pigeon'], 'mailer'],
            'SMTP server' => [['smtp_server' => 'localhost -oQ/tmp'], 'smtp_server'],
            'SMTP port' => [['smtp_server' => 'localhost:70000'], 'smtp_server'],
            'language' => [['language' => '../../x'], 'language'],
            'title of two lines' => [['title' => "a\nb"], 'title'],
            'root' => [['php_user' => 'root'], 'php_user'],
            'unknown user' => [['php_user' => 'no-such-user-here'], 'php_user'],
            'web server' => [['web_server' => 'iis'], 'web_server'],
            'host name' => [['web_server' => 'nginx', 'host_name' => 'a;b'], 'host_name'],
            'socket' => [['web_server' => 'nginx', 'fpm_socket' => '/run/a b'], 'fpm_socket'],
            'a list for a value' => [['mail_server' => ['a']], 'mail_server'],
            'plain text far away' => [['mail_server' => 'mail.example.com', 'mail_security' => 'none'], 'allow_plaintext'],
        ];
    }

    #[DataProvider('badAnswers')]
    public function testABadAnswerWritesNothing(array $changed, string $named): void
    {
        $before = $this->snapshot();
        $this->assertSame(1, $this->install($this->answers($changed)));
        $this->assertStringContainsString($named, $this->out);
        $this->assertSame($before, $this->snapshot());
    }

    public function testPlainTextFarAwayWhenItIsMeant(): void
    {
        $answers = $this->answers(['mail_server' => 'mail.example.com', 'mail_security' => 'none', 'allow_plaintext' => true]);
        $this->assertSame(0, $this->install($answers), $this->out);
        $this->assertArrayNotHasKey('default_security', $this->written());
    }

    public function testAnswersThatAreNoObject(): void
    {
        foreach (['', '[1]', '"x"', '{', 'null'] as $text) {
            file_put_contents("$this->dir/answers.json", $text);
            $this->assertSame(1, $this->command("--answers=$this->dir/answers.json"), $text);
            $this->assertStringContainsString('answers.json', $this->out);
        }
        $this->assertSame(1, $this->command("--answers=$this->dir/nothing.json"));
        $this->assertFileDoesNotExist("$this->site/include/config/configv2.php");
    }

    public function testUnknownOption(): void
    {
        foreach (['--chek', '--check=1', '--answers', 'now'] as $option) {
            $this->assertSame(2, $this->command($option), $option);
        }
        $this->assertSame(0, $this->command('--help'));
        $this->assertStringContainsString('--reconfigure', $this->out);
    }

    // Questions

    public function testQuestions(): void
    {
        $lines = [$this->me, "$this->dir/var/telaen", 'one', 'mail.example.com', 'ftp', '', '', '', '', 'no', '', '', '',
            'My mail', 'de_DE', ''];
        $this->assertSame(0, $this->ask($lines), $this->out);
        $config = $this->written();
        $this->assertSame('mail.example.com', $config['default_mail_server']);
        $this->assertSame('imap', $config['default_protocol']);
        $this->assertSame('ssl', $config['default_security']);
        $this->assertSame('My mail', $config['webmail_title']);
        $this->assertSame('de_DE', $config['default_language']);
    }

    public function testQuestionsForServersByDomain(): void
    {
        $lines = [$this->me, "$this->dir/var/telaen", 'domain',
            'example.com', 'mail.example.com', '', 'none', 'no', 'starttls', '', '',
            'example.org', 'localhost', 'pop3', '', '', 'user', '',
            'no', 'mail', '', '', ''];
        $this->assertSame(0, $this->ask($lines), $this->out);
        $servers = $this->written()['mail_servers'];
        $this->assertSame(['example.com', 'example.org'], array_column($servers, 'domain'));
        $this->assertSame(['starttls', ''], array_column($servers, 'security'));
        $this->assertSame(['143', '110'], array_column($servers, 'port'));
    }

    public function testNothingIsWrittenWhenTheAnswersEnd(): void
    {
        $before = $this->snapshot();
        $this->assertSame(1, $this->ask([$this->me, "$this->dir/var/telaen", 'one']));
        $this->assertSame($before, $this->snapshot());
    }

    // The mail server

    public function testTheConnectionIsTestedWithoutLoggingIn(): void
    {
        $port = $this->startServer('imap', 'starttls');
        $answers = $this->answers(['mail_protocol' => 'imap', 'mail_port' => $port, 'test_connection' => true]);
        $this->assertSame(0, $this->install($answers), $this->out);
        $this->assertStringContainsString('the mail server answers', $this->out);
    }

    public static function secured(): array
    {
        return [['imap', 'ssl'], ['imap', 'starttls'], ['pop3', 'ssl'], ['pop3', 'starttls']];
    }

    #[DataProvider('secured')]
    public function testTheConnectionTestChecksTheCertificate(string $protocol, string $security): void
    {
        $port = $this->startServer($protocol, $security);
        $answers = $this->answers(['mail_protocol' => $protocol, 'mail_security' => $security, 'mail_port' => $port,
            'test_connection' => true]);
        $this->assertSame(1, $this->install($answers));
        $this->assertStringContainsString('certificate', $this->out);
        $this->assertFileDoesNotExist("$this->site/include/config/configv2.php");
    }

    public function testNothingIsWrittenWhenTheServerDoesNotAnswer(): void
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        $this->assertSame(1, $this->install($this->answers(['mail_port' => $port, 'test_connection' => true])));
        $this->assertStringContainsString("127.0.0.1:$port", $this->out);
        $this->assertFileDoesNotExist("$this->site/include/config/configv2.php");
        $this->assertDirectoryDoesNotExist("$this->dir/var/telaen");
    }

    // The web root

    public function testThePagesAreThoseShipped(): void
    {
        $pages = array_map('basename', glob(dirname(__DIR__).'/public_html/*.php'));
        sort($pages);
        $this->assertSame($pages, Installer::PAGES);
    }

    public static function strayFiles(): array
    {
        return [
            'editor backup of the settings' => ['inc/config/configv2.php~', 1, 'holds settings'],
            'saved copy of the settings' => ['configv2.php.bak', 1, 'holds settings'],
            'swap file of the settings' => ['inc/config/.configv2.php.swp', 1, 'holds settings'],
            'settings of 1.x' => ['inc/config/config.php', 1, 'holds settings'],
            'a settings file anywhere' => ['inc/themes/default/configv2.php', 1, 'holds settings'],
            'unknown page' => ['phpinfo.php', 0, 'run as a page'],
            'notes' => ['notes.txt', 0, 'notes.txt'],
            'PHP in a theme' => ['inc/themes/default/x.php', 0, 'inc/themes/default/x.php'],
            'old language file' => ['inc/langs/us.php', 0, 'include/langs/'],
            'old news' => ['inc/news/news.system.php', 0, 'include/news/'],
        ];
    }

    #[DataProvider('strayFiles')]
    public function testAStrayFileInTheWebRoot(string $file, int $status, string $said): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $this->put("public_html/$file");
        $this->assertSame($status, $this->check(), $this->out);
        $this->assertStringContainsString($said, $this->out);
        $this->assertStringContainsString($file, $this->out);
        $this->assertFileExists("$this->site/public_html/$file");
    }

    public function testAssetsOfALocalThemeAreNotStray(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $this->put('public_html/inc/themes/mine/images/a.webp');
        $this->put('public_html/inc/vendor/x/y.min.js');
        $this->assertSame(0, $this->check(), $this->out);
        $this->assertStringNotContainsString('warning', $this->out);
    }

    public function testALinkInTheWebRootIsNotFollowed(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        symlink('/', "$this->site/public_html/inc/everything");
        $this->assertSame(0, $this->check(), $this->out);
        $this->assertStringContainsString('is a link', $this->out);
    }

    public function testAFileNameCannotWriteToTheTerminal(): void
    {
        $this->put("public_html/a\x1b[2J\nproblem: b.txt");
        $this->check();
        $this->assertStringNotContainsString("\x1b", $this->out);
        $this->assertDoesNotMatchRegularExpression('/^problem: b\.txt/m', $this->out);
    }

    public function testAListedThemeWithoutTemplates(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        file_put_contents("$this->site/include/config/configv2.php",
            "\$config['themes']['gone'] = 'Gone';\n", FILE_APPEND);
        $this->assertSame(0, $this->check(), $this->out);
        $this->assertStringContainsString("the theme 'gone'", $this->out);
    }

    public function testADefaultThemeWithoutTemplatesFallsBack(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        file_put_contents("$this->site/include/config/configv2.php",
            "\$config['default_theme'] = 'gone';\n", FILE_APPEND);
        $this->assertSame(0, $this->check(), $this->out);
        unlink("$this->site/include/themes/default/login.tpl");
        $this->assertSame(1, $this->check());
        $this->assertStringContainsString('no templates', $this->out);
    }

    // Moving what an earlier copy left in the web root

    public function testOldSettingsAreMoved(): void
    {
        mkdir("$this->dir/var/telaen", 0700);
        $text = "<?php\n\$config['temporary_directory'] = '$this->dir/var/telaen/';\n";
        $this->put('public_html/inc/config/configv2.php', $text);
        chmod("$this->site/public_html/inc/config/configv2.php", 0644);

        $this->assertSame(1, $this->check());
        $this->assertFileExists("$this->site/public_html/inc/config/configv2.php");

        $this->assertSame(0, $this->install($this->answers(['move_old_files' => true])), $this->out);
        $this->assertFileDoesNotExist("$this->site/public_html/inc/config/configv2.php");
        $this->assertSame($text, file_get_contents("$this->site/include/config/configv2.php"));
        $this->assertSame(0640, fileperms("$this->site/include/config/configv2.php") & 07777);
    }

    public function testOldSettingsStayUnlessAskedFor(): void
    {
        $this->put('public_html/inc/config/configv2.php', "<?php\n");
        $this->assertSame(1, $this->install($this->answers()));
        $this->assertFileExists("$this->site/public_html/inc/config/configv2.php");
        $this->assertStringContainsString('holds settings', $this->out);
    }

    public function testOldSettingsThatCannotBeRemovedAreNotCopied(): void
    {
        $this->put('public_html/inc/config/configv2.php', "<?php\n");
        chmod("$this->site/public_html/inc/config", 0555);
        $this->command('--answers='.$this->answersFile($this->answers(['move_old_files' => true, 'mail_server' => null])));
        $here = file_exists("$this->site/include/config/configv2.php");
        chmod("$this->site/public_html/inc/config", 0755);
        $this->assertFalse($here, $this->out);
        $this->assertStringContainsString('was not moved', $this->out);
        $this->assertStringNotContainsString('Warning:', $this->out);
    }

    public function testOldSettingsNeverReplaceNewOnes(): void
    {
        $this->writeSettingsFile('// new');
        $this->put('public_html/inc/config/configv2.php', "<?php\n// old\n");
        $before = $this->snapshot();
        $this->assertSame(1, $this->install($this->answers(['move_old_files' => true])));
        $this->assertSame($before, $this->snapshot());
    }

    public function testOldSettingsThatAreALinkOrOpenToOthersAreNotMoved(): void
    {
        mkdir("$this->site/public_html/inc/config");
        file_put_contents("$this->dir/elsewhere", "<?php\n");
        symlink("$this->dir/elsewhere", "$this->site/public_html/inc/config/configv2.php");
        $this->install($this->answers(['move_old_files' => true]));
        $this->assertTrue(is_link("$this->site/public_html/inc/config/configv2.php"));

        unlink("$this->site/public_html/inc/config/configv2.php");
        file_put_contents("$this->site/public_html/inc/config/configv2.php", "<?php\n");
        chmod("$this->site/public_html/inc/config/configv2.php", 0666);
        unlink("$this->site/include/config/configv2.php");
        $this->assertSame(1, $this->install($this->answers(['move_old_files' => true])));
        $this->assertFileExists("$this->site/public_html/inc/config/configv2.php");
    }

    public function testAThemeInOnePieceIsMoved(): void
    {
        $this->put('public_html/inc/themes/mine/login.tpl', 'login');
        $this->put('public_html/inc/themes/mine/parts/top.tpl', 'top');
        $this->put('public_html/inc/themes/mine/style.css', 'css');
        $this->put('public_html/inc/themes/default/login.tpl', 'old');

        $this->install($this->answers(['move_old_files' => true]));

        $this->assertSame('login', file_get_contents("$this->site/include/themes/mine/login.tpl"), $this->out);
        $this->assertSame('top', file_get_contents("$this->site/include/themes/mine/parts/top.tpl"));
        $this->assertFileExists("$this->site/public_html/inc/themes/mine/style.css");
        $this->assertFileDoesNotExist("$this->site/public_html/inc/themes/mine/login.tpl");
        // one that is there already stays, and so does the old copy
        $this->assertSame('', file_get_contents("$this->site/include/themes/default/login.tpl"));
        $this->assertFileExists("$this->site/public_html/inc/themes/default/login.tpl");
    }

    public function testAThemeFolderThatIsALinkIsNotWrittenThrough(): void
    {
        $this->put('public_html/inc/themes/mine/login.tpl', 'login');
        mkdir("$this->dir/elsewhere");
        symlink("$this->dir/elsewhere", "$this->site/include/themes/mine");
        $this->install($this->answers(['move_old_files' => true]));
        $this->assertSame([], $this->entries("$this->dir/elsewhere"));
        $this->assertFileExists("$this->site/public_html/inc/themes/mine/login.tpl");
    }

    public function testNothingIsMovedIntoAFolderThatOthersCanWrite(): void
    {
        $this->put('public_html/inc/config/configv2.php', "<?php\n");
        $this->put('public_html/inc/themes/mine/login.tpl', 'login');
        $this->put('public_html/inc/themes/second/parts/top.tpl', 'top');
        mkdir("$this->site/include/themes/mine");
        mkdir("$this->site/include/themes/second");
        foreach (['config', 'themes/mine', 'themes/second'] as $open) {
            chmod("$this->site/include/$open", 0777);
        }
        $this->install($this->answers(['move_old_files' => true]));
        $this->assertSame(['configv2-default.php'], $this->entries("$this->site/include/config"), $this->out);
        $this->assertSame([], $this->entries("$this->site/include/themes/mine"));
        $this->assertSame([], $this->entries("$this->site/include/themes/second"));
        $this->assertFileExists("$this->site/public_html/inc/config/configv2.php");
        $this->assertStringContainsString('others can change', $this->out);
    }

    public function testSettingsReachedThroughALinkedFolderAreNotCalledACopy(): void
    {
        $this->writeSettingsFile('');
        symlink("$this->site/include/config", "$this->site/public_html/inc/config");
        $this->install($this->answers(['move_old_files' => true]));
        $this->assertStringNotContainsString('delete the first', $this->out);
        $this->assertStringContainsString('inc/config is a link', $this->out);
        $this->assertFileExists("$this->site/include/config/configv2.php");
    }

    // What may be run

    public static function openToOthers(): array
    {
        return [
            'the settings, by their group' => ['include/config/configv2.php', 0660],
            'the settings, by everyone' => ['include/config/configv2.php', 0646],
            'their folder' => ['include/config', 0775],
            'a folder above them' => ['include', 0775],
            'the root of the site' => ['', 0757],
            'the shipped defaults' => ['include/config/configv2-default.php', 0664],
        ];
    }

    #[DataProvider('openToOthers')]
    public function testNothingIsRunThatOthersCouldHaveChanged(string $path, int $mode): void
    {
        $this->writeSettingsFile("file_put_contents('$this->dir/ran', 'x');");
        chmod(rtrim("$this->site/$path", '/'), $mode);
        $this->assertSame(1, $this->check());
        $this->assertStringContainsString('was not read', $this->out);
        $this->assertStringContainsString('chmod go-w '.rtrim("$this->site/$path", '/'), $this->out);
        $this->assertFileDoesNotExist("$this->dir/ran");
    }

    public function testSettingsAreNotRunUntilTheUserOfPhpIsKnown(): void
    {
        $this->writeSettingsFile("file_put_contents('$this->dir/ran', 'x');");
        $this->assertSame(1, $this->command('--check'));
        $this->assertStringContainsString('--php-user=USER', $this->out);
        $this->assertFileDoesNotExist("$this->dir/ran");

        $this->assertSame(1, $this->command('--check', '--php-user=no-such-user-here'));
        $this->assertFileDoesNotExist("$this->dir/ran");
    }

    public static function newsThatOthersCanChange(): array
    {
        return ['the file' => [true, 0666, 0755], 'its folder' => [true, 0644, 0777], 'no file yet' => [false, 0, 0777]];
    }

    #[DataProvider('newsThatOthersCanChange')]
    public function testNewsThatOthersCanChangeStopTheInstall(bool $there, int $file, int $folder): void
    {
        mkdir("$this->site/include/news");
        if ($there) {
            $this->put('include/news/news.system.php', "<?php file_put_contents('$this->dir/ran', 'x');");
            chmod("$this->site/include/news/news.system.php", $file);
        }
        chmod("$this->site/include/news", $folder);
        $before = $this->snapshot();
        $this->assertSame(1, $this->install($this->answers()));
        $this->assertStringContainsString('others can change', $this->out);
        $this->assertSame($before, $this->snapshot());
        $this->assertFileDoesNotExist("$this->dir/ran");
    }

    public static function linkedWebRoots(): array
    {
        return ['into a folder that others can write' => [0777, false], 'into a folder of your own' => [0755, true]];
    }

    #[DataProvider('linkedWebRoots')]
    public function testALinkedWebRoot(int $mode, bool $read): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $far = "$this->dir/far";
        mkdir("$far/include/news", 0755, true);
        rename("$this->site/public_html", "$far/public_html");
        symlink("$far/public_html", "$this->site/public_html");
        file_put_contents("$far/include/news/news.system.php", "<?php file_put_contents('$this->dir/ran', 'x');");
        chmod($far, $mode);

        $this->assertSame(1, $this->check());
        $this->assertStringContainsString('public_html is a link', $this->out);
        // the pages would run the news beside the link's target
        $this->assertSame($read, file_exists("$this->dir/ran"), $this->out);
    }

    public function testALinkedWebRootWithinTheSiteWorks(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        rename("$this->site/public_html", "$this->site/htdocs");
        symlink('htdocs', "$this->site/public_html");
        $this->assertSame(0, $this->check(), $this->out);
    }

    public static function endings(): array
    {
        return [['die("stop");'], ['exit;'], ['exit(0);']];
    }

    #[DataProvider('endings')]
    public function testSettingsThatExitFailTheCheck(string $end): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        file_put_contents("$this->site/include/config/configv2.php", "$end\n", FILE_APPEND);
        $this->assertSame(1, $this->check(), $this->out);
        $this->assertStringContainsString('exit or die', $this->out);
        $this->assertStringContainsString('Problems found', $this->out);
    }

    public static function goodSettings(): array
    {
        return [
            'a function of their own' => ['function telaen_helper() { return 1; }'],
            'built on a default' => ['$config["languages"] = array_intersect_key($config["languages"], ["en_US" => 1]);'],
            'that print' => ['echo "hello"; ?>'.' '],
        ];
    }

    #[DataProvider('goodSettings')]
    public function testSettingsThatTheSiteRunsArePassed(string $line): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        file_put_contents("$this->site/include/config/configv2.php", "$line\n", FILE_APPEND);
        $this->assertSame(0, $this->check(), $this->out);
        $this->assertSame(0, $this->install($this->answers()), $this->out);
    }

    public function testAWarningFromPhpFpmDoesNotHideItsVersion(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $fpm = $this->fakeFpm();
        file_put_contents($fpm, str_replace("-v) ", "-v) echo 'PHP Warning:  Module \"mbstring\" is already loaded in Unknown on line 0'; ",
            file_get_contents($fpm)));
        $this->assertSame(0, $this->check("--php-fpm=$fpm"), $this->out);
        $this->assertStringContainsString('PHP-FPM 8.3.1', $this->out);
    }

    public static function programsAndFiles(): array
    {
        return [['--php-fpm'], ['--fpm-config']];
    }

    #[DataProvider('programsAndFiles')]
    public function testAPhpFpmThatOthersCanChangeIsNotRun(string $which): void
    {
        $fpm = $this->fakeFpm();
        file_put_contents($fpm, str_replace('case $1 in', "echo x >> '$this->dir/ran'\ncase \$1 in", file_get_contents($fpm)));
        touch("$this->dir/fpm.conf");
        chmod($which === '--php-fpm' ? $fpm : "$this->dir/fpm.conf", 0777);
        $this->assertSame(1, $this->check("--php-fpm=$fpm", "--fpm-config=$this->dir/fpm.conf"));
        $this->assertStringContainsString('others can change', $this->out);
        $this->assertFileDoesNotExist("$this->dir/ran");
    }

    public function testAPhpFpmFoundButOpenToOthersIsNotRun(): void
    {
        mkdir("$this->dir/sbin");
        rename($this->fakeFpm(), "$this->dir/sbin/php-fpm");
        chmod("$this->dir/sbin", 0777);
        $this->runWith('', ['--check', "--php-user=$this->me"], ['fpm_dirs' => ["$this->dir/sbin"]]);
        $this->assertStringContainsString('was not run', $this->out);
        $this->assertStringNotContainsString('PHP-FPM 8.3.1', $this->out);
    }

    public function testAComposerThatOthersCanChangeIsNotRun(): void
    {
        unlink("$this->site/vendor/autoload.php");
        file_put_contents("$this->dir/composer", "#!/bin/sh\ntouch '$this->dir/ran'\n");
        chmod("$this->dir/composer", 0777);
        $this->install($this->answers(['run_composer' => true]), system: ['composer' => ["$this->dir/composer"]]);
        $this->assertFileDoesNotExist("$this->dir/ran");
    }

    public function testASettingsFileThatAppearsMeanwhileIsNotReplaced(): void
    {
        $file = "$this->site/include/config/configv2.php";
        $value = new LateFile($file);
        try {
            $this->installer()->writeSettings($file, ['late' => $value]);
            $this->fail('the file that appeared was written over');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cannot put', $e->getMessage());
        }
        $this->assertSame('theirs', file_get_contents($file));
    }

    // The user PHP runs as

    public function testAnswersMustNameTheUserOfPhpWhenNoPoolDoes(): void
    {
        $answers = $this->answers();
        unset($answers['php_user']);
        $before = $this->snapshot();
        $this->assertSame(1, $this->install($answers));
        $this->assertStringContainsString('php_user is missing', $this->out);
        $this->assertSame($before, $this->snapshot());
    }

    public function testWhoeverInstallsIsNotOfferedAsTheUserOfPhp(): void
    {
        $this->assertSame(1, $this->ask([]));
        $this->assertStringNotContainsString("[$this->me]", $this->out);
    }

    public function testAPoolThatIsNotTelaensSaysNothingAboutIt(): void
    {
        $fpm = $this->fakeFpm(name: 'www', pool: ['user' => 'nobody', 'listen' => '/run/php/www.sock']);
        $answers = $this->answers(['php_fpm' => $fpm, 'web_server' => 'nginx']);
        $this->assertSame(0, $this->install($answers), $this->out);
        $this->assertStringContainsString('fastcgi_pass unix:/run/php/telaen.sock;', $this->out);
        $this->assertStringContainsString('listen = /run/php/telaen.sock', $this->out);
        $this->assertStringNotContainsString('unix:/run/php/www.sock', $this->out);

        $this->assertSame(1, $this->command('--check', "--php-fpm=$fpm"));
        $this->assertStringContainsString('--php-user=USER', $this->out);
        $this->assertStringNotContainsString('chown', $this->out);
    }

    public function testASocketThatAnotherPoolHasIsPointedOut(): void
    {
        $fpm = $this->fakeFpm(name: 'www', pool: ['user' => $this->me, 'listen' => '/run/php/www.sock']);
        $answers = $this->answers(['php_fpm' => $fpm, 'web_server' => 'nginx', 'fpm_socket' => '/run/php/www.sock']);
        $this->assertSame(0, $this->install($answers), $this->out);
        $this->assertStringContainsString('the pool [www] listens on /run/php/www.sock', $this->out);
    }

    public function testWhatWasTypedIsWhatIsChecked(): void
    {
        $fpm = $this->fakeFpm(pool: ['user' => 'nobody']);
        mkdir("$this->dir/sbin");
        rename($fpm, "$this->dir/sbin/php-fpm");
        $lines = [$this->me, "$this->dir/var/telaen", 'one', '127.0.0.1', 'pop3', '', '', '', 'no', 'mail', '', '', ''];
        $this->assertSame(0, $this->runWith(implode("\n", $lines)."\n", [], ['fpm_dirs' => ["$this->dir/sbin"]]), $this->out);
        $this->assertStringNotContainsString('chown', $this->out);
        $this->assertStringNotContainsString('chgrp', $this->out);
    }

    public function testASecondRunAsksWhoPhpIsBeforeItReadsTheSettings(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $this->assertSame(0, $this->ask([$this->me]), $this->out);
        $this->assertStringContainsString('User that PHP-FPM runs Telaen as', $this->out);
    }

    public function testADataFolderThatIsNotPhpsIsAProblem(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $this->assertSame(1, $this->command('--check', '--php-user=nobody'));
        $this->assertStringContainsString("$this->dir/var/telaen/ does not belong to nobody", $this->out);
    }

    public function testCodeThatPhpCanChangeIsWarnedAbout(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $this->assertStringNotContainsString('warning', $this->out);
        foreach (['public_html/index.php', 'vendor/autoload.php'] as $file) {
            chmod("$this->site/$file", 0666);
        }
        $this->command('--check', '--php-user=nobody');
        $this->assertStringContainsString("warning: PHP, as nobody, can change $this->site/public_html/index.php", $this->out);
        $this->assertStringContainsString("warning: PHP, as nobody, can change $this->site/vendor/autoload.php", $this->out);

        chmod($this->site, 0757);
        $this->command('--check', '--php-user=nobody');
        $this->assertStringContainsString("warning: PHP, as nobody, can change $this->site;", $this->out);
    }

    public function testATreeThatPhpCannotEnterGetsOneCommandThatGivesNoOneMoreToWrite(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        chmod($this->site, 0700);
        $this->command('--check', '--php-user=nobody');
        $group = self::id('-gn', 'nobody');
        $this->assertStringContainsString(
            "  sudo chmod -R g+rX,g-w,o-w $this->site && sudo chgrp -R -h $group $this->site\n", $this->out);
    }

    public function testEveryFileThatPhpRunsMustBeReadable(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $this->put('telaen/Deep/Down.php');
        $files = ['include/themes/default/login.tpl', 'telaen/Deep/Down.php', 'include/langs/de_DE.php'];
        foreach ($files as $file) {
            chmod("$this->site/$file", 0600);
            $this->command('--check', '--php-user=nobody');
            $this->assertMatchesRegularExpression('~^problem: PHP, as nobody, cannot read .*'
                .preg_quote("$this->site/$file", '~').'~m', $this->out);
            chmod("$this->site/$file", 0644);
        }
    }

    public function testCodeThatAGroupOrAnAclCanWriteIsWarnedAbout(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $this->put('vendor/a/b/c.php');
        chmod("$this->site/vendor/a/b/c.php", 0664);
        $this->assertSame(0, $this->check(), $this->out);
        $this->assertStringContainsString("warning: $this->site/vendor/a/b/c.php can be written by its group", $this->out);
        $this->assertStringContainsString("  sudo chmod -R g-w,o-w $this->site\n", $this->out);
    }

    public function testEveryFolderOfCodeThatCanBeWrittenIsNamed(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        foreach (range(1, 9) as $n) {
            $this->put("public_html/inc/themes/default/$n.png");
            chmod("$this->site/public_html/inc/themes/default/$n.png", 0664);
        }
        chmod("$this->site/vendor", 0775);
        $this->check();
        $this->assertStringContainsString("warning: $this->site/vendor can be written", $this->out);
        $this->assertMatchesRegularExpression('~^warning: .*/1\.png can be written.* and 8 more~m', $this->out);
    }

    public function testADataFolderInTheTreeStaysClosedWhenTheTreeIsOpenedToPhp(): void
    {
        $this->assertSame(0, $this->install($this->answers(['data_folder' => "$this->site/data"])), $this->out);
        chmod($this->site, 0700);
        $this->command('--check', '--php-user=nobody');
        $this->assertStringContainsString(" && sudo chmod -R go-rwx $this->site/data\n", $this->out);
        chmod($this->dir, 0700);
        $this->command('--check', '--php-user=nobody');
        $this->assertMatchesRegularExpression('~cannot enter .*, above the Telaen folder~', $this->out);
    }

    public function testWhatPhpCannotReadOutsideTheTreeGetsNoCommand(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        touch("$this->dir/elsewhere.php");
        chmod("$this->dir/elsewhere.php", 0600);
        mkdir("$this->site/telaen");
        symlink("$this->dir/elsewhere.php", "$this->site/telaen/Far.php");
        // the settings can be read as far as their own bits go, and not past their folder
        mkdir("$this->dir/closed", 0700);
        rename("$this->site/include/config/configv2.php", "$this->dir/closed/configv2.php");
        chmod("$this->dir/closed/configv2.php", 0644);
        symlink("$this->dir/closed/configv2.php", "$this->site/include/config/configv2.php");

        $this->command('--check', '--php-user=nobody');
        $this->assertStringContainsString("$this->site/telaen/Far.php leads outside the Telaen folder", $this->out);
        $this->assertStringContainsString("cannot read $this->site/include/config/configv2.php", $this->out);
        $this->assertStringNotContainsString('chgrp', $this->out);
    }

    public static function outsideTelaen(): array
    {
        return [
            'the folder of a file that is named' => ['shared', 0777],
            'a sticky folder' => ['shared', 01777],
            'a folder above Telaen' => ['', 0775],
        ];
    }

    #[DataProvider('outsideTelaen')]
    public function testNoCommandIsPrintedForAFolderOutsideTelaen(string $name, int $mode): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $folder = rtrim("$this->dir/$name", '/');
        is_dir($folder) || mkdir($folder);
        chmod($folder, $mode);
        touch("$folder/fpm.conf");
        chmod("$folder/fpm.conf", 0644);
        $this->assertSame(1, $this->check('--php-fpm='.$this->fakeFpm(), "--fpm-config=$folder/fpm.conf"));
        $this->assertStringContainsString("No command is given for $folder", $this->out);
        $this->assertDoesNotMatchRegularExpression('/^  .*(chmod|chown)/m', $this->out);
    }

    public function testNoCommandIsPrintedForAStickyFolderOfTelaen(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        chmod("$this->site/include", 01777);
        $this->assertSame(1, $this->check());
        $this->assertStringContainsString("No command is given for $this->site/include", $this->out);
        $this->assertDoesNotMatchRegularExpression("~^  .* $this->site/include$~m", $this->out);
    }

    public function testNoCommandIsPrintedForADataFolderThatCannotBeOne(): void
    {
        $this->writeSettingsFile("\$config['temporary_directory'] = '$this->dir/';");
        $this->assertSame(1, $this->check());
        $this->assertStringContainsString('holds Telaen', $this->out);
        $this->assertDoesNotMatchRegularExpression("~^  .*(chmod|chown).* $this->dir$~m", $this->out);
    }

    public function testALoopOfLinksEnds(): void
    {
        // each step makes the path longer, so that following it for long would not end well
        symlink('news/x', "$this->site/include/news");
        $this->assertSame(1, $this->install($this->answers()));
        $this->assertStringContainsString("others can change $this->site/include/news", $this->out);
        $this->assertFileDoesNotExist("$this->site/include/config/configv2.php");
    }

    // --reconfigure

    public function testReconfigureDoesNotGuessTheDataFolderOfSettingsItCannotRead(): void
    {
        $this->writeSettingsFile("\$config['temporary_directory'] = '/srv/users/';");
        chmod("$this->site/include/config/configv2.php", 0);
        $answers = $this->answers();
        unset($answers['data_folder']);
        $this->assertSame(1, $this->install($answers, '--reconfigure'));
        $this->assertStringContainsString('data folder is not known', $this->out);
        $this->assertFileDoesNotExist("$this->site/include/config/configv2.php.new");

        $this->install($this->answers(), '--reconfigure');
        $this->assertStringContainsString('could not be read', $this->out);
        $this->assertFileExists("$this->site/include/config/configv2.php.new");
    }

    public function testReconfigureNamesTheSettingsThatWouldBeLost(): void
    {
        $this->assertSame(0, $this->install($this->answers(['title' => 'Mine'])), $this->out);
        file_put_contents("$this->site/include/config/configv2.php",
            "\$config['mail_verify_certificate'] = false;\n\$config['idle_timeout'] = 90;\n", FILE_APPEND);
        $this->assertSame(0, $this->install($this->answers(), '--reconfigure'), $this->out);
        $this->assertMatchesRegularExpression('/does not have .*: mail_verify_certificate, idle_timeout$/m', $this->out);
    }

    public function testNoFolderIsMadeWhereOthersCanWrite(): void
    {
        $themes = "$this->site/include/themes";
        $this->put('public_html/inc/themes/mine/login.tpl', 'login');
        chmod($themes, 0777);
        // a folder made and removed again would still change this
        touch($themes, 1_000_000_000);
        $this->install($this->answers(['move_old_files' => true]));
        clearstatcache(true);
        $this->assertSame(1_000_000_000, filemtime($themes), $this->out);
        $this->assertStringContainsString('was not moved', $this->out);
    }

    public function testARefusedTemplateMoveLeavesNoFolder(): void
    {
        $this->put('public_html/inc/themes/mine/parts/top.tpl', 'top');
        chmod("$this->site/public_html/inc/themes/mine/parts/top.tpl", 0666);
        $this->install($this->answers(['move_old_files' => true]));
        $this->assertStringContainsString('was not moved', $this->out);
        $this->assertDirectoryDoesNotExist("$this->site/include/themes/mine");
    }

    // Composer

    public function testMissingLibraries(): void
    {
        file_put_contents("$this->site/composer.json", '{"require": {"php": ">=8.2", "a/b": "*"}}');
        $this->assertSame(1, $this->install($this->answers()));
        $this->assertStringContainsString('vendor/a/b', $this->out);
        $this->assertStringContainsString('composer install --no-dev', $this->out);
    }

    public function testComposerRunsWhenAskedTo(): void
    {
        unlink("$this->site/vendor/autoload.php");
        $composer = "$this->dir/composer";
        file_put_contents($composer, "#!/bin/sh\necho \"\$*\" > '$this->dir/asked'\ntouch '$this->site/vendor/autoload.php'\n");
        chmod($composer, 0755);

        $this->assertSame(1, $this->install($this->answers(), system: ['composer' => [$composer]]));
        $this->assertFileDoesNotExist("$this->dir/asked");

        unlink("$this->site/include/config/configv2.php");
        rmdir("$this->dir/var/telaen");
        $this->assertSame(0, $this->install($this->answers(['run_composer' => true]), system: ['composer' => [$composer]]), $this->out);
        $this->assertSame("install --no-dev --no-interaction --working-dir=$this->site\n", file_get_contents("$this->dir/asked"));
    }

    // Server configurations

    public static function webServers(): array
    {
        return [['apache'], ['nginx'], ['caddy']];
    }

    #[DataProvider('webServers')]
    public function testServerConfiguration(string $server): void
    {
        $this->assertSame(0, $this->command("--server=$server", '--host=mail.example.org',
            '--socket=/run/x.sock', '--cert=/etc/ssl/a.pem', '--key=/etc/ssl/k.pem'), $this->out);
        $this->assertStringContainsString("$this->site/public_html", $this->out);
        $this->assertStringContainsString('mail.example.org', $this->out);
        $this->assertStringContainsString('/run/x.sock', $this->out);
        if ($server !== 'caddy') {
            $this->assertStringContainsString('/etc/ssl/a.pem', $this->out);
            $this->assertStringContainsString('/etc/ssl/k.pem', $this->out);
        }
        foreach (['webmail.example.com', '/srv/telaen', '/path/', '/run/php/'] as $placeholder) {
            $this->assertStringNotContainsString($placeholder, $this->out);
        }
    }

    public function testPoolConfiguration(): void
    {
        $this->assertSame(0, $this->command('--server=fpm', "--php-user=$this->me", '--server-user=nobody',
            '--socket=/run/x.sock'), $this->out);
        $group = self::id('-gn', $this->me);
        foreach (["user = $this->me", "group = $group", 'listen = /run/x.sock', 'listen.owner = nobody',
            'listen.group = nobody'] as $line) {
            $this->assertMatchesRegularExpression('/^'.preg_quote($line, '/').'$/m', $this->out);
        }
    }

    public function testEveryServerConfigurationKeepsWhatWasNotGiven(): void
    {
        $this->assertSame(0, $this->command('--server=nginx'));
        $this->assertStringContainsString('webmail.example.com', $this->out);
        $this->assertStringContainsString('unix:/run/php/telaen.sock', $this->out);
    }

    public static function badServerOptions(): array
    {
        return [['--server=iis'], ['--host=a b'], ['--host=x;y'], ['--socket=x.sock'], ['--socket=/run/$x'],
            ['--cert=/etc/a.pem;'], ["--php-user=a\nb"], ['--server-user=a b']];
    }

    #[DataProvider('badServerOptions')]
    public function testAValueThatNoConfigurationCanHold(string $option): void
    {
        $options = str_starts_with($option, '--server=') ? [$option] : ['--server=fpm', $option];
        $this->assertNotSame(0, $this->command(...$options));
        $this->assertStringNotContainsString('pm = ondemand', $this->out);
    }

    public function testAPathThatNoConfigurationCanHold(): void
    {
        rename($this->site, "$this->dir/my site");
        $this->site = "$this->dir/my site";
        $this->assertSame(1, $this->command('--server=nginx'));
        $this->assertStringNotContainsString('server_name', $this->out);
    }

    public function testInstallPrintsTheConfigurationAskedFor(): void
    {
        $answers = $this->answers(['web_server' => 'nginx', 'host_name' => 'mail.example.org', 'server_user' => 'nobody']);
        $this->assertSame(0, $this->install($answers), $this->out);
        $this->assertStringContainsString('server_name mail.example.org;', $this->out);
        $this->assertStringContainsString("user = $this->me", $this->out);
        $this->assertStringContainsString('listen.owner = nobody', $this->out);
    }

    // PHP-FPM

    public function testPhpFpmIsAsked(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $fpm = $this->fakeFpm();
        $this->assertSame(0, $this->command('--check', "--php-fpm=$fpm"), $this->out);
        $this->assertStringContainsString('PHP-FPM 8.3.1', $this->out);
        $this->assertStringNotContainsString('warning', $this->out);
    }

    public function testWithoutPhpFpmTheOwnerIsTold(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $this->assertStringContainsString('session', $this->out);
        $this->assertStringContainsString('upload', $this->out);
    }

    public function testPhpFpmThatIsTooOld(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $this->assertSame(1, $this->command('--check', '--php-fpm='.$this->fakeFpm(version: '8.1.9')));
        $this->assertStringContainsString('8.1.9', $this->out);
    }

    public function testPhpFpmWithoutAnExtension(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $this->assertSame(1, $this->command('--check', '--php-fpm='.$this->fakeFpm(modules: "Core\nmbstring\nopenssl")));
        $this->assertStringContainsString('sqlite3', $this->out);
    }

    public function testThePoolSettingsCountBeforeThoseOfPhp(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $fpm = $this->fakeFpm(pool: ['php_admin_value[post_max_size]' => '4M']);
        $this->assertSame(0, $this->command('--check', "--php-fpm=$fpm"), $this->out);
        $this->assertStringContainsString('post_max_size', $this->out);
        $this->assertStringContainsString('shared folder', $this->out);
    }

    public function testValuesThatThePoolMayChangeAreNotJudgedWithoutIt(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $fpm = $this->fakeFpm();
        unlink("$this->dir/dump");
        $this->assertSame(0, $this->check("--php-fpm=$fpm"), $this->out);
        $this->assertStringContainsString('the settings of the pool were not read', $this->out);
        $this->assertStringContainsString('post_max_size 8M', $this->out);
        $this->assertStringNotContainsString('warning', $this->out);
    }

    public function testThePoolNamesTheUser(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        $fpm = $this->fakeFpm(pool: ['user' => 'nobody']);
        $this->assertSame(1, $this->command('--check', "--php-fpm=$fpm"));
        $this->assertStringContainsString('nobody', $this->out);
    }

    public function testThePoolIsAskedBeforeTheQuestions(): void
    {
        $answers = $this->answers(['php_fpm' => $this->fakeFpm(), 'web_server' => 'nginx']);
        unset($answers['php_user']);
        $this->assertSame(0, $this->install($answers), $this->out);
        $this->assertStringContainsString('fastcgi_pass unix:/run/php/fake.sock;', $this->out);
    }

    public function testOfSeveralPhpFpmTheOneWithThePoolIsAsked(): void
    {
        $this->assertSame(0, $this->install($this->answers()), $this->out);
        mkdir("$this->dir/sbin");
        rename($this->fakeFpm(version: '8.3.1'), "$this->dir/sbin/php-fpm8.3");
        $system = ['fpm_dirs' => ["$this->dir/sbin"]];
        foreach (['dump', 'info', 'modules'] as $file) {
            copy("$this->dir/$file", "$this->dir/sbin/$file");
        }
        // one that knows no pool, and must not be taken for the one of the site
        file_put_contents("$this->dir/sbin/php-fpm82",
            "#!/bin/sh\n[ \"\$1\" = -v ] && echo 'PHP 8.2.0 (fpm-fcgi)' && exit\nexit 78\n");
        chmod("$this->dir/sbin/php-fpm82", 0755);
        $this->assertSame(0, $this->runWith('', ['--check'], $system), $this->out);
        $this->assertStringContainsString('PHP-FPM 8.3.1', $this->out);

        copy("$this->dir/sbin/php-fpm82", "$this->dir/sbin/php-fpm8.3");
        $this->assertSame(0, $this->runWith('', ['--check', "--php-user=$this->me"], $system), $this->out);
        $this->assertStringContainsString('--php-fpm=PROGRAM', $this->out);
        $this->assertStringNotContainsString('PHP-FPM 8.', $this->out);
    }

    public function testAPathThatNoConfigurationCanHoldIsReportedAfterTheWork(): void
    {
        rename($this->site, "$this->dir/my site");
        $this->site = "$this->dir/my site";
        $this->assertSame(1, $this->install($this->answers(['web_server' => 'nginx'])));
        $this->assertStringContainsString('problem: a server configuration cannot hold', $this->out);
        $this->assertStringContainsString('Problems found', $this->out);
    }

    public function testPhpFpmMustBeNamedInFull(): void
    {
        $this->assertSame(1, $this->command('--check', '--php-fpm=php-fpm'));
        $this->assertStringContainsString('--php-fpm', $this->out);
    }

    // Helpers

    private static function makeStrictDir(): string
    {
        foreach ([sys_get_temp_dir(), getenv('HOME')] as $base) {
            $base = realpath((string) $base);
            for ($at = $base; $at !== false && !(fileperms($at) & 022); $at = dirname($at)) {
                if ($at === '/') {
                    $dir = "$base/tln_install_".bin2hex(random_bytes(6));
                    mkdir($dir, 0755);

                    return $dir;
                }
            }
        }
        self::markTestSkipped('no temporary folder that only its owner can write on the way to');
    }

    private static function id(string ...$args): string
    {
        return trim((string) shell_exec('id '.implode(' ', array_map('escapeshellarg', $args))));
    }

    private function installer(array $system = []): Installer
    {
        return new Installer($this->site, fopen('php://memory', 'r+'), fopen('php://memory', 'w+'),
            fopen('php://memory', 'w+'), $system + ['fpm_dirs' => [], 'composer' => [], 'tmp_dirs' => []]);
    }

    private function command(string ...$args): int
    {
        return $this->runWith('', $args, []);
    }

    private function check(string ...$args): int
    {
        return $this->command('--check', "--php-user=$this->me", ...$args);
    }

    private function runWith(string $input, array $args, array $system): int
    {
        [$in, $out, $err] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        fwrite($in, $input);
        rewind($in);
        $installer = new Installer($this->site, $in, $out, $err,
            $system + ['fpm_dirs' => [], 'composer' => [], 'tmp_dirs' => []]);
        clearstatcache(true);
        $status = $installer->run($args);
        clearstatcache(true);
        rewind($out);
        rewind($err);
        $this->out = stream_get_contents($out);
        $this->err = stream_get_contents($err);

        return $status;
    }

    private function answers(array $changed = []): array
    {
        return array_filter($changed + ['php_user' => $this->me, 'data_folder' => "$this->dir/var/telaen",
            'mail_server' => '127.0.0.1', 'mail_protocol' => 'pop3'], fn ($v) => $v !== null);
    }

    private function install(array $answers, string $option = '', array $system = []): int
    {
        return $this->runWith('', array_values(array_filter(['--answers='.$this->answersFile($answers), $option])), $system);
    }

    private function answersFile(array $answers): string
    {
        file_put_contents("$this->dir/answers.json", json_encode($answers));

        return "$this->dir/answers.json";
    }

    private function ask(array $lines): int
    {
        return $this->runWith(implode("\n", $lines)."\n", [], []);
    }

    private function written(string $name = 'configv2.php'): array
    {
        defined('I_AM_TELAEN') || define('I_AM_TELAEN', 'test');
        $this->assertFileExists("$this->site/include/config/$name", $this->out);
        $config = [];
        include "$this->site/include/config/$name";

        return $config;
    }

    private function writeSettingsFile(string $body): void
    {
        $file = "$this->site/include/config/configv2.php";
        file_put_contents($file, "<?php\n$body\n");
        chmod($file, 0640);
    }

    private function put(string $file, string $text = 'x'): void
    {
        $path = "$this->site/$file";
        is_dir(dirname($path)) || mkdir(dirname($path), 0755, true);
        file_put_contents($path, $text);
    }

    private function entries(string $dir): array
    {
        return array_values(array_diff(scandir($dir), ['.', '..']));
    }

    /** Every file, folder and link of the site and the data, with its mode and content */
    private function snapshot(): array
    {
        clearstatcache(true);
        $all = [];
        foreach (["$this->site", "$this->dir/var"] as $top) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($top, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($it as $path => $f) {
                $all[$path] = $f->isLink() ? 'link '.readlink($path)
                    : sprintf('%o ', fileperms($path)).($f->isFile() ? md5_file($path) : '');
            }
        }
        ksort($all);

        return $all;
    }

    private function startServer(string $protocol, string $security): int
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => '127.0.0.1'], $key), null, $key, 2);
        openssl_x509_export($cert, $pem);
        openssl_pkey_export($key, $private);
        file_put_contents("$this->dir/pem", $pem.$private);
        $this->server = proc_open([PHP_BINARY, __DIR__.'/smoke/tlssim.php', $protocol, $security, '1.3',
            "$this->dir/pem"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        return (int) fgets($pipes[1]);
    }

    /** A program that answers as php-fpm does */
    private function fakeFpm(string $version = '8.3.1', string $modules = "Core\nmbstring\nopenssl\nsqlite3",
        ?array $pool = null, string $name = 'telaen'): string
    {
        mkdir("$this->dir/sessions", 0700);
        $pool = ($pool ?? ['php_admin_value[session.save_path]' => "$this->dir/sessions",
            'php_admin_value[post_max_size]' => '25M', 'php_admin_value[upload_max_filesize]' => '20M'])
            + ['user' => $this->me, 'group' => self::id('-gn'),
                'listen' => '/run/php/fake.sock', 'listen.owner' => 'nobody', 'security.limit_extensions' => '.php'];
        $dump = "NOTICE: [global]\nNOTICE: \terror_log = /var/log/fpm.log\nNOTICE:  \nNOTICE: [$name]\n";
        foreach ($pool as $key => $value) {
            $dump .= "NOTICE: \t$key = $value\n";
        }
        $info = "session.save_path => no value => no value\npost_max_size => 8M => 8M\n"
            ."upload_max_filesize => 2M => 2M\nsession.gc_probability => 1 => 1\n";
        file_put_contents("$this->dir/dump", preg_replace('/^/m', '[02-Jan-2027 08:23:33] ', $dump));
        file_put_contents("$this->dir/info", $info);
        file_put_contents("$this->dir/modules", "[PHP Modules]\n$modules\n\n[Zend Modules]\n");
        $file = "$this->dir/php-fpm";
        file_put_contents($file, <<<SH
            #!/bin/sh
            case \$1 in
                -v) echo 'PHP $version (fpm-fcgi) (built: Jan  1 2027)' ;;
                -m) cat '$this->dir/modules' ;;
                -i) cat '$this->dir/info' ;;
                -tt) cat '$this->dir/dump' >&2 ;;
                *) exit 64 ;;
            esac
            SH);
        chmod($file, 0755);

        return $file;
    }
}

/** A value that, as the settings are read back, puts a file where they are going */
class LateFile
{
    private static ?self $last = null;

    public function __construct(private string $file)
    {
        self::$last = $this;
    }

    public static function __set_state(array $values): self
    {
        file_put_contents(self::$last->file, 'theirs');

        return self::$last;
    }
}
