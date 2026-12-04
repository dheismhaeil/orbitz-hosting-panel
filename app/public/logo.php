<?php

$allowed = [
    'logo.png'  => 'image/png',
    'logo.jpg'  => 'image/jpeg',
    'logo.webp' => 'image/webp'
];

// Always start with the bundled default logo.
$file = 'logo.png';

try {
    $config = require '/etc/orbitz-panel/config.php';

    $pdo = new PDO(
        "mysql:host={$config['db_host']};dbname={$config['db_name']};charset=utf8mb4",
        $config['db_user'],
        $config['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $stmt = $pdo->prepare(
        "SELECT setting_value FROM settings
         WHERE setting_key = 'logo_file' LIMIT 1"
    );
    $stmt->execute();

    $configuredFile = $stmt->fetchColumn();

    // Use the administrator-selected logo only when it is allowlisted.
    if (is_string($configuredFile) && isset($allowed[$configuredFile])) {
        $file = $configuredFile;
    }
} catch (Throwable $e) {
    // Keep the default logo available even if settings cannot be read.
    error_log('Orbitz logo settings: ' . $e->getMessage());
}

$logoDir = '/var/lib/orbitz-panel/logo';
$path = $logoDir . '/' . $file;

// Fall back to the bundled logo if the selected file is missing or unreadable.
if (!is_file($path) || is_link($path) || !is_readable($path)) {
    $file = 'logo.png';
    $path = $logoDir . '/' . $file;
}

if (!is_file($path) || is_link($path) || !is_readable($path)) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $allowed[$file]);
header('Content-Length: ' . filesize($path));
header('Cache-Control: public, max-age=300');
header('X-Content-Type-Options: nosniff');

readfile($path);
