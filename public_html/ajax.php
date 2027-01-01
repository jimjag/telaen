<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/
define('I_AM_TELAEN', basename($_SERVER['SCRIPT_NAME']));

use Telaen\MyMonth;
use Telaen\Telaen;

/**
 * This file provides a support for ajax calls
 * All parameters must be sended via POST and the 'action' is mandatory
 */
require './inc/init.php';
/* @var $TLN Telaen */

use PHPMailer\PHPMailer\PHPMailer;

// cheking for main param
if (isset($_POST['action'])) {
    $action = $_POST['action'];
    switch ($action) {

        // send a read receipt
        case 'sendReceipt':
            // the address and the text come from the message, not from the request
            $msg = $TLN->tdb->getMessage((string) ($_POST['uidl'] ?? ''), $folder);
            $recipient = (string) ($msg['headers']['x-receipt-to'] ?? '');
            if (!PHPMailer::validateAddress($recipient)) {
                echo 'error: no receipt was asked for';
                break;
            }

            // marked before sending: a request that dies half way is not repeated
            if ($TLN->hasReceiptMark($msg, 'sent') || !$TLN->markReceipt($msg, 'sent')) {
                echo 'error: a receipt was already sent or tried';
                break;
            }

            // init mailer
            $mail = new PHPMailer();
            $mail->CharSet = 'UTF-8';      // as the stored subject is
            $mail->Hostname = $TLN->getServerName();
            ;
            $mail->Host = $TLN->config['smtp_server'];
            $mail->WordWrap = 76;
            $mail->Priority = 3;
            $mail->SMTPDebug = 0;
            $mail->Mailer = $TLN->config['mailer_type'];
            if ($TLN->config['phpmailer_sendmail'] != "") {
                $mail->Sendmail = $TLN->config['phpmailer_sendmail'];
            }
            if ($TLN->config['phpmailer_timeout'] != 0) {
                $mail->Timeout = $TLN->config['phpmailer_timeout'];
            }

            // for password authenticated servers
            $mail->SMTPAuth = $TLN->config['use_password_for_smtp'];
            if ($TLN->config['smtp_static_auth']) {
                $mail->Username = $TLN->config['smtp_static_user'];
                $mail->Password = $TLN->config['smtp_static_password'];
            } else {
                $mail->Username = $auth['user'];
                $mail->Password = $auth['pass'];
            }
            $TLN->secureSmtp($mail);

            // build the email
            $mail->From = ($TLN->config['allow_modified_from'] && !empty($TLN->prefs['reply-to'])) ? $TLN->prefs['reply-to'] : $auth['email'];
            $mail->FromName = $mail->encodeHeader($TLN->prefs['real-name']);
            $mail->AddReplyTo($TLN->prefs['reply-to'], $mail->encodeHeader($TLN->prefs['real-name']));
            $mail->AddAddress($recipient);

            $subject = Telaen::shortLine($msg['subject']);
            $mail->Subject = ($lang['receipt_subject'] ?? 'Read:').' '.$subject;
            $mail->Body = str_replace('%s', $subject, $lang['receipt_body'] ?? 'Your message "%s" was opened.');
            $mail->addCustomHeader('Auto-Submitted: auto-replied');

            // send
            if ($mail->Send() === true) {
                echo 'success: receipt sent';
            } else {
                echo 'error: '.$mail->ErrorInfo;
            }
            break;

            // just refresh the session timeout
        case 'pingSession':
            // refresh time
            $auth['start'] = time();
            // save
            $AuthSession->Save($auth);
            break;

            // Regen the calendar
        case 'replaceCal':
            $newcal = new MyMonth($TLN->userdatafolder, $TLN->dirperm, ($_POST['cal_year']), intval($_POST['cal_month']));
            if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html-fragment') && $smarty->templateExists("$themez/cal.tpl")) {
                $smarty->assign('smCal', $newcal->monthData());
                $smarty->display("$themez/cal.tpl");
            } else {
                $newcal->showMonthAsTable();
            }
            break;
        default:
            echo 'error: this action does not exist';
    }
} else {
    // no action, no fun
    echo 'error: no action specified';
}
