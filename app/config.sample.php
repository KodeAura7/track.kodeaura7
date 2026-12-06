<?php
// Copy to app/config.php and fill in real values. config.php is git-ignored.
return [
    'db' => [
        'host' => 'localhost',
        'name' => 'u000000000_tracker',
        'user' => 'u000000000_tracker',
        'pass' => 'CHANGE_ME',
        'charset' => 'utf8mb4',
    ],
    'base_url' => 'https://track.kodeaura7.in',   // no trailing slash
    // 'smtp' really sends email. 'log' (use on your own computer) writes each email to storage/mail.log instead.
    'mail_mode' => 'smtp',
    // 'mail_log' => '/path/to/mail.log',        // optional; default is storage/mail.log (log mode only)
    'smtp' => [
        'host'   => 'smtp.hostinger.com',
        'port'   => 465,
        'secure' => 'ssl',                         // 'ssl' (465), 'tls' (587) or 'none' (testing only)
        'user'   => 'noreply@kodeaura7.in',
        'pass'   => 'CHANGE_ME',
    ],
    'mail_from' => ['address' => 'noreply@kodeaura7.in', 'name' => 'KodeAura7 Tracker'],
    'session_name' => 'ka7_tracker',
    'debug' => false,
];
