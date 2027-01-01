<?php

namespace Telaen;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * Telaen - Main Telaen Class implementing webmail functionality.
 * @package Telaen
 * @author Jim Jagielski (jimjag) <jimjag@gmail.com>
 */
class Telaen extends Telaen_core
{
    /**
     * @var bool Does user have SPAM?
     */
    public $havespam       = false;
    /**
     * @var array Hash of IMAP/POP3 server capabilities
     */
    public $capabilities   = [];
    /**
     * @var array Regex to check for for SPAM message in Subject line
     */
    protected $_spamregex      = ["^\*\*\*\*\*SPAM\*\*\*\*\*", "^\*\*\*\*\*VIRUS\*\*\*\*\*"];
    /**
     * @var int Response number
     */
    protected $_respnum        = 0;
    /**
     * @var string Response string
     */
    protected $_respstr        = '';
    /**
     * @var int Telaen DB format number
     */
    protected $_version        = 2;
    /**
     * @var string Stored Email server greeting string
     */
    protected $_greeting       = '';
    /**
     * @var int Time snap
     */
    protected $_now = 0;
    /**
     * @var TNEF Decoder for winmail.dat attachments
     */
    protected $_tnef;
    /**
     * @var ImapClient|null
     */
    protected $_imap = null;
    /**
     * @var array IMAP: folder => uids flagged as deleted, still to be expunged
     */
    protected $_imap_deleted = [];
    /**
     * @var array|null IMAP: system folder => its name on the server
     */
    protected $_imap_system = null;
    /**
     * @var array|null POP3: message number => uidl, as of this connection
     */
    protected $_pop_uidls = null;
    /**
     * @var array uidls of inbox messages seen for the first time, for the filters
     */
    protected $_fresh = [];

    /** Added to a server folder named like one of ours when the server uses another for that purpose */
    public const SERVER_SUFFIX = ' (server)';

    /** The 'prefix' of a folder kept for its mail: empty would mean the server folder of its name */
    public const NOT_ON_SERVER = "\n";

    /** How long a page may ask for unread counts */
    private const ASK_SECONDS = 5;

    public const RESP_OK =   0;
    public const RESP_NOK = -4;

    /* @var $tdb LocalMbox */

    /**
     * Contructor
     */
    public function __construct()
    {
        $this->_tnef = new TNEF();
        mb_internal_encoding("UTF-8");
        $this->_now = time();  // Save expensive calls to time()
        register_shutdown_function([$this, '__destruct']);
    }

    public function __destruct()
    {
        $this->mailDisconnect();
    }

    /**
     * Save on time() calls
     * @return int time()
     */
    public function now()
    {
        return $this->_now;
    }
    /**
     * Convert string from UTF7 (IMAP) to UTF8
     * @param string $string String to convert
     * @return string
     */
    public static function utf7_8($string)
    {
        return mb_convert_encoding($string, 'UTF-8', 'UTF7-IMAP');
    }

    /**
     * Convert string from UTF8 to UTF7 (IMAP)
     * @param string $string String to convert
     * @return string
     */
    public static function utf8_7($string)
    {
        return mb_convert_encoding($string, 'UTF7-IMAP', 'UTF-8');
    }

    /**
     * Detect if string is UTF8 (fast) (W3C)
     * @param string $string
     * @return boolean
     */
    public static function isUtf8($string)
    {
        return preg_match('%(?:
            [\xC2-\xDF][\x80-\xBF]
            |\xE0[\xA0-\xBF][\x80-\xBF]
            |[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}
            |\xED[\x80-\x9F][\x80-\xBF]
            |\xF0[\x90-\xBF][\x80-\xBF]{2}
            |[\xF1-\xF3][\x80-\xBF]{3}
            |\xF4[\x80-\x8F][\x80-\xBF]{2}
            )+%xs', $string);
    }

    /**
     * Is this a valid folder name? If so, gen it
     * @param string $name folder name to check
     * @return boolean
     */
    public function isValidFname($name)
    {
        $name = trim((string) $name);
        if ($name == '') {
            return false;
        }
        // Folder names that match system folder names are NOT valid
        if ($this->isSystemFolder($name)) {
            return false;
        }
        return true;
    }

    /**
     * Check if we are connected to email server
     * @return boolean
     */
    public function mailConnected()
    {
        if ($this->mail_protocol == IMAP) {
            return $this->_imap !== null && $this->_imap->connected();
        }
        if (isset($this->_mail_connection) && is_resource($this->_mail_connection)) {
            $sock_status = @socket_get_status($this->_mail_connection);
            if ($sock_status['eof']) {
                $this->_popDrop();
                return false;
            }
            return true;
        }
        return false;
    }

    /** Forget a POP3 connection that can no longer be used */
    protected function _popDrop()
    {
        if (is_resource($this->_mail_connection)) {
            @fclose($this->_mail_connection);
        }
        $this->_mail_connection = null;
        $this->_authenticated = false;
    }

    /**
     *
     * @param  string $string Response string to parse
     * @return int
     */
    protected function _mailParseResp($string = null)
    {
        $match = [];
        if ($string == null) {
            $string = $this->mailReadResponse();
        }
        $resp = self::RESP_NOK;
        if (preg_match('|^(...)(.*)$|i', trim((string) $string), $match) && strtoupper($match[1]) == '+OK') {
            $resp = self::RESP_OK;
        }
        $this->_respnum = $resp;
        $this->_respstr = trim($match[2] ?? '');
        return $resp;
    }

    /**
     *
     * @param  string  $string Response string to checkout
     * @return boolean True if we saw an explicit OK
     */
    public function mailOkResp($string = null)
    {
        if ($string == null) {
            $string = $this->mailReadResponse();
        }
        $resp = $this->_mailParseResp($string);
        return ($resp == self::RESP_OK);
    }

    /**
     *
     * @param  string  $string Response string to checkout
     * @return boolean True if we saw an explicit error
     */
    public function mailNokResp($string = null)
    {
        if ($string == null) {
            $string = $this->mailReadResponse();
        }
        $resp = $this->_mailParseResp($string);
        return ($resp < self::RESP_OK);
    }

    /*
     * Read in a response line from server
     * @return string
     */
    public function mailReadResponse()
    {
        $buffer = $this->_mail_connection ? @fgets($this->_mail_connection, 8192) : false;
        // Should the answer still come, it would be taken for the next command's.
        if ($buffer === false || !str_ends_with($buffer, "\n")) {
            $this->_popDrop();
            return '';
        }
        $buffer = preg_replace('|\r?\n|', "\r\n", $buffer);
        $this->debugMsg($buffer, __FUNCTION__, __LINE__);
        return $buffer;
    }

    /**
     * Send the supplied command to the mail server. Auto-
     * appends the required EOL chars to the command.
     * @param string $cmd Command to send
     * @param array $opt 'autolog' = login as needed
     * @return boolean
     */
    public function mailSendCommand($cmd, $opt = [])
    {
        $opt += ['autolog' => true];
        $cmd = trim($cmd).$this->CRLF;
        $output = (preg_match('/^(PASS|APOP)/', $cmd, $regs)) ? $regs[1]." ****" : $cmd;
        if (!$this->mailConnect()) {
            $this->triggerError("could not connect to server", __FUNCTION__, __LINE__);
            return false;
        }
        if (!$this->_authenticated && $opt['autolog']) {
            if (!$this->mailAuth()) {
                $this->triggerError("could not auto_login: $output", __FUNCTION__, __LINE__);
                return false;
            }
        }
        $this->debugMsg($output, __FUNCTION__, __LINE__);
        return (bool) fwrite($this->_mail_connection, $cmd);
    }

