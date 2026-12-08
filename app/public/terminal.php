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

$adminUser = htmlspecialchars($_SESSION['admin_user'] ?? 'Admin', ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Terminal - Orbitz Hosting Panel</title>
<link rel="stylesheet" href="assets/style.css">
<style>
.terminal-frame {
    width: 100%;
    height: calc(100vh - 190px);
    min-height: 480px;
    border: 0;
    border-radius: 10px;
    display: block;
    background: #171717;
}
.terminal-panel { padding: 12px; }
.terminal-toolbar {
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:12px;
    flex-wrap:wrap;
    margin-bottom:12px;
}
.terminal-toolbar a {
    text-decoration:none;
}
</style>

<script>
(function(){
    try {
        document.documentElement.dataset.theme =
            localStorage.getItem('orbitz-theme') === 'dark' ? 'dark' : 'light';
    } catch(e) {
        document.documentElement.dataset.theme = 'light';
    }
})();
</script>
</head>
<body>
<div class="layout">
    <aside class="sidebar">
        <div class="side-brand">
            <img class="brand-logo small" src="logo.php" alt="Orbitz"
            onerror="this.outerHTML='<div class=&quot;brand-icon small&quot;>O</div>'">
            <div><strong>ORBITZ</strong><small>HOSTING PANEL</small></div>
        </div>

        <div class="nav-label">MENU UTAMA</div>

        <a class="nav" href="index.php">
          <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>
          <span>Dashboard</span>
        </a>
        <a class="nav active" href="terminal.php">
          <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m4 17 6-6-6-6"/><path d="M12 19h8"/></svg>
          <span>Terminal</span>
        </a>
        <a class="nav" href="module.php?m=domains">
          <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a15 15 0 0 1 0 18"/><path d="M12 3a15 15 0 0 0 0 18"/></svg>
          <span>Domain</span>
        </a>
        <a class="nav" href="module.php?m=databases">
          <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/></svg>
          <span>Database</span>
        </a>


        <a class="nav" href="module.php?m=settings&amp;tab=administrator">
          <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="3"/><path d="M19 13a7 7 0 0 0 0-2l2-1.5-2-3.5-2.3 1a8 8 0 0 0-2-1.2L14.3 3h-4.6l-.4 2.8a8 8 0 0 0-2 1.2l-2.3-1-2 3.5L5 11a7 7 0 0 0 0 2l-2 1.5 2 3.5 2.3-1a8 8 0 0 0 2 1.2l.4 2.8h4.6l.4-2.8a8 8 0 0 0 2-1.2l2.3 1 2-3.5Z"/></svg>
          <span>Settings</span>
        </a>


        <a class="nav" href="module.php?m=about">
          <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><path d="M12 8h.01"/></svg>
          <span>About</span>
        </a>

        <div class="side-bottom">
            <small>Logged in as</small>
            <strong><?= $adminUser ?></strong>
            <form method="POST" action="logout.php">
                <input type="hidden" name="csrf"
                    value="<?= htmlspecialchars($_SESSION['csrf'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                <button class="logout" type="submit">Keluar</button>
            </form>
        </div>
    </aside>
<button type="button" class="mobile-nav-backdrop"
    id="mobileNavBackdrop" aria-label="Tutup menu"></button>


    <main class="main">
        <header class="topbar">
            <button type="button" class="mobile-menu-toggle" id="mobileMenuToggle"
                aria-label="Buka menu" aria-expanded="false">&#9776;</button>
            <div>
                <h1>Server Terminal</h1>
                <p>Terminal administrasi server Orbitz.</p>
            </div>
            <div class="topbar-actions">
                <button type="button" class="orbitz-theme-toggle" id="orbitzThemeToggle"
                    aria-label="Ganti tema">
                    <span id="orbitzThemeIcon">&#9790;</span>
                    <span id="orbitzThemeText">Dark Mode</span>
                </button>
                <span class="status">&#9679; Server Online</span>
            </div>
        </header>

        <section class="panel terminal-panel">
            <div class="terminal-toolbar">
                <strong>Root Shell Armbian</strong>
				
				<a class="fm-tool fm-nav-action" href="index.php">
            <svg class="fm-action-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
            Kembali ke Dashboard
        </a>
            </div>
            <iframe
                class="terminal-frame"
                src="/terminal/"
                title="Orbitz Root Terminal"
                allow="clipboard-read; clipboard-write"
                loading="eager">
            </iframe>
        </section>
    </main>
</div>

<script>
(function(){
    const toggle = document.getElementById('mobileMenuToggle');
    const backdrop = document.getElementById('mobileNavBackdrop');
    const themeButton = document.getElementById('orbitzThemeToggle');
    const themeIcon = document.getElementById('orbitzThemeIcon');
    const themeText = document.getElementById('orbitzThemeText');

    function closeMenu(){
        document.body.classList.remove('mobile-nav-open');
        if(toggle) toggle.setAttribute('aria-expanded','false');
    }

    if(toggle && backdrop){
        toggle.addEventListener('click',function(){
            const opened = document.body.classList.toggle('mobile-nav-open');
            toggle.setAttribute('aria-expanded', opened ? 'true' : 'false');
        });
        backdrop.addEventListener('click',closeMenu);

        document.querySelectorAll('.sidebar a').forEach(function(link){
            link.addEventListener('click',closeMenu);
        });

        document.addEventListener('keydown',function(e){
            if(e.key === 'Escape') closeMenu();
        });

        window.addEventListener('resize',function(){
            if(window.innerWidth > 600) closeMenu();
        });
    }

    function updateTheme(theme){
        document.documentElement.dataset.theme = theme;
        if(themeIcon) themeIcon.innerHTML = theme === 'dark' ? '&#9728;' : '&#9790;';
        if(themeText) themeText.textContent = theme === 'dark' ? 'Light Mode' : 'Dark Mode';
    }

    if(themeButton){
        updateTheme(document.documentElement.dataset.theme || 'light');
        themeButton.addEventListener('click',function(){
            const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
            try { localStorage.setItem('orbitz-theme',next); } catch(e){}
            updateTheme(next);
        });
    }
})();
</script>
</body>
</html>