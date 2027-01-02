<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/
define('I_AM_TELAEN', basename($_SERVER['SCRIPT_NAME']));

require_once '../include/preinit.php';

use Telaen\SetupCheck;
use Telaen\Telaen;
use Smarty\Smarty;

Telaen::pagePolicy();
$TLN = new Telaen();
$TLN->loadConfig();
// before errorhandler.php moves the error log into the data folder
SetupCheck::refuse(SetupCheck::settings($TLN->config, '../include', '.'));
require_once '../include/errorhandler.php';

extract(Telaen::pullFromArray($_GET, ['f_email', 'f_user', 'lng', 'tem', 'six'], 's'));
// Request variables that were not sent exist as null, so isset() still tells them apart.
extract(array_fill_keys(['f_email', 'f_user', 'lng', 'tem', 'six'], null), EXTR_SKIP);
require_once '../include/user_tl.php';

$smarty = new Smarty();
$smarty_compile_dir  = $TLN->config['temporary_directory'].'/smarty_ct/';
$smarty->setCompileDir($smarty_compile_dir);
$smarty->setConfigDir('../include/langs');
$smarty->setTemplateDir('../include/themes');

$smarty->setUseSubDirs(true);
// Smarty 3 let templates read unassigned variables quietly; keep that.
$smarty->muteUndefinedOrNullWarnings();
if (!is_dir($smarty_compile_dir)) {
    mkdir($smarty_compile_dir, (isset($TLN->config['dirperm']) ? $TLN->config['dirperm'] : "0755"));
}

$smarty->assign('smLabel', $lang);

// Assign also the webmail title to smarty, check for empty title before
if (!isset($TLN->config['webmail_title'])) {
    $TLN->config['webmail_title'] = 'Telaen Webmail';
}
$smarty->assign('webmailTitle', $TLN->config['webmail_title']);

// init.php is not loaded here
$smarty->assign('smThemeUrl', "inc/themes/$themez");

// 3 is the code for any other error
$smarty->assign('smErrorCode', isset($_GET['err'])
    ? filter_var($_GET['err'], FILTER_VALIDATE_INT, ['options' => ['default' => 3]]) : null);

//$smarty->debugging = true;
$mail_server_type = strtoupper($TLN->config['mail_server_type']);
$smarty->assign('smServerType', $mail_server_type);

switch ($mail_server_type) {
    case 'ONE-FOR-ALL':
    case 'DETECT':
        break;
    case 'ONE-FOR-EACH':
        $aval_servers = count($TLN->config['mail_servers']);
        if (!$aval_servers) {
            die("You must set at least one server in \$mail_servers, please review your configv2.php");
        }
        $servers = [];
        foreach ($TLN->config['mail_servers'] as $key => $server) {
            $servers[$key] = '@'.$server['domain'];
        }
        $smarty->assign('smServerList', $servers);
        $smarty->assign('smServerIndex', isset($servers[$six ?? '']) ? $six : array_key_first($servers));
        break;
    default:
        die("Bad mail_server_type: {$mail_server_type}");
}

$smarty->assign('smEmail', $f_email ?? '');
$smarty->assign('smUser', $f_user ?? '');
$smarty->assign('smPass', $f_pass ?? '');

if (count($TLN->config['languages']) == 0) {
    die('You must provide at least one language');
}

if (count($TLN->config['themes']) == 0) {
    die('You must provide at least one theme');
}

$smarty->assign('smAllowSelectLanguage', $TLN->config['allow_user_change_language']);
printf($textout);

if ($TLN->config['allow_user_change_language']) {
    $languages = [];
    foreach ($TLN->config['languages'] as $key => $val) {
        if (is_file("../include/langs/{$key}.php")) {
            $languages[$key] = $val;
        }
    }
    $smarty->assign('smLanguageList', $languages);
}
$smarty->assign('smLanguage', $langz);

$smarty->assign('smAllowSelectTheme', $TLN->config['allow_user_change_theme']);

if ($TLN->config['allow_user_change_theme']) {
    $themes = [];
    foreach ($TLN->config['themes'] as $key => $val) {
        if (is_dir("../include/themes/$key")) {
            $themes[$key] = $val;
        }
    }
    $smarty->assign('smThemeList', $themes);
}
$smarty->assign('smTheme', $themez);

$smarty->display("$themez/login.tpl");
