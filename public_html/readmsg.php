<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/
define('I_AM_TELAEN', basename($_SERVER['SCRIPT_NAME']));

use Telaen\Telaen;
use PHPMailer\PHPMailer\PHPMailer;

//defines
require '../include/init.php';
/* @var $TLN Telaen */

$msgs = $TLN->mailSortMsgs($TLN->tdb->getMessages($folder), $folder, $sortby, $sortorder);
if (!isset($ix) && !isset($uidl)) {
    $TLN->redirectAndExit('messages.php');
} elseif (!isset($uidl)) {
    $uidl = $msgs[$ix]['uidl'] ?? '';
}
$msg = $TLN->tdb->getMessage($uidl, $folder);
if (empty($msg)) {
    $TLN->redirectAndExit('messages.php?err=2&folder='.urlencode($folder)."&refr=true");
}
$uidl = $msg['uidl'];
$ix = (int) array_search($uidl, array_column($msgs, 'uidl'), true);

if (!($TLN->mailRetrMsg($msg, false))) {
    $TLN->redirectAndExit('messages.php?err=2&folder='.urlencode($folder)."&refr=true");
}

// Offer a receipt once, and never to ourselves: our own sent mail asks for one too.
$receiptTo = (string) ($msg['headers']['x-receipt-to'] ?? '');
$own = array_map('strtolower', [$auth['email'], $TLN->prefs['reply-to'] ?? '']);
$askReceipt = $msg['unread'] && !in_array($folder, ['sent', 'drafts', 'spam', 'trash'], true)
    && PHPMailer::validateAddress($receiptTo) && !in_array(strtolower($receiptTo), $own, true)
    && !$TLN->hasReceiptMark($msg, 'asked') && $TLN->markReceipt($msg, 'asked');

if ($msg['unread']) {
    if (!$TLN->mailSetFlag($msg, 'seen', '+')) {
        $TLN->triggerError('Could not set SEEN flag', I_AM_TELAEN, __LINE__);
    }
    //$msg['unread'] = false;
    //$TLN->tdb->updateFolderField($folder, 'unread', $folders[$folder]['unread'] - 1);
    //$TLN->tdb->doMessage($msg, ['unread']);
}

$TLN->parseBody($msg);
$TLN->tdb->syncMessages();

if ($ix > 0) {
    $smHavePrevious = 1;
    $smPreviousSubject = $msgs[($ix - 1)]['subject'];
    $smPreviousLink = 'readmsg.php?folder='.urlencode($folder).'&uidl='.urlencode($msgs[($ix - 1)]['uidl']);

    $smarty->assign('smHavePrevious', $smHavePrevious);
    $smarty->assign('smPreviousSubject', $smPreviousSubject);
    $smarty->assign('smPreviousLink', $smPreviousLink);
}

if ($ix < (count($msgs) - 1)) {
    $smHaveNext = 1;
    $smNextSubject = $msgs[($ix + 1)]['subject'];
    $smNextLink = 'readmsg.php?folder='.urlencode($folder).'&uidl='.urlencode($msgs[($ix + 1)]['uidl']);
    $smarty->assign('smHaveNext', $smHaveNext);
    $smarty->assign('smNextSubject', $smNextSubject);
    $smarty->assign('smNextLink', $smNextLink);
}

$bodyLink = "show_body.php?folder=".urlencode($folder)."&uidl={$msg['uidl']}";
$remoteImages = (bool) preg_match('~<[^>]+\s(?:src|srcset|background)="\s*(?:https?:|//)~i', $TLN->renderBody($msg, $shown));
$smarty->assign('smBodyLink', $bodyLink);
$smarty->assign('smRemoteImages', $remoteImages);
$smarty->assign('smUidl', $uidl);
$smarty->assign('smIx', $ix);
$smarty->assign('smPag', $pag);
$smarty->assign('smBackLink', 'messages.php?folder='.urlencode($folder)."&pag=$pag");
$smarty->assign('smPrintLink', 'printmsg.php?folder='.urlencode($folder)."&uidl=$uidl");
$smarty->assign('smDownloadLink', 'download.php?folder='.urlencode($folder)."&uidl=$uidl");

