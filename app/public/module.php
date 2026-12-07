<?php
session_name('ORBITZSESSID');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>false,'httponly'=>true,'samesite'=>'Strict']);
session_start();
if (empty($_SESSION['admin_id'])) { header('Location: login.php'); exit; }
if (empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32));

$modules = [
 'domains'=>['title'=>'Domain','description'=>'Kelola domain dan konfigurasi website.','icon'=>'◎'],
 'databases'=>['title'=>'Database','description'=>'Kelola database dan pengguna MariaDB.','icon'=>'▤'],

 'ssl'=>['title'=>'SSL Certificates','description'=>'Kelola sertifikat SSL untuk domain.','icon'=>'◇'],
 'settings'=>['title'=>'Settings','description'=>'Pengaturan Orbitz Hosting Panel.','icon'=>'⚙'],
 'cloudflare'=>['title'=>'Cloudflare Tunnel','description'=>'Kelola koneksi Cloudflare Tunnel.','icon'=>'☁'],
 'about'=>['title'=>'About','description'=>'Informasi Orbitz Hosting Panel.','icon'=>'ⓘ']
];
$key=$_GET['m']??'';
$settingsTab = 'administrator';
if (!isset($modules[$key])) { http_response_code(404); exit('Halaman tidak ditemukan.'); }
$current=$modules[$key];

$navIcon = static function($name) {
    $paths = [
        'dashboard' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'terminal' => '<path d="m4 17 6-6-6-6"/><path d="M12 19h8"/>',
        'domain' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a15 15 0 0 1 0 18"/><path d="M12 3a15 15 0 0 0 0 18"/>',
        'database' => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19 13a7 7 0 0 0 0-2l2-1.5-2-3.5-2.3 1a8 8 0 0 0-2-1.2L14.3 3h-4.6l-.4 2.8a8 8 0 0 0-2 1.2l-2.3-1-2 3.5L5 11a7 7 0 0 0 0 2l-2 1.5 2 3.5 2.3-1a8 8 0 0 0 2 1.2l.4 2.8h4.6l.4-2.8a8 8 0 0 0 2-1.2l2.3 1 2-3.5Z"/>',
        'user' => '<circle cx="12" cy="8" r="4"/><path d="M5 21a7 7 0 0 1 14 0"/>',
        'cloud' => '<path d="M20 16.2A4.5 4.5 0 0 0 18 7.5a6 6 0 0 0-11.5 1.8A4 4 0 0 0 7 17h12"/>',
        'about' => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><path d="M12 8h.01"/>'
    ];
    $path = $paths[$name] ?? $paths['about'];
    return '<svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$path.'</svg>';
};

$flash='';
$domains=[];
$pdo=null;
try {
 $cfg=require '/etc/orbitz-panel/config.php';
 $pdo=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
} catch (Throwable $e) { $flash='Koneksi database gagal. Periksa konfigurasi panel.'; }

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_SESSION['module_flash'])) {
    $flash = $_SESSION['module_flash'];
    unset($_SESSION['module_flash']);
}

$runHelper = function($action, $domain) {
    $proc = proc_open(
        ['/usr/bin/sudo','-n','/usr/local/sbin/orbitz-domain',$action,$domain],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],
        $pipes
    );
    if (!is_resource($proc)) {
        throw new RuntimeException('Helper Orbitz tidak dapat dijalankan.');
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0) {
        throw new RuntimeException(trim($err ?: $out) ?: 'Helper gagal.');
    }
    return trim($out);
};

$runDbHelper = function($action, $args = [], $stdin = '') {
    $command = array_merge(
        ['/usr/bin/sudo', '-n', '/usr/local/sbin/orbitz-db', (string)$action],
        array_map('strval', $args)
    );

    $proc = proc_open(
        $command,
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],
        $pipes
    );
    if (!is_resource($proc)) {
        throw new RuntimeException('Helper database tidak dapat dijalankan.');
    }

    if ($stdin !== '') {
        fwrite($pipes[0], $stdin);
    }
    fclose($pipes[0]);

    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    if ($code !== 0) {
        throw new RuntimeException(trim($err ?: $out) ?: 'Helper database gagal.');
    }
    return trim($out);
};

$storeDbPassword = function($dbName, $dbUser, $password) use ($pdo) {
    if (!$pdo) {
        throw new RuntimeException('Koneksi database panel tidak tersedia.');
    }

    $keyFile = '/etc/orbitz-panel/db-key.bin';
    $key = @file_get_contents($keyFile);

    if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('Kunci enkripsi database tidak valid atau tidak dapat dibaca.');
    }

    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $ciphertext = sodium_crypto_secretbox($password, $nonce, $key);
    $encoded = base64_encode($nonce . $ciphertext);

    sodium_memzero($key);

    $stmt = $pdo->prepare(
        'UPDATE hosting_databases
         SET db_password_enc=?
         WHERE db_name=? AND db_user=?'
    );
    $stmt->execute([$encoded, $dbName, $dbUser]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('Password terenkripsi gagal disimpan ke database panel.');
    }
};

