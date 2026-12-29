<?php
/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/

/**
 * LocalMox - SQLite3-based local caching and email storage.
 * @package Telaen
 * @author Jim Jagielski (jimjag) <jimjag@gmail.com>
 */
namespace Telaen;

class LocalMbox extends \SQLite3
{
    /**
     * @var string Current Emailbox/folder
     */
    private $current_folder = "";
    /**
     * @var string user's folder
     */
    private $userfolder = "";
    /**
     * @var string path to DB
     */
    private $db = null;
    /**
     * @var bool Force creation of all tables, even if they already exist
     */
    private $force_new = false;
    /**
     * @var array Schema of 'folders' table
     */
    private $fschema = [
        'name' => 'TEXT NOT NULL',
        'system' => 'INT NOT NULL', // Is it a system folder?
        'size' => 'INT DEFAULT 0',
        'count' => 'INT DEFAULT 0',
        'unread' => 'INT DEFAULT 0',
        'refreshed' => 'INT DEFAULT 0', // time() of last refresh from server
        'version' => 'INT DEFAULT 0', // Have we read old messages?
        'prefix' => 'TEXT DEFAULT ""', // IMAP: name on the server, where it differs from ours
        'table_name' => 'TEXT DEFAULT ""',
        'dirname' => 'TEXT NOT NULL',
    ];
    /**
     * @var array Schema of 'attachs' table
     */
    private $aschema = [
        'size' => 'INT DEFAULT 0',
        'flat' => 'INT DEFAULT 0',
        'cid' => 'TEXT DEFAULT ""',
        'folder' => 'TEXT NOT NULL',
        'disposition' => 'TEXT DEFAULT ""',
        'uidl' => 'TEXT NOT NULL',
        'localname' => 'TEXT DEFAULT ""',
        'name' => 'TEXT NOT NULL',
        'type' => 'TEXT DEFAULT ""',
        'subtype' => 'TEXT DEFAULT ""',
    ];
    /**
     * @var array Schema of message data for each folder
     */
    private $mschema = [
        'date' => 'INT DEFAULT 0',
        'id' => 'INT DEFAULT 0', // Index in messages[]
        'mnum' => 'INT DEFAULT 0', // message number (POP3)
        'size' => 'INT DEFAULT 0',
        'attach' => 'INT DEFAULT 0', // Does it have attachments?
        'islocal' => 'INT DEFAULT 0', // Does it live on web server?
        'iscached' => 'INT DEFAULT 0', // Do we have a cached copy?
        'uid' => 'INT DEFAULT 0', // IMAP UID
        'flat' => 'INT DEFAULT 0',
        'unread' => 'INT DEFAULT 1',
        'bparsed' => 'INT DEFAULT 0', // Has body been parsed (for attachements)
        'subject' => 'TEXT DEFAULT ""',
        'message-id' => 'TEXT DEFAULT ""',
        'folder' => 'TEXT NOT NULL',
        'flags' => 'TEXT DEFAULT ""',
        'localname' => 'TEXT DEFAULT ""',
        'type' => 'TEXT DEFAULT "text"',
        'subtype' => 'TEXT DEFAULT "plain"',
        'uidl' => 'TEXT NOT NULL PRIMARY KEY', // Our unique key (md5)
        'ouidl' => 'TEXT DEFAULT ""', // Old uidl from Telaen 1.x
        'header' => 'TEXT DEFAULT ""', // Raw header for Email
        'headers' => 'TEXT DEFAULT "a:0:{}"', // NOTE: array of headers
    ];

    /**
     * @var array Hash: All Email boxes/folders; key = name
     */
    public $folders = [];
    /**
     * @var array List of all attachments per message
     */
    public $attachments = [];
    /**
     * @var array List: All messages from the current email folder;
     */
    public $messages = [];
    /**
     * @var array Hash: key = uidl; value = index to this->messages
     */
    public $m_idx = [];
    /**
     * @var array List of all folders/directories
     */
    public $allfolders = [];
    /**
     * @var string Directory name of the users' "info data" folder
     */
    public $udatafolder = '_infos';
    /**
     * @var array Hash: key = message; value = array() of field changes
     */
    private $m_delta = [];
    /**
     * @var array List of all folders/directories we need
     */
    private $_system_folders = ['inbox', 'spam', 'trash', 'drafts', 'sent'];
    /**
     * @var array List of folders/directors hidden from the user
     */
    private $_data_folders = ['_attachments', '_infos', '_tmp', '_upload'];
    /**
     * $var array List of all folders/dir we need to worry about
     */
    private $_folders = [];
    /**
     * @var array Hash: key = uidl; value = is it in the DB?
     */
    private $_indb = [];
    /**
     * @var array List of folders that have been changed and need to be synced
     */
    private $_folder_need_sync = [];
    /**
     * @var bool method return status
     */
    private $_ok = true;
    /**
     * @var array Log method return log entry
     */
    private $_log = [];
    /**
     * @var array List
     * Some message elements are arrays, that need to be serialize when storing and
     * unserialize when read. Thankfully, all these are unique field names and
     * so we don't need to check that we are updating/inserting messages, specifically,
     * when serializing.
     */
    private $_m_serialize = ['headers'];