    /**
     * Send the supplied commands to the mail server. Auto-
     * appends the required EOL chars to the command.
     * @param array $cmd Commands to send
     * @param array $opt 'autolog' = login as needed
     * @return boolean
     */
    public function mailSendCommands($cmds, $opt = [])
    {
        if (!is_array($cmds)) {
            $cmds = (array) $cmds;
        }
        foreach ($cmds as $cmd) {
            if (!$this->mailSendCommand($cmd, $opt)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Connect to email server. TRUE if successful
     * @return boolean
     */
    public function mailConnect()
    {
        if ($this->mailConnected()) {
            return true;
        }
        if (!in_array($this->mail_security, ImapClient::SECURITY, true)) {
            $this->triggerError("Unknown security setting: {$this->mail_security}", __FUNCTION__, __LINE__);
            return false;
        }
        if ($this->mail_protocol == IMAP) {
            $this->_imap = new ImapClient([
                'host' => $this->mail_server,
                'port' => $this->mail_port,
                'security' => $this->mail_security,
                'verify' => $this->config['mail_verify_certificate'] ?? true,
            ]);
            // Connects and logs in at once. A refused login is for mailAuth() to report.
            $this->_authenticated = $this->_imap->connect((string) $this->mail_user, (string) $this->mail_pass);
            if ($this->_authenticated || $this->_imap->loginRefused()) {
                return true;
            }
            $this->triggerError("Cannot connect to: {$this->mail_server}:{$this->mail_port} ".$this->_imap->error(),
                __FUNCTION__, __LINE__);
            return false;
        }
        $url = ($this->mail_security == 'ssl' ? 'tls://' : 'tcp://').$this->mail_server.':'.$this->mail_port;
        $verify = (bool) ($this->config['mail_verify_certificate'] ?? true);
        $context = stream_context_create(['ssl' => [
            'verify_peer' => $verify,
            'verify_peer_name' => $verify,
            'allow_self_signed' => !$verify,
            'peer_name' => $this->mail_server,
            'crypto_method' => ImapConnection::TLS_VERSIONS,
        ]]);
        $errno = 0;
        $errstr = '';
        $this->_pop_uidls = null;
        $this->_mail_connection = @stream_socket_client($url, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
        if ($this->_mail_connection) {
            $this->_greeting = $this->mailReadResponse();
            if ($this->mailOkResp($this->_greeting)) {
                return true;
            }
        }
        $this->triggerError("Cannot connect to: $url $errstr", __FUNCTION__, __LINE__);
        return false;
    }

    /** TLS 1.2 or later, and no password leaves this machine without TLS */
    public function secureSmtp(PHPMailer $mail)
    {
        $mail->setSMTPInstance(new SmtpTls());                                      // for STARTTLS
        $mail->SMTPOptions['ssl']['crypto_method'] = ImapConnection::TLS_VERSIONS;  // for ssl://
        if (!$mail->SMTPAuth || !($this->config['smtp_require_tls'] ?? true)) {
            return;
        }
        foreach (explode(';', $mail->Host) as $server) {
            $host = strtolower(preg_replace('~^(ssl|tls)://|:\d+$~', '', trim($server)));
            if (!in_array($host, ['', 'localhost', '127.0.0.1', '[::1]'], true)) {
                // a server given as ssl:// stays that way
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            }
        }
    }

    /**
     * The IMAP client, connected and logged in
     * @return ImapClient|null
     */
    protected function _imapReady()
    {
        if ($this->mailConnect() && $this->_authenticated) {
            return $this->_imap;
        }
        return null;
    }

    /**
     * Name of a folder on the IMAP server
     *
     * Telaen's own folders (sent, trash, ...) go by many names out there:
     * use the one the server marks for the purpose, else match by name.
     * @return string Empty if it has none, or the server did not say which folders it has
     */
    protected function _imapName($folder)
    {
        if (!strcasecmp($folder, 'inbox')) {
            return 'INBOX';
        }
        if (($this->tdb->folders[$folder]['prefix'] ?? '') === self::NOT_ON_SERVER) {
            return '';
        }
        if ($this->_imap_system === null && ($imap = $this->_imapReady())) {
            $found = $imap->systemFolders($this->mail_prefix ?? '');
            $this->_imap_system = $found === false ? null : $found;
        }
        if (!empty($this->tdb->folders[$folder]['prefix'])) {
            return $this->tdb->folders[$folder]['prefix'];
        }
        if ($this->_imap_system === null) {
            return '';
        }
        return $this->_imap_system[$folder] ?? $this->fixPrefix($folder, true);
    }

    private function _crammd5Response($challenge)
    {
        if (function_exists('hash_hmac')) {
            return base64_encode($this->mail_user.' '.hash_hmac('md5', $challenge, $this->mail_pass));
        }
        $pass = $this->mail_pass;
        if (strlen($pass) > 64) {
            $pass = pack('H*', md5($pass));
        }
        $pass = str_pad($pass, 64, chr(0x00));
        $ipad = str_repeat(chr(0x36), 64);
        $opad = str_repeat(chr(0x5c), 64);
        $hash = $this->md5(($pass ^ $opad).pack("H*", $this->md5(($pass ^ $ipad).$challenge)));
        return base64_encode($this->mail_user.' '.$hash);
    }

    /**
     * Authentication for POP3
     * @return boolean
     */
    protected function _mailAuthPop()
    {
        $tokens = [];
        if ($this->mail_security == 'starttls') {
            if (empty($this->capabilities['STLS'])) {
                $this->triggerError("Want STLS but server doesn't support it.", __FUNCTION__, __LINE__);
                return false;
            }
            $this->mailSendCommand('STLS', ['autolog' => false]);
            // Stop here if TLS fails, or the password would go out in the clear.
            // Anything already buffered was sent in the clear and would be read as if it came over TLS.
            if (!$this->mailOkResp()
                || stream_get_meta_data($this->_mail_connection)['unread_bytes'] > 0
                || @stream_socket_enable_crypto($this->_mail_connection, true, ImapConnection::TLS_VERSIONS) !== true) {
                $this->_popDrop();
                $this->triggerError("STLS failure", __FUNCTION__, __LINE__);
                return false;
            }
        }
        if (!empty($this->capabilities['CRAM-MD5'])) {
            $this->mailSendCommand('AUTH CRAM-MD5', ['autolog' => false]);
            $buffer = $this->mailReadResponse();
            if ($buffer === '') {
                return false;       // the next command would connect again, without TLS
            }
            if ($buffer[0] == '+') {
                $challenge = base64_decode(substr($buffer, 2));
                $challenge_response = $this->_crammd5Response($challenge);
                $this->mailSendCommand($challenge_response, ['autolog' => false]);
                return $this->mailOkResp();
            } else {
                $this->triggerError("Tried CRAM-MD5 but got bad challenge. Trying others.", __FUNCTION__, __LINE__);
            }
        }
        if (!empty($this->capabilities['APOP']) && preg_match('/<.+@.+>/U', $this->_greeting, $tokens)) {
            $this->mailSendCommand('APOP '.$this->mail_user.' '.self::md5($tokens[0].$this->mail_pass), ['autolog' => false]);
        }
        // Classic login mode
        else {
            $this->mailSendCommand('USER '.$this->mail_user, ['autolog' => false]);

            if ($this->mailOkResp()) {
                $this->mailSendCommand('PASS '.$this->mail_pass, ['autolog' => false]);
            } else {
                return false;
            }
        }
        return $this->mailOkResp();
    }

    /**
     * Check if user is authenticated to the email server
     * @return boolean
     */
    public function mailAuth()
    {
        if ($this->mail_protocol == IMAP) {
            return $this->_imapReady() !== null;
        }
        if ($this->mailConnected()) {
            if ($this->_authenticated) {
                return true;
            } else {
                $this->_authenticated = $this->_mailAuthPop();
                // if ($this->_authenticated) $this->mailCapa();
                return $this->_authenticated;
            }
        }
        return false;
    }

    /**
     * Prep folders on initial login
     */
    public function prepLocalDirs()
    {
        $this->_mkdir($this->userfolder);

        $this->mailListBoxes('*');

        foreach ($this->tdb->requiredDirs() as $value) {
            $this->_mkdir($this->userfolder.$value);
        }
    }

    /**
     * Grab Email message content (body)
     * @param array $msg Message to grab (REF)
     * @param boolean $with_headers Return body and headers
     * @return string
     */
    protected function _mailRetrMsgImap(&$msg, $with_headers = true)
    {
        $path = $this->getPath($msg)[0];
        if (!is_file($path)) {
            $imap = $msg['islocal'] ? null : $this->_imapFor($msg);
            $raw = $imap ? $imap->message($this->_imapName($msg['folder']), (int) $msg['uid']) : false;
            $copy = $raw === false ? false : $this->blob($raw);
            if (!$copy || !$this->_keepCopy($msg, $copy, fn ($msg) => $this->_imapDelete($msg))) {
                return false;
            }
        }
        return $with_headers ? $this->readFile($path, true) : $this->_getBodyFromCache($path);
    }

    /**
     * Store a message fetched from the server
     *
     * Unless mail is kept on the server, take it off there with $remove, but
     * only once our copy is complete and the database says that it is the one.
     * @param array $msg
     * @param resource $raw The whole message
     * @param callable $remove
     * @return boolean
     */
    protected function _keepCopy(&$msg, $raw, $remove)
    {
        [$path, $dir] = $this->getPath($msg);
        rewind($raw);
        $head = $this->_markHeader($this->_readHeader($raw), $msg['uidl'])."\r\n\r\n";
        $rest = fstat($raw)['size'] - ftell($raw);
        $pts = $this->tstream();
        if (!self::_writeAll($pts, $head) || @stream_copy_to_stream($raw, $pts) !== $rest) {
            $this->triggerError('cannot write temporary file', __FUNCTION__, __LINE__);
            return false;
        }
        $this->_mkdir($dir);
        if (!$this->saveFile($path, $pts)) {
            return false;
        }
        $msg['iscached'] = true;
        if (!empty($this->prefs['keep_on_server'])) {
            $this->tdb->doMessage($msg, ['iscached']);
            return true;
        }
        if ($this->tdb->makeLocal($msg)) {
            $msg['islocal'] = true;
            // Should this fail, or only its answer get lost, the message stays ours all the
            // same: the listing tries again if it is still there.
            $remove($msg);
        }
        return true;
    }

    /**
     * Grab Email message content (body)
     * @param array $msg Message to grab (REF)
     * @param boolean $with_headers Return body and headers
     * @return string
     */
    protected function _mailRetrMsgPop(&$msg, $with_headers = true)
    {
        $path = $this->getPath($msg)[0];
        if (!is_file($path)) {
            if ($msg['islocal'] || !$this->_popFind($msg)) {
                return false;
            }
            $sent = $this->_popSend($this->_popFetch($msg['mnum'], $msg['size']));
            $raw = $sent && $this->mailOkResp() ? $this->_popMultiline() : false;
            if (!$raw || !$this->_keepCopy($msg, $raw, fn ($msg) => $this->_popDelete($msg))) {
                return false;
            }
        }
        return $with_headers ? $this->readFile($path, true) : $this->_getBodyFromCache($path);
    }

    /**
     * Read a reply that ends with a line holding only a dot
     * @return resource|false False if the connection was lost or the reply could not be stored
     */
    protected function _popMultiline()
    {
        $pts = $this->tstream();
        $start = true;  // fgets() returns a long line in pieces
        $error = 'connection lost';
        while (($line = @fgets($this->_mail_connection, 8192)) !== false) {
            // without its line ending it can be the start of a stuffed line that was cut off
            if ($start && ($line === ".\r\n" || $line === ".\n")) {
                rewind($pts);
                return $pts;
            }
            if (!self::_writeAll($pts, $start && $line[0] == '.' ? substr($line, 1) : $line)) {
                $error = 'cannot write temporary file';     // the rest of the reply is unread
                break;
            }
            $start = str_ends_with($line, "\n");
        }
        $this->triggerError($error, __FUNCTION__, __LINE__);
        $this->_popDrop();
        return false;
    }

    /** The lines of a short reply of that kind, or false */
    protected function _popLines()
    {
        $reply = $this->mailOkResp() ? $this->_popMultiline() : false;
        return $reply ? preg_split('/\R/', stream_get_contents($reply), -1, PREG_SPLIT_NO_EMPTY) : false;
    }

    /**
     * Retrieve and return specific email message
     * @param  array  $msg   The message to obtain
     * @param bool $with_headers return message w/ headers
     * @return mixed
     */
    public function mailRetrMsg(&$msg, $with_headers = true)
    {
        if ($this->mail_protocol == IMAP) {
            return $this->_mailRetrMsgImap($msg, $with_headers);
        } else {
            return $this->_mailRetrMsgPop($msg, $with_headers);
        }
    }

    /**
     * Retrieve and return specific email message
     * @param  array  $msg The message to obtain
     * @return resource
     */
    public function mailRetrPbody($msg)
    {
        $path = $this->getPath($msg)[0].$this->psuffix;
        $handle = @fopen($path, 'r');
        if ($handle !== false) {
            return $handle;
        }
        $this->triggerError("Cannot fopen path: $path", __FUNCTION__, __LINE__);
        return $this->blob('message not parsed');
    }

    protected function _mailRetrHeaderImap($msg)
    {
        if (($msg['header'] ?? '') != '') {
            return $msg['header'];
        }
        $imap = $this->_imapReady();
        $headers = $imap ? $imap->headers($this->_imapName($msg['folder']), [(int) $msg['uid']]) : false;
        return $headers ? rtrim(reset($headers)) : '';
    }

    /**
     * Our id for a message on the IMAP server
     *
     * Uids start again when a folder is renumbered, and are only unique within it.
     */
    protected static function _imapUidl($folder, $validity, $uid)
    {
        return self::md5("$folder:$validity:$uid");
    }

    /**
     * The IMAP client, if the uid of this message still means this message
     * @return ImapClient|null
     */
    protected function _imapFor($msg)
    {
        $imap = $this->_imapReady();
        if (!$imap || empty($msg['uid'])) {
            return null;
        }
        $validity = $imap->uidValidity($this->_imapName($msg['folder']));
        if ($validity === false || self::_imapUidl($msg['folder'], $validity, $msg['uid']) !== $msg['uidl']) {
            $this->triggerError("message not on server! [{$msg['uidl']}]", __FUNCTION__, __LINE__);
            return null;
        }
        return $imap;
    }

    /**
     * Flag a message on the IMAP server as deleted; mailExpunge() removes it
     */
    protected function _imapDelete($msg)
    {
        $imap = $this->_imapFor($msg);
        if (!$imap) {
            return false;
        }
        $box = $this->_imapName($msg['folder']);
        if (!$imap->setFlag($box, (int) $msg['uid'], 'deleted', true)) {
            return false;
        }
        $this->_imap_deleted[$box][] = (int) $msg['uid'];
        return true;
    }

    /**
     * Copy a message on the IMAP server, creating the target if needed
     */
    protected function _imapCopy($msg, $tofolder)
    {
        $imap = $this->_imapFor($msg);
        if (!$imap) {
            return false;
        }
        $from = $this->_imapName($msg['folder']);
        $to = $this->_imapName($tofolder);
        // Our own folders may not exist there yet; any other one was deleted by someone.
        return $imap->copy($from, (int) $msg['uid'], $to)
            || ($this->isSystemFolder($tofolder) && $imap->createFolder($to)
                && $imap->copy($from, (int) $msg['uid'], $to));
    }

    /**
     * Forget a message: its row, cached files and attachments
     */
    protected function _dropLocal($msg)
    {
        $files = [];
        foreach ($this->tdb->getAttachments($msg) as $a) {
            $files[] = $this->getPath($a, '_attachments')[0];
        }
        if (!empty($msg['localname'])) {
            $path = $this->getPath($msg)[0];
            array_push($files, $path, $path.$this->psuffix);
        }
        // Another request may just have made a cached copy the only one: ask the database.
        if (!($msg['islocal'] ? $this->tdb->delMessage($msg) : $this->tdb->dropCachedMessage($msg))) {
            return false;
        }
        $this->tdb->delAttachments($msg);
        foreach ($files as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        $this->tdb->recount($msg['folder']);
        return true;
    }

    /**
     * Move the local copy of a message, with its row, to another folder
     */
    protected function _moveLocal(&$msg, $tofolder)
    {
        $opath = $this->getPath($msg)[0];
        if (empty($msg['localname']) || !is_file($opath) || !isset($this->tdb->folders[$tofolder])) {
            return false;
        }
        [$npath, $dir] = $this->getPath($msg, $tofolder);
        $this->_mkdir(dirname($dir));
        $this->_mkdir($dir);
        if (file_exists($npath)) {
            $there = array_column($this->tdb->getMessages($tofolder), 'uidl');
            if (in_array($msg['uidl'], $there, true) && md5_file($npath) === md5_file($opath)) {
                return $this->_dropLocal($msg);     // moved before, but it came back
            }
            $this->triggerError("Already there: $npath", __FUNCTION__, __LINE__);
            return false;
        }
        if (!@copy($opath, $npath) || filesize($opath) !== filesize($npath)) {
            $this->triggerError("Could not copy file! $opath -> $npath", __FUNCTION__, __LINE__);
            @unlink($npath);
            return false;
        }
        $was = $msg['islocal'];
        $msg['islocal'] = true;
        if (!$this->tdb->moveMessage($msg, $tofolder)) {
            $msg['islocal'] = $was;
            unlink($npath);
            return false;
        }
        unlink($opath);
        if (is_file($opath.$this->psuffix)) {
            rename($opath.$this->psuffix, $npath.$this->psuffix);
        }
        return true;
    }

    /**
     * Whether deleting this message should put it in the trash
     */
    protected function _wantsTrash($msg)
    {
        return $msg['folder'] != 'trash'
            && $this->prefs['send_to_trash']
            && (!$this->prefs['st_only_read'] || $this->isFlagSet($msg, 'seen'));
    }

    protected function _mailRetrHeaderPop($msg)
    {
        /*
         * Fetch headers serially. Very slow.
         */
        if (($msg['header'] ?? '') != '') {
            return $msg['header'];
        }
        if (!$this->_popFind($msg)) {
            return false;
        }
        return $this->_popHeader($msg['mnum']);
    }

    /** The header that message number $num has now, or false */
    protected function _popHeader($num)
    {
        $reply = $this->_popSend("TOP $num 0") && $this->mailOkResp() ? $this->_popMultiline() : false;
        // the database cuts text off at a NUL, and then it would never compare equal
        return $reply ? rtrim(str_replace("\0", '', $this->_readHeader($reply))) : false;
    }

    /**
     * Retrieve and return specific email message headers
     * @param  string $msg The message to obtain
     * @return string
     */
    public function mailRetrHeader($msg)
    {
        if ($this->mail_protocol == IMAP) {
            return $this->_mailRetrHeaderImap($msg);
        } else {
            return $this->_mailRetrHeaderPop($msg);
        }
    }

    protected function _mailDeleteMsgImap(&$msg, $trash)
    {
        if ($msg['islocal']) {
            return $trash ? $this->_moveLocal($msg, 'trash') : $this->_dropLocal($msg);
        }
        if ($trash) {
            if (!$this->_imapCopy($msg, 'trash')) {
                return false;
            }
            $this->makeStale('trash');
        }
        return $this->_imapDelete($msg) && $this->_dropLocal($msg);
    }

    protected function _mailDeleteMsgPop(&$msg, $trash)
    {
        if ($trash) {
            return $this->_mailMoveMsgPop($msg, 'trash');
        }
        if ($msg['folder'] == 'inbox' && !$msg['islocal'] && !$this->_popDelete($msg)) {
            return false;
        }
        return $this->_dropLocal($msg);
    }

    /** The command that downloads a whole message: some servers remove it on RETR */
    protected function _popFetch($num, $size)
    {
        return empty($this->config['mail_use_top']) ? "RETR $num" : "TOP $num $size";
    }

    /** A header less what a server or Telaen adds to it, to tell two messages apart */
    protected function _popBare($header)
    {
        return $this->_markHeader(preg_replace('/^(X-)?Status:.*\R?/mi', '', $header), '');
    }

    /** The same for a whole message */
    protected function _popDigest($stream)
    {
        rewind($stream);
        $header = $this->_popBare($this->_readHeader($stream));
        $hash = hash_init('sha1');
        hash_update($hash, $header);
        hash_update_stream($hash, $stream);
        return hash_final($hash);
    }

    /**
     * A message that is only here has the id of one on the server. Either it
     * was not removed there, or the server has given its id to a new message.
     * @return boolean True for a new message, once ours has a different id
     */
    protected function _popIsAnother($have, $num, $size)
    {
        $path = $this->getPath($have)[0];
        // All of it: a sender can use a Message-ID and a subject a second time.
        $theirs = $this->_popSend($this->_popFetch($num, $size)) && $this->mailOkResp() ? $this->_popMultiline() : false;
        $ours = is_file($path) ? @fopen($path, 'rb') : false;
        if (!$theirs || !$ours) {
            return false;       // nothing is removed unless we can tell
        }
        $same = $this->_popDigest($theirs) === $this->_popDigest($ours);
        fclose($ours);
        if ($same) {
            if (empty($this->prefs['keep_on_server']) && $this->_popSend("DELE $num")) {
                $this->mailOkResp();
            }
            return false;
        }
        $now = ['uidl' => self::md5($have['uidl'].self::uniqID())] + $have;
        $now['localname'] = $this->_createLocalFname($now);
        [$new, $dir] = $this->getPath($now);
        $this->_mkdir($dir);
        if (!@copy($path, $new) || filesize($path) !== filesize($new)
            || !$this->tdb->renameMessage($have, $now['uidl'], $now['localname'])) {
            @unlink($new);
            return false;
        }
        unlink($path);
        if (is_file($path.$this->psuffix)) {
            rename($path.$this->psuffix, $new.$this->psuffix);
        }
        return true;
    }

    /**
     * Take a message off the POP3 server
     */
    protected function _popDelete($msg)
    {
        return $this->_popStillThere($msg) && $this->_popSend('DELE '.$msg['mnum']) && $this->mailOkResp();
    }

    /**
     * Set the message's number, unless it is gone or its id is another's now
     */
    protected function _popStillThere(&$msg)
    {
        if (!$this->_popFind($msg)) {
            return false;
        }
        // The id may be another message's by now, one of the very same size even.
        if (!empty($msg['header'])) {
            $now = $this->_popHeader($msg['mnum']);
            if ($now === false) {
                return false;
            }
            if ($this->_popBare($now) !== $this->_popBare($msg['header'])) {
                $this->_popForget($msg);
                return false;
            }
        }
        return true;
    }

    /** Stop listing a message whose id is another's now, so that the other one gets listed */
    protected function _popForget($msg)
    {
        $have = $this->tdb->getMessage($msg['uidl'], 'inbox');
        if ($have && !$have['islocal']) {
            $this->_dropLocal($have);
        }
        $this->makeStale('inbox');
    }

    /**
     * Send on the connection there is, never a new one: a message number holds
     * only for the connection that listed it
     */
    protected function _popSend($cmd)
    {
        if (!$this->mailConnected()) {
            return false;
        }
        $this->debugMsg($cmd, __FUNCTION__, __LINE__);
        return (bool) @fwrite($this->_mail_connection, $cmd.$this->CRLF);
    }

    /**
     * What is on the POP3 server: message number => our id for it
     */
    protected function _popUidls()
    {
        if (!$this->mailConnected()) {
            $this->_pop_uidls = null;
        }
        if ($this->_pop_uidls === null) {
            $uidls = [];
            $has = !empty($this->capabilities['UIDL']);
            $this->mailSendCommand($has ? 'UIDL' : 'LIST');
            $lines = $this->_popLines();
            if ($lines === false) {
                return [];
            }
            foreach ($lines as $line) {
                [$num, $uidl] = array_pad(preg_split('|\s+|', trim($line)), 2, '');
                if (!$has) {
                    // Go by the header then: slow, but the number alone cannot be trusted.
                    $top = $this->_popSend("TOP $num 0") && $this->mailOkResp() ? $this->_popMultiline() : false;
                    $uidl = $top ? preg_replace('/^(X-)?Status:.*\R/mi', '', $this->_readHeader($top)) : '';
                }
                if ($uidl != '') {
                    $uidls[(int) $num] = self::md5($uidl);
                }
            }
            if (!$this->mailConnected()) {
                return [];      // lost part way: half a list is no list
            }
            $this->_pop_uidls = $uidls;
        }
        return $this->_pop_uidls;
    }

    /**
     * Set the number a message has now. Numbers move up when others are
     * deleted, so the stored one can belong to a different message.
     * @return boolean False if the message is no longer on the server
     */
    protected function _popFind(&$msg)
    {
        $num = array_search($msg['uidl'], $this->_popUidls(), true);
        if ($num === false) {
            $this->triggerError("message not on server! [{$msg['uidl']}]", __FUNCTION__, __LINE__);
            return false;
        }
        $msg['mnum'] = $num;
        return true;
    }

    /**
     * Delete specific email message
     * @param array $msg The message to delete
     * @param boolean|null $trash Move it to the trash, or not. null: as the user prefers
     * @return boolean
     */
    public function mailDeleteMsg(&$msg, $trash = null)
    {
        $trash = ($trash ?? $this->_wantsTrash($msg)) && $msg['folder'] != 'trash';
        if ($trash) {
            $this->_markSeen($msg);     // another program may put it back in the inbox
        }
        if ($this->mail_protocol == IMAP) {
            return $this->_mailDeleteMsgImap($msg, $trash);
        } else {
            return $this->_mailDeleteMsgPop($msg, $trash);
        }
    }

    protected function _mailMoveMsgImap(&$msg, $tofolder)
    {
        if ($tofolder == $msg['folder']) {
            return true;
        }
        if (!isset($this->tdb->folders[$tofolder])) {
            return false;
        }
        if ($msg['islocal']) {
            return $this->_moveLocal($msg, $tofolder);
        }
        if (!$this->_imapCopy($msg, $tofolder) || !$this->_imapDelete($msg)) {
            return false;
        }
        // It has a new uid over there: let the next listing pick it up.
        $this->makeStale($tofolder);
        return $this->_dropLocal($msg);
    }

    protected function _mailMoveMsgPop(&$msg, $tofolder)
    {
        if ($tofolder == 'inbox' || $tofolder == $msg['folder']) {
            /* We cannot move to Inbox */
            return false;
        }
        if (!isset($this->tdb->folders[$tofolder])) {
            return false;
        }
        // checked before anything is moved: a copy left in the other folder would be in the way
        if ($msg['folder'] == 'inbox' && !$msg['islocal']
            && (!$this->_popStillThere($msg) || $this->mailRetrMsg($msg) === false)) {
            return false;
        }
        // fetching it may just have taken it off the server
        $server = $msg['islocal'] ? null : $msg;
        if (!$this->_moveLocal($msg, $tofolder)) {
            return false;
        }
        // If this fails it is in both places, which beats being in none.
        return $server === null || $this->_popDelete($server);
    }

    /**
     * Move specific email message
     * @param  array  $msg      The message to move
     * @param  string  $tofolder
     * @return boolean
     */
    public function mailMoveMsg(&$msg, $tofolder)
    {
        // Recorded first, as a copy can arrive even if the move fails, and must not count as new.
        $this->_markSeen($msg);
        if ($this->mail_protocol == IMAP) {
            return $this->_mailMoveMsgImap($msg, $tofolder);
        } else {
            return $this->_mailMoveMsgPop($msg, $tofolder);
        }
    }

    /** What mail is remembered by: not our id, which a move changes, nor the Status a server adds */
    protected function _seenKey($msg)
    {
        $header = preg_replace('/^(X-)?Status:.*\R?/mi', '', (string) $msg['header'], -1, $added);
        return self::md5($msg['message-id'] ?: ($added ? rtrim($header) : $header));
    }

    protected function _markSeen($msg)
    {
        // a listing that broke off leaves rows without their headers
        if (empty($msg['header'])) {
            $header = $this->mailRetrHeader($msg);
            if (!$header) {
                return;
            }
            self::add2me($msg, $this->parseHeaders($header));
        }
        $this->tdb->firstSeen([$this->_seenKey($msg)]);
    }

    protected function _mailListMsgsImap($boxname = 'inbox')
    {
        $imap = $this->iamStale($boxname) ? $this->_imapReady() : null;
        if (!$imap) {
            return false;
        }
        $box = $this->_imapName($boxname);
        $validity = $imap->uidValidity($box);
        $list = $validity === false ? false : $imap->messages($box);
        if ($list === false) {
            return false;
        }
        $new = 0;
        $seen = [];
        foreach ($list as $uid => $m) {
            if (stripos($m['flags'], $this->flags['deleted']) !== false) {
                continue;   // as good as gone
            }
            $uidl = self::_imapUidl($boxname, $validity, $uid);
            $seen[$uidl] = true;
            $msg = [
                'uidl' => $uidl,
                'flags' => $m['flags'],
                'unread' => stripos($m['flags'], $this->flags['seen']) === false,
                'folder' => $boxname,
            ];
            if ($this->tdb->messageExists($msg)) {
                $have = $this->tdb->getMessage($uidl, $boxname);
                if (!$have['islocal']) {
                    $this->tdb->doMessage($msg, ['flags', 'unread']);
                } elseif (empty($this->prefs['keep_on_server'])) {
                    $this->_imapDelete($have);  // we took it, but it was not removed
                }
            } else {
                $this->tdb->doMessage($msg + [
                    'islocal' => false,
                    'uid' => $uid,
                    'mnum' => 0,
                    'id' => ++$new,
                    'size' => $m['size'],
                ]);
            }
        }
        $this->tdb->syncMessages();
        foreach ($this->tdb->getMessages($boxname) as $msg) {
            if (!$msg['islocal'] && !isset($seen[$msg['uidl']])) {
                $this->_dropLocal($msg);
            }
        }
        $this->tdb->recount($boxname);
        $this->unStale($boxname);
        return true;
    }

    protected function _mailListMsgsPop($boxname = 'inbox')
    {
        /* The inbox is the only folder on the server; all others live here. */
        if ($boxname != 'inbox' || !$this->iamStale($boxname)) {
            return false;
        }
        $uidls = $this->_popUidls();
        $lines = $this->_popSend('LIST') ? $this->_popLines() : false;
        if ($lines === false) {
            return false;
        }
        $new = 0;
        foreach ($lines as $line) {
            [$num, $size] = array_map('intval', array_pad(preg_split('|\s+|', trim($line)), 2, 0));
            if (!isset($uidls[$num])) {
                continue;
            }
            $msg = ['uidl' => $uidls[$num], 'mnum' => $num, 'folder' => $boxname];
            if ($this->tdb->messageExists($msg)) {
                $have = $this->tdb->getMessage($msg['uidl'], $boxname);
                if (!$have['islocal']) {
                    $same = (int) $have['size'] === $size;
                    if (!$same && !empty($have['header'])) {
                        $now = $this->_popHeader($num);
                        if ($now === false) {
                            continue;
                        }
                        // a server may only have marked it
                        $same = $this->_popBare($now) === $this->_popBare($have['header']);
                    }
                    if ($same) {
                        $this->tdb->doMessage($msg + ['size' => $size], ['mnum', 'size']);
                        continue;
                    }
                    // the server has given the id to another message
                    if (!$this->_dropLocal($have)) {
                        continue;
                    }
                } elseif (!$this->_popIsAnother($have, $num, $size)) {
                    continue;
                }
            }
            $this->tdb->doMessage($msg + ['islocal' => false, 'id' => ++$new, 'size' => $size, 'unread' => true]);
        }
        // Gone from the server, so another program took it: our cached copy goes too.
        if ($uidls || !$lines) {
            $seen = array_flip($uidls);
            $this->tdb->syncMessages();
            foreach ($this->tdb->getMessages($boxname) as $msg) {
                if (!$msg['islocal'] && !isset($seen[$msg['uidl']])) {
                    $this->_dropLocal($msg);
                }
            }
        }
        $this->tdb->recount($boxname);
        $this->unStale($boxname);
        return $uidls || !$lines;
    }

    /**
     * Read in the mail of a folder that an older version left on disk, once
     * @return boolean False if it could not all be recorded
     */
    private function _scanOld($boxname)
    {
        $this->tdb->getMessages($boxname);
        if ($this->tdb->currentVersion($boxname, $this->_version)) {
            return $this->tdb->syncMessages();
        }
        $i = 0;
        $this->_scanFolder($boxname, $this->userfolder.$this->getBoxDir($boxname), $i, true);
        // marked only now: a scan that was cut off is done again
        return $this->tdb->syncMessages() && $this->tdb->upgradeVersion($boxname, $this->_version);
    }

    private function _scanFolder($boxname, $folder, &$i, $flat = true)
    {
        if (!is_dir($folder)) {
            return;
        }
        $known = array_flip(array_column($this->tdb->getMessages($boxname), 'localname'));
        foreach (scandir($folder) as $entry) {
            if (isset($known[$entry])) {
                continue;
            }
            if ($entry == '' || $entry == '.' || $entry == '..') {
                continue;
            }
            $fullpath = $folder.'/'.$entry;
            if (is_file($fullpath) && substr($fullpath, -(strlen($this->suffix))) == $this->suffix) {
                unset($msg);
                $msg = [];
                $thisheader = $this->_getHeadersFromCache($fullpath);
                $msg['id'] = $i + 1;
                $msg['mnum'] = $i;
                $msg['size'] = filesize($fullpath);
                $msg['localname'] = $entry;
                $msg['folder'] = $boxname;
                // the only copy, for all we know
                $msg['islocal'] = true;
                $msg['iscached'] = true;
                $msg['flat'] = $flat;
                $mail_info = $this->parseHeaders($thisheader);
                self::add2me($msg, $mail_info);
                $msg['uidl'] = $this->_mailGetUidl($msg);
                $msg['bparsed'] = is_file($fullpath.$this->psuffix);
                $this->tdb->doMessage($msg);
                $i++;
            }
            if (is_dir($fullpath)) {
                $this->_scanFolder($boxname, $fullpath, $i, false);
            }
        }
    }

    /**
     * The column a folder is sorted by: the chosen one if the folder has a heading for it, else date
     * @param  string $boxname
     * @param  string $sortby
     * @return string
     */
    public function mailSortColumn($boxname, $sortby)
    {
        // as in messagelist.tpl: Sent shows To where the others show From
        $name = $boxname == 'sent' ? 'toname' : 'fromname';
        return in_array($sortby, ['date', 'size', 'subject', $name], true) ? $sortby : 'date';
    }

    /**
     * A folder's messages in the order the list shows them
     * @param  array  $messages
     * @param  string $boxname
     * @param  string $sortby    date, size, subject, fromname or toname
     * @param  string $sortorder ASC or DESC
     * @return array
     */
    public function mailSortMsgs($messages, $boxname, $sortby, $sortorder)
    {
        // the POP3 inbox stays in the server's order
        if ($this->mail_protocol == POP3 && $boxname == 'inbox') {
            return array_values($messages);
        }
        $sortby = $this->mailSortColumn($boxname, $sortby);
        $rows = [];
        foreach ($messages as $msg) {
            $key = match ($sortby) {
                'date', 'size' => (int) ($msg[$sortby] ?? 0),
                'subject' => (string) ($msg['subject'] ?? ''),
                'fromname' => $this->getFirstOfNames($msg['headers']['from'] ?? '')[0]['name'] ?? '',
                'toname' => $this->getFirstOfNames($msg['headers']['to'] ?? '')[0]['name'] ?? '',
            };
            $rows[] = ['key' => $key, 'msg' => $msg];
        }
        if ($sortby == 'date' || $sortby == 'size') {
            self::arrayQsort2int($rows, 'key', $sortorder);
        } else {
            self::arrayQsort2ic($rows, 'key', $sortorder);
        }
        return array_column($rows, 'msg');
    }

    /**
     * List all messages in emailbox
     * @param  string  $boxname       The name of emailbox
     * @param  integer $start
     * @param  integer $wcount
     * @return array
     */
    public function mailListMsgs($boxname = 'inbox', $start = 0, $wcount = 1024)
    {
        $fetched_part = 0;
        $parallelized = 0;
        // $this->havespam = '';

        $this->_scanOld($boxname);
        /* choose the protocol and get list from server */
        $listed = $this->mail_protocol == IMAP
            ? $this->_mailListMsgsImap($boxname) : $this->_mailListMsgsPop($boxname);
        $messages = array_values($this->tdb->getMessages($boxname));
        if ($this->mail_protocol == IMAP) {
            $this->_imapFillHeaders($boxname, $messages);
        }
        /*
         * OK, now we have the message list, that contains id and size and possibly
         * the header as well (if not, we grab as needed).
         * This script will process the header to get subject, date and other
         * informations formatted to be displayed in the message list when needed
         */
        $i = 0;
        $j = 0;
        $mcount = count($messages);
        $end_pos = $start + $wcount;
        /*
         * For all entries outside of the view window, simply copy over
         * the messages, regardless if whether we have headers or not.
         */
        for ($i = 0; $i < $mcount; $i++) {
            $workit = false;
            if ((($j < $start) || ($j >= $end_pos)) && !empty($messages[$i]['header'])) {
                $workit = true;
            }
            if (($j >= $start) && ($j <= $end_pos)) {
                $workit = true;
            }

            if (!$workit) {
                $j++;
                continue;
            }
            /*
             * At this point, we are within the view window. So we need
             * headers for the message list.
             */
            if (empty($messages[$i]['header'])) {
                $messages[$i]['header'] = $this->mailRetrHeader($messages[$i]);
                $this->_addHeader($messages[$i], $messages[$i]['header']);

                if (($messages[$i]['localname'] ?? '') == '') {
                    $messages[$i]['localname'] = $this->_createLocalFname($messages[$i]);
                    $messages[$i]['flat'] = false;
                }
                $this->tdb->doMessage($messages[$i]);
            }
        }
        // Your own post, sent back by a list, is new mail: Sent does not count.
        if ($boxname != 'inbox' && $boxname != 'sent') {
            // Another program may move these to the inbox, where they must not count as spam. Only
            // that: a server may file a copy of arriving mail elsewhere, and filters must still run.
            $listed = array_filter($messages, fn ($msg) => !empty($msg['header']));
            $this->tdb->firstSeen(array_values(array_map(fn ($msg) => 'listed '.$this->_seenKey($msg), $listed)));
        }
        // also with nothing fresh: after an empty first listing, all that arrives is new
        if ($boxname == 'inbox' && ($listed || $this->_fresh) && $this->_applyFilters()) {
            $messages = array_values($this->tdb->getMessages($boxname, true));
        }
        return $messages;
    }

    /**
     * Run the user's filters, then the spam check, on mail that just arrived in the inbox
     * @return boolean Whether any message was moved, deleted or marked
     */
    protected function _applyFilters()
    {
        $fresh = [];
        foreach ($this->_fresh as $uidl) {
            $msg = $this->tdb->getMessage($uidl, 'inbox');
            if ($msg) {
                $fresh[$this->_seenKey($msg)] = $uidl;
            }
        }
        $this->_fresh = [];
        // The first time ever, all that the server lists is old mail: noted by id where the header
        // has not come yet. 'first' goes in with the rest, for two requests at once.
        $first = !$this->tdb->isSeen('first');
        if ($first) {
            $old = array_map(fn ($m) => empty($m['header']) ? 'old '.$m['uidl'] : $this->_seenKey($m),
                $this->tdb->getMessages('inbox'));
            $this->tdb->firstSeen([...array_values($old), 'first']);
        }
        $fresh = array_intersect_key($fresh, array_flip($this->tdb->firstSeen(array_keys($fresh))));
        $fresh = $first ? [] : array_filter($fresh, fn ($uidl) => !$this->tdb->isSeen("old $uidl"));
        $filters = $fresh ? $this->loadFilters() : [];
        $changed = false;
        foreach ($filters || !empty($this->prefs['spamlevel']) ? $fresh : [] as $uidl) {
            $msg = $this->tdb->getMessage($uidl, 'inbox');
            if (!$msg) {
                continue;
            }
            // read or listed elsewhere, so likely moved back; asked before a filter can mark it
            $back = $this->isFlagSet($msg, 'seen') || $this->tdb->isSeen('listed '.$this->_seenKey($msg));
            foreach ($filters as $filter) {
                if (!$this->_filterMatches($filter, $msg)) {
                    continue;
                }
                $changed = true;
                if ($filter['type'] == FL_TYPE_MARK_READ) {
                    $this->mailSetFlag($msg, 'seen', '+');
                } elseif ($filter['type'] == FL_TYPE_DELETE) {
                    // always by way of the trash, so a wrong match can be undone
                    $this->mailDeleteMsg($msg, true);
                    continue 2;     // the filter had its say, even if it failed
                } elseif ($filter['type'] == FL_TYPE_MOVE && isset($this->tdb->folders[$filter['moveto']])) {
                    $this->mailMoveMsg($msg, $filter['moveto']);
                    continue 2;
                }
            }
            if (!$back && $this->_isSpam($msg)) {
                $changed = true;
                if ($this->mailMoveMsg($msg, 'spam')) {
                    $this->havespam = true;
                }
            }
        }
        if ($changed) {
            $this->mailExpunge();
            $this->tdb->syncMessages();
        }
        return $changed;
    }

    /** Whether the mail server marked it as spam, going by the user's spam level (0: never) */
    protected function _isSpam($msg)
    {
        $level = (int) ($this->prefs['spamlevel'] ?? 0);
        if ($level <= 0) {
            return false;
        }
        foreach ($this->_spamregex as $spamregex) {
            if (preg_match("/$spamregex/i", (string) ($msg['subject'] ?? ''))) {
                return true;
            }
        }
        preg_match('|[*+]+|', $msg['headers']['x-spam-level'] ?? '', $matches);
        return strlen($matches[0] ?? '') >= $level;
    }

    protected function _filterMatches($filter, $msg)
    {
        $match = (string) ($filter['match'] ?? '');
        if ($match == '') {
            return false;
        }
        switch ($filter['field']) {
            case FL_FIELD_FROM:
            case FL_FIELD_TO:
                foreach ($this->getNames($msg['headers'][$filter['field'] == FL_FIELD_FROM ? 'from' : 'to'] ?? '') as $a) {
                    // a whole address must not also catch longer ones that end the same
                    if (PHPMailer::validateAddress($match) ? !strcasecmp($a['mail'], $match)
                        : mb_stripos($a['name'].' '.$a['mail'], $match) !== false) {
                        return true;
                    }
                }
                return false;
            case FL_FIELD_SUBJECT:
                return mb_stripos($msg['subject'], $match) !== false;
            case FL_FIELD_HEADER:
                return mb_stripos($msg['header'], $match) !== false;
        }
        return false;
    }

    /**
     * Put our id in the header of the copy we keep, for _scanFolder() to find,
     * in place of any such header the sender may have put there
     */
    protected function _markHeader($header, $uidl)
    {
        $header = preg_replace('/^X-(TLN|UM)-[^\r\n]*(\r?\n[ \t][^\r\n]*)*(\r?\n|$)/mi', '', trim($header));
        return rtrim($header)."\r\nX-TLN-UIDL: ".$uidl;
    }

    /**
     * Parse a header fetched from the server into a message
     *
     * The header is the sender's: it must not choose our id for the message,
     * nor say whether it has been read.
     */
    protected function _addHeader(&$msg, $header)
    {
        if ($msg['folder'] == 'inbox') {
            $this->_fresh[] = $msg['uidl'];
        }
        $keep = array_intersect_key($msg, ['uidl' => 1, 'flags' => 1, 'unread' => 1]);
        self::add2me($msg, $this->parseHeaders($header));
        $msg = array_filter($keep, fn ($v) => $v !== null) + $msg;
    }

    /**
     * Fetch the headers that are still missing, many at a time
     */
    protected function _imapFillHeaders($boxname, &$messages)
    {
        $need = [];
        foreach ($messages as $i => $msg) {
            if (empty($msg['header']) && !$msg['islocal']) {
                $need[$msg['uid']] = $i;
            }
        }
        $imap = $need ? $this->_imapReady() : null;
        foreach ($imap ? array_chunk(array_keys($need), 200) : [] as $uids) {
            foreach ($imap->headers($this->_imapName($boxname), $uids) ?: [] as $uid => $header) {
                $msg = &$messages[$need[$uid]];
                $this->_addHeader($msg, rtrim($header));
                $msg['localname'] = $this->_createLocalFname($msg);
                $msg['flat'] = false;
                $this->tdb->doMessage($msg);
                unset($msg);
            }
        }
    }

    protected function _mailListBoxesImap($boxname = '')
    {
        $imap = $boxname == '*' ? $this->_imapReady() : null;
        $names = $imap ? $imap->folders() : false;
        if ($names === false) {
            return $this->tdb->folders;
        }
        $this->_imapName('trash');  // loads the system folder names
        if ($this->_imap_system === null) {
            return $this->tdb->folders;
        }
        $system = array_flip($this->_imap_system);
        // A name we made up for a server folder stays with it for as long as it exists.
        $given = [];
        foreach ($this->tdb->folders as $name => $folder) {
            if (!empty($folder['prefix']) && in_array($folder['prefix'], $names, true)) {
                $given[$folder['prefix']] = (string) $name;
            }
        }
        $here = [];
        foreach ($names as $server) {
            $name = $server;
            $prefix = '';
            if (!strcasecmp($name, 'INBOX')) {
                $name = 'inbox';
            } elseif (isset($system[$name])) {
                $name = $system[$name];
            } elseif (isset($given[$server])) {
                $name = $given[$server];
                $prefix = $server;
            } else {
                $name = $this->fixPrefix($name, false);
                if (isset($this->_imap_system[$name]) || in_array($name, $given, true)) {
                    $prefix = $server;
                    do {
                        $name .= self::SERVER_SUFFIX;
                    } while (in_array($this->fixPrefix($name, true), $names, true) || in_array($name, $given, true));
                }
            }
            $here[$name] = true;
            if (empty($this->tdb->folders[$name])) {
                $this->tdb->newFolder(['name' => $name, 'prefix' => $prefix]);
            } elseif (($this->tdb->folders[$name]['prefix'] ?? '') !== $prefix) {
                // the name stands for another folder now: what we listed under it does not
                $this->_dropListed($name);
                $this->tdb->updateFolderField($name, 'prefix', $prefix);
                $this->makeStale($name);
            }
            $this->_mkdir($this->userfolder.$this->getBoxDir($name));
        }
        foreach (array_keys($this->tdb->folders) as $name) {
            // a directory that is still unread may hold the only copy of its mail
            if (isset($here[$name]) || $this->isSystemFolder($name) || !$this->_scanOld($name)) {
                continue;
            }
            $rows = $this->tdb->getMessages($name, true);
            $cached = [];
            foreach ($rows as $msg) {
                if (!$msg['islocal']) {
                    $cached[$msg['localname']] = true;
                }
            }
            // the disk decides: a database that cannot be read looks empty
            if (!in_array(true, array_column($rows, 'islocal'))
                && !$this->_holdsMail($this->userfolder.$this->getBoxDir($name), $cached)) {
                $this->_mailDeleteBoxPop($name);
                $this->tdb->delFolder($name);
            } else {
                // kept for its mail: it must not stand for any server folder now
                $this->_dropListed($name);
                $this->tdb->updateFolderField($name, 'prefix', self::NOT_ON_SERVER);
            }
        }
        return $this->tdb->folders;
    }

    /**
     * Whether a message file below $dir is not one of $cached, or a part of it cannot be read
     * @param array<string, true> $cached File names of copies of server mail
     */
    private function _holdsMail($dir, $cached)
    {
        if (!is_dir($dir)) {
            return false;
        }
        $entries = @scandir($dir);
        if ($entries === false) {
            return true;
        }
        foreach (array_diff($entries, ['.', '..']) as $entry) {
            $path = "$dir/$entry";
            // removing a link removes nothing behind it
            if (!is_link($path) && (is_dir($path) ? $this->_holdsMail($path, $cached)
                : str_ends_with($entry, $this->suffix) && !isset($cached[$entry]))) {
                return true;
            }
        }
        return false;
    }

    /** Forget what was listed from the server under a folder name, not what is only here */
    private function _dropListed($name)
    {
        foreach ($this->tdb->getMessages($name, true) as $msg) {
            if (!$msg['islocal']) {
                $this->_dropLocal($msg);
            }
        }
    }

    public function _mailListBoxesPop($boxname = '')
    {
        return $this->tdb->folders;
    }
    /**
     * List available emailboxes
     * @param  string $boxname If specific name or glob
     * @return array
     */
    public function mailListBoxes($boxname = '')
    {
        if ($this->mail_protocol == IMAP) {
            return $this->_mailListBoxesImap($boxname);
        } else {
            return $this->_mailListBoxesPop($boxname);
        }
    }

    /**
     * Create a specific default emailbox
     * @param  string  $boxname Emailbox name to create
     * @return boolean
     */
    public function mailCreateBox($boxname)
    {
        $boxname = trim($boxname);
        if (in_array($boxname, ['', '.', '..'], true) || isset($this->tdb->folders[$boxname])
            || in_array(strtolower($boxname), $this->tdb->requiredDirs(), true)) {
            return false;
        }
        if ($this->mail_protocol == IMAP) {
            $imap = $this->_imapReady();
            if (!$imap || !$imap->createFolder($this->fixPrefix($boxname, true))) {
                return false;
            }
        }
        if (!$this->tdb->newFolder(['name' => $boxname])) {
            return false;
        }
        $this->_mkdir($this->userfolder.$this->getBoxDir($boxname));
        return true;
    }

    private function _mailDeleteBoxImap($boxname)
    {
        if (($this->tdb->folders[$boxname]['prefix'] ?? '') === self::NOT_ON_SERVER) {
            return $this->_mailDeleteBoxPop($boxname) || true;
        }
        $imap = $this->_imapReady();
        if (!$imap) {
            return false;
        }
        $box = $this->_imapName($boxname);
        // another program may have made it the sent or trash folder since it was listed
        if ($this->_imap_system === null || in_array($box, $this->_imap_system, true)) {
            return false;
        }
        return $imap->deleteFolder($box) && ($this->_mailDeleteBoxPop($boxname) || true);
    }

    private function _mailDeleteBoxPop($boxname)
    {
        // must be a directory of its own, right below the user's
        $dir = realpath($this->userfolder.$this->getBoxDir($boxname));
        if (!$dir || !is_dir($dir) || dirname($dir) !== realpath($this->userfolder)
            || in_array(strtolower(basename($dir)), $this->tdb->requiredDirs(), true)) {
            return false;
        }
        $this->_rmDirR($dir);
        return true;
    }

    /**
     * Delete a specific default emailbox
     * @param  string  $boxname Emailbox name to delete
     * @return boolean
     */
    public function mailDeleteBox($boxname)
    {
        if (!isset($this->tdb->folders[$boxname]) || $this->isSystemFolder($boxname)) {
            return false;
        }
        if ($this->mail_protocol == IMAP) {
            $ret = $this->_mailDeleteBoxImap($boxname);
        } else {
            $ret = $this->_mailDeleteBoxPop($boxname);
        }
        if ($ret == false) {
            $this->triggerError("Cannot delete $boxname", __FUNCTION__, __LINE__);
            return false;
        }
        return $this->tdb->delFolder($boxname);
    }

    private function _mailSaveMessageImap($boxname, $message, $flags = '')
    {
        $imap = $this->_imapReady();
        if (!$imap) {
            return false;
        }
        $names = [];
        foreach ($this->flags as $name => $flag) {
            if (stripos($flags, $flag) !== false) {
                $names[] = $name;
            }
        }
        // better saved under our own name than not at all
        $box = $this->_imapName($boxname) ?: $this->fixPrefix($boxname, true);
        $ok = $imap->append($box, $message, $names)
            || ($imap->createFolder($box) && $imap->append($box, $message, $names));
        $this->makeStale($boxname);
        return $ok;
    }

    /**
     * Save raw email message to specific emailbox
     * @param  string  $boxname Emailbox name to save to
     * @param  string  $message Message to save
     * @param  string  $flags
     * @return boolean
     */
    public function mailSaveMessage($boxname, $message, $flags = '')
    {
        if ($this->mail_protocol == IMAP) {
            return $this->_mailSaveMessageImap($boxname, $message, $flags);
        }
        $email = $this->fetchStructure($message);
        $email['header'] = trim($email['header']);
        $msg = $this->parseHeaders($email['header']);
        $msg['folder'] = $boxname;
        $msg['flat'] = false;
        $msg['islocal'] = true;
        $msg['iscached'] = true;
        $msg['flags'] = $flags;
        $this->_mailGetUidl($msg);
        if (stripos($msg['header'], 'X-TLN-UIDL') === false) {
            $msg['header'] .= "X-TLN-UIDL: {$msg['uidl']}";
            $msg['headers']['x-tln-uidl'] = $msg['uidl'];
        }
        $msg['localname'] = $this->_createLocalFname($msg);
        [$filename, $dir] = $this->getPath($msg);
        $this->_mkdir($dir);
        $content = $email['header']."\r\n\r\n".$this->blob($email['body'], false);
        $msg['size'] = strlen($content);
        unset($email);
        return $this->saveFile($filename, $content) && $this->tdb->newMessage($msg, true);
    }

    /**
     * See if Flag is is
     * @param array $msg Message to check
     * @param string $flag Flag to look for
     * @return boolean
     */
    public function isFlagSet($msg, $flag)
    {
        return stristr($msg['flags'], $this->flags[$flag]) !== false;
    }

    /**
     * The marks beside a message in a list
     * @return array{status: string, attach: bool, priority: string}
     */
    public function rowState(array $msg): array
    {
        return [
            'status' => match (true) {
                !empty($msg['unread']) => 'unread',
                $this->isFlagSet($msg, 'answered') => 'answered',
                $this->isFlagSet($msg, 'forwarded') => 'forwarded',
                default => 'read',
            },
            'attach' => !empty($msg['attach']),
            'priority' => match ((int) ($msg['headers']['priority'] ?? 3)) {
                1, 2 => 'high',
                4, 5 => 'low',
                default => '',
            },
        ];
    }

    /**
     * Set flags on specific email message
     * @param  string  $msg      Email message to set flag for
     * @param  string  $flagname Flag to set
     * @param  string  $flagtype Set + or Unset -
     * @param  boolean $sync_unread Sync the folders db
     * @return boolean
     */
    public function mailSetFlag(&$msg, $flagname, $flagtype = '+', $sync_unread = true)
    {
        $lflagname = strtolower($flagname);
        if (!isset($this->flags[$lflagname])) {
            $this->triggerError("unknown flag: $flagname", __FUNCTION__, __LINE__);
            return false;
        }
        $flagname = strtoupper($this->flags[$lflagname]);
        if ($flagtype == '+' && $this->isFlagSet($msg, $lflagname)) {
            return true;
        }
        if ($flagtype == '-' && !$this->isFlagSet($msg, $lflagname)) {
            return true;
        }

        if ($this->mail_protocol == IMAP && !$msg['islocal']) {
            $imap = $this->_imapFor($msg);
            if (!$imap || !$imap->setFlag($this->_imapName($msg['folder']), (int) $msg['uid'], $lflagname, $flagtype == '+')) {
                return false;
            }
        }
        $strFlags = trim(strtoupper($msg['flags']));

        $flags = [];
        if (!empty($strFlags)) {
            $flags = array_unique(preg_split('|\s+|', $strFlags));
        }
        if ($flagtype == '+') {
            if (!in_array($flagname, $flags)) {
                $flags[] = $flagname;
            }
        } else {
            $pos = false;
            foreach ($flags as $key => $value) {
                if (strtoupper($value) == $flagname) {
                    $pos = $key;
                    break;
                }
            }
            if ($pos !== false) {
                unset($flags[$pos]);
            }
        }

        $flags = join(' ', $flags);
        $msg['flags'] = $flags;
        if ($lflagname != 'seen') {
            $this->tdb->doMessage($msg, ['flags']);
        } else {
            /* We need to update the unread fields */
            if ($flagtype == '+') {
                $msg['unread'] = false;
                $n = $this->tdb->folders[$msg['folder']]['unread'] - 1;
                if ($n < 0) {
                    $n = 0;
                }
            } else {
                $msg['unread'] = true;
                $n = $this->tdb->folders[$msg['folder']]['unread'] + 1;
            }
            $this->tdb->doMessage($msg, ['flags', 'unread']);
            if ($sync_unread) {
                $this->tdb->updateFolderField($msg['folder'], 'unread', $n);
            }
        }

        return true;
    }

    /**
     * Disconnect/logout from Email server
     * @return boolean
     */
    public function mailDisconnect()
    {
        if ($this->mailConnected()) {
            if ($this->mail_protocol == IMAP) {
                $this->mailExpunge();
                $this->_imap->close();
                $this->_imap = null;
                $this->_authenticated = false;
                return true;
            }
            $this->mailSendCommand('QUIT', ['autolog' => false]);
            $this->mailReadResponse();
            $this->_popDrop();
            //usleep(500);
            return true;
        } else {
            return false;
        }
    }

    /**
     * EXPUNGE email from Email server
     * @return boolean
     */
    public function mailExpunge()
    {
        $ok = true;
        foreach ($this->_imap_deleted as $box => $uids) {
            $imap = $this->_imapReady();
            $ok = $imap && $imap->expunge($box, $uids) && $ok;
        }
        $this->_imap_deleted = [];
        return $ok;
    }

    /*
     * Use the optional POP3 CAPA command to determine
     * what extensions the pop server supports. Returns
     * a hash of supported options.
     */
    protected function _mailCapaPop()
    {
        $capa = [];
        $this->mailSendCommand('CAPA', ['autolog' => false]);
        $buffer = $this->mailReadResponse();
        if ($this->mailOkResp($buffer)) {
            while (!self::_feof($this->_mail_connection)) {
                $buffer = trim($this->mailReadResponse());
                if ($buffer === '' || $buffer[0] == '.') {
                    break;
                }
                $a = preg_split("|\s+|", $buffer);
                foreach ($a as $val) {
                    $capa[$val] = 1;
                }
            }
        }
        return $capa;
    }

    /**
     * Load CAPA(BILITY) output of POP3/IMAP server
     * @return void ($this->capabilities[] is loaded)
     */
    public function mailCapa()
    {
        $close = false;
        if (!$this->mailConnected()) {
            $this->mailConnect();
            $close = true;
        }
        if ($this->mail_protocol == IMAP) {
            $imap = $this->_imapReady();
            $capa = $imap ? array_fill_keys($imap->capabilities(), 1) : [];
        } else {
            $capa = $this->_mailCapaPop();
        }
        if ($close) {
            $this->mailDisconnect();
        }
        // In case we do this before and after login (eg: IMAP
        // with Dovecot), we merge with the old settings
        $this->capabilities = array_merge($this->capabilities, $capa);
        // and honor config'ed overrides
        foreach ($this->config['capa_override'] as $key => $value) {
            if ($value !== null) {
                $this->capabilities[$key] = $value;
            }
        }
    }

    /**
     * Get the UIDL for the specified message.
     *
     * If the server does not provide for the UIDL command,
     * then we generate our own by reading the message
     * headers and using the Message-ID, Date and Subject
     * headers to craft one.
     * @param  array  $msg
     * @param boolean $update True if we want to update the db
     * @return string
     */
    protected function _mailGetUidl(&$msg, $update = true)
    {
        if (!empty($msg['uidl'])) {
            return $msg['uidl'];
        }
        $id = $msg['mnum'] ?? '';
        if (!empty($this->capabilities['UIDL']) && empty($msg['islocal'])) {
            $this->mailSendCommand("UIDL $id");
            $buffer = $this->mailReadResponse();
            [$resp, $num, $uidl] = array_pad(preg_split("|\s+|", $buffer), 3, null);
            if ($resp == '+OK') {
                $msg['uidl'] = self::md5($uidl);
            }
            // If we DON'T get the OK response, we drop through
        }
        if (!empty($msg['uidl'])) {
            return $msg['uidl'];
        } elseif (!empty($msg['subject']) && !empty($msg['date']) && !empty($msg['message-id'])) {
            $msg['uidl'] = self::md5(trim($msg['subject'].$msg['date'].$msg['message-id']));
        } else {
            /* try to grab from header */
            if (!$msg['islocal']) {
                $header = $this->_mailRetrHeaderPop($msg);
            } else {
                if (file_exists($msg['localname'])) {
                    $email = $this->readFile($msg['localname']);
                    $email = $this->fetchStructure($email);
                    $header = $email['header'];
                } else {
                    $msg['uidl'] = self::md5(trim($msg['subject'].$msg['date'].$msg['message-id']).self::uniqID());
                    return $msg['uidl'];
                }
            }
            if ($header == '') {
                $msg['uidl'] = self::md5(self::uniqID());
                return $msg['uidl'];
            }
            $mail_info = $this->parseHeaders($header);
            self::add2me($msg, $mail_info);
            if ($update) {
                $this->tdb->doMessage($msg);
            }
            if (!empty($mail_info['uidl'])) {
                return $mail_info['uidl'];
            }
            $msg['uidl'] = self::md5(trim($msg['subject'].$msg['date'].$msg['message-id']));
        }
        if (empty($msg['uidl'])) {
            $msg['uidl'] = self::md5(trim($msg['subject'].$msg['date'].$msg['message-id']).self::uniqID());
        }
        return $msg['uidl'];
    }

    /**
     * Cleanup a set of directorys
     * @param  string  $userfolder The user's local webmail directory
     * @param  boolean $logout     TRUE if we also perform logout cleanups
     * @return void
     */
    public function cleanupDirs($userfolder, $logout = false)
    {
        if (!empty($this->prefs['keep_on_server'])) {
            /*
             * What we hold of the server's mail is only a cache. With POP3
             * that is the inbox; with IMAP it is every folder.
             */
            $folders = $this->mail_protocol == IMAP ? array_keys($this->tdb->folders) : ['inbox'];
            foreach ($folders as $folder) {
                $this->_dropCache($folder);
            }
        }

        if ($logout) {
            if ($this->mail_protocol == IMAP) {
                if (!$this->mailConnect()) {
                    $this->redirectAndExit('index.php?err=1', true);
                }
                if (!$this->mailAuth()) {
                    $this->redirectAndExit('index.php?err=0');
                }
            }
            foreach (['empty_trash' => 'trash', 'empty_spam' => 'spam'] as $pref => $folder) {
                if (!empty($this->prefs[$pref])) {
                    $this->emptyFolder($folder);
                }
            }
            $this->mailDisconnect();
        }
    }

    /**
     * Forget the messages of a folder that are still on the server
     * Those that live only here (islocal) stay.
     */
    protected function _dropCache($folder)
    {
        foreach ($this->tdb->getMessages($folder, true) as $msg) {
            if (!$msg['islocal'] && $msg['iscached']) {
                $this->_dropLocal($msg);
            }
        }
        $this->tdb->delCached($folder);
        $this->makeStale($folder);
    }

    /**
     * Delete every message in a folder
     * @param string $folder
     * @return boolean
     */
    public function emptyFolder($folder)
    {
        if ($this->mail_protocol == IMAP) {
            $this->makeStale($folder);
        }
        $ok = true;
        foreach ($this->mailListMsgs($folder) as $msg) {
            $ok = $this->mailDeleteMsg($msg) && $ok;
        }
        return $this->mailExpunge() && $ok;
    }

    /**
     * If we are past the "check for new mail" deadline,
     * we call this to poll for new messages for all
     * emailboxes/folders and then update the folders DB
     * as needed.
     */
    public function refreshFolders()
    {
        $wasstale = false;
        $boxes = $this->mailListBoxes();
        foreach ($boxes as $folder => $f) {
            if ($this->iamStale($folder)) {
                $this->mailListMsgs($folder);
                $wasstale = true;
                $this->unStale($folder);
            }
        }
        if ($wasstale) {
            /*
             * Now is as good a time as whenever to poll the DB log
             */
            [$ok, $log] = $this->tdb->status();
            if (!$ok) {
                foreach ($log as $l) {
                    $this->debugMsg($l, __FUNCTION__, __LINE__);
                }
            }
        }
    }

    /**
     * See if the folder info is "stale" (ie: time to check for new messages)
     * @param string $folder Folder to check
     * @return bool
     */
    public function iamStale($folder)
    {
        return (($this->tdb->folders[$folder]['refreshed'] ?? 0) < ($this->_now - ($this->prefs['refresh_time'] * 60)));
    }

    /**
     * Reset refreshed field and make the folder no longer "stale"
     * @param string $folder Folder to check
     * @return bool
     */
    public function makeStale($folder)
    {
        $this->tdb->updateFolderField($folder, 'refreshed', 0);
    }

    public function unStale($folder)
    {
        $this->tdb->folders[$folder]['refreshed'] = $this->_now;
        $this->tdb->updateFolderField($folder, 'refreshed');
    }

    /**
     * How many messages are unread, for the folder list on every page
     * @param string $current The open folder
     * @param array<string, array{n: int|null, at: int}> $cache What the last call returned to keep
     * @return array{0: array<string, int>, 1: array<string, array{n: int|null, at: int}>}
     *         Folder => count, without the folders it is not known for, and what to keep;
     *         there n is null for a folder that the server gave no number for, and '' is
     *         there if the server could not be reached
     */
    public function railCounts(string $current, array $cache, int $now): array
    {
        $counts = $ask = [];
        $cache = array_filter($cache, fn ($kept) => $now - $kept['at'] < $this->prefs['refresh_time'] * 60);
        $keep = array_intersect_key($cache, ['' => true]);
        foreach ($this->tdb->folders as $name => $row) {
            if ($this->mail_protocol != IMAP || ($row['prefix'] ?? '') === self::NOT_ON_SERVER) {
                $counts[$name] = (int) $row['unread'];
            } elseif ((string) $name === $current) {
                // 0 is also what a folder has that was never listed
                if ($row['unread'] || !empty($row['refreshed'])) {
                    $counts[$name] = (int) $row['unread'];
                }
            } elseif (isset($cache[$name])) {
                $keep[$name] = $cache[$name];
            } elseif ($name !== '') {
                $ask[] = (string) $name;
            }
        }
        foreach ($ask && !isset($keep['']) ? $this->_askUnseen($ask) : [] as $name => $n) {
            $keep[$name] = ['n' => $n, 'at' => $now];
        }

        return [$counts + array_filter(array_map(fn ($kept) => $kept['n'], $keep), is_int(...)), $keep];
    }

    /**
     * @param string[] $names
     * @return array<string, int|null> Null if the server gives no number, and for '' if it could not be reached;
     *                                 without those there was no time for
     */
    private function _askUnseen(array $names): array
    {
        $counts = [];
        // @ would not keep a lost connection out of the log: our error handler is called all the same
        set_error_handler(fn () => true);
        try {
            $imap = $this->_imapReady();
            $end = microtime(true) + self::ASK_SECONDS;     // from here, so that each page gets one count at least
            foreach ($names as $name) {
                if ($counts && microtime(true) >= $end) {
                    break;
                }
                $box = $imap?->connected() ? $this->_imapName($name) : '';
                if ($box === '') {
                    break;      // connection lost, or the server does not list its folders
                }
                $n = $imap->unseen($box);
                if ($n !== false || $imap->connected()) {
                    $counts[$name] = $n === false ? null : $n;
                }
            }
            if (!$imap?->connected()) {
                $counts[''] = null;
            }
        } finally {
            restore_error_handler();
        }

        return $counts;
    }

    /**
     * The folder list on every page: system folders first, then the others by name
     * @param string $current The open folder
     * @param array<string, int> $counts From railCounts()
     */
    public function railFolders(string $current, array $counts): array
    {
        $order = array_flip(['inbox', 'sent', 'drafts', 'spam', 'trash']);
        $list = [];
        foreach ($this->tdb->folders as $name => $row) {
            $name = (string) $name;
            $list[] = [
                'name' => $name,
                'display' => extended_name($name),
                'system' => (bool) $this->isSystemFolder($name),
                'current' => $name === $current,
                'count' => (int) $row['count'],
                'unread' => $counts[$name] ?? null,
                'link' => 'process.php?folder='.urlencode($name),
            ];
        }
        $place = fn ($f) => $f['system'] ? $order[$f['name']] ?? count($order) : PHP_INT_MAX;
        usort($list, fn ($a, $b) => $place($a) <=> $place($b) ?: strcasecmp($a['name'], $b['name']));

        return $list;
    }

    /**
     * @param int $used Bytes
     * @param int $limit Bytes, 0 for no limit
     * @return array{enabled: bool, percent: int, used: string, limit: string, exceeded: bool}
     */
    public static function quotaState(int $used, int $limit): array
    {
        return [
            'enabled' => $limit > 0,
            'percent' => $limit > 0 ? (int) min(100, ceil(max(0, $used) * 100 / $limit)) : 0,
            'used' => self::bytes2bkmg($used),
            'limit' => self::bytes2bkmg($limit),
            'exceeded' => $limit > 0 && $used >= $limit,
        ];
    }

    /**
     * The people in a message who are not in the address book
     * @param array $book From loadAddressBook()
     * @return array<int, array{name: string, mail: string, index: int}>
     */
    public function newContacts(array $msg, array $book): array
    {
        $known = [];
        foreach ($book as $card) {
            $known[strtolower((string) VCard::read($card)?->first('email'))] = true;
        }

        $list = [];
        foreach (['from', 'to', 'cc'] as $field) {
            foreach ($this->getNames($msg['headers'][$field] ?? '') as $a) {
                $mail = strtolower($a['mail']);
                if (!isset($known[$mail]) && \PHPMailer\PHPMailer\PHPMailer::validateAddress($a['mail'])) {
                    $known[$mail] = true;
                    $a['index'] = count($list);
                    $list[] = $a;
                }
            }
        }

        return $list;
    }

    /**
     * The senders of a message that no filter deletes yet
     * @param array $filters From loadFilters()
     * @return array<int, array{name: string, mail: string, index: int}>
     */
    public function blockable(array $msg, array $filters): array
    {
        $blocked = [];
        foreach ($filters as $f) {
            if ($f['type'] == FL_TYPE_DELETE && $f['field'] == FL_FIELD_FROM) {
                $blocked[strtolower($f['match'])] = true;
            }
        }

        $list = [];
        foreach ($this->getNames($msg['headers']['from'] ?? '') as $from) {
            // anything else would be matched as part of an address, and could hit everyone
            if (\PHPMailer\PHPMailer\PHPMailer::validateAddress($from['mail']) && !isset($blocked[strtolower($from['mail'])])) {
                $from['index'] = count($list);
                $list[] = $from;
            }
        }

        return $list;
    }
}
