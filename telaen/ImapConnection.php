<?php

/*
 * A fork made for Telaen, derived from and based on the Roundcube Webmail
 * IMAP client, which is based on the Iloha IMAP Library. Changed since
 * 2026-12: see public_html/docs/NOTICE.txt.
 *
 * Copyright (C) The Roundcube Dev Team
 * Copyright (C) Kolab Systems AG
 * Copyright (C) 2002 Ryo Chijiiwa <Ryo@IlohaMail.org>
 * Modifications Copyright (C) 2026 The Telaen Group
 *
 * Authors: Aleksander Machniak <alec@alec.pl>
 *          Ryo Chijiiwa <Ryo@IlohaMail.org>
 *
 * Licensed under the GNU General Public License, version 3 or (at your
 * option) any later version; see LICENSE-GPL3.txt. Unlike most of Telaen,
 * this file is not available under version 2.
 */

namespace Telaen;

/**
 * ImapConnection - one connection to an IMAP server
 *
 * Sends the commands ImapClient needs and reads the replies. Folder names are
 * as the server spells them (UTF7-IMAP).
 */
class ImapConnection
{
    public const TLS_VERSIONS = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

    public const ERROR_OK = 0;
    public const ERROR_NO = -1;
    public const ERROR_BAD = -2;
    public const ERROR_BYE = -3;
    public const ERROR_UNKNOWN = -4;
    public const ERROR_COMMAND = -5;
    public const ERROR_READONLY = -6;

    /** execute() returns only the status */
    public const STATUS_ONLY = 1;
    /** execute() learns the capabilities that come with the status */
    public const LEARN_CAPABILITIES = 2;
    /** execute() returns the text of the status line, not what came before it */
    public const STATUS_TEXT = 4;

    private const FLAGS = [
        'SEEN' => '\Seen',
        'DELETED' => '\Deleted',
        'ANSWERED' => '\Answered',
        'DRAFT' => '\Draft',
        'FLAGGED' => '\Flagged',
        'FORWARDED' => '$Forwarded',
    ];

    /** Best first */
    private const LOGIN_METHODS = ['DIGEST-MD5', 'CRAM-MD5', 'CRAM_MD5', 'PLAIN', 'LOGIN'];

    private string $error = '';
    private int $errorCode = self::ERROR_OK;
    private ?string $selectedFolder = null;
    /**
     * What the server said: LIST (folder => attributes), COPYUID and, about the
     * selected folder, EXISTS, UIDVALIDITY, PERMANENTFLAGS and READ-WRITE
     */
    private array $serverData = [];

    /** @var resource|false|null */
    private $socket;
    private array $options = [];
    private bool $loggedIn = false;
    private int $commandCount = 0;
    private ?string $responseCode = null;
    /** @var string[] */
    private array $capabilities = [];
    private bool $capabilitiesComplete = false;
    private bool $literalPlus = false;
    private bool $literalMinus = false;

    // Mail operations

    /** Does nothing if it is the current folder */
    public function select(string $folder): bool
    {
        if ($folder === '') {
            return false;
        }
        if ($this->selectedFolder === $folder) {
            return true;
        }
        $this->selectedFolder = null;
        [$status, $reply] = $this->execute('SELECT', [self::escape($folder)]);
        if ($status !== self::ERROR_OK) {
            return false;
        }
        unset($this->serverData['EXISTS'], $this->serverData['UIDVALIDITY'], $this->serverData['PERMANENTFLAGS'],
            $this->serverData['READ-WRITE']);
        foreach (explode("\r\n", $reply) as $line) {
            if (preg_match('/^\* OK \[/i', $line)) {
                $length = strcspn($line, ' ]', 6);
                $code = strtoupper(substr($line, 6, $length));
                $start = $length + 7;
                if ($code === 'UIDVALIDITY' && ($digits = strspn($line, '0123456789', $start))) {
                    $this->serverData[$code] = (int) substr($line, $start, $digits);
                } elseif ($code === 'PERMANENTFLAGS') {
                    $open = strpos($line, '(', $start);
                    $close = strrpos($line, ')');
                    if ($open && $close) {
                        $this->serverData[$code] = explode(' ', substr($line, $open + 1, $close - $open - 1));
                    }
                }
            } elseif (preg_match('/^\* ([0-9]+) EXISTS/i', $line, $m)) {
                $this->serverData['EXISTS'] = (int) $m[1];
            }
        }
        $this->serverData['READ-WRITE'] = $this->responseCode !== 'READ-ONLY';
        $this->selectedFolder = $folder;

        return true;
    }

    /** Makes select() ask the server even if it is the same folder again */
    public function forgetFolder(): void
    {
        $this->selectedFolder = null;
    }

    /** What the last select() found; 0 if the server did not say */
    public function uidValidity(): int
    {
        return $this->serverData['UIDVALIDITY'] ?? 0;
    }

