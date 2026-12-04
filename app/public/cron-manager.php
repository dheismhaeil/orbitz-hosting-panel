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

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function syncCronDomain($domainId) {
    $proc = proc_open(
        [
            '/usr/bin/sudo',
            '-n',
            '/usr/local/sbin/orbitz-cron-multi',
            'sync',
            (string)$domainId
        ],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ],
        $pipes
    );

    if (!is_resource($proc)) {
        throw new RuntimeException('Helper Cron tidak dapat dijalankan.');
    }

    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);

    $code = proc_close($proc);

    if ($code !== 0) {
        throw new RuntimeException(trim($err ?: $out) ?: 'Sinkronisasi Cron gagal.');
    }

    return trim($out);
}

$cfg = require '/etc/orbitz-panel/config.php';

$pdo = new PDO(
    'mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',
    $cfg['db_user'],
    $cfg['db_pass'],
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]
);

$domainId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);

if (!$domainId || $domainId < 1) {
    http_response_code(400);
    exit('Domain ID tidak valid.');
}

$stmt = $pdo->prepare(
    'SELECT id, domain, document_root, php_version, status
     FROM domains WHERE id=? LIMIT 1'
);
$stmt->execute([$domainId]);
$domain = $stmt->fetch();

if (!$domain) {
    http_response_code(404);
    exit('Domain tidak ditemukan.');
}

$flash = $_SESSION['cron_flash'] ?? '';
unset($_SESSION['cron_flash']);

$editJob = null;
$editId = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT);

if ($editId && $editId > 0) {
    $stmt = $pdo->prepare(
        'SELECT * FROM cron_jobs WHERE id=? AND domain_id=? LIMIT 1'
    );
    $stmt->execute([$editId, $domainId]);
    $editJob = $stmt->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf'] ?? '';

    try {
        if (!hash_equals($_SESSION['csrf'], $csrf)) {
            throw new RuntimeException('Token keamanan tidak valid. Muat ulang halaman.');
        }

        if ($domain['status'] !== 'active') {
            throw new RuntimeException('Cron hanya tersedia untuk domain aktif.');
        }

        $action = $_POST['action'] ?? '';

        if ($action === 'add' || $action === 'update') {
            $jobName = trim($_POST['job_name'] ?? '');
            $schedule = trim($_POST['schedule'] ?? '');
            $command = trim($_POST['command'] ?? '');

            if ($jobName === '' || mb_strlen($jobName) > 120) {
                throw new RuntimeException('Nama pekerjaan wajib diisi, maksimal 120 karakter.');
            }

            if (!preg_match(
                '/^[0-9*\/,\-]+\s+[0-9*\/,\-]+\s+[0-9*\/,\-]+\s+[0-9*\/,\-]+\s+[0-9*\/,\-]+$/',
                $schedule
            ) || strlen($schedule) > 100) {
                throw new RuntimeException('Format jadwal Cron tidak valid. Gunakan 5 kolom Cron.');
            }

            if (
                $command === '' ||
                strlen($command) > 1500 ||
                preg_match('/[\x00-\x1F\x7F%]/', $command)
            ) {
                throw new RuntimeException('Perintah wajib diisi, maksimal 1500 karakter, tanpa karakter kontrol atau %.');
            }

            if ($action === 'add') {
                $stmt = $pdo->prepare(
                    'INSERT INTO cron_jobs
                     (domain_id, job_name, schedule, command, enabled)
                     VALUES (?, ?, ?, ?, 1)'
                );
                $stmt->execute([$domainId, $jobName, $schedule, $command]);
                $message = 'Cron Job berhasil ditambahkan.';
            } else {
                $jobId = filter_var($_POST['job_id'] ?? null, FILTER_VALIDATE_INT);

                if (!$jobId || $jobId < 1) {
                    throw new RuntimeException('ID Cron tidak valid.');
                }

                $stmt = $pdo->prepare(
                    'UPDATE cron_jobs
                     SET job_name=?, schedule=?, command=?
                     WHERE id=? AND domain_id=?'
                );
                $stmt->execute([$jobName, $schedule, $command, $jobId, $domainId]);

                if ($stmt->rowCount() === 0) {
                    $check = $pdo->prepare(
                        'SELECT id FROM cron_jobs WHERE id=? AND domain_id=?'
                    );
                    $check->execute([$jobId, $domainId]);

                    if (!$check->fetch()) {
                        throw new RuntimeException('Cron Job tidak ditemukan.');
                    }
                }

                $message = 'Cron Job berhasil diperbarui.';
            }

            try {
                syncCronDomain($domainId);
                $_SESSION['cron_flash'] = $message.' Sinkronisasi sistem berhasil.';
            } catch (Throwable $syncError) {
                $_SESSION['cron_flash'] = $message.' PERINGATAN: Sinkronisasi gagal: '.$syncError->getMessage();
            }

        } elseif ($action === 'toggle') {
            $jobId = filter_var($_POST['job_id'] ?? null, FILTER_VALIDATE_INT);

            if (!$jobId || $jobId < 1) {
                throw new RuntimeException('ID Cron tidak valid.');
            }

            $stmt = $pdo->prepare(
                'UPDATE cron_jobs
                 SET enabled=IF(enabled=1,0,1)
                 WHERE id=? AND domain_id=?'
            );
            $stmt->execute([$jobId, $domainId]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Cron Job tidak ditemukan.');
            }

            try {
                syncCronDomain($domainId);
                $_SESSION['cron_flash'] = 'Status Cron berhasil diubah dan disinkronkan.';
            } catch (Throwable $syncError) {
                $_SESSION['cron_flash'] = 'Status tersimpan, tetapi sinkronisasi gagal: '.$syncError->getMessage();
            }

        } elseif ($action === 'delete') {
            $jobId = filter_var($_POST['job_id'] ?? null, FILTER_VALIDATE_INT);

            if (!$jobId || $jobId < 1) {
                throw new RuntimeException('ID Cron tidak valid.');
            }

            $stmt = $pdo->prepare(
                'DELETE FROM cron_jobs WHERE id=? AND domain_id=?'
            );
            $stmt->execute([$jobId, $domainId]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Cron Job tidak ditemukan.');
            }

            try {
                syncCronDomain($domainId);
                $_SESSION['cron_flash'] = 'Cron Job berhasil dihapus dan disinkronkan.';
            } catch (Throwable $syncError) {
                $_SESSION['cron_flash'] = 'Data terhapus, tetapi sinkronisasi gagal: '.$syncError->getMessage();
            }

        } else {
            throw new RuntimeException('Aksi tidak dikenal.');
        }

    } catch (Throwable $e) {
        $_SESSION['cron_flash'] = 'Gagal: '.$e->getMessage();
    }

    header('Location: cron-manager.php?id='.$domainId, true, 303);
    exit;
}