$runSslHelper = function($action, $domain, $payload = null) {
    $cmd = [
        '/usr/bin/sudo', '-n',
        '/usr/local/sbin/orbitz-ssl',
        $action, $domain
    ];

    $proc = proc_open(
        $cmd,
        [0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w']],
        $pipes
    );

    if (!is_resource($proc)) {
        throw new RuntimeException('Helper SSL tidak dapat dijalankan.');
    }

    if ($payload !== null) {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        fwrite($pipes[0], $json);
    }
    fclose($pipes[0]);

    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    if ($code !== 0) {
        throw new RuntimeException(trim($err ?: $out) ?: 'Operasi SSL gagal.');
    }

    return trim($out);
};

$runCloudflareHelper = function($action, $stdin = '') {
    $allowed = ['status', 'set-token', 'activate', 'restart', 'disconnect', 'logs'];
    if (!in_array($action, $allowed, true)) {
        throw new RuntimeException('Perintah Cloudflare tidak diizinkan.');
    }

    $proc = proc_open(
        ['/usr/bin/sudo', '-n', '/usr/local/sbin/orbitz-cloudflared', $action],
        [0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w']],
        $pipes
    );

    if (!is_resource($proc)) {
        throw new RuntimeException('Helper Cloudflare tidak dapat dijalankan.');
    }

    if ($stdin !== '') fwrite($pipes[0], $stdin);
    fclose($pipes[0]);

    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    if ($code !== 0) {
        throw new RuntimeException(trim($err ?: $out) ?: 'Operasi Cloudflare gagal.');
    }

    return trim($out);
};

if ($key==='domains'  && $_SERVER['REQUEST_METHOD']==='POST' && $pdo) {
 $domain=strtolower(trim($_POST['domain']??''));
 $phpVersion=trim($_POST['php_version']??'8.3');
 if (!hash_equals($_SESSION['csrf'],$_POST['csrf']??'')) {
  $flash='Token keamanan tidak valid. Muat ulang halaman.';
 } elseif (!in_array($phpVersion,['7.4','8.3'],true)) {
  $flash='Versi PHP tidak valid.';
 } elseif (strlen($domain)>253 || strpos($domain,'.')===false || filter_var($domain,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)===false) {
  $flash='Format domain tidak valid. Gunakan contoh.com.';
 } else {
  $created=false;
  try {
   $check=$pdo->prepare('SELECT id FROM domains WHERE domain=? LIMIT 1');
   $check->execute([$domain]);
   if ($check->fetch()) throw new RuntimeException('Domain sudah terdaftar di panel.');
   $pdo->beginTransaction();
   $cmd=['/usr/bin/sudo','-n','/usr/local/sbin/orbitz-domain','add',$domain,$phpVersion];
   $proc=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
   if (!is_resource($proc)) throw new RuntimeException('Tidak dapat menjalankan helper domain.');
   fclose($pipes[0]); $out=stream_get_contents($pipes[1]); fclose($pipes[1]);
   $err=stream_get_contents($pipes[2]); fclose($pipes[2]); $code=proc_close($proc);
   if ($code!==0) throw new RuntimeException(trim($err ?: $out) ?: 'Helper gagal membuat domain.');
   $created=true;
   $ins=$pdo->prepare("INSERT INTO domains (domain,document_root,php_version,ssl_enabled,status) VALUES (?,?,?,0,'active')");
   $ins->execute([$domain,'/home/orbitz/domains/'.$domain.'/public_html',$phpVersion]);
   $pdo->commit();
   $flash='Domain '.$domain.' berhasil dibuat.';
  } catch (Throwable $e) {
   if ($pdo->inTransaction()) $pdo->rollBack();
   if ($created) {
    $rb=proc_open(['/usr/bin/sudo','-n','/usr/local/sbin/orbitz-domain','rollback',$domain],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$rp);
    if (is_resource($rb)) { fclose($rp[0]); stream_get_contents($rp[1]); fclose($rp[1]); stream_get_contents($rp[2]); fclose($rp[2]); proc_close($rb); }
   }
   $flash='Gagal membuat domain: '.$e->getMessage();
  }
 }
}

if ($key==='domains' && $_SERVER['REQUEST_METHOD']==='POST'
    && ($_POST['action']??'')==='delete_domain' && $pdo) {

    $id = filter_var($_POST['domain_id']??null, FILTER_VALIDATE_INT);
    $domain = strtolower(trim($_POST['domain']??''));
    $confirm = strtolower(trim($_POST['confirm_domain']??''));

    if (!hash_equals($_SESSION['csrf'], $_POST['csrf']??'')) {
        $flash = 'Token keamanan tidak valid.';
    } elseif (!$id || $domain==='' || $confirm!==$domain) {
        $flash = 'Konfirmasi domain tidak cocok.';
    } else {
        $quarantined = false;
        try {
            $check = $pdo->prepare('SELECT id,domain FROM domains WHERE id=? AND domain=? LIMIT 1');
            $check->execute([$id,$domain]);
            if (!$check->fetch()) {
                throw new RuntimeException('Domain tidak ditemukan di database.');
            }

            $dbCheck = $pdo->prepare(
                'SELECT COUNT(*) FROM hosting_databases WHERE domain_id=?'
            );
            $dbCheck->execute([$id]);

            if ((int)$dbCheck->fetchColumn() > 0) {
                throw new RuntimeException(
                    'Domain masih memiliki database. Hapus database terlebih dahulu.'
                );
            }

            $pdo->beginTransaction();
            $runHelper('stage-delete', $domain);
            $quarantined = true;

            $del = $pdo->prepare('DELETE FROM domains WHERE id=? AND domain=?');
            $del->execute([$id,$domain]);
            if ($del->rowCount() !== 1) {
                throw new RuntimeException('Record domain gagal dihapus.');
            }

            $pdo->commit();

            try {
                $runHelper('stage-purge', $domain);
                $flash = 'Domain '.$domain.' berhasil dihapus permanen.';
            } catch (Throwable $purgeError) {
                $flash = 'Record domain sudah dihapus, tetapi pembersihan karantina gagal. Data masih tersimpan di karantina: '.$purgeError->getMessage();
            }

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ($quarantined) {
                try {
                    $runHelper('stage-restore', $domain);
                    $flash = 'Penghapusan dibatalkan. Domain berhasil dipulihkan: '.$e->getMessage();
                } catch (Throwable $restoreError) {
                    $flash = 'PERHATIAN: Penghapusan gagal dan pemulihan manual diperlukan. '.$restoreError->getMessage();
                }
            } else {
                $flash = 'Gagal menghapus domain: '.$e->getMessage();
            }
        }
    }
}

if ($key==='databases' && $_SERVER['REQUEST_METHOD']==='POST' && $pdo) {
    $action = $_POST['action'] ?? '';
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $flash = 'Token keamanan tidak valid.';
    } else {
        try {
            if ($action === 'create_database') {
                $domainId = filter_var($_POST['domain_id'] ?? null, FILTER_VALIDATE_INT);
                $suffix = trim((string)($_POST['db_suffix'] ?? ''));

                if (!$domainId || $domainId < 1) {
                    throw new RuntimeException('Pilih domain yang valid.');
                }
                if (!preg_match('/^[a-zA-Z0-9_]{1,60}$/', $suffix)) {
                    throw new RuntimeException('Suffix hanya boleh berisi huruf, angka, dan underscore (maksimal 60 karakter).');
                }

                $password = bin2hex(random_bytes(32));
                $out = $runDbHelper('create', [$domainId, strtolower($suffix)], $password);
                $data = [];
                foreach (preg_split('/\\r?\\n/', $out) as $line) {
                    if (strpos($line, '=') !== false) {
                        [$k, $v] = explode('=', $line, 2);
                        $data[$k] = $v;
                    }
                }
                if (empty($data['DATABASE']) || empty($data['USERNAME'])) {
                    throw new RuntimeException('Database dibuat, tetapi identitas database tidak terbaca.');
                }

                $data['PASSWORD'] = $password;
                try {
                    $storeDbPassword($data['DATABASE'], $data['USERNAME'], $password);
                } catch (Throwable $storeError) {
                    try {
                        $runDbHelper('drop', [$data['DATABASE']]);
                    } catch (Throwable $cleanupError) {
                        throw new RuntimeException(
                            'Penyimpanan password gagal dan pembersihan database juga gagal. Periksa database ' .
                            $data['DATABASE'] . ' secara manual.'
                        );
                    }
                    throw $storeError;
                }

                $_SESSION['db_credentials'] = $data;
                $flash = 'Database berhasil dibuat. Password terenkripsi dan kredensial ditampilkan sekali.';
            } elseif ($action === 'reset_password') {
                $dbName = $_POST['db_name'] ?? '';
                $password = bin2hex(random_bytes(32));
                $row = $pdo->prepare(
                    'SELECT db_name,db_user FROM hosting_databases WHERE db_name=? LIMIT 1'
                );
                $row->execute([$dbName]);
                $identity = $row->fetch();

                if (!$identity) {
                    throw new RuntimeException('Database tidak ditemukan di panel.');
                }

                $previous = $pdo->prepare(
                    'SELECT db_password_enc FROM hosting_databases WHERE db_name=? LIMIT 1'
                );
                $previous->execute([$dbName]);
                $oldEncrypted = $previous->fetchColumn();

                $storeDbPassword($identity['db_name'], $identity['db_user'], $password);

                try {
                    $out = $runDbHelper('password', [$dbName], $password);
                } catch (Throwable $resetError) {
                    try {
                        $restore = $pdo->prepare(
                            'UPDATE hosting_databases SET db_password_enc=? WHERE db_name=?'
                        );
                        $restore->execute([$oldEncrypted, $dbName]);
                    } catch (Throwable $restoreError) {
                        throw new RuntimeException(
                            'Reset MariaDB gagal dan pemulihan data terenkripsi gagal. Periksa database ' .
                            $dbName . ' secara manual.'
                        );
                    }
                    throw $resetError;
                }

                $data = [];
                foreach (preg_split('/\\r?\\n/', $out) as $line) {
                    if (strpos($line, '=') !== false) {
                        [$k, $v] = explode('=', $line, 2);
                        $data[$k] = $v;
                    }
                }
                if (empty($data['DATABASE']) || empty($data['USERNAME'])) {
                    throw new RuntimeException('Reset selesai tetapi identitas database tidak terbaca.');
                }
                $data['PASSWORD'] = $password;
                $_SESSION['db_credentials'] = $data;
                $flash = 'Password database berhasil direset. Simpan password baru.';
            } elseif ($action === 'delete_database') {
                $dbName = trim($_POST['db_name'] ?? '');
                $confirmName = trim($_POST['confirm_name'] ?? '');

                if ($dbName === '' || !hash_equals($dbName, $confirmName)) {
                    throw new RuntimeException('Nama database untuk konfirmasi tidak cocok.');
                }

                $dbCheck = $pdo->prepare(
                    'SELECT db_name FROM hosting_databases WHERE db_name=? LIMIT 1'
                );
                $dbCheck->execute([$dbName]);
                $registeredDb = $dbCheck->fetchColumn();

                if (!$registeredDb || !hash_equals((string)$registeredDb, $dbName)) {
                    throw new RuntimeException(
                        'Database tidak terdaftar sebagai database hosting. Penghapusan ditolak.'
                    );
                }

                $runDbHelper('drop', [$dbName]);

                $removeRecord = $pdo->prepare(
                    'DELETE FROM hosting_databases WHERE db_name=?'
                );
                $removeRecord->execute([$dbName]);

                $flash = 'Database ' . $dbName . ' dan user berhasil dihapus permanen.';
            } else {
                throw new RuntimeException('Aksi database tidak dikenal.');
            }
        } catch (Throwable $e) {
            $flash = 'Operasi database gagal: '.$e->getMessage();
        }
    }
}

if ($key === 'ssl' && $_SERVER['REQUEST_METHOD'] === 'POST' && $pdo) {
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);

    try {
        if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
            throw new RuntimeException('Token keamanan tidak valid.');
        }
        if (!$id || $id < 1) {
            throw new RuntimeException('Domain tidak valid.');
        }

        $q = $pdo->prepare(
            "SELECT id,domain FROM domains WHERE id=? AND status='active' LIMIT 1"
        );
        $q->execute([$id]);
        $sslRow = $q->fetch();

        if (!$sslRow) {
            throw new RuntimeException('Domain tidak ditemukan atau tidak aktif.');
        }

        $certificate = $_POST['certificate'] ?? '';
        $privateKey = $_POST['private_key'] ?? '';
        $sslAction = $_POST['ssl_action'] ?? '';

        if (!is_string($certificate) || !is_string($privateKey)
            || trim($certificate) === '' || trim($privateKey) === '') {
            throw new RuntimeException('Certificate dan private key wajib diisi.');
        }

        if (strlen($certificate) > 200000 || strlen($privateKey) > 200000) {
            throw new RuntimeException('Ukuran sertifikat terlalu besar.');
        }

        $helperAction = null;
        if ($sslAction === 'validate') {
            $helperAction = 'validate-custom';
        } elseif ($sslAction === 'install') {
            $helperAction = 'install-custom';
        } else {
            throw new RuntimeException('Aksi SSL tidak dikenal.');
        }

        $result = $runSslHelper($helperAction, $sslRow['domain'], [
            'certificate' => $certificate,
            'private_key' => $privateKey
        ]);

        if ($sslAction === 'validate') {
            $flash = 'Validasi berhasil. Sertifikat cocok dengan domain dan private key.';
        } else {
            $upd = $pdo->prepare('UPDATE domains SET ssl_enabled=1 WHERE id=?');
            $upd->execute([$id]);
            $flash = 'Custom SSL berhasil dipasang untuk '.$sslRow['domain'].'.';
        }
    } catch (Throwable $e) {
        $flash = 'Operasi SSL gagal: '.$e->getMessage();
    }
}


