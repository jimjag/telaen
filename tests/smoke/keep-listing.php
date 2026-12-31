<?php

/*
 * Lists the inbox again and again, as a second login of the same user would.
 *   php keep-listing.php <imap-port> <user> <user-folder> <seconds>
 */
require __DIR__.'/../../vendor/autoload.php';
class_exists(Telaen\Telaen::class);
[, $port, $user, $home, $seconds] = $argv;
$end = microtime(true) + (float) $seconds;
$rounds = 0;
while (microtime(true) < $end) {
    $t = new Telaen\Telaen();
    $t->config = ['capa_override' => [], 'log_debug' => false, 'log_errors' => false, 'server_timezone_offset' => '-0000'];
    $t->prefs = ['keep_on_server' => false, 'refresh_time' => 0, 'timezone' => '-0000', 'spamlevel' => 0];
    [$t->mail_protocol, $t->mail_server, $t->mail_port, $t->mail_user, $t->mail_pass, $t->mail_prefix]
        = [IMAP, '127.0.0.1', (int) $port, $user, 'secret', ''];
    $t->userfolder = $home;
    $t->userdatafolder = $home.'_infos';
    $t->initTdb();
    $t->tdb->getMessages('inbox');
    $t->makeStale('inbox');
    $t->mailListMsgs('inbox');
    $t->mailDisconnect();
    $t->tdb->syncMessages();
    $t->tdb->close();
    $rounds++;
}
exit($rounds > 5 ? 0 : 1);
