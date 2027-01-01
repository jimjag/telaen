<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/

define('I_AM_TELAEN', basename($_SERVER['SCRIPT_NAME']));

use Telaen\Telaen;
use Telaen\VCard;

/** The first number of each kind: the old edit form stored empty ones, and only appended */
function phoneAndCell(VCard $v)
{
    $phone = $cell = null;
    foreach ($v->tel as $p) {
        if (($p['value'] ?? '') === '') {
            continue;
        }
        // a cell number is typed "voice" too
        if (in_array('cell', $p['type'])) {
            $cell ??= $p['value'];
        } elseif (in_array('voice', $p['type'])) {
            $phone ??= $p['value'];
        }
    }
    return [$phone, $cell];
}

// load session management
require './inc/init.php';
/* @var $TLN Telaen */

// meta assigned to smarty
$smarty->assign('pageMetas', $pmetas);
$filename = $TLN->userdatafolder.'/'.$addressBook;
$mab = $TLN->loadAddressBook($filename);

/* One time: Check for old format addressbook, convert, delete */
$ofilename = $TLN->userdatafolder.'/addressbook.ucf';
if (file_exists($ofilename)) {
    $converted = false;
    $myfile = $TLN->blob($TLN->readFile($ofilename, false), false);
    if ($myfile != "") {
        $obook = unserialize(base64_decode($myfile), ['allowed_classes' => false]);
        if (is_array($obook)) {
            $newbook = [];
            // Old format of addressbook. xfer to vCard format
            foreach ($obook as $a) {
                $a += array_fill_keys(['name', 'email', 'phone', 'cell', 'work', 'note', 'pobox', 'extended', 'street',
                    'city', 'state', 'pcode', 'country'], '');
                $a['name'] = VCard::oneLine((string) $a['name']);
                $v = new VCard();
                $v->fn($a['name']);
                $v->email($a['email'], 'internet', 'pref');
                $v->tel($a['phone'], 'pref', 'voice');
                $v->tel($a['cell'], 'cell', 'voice');
                $v->x_work($a['work']);
                $v->note($a['note']);
                $v->adr("", 'pref', 'home');
                $v->adr($a['pobox'], 'pobox');
                $v->adr($a['extended'], 'extendedaddress');
                $v->adr($a['street'], 'streetaddress');
                $v->adr($a['city'], 'locality');
                $v->adr($a['state'], 'region');
                $v->adr($a['pcode'], 'postalcode');
                $v->adr($a['country'], 'country');
                $v->rev(date("Ymd").'T'.date("His").'Z');
                $newbook[isset($newbook[$a['name']]) ? "{$a['name']} <{$a['email']}>" : $a['name']] = strval($v);
                unset($v);
            }
            // someone already in the new book is newer
            $mab += $newbook;
            $converted = true;
        }
    }
    // Keep the old file unless its contacts are safe in the new one.
    if ($converted && $TLN->saveFile($filename, base64_encode(serialize($mab)))) {
        rename($ofilename, $ofilename.'.imported');
    }
}
// a request cannot name a key that has a line break in it, or is not UTF-8
foreach ($mab as $k => $a) {
    $clean = $key = Telaen::cleanText($k);
    if ($key === (string) $k) {
        continue;
    }
    for ($i = 2; isset($mab[$key]); $i++) {
        $key = trim("$clean ($i)");
    }
    unset($mab[$k]);
    $mab[$key] = $a;
}
ksort($mab);

$jssource = $commonJS;
$jssource .= "
<script type=\"text/javascript\">
//<![CDATA[
function refreshlist() { location = 'addressbook.php' }
//]]>
</script>
";

$smarty->assign('smJS', $jssource);
$pag = (int) $pag;
$smarty->assign('smPag', $pag);
$smarty->assign('smGoBack', $pag > 1 ? "addressbook.php?pag=$pag" : 'addressbook.php');
$smarty->assign('smToken', $auth['token']);

