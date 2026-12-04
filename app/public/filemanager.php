<?php
session_name('ORBITZSESSID');
session_set_cookie_params([
    'lifetime'=>0,
    'path'=>'/',
    'secure'=>false,
    'httponly'=>true,
    'samesite'=>'Strict'
]);
session_start();

if (empty($_SESSION['admin_id'])) {
    header('Location: login.php');
    exit;
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function esc($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function stopPage($message, $code=400) {
    http_response_code($code);
    exit(esc($message));
}

$domainId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$domainId || $domainId < 1) {
    stopPage('ID website tidak valid.');
}

try {
    $cfg = require '/etc/orbitz-panel/config.php';
    $pdo = new PDO(
        'mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',
        $cfg['db_user'],
        $cfg['db_pass'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
         PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]
    );

    $stmt = $pdo->prepare(
        "SELECT id,domain,status FROM domains WHERE id=? LIMIT 1"
    );
    $stmt->execute([$domainId]);
    $website = $stmt->fetch();
} catch (Throwable $e) {
    stopPage('Tidak dapat membaca data website.', 500);
}

if (!$website || $website['status'] !== 'active') {
    stopPage('Website tidak ditemukan atau tidak aktif.', 404);
}

$domain = $website['domain'];

if (!preg_match('/^(?=.{1,253}$)[a-zA-Z0-9.-]+$/', $domain)) {
    stopPage('Nama domain tidak valid.', 400);
}

$base = '/home/orbitz/domains/'.$domain.'/public_html';
$realBase = realpath($base);

if (!$realBase || !is_dir($realBase) || is_link($base)
    || $realBase !== $base) {
    stopPage('Folder website tidak tersedia atau tidak aman.', 404);
}

function safeTarget($base, $relative) {
    if ($relative === '' || $relative === null) {
        return $base;
    }

    if (!is_string($relative)
        || str_contains($relative, "\0")
        || str_contains($relative, '\\')
        || str_starts_with($relative, '/')) {
        stopPage('Lokasi folder tidak valid.');
    }

    $parts = explode('/', $relative);
    $current = $base;

    foreach ($parts as $i => $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            stopPage('Lokasi folder tidak valid.');
        }

        $current .= '/' . $part;

        if (is_link($current)) {
            stopPage('Akses ke symbolic link tidak diizinkan.');
        }

        if (!file_exists($current)) {
            stopPage('Lokasi tidak ditemukan.', 404);
        }

        if ($i < count($parts) - 1 && !is_dir($current)) {
            stopPage('Lokasi bukan folder.', 404);
        }
    }

    $real = realpath($current);

    if ($real === false
        || ($real !== $base && !str_starts_with($real, $base . '/'))) {
        stopPage('Akses keluar dari folder website ditolak.', 403);
    }

    return $real;
}

$relative = $_GET['path'] ?? '';
if (!is_string($relative)) {
    stopPage('Lokasi folder tidak valid.');
}

$currentPath = safeTarget($base, $relative);

/* CODE EDITOR */
$editableExtensions = [
    'php', 'html', 'htm', 'css', 'js', 'txt',
    'json', 'xml', 'md', 'htaccess', 'ini', 'conf'
];

$isEditor = ($_GET['edit'] ?? '') === '1';
$editorContent = '';
$editorName = '';

if ($isEditor) {
    if (!is_file($currentPath) || is_link($currentPath)) {
        stopPage('File tidak ditemukan atau tidak valid.', 404);
    }

    $editorName = basename($currentPath);

    // Tentukan folder induk untuk tombol Kembali.
    $editorParentPath = dirname($relative);
    if ($editorParentPath === '.') {
        $editorParentPath = '';
    }

    $extension = strtolower(pathinfo($editorName, PATHINFO_EXTENSION));

    if (!in_array($extension, $editableExtensions, true)
        && $editorName !== '.htaccess') {
        stopPage('Jenis file ini tidak didukung editor.', 415);
    }

    if (filesize($currentPath) > 1024 * 1024) {
        stopPage('File terlalu besar. Maksimal ukuran editor adalah 1 MB.', 413);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST'
        && ($_POST['action'] ?? '') === 'save_file') {

        if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
            stopPage('Token keamanan tidak valid.', 403);
        }

        $newContent = $_POST['content'] ?? '';

        if (!is_string($newContent) || strlen($newContent) > 1024 * 1024) {
            stopPage('Isi file melebihi batas 1 MB.', 413);
        }

        clearstatcache(true, $currentPath);

        if (!is_file($currentPath) || is_link($currentPath)
            || filesize($currentPath) > 1024 * 1024) {
            stopPage('File berubah atau tidak aman untuk diedit.', 409);
        }

        $oldContent = file_get_contents($currentPath);

        if ($oldContent === false) {
            stopPage('Tidak dapat membaca isi file lama.', 500);
        }

        $backupDir = dirname($base) . '/.orbitz-file-backups';

        if (!is_dir($backupDir) && !@mkdir($backupDir, 0700)) {
            stopPage('Gagal membuat folder backup.', 500);
        }

        if (is_link($backupDir) || realpath($backupDir) !== $backupDir) {
            stopPage('Lokasi backup tidak aman.', 500);
        }

        @chmod($backupDir, 0700);

        $backupName = date('Ymd-His') . '-' .
            bin2hex(random_bytes(5)) . '-' .
            preg_replace('/[^A-Za-z0-9._-]/', '_', $editorName) . '.bak';

        $backupPath = $backupDir . '/' . $backupName;

        $backupHandle = @fopen($backupPath, 'x');

        if (!$backupHandle) {
            stopPage('Gagal membuat backup file.', 500);
        }

        $backupWritten = fwrite($backupHandle, $oldContent);
        fclose($backupHandle);

        if ($backupWritten !== strlen($oldContent)) {
            @unlink($backupPath);
            stopPage('Backup tidak berhasil disimpan lengkap.', 500);
        }

        @chmod($backupPath, 0600);

        $tempPath = dirname($currentPath) .
            '/.orbitz-edit-' . bin2hex(random_bytes(12));

        $tempHandle = @fopen($tempPath, 'x');

        if (!$tempHandle) {
            stopPage('Gagal membuat file sementara.', 500);
        }

        $written = fwrite($tempHandle, $newContent);
        fclose($tempHandle);

        if ($written !== strlen($newContent)) {
            @unlink($tempPath);
            stopPage('Gagal menulis isi file baru.', 500);
        }

        $mode = fileperms($currentPath) & 0777;
        @chmod($tempPath, $mode);

        if (!@rename($tempPath, $currentPath)) {
            @unlink($tempPath);
            stopPage('Gagal mengganti file. Backup lama tetap tersedia.', 500);
        }

        header('Location: filemanager.php?id=' . (int)$domainId .
            '&path=' . rawurlencode($relative) . '&edit=1&saved=1');
        exit;
    }

    $editorContent = file_get_contents($currentPath);

    if ($editorContent === false) {
        stopPage('Gagal membaca isi file.', 500);
    }
}

