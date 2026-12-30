<?php

/*
 * A fork made for Telaen, derived from and based on the Roundcube Webmail
 * IMAP client, which is based on the Iloha IMAP Library. Changed since
 * 2026-12: see telaen/docs/NOTICE.txt.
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
 * PHP based wrapper class to connect to an IMAP server
 */
class ImapConnection
{
    public $error;
    public $errornum;
    public $result;
    public $resultcode;
    public $selected;
    public $data = [];
    public $flags = [
        'SEEN' => '\Seen',
        'DELETED' => '\Deleted',
        'ANSWERED' => '\Answered',
        'DRAFT' => '\Draft',
        'FLAGGED' => '\Flagged',
        'FORWARDED' => '$Forwarded',
        'MDNSENT' => '$MDNSent',
        '*' => '\*',
    ];

    protected $fp;
    protected $cmd_tag;
    protected $cmd_num = 0;
    protected $prefs = [];
    protected $logged = false;
    protected $capability = [];
    protected $capability_read = false;

    public const ERROR_OK = 0;
    public const ERROR_NO = -1;
    public const ERROR_BAD = -2;
    public const ERROR_BYE = -3;
    public const ERROR_UNKNOWN = -4;
    public const ERROR_COMMAND = -5;
    public const ERROR_READONLY = -6;

    public const COMMAND_NORESPONSE = 1;
    public const COMMAND_CAPABILITY = 2;
    public const COMMAND_LASTLINE = 4;

    /**
     * Send simple (one line) command to the connection stream
     *
     * @param string $string Command string
     * @param bool   $endln  True if CRLF need to be added at the end of command
     *
     * @return int|false Number of bytes sent, False on error
     */
    protected function putLine($string, $endln = true)
    {
        if (!$this->fp) {
            return false;
        }

        if ($endln) {
            $string .= "\r\n";
        }

        $res = fwrite($this->fp, $string);

        if ($res === false) {
            $this->closeSocket();
        }

        return $res;
    }

    /**
     * Send command to the connection stream with Command Continuation
     * Requests (RFC3501 7.5) and LITERAL+ (RFC2088) and LITERAL- (RFC7888) support.
     *
     * @param string $string Command string
     * @param bool   $endln  True if CRLF need to be added at the end of command
     *
     * @return int|false Number of bytes sent, False on error
     */
    protected function putLineC($string, $endln = true)
    {
        if (!$this->fp) {
            return false;
        }

        $res = 0;
        $position = 0;
        $len = 0;

        while (preg_match('/\{([0-9]+)\}\r\n/m', $string, $matches, \PREG_OFFSET_CAPTURE, $position + $len) === 1) {
            $match = $matches[0][0]; // the whole match
            $match_position = $matches[0][1]; // position of the match
            $match_len = strlen($match); // length of the whole match
            $len = (int) $matches[1][0]; // length of the next literal

            // LITERAL+/LITERAL- support
            $literal_plus = !empty($this->prefs['literal+']) || (!empty($this->prefs['literal-']) && $len <= 4096);

            if ($literal_plus) {
                $match = str_replace('}', '+}', $match);
            }

            $line = substr($string, $position, $match_position - $position) . $match;

            $bytes = $this->putLine($line, false);
            if ($bytes === false) {
                return false;
            }

            $res += $bytes;

            if (!$literal_plus) {
                $line = $this->readLine(1000);
                // handle error in command
                if (!isset($line[0]) || $line[0] != '+') {
                    return false;
                }
            }

            $position = $match_position + $match_len;
        }

        if ($endln) {
            $string .= "\r\n";
        }

        if ($position < strlen($string)) {
            $bytes = $this->putLine($position ? substr($string, $position) : $string, false);
            if ($bytes === false) {
                return false;
            }

            $res += $bytes;
        }

        return $res;
    }

    /**
     * Reads line from the connection stream
     *
     * @param int $size Buffer size
     *
     * @return string Line of text response, empty if it was cut off
     */
    protected function readLine($size = 1024)
    {
        $line = '';

        do {
            if ($this->eof()) {
                return '';
            }

            $buffer = fgets($this->fp, $size);

            if ($buffer === false) {
                $this->closeSocket();
                return '';
            }

            $line .= $buffer;
        } while (substr($buffer, -1) != "\n");

        return $line;
    }

    /**
     * Reads a line of data from the connection stream including all
     * string continuation literals.
     *
     * @param int $size Buffer size
     *
     * @return string Line of text response, empty if it was cut off at a literal
     */
    protected function readFullLine($size = 1024)
    {
        $line = $this->readLine($size);

        // include all string literals untile the real end of "line"
        while (preg_match('/\{([0-9]+)\}\r\n$/', $line, $m)) {
            $data = $this->readBytes($m[1]);
            $rest = strlen($data) < $m[1] ? '' : $this->readLine($size);

            if ($rest === '') {
                $this->closeSocket();
                return '';
            }

            $line .= $data;
            $line .= $rest;
        }

        return $line;
    }

    /**
     * Reads specified number of bytes from the connection stream
     *
     * @param int $bytes Number of bytes to get
     *
     * @return string Response text, shorter if the server stopped sending
     */
    protected function readBytes($bytes)
    {
        $data = '';
        $timeouts = 0;

        while (strlen($data) < $bytes && $timeouts < 2 && !$this->eof()) {
            $d = (string) fread($this->fp, $bytes - strlen($data));
            $timeouts = $d === '' ? $timeouts + 1 : 0;
            $data .= $d;
        }

        return $data;
    }

    /**
     * Reads complete response to the IMAP command
     *
     * @param string $untagged Will be filled with untagged response line(s)
     *
     * @return string Response text
     */
    protected function readReply(&$untagged = null)
    {
        $untagged_lines = [];

        while (true) {
            $line = trim($this->readLine(1024));
            // store untagged response lines
            if (isset($line[0]) && $line[0] == '*') {
                $untagged_lines[] = $line;
            } else {
                break;
            }
        }

        $untagged = count($untagged_lines) > 0 ? implode("\n", $untagged_lines) : null;

        return $line;
    }

