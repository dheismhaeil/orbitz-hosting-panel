<?php
$config = require '/etc/orbitz-panel/config.php';

try {
    $pdo = new PDO(
        "mysql:host={$config['db_host']};dbname={$config['db_name']};charset=utf8mb4",
        $config['db_user'],
        $config['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $stmt = $pdo->prepare(
        "SELECT setting_value FROM settings WHERE setting_key='logo_file' LIMIT 1"
    );
    $stmt->execute();
    $file = $stmt->fetchColumn();

    $allowed = [
        'logo.png'  => 'image/png',
        'logo.jpg'  => 'image/jpeg',
        'logo.webp' => 'image/webp'
    ];

    if (!$file || !isset($allowed[$file])) {
        http_response_code(404);
        exit;
    }

    $path = '/var/lib/orbitz-panel/logo/' . $file;

    if (!is_file($path) || is_link($path)) {
        http_response_code(404);
        exit;
    }

    header('Content-Type: ' . $allowed[$file]);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: public, max-age=300');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
} catch (Throwable $e) {
    http_response_code(404);
}
