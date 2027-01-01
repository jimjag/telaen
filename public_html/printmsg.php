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
if (empty($msg) || $TLN->mailRetrMsg($msg, false) === false || !$TLN->parseBody($msg)) {
    die('Message not found');
}

// The message is part of this page, not in a frame of its own: let only our script run.
$nonce = base64_encode(random_bytes(16));
header_remove('Content-Security-Policy');
if ($TLN->sanitize) {
    header("Content-Security-Policy: script-src 'self' 'nonce-$nonce'; object-src 'none'; frame-src 'none'; base-uri 'none'; form-action 'none'");
}
$smarty->assign('smNonce', $nonce);
Telaen::localImagesOnly();
$smarty->assign('smMessageBody', $TLN->renderBody($msg, $shown));

$smarty->assign('smFromList', $TLN->addressLinks($msg['headers']['from'] ?? ''));
$smarty->assign('smTOList', $TLN->addressLinks($msg['headers']['to'] ?? ''));
$cc = $TLN->addressLinks($msg['headers']['cc'] ?? '');
$smarty->assign('smHaveCC', $cc ? 1 : 0);
$smarty->assign('smCCList', $cc);
$smarty->assign('smTitle', $msg['subject']);
$smarty->assign('smSubject', $msg['subject']);
$smarty->assign('smDate', $msg['date']);

$attachlist = [];
foreach ($TLN->tdb->getAttachments($msg) as $a) {
    if (!in_array($a['localname'], $shown, true)) {
        $link = 'download.php?folder='.urlencode($folder).'&uidl='.$msg['uidl'].'&id='.urlencode($a['localname'])
            .'&name='.urlencode($a['name']);
        $attachlist[] = [
            'name' => $a['name'],
            'normlink' => $link,
            'downlink' => $link.'&down=1',
            'size' => Telaen::bytes2bkmg($a['size']),
            'type' => $a['type'].'/'.$a['subtype'],
        ];
    }
}
$smarty->assign('smHaveAttachments', $attachlist ? 1 : 0);
$smarty->assign('smAttachList', $attachlist);

$smarty->display("$themez/print-message.tpl");