    /** What the last select() found; 0 if not known */
    public function messageCount(): int
    {
        return $this->serverData['EXISTS'] ?? 0;
    }

    /** Whether the selected folder can be changed */
    public function writable(): bool
    {
        return !empty($this->serverData['READ-WRITE']);
    }

    /**
     * List the folders; folderAttributes() has their attributes
     * @param string[] $wanted RETURN options (RFC 5258), sent if the server knows them
     * @return array<string|null>|false
     */
    public function listFolders(string $reference, string $pattern, array $wanted = []): array|false
    {
        $arguments = [self::escape($reference), self::escape($pattern)];
        $return = [];
        if ($wanted && $this->capability('LIST-EXTENDED')) {
            $return = array_intersect($wanted, ['SUBSCRIBED', 'CHILDREN']);
            $wanted = array_diff($wanted, $return);
        }
        if ($wanted && $this->capability('LIST-STATUS')) {
            $return = array_merge($return, $wanted);
        }
        if ($return) {
            $arguments[] = 'RETURN ('.implode(' ', $return).')';
        }
        [$status, $reply] = $this->execute('LIST', $arguments);
        if ($status !== self::ERROR_OK) {
            return false;
        }

        $folders = [];
        $start = 0;
        $from = 0;
        $reply .= "\r\n";
        while (($end = strpos($reply, "\r\n", $from)) !== false) {
            // a literal follows, so the line goes on after it
            if (preg_match('/\{([0-9]+)\}\z/', substr($reply, $from, $end - $from), $m)) {
                // execute() trims line ends, also those of a literal that ends the reply
                $from = min($end + 2 + (int) $m[1], strlen($reply) - 2);
                continue;
            }
            $line = substr($reply, $start, $end - $start);
            $start = $from = $end + 2;
            if (!preg_match('/^\* LIST /i', $line, $m)) {
                continue;
            }
            $line = substr($line, strlen($m[0]));
            $given = $line;
            [$attributes, $delimiter, $folder] = self::takeTokens($line, 3);
            // unquoted "Nil" or "nil" names a folder here
            $atom = substr($given, -strlen($line) - 3, 3);
            if ($folder === null && $atom !== 'NIL' && !strcasecmp($atom, 'NIL')) {
                $folder = $atom;
            }
            // some servers end a name with the delimiter
            if ($delimiter) {
                $folder = rtrim($folder, $delimiter);
            }
            if (strlen($folder) === 5 && !strcasecmp($folder, 'INBOX')) {
                $folder = 'INBOX';
            }
            $folders[] = $folder;
            if (empty($this->serverData['LIST'][$folder])) {
                $this->serverData['LIST'][$folder] = $attributes;
            } elseif (!empty($attributes)) {
                $this->serverData['LIST'][$folder] = array_unique(array_merge(
                    $this->serverData['LIST'][$folder], $attributes));
            }
        }

        return $folders;
    }

    /**
     * @param string|null $folder Null if listFolders() returned that
     * @return string[] In lower case, from all the lists so far
     */
    public function folderAttributes(?string $folder): array
    {
        return array_map('strtolower', (array) ($this->serverData['LIST'][$folder] ?? []));
    }

    /**
     * Ask about a folder without selecting it
     * @param string[] $items UNSEEN, MESSAGES and so on
     * @return array<string, int>|false Item in capitals => number, without those the server did not answer;
     *                                  false if it said nothing about the folder
     */
    public function status(string $folder, array $items): array|false
    {
        $tag = $this->nextTag();
        if (!$this->writeCommand("$tag STATUS ".self::escape($folder).' ('.implode(' ', $items).')')) {
            $this->setError(self::ERROR_COMMAND, 'Failed to send STATUS command');

            return false;
        }
        $found = false;
        do {
            $line = $this->readLineWithLiterals();
            $numbers = self::statusNumbers($line, $folder);
            if ($numbers !== null) {
                $found = $numbers + ($found ?: []);
            }
        } while (!$this->endsReply($line, "$tag "));

        return $this->parseStatus($line, 'STATUS: ') === self::ERROR_OK ? $found : false;
    }

    public function createFolder(string $folder): bool
    {
        return $this->execute('CREATE', [self::escape($folder)], self::STATUS_ONLY) === self::ERROR_OK;
    }

    public function deleteFolder(string $folder): bool
    {
        // Cyrus ends the connection when the selected folder is deleted
        if ($this->selectedFolder === $folder) {
            if ($this->knownCapability('UNSELECT')) {
                $this->execute('UNSELECT', [], self::STATUS_ONLY);
            }
            $this->selectedFolder = null;
        }

        return $this->execute('DELETE', [self::escape($folder)], self::STATUS_ONLY) === self::ERROR_OK;
    }

