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

extract(Telaen::pullFromArray($_GET, ['where'], 'str'));
extract(Telaen::pullFromArray($_POST, ['contacts'], 'str'));
// Request variables that were not sent exist as null, so isset() still tells them apart.
extract(array_fill_keys(['where', 'contacts'], null), EXTR_SKIP);

$filename = $TLN->userdatafolder.'/'.$addressBook;
$mab = $TLN->loadAddressBook($filename);
ksort($mab);

switch ($where) {
    case 'cc':
        $listbox = "<select name=\"contacts\" size=\"10\" onDblClick=\"Add('cc')\">\r\n";
        break;
    case 'bcc':
        $listbox = "<select name=\"contacts\" size=\"10\" onDblClick=\"Add('bcc')\">\r\n";
        break;
    default:
        $listbox = "<select name=\"contacts\" size=\"10\" onDblClick=\"Add('to')\">\r\n";
        break;
}

foreach ($mab as $k => $a) {
    $v = VCard::read($a);
    if ($v === null) {
        continue;
    }
    $name = htmlspecialchars(trim($v->first('fn')));
    $email = htmlspecialchars(trim($v->first('email')));
    $listbox .= "<option value=\"&quot;$name&quot; &lt;$email&gt;\"> &quot;$name&quot; &lt;$email&gt; </option>";
}
$listbox .= '</select>';

$smarty->assign('smContacts', $listbox);
$smarty->display("$themez/quick_address.tpl");
