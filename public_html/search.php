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

extract(Telaen::pullFromArray($_POST, ['srcFrom', 'srcSubject', 'srcBody'], 'str'));
// Request variables that were not sent exist as null, so isset() still tells them apart.
extract(array_fill_keys(['srcFrom', 'srcSubject', 'srcBody'], null), EXTR_SKIP);

$smarty->assign('pageMetas', $pmetas);

$used = array_sum(array_column($tdb->getFolders(), 'size'));
$exceeded = $quota_limit && $used >= $quota_limit;
$jsquota = $exceeded ? 'true' : 'false';
$smarty->assign('smQuotaExceeded', $exceeded);

$jssource = $commonJS;
$jssource .= "
<script type='text/javascript'>
//<![CDATA[
no_quota = $jsquota;
quota_msg = '".preg_replace("/'/", "\\'", $lang['quota_exceeded'])."';
function readmsg(uidl,folder) {
	if(no_quota)
		alert(quota_msg)
	else
		location = 'readmsg.php?folder='+folder+'&uidl='+uidl;
}
//]]>
</script>
";

$smarty->assign('smJS', $jssource);

$smarty->assign('smInputFrom', $srcFrom);
$smarty->assign('smInputSubject', $srcSubject);
$smarty->assign('smInputBody', $srcBody);

/** Whether every word asked for is in the text */
function has_words($text, $words)
{
    foreach ($words as $word) {
        if (mb_stripos($text, $word) === false) {
            return false;
        }
    }
    return count($words) > 0;
}

$find = array_map(
    fn ($text) => preg_split('/\s+/', $text ?? '', -1, PREG_SPLIT_NO_EMPTY),
    ['from' => $srcFrom, 'subject' => $srcSubject, 'body' => $srcBody]
);

if ($find['from'] || $find['subject'] || $find['body']) {
    $messagelist = [];
    foreach (array_keys($tdb->folders) as $box) {
        foreach ($TLN->mailListMsgs($box) as $msg) {
            $from = $TLN->getNames($msg['headers']['from'] ?? '')[0] ?? ['name' => '', 'mail' => ''];
            $to = $TLN->getNames($msg['headers']['to'] ?? '')[0] ?? ['name' => '', 'mail' => ''];

            // The body only of what is already here: anything else would have to be downloaded first.
            $found = has_words($from['name'].' '.$from['mail'], $find['from'])
                || has_words($msg['subject'], $find['subject'])
                || ($find['body'] && file_exists($TLN->getPath($msg)[0]) && $TLN->parseBody($msg)
                    && has_words($TLN->bodyText($msg), $find['body']));
            if (!$found) {
                continue;
            }

            $read = $TLN->isFlagSet($msg, 'seen');
            if (!$read) {
                $msg_img = './images/msg_unread.gif';
            } elseif ($TLN->isFlagSet($msg, 'answered')) {
                $msg_img = './images/msg_answered.gif';
            } else {
                $msg_img = './images/msg_read.gif';
            }
            $prior = (int) ($msg['headers']['priority'] ?? 3);
            $img_prior = '';
            if ($prior == 1 || $prior == 2) {
                $img_prior = '&nbsp;<img src="./images/prior_high.gif" width=5 height=11 border=0 alt="">';
            } elseif ($prior == 4 || $prior == 5) {
                $img_prior = '&nbsp;<img src="./images/prior_low.gif" width=5 height=11 border=0 alt="">';
            }
            $compose = 'newmsg.php?folder='.urlencode($box);
            $messagelist[] = [
                'read' => $read ? 'true' : 'false',
                'readlink' => "javascript:readmsg('{$msg['uidl']}','".rawurlencode(rawurlencode($box))."')",
                'composelink' => $compose.'&nameto='.urlencode($from['name']).'&mailto='.urlencode($from['mail']),
                'composelinksent' => $compose.'&nameto='.urlencode($to['name']).'&mailto='.urlencode($to['mail']),
                'folderlink' => 'messages.php?folder='.urlencode($box),
                'from' => $from['name'],
                'to' => $to['name'],
                'subject' => $msg['subject'],
                'date' => $msg['date'],
                'statusimg' => "&nbsp;<img src=\"$msg_img\" width=14 height=14 border=0 alt=\"\">",
                'attachimg' => $msg['attach'] ? '&nbsp;<img src="images/attach.gif" border="0" alt="">' : '',
                'priorimg' => $img_prior,
                'size' => ceil($msg['size'] / 1024),
                'folder' => $box,
                'foldername' => extended_name($box),
                'uidl' => $msg['uidl'],
            ] + $TLN->rowState($msg);
        }
    }
    $TLN->mailDisconnect();
    if ($TLN->havespam) {
        $auth['movedspam'] = true;
        $AuthSession->Save($auth);
    }
    Telaen::arrayQsort2int($messagelist, 'date', 'DESC');
    $smarty->assign('smMessageList', $messagelist);
    $smarty->assign('smRows', array_map(
        fn ($row) => ['readlink' => 'readmsg.php?folder='.urlencode($row['folder'])."&uidl={$row['uidl']}"] + $row,
        $messagelist
    ));
    $smarty->assign('smDoSearch', 1);
} else {
    $smarty->assign('smDoSearch', 0);
}
$smarty->display("$themez/search.tpl");