    public function subscribe(string $folder): bool
    {
        return $this->execute('SUBSCRIBE', [self::escape($folder)], self::STATUS_ONLY) === self::ERROR_OK;
    }

    public function unsubscribe(string $folder): bool
    {
        return $this->execute('UNSUBSCRIBE', [self::escape($folder)], self::STATUS_ONLY) === self::ERROR_OK;
    }

    /**
     * @param int|string|int[] $uids
     * @param string[] $items What to ask for: FLAGS, BODY.PEEK[] and so on
     * @return array<int, array>|false Each with uid, size, flags, keywords, body and bodypart
     */
    public function fetch(string $folder, int|string|array $uids, array $items): array|false
    {
        if (!$this->select($folder)) {
            return false;
        }
        $uids = self::messageSet($uids);
        $tag = $this->nextTag();
        if (!$this->writeLine("$tag UID FETCH $uids (".implode(' ', $items).')')) {
            $this->setError(self::ERROR_COMMAND, 'Failed to send UID FETCH command');

            return false;
        }

        $found = [];
        $expunged = [];
        do {
            $line = $this->readLineWithLiterals();
            if ($line === '') {
                break;
            }
            // allowed during UID FETCH (RFC 3501, 7.4.1): later replies count from the new numbers
            if (preg_match('/^\* ([0-9]+) EXPUNGE/i', $line, $m)) {
                $gone = (int) $m[1];
                $renumbered = [];
                foreach ($found as $id => $message) {
                    if ($id === $gone) {
                        $expunged[] = $message;
                    } else {
                        $renumbered[$id > $gone ? $id - 1 : $id] = $message;
                    }
                }
                $found = $renumbered;
                continue;
            }
            if (!preg_match('/^\* ([0-9]+) FETCH/i', $line, $m)) {
                continue;
            }
            $id = (int) $m[1];
            // a second reply for a message may hold only its new flags
            $found[$id] ??= ['uid' => null, 'size' => null, 'flags' => [], 'keywords' => null, 'body' => null, 'bodypart' => []];
            $line = substr($line, strlen($m[0]) + 2);
            while (count($tokens = self::takeTokens($line, 2)) === 2) {
                [$name, $value] = $tokens;
                $name = strtoupper($name);
                if ($name === 'UID') {
                    $found[$id]['uid'] = (int) $value;
                } elseif ($name === 'RFC822.SIZE') {
                    $found[$id]['size'] = (int) $value;
                } elseif ($name === 'FLAGS') {
                    $found[$id]['flags'] = [];
                    $found[$id]['keywords'] = array_values(array_filter((array) $value, static fn ($flag) => !str_starts_with($flag, '\\')));
                    foreach ($value ? (array) $value : [] as $flag) {
                        $found[$id]['flags'][strtoupper(str_replace(['$', '\\'], '', $flag))] = true;
                    }
                } elseif ($name === 'RFC822') {
                    $found[$id]['body'] = $value;
                } elseif (stripos($name, 'BODY[') === 0) {
                    $part = str_replace(']', '', substr($name, 5));
                    if ($part === '') {
                        $found[$id]['body'] = $value;
                    } else {
                        $found[$id]['bodypart'][$part] = $value;
                    }
                }
            }
        } while (!$this->endsReply($line, "$tag "));

        return $this->parseStatus($line, 'FETCH: ') === self::ERROR_OK ? [...$expunged, ...array_values($found)] : false;
    }

    /**
     * @param int|string|int[] $uids
     */
    public function setFlag(string $folder, int|string|array $uids, string $flag, bool $on): bool
    {
        if (!$flag || !$this->selectWritable($folder)) {
            return false;
        }
        $flag = self::FLAGS[strtoupper($flag)] ?? $flag;
        // not allowed in a flag, and could start another command
        if (preg_match('/[\x00-\x20\x7f(){"*%]/', $flag)) {
            return false;
        }
        // all flags are allowed if the server sends no PERMANENTFLAGS
        $allowed = $this->serverData['PERMANENTFLAGS'] ?? [];
        if ($allowed && !in_array($flag, $allowed, true) && !in_array('\*', $allowed, true)) {
            return false;
        }

        return $this->execute('UID STORE', [self::messageSet($uids), ($on ? '+' : '-').'FLAGS.SILENT', "($flag)"],
            self::STATUS_ONLY) === self::ERROR_OK;
    }

    /**
     * @param int|string|int[] $uids
     */
    public function copy(int|string|array $uids, string $from, string $to): bool
    {
        unset($this->serverData['COPYUID']);

        return $this->select($from)
            && $this->execute('UID COPY', [self::messageSet($uids), self::escape($to)], self::STATUS_ONLY) === self::ERROR_OK;
    }

