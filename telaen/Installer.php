<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/

namespace Telaen;

require_once __DIR__.'/SetupCheck.php';
require_once __DIR__.'/SiteCheck.php';
require_once __DIR__.'/ImapConnection.php';

/**
 * The work of scripts/install.php. It uses nothing of Composer, nor of the
 * posix extension. It may run as root, so every answer, path and file that it
 * finds is untrusted, and it runs no file that someone else could have changed.
 */
final class Installer
{
    /** The pages of public_html */
    public const PAGES = ['addressbook.php', 'ajax.php', 'block_address.php', 'catch.php', 'download.php',
        'event.php', 'folders.php', 'index.php', 'logout.php', 'messages.php', 'newmsg.php', 'preferences.php',
        'printmsg.php', 'process.php', 'readmsg.php', 'search.php', 'show_body.php', 'upload.php'];

    /** What the server configurations serve besides pages */
    public const ASSET = '~^inc/(themes|vendor)/.+\.(css|js|png|svg|gif|jpe?g|webp|ico|woff2)$~D';

    private const TEMPLATES = ['apache' => 'apache.conf', 'nginx' => 'nginx.conf', 'caddy' => 'Caddyfile',
        'fpm' => 'fpm-pool.conf'];

    private const ANSWERS = ['allow_plaintext', 'data_folder', 'domains', 'fpm_config', 'fpm_socket', 'host_name',
        'language', 'mail_folder_prefix', 'mail_login', 'mail_port', 'mail_protocol', 'mail_security', 'mail_server',
        'mail_setup', 'mailer', 'move_old_files', 'php_fpm', 'php_group', 'php_user', 'run_composer', 'server_user',
        'smtp_auth', 'smtp_server', 'test_connection', 'title', 'web_server'];

    /** Options that answer a question */
    private const OPTION_ANSWERS = ['php_user' => 'php-user', 'fpm_socket' => 'socket', 'host_name' => 'host',
        'server_user' => 'server-user', 'php_fpm' => 'php-fpm', 'fpm_config' => 'fpm-config'];

    private const VALUE_OPTIONS = ['answers', 'server', 'verify', 'php-user', 'php-fpm', 'fpm-config', 'socket', 'host',
        'cert', 'key', 'server-user'];

    // systemd's PrivateTmp deletes what a service keeps there
    private const TMP_DIRS = ['/tmp', '/var/tmp'];

    private const FPM_DIRS = ['/usr/sbin', '/usr/local/sbin', '/opt/local/sbin', '/opt/homebrew/sbin',
        '/usr/local/opt/php/sbin', '/opt/homebrew/opt/php/sbin'];

    private const COMPOSER = ['/usr/local/bin/composer', '/usr/bin/composer', '/opt/local/bin/composer',
        '/opt/homebrew/bin/composer'];

    private const POST_MAX_SIZE = '25M';

    private const USAGE = <<<'TEXT'
        php scripts/install.php                  ask, then write
        php scripts/install.php --answers=FILE   the same without questions
        php scripts/install.php --reconfigure    write configv2.php.new beside the settings
        php scripts/install.php --check          change nothing; exit 1 on a problem
        php scripts/install.php --server=apache|nginx|caddy|fpm   print that configuration
        php scripts/install.php --verify=URL     ask a running site from outside; exit 1 on a problem
                                                 (it asks for the names of files in public_html here)

        With --server:  --host=NAME --socket=PATH --cert=FILE --key=FILE
                        --php-user=USER --server-user=USER
        With the rest:  --php-user=USER --php-fpm=PROGRAM --fpm-config=FILE --socket=PATH

        TEXT;

    private string $root;
    private string $web;
    private array $options = [];
    /** null when there is a terminal to ask */
    private ?array $answers = null;
    private array $me = [];
    /** What PHP-FPM said of itself; null if it could not be asked */
    private ?array $fpm = null;
    private bool $searchedFpm = false;
    /** The user PHP runs as, once asked */
    private ?array $php = null;
    private array $webServer = [];
    private int $problems = 0;
    private array $commands = [];

    /**
     * @param string $root The folder that holds public_html and include
     * @param resource $in
     * @param resource $out
     * @param resource $err
     * @param array $system Other places to look: fpm_dirs, composer, tmp_dirs
     */
    public function __construct(string $root, private $in, private $out, private $err, private array $system = [])
    {
        $this->root = realpath($root) ?: $root;
        $this->web = "$this->root/public_html";
    }

    /**
     * @param string[] $args The command line, without the program
     * @return int 0 all is well, 1 there is a problem, 2 the command line is wrong
     */
    public function run(array $args): int
    {
        try {
            $this->options = self::options($args);
            if (isset($this->options['help'])) {
                fwrite($this->out, self::USAGE);
                return 0;
            }
            if (isset($this->options['verify'])) {
                return $this->verify($this->options['verify']);
            }
            if (PHP_OS_FAMILY === 'Windows') {
                throw new \RuntimeException('on Windows, set Telaen up by hand');
            }
            if (isset($this->options['answers'])) {
                $this->answers = self::readAnswers($this->options['answers']);
            }
            if (isset($this->options['server'])) {
                return $this->printServer();
            }
            $this->me = self::currentUser();
            return isset($this->options['check']) ? $this->check() : $this->install();
        } catch (\InvalidArgumentException $e) {
            $this->say("error: {$e->getMessage()} (--help lists the options)");
            return 2;
        } catch (\RuntimeException $e) {
            $this->say("error: {$e->getMessage()}");
            $this->sayCommands();
            return 1;
        }
    }

    private function verify(string $url): int
    {
        (new SiteCheck($this->web, $this->problem(...), $this->warning(...), $this->say(...)))->run($url);
        $this->say($this->problems ? "Problems found: $this->problems." : 'No problems found.');

        return $this->problems ? 1 : 0;
    }

    private static function options(array $args): array
    {
        $options = [];
        foreach ($args as $arg) {
            [$name, $value] = explode('=', $arg, 2) + [1 => null];
            $name = str_starts_with($name, '--') ? substr($name, 2) : '';
            if (in_array($name, self::VALUE_OPTIONS, true) && $value !== null) {
                $options[$name] = $value;
            } elseif (in_array($name, ['check', 'reconfigure', 'help'], true) && $value === null) {
                $options[$name] = true;
            } else {
                throw new \InvalidArgumentException("unknown option $arg");
            }
        }
        return $options;
    }

    private static function readAnswers(string $file): array
    {
        $text = is_dir($file) ? false : @file_get_contents($file, false, null, 0, 65536);
        if ($text === false) {
            throw new \RuntimeException("cannot read $file");
        }
        if (!json_decode($text) instanceof \stdClass) {
            throw new \RuntimeException("$file is not a JSON object");
        }
        $answers = json_decode($text, true);
        foreach ($answers as $key => $value) {
            if (!in_array($key, self::ANSWERS, true)) {
                throw new \RuntimeException("$file: unknown key '$key'");
            }
            if ($key !== 'domains' && $value !== null && !is_scalar($value)) {
                throw new \RuntimeException("$file: $key must be a single value");
            }
        }
        return $answers;
    }

    private function install(): int
    {
        $this->findFpm();
        // nothing is run, or moved, before this is known
        $php = $this->askPhpUser();
        $this->offerComposer();
        $this->offerMoves();

        $config = "$this->root/include/config/configv2.php";
        $there = file_exists($config) || is_link($config);
        if ($there && !isset($this->options['reconfigure'])) {
            $this->say("$config exists and is left as it is; --reconfigure writes a new one beside it.");
            if ($this->answers !== null) {
                $this->askWebServer();
            }
        } else {
            $target = $there ? "$config.new" : $config;
            if (file_exists($target) || is_link($target)) {
                throw new \RuntimeException("$target is there already; move it away first");
            }
            $this->configure($target, $there ? $config : null);
            if ($there) {
                $this->say("Compare $target with $config, then rename it. The check below reads $config.");
            }
        }
        $this->showConfigurations($php);

        return $this->check();
    }

