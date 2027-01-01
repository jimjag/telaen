<?php

// namespace Telaen;
/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/

namespace Telaen;

define('IMAP', 1);
define('POP3', 2);
define('STATUS_OK', 0);
define('STATUS_NOK', 1);
define('STATUS_NOK_FILE', 2);

define('FL_TYPE_MOVE', (1 << 0));
define('FL_TYPE_DELETE', (1 << 1));
define('FL_TYPE_MARK_READ', (1 << 2));
define('FL_TYPE_SPAM', (1 << 3));

define('FL_FIELD_FROM', (1 << 0));
define('FL_FIELD_SUBJECT', (1 << 1));
define('FL_FIELD_TO', (1 << 2));
define('FL_FIELD_HEADER', (1 << 3));
define('FL_FIELD_BODY', (1 << 4));

/**
 * Telaen_core - Core Telaen functionality.
 * @package Telaen
 * @author Jim Jagielski (jimjag) <jimjag@gmail.com>
 */
class Telaen_core
{
    /**
     * @var string Email server
     */
    public $mail_server = 'localhost';
    /**
     * @var int Port numder
     */
    public $mail_port = 110;
    /**
     * @var string '' (none), 'ssl' (TLS from the start) or 'starttls'
     */
    public $mail_security = '';
    /**
     * @var string Email user name
     */
    public $mail_user = 'unknown';
    /**
     * @var string Email user's password
     */
    public $mail_pass = "";
    /**
     * @var string Email address
     */
    public $mail_email = 'unknown@localhost';
    /**
     * @var int Protocol to use for checking/accessing Email server
     */
    public $mail_protocol = POP3;
    /**
     * @var string IMAP Prefix char
     */
    public $mail_prefix = "";
    /**
     * @var string EOL string
     */
    public $CRLF = "\r\n";
    /**
     * @var int Default directory permissions
     */
    public $dirperm = 0700;
    /**
     * @var int Default temp stream size
     */
    public $ts_buffersz = 4194304; // 4M
    /**
     * @var int Default buffer size
     */
    public $buffersz = 8192; // 8K
    /**
     * @var bool Sanitize HTML via filter
     */
    public $sanitize = true;
    /**
     * @var bool Use HTML Email editor
     */
    public $use_html = true;
    /**
     * @var string User's charset
     */
    public $ucharset = 'UTF-8';
    /**
     * @var string User's folder (must be secure location!)
     */
    public $userfolder = './';
    /**
     * @var string Directory name of their _info
     */
    public $userdatafolder = './_infos';
    /**
     * @var string Temporary scratch space
     */
    public $temp_folder = './_tmp';
    /**
     * @var int Timeout in seconds
     */
    public $idle_timeout = 10;
    /**
     * @var bool Show images in HTML messages
     */
    public $displayimages = true;
    /**
     * @var bool On attachments, save temp files
     */
    public $save_temp_attachs = true;
    /**
     * @var array
     */
    public $current_level = [];
    /**
     * @var array Hash of config entries
     */
    public $config = [];
    /**
     * @var array Hash of user prefs
     */
    public $prefs = [];
    /**
     * @var string Version number
     */
    public $appversion = "2.0.0.dev";
    /**
     * @var string Display name of webapp
     */
    public $appname = 'Telaen Webmail';
    /**
     * @var LocalMbox Cache
     */
    public $tdb = null;
    /**
     * @var string
     */
    public $AuthSession = "";
    /**
     * @var int Current status
     */
    public $status = STATUS_OK;
    /**
     * @var array Hash of IMAP/POP3 message flags
     */
    public $flags = [
        'seen' => '\\SEEN',
        'deleted' => '\\DELETED',
        'answered' => '\\ANSWERED',
        'draft' => '\\DRAFT',
        'flagged' => '\\FLAGGED',
        'recent' => '\\RECENT',
        'forwarded' => '\\FORWARDED',
    ];

    // internal
    /**
     * @var resource Handle to mail socket
     */
    protected $_mail_connection = null;
    /**
     * @var bool Is user authenticated
     */
    protected $_authenticated = false;
    /**
     * @var string Our default, internal charset
     */
    protected $charset = 'UTF-8';
    /**
     * @var string Email suffix
     */
    protected $suffix = '.eml';
    /**
     * @var string Parsed Email suffix
     */
    protected $psuffix = '.msg';

    /*******************/

    /**
     * Create LocalMbox instance
     * @param  boolean $force_new Force creation of DB file
     * @return void
     */
    public function initTdb($force_new = false)
    {
        $this->tdb = new LocalMbox($this->userfolder, $force_new, $this->dirperm);
    }

    /**
     * Echo out string or stream
     * @param mixed $s What to print/echo
     */
    public static function myEcho($s)
    {
        if (is_resource($s)) {
            echo(stream_get_contents($s));
        } else {
            echo($s);
        }
    }

    /**
     *
     */
    public static function debugPrintStruct($obj)
    {
        echo('<pre>');
        print_r($obj);
        echo('</pre>');
    }
    /**
     * Remove unsafe chars with hex equiv
     * @param string $str
     * @return string
     */
    public static function safePrint($str)
    {
        return preg_replace_callback(
            '|([^[:print:]])|',
            function ($match) {
                return '_x'.dechex(ord($match[1]));
            },
            $str
        );
    }

    /**
     * Print out debugging info as HTML comments
     * @param  string $str
     * @param string $caller
     * @param int $line
     * @return void
     */
    public function debugMsg($str, $caller = "", $line = 0)
    {
        if (!empty($this->config['enable_debug'])) {
            echo "<!-- $caller:\n";
            echo preg_replace('|-->|', '__>', self::safePrint($str));
            echo "\n-->\n";
            @flush();
        }
        if ($this->config['log_debug']) {
            \trigger_error(sprintf('%s[%d]: %s', $caller, $line, self::safePrint($str)));
        }
    }

    /**
     * Print out debugging info as HTML comments
     * @param  string $str
     * @param string $caller
     * @param int $line
     * @return void
     */
    public function triggerError($str, $caller = "", $line = 0)
    {
        $this->debugMsg($str, $caller, $line);
        if ($this->config['log_errors']) {
            \trigger_error(sprintf('%s[%d]: %s', $caller, $line, self::safePrint($str)));
        }
    }

    /**
     * Strip all non-hex from a string
     * @param string $str
     * @return string
     */
    public static function stripNonHex($str)
    {
        return preg_replace('|[^A-Fa-f0-9]+|', '', $str);
    }

    /**
     * Check if supplied folder name is a system folder.
     * @param  string  $name The folder name to check
     * @return boolean
     */
    public function isSystemFolder($name)
    {
        return $this->tdb->folders[strtolower($name)]['system'] ?? null;
    }

    /**
     * Return a file-system safe filename
     * @param string $str
     * @param boolean $delete
     * @return string
     */
    public static function fsSafeFile($str, $delete = false)
    {
        $str = htmlentities($str, ENT_QUOTES, 'UTF-8');
        $str = preg_replace('~&([a-z]{1,2})(acute|cedil|circ|grave|lig|orn|ring|slash|th|tilde|uml);~i', '$1', $str);
        $str = html_entity_decode($str, ENT_QUOTES, 'UTF-8');
        $str = preg_replace('|[.]{2,}|', ".", $str); // no dir
        if ($delete) {
            return preg_replace('|[^A-Za-z0-9_.-]+|', ($delete ? '' : '_'), $str);
        }
        return preg_replace_callback(
            '|([^A-Za-z0-9_.-])|',
            function ($match) {
                return '_x'.dechex(ord($match[1]));
            },
            $str
        );
    }

    /**
     * Return the directory name mapping for a specific Emailbox
     * Recall that Folder names can be UTF-8 but we need to keep
     * the directory name something safe
     * @param string $boxname Email box name
     * @return string
     */
    public function getBoxDir($boxname)
    {
        // our own directories, and names that are not folders (yet)
        if (!isset($this->tdb->folders[$boxname])) {
            return self::fsSafeFolder($boxname);
        }
        if (empty($this->tdb->folders[$boxname]['dirname'])) {
            $this->tdb->folders[$boxname]['dirname'] = self::fsSafeFolder($boxname);
            $this->tdb->updateFolderField($boxname, 'dirname');
        }
        return $this->tdb->folders[$boxname]['dirname'];
    }

    /**
     * Return a file-system safe folder name
     * @param string $str
     * @return string
     */
    public static function fsSafeFolder($str, $delete = true)
    {
        $ret = self::fsSafeFile($str);
        return preg_replace('|[^A-Za-z0-9_-]|', ($delete ? '' : '_'), $ret);
    }

    /**
     * Add elements of $n to $m. $m is updated inline (since a ref)
     * @param array ref $m Array to add to
     * @param array $n Array to grab from
     */
    public static function add2me(&$m, $n)
    {
        foreach ($n as $k => $v) {
            if ($v === null) {
                continue;
            }
            $m[$k] = $v;
        }
    }

    /**
     * Our mkdir wrapper
     * @param string $dir Directory to create
     * @param string $perm Permissions to use
     * @return void
     */
    protected function _mkdir($dir, $perm = null)
    {
        if ($perm === null) {
            $perm = $this->dirperm;
        }
        if (!is_dir($dir)) {
            if (!@mkdir($dir, $this->dirperm)) {
                $this->triggerError("mkdir error: $this->userfolder", __FUNCTION__, __LINE__);
            }
        }
    }

