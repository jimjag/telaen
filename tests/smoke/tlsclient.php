<?php

// Run by TlsVersionTest: connects the way Telaen does, for one protocol and security setting
require __DIR__.'/../bootstrap.php';

[, $protocol, $security, $port] = $argv;
if ($protocol === 'imap') {
    (new Telaen\ImapClient(['host' => '127.0.0.1', 'port' => (int) $port, 'security' => $security, 'verify' => false,
        'timeout' => 5]))->connect('bob', 'secret');
    exit;
}
$t = new Telaen\Telaen();
$t->config = ['log_debug' => false, 'log_errors' => false, 'mail_verify_certificate' => false] + $t->config;
if ($protocol === 'pop3') {
    [$t->mail_protocol, $t->mail_server, $t->mail_port, $t->mail_security, $t->mail_user, $t->mail_pass]
        = [POP3, '127.0.0.1', (int) $port, $security, 'bob', 'secret'];
    $t->capabilities = ['STLS' => 1];
    @$t->mailConnect() && @$t->mailAuth();
    exit;
}
$mail = new PHPMailer\PHPMailer\PHPMailer();
$mail->isSMTP();
$mail->Host = ($security === 'ssl' ? 'ssl://' : '').'0.0.0.0';
$mail->Port = (int) $port;
$mail->SMTPAuth = true;
[$mail->Username, $mail->Password, $mail->Timeout] = ['bob', 'secret', 5];
$mail->SMTPOptions = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]];
$t->secureSmtp($mail);
@$mail->smtpConnect();
