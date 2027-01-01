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

$smarty->assign('smUser', $f_user);
$refreshurl = 'process.php?folder='.urlencode($folder)."&pag=$pag&refr=true";

$column = $TLN->mailSortColumn($folder, $sortby);

/* load total size */
$totalused = 0;
$folders = &$tdb->getFolders();
foreach ($folders as $key => $val) {
    $totalused += $val['size'];
}

$exceeded = (($quota_limit) && ($totalused >= $quota_limit));

$reg_pp = max(1, (int) $TLN->prefs['rpp']);
$start_pos = ($pag - 1) * $reg_pp;
$headers = $TLN->mailSortMsgs($TLN->mailListMsgs($folder, $start_pos, $reg_pp), $folder, $sortby, $sortorder);
$nummsg = $folders[$folder]['count'];
$newmsgs = $folders[$folder]['unread'];
$end_pos = (($start_pos + $reg_pp) > $nummsg) ? $nummsg : $start_pos + $reg_pp;

if (($start_pos >= $end_pos) && ($pag != 1)) {
    $TLN->redirectAndExit('messages.php?folder='.urlencode($folder).'&pag='.($pag - 1));
}

$smarty->assign('smUserEmail', $auth['email']);
$smarty->assign('smFolder', $folder);

$rows = [];
printf($textout);

if ($nummsg > 0) {
    for ($i = $start_pos;$i < $end_pos;$i++) {
        $sender = $TLN->getNames($headers[$i]['headers']['from'] ?? '')[0] ?? ['name' => '', 'mail' => ''];
        $recipient = $TLN->getNames($headers[$i]['headers']['to'] ?? '')[0] ?? ['name' => '', 'mail' => ''];
        $from = $sender['name'];
        $to = $recipient['name'];
        $subject = $headers[$i]['subject'];

        $compose = "newmsg.php?folder=".urlencode($folder);

        $rows[] = [
            'ix' => $i,
            'uidl' => $headers[$i]['uidl'],
            'readlink' => 'readmsg.php?folder='.urlencode($folder)."&ix=$i&uidl={$headers[$i]['uidl']}",
            'composelink' => $compose."&nameto=".urlencode($from)."&mailto=".urlencode($sender['mail']),
            'composelinksent' => $compose."&nameto=".urlencode($to)."&mailto=".urlencode($recipient['mail']),
            'from' => $from,
            'to' => $to,
            'subject' => $subject,
            'date' => $headers[$i]['date'],
            'size' => Telaen::bytes2bkmg($headers[$i]['size']),
        ] + $TLN->rowState($headers[$i]);
    }
}
$smarty->assign('smNumMessages', $nummsg);
$smarty->assign('smNumUnread', $newmsgs);
$smarty->assign('smRows', $rows);

$sortlinks = [];
foreach ([$folder == 'sent' ? 'toname' : 'fromname', 'subject', 'date', 'size'] as $col) {
    $order = ($col == $column && $sortorder == 'ASC') ? 'DESC' : 'ASC';
    $sortlinks[$col] = 'process.php?folder='.urlencode($folder)."&pag=$pag&sortby=$col&sortorder=$order";
}
$smarty->assign('smSortColumn', $column);
$smarty->assign('smSortOrder', $sortorder);
$smarty->assign('smSorted', $TLN->mail_protocol == IMAP || $folder != 'inbox');
$smarty->assign('smSortLinks', $sortlinks);
$smarty->assign('smRefreshLink', $refreshurl);
$smarty->assign('smQuotaExceeded', $exceeded);

$pages = (int) ceil($nummsg / $reg_pp);
$pagelink = 'messages.php?folder='.urlencode($folder).'&pag=';
$smarty->assign('smPag', $pag);
$smarty->assign('smStartPos', $start_pos);
$smarty->assign('smEndPos', $end_pos);
$smarty->assign('smTotalPages', $pages);
$smarty->assign('smPages', Telaen::pageList($pag, $pages, $pagelink));
$smarty->assign('smPrevLink', $pag > 1 ? $pagelink.($pag - 1) : '');
$smarty->assign('smNextLink', $end_pos < $nummsg ? $pagelink.($pag + 1) : '');

$display = extended_name($folder);

$smarty->assign('smBoxName', $display);

$avalfolders = [];
reset($folders);
foreach ($folders as $a) {
    if ($a['name'] != $folder && ($TLN->mail_protocol == IMAP || ($a['name'] != 'inbox'))) {
        $entry = $TLN->fixPrefix($a['name'], 0);
        $display = extended_name($entry);
        $avalfolders[] = ['path' => $entry, 'display' => $display];
    }
}

// On IMAP a moved message is not counted until Spam is opened, so the session remembers it.
if ($folder == 'spam') {
    unset($auth['movedspam']);
} elseif ($TLN->havespam) {
    $auth['movedspam'] = true;
}
$AuthSession->Save($auth);
$smarty->assign('smHaveSpam', $auth['havespam'] || !empty($auth['movedspam']));
unset($TLN);

$smarty->assign('smAvalFolders', $avalfolders);
$smarty->display("$themez/messagelist.tpl");
