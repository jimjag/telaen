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

$smarty->assign('pageMetas', $pmetas);

extract(Telaen::pullFromArray($_POST, ['rem'], 'str'));
// Request variables that were not sent exist as null, so isset() still tells them apart.
extract(array_fill_keys(['rem'], null), EXTR_SKIP);
$userfile = $_FILES['userfile'] ?? null;

if (isset($rem) && $rem != "") {
    $attch = $TLN->tdb->getAttachments(['uidl' => '_upload', 'folder' => '_upload']);
    foreach ($attch as $a) {
        if ($a['localname'] === $rem) {
            $TLN->tdb->delAttachment($rem, $a);
            if (substr($a['localname'], 0, 3) == 'u__') {
                @unlink($TLN->getPath($a)[0]);
            }
            break;
        }
    }
} elseif (isset($userfile) && is_array($userfile) && $userfile['tmp_name']) {

    $type = 'application';
    $subtype = 'octet-stream';
    if (preg_match('|(.+)/(.+)|', $userfile['type'], $m)) {
        $type = $m[1];
        $subtype = $m[2];
    }

    $upload['name'] = Telaen::fileName($userfile['name']) ?: 'attachment';
    $upload['size'] = $userfile['size'];
    // not named after the file: its name may not be fit for one
    $upload['localname'] = 'u__'.bin2hex(random_bytes(12));
    $upload['type'] = $type;
    $upload['subtype'] = $subtype;
    $upload['flat'] = true;
    $upload['uidl'] = '_upload';
    $upload['folder'] = '_upload';
    $filename = $TLN->getPath($upload)[0];
    $TLN->debugMsg("Adding upload attachment: {$userfile['tmp_name']} -> {$filename}");
    if (move_uploaded_file($userfile['tmp_name'], $filename)) {
        $TLN->tdb->addAttachment($upload);
    }
}

$attch = $TLN->tdb->getAttachments(['uidl' => '_upload', 'folder' => '_upload']);
if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
    header('Content-Type: application/json');
    $files = [];
    foreach ($attch as $a) {
        $files[] = ['id' => $a['localname'], 'name' => $a['name'],
            'size' => Telaen::bytes2bkmg($a['size']), 'type' => $a['type'].'/'.$a['subtype']];
    }
    echo json_encode($files, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
echo '<table width="100%" border=0 cellspacing=1 cellpadding=0>'."\n";
foreach ($attch as $a) {
    echo "
    <script language='javascript' type='text/javascript'>
//<![CDATA[
    function delatt2(rem) {
        $.post('upload.php', {rem: rem}, function(data) {
            $('#nm_attachs').html(data);
        });
        return false;
    }
//]]>
    </script>
    <tr>
     <td width='50%' class='default'>".htmlspecialchars($a['name'])."</td>
     <td width='10%' class='right'>".Telaen::bytes2bkmg($a['size'])."</td>
     <td width='30%' class='default' align='center'>".htmlspecialchars($a['type'].'/'.$a['subtype'])."</td>
     <td width='10%' class='default' align='center'><a href='javascript:void(0)' onclick='delatt2(\"".urlencode($a['localname'])."\")'>OK</a></td>
     </tr>
";
}
echo '</table>'."\n";