    /**
     * Response parser.
     *
     * @param string $string     Response text
     * @param string $err_prefix Error message prefix
     *
     * @return int Response status
     */
    protected function parseResult($string, $err_prefix = '')
    {
        if ($string === '' && $this->eof()) {
            $this->error = ($err_prefix ?: '') . 'Connection error';
            return $this->errornum = self::ERROR_UNKNOWN;
        }

        if (preg_match('/^[a-z0-9*]+ (OK|NO|BAD|BYE)(.*)$/i', trim($string), $matches)) {
            $res = strtoupper($matches[1]);
            $str = trim($matches[2]);

            if ($res == 'OK') {
                $this->errornum = self::ERROR_OK;
            } elseif ($res == 'NO') {
                $this->errornum = self::ERROR_NO;
            } elseif ($res == 'BAD') {
                $this->errornum = self::ERROR_BAD;
            } elseif ($res == 'BYE') {
                $this->closeSocket();
                $this->errornum = self::ERROR_BYE;
            }

            if ($str) {
                $str = trim($str);
                // get response string and code (RFC5530)
                if (preg_match('/^\[([a-z-]+)\]/i', $str, $m)) {
                    $this->resultcode = strtoupper($m[1]);
                    $str = trim(substr($str, strlen($m[1]) + 2));
                } else {
                    $this->resultcode = null;
                    // parse response for [APPENDUID 1204196876 3456]
                    if (preg_match('/^\[APPENDUID [0-9]+ ([0-9]+)\]/i', $str, $m)) {
                        $this->data['APPENDUID'] = $m[1];
                    }
                    // parse response for [COPYUID 1204196876 3456:3457 123:124]
                    elseif (preg_match('/^\[COPYUID [0-9]+ ([0-9,:]+) ([0-9,:]+)\]/i', $str, $m)) {
                        $this->data['COPYUID'] = [$m[1], $m[2]];
                    }
                }

                $this->result = $str;

                if ($this->errornum != self::ERROR_OK) {
                    $this->error = $err_prefix ? $err_prefix . $str : $str;
                }
            }

            return $this->errornum;
        }

        return self::ERROR_UNKNOWN;
    }

    /**
     * Reads server reply expecting a command continuation response
     *
     * @param string $reply The reply line
     *
     * @return int Response status
     */
    protected function expectReadyResponse(&$reply = ''): int
    {
        $reply = $this->readReply();

        if (!strlen($reply) || $reply[0] != '+') {
            return $this->parseResult($reply);
        }

        $reply = substr($reply, 2);

        return self::ERROR_OK;
    }

    /**
     * Checks connection stream state.
     *
     * @return bool True if connection is closed
     */
    protected function eof()
    {
        if (!$this->fp) {
            return true;
        }

        // If a connection opened by fsockopen() wasn't closed
        // by the server, feof() will hang.
        $start = microtime(true);

        if (feof($this->fp)
            || ($this->prefs['timeout'] && (microtime(true) - $start > $this->prefs['timeout']))
        ) {
            $this->closeSocket();
            return true;
        }

        return false;
    }

    /**
     * Closes connection stream.
     */
    protected function closeSocket()
    {
        if ($this->fp) {
            fclose($this->fp);
            $this->fp = null;
            $this->cmd_num = 0;
        }
    }

    /**
     * Error code/message setter.
     */
    protected function setError($code, $msg = '')
    {
        $this->errornum = $code;
        $this->error = $msg;

        return $code;
    }

    /**
     * Checks response status.
     * Checks if command response line starts with specified prefix (or * BYE/BAD)
     *
     * @param string $string Response text
     * @param string $match  Prefix to match with (case-sensitive)
     * @param bool   $error  Enables BYE/BAD checking
     *
     * @return bool true any check is true or connection is closed
     */
    protected function startsWith($string, $match, $error = false)
    {
        if (!$this->fp) {
            return true;
        }

        if (strncmp($string, $match, strlen($match)) == 0) {
            return true;
        }

        if ($error && preg_match('/^\* (BYE|BAD) /i', $string, $m)) {
            if (strtoupper($m[1]) == 'BYE') {
                $this->closeSocket();
            }

            return true;
        }

        return false;
    }

    /**
     * Capabilities checker
     */
    protected function hasCapability($name)
    {
        if (empty($this->capability)) {
            return false;
        }

        if (in_array($name, $this->capability)) {
            return true;
        }

        $result = [];
        foreach ($this->capability as $cap) {
            $entry = explode('=', $cap);
            if ($entry[0] == $name) {
                $result[] = $entry[1];
            }
        }

        return $result ?: false;
    }

    /**
     * Capabilities checker
     *
     * @param string $name Capability name
     *
     * @return mixed Capability values array for key=value pairs, true/false for others
     */
    public function getCapability($name)
    {
        $result = $this->hasCapability($name);

        if (!empty($result)) {
            return $result;
        } elseif ($this->capability_read) {
            return false;
        }

        // get capabilities (only once) because initial
        // optional CAPABILITY response may differ
        $result = $this->execute('CAPABILITY');

        if ($result[0] == self::ERROR_OK) {
            $this->parseCapability($result[1]);
        }

        $this->capability_read = true;

        return $this->hasCapability($name);
    }

    /**
     * Clears detected server capabilities
     */
    public function clearCapability()
    {
        $this->capability = [];
        $this->capability_read = false;
    }

