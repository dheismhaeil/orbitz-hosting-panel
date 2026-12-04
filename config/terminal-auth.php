<?php
declare(strict_types=1);

session_name('ORBITZSESSID');
session_start();

header('Cache-Control: no-store');

$adminId = $_SESSION['admin_id'] ?? null;
session_write_close();

if (!is_scalar($adminId) || !ctype_digit((string)$adminId) || (int)$adminId < 1) {
    http_response_code(401);
    exit;
}

try {
    $config = require '/etc/orbitz-panel/config.php';

    $pdo = new PDO(
        "mysql:host={$config['db_host']};dbname={$config['db_name']};charset=utf8mb4",
        $config['db_user'],
        $config['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $stmt = $pdo->prepare('SELECT id FROM admins WHERE id = ? LIMIT 1');
    $stmt->execute([(int)$adminId]);

    if (!$stmt->fetchColumn()) {
        http_response_code(401);
        exit;
    }

    http_response_code(204);
    exit;

} catch (Throwable $e) {
    error_log('Orbitz terminal auth error: ' . $e->getMessage());
    http_response_code(500);
    exit;
}