    /**
     * Ask everything, and only then write
     * @param string|null $current The settings that are to be replaced
     */
    private function configure(string $target, ?string $current): void
    {
        $php = $this->php;
        $defaults = $this->defaults();
        $old = $current === null ? null : $this->loadSettings();
        $data = $old['temporary_directory'] ?? null;
        $data = is_string($data) && !str_contains($data, 'ChangeMe') ? $data : null;
        $default = $data === null ? '/var/lib/telaen' : rtrim($data, '/');
        if ($current !== null && $old === null) {
            // a guess would leave the users' folders behind
            $default = null;
            if ($this->answers !== null && !isset($this->answers['data_folder'])) {
                throw new \RuntimeException("$current could not be read, so its data folder is not known; "
                    .'give data_folder, or run this as one who can read the settings');
            }
            $this->warning("$current could not be read; see that the data folder given is the one it names");
        }
        $folder = $this->askDataFolder($php, $default);
        [$mail, $first] = $this->askMail();
        $sending = $this->askSending($first);
        $chosen = $mail + [
            'webmail_title' => $this->ask('title', 'Title of the pages', $defaults['webmail_title'], function (string $t) {
                return preg_match('/^[^\x00-\x1F\x7F]{1,200}$/Du', $t) ? $t
                    : throw new \InvalidArgumentException('give one line of text');
            }),
            'default_language' => $this->ask('language', 'Language', $defaults['default_language'], function (string $t) use ($defaults) {
                return isset($defaults['languages'][$t]) && is_file("$this->root/include/langs/$t.php") ? $t
                    : throw new \InvalidArgumentException('there is no such language; en_US, de_DE and fr_FR are examples');
            }),
        ] + $sending;
        $this->askWebServer();

        $settings = ['temporary_directory' => rtrim(preg_replace('~/+~', '/', $folder), '/').'/',
            'redirects_are_relative' => true];
        foreach ($chosen as $key => $value) {
            if (!array_key_exists($key, $defaults) || $defaults[$key] !== $value) {
                $settings[$key] = $value;
            }
        }

        if ($open = $this->changeableByOthers(dirname($target), $php)) {
            throw new \RuntimeException("$target was not written: ".$this->refusal($open));
        }
        $new = $settings['temporary_directory'];
        if ($data !== null && !str_ends_with($data, '/')) {
            $this->warning("temporary_directory $data has no / at the end: move the user folders into $new; "
                ."they are beside it now, with names that begin '".basename($data)."'");
        } elseif ($data !== null && rtrim($data, '/') !== rtrim($new, '/')) {
            $this->warning("what Telaen keeps for its users stays in $data; move it to $new");
        }
        $lost = [];
        foreach ($old ?? [] as $key => $value) {
            if ($key !== 'systemNews' && !array_key_exists($key, $chosen) && !array_key_exists($key, $settings)
                && (!array_key_exists($key, $defaults) || $defaults[$key] !== $value)) {
                $lost[] = $key;
            }
        }
        if ($lost) {
            $this->warning("$target does not have these settings of $current, so copy what you still need: "
                .implode(', ', $lost));
        }
        $this->makeDataFolder(rtrim($new, '/'), $php);
        if (!$this->writeSettings($target, $settings, $php['gid'])) {
            $this->shareFile($target, $php);
        }
        $this->say("$target is written.");
    }

    /**
     * Write a settings file that is not there yet. It is never readable by more
     * than its owner and the group.
     * @return bool false if it could not be given to the group, and so stays closed to it
     */
    public function writeSettings(string $file, array $settings, ?int $gid = null): bool
    {
        if (file_exists($file) || is_link($file)) {
            throw new \RuntimeException("$file exists and is not written over");
        }
        $source = "<?php\n\n// Written by scripts/install.php: only what differs from configv2-default.php.\n"
            ."defined('I_AM_TELAEN') or die('Direct access not permitted');\n\n";
        foreach ($settings as $key => $value) {
            $source .= '$config['.var_export($key, true).'] = '.var_export($value, true).";\n";
        }

        $temp = dirname($file).'/.configv2.'.bin2hex(random_bytes(8));
        $mask = umask(0177);
        $handle = @fopen($temp, 'x');
        umask($mask);
        if (!$handle) {
            throw new \RuntimeException('cannot write in '.dirname($file));
        }
        try {
            $written = fwrite($handle, $source) === strlen($source);
            if (!fclose($handle) || !$written || self::readConfig($temp) !== $settings) {
                throw new \RuntimeException("$file did not read back as it was meant; nothing was changed");
            }
            $shared = $gid !== null && @lchgrp($temp, $gid) && chmod($temp, 0640);
            // link() fails where rename() would replace a file that appeared meanwhile
            if (!@link($temp, $file)) {
                throw new \RuntimeException("cannot put $file in place");
            }
        } finally {
            @unlink($temp);
        }
        return $shared;
    }

    private static function readConfig(string $file): array
    {
        // settings files refuse to run without it
        defined('I_AM_TELAEN') || define('I_AM_TELAEN', 'install.php');
        $read = static function (string $file): array {
            $config = [];
            include $file;
            return $config;
        };
        return $read($file);
    }

    /** Give a settings file to PHP's group, or say how */
    private function shareFile(string $file, array $php): void
    {
        if (@lchgrp($file, $php['gid']) && @chmod($file, 0640)) {
            return;
        }
        $sudo = $this->me['uid'] === 0 ? '' : 'sudo ';
        $this->commands[] = $sudo.'chgrp '.self::quote($php['group']).' '.self::quote($file);
        $this->commands[] = $sudo.'chmod 640 '.self::quote($file);
    }

    // Questions

    /**
     * One value, from an option, the answers file or the terminal
     * @param callable $read takes the text and gives the value, or throws InvalidArgumentException
     */
    private function ask(string $key, string $question, ?string $default, callable $read): mixed
    {
        $given = $this->options[self::OPTION_ANSWERS[$key] ?? ''] ?? null;
        if ($given === null && $this->answers !== null) {
            $given = $this->answers[$key] ?? $default;
            if ($given === null) {
                throw new \RuntimeException("answers: $key is missing");
            }
        }
        if ($given !== null) {
            try {
                return $read(is_bool($given) ? ($given ? 'yes' : 'no') : (string) $given);
            } catch (\InvalidArgumentException $e) {
                $from = $this->answers !== null ? 'answers: ' : '';
                throw new \RuntimeException("$from$key: {$e->getMessage()}");
            }
        }
        while (true) {
            fwrite($this->out, $question.((string) $default === '' ? '' : " [$default]").': ');
            $line = fgets($this->in);
            if ($line === false) {
                throw new \RuntimeException('there is no more input');
            }
            $text = trim($line) === '' ? $default : trim($line);
            if ($text !== null) {
                try {
                    return $read($text);
                } catch (\InvalidArgumentException $e) {
                    $this->say($e->getMessage());
                }
            }
        }
    }

    private function askYesNo(string $key, string $question, bool $default): bool
    {
        return $this->ask($key, "$question (yes/no)", $default ? 'yes' : 'no', self::choice(
            ['yes' => true, 'y' => true, 'no' => false, 'n' => false]
        ));
    }

    private static function choice(array $choices): callable
    {
        return function (string $text) use ($choices) {
            $text = strtolower($text);
            return array_key_exists($text, $choices) ? $choices[$text]
                : throw new \InvalidArgumentException('give one of: '.implode(', ', array_filter(array_keys($choices))));
        };
    }

    private function askPhpUser(): array
    {
        $pool = $this->fpm['settings'] ?? [];
        $default = $pool['user'] ?? null;
        // a guess would decide who gets the data folder, and whose files are not trusted
        if ($default === null && $this->answers !== null
            && !isset($this->options['php-user']) && !isset($this->answers['php_user'])) {
            throw new \RuntimeException('answers: php_user is missing, and no pool of Telaen was read to name '
                .'the user PHP-FPM runs as');
        }
        foreach (['telaen', 'www-data', 'apache', '_www'] as $name) {
            $default ??= self::user($name) !== null ? $name : null;
        }
        $php = $this->ask('php_user', 'User that PHP-FPM runs Telaen as', $default, function (string $name) {
            $user = self::user($name);
            if ($user === null) {
                throw new \InvalidArgumentException("there is no user '$name'");
            }
            return $user['uid'] !== 0 ? $user : throw new \InvalidArgumentException('PHP must not run as root');
        });

        $given = $this->answers['php_group'] ?? null;
        $group = $given ?? (($pool['user'] ?? null) === $php['name'] ? $pool['group'] ?? null : null);
        if ($group !== null && $group !== $php['group']) {
            $names = preg_split('/\s+/', self::id('-Gn', $php['name']) ?? '');
            $at = array_search($group, $names, true);
            if ($at !== false && count($names) === count($php['gids'])) {
                [$php['group'], $php['gid']] = [$group, $php['gids'][$at]];
            } elseif ($given !== null) {
                throw new \RuntimeException("answers: php_group: '$group' is not a group of {$php['name']}");
            } else {
                $this->note("the pool's group '$group' is not a group of {$php['name']}; {$php['group']} is used");
            }
        }
        return $this->php = $php;
    }

    private function askDataFolder(array $php, ?string $default): string
    {
        return $this->ask('data_folder', 'Data folder, for preferences, address books and local mail', $default,
            function (string $path) use ($php) {
                $refusal = $this->dataFolderRefusal($path);
                if ($refusal !== null) {
                    throw new \InvalidArgumentException("$path: $refusal");
                }
                clearstatcache(true);
                if (!is_dir($path)) {
                    $parent = dirname(rtrim($path, '/'));
                    if (!is_dir($parent)) {
                        throw new \InvalidArgumentException("the folder $parent does not exist; create it first");
                    }
                } elseif (fileowner($path) !== $php['uid'] && !self::isEmpty($path)) {
                    throw new \InvalidArgumentException("$path is not empty and is not {$php['name']}'s; give a new folder");
                }
                return $path;
            });
    }

    /** @return array The settings, and the first mail server */
    private function askMail(): array
    {
        $setup = $this->ask('mail_setup', 'One mail server for all addresses, or one for each domain (one/domain)',
            'one', self::choice(['one' => 'one', 'domain' => 'domain']));
        if ($setup === 'one') {
            $server = $this->askMailServer('mail_');
            $servers = [$server];
            $settings = ['mail_server_type' => 'ONE-FOR-ALL', 'default_mail_server' => $server['server'],
                'default_protocol' => $server['protocol'], 'default_port' => $server['port'],
                'default_security' => $server['security'], 'one_for_all_login_type' => $server['login_type'],
                'default_folder_prefix' => $server['folder_prefix']];
        } else {
            $servers = $this->askDomains();
            $settings = ['mail_server_type' => 'ONE-FOR-EACH', 'mail_servers' => $servers];
        }
        $this->testServers($servers);

        return [$settings, $servers[0]['server']];
    }