    /**
     * CRAM-MD5/PLAIN/LOGIN Authentication
     *
     * @param string $user Username
     * @param string $pass Password
     * @param string $type Authentication type (PLAIN/CRAM-MD5/LOGIN)
     *
     * @return resource|int Connection resource on success, error code on error
     */
    protected function authenticate($user, $pass, $type = 'PLAIN')
    {
        if ($type == 'CRAM-MD5' || $type == 'DIGEST-MD5') {
            if ($type == 'DIGEST-MD5') {
                return $this->setError(self::ERROR_BYE,
                    'The Auth_SASL package is required for DIGEST-MD5 authentication');
            }

            $this->putLine($this->nextTag() . " AUTHENTICATE {$type}");
            if ($err = $this->expectReadyResponse($challenge)) {
                return $err;
            }

            // RFC2195: CRAM-MD5
            $ipad = '';
            $opad = '';
            $xor = static function ($str1, $str2) {
                $result = '';
                $size = strlen($str1);
                for ($i = 0; $i < $size; $i++) {
                    $result .= chr(ord($str1[$i]) ^ ord($str2[$i]));
                }

                return $result;
            };

            // initialize ipad, opad
            for ($i = 0; $i < 64; $i++) {
                $ipad .= chr(0x36);
                $opad .= chr(0x5C);
            }

            // pad $pass so it's 64 bytes
            $pass = str_pad($pass, 64, chr(0));

            // generate hash
            $hash = md5($xor($pass, $opad) . pack('H*',
                md5($xor($pass, $ipad) . base64_decode($challenge))));
            $reply = base64_encode($user . ' ' . $hash);

            // send result
            $this->putLine($reply);

            $line = $this->readReply();
            $result = $this->parseResult($line);
        } elseif ($type == 'PLAIN') {
            $reply = base64_encode(chr(0) . $user . chr(0) . $pass);

            // RFC 4959 (SASL-IR): save one round trip
            if ($this->getCapability('SASL-IR')) {
                [$result, $line] = $this->execute('AUTHENTICATE PLAIN', [$reply],
                    self::COMMAND_LASTLINE | self::COMMAND_CAPABILITY);
            } else {
                $this->putLine($this->nextTag() . ' AUTHENTICATE PLAIN');
                if ($err = $this->expectReadyResponse()) {
                    return $err;
                }

                // send result, get reply and process it
                $this->putLine($reply);
                $line = $this->readReply();
                $result = $this->parseResult($line);
            }
        } elseif ($type == 'LOGIN') {
            $this->putLine($this->nextTag() . ' AUTHENTICATE LOGIN');

            if ($err = $this->expectReadyResponse()) {
                return $err;
            }

            $this->putLine(base64_encode($user));

            if ($err = $this->expectReadyResponse()) {
                return $err;
            }

            // send result, get reply and process it
            $this->putLine(base64_encode($pass));

            $line = $this->readReply();
            $result = $this->parseResult($line);
        }

        if ($result === self::ERROR_OK) {
            // optional CAPABILITY response
            if ($line && preg_match('/\[CAPABILITY ([^]]+)\]/i', $line, $matches)) {
                $this->parseCapability($matches[1], true);
            }

            return $this->fp;
        }

        return $this->setError($result, "AUTHENTICATE {$type}: {$line}");
    }

    /**
     * LOGIN Authentication
     *
     * @param string $user     Username
     * @param string $password Password
     *
     * @return resource|int Connection resource on success, error code on error
     */
    protected function login($user, $password)
    {
        // Prevent from sending credentials in plain text when connection is not secure
        if ($this->getCapability('LOGINDISABLED')) {
            return $this->setError(self::ERROR_BAD, 'Login disabled by IMAP server');
        }

        [$code, $response] = $this->execute('LOGIN', [$this->escape($user, true), $this->escape($password, true)],
            self::COMMAND_CAPABILITY);

        // re-set capabilities list if untagged CAPABILITY response provided
        if (preg_match('/\* CAPABILITY (.+)/i', $response, $matches)) {
            $this->parseCapability($matches[1], true);
        }

        if ($code == self::ERROR_OK) {
            return $this->fp;
        }

        return $code;
    }

    /**
     * Connects to IMAP server and authenticates.
     *
     * @param string $host     Server hostname or IP
     * @param string $user     User name
     * @param string $password Password
     * @param array  $options  Connection and class options
     *
     * @return bool True on success, False on failure
     */
    public function connect($host, $user, $password, $options = [])
    {
        // configure
        $this->set_prefs($options);

        $this->logged = false;
        $this->selected = null;

        // check input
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

        // Connect
        if (!$this->_connect($host)) {
            return false;
        }

        $auth_methods = [];
        $result = null;

        // check for supported auth methods
        if ($auth_caps = $this->getCapability('AUTH')) {
            $auth_methods = $auth_caps;
        }

        // Use best (for security) supported authentication method
        $all_methods = ['DIGEST-MD5', 'CRAM-MD5', 'CRAM_MD5', 'PLAIN', 'LOGIN'];

        foreach ($all_methods as $method) {
            $auth_method = $method;
            if (in_array($method, $auth_methods)) {
                break;
            }
        }

        // Prefer LOGIN over AUTHENTICATE LOGIN for performance reasons
        if ($auth_method == 'LOGIN' && !$this->getCapability('LOGINDISABLED')) {
            $auth_method = 'IMAP';
        }

        // pre-login capabilities can be not complete
        $this->capability_read = false;

        // Authenticate
        switch ($auth_method) {
            case 'CRAM_MD5':
                $auth_method = 'CRAM-MD5';
            case 'CRAM-MD5':
            case 'DIGEST-MD5':
            case 'PLAIN':
            case 'LOGIN':
                $result = $this->authenticate($user, $password, $auth_method);
                break;
            case 'IMAP':
                $result = $this->login($user, $password);
                break;
        }

        // Connected and authenticated
        if (is_resource($result)) {
            $this->logged = true;

            return true;
        }

        $this->closeConnection();

        return false;
    }

