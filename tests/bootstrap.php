<?php

error_reporting(E_ALL);
require dirname(__DIR__).'/vendor/autoload.php';
// The classes resolve ../include/... against the web root.
chdir(dirname(__DIR__).'/public_html');
// Loading the class defines IMAP, POP3 and the other global constants.
class_exists(Telaen\Telaen::class);