    /**
     * Open a file and read it until a double line break
     * is reached.
     * Used to get the list of cached messages from cache
     */
    protected function _getHeadersFromCache($strfile)
    {
        if ($strfile == "" || !file_exists($strfile)) {
            return '';
        }
        $fp = fopen($strfile, 'rb');
        if (!$fp) {
            $this->triggerError("cannot fopen $strfile", __FUNCTION__, __LINE__);
            $this->status = STATUS_NOK_FILE;
            return "";
        }
        $result = "";
        while (!self::_feof($fp)) {
            $buffer = preg_replace('/\r?\n/', "\r\n", fread($fp, $this->buffersz));
            $pos = strpos($buffer, "\r\n\r\n");
            if ($pos === false) {
                $result .= $buffer;
            } else {
                $result .= substr($buffer, 0, $pos);
                break;
            }
        }
        fclose($fp);
        unset($fp);
        unset($pos);
        unset($strfile);
        $this->status = STATUS_OK;
        return $result;
    }

    /**
     * Open a file and read the message body, as determined
     * by the content after 2 blank lines (\r\n\r\n).
     * @param string $strfile File to read from
     * @return resource
     */
    protected function _getBodyFromCache($strfile)
    {
        $fp = $strfile == '' ? false : @fopen($strfile, 'rb');
        if (!$fp) {
            $this->triggerError("cannot fopen $strfile", __FUNCTION__, __LINE__);
            $this->status = STATUS_NOK_FILE;
            return '';
        }
        $this->_readHeader($fp);
        $pts = $this->tstream();
        stream_copy_to_stream($fp, $pts);
        fclose($fp);
        rewind($pts);
        $this->status = STATUS_OK;
        return $pts;
    }

    /**
     * Read the header of a message, up to and including the empty line
     * @param resource $stream Left at the start of the body
     * @return string
     */
    protected function _readHeader($stream)
    {
        $header = '';
        while (($line = fgets($stream)) !== false && rtrim($line, "\r\n") !== '') {
            $header .= rtrim($line, "\r\n")."\r\n";
        }
        return $header;
    }

    protected function _createLocalFname($msg)
    {
        $fname = trim($msg['uidl']);
        if (empty($fname)) {
            $fname = self::uniqID();
        }
        if (!self::isMD5($fname)) {
            $fname = self::md5($fname);
        }
        return $fname.$this->suffix;
    }

    /**
     * Get the full path for the message
     * @param $msg
     * @param mixed $boxname Foldername to use (default is msg's folder)
     * @return array
     */
    public function getPath($msg, $boxname = null)
    {
        if ($boxname === null) {
            $boxname = $msg['folder'];
        }
        if (!$msg['flat']) {
            $dirpath = trim($this->userfolder.$this->getBoxDir($boxname).'/'.$msg['localname'][0]);
        } else {
            $dirpath = trim($this->userfolder.$this->getBoxDir($boxname));
        }
        return [$dirpath.'/'.$msg['localname'], $dirpath];
    }

    /**
     * Open a file and read it fixing possible mistakes
     * on the line breaks if desired. A single variable is returned
     * @param string $path File to read from
     * @param boolean $raw Read w/o changes/fixes for line breaks
     * @return Mixed
     */

    public function readFile($path, $raw = true)
    {
        if ($path == "" || !file_exists($path)) {
            return '';
        }
        $this->status = STATUS_OK;
        if ($raw) {
            $handle = @fopen($path, 'r');
            if ($handle !== null) {
                return $handle;
            }
            $this->triggerError("Cannot fopen $path", __FUNCTION__, __LINE__);
            return $this->blob('error reading file');
        }
        $result = file_get_contents($path);
        return preg_replace('|\r?\n|', "\r\n", $result);
    }

    /** A temporary stream can run out of disk part way */
    protected static function _writeAll($stream, $data)
    {
        return @fwrite($stream, $data) === strlen($data);
    }

    /* stream_copy_to_stream() is slow and takes gobs of mem */
    protected function _sXfer($from, $to, $mem = null)
    {
        if ($mem === null) {
            $mem = $this->ts_buffersz / 2;
        }
        rewind($from);
        while (!$this->_feof($from)) {
            fwrite($to, fread($from, $mem));
        }
    }

    /**
     * Save content to file
     * @param  string $filename The filename to write to
     * @param  mixed $content The content to write
     * @return boolean
     */
    public function saveFile($filename, $content)
    {
        // Write beside it and rename, so that a full disk never leaves half a file.
        $tmp = $filename.'.'.bin2hex(random_bytes(4)).'.tmp';
        $out = @fopen($tmp, 'wb');
        $ok = false;
        if ($out) {
            if (is_resource($content)) {
                rewind($content);
                $size = fstat($content)['size'];
                $ok = @stream_copy_to_stream($content, $out) === $size;
            } else {
                $size = strlen((string) $content);
                $ok = @fwrite($out, (string) $content) === $size;
            }
            $ok = @fclose($out) && $ok;
            clearstatcache(true, $tmp);
            $ok = $ok && filesize($tmp) === $size && rename($tmp, $filename);
            if (!$ok) {
                @unlink($tmp);
            }
        }
        if (!$ok) {
            $this->triggerError("cannot write $filename", __FUNCTION__, __LINE__);
        }
        $this->status = $ok ? STATUS_OK : STATUS_NOK_FILE;
        return $ok;
    }

    /**
     * Save $msg content to file
     * @param  array $msg The message associated w/ the content
     * @param  mixed $content The content to write
     * @return boolean
     */
    public function saveMsg($msg, $content)
    {
        [$path, $dir] = $this->getPath($msg);
        if (!$msg['flat']) {
            $this->_mkdir($dir);
        }
        return $this->saveFile($path, $content);
    }

    /**
     * Recursivelly remove files and directories
     */
    protected function _rmDirR($location)
    {
        if (substr($location, -1) != '/') {
            $location = $location.'/';
        }
        foreach (array_diff(scandir($location), ['.', '..']) as $file) {
            if (is_dir($location.$file) && !is_link($location.$file)) {
                $this->_rmDirR($location.$file);
            } else {
                unlink($location.$file);
            }
        }
        rmdir($location);
    }

    /**
     * Encode header strings to be MIME compliant
     * @param string $string string to encode
     * @return string
     */
    public function mimeEncodeHeaders($string)
    {
        if ($string == "") {
            return '';
        }
        if (!preg_match("/^([[:print:]]*)$/", $string)) {
            $string = "=?".$this->ucharset."?Q?".str_replace("+", "_", str_replace("%", "=", urlencode($string)))."?=";
        }
        return $string;
    }

    /**
     * This function will convert any string between charsets.
     * @param string $string String to convert
     * @param string $to Charset to convert to
     * @param string $from Charset to convert from
     * @return string
     */
    public static function convertCharset($string, $to, $from = 'UTF-8')
    {
        try {
            return mb_convert_encoding($string, $to, $from);
        } catch (\ValueError $e) {
            // a charset PHP does not know, or one the sender made up
            return mb_convert_encoding($string, $to, 'Windows-1252');
        }
    }

    /**
     * Clean-up/sanitize HTML
     * @param string $html HTML to sanitize
     * @return string Sanitized HTML
     */
    public static function sanitizeHTML($html)
    {
        // htmLawed drops these tags but would leave their content behind as text
        // and it takes a tag name with a broken UTF-8 byte in it for a harmless one.
        $html = mb_scrub((string) $html, 'UTF-8');
        foreach (['#<!--.*?-->#s', '#<(script|style|title)\b[^>]*>.*?</\1\s*>#is'] as $re) {
            $html = preg_replace($re, '', $html) ?? $html;
        }
        $config = [
            'safe' => 1,
            'any_custom_element' => 0,
            'hook_tag' => [self::class, '_mailTag'],
            'comment' => 1,
            'cdata' => 1,
            'css_expression' => 1,
            // the editor in a reply puts data-mce-href and the like in place of what is shown
            'deny_attribute' => 'on*,style,data*',
            'unique_ids' => 0,
            'elements' => '*-applet-base-embed-form-iframe-input-link-meta-object-script-style-textarea-title',
            'keep_bad' => 0,
            'schemes' => 'classid:clsid; href: aim, feed, file, ftp, gopher, http, https, irc, mailto, news, nntp, sftp, ssh, telnet; style: nil; *:file, http, https', // clsid allowed in class
            'valid_xhtml' => 0,
            'direct_list_nest' => 1,
            'balance' => 1,
        ];

        return \htmLawed($html, $config);
    }

