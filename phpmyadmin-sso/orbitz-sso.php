<?php
/*
 * Orbitz Panel - Dynamic phpMyAdmin SSO
 * Server 1 tetap menggunakan autentikasi cookie.
 * Setiap database pelanggan memiliki profil sendiri.
 * Server ID = hosting_databases.id + 1.
 */

$cfg['ServerDefault'] = 1;

// Gunakan host dari request yang sedang dibuka agar tetap cocok saat IP DHCP berubah.
// Validasi ketat mencegah Host header menyisipkan URL atau karakter berbahaya.
$orbitzHost = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_ADDR'] ?? 'localhost');
if (!preg_match('/^(?:[a-zA-Z0-9.-]+|\[[0-9a-fA-F:]+\])(?::[0-9]{1,5})?$/D', $orbitzHost)) {
    $orbitzHost = (string) ($_SERVER['SERVER_ADDR'] ?? 'localhost');
}
if (!preg_match('/^(?:[a-zA-Z0-9.-]+|\[[0-9a-fA-F:]+\])(?::[0-9]{1,5})?$/D', $orbitzHost)) {
    $orbitzHost = 'localhost';
}
$orbitzScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$orbitzSignonURL = $orbitzScheme . '://' . $orbitzHost . '/module.php?m=databases';

try {
    $orbitzCfg = require '/etc/orbitz-panel/config.php';

    $pdo = new PDO(
        'mysql:host=' . $orbitzCfg['db_host'] .
        ';dbname=' . $orbitzCfg['db_name'] .
        ';charset=utf8mb4',
        $orbitzCfg['db_user'],
        $orbitzCfg['db_pass'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );

    $stmt = $pdo->query(
        "SELECT id, db_name
         FROM hosting_databases
         WHERE db_password_enc IS NOT NULL
           AND db_password_enc <> ''"
    );

    foreach ($stmt->fetchAll() as $db) {
        $id = (int) $db['id'];
        $dbName = (string) $db['db_name'];
        $serverIndex = $id + 1;

        if (
            $serverIndex <= 1 ||
            !preg_match('/^[a-zA-Z0-9_]{1,64}$/', $dbName)
        ) {
            continue;
        }

        $cfg['Servers'][$serverIndex] = [
            'verbose' => 'Orbitz - ' . $dbName,
            'host' => 'localhost',
            'connect_type' => 'tcp',
            'auth_type' => 'signon',
            'user' => $dbName,
            'SignonURL' => $orbitzSignonURL,
            'SignonScript' => '/usr/local/lib/orbitz/phpmyadmin-signon.php',
            'AllowNoPassword' => false
        ];
    }

} catch (Throwable $e) {
    error_log('Orbitz PMA config: ' . $e->getMessage());
}