    /** Whether the server said which messages copy() made; it can only with UIDPLUS (RFC 4315) */
    public function copyConfirmed(): bool
    {
        return !empty($this->serverData['COPYUID']);
    }

    /**
     * Remove messages flagged as deleted
     * @param int[] $uids Only these, if the server is known to support that
     */
    public function expunge(string $folder, array $uids = []): bool
    {
        if (!$this->selectWritable($folder)) {
            return false;
        }
        unset($this->serverData['EXISTS']);
        $status = $uids && $this->knownCapability('UIDPLUS')
            ? $this->execute('UID EXPUNGE', [self::messageSet($uids)], self::STATUS_ONLY)
            : $this->execute('EXPUNGE', [], self::STATUS_ONLY);
        if ($status !== self::ERROR_OK) {
            return false;
        }
        $this->selectedFolder = null;

        return true;
    }

    /**
     * @param string[] $flags
     */
    public function append(string $folder, string $message, array $flags = []): bool
    {
        if ($folder === '') {
            return false;
        }
        $message = str_replace("\r", '', $message);
        $message = str_replace("\n", "\r\n", $message);
        $length = strlen($message);
        if (!$length) {
            return false;
        }
        $flags = implode(' ', array_map(static fn ($flag) => self::FLAGS[strtoupper($flag)] ?? $flag, $flags));
        $tag = $this->nextTag();
        $literal = '{'.$length.($this->literalPlus ? '+' : '').'}';
        if (!$this->writeLine("$tag APPEND ".self::escape($folder)." ($flags) $literal")) {
            $this->setError(self::ERROR_COMMAND, 'Failed to send APPEND command');

            return false;
        }
        if (!$this->literalPlus && $this->readContinuation()) {
            return false;
        }
        // in pieces, to save memory
        for ($offset = 0; $offset < $length; $offset += 512000) {
            if (!$this->write(substr($message, $offset, 512000))) {
                return false;
            }
        }
        if (!$this->writeLine('')) {
            return false;
        }
        do {
            $line = $this->readLine();
        } while (!$this->endsReply($line, "$tag "));

        return $this->parseStatus($line, 'APPEND: ') === self::ERROR_OK;
    }

    private function selectWritable(string $folder): bool
    {
        if (!$this->select($folder)) {
            return false;
        }
        if (!$this->writable()) {
            $this->setError(self::ERROR_READONLY, 'Mailbox is read-only');

            return false;
        }

        return true;
    }

    // Login and connection

    /**
     * Connect and log in
     * @param array $options port, timeout (seconds), ssl_mode ('ssl', 'tls' for STARTTLS or null), socket_options
     *                       (stream context) and disabled_caps (capabilities to ignore, in capitals)
     */
    public function connect(string $host, string $user, string $password, array $options): bool
    {
        $this->options = $options;
        $this->literalPlus = false;
        $this->literalMinus = false;
        $this->loggedIn = false;
        $this->selectedFolder = null;

        if (empty($host)) {
            $this->setError(self::ERROR_BAD, 'Empty host');

            return false;
        }
        if (empty($user)) {
            $this->setError(self::ERROR_NO, 'Empty user');

            return false;
        }
        if (empty($password)) {
            $this->setError(self::ERROR_NO, 'Empty password');

            return false;
        }
        if (!$this->openConnection($host)) {
            return false;
        }

        $offered = $this->capability('AUTH');
        $offered = is_array($offered) ? $offered : [];
        foreach (self::LOGIN_METHODS as $method) {
            if (in_array($method, $offered, true)) {
                break;
            }
        }
        // the LOGIN command needs fewer round trips than AUTHENTICATE LOGIN
        $byCommand = $method === 'LOGIN' && !$this->capability('LOGINDISABLED');
        // a server may tell more after the login
        $this->capabilitiesComplete = false;
        $status = $byCommand ? $this->login($user, $password)
            : $this->authenticate($user, $password, str_replace('_', '-', $method));
        if ($status !== self::ERROR_OK) {
            $this->close();

            return false;
        }
        $this->loggedIn = true;

        return true;
    }

    public function connected(): bool
    {
        return $this->socket && $this->loggedIn;
    }

    /** The last error; a command that succeeds does not clear it */
    public function error(): string
    {
        return $this->error;
    }

    /** One of ERROR_* */
    public function errorCode(): int
    {
        return $this->errorCode;
    }

    /** Log out and close the connection */
    public function close(): void
    {
        if ($this->loggedIn && $this->writeLine($this->nextTag().' LOGOUT')) {
            $this->readReply();
        }
        $this->closeSocket();
        $this->forgetCapabilities();
    }

