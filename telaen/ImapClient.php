<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/

namespace Telaen;

/**
 * ImapClient - the IMAP calls Telaen makes, on top of ImapConnection
 *
 * Messages are always addressed by UID. Folder names are UTF-8.
 */
class ImapClient
{
    /** The flags Telaen uses; ImapConnection knows how to spell them */
    private const FLAGS = ['SEEN', 'DELETED', 'ANSWERED', 'DRAFT', 'FLAGGED', 'FORWARDED'];

    public const SECURITY = ['', 'ssl', 'starttls'];

    private ImapConnection $imap;
    private array $opt;
    private bool $refused = false;

    /**
     * @param array $opt host, port, security ('', 'ssl' or 'starttls'),
     *                   verify (check the certificate), timeout (seconds)
     */
    public function __construct(array $opt)
    {
        $this->opt = $opt + ['host' => 'localhost', 'port' => 143, 'security' => '', 'verify' => true, 'timeout' => 15];
        if (!in_array($this->opt['security'], self::SECURITY, true)) {
            throw new \InvalidArgumentException("Unknown security setting: {$this->opt['security']}");
        }
        $this->imap = new ImapConnection();
    }

    public function connect(string $user, string $password): bool
    {
        $verify = (bool) $this->opt['verify'];
        // a failed connection raises a PHP warning; error() has the reason
        $ok = @$this->imap->connect((string) $this->opt['host'], $user, $password, [
            'port' => (int) $this->opt['port'],
            'timeout' => (int) $this->opt['timeout'],
            'ssl_mode' => ['ssl' => 'ssl', 'starttls' => 'tls'][$this->opt['security']] ?? null,
            'socket_options' => ['ssl' => [
                'verify_peer' => $verify,
                'verify_peer_name' => $verify,
                'allow_self_signed' => !$verify,
                'peer_name' => $this->opt['host'],
                'crypto_method' => ImapConnection::TLS_VERSIONS,
            ]],
            // needs PEAR's Auth_SASL, which Telaen does not ship
            'disabled_caps' => ['AUTH=DIGEST-MD5'],
        ]);
        $this->refused = !$ok && $this->imap->errorCode() === ImapConnection::ERROR_NO;

        return $ok;
    }

    /** Whether connect() failed because of the user name or password */
    public function loginRefused(): bool
    {
        return $this->refused;
    }

    public function connected(): bool
    {
        return $this->imap->connected();
    }

    public function close(): void
    {
        $this->imap->close();
    }

    public function error(): string
    {
        return $this->imap->error();
    }

    public function capabilities(): array
    {
        [$code, $reply] = $this->imap->execute('CAPABILITY');
        if ($code !== ImapConnection::ERROR_OK || !preg_match('/^\* CAPABILITY (.+)/mi', $reply, $m)) {
            return [];
        }

        return preg_split('/\s+/', strtoupper(trim($m[1])));
    }

    /**
     * @return string[]|false Folders that can hold messages
     */
    public function folders(): array|false
    {
        $names = $this->imap->listFolders('', '*');
        if ($names === false) {
            return false;
        }
        $names = array_filter($names, function ($name) {
            $attr = $this->imap->folderAttributes($name);

            return !in_array('\\noselect', $attr, true) && !in_array('\\nonexistent', $attr, true);
        });

        return array_values(array_map(fn ($n) => mb_convert_encoding($n, 'UTF-8', 'UTF7-IMAP'), $names));
    }

    /**
     * Which folders the server uses for sent mail, trash and so on
     * @return array<string, string>|false Telaen's name => name on the server
     */
    public function systemFolders(string $prefix = ''): array|false
    {
        $wanted = [
            'sent' => ['\\sent', 'sent', 'sent items', 'sent messages'],
            'trash' => ['\\trash', 'trash', 'deleted items', 'deleted messages'],
            'drafts' => ['\\drafts', 'drafts'],
            'spam' => ['\\junk', 'junk', 'spam', 'junk e-mail'],
        ];
        $marked = $this->imap->listFolders('', '*', ['SPECIAL-USE']);
        $names = $this->folders();
        if ($names === false) {
            return false;
        }
        if ($marked === false) {
            $can = $this->capabilities();
            if (!$can || in_array('SPECIAL-USE', $can, true)) {
                return false;
            }
        }
        $found = [];
        foreach ($wanted as $folder => $marks) {
            $use = array_shift($marks);
            foreach ($names as $name) {
                if (in_array($use, $this->imap->folderAttributes(self::box($name)), true)) {
                    $found[$folder] = $name;
                    continue 2;
                }
            }
            foreach ($marks as $mark) {
                foreach ($names as $name) {
                    if (!strcasecmp($name, $prefix.$mark)) {
                        $found[$folder] = $name;
                        continue 3;
                    }
                }
            }
        }

        return $found;
    }

    public function createFolder(string $folder): bool
    {
        $box = self::box($folder);

        return $box !== '' && $this->imap->createFolder($box) && ($this->imap->subscribe($box) || true);
    }