    /**
     * Connects to IMAP server.
     *
     * @param string $host Server hostname or IP
     *
     * @return bool True on success, False on failure
     */
    protected function _connect($host)
    {
        // initialize connection
        $this->error = '';
        $this->errornum = self::ERROR_OK;

        $port = empty($this->prefs['port']) ? 143 : $this->prefs['port'];
        $ssl_mode = $this->prefs['ssl_mode'] ?? null;

        // check for SSL
        if (!empty($ssl_mode) && $ssl_mode != 'tls') {
            $host = $ssl_mode . '://' . $host;
        }

        if (empty($this->prefs['timeout']) || $this->prefs['timeout'] < 0) {
            $this->prefs['timeout'] = max(0, intval(ini_get('default_socket_timeout')));
        }

        $options = array_intersect_key($this->prefs['socket_options'], ['ssl' => 1, 'socket' => 1]);
        $context = stream_context_create($options);
        $this->fp = stream_socket_client($host . ':' . $port, $errno, $errstr,
            $this->prefs['timeout'], \STREAM_CLIENT_CONNECT, $context);

        if (!$this->fp) {
            $this->setError(self::ERROR_BAD, sprintf('Could not connect to %s:%d: %s',
                $host, $port, $errstr ?: 'Unknown reason'));

            return false;
        }

        if ($this->prefs['timeout'] > 0) {
            stream_set_timeout($this->fp, $this->prefs['timeout']);
        }

        $line = trim(fgets($this->fp, 8192));

        // Connected to wrong port or connection error?
        if (!preg_match('/^\* (OK|PREAUTH)/i', $line)) {
            if ($line) {
                $error = sprintf('Wrong startup greeting (%s:%d): %s', $host, $port, $line);
            } else {
                $error = sprintf('Empty startup greeting (%s:%d)', $host, $port);
            }

            $this->setError(self::ERROR_BAD, $error);
            $this->closeConnection();
            return false;
        }

        $this->data['GREETING'] = trim(preg_replace('/\[[^\]]+\]\s*/', '', $line));

        // RFC3501 [7.1] optional CAPABILITY response
        if (preg_match('/\[CAPABILITY ([^]]+)\]/i', $line, $matches)) {
            $this->parseCapability($matches[1], true);
        }

        // TLS connection
        if ($ssl_mode == 'tls') {
            if (!$this->getCapability('STARTTLS')) {
                $this->setError(self::ERROR_BAD, 'STARTTLS is not supported by the server');
                $this->closeConnection();
                return false;
            }

            $res = $this->execute('STARTTLS');

            if (empty($res) || $res[0] != self::ERROR_OK) {
                $this->closeConnection();
                return false;
            }

            if (isset($this->prefs['socket_options']['ssl']['crypto_method'])) {
                $crypto_method = $this->prefs['socket_options']['ssl']['crypto_method'];
            } else {
                // There is no flag to enable all TLS methods. Net_SMTP
                // handles enabling TLS similarly.
                $crypto_method = \STREAM_CRYPTO_METHOD_TLS_CLIENT
                    | @\STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT
                    | @\STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            }

            // Anything already buffered was sent in the clear and would be read as if it came over TLS
            if (stream_get_meta_data($this->fp)['unread_bytes'] > 0) {
                $this->setError(self::ERROR_BAD, 'Unexpected data before TLS negotiation');
                $this->closeConnection();
                return false;
            }

            if (!stream_socket_enable_crypto($this->fp, true, $crypto_method)) {
                $this->setError(self::ERROR_BAD, 'Unable to negotiate TLS');
                $this->closeConnection();
                return false;
            }

            // Now we're secure, capabilities need to be reread
            $this->clearCapability();
        }

        return true;
    }

    /**
     * Initializes environment
     */
    protected function set_prefs($prefs)
    {
        // set preferences
        if (is_array($prefs)) {
            $this->prefs = $prefs;
        }

        // disabled capabilities
        if (!empty($this->prefs['disabled_caps'])) {
            $this->prefs['disabled_caps'] = array_map('strtoupper', (array) $this->prefs['disabled_caps']);
        }
    }

    /**
     * Checks connection status
     *
     * @return bool true if connection is active and user is logged in, False otherwise
     */
    public function connected()
    {
        return $this->fp && $this->logged;
    }

    /**
     * Closes connection with logout.
     */
    public function closeConnection()
    {
        if ($this->logged && $this->putLine($this->nextTag() . ' LOGOUT')) {
            $this->readReply();
        }

        $this->closeSocket();
        $this->clearCapability();
    }

    /**
     * Executes SELECT command (if mailbox is already not in selected state)
     *
     * @param string $mailbox Mailbox name
     *
     * @return bool True on success, false on error
     */
    public function select($mailbox)
    {
        if (!strlen($mailbox)) {
            return false;
        }

        if ($this->selected === $mailbox) {
            return true;
        }

        [$code, $response] = $this->execute('SELECT', [$this->escape($mailbox)]);

        if ($code == self::ERROR_OK) {
            $this->clear_mailbox_cache();

            $response = explode("\r\n", $response);
            foreach ($response as $line) {
                if (preg_match('/^\* OK \[/i', $line)) {
                    $pos = strcspn($line, ' ]', 6);
                    $token = strtoupper(substr($line, 6, $pos));
                    $pos += 7;

                    switch ($token) {
                        case 'UIDNEXT':
                        case 'UIDVALIDITY':
                        case 'UNSEEN':
                            if ($len = strspn($line, '0123456789', $pos)) {
                                $this->data[$token] = (int) substr($line, $pos, $len);
                            }

                            break;
                        case 'PERMANENTFLAGS':
                            $start = strpos($line, '(', $pos);
                            $end = strrpos($line, ')');
                            if ($start && $end) {
                                $flags = substr($line, $start + 1, $end - $start - 1);
                                $this->data[$token] = explode(' ', $flags);
                            }

                            break;
                    }
                } elseif (preg_match('/^\* ([0-9]+) (EXISTS|RECENT)/i', $line, $match)) {
                    $token = strtoupper($match[2]);
                    switch ($token) {
                        case 'EXISTS':
                        case 'RECENT':
                            $this->data[$token] = (int) $match[1];
                            break;
                    }
                }
            }

            $this->data['READ-WRITE'] = $this->resultcode != 'READ-ONLY';
            $this->selected = $mailbox;

            return true;
        }

        return false;
    }