/* DOWNLOAD FILE */
if (($_GET['download'] ?? '') === '1') {
    if (!is_file($currentPath) || is_link($currentPath)) {
        stopPage('File tidak ditemukan atau tidak valid.', 404);
    }

    $filename = basename($currentPath);

    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($currentPath));
    header('Content-Disposition: attachment; filename="download"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');

    readfile($currentPath);
    exit;
}

if (!$isEditor && !is_dir($currentPath)) {
    stopPage('Lokasi bukan folder.', 404);
}


/* FILE OPERATIONS - confined to this website public_html */
function fmInsideBase($path, $base) {
    $real = realpath($path);
    return $real !== false &&
        ($real === $base || str_starts_with($real, $base . '/'));
}

function fmRemoveTree($path, $base) {
    if (is_link($path)) {
        return @unlink($path);
    }

    if (!fmInsideBase($path, $base)) {
        return false;
    }

    if (is_dir($path)) {
        foreach (scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            if (!fmRemoveTree($path . '/' . $entry, $base)) return false;
        }
        return @rmdir($path);
    }

    return @unlink($path);
}

function fmCopyTree($source, $target, $base) {
    if (is_link($source) || !fmInsideBase($source, $base)) {
        return false;
    }

    if (file_exists($target) || is_link($target)) {
        return false;
    }

    if (is_dir($source)) {
        if (!@mkdir($target, 0755)) return false;

        foreach (scandir($source) as $entry) {
            if ($entry === '.' || $entry === '..') continue;

            if (!fmCopyTree(
                $source . '/' . $entry,
                $target . '/' . $entry,
                $base
            )) {
                fmRemoveTree($target, $base);
                return false;
            }
        }
        return true;
    }

    return is_file($source) && @copy($source, $target);
}

function fmValidName($name) {
    return is_string($name)
        && $name !== ''
        && $name !== '.'
        && $name !== '..'
        && strlen($name) <= 255
        && !str_contains($name, '/')
        && !str_contains($name, '\\')
        && !preg_match('/[\x00-\x1F\x7F]/', $name);
}

require_once '/var/www/orbitz-panel/includes/zip-tools.php';

$actionMessage = '';