/* ADMIN ACCOUNT SECURITY HANDLER */
if ($key === 'settings' && $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['security_action']) && $pdo) {
    try {
        if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
            throw new RuntimeException('Token keamanan tidak valid.');
        }

        $adminId = (int)($_SESSION['admin_id'] ?? 0);
        $currentPassword = $_POST['current_password'] ?? '';

        $q = $pdo->prepare('SELECT id, username, password FROM admins WHERE id=? LIMIT 1');
        $q->execute([$adminId]);
        $admin = $q->fetch(PDO::FETCH_ASSOC);

        if (!$admin || !password_verify($currentPassword, $admin['password'])) {
            throw new RuntimeException('Password saat ini salah.');
        }

        if ($_POST['security_action'] === 'change_username') {
            $newUsername = trim($_POST['new_username'] ?? '');

            if (!preg_match('/^[A-Za-z0-9_.-]{3,64}$/', $newUsername)) {
                throw new RuntimeException('Username harus 3-64 karakter: huruf, angka, titik, garis bawah, atau tanda minus.');
            }

            $check = $pdo->prepare('SELECT id FROM admins WHERE username=? AND id<>? LIMIT 1');
            $check->execute([$newUsername, $adminId]);

            if ($check->fetch()) {
                throw new RuntimeException('Username sudah digunakan.');
            }

            $upd = $pdo->prepare('UPDATE admins SET username=? WHERE id=?');
            $upd->execute([$newUsername, $adminId]);
            $_SESSION['admin_user'] = $newUsername;
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            $flash = 'Username administrator berhasil diubah.';
        } elseif ($_POST['security_action'] === 'change_password') {
            $newPassword = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            if (strlen($newPassword) < 10) {
                throw new RuntimeException('Password baru minimal 10 karakter.');
            }
            if ($newPassword !== $confirmPassword) {
                throw new RuntimeException('Konfirmasi password tidak cocok.');
            }

            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $upd = $pdo->prepare('UPDATE admins SET password=? WHERE id=?');
            $upd->execute([$hash, $adminId]);

            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            $flash = 'Password administrator berhasil diubah.';
        } elseif ($_POST['security_action'] === 'change_port') {
            $newPort = trim($_POST['new_port'] ?? '');

            if (!ctype_digit($newPort) || (int)$newPort < 1024 || (int)$newPort > 65535) {
                throw new RuntimeException('Port harus berupa angka 1024-65535.');
            }

            $command = 'sudo -n /usr/local/sbin/orbitz-panel-port ' . escapeshellarg($newPort) . ' 2>&1';
            exec($command, $output, $status);

            if ($status !== 0) {
                throw new RuntimeException(implode("\\n", $output));
            }

            $flash = implode(' ', $output);
        } else {
            throw new RuntimeException('Aksi keamanan tidak dikenal.');
        }
    } catch (Throwable $e) {
        $flash = 'Pengaturan akun gagal: ' . $e->getMessage();
    }
}

if ($key === 'cloudflare' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $flash = 'Token keamanan tidak valid. Muat ulang halaman.';
    } else {
        $action = $_POST['cloudflare_action'] ?? '';

        try {
            if ($action === 'save_token') {
                $token = trim($_POST['tunnel_token'] ?? '');
                if ($token === '') {
                    throw new RuntimeException('Token Cloudflare belum diisi.');
                }
                $flash = $runCloudflareHelper('set-token', $token);
            } elseif (in_array($action, ['activate', 'restart', 'disconnect'], true)) {
                $flash = $runCloudflareHelper($action);
            } else {
                throw new RuntimeException('Aksi Cloudflare tidak dikenal.');
            }
        } catch (Throwable $e) {
            $flash = 'Cloudflare: ' . $e->getMessage();
        }
    }
}

