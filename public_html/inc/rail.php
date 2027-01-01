<?php

defined('I_AM_TELAEN') or die('Direct access not permitted');
/* @var $TLN Telaen */

// {tl_rail} gets the folder list and the quota when the page is displayed, so they include
// what the page did. It needs its own references: pages unset $TLN before display().
$smarty->registerPlugin('function', 'tl_rail', function () use ($smarty, $TLN, $AuthSession, &$auth, $folder, $quota_limit) {
    $TLN->tdb->syncMessages();
    $rows = $TLN->tdb->getFolders();
    $connected = $TLN->mailConnected();
    [$counts, $auth['unseen']] = $TLN->railCounts($folder, $auth['unseen'] ?? [], $TLN->now());
    if (!$connected) {
        set_error_handler(fn () => true);       // the server may be gone by now
        $TLN->mailDisconnect();
        restore_error_handler();
    }
    $AuthSession->Save($auth);
    $smarty->assign('smFolders', $TLN->railFolders($folder, $counts));
    $smarty->assign('smQuota', Telaen\Telaen::quotaState((int) array_sum(array_column($rows, 'size')), (int) $quota_limit));

    return '';
});