/* Ambil pesan sementara setelah redirect POST-Redirect-GET. */
if (isset($_SESSION['fm_flash_message'])
    && is_string($_SESSION['fm_flash_message'])) {
    $actionMessage = $_SESSION['fm_flash_message'];
    unset($_SESSION['fm_flash_message']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $actionMessage = 'Token keamanan tidak valid. Muat ulang halaman.';
    } else {
        $action = $_POST['action'] ?? '';

        /* BATCH OPERATIONS */
        if (in_array($action, [
            'batch_delete', 'batch_copy', 'batch_move', 'batch_compress'
        ], true)) {
            $names = $_POST['selected_items'] ?? [];
            $destination = $_POST['destination'] ?? '';
            $newName = $_POST['new_name'] ?? '';

            if (!is_array($names) || count($names) < 1 || count($names) > 100) {
                $actionMessage = 'Pilihan tidak valid. Maksimal 100 item.';
            } else {
                $names = array_values(array_unique($names));
                $valid = true;

                foreach ($names as $name) {
                    if (!fmValidName($name)) {
                        $valid = false;
                        break;
                    }
                    $source = $currentPath . '/' . $name;
                    if (!file_exists($source) || is_link($source)
                        || !fmInsideBase($source, $base)) {
                        $valid = false;
                        break;
                    }
                }

                if (!$valid) {
                    $actionMessage = 'Ada item tidak valid, hilang, atau berupa symlink. Tidak ada perubahan dilakukan.';
                } elseif ($action === 'batch_compress') {
                    if (!fmValidName($newName)
                        || strtolower(pathinfo($newName, PATHINFO_EXTENSION)) !== 'zip') {
                        $actionMessage = 'Nama ZIP tidak valid.';
                    } else {
                        $target = $currentPath . '/' . $newName;
                        if (file_exists($target) || is_link($target)) {
                            $actionMessage = 'Nama ZIP sudah digunakan.';
                        } elseif (fmCreateMultiZip($names, $currentPath, $target, $base)) {
                            $actionMessage = 'Berhasil mengarsipkan ' . count($names) . ' item ke ' . $newName;
                        } else {
                            $actionMessage = 'Gagal membuat ZIP. Periksa ukuran, permission, atau isi pilihan.';
                        }
                    }
                } elseif ($action === 'batch_delete') {
                    $success = 0;
                    foreach ($names as $name) {
                        if (fmRemoveTree($currentPath . '/' . $name, $base)) {
                            $success++;
                        }
                    }
                    $actionMessage = 'Berhasil menghapus ' . $success . ' dari ' . count($names) . ' item.';
                } elseif (in_array($action, ['batch_copy', 'batch_move'], true)) {
                    if (!is_string($destination)
                        || str_contains($destination, "\0")
                        || str_contains($destination, '\\')) {
                        $actionMessage = 'Folder tujuan tidak valid.';
                    } else {
                        try {
                            $destinationPath = safeTarget($base, $destination);
                            if (!is_dir($destinationPath)) {
                                $actionMessage = 'Folder tujuan tidak ditemukan.';
                            } else {
                                $success = 0;
                                foreach ($names as $name) {
                                    $source = $currentPath . '/' . $name;
                                    $target = $destinationPath . '/' . $name;

                                    if (file_exists($target) || is_link($target)) {
                                        continue;
                                    }

                                    if ($action === 'batch_copy') {
                                        if (fmCopyTree($source, $target, $base)) $success++;
                                    } else {
                                        $realDestination = realpath($destinationPath);
                                        $realSource = realpath($source);
                                        if ($realSource && $realDestination
                                            && str_starts_with($realDestination, $realSource . '/')) {
                                            continue;
                                        }
                                        if (@rename($source, $target)) $success++;
                                    }
                                }
                                $actionMessage = 'Berhasil memproses ' . $success . ' dari ' . count($names) . ' item. Item yang bentrok atau gagal dilewati.';
                            }
                        } catch (Throwable $e) {
                            $actionMessage = 'Folder tujuan tidak valid.';
                        }
                    }
                }
            }

        /* RENAME / DELETE / COPY / MOVE */
        } elseif (in_array($action, [
            'rename_item', 'delete_item', 'copy_item', 'move_item',
            'compress_item', 'extract_item'
        ], true)) {
            $itemName = $_POST['item_name'] ?? '';
            $newName = $_POST['new_name'] ?? '';
            $destination = $_POST['destination'] ?? '';

            if (!fmValidName($itemName)) {
                $actionMessage = 'Nama sumber tidak valid.';
            } else {
                $source = $currentPath . '/' . $itemName;

                if (!file_exists($source) || is_link($source)) {
                    $actionMessage = 'File atau folder tidak ditemukan atau berupa symlink.';
                } elseif (!fmInsideBase($source, $base)) {
                    $actionMessage = 'Akses di luar website ditolak.';
                } elseif ($action === 'compress_item') {
                    if (!fmValidName($newName) || strtolower(pathinfo($newName, PATHINFO_EXTENSION)) !== 'zip') {
                        $actionMessage = 'Nama arsip ZIP tidak valid.';
                    } else {
                        $target = $currentPath . '/' . $newName;
                        if (file_exists($target) || is_link($target)) {
                            $actionMessage = 'Nama arsip ZIP sudah digunakan.';
                        } elseif (fmCreateZip($source, $target, $base)) {
                            $actionMessage = 'Berhasil membuat arsip: ' . $newName;
                        } else {
                            $actionMessage = 'Gagal membuat ZIP. Periksa ukuran file, permission, atau symlink.';
                        }
                    }
                } elseif ($action === 'extract_item') {
                    if (is_dir($source) || strtolower(pathinfo($itemName, PATHINFO_EXTENSION)) !== 'zip'
                        || !fmValidName($newName)) {
                        $actionMessage = 'File ZIP atau nama folder ekstraksi tidak valid.';
                    } else {
                        $target = $currentPath . '/' . $newName;
                        if (file_exists($target) || is_link($target)) {
                            $actionMessage = 'Folder tujuan sudah ada. Gunakan nama lain.';
                        } elseif (fmExtractZip($source, $target, $base)) {
                            $actionMessage = 'Berhasil mengekstrak ke folder: ' . $newName;
                        } else {
                            $actionMessage = 'Ekstraksi gagal. Arsip tidak valid, terlalu besar, atau mengandung path berbahaya.';
                        }
                    }
                } elseif ($action === 'delete_item') {
                    if (fmRemoveTree($source, $base)) {
                        $actionMessage = 'Berhasil menghapus: ' . $itemName;
                    } else {
                        $actionMessage = 'Gagal menghapus. Periksa permission folder.';
                    }
                } elseif ($action === 'rename_item' || $action === 'copy_item') {
                    if (!fmValidName($newName)) {
                        $actionMessage = 'Nama tujuan tidak valid.';
                    } else {
                        $target = $currentPath . '/' . $newName;

                        if (file_exists($target) || is_link($target)) {
                            $actionMessage = 'Nama tujuan sudah digunakan.';
                        } elseif ($action === 'rename_item') {
                            if (@rename($source, $target)) {
                                $actionMessage = 'Berhasil mengganti nama menjadi: ' . $newName;
                            } else {
                                $actionMessage = 'Gagal mengganti nama.';
                            }
                        } elseif (fmCopyTree($source, $target, $base)) {
                            $actionMessage = 'Berhasil menyalin menjadi: ' . $newName;
                        } else {
                            $actionMessage = 'Gagal menyalin. Symlink tidak diizinkan.';
                        }
                    }
                } elseif ($action === 'move_item') {
                    if (!is_string($destination)
                        || str_contains($destination, "\0")
                        || str_contains($destination, '\\')) {
                        $actionMessage = 'Folder tujuan tidak valid.';
                    } else {
                        try {
                            $destinationPath = safeTarget($base, $destination);

                            if (!is_dir($destinationPath)) {
                                $actionMessage = 'Folder tujuan tidak ditemukan.';
                            } else {
                                $target = $destinationPath . '/' . $itemName;

                                if (file_exists($target) || is_link($target)) {
                                    $actionMessage = 'File dengan nama tersebut sudah ada di folder tujuan.';
                                } elseif (@rename($source, $target)) {
                                    $actionMessage = 'Berhasil memindahkan: ' . $itemName;
                                } else {
                                    $actionMessage = 'Gagal memindahkan file atau folder.';
                                }
                            }
                        } catch (Throwable $e) {
                            $actionMessage = 'Folder tujuan tidak valid.';
                        }
                    }
                }
            }

        /* MULTIPLE FILE UPLOAD */
        } elseif ($action === 'upload_files') {
            $upload = $_FILES['files'] ?? null;

            if (!$upload || !isset($upload['name']) || !is_array($upload['name'])) {
                $actionMessage = 'Pilih file yang akan diupload.';
            } elseif (count($upload['name']) > 10) {
                $actionMessage = 'Maksimal 10 file dalam satu upload.';
            } else {
                $success = 0;
                $errors = [];

                foreach ($upload['name'] as $i => $originalName) {
                    $error = $upload['error'][$i] ?? UPLOAD_ERR_NO_FILE;

                    if ($error === UPLOAD_ERR_NO_FILE) {
                        continue;
                    }

                    if ($error !== UPLOAD_ERR_OK) {
                        $errors[] = $originalName . ': upload gagal (kode ' . $error . ').';
                        continue;
                    }

                    $name = (string)$originalName;

                    if ($name === '' || $name === '.' || $name === '..'
                        || strlen($name) > 255
                        || str_contains($name, '/') || str_contains($name, '\\')
                        || preg_match('/[\x00-\x1F\x7F]/', $name)) {
                        $errors[] = 'Nama file tidak valid.';
                        continue;
                    }

                    if (($upload['size'][$i] ?? 0) > 30 * 1024 * 1024) {
                        $errors[] = $name . ': ukuran melebihi 30 MB.';
                        continue;
                    }

                    $target = $currentPath . '/' . $name;

                    if (file_exists($target) || is_link($target)) {
                        $errors[] = $name . ': file sudah ada, tidak ditimpa.';
                        continue;
                    }

                    $tmp = $currentPath . '/.orbitz-upload-' . bin2hex(random_bytes(12));

                    if (!move_uploaded_file($upload['tmp_name'][$i], $tmp)) {
                        $errors[] = $name . ': gagal memindahkan file upload.';
                        continue;
                    }

                    /* Hard link membuat file tujuan tanpa menimpa file lama. */
                    if (@link($tmp, $target)) {
                        @chmod($target, 0644);
                        $success++;
                    } else {
                        $errors[] = $name . ': gagal menyimpan file.';
                    }

                    @unlink($tmp);
                }

                $actionMessage = $success . ' file berhasil diupload.';
                if ($errors) {
                    $actionMessage .= ' Perhatian: ' . implode(' ', $errors);
                }
            }
        } else {
            $name = trim($_POST['name'] ?? '');

            if (!is_string($name) || $name === '' || $name === '.' || $name === '..'
                || strlen($name) > 255
                || str_contains($name, '/') || str_contains($name, '\\')
                || preg_match('/[\x00-\x1F\x7F]/', $name)) {
                $actionMessage = 'Nama file atau folder tidak valid.';
            } else {
                $target = $currentPath . '/' . $name;

                if (file_exists($target) || is_link($target)) {
                    $actionMessage = 'Nama tersebut sudah digunakan.';
                } elseif ($action === 'create_folder') {
                    if (@mkdir($target, 0755)) {
                        $actionMessage = 'Folder berhasil dibuat: ' . $name;
                    } else {
                        $actionMessage = 'Gagal membuat folder. Periksa permission.';
                    }
                } elseif ($action === 'create_file') {
                    $handle = @fopen($target, 'x');

                    if ($handle !== false) {
                        fclose($handle);
                        $actionMessage = 'File berhasil dibuat: ' . $name;
                    } else {
                        $actionMessage = 'Gagal membuat file. Periksa permission.';
                    }
                } else {
                    $actionMessage = 'Aksi tidak dikenal.';
                }
            }
        }
    }

    /*
     * POST-Redirect-GET:
     * Simpan pesan operasi, lalu redirect ke URL folder yang sama.
     * Refresh berikutnya tidak akan mengulang aksi POST.
     */
    $_SESSION['fm_flash_message'] = $actionMessage;

    $redirectUrl = 'filemanager.php?id=' . (int)$domainId;

    if ($relative !== '') {
        $redirectUrl .= '&path=' . rawurlencode($relative);
    }

    header('Location: ' . $redirectUrl, true, 303);
    exit;
}