    /**
     * Executes EXPUNGE command
     *
     * @param string       $mailbox  Mailbox name
     * @param string|array $messages Message UIDs to expunge
     *
     * @return bool True on success, False on error
     */
    public function expunge($mailbox, $messages = null)
    {
        if (!$this->select($mailbox)) {
            return false;
        }

        if (empty($this->data['READ-WRITE'])) {
            $this->setError(self::ERROR_READONLY, 'Mailbox is read-only');
            return false;
        }

        // Clear internal status cache
        $this->clear_status_cache();

        if (!empty($messages) && $messages != '*' && $this->hasCapability('UIDPLUS')) {
            $messages = self::compressMessageSet($messages);
            $result = $this->execute('UID EXPUNGE', [$messages], self::COMMAND_NORESPONSE);
        } else {
            $result = $this->execute('EXPUNGE', null, self::COMMAND_NORESPONSE);
        }

        if ($result == self::ERROR_OK) {
            $this->selected = null; // state has changed, need to reselect
            return true;
        }

        return false;
    }

    /**
     * Folder subscription (SUBSCRIBE)
     *
     * @param string $mailbox Mailbox name
     *
     * @return bool True on success, False on error
     */
    public function subscribe($mailbox)
    {
        $result = $this->execute('SUBSCRIBE', [$this->escape($mailbox)], self::COMMAND_NORESPONSE);

        return $result == self::ERROR_OK;
    }

    /**
     * Folder unsubscription (UNSUBSCRIBE)
     *
     * @param string $mailbox Mailbox name
     *
     * @return bool True on success, False on error
     */
    public function unsubscribe($mailbox)
    {
        $result = $this->execute('UNSUBSCRIBE', [$this->escape($mailbox)], self::COMMAND_NORESPONSE);

        return $result == self::ERROR_OK;
    }

    /**
     * Folder creation (CREATE)
     *
     * @param string $mailbox Mailbox name
     *
     * @return bool True on success, False on error
     */
    public function createFolder($mailbox)
    {
        $result = $this->execute('CREATE', [$this->escape($mailbox)], self::COMMAND_NORESPONSE);

        return $result == self::ERROR_OK;
    }

    /**
     * Executes DELETE command
     *
     * @param string $mailbox Mailbox name
     *
     * @return bool True on success, False on error
     */
    public function deleteFolder($mailbox)
    {
        // Unselect the folder to prevent "BYE Fatal error: Mailbox has been (re)moved" on Cyrus IMAP
        if ($this->selected === $mailbox && $this->hasCapability('UNSELECT')) {
            $this->execute('UNSELECT', [], self::COMMAND_NORESPONSE);
        }

        $result = $this->execute('DELETE', [$this->escape($mailbox)], self::COMMAND_NORESPONSE);

        return $result == self::ERROR_OK;
    }

    /**
     * Returns list of mailboxes
     *
     * @param string $ref         Reference name
     * @param string $mailbox     Mailbox name
     * @param array  $return_opts (see self::_listMailboxes)
     *
     * @return array|bool list of mailboxes, False on error
     */
    public function listMailboxes($ref, $mailbox, $return_opts = [])
    {
        return $this->_listMailboxes($ref, $mailbox, $return_opts);
    }

    /**
     * IMAP LIST command
     *
     * @param string $ref         Reference name
     * @param string $mailbox     Mailbox name
     * @param array  $return_opts List of RETURN options (RFC5258: LIST-EXTENDED)
     *                            Possible: SUBSCRIBED, CHILDREN, SPECIAL-USE (RFC6154)
     *
     * @return array|bool list of mailboxes, False on error
     */
    protected function _listMailboxes($ref, $mailbox, $return_opts = [])
    {
        $args = [];
        $rets = [];

        $args[] = $this->escape($ref);
        $args[] = $this->escape($mailbox);

        if (!empty($return_opts) && $this->getCapability('LIST-EXTENDED')) {
            $ext_opts = ['SUBSCRIBED', 'CHILDREN'];
            $rets = array_intersect($return_opts, $ext_opts);
            $return_opts = array_diff($return_opts, $rets);
        }

        if (!empty($return_opts) && $this->getCapability('LIST-STATUS')) {
            $rets = array_merge($rets, $return_opts);
        }

        if (!empty($rets)) {
            $args[] = 'RETURN (' . implode(' ', $rets) . ')';
        }

        [$code, $response] = $this->execute('LIST', $args);

        if ($code == self::ERROR_OK) {
            $folders = [];
            $last = 0;
            $pos = 0;
            $response .= "\r\n";

            while ($pos = strpos($response, "\r\n", $pos + 1)) {
                // literal string, not real end-of-command-line
                if ($response[$pos - 1] == '}') {
                    continue;
                }

                $line = substr($response, $last, $pos - $last);
                $last = $pos + 2;

                if (!preg_match('/^\* LIST /i', $line, $m)) {
                    continue;
                }

                $line = substr($line, strlen($m[0]));

                // * LIST (<options>) <delimiter> <mailbox>
                [$opts, $delim, $mailbox] = $this->tokenizeResponse($line, 3);

                // Remove redundant separator at the end of folder name, UW-IMAP bug? (#1488879)
                if ($delim) {
                    $mailbox = rtrim($mailbox, $delim);
                }

                // Make it easier for the client to deal with INBOX folder
                // by always returning the word with all capital letters
                if (strlen($mailbox) == 5
                    && ($mailbox[0] == 'i' || $mailbox[0] == 'I')
                    && ($mailbox[1] == 'n' || $mailbox[1] == 'N')
                    && ($mailbox[2] == 'b' || $mailbox[2] == 'B')
                    && ($mailbox[3] == 'o' || $mailbox[3] == 'O')
                    && ($mailbox[4] == 'x' || $mailbox[4] == 'X')
                ) {
                    $mailbox = 'INBOX';
                }

                // Add to result array
                $folders[] = $mailbox;

                // Add to options array
                if (empty($this->data['LIST'][$mailbox])) {
                    $this->data['LIST'][$mailbox] = $opts;
                } elseif (!empty($opts)) {
                    $this->data['LIST'][$mailbox] = array_unique(array_merge(
                        $this->data['LIST'][$mailbox], $opts));
                }
            }

            return $folders;
        }

        return false;
    }

