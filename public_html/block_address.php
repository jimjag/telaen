<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/
define('I_AM_TELAEN', basename($_SERVER['SCRIPT_NAME']));

require './inc/init.php';
/* @var $TLN Telaen */

$msg = isset($uidl) ? $TLN->tdb->getMessage($uidl, $folder) : null;
if (empty($msg)) {
    die('Message not found');
}

$filters = $TLN->loadFilters();
$emails = $TLN->blockable($msg, $filters);
$to_read = ($_POST['back'] ?? '') === 'read';

if (isset($_POST['fFilter'])) {
    // the numbers change with the filters, so a dialog posts the address that it showed for each
    $shown = $_POST['address'] ?? null;
    foreach ((array) $_POST['fFilter'] as $i) {
        if (isset($emails[$i]) && ($shown === null || (is_array($shown) && ($shown[$i] ?? '') === $emails[$i]['mail']))) {
            $filters[] = [
                'type' => FL_TYPE_DELETE,
                'field' => FL_FIELD_FROM,
                'match' => $emails[$i]['mail'],
                'moveto' => '',
            ];
        }
    }
    $TLN->saveFilters($filters);
    if (!$to_read) {
        echo '<script type="text/javascript">self.close();</script>';
        exit;
    }
}
if ($to_read) {
    $TLN->redirectAndExit('readmsg.php?folder='.urlencode($folder).'&uidl='.urlencode($msg['uidl']));
}

$smarty->assign('pageMetas', $pmetas);
$smarty->assign('smFolder', $folder);
$smarty->assign('smUidl', $msg['uidl']);
$smarty->assign('smAvailableAddresses', count($emails));
$smarty->assign('smAddressList', $emails);
$smarty->display("$themez/block-address.tpl");