$items = [];
foreach (scandir($currentPath) as $name) {
    if ($name === '.' || $name === '..') {
        continue;
    }

    $full = $currentPath.'/'.$name;
    $link = is_link($full);
    $dir = !$link && is_dir($full);

    $items[] = [
        'name'=>$name,
        'directory'=>$dir,
        'link'=>$link,
        'size'=>($link || $dir) ? 0 : (filesize($full) ?: 0),
        'modified'=>date('Y-m-d H:i', filemtime($full) ?: time())
    ];
}

usort($items, function($a, $b) {
    if ($a['directory'] !== $b['directory']) {
        return $b['directory'] <=> $a['directory'];
    }
    return strcasecmp($a['name'], $b['name']);
});

$parts = $relative === '' ? [] : explode('/', $relative);
$parentPath = implode('/', array_slice($parts, 0, -1));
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
<title>File Manager - <?= esc($domain) ?></title>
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
        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><path d="M12 8h.01"/></svg>
        <span>About</span>
    </a>

    <div class="side-bottom">
        <small>Logged in as</small>
        <strong><?= esc($_SESSION['admin_user'] ?? 'Admin') ?></strong>
        <form method="POST" action="logout.php">
            <input type="hidden" name="csrf" value="<?= esc($_SESSION['csrf']) ?>">
            <button class="logout" type="submit">Keluar</button>
        </form>
    </div>