extract(Telaen::pullFromArray($_GET, ['opt', 'id'], 'str'));
extract(Telaen::pullFromArray($_POST, ['name', 'email', 'street', 'city', 'state', 'country', 'work', 'phone',
    'cell', 'note', 'fax', 'opt', 'id'], 'str'));
// Request variables that were not sent exist as null, so isset() still tells them apart.
extract(array_fill_keys(['opt', 'id', 'name', 'email', 'street', 'city', 'state', 'country', 'work', 'phone', 'cell', 'note',
    'fax', 'pobox', 'extended', 'pcode'], null), EXTR_SKIP);

$id = $id ?? '';
// the card cannot escape ";", which would shift the parts of an address
foreach (['pobox', 'extended', 'street', 'city', 'state', 'pcode', 'country'] as $part) {
    if ($$part !== null) {
        $$part = str_replace(';', ',', $$part);
    }
}
// the name is the key of a contact, and links to a key hold no line breaks
foreach (['name', 'email'] as $part) {
    if ($$part !== null) {
        $$part = VCard::oneLine($$part);
    }
}
switch ($opt) {
    // save an edited contact

    case 'save':
        if (!$has_token) {
            $TLN->redirectAndExit('addressbook.php');
        }
        // a form for a contact that is gone must not start a new one
        if (!isset($mab[$id])) {
            $TLN->redirectAndExit('addressbook.php');
        }
        $v = VCard::read($mab[$id]);
        if ($v === null) {
            $smarty->assign('smOpt', -1);
            $templatename = 'address-results.tpl';
            break;
        }
        $was = $v->adr[0] ?? [];
        [$oldPhone, $oldCell] = phoneAndCell($v);
        // the form shows text that is not UTF-8 (some 1.x books) as blank: keep it, not the blank
        $keep = fn ($posted, $old) => (string) $posted === '' && is_string($old) && !mb_check_encoding($old, 'UTF-8')
            ? $old : $posted;
        $name = $keep($name, $v->fn[0] ?? null);
        $email = $keep($email, $v->email[0]['value'] ?? null);
        $street = $keep($street, $was['streetaddress'] ?? null);
        $city = $keep($city, $was['locality'] ?? null);
        $state = $keep($state, $was['region'] ?? null);
        $work = $keep($work, $v->x_work[0] ?? null);
        $phone = $keep($phone, $oldPhone);
        $cell = $keep($cell, $oldCell);
        $note = $keep($note, $v->note[0] ?? null);
        $renamed = (string) $name !== $v->first('fn');
        // the form has no field for some parts of an address
        $pobox ??= $was['pobox'] ?? '';
        $extended ??= $was['extendedaddress'] ?? '';
        $pcode ??= $was['postalcode'] ?? '';
        $country ??= $was['country'] ?? '';
        // the methods below only add
        unset($v->fn, $v->email, $v->adr, $v->x_work, $v->tel, $v->note, $v->rev);
        $v->fn($name);
        $v->email($email, 'internet', 'pref');
        $v->adr('adr', 'pref', 'home');
        $v->adr($pobox, 'pobox');
        $v->adr($extended, 'extendedaddress');
        $v->adr($street, 'streetaddress');
        $v->adr($city, 'locality');
        $v->adr($state, 'region');
        $v->adr($pcode, 'postalcode');
        $v->adr($country, 'country');
        $v->x_work($work);
        $v->tel($phone, 'pref', 'voice');
        $v->tel($cell, 'cell', 'voice');
        $v->note($note);
        $v->rev(date("Ymd").'T'.date("His").'Z');

        // the book is keyed by name: follow a new one, and keep a namesake apart
        if ($renamed) {
            unset($mab[$id]);
            $id = trim((string) $name);
            while (isset($mab[$id])) {
                $id = trim("$id <$email>");     // links to a key are trimmed
            }
        }
        $mab[$id] = strval($v);
        $TLN->saveFile($filename, base64_encode(serialize($mab)));

        $smarty->assign('smOpt', 1);
        $templatename = 'address-results.tpl';

        break;

        // add a new contact
    case 'add':
        if (!$has_token) {
            $TLN->redirectAndExit('addressbook.php');
        }
        $v = new VCard();
        $v->fn($name);
        $v->email($email, 'internet', 'pref');
        $v->adr('adr', 'pref', 'home');
        $v->adr($pobox, 'pobox');
        $v->adr($extended, 'extendedaddress');
        $v->adr($street, 'streetaddress');
        $v->adr($city, 'locality');
        $v->adr($state, 'region');
        $v->adr($pcode, 'postalcode');
        $v->adr($country, 'country');
        $v->x_work($work);
        $v->tel($phone, 'pref', 'voice');
        $v->tel($cell, 'cell', 'voice');
        $v->note($note);
        $v->rev(date("Ymd").'T'.date("His").'Z');

        $key = trim((string) $name);
        while (isset($mab[$key])) {
            $key = trim("$key <$email>");
        }
        $mab[$key] = strval($v);
        $TLN->saveFile($filename, base64_encode(serialize($mab)));

        $smarty->assign('smOpt', 2);
        $templatename = 'address-results.tpl';

        break;

        //delete an existing contact
    case 'dele':
        if (!$has_token) {
            $TLN->redirectAndExit('addressbook.php');
        }
        unset($mab[$id]);
        $TLN->saveFile($filename, base64_encode(serialize($mab)));

        $smarty->assign('smOpt', 3);
        $templatename = 'address-results.tpl';

        break;

        // show the form to edit
    case 'edit':
        $templatename = 'address-form.tpl';
        $v = VCard::read($mab[$id] ?? false);
        if ($v === null) {
            $smarty->assign('smOpt', -1);
            $templatename = 'address-results.tpl';
            break;
        }
        [$phone, $cell] = phoneAndCell($v);
        $smarty->assign('smAddrName', $v->first('fn'));
        $smarty->assign('smAddrEmail', $v->first('email'));
        $smarty->assign('smAddrPObox', $v->adr[0]['pobox'] ?? '');
        $smarty->assign('smAddrExtended', $v->adr[0]['extendedaddress'] ?? '');
        $smarty->assign('smAddrStreet', $v->adr[0]['streetaddress'] ?? '');
        $smarty->assign('smAddrCity', $v->adr[0]['locality'] ?? '');
        $smarty->assign('smAddrState', $v->adr[0]['region'] ?? '');
        $smarty->assign('smAddrPCode', $v->adr[0]['postalcode'] ?? '');
        $smarty->assign('smAddrCountry', $v->adr[0]['country'] ?? '');
        $smarty->assign('smAddrWork', $v->first('x_work'));
        $smarty->assign('smAddrPhone', $phone);
        $smarty->assign('smAddrCell', $cell);
        $smarty->assign('smAddrNote', $v->first('note'));

        $smarty->assign('smOpt', 'save');
        $smarty->assign('smAddrID', $id);

        break;

        // display the details for an especified contact
    case 'display':
        $templatename = 'address-display.tpl';
        $v = VCard::read($mab[$id] ?? false);
        if ($v === null) {
            $smarty->assign('smOpt', -1);
            $templatename = 'address-results.tpl';
            break;
        }
        [$phone, $cell] = phoneAndCell($v);
        $smarty->assign('smAddrName', $v->first('fn'));
        $smarty->assign('smAddrEmail', $v->first('email'));
        $smarty->assign('smAddrPObox', $v->adr[0]['pobox'] ?? '');
        $smarty->assign('smAddrExtended', $v->adr[0]['extendedaddress'] ?? '');
        $smarty->assign('smAddrStreet', $v->adr[0]['streetaddress'] ?? '');
        $smarty->assign('smAddrCity', $v->adr[0]['locality'] ?? '');
        $smarty->assign('smAddrState', $v->adr[0]['region'] ?? '');
        $smarty->assign('smAddrPCode', $v->adr[0]['postalcode'] ?? '');
        $smarty->assign('smAddrCountry', $v->adr[0]['country'] ?? '');
        $smarty->assign('smAddrWork', $v->first('x_work'));
        $smarty->assign('smAddrPhone', $phone);
        $smarty->assign('smAddrCell', $cell);
        $smarty->assign('smAddrNote', $v->first('note'));

        $smarty->assign('smAddrID', $id);

        break;

        // show the form to a new contact
    case 'new':

        $templatename = 'address-form.tpl';

        $smarty->assign('smOpt', 'add');
        $smarty->assign('smAddrID', 'N');

        break;

        // export a contact

    case 'expo':
        if (!isset($mab[$id])) {
            $TLN->redirectAndExit('addressbook.php');
        }
        header('Content-Type: text/vcard; charset=utf-8');
        header('Content-Disposition: attachment; filename="'.preg_replace('/[^\w .-]+/', '_', $id).'.vcf"');
        header('X-Content-Type-Options: nosniff');
        echo str_replace("\n", "\r\n", $mab[$id]);
        exit;

        // default is list

    default:

        $smarty->assign('smNew', 'addressbook.php?opt=new');

        $nummsg = count($mab);
        $reg_pp = max(1, (int) $TLN->prefs['rpp']);
        $start_pos = ($pag - 1) * $reg_pp;
        $end_pos = (($start_pos + $reg_pp) > $nummsg) ? $nummsg : $start_pos + $reg_pp;

        if (($start_pos >= $end_pos) && ($pag != 1)) {
            $TLN->redirectAndExit("addressbook.php?pag=".($pag - 1)."");
        }

        $navigation = '';
        if ($nummsg > 0) {
            if ($pag > 1) {
                $smarty->assign('smFirstLink', "addressbook.php?pag=1");
                $smarty->assign('smPreviousLink', "addressbook.php?pag=".($pag - 1)."");
            }

            for ($i = 1;$i <= ceil($nummsg / $reg_pp);$i++) {
                if ($pag == $i) {
                    $navigation .= "[<b>$i</b>] ";
                } else {
                    $navigation .= "<a href=\"addressbook.php?pag=$i\" class=\"navigation\">$i</a> ";
                }
            }

            $totPages = ceil($nummsg / $reg_pp);
            if ($end_pos < $nummsg) {
                $smarty->assign('smNextLink', "addressbook.php?pag=".($pag + 1)."");
                $smarty->assign('smLastLink', "addressbook.php?&pag=".$totPages."");
            }
            $navigation .= " ($pag/".$totPages.")";
        }

        $smarty->assign('smNavBar', $navigation);
        $smarty->assign('smPages', Telaen::pageList($pag, (int) ceil($nummsg / $reg_pp), 'addressbook.php?pag='));
        $smarty->assign('smPrevLink', $pag > 1 ? 'addressbook.php?pag='.($pag - 1) : '');

        $addresslist = [];
        $i = 0;
        foreach ($mab as $k => $a) {
            $v = VCard::read($a);
            // one that cannot be read is listed by its key, so that it can be deleted
            $name = $v ? $v->first('fn') : (string) $k;
            $email = $v ? $v->first('email') : '';
            $k = urlencode($k);

            $addresslist[$i]['viewlink'] = "addressbook.php?opt=display&id=$k";
            $addresslist[$i]['composelink'] = "newmsg.php?nameto=".urlencode($name)."&mailto=".urlencode($email)."";
            $addresslist[$i]['editlink'] = "addressbook.php?opt=edit&id=$k";
            $addresslist[$i]['exportlink'] = "addressbook.php?opt=expo&id=$k";
            $addresslist[$i]['dellink'] = "addressbook.php?opt=dele&id=$k&token={$auth['token']}";

            $addresslist[$i]['name'] = $name;
            $addresslist[$i]['email'] = $email;
            $i++;
        }
        $templatename = 'address-list.tpl';
        $smarty->assign('smAddressList', $addresslist);
        // the old theme lists every contact on each page
        $smarty->assign('smRows', array_slice($addresslist, $start_pos, $reg_pp));
}

$smarty->display("$themez/$templatename");