    /**
     * Ask the server what it can do, if it has not said so
     * @return string[]|bool The values of NAME=value, else whether it has NAME
     */
    public function capability(string $name): array|bool
    {
        $known = $this->knownCapability($name);
        if ($known || $this->capabilitiesComplete) {
            return $known;
        }
        [$status, $reply] = $this->execute('CAPABILITY');
        if ($status === self::ERROR_OK) {
            $this->setCapabilities($reply);
        }
        $this->capabilitiesComplete = true;

        return $this->knownCapability($name);
    }

    /**
     * @return string[]|bool As capability(), but without asking
     */
    private function knownCapability(string $name): array|bool
    {
        $values = [];
        foreach ($this->capabilities as $capability) {
            $parts = explode('=', $capability);
            if ($parts[0] === $name && isset($parts[1])) {
                $values[] = $parts[1];
            }
        }

        return $values ?: in_array($name, $this->capabilities, true);
    }

    /**
     * @param bool $complete False if the server may have more, so that capability() asks
     */
    private function setCapabilities(string $list, bool $complete = false): void
    {
        $list = preg_replace('/^\* CAPABILITY /i', '', $list);
        $this->capabilities = array_diff(explode(' ', strtoupper($list)), $this->options['disabled_caps'] ?? []);
        $this->literalPlus = $this->literalPlus || in_array('LITERAL+', $this->capabilities, true);
        $this->literalMinus = $this->literalMinus || in_array('LITERAL-', $this->capabilities, true);
        if ($complete) {
            $this->capabilitiesComplete = true;
        }
    }

    /** The greeting and the answer to a login may hold the capabilities (RFC 3501, 7.1) */
    private function learnCapabilities(string $line): void
    {
        if (preg_match('/\[CAPABILITY ([^]]+)\]/i', $line, $m)) {
            $this->setCapabilities($m[1], true);
        }
    }

    private function forgetCapabilities(): void
    {
        $this->capabilities = [];
        $this->capabilitiesComplete = false;
    }

    private function openConnection(string $host): bool
    {
        $this->setError(self::ERROR_OK);
        $port = $this->options['port'] ?: 143;
        $security = $this->options['ssl_mode'];
        if ($security && $security !== 'tls') {
            $host = "$security://$host";
        }
        if ($this->options['timeout'] <= 0) {
            $this->options['timeout'] = max(0, (int) ini_get('default_socket_timeout'));
        }
        $timeout = $this->options['timeout'];
        $this->socket = stream_socket_client("$host:$port", $errno, $reason, $timeout, STREAM_CLIENT_CONNECT,
            stream_context_create($this->options['socket_options']));
        if (!$this->socket) {
            $this->setError(self::ERROR_BAD, sprintf('Could not connect to %s:%d: %s', $host, $port, $reason ?: 'Unknown reason'));

            return false;
        }
        if ($timeout > 0) {
            stream_set_timeout($this->socket, $timeout);
        }

        $line = trim(fgets($this->socket, 8192));
        if (!preg_match('/^\* (OK|PREAUTH)/i', $line)) {
            return $this->giveUp($line ? sprintf('Wrong startup greeting (%s:%d): %s', $host, $port, $line)
                : sprintf('Empty startup greeting (%s:%d)', $host, $port));
        }
        $this->learnCapabilities($line);

        return $security !== 'tls' || $this->startTls();
    }

    private function startTls(): bool
    {
        if (!$this->capability('STARTTLS')) {
            return $this->giveUp('STARTTLS is not supported by the server');
        }
        if ($this->execute('STARTTLS', [], self::STATUS_ONLY) !== self::ERROR_OK) {
            // a NO here would pass for a refused login
            return $this->giveUp($this->error);
        }
        // Anything already buffered was sent in the clear and would be read as if it came over TLS
        if (stream_get_meta_data($this->socket)['unread_bytes'] > 0) {
            return $this->giveUp('Unexpected data before TLS negotiation');
        }
        if (!stream_socket_enable_crypto($this->socket, true, self::TLS_VERSIONS)) {
            return $this->giveUp('Unable to negotiate TLS');
        }
        // what was said in the clear cannot be trusted
        $this->forgetCapabilities();

        return true;
    }

    private function giveUp(string $error): bool
    {
        $this->setError(self::ERROR_BAD, $error);
        $this->close();

        return false;
    }

    /** The LOGIN command */
    private function login(string $user, string $password): int
    {
        if ($this->capability('LOGINDISABLED')) {
            return $this->setError(self::ERROR_BAD, 'Login disabled by IMAP server');
        }
        [$status, $reply] = $this->execute('LOGIN', [self::escape($user, true), self::escape($password, true)],
            self::LEARN_CAPABILITIES);
        if (preg_match('/\* CAPABILITY (.+)/i', $reply, $m)) {
            $this->setCapabilities($m[1], true);
        }

        return $status;
    }

