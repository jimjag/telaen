<?php

defined('I_AM_TELAEN') or die('Direct access not permitted');
/* @var $TLN Telaen */

$mfolders = &$tdb->getFolders();
$personal = [];
foreach ($mfolders as $entry) {
    $entry = $entry['name'];
    if (!$TLN->isSystemFolder($entry)) {
        $personal[] = [
            'systemname' => $entry,
            'name' => $entry,
            'link' => 'process.php?folder='.urlencode($entry),
        ];
    }
}

$TLN->arrayQsort2ic($personal, 'name');

$smarty->assign('smPersonalFolders', $personal);
