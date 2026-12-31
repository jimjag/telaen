<?php

// Run by ShortWriteTest: one request that downloads the message "Big"
require __DIR__.'/bootstrap.php';

[, $protocol, $port, $user, $home, $action] = $argv;

$request = new class ('child') extends Telaen\Tests\MailTestCase {
    public function run_(int $protocol, int $port, string $user, string $home, string $action): void
    {
        [self::$dvPort, $this->user, $this->home] = [$port, $user, $home];
        $t = $this->open($protocol, $action == 'open' ? ['keep_on_server' => false] : []);
        $t->ts_buffersz = 65536;    // so that the message goes to a temporary file
        $msg = self::bySubject($t)['Big'];
        $result = $action == 'open' ? $t->mailRetrMsg($msg, false) !== false : $t->mailDeleteMsg($msg);
        self::close($t);
        echo 'result: ', var_export($result, true), "\n";
    }
};
$request->run_((int) $protocol, (int) $port, $user, $home, $action);
