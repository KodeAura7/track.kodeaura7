<?php
declare(strict_types=1);
// Tiny fake SMTP server for tests/mailer_test.php. Usage: php fake_smtp.php <port> <outfile> [reject-auth]
// Serves one connection, writes everything the client sent to <outfile>, then exits.
[, $port, $out, $mode] = $argv + [null, null, null, ''];
$srv = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
if (!$srv) { fwrite(STDERR, "listen failed: $errstr\n"); exit(1); }
fwrite(STDOUT, "ready\n"); fflush(STDOUT);
$c = stream_socket_accept($srv, 15);
if (!$c) { exit(1); }
$log = '';
$send = function (string $s) use ($c) { fwrite($c, $s . "\r\n"); };
$send('220 fake ESMTP');
$data = false;
while (($line = fgets($c)) !== false) {
    $log .= $line;
    $cmd = strtoupper(substr(rtrim($line), 0, 4));
    if ($data) { if (rtrim($line) === '.') { $data = false; $send('250 queued'); } continue; }
    switch ($cmd) {
        case 'EHLO': $send('250-fake'); $send('250 AUTH LOGIN'); break;
        case 'AUTH': $send('334 VXNlcm5hbWU6'); break;
        case 'DATA': $send('354 go'); $data = true; break;
        case 'QUIT': $send('221 bye'); break 2;
        case 'MAIL': case 'RCPT': $send('250 ok'); break;
        default:
            // Username line, then password line.
            static $step = 0; $step++;
            if ($step === 1) { $send('334 UGFzc3dvcmQ6'); }
            else { $send($mode === 'reject-auth' ? '535 authentication failed' : '235 ok'); }
    }
}
file_put_contents($out, $log);