    /** Attachments a browser can show without running anything in them */
    public const VIEWABLE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'text/plain'];

    /**
     * The charset to show a text file in, judged by its start: the file can be
     * far larger than the memory there is
     */
    public static function textCharset($path)
    {
        $head = (string) file_get_contents($path, false, null, 0, 65536);
        // without the character that the read may have cut in two
        return mb_check_encoding(mb_strcut($head, 0, 65530, 'UTF-8'), 'UTF-8') ? 'utf-8' : 'windows-1252';
    }

    /** The policy of Telaen's own pages. Those that show mail or files send their own instead. */
    public static function pagePolicy(): void
    {
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
            ."frame-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'self'");
    }

    /**
     * Have the browser load pictures from Telaen only: a remote one can tell
     * the sender that the mail was opened
     */
    public static function localImagesOnly()
    {
        header("Content-Security-Policy: img-src 'self' data:; media-src 'self'", false);
    }

    // without these a link in a mail opens inside the message frame, or replaces the whole page
    private const OUTSIDE_FRAME = ' target="_blank" rel="noopener noreferrer"';

    /**
     * htmLawed calls this for each tag that it lets through
     *
     * An address without a host means nothing in an email, but here it would
     * be one of our own pages.
     */
    public static function _mailTag($element, $attributes = 0)
    {
        if (!is_array($attributes)) {
            return "</$element>";
        }
        $out = "<$element";
        $link = $element === 'a' || $element === 'area';
        foreach ($attributes as $name => $value) {
            // htmLawed allows any name that contains data-, such as @data-x, which an editor reads as data-x
            if (!preg_match('/^[a-z][a-z:-]*\z/', $name) || ($link && ($name === 'target' || $name === 'rel'))) {
                continue;
            }
            if (in_array($name, ['src', 'srcset', 'href', 'background', 'cite', 'longdesc', 'data', 'poster', 'ping',
                'action', 'formaction', 'usemap', 'classid', 'codebase', 'archive', 'profile', 'manifest'], true)
                && !preg_match('~^\s*(#|//|[a-z][a-z0-9+.-]*:)~i', $value)) {
                continue;
            }
            $out .= " $name=\"$value\"";
        }
        // not for a name without an address, nor for a jump within the mail, which has to stay where it is
        if ($link && isset($attributes['href'])
            && !preg_match('/^[\x00-\x20]*#/', html_entity_decode($attributes['href'], ENT_QUOTES | ENT_HTML5, 'UTF-8'))) {
            $out .= self::OUTSIDE_FRAME;
        }
        $empty = ['area', 'br', 'col', 'hr', 'img', 'source', 'track', 'wbr'];
        return $out.(in_array($element, $empty, true) ? ' />' : '>');
    }

    /**
     * The addresses in a header, with what a template needs to link them
     * @param string $header
     * @return array
     */
    public function addressLinks($header)
    {
        return array_map(fn ($a) => $a + [
            'link' => 'newmsg.php?nameto='.urlencode($a['name']).'&mailto='.urlencode($a['mail']),
            'title' => "{$a['name']} <{$a['mail']}>",
        ], array_values($this->getNames($header)));
    }

    /** Kept with the user's own files: POP3 lists a message as unread again after each login */
    public function hasReceiptMark(array $msg, string $mark): bool
    {
        $file = $this->userdatafolder.'/receipts';

        return is_file($file) && in_array($this->_receiptLine($msg, $mark), file($file, FILE_IGNORE_NEW_LINES), true);
    }

    public function markReceipt(array $msg, string $mark): bool
    {
        return (bool) file_put_contents($this->userdatafolder.'/receipts',
            $this->_receiptLine($msg, $mark)."\n", FILE_APPEND | LOCK_EX);
    }

    private function _receiptLine(array $msg, string $mark): string
    {
        return $mark.' '.self::md5(($msg['message-id'] ?? '') ?: $msg['uidl']);
    }

    /** Text from a message header, fit to be quoted in mail of our own */
    public static function shortLine(string $text): string
    {
        return mb_substr((string) preg_replace('/[\s\p{Cc}]+/u', ' ', mb_scrub($text, 'UTF-8')), 0, 100, 'UTF-8');
    }

    /**
     * @return array The user's mail filters
     */
    public function loadFilters()
    {
        $file = $this->blob($this->readFile($this->userdatafolder.'/filters.ucf', false), false);
        $filters = $file == '' ? [] : unserialize(base64_decode($file), ['allowed_classes' => false]);
        return is_array($filters) ? $filters : [];
    }

    public function saveFilters($filters)
    {
        return $this->saveFile($this->userdatafolder.'/filters.ucf', base64_encode(serialize(array_values($filters))));
    }

    /**
     * @return array The user's contacts: name => vCard
     */
    public function loadAddressBook($filename)
    {
        $file = $this->blob($this->readFile($filename, false), false);
        $mab = $file == '' ? [] : unserialize(base64_decode($file), ['allowed_classes' => false]);
        return is_array($mab) ? $mab : [];
    }

    /**
     * The body of a parsed message as HTML that is safe to print
     * @param array $msg Email message
     * @param array $shown Set to the stored names of the pictures that the HTML shows
     * @return string
     */
    public function renderBody($msg, &$shown = null)
    {
        $shown = [];
        $body = $this->blob($this->mailRetrPbody($msg), false);
        // Before 2.0 was finished, multipart messages were stored under their outer type.
        $is_html = !strcasecmp($msg['type'], 'multipart')
            || (!strcasecmp($msg['type'], 'text') && !strcasecmp($msg['subtype'], 'html'));
        if (!$is_html || !$this->config['allow_html']) {
            $text = $is_html ? self::html2Text(self::sanitizeHTML($body)) : $body;
            return "<div class='ptext'>".$this->returnTextBody($text).'</div>';
        }
        $ours = $pictures = [];
        foreach ($this->tdb->getAttachments($msg) as $a) {
            if ($a['cid'] == '') {
                continue;
            }
            $url = 'download.php?folder='.urlencode($msg['folder']).'&uidl='.$msg['uidl'].'&id='.urlencode($a['localname'])
                .'&name='.urlencode($a['name']);
            $key = 'https://'.bin2hex(random_bytes(12)).'.invalid/';
            $ours[$key] = htmlspecialchars($url);
            // one the browser cannot draw is no use shown: list it as a file too
            if (!strcasecmp($a['type'], 'image') && in_array(strtolower($a['type'].'/'.$a['subtype']), self::VIEWABLE_TYPES, true)) {
                $pictures[$key] = $a['localname'];
            }
            $body = preg_replace_callback(
                '/\bcid:(?:'.preg_quote($a['cid'], '/').'|'.preg_quote(rawurlencode($a['cid']), '/').')(?=["\'\s>)])/i',
                fn () => $key,
                $body
            ) ?? $body;
        }

        $html = $this->sanitize ? self::sanitizeHTML($body) : $body;
        // Shown means the src of a tag, as htmLawed writes it: a mere mention does not count.
        // Found in one pass, as there may be thousands of pictures.
        preg_match_all('~<[^<>]*\ssrc="(https://[0-9a-f]{24}\.invalid/)"~i', $html, $m);
        $shown = array_values(array_intersect_key($pictures, array_flip($m[1])));
        return strtr($html, $ours);
    }

    /**
     * The body of a parsed message as plain text. NOT safe to print as HTML.
     * @param array $msg Email message
     * @return string
     */
    public function bodyText($msg)
    {
        $body = $this->blob($this->mailRetrPbody($msg), false);
        if (!strcasecmp($msg['type'], 'multipart')
            || (!strcasecmp($msg['type'], 'text') && !strcasecmp($msg['subtype'], 'html'))) {
            return self::html2Text(self::sanitizeHTML($body));
        }

        return $body;
    }

    /**
     * parseBody headers strings. Inverse of mimeEncodeHeaders()
     */
    protected function _decodeMimeString($subject)
    {
        $string = $subject;
        $newresult = "";

        if (($pos = strpos($string, "=?")) === false) {
            self::convertCharset($string, $this->charset, $this->ucharset);
        }

        while ($pos !== false) {
            $newresult .= substr($string, 0, $pos);
            $string = substr($string, $pos + 2, strlen($string));
            $intpos = strpos($string, "?");
            $charset = substr($string, 0, $intpos);
            $enctype = strtolower(substr($string, $intpos + 1, 1));
            $string = substr($string, $intpos + 3, strlen($string));
            $endpos = strpos($string, "?=");
            $mystring = substr($string, 0, $endpos);
            $string = substr($string, $endpos + 2, strlen($string));
            if ($enctype == 'q') {
                $mystring = quoted_printable_decode(preg_replace('|_|', ' ', $mystring));
            } elseif ($enctype == 'b') {
                $mystring = base64_decode($mystring);
            }

            if ($charset != $this->charset) {
                $mystring = self::convertCharset($mystring, $this->charset, $charset);
            }

            $newresult .= $mystring;
            $pos = strpos($string, "=?");
            /*
            unset($intpos);
            unset($endpos);
            unset($charset);
            unset($enctype);
            unset($mystring);
            */
        }
        $result = $newresult.$string;
        unset($mystring);
        unset($newresult);
        unset($pos);

        if (preg_match('|koi8|', $subject)) {
            $result = mb_convert_encoding($result, 'Windows-1251', 'KOI8-R');
        }
        unset($subject);

        return $result;
    }

    /**
     * Split headers into an array, where the key is the same found in the header.
     *
     * Subject: Hi
     *
     * 	will be converted in
     *
     * $decodedheaders['subject'] = 'Hi';
     *
     * Some headers are broken into multiples lines, prefixed with a TAB (\t)
     */
    protected function _parseHeaders($header)
    {
        $headers = preg_split("|[\n\r]+|", $header);
        $decodedheaders = [];
        $lasthead = "";
        for ($i = 0;$i < count($headers);$i++) {
            // If current header starts with a TAB or is not very standard,
            // attach it at the prev header
            $h = trim($headers[$i]);
            if (empty($h)) {
                continue;
            } elseif (($headers[$i][0] == "\t") || !preg_match('|^[A-Z0-9a-z_-]+:|', $h)) {
                if (!empty($lasthead)) {
                    $decodedheaders[$lasthead] .= ' '.$h;
                }
            } else { // otherwise extract the header
                $thisheader = trim($headers[$i]);
                if (!empty($thisheader)) {
                    $dbpoint = strpos($thisheader, ':');
                    $headname = strtolower(substr($thisheader, 0, $dbpoint));
                    $headvalue = trim(substr($thisheader, $dbpoint + 1));
                    if (!empty($decodedheaders[$headname])) {
                        $decodedheaders[$headname] .= "; $headvalue";
                    } else {
                        $decodedheaders[$headname] = $headvalue;
                    }
                    $lasthead = $headname;
                }
                unset($thisheader);
            }
        }
        unset($headers);

        return $decodedheaders;
    }

    /** stripslashes(), but not in a word with an @: without its backslash that is another address */
    protected static function unescape(string $header): string
    {
        // \" \( and \) are escapes even beside an @, as in a name that quotes an address
        return preg_replace_callback('~(?:[^ "<>(),;\\\\]++|\\\\(?:[^"()]|$))++|\\\\(.)~s',
            fn ($m) => $m[1] ?? (str_contains($m[0], '@') ? $m[0] : stripslashes($m[0])), $header) ?? $header;
    }

    /**
     * One part of an address list that has no angle brackets
     * @return array{string, string} The address, or the whole part if it does not hold exactly one, and the text after it
     */
    protected static function bareAddress(string $part): array
    {
        $text = preg_replace('~^\'(.*)\'$~', '$1', $part);
        // blank out the comments, so that offsets into $text still hold
        $seen = preg_replace_callback('~"[^"]*+"(*SKIP)(*F)|(\((?:[^()]++|(?1))*+\))~',
            fn ($m) => str_repeat(' ', strlen($m[0])), $text) ?? $text;
        // A quoted local part and an IP literal may hold the characters that otherwise end an address.
        // A space is listed rather than \s, which may match a byte inside a UTF-8 letter.
        preg_match_all('~(?:"[^"]*+"(?=[@.])|@\[[^][ ]*+\]|[^ ()<>,;:"])++~', $seen, $tokens, PREG_OFFSET_CAPTURE);
        $found = array_values(array_filter($tokens[0], fn ($t) => preg_match('~.@.~', $t[0])));
        if (count($found) != 1) {
            return [$part, ''];
        }
        [$token, $at] = $found[0];
        $email = rtrim(preg_replace('~^\'(.*)\'$~', '$1', rtrim($token, '.')), '.');
        // one quote left over from a quoted list
        $email = preg_replace('~^\'([^\']+@[^\']+)$~', '$1', $email);

        return [$email, substr($text, $at + strlen($token))];
    }

    /**
     * Try to extract all names in a specified field (from, to, cc)
     * In order to guess what is the format (the RFC support 3), it will
     * try different ways to get an array with name and email
     * @param string $strmail String to parse
     * @return array
     */
    public function getNames($strmail)
    {
        $ARfrom = [];
        $strmail = self::unescape(preg_replace('/(\t|\r|\n)/', "", (string) $strmail));

        if (trim($strmail) == "") {
            return $ARfrom;
        }

        $armail = [];
        $counter = 0;
        $inthechar = 0;
        $chartosplit = ',;';
        $protectchar = "\"";
        $temp = "";
        $lt = '<';
        $gt = '>';
        $closed = 1;

        for ($i = 0;$i < strlen($strmail);$i++) {
            $thischar = $strmail[$i];
            if ($thischar == $lt && $closed) {
                $closed = 0;
            }
            if ($thischar == $gt && !$closed) {
                $closed = 1;
            }
            if ($thischar == $protectchar) {
                $inthechar = ($inthechar) ? 0 : 1;
            }
            if (!(strpos($chartosplit, $thischar) === false) && !$inthechar && $closed) {
                $armail[] = $temp;
                $temp = "";
            } else {
                $temp .= $thischar;
            }
        }

        if (trim($temp) != "") {
            $armail[] = trim($temp);
            unset($temp);
        }

        for ($i = 0;$i < count($armail);$i++) {
            $thisPart = trim(preg_replace('|^"(.*)"$|iD', "$1", trim($armail[$i])));
            if ($thisPart != "") {
                $name = '';
                if (preg_match('|(.*)<(.*)>|i', $thisPart, $regs)) {
                    $email = trim($regs[2]);
                    $name = trim($regs[1]);
                } else {
                    [$email, $name] = self::bareAddress($thisPart);
                }

                $email = preg_replace('|<(.*)\\>|', "$1", $email);
                $name = preg_replace('|"(.*)"|', "$1", trim($name));
                $name = preg_replace('|\((.*)\)|', "$1", $name);

                if ($name == "") {
                    $name = $email;
                }
                if ($email == "") {
                    $email = $name;
                }
                $ARfrom[$i]['name'] = $this->_decodeMimeString($name);
                $ARfrom[$i]['mail'] = $email;
                unset($name);
                unset($email);
            }
        }
        unset($armail);
        unset($thisPart);

        return $ARfrom;
    }

    /**
     * @param $strMail
     * @return string
     */
    public function clearNames($strMail)
    {
        $result = '';
        $seen = [];
        $strMail = $this->getNames($strMail);
        for ($i = 0;$i < count($strMail);$i++) {
            $thismail = $strMail[$i];
            $thisline = ($thismail['mail'] != $thismail['name']) ? "\"".$thismail['name']."\""." <".$thismail['mail'].">" : $thismail['mail'];
            if ($thismail['mail'] != "" && !isset($seen[$thismail['mail']])) {
                $seen[$thismail['mail']] = true;
                if ($result != "") {
                    $result .= ', '.$thisline;
                } else {
                    $result = $thisline;
                }
            }
        }
        return $result;
    }

    /**
     * Try to extract the first name in a specified field (from, to, cc)
     * In order to guess what is the format (the RFC support 3), it will
     * try different ways to get the name and email
     * @param string $strmail
     * @return array
     */
    public function getFirstOfNames($strmail)
    {
        $ARfrom = [];
        $strmail = self::unescape(preg_replace('/(\t|\r|\n)/', "", (string) $strmail));

        if (trim($strmail) == "") {
            return $ARfrom;
        }
        $counter = 0;
        $inthechar = 0;
        $chartosplit = ',;';
        $protectchar = "\"";
        $temp = "";
        $lt = '<';
        $gt = '>';
        $closed = 1;

        if (preg_match("/[$chartosplit]/i", $strmail)) {
            for ($i = 0;$i < strlen($strmail);$i++) {
                $thischar = $strmail[$i];
                if ($thischar == $lt && $closed) {
                    $closed = 0;
                }
                if ($thischar == $gt && !$closed) {
                    $closed = 1;
                }
                if ($thischar == $protectchar) {
                    $inthechar = ($inthechar) ? 0 : 1;
                }
                if (!(strpos($chartosplit, $thischar) === false) && !$inthechar && $closed) {
                    $armail = $temp;
                    $temp = "";
                    $i = strlen($strmail);
                } else {
                    $temp .= $thischar;
                }
            }
            $armail ??= $temp;
        } else {
            $armail = $strmail;
        }

        $thisPart = trim(preg_replace('|^"(.*)"$|iD', "$1", trim($armail)));
        if ($thisPart != "") {
            $name = '';
            if (preg_match('|(.*)<(.*)>|i', $thisPart, $regs)) {
                $email = trim($regs[2]);
                $name = trim($regs[1]);
            } else {
                [$email, $name] = self::bareAddress($thisPart);
            }

            $email = preg_replace('|<(.*)\\>|', "$1", $email);
            $name = preg_replace('|"(.*)"|', "$1", trim($name));
            $name = preg_replace('|\((.*)\)|', "$1", $name);

            if ($name == "") {
                $name = $email;
            }
            if ($email == "") {
                $email = $name;
            }
            $ARfrom[0]['name'] = $this->_decodeMimeString($name);
            $ARfrom[0]['mail'] = $email;

            unset($name);
            unset($email);
        }
        unset($armail);
        unset($thisPart);

        return $ARfrom;
    }

    /**
     * Format a plain text string into a HTML formated string
     * @param string $body
     * @return string
     */
    public function returnTextBody($body)
    {
        return preg_replace('/(\r\n|\n|\r|\n\r)/', "<br/>$1", $this->_makeLinkClickable(htmlspecialchars($this->blob($body, false))));
    }

    /**
     * parseBody Quoted-Printable strings
     */
    protected function _decodeQp($str)
    {
        return quoted_printable_decode(preg_replace('|=\r?\n|', "", $str));
    }

    /**
     * Convert URL and Emails into clickable links
     */
    protected function _makeLinkClickable($str)
    {
        $out = self::OUTSIDE_FRAME;
        $str = preg_replace("!(\s)((f|ht)tps?://[a-z0-9~#%@\&:=?+/\.,_-]+[a-z0-9~#%@\&=?+/_.;-]+)!i", "$1<a class=autolink href=\"$2\"$out>$2</a>", $str); //http
        $str = preg_replace("|(\s)(www\.[a-z0-9~#%@\&:=?+/\.,_-]+[a-z0-9~#%@\&=?+/_.;-]+)|i", "$1<a class=autolink href=\"http://$2\"$out>$2</a>", $str); // www.
        $str = preg_replace("|(\s)([_\.0-9a-z-]+@([0-9a-z][0-9a-z-]+\.)+[a-z]{2,3})|i", "$1<a class=autolink href=\"mailto:$2\"$out>$2</a>", $str); // mail

        $str = preg_replace("!^((f|ht)tp://[a-z0-9~#%@\&:=?+/\.,_-]+[a-z0-9~#%@\&=?+/_.;-]+)!i", "<a href=\"$1\"$out>$1</a>", $str); //http
        $str = preg_replace("|^(www\.[a-z0-9~#%@\&:=?+/\.,_-]+[a-z0-9~#%@\&=?+/_.;-]+)|i", "<a class=autolink href=\"http://$1\"$out>$1</a>", $str); // www.
        $str = preg_replace("|^([_\.0-9a-z-]+@([0-9a-z][0-9a-z-]+\.)+[a-z]{2,3})|i", "<a class=autolink href=\"mailto:$1\"$out>$1</a>", $str); // mail

        return $str;
    }

    /**
     * Compile a string following the encoded method
     */
    protected function _convertBody($body, $enctype, $ctype)
    {
        $enctype = explode(' ', $enctype);
        $enctype = $enctype[0];
        if (strtolower($enctype) == 'base64') {
            $body = base64_decode($body);
        } elseif (strtolower($enctype) == 'quoted-printable') {
            $body = $this->_decodeQp($body);
        }

        if (preg_match('|koi8|', $ctype)) {
            $body = mb_convert_encoding($body, 'Windows-1251', 'KOI8-R');
        } elseif (preg_match('|charset ?= ?"?([a-z0-9-]+)"?|i', $ctype, $regs)) {
            if ($regs[1] != $this->ucharset) {
                $body = self::convertCharset($body, $this->ucharset, $regs[1]);
            }
        }

        return $body;
    }

    /**
     * True if string is a valid md5 hexadec
     * @param  string  $val
     * @return boolean
     */
    public static function isMD5($val)
    {
        return preg_match('|^[A-Fa-f0-9]{32}$|', (string) $val);
    }


    /**
     * Return valid MD5 hash
     * (NOTE: hash(md5...) is faster than md5()
     * @param  string  $val String to hash
     * @return string
     */
    public static function md5($val)
    {
        return hash('md5', (string) $val);
    }

    /**
     * Generate a unique ID string
     * @param string $prefix prefix to prepend
     * @return string
     */
    public static function uniqID($prefix = '')
    {
        return uniqid($prefix).(string) mt_rand();
    }

    /**
     * Get all needed info about an email message
     *  - create ['headers'] : hash of headers and values
     *  - create ['ouidl']
     *  - create ['uidl']
     *  - create ['flags']
     *  - create ['unread']
     * @param  string $header Header of email
     * @param  string $first  Names
     * @return array
     */
    public function parseHeaders($header)
    {
        $myarray = [];
        $myarray['header'] = $header;
        $headers = $this->_parseHeaders($header);

        /*
         * First, create some message fields
         */
        if (self::isMD5($headers['x-um-uidl'] ?? '')) {
            $myarray['ouidl'] = $headers['x-um-uidl'];
        }
        if (self::isMD5($headers['x-tln-uidl'] ?? '')) {
            $myarray['uidl'] = $headers['x-tln-uidl'];
        } elseif (!empty($myarray['ouidl'])) {
            $myarray['uidl'] = $myarray['ouidl'];
        }
        if (!empty($headers['x-um-flags'])) {
            /* only do all this if we need to */
            $myarray['flags'] = join(' ', array_unique(preg_split('|\s+|', strtoupper($headers['x-um-flags']))));
        } else {
            $myarray['flags'] = '';
        }
        $myarray['unread'] = (stristr($myarray['flags'], $this->flags['seen']) === false ? true : false);

        /*
         * Now, create canon Date
         */
        $received = preg_replace('|  |', ' ', $headers['received'] ?? '');
        $user_date = preg_replace('|  |', ' ', $headers['date'] ?? '');

        if (preg_match('/([0-9]{1,2}[ ]+[A-Z]{3}[ ]+[0-9]{4}[ ]+[0-9]{1,2}:[0-9]{1,2}:[0-9]{1,2})[ ]?((\+|-)[0-9]{4})?/', $received, $regs)) {
            //eg. Tue, 4 Sep 2001 16:22:31 -0000
            $mydate = $regs[1];
            $mytimezone = $regs[2];
            if (empty($mytimezone)) {
                if (preg_match('/((\\+|-)[0-9]{4})/i', $user_date, $regs)) {
                    $mytimezone = $regs[1];
                } else {
                    $mytimezone = $this->prefs['timezone'];
                }
            }
        } elseif (preg_match('|(([A-Z]{3})[ ]+([0-9]{1,2})[ ]+([0-9]{1,2}:[0-9]{1,2}:[0-9]{1,2})[ ]+([0-9]{4}))|i', $received, $regs)) {
            //eg. Tue Sep 4 16:26:17 2001 (Cubic Circle's style)
            $mydate = $regs[3].' '.$regs[2].' '.$regs[5].' '.$regs[4];
            if (preg_match('/((\\+|-)[0-9]{4})/i', $user_date, $regs)) {
                $mytimezone = $regs[1];
            } else {
                $mytimezone = $this->prefs['timezone'];
            }
        } elseif (preg_match('/([0-9]{1,2}[ ]+[A-Z]{3}[ ]+[0-9]{4}[ ]+[0-9]{1,2}:[0-9]{1,2}:[0-9]{1,2})[ ]?((\+|-)[0-9]{4})?/i', $user_date, $regs)) {
            //eg. Tue, 4 Sep 2001 16:22:31 -0000 (from Date header)
            $mydate = $regs[1];
            $mytimezone = $regs[2];
            if (empty($mytimezone)) {
                if (preg_match('/((\\+|-)[0-9]{4})/i', $user_date, $regs)) {
                    $mytimezone = $regs[1];
                } else {
                    $mytimezone = $this->prefs['timezone'];
                }
            }
        } else {
            $mydate = date('d M Y H:i');
            $mytimezone = $this->prefs['timezone'];
        }
        $headers['date'] = $this->buildMimeDate($mydate, $mytimezone);

        /*
         * Now, clean up some headers[] values
         */
        $headers['subject'] = $this->_decodeMimeString($headers['subject'] ?? '');

        $receiptTo = $this->getFirstOfNames($headers['disposition-notification-to'] ?? '');
        $headers['x-receipt-to'] = $receiptTo[0]['mail'] ?? null;

        if (!empty($headers['message-id'])) {
            $headers['message-id'] = trim(preg_replace('|<(.*)>|', "$1", trim($headers['message-id'])));
        }
        if (!empty($headers['x-priority']) && empty($headers['priority'])) {
            $headers['priority'] = $headers['x-priority'][0];
        } elseif (empty($headers['priority'])) {
            $headers['priority'] = 3;
        }
        if (!empty($headers['content-transfer-encoding'])) {
            $headers['content-transfer-encoding'] = str_replace('GM', '-', $headers['content-transfer-encoding']);
        }
        /* for now, until we actually parse the body */
        $ct = preg_match('|\s*([^/]+)/([^ ;]+)|', $headers['content-type'] ?? '', $m);
        $m += ['', '', ''];
        $myarray['type'] = ($ct ? $m[1] : 'text');
        $myarray['subtype'] = ($ct ? $m[2] : 'plain');
        $myarray['attach'] = ((!strcasecmp($m[1], 'application'))
            || ((!strcasecmp($m[1], 'multipart') && (!strcasecmp($m[2], 'mixed') || !strcasecmp($m[1], 'related')))));
        /*
         * Date and Subject are top level, as well as in the headers[]
         */
        $myarray['date'] = $headers['date'];
        $myarray['subject'] = $headers['subject'];
        $myarray['message-id'] = $headers['message-id'] ?? '';
        $myarray['headers'] = $headers;
        return $myarray;
    }

    /**
     * Convert a TIMESTAMP value into a RFC-compliant date
     * Vola's note: I think it does exactly the opposite...
     */
    public function buildMimeDate($mydate, $timezone = '+0000', $server_timezone_offset = '-0000')
    {
        // check if $timezone is valid
        if (!preg_match('/((\\+|-)[0-9]{4})/', $timezone)) {
            $timezone = '+0000';
        }
        // check if $mydate is valid, if no return current server time
        if (!$intdate = @strtotime($mydate)) {
            return time();
        }
        if (preg_match('/(\\+|-)+([0-9]{2})([0-9]{2})/', $timezone, $regs)) {
            $datetimezone = ($regs[1].$regs[2] * 3600) + ($regs[1].$regs[3] * 60);
        } else {
            $datetimezone = 0;
        }
        if (preg_match('/(\\+|-)+([0-9]{2})([0-9]{2})/', $this->prefs['timezone'], $regs)) {
            $usertimezone = ($regs[1].$regs[2] * 3600) + ($regs[1].$regs[3] * 60);
        } else {
            $usertimezone = 0;
        }
        if (preg_match('/(\\+|-)+([0-9]{2})([0-9]{2})/', $server_timezone_offset, $regs)) {
            $servertimezone = ($regs[1].$regs[2] * 3600) + ($regs[1].$regs[3] * 60);
        } else {
            $servertimezone = 0;
        }

        /** Umm... the out time must be:
            mailTime - mailTimeOffset = UTCmailtime (es: 10.00 AM +0200 = 8.00 AM UTC or 10.00 AM -0400 = 2.00 PM... 10-(-4) = 14)
            UTCmailtime + useroffset = UserMailTime (es: user zone +0200, mailUTC 8.00 AM = 10.00 AM or with -0400 = 6.00 AM)
        */

        // debug echos
        /**		echo "Server offset time config:" .$server_timezone_offset ."<br>";
                echo "Date time offset:".$timezone ."<br>";
                echo "Date on function:".$mydate ."<br>";
                echo "Converted date + date offset + user offset  + server offset:".$intdate." ". $datetimezone ." ". $usertimezone ." ". $servertimezone ."<br>";
                echo "Returned time:".($intdate - $datetimezone + $usertimezone + $servertimezone) ."<br>"; */

        return ($intdate - $datetimezone + $usertimezone + $servertimezone);
    }

    /**
     * Parse the body content of the message
     * @param  array $msg Email message
     * @return boolean
     */
    public function parseBody(&$msg)
    {
        if ($msg['bparsed']) {
            return true;
        }
        // a folder of its own, so that two requests do not write the same files
        $tmp = $this->userfolder.'_tmp/';
        $this->_sweepTemp($tmp);
        $work = $tmp.bin2hex(random_bytes(8));
        $this->_mkdir($work);
        try {
            return $this->_parseInto($msg, $work);
        } finally {
            if (is_dir($work)) {
                $this->_rmDirR($work);
            }
        }
    }

    /** Remove what a parse left behind when it was cut short */
    private function _sweepTemp($tmp)
    {
        foreach (is_dir($tmp) ? array_diff(scandir($tmp), ['.', '..']) : [] as $entry) {
            if (@filemtime($tmp.$entry) < time() - 86400) {
                is_dir($tmp.$entry) && !is_link($tmp.$entry) ? $this->_rmDirR($tmp.$entry) : @unlink($tmp.$entry);
            }
        }
    }

    /** Add every part below $part that has content of its own to $files */
    private function _partFiles($part, &$files)
    {
        foreach (['Related', 'Attachments', 'Alternative', 'Signature', 'AppleFileHeader'] as $kind) {
            $children = $part[$kind] ?? [];
            if ($kind == 'Signature' || $kind == 'AppleFileHeader') {
                $children = $children ? [$children] : [];
            }
            foreach ($children as $child) {
                // the other form of the text, or the resource fork of a Mac file
                $skip = ($kind == 'AppleFileHeader' && ($child['Type'] ?? '') == 'application'
                        && ($child['SubType'] ?? '') == 'applefile')
                    || ($kind == 'Alternative' && in_array($child['Type'] ?? '', ['text', 'html']) && empty($child['FileName'])
                        && ($child['FileDisposition'] ?? '') != 'attachment');
                // an empty file has a name or says that it is one, but has no content
                if (!$skip && (isset($child['DataFile']) || isset($child['FileName'])
                        || ($child['FileDisposition'] ?? '') == 'attachment')) {
                    $files[] = $child;
                }
                $this->_partFiles($child, $files);
            }
        }
    }

    /**
     * A file name from a message header, as text that can be shown
     * @param string $raw
     * @param string $charset That of an RFC 2231 parameter
     * @return string
     */
    public static function fileName($raw, $charset = '')
    {
        $name = (string) $raw;
        if ($charset != '' && strcasecmp($charset, 'utf-8') && !str_contains($name, '=?')) {
            $name = self::convertCharset($name, 'UTF-8', $charset);
        }
        // RFC 2047 words: the space between two is not part of the name, and a character
        // may be split between them, so their bytes are joined before they are converted
        $pieces = preg_split('/(=\?[^?*\s][^?\s]*\?[bq]\?[^?]*\?=)/i', $name, -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = $bytes = $of = '';
        $flush = function () use (&$out, &$bytes, &$of) {
            $out .= $bytes === '' ? '' : self::convertCharset($bytes, 'UTF-8', $of);
            $bytes = '';
        };
        foreach ($pieces as $i => $piece) {
            if ($i % 2) {
                preg_match('/^=\?([^?*]+)(?:\*[^?]*)?\?([bq])\?([^?]*)\?=$/i', $piece, $m);
                if (strcasecmp($m[1], $of)) {
                    $flush();
                }
                $of = $m[1];
                $bytes .= strtolower($m[2]) == 'b' ? base64_decode($m[3])
                    : quoted_printable_decode(str_replace('_', ' ', $m[3]));
            } elseif ($piece !== '' && !($i > 0 && $i < count($pieces) - 1 && trim($piece) === '')) {
                $flush();
                $out .= $piece;
            }
        }
        $flush();
        if (!mb_check_encoding($out, 'UTF-8')) {
            $out = self::convertCharset($out, 'UTF-8', 'Windows-1252');
        }
        // no control characters, nor those that reorder text to disguise an extension
        $out = preg_replace('/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $out);
        // no path. Not basename(), which drops non-ASCII letters in some locales
        $out = trim(preg_replace('~^.*[/\\\\]~su', '', $out));
        if ($out == '.' || $out == '..') {
            return '';
        }
        if (mb_strlen($out, 'UTF-8') > 255) {
            $ext = preg_match('/\.[^.]{1,16}$/u', $out, $e) ? $e[0] : '';
            $out = mb_substr($out, 0, 255 - mb_strlen($ext, 'UTF-8'), 'UTF-8').$ext;
        }
        return $out;
    }

    /** parseBody(), with $work to put the parts in */
    private function _parseInto(&$msg, $work)
    {
        $path = $this->getPath($msg)[0];
        $parser = new Mparser();
        $parser->decode_bodies = 1;
        //$parser->decode_headers = 0;
        //$parser->extract_addresses = 0;
        $parser->ignore_syntax_errors = 1;
        $parser->track_lines = 0;
        $parser->use_part_file_names = 0;     // the sender's names may not be fit for files
        $parser->message_buffer_length = $this->ts_buffersz / 2;
        $p = [
            'File' => $path,
            'SkipBody' => 0,
            'SaveBody' => $work,
        ];
        $decoded = [];
        if (!$parser->Decode($p, $decoded)) {
            $this->triggerError("Bad decoding of message[{$msg['folder']}:{$msg['uidl']}",
                __FUNCTION__, __LINE__);
            return false;
        }
        $a = [];
        if (!$parser->Analyze($decoded[0], $a)) {
            $this->triggerError("Bad structure of message[{$msg['folder']}:{$msg['uidl']}] {$parser->error}",
                __FUNCTION__, __LINE__);
            return false;
        }
        $path .= $this->psuffix;
        /*
         * Uggg. when we are treating w/ the actual email
         * message itself (txt or html) we need to do so
         * as a string. Hopefully, this is OK since the
         * actual message is small where it's the attachments
         * et.al. which are the sizable bits (we hope!)
         * TODO: Chunk this somehow
         */
        // Nothing to show, such as a message that is only an image: offer it as a file.
        if ((isset($a['DataFile']) || isset($a['FileName']) || ($a['FileDisposition'] ?? '') == 'attachment')
                && ($a['Type'] ?? '') != 'text') {
            $a['Attachments'][] = array_diff_key($a, ['Attachments' => 1, 'Alternative' => 1, 'Related' => 1,
                'Signature' => 1, 'AppleFileHeader' => 1]);
            unset($a['DataFile'], $a['Encoding']);
            $a['Type'] = 'text';
            $a['SubType'] = 'plain';
        }
        $data = '';
        if (isset($a['DataFile'])) {
            $data = file_get_contents($a['DataFile']);
        }
        if (isset($a['Encoding']) && strcasecmp($a['Encoding'], $this->charset)) {
            $data = self::convertCharset($data, $this->charset, $a['Encoding']);
        }
        if (!mb_check_encoding($data, 'UTF-8')) {
            $data = self::convertCharset($data, $this->charset, 'Windows-1252');
        }
        $files = [];
        $this->_partFiles($a, $files);
        $tag = bin2hex(random_bytes(6));
        $rows = [];
        $complete = true;       // if not, the next view parses the message again
        foreach ($files as $n => $b) {
            $filename = self::fileName($b['FileName'] ?? '', $b['FileNameCharacterSet'] ?? '');
            $row = [
                'name' => $filename != '' ? $filename : 'attachment-'.($n + 1),
                'size' => intval($b['DataLength'] ?? 0),
                'cid' => $b['ContentID'] ?? '',
                'localname' => $msg['uidl'].'_'.$tag.'_'.$n,
                'type' => $b['Type'],
                'subtype' => $b['SubType'],
                'disposition' => $b['FileDisposition'] ?? '',
                'flat' => $msg['flat'],
                'uidl' => $msg['uidl'],
                'folder' => $msg['folder'],
            ];
            [$apath, $adir] = $this->getPath($row, '_attachments');
            $this->_mkdir($adir);
            $this->debugMsg("Storing attachment: $apath");
            if (!(isset($b['DataFile']) ? @rename($b['DataFile'], $apath) : @file_put_contents($apath, '') === 0)) {
                // still listed: the user must know that the file is there
                $this->triggerError("Cannot store attachment $apath", __FUNCTION__, __LINE__);
                $complete = false;
            }
            $rows[] = $row;
        }
        // in one step: a request that dies here must not leave the files listed twice
        $old = $this->tdb->replaceAttachments($msg, $rows);
        // whichever set of files is not listed now goes; their names are new every time
        foreach ($old === false ? $rows : $old as $row) {
            @unlink($this->getPath($row, '_attachments')[0]);
        }
        if ($old === false) {
            return false;
        }
        // Saved as received: renderBody() makes it safe each time it is shown.
        $msg['bparsed'] = $this->saveFile($path, $data) && $complete;
        $msg['type'] = $a['Type'] ?? 'text';
        $msg['subtype'] = $a['SubType'] ?? 'plain';
        $this->tdb->doMessage($msg, ['bparsed', 'type', 'subtype']);
        return true;
    }

    /**
     * Split header and body into an array and return body as stream
     * @param mixed $email Email message
     * @param boolean $inisout If we are given a string, return a string
     * @return array
     */
    public function fetchStructure($email, $inisout = true)
    {
        $header = '';
        $body = $this->tstream();
        if (is_resource($email)) {
            rewind($email);
            while (!$this->_feof($email)) {
                $line = preg_replace('|\r?\n|', "\r\n", fread($email, $this->buffersz));
                $pos = strpos($line, "\r\n\r\n");
                if ($pos === false) {
                    $header .= $line;
                } else {
                    $header .= substr($line, 0, $pos);
                    fwrite($body, substr($line, $pos + 4));
                    break;
                }
            }
            while (!$this->_feof($email)) {
                $line = preg_replace('|\r?\n|', "\r\n", fread($email, $this->buffersz));
                fwrite($body, $line);
            }
            rewind($body);
            return ['header' => $header, 'body' => $body];
        }
        $separator = "\n\r\n";
        $delim = strpos($email, $separator);
        $header = trim(substr($email, 0, $delim));
        $bodypos = $delim + strlen($separator);
        if ($inisout) {
            return ['header' => $header, 'body' => substr($email, $bodypos)];
        }
        // else stream
        fwrite($body, substr($email, $bodypos));
        rewind($body);
        return ['header' => $header, 'body' => $body];
    }

    /**
     * Oposite of htmlentities.
     */
    protected function _unhtmlentities($string)
    {
        $trans_tbl = get_html_translation_table(HTML_ENTITIES);
        $trans_tbl = array_flip($trans_tbl);

        return strtr($string, $trans_tbl);
    }

    /**
     * Format a HTML message to be displayed as text if allow_html is off
     * @param string $str Message to convert
     * @return string
     */
    public static function html2Text($str)
    {
        $converter = new \Html2Text\Html2Text($str);
        return $converter->getText();
    }

    /**
     * parseBody UUEncoded attachments
     */
    protected function _uuDecode($data)
    {
        $b64chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/A';
        $uudchars = '`!"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\]^_ ';
        $lines = preg_split('/\r?\n/', $data);
        $encode = "";
        foreach ($lines as $line) {
            if ($line != '') {
                $count = (ord($line[0]) - 32) % 64;
                $count = ceil(($count * 4) / 3);
                $encode .= substr(ltrim($line), 1, $count);
            }
        }
        $encode = strtr($encode, $uudchars, $b64chars);
        while (strlen($encode) % 4) {
            $encode .= '=';
        }

        return base64_decode($encode);
    }

    /**
     * Removes or Add prefix to INBOX folder names as required
     * @param  string  $folder Folder name
     * @param  boolean $add    Add prefix?
     * @return string
     */
    public function fixPrefix($folder, $add = false)
    {
        $prefix = (string) $this->mail_prefix;
        if ($this->mail_protocol != IMAP || $prefix == '' || !strcasecmp($folder, 'inbox') || str_starts_with($folder, '_')) {
            return $folder;
        }
        $has = str_starts_with($folder, $prefix);
        if ($add) {
            return $has ? $folder : $prefix.$folder;
        }
        return $has ? substr($folder, strlen($prefix)) : $folder;
    }

    /**
     * Remove all files within a directory
     * @param  string $folder Directory to clean up
     * @return void
     */
    public static function cleanupDir($folder)
    {
        if (file_exists($folder) && is_dir($folder)) {
            foreach (scandir($folder) as $entry) {
                if ($entry != '.' && $entry != '..' && $entry != "") {
                    if (is_file($folder.'/'.$entry)) {
                        unlink($folder.'/'.$entry);
                    } elseif (is_dir($folder.'/'.$entry)) {
                        self::cleanupDir($folder.'/'.$entry);
                    }
                }
            }
        }
    }

    public static function getMicrotime()
    {
        $mtime = microtime();
        $mtime = explode(' ', $mtime);
        $mtime = (float) ($mtime[1]) + (float) ($mtime[0]);

        return ($mtime);
    }

    /**
     * Best guess on server name
     * @return string
     */
    public static function getServerName()
    {
        if (isset($_SERVER) && !empty($_SERVER['SERVER_NAME'])) {
            return $_SERVER['SERVER_NAME'];
        } elseif (function_exists('gethostname') && gethostname() != false) {
            return gethostname();
        } elseif (php_uname('n') != false) {
            return php_uname('n');
        } else {
            return 'localhost@localdomain';
        }
    }

    public static function simpleOutput($p1)
    {
        printf($p1);
    }

    /**
     * The page numbers to show under a list
     * @param string $prefix The address of a page, up to its number
     * @return list<array{n: int, link: string, current: bool}|array{gap: true}> Empty for a single page
     */
    public static function pageList(int $page, int $total, string $prefix): array
    {
        if ($total < 2) {
            return [];
        }
        $page = max(1, min($page, $total));
        $list = [];
        $last = 0;
        foreach (array_unique([1, ...range(max(1, $page - 2), min($total, $page + 2)), $total]) as $n) {
            if ($n > $last + 1) {
                $list[] = ['gap' => true];
            }
            $list[] = ['n' => $n, 'link' => $prefix.$n, 'current' => $n === $page];
            $last = $n;
        }

        return $list;
    }

    /**
     * Create TLS/SSL aware URL for server (eg: http://www.example.com/)
     * @return string
     */
    public static function createHttpUrl()
    {
        $hurl = 'http';
        if ((strtolower($_SERVER['HTTPS']) == 'on') || ($_SERVER['SERVER_PORT'] == 443)) {
            $hurl .= 's://';
        } else {
            $hurl .= '://';
        }
        $hurl .= ($_SERVER['HTTP_HOST'] ? $_SERVER['HTTP_HOST'] : $_SERVER['SERVER_NAME']);

        return $hurl;
    }

    /**
     * Create absolute URL of PHP script
     * @param  string  $url             URL to add
     * @param  boolean $add_scheme_host Whether we need http: part
     * @return string
     */
    public static function createAbsUrl($url, $add_scheme_host = true)
    {
        $nurl = "";
        if ($add_scheme_host) {
            $nurl .= self::createHttpUrl();
        }
        $nurl .= rtrim(dirname($_SERVER['PHP_SELF']), '/\\').'/'.$url;
        $nurl = str_replace('\\', '/', $nurl);    // Windows path fix
        return $nurl;
    }

    /**
     * Redirect user to location and die
     * @param string $location URL location
     * @param boolean $killsession Destroy session data
     * @return void
     */
    public function redirectAndExit($location, $killsession = false)
    {
        // on error the session should be killed, on badlogin no, i want my selected theme/lang
        if ($killsession) {
            $this->AuthSession->Kill();
        }

        if ($this->config['redirects_are_relative']) {
            $url = $location;
        } else {
            $url = self::createAbsUrl($location);
        }
        if (!empty($this->config['enable_debug'])) {
            echo("<hr><br><strong><font color=red>Debug enabled:</font></strong> <br><br><h3><a href=\"$url\">Click here</a> to go to <a href=\"$url\">$url</a></h3><br><br><br><br>");
        } elseif ($this->config['redirects_use_meta']) {
            echo <<<ENDOFREDIRECT
    <html>
     <head>
      <meta http-equiv="refresh" content="0;url=$url">
     </head>
     <body></body>
    </html>
ENDOFREDIRECT;
        } else {
            Header("Location: $url");
        }
        //       if (ob_get_level()) {
        //           ob_end_flush();
        //       }
        exit;
    }

    /**
     * Format a timestamp with a strftime()-style format, as used by
     * $lang['date_format']. Unknown specifiers are left as they are.
     * @param string $format
     * @param int|string $timestamp
     * @return string
     */
    public static function formatDate($format, $timestamp)
    {
        static $map = [
            'd' => 'd', 'e' => 'j', 'm' => 'm', 'y' => 'y', 'Y' => 'Y',
            'H' => 'H', 'I' => 'h', 'M' => 'i', 'S' => 's', 'p' => 'A',
            'a' => 'D', 'A' => 'l', 'b' => 'M', 'B' => 'F',
        ];
        $timestamp = (int) $timestamp;

        return preg_replace_callback(
            '/%(.)/s',
            function ($m) use ($map, $timestamp) {
                if ($m[1] === '%') {
                    return '%';
                }
                return isset($map[$m[1]]) ? date($map[$m[1]], $timestamp) : $m[0];
            },
            (string) $format
        );
    }

    /**
     *
     */
    public static function arrayQsort2ic(&$array, $column = 0, $order = 'ASC')
    {
        if (!is_array($array)) {
            return;
        }
        $oper = ($order == 'ASC') ? (1) : (-1);
        usort($array, fn ($a, $b) => strcasecmp($a[$column], $b[$column]) * $oper);
        reset($array);
    }

    /**
    *
    */
    public static function arrayQsort2(&$array, $column = 0, $order = 'ASC')
    {
        if (!is_array($array)) {
            return;
        }
        $oper = ($order == 'ASC') ? (1) : (-1);
        usort($array, fn ($a, $b) => strnatcmp($a[$column], $b[$column]) * $oper);
        reset($array);
    }

    /**
     *
     */
    public static function arrayQsort2int(&$array, $column = 0, $order = 'ASC')
    {
        // The column value must be an int value
        if (!is_array($array)) {
            return;
        }
        if ($order == 'ASC') {
            usort($array, fn ($a, $b) => $a[$column] <=> $b[$column]);
        } else {
            usort($array, fn ($a, $b) => $b[$column] <=> $a[$column]);
        }
        reset($array);
    }

    /**
     * Load user prefs
     * @param string $user User email
     * @param string $file Prefs filename
     * @return void
     */
    public function loadPrefs($user = 'unknown@example.com', $file = 'prefs.upf')
    {
        $pref_file = $this->userdatafolder.'/'.self::fsSafeFile($file);

        $defaults = [];
        foreach ($this->config['default_preferences'] as $key => $val) {
            if (preg_match('|_default$|', $key)) {
                $defaults[substr($key, 0, -8)] = $val;
            }
        }
        if (!file_exists($pref_file)) {
            $this->prefs = $defaults;
            $this->prefs['real-name'] = UCFirst(substr($user, 0, strpos($user, '@')));
            $this->prefs['reply-to'] = $user;
            $this->prefs['version'] = '0.0.0'; // Just in case we want them to check on 1st login
        } else {
            $prefs = file_get_contents($pref_file);
            $prefs = @unserialize(~$prefs, ['allowed_classes' => false]);
            $prefs = is_array($prefs) ? $prefs : [];
            // Earlier versions escaped these on every save. The config's defaults never were.
            if (empty($prefs['raw_text'])) {
                foreach (['real-name', 'reply-to', 'signature'] as $key) {
                    while (is_string($prefs[$key] ?? null)
                            && ($plain = htmlspecialchars_decode($prefs[$key], ENT_QUOTES)) !== $prefs[$key]) {
                        $prefs[$key] = $plain;
                    }
                }
            }
            // Files saved by earlier versions can lack keep_on_server, among others.
            $this->prefs = $prefs + $defaults;
        }
        $this->prefs['raw_text'] = true;
        if ($this->mail_protocol == IMAP && empty($this->prefs['empty_chosen'])) {
            // These are the server's own Trash and Junk: only empty them for a user
            // who said so, not because of a default that was saved along the way.
            $this->prefs['empty_trash'] = $this->prefs['empty_spam'] = false;
        }
        foreach ($this->config['default_preferences'] as $key => $val) {
            if (preg_match('|^force_|', $key)) {
                if ($val !== null) {
                    $pref = substr($key, 6);
                    $this->prefs[$pref] = $val;
                }
            }
        }
        // It was once saved as a number. -1200 as one came from a form with nothing selected.
        $zone = $this->prefs['timezone'] ?? 0;
        $this->prefs['timezone'] = sprintf('%+05d', $zone === -1200 ? 0 : intval($zone));
    }

    /**
     * Save prefs
     * @param array $prefarray Hash of user prefs
     * @param string $file Prefs filename
     * @return void
     */
    public function savePrefs($prefarray, $file = 'prefs.upf')
    {
        $pref_file = $this->userdatafolder.'/'.self::fsSafeFile($file);

        $f = fopen($pref_file, 'w');
        if (!$f) {
            $this->triggerError("cannot fopen $pref_file", __FUNCTION__, __LINE__);
            return;
        }
        fwrite($f, ~serialize($prefarray));
        fclose($f);
    }

    /**
     * Whether preferences saved by one version will do for another: the same major
     * and minor. A development build accepts any.
     * @param string|null $theirs
     * @param string $ours
     * @return boolean
     */
    public static function sameRelease($theirs, $ours)
    {
        [$theirMajor, $theirMinor] = array_pad(explode('.', (string) $theirs), 2, null);
        [$major, $minor, , $dev] = array_pad(explode('.', $ours), 4, null);
        return $theirs == $ours || $dev || ($theirMajor == $major && $theirMinor == $minor);
    }

    /**
     * Load in Telaen config
     * @param string $cfile File to read config from
     * @param boolean $merge Merge w/ existing stored config
     * @return array
     */
    public function loadConfig($cfile = 'configv2', $merge = true)
    {
        $cfile = self::fsSafeFile($cfile);
        $config = [];
        include_once '../include/config/'.$cfile.'-default.php';
        @include_once '../include/config/'.$cfile.'.php';
        if ($merge) {
            $this->config = array_merge($this->config, $config);
        }
        return $config;
    }

    /**
     * The strings of a language, in English where it has none
     * @param string $dir Directory of the language files
     * @param string $lang Name of the language file, without .php
     * @return array
     */
    public static function loadLang(string $dir, string $lang): array
    {
        $read = static function (string $file): array {
            $lang = [];
            require $file;
            return $lang;
        };
        return array_replace($read("$dir/en_US.php"), $read("$dir/$lang.php"));
    }

    /**
     * Get Email headers from stored file
     * @param string $strfile File to read headers from
     * @return string
     */
    public static function getHeadersFromCache($strfile)
    {
        if (!file_exists($strfile)) {
            return '';
        }
        $result = "";
        $f = fopen($strfile, 'rb');
        while (!self::_feof($f)) {
            $result .= preg_replace('|\n|', "", fread($f, 1024));
            $pos = strpos($result, '\r\r');
            if (!($pos === false)) {
                $result = substr($result, 0, $pos);
                break;
            }
        }
        fclose($f);
        unset($f);
        unset($pos);
        unset($strfile);

        return preg_replace('|\r|', '\r\n', trim($result));
    }

    /**
     * Text from the browser: valid UTF-8, without control characters
     * @param mixed $text
     * @param boolean $multiline Keep line breaks and tabs
     * @return string
     */
    public static function cleanText($text, $multiline = false)
    {
        if (!is_scalar($text)) {
            return '';
        }
        $text = mb_scrub((string) $text, 'UTF-8');
        if ($multiline) {
            return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
        }
        return trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));
    }

    /**
     * The name of an existing folder, as a request gave it. Not trimmed: another
     * folder can differ by nothing but a space at the end.
     * @return string|null
     */
    public static function folderName($name)
    {
        return is_string($name) && !preg_match('/[\x00-\x1F\x7F]/', $name) ? mb_scrub($name, 'UTF-8') : null;
    }

    /**
     * Force variable to a specific type
     * @param mixed $var Variable to cast
     * @param mixed $cast Type to cast $var to
     * @return mixed
     */
    public static function caster($var, $cast = 'string')
    {
        switch (gettype($cast)) {
            case 'boolean':
                $var = (bool) $var;
                break;
            case 'integer':
                $var = (int) $var;
                break;
            case 'double':
                $var = (float) $var;
                break;
            case 'string':
                $var = self::cleanText($var);
                break;
            case 'array':
                $var = (array) $var;
                break;
            case 'object':
                $var = (object) $var;
                break;
        }

        return $var;
    }

    /**
     * Pull various elements from array if they exist
     * @param array $whofrom Array to pull elements from
     * @param array $my_vars Elements to pull from $whofrom
     * @param mixed $cast Type to cast ELement to
     * @param boolean $multiline These are texts: keep their line breaks
     * @return array
     */
    public static function pullFromArray(&$whofrom, $my_vars = [], $cast = 'string', $multiline = false)
    {
        $whoto = [];
        foreach ($my_vars as $to_pull) {
            if (isset($whofrom[$to_pull])) {
                $whoto[$to_pull] = $multiline ? self::cleanText($whofrom[$to_pull], true)
                    : self::caster($whofrom[$to_pull], $cast);
            }
        }
        return $whoto;
    }

    /**
     * Convert bytes to Kilo/Mega/Gigabytes
     * @param int $val Number of bytes
     * @return string Converted value
     */
    public static function bytes2bkmg($val)
    {
        $a = "";
        foreach (['b', 'k', 'M', 'G'] as $a) {
            if ($val > 1024) {
                $val /= 1024;
            } else {
                break;
            }
        }
        return round($val, 1).$a;
    }

    /**
     * Convert Kilo/Mega/Gigabytes to actual bytes
     * @param string $val Size
     * @return int Number of bytes
     */
    public static function bkmg2bytes($val)
    {
        switch (substr(trim($val), -1)) {
            case 'k':
            case 'K':
                $val = intval($val) * 1024;
                break;
            case 'm':
            case 'M':
                $val = intval($val) * 1024 * 1024;
                break;
            case 'G':
            case 'g':
                $val = intval($val) * 1024 * 1024 * 1024;
                break;
            case 'b':
            case 'B':
                break;
        }
        return intval($val);
    }

    protected static function _feof($handle)
    {
        if (!isset($handle) || !is_resource($handle)) {
            return true;
        }
        return feof($handle);
    }

    /**
     * Return the representation of $var (large chunk o' data)
     * as either a large string or a resource (temp stream handle)
     * @param mixed $var Var to get representation of
     * @param bool $stream Return as a stream?
     * @param mixed $mem Buffer size
     * @return resource|string
     */
    public function blob($var, $stream = true, $mem = null)
    {
        if ($stream) {
            if (is_resource($var)) {
                rewind($var);
                return $var;
            }
            $pts = $this->tstream($mem);
            if (!is_null($var)) {
                if (!self::_writeAll($pts, (string) $var)) {
                    return false;
                }
                rewind($pts);
            }
            return $pts;
        } else {
            if (is_resource($var)) {
                rewind($var);
                return stream_get_contents($var);
            }
            return strval($var);
        }
    }

    /**
     * Create a PHP Temporary stream for large data blobs
     * @param mixed $mem Memory size to allocate (0 == all memory)
     * @return resource
     */
    public function tstream($mem = null)
    {
        if ($mem === null) {
            $mem = $this->ts_buffersz;
        }
        if ($mem) {
            $f = fopen("php://temp/maxmemory:{$mem}", 'wb+');
        } else {
            $f = fopen("php://memory", 'wb+');
        }
        if ($f === null) {
            $this->triggerError("fopen failed", __FUNCTION__, __LINE__);
        }
        return $f;
    }

    /**
     * Parse a THREAD string (eg: '(2)(3 6 (4 23)(44 7 96))'
     * @param string $thread
     * @return array
     */
    public static function parseThread($thread)
    {
        $thread = preg_replace('|[^ ()[:alnum:]]|', '', $thread);
        $end = strlen($thread);
        $stack = [];
        $pstack = [];
        $depth = 0;
        $start = null;
        $out = [];
        $parent = null;
        for ($i = 0; $i < $end; $i++) {
            switch ($thread[$i]) {
                case '(':
                    $stack[] = $depth;
                    $start = null;
                    $pstack[] = $parent;
                    break;
                case ' ':
                    if ($start !== null) {
                        $parent = array_pop($pstack);
                        $uid = substr($thread, $start, $i - $start);
                        $out[] = [$uid, $depth, $parent];
                        $pstack[] = $parent = $uid;
                        $depth++;
                        $start = null;
                    }
                    break;
                case ')':
                    $parent = array_pop($pstack);
                    if ($start !== null) {
                        $out[] = [substr($thread, $start, $i - $start), $depth, $parent];
                    }
                    $parent = end($pstack);
                    $depth = array_pop($stack);
                    $start = null;
                    break;
                default:
                    if ($start === null) {
                        $start = $i;
                    }
                    break;
            }
        }
        return $out;
    }

}