    /**
     * Sets flag of the message(s)
     *
     * @param string       $mailbox  Mailbox name
     * @param string|array $messages Message UID(s)
     * @param string       $flag     Flag name
     *
     * @return bool True on success, False on failure
     */
    public function flag($mailbox, $messages, $flag)
    {
        return $this->modFlag($mailbox, $messages, $flag, '+');
    }

    /**
     * Unsets flag of the message(s)
     *
     * @param string       $mailbox  Mailbox name
     * @param string|array $messages Message UID(s)
     * @param string       $flag     Flag name
     *
     * @return bool True on success, False on failure
     */
    public function unflag($mailbox, $messages, $flag)
    {
        return $this->modFlag($mailbox, $messages, $flag, '-');
    }

    /**
     * Changes flag of the message(s)
     *
     * @param string       $mailbox  Mailbox name
     * @param string|array $messages Message UID(s)
     * @param string       $flag     Flag name
     * @param string       $mod      Modifier [+|-]. Default: "+".
     *
     * @return bool True on success, False on failure
     */
    protected function modFlag($mailbox, $messages, $flag, $mod = '+')
    {
        if (!$flag) {
            return false;
        }

        if (!$this->select($mailbox)) {
            return false;
        }

        if (empty($this->data['READ-WRITE'])) {
            $this->setError(self::ERROR_READONLY, 'Mailbox is read-only');
            return false;
        }

        if (!empty($this->flags[strtoupper($flag)])) {
            $flag = $this->flags[strtoupper($flag)];
        }

        if (preg_match('/[\x00-\x20\x7f(){"*%]/', $flag)) {
            return false;
        }

        // if PERMANENTFLAGS is not specified all flags are allowed
        if (!empty($this->data['PERMANENTFLAGS'])
            && !in_array($flag, (array) $this->data['PERMANENTFLAGS'])
            && !in_array('\*', (array) $this->data['PERMANENTFLAGS'])
        ) {
            return false;
        }

        $result = $this->execute('UID STORE',
            [$this->compressMessageSet($messages), $mod . 'FLAGS.SILENT', "({$flag})"],
            self::COMMAND_NORESPONSE
        );

        return $result == self::ERROR_OK;
    }

    /**
     * Copies message(s) from one folder to another
     *
     * @param string|array $messages Message UID(s)
     * @param string       $from     Mailbox name
     * @param string       $to       Destination mailbox name
     *
     * @return bool True on success, False on failure
     */
    public function copy($messages, $from, $to)
    {
        // Clear last COPYUID data
        unset($this->data['COPYUID']);

        if (!$this->select($from)) {
            return false;
        }

        $result = $this->execute('UID COPY',
            [$this->compressMessageSet($messages), $this->escape($to)],
            self::COMMAND_NORESPONSE
        );

        return $result == self::ERROR_OK;
    }

    /**
     * FETCH command (RFC3501)
     *
     * @param string $mailbox     Mailbox name
     * @param mixed  $message_set Message(s) sequence identifier(s) or UID(s)
     * @param bool   $is_uid      True if $message_set contains UIDs
     * @param array  $query_items FETCH command data items
     *
     * @return array|false List of arrays with uid, size, flags, keywords, body and bodypart, False on error
     */
    public function fetch($mailbox, $message_set, $is_uid = false, $query_items = [])
    {
        if (!$this->select($mailbox)) {
            return false;
        }

        $message_set = $this->compressMessageSet($message_set);
        $result = [];

        $key = $this->nextTag();
        $cmd = ($is_uid ? 'UID ' : '') . 'FETCH';
        $request = "{$key} {$cmd} {$message_set} (" . implode(' ', $query_items) . ')';

        if (!$this->putLine($request)) {
            $this->setError(self::ERROR_COMMAND, "Failed to send {$cmd} command");
            return false;
        }

        do {
            $line = $this->readFullLine(4096);

            if (!$line) {
                break;
            }

            // Sample reply line:
            // * 321 FETCH (UID 2417 RFC822.SIZE 2730 FLAGS (\Seen)
            // BODY[HEADER] ...

            if (preg_match('/^\* ([0-9]+) FETCH/', $line, $m)) {
                $id = intval($m[1]);

                // A later unsolicited FETCH may contain only updated flags.
                // Keep the message data already received for this sequence number.
                if (!isset($result[$id])) {
                    $result[$id] = ['uid' => null, 'size' => null, 'flags' => [], 'keywords' => null, 'body' => null, 'bodypart' => []];
                }

                $line = substr($line, strlen($m[0]) + 2);
                // Tokenize response and add to the message
                while (($tokens = $this->tokenizeResponse($line, 2)) && count($tokens) == 2) {
                    [$name, $value] = $tokens;
                    if ($name == 'UID') {
                        $result[$id]['uid'] = intval($value);
                    } elseif ($name == 'RFC822.SIZE') {
                        $result[$id]['size'] = intval($value);
                    } elseif ($name == 'FLAGS') {
                        // FLAGS is a complete replacement, including an empty list.
                        $result[$id]['flags'] = [];
                        $result[$id]['keywords'] = array_values(array_filter((array) $value, static fn ($flag) => !str_starts_with($flag, '\\')));
                        if (!empty($value)) {
                            foreach ((array) $value as $flag) {
                                $flag = str_replace(['$', '\\'], '', $flag);
                                $flag = strtoupper($flag);

                                $result[$id]['flags'][$flag] = true;
                            }
                        }
                    } elseif ($name == 'RFC822') {
                        $result[$id]['body'] = $value;
                    } elseif (stripos($name, 'BODY[') === 0) {
                        $name = str_replace(']', '', substr($name, 5));

                        if (strlen($name)) {
                            $result[$id]['bodypart'][$name] = $value;
                        } else {
                            $result[$id]['body'] = $value;
                        }
                    }
                }
            }
        } while (!$this->startsWith($line, $key, true));

        if ($this->parseResult($line, 'FETCH: ') != self::ERROR_OK) {
            return false;
        }

        return $result;
    }

