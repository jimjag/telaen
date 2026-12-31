<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/

namespace Telaen;

use PHPMailer\PHPMailer\SMTP;

/**
 * SmtpTls - PHPMailer's SMTP, refusing STARTTLS older than TLS 1.2
 *
 * PHPMailer names the versions for STARTTLS itself, 1.1 among them, whatever
 * SMTPOptions says.
 */
class SmtpTls extends SMTP
{
    public function startTLS()
    {
        if (!parent::startTLS()) {
            return false;
        }
        $version = stream_get_meta_data($this->smtp_conn)['crypto']['protocol'] ?? '';
        if (!in_array($version, ['TLSv1.2', 'TLSv1.3'], true)) {
            $this->setError('STARTTLS command failed', "$version is too old");

            return false;   // PHPMailer then closes the connection
        }

        return true;
    }
}