$stmt = $pdo->prepare(
    'SELECT id, job_name, schedule, command, enabled, created_at, updated_at
     FROM cron_jobs
     WHERE domain_id=?
     ORDER BY id DESC'
);
$stmt->execute([$domainId]);
$jobs = $stmt->fetchAll();

$isEditing = is_array($editJob);
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<script>
(function(){
    try {
        document.documentElement.dataset.theme =
            localStorage.getItem('orbitz-theme') || 'light';
    } catch(e) {
        document.documentElement.dataset.theme = 'light';
    }
})();
</script>
<title>Cron Jobs - <?= h($domain['domain']) ?> - Orbitz</title>
<link rel="stylesheet" href="assets/style.css?v=orbitz-theme-v4">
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
    <a class="nav" href="terminal.php">
        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m4 17 6-6-6-6"/><path d="M12 19h8"/></svg>
        <span>Terminal</span>
    </a>
    <a class="nav active" href="module.php?m=domains">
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
        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><path d="M12 8h.01"/></svg>
        <span>About</span>
    </a>
    <div class="side-bottom">
        <small>Logged in as</small>
        <strong><?= h($_SESSION['admin_user'] ?? 'Admin') ?></strong>
        <form method="POST" action="logout.php">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <button class="logout" type="submit">Keluar</button>
        </form>
    </div>
</aside>

<main class="main">
<header class="topbar">
    <div>
        <h1>Cron Jobs</h1>
        <p>Jadwalkan perintah otomatis untuk website.</p>
    </div>
    <div class="topbar-actions">
        <button type="button" class="orbitz-theme-toggle"
            id="orbitzThemeToggle" aria-label="Ganti tema">
            <span id="orbitzThemeIcon">☾</span>
            <span id="orbitzThemeText">Dark Mode</span>
        </button>
        <span class="status">● Server Online</span>
    </div>
</header>

<?php if ($flash !== ''): ?>
<section class="panel cron-notice"><?= h($flash) ?></section>
<?php endif; ?>

<section class="panel">
    <div class="cron-heading">
        <div>
            <h2><?= h($domain['domain']) ?></h2>
            <p class="cron-muted">Document Root: <?= h($domain['document_root']) ?></p>
        </div>
        <a class="cron-back" href="module.php?m=domains">← Kembali ke Domain</a>
    </div>

    <div class="cron-summary">
        <div><span>Total Cron</span><strong><?= count($jobs) ?></strong></div>
        <div><span>Aktif</span><strong><?= count(array_filter($jobs, fn($j) => (int)$j['enabled'] === 1)) ?></strong></div>
        <div><span>PHP Website</span><strong><?= h($domain['php_version']) ?></strong></div>
    </div>
