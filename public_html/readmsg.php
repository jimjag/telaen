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
require './inc/init.php';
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

$is_attached = false;
$arAttachment = [];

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

// message download JS and links
$smarty->assign('pageMetas', $pmetas);
$smarty->assign('downloadLink', 'download.php?folder='.urlencode($folder).'&uidl='.$uidl);
$redir_path = 'redir.php';    // why not just relative?? Now is relative (due to problems on https servers)!

$bodyLink = "show_body.php?folder=".urlencode($folder)."&uidl={$msg['uidl']}";
$body = "<iframe name='msgbody' src='$bodyLink' width='100%' height='600' frameborder='0'></iframe>";
$remoteImages = (bool) preg_match('~<[^>]+\s(?:src|srcset|background)="\s*(?:https?:|//)~i', $TLN->renderBody($msg, $shown));
if ($remoteImages) {
    $label = htmlspecialchars($lang['load_remote_images'] ?? 'Load remote images');
    $body = "<a href='$bodyLink&images=1' target='msgbody'>$label</a><br>$body";
}
$smarty->assign('smMessageBody', $body);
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

$smarty->assign('smTitle', $msg['subject']);

$jssource = $commonJS;
$jssource .= "
<script type='text/javascript'>
//<![CDATA[
function deletemsg() {
	if(confirm('".preg_replace("/'/", "\\'", $lang['confirm_delete'])."'))
		with(document.move) { decision.value = 'delete'; submit(); }
}
function reply() { document.msg.submit(); }
function movemsg() { document.move.submit(); }
function headers() { mywin = window.open('headers.php?folder=".urlencode($folder)."&uidl=$uidl','Headers','width=550, top=100, left=100, height=320,directories=no,toolbar=no,status=no,scrollbars=yes,resizable=yes'); }
function catch_addresses() { window.open('catch.php?folder=".urlencode($folder)."&uidl=$uidl','Catch','width=550, top=100, left=100, height=320,directories=no,toolbar=no,status=no,scrollbars=yes'); }
function block_addresses() { window.open('block_address.php?folder=".urlencode($folder)."&uidl=$uidl','Block','width=550, top=100, left=100, height=320,directories=no,toolbar=no,status=no,scrollbars=yes'); }

function replyall() { with(document.msg) { rtype.value = 'replyall'; submit(); } }
function forward() { with(document.msg) { rtype.value = 'forward'; submit(); } }
function goback() { location = 'messages.php?folder=".urlencode($folder)."&pag=$pag'; }
function printit() { window.open('printmsg.php?folder=".urlencode($folder)."&uidl={$msg['uidl']}','PrintView','resizable=1,top=10,left=10,width=700,height=500,scrollbars=1,status=0'); }
function openmessage(attach) { window.open('readmsg.php?folder=".urlencode($folder)."&uidl=".$msg['uidl']."&name='+attach,'','resizable=1,top=10,left=10,width=700,height=500,scrollbars=1,status=0'); }
function openwin(targetUrl) { window.open(targetUrl); }



//]]>
</script>
";

$smarty->assign('smAskReceipt', $askReceipt);
if ($askReceipt) {
    $js = fn ($s) => json_encode((string) $s, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
    $question = str_replace('%s', $receiptTo, $lang['send_receipt_confirm'] ?? 'The sender asks for a read receipt. Send one to %s?');
    $smarty->assign('smReceiptQuestion', $question);
    $smarty->assign('smReceiptFailed', $lang['receipt_failed'] ?? 'The receipt was not sent.');
    $jssource .= "
<script type='text/javascript'>
//<![CDATA[
$(function () {
    if (confirm(".$js($question).")) {
        $.post('ajax.php', {action: 'sendReceipt', folder: ".$js($folder).", uidl: ".$js($uidl)."}, function (reply) {
            if (reply.indexOf('success') !== 0) {
                // anything else is a page, as when the session has ended
                alert(reply.indexOf('error') === 0 ? reply : ".$js($lang['receipt_failed'] ?? 'The receipt was not sent.').");
            }
        });
    }
});
//]]>
</script>
";
}

$smDeleteForm = "<input type='hidden' name='decision' value='move' />
<input type='hidden' name='folder' value='".htmlspecialchars($folder)."' />
<input type='hidden' name='pag' value='$pag' />
<input type='hidden' name='start_pos' value='$ix' />
<input type='hidden' name='end_pos' value='".($ix + 1)."' />
<input type='hidden' name='msg_{$msg['uidl']}' value='X' />
<input type='hidden' name='back' value='true' />";

$smReplyForm = "<form name='msg' action='newmsg.php' method='post'>
	<input type='hidden' name='rtype' value='reply' />
	<input type='hidden' name='folder' value='".htmlspecialchars($folder)."' />
	<input type='hidden' name='uidl' value='{$msg['uidl']}' />
</form>
";

$smarty->assign('smDeleteForm', $smDeleteForm);
$smarty->assign('smReplyForm', $smReplyForm);
$smarty->assign('smJS', $jssource);

$smarty->assign('smSubject', $msg['subject']);
$smarty->assign('smDate', $msg['date']);

$attachAr = [];
foreach ($TLN->tdb->getAttachments($msg) as $a) {
    if (in_array($a['localname'], $shown, true)) {
        continue;       // shown in the body
    }
    $link = "download.php?folder=".urlencode($folder)."&uidl={$msg['uidl']}&id=".urlencode($a['localname'])
        ."&name=".urlencode($a['name']);
    // what can be shown opens in a window of its own, the rest is downloaded
    $viewable = in_array(strtolower($a['type'].'/'.$a['subtype']), Telaen::VIEWABLE_TYPES, true);
    $window = $viewable
        ? " onclick=\"window.open(this.href, 'attachment', 'width=800,height=600,resizable=1,scrollbars=1'); return false;\""
        : '';
    $attachAr[] = [
        'name' => $a['name'],
        'link' => $link,
        'viewable' => $viewable,
        'normlink' => "<a href='$link'$window>",
        'downlink' => "<a href='$link&down=1'>",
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

if ($is_attached) {
    $smarty->display("$themez/readmsg_popup.tpl");
} else {
    $smarty->display("$themez/readmsg.tpl");
}