    private function askDomains(): array
    {
        $servers = [];
        if ($this->answers === null) {
            do {
                $domain = $this->askDomain($servers ? '' : null);
                if ($domain !== '') {
                    $servers[] = ['domain' => $domain] + $this->askMailServer('');
                }
            } while ($domain !== '');

            return $servers;
        }

        $all = $this->answers;
        $entries = $all['domains'] ?? null;
        if (!is_array($entries) || !$entries || !array_is_list($entries)) {
            throw new \RuntimeException('answers: domains must be a list of mail servers');
        }
        $known = ['domain', 'server', 'protocol', 'security', 'port', 'login', 'folder_prefix'];
        foreach ($entries as $entry) {
            if (!is_array($entry) || array_diff(array_keys($entry), $known) || array_filter($entry, 'is_array')) {
                throw new \RuntimeException('answers: domains: a mail server takes '.implode(', ', $known));
            }
            $this->answers = $entry + ['allow_plaintext' => $all['allow_plaintext'] ?? null];
            $servers[] = ['domain' => $this->askDomain(null)] + $this->askMailServer('');
        }
        $this->answers = $all;

        return $servers;
    }

    private function askDomain(?string $default): string
    {
        return $this->ask('domain', 'Mail domain'.($default === null ? '' : ' (empty when there are no more)'), $default,
            fn (string $t) => $t === '' && $default !== null ? '' : self::valid('host', $t));
    }

    private function askMailServer(string $prefix): array
    {
        $server = $this->ask("{$prefix}server", 'Mail server', null, fn (string $t) => self::valid('server', $t));
        $protocol = $this->ask("{$prefix}protocol", 'Protocol (imap/pop3)', 'imap',
            self::choice(['imap' => 'imap', 'pop3' => 'pop3']));
        $local = self::isThisMachine($server);
        while (true) {
            $security = $this->ask("{$prefix}security", 'Encryption (ssl/starttls/none)', $local ? 'none' : 'ssl',
                self::choice(['ssl' => 'ssl', 'starttls' => 'starttls', 'none' => '', '' => '']));
            if ($security !== '' || $local
                || $this->askYesNo('allow_plaintext', "Passwords would go to $server unencrypted. Go on", false)) {
                break;
            }
            if ($this->answers !== null) {
                throw new \RuntimeException("answers: allow_plaintext must be true to send passwords to $server unencrypted");
            }
        }
        $usual = ['imap' => ['993', '143'], 'pop3' => ['995', '110']][$protocol];
        $port = $this->ask("{$prefix}port", 'Port', $usual[$security === 'ssl' ? 0 : 1], fn (string $t) => self::valid('port', $t));
        $login = $this->ask("{$prefix}login", "Login name on the mail server: the full address, or the part before @ (address/user)",
            'address', function (string $t) {
                $t = ['address' => '%user%@%domain%', 'user' => '%user%'][$t] ?? $t;
                return str_contains($t, '%user%') && preg_match('/^[A-Za-z0-9%._@+\\\\-]+$/D', $t) ? $t
                    : throw new \InvalidArgumentException("give 'address', 'user' or a form with %user% in it");
            });
        $folders = (string) ($this->answers["{$prefix}folder_prefix"] ?? '');
        if (preg_match('/[\x00-\x1F\x7F"\\\\]/', $folders)) {
            throw new \RuntimeException("answers: {$prefix}folder_prefix is not a folder name");
        }
        return ['server' => $server, 'login_type' => $login, 'protocol' => $protocol, 'port' => $port,
            'folder_prefix' => $folders, 'security' => $security];
    }

    private function askSending(string $mailServer): array
    {
        $mailer = $this->ask('mailer', 'How mail is sent (smtp/sendmail/mail)', 'smtp',
            self::choice(['smtp' => 'smtp', 'sendmail' => 'sendmail', 'mail' => 'mail']));
        if ($mailer !== 'smtp') {
            return ['mailer_type' => $mailer];
        }
        $smtp = $this->ask('smtp_server', "SMTP server, as host:port; with ssl:// in front for TLS from the start",
            self::isThisMachine($mailServer) ? 'localhost' : "$mailServer:587", function (string $t) {
                foreach (explode(';', $t) as $one) {
                    self::valid('smtp', $one);
                    if (preg_match('/:(\d+)$/D', $one, $m)) {
                        self::valid('port', $m[1]);
                    }
                }
                return $t;
            });
        $here = self::isThisMachine(preg_replace('~^(ssl|tls)://|:\d+$~', '', explode(';', $smtp)[0]));

        return ['mailer_type' => $mailer, 'smtp_server' => $smtp,
            'use_password_for_smtp' => $this->askYesNo('smtp_auth', "Log in to the SMTP server with the user's password", !$here)];
    }

    private function askWebServer(): void
    {
        $name = $this->ask('web_server', 'Web server to print a configuration for (apache/nginx/caddy, empty for none)',
            '', self::choice(['apache' => 'apache', 'nginx' => 'nginx', 'caddy' => 'caddy', '' => '']));
        if ($name === '') {
            return;
        }
        // the socket of another pool would keep PHP-FPM from starting
        $pool = ($this->fpm['pool'] ?? null) === 'telaen' ? $this->fpm['settings'] : [];
        $listen = $pool['listen'] ?? '';
        $owner = $pool['listen.owner'] ?? null;
        $usual = ['apache' => ['www-data', 'apache', '_www'], 'nginx' => ['www-data', 'nginx', '_www'],
            'caddy' => ['caddy', 'www-data']][$name];
        foreach ($usual as $user) {
            $owner ??= self::user($user) !== null ? $user : null;
        }
        $this->webServer = [
            'name' => $name,
            'host' => $this->ask('host_name', 'Host name of the site', '',
                fn (string $t) => $t === '' ? '' : self::valid('host', $t)),
            'socket' => $this->ask('fpm_socket', 'Socket of the PHP-FPM pool',
                str_starts_with($listen, '/') ? $listen : '/run/php/telaen.sock', fn (string $t) => self::valid('path', $t)),
            'server-user' => $this->ask('server_user', 'User the web server runs as', $owner ?? $usual[0],
                fn (string $t) => self::valid('user', $t)),
        ];
        foreach ($this->fpm['pools'] ?? [] as $other => $settings) {
            if ($other !== 'telaen' && ($settings['listen'] ?? null) === $this->webServer['socket']) {
                $this->warning("the pool [$other] listens on {$this->webServer['socket']} already; PHP-FPM will not "
                    ."start with a second pool there, so remove it or give [telaen] another socket");
            }
        }
    }

    // The mail server

    private function testServers(array $servers): void
    {
        if (!$this->askYesNo('test_connection', 'Test the connection to the mail server now, without logging in',
            $this->answers === null)) {
            return;
        }
        $failed = false;
        foreach ($servers as $s) {
            $error = self::serverError($s['server'], $s['port'], $s['protocol'], $s['security']);
            if ($error === null) {
                $this->say("{$s['server']}:{$s['port']}: the mail server answers.");
            } else {
                $this->say("{$s['server']}:{$s['port']}: $error");
                $failed = true;
            }
        }
        if ($failed && ($this->answers !== null || !$this->askYesNo('write_anyway', 'Write these settings anyway', false))) {
            throw new \RuntimeException('the mail server could not be reached, so nothing was written');
        }
    }

    /** Connect as the settings say, without logging in. @return string|null What went wrong */
    private static function serverError(string $host, string $port, string $protocol, string $security): ?string
    {
        $warnings = [];
        set_error_handler(function (int $number, string $message) use (&$warnings) {
            $warnings[] = preg_replace('/\s+/', ' ', $message);
            return true;
        });
        try {
            $context = stream_context_create(['ssl' => ['peer_name' => trim($host, '[]'),
                'crypto_method' => ImapConnection::TLS_VERSIONS]]);
            $stream = stream_socket_client(($security === 'ssl' ? 'tls' : 'tcp')."://$host:$port", $errno, $error, 10,
                STREAM_CLIENT_CONNECT, $context);
            if (!$stream) {
                return implode(' ', $warnings) ?: $error;
            }
            stream_set_timeout($stream, 10);
            $greeting = (string) fgets($stream, 4096);
            if (!preg_match($protocol === 'imap' ? '/^\* (OK|PREAUTH)\b/i' : '/^\+OK/', $greeting)) {
                return "it does not greet as an $protocol server does";
            }
            if ($security === 'starttls') {
                fwrite($stream, $protocol === 'imap' ? "a1 STARTTLS\r\n" : "STLS\r\n");
                for ($i = 0; $i < 50; $i++) {
                    $reply = (string) fgets($stream, 4096);
                    if ($protocol === 'pop3' || stripos($reply, 'a1 ') === 0 || $reply === '') {
                        break;
                    }
                }
                if (!preg_match($protocol === 'imap' ? '/^a1 OK/i' : '/^\+OK/', $reply)) {
                    return 'the server does not do STARTTLS';
                }
                if (stream_socket_enable_crypto($stream, true, ImapConnection::TLS_VERSIONS) !== true) {
                    return implode(' ', $warnings) ?: 'STARTTLS failed';
                }
            }
            fwrite($stream, $protocol === 'imap' ? "a2 LOGOUT\r\n" : "QUIT\r\n");
            fclose($stream);

            return null;
        } finally {
            restore_error_handler();
        }
    }