    /** The AUTHENTICATE command, with one of LOGIN_METHODS */
    private function authenticate(string $user, string $password, string $method): int
    {
        if ($method === 'DIGEST-MD5') {
            return $this->setError(self::ERROR_BYE, 'The Auth_SASL package is required for DIGEST-MD5 authentication');
        }
        $plain = base64_encode("\0$user\0$password");
        // RFC 4959: saves a round trip
        if ($method === 'PLAIN' && $this->capability('SASL-IR')) {
            [$status, $line] = $this->execute('AUTHENTICATE PLAIN', [$plain], self::STATUS_TEXT | self::LEARN_CAPABILITIES);
        } else {
            $this->writeLine($this->nextTag()." AUTHENTICATE $method");
            if ($status = $this->readContinuation($challenge)) {
                return $status;
            }
            if ($method === 'LOGIN') {
                $this->writeLine(base64_encode($user));
                if ($status = $this->readContinuation()) {
                    return $status;
                }
            }
            $this->writeLine(match ($method) {
                'CRAM-MD5' => self::cramMd5($user, $password, base64_decode($challenge)),
                'PLAIN' => $plain,
                'LOGIN' => base64_encode($password),
            });
            $line = $this->readReply();
            $status = $this->parseStatus($line);
        }
        if ($status !== self::ERROR_OK) {
            return $this->setError($status, "AUTHENTICATE $method: $line");
        }
        $this->learnCapabilities($line);

        return $status;
    }

    /** RFC 2195 */
    private static function cramMd5(string $user, string $password, string $challenge): string
    {
        return base64_encode($user.' '.hash_hmac('md5', $challenge, $password));
    }

    /** Whether the server has closed the connection, or cannot be asked in time */
    private function isClosed(): bool
    {
        if (!$this->socket) {
            return true;
        }
        $timeout = $this->options['timeout'];
        $start = microtime(true);
        // the PHP manual says that feof() can hang if the server has not closed the connection
        if (feof($this->socket) || ($timeout && microtime(true) - $start > $timeout)) {
            $this->closeSocket();

            return true;
        }

        return false;
    }

    private function closeSocket(): void
    {
        if ($this->socket) {
            fclose($this->socket);
            $this->socket = null;
            $this->commandCount = 0;
        }
    }

    private function setError(int $code, string $message = ''): int
    {
        $this->errorCode = $code;
        $this->error = $message;

        return $code;
    }

    // Reading and writing the protocol

    /**
     * Send a command and read the whole reply
     * @param string[] $arguments Sent as they are, see escape()
     * @param int $options STATUS_ONLY, LEARN_CAPABILITIES, STATUS_TEXT
     * @return int|array{int, string} Status (one of ERROR_*), and what came before the status line
     */
    public function execute(string $command, array $arguments = [], int $options = 0): int|array
    {
        $tag = $this->nextTag();
        $statusOnly = $options & self::STATUS_ONLY;
        if (!$this->writeCommand(implode(' ', [$tag, $command, ...$arguments]))) {
            preg_match('/^(UID )?[A-Z]+/', $command, $m);
            $this->setError(self::ERROR_COMMAND, "Failed to send $m[0] command");

            return $statusOnly ? self::ERROR_COMMAND : [self::ERROR_COMMAND, ''];
        }
        $reply = '';
        do {
            $line = $this->readLineWithLiterals();
            if (!$statusOnly) {
                $reply .= $line;
            }
        } while (!$this->endsReply($line, "$tag "));
        $status = $this->parseStatus($line, "$command: ");
        if ($options & self::LEARN_CAPABILITIES && $status === self::ERROR_OK) {
            $this->learnCapabilities($line);
        }
        if ($statusOnly) {
            return $status;
        }
        if ($line !== '' && $options & self::STATUS_TEXT) {
            return [$status, preg_replace("/^$tag (OK|NO|BAD|BYE|PREAUTH)?\\s*(\\[[a-z-]+\\])?\\s*/i", '', trim($line))];
        }

        // without the last line; after a lost connection that is '', and so is the result
        $reply = substr($reply, 0, -strlen($line));

        return [$status, rtrim($reply, "\r\n")];
    }

    private function nextTag(): string
    {
        return sprintf('A%04d', ++$this->commandCount);
    }

    /** Send a command, waiting for the server at each literal unless it supports LITERAL+ (RFC 7888) */
    private function writeCommand(string $command): int|false
    {
        if (!$this->socket) {
            return false;
        }
        $written = 0;
        $position = 0;
        $length = 0;
        while (preg_match('/\{([0-9]+)\}\r\n/', $command, $m, PREG_OFFSET_CAPTURE, $position + $length) === 1) {
            [$announced, $at] = $m[0];
            $length = (int) $m[1][0];
            $wait = !$this->literalPlus && !($this->literalMinus && $length <= 4096);
            $bytes = $this->write(substr($command, $position, $at - $position).($wait ? $announced : str_replace('}', '+}', $announced)));
            if ($bytes === false) {
                return false;
            }
            $written += $bytes;
            if ($wait && !str_starts_with($this->readLine(1000), '+')) {
                return false;
            }
            $position = $at + strlen($announced);
        }
        $bytes = $this->writeLine(substr($command, $position));

        return $bytes === false ? false : $written + $bytes;
    }