</section>

<section class="panel">
    <h2><?= $isEditing ? 'Edit Cron Job' : 'Tambah Cron Job' ?></h2>

    <form method="POST" class="cron-form">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="<?= $isEditing ? 'update' : 'add' ?>">

        <?php if ($isEditing): ?>
            <input type="hidden" name="job_id" value="<?= (int)$editJob['id'] ?>">
        <?php endif; ?>

        <div class="cron-field">
            <label for="job_name">Nama Pekerjaan</label>
            <input id="job_name" name="job_name" maxlength="120" required
                   placeholder="Contoh: Backup Database"
                   value="<?= h($editJob['job_name'] ?? '') ?>">
        </div>

        <div class="cron-field">
            <label for="schedule">Jadwal Cron</label>
            <input id="schedule" name="schedule" maxlength="100" required
                   placeholder="*/5 * * * *"
                   value="<?= h($editJob['schedule'] ?? '') ?>">
            <small>Format: menit jam tanggal bulan hari</small>
        </div>

        <div class="cron-field">
            <label for="command">Perintah</label>
            <textarea id="command" name="command" rows="3" maxlength="1500"
                      required placeholder="/usr/bin/php7.4 artisan schedule:run"><?= h($editJob['command'] ?? '') ?></textarea>
            <small>Perintah dijalankan dari direktori website sebagai www-data.</small>
        </div>

        <div class="cron-form-actions">
            <button type="submit"><?= $isEditing ? 'Simpan Perubahan' : '+ Tambah Cron' ?></button>
            <?php if ($isEditing): ?>
                <a class="cron-cancel" href="cron-manager.php?id=<?= (int)$domainId ?>">Batal Edit</a>
            <?php endif; ?>
        </div>
    </form>
</section>

<section class="panel">
    <h2>Daftar Cron Jobs</h2>

    <?php if (!$jobs): ?>
        <p class="cron-muted">Belum ada Cron Job untuk domain ini.</p>
    <?php else: ?>
    <div class="cron-table-wrap">
        <table class="cron-table">
            <thead>
                <tr>
                    <th>Nama</th>
                    <th>Jadwal</th>
                    <th>Perintah</th>
                    <th>Status</th>
                    <th>Aksi</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($jobs as $job): ?>
                <tr>
                    <td><?= h($job['job_name']) ?></td>
                    <td><code><?= h($job['schedule']) ?></code></td>
                    <td><code class="cron-command"><?= h($job['command']) ?></code></td>
                    <td>
                        <?php if ((int)$job['enabled'] === 1): ?>
                            <span class="orbitz-badge active">Aktif</span>
                        <?php else: ?>
                            <span class="orbitz-badge inactive">Nonaktif</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="cron-row-actions">
                            <a class="cron-small-btn" href="cron-manager.php?id=<?= (int)$domainId ?>&edit=<?= (int)$job['id'] ?>">Edit</a>

                            <form method="POST">
                                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                                <input type="hidden" name="action" value="toggle">
                                <input type="hidden" name="job_id" value="<?= (int)$job['id'] ?>">
                                <button class="cron-small-btn" type="submit">
                                    <?= (int)$job['enabled'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?>
                                </button>
                            </form>

                            <form method="POST" data-orbitz-confirm="'Hapus Cron Job ini?'">
                                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="job_id" value="<?= (int)$job['id'] ?>">
                                <button class="cron-small-btn cron-delete" type="submit">Hapus</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>
</main>
</div>

<script>
(function(){
    const button = document.getElementById('orbitzThemeToggle');
    const icon = document.getElementById('orbitzThemeIcon');
    const label = document.getElementById('orbitzThemeText');

    function updateTheme(theme){
        document.documentElement.dataset.theme = theme;
        if(icon) icon.textContent = theme === 'dark' ? '☀' : '☾';
        if(label) label.textContent = theme === 'dark' ? 'Light Mode' : 'Dark Mode';
    }

    updateTheme(document.documentElement.dataset.theme || 'light');

    if(button){
        button.addEventListener('click', function(){
            const next =
                document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
            try { localStorage.setItem('orbitz-theme', next); } catch(e){}
            updateTheme(next);
        });
    }
})();
</script>

<script src="assets/orbitz-confirm.js"></script>
<script src="assets/orbitz-toast.js"></script>
</body>
</html>