/* POST / REDIRECT / GET: cegah pengiriman ulang formulir */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION['module_flash'] = $flash;
    $redirect = 'module.php?m=' . urlencode($key);
    if ($key === 'ssl' && isset($_GET['id'])) {
        $redirect .= '&id=' . (int)$_GET['id'];
    }
    if ($key === 'settings' && isset($_POST['security_action'])) {
        $redirect .= '&tab=administrator';
    }
    header('Location: ' . $redirect, true, 303);
    exit;
}

if ($key==='domains' && $pdo) {
 try { $domains=$pdo->query('SELECT id,domain,document_root,php_version,ssl_enabled,status,created_at FROM domains ORDER BY id DESC')->fetchAll(); }
 catch (Throwable $e) { $flash='Gagal membaca daftar domain.'; }
}

$availableDomains = [];
$hostingDatabases = [];
if ($key==='databases' && $pdo) {
    try {
        $availableDomains = $pdo->query(
            "SELECT id,domain FROM domains WHERE status='active' ORDER BY domain"
        )->fetchAll();
        $hostingDatabases = $pdo->query(
            "SELECT h.id,h.db_name,h.db_user,h.domain_id,h.created_at,d.domain
             FROM hosting_databases h
             LEFT JOIN domains d ON d.id=h.domain_id
             ORDER BY h.id DESC"
        )->fetchAll();
    } catch (Throwable $e) {
        $flash = 'Gagal membaca data database hosting.';
    }
}

$sslDomain = null;
$sslStatus = null;

if ($key === 'ssl' && $pdo) {
    $sslId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if ($sslId && $sslId > 0) {
        try {
            $q = $pdo->prepare(
                "SELECT id,domain,document_root,ssl_enabled,status
                 FROM domains WHERE id=? LIMIT 1"
            );
            $q->execute([$sslId]);
            $sslDomain = $q->fetch() ?: null;

            if ($sslDomain) {
                try {
                    $rawStatus = $runSslHelper('status', $sslDomain['domain']);
                    $decodedStatus = json_decode($rawStatus, true);

                    if (is_array($decodedStatus)
                        && isset($decodedStatus['active'])) {
                        $sslStatus = $decodedStatus;
                        $sslEnabled = !empty($sslStatus['active']) ? 1 : 0;

                        $upd = $pdo->prepare(
                            'UPDATE domains SET ssl_enabled=? WHERE id=?'
                        );
                        $upd->execute([$sslEnabled, $sslDomain['id']]);

                        $sslDomain['ssl_enabled'] = $sslEnabled;
                    }
                } catch (Throwable $e) {
                    $sslStatus = [
                        'active' => false,
                        'error' => 'Pemeriksaan SSL gagal: ' . $e->getMessage()
                    ];
                }
            }
        } catch (Throwable $e) {
            $flash = 'Gagal membaca domain SSL.';
        }
    }
}


$dbCredentials = $_SESSION['db_credentials'] ?? null;
unset($_SESSION['db_credentials']);

$cloudflareStatus = [
    'active' => 'unknown',
    'enabled' => 'unknown',
    'token' => 'unknown'
];
$cloudflareLogs = '';

