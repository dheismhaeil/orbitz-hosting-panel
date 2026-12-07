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

if (empty($_SESSION['admin_id'])) {
    header('Location: login.php');
    exit;
}

$config = require '/etc/orbitz-panel/config.php';
$pdo = new PDO(
    "mysql:host={$config['db_host']};dbname={$config['db_name']};charset=utf8mb4",
    $config['db_user'],
    $config['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$domains = (int)$pdo->query("SELECT COUNT(*) FROM domains")->fetchColumn();
$databases = (int)$pdo->query("SELECT COUNT(*) FROM hosting_databases")->fetchColumn();

$memory = trim(shell_exec("free -m | awk '/^Mem:/ {print $2, $3, $7}'") ?? '');
$mem = preg_split('/\s+/', $memory);

$diskTotal = disk_total_space('/');
$diskFree = disk_free_space('/');
$diskUsed = ($diskTotal !== false && $diskFree !== false)
    ? max(0, $diskTotal - $diskFree) : 0;

$diskFormat = static function ($bytes) {
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2) . ' GB';
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 0) . ' MB';
    return number_format($bytes / 1024, 0) . ' KB';
};
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Dashboard - Orbitz Hosting Panel</title>
<link rel="stylesheet" href="assets/style.css">
<script>
(function () {
    try {
        const saved = localStorage.getItem('orbitz-theme') || 'light';
        document.documentElement.dataset.theme =
            saved === 'dark' ? 'dark' : 'light';
    } catch (e) {
        document.documentElement.dataset.theme = 'light';
    }
})();
</script>
</head>
<body>
<div class="layout">
    <aside class="sidebar dashboard-sidebar">
        <div class="side-brand">
            <img class="brand-logo small" src="logo.php" alt="Orbitz"
            onerror="this.outerHTML='<div class=&quot;brand-icon small&quot;>O</div>'">
            <div><strong>ORBITZ</strong><small>HOSTING PANEL</small></div>
        </div>

        <div class="nav-label">MENU UTAMA</div>
        <a class="nav active" href="index.php">
          <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>
          <span>Dashboard</span>
        </a>
        <a class="nav" href="terminal.php">
          <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m4 17 6-6-6-6"/><path d="M12 19h8"/></svg>
          <span>Terminal</span>
        </a>
        <a class="nav" href="module.php?m=domains">
          <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a15 15 0 0 1 0 18"/><path d="M12 3a15 15 0 0 0 0 18"/></svg>
          <span>Domain</span>
        </a>
        <a class="nav" href="module.php?m=databases">
          <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/></svg>
          <span>Database</span>
        </a>
        <a class="nav" href="module.php?m=settings&tab=administrator">
          <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8Z"/><path d="M19.4 15a1.7 1.7 0 0 0 .34 1.88l.06.06-1.7 2.94-.08-.02a1.7 1.7 0 0 0-1.78.5l-.06.07h-3.4l-.04-.08a1.7 1.7 0 0 0-1.55-1.02 1.7 1.7 0 0 0-.74.17l-.08.04-2.94-1.7.02-.08a1.7 1.7 0 0 0-.5-1.78l-.07-.06v-3.4l.08-.04a1.7 1.7 0 0 0 1.02-1.55 1.7 1.7 0 0 0-.17-.74l-.04-.08 1.7-2.94.08.02a1.7 1.7 0 0 0 1.78-.5l.06-.07h3.4l.04.08a1.7 1.7 0 0 0 1.55 1.02 1.7 1.7 0 0 0 .74-.17l.08-.04 2.94 1.7-.02.08a1.7 1.7 0 0 0 .5 1.78l.07.06v3.4Z"/></svg>
          <span>Settings</span>
        </a>
        <a class="nav" href="module.php?m=about">
          <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><path d="M12 8h.01"/></svg>
          <span>About</span>
        </a>

        <div class="side-bottom dashboard-side-bottom">
            <small>Logged in as</small>
            <strong><?= htmlspecialchars($_SESSION['admin_user']) ?></strong>
            <form method="POST" action="logout.php">
                <input type="hidden" name="csrf"
                    value="<?= htmlspecialchars($_SESSION['csrf'] ?? '') ?>">
                <button class="logout" type="submit">Keluar</button>
            </form>
        </div>
    </aside>
    <button type="button" class="mobile-nav-backdrop"
        id="mobileNavBackdrop" aria-label="Tutup menu"></button>

    <main class="main">
        <header class="topbar">
            <button type="button" class="mobile-menu-toggle"
                id="mobileMenuToggle" aria-label="Buka menu"
                aria-expanded="false">â˜°</button>
            <div>
                <h1>Dashboard</h1>
                <p>Selamat datang di Orbitz Hosting Panel.</p>
            </div>
            <div class="topbar-actions">
                <button type="button" class="orbitz-theme-toggle"
                    id="orbitzThemeToggle" aria-label="Ganti tema">
                    <span id="orbitzThemeIcon">â˜¾</span>
                    <span id="orbitzThemeText">Dark Mode</span>
                </button>
                <span class="status">â— Server Online</span>
            </div>
        </header>

        <section class="cards">
            <div class="stat">
                <span>Total Domains</span>
                <strong><?= $domains ?></strong>
                <small>Domain terdaftar</small>
            </div>
            <div class="stat">
                <span>Total Databases</span>
                <strong><?= $databases ?></strong>
                <small>Database terdaftar</small>
            </div>
            <div class="stat">
                <span>PHP Version</span>
                <strong>8.3</strong>
                <small>PHP-FPM</small>
            </div>
            <div class="stat">
                <span>Web Server</span>
                <strong>Nginx</strong>
                <small>1.24</small>
            </div>
        </section>

        <section class="panel">
            <h2>Server Resources</h2>
            <div class="resource-grid">
                <div>
                    <span>RAM Total</span>
                    <strong><?= htmlspecialchars($mem[0] ?? '-') ?> MB</strong>
                </div>
                <div>
                    <span>RAM Used</span>
                    <strong><?= htmlspecialchars($mem[1] ?? '-') ?> MB</strong>
                </div>
                <div>
                    <span>RAM Available</span>
                    <strong><?= htmlspecialchars($mem[2] ?? '-') ?> MB</strong>
                </div>
                <div>
                    <span>Storage Total (/)</span>
                    <strong><?= $diskTotal !== false ? $diskFormat($diskTotal) : '-' ?></strong>
                </div>
                <div>
                    <span>Storage Used</span>
                    <strong><?= $diskTotal !== false ? $diskFormat($diskUsed) : '-' ?></strong>
                </div>
                <div>
                    <span>Storage Available</span>
                    <strong><?= $diskFree !== false ? $diskFormat($diskFree) : '-' ?></strong>
                </div>
            </div>
        </section>

        <section class="panel">
            <h2>System Information</h2>
            <div class="info-row"><span>Operating System</span><strong>Armbian Linux</strong></div>
            <div class="info-row"><span>Architecture</span><strong>ARM64</strong></div>
            <div class="info-row"><span>Database Server</span><strong>MariaDB 10.11</strong></div>
            <div class="info-row"><span>Panel Status</span><strong class="green">Operational</strong></div>
        </section>
    </main>