    /**
     * Construct: open DB and create tables if needed
     * @param string $userfolder
     * @param boolean $force_new
     * @param int $dirperm Mode for directories created here
     */
    public function __construct($userfolder, $force_new = false, $dirperm = 0700)
    {
        $this->_allok();
        $this->userfolder = $userfolder;
        $this->force_new = $force_new;
        $this->_folders = array_merge($this->_system_folders, $this->_data_folders);
        $this->db = $userfolder.$this->udatafolder.'/mboxes.db';
        if (!is_dir(dirname($this->db))) {
            mkdir(dirname($this->db), $dirperm, true);
        }
        $exists = is_writable($this->db);
        parent::__construct($this->db, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        //$this->open($this->db, SQLITE3_OPEN_READWRITE| SQLITE3_OPEN_CREATE);
        // another request of the same user may be writing
        $this->busyTimeout(5000);
        $this->query('PRAGMA synchronous = 0;');
        $this->query('PRAGMA journal_mode = MEMORY;');
        if (!$exists || $force_new) {
            $this->initTables();
        }
        $this->getFolders();
        register_shutdown_function([$this, '__destruct']);
    }

    public function __destruct()
    {
        $this->syncMessages();
        $this->close();
    }

    /**
     * Create all required SQLite3 tables
     *
     */
    public function initTables()
    {
        $this->_allok();
        $table = $this->_createQuery('folders', $this->fschema);
        if ($this->exec($table) == false) {
            $this->_ok = false;
            $this->_log[] = "bad exec: $table";
        }

        $table = $this->_createQuery('attachs', $this->aschema);
        if ($this->exec($table) == false) {
            $this->_ok = false;
            $this->_log = "bad exec: $table";
        }
        $ok = $this->_ok;
        foreach($this->_folders as $foo) {
            $this->newFolder(['name' => $foo, 'dirname' => $foo]);
        }
        /*
         * We may have folders from previous installs. Check
         */
        foreach (scandir($this->userfolder) as $entry) {
            if (is_dir($this->userfolder.$entry)
                && $entry != '..'
                && $entry != '.'
                && !isset($this->folders[$entry])) {
                $this->newFolder(['name' => $entry, 'dirname' => $entry]);
            }
        }
        $this->_ok = $this->_ok && $ok;
        return $this->_ok;
    }

    /**
     * Return array of all required folders
     * @return array
     */
    public function requiredDirs() {
        return $this->_folders;
    }

    private function calcFolderSize($path)
    {
        $total_size = 0;
        $path = rtrim($path, '/').'/';

        foreach(scandir($path) as $f) {
            if ($f != "." && $f != "..") {
                $nfile = $path.$f;
                if (is_dir($nfile)) {
                    $size = $this->calcFolderSize($nfile);
                    $total_size += $size;
                }
                else {
                    $size = filesize($nfile);
                    $total_size += $size;
                }
            }
        }
        return $total_size;
    }

    /**
     * Return Current status and log entries (if any).
     * Resets all.
     * @return array
     */
    public function status()
    {
        $ret = [$this->_ok, $this->_log];
        $this->_allok();
        return $ret;
    }

    /**
     * Create array of allowable entry/type from a baseline schema
     * @param mixed $fields
     * @param array $schema
     * @return array
     */
    private function _createUplist($fields, $schema, $ignore=[])
    {
        $tmp = [];
        $thelist = [];
        if ($fields == "*") {
            $tmp = array_keys($schema);
        } elseif (is_array($fields) && count($fields) > 0) {
            foreach ($fields as $key) {
                $key = trim($key);
                if (isset($schema[$key])) {
                    $tmp[] = $key;
                }
            }
        } elseif (!is_array($fields)) {
            $this->_ok = false;
            $this->_log[] = "bad param fields";
            return null;
        } else {
            /* nothing to do... is this OK or an error? */
        }
        foreach ($tmp as $key) {
            $key = trim($key);
            if (!in_array($key, $ignore)) {
                $thelist[] = $key;
            }
        }
        if (!count($thelist)) {
            $this->_ok = false;
            $this->_log[] = "no valid fields";
            return null;
        }
        return $thelist;
    }

    /**
     * Creates the 'CREATE table' query
     * @param string $table
     * @param array $schema
     * @return string
     */
    private function _createQuery($table, $schema)
    {
        $query = sprintf('DROP TABLE IF EXISTS %s; CREATE TABLE %s (', $table, $table);
        foreach ($schema as $key => $val) {
            $query .= " '$key' $val,";
        }
        $query = rtrim($query, ",") . ');';
        return $query;
    }
    /**
     * Creates and Execute the 'UPDATE table SET... WHERE' statement
     * @param string $table Table to update
     * @param array $data Hash of data to update keyed by list
     * @param array $list List of elements to update
     * @param array $where the WHERE statement field and values (assume =)
     * @return boolean
     */
    private function _doUpdate($table, $data, $list, $where)
    {
        $query = sprintf('UPDATE %s SET ', $table);
        $temp = [];
        foreach ($list as $key) {
            $temp[] = " \"$key\"=?";
        }
        $query = $query.implode(', ', $temp).' WHERE ';
        $temp = [];
        foreach ($where as $key => $val) {
            $temp[] = "\"$key\"=?";
        }
        $query = $query.implode(' AND ', $temp).' ;';
        $stmt = $this->prepare($query);
        if (!$stmt) {
            $this->_ok = false;
            $this->_log[] = "prepare failed: $query";
            return false;
        }
        reset($list);
        $i = 1;
        foreach ($list as $key) {
            $val = $data[$key] ?? null;
            // an int binds by position; PHP 8 takes the string "1" as a parameter name
            $stmt->bindValue($i, (in_array($key, $this->_m_serialize) ? serialize($val) : $val));
            $i++;
        }
        foreach ($where as $key => $val) {
            $stmt->bindValue($i, $val);
            $i++;
        }
        $result = $stmt->execute();
        $stmt->close();
        if (!$result) {
            $this->_ok = false;
            $this->_log[] = "execute failed: $query";
            return false;
        }
        return true;
    }

    /**
     * Creates and Execute the 'INSERT into table (' statement
     * We re-use the prepared statement by assuming that all INSERTS
     * are the same.
     * @param string $table Table to update
     * @param array $data Hash of data to update keyed by list
     * @param array $list List of elements to insert
     * @return boolean
     */
    private function _doInsert($table, $data, $list)
    {
        $query = sprintf('INSERT into %s ("', $table);
        $query .= implode('","',$list);
        $query .= '") VALUES (?';
        reset($list);
        $query .= str_repeat(',?', count($list) - 1);
        $query .= ');';
        $stmt = $this->prepare($query);
        if (!$stmt) {
            $this->_ok = false;
            $this->_log[] = "prepare failed: $query";
            return false;
        }
        reset($list);
        $i = 1;
        foreach ($list as $key) {
            $val = $data[$key] ?? null;
            // an int binds by position; PHP 8 takes the string "1" as a parameter name
            $stmt->bindValue($i, (in_array($key, $this->_m_serialize) ? serialize($val) : $val));
            $i++;
        }
        if (!$stmt->execute()) {
            $this->_ok = false;
            $this->_log[] = "execute failed: $query";
            return false;
        }
        $stmt->close();
        return true;
    }

    /**
     * Return hex hash of string - Just need something *fast*
     * @param string $folder
     * @return string (hexint)
     */
    static public function getKey($folder)
    {
        return hash('md5', $folder);
    }

    static private function _get_table_name($folder)
    {
        return sprintf('folder_%s', self::getKey($folder));
    }

    /**
     * Return a file-system safe filename
     * @param string $str
     * @param boolean $delete
     * @return string
     */
    static public function fsSafeFile($str, $delete = false)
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
            function ($match) { return '_x'.dechex(ord($match[1])); },
            $str
        );
    }

    private function _allok()
    {
        $this->_ok = true;
        unset($this->_log);
        $this->_log = [];
    }

    /*********** Folders methods ***********/
    /**
     * Get list of all available folders/emailboxes
     * $this-folders auto-populated with hash
     * This is quick so a SELECT is OK.
     * @return array (reference)
     */
    public function &getFolders()
    {
        $query = 'SELECT * FROM folders';
        $result = $this->query($query);
        $this->folders = [];
        $this->allfolders = [];
        if ($result) {
            while ($foo = $result->fetchArray(SQLITE3_ASSOC)) {
                $this->allfolders[$foo['name']] = $foo;
                if (!in_array($foo['name'], $this->_data_folders)) {
                    $this->folders[$foo['name']] = $foo;
                }
            }
        } else {
            $this->_ok = false;
            $this->_log[] = "query failed: $query";
        }
        return $this->folders;
    }

    /**
     * Get folder array
     * @param string $string
     * @return array
     */
    public function getFolder($name)
    {
        return $this->folders[$name];
    }

    /**
     * A directory for a new folder: never hidden, never one of ours, and not
     * shared with another folder, also on a disk that ignores upper and lower case
     */
    private function _newDirname($name)
    {
        if (in_array($name, $this->_folders, true)) {
            return $name;
        }
        $dir = self::fsSafeFile($name);
        $taken = array_map('strtolower', array_merge($this->_folders, array_column($this->folders, 'dirname')));
        if (!preg_match('/^[A-Za-z0-9]/', $dir) || in_array(strtolower($dir), $taken, true)) {
            $dir = 'f_'.self::getKey($name);
        }
        return $dir;
    }

    /**
     * Add new folder/emailbox to DB
     * @param array $folder
     * @param boolean $calc_size
     * @return boolean
     */
    public function newFolder($folder, $calc_size = false)
    {
        $folder['system'] = in_array($folder['name'], $this->_folders);
        /*
         * Since user folder names can be weird, on the file system,
         * make the dirname for the folder something safe (ie: a md5 hash
         * of the name). This requires, of course, that when we
         * create the local directory, we use the same name. :/
         */
        if (empty($folder['dirname'])) {
            $folder['dirname'] = $this->_newDirname($folder['name']);
        }
        if ($calc_size && is_dir($this->userfolder.$folder['dirname'])) {
            $folder['size'] = $this->calcFolderSize($this->userfolder.$folder['dirname']);
        }
        $table = self::_get_table_name($folder['name']);
        $folder['table_name'] = $table;
        foreach (['size', 'count', 'unread'] as $f) {
            if (!isset($folder[$f])) {
                $folder[$f] = 0;
            }
        }
        /*
         * First create the new table for the new folder (to hold the messages)
         */
        $query = $this->_createQuery($table, $this->mschema);
        if ($this->exec($query)) {
            /*
             * Now add it to the folders tables and array
             */
            if ($this->_doInsert('folders', $folder, array_keys($this->fschema))) {
                $this->folders[$folder['name']] = $folder;
                return true;
            } else {
                $this->_log[] = "_doInsert exec failed:";
            }
        }
        $this->_ok = false;
        $this->_log[] = "newFolder exec failed: $query";
        return false;

    }

    /**
     * Remove/delete a folder from the DB
     * @param string $folder Folder name to rm from DB
     * @return boolean
     */
    public function delFolder($folder)
    {
        $this->syncMessages();
        $query = 'DROP TABLE '.self::_get_table_name($folder).' ;';
        if ($this->exec($query)) {
            $stmt = $this->prepare("DELETE FROM folders WHERE name=:name ;");
            if (!$stmt) {
                $this->_ok = false;
                $this->_log[] = "prepare failed: $query";
                return false;
            }
            $stmt->bindValue(':name', $folder);
            if ($stmt->execute()) {
                unset($this->folders[$folder], $this->_folder_need_sync[$folder]);
                $stmt->close();
                return true;
            }
        }
        $this->_ok = false;
        $this->_log[] = "exec failed: $query";
        return false;

    }

    /**
     * Update misc field in folders
     * @param string $folder Folder name
     * @param string $field Name of field
     * @param string $val Option value to set it to (otherwise use current field)
     * @return boolean
     */
    public function updateFolderField($folder, $field, $val = null)
    {
        if (!isset($this->fschema[$field])) {
            $this->_ok = false;
            $this->_log[] = "bad field: $field";
            return false;
        }
        if (!isset($this->folders[$folder])) {
            $this->_ok = false;
            $this->_log[] = "bad folder name: $folder";
            return false;
        }
        if ($val !== null) {
            $this->folders[$folder][$field] = $val;
        }
        $query = "UPDATE folders SET \"$field\"=:val WHERE name=:name ;";
        $stmt = $this->prepare($query);
        if (!$stmt) {
            $this->_ok = false;
            $this->_log[] = "prepare failed: $query";
            return false;
        }
        $stmt->bindValue(':name', $folder);
        $stmt->bindValue(":val", $this->folders[$folder][$field]);
        if ($stmt->execute()) {
            $stmt->close();
            return true;
        } else {
            $this->_ok = false;
            $this->_log[] = "execute failed: ";
            return false;
        }
    }

     /**
      * Update inited field in folders to current time
      * @param string $folder Folder name
      * @return boolean
      */
     public function currentVersion($folder, $version)
    {
        return (($this->folders[$folder]['version'] ?? null) == $version);
    }

    /**
     * Update version field in folders
     * @param string $folder Folder name
     * @param int $version
     * @return boolean
     */
    public function upgradeVersion($folder, $version)
    {
        $stmt = $this->prepare("UPDATE folders SET version=:version WHERE name=:name ;");
        if (!$stmt) {
            $this->_ok = false;
            $this->_log[] = "prepare failed: UPDATE folders SET version=:version WHERE name=:name ;";
            return false;
        }
        $stmt->bindValue(':name', $folder);
        $this->folders[$folder]['version'] = $version;
        $stmt->bindValue(':version', $this->folders[$folder]['version']);
        if ($stmt->execute()) {
            $stmt->close();
            return true;
        } else {
            $this->_ok = false;
            $this->_log[] = "execute failed: ";
            return false;
        }
    }

    /*********** Messages methods ***********/

    /**
     * Get list of all email message headers in folder/emailbox
     * $this->headers auto-populated with array
     * @param string $folder
     * @param boolean $force TRUE to force a resync
     * @param string $sortby
     * @param string $sortorder
     * @return array
     */
    public function getMessages($folder, $force = false, $sortby = "", $sortorder = "")
    {
        if ($folder != $this->current_folder || $force) {
            /* keep sorting info between calls */
            static $ssortby = "";
            static $ssortorder = "";
            if ($sortby != $ssortby) {
                $ssortby = $sortby;
            }
            if ($sortorder != $ssortorder) {
                $ssortorder = $sortorder;
            }
            $this->syncMessages();
            $query = sprintf('SELECT * FROM %s ', self::_get_table_name($folder));
            if ($sortby && isset($this->mschema[$sortby])) {
                $query .= "ORDER BY '$sortby' ";
                if ($sortorder == 'ASC' || $sortorder == 'DESC') {
                    $query .= " $sortorder ";
                }
            }
            $query .= ';';
            $result = $this->query($query);
            $this->messages = [];
            $this->_indb = [];
            $this->m_idx = [];
            $index = 0;
            if ($result) {
                while ($foo = $result->fetchArray(SQLITE3_ASSOC)) {
                    foreach($this->_m_serialize as $k) {
                        $foo[$k] = unserialize($foo[$k]);
                    }
                    $this->messages[$index] = $foo;
                    $this->messages[$index]['idx'] = $index;
                    $this->m_idx[$foo['uidl']] = $index;
                    $this->_indb[$foo['uidl']] = true;
                    $index++;
                }
                $this->current_folder = $folder;
            } else {
                $this->_ok = false;
                $this->_log[] = "query failed: $query";
            }
        }
        return $this->messages;
    }

    /**
     * Record that our copy of a message is now the only one
     * @return boolean False if another request has removed the message
     */
    public function makeLocal($msg)
    {
        $this->syncMessages();
        return $this->_change('UPDATE %s SET islocal=1, iscached=1 WHERE uidl=:uidl;', $msg, true);
    }

    /**
     * Delete the row of a message, unless it has become local in the meantime
     * @return boolean Whether it was deleted
     */
    public function dropCachedMessage($msg)
    {
        $this->syncMessages();
        return $this->_change('DELETE FROM %s WHERE uidl=:uidl AND islocal=0;', $msg, false);
    }

    private function _change($query, $msg, $local)
    {
        $stmt = @$this->prepare(sprintf($query, self::_get_table_name($msg['folder'])));
        if (!$stmt) {
            return false;
        }
        $stmt->bindValue(':uidl', $msg['uidl']);
        $ok = @$stmt->execute() && $this->changes() == 1;
        $stmt->close();
        if ($this->current_folder == $msg['folder']) {
            $this->getMessages($msg['folder'], true);
        }
        return $ok;
    }

    /**
     * Give a local message a new id, because the server now uses its id for another
     */
    public function renameMessage($msg, $uidl, $localname)
    {
        $this->syncMessages();
        $table = self::_get_table_name($msg['folder']);
        $ok = @$this->exec('BEGIN IMMEDIATE;');
        foreach (["UPDATE $table SET uidl=:new, localname=:name WHERE uidl=:uidl;",
            'UPDATE attachs SET uidl=:new WHERE uidl=:uidl AND folder=:folder;'] as $query) {
            $stmt = $ok ? $this->prepare($query) : false;
            $ok = $stmt && $stmt->bindValue(':new', $uidl) && $stmt->bindValue(':uidl', $msg['uidl']);
            if ($ok) {
                @$stmt->bindValue(':name', $localname);
                @$stmt->bindValue(':folder', $msg['folder']);
                $ok = (bool) @$stmt->execute();
            }
        }
        $ok ? $this->exec('COMMIT;') : @$this->exec('ROLLBACK;');
        $this->getMessages($msg['folder'], true);
        return $ok;
    }

    /**
     * Note something as seen
     * @param string[] $keys
     * @return string[] Those that had not been seen before
     */
    public function firstSeen($keys)
    {
        $new = [];
        $this->exec('BEGIN IMMEDIATE;');
        $this->exec('CREATE TABLE IF NOT EXISTS seen (id TEXT PRIMARY KEY);');
        foreach ($keys as $key) {
            $stmt = $this->prepare('INSERT OR IGNORE INTO seen (id) VALUES (:id);');
            $stmt->bindValue(':id', $key);
            $stmt->execute();
            if ($this->changes() == 1) {
                $new[] = $key;
            }
            $stmt->close();
        }
        $this->exec('COMMIT;');
        return $new;
    }

    /**
     * Delete the rows of all messages that are not local
     * @param string $folder
     */
    public function delCached($folder)
    {
        $this->syncMessages();
        $this->exec(sprintf('DELETE FROM %s WHERE islocal=0;', self::_get_table_name($folder)));
        $this->getMessages($folder, true);
        $this->recount($folder);
    }

    /**
     * Set a folder's size, count and unread fields from its messages
     * @param string $folder
     */
    public function recount($folder)
    {
        $this->syncMessages();
        $row = $this->querySingle(sprintf('SELECT COUNT(*) AS count, COALESCE(SUM(size), 0) AS size,
            COALESCE(SUM(unread), 0) AS unread FROM %s;', self::_get_table_name($folder)), true);
        foreach ($row as $field => $val) {
            $this->updateFolderField($folder, $field, $val);
        }
    }

    /**
     * Get count of all email message headers in folder/emailbox
     * $this->headers is NOT changed!
     * @param string $folder
     * @param boolean $force TRUE to force a resync
     * @return integer
     */
    public function countMessages($folder, $force = false)
    {
        if ($folder != $this->current_folder || $force) {
            $query = sprintf('SELECT COUNT(*) FROM %s;', self::_get_table_name($folder));
            $result = $this->query($query);
            if ($result) {
                $count = $result->fetchArray(SQLITE3_NUM);
                return $count[0];
            } else {
                $this->_ok = false;
                $this->_log[] = "query failed: $query";
                return null;
            }
        }
        return count($this->messages);
    }

    /**
     * Add new email message to folder
     * @param array $msg
     * @param boolean $adj
     * @return boolean
     */
    public function newMessage($msg, $adj = false)
    {
        $thelist = $this->_createUplist(array_keys($msg), $this->mschema);
        if ($thelist == null || !is_array($thelist)) {
            return false;
        }
        if ($adj) {
            $this->folders[$msg['folder']]['size'] += $msg['size'];
            $this->folders[$msg['folder']]['count'] += 1;
            if ($msg['unread']) {
                $this->folders[$msg['folder']]['unread'] += 1;
            }
            $this->_folder_need_sync[$msg['folder']] = true;
        }
        return $this->_doInsert(self::_get_table_name($msg['folder']), $msg, $thelist);
    }

    /**
     * Take the email message array and update the fields in the DB
     * @param array $msg Message to be updated/synced in DB
     * @param Mixed $fields "*" for all, or array of fields
     * @return boolean
     */
    /*
     * The complexity is allow for the use of $this->mschema:
     *  Having the message schema defined in one location is nice.
     *  NOTE: Since the list of updated fields may change, re-use of
     *        prepared statements is kind of impossible
     */
    public function updateMessage($msg, $fields = "*")
    {
        $thelist = $this->_createUplist($fields, $this->mschema, ['uidl']);
        if ($thelist == null || !is_array($thelist)) {
            return false;
        }
        $this->_folder_need_sync[$msg['folder']] = true;
        return $this->_doUpdate(self::_get_table_name($msg['folder']), $msg, $thelist, ['uidl'=>$msg['uidl']]);
    }

    /**
     * Return the message associated w/ an ID
     * If folder is not active folder, reset as needed
     * @param string $id ID of message, either UIDL or index
     * @param string $folder Folder of message (or current folder if '')
     * @param boolean $is_uidl Is ID UIDL (true) or index (false)
     * @return array
     */
    public function getMessage($id, $folder = '', $is_uidl = true)
    {
        if (!empty($folder)) {
            $was = $this->current_folder;
            $this->getMessages($folder);
        }
        if ($is_uidl) {
            $id = $this->m_idx[$id ?? ''] ?? null;
        }
        $msg = ($id === null) ? null : ($this->messages[$id] ?? null);
        if (!empty($folder) && !(empty($was))) {
            $this->getMessages($was);
        }
        return $msg;
    }

    /**
     * Checks if message already exists
     * @param array $msg Message msg
     * @return boolean
     */
    public function messageExists($msg)
    {
        $uidl = $msg['uidl'];
        return (isset($this->m_idx[$uidl]) &&
            !empty($this->messages[$this->m_idx[$uidl]]['folder']));
    }

    /**
     * What the database fills in for fields a new message does not have
     * @return array
     */
    private function _defaults()
    {
        $row = [];
        foreach ($this->mschema as $field => $type) {
            if (preg_match('/^(INT|TEXT) DEFAULT "?([^"]*)/', $type, $m)) {
                $row[$field] = $m[1] == 'INT' ? (int) $m[2] : $m[2];
            }
        }
        foreach ($this->_m_serialize as $field) {
            $row[$field] = [];
        }
        return $row;
    }

    /**
     * Add or update this->messages with the msg
     * @param array $msg Message msg
     * @param array $keys List of fields to update (empty if we want to figure it out)
     */
    public function doMessage($msg, $keys = [])
    {
        // $this->messages has to be the list this message is in
        $this->getMessages($msg['folder']);
        if (isset($this->m_idx[$msg['uidl']])) {
            /* This is an UPDATE */
            $idx = $this->m_idx[$msg['uidl']];
            if (empty($keys)) {
                /*
                 * compare w/ local static copy and see what needs updating
                 * NOTE: This could fail weirdly if different local copies of $msg are
                 *       changed during execution, since the copies will not be in
                 *       sync.
                 */
                foreach ($msg as $k => $v) {
                    if (($v !== null) && (($this->messages[$idx][$k] ?? null) != $v) && ($k != 'uidl')) {
                        $keys[] = $k;
                        $this->messages[$idx][$k] = $v;
                    }
                }
            } else {
                /* Update these specific fields */
                foreach ($keys as $k) {
                    $this->messages[$idx][$k] = $msg[$k];
                }
            }
            if (count($keys) > 0) {
                $this->m_delta[] = [$this->messages[$idx], $keys];
            }
        } else {
            /* This is an INSERT */
            $msg += $this->_defaults();
            $this->messages[] = $msg;
            end($this->messages);
            $index = key($this->messages);
            $this->messages[$index]['idx'] = $index;
            $this->m_idx[$msg['uidl']] = $index;
            reset($this->messages);
            $this->m_delta[] = [$this->messages[$index], ['*']];
            $this->folders[$msg['folder']]['size'] += $msg['size'];
            $this->folders[$msg['folder']]['count'] += 1;
            if ($msg['unread']) {
                $this->folders[$msg['folder']]['unread'] += 1;
            }
            $this->_folder_need_sync[$msg['folder']] = true;
        }
    }

    /**
     * Update all changed/new headers for all email messages
     * from the changed list. The idea being that if we have
     * a lot of bulk updates, it's best(??) to simply use
     * our PHP arrays and update the DB all in one go
     * when we are finishing up.
     * NOTE: We are smart enough to know which messages are
     *       new, and need to be INSERTed and which ones are
     *       old, and just need UPDATE. We know this via looking
     *       at the message's UIDL entry. If it's in the _indb[]
     *       array, then we've read this message from the DB and
     *       thus should UPDATE. If not, then we have a new
     *       message.
     * @return boolean
     */
    public function syncMessages()
    {
        $retval = true;
        $adds = [];
        $ups = [];
        /* We need to add 1st, and then allow for updates */
        if (count($this->m_delta) > 0) {
            foreach ($this->m_delta as $foo) {
                if (!isset($this->_indb[$foo[0]['uidl']])) {
                    $adds[] = $foo[0];
                    $this->_indb[$foo[0]['uidl']] = true;
                } else {
                    $ups[] = $foo;
                }
            }
            if (count($adds) > 0) {
                foreach ($adds as $add) {
                    if (!$this->newMessage($add)) {
                        $retval = false;
                    }
                }
            }
            if (count($ups) > 0) {
                foreach ($ups as $foo) {
                    if (!$this->updateMessage($foo[0], $foo[1])) {
                        $retval = false;
                    }
                }
            }
            unset($this->m_delta);
            $this->m_delta = [];
        }
        if (count($this->_folder_need_sync) > 0) {
            foreach ($this->_folder_need_sync as $name=>$v) {
                $this->_doUpdate('folders', $this->folders[$name],
                    ['size', 'count', 'unread'], ['name' => $name]);
            }
            unset($this->_folder_need_sync);
            $this->_folder_need_sync = [];
        }

        return $retval;
    }

    /**
     * Delete email message from DB
     * @param array $msg
     * @return bool
     */
    public function delMessage($msg)
    {
        // or a row still waiting to be added would come back
        $this->syncMessages();
        $this->_ok = true;
        $query = sprintf("DELETE FROM %s WHERE uidl=:uidl ;", self::_get_table_name($msg['folder']));
        $isactive = ($msg['folder'] == $this->current_folder ? true : false);
        $stmt = $this->prepare($query);
        if (!$stmt) {
            $this->_ok = false;
            $this->_log[] = "prepare failed: $query";
            return false;
        }
        $stmt->bindValue(':uidl', $msg['uidl']);
        if (!$stmt->execute()) {
            $this->_ok = false;
            $this->_log[] = "exec failed: $query";
            return false;
        }
        $this->folders[$msg['folder']]['size'] -= $msg['size'];
        $this->folders[$msg['folder']]['count'] -= 1;
        if ($msg['unread']) {
            $this->folders[$msg['folder']]['unread'] -= 1;
            if ($this->folders[$msg['folder']]['unread'] < 0) {
                $this->folders[$msg['folder']]['unread'] = 0;
            }
        }
        /* If we deleted from the active folder, then update our array */
        $idx = $isactive ? ($this->m_idx[$msg['uidl']] ?? null) : null;
        if ($idx !== null) {
                unset($this->m_idx[$msg['uidl']]);
                unset($this->messages[$idx]);
        }
        $stmt->close();
        $this->_folder_need_sync[$msg['folder']] = true;
        return $this->_ok;
    }

    /**
     * Move message from one folder to another and update attachments as required
     * @param array $msg Message to move
     * @param string $to Folder to move to
     * @param boolean $adj Adjust folder settings?
     * @return bool
     */
    public function moveMessage(&$msg, $to)
    {
        $this->syncMessages();
        $from = $msg['folder'];
        if (!isset($this->folders[$to]) || $to == $from) {
            return false;
        }
        $new = $msg;
        $new['folder'] = $to;
        if (!@$this->exec('BEGIN IMMEDIATE;')) {
            return false;
        }
        $ok = @$this->newMessage($new);
        $queries = [
            'DELETE FROM '.self::_get_table_name($from).' WHERE uidl=:uidl;' => [],
            'UPDATE attachs SET folder=:to WHERE uidl=:uidl AND folder=:from;' => [':to' => $to, ':from' => $from],
        ];
        foreach ($queries as $query => $values) {
            $stmt = $ok ? $this->prepare($query) : false;
            if (!$stmt) {
                $ok = false;
                break;
            }
            foreach ($values + [':uidl' => $msg['uidl']] as $name => $value) {
                $stmt->bindValue($name, $value);
            }
            $ok = (bool) $stmt->execute();
            $stmt->close();
        }
        if (!$ok || !$this->exec('COMMIT;')) {
            $this->exec('ROLLBACK;');
            $this->_ok = false;
            $this->_log[] = "could not move {$msg['uidl']} from $from to $to";
            return false;
        }
        if ($this->current_folder == $from || $this->current_folder == $to) {
            $this->getMessages($this->current_folder, true);
        }
        $this->recount($from);
        $this->recount($to);
        $msg = $new;
        return true;
    }

    /**
     * Shift the mnum indexes either up or down by 1 for messages in a
     * specific folder
     * @param int $mnum mnum
     * @param string $folder Folder to update
     * @param bool $up Shift up (-1) or down (+1)
     * @return bool
     */
    public function shiftMessages($mnum, $folder = 'inbox', $up = true)
    {
        $folder = self::_get_table_name($folder);
        if ($up) {
            $query = "UPDATE {$folder} SET mnum = mnum - 1 WHERE mnum > :mnum ;";
        } else {
            $query = "UPDATE {$folder} SET mnum = mnum + 1 WHERE mnum > :mnum ;";
        }
        $stmt = $this->prepare($query);
        if (!$stmt) {
            $this->_ok = false;
            $this->_log[] = "prepare failed: UPDATE attachs";
            return false;
        }
        $stmt->bindValue(':mnum', $mnum);
        if (!$stmt->execute()) {
            $this->_ok = false;
            $this->_log[] = "execute failed: ";
            return false;
        }
        if ($folder == $this->current_folder) {
            $diff = $up ? -1 : 1;
            $count = count($this->messages);
            for ($i = 0; $i < $count; $i++) {
                if ($this->messages[$i]['mnum'] > $mnum) {
                    $this->messages[$i]['mnum'] += $diff;
                }
            }
        }
        return true;
    }

    /*********** Attachments methods ***********/

    /**
     * Get list of all available attachments associated with
     * this particular email message
     * $this-attachments auto-populated with array
     * @param array $msg
     * @return array
     */
    public function getAttachments($msg)
    {
        $query = 'SELECT * FROM attachs WHERE folder=:folder AND uidl=:uidl ;';
        $stmt = $this->prepare($query);
        $result = false;
        if ($stmt) {
            $stmt->bindValue(':folder', $msg['folder'] ?? '');
            $stmt->bindValue(':uidl', $msg['uidl'] ?? '');
            $result = $stmt->execute();
        }
        $this->attachments = [];
        if ($result) {
            $i = 0;
            while ($foo = $result->fetchArray(SQLITE3_ASSOC)) {
                $this->attachments[] = $foo;
            }
        } else {
            $this->_ok = false;
            $this->_log[] = "query failed: $query";
        }
        return $this->attachments;
    }

    public function addAttachment($attachment)
    {
        $thelist = $this->_createUplist(array_keys($attachment), $this->aschema);
        if ($thelist == null || !is_array($thelist)) {
            return false;
        }
        $this->attachments[] = $attachment;
        return $this->_doInsert('attachs', $attachment, $thelist);

    }

    /**
     * Make $rows the attachments of $msg, all or nothing
     * @return array|false The ones it had before
     */
    public function replaceAttachments($msg, $rows)
    {
        $this->syncMessages();
        if (!@$this->exec('BEGIN IMMEDIATE;')) {
            return false;
        }
        $old = $this->getAttachments($msg);
        $ok = $this->delAttachments($msg) !== false;
        foreach ($rows as $row) {
            $ok = $ok && $this->addAttachment($row);
        }
        if ($ok && @$this->exec('COMMIT;')) {
            return $old;
        }
        @$this->exec('ROLLBACK;');
        return false;
    }

    public function delAttachments($msg, $folder = null)
    {
        if ($folder !== null) {
            $msg['folder'] = $folder;
        }
        $query = 'DELETE FROM attachs WHERE folder=:folder AND uidl=:uidl ;';
        $stmt = $this->prepare($query);
        if (!$stmt) {
            $this->_ok = false;
            $this->_log[] = "prepare failed: $query";
            return false;
        }
        $stmt->bindValue(':uidl', $msg['uidl']);
        $stmt->bindValue(':folder', $msg['folder']);
        if (!$stmt->execute()) {
            $this->_ok = false;
            $this->_log[] = "exec failed: $query";
            return false;
        }
        return $this->getAttachments($msg);

    }

    public function delAttachment($localname, $msg, $folder = null)
    {
        if ($folder !== null) {
            $msg['folder'] = $folder;
        }
        $query = 'DELETE FROM attachs WHERE folder=:folder AND uidl=:uidl AND localname=:localname;';
        $stmt = $this->prepare($query);
        if (!$stmt) {
            $this->_ok = false;
            $this->_log[] = "prepare failed: $query";
            return false;
        }
        $stmt->bindValue(':uidl', $msg['uidl']);
        $stmt->bindValue(':folder', $msg['folder']);
        $stmt->bindValue(':localname', $localname);
        if (!$stmt->execute()) {
            $this->_ok = false;
            $this->_log[] = "exec failed: $query";
        }
        return $this->getAttachments($msg);
    }

    /**
     * Get count of all email message Attachments in folder/emailbox
     * @param array $msg
     * @return mixed
     */
    public function countAttachments($msg)
    {
        $query = 'SELECT COUNT(*) FROM attachs WHERE folder=:folder AND uidl=:uidl ;';
        $stmt = $this->prepare($query);
        if (!$stmt) {
            $this->_ok = false;
            $this->_log[] = "prepare failed: $query";
            return false;
        }
        $stmt->bindValue(':uidl', $msg['uidl']);
        $stmt->bindValue(':folder', $msg['folder']);
        $result = $stmt->execute();
        if ($result) {
            $count = $result->fetchArray(SQLITE3_NUM);
            return $count[0];
        } else {
            $this->_ok = false;
            $this->_log[] = "query failed: $query";
            return null;
        }
    }
}
