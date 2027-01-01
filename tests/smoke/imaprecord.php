<?php

/*
 * Record the IMAP transcripts that do not exist yet; the others are left alone.
 * They are the behaviour that changes to the IMAP code must keep, so this only
 * works with the code as it was in 98d3c0b8.
 *
 *   php tests/smoke/imaprecord.php
 */
require dirname(__DIR__).'/bootstrap.php';

use Telaen\Tests\ImapScenarios;
use Telaen\Tests\ImapTranscript;

$root = dirname(__DIR__, 2);
$code = array_map('file_get_contents', [...glob("$root/lib/*/*.php"), "$root/classes/ImapClient.php"]);
if (sha1(implode('', $code)) !== '3ac1536881ccf45c0c906e6faef10d8b2acbc03c') {
    fwrite(STDERR, "The IMAP code has changed. Record in a copy of 98d3c0b8 with these tests.\n");
    exit(1);
}

foreach (ImapScenarios::all() as $name => $scenario) {
    $file = ImapTranscript::file($name);
    if (!file_exists($file)) {
        file_put_contents($file, ImapTranscript::play($scenario));
        echo "recorded $name\n";
    }
}