</aside>

<main class="main">
<header class="topbar">
    <div>
        <h1>File Manager</h1>
        <p><?= esc($domain) ?></p>
    </div>
    <div class="topbar-actions">
        <button type="button" class="orbitz-theme-toggle"
            id="orbitzThemeToggle" aria-label="Ganti tema">
            <span id="orbitzThemeIcon">☾</span>
            <span id="orbitzThemeText">Dark Mode</span>
        </button>
        <span class="status">● Website Aktif</span>
    </div>
</header>


<?php if($isEditor): ?>

<section class="fm-editor">
    <div class="fm-editor-head">
        <div>
            <h2>Edit File: <?= esc($editorName) ?></h2>
            <p>Backup otomatis dibuat sebelum perubahan disimpan.</p>
        </div>
        <a class="fm-tool" href="filemanager.php?id=<?= (int)$domainId ?>&path=<?= urlencode($editorParentPath) ?>">← Kembali</a>
    </div>

    <?php if(($_GET['saved'] ?? '') === '1'): ?>
        <div class="fm-message">✓ File berhasil disimpan dan backup telah dibuat.</div>
    <?php endif; ?>

    <form method="POST">
        <input type="hidden" name="csrf" value="<?= esc($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="save_file">
        <textarea class="fm-code" name="content" spellcheck="false" required><?= esc($editorContent) ?></textarea>
        <div class="fm-editor-actions">
            <button class="fm-primary" type="submit"
                data-orbitz-confirm="'Simpan perubahan file ini? Backup otomatis akan dibuat.'">
                ✓ Simpan Perubahan
            </button>
            <a class="fm-tool" href="filemanager.php?id=<?= (int)$domainId ?>&path=<?= urlencode($relative) ?>">Batal</a>
        </div>
    </form>
</section>

<?php else: ?>

