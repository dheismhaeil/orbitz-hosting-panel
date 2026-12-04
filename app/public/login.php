<?php
session_name('ORBITZSESSID');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => false,
    'httponly' => true,
    'samesite' => 'Strict'
]);
session_start();

if (!empty($_SESSION['admin_id'])) {
    header('Location: index.php');
    exit;
}

$config = require '/etc/orbitz-panel/config.php';

$pdo = new PDO(
    "mysql:host={$config['db_host']};dbname={$config['db_name']};charset=utf8mb4",
    $config['db_user'],
    $config['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        http_response_code(403);
        exit('Permintaan tidak valid.');
    }

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    $stmt = $pdo->prepare(
        "SELECT id, username, password FROM admins WHERE username = ? LIMIT 1"
    );
    $stmt->execute([$username]);
    $admin = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($admin && password_verify($password, $admin['password'])) {
        session_regenerate_id(true);
        $_SESSION['admin_id'] = $admin['id'];
        $_SESSION['admin_user'] = $admin['username'];
        $_SESSION['csrf'] = bin2hex(random_bytes(32));

        header('Location: index.php');
        exit;
    }

    $error = 'Username atau password salah.';
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Login - Orbitz Hosting Panel</title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body class="login-body">
<div class="login-card">
    <img class="brand-logo login-logo" src="logo.php" alt="Orbitz"
         onerror="this.outerHTML='<div class=&quot;brand-icon&quot;>O</div>'">

    <h2>Administrator Login</h2>
    <p class="muted">Masuk untuk mengelola server hosting Anda.</p>

    <?php if ($error): ?>
        <div data-orbitz-toast="<?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>"></div>
    <?php endif; ?>

    <form method="POST">
        <input type="hidden" name="csrf"
            value="<?= htmlspecialchars($_SESSION['csrf']) ?>">

        <label>Username</label>
        <input type="text" name="username"
            autocomplete="username" required autofocus>

        <label>Password</label>
        <input type="password" name="password"
            autocomplete="current-password" required>

        <button type="submit">Masuk ke Panel</button>
    </form>

    <p class="footer">Orbitz Digital Akses &copy; 2026</p>
</div>
<script src="assets/orbitz-toast.js"></script>
</body>
</html>