    private function writeLine(string $line): int|false
    {
        return $this->write("$line\r\n");
    }

    private function write(string $bytes): int|false
    {
        if (!$this->socket) {
            return false;
        }
        $written = fwrite($this->socket, $bytes);
        if ($written === false) {
            $this->closeSocket();
        }

        return $written;
    }

    /** The first line of the reply that is not untagged */
    private function readReply(): string
    {
        do {
            $line = trim($this->readLine());
        } while (str_starts_with($line, '*'));

        return $line;
    }

    /**
     * Wait until the server is ready for more
     * @param string|null $text What it said
     * @return int ERROR_OK if it is ready
     */
    private function readContinuation(?string &$text = null): int
    {
        $text = $this->readReply();
        if (!str_starts_with($text, '+')) {
            // a tagged OK has ended the command, so what we would send next is a command of its own
            $status = $this->parseStatus($text);

            return $status === self::ERROR_OK ? $this->setError(self::ERROR_BAD, "Not ready: $text") : $status;
        }
        $text = substr($text, 2);

        return self::ERROR_OK;
    }

    /**
     * @return string The line with the literals in it, '' if it was cut off
     */
    private function readLineWithLiterals(): string
    {
        $line = $this->readLine(4096);
        while (preg_match('/\{([0-9]+)\}\r\n$/', $line, $m)) {
            $data = $this->readBytes($m[1]);
            $rest = strlen($data) < $m[1] ? '' : $this->readLine(4096);
            if ($rest === '') {
                $this->closeSocket();

                return '';
            }
            // not $data.$rest, that needs room for one more copy of the message
            $line .= $data;
            $line .= $rest;
        }

        return $line;
    }

    /**
     * @param int $size How much to read at once
     * @return string The line with its line end, '' if it was cut off
     */
    private function readLine(int $size = 1024): string
    {
        $line = '';
        do {
            if ($this->isClosed()) {
                return '';
            }
            $piece = fgets($this->socket, $size);
            if ($piece === false) {
                $this->closeSocket();

                return '';
            }
            $line .= $piece;
        } while (!str_ends_with($piece, "\n"));

        return $line;
    }

    /**
     * @param int|float $length A float if the server announced more than an int can hold
     * @return string Shorter if the server stopped sending
     */
    private function readBytes(int|float $length): string
    {
        $data = '';
        $timeouts = 0;
        while (strlen($data) < $length && $timeouts < 2 && !$this->isClosed()) {
            $piece = (string) fread($this->socket, $length - strlen($data));
            $timeouts = $piece === '' ? $timeouts + 1 : 0;
            $data .= $piece;
        }

        return $data;
    }

    /** Whether this is the last line of a reply, or there is nothing more to read */
    private function endsReply(string $line, string $tag): bool
    {
        if (!$this->socket || str_starts_with($line, $tag)) {
            return true;
        }
        if (!preg_match('/^\* (BYE|BAD) /i', $line, $m)) {
            return false;
        }
        if (strtoupper($m[1]) === 'BYE') {
            $this->closeSocket();
        }

        return true;
    }

    // Parsing

    /**
     * Read the status line of a reply, and keep the error and the response code in it
     * @return int One of ERROR_*
     */
    private function parseStatus(string $line, string $errorPrefix = ''): int
    {
        if ($line === '' && $this->isClosed()) {
            return $this->setError(self::ERROR_UNKNOWN, $errorPrefix.'Connection error');
        }
        if (!preg_match('/^[a-z0-9*]+ (OK|NO|BAD|BYE)(.*)$/i', trim($line), $m)) {
            return self::ERROR_UNKNOWN;
        }
        $this->errorCode = match (strtoupper($m[1])) {
            'OK' => self::ERROR_OK,
            'NO' => self::ERROR_NO,
            'BAD' => self::ERROR_BAD,
            'BYE' => self::ERROR_BYE,
        };
        if ($this->errorCode === self::ERROR_BYE) {
            $this->closeSocket();
        }
        $text = trim($m[2]);
        if ($text) {
            $this->responseCode = null;
            if (preg_match('/^\[([a-z-]+)\]/i', $text, $m)) {
                $this->responseCode = strtoupper($m[1]);
                $text = trim(substr($text, strlen($m[0])));
            } elseif (preg_match('/^\[COPYUID [0-9]+ ([0-9,:]+) ([0-9,:]+)\]/i', $text, $m)) {
                $this->serverData['COPYUID'] = [$m[1], $m[2]];
            }
            if ($this->errorCode !== self::ERROR_OK) {
                $this->error = $errorPrefix.$text;
            }
        }

        return $this->errorCode;
    }

