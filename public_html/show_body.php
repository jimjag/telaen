<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/
define('I_AM_TELAEN', basename($_SERVER['SCRIPT_NAME']));

use Telaen\Telaen;

require './inc/init.php';
/* @var $TLN Telaen */

if (!isset($folder) || !isset($uidl)) {
    die('Expected parameters');
}
$msg = $TLN->tdb->getMessage($uidl, $folder);
if (empty($msg)) {
    exit;
}
// Second line of defence, should something get past the sanitizer
if ($TLN->sanitize) {
    header("Content-Security-Policy: script-src 'none'; object-src 'none'; frame-src 'none'; base-uri 'none'; form-action 'none'");
}
if (!isset($_GET['images'])) {
    Telaen::localImagesOnly();
}
header('X-Content-Type-Options: nosniff');
echo($pmetas);
$TLN->myEcho($TLN->renderBody($msg));
