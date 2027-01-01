<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/
define('I_AM_TELAEN', basename($_SERVER['SCRIPT_NAME']));

use PHPMailer\PHPMailer\PHPMailer;

require './inc/init.php';
/* @var $TLN Telaen */

$msg = isset($uidl) ? $TLN->tdb->getMessage($uidl, $folder) : null;
if (empty($msg)) {
    die('Message not found');
}

$filters = $TLN->loadFilters();
$blocked = [];
foreach ($filters as $f) {
    if ($f['type'] == FL_TYPE_DELETE && $f['field'] == FL_FIELD_FROM) {
        $blocked[strtolower($f['match'])] = true;
    }
}

$emails = [];
foreach ($TLN->getNames($msg['headers']['from'] ?? '') as $from) {
    // anything else would be matched as part of an address, and could hit everyone
    if (PHPMailer::validateAddress($from['mail']) && !isset($blocked[strtolower($from['mail'])])) {
        $from['index'] = count($emails);
        $emails[] = $from;
    }
}

if (isset($_POST['fFilter'])) {
    foreach ((array) $_POST['fFilter'] as $i) {
        if (isset($emails[$i])) {
            $filters[] = [
                'type' => FL_TYPE_DELETE,
                'field' => FL_FIELD_FROM,
                'match' => $emails[$i]['mail'],
                'moveto' => '',
            ];
        }
    }
    $TLN->saveFilters($filters);
    echo '<script type="text/javascript">self.close();</script>';
    exit;
}

$smarty->assign('pageMetas', $pmetas);
$smarty->assign('smFolder', $folder);
$smarty->assign('smUidl', $msg['uidl']);
$smarty->assign('smAvailableAddresses', count($emails));
$smarty->assign('smAddressList', $emails);
$smarty->display("$themez/block-address.tpl");
