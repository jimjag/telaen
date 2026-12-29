<?php
/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/
define('I_AM_TELAEN', basename($_SERVER['SCRIPT_NAME']));

use Telaen\Telaen;

@ini_set('output_buffering',      1024);
@ob_start();

// load session management
require './inc/init.php';
/* @var $TLN Telaen */

if (!$auth['auth']) {
   $TLN->redirectAndExit('index.php?err=4', true);
}
if (!isset($uidl) || !isset($folder)) {
    $TLN->redirectAndExit('index.php?err=3', true);
}

// ensure we have email infos
$msg = $TLN->tdb->getMessage($uidl, $folder);
if (empty($msg)) {
    $TLN->redirectAndExit('messages.php?err=2&folder='.urlencode($folder)."&refr=true");
}

// check if we are downloading an attachment or the entire message
extract(Telaen::pullFromArray($_GET, array('name', 'down'), 'str'));
// Request variables that were not sent exist as null, so isset() still tells them apart.
extract(array_fill_keys(['name', 'down'], null), EXTR_SKIP);

if (!isset($name)) {
    $sourceFile = $TLN->getPath($msg)[0];
    $size = filesize($sourceFile);
    $disposition = 'attachment';
    $type = 'message/rfc822';
    $dlfname = trim($msg['subject']).'.eml';
} else {
    $attach = $TLN->tdb->getAttachments($msg);
    $cattachs = count($attach);
    $i = 0;
    for ($i = 0; $i < $cattachs; $i++) {
        if ($attach[$i]['name'] == $name) {
            break;
        }
    }
    if ($i >= $cattachs) {
        // Couldn't find it, or no attachments at all
        $TLN->redirectAndExit('messages.php?err=2&folder='.urlencode($folder)."&refr=true");
    }

    $sourceFile = $TLN->getPath($attach[$i], '_attachments')[0];
    if (!file_exists($sourceFile)) {
        $TLN->triggerError("Couldn't find attachment for {$folder}:{$uidl} at: $sourceFile");
        $TLN->redirectAndExit('messages.php?err=2&folder='.urlencode($folder)."&refr=true");
    }

    $size = filesize($sourceFile);
    $type = strtolower($attach[$i]['type'].'/'.$attach[$i]['subtype']);
    // Anything else could run as script in Telaen's own origin.
    $disposition = (!$down && in_array($type, Telaen::VIEWABLE_TYPES, true)) ? 'inline' : 'attachment';
    if (!preg_match('|^[a-z0-9][a-z0-9.+_-]*/[a-z0-9][a-z0-9.+_-]*$|D', $type)) {
        $type = 'application/octet-stream';
    } elseif ($type == 'text/plain') {
        // the file keeps the sender's bytes, and the browser cannot guess well
        $type .= '; charset='.(mb_check_encoding(file_get_contents($sourceFile), 'UTF-8') ? 'utf-8' : 'windows-1252');
    }
    $dlfname = $name;
}

header('Pragma: public');
header('Expires: 0');
header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
header('Cache-Control: public');
header('Content-Description: File Transfer');
header("Content-Type: $type");
header("Content-Disposition: $disposition; filename=\"".preg_replace('/[\x00-\x1F\x7F"\\\\]/', '_', $dlfname).'"');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'");
header('Content-Transfer-Encoding: binary');
header("Content-Length: $size");

@ob_end_flush();

readfile($sourceFile);
