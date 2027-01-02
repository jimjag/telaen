<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/

/*
 * This module takes care of setting and/or initializing
 * the user's language and template prefs
 */

defined('I_AM_TELAEN') or die('Direct access not permitted');

$themez = $tid = $TLN->config['default_theme'];
$langz = $lid = $TLN->config['default_language'];

if (isset($auth) && is_array($auth) && !empty($auth['thm_lang_inited'])) {
    $themez = $tid = $auth['tid'];
    $langz = $lid = $auth['lid'];
}

if ($TLN->config['allow_user_change_theme'] && isset($tem)) {
    if (isset($TLN->config['themes'][$tem]) && is_dir("../include/themes/$tem")) {
        $themez = $tid = $tem;
    }
}
// a session or a setting can still name a theme that has since gone
if (!is_file("../include/themes/$themez/login.tpl")) {
    $themez = $tid = 'default';
}
if ($TLN->config['allow_user_change_language'] && isset($lng)) {
    if (isset($TLN->config['languages'][$lng]) && is_file("../include/langs/{$lng}.php")) {
        $langz = $lid = $lng;
    }
}
if (isset($auth) && is_array($auth)) {
    $auth['thm_lang_inited'] = true;
    $auth['tid'] = $tid;
    $auth['lid'] = $lid;
}

$addressBook = 'addressbook.vcf';

$lang = $TLN::loadLang(__DIR__.'/langs', $langz);
