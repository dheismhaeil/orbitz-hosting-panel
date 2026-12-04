<?php
declare(strict_types=1);

session_name('ORBITZSESSID');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Strict'
]);
session_start();

function sso_fail(): never
{
    http_response_code(403);
    exit('Akses SSO ditolak. Silakan kembali ke Orbitz Panel.');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method tidak diizinkan.');
}

if (empty($_SESSION['admin_id'])) {
    sso_fail();
}

$csrf = (string) ($_POST['csrf'] ?? '');

if (
    empty($_SESSION['csrf']) ||
    !hash_equals($_SESSION['csrf'], $csrf)
) {
    sso_fail();
}

$dbName = (string) ($_POST['db_name'] ?? '');

if (!preg_match('/^[a-zA-Z0-9_]{1,64}$/', $dbName)) {
    sso_fail();
}

try {
    $cfg = require '/etc/orbitz-panel/config.php';

    $pdo = new PDO(
        'mysql:host=' . $cfg['db_host'] .
        ';dbname=' . $cfg['db_name'] .
        ';charset=utf8mb4',
        $cfg['db_user'],
        $cfg['db_pass'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );

    $stmt = $pdo->prepare(
        'SELECT id, db_name, db_password_enc
         FROM hosting_databases
         WHERE db_name = ?
         LIMIT 1'
    );

    $stmt->execute([$dbName]);
    $db = $stmt->fetch();

    if (!$db || empty($db['db_password_enc'])) {
        sso_fail();
    }

    $dbId = (int) $db['id'];
    $serverIndex = $dbId + 1;

    if ($dbId < 1 || $serverIndex <= 1) {
        sso_fail();
    }

    $ticket = bin2hex(random_bytes(32));
    $ticketHash = hash('sha256', $ticket);

    $pdo->exec(
        'DELETE FROM pma_sso_tickets
         WHERE expires_at < NOW() OR used_at IS NOT NULL'
    );

    $insert = $pdo->prepare(
        'INSERT INTO pma_sso_tickets
         (ticket_hash, db_name, expires_at)
         VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 60 SECOND))'
    );

    $insert->execute([$ticketHash, $dbName]);

    // Cookie tiket unik untuk setiap database.
    $cookieName = 'ORBITZ_PMA_TICKET_' . $dbId;

    setcookie($cookieName, $ticket, [
        'expires' => time() + 60,
        'path' => '/phpmyadmin/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Strict'
    ]);

    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Location: /phpmyadmin/?server=' . $serverIndex, true, 303);
    exit;

} catch (Throwable $e) {
    error_log('Orbitz PMA SSO: ' . $e->getMessage());
    http_response_code(500);
    exit('SSO gagal diproses. Periksa log server.');
}