if ($key === 'cloudflare') {
    try {
        $statusOutput = $runCloudflareHelper('status');
        foreach (preg_split('/\\r?\\n/', $statusOutput) as $line) {
            if (strpos($line, '=') !== false) {
                [$name, $value] = explode('=', $line, 2);
                if (array_key_exists($name, $cloudflareStatus)) {
                    $cloudflareStatus[$name] = trim($value);
                }
            }
        }
        $cloudflareLogs = $runCloudflareHelper('logs');
    } catch (Throwable $e) {
        $flash = 'Gagal membaca status Cloudflare: ' . $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="id"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?= htmlspecialchars($current['title']) ?> - Orbitz</title><link rel="stylesheet" href="assets/style.css?v=orbitz-all-icons-svg-2">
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
<body><div class="layout"><aside class="sidebar"><div class="side-brand"><img class="brand-logo small" src="logo.php" alt="Orbitz"
            onerror="this.outerHTML='<div class=&quot;brand-icon small&quot;>O</div>'"><div><strong>ORBITZ</strong><small>HOSTING PANEL</small></div></div>
<div class="nav-label">MENU UTAMA</div>
<a class="nav" href="index.php"><?= $navIcon('dashboard') ?><span>Dashboard</span></a>
<a class="nav" href="terminal.php"><?= $navIcon('terminal') ?><span>Terminal</span></a>
<a class="nav <?= $key==='domains'?'active':'' ?>" href="module.php?m=domains"><?= $navIcon('domain') ?><span>Domain</span></a>
<a class="nav <?= $key==='databases'?'active':'' ?>" href="module.php?m=databases"><?= $navIcon('database') ?><span>Database</span></a>


<a class="nav <?= in_array($key,['settings','cloudflare'],true)?'active':'' ?>" href="module.php?m=settings&tab=administrator"><?= $navIcon('settings') ?><span>Settings</span></a>
<?php if (in_array($key,['settings','cloudflare'],true)): ?>
<div class="settings-subnav">
<a class="<?= $key==='settings'?'active':'' ?>" href="module.php?m=settings&tab=administrator"><?= $navIcon('user') ?> Administrator</a>
<a class="<?= $key==='cloudflare'?'active':'' ?>" href="module.php?m=cloudflare"><?= $navIcon('cloud') ?> Cloudflare Tunnel</a>
</div>
<?php endif; ?>


<a class="nav <?= $key==='about'?'active':'' ?>" href="module.php?m=about"><?= $navIcon('about') ?><span>About</span></a>
<div class="side-bottom"><small>Logged in as</small><strong><?= htmlspecialchars($_SESSION['admin_user']??'Admin') ?></strong><form method="POST" action="logout.php"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"><button class="logout" type="submit">Keluar</button></form></div></aside>
<button type="button" class="mobile-nav-backdrop"
    id="mobileNavBackdrop" aria-label="Tutup menu"></button>

<main class="main"><header class="topbar">
<button type="button" class="mobile-menu-toggle" id="mobileMenuToggle"
    aria-label="Buka menu" aria-expanded="false">
    <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
      <path d="M4 6h16M4 12h16M4 18h16"/>
    </svg>
</button>
<div><h1><?= htmlspecialchars($current['title']) ?></h1><p><?= htmlspecialchars($current['description']) ?></p></div>
<div class="topbar-actions">
<button type="button" class="orbitz-theme-toggle" id="orbitzThemeToggle" aria-label="Ganti tema">
<span id="orbitzThemeIcon" class="orbitz-theme-icon" aria-hidden="true">
<svg class="theme-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.5 15.5A8.5 8.5 0 0 1 8.5 3.5 8.5 8.5 0 1 0 20.5 15.5Z"/></svg>
<svg class="theme-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.42 1.42m11.3 11.3 1.42 1.42M2 12h2m16 0h2M4.93 19.07l1.42-1.42m11.3-11.3 1.42-1.42"/></svg>
</span><span id="orbitzThemeText">Dark Mode</span></button>
<span class="status"><span class="server-status-dot" aria-hidden="true"></span>Server Online</span>
</div></header>
<?php if($flash!==''): ?><div data-orbitz-toast="<?= htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') ?>"></div><?php endif; ?>
<?php if($key==='domains'): ?>

<div class="db-stat-grid">
  <div class="db-stat">
    <span>Total Domain</span>
    <strong><?= count($domains) ?></strong>
  </div>
  <div class="db-stat">
    <span>Domain Aktif</span>
    <strong><?= count(array_filter($domains,fn($d)=>$d['status']==='active')) ?></strong>
  </div>
  <div class="db-stat">
    <span>SSL Aktif</span>
    <strong><?= count(array_filter($domains,fn($d)=>(int)$d['ssl_enabled']===1)) ?></strong>
  </div>
</div>

<section class="panel">
  <h2>Tambah Domain Baru</h2>
  <p>Tambahkan domain untuk membuat website hosting baru.</p>
  <form class="domain-create-form" method="POST" action="module.php?m=domains">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
    <div class="domain-create-field">
      <label for="domain">Nama domain</label>
      <input id="domain" name="domain" type="text" placeholder="contoh.com" maxlength="253" required>
    </div>
    <div class="domain-create-field">
      <label for="php_version">Versi PHP</label>
      <select id="php_version" name="php_version">
        <option value="8.3" selected>PHP 8.3 (Default)</option>
        <option value="7.4">PHP 7.4 (Legacy)</option>
      </select>
    </div>
    <button type="submit">＋ Tambah Domain</button>
  </form>
</section>

<section class="panel">
  <h2>Daftar Domain <span class="orbitz-badge ssl"><?= count($domains) ?> Domain</span></h2>
  <?php if(!$domains): ?>
    <p>Belum ada domain terdaftar. Tambahkan domain pertama untuk memulai.</p>
  <?php else: ?>
  <div style="overflow-x:auto">
    <table>
      <thead>
        <tr>
          <th>Domain</th>
          <th>Document Root</th>
          <th>PHP</th>
          <th>SSL Status</th>
          <th>Status</th>
          <th>Aksi</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach($domains as $d): ?>
        <tr>
          <td><span class="domain-name"><?= htmlspecialchars($d['domain']) ?></span></td>
          <td><span class="document-root"><?= htmlspecialchars($d['document_root']) ?></span></td>
          <td><?= htmlspecialchars($d['php_version']) ?></td>
          <td>
            <?php if((int)$d['ssl_enabled']): ?>
              <span class="orbitz-badge ssl">SSL Aktif</span>
            <?php else: ?>
              <span class="orbitz-badge inactive">Belum Aktif</span>
            <?php endif; ?>
          </td>
          <td>
            <?php if($d['status']==='active'): ?>
              <span class="orbitz-badge active">● Active</span>
            <?php else: ?>
              <span class="orbitz-badge inactive"><?= htmlspecialchars($d['status']) ?></span>
            <?php endif; ?>
          </td>
          <td>
            <div class="domain-actions">
              <?php if($d['status']==='active'): ?>
                <a class="domain-action-btn file"
                   href="filemanager.php?id=<?= (int)$d['id'] ?>">File Manager</a>
                <a class="domain-action-btn ssl"
                   href="module.php?m=ssl&id=<?= (int)$d['id'] ?>">SSL Certificate</a>
                <a class="domain-action-btn cron"
                   href="cron-manager.php?id=<?= (int)$d['id'] ?>">Cron Jobs</a>
              <?php endif; ?>

              <form method="POST" action="module.php?m=domains"
                data-orbitz-confirm="'Yakin ingin menghapus domain ini beserta seluruh file websitenya? Database terkait harus dihapus terlebih dahulu.'">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="delete_domain">
                <input type="hidden" name="domain_id" value="<?= (int)$d['id'] ?>">
                <input type="hidden" name="domain" value="<?= htmlspecialchars($d['domain'],ENT_QUOTES) ?>">
                <input type="hidden" name="confirm_domain" value="<?= htmlspecialchars($d['domain'],ENT_QUOTES) ?>">
                <button type="submit" class="domain-action-btn danger">Hapus</button>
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

<?php elseif($key==='databases'): ?>

<div class="db-stat-grid">
  <div class="db-stat">
    <span>Total Database</span>
    <strong><?= count($hostingDatabases) ?></strong>
  </div>
  <div class="db-stat">
    <span>Domain Aktif</span>
    <strong><?= count($availableDomains) ?></strong>
  </div>
  <div class="db-stat">
    <span>Database User</span>
    <strong><?= count($hostingDatabases) ?></strong>
  </div>
</div>

<?php if($dbCredentials): ?>
<section class="panel db-credentials">
  <h2>✓ Database berhasil diproses</h2>
  <p>Simpan kredensial ini sekarang. Password hanya ditampilkan sekali setelah dibuat atau direset.</p>
  <label>Nama Database</label>
  <input id="orbitz-db-name" value="<?= htmlspecialchars($dbCredentials['DATABASE']??'',ENT_QUOTES) ?>" readonly>
  <button type="button" class="secondary" onclick="copyOrbitz('orbitz-db-name')">Salin Database</button>

  <label>Username</label>
  <input id="orbitz-db-user" value="<?= htmlspecialchars($dbCredentials['USERNAME']??'',ENT_QUOTES) ?>" readonly>
  <button type="button" class="secondary" onclick="copyOrbitz('orbitz-db-user')">Salin Username</button>

  <label>Password</label>
  <input id="orbitz-db-pass" value="<?= htmlspecialchars($dbCredentials['PASSWORD']??'',ENT_QUOTES) ?>" readonly>
  <button type="button" class="secondary" onclick="copyOrbitz('orbitz-db-pass')">Salin Password</button>
</section>
<?php endif; ?>

<section class="panel">
  <h2>Buat Database Baru</h2>
  <p>Buat database terpisah untuk setiap kebutuhan website. Setiap database memiliki username dan password sendiri.</p>
  <form method="POST" action="module.php?m=databases" class="db-create-form">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
    <input type="hidden" name="action" value="create_database">

    <div class="db-create-grid">
      <div class="db-create-field">
        <label for="domain_id">Pilih domain pemilik</label>
        <select id="domain_id" name="domain_id" required>
          <option value="">-- Pilih domain --</option>
          <?php foreach($availableDomains as $d):
            $domainFirstLabel = explode('.', strtolower($d['domain']))[0];
            $dbPrefix = substr($domainFirstLabel, 0, 3);
          ?>
            <option
              value="<?= (int)$d['id'] ?>"
              data-prefix="<?= htmlspecialchars($dbPrefix, ENT_QUOTES) ?>"
            ><?= htmlspecialchars($d['domain']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="db-create-field">
        <label for="db_suffix">Nama database (suffix)</label>
        <input
          type="text"
          id="db_suffix"
          name="db_suffix"
          placeholder="contoh: nama_custom"
          pattern="[A-Za-z0-9_]{1,60}"
          maxlength="60"
          required
          autocomplete="off"
        >
      </div>

      <div class="db-create-field">
        <label for="db_name_preview">Preview database dan username</label>
        <input type="text" id="db_name_preview"
          value="Pilih domain dan isi suffix" readonly>
      </div>

      <div class="db-create-field db-create-submit">
        <label>Aksi</label>
        <button type="submit" <?= !$availableDomains?'disabled':'' ?>>
          <svg viewBox="0 0 24 24" width="17" height="17"
            fill="none" stroke="currentColor" stroke-width="1.8"
            stroke-linecap="round" stroke-linejoin="round"
            aria-hidden="true">
            <ellipse cx="12" cy="5" rx="8" ry="3"/>
            <path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/>
            <path d="M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>
            <path d="M12 9v6m-3-3h6"/>
          </svg>
          Buat Database
        </button>
      </div>
    </div>

    <p class="db-create-help">
      Gunakan huruf, angka, dan underscore. Maksimal 60 karakter.
    </p>

    <?php if(!$availableDomains): ?>
      <p>Belum ada domain aktif. Tambahkan domain terlebih dahulu.</p>
    <?php endif; ?>
  </form>
</section>

<script>
(function () {
    const domainSelect = document.getElementById('domain_id');
    const suffixInput = document.getElementById('db_suffix');
    const preview = document.getElementById('db_name_preview');

    if (!domainSelect || !suffixInput || !preview) return;

    function updatePreview() {
        const selected = domainSelect.options[domainSelect.selectedIndex];
        const prefix = selected ? (selected.dataset.prefix || '') : '';
        const suffix = suffixInput.value.trim().toLowerCase();

        if (!prefix || !suffix) {
            preview.value = 'Pilih domain dan isi suffix';
            return;
        }

        preview.value = prefix + '_' + suffix;
    }

    domainSelect.addEventListener('change', updatePreview);
    suffixInput.addEventListener('input', updatePreview);
})();
</script>

<section class="panel">
  <h2>Daftar Database <span class="orbitz-badge ssl"><?= count($hostingDatabases) ?> Database</span></h2>
  <?php if(!$hostingDatabases): ?>
    <p>Belum ada database hosting.</p>
  <?php else: ?>
  <div style="overflow-x:auto">
    <table>
      <thead>
        <tr><th>Database</th><th>Username</th><th>Domain</th><th>Dibuat</th><th>Aksi</th></tr>
      </thead>
      <tbody>
      <?php foreach($hostingDatabases as $db): ?>
        <tr>
          <td><span class="database-name"><?= htmlspecialchars($db['db_name']) ?></span></td>
          <td><?= htmlspecialchars($db['db_user']) ?></td>
          <td><?= htmlspecialchars($db['domain']??'Domain tidak tersedia') ?></td>
          <td><?= htmlspecialchars($db['created_at']) ?></td>
          <td style="white-space:nowrap">
            <form method="POST" action="phpmyadmin-sso.php" target="_blank" rel="noopener noreferrer" style="display:inline-block;margin-right:4px">
              <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
              <input type="hidden" name="db_name" value="<?= htmlspecialchars($db['db_name'],ENT_QUOTES) ?>">
              <button type="submit" class="secondary">phpMyAdmin</button>
            </form>
            <form method="POST" action="module.php?m=databases"
              data-orbitz-confirm="'Reset password database ini? Password lama tidak akan berlaku lagi.'">
              <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
              <input type="hidden" name="action" value="reset_password">
              <input type="hidden" name="db_name" value="<?= htmlspecialchars($db['db_name'],ENT_QUOTES) ?>">
              <button type="submit" class="secondary">Reset Password</button>
            </form>
            <button type="button" class="danger db-delete-trigger"
              data-db-name="<?= htmlspecialchars($db['db_name'], ENT_QUOTES, 'UTF-8') ?>">
              Hapus
            </button>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

<div class="db-modal-overlay" id="dbDeleteModal" aria-hidden="true">
  <div class="db-modal" role="dialog" aria-modal="true"
       aria-labelledby="dbDeleteTitle">
    <button type="button" class="db-modal-close" id="dbModalClose"
            aria-label="Tutup">&times;</button>

    <div class="db-modal-icon">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
           stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
        <path d="M12 3 2.8 20h18.4L12 3Z"/>
        <path d="M12 9v5"/>
        <path d="M12 17h.01"/>
      </svg>
    </div>

    <h2 id="dbDeleteTitle">Hapus Database?</h2>
    <p class="db-modal-description">
      Tindakan ini akan menghapus seluruh tabel, data, dan user database
      secara permanen. Tindakan ini tidak dapat dibatalkan.
    </p>

    <div class="db-modal-target">
      <span>Database yang akan dihapus</span>
      <strong id="dbModalName"></strong>
    </div>

    <form method="POST" action="module.php?m=databases"
          id="dbDeleteForm">
      <input type="hidden" name="csrf"
             value="<?= htmlspecialchars($_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="action" value="delete_database">
      <input type="hidden" name="db_name" id="dbModalDbName">

      <label for="dbModalConfirm">
        Ketik nama database untuk mengonfirmasi
      </label>
      <input type="text" id="dbModalConfirm" name="confirm_name"
             autocomplete="off" spellcheck="false"
             placeholder="Masukkan nama database" required>

      <div class="db-modal-actions">
        <button type="button" class="secondary" id="dbModalCancel">
          Batal
        </button>
        <button type="submit" class="danger" id="dbModalSubmit" disabled>
          Hapus Permanen
        </button>
      </div>
    </form>
  </div>
</div>

<script>
(function () {
  const modal = document.getElementById('dbDeleteModal');
  if (!modal) return;

  const nameLabel = document.getElementById('dbModalName');
  const dbInput = document.getElementById('dbModalDbName');
  const confirmInput = document.getElementById('dbModalConfirm');
  const submitButton = document.getElementById('dbModalSubmit');
  const closeButton = document.getElementById('dbModalClose');
  const cancelButton = document.getElementById('dbModalCancel');

  function closeModal() {
    modal.classList.remove('is-open');
    modal.setAttribute('aria-hidden', 'true');
    confirmInput.value = '';
    submitButton.disabled = true;
  }

  function openModal(dbName) {
    nameLabel.textContent = dbName;
    dbInput.value = dbName;
    confirmInput.value = '';
    submitButton.disabled = true;
    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
    setTimeout(() => confirmInput.focus(), 100);
  }

  document.querySelectorAll('.db-delete-trigger').forEach(button => {
    button.addEventListener('click', () => {
      openModal(button.dataset.dbName || '');
    });
  });

  confirmInput.addEventListener('input', () => {
    submitButton.disabled = confirmInput.value !== dbInput.value;
  });

  closeButton.addEventListener('click', closeModal);
  cancelButton.addEventListener('click', closeModal);

  modal.addEventListener('click', event => {
    if (event.target === modal) closeModal();
  });

  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && modal.classList.contains('is-open')) {
      closeModal();
    }
  });
})();
</script>