<div class="fm-workspace">

    <div class="fm-toolbar">
        <button class="fm-primary" type="button" onclick="document.getElementById('fm-upload-input').click()">
            <svg class="fm-action-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V4"/><path d="m7 9 5-5 5 5"/><path d="M4 16v4h16v-4"/></svg>
            Upload
        </button>
        <button class="fm-tool" type="button" onclick="fmCreate('create_file')">
            <svg class="fm-action-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V10Z"/><path d="M13 3v7h7"/><path d="M12 13v6"/><path d="M9 16h6"/></svg>
            New File
        </button>
        <button class="fm-tool" type="button" onclick="fmCreate('create_folder')">
            <svg class="fm-action-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z"/><path d="M12 10v6"/><path d="M9 13h6"/></svg>
            New Folder
        </button>

        <span class="fm-toolbar-spacer"></span>

        <a class="fm-tool fm-nav-action" href="filemanager.php?id=<?= (int)$domainId ?>">
            <svg class="fm-action-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 10 9-7 9 7"/><path d="M5 9v11h14V9"/><path d="M9 20v-7h6v7"/></svg>
            Home
        </a>
        <a class="fm-tool fm-nav-action" href="module.php?m=domains">
            <svg class="fm-action-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
            Kembali ke Domain
        </a>
    </div>

    <form id="fm-upload-form" method="POST" enctype="multipart/form-data" style="display:none">
        <input type="hidden" name="csrf" value="<?= esc($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="upload_files">
        <input id="fm-upload-input" type="file" name="files[]" multiple
               onchange="if(this.files.length) document.getElementById('fm-upload-form').submit()">
    </form>

    <form id="fm-create-form" method="POST" style="display:none">
        <input type="hidden" name="csrf" value="<?= esc($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" id="fm-create-action">
        <input type="hidden" name="name" id="fm-create-name">
    </form>

    <?php if($actionMessage !== ''): ?>
        <div data-orbitz-toast="<?= esc($actionMessage) ?>"></div>
    <?php endif; ?>

    <div class="fm-location">
        <div>
            <span class="fm-location-label">CURRENT PATH</span>
            <div class="fm-path"><?= esc($currentPath) ?></div>
        </div>
        <div class="fm-breadcrumb">
            <?php $crumb=''; foreach($parts as $part): ?>
                <?php $crumb .= ($crumb===''?'':'/').$part; ?>
                <span>›</span>
                <a href="filemanager.php?id=<?= (int)$domainId ?>&path=<?= urlencode($crumb) ?>"><?= esc($part) ?></a>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="fm-content">

        <aside class="fm-folder-sidebar">
            <div class="fm-folder-heading">NAVIGASI FOLDER</div>
            <a class="fm-folder-link <?= $relative===''?'selected':'' ?>"
               href="filemanager.php?id=<?= (int)$domainId ?>">
                📁 <?= esc($domain) ?>
            </a>

            <?php if($relative !== ''): ?>
                <a class="fm-folder-link"
                   href="filemanager.php?id=<?= (int)$domainId ?>&path=<?= urlencode($parentPath) ?>">
                    ↩ Kembali ke folder atas
                </a>
                <div class="fm-current-folder">
                    <span>Lokasi sekarang</span>
                    <strong>📂 <?= esc(end($parts)) ?></strong>
                </div>
            <?php endif; ?>

            <div class="fm-sidebar-note">
                File Manager hanya dapat mengakses folder public_html website ini.
            </div>
        </aside>

        <section class="fm-file-area">
            <div class="fm-file-heading">
                <div>
                    <h2>Isi Folder</h2>
                    <span><?= count($items) ?> item</span>
                </div>
                <a class="fm-tool" href="filemanager.php?id=<?= (int)$domainId ?>&path=<?= urlencode($relative) ?>">↻ Refresh</a>
            </div>

            <div class="fm-selection-bar">
                <label>
                    <input type="checkbox" id="fm-select-all-bottom">
                    Pilih semua
                </label>
                <span id="fm-selected-count">0 item dipilih</span>
            </div>

            <div id="fm-batch-toolbar" class="fm-batch-toolbar" hidden>
                <strong id="fm-batch-count">0 item dipilih</strong>
                <button type="button" data-batch="compress">📦 Compress ZIP</button>
                <button type="button" data-batch="copy">📄 Copy</button>
                <button type="button" data-batch="move">↪ Move</button>
                <button type="button" data-batch="delete" class="fm-danger-action">🗑 Delete</button>
            </div>

            <div class="fm-table-wrap">
                <table class="fm-table">
                    <thead>
                        <tr>
                            <th class="fm-check-column">
                                <input type="checkbox" id="fm-select-all" title="Pilih semua">
                            </th>
                            <th>Nama File</th>
                            <th>Ukuran</th>
                            <th>Terakhir Diubah</th>
                            <th>Jenis</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if($relative !== ''): ?>
                        <tr>
                            <td colspan="4">
                                <a href="filemanager.php?id=<?= (int)$domainId ?>&path=<?= urlencode($parentPath) ?>">↩ ..</a>
                            </td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach($items as $item): ?>
                        <?php
                            $itemPath = trim($relative.'/'.$item['name'], '/');
                            $fileExt = strtolower(pathinfo($item['name'], PATHINFO_EXTENSION));
                            $canEdit = in_array($fileExt, $editableExtensions, true)
                                || $item['name'] === '.htaccess';
                            $icon = $item['directory'] ? '📁' :
                                ($item['link'] ? '🔗' :
                                (in_array($fileExt, ['jpg','jpeg','png','gif','webp','svg'], true) ? '🖼️' :
                                (in_array($fileExt, ['zip','tar','gz'], true) ? '📦' :
                                (in_array($fileExt, ['php','html','htm','css','js'], true) ? '📄' : '📃'))));
                        ?>
                        <tr class="fm-file-row"
                            data-name="<?= esc($item['name']) ?>"
                            data-type="<?= $item['directory']?'folder':'file' ?>"
                            data-link="<?= $item['link']?'1':'0' ?>"
                            data-edit="<?= (!$item['directory'] && !$item['link'] && $canEdit && $item['size'] <= 1048576)?'1':'0' ?>"
                            data-open-url="<?= $item['directory'] ? 'filemanager.php?id='.(int)$domainId.'&path='.rawurlencode($itemPath) : '' ?>"
                            data-download-url="<?= (!$item['directory'] && !$item['link']) ? 'filemanager.php?id='.(int)$domainId.'&path='.rawurlencode($itemPath).'&download=1' : '' ?>"
                            data-edit-url="<?= (!$item['directory'] && !$item['link'] && $canEdit && $item['size'] <= 1048576) ? 'filemanager.php?id='.(int)$domainId.'&path='.rawurlencode($itemPath).'&edit=1' : '' ?>">
                            <td class="fm-check-column">
                                <input type="checkbox" class="fm-select-item"
                                    value="<?= esc($item['name']) ?>"
                                    aria-label="Pilih <?= esc($item['name']) ?>"
                                    <?= $item['link'] ? 'disabled' : '' ?>>
                            </td>
                            <td>
                                <span class="fm-file-icon"><?= $icon ?></span>
                                <?php if($item['directory']): ?>
                                    <a class="fm-name" href="filemanager.php?id=<?= (int)$domainId ?>&path=<?= urlencode($itemPath) ?>">
                                        <?= esc($item['name']) ?>
                                    </a>
                                <?php elseif(!$item['link']): ?>
                                    <span class="fm-name">
                                        <?= esc($item['name']) ?>
                                    </span>
                                    <?php if($canEdit && $item['size'] <= 1048576): ?>
                                        <a class="fm-inline-edit" href="filemanager.php?id=<?= (int)$domainId ?>&path=<?= urlencode($itemPath) ?>&edit=1">Edit</a>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <?= esc($item['name']) ?>
                                <?php endif; ?>
                            </td>
                            <td><?= $item['directory'] || $item['link'] ? '—' : number_format($item['size']).' B' ?></td>
                            <td><?= esc($item['modified']) ?></td>
                            <td><?= $item['link'] ? 'Symlink' : ($item['directory'] ? 'Folder' : strtoupper($fileExt ?: 'File')) ?></td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if(!$items): ?>
                        <tr><td colspan="5" class="fm-empty">Folder ini masih kosong.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div id="fm-context-menu" class="fm-context-menu">
                <button type="button" data-action="open">📂 Buka</button>
                <button type="button" data-action="download">↓ Download</button>
                <button type="button" data-action="edit">✎ Edit</button>
                <div class="fm-context-separator"></div>
                <button type="button" data-action="rename">✏️ Rename</button>
                <button type="button" data-action="copy">📑 Copy</button>
                <button type="button" data-action="move">↗ Move</button>
                <button type="button" data-action="delete" class="fm-danger-action">🗑 Delete</button>
                <div class="fm-context-separator"></div>
                <button type="button" data-action="compress">📦 Compress ZIP</button>
                <button type="button" data-action="extract">🗜 Extract ZIP</button>
                <div class="fm-context-separator"></div>
                <div class="fm-context-info" id="fm-context-info">Pilih file atau folder</div>
            </div>

            <form id="fm-item-form" method="POST" style="display:none">
                <input type="hidden" name="csrf" value="<?= esc($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" id="fm-item-action">
                <input type="hidden" name="item_name" id="fm-item-name">
                <input type="hidden" name="new_name" id="fm-item-new-name">
                <input type="hidden" name="destination" id="fm-item-destination">
            </form>

            <form id="fm-batch-form" method="POST" style="display:none">
                <input type="hidden" name="csrf" value="<?= esc($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" id="fm-batch-action">
                <input type="hidden" name="new_name" id="fm-batch-new-name">
                <input type="hidden" name="destination" id="fm-batch-destination">
                <div id="fm-batch-selected-inputs"></div>
            </form>
        </section>
    </div>