    // The data folder

    /** @return string|null Why this cannot be the data folder of a new installation */
    public function dataFolderRefusal(string $path): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $path)) {
            return 'it has control characters';
        }
        if (!str_starts_with($path, '/')) {
            return 'give it as an absolute path';
        }
        if (str_contains($path, 'ChangeMe')) {
            return 'that is the placeholder';
        }
        $refusal = $this->placeRefusal($path);
        if ($refusal !== null) {
            return $refusal;
        }
        if (preg_match('~(^|/)\.\.?(/|$)~', $path)) {
            return 'write it without . and ..';
        }
        return file_exists($path) && !is_dir($path) ? 'it is not a folder' : null;
    }

    /** @return string|null What is wrong with where an absolute path leads */
    private function placeRefusal(string $path): ?string
    {
        clearstatcache(true);
        $real = self::resolve($path);
        if ($real === null) {
            return 'it goes through a link that leads nowhere';
        }
        if (self::within($real, $this->web)) {
            return 'it is inside the web root';
        }
        if (self::within($this->root, $real)) {
            return 'it holds Telaen itself';
        }
        foreach ($this->system['tmp_dirs'] ?? self::TMP_DIRS as $tmp) {
            if (self::within($real, self::resolve($tmp) ?? $tmp)) {
                return "it is under $tmp, where temporary files are deleted";
            }
        }
        return null;
    }

    /** Where a path leads, following links before '..' as the system does. It need not exist. */
    private static function resolve(string $path): ?string
    {
        $real = '/';
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                $real = dirname($real);
                continue;
            }
            $real = rtrim($real, '/')."/$part";
            if (is_link($real) && ($real = realpath($real)) === false) {
                return null;
            }
        }
        return $real;
    }

    /** By file, not by name: a file system may take two spellings for one folder */
    private static function within(string $path, string $folder): bool
    {
        $sought = @stat($folder);
        while ($sought) {
            $here = @stat($path);
            if ($here && $here['dev'] === $sought['dev'] && $here['ino'] === $sought['ino']) {
                return true;
            }
            if ($path === dirname($path)) {
                break;
            }
            $path = dirname($path);
        }
        return false;
    }

    private static function isEmpty(string $folder): bool
    {
        $entries = @scandir($folder);

        return $entries !== false && count($entries) === 2;
    }

    private function makeDataFolder(string $path, array $php): void
    {
        clearstatcache(true);
        $root = $this->me['uid'] === 0;
        $mine = $php['uid'] === $this->me['uid'];
        $safe = !$this->changeableByOthers(dirname($path), $php);
        if (is_dir($path)) {
            // a folder with files in it is the owner's to change
            if (($root || $mine) && $safe && !is_link($path) && self::isEmpty($path)
                && in_array(fileowner($path), [0, $this->me['uid'], $php['uid']], true)) {
                @chmod($path, 0700);
                if ($root) {
                    lchown($path, $php['uid']);
                    lchgrp($path, $php['gid']);
                }
            }
            return;
        }
        if ($mine || ($root && $safe)) {
            $mask = umask(077);
            $made = @mkdir($path, 0700);
            umask($mask);
            if ($made) {
                if ($root) {
                    lchown($path, $php['uid']);
                    lchgrp($path, $php['gid']);
                }
                return;
            }
        }
        $this->commands[] = 'sudo install -d -m 700 -o '.self::quote($php['name']).' -g '.self::quote($php['group'])
            .' '.self::quote($path);
    }

    // Who may do what

    private static function currentUser(): array
    {
        $uid = self::id('-u');
        if ($uid === null) {
            throw new \RuntimeException("cannot run 'id' to learn who you are");
        }
        return ['uid' => (int) $uid, 'name' => (string) self::id('-un')];
    }

    /** @return array|null name, uid, gid, group and gids of a user */
    private static function user(string $name): ?array
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/D', $name) || ($uid = self::id('-u', $name)) === null) {
            return null;
        }
        $gid = (int) self::id('-g', $name);

        return ['name' => $name, 'uid' => (int) $uid, 'gid' => $gid, 'group' => (string) self::id('-gn', $name),
            'gids' => self::ids(self::id('-G', $name))];
    }

    private static function id(string ...$args): ?string
    {
        $out = self::capture([is_executable('/usr/bin/id') ? '/usr/bin/id' : '/bin/id', ...$args]);

        return $out === null ? null : trim($out);
    }

    /** @return int[] */
    private static function ids(?string $list): array
    {
        return array_map('intval', preg_split('/\s+/', (string) $list, -1, PREG_SPLIT_NO_EMPTY));
    }

    /** The person who runs this: with sudo, who typed it */
    private function runner(): int
    {
        $sudo = (string) getenv('SUDO_UID');

        return $this->me['uid'] === 0 && ctype_digit($sudo) ? (int) $sudo : $this->me['uid'];
    }

    /** @return int[] Who may own what is run: never PHP's user, unless it runs this */
    private function trustedOwners(?array $php): array
    {
        // With sudo, who typed it has root's rights already
        $trusted = [0, $this->me['uid'], $this->runner()];

        return $php !== null && $php['uid'] !== 0 && $php['uid'] !== $this->me['uid']
            ? array_diff($trusted, [$php['uid']]) : $trusted;
    }

    /**
     * What stands in the way of running $path: the folders on the way to it, and
     * the file itself, that someone else could change. Each must belong to root
     * or to whoever runs this, and have no write permission for group or others.
     * Links are followed. It need not exist.
     * @return string[]
     */
    private function changeableByOthers(string $path, ?array $php = null): array
    {
        $trusted = $this->trustedOwners($php);
        $open = [];
        // Linux shows what an ACL lets someone write in the group bits
        $look = function (string $at) use ($trusted, &$open) {
            $stat = @stat($at);
            if (!$stat || !in_array($stat['uid'], $trusted, true) || $stat['mode'] & 022) {
                $open[$at] = true;
            }
        };
        clearstatcache(true);
        $parts = explode('/', str_starts_with($path, '/') ? $path : getcwd()."/$path");
        $at = '/';
        $links = 0;
        $look($at);
        while ($parts) {
            $part = array_shift($parts);
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                $at = dirname($at);
                continue;
            }
            $next = rtrim($at, '/')."/$part";
            if (is_link($next)) {
                $target = (string) readlink($next);
                if (++$links > 40) {
                    $open[$next] = true;
                    break;
                }
                $at = str_starts_with($target, '/') ? '/' : $at;
                $parts = [...explode('/', $target), ...$parts];
            } elseif (file_exists($next)) {
                $look($next);
                $at = $next;
            } else {
                break;
            }
        }
        return array_keys($open);
    }

    /**
     * Name what is open, and say what to do. Commands are only for what is
     * inside the Telaen folder: elsewhere they can break more than they mend.
     */
    private function refusal(array $open): string
    {
        $root = $this->me['uid'] === 0;
        $php = $this->php ?? self::user((string) $this->namedPhpUser());
        $trusted = $this->trustedOwners($php);
        // PHP's own files are not trusted when its user has typed sudo
        $typedByPhp = $root && $php !== null && $php['uid'] !== 0 && $this->runner() === $php['uid'];
        $owner = $root && $this->runner() !== 0 ? (string) getenv('SUDO_USER') : $this->me['name'];
        $elsewhere = [];
        $commands = [];
        foreach ($open as $path) {
            $stat = @stat($path);
            if (!$stat) {
                continue;
            }
            // a sticky folder is one that all share
            if (!self::within($path, $this->root) || $stat['mode'] & 01000) {
                $elsewhere[] = $path;
                continue;
            }
            if (!$typedByPhp && !in_array($stat['uid'], $trusted, true)) {
                $commands[] = ($root ? '' : 'sudo ').'chown '.self::quote($owner ?: 'root').' '.self::quote($path);
            }
            if ($stat['mode'] & 022) {
                $commands[] = ($root || $stat['uid'] === $this->me['uid'] ? '' : 'sudo ').'chmod go-w '.self::quote($path);
            }
        }

        $text = 'others can change '.implode(', ', $open);
        $tree = fileowner($this->root);
        if ($typedByPhp) {
            $text .= ". You typed sudo, and PHP runs as you, {$php['name']}: run this without sudo";
        } elseif (!in_array($tree, $trusted, true) && ($name = self::id('-un', (string) $tree)) !== null) {
            $text .= ". The Telaen folder belongs to $name, so first try this as $name: sudo -u $name php "
                .self::quote("$this->root/scripts/install.php").', with the same options';
        }
        if ($elsewhere) {
            $text .= '. No command is given for '.implode(', ', $elsewhere).', outside the Telaen folder or shared '
                .'by all: see that only root or you can write there, or move what is in it';
        }
        if ($commands) {
            $text .= '. See that it all holds only what you put there before you run the commands below';
            array_push($this->commands, ...$commands);
        }
        return $text;
    }

    /** Whether the permission bits let a user do this; 4 is read, 2 write, 1 enter */
    private static function can(array $user, string $path, int $wanted): bool
    {
        $real = realpath($path);
        if ($real === false) {
            return false;
        }
        while (true) {
            $stat = stat($real);
            if (!self::allows($user, $stat, $wanted)) {
                return false;
            }
            if ($real === '/') {
                return true;
            }
            $real = dirname($real);
            $wanted = 1;
        }
    }

    private static function allows(array $user, array $stat, int $wanted): bool
    {
        $bits = $stat['uid'] === $user['uid'] ? $stat['mode'] >> 6
            : (in_array($stat['gid'], [$user['gid'], ...$user['gids']], true) ? $stat['mode'] >> 3 : $stat['mode']);

        return ($bits & $wanted) === $wanted;
    }

    // What an earlier copy left in the web root

    /** @return array{string[], string[]} Files and links of public_html, by their path in it */
    private function webRootFiles(): array
    {
        clearstatcache(true);
        $files = $links = [];
        $folders = [''];
        while ($folders) {
            $folder = array_pop($folders);
            $entries = @scandir("$this->web/$folder");
            if ($entries === false) {
                $this->warning("public_html/$folder cannot be read, so it was not looked at");
                continue;
            }
            foreach (array_diff($entries, ['.', '..']) as $name) {
                $path = ltrim("$folder/$name", '/');
                if (is_link("$this->web/$path")) {
                    $links[] = $path;
                } elseif (is_dir("$this->web/$path")) {
                    $folders[] = $path;
                } else {
                    $files[] = $path;
                }
            }
        }
        sort($files);
        sort($links);

        return [$files, $links];
    }

    private function offerMoves(): void
    {
        $old = "$this->web/inc/config/configv2.php";
        $new = "$this->root/include/config/configv2.php";
        // through a linked folder both names can be one file
        if (is_link($old) || (file_exists($old) && realpath($old) !== realpath($new))) {
            if (is_link($new) || file_exists($new)) {
                $this->say("There are settings in $old and in $new. Telaen reads the second; delete the first.");
            } elseif ($this->askYesNo('move_old_files', "Move $old to include/config/", $this->answers === null)) {
                $this->moveSettings($old, $new);
            }
        }

        $templates = preg_grep('~^inc/themes/[A-Za-z0-9_][A-Za-z0-9_.-]*/.+\.tpl$~D', $this->webRootFiles()[0]);
        if ($templates && $this->askYesNo('move_old_files', 'Move the templates in public_html/inc/themes/ to include/themes/',
            $this->answers === null)) {
            foreach ($templates as $template) {
                $this->moveTemplate($template);
            }
        }
    }

    private function moveSettings(string $old, string $new): void
    {
        if (!$this->move($old, $new)) {
            return;
        }
        if (!@chmod($new, 0600)) {
            $this->warning("the mode of $new could not be changed");
        }
        $this->say("$old is moved to $new.");
        $this->shareFile($new, $this->php);
        if (str_contains((string) file_get_contents($new), 'inc/news/')) {
            $this->warning("$new names a file in inc/news/; change the path to ../include/news/");
        }
    }

    private function moveTemplate(string $template): void
    {
        $parts = explode('/', substr($template, strlen('inc/themes/')));
        $name = array_pop($parts);
        $folder = "$this->root/include/themes";
        // before any folder is made there; move() then judges the template
        if ($open = $this->changeableByOthers(implode('/', [$folder, ...$parts]), $this->php)) {
            $this->warning("public_html/$template was not moved: ".$this->refusal($open));
            return;
        }
        $made = [];
        $mask = umask(022);
        foreach ($parts as $part) {
            $folder .= "/$part";
            if (!is_dir($folder) && @mkdir($folder, 0755)) {
                array_unshift($made, $folder);
            }
        }
        umask($mask);
        if (is_link($folder) || !is_dir($folder)) {
            $this->warning("public_html/$template was not moved: $folder is not a folder of its own");
        } elseif ($this->move("$this->web/$template", "$folder/$name")) {
            @chmod("$folder/$name", 0644);
            $this->say("public_html/$template is moved to $folder/.");
            return;
        }
        array_map(fn ($empty) => @rmdir($empty), $made);
    }

    /** Move a file that no one else could have made, never over another */
    private function move(string $from, string $to): bool
    {
        clearstatcache(true);
        if (is_link($from) || !is_file($from)) {
            $why = 'it is not a plain file';
        } elseif ($open = [...$this->changeableByOthers($from, $this->php),
            ...$this->changeableByOthers(dirname($to), $this->php)]) {
            // in a folder of others, what is done to the moved file can be turned on any file
            $why = $this->refusal(array_values(array_unique($open)));
        } elseif (is_link($to) || file_exists($to)) {
            $why = "$to is there already";
        } elseif (!@link($from, $to)) {
            $why = "it cannot be moved to $to; move it by hand";
        } elseif (!@unlink($from)) {
            @unlink($to);
            $why = 'it cannot be removed from where it is; move it by hand';
        } else {
            return true;
        }
        $this->warning("$from was not moved: $why");

        return false;
    }

    // Composer

    /** @return string[] */
    private function missingLibraries(): array
    {
        clearstatcache(true);
        $missing = is_file("$this->root/vendor/autoload.php") ? [] : ['vendor/autoload.php'];
        $composer = json_decode((string) @file_get_contents("$this->root/composer.json"), true);
        foreach (array_keys($composer['require'] ?? []) as $package) {
            if (str_contains($package, '/') && !is_dir("$this->root/vendor/$package")) {
                $missing[] = "vendor/$package";
            }
        }
        return $missing;
    }

    private function offerComposer(): void
    {
        $programs = [];
        foreach (array_filter($this->system['composer'] ?? self::COMPOSER, 'is_executable') as $program) {
            if ($open = $this->changeableByOthers($program, $this->php)) {
                $this->note("$program was not run: ".$this->refusal($open));
            } else {
                $programs[] = $program;
            }
        }
        // not as root: Composer runs code of the packages it installs
        if (!$this->missingLibraries() || !$programs || $this->me['uid'] === 0
            || !$this->askYesNo('run_composer', "Libraries are missing. Run 'composer install --no-dev' now", false)) {
            return;
        }
        $process = proc_open([reset($programs), 'install', '--no-dev', '--no-interaction', "--working-dir=$this->root"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        stream_copy_to_stream($pipes[1], $this->out);
        fclose($pipes[1]);
        proc_close($process);
    }

    // PHP-FPM

    private function findFpm(): void
    {
        if ($this->searchedFpm) {
            return;
        }
        $this->searchedFpm = true;
        $named = $this->options['php-fpm'] ?? $this->answers['php_fpm'] ?? null;
        $config = $this->options['fpm-config'] ?? $this->answers['fpm_config'] ?? null;
        $socket = $this->options['socket'] ?? $this->answers['fpm_socket'] ?? null;
        $php = self::user((string) $this->namedPhpUser());
        if ($config !== null) {
            // php-fpm would look for a relative one beside itself, and it writes the log that this names
            $config = str_starts_with($config, '/') ? $config : getcwd()."/$config";
            if ($open = $this->changeableByOthers($config, $php)) {
                throw new \RuntimeException("--fpm-config: $config was not used: ".$this->refusal($open));
            }
        }
        $programs = [];
        if ($named !== null) {
            if (!str_starts_with($named, '/') || !is_file($named) || !is_executable($named)) {
                throw new \RuntimeException("--php-fpm: give the full path of the php-fpm program, not '$named'");
            }
            $programs[] = $named;
        } else {
            foreach ($this->system['fpm_dirs'] ?? self::FPM_DIRS as $dir) {
                foreach (glob("$dir/php-fpm*") ?: [] as $program) {
                    if (preg_match('~/php-fpm(\d+(\.\d+)?)?$~D', $program) && is_executable($program)) {
                        $programs[realpath($program)] = $program;
                    }
                }
            }
        }

        $found = [];
        foreach ($programs as $program) {
            if ($open = $this->changeableByOthers($program, $php)) {
                $why = "$program was not run: ".$this->refusal($open);
                if ($named !== null) {
                    throw new \RuntimeException("--php-fpm: $why");
                }
                $this->note($why);
            } elseif (preg_match('/^PHP (\d+\.\d+\.\d+)/m', (string) self::capture([$program, '-v']), $m)) {
                $dump = self::capture([$program, '-tt', ...($config === null ? [] : ['-y', $config])]);
                $found[] = ['program' => $program, 'version' => $m[1], 'pools' => self::pools((string) $dump)];
            } elseif ($named !== null) {
                throw new \RuntimeException("--php-fpm: $program does not answer as php-fpm does");
            }
        }
        if (count($found) > 1) {
            $ours = array_values(array_filter($found, fn ($f) => self::pool($f['pools'], $socket) !== null));
            if (count($ours) !== 1) {
                $this->note('several PHP-FPM programs are here ('.implode(', ', array_column($found, 'program'))
                    .'); name the one that runs Telaen with --php-fpm=PROGRAM');
                return;
            }
            $found = $ours;
        }
        if (!$found) {
            return;
        }

        ['program' => $program, 'version' => $version, 'pools' => $pools] = $found[0];
        $pool = self::pool($pools, $socket);
        $settings = $pool === null ? [] : $pools[$pool];
        preg_match_all('/^([\w.]+) => .*? => (.*)$/m', (string) self::capture([$program, '-i']), $lines);
        $ini = array_combine($lines[1], array_map(fn ($v) => $v === 'no value' ? '' : trim($v), $lines[2]));
        foreach ($settings as $key => $value) {
            if (preg_match('/^php(?:_admin)?_(?:value|flag)\[(.+)\]$/D', $key, $m)) {
                $ini[$m[1]] = $value;
            }
        }
        preg_match('/\[PHP Modules\](.*?)\[Zend Modules\]/s', (string) self::capture([$program, '-m']), $m);
        $this->fpm = ['version' => $version, 'ini' => $ini, 'pool' => $pool, 'settings' => $settings, 'pools' => $pools,
            'modules' => preg_split('/\s+/', strtolower($m[1] ?? ''), -1, PREG_SPLIT_NO_EMPTY)];
        $this->say("PHP-FPM $version ($program)".($pool === null ? '; no pool of Telaen was read from it' : ", pool [$pool]"));
    }

    /** The pools in what php-fpm -tt prints */
    private static function pools(string $dump): array
    {
        $pools = [];
        $name = null;
        foreach (explode("\n", $dump) as $line) {
            if (preg_match('/NOTICE:\s+\[([^\]\s]+)\]\s*$/', $line, $m)) {
                $name = $m[1] === 'global' ? null : $m[1];
            } elseif ($name !== null && preg_match('/NOTICE:\s+([A-Za-z_.]+(?:\[[^\]]*\])?) = (.*?)\s*$/', $line, $m)
                && $m[2] !== 'undefined') {
                $pools[$name][$m[1]] = $m[2];
            }
        }
        return $pools;
    }

    /** The pool of Telaen: by its socket, or by its name. Another says nothing about it. */
    private static function pool(array $pools, ?string $socket): ?string
    {
        foreach ($pools as $name => $settings) {
            if ($socket !== null && ($settings['listen'] ?? null) === $socket) {
                return $name;
            }
        }
        return isset($pools['telaen']) ? 'telaen' : null;
    }

    private static function capture(array $command): ?string
    {
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return proc_close($process) === 0 ? $out : null;
    }

    // Checks. They change nothing.

    private function check(): int
    {
        $this->findFpm();
        $php = $this->phpUser(true);
        $settings = $this->loadSettings(true);

        $this->say('PHP '.PHP_VERSION.' on the command line.');
        $include = "$this->root/include";
        $file = "$include/config/configv2.php";
        $closed = is_file($file) && !is_readable($file);
        foreach (SetupCheck::installation($include, "$this->root/vendor", $this->fpm ? [] : SetupCheck::EXTENSIONS) as $problem) {
            // it is there: it is not PHP that cannot read it, but you
            $this->problem($closed && str_starts_with($problem, $file)
                ? "you cannot read $file, so it was not checked; run this as root" : $problem);
        }
        foreach (array_diff($this->missingLibraries(), ['vendor/autoload.php']) as $library) {
            $this->problem("$this->root/$library is missing; run 'composer install --no-dev' in $this->root");
        }
        $this->checkWebRoot();
        $this->checkCode($php, $this->dataFolder($settings));
        if ($settings !== null) {
            $this->checkSettings($settings, $php);
        }
        $this->checkSettingsFile($php);
        $this->checkFpm($php);

        $this->sayCommands();
        $this->say($this->problems ? "Problems found: $this->problems." : 'No problems found.');

        return $this->problems ? 1 : 0;
    }

    private function defaults(): array
    {
        $file = "$this->root/include/config/configv2-default.php";
        if ($open = $this->unsafeToRun($file)) {
            throw new \RuntimeException("$file was not run: ".$this->refusal($open));
        }
        return $this->runSettings($file);
    }

    /** @return string[] What others can change of these files, and of the news that the first one runs */
    private function unsafeToRun(string ...$files): array
    {
        // from public_html, as PHP finds it: behind a link this is beside the link's target
        $files[] = "$this->web/../include/news/news.system.php";
        $open = [];
        foreach ($files as $file) {
            $open = [...$open, ...$this->changeableByOthers($file, $this->php ?? self::user((string) $this->namedPhpUser()))];
        }
        return array_values(array_unique($open));
    }

    /**
     * Run settings files as Telaen does, once each and in one scope, in a PHP of
     * their own: they may end it, or declare a function.
     */
    private function runSettings(string ...$files): array
    {
        $code = <<<'PHP'
            define('I_AM_TELAEN', 'install.php');
            chdir($argv[1]);
            $tln_load = static function (array $tln_files): array {
                $config = [];
                foreach ($tln_files as $tln_file) {
                    include_once $tln_file;
                }
                return $config;
            };
            ob_start();
            try {
                $tln_said = 'read '.base64_encode(serialize($tln_load(array_slice($argv, 3))));
            } catch (Throwable $e) {
                $tln_said = 'failed '.base64_encode(basename($e->getFile()).' line '.$e->getLine().': '.$e->getMessage());
            }
            while (ob_get_level()) {
                ob_end_clean();
            }
            echo "\n", $argv[2], ' ', $tln_said, "\n";
            PHP;
        // settings cannot know it, so cannot pass for the answer
        $mark = bin2hex(random_bytes(16));
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code, '--', $this->web, $mark, ...$files],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        $name = end($files);
        if (!preg_match("/^$mark (read|failed) (\S*)$/m", $out, $m)) {
            $fatal = preg_match('/Fatal error:.*$/m', $out, $e) ? $e[0] : 'it calls exit or die';
            throw new \RuntimeException("$name stops PHP before its end: $fatal");
        }
        if ($m[1] === 'failed') {
            throw new \RuntimeException("$name does not load: ".base64_decode($m[2]));
        }
        return unserialize(base64_decode($m[2]), ['allowed_classes' => false]);
    }

    /** @return array|null The settings as Telaen sees them, if they are there and safe to run */
    private function loadSettings(bool $report = false): ?array
    {
        $file = "$this->root/include/config/configv2.php";
        $default = "$this->root/include/config/configv2-default.php";
        clearstatcache(true);
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        // who PHP is decides who may have written them
        $php = self::user((string) $this->namedPhpUser());
        if ($php === null || $php['uid'] === 0) {
            $why = "$file was not read: name the user PHP runs as with --php-user=USER";
        } elseif ($open = $this->unsafeToRun($default, $file)) {
            $why = "$file was not read: ".$this->refusal($open);
        } else {
            try {
                return $this->runSettings($default, $file);
            } catch (\RuntimeException $e) {
                $why = $e->getMessage();
            }
        }
        if ($report) {
            $this->problem($why);
        }
        return null;
    }

    /** The data folder as a path from /, or null if none is set */
    private function dataFolder(?array $settings): ?string
    {
        $data = $settings['temporary_directory'] ?? null;
        if (!is_string($data) || $data === '' || str_contains($data, 'ChangeMe') || str_contains($data, "\0")) {
            return null;
        }
        return str_starts_with($data, '/') ? $data : "$this->web/$data";
    }

    /** The user PHP runs as, as far as anyone has said */
    private function namedPhpUser(): ?string
    {
        $name = $this->php['name'] ?? $this->options['php-user'] ?? $this->answers['php_user']
            ?? $this->fpm['settings']['user'] ?? null;

        return $name === null ? null : (string) $name;
    }

    private function phpUser(bool $report = false): ?array
    {
        // as it was asked, with the group chosen then
        if ($this->php !== null) {
            return $this->php;
        }
        $name = $this->namedPhpUser();
        $user = self::user((string) $name);
        if ($report) {
            if ($name === null) {
                $this->note('name the user PHP runs as with --php-user=USER to check what it may do');
            } elseif ($user === null) {
                $this->problem("there is no user '$name'");
            } elseif ($user['uid'] === 0) {
                $this->problem('PHP must not run as root');
            }
        }
        return $user;
    }

    private static function holdsSettings(string $name): bool
    {
        return preg_match('/^[.#_]*config(v2|\.security|\.languages|\.inc)?([.~# _-].*)?$/iD', $name)
            && preg_match('/\.(php|inc|bak|old|orig|save|new|txt|sw[a-p])|~$/i', $name)
            && !preg_match('/-default\.php|\.default/i', $name);
    }

    private function checkWebRoot(): void
    {
        // the pages name ../include, which is looked for beside what the link leads to
        $real = (string) realpath($this->web);
        if (is_link($this->web) && !(self::within(dirname($real), $this->root) && self::within($this->root, dirname($real)))) {
            $this->problem("public_html is a link to $real, and Telaen would look for include/ beside that; "
                .'make it a real folder');
        }
        [$files, $links] = $this->webRootFiles();
        $others = [];
        foreach ($files as $file) {
            if (self::holdsSettings(basename($file))) {
                $this->problem("public_html/$file holds settings, which a web server could hand out; delete or move it");
            } elseif (in_array($file, self::PAGES, true) || preg_match(self::ASSET, $file)) {
                continue;
            } elseif (preg_match('~^inc/themes/.+\.tpl$~D', $file)) {
                $this->warning("public_html/$file is a template; it belongs in include/themes/");
            } elseif (preg_match('~^inc/langs/~', $file)) {
                $this->warning("public_html/$file is not read; a language file of your own belongs in include/langs/");
            } elseif (preg_match('~^inc/news/~', $file)) {
                $this->warning("public_html/$file is not read; news belong in include/news/");
            } elseif (preg_match('~^[a-z_]+\.php$~D', $file)) {
                $this->warning("public_html/$file is not a page of Telaen, and would be run as a page");
            } else {
                $others[] = $file;
            }
        }
        foreach (array_slice($others, 0, 20) as $file) {
            $this->warning("public_html/$file is not a file of Telaen; the server configurations refuse it");
        }
        if (count($others) > 20) {
            $this->warning((count($others) - 20).' more such files are in public_html');
        }
        foreach ($links as $link) {
            if (self::holdsSettings(basename($link))) {
                $this->problem("public_html/$link holds settings, which a web server could hand out; delete it");
            } else {
                $this->warning("public_html/$link is a link; what it points to was not looked at");
            }
        }
    }

    /**
     * PHP must read all that it runs, and should be able to change none of it
     * @param string|null $data The data folder, which stays closed if it is in the tree
     */
    private function checkCode(?array $php, ?string $data): void
    {
        $runs = $php !== null && $php['uid'] !== 0;
        $ownPhp = $runs && $php['uid'] === $this->runner();
        if ($ownPhp) {
            $this->note("PHP runs as {$php['name']}, which is you, so a fault in it could change Telaen's own files");
        }
        $unread = [];
        $closeWriting = false;
        // '' is the root itself, where any of the others could be put aside
        foreach (['', 'public_html', 'include', 'telaen', 'vendor', 'scripts'] as $part) {
            $top = rtrim("$this->root/$part", '/');
            $paths = [$top];
            $changes = null;
            $writable = [];
            while ($paths) {
                $path = array_pop($paths);
                $stat = @stat($path);
                $name = basename($path);
                // the settings have a check of their own for who writes them, and PHP reads no copy of them
                $settings = $path === "$this->root/include/config/configv2.php";
                if (!$stat || (!$settings && $path !== $top && self::holdsSettings($name))) {
                    continue;
                }
                $folder = is_dir($path);
                // the group bits are also the mask of an ACL
                if (!$settings && $stat['mode'] & 022) {
                    $writable[] = $path;
                    $closeWriting = $closeWriting || !($stat['mode'] & 01000);
                }
                if ($runs && !$ownPhp && !$settings && $changes === null
                    && ($stat['uid'] === $php['uid'] || self::allows($php, $stat, 2))) {
                    $changes = $path;
                }
                // scripts/ is for whoever installs, and hidden files are not PHP's to run
                if ($runs && $part !== 'scripts' && ($path === $top || $name[0] !== '.')
                    && !self::allows($php, $stat, $folder ? 1 : 4)) {
                    $unread[] = $path;
                }
                // a link in $part is not followed, but $part itself may be one
                if ($part !== '' && $folder && (!is_link($path) || $path === $top)) {
                    foreach (array_diff(@scandir($path) ?: [], ['.', '..']) as $entry) {
                        $paths[] = "$path/$entry";
                    }
                }
            }
            if ($changes !== null) {
                $this->warning("PHP, as {$php['name']}, can change $changes; give Telaen's files to root, "
                    .'with no write permission for PHP');
            }
            if ($writable) {
                sort($writable);
                $more = count($writable) > 1 ? ', and '.(count($writable) - 1).' more there' : '';
                $this->warning("$writable[0] can be written by its group or by others (an ACL shows here too)$more");
            }
        }

        $sudo = $this->me['uid'] === 0 ? '' : 'sudo ';
        $tree = self::quote($this->root);
        $opened = false;
        if ($unread) {
            sort($unread);
            $more = count($unread) > 5 ? ' and '.(count($unread) - 5).' more' : '';
            $this->problem("PHP, as {$php['name']}, cannot read ".implode(', ', array_slice($unread, 0, 5)).$more);
            $outside = array_filter($unread, fn ($path) => !self::within((string) realpath($path), $this->root));
            foreach (array_slice($outside, 0, 5) as $path) {
                $this->note("$path leads outside the Telaen folder, so no command is given for it");
            }
            if (count($unread) > count($outside)) {
                // the writing is taken away before the group gets anything
                $command = "{$sudo}chmod -R g+rX,g-w,o-w $tree && {$sudo}chgrp -R -h ".self::quote($php['group'])." $tree";
                if ($data !== null && self::within($data, $this->root)) {
                    $command .= " && {$sudo}chmod -R go-rwx ".self::quote(rtrim($data, '/'));
                }
                $this->commands[] = $command;
                $opened = true;
            }
        }
        if ($closeWriting && !$opened) {
            $this->commands[] = "{$sudo}chmod -R g-w,o-w $tree";
        }

        // a folder above may shut PHP out, and is not ours to change
        for ($at = dirname($this->root); $runs; $at = dirname($at)) {
            $stat = @stat($at);
            if ($stat && !self::allows($php, $stat, 1)) {
                $this->problem("PHP, as {$php['name']}, cannot enter $at, above the Telaen folder; "
                    .'give it a way through, or move Telaen');
            }
            if ($at === dirname($at)) {
                break;
            }
        }
    }

    private function checkSettings(array $settings, ?array $php): void
    {
        $writable = $php === null ? null : fn (string $folder) => self::can($php, $folder, 3);
        foreach (SetupCheck::settings($settings, "$this->root/include", $this->web, $writable) as $problem) {
            $this->problem($problem);
        }

        $data = $this->dataFolder($settings);
        if ($data !== null) {
            if (!str_starts_with((string) $settings['temporary_directory'], '/')) {
                $this->warning('temporary_directory is relative to public_html; give it as an absolute path');
            }
            $refusal = $this->placeRefusal($data);
            if ($refusal !== null) {
                $this->problem("temporary_directory $data: $refusal");
            }
            if (is_dir($data)) {
                $folder = self::quote(rtrim($data, '/'));
                $sudo = fileowner($data) === $this->me['uid'] || $this->me['uid'] === 0 ? '' : 'sudo ';
                if (fileperms($data) & 077) {
                    $this->problem("others can get into temporary_directory $data; its mode must be 700");
                    // such a folder is to be replaced, not changed
                    if ($refusal === null) {
                        $this->commands[] = "{$sudo}chmod 700 $folder";
                    }
                }
                if ($php !== null && fileowner($data) !== $php['uid']) {
                    $this->problem("temporary_directory $data does not belong to {$php['name']}");
                    if ($refusal === null) {
                        $this->commands[] = "sudo chown {$php['name']} $folder";
                    }
                }
            }
        }

        $shipped = array_map('basename', glob("$this->root/include/themes/default/*.tpl") ?: []);
        foreach (array_keys(is_array($settings['themes'] ?? null) ? $settings['themes'] : []) as $theme) {
            $dir = "$this->root/include/themes/$theme";
            if (!is_file("$dir/login.tpl")) {
                $this->warning("the theme '$theme' is listed in \$config['themes'] but has no templates in include/themes/");
                continue;
            }
            $missing = array_filter($shipped, fn ($file) => !is_file("$dir/$file"));
            if ($missing) {
                $this->warning("the theme '$theme' has no ".implode(', ', $missing));
            }
        }
    }

    private function checkSettingsFile(?array $php): void
    {
        $file = "$this->root/include/config/configv2.php";
        clearstatcache(true);
        if (!is_file($file)) {
            return;
        }
        $stat = stat($file);
        $sudo = $stat['uid'] === $this->me['uid'] || $this->me['uid'] === 0 ? '' : 'sudo ';
        if ($stat['mode'] & 006) {
            $problem = "everyone on this machine can read or change $file, which may hold passwords";
            $stat['mode'] & 002 ? $this->problem($problem) : $this->warning($problem);
            $this->commands[] = "{$sudo}chmod o-rwx ".self::quote($file);
        }
        if ($php === null) {
            return;
        }
        // what is inside the tree is reported with the rest of it
        if (!self::can($php, $file, 4) && !self::within((string) realpath($file), $this->root)) {
            $this->problem("PHP, as {$php['name']}, cannot read $file");
        }
        if ($stat['uid'] === $php['uid'] || self::can($php, $file, 2) || self::can($php, dirname($file), 3)) {
            $admin = $php['uid'] === $this->runner();
            $problem = "PHP, as {$php['name']}, can change $file or its folder";
            $admin ? $this->note("$problem, because that is you") : $this->problem($problem);
        }
    }

    private function checkFpm(?array $php): void
    {
        $unseen = 'the session folder (session.save_path) and the upload limits (post_max_size, upload_max_filesize)';
        if ($this->fpm === null) {
            $this->note('PHP-FPM was not asked (--php-fpm=PROGRAM names it), so the command-line PHP was checked. '
                ."Check for yourself its version and extensions, $unseen.");
            return;
        }
        ['version' => $version, 'modules' => $modules, 'ini' => $ini, 'pool' => $pool, 'settings' => $settings] = $this->fpm;
        if (version_compare($version, '8.2.0', '<')) {
            $this->problem("PHP-FPM is PHP $version; Telaen needs 8.2 or later");
        }
        foreach (array_diff(SetupCheck::EXTENSIONS, $modules) as $extension) {
            $this->problem("PHP-FPM does not load the PHP extension $extension");
        }
        if ($pool === null) {
            $values = [];
            foreach (['session.save_path', 'post_max_size', 'upload_max_filesize'] as $name) {
                $values[] = "$name ".(($ini[$name] ?? '') === '' ? '(not set)' : $ini[$name]);
            }
            $this->note('the settings of the pool were not read (--fpm-config=FILE names the configuration, '
                .'--socket=PATH the pool). php.ini has '
                .implode(', ', $values).". Check what the pool makes of $unseen.");
            return;
        }

        // it may be given as "depth;mode;path"
        $sessions = rtrim((string) preg_replace('/^.*;/', '', $ini['session.save_path'] ?? ''), '/');
        if (in_array($sessions, ['', '/tmp', '/var/tmp', '/var/lib/php/session', '/var/lib/php/sessions'], true)) {
            $this->warning('PHP-FPM keeps sessions, which hold mail passwords, in a shared folder; set session.save_path in the pool');
        } elseif (!is_dir($sessions)) {
            $this->warning("the session folder $sessions is not there, or you cannot see it");
        } elseif (fileperms($sessions) & 077 || ($php !== null && fileowner($sessions) !== $php['uid'])) {
            $this->warning("the session folder $sessions must be mode 700 and belong to the user PHP runs as");
        }
        if (($ini['session.gc_probability'] ?? '') === '0') {
            $this->warning('PHP-FPM does not clean its session folder; set session.gc_probability in the pool');
        }
        $post = $ini['post_max_size'] ?? '';
        $upload = $ini['upload_max_filesize'] ?? '';
        if ($post !== '' && self::bytes($post) !== self::bytes(self::POST_MAX_SIZE)) {
            $this->warning("post_max_size of PHP-FPM is $post, and the server configurations allow "
                .self::POST_MAX_SIZE.'; keep the two the same');
        }
        if ($post !== '' && $upload !== '' && self::bytes($upload) > self::bytes($post)) {
            $this->warning("upload_max_filesize $upload is more than post_max_size $post");
        }
        if (($settings['security.limit_extensions'] ?? '.php') !== '.php') {
            $this->warning("security.limit_extensions of the pool [$pool] should be .php only");
        }
    }

    private static function bytes(string $size): int
    {
        return (int) $size << (['k' => 10, 'm' => 20, 'g' => 30][strtolower(substr($size, -1))] ?? 0);
    }

    // Server configurations

    private static function valid(string $kind, string $text): string
    {
        $label = '[A-Za-z0-9]([A-Za-z0-9_-]*[A-Za-z0-9])?';
        $host = "(\\[[0-9A-Fa-f:.]+\\]|$label(\\.$label)*)";
        [$pattern, $wanted] = [
            'host' => ["~^$label(\\.$label)*$~D", 'a host name'],
            'server' => ["~^$host$~D", 'a host name or an address'],
            'smtp' => ["~^((ssl|tls)://)?$host(:[0-9]{1,5})?$~D", 'host, host:port or ssl://host:port'],
            'port' => ['~^([1-9][0-9]{0,3}|[1-5][0-9]{4}|6[0-4][0-9]{3}|65[0-4][0-9]{2}|655[0-2][0-9]|6553[0-5])$~D',
                'a port number'],
            'path' => ['~^/[A-Za-z0-9_./+@-]+$~D', 'a full path of letters, digits and _ . + @ -'],
            'user' => ['~^[A-Za-z_][A-Za-z0-9_.-]*$~D', 'a user name'],
        ][$kind];

        return strlen($text) <= 1024 && preg_match($pattern, $text) ? $text
            : throw new \InvalidArgumentException("give $wanted");
    }

    private static function isThisMachine(string $host): bool
    {
        return in_array(strtolower($host), ['localhost', '[::1]'], true) || preg_match('/^127(\.\d+){3}$/D', $host);
    }

    /**
     * A template of scripts/webserver/ with the values given put in
     * @param array $values host, socket, cert, key, user, group, listen.owner, listen.group
     */
    private function serverText(string $name, array $values): string
    {
        $template = "$this->root/scripts/webserver/".self::TEMPLATES[$name];
        $text = @file_get_contents($template);
        if ($text === false) {
            throw new \RuntimeException("cannot read $template");
        }
        if ($name === 'fpm') {
            $text = preg_replace_callback('/^(user|group|listen\.owner|listen\.group) = .*$/m',
                fn ($m) => isset($values[$m[1]]) ? "$m[1] = {$values[$m[1]]}" : $m[0], $text);

            return isset($values['socket']) ? str_replace('/run/php/telaen.sock', $values['socket'], $text) : $text;
        }
        try {
            $root = self::valid('path', $this->root);
        } catch (\InvalidArgumentException) {
            throw new \RuntimeException("a server configuration cannot hold the path $this->root; "
                .'move Telaen to a path of letters, digits and _ . + @ -');
        }
        $replace = ['/srv/telaen' => $root];
        foreach (['host' => 'webmail.example.com', 'socket' => '/run/php/telaen.sock', 'cert' => '/path/fullchain.pem',
            'key' => '/path/privkey.pem'] as $key => $placeholder) {
            if (($values[$key] ?? '') !== '') {
                $replace[$placeholder] = $values[$key];
            }
        }
        return strtr($text, $replace);
    }

    /** The values of a pool for these two users */
    private static function poolValues(?string $php, ?string $server): array
    {
        $values = [];
        foreach (['user' => ['group', $php], 'listen.owner' => ['listen.group', $server]] as $key => [$group, $name]) {
            if ($name !== null) {
                $values[$key] = $name;
                $values[$group] = self::user($name)['group'] ?? $name;
            }
        }
        return $values;
    }

    private function printServer(): int
    {
        $name = $this->options['server'];
        if (!isset(self::TEMPLATES[$name])) {
            throw new \InvalidArgumentException('--server takes '.implode(', ', array_keys(self::TEMPLATES)));
        }
        $values = [];
        // option => its key in the answers, and what it may hold
        $options = ['host' => ['host_name', 'host'], 'socket' => ['fpm_socket', 'path'], 'cert' => [null, 'path'],
            'key' => [null, 'path'], 'php-user' => ['php_user', 'user'], 'server-user' => ['server_user', 'user']];
        foreach ($options as $option => [$answer, $kind]) {
            $value = (string) ($this->options[$option] ?? ($answer === null ? '' : $this->answers[$answer] ?? ''));
            if ($value !== '') {
                try {
                    $values[$option] = self::valid($kind, $value);
                } catch (\InvalidArgumentException $e) {
                    throw new \InvalidArgumentException("--$option: {$e->getMessage()}");
                }
            }
        }
        $values += self::poolValues($values['php-user'] ?? null, $values['server-user'] ?? null);
        if (isset($values['group'], $this->answers['php_group'])) {
            $values['group'] = self::valid('user', (string) $this->answers['php_group']);
        }
        fwrite($this->out, $this->serverText($name, $values));

        // not in the output, which may go straight into a file
        if ($name !== 'fpm') {
            fwrite($this->err, "The PHP-FPM pool that goes with it: --server=fpm\n");
        }
        if ($name === 'apache') {
            fwrite($this->err, "Apache needs 'Listen 443' too, if it does not have it.\n");
        }
        if ($name === 'caddy' && isset($values['cert'])) {
            fwrite($this->err, "Caddy gets its certificates by itself; --cert and --key are not used.\n");
        }
        return 0;
    }

    private function showConfigurations(?array $php): void
    {
        if (!$this->webServer) {
            $this->say('--server=apache|nginx|caddy|fpm prints the configuration of the web server and of PHP-FPM.');
            return;
        }
        $name = $this->webServer['name'];
        $values = $this->webServer + self::poolValues($php['name'] ?? null, $this->webServer['server-user']);
        if ($php !== null) {
            $values['group'] = $php['group'];
        }
        try {
            $texts = [$this->serverText($name, $values), $this->serverText('fpm', $values)];
        } catch (\RuntimeException $e) {
            // the settings are written by now, so the checks still have to run
            $this->problem($e->getMessage());
            return;
        }
        fwrite($this->out, "\n----- $name\n$texts[0]\n----- PHP-FPM pool\n$texts[1]-----\n\n");
        if ($name === 'apache') {
            $this->note("Apache needs 'Listen 443' too, if it does not have it");
        }
        if ($php !== null && !is_dir('/var/lib/telaen-sessions')) {
            $this->commands[] = 'sudo install -d -m 700 -o '.self::quote($php['name']).' -g '.self::quote($php['group'])
                .' /var/lib/telaen-sessions';
        }
    }

    // Output

    /** One line. File names and settings go through here, and must not drive the terminal. */
    private function say(string $line): void
    {
        $line = preg_replace('/\p{Cc}/u', '?', $line) ?? preg_replace('/[^\x20-\x7E]/', '?', $line);
        fwrite($this->out, "$line\n");
    }

    private function problem(string $text): void
    {
        $this->problems++;
        $this->say("problem: $text");
    }

    private function warning(string $text): void
    {
        $this->say("warning: $text");
    }

    private function note(string $text): void
    {
        $this->say("note: $text");
    }

    private function sayCommands(): void
    {
        if ($this->commands) {
            $this->say('To finish, run:');
            foreach (array_unique($this->commands) as $command) {
                $this->say("  $command");
            }
            $this->commands = [];
        }
    }

    private static function quote(string $text): string
    {
        return preg_match('~^[A-Za-z0-9_./@%+=:,-]+$~D', $text) ? $text : escapeshellarg($text);
    }
}
