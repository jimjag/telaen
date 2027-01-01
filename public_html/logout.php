<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/
define('I_AM_TELAEN', basename($_SERVER['SCRIPT_NAME']));

require '../include/init.php';
/* @var $TLN Telaen */

// so that a link or an image in an email cannot log the user out
if (!$has_token) {
    $TLN->redirectAndExit('messages.php');
}

$TLN->cleanupDirs($TLN->userfolder, 1);

$AuthSession->Kill();
$TLN->redirectAndExit('./index.php');