    public function deleteFolder(string $folder): bool
    {
        $box = self::box($folder);
        if ($box === '') {
            return false;
        }
        $this->imap->unsubscribe($box);

        return $this->imap->deleteFolder($box);
    }

    /**
     * @return int|false Changes when the server has renumbered the folder
     */
    public function uidValidity(string $folder): int|false
    {
        return $this->select($folder) ? $this->imap->uidValidity() : false;
    }

    /**
     * @return int|false How many messages are unread; the folder is not selected
     */
    public function unseen(string $folder): int|false
    {
        return $this->imap->status(self::box($folder), ['UNSEEN'])['UNSEEN'] ?? false;
    }

    /**
     * @return array<int, array{size: int, flags: string}>|false uid => size and flags
     */
    public function messages(string $folder): array|false
    {
        if (!$this->select($folder)) {
            return false;
        }
        if (!$this->imap->messageCount()) {
            return [];
        }
        $found = $this->imap->fetch(self::box($folder), '1:*', ['UID', 'RFC822.SIZE', 'FLAGS']);
        if ($found === false) {
            return false;
        }
        $list = [];
        foreach ($found as $m) {
            if ($m['uid']) {
                $flags = array_intersect(self::FLAGS, array_keys($m['flags']));
                $list[$m['uid']] = [
                    'size' => (int) $m['size'],
                    'flags' => implode(' ', array_map(fn ($f) => '\\'.$f, $flags)),
                ];
            }
        }
        ksort($list);

        return $list;
    }

    /**
     * @param int[] $uids
     * @return array<int, string>|false uid => header as sent
     */
    public function headers(string $folder, array $uids): array|false
    {
        if (!$uids) {
            return [];
        }
        $found = $this->imap->fetch(self::box($folder), $uids, ['UID', 'BODY.PEEK[HEADER]']);
        if ($found === false) {
            return false;
        }
        $headers = [];
        foreach ($found as $m) {
            if ($m['uid'] && isset($m['bodypart']['HEADER'])) {
                $headers[$m['uid']] = $m['bodypart']['HEADER'];
            }
        }
        ksort($headers);

        return $headers;
    }

    /**
     * @return string|false The whole message as sent; false unless all of it arrived
     */
    public function message(string $folder, int $uid): string|false
    {
        // fetch() fails if the server did not say that it was done
        $found = $this->imap->fetch(self::box($folder), $uid, ['UID', 'BODY.PEEK[]']);
        foreach ($found ?: [] as $m) {
            if ($m['uid'] == $uid && is_string($m['body'])) {
                return $m['body'];
            }
        }

        return false;
    }

    public function setFlag(string $folder, int $uid, string $flag, bool $on): bool
    {
        $flag = strtoupper($flag);
        if (!in_array($flag, self::FLAGS, true)) {
            return false;
        }

        return $this->imap->setFlag(self::box($folder), $uid, $flag, $on);
    }

    public function copy(string $folder, int $uid, string $to): bool
    {
        if ($to === '') {
            return false;
        }
        // Servers answer OK also when there is no such message (any more).
        $box = self::box($folder);
        if (!$this->imap->fetch($box, $uid, ['UID']) || !$this->imap->copy($uid, $box, self::box($to))) {
            return false;
        }

        return !$this->imap->capability('UIDPLUS') || $this->imap->copyConfirmed();
    }

    /**
     * Remove messages flagged as deleted
     * @param int[] $uids Only these, if the server can do that
     */
    public function expunge(string $folder, array $uids = []): bool
    {
        $box = self::box($folder);
        // What the library knows may date from before login, and without UIDPLUS
        // it removes every deleted message.
        if ($uids && !$this->imap->capability('UIDPLUS')) {
            $can = $this->capabilities();
            if (!$can) {
                return false;
            }
            if (in_array('UIDPLUS', $can, true)) {
                if (!$this->imap->select($box) || !$this->imap->writable()) {
                    return false;
                }
                $code = $this->imap->execute('UID EXPUNGE', [ImapConnection::messageSet($uids)],
                    ImapConnection::STATUS_ONLY);
                $this->imap->forgetFolder();

                return $code === ImapConnection::ERROR_OK;
            }
        }

        return $this->imap->expunge($box, $uids);
    }

    public function append(string $folder, string $message, array $flags = []): bool
    {
        $flags = array_intersect(self::FLAGS, array_map('strtoupper', $flags));

        return $this->imap->append(self::box($folder), $message, $flags);
    }

    /** Select again even if it is the current folder, to hear about new mail */
    private function select(string $folder): bool
    {
        $this->imap->forgetFolder();

        return $this->imap->select(self::box($folder));
    }

    private static function box(string $folder): string
    {
        return strcasecmp($folder, 'inbox') ? mb_convert_encoding($folder, 'UTF7-IMAP', 'UTF-8') : 'INBOX';
    }
}