</div>

<script>
function fmCreate(action) {
    const label = action === 'create_folder' ? 'Nama folder baru:' : 'Nama file baru:';
    const name = prompt(label);
    if (name === null || name.trim() === '') return;

    document.getElementById('fm-create-action').value = action;
    document.getElementById('fm-create-name').value = name.trim();
    document.getElementById('fm-create-form').submit();
}

(() => {
    const rows = [...document.querySelectorAll('.fm-file-row')];
    const menu = document.getElementById('fm-context-menu');
    const checks = [...document.querySelectorAll('.fm-select-item')];
    const selectAll = [
        document.getElementById('fm-select-all'),
        document.getElementById('fm-select-all-bottom')
    ];
    const selectedCount = document.getElementById('fm-selected-count');
    let selected = null;
    let lastChecked = null;

    function selectedRows() {
        return rows.filter(row => {
            const cb = row.querySelector('.fm-select-item');
            return cb && cb.checked;
        });
    }

    function updateMultiSelect() {
        const chosen = selectedRows();
        selectedCount.textContent = chosen.length + ' item dipilih';

        const toolbar = document.getElementById('fm-batch-toolbar');
        const batchCount = document.getElementById('fm-batch-count');
        toolbar.hidden = chosen.length === 0;
        batchCount.textContent = chosen.length + ' item dipilih';

        const all = checks.length > 0 &&
            checks.every(cb => cb.checked || cb.disabled);

        selectAll.forEach(cb => {
            cb.checked = all;
            cb.indeterminate = chosen.length > 0 && !all;
        });

        rows.forEach(row => {
            const cb = row.querySelector('.fm-select-item');
            row.classList.toggle('selected', !!cb && cb.checked);
        });
    }

    function setAll(checked) {
        checks.forEach(cb => {
            if (!cb.disabled) cb.checked = checked;
        });
        updateMultiSelect();
    }

    selectAll.forEach(cb => {
        cb.addEventListener('change', () => setAll(cb.checked));
    });

    checks.forEach((cb, index) => {
        cb.addEventListener('click', event => {
            if (event.shiftKey && lastChecked !== null) {
                const start = Math.min(lastChecked, index);
                const end = Math.max(lastChecked, index);
                for (let i = start; i <= end; i++) {
                    if (!checks[i].disabled) checks[i].checked = cb.checked;
                }
            }
            lastChecked = index;
            updateMultiSelect();
        });
    });

    function hideMenu() {
        menu.style.display = 'none';
    }

    function selectRow(row) {
        selected = row;
        const cb = row.querySelector('.fm-select-item');
        if (cb && !cb.disabled) cb.checked = true;
        updateMultiSelect();
    }

    function showMenu(row, x, y) {
        selectRow(row);

        const isFolder = row.dataset.type === 'folder';
        const isLink = row.dataset.link === '1';

        menu.querySelector('[data-action="open"]').style.display =
            isFolder ? 'flex' : 'none';

        menu.querySelector('[data-action="download"]').style.display =
            (!isFolder && !isLink) ? 'flex' : 'none';

        menu.querySelector('[data-action="edit"]').style.display =
            row.dataset.edit === '1' ? 'flex' : 'none';

        ['rename', 'copy', 'move', 'delete', 'compress'].forEach(action => {
            menu.querySelector('[data-action="' + action + '"]').style.display =
                isLink ? 'none' : 'flex';
        });

        const isZip = !isFolder && !isLink &&
            row.dataset.name.toLowerCase().endsWith('.zip');

        menu.querySelector('[data-action="extract"]').style.display =
            isZip ? 'flex' : 'none';

        document.getElementById('fm-context-info').textContent =
            row.dataset.name;

        menu.style.display = 'block';

        const width = menu.offsetWidth;
        const height = menu.offsetHeight;

        menu.style.left = Math.max(8, Math.min(x, window.innerWidth - width - 8)) + 'px';
        menu.style.top = Math.max(8, Math.min(y, window.innerHeight - height - 8)) + 'px';
    }

    rows.forEach(row => {
        row.addEventListener('click', event => {
            // Klik checkbox ditangani oleh event checkbox sendiri.
            if (event.target.closest('input.fm-select-item')) return;
            if (event.target.closest('a')) return;

            if (event.ctrlKey || event.metaKey) {
                const cb = row.querySelector('.fm-select-item');
                if (cb && !cb.disabled) cb.checked = !cb.checked;
                lastChecked = rows.indexOf(row);
                updateMultiSelect();
            } else if (event.shiftKey) {
                const index = rows.indexOf(row);
                const start = lastChecked === null ? index : Math.min(lastChecked, index);
                const end = lastChecked === null ? index : Math.max(lastChecked, index);
                for (let i = start; i <= end; i++) {
                    const cb = rows[i].querySelector('.fm-select-item');
                    if (cb && !cb.disabled) cb.checked = true;
                }
                lastChecked = index;
                updateMultiSelect();
            } else {
                checks.forEach(cb => cb.checked = false);
                selectRow(row);
                lastChecked = rows.indexOf(row);
            }
            hideMenu();
        });

        row.addEventListener('contextmenu', event => {
            event.preventDefault();
            showMenu(row, event.clientX, event.clientY);
        });

        row.addEventListener('dblclick', event => {
            if (event.target.closest('a')) return;

            if (row.dataset.type === 'folder' && row.dataset.openUrl) {
                window.location.href = row.dataset.openUrl;
            }
        });
    });

    const batchToolbar = document.getElementById('fm-batch-toolbar');

    batchToolbar.addEventListener('click', async event => {
        const button = event.target.closest('button[data-batch]');
        if (!button) return;

        const chosen = selectedRows();
        if (chosen.length === 0) return;

        const action = button.dataset.batch;
        const names = chosen.map(row => row.dataset.name);
        const form = document.getElementById('fm-batch-form');

        let newName = '';
        let destination = '';

        if (action === 'compress') {
            newName = prompt('Nama file ZIP:', 'selected-items.zip');
            if (newName === null || newName.trim() === '') return;
        }

        if (action === 'copy' || action === 'move') {
            destination = prompt(
                'Folder tujuan relatif terhadap public_html.\nKosongkan untuk folder utama.',
                ''
            );
            if (destination === null) return;
        }

        if (action === 'delete') {
            if (!(await OrbitzConfirm.ask(
                'Yakin ingin menghapus ' + names.length +
                ' item beserta seluruh isi folder yang dipilih? Tindakan ini tidak dapat dibatalkan.',
                'Konfirmasi Hapus'
            ))) return;
        }

        document.getElementById('fm-batch-action').value = 'batch_' + action;
        document.getElementById('fm-batch-new-name').value = newName.trim();
        document.getElementById('fm-batch-destination').value = destination.trim();

        const inputs = document.getElementById('fm-batch-selected-inputs');
        inputs.replaceChildren();

        names.forEach(name => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'selected_items[]';
            input.value = name;
            inputs.appendChild(input);
        });

        form.submit();
    });

    menu.addEventListener('click', async event => {
        const button = event.target.closest('button[data-action]');
        if (!button || !selected) return;

        const action = button.dataset.action;

        if (action === 'open' && selected.dataset.openUrl) {
            window.location.href = selected.dataset.openUrl;
        } else if (action === 'download' && selected.dataset.downloadUrl) {
            window.location.href = selected.dataset.downloadUrl;
        } else if (action === 'edit' && selected.dataset.editUrl) {
            window.location.href = selected.dataset.editUrl;
        } else if (['rename', 'copy', 'move', 'delete', 'compress', 'extract'].includes(action)) {
            const name = selected.dataset.name;
            const form = document.getElementById('fm-item-form');

            let newName = '';
            let destination = '';

            if (action === 'rename') {
                newName = prompt('Nama baru:', name);
                if (newName === null || newName.trim() === '') return;
                if (newName.trim() === name) return;
            }

            if (action === 'copy') {
                newName = prompt('Salin dengan nama:', name + '-copy');
                if (newName === null || newName.trim() === '') return;
            }

            if (action === 'move') {
                destination = prompt(
                    'Folder tujuan relatif terhadap public_html.\nKosongkan untuk folder utama.',
                    ''
                );
                if (destination === null) return;
            }

            if (action === 'delete') {
                const kind = selected.dataset.type === 'folder' ? 'folder beserta seluruh isinya' : 'file';
                if (!(await OrbitzConfirm.ask(
                    'Yakin ingin menghapus ' + kind + ' "' + name + '"? Tindakan ini tidak dapat dibatalkan.',
                    'Konfirmasi Hapus'
                ))) return;
            }

            if (action === 'compress') {
                newName = prompt('Nama file ZIP:', name + '.zip');
                if (newName === null || newName.trim() === '') return;
            }

            if (action === 'extract') {
                const stem = name.replace(/\.zip$/i, '');
                newName = prompt('Ekstrak ke folder:', stem);
                if (newName === null || newName.trim() === '') return;
            }

            document.getElementById('fm-item-action').value =
                action + '_item';
            document.getElementById('fm-item-name').value = name;
            document.getElementById('fm-item-new-name').value = newName;
            document.getElementById('fm-item-destination').value = destination;

            form.submit();
        }

        hideMenu();
    });

    document.addEventListener('click', event => {
        if (!event.target.closest('#fm-context-menu')) hideMenu();
    });

    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') hideMenu();
    });

    document.addEventListener('scroll', hideMenu, true);
    window.addEventListener('resize', hideMenu);
})();
</script>

<?php endif; ?>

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
