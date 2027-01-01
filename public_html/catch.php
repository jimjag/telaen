<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/
define('I_AM_TELAEN', basename($_SERVER['SCRIPT_NAME']));

use Telaen\Telaen;
use Telaen\VCard;

require './inc/init.php';
/* @var $TLN Telaen */

$msg = isset($uidl) ? $TLN->tdb->getMessage($uidl, $folder) : null;
if (empty($msg)) {
    die('Message not found');
}

$filename = $TLN->userdatafolder.'/'.$addressBook;
$mab = $TLN->loadAddressBook($filename);
$aval = $TLN->newContacts($msg, $mab);
$to_read = ($_POST['back'] ?? '') === 'read';

if (isset($_POST['ckaval'])) {
    // the numbers change with the address book, so a dialog posts the address that it showed for each
    $shown = $_POST['address'] ?? null;
    foreach ((array) $_POST['ckaval'] as $i) {
        if (isset($aval[$i]) && ($shown === null || (is_array($shown) && ($shown[$i] ?? '') === $aval[$i]['mail']))) {
            ['name' => $name, 'mail' => $mail] = $aval[$i];
            $name = VCard::oneLine($name);
            $v = new VCard();
            $v->fn($name);
            $v->email($mail, 'internet', 'pref');
            $v->rev(date('Ymd').'T'.date('His').'Z');
            // the address book is keyed by name: keep a namesake apart
            $mab[isset($mab[$name]) ? "$name <$mail>" : $name] = strval($v);
        }
    }
    $TLN->saveFile($filename, base64_encode(serialize($mab)));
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
$smarty->assign('smAvailableAddresses', count($aval));
$smarty->assign('smAddressList', $aval);
$smarty->display("$themez/catch-address.tpl");
