<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/
define('I_AM_TELAEN', basename($_SERVER['SCRIPT_NAME']));

use Telaen\Telaen;

require '../include/init.php';
/* @var $TLN Telaen */

if (!isset($folder) || !isset($uidl)) {
    die('Expected parameters');
}
$msg = $TLN->tdb->getMessage($uidl, $folder);
if (empty($msg)) {
    exit;
}
// only this page's own policy: the one of the app pages would refuse pictures that were asked for
header_remove('Content-Security-Policy');
// Second line of defence, should something get past the sanitizer
if ($TLN->sanitize) {
    header("Content-Security-Policy: script-src 'none'; object-src 'none'; frame-src 'none'; base-uri 'none'; form-action 'none'");
}
if (!isset($_GET['images'])) {
    Telaen::localImagesOnly();
}
header('X-Content-Type-Options: nosniff');
echo '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">';
echo '<style>body {font-family: "Source Sans 3", system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans", "Helvetica Neue", Arial, sans-serif; color: #14232d} img, table {max-width: 100%} '
    // not "height: auto", which draws a blocked picture as high as it is wide; 16px are the margins of the page
    .'@supports (height: calc(1px * attr(height type(<number>)))) {img[width][height]:not([width*="%"], [width*="x"], [height*="%"], [height*="x"]) '
    .'{height: min(1px * attr(height type(<number>)), (100vw - 16px) * attr(height type(<number>)) / attr(width type(<number>), 1))}}</style>';
$TLN->myEcho($TLN->renderBody($msg));
