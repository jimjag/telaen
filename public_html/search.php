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

extract(Telaen::pullFromArray($_POST, ['srcFrom', 'srcSubject', 'srcBody'], 'str'));
// Request variables that were not sent exist as null, so isset() still tells them apart.
extract(array_fill_keys(['srcFrom', 'srcSubject', 'srcBody'], null), EXTR_SKIP);

$used = array_sum(array_column($tdb->getFolders(), 'size'));
$exceeded = $quota_limit && $used >= $quota_limit;
$smarty->assign('smQuotaExceeded', $exceeded);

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

            $compose = 'newmsg.php?folder='.urlencode($box);
            $messagelist[] = [
                'readlink' => 'readmsg.php?folder='.urlencode($box)."&uidl={$msg['uidl']}",
                'composelink' => $compose.'&nameto='.urlencode($from['name']).'&mailto='.urlencode($from['mail']),
                'composelinksent' => $compose.'&nameto='.urlencode($to['name']).'&mailto='.urlencode($to['mail']),
                'folderlink' => 'messages.php?folder='.urlencode($box),
                'from' => $from['name'],
                'to' => $to['name'],
                'subject' => $msg['subject'],
                'date' => $msg['date'],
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
    $smarty->assign('smRows', $messagelist);
    $smarty->assign('smDoSearch', 1);
} else {
    $smarty->assign('smDoSearch', 0);
}
$smarty->display("$themez/search.tpl");