    /**
     * Handler for IMAP APPEND command
     *
     * @param string $mailbox Mailbox name
     * @param string $message The message source string
     * @param array  $flags   Message flags
     *
     * @return string|bool On success APPENDUID response (if available) or True, False on failure
     */
    public function append($mailbox, &$message, $flags = [])
    {
        unset($this->data['APPENDUID']);

        if ($mailbox === '') {
            return false;
        }

        $literal_plus = !empty($this->prefs['literal+']);
        $chunk_size = 512000;

        $message = str_replace("\r", '', $message);
        $message = str_replace("\n", "\r\n", $message);
        $len = strlen($message);

        if (!$len) {
            return false;
        }

        // build APPEND command
        $key = $this->nextTag();
        $request = "{$key} APPEND " . $this->escape($mailbox) . ' (' . $this->flagsToStr($flags) . ')';
        $request .= ' {' . $len . ($literal_plus ? '+' : '') . '}';

        // send APPEND command
        if (!$this->putLine($request)) {
            $this->setError(self::ERROR_COMMAND, 'Failed to send APPEND command');
            return false;
        }

        // Do not wait when LITERAL+ is supported
        if (!$literal_plus) {
            if ($this->expectReadyResponse()) {
                return false;
            }
        }

        // Break up the data by sending one chunk (up to 512k) at a time.
        // This approach reduces our peak memory usage
        for ($offset = 0; $offset < $len; $offset += $chunk_size) {
            $chunk = substr($message, $offset, $chunk_size);
            if (!$this->putLine($chunk, false)) {
                return false;
            }
        }

        if (!$this->putLine('')) { // \r\n
            return false;
        }

        do {
            $line = $this->readLine();
        } while (!$this->startsWith($line, $key, true));

        if ($this->parseResult($line, 'APPEND: ') != self::ERROR_OK) {
            return false;
        }

        if (!empty($this->data['APPENDUID'])) {
            return $this->data['APPENDUID'];
        }

        return true;
    }

    /**
     * Creates next command identifier (tag)
     *
     * @return string Command identifier
     */
    public function nextTag()
    {
        $this->cmd_num++;
        $this->cmd_tag = sprintf('A%04d', $this->cmd_num);

        return $this->cmd_tag;
    }

    /**
     * Sends IMAP command and parses result
     *
     * @param string $command   IMAP command
     * @param array  $arguments Command arguments
     * @param int    $options   Execution options
     *
     * @return mixed Response code or list of response code and data
     */
    public function execute($command, $arguments = [], $options = 0)
    {
        $tag = $this->nextTag();
        $query = $tag . ' ' . $command;
        $noresp = ($options & self::COMMAND_NORESPONSE);
        $response = $noresp ? null : '';

        if (!empty($arguments)) {
            foreach ($arguments as $arg) {
                $query .= ' ' . $arg;
            }
        }

        // Send command
        if (!$this->putLineC($query)) {
            preg_match('/^[A-Z0-9]+ ((UID )?[A-Z]+)/', $query, $matches);
            $cmd = $matches[1] ?? 'UNKNOWN';
            $this->setError(self::ERROR_COMMAND, "Failed to send {$cmd} command");

            return $noresp ? self::ERROR_COMMAND : [self::ERROR_COMMAND, ''];
        }

        // Parse response
        do {
            $line = $this->readFullLine(4096);

            if ($response !== null) {
                $response .= $line;
            }
        } while (!$this->startsWith($line, $tag . ' ', true));

        $code = $this->parseResult($line, $command . ': ');

        // Remove last line from response
        if ($response) {
            $line_len = min(strlen($response), strlen($line));
            $response = substr($response, 0, -$line_len);
            $response = rtrim($response, "\r\n");
        }

        // optional CAPABILITY response
        if (($options & self::COMMAND_CAPABILITY) && $code == self::ERROR_OK
            && preg_match('/\[CAPABILITY ([^]]+)\]/i', $line, $matches)
        ) {
            $this->parseCapability($matches[1], true);
        }

        // return last line only (without command tag, result and response code)
        if ($line && ($options & self::COMMAND_LASTLINE)) {
            $response = preg_replace("/^{$tag} (OK|NO|BAD|BYE|PREAUTH)?\\s*(\\[[a-z-]+\\])?\\s*/i", '', trim($line));
        }

        return $noresp ? $code : [$code, $response];
    }

