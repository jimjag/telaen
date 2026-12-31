<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/
define('I_AM_TELAEN', basename($_SERVER['SCRIPT_NAME']));

use PHPMailer\PHPMailer\PHPMailer;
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
$known = [];
foreach ($mab as $card) {
    try {
        $known[strtolower((new VCard(false, $card))->email[0]['value'] ?? '')] = true;
    } catch (Exception $e) {
        continue;
    }
}

$aval = [];
foreach (['from', 'to', 'cc'] as $field) {
    foreach ($TLN->getNames($msg['headers'][$field] ?? '') as $a) {
        $mail = strtolower($a['mail']);
        if (!isset($known[$mail]) && PHPMailer::validateAddress($a['mail'])) {
            $known[$mail] = true;
            $a['index'] = count($aval);
            $aval[] = $a;
        }
    }
}

if (isset($_POST['ckaval'])) {
    foreach ((array) $_POST['ckaval'] as $i) {
        if (isset($aval[$i])) {
            ['name' => $name, 'mail' => $mail] = $aval[$i];
            $v = new VCard();
            $v->fn($name);
            $v->email($mail, 'internet', 'pref');
            $v->rev(date('Ymd').'T'.date('His').'Z');
            // the address book is keyed by name: keep a namesake apart
            $mab[isset($mab[$name]) ? "$name <$mail>" : $name] = strval($v);
        }
    }
    $TLN->saveFile($filename, base64_encode(serialize($mab)));
    echo '<script type="text/javascript">self.close();</script>';
    exit;
}

$smarty->assign('pageMetas', $pmetas);
$smarty->assign('smFolder', $folder);
$smarty->assign('smUidl', $msg['uidl']);
$smarty->assign('smAvailableAddresses', count($aval));
$smarty->assign('smAddressList', $aval);
$smarty->display("$themez/catch-address.tpl");