$ARFrom = array_values($TLN->getNames($msg['headers']['from']));
$useremail = $auth['email'];

// from
foreach ($ARFrom ?: [['name' => '', 'mail' => '']] as $i => ['name' => $name, 'mail' => $thismail]) {
    $ARFrom[$i]['link'] = 'newmsg.php?nameto='.urlencode($name)."&mailto=".urlencode($thismail);
    $ARFrom[$i]['title'] = "$name <$thismail>";
}

$smarty->assign('smFromList', $ARFrom);

// To
$ARTo = array_values($TLN->getNames($msg['headers']['to']));
for ($i = 0;$i < count($ARTo);$i++) {
    $name = $ARTo[$i]['name'];
    $thismail = $ARTo[$i]['mail'];
    $link = 'newmsg.php?nameto='.urlencode($name)."&mailto=".urlencode($thismail);
    $ARTo[$i]['link'] = $link;
    $ARTo[$i]['title'] = "$name <$thismail>";
    $smarty->assign('smTOList', $ARTo);
}

// CC
$ARCC = array_values($TLN->getNames($msg['headers']['cc'] ?? ''));
if (count($ARCC) > 0) {
    $smarty->assign('smHaveCC', 1);
    for ($i = 0;$i < count($ARCC);$i++) {
        $name = $ARCC[$i]['name'];
        $thismail = $ARCC[$i]['mail'];
        $link = 'newmsg.php?nameto='.urlencode($name)."&mailto=".urlencode($thismail);
        $ARCC[$i]['link'] = $link;
        $ARCC[$i]['title'] = "$name <$thismail>";
    }
    $smarty->assign('smCCList', $ARCC);
}

$smarty->assign('smHeaders', preg_replace('/\t/', '&nbsp;&nbsp;&nbsp;&nbsp;', nl2br(htmlspecialchars($msg['header']))));
$smarty->assign('smCatchList', $TLN->newContacts($msg, $TLN->loadAddressBook($TLN->userdatafolder.'/'.$addressBook)));
$smarty->assign('smBlockList', $TLN->blockable($msg, $TLN->loadFilters()));

$smarty->assign('smAskReceipt', $askReceipt);
if ($askReceipt) {
    $smarty->assign('smReceiptQuestion', str_replace('%s', $receiptTo, $lang['send_receipt_confirm']));
    $smarty->assign('smReceiptFailed', $lang['receipt_failed']);
}

$smarty->assign('smSubject', $msg['subject']);
$smarty->assign('smDate', $msg['date']);

$attachAr = [];
foreach ($TLN->tdb->getAttachments($msg) as $a) {
    if (in_array($a['localname'], $shown, true)) {
        continue;       // shown in the body
    }
    $link = "download.php?folder=".urlencode($folder)."&uidl={$msg['uidl']}&id=".urlencode($a['localname'])
        ."&name=".urlencode($a['name']);
    // what can be shown opens in a tab of its own, the rest is downloaded
    $viewable = in_array(strtolower($a['type'].'/'.$a['subtype']), Telaen::VIEWABLE_TYPES, true);
    $attachAr[] = [
        'name' => $a['name'],
        'link' => $link,
        'viewable' => $viewable,
        'size' => $TLN->bytes2bkmg($a['size']),
        'type' => $a['type'].'/'.$a['subtype'],
    ];
}
$smarty->assign('smHaveAttachments', count($attachAr));
$smarty->assign('smAttachList', $attachAr);

$avalfolders = [];
reset($folders);
foreach ($folders as $a) {
    if ($a['name'] != $folder && ($TLN->mail_protocol == IMAP || ($a['name'] != 'inbox'))) {
        $entry = $TLN->fixPrefix($a['name'], 0);
        $display = extended_name($entry);
        $avalfolders[] = ['path' => $entry, 'display' => $display];
    }
}
$smarty->assign('smAvalFolders', $avalfolders);

$smarty->display("$themez/readmsg.tpl");