    /**
     * Splits IMAP response into string tokens
     *
     * @param string &$str The IMAP's server response
     * @param int    $num  Number of tokens to return
     *
     * @return mixed Tokens array or string if $num=1
     */
    public static function tokenizeResponse(&$str, $num = 0)
    {
        $result = [];

        while (!$num || count($result) < $num) {
            // remove spaces and control characters from the beginning of the string
            $str = ltrim($str, "\x00..\x20\x7F");

            // empty string
            if ($str === '') {
                break;
            }

            switch ($str[0]) {
                // String literal
                case '{':
                    // the last CRLF may be missing, execute() removes it from the end of a response
                    if (!preg_match('/^\{([0-9]+)\}(\r\n|\z)/', $str, $m)) {
                        // invalid literal, the rest of the response can't be parsed (#10507)
                        $str = '';
                        break;
                    }

                    $bytes = (int) $m[1];
                    $str = substr($str, strlen($m[0]));
                    $result[] = substr($str, 0, $bytes);
                    $str = substr($str, $bytes);
                    break;
                    // Quoted string (<< reindent once https://github.com/PHP-CS-Fixer/PHP-CS-Fixer/issues/7179 is fixed)
                case '"':
                    $len = strlen($str);

                    for ($pos = 1; $pos < $len; $pos++) {
                        if ($str[$pos] == '"') {
                            break;
                        }
                        if ($str[$pos] == '\\') {
                            if ($str[$pos + 1] == '"' || $str[$pos + 1] == '\\') {
                                $pos++;
                            }
                        }
                    }

                    // we need to strip slashes for a quoted string
                    $result[] = stripslashes(substr($str, 1, $pos - 1));
                    $str = substr($str, $pos + 1);
                    unset($pos);
                    break;
                    // Parenthesized list (<< reindent once https://github.com/PHP-CS-Fixer/PHP-CS-Fixer/issues/7179 is fixed)
                case '(':
                    $str = substr($str, 1);
                    $result[] = self::tokenizeResponse($str);
                    break;
                case ')':
                    $str = substr($str, 1);
                    return $result;
                    // String atom, number, astring, NIL, *, % (<< reindent once https://github.com/PHP-CS-Fixer/PHP-CS-Fixer/issues/7179 is fixed)
                default:
                    // excluded chars: SP, CTL, ), DEL
                    // we do not exclude [ and ] (#1489223)
                    if (preg_match('/^([^\x00-\x20\x29\x7F]+)/', $str, $m)) {
                        $result[] = $m[1] == 'NIL' ? null : $m[1];
                        $str = substr($str, strlen($m[1]));
                    }

                    break;
            }
        }

        return $num == 1 ? ($result[0] ?? '') : $result;
    }

    /**
     * Converts message identifiers array into sequence-set syntax
     *
     * @param array|string $messages Message identifiers
     *
     * @return string Compressed sequence-set or 'INVALID' on invalid input
     */
    public static function compressMessageSet($messages)
    {
        if (!is_array($messages)) {
            return preg_match('/[^0-9:,*]/', $messages) ? 'INVALID' : $messages;
        }

        sort($messages);

        $result = [];
        $start = $prev = $messages[0];

        foreach ($messages as $id) {
            $incr = $id - $prev;
            if ($incr > 1) { // found a gap
                if ($start == $prev) {
                    $result[] = $prev; // push single id
                } else {
                    $result[] = $start . ':' . $prev; // push sequence as start_id:end_id
                }
                $start = $id; // start of new sequence
            }
            $prev = $id;
        }

        // handle the last sequence/id
        if ($start == $prev) {
            $result[] = $prev;
        } else {
            $result[] = $start . ':' . $prev;
        }

        // return as comma separated string
        $result = implode(',', $result);

        return preg_match('/[^0-9:,*]/', $result) ? 'INVALID' : $result;
    }

    /**
     * Clear internal status cache
     */
    protected function clear_status_cache()
    {
        $keys = ['EXISTS', 'RECENT', 'UNSEEN'];

        foreach ($keys as $key) {
            unset($this->data[$key]);
        }
    }

    /**
     * Clear internal cache of the current mailbox
     */
    protected function clear_mailbox_cache()
    {
        $this->clear_status_cache();

        $keys = ['UIDNEXT', 'UIDVALIDITY', 'PERMANENTFLAGS', 'READ-WRITE'];

        foreach ($keys as $key) {
            unset($this->data[$key]);
        }
    }

    /**
     * Converts flags array into string for inclusion in IMAP command
     *
     * @param array $flags Flags (see self::flags)
     *
     * @return string Space-separated list of flags
     */
    protected function flagsToStr($flags)
    {
        foreach ((array) $flags as $idx => $flag) {
            if ($flag = $this->flags[strtoupper($flag)]) {
                $flags[$idx] = $flag;
            }
        }

        return implode(' ', (array) $flags);
    }

    /**
     * CAPABILITY response parser
     */
    protected function parseCapability($str, $trusted = false)
    {
        $str = preg_replace('/^\* CAPABILITY /i', '', $str);

        $this->capability = explode(' ', strtoupper($str));

        if (!empty($this->prefs['disabled_caps'])) {
            $this->capability = array_diff($this->capability, $this->prefs['disabled_caps']);
        }

        if (!isset($this->prefs['literal+']) && in_array('LITERAL+', $this->capability)) {
            $this->prefs['literal+'] = true;
        } elseif (!isset($this->prefs['literal-']) && in_array('LITERAL-', $this->capability)) {
            $this->prefs['literal-'] = true;
        }

        if ($trusted) {
            $this->capability_read = true;
        }
    }

    /**
     * Escapes a string when it contains special characters (RFC3501)
     *
     * @param string $string       IMAP string
     * @param bool   $force_quotes Forces string quoting (for atoms)
     *
     * @return string String atom, quoted-string or string literal
     *
     * @todo lists
     */
    public static function escape($string, $force_quotes = false)
    {
        if ($string === '') {
            return '""';
        }

        // atom-string (only safe characters)
        if (!$force_quotes && !preg_match('/[\x00-\x20\x22\x25\x28-\x2A\x5B-\x5D\x7B\x7D\x80-\xFF]/', $string)) {
            return $string;
        }

        // quoted-string
        if (!preg_match('/[\r\n\x00\x80-\xFF]/', $string)) {
            return '"' . addcslashes($string, '\"') . '"';
        }

        // literal-string
        return sprintf("{%d}\r\n%s", strlen($string), $string);
    }
}
