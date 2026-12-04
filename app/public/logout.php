<?php
session_name('ORBITZSESSID');
session_start();

if (
    $_SERVER['REQUEST_METHOD'] !== 'POST' ||
    !hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')
) {
    http_response_code(403);
    exit('Permintaan tidak valid.');
}

// Hancurkan sesi admin terlebih dahulu.
$_SESSION = [];
session_destroy();

// Putuskan seluruh sesi terminal root.
exec(
    '/usr/bin/sudo -n /usr/local/sbin/orbitz-terminal-reset 2>&1',
    $output,
    $status
);

if ($status !== 0) {
    error_log('Orbitz terminal reset gagal: ' . implode(' ', $output));
}

header('Location: login.php');
exit;