    /**
     * @return array<string, int>|null Null if the line is not a whole STATUS reply about this folder
     */
    private static function statusNumbers(string $line, string $folder): ?array
    {
        if (!preg_match('/^\* STATUS (.+) \(([^()]*)\)\s*$/is', $line, $m)) {
            return null;
        }
        [, $name, $list] = $m;
        if (preg_match('/^\{([0-9]+)\}\r\n/', $name, $m)) {
            $name = substr($name, strlen($m[0]));
            if (strlen($name) !== (int) $m[1]) {
                return null;
            }
        } elseif (preg_match('/^"((?:[^"\\\\]|\\\\.)*+)"$/D', $name, $m)) {
            $name = preg_replace('/\\\\(.)/', '$1', $m[1]);
        }
        if ($name !== $folder && (strcasecmp($name, 'INBOX') || strcasecmp($folder, 'INBOX'))) {
            return null;
        }
        $numbers = [];
        foreach (array_chunk(explode(' ', $list), 2) as $pair) {
            // too many digits for an int make a float
            if (preg_match('/^[0-9]+$/D', $pair[1] ?? '') && is_int($pair[1] + 0)) {
                $numbers[strtoupper($pair[0])] = (int) $pair[1];
            }
        }

        return $numbers;
    }

    /**
     * Take tokens off the start of a reply; a list in parentheses is an array, NIL is null
     * @param int $count 0 takes all, up to the end of the list
     * @return array<string|array|null>
     */
    private static function takeTokens(string &$text, int $count = 0): array
    {
        $tokens = [];
        while (!$count || count($tokens) < $count) {
            $text = ltrim($text, "\x00..\x20\x7F");
            if ($text === '') {
                break;
            }
            switch ($text[0]) {
                case '{':
                    // the last CRLF may be missing, execute() removes it from the end of a reply
                    if (!preg_match('/^\{([0-9]+)\}(\r\n|\z)/', $text, $m)) {
                        $text = '';
                        break;
                    }
                    $length = (int) $m[1];
                    $text = substr($text, strlen($m[0]));
                    $tokens[] = substr($text, 0, $length);
                    $text = substr($text, $length);
                    break;
                case '"':
                    $length = strlen($text);
                    for ($end = 1; $end < $length; $end++) {
                        if ($text[$end] === '"') {
                            break;
                        }
                        if ($text[$end] === '\\' && ($text[$end + 1] === '"' || $text[$end + 1] === '\\')) {
                            $end++;
                        }
                    }
                    $tokens[] = stripslashes(substr($text, 1, $end - 1));
                    $text = substr($text, $end + 1);
                    break;
                case '(':
                    $text = substr($text, 1);
                    $tokens[] = self::takeTokens($text);
                    break;
                case ')':
                    $text = substr($text, 1);

                    return $tokens;
                default:
                    // [ and ] can be part of a name, as in BODY[]
                    if (preg_match('/^[^\x00-\x20\x29\x7F]+/', $text, $m)) {
                        $tokens[] = strcasecmp($m[0], 'NIL') ? $m[0] : null;
                        $text = substr($text, strlen($m[0]));
                    }
            }
        }

        return $tokens;
    }

    /**
     * @param int|string|int[] $messages
     * @return string As IMAP writes it (1:3,7), or INVALID if there is anything else in it
     */
    public static function messageSet(int|string|array $messages): string
    {
        if (is_array($messages)) {
            sort($messages);
            $ranges = [];
            $first = $last = $messages[0];
            foreach ($messages as $id) {
                if ($id - $last > 1) {
                    $ranges[] = $first == $last ? $last : "$first:$last";
                    $first = $id;
                }
                $last = $id;
            }
            $ranges[] = $first == $last ? $last : "$first:$last";
            $messages = implode(',', $ranges);
        }

        return preg_match('/[^0-9:,*]/', $messages) ? 'INVALID' : $messages;
    }

    /**
     * Write a string as an atom, a quoted string or a literal, whichever it needs
     */
    private static function escape(string $string, bool $quote = false): string
    {
        if ($string === '') {
            return '""';
        }
        if (!$quote && !preg_match('/[\x00-\x20\x22\x25\x28-\x2A\x5B-\x5D\x7B\x7D\x80-\xFF]/', $string)) {
            return $string;
        }
        if (!preg_match('/[\r\n\x00\x80-\xFF]/', $string)) {
            return '"'.addcslashes($string, '\"').'"';
        }

        return sprintf("{%d}\r\n%s", strlen($string), $string);
    }
}