</section>

<?php elseif($key==='ssl'): ?>

<?php if (!$sslDomain): ?>
<section class="panel">
  <h2>Domain tidak ditemukan</h2>
  <p>Pilih SSL Certificate dari daftar Domain Management.</p>
  <a class="ssl-domain-link" href="module.php?m=domains">Kembali ke Domain Management</a>
</section>
<?php else: ?>

<section class="panel">
  <h2>SSL Certificate</h2>
  <p>Kelola sertifikat untuk domain berikut.</p>

  <div class="ssl-info-grid">
    <div class="db-stat">
      <span>Domain</span>
      <strong><?= htmlspecialchars($sslDomain['domain']) ?></strong>
    </div>
    <div class="db-stat">
      <span>Status SSL</span>
      <strong><?= !empty($sslStatus['active']) ? 'SSL Aktif' : 'Belum Aktif' ?></strong>
    </div>
    <?php if (!empty($sslStatus['active'])): ?>
    <div class="db-stat">
      <span>Jenis Sertifikat</span>
      <strong><?= htmlspecialchars($sslStatus['type'] ?? 'Custom SSL') ?></strong>
    </div>
    <div class="db-stat">
      <span>Subject</span>
      <strong><?= htmlspecialchars($sslStatus['subject'] ?? '-') ?></strong>
    </div>
    <div class="db-stat">
      <span>Issuer</span>
      <strong><?= htmlspecialchars($sslStatus['issuer'] ?? '-') ?></strong>
    </div>
    <div class="db-stat">
      <span>Berlaku Sampai</span>
      <strong><?= htmlspecialchars($sslStatus['not_after'] ?? '-') ?></strong>
    </div>
    <div class="db-stat">
      <span>Sisa Masa Berlaku</span>
      <strong><?= htmlspecialchars((string)($sslStatus['days_left'] ?? '-')) ?> hari</strong>
    </div>
    <?php elseif (!empty($sslStatus['error'])): ?>
    <div class="db-stat">
      <span>Informasi SSL</span>
      <strong><?= htmlspecialchars($sslStatus['error']) ?></strong>
    </div>
    <?php endif; ?>
  </div>
