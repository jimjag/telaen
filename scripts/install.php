<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/

// Writes the settings and the data folder; --help lists the rest.

if (PHP_SAPI !== 'cli') {
    exit;
}
if (version_compare(PHP_VERSION, '8.2.0', '<')) {
    fwrite(STDERR, 'Telaen needs PHP 8.2 or later; this is '.PHP_VERSION.".\n");
    exit(1);
}

// not through Composer, which may not have run yet
require __DIR__.'/../telaen/Installer.php';

$installer = new Telaen\Installer(dirname(__DIR__), STDIN, STDOUT, STDERR);
exit($installer->run(array_slice($argv, 1)));
