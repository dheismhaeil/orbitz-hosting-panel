<?php
declare(strict_types=1);

if (!function_exists('get_login_credentials')) {
    function get_login_credentials($user): array
    {
        if (
            !is_string($user) ||
            !preg_match('/^[a-zA-Z0-9_]{1,64}$/', $user)
        ) {
            throw new RuntimeException('Identitas database tidak valid.');
        }

        $dbName = $user;

        $cfg = require '/etc/orbitz-panel/config.php';

        $pdo = new PDO(
            'mysql:host=' . $cfg['db_host'] .
            ';dbname=' . $cfg['db_name'] .
            ';charset=utf8mb4',
            $cfg['db_user'],
            $cfg['db_pass'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
            ]
        );

        // Ambil data database sesuai profil server yang dipilih.
        $stmt = $pdo->prepare(
            'SELECT id, db_name, db_user, db_password_enc
             FROM hosting_databases
             WHERE db_name = ?
             LIMIT 1'
        );

        $stmt->execute([$dbName]);
        $record = $stmt->fetch();

        if (
            !$record ||
            empty($record['db_user']) ||
            empty($record['db_password_enc']) ||
            !preg_match('/^[a-zA-Z0-9_]{1,64}$/', $record['db_user'])
        ) {
            throw new RuntimeException('Database tidak ditemukan atau kredensial tidak tersedia.');
        }

        $dbId = (int) $record['id'];

        // Session terpisah untuk masing-masing database.
        $sessionKey = 'ORBITZ_PMA_SSO_V1_' . hash('sha256', $dbName);

        // Cookie tiket unik berdasarkan ID database.
        $cookieName = 'ORBITZ_PMA_TICKET_' . $dbId;

        if (isset($_COOKIE[$cookieName])) {
            $ticket = (string) $_COOKIE[$cookieName];

            if (!preg_match('/^[a-f0-9]{64}$/', $ticket)) {
                throw new RuntimeException('Format tiket SSO tidak valid.');
            }

            $ticketHash = hash('sha256', $ticket);

            $stmt = $pdo->prepare(
                'SELECT db_name
                 FROM pma_sso_tickets
                 WHERE ticket_hash = ?
                   AND db_name = ?
                   AND used_at IS NULL
                   AND expires_at > NOW()
                 LIMIT 1'
            );

            $stmt->execute([$ticketHash, $dbName]);
            $ticketRow = $stmt->fetch();

            if (!$ticketRow) {
                throw new RuntimeException('Tiket SSO kedaluwarsa atau tidak sesuai database.');
            }

            // Konsumsi tiket secara atomik agar tidak bisa dipakai dua kali.
            $consume = $pdo->prepare(
                'UPDATE pma_sso_tickets
                 SET used_at = NOW()
                 WHERE ticket_hash = ?
                   AND db_name = ?
                   AND used_at IS NULL
                   AND expires_at > NOW()'
            );

            $consume->execute([$ticketHash, $dbName]);

            if ($consume->rowCount() !== 1) {
                throw new RuntimeException('Tiket SSO gagal digunakan.');
            }

            $_SESSION[$sessionKey] = [
                'db_name' => $dbName
            ];

            // Hapus hanya cookie tiket database ini.
            setcookie($cookieName, '', [
                'expires' => time() - 3600,
                'path' => '/phpmyadmin/',
                'secure' => !empty($_SERVER['HTTPS']) &&
                            $_SERVER['HTTPS'] !== 'off',
                'httponly' => true,
                'samesite' => 'Strict'
            ]);

        } else {
            // Tanpa tiket baru, wajib ada session database yang sesuai.
            $cached = $_SESSION[$sessionKey] ?? null;

            if (
                !is_array($cached) ||
                ($cached['db_name'] ?? null) !== $dbName
            ) {
                throw new RuntimeException('Session SSO tidak tersedia. Silakan buka kembali database dari Orbitz Panel.');
            }
        }

        // Batasi akses profil ini hanya ke database yang dipilih.
        $GLOBALS['cfg']['Server']['only_db'] = [$dbName];

        // Baca kunci enkripsi.
        $keyFile = '/etc/orbitz-panel/db-key.bin';
        $key = file_get_contents($keyFile);

        if (
            $key === false ||
            strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES
        ) {
            throw new RuntimeException('Kunci enkripsi tidak valid.');
        }

        $packed = base64_decode($record['db_password_enc'], true);

        if (
            $packed === false ||
            strlen($packed) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES
        ) {
            sodium_memzero($key);
            throw new RuntimeException('Data password terenkripsi tidak valid.');
        }

        $nonce = substr(
            $packed,
            0,
            SODIUM_CRYPTO_SECRETBOX_NONCEBYTES
        );

        $ciphertext = substr(
            $packed,
            SODIUM_CRYPTO_SECRETBOX_NONCEBYTES
        );

        $password = sodium_crypto_secretbox_open(
            $ciphertext,
            $nonce,
            $key
        );

        sodium_memzero($key);

        if ($password === false) {
            throw new RuntimeException('Dekripsi password database gagal.');
        }

        return [
            $record['db_user'],
            $password
        ];
    }
}