</section>

<section class="panel">
  <h2>Custom SSL</h2>
  <p>Tempel Cloudflare Origin Server Certificate dan Private Key. Sertifikat akan divalidasi sebelum dipasang.</p>

  <div class="ssl-warning">
    Cloudflare Origin Certificate hanya dipercaya ketika pengunjung melewati Cloudflare Proxy.
    Gunakan mode SSL/TLS Cloudflare <strong>Full (strict)</strong>.
  </div>

  <form method="POST"
        action="module.php?m=ssl&amp;id=<?= (int)$sslDomain['id'] ?>">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">

    <label for="ssl-certificate">Certificate PEM</label>
    <textarea id="ssl-certificate" name="certificate"
      rows="10" maxlength="200000" required spellcheck="false"
      autocomplete="off"
      placeholder="-----BEGIN CERTIFICATE-----&#10;Tempel isi certificate di sini&#10;-----END CERTIFICATE-----"></textarea>

    <label for="ssl-private-key">Private Key PEM</label>
    <textarea id="ssl-private-key" name="private_key"
      rows="10" maxlength="200000" required spellcheck="false"
      autocomplete="off"
      placeholder="-----BEGIN PRIVATE KEY-----&#10;Tempel private key di sini&#10;-----END PRIVATE KEY-----"></textarea>

    <p class="ssl-security-note">
      Private key hanya dikirim ke helper lokal dan disimpan dengan izin terbatas.
      Panel tidak menyimpannya di database atau session.
    </p>

    <div class="ssl-actions">
      <button type="submit" name="ssl_action" value="validate" class="secondary">
        Validasi SSL
      </button>
      <button type="submit" name="ssl_action" value="install"
        data-orbitz-confirm="'Pasang atau ganti Custom SSL untuk <?= htmlspecialchars($sslDomain['domain'], ENT_QUOTES) ?>?'">
        Pasang Custom SSL
      </button>
    </div>
  </form>
</section>

<?php endif; ?>

<?php elseif($key==='settings'): ?>
<section class="panel admin-settings">
    <h2>Administrator</h2>
    <p>Kelola username dan password login panel.</p>

    <section class="admin-security-card">
        <?php
        $panelPort = '8081';
        $nginxConfig = @file_get_contents('/etc/nginx/sites-available/orbitz-panel');
        if ($nginxConfig && preg_match('/^\s*listen\s+(\d+)\s*;/m', $nginxConfig, $portMatch)) {
            $panelPort = $portMatch[1];
        }
        $rawPanelHost = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_ADDR'] ?? 'IP-SERVER');
        // Ambil hostname saja; port aktif ditambahkan dari konfigurasi Nginx.
        $panelHost = parse_url('http://' . $rawPanelHost, PHP_URL_HOST);
        if (!is_string($panelHost) || !preg_match('/^[A-Za-z0-9.\-\[\]:]+$/', $panelHost)) {
            $panelHost = $_SERVER['SERVER_ADDR'] ?? 'IP-SERVER';
        }
        $panelScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        ?>

        <h2>Keamanan Akun Administrator</h2>
        <p>Ubah username dan password untuk login Orbitz Hosting Panel.</p>

        <div class="admin-form-section">
            <h3>Ubah Username</h3>

            <form method="POST" action="module.php?m=settings" class="admin-inline-form admin-four-col">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                <input type="hidden" name="security_action" value="change_username">

                <div class="admin-form-grid admin-form-grid-3">
                    <div class="admin-field">
                        <label>Username saat ini</label>
                        <input type="text" value="<?= htmlspecialchars($_SESSION['admin_user'] ?? '') ?>" disabled>
                    </div>

                    <div class="admin-field">
                        <label>Username baru</label>
                        <input type="text" name="new_username" minlength="3" maxlength="64"
                            pattern="[A-Za-z0-9_.-]+" autocomplete="username" required>
                    </div>

                    <div class="admin-field">
                        <label>Password saat ini</label>
                        <input type="password" name="current_password"
                            autocomplete="current-password" required>
                    </div>
                </div>

                <div class="admin-form-actions">
                    <button type="submit">Simpan Username</button>
                </div>
            </form>
        </div>

        <div class="admin-form-section">
            <h3>Ubah Password</h3>

            <form method="POST" action="module.php?m=settings" class="admin-inline-form admin-four-col">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                <input type="hidden" name="security_action" value="change_password">

                <div class="admin-form-grid admin-form-grid-3">
                    <div class="admin-field">
                        <label>Password saat ini</label>
                        <input type="password" name="current_password"
                            autocomplete="current-password" required>
                    </div>

                    <div class="admin-field">
                        <label>Password baru</label>
                        <input type="password" name="new_password" minlength="10"
                            autocomplete="new-password" required>
                    </div>

                    <div class="admin-field">
                        <label>Konfirmasi password baru</label>
                        <input type="password" name="confirm_password" minlength="10"
                            autocomplete="new-password" required>
                    </div>
                </div>

                <div class="admin-form-actions">
                    <button type="submit">Simpan Password</button>
                </div>
            </form>
        </div>

        <div class="admin-form-section">
            <h3>Pengaturan Port Panel</h3>
            <p>Ganti port akses Orbitz Hosting Panel. Setelah berhasil, gunakan alamat baru untuk login kembali.</p>

            <div class="admin-port-info">
                <span><strong>Port aktif:</strong> <?= htmlspecialchars($panelPort) ?></span>
                <span><strong>Alamat panel:</strong> <?= htmlspecialchars($panelScheme . '://' . $panelHost, ENT_QUOTES) ?>:<?= htmlspecialchars($panelPort, ENT_QUOTES) ?></span>
            </div>

            <form method="POST" action="module.php?m=settings&tab=administrator"
                class="admin-inline-form admin-port-form"
                data-orbitz-confirm="'Yakin ingin mengganti port panel? Akses browser akan menggunakan port baru.'">

                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                <input type="hidden" name="security_action" value="change_port">

                <div class="admin-form-grid admin-form-grid-2">
                    <div class="admin-field">
                        <label>Port baru</label>
                        <input type="number" name="new_port" min="1024" max="65535"
                            value="<?= htmlspecialchars($panelPort) ?>" required>
                    </div>

                    <div class="admin-field">
                        <label>Password administrator</label>
                        <input type="password" name="current_password"
                            autocomplete="current-password" required>
                    </div>
                </div>

                <div class="admin-form-actions">
                    <button type="submit">Simpan Port Panel</button>
                </div>
            </form>
        </div>
    </section>
</section>

<?php elseif ($key === 'about'): ?>
<section class="panel about-panel">
  <div style="display:flex;align-items:center;gap:20px;flex-wrap:wrap">
    <img src="logo.php" alt="Orbitz Network"
      style="width:100px;height:100px;object-fit:contain"
      onerror="this.style.display='none'">
    <div>
      <h2 style="margin:0 0 8px">Orbitz Hosting Panel</h2>
      <p style="margin:0;color:var(--oz-muted,#64748b)">
        Solusi Cerdas Internet Cepat Harga Bersahabat
      </p>
    </div>
  </div>
  <hr style="margin:24px 0;border:0;border-top:1px solid var(--oz-border,#e2e8f0)">
  <h3>Informasi Panel</h3>
  <div class="info-row"><span>Nama Panel</span><strong>Orbitz Hosting Panel</strong></div>
  <div class="info-row"><span>Pengembang</span><strong>DheIsMhaeil</strong></div>
  <div class="info-row"><span>Perusahaan</span><strong>PT Orbitz Digital Akses</strong></div>
  <div class="info-row"><span>Brand</span><strong>Orbitz Network</strong></div>
  <div class="info-row"><span>YouTube</span><strong><a href="https://youtube.com/dheismhaeil" target="_blank" rel="noopener noreferrer">youtube.com/dheismhaeil</a></strong></div>
  <div class="info-row"><span>Copyright</span><strong>© <?= date('Y') ?> PT Orbitz Digital Akses. All rights reserved.</strong></div>