</div>

<script>
(function () {
    const button = document.getElementById('orbitzThemeToggle');
    const icon = document.getElementById('orbitzThemeIcon');
    const label = document.getElementById('orbitzThemeText');

    if (!button) return;

    function updateTheme(theme) {
        document.documentElement.dataset.theme = theme;
        icon.textContent = theme === 'dark' ? 'â˜€' : 'â˜¾';
        label.textContent = theme === 'dark' ? 'Light Mode' : 'Dark Mode';
    }

    updateTheme(document.documentElement.dataset.theme || 'light');

    button.addEventListener('click', function () {
        const next = document.documentElement.dataset.theme === 'dark'
            ? 'light' : 'dark';

        document.documentElement.dataset.theme = next;

        try {
            localStorage.setItem('orbitz-theme', next);
        } catch (e) {}

        updateTheme(next);
    });
})();
</script>


<script>
(function () {
    const toggle = document.getElementById('mobileMenuToggle');
    const backdrop = document.getElementById('mobileNavBackdrop');

    if (!toggle || !backdrop) return;

    function closeMenu() {
        document.body.classList.remove('mobile-nav-open');
        toggle.setAttribute('aria-expanded', 'false');
    }

    toggle.addEventListener('click', function () {
        const opened = document.body.classList.toggle('mobile-nav-open');
        toggle.setAttribute('aria-expanded', opened ? 'true' : 'false');
    });

    backdrop.addEventListener('click', closeMenu);

    document.querySelectorAll('.sidebar .nav').forEach(function (link) {
        link.addEventListener('click', closeMenu);
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeMenu();
    });

    window.addEventListener('resize', function () {
        if (window.innerWidth > 600) closeMenu();
    });
})();
</script>

<script src="assets/orbitz-confirm.js"></script>
<script src="assets/orbitz-toast.js"></script>
</body>
</html>