</section>

<section class="panel">
  <style>
    .orbitz-donation-layout {
      display: grid;
      grid-template-columns: minmax(0, 1fr) minmax(240px, 340px);
      align-items: center;
      gap: 28px;
    }
    .orbitz-donation-copy h3 { margin-top: 0; }
    .orbitz-donation-copy p {
      color: var(--oz-muted, #64748b);
      line-height: 1.75;
      margin-bottom: 0;
    }
    .orbitz-donation-qr { text-align: center; }
    .orbitz-donation-qr img {
      display: block;
      width: 100%;
      max-width: 340px;
      height: auto;
      margin: 0 auto;
      border-radius: 12px;
      border: 1px solid var(--oz-border, #e2e8f0);
    }
    .orbitz-donation-qr p {
      color: var(--oz-muted, #64748b);
      font-size: 13px;
      line-height: 1.6;
      margin: 10px 0 0;
    }
    @media (max-width: 640px) {
      .orbitz-donation-layout { grid-template-columns: minmax(0, 1fr); gap: 18px; }
      .orbitz-donation-qr img { max-width: 300px; }
    }
  </style>
  <div class="orbitz-donation-layout">
    <div class="orbitz-donation-copy">
      <h3>Dukung Pengembangan Orbitz</h3>
      <p>
        Orbitz Hosting Panel adalah proyek open source. Donasi bersifat sukarela dan membantu
        pengembangan fitur, pemeliharaan, dokumentasi, serta pengujian proyek ini.
      </p>
    </div>
    <div class="orbitz-donation-qr">
      <?php if (is_file(__DIR__ . '/assets/qris-donasi.jpeg')): ?>
        <img src="assets/qris-donasi.jpeg" alt="QRIS Donasi Pengembangan Orbitz" loading="lazy">
        <p>Scan QRIS untuk mendukung pengembangan Orbitz. Terima kasih atas dukunganmu!</p>
      <?php else: ?>
        <p>QRIS donasi akan ditampilkan setelah aset donasi ditambahkan ke repository.</p>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php elseif ($key === 'cloudflare'): ?>

<?php
$cfConnected = $cloudflareStatus['active'] === 'active';
?>

<div class="db-stat-grid">
  <div class="db-stat">
    <span>Status Tunnel</span>
    <strong style="color:<?= $cfConnected ? '#16a34a' : '#dc2626' ?>">
      <?= $cfConnected ? 'Connected' : 'Disconnected' ?>
    </strong>
  </div>
  <div class="db-stat">
    <span>Service</span>
    <strong><?= htmlspecialchars($cloudflareStatus['active']) ?></strong>
  </div>
  <div class="db-stat">
    <span>Token</span>
    <strong><?= $cloudflareStatus['token'] === 'configured' ? 'Tersimpan' : 'Belum ada' ?></strong>
  </div>
</div>

<section class="panel">
  <h2>Cloudflare Tunnel</h2>
  <p>Hubungkan server Orbitz ke Cloudflare menggunakan token dari dashboard Cloudflare Zero Trust.</p>

  <div style="padding:14px;margin:18px 0;border:1px solid #dce3ef;border-radius:10px">
    <strong>Petunjuk konfigurasi</strong>
    <p style="margin:8px 0 0">
      Buat tunnel di Cloudflare Zero Trust, pilih Cloudflared, lalu salin token tunnel.
      Simpan token di bawah dan tekan Aktifkan Tunnel.
    </p>
  </div>

  <h3>Token Tunnel</h3>
  <form method="POST" action="module.php?m=cloudflare" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
    <input type="hidden" name="cloudflare_action" value="save_token">

    <label for="cf-token">Masukkan token Cloudflare</label>
    <input
      id="cf-token"
      type="password"
      name="tunnel_token"
      placeholder="Paste token Cloudflare di sini"
      autocomplete="new-password"
      spellcheck="false"
      required
    >
    <p style="font-size:13px;color:#64748b">
      Token tidak ditampilkan kembali setelah disimpan. Menyimpan token tidak otomatis mengaktifkan tunnel.
    </p>
    <button type="submit">Simpan Token</button>
  </form>
</section>

<section class="panel">
  <h2>Kontrol Tunnel</h2>
  <p>Service saat ini: <strong><?= htmlspecialchars($cloudflareStatus['enabled']) ?></strong></p>

  <div style="display:flex;flex-wrap:wrap;gap:10px;margin-top:16px">
    <form method="POST" action="module.php?m=cloudflare"
      data-orbitz-confirm="'Aktifkan Cloudflare Tunnel sekarang?'">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
      <input type="hidden" name="cloudflare_action" value="activate">
      <button type="submit" <?= $cloudflareStatus['token'] !== 'configured' ? 'disabled' : '' ?>>
        Aktifkan Tunnel
      </button>
    </form>

    <form method="POST" action="module.php?m=cloudflare"
      data-orbitz-confirm="'Restart Cloudflare Tunnel?'">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
      <input type="hidden" name="cloudflare_action" value="restart">
      <button type="submit" class="secondary" <?= !$cfConnected ? 'disabled' : '' ?>>
        Restart
      </button>
    </form>

    <form method="POST" action="module.php?m=cloudflare"
      data-orbitz-confirm="'Putuskan Cloudflare Tunnel? Token tetap disimpan.'">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
      <input type="hidden" name="cloudflare_action" value="disconnect">
      <button type="submit" class="secondary" <?= !$cfConnected ? 'disabled' : '' ?>>
        Putuskan Tunnel
      </button>
    </form>
  </div>
</section>

<section class="panel">
  <h2>Log Cloudflared</h2>
  <p>40 baris log terakhir dari service Cloudflare Tunnel.</p>
  <pre style="white-space:pre-wrap;overflow:auto;max-height:400px;background:#111827;color:#e5e7eb;padding:16px;border-radius:10px;font-size:12px"><?= htmlspecialchars($cloudflareLogs ?: 'Belum ada log Cloudflared.') ?></pre>
  <a href="module.php?m=cloudflare" class="secondary">Muat Ulang Status dan Log</a>
</section>

<?php else: ?>
<section class="panel"><h2><?= htmlspecialchars($current['title']) ?></h2><p>Modul ini sudah terhubung ke navigasi Orbitz Hosting Panel.</p><p>Fungsi pengelolaannya sedang dalam tahap pembangunan.</p></section>
<?php endif; ?>
</main></div>
<script>
function copyOrbitz(id) {
  const field = document.getElementById(id);
  if (!field) return;
  field.select();
  field.setSelectionRange(0, 99999);
  try {
    document.execCommand('copy');
    OrbitzToast.show('Berhasil disalin.', 'success');
  } catch (e) {
    OrbitzToast.show('Gagal menyalin. Silakan salin secara manual.', 'error');
  }
}
</script>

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
        if(themeIcon) themeIcon.className = 'orbitz-theme-icon ' + (theme === 'dark' ? 'is-dark' : 'is-light');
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
<script src="assets/orbitz-confirm.js"></script>
<script src="assets/orbitz-toast.js"></script>
</body></html>
