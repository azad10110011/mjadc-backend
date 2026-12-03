<?php

/**
 * Remote Device Control (Session 148) — self-hosted command queue for the MJADC Android apps.
 *
 * Model: the admin creates commands for a device from the panel; the device polls over HTTPS, claims
 * its own pending commands atomically, runs the ALLOWED ones, and posts the result back. No Firebase.
 *
 * Auth has two independent identities:
 *   - Admin (normal user JWT, role=admin) creates/reads commands and manages devices.
 *   - Device (a separate "device token", purpose=device) only polls and reports for ITS OWN device.
 *     Auth::getUser() rejects any token with a `purpose`, so a device token can never be a user session.
 *
 * Safety (institutional management of the college's own app — never covert):
 *   - Only the fixed allow-list of benign commands below is recognised. No shell, no arbitrary code.
 *   - GET_LOCATION is gated on the device by the OS permission AND a per-device opt-in; the server
 *     never fabricates a location — an un-opted device returns result_code='declined'.
 *   - The Android foreground service shows a persistent notification whenever it runs.
 *
 * Tables (auto-created, excluded from Update History in utils/Audit.php — they are high-churn / logs):
 *   remote_devices, remote_commands, remote_command_results, remote_command_logs.
 */

if (!function_exists('remoteEnsureSchema')) {

    // Benign built-in commands. The Android side has a handler per name; anything else → 'unsupported'.
    define('REMOTE_BUILTIN', [
        'GET_DEVICE_TIME', 'GET_DEVICE_DATE', 'GET_BATTERY', 'GET_DEVICE_INFO',
        'GET_NETWORK_STATUS', 'GET_STORAGE', 'GET_LOCATION', 'SHOW_NOTIFICATION', 'PLAY_SOUND',
        // Remote File Manager — Phase 1 browse commands (Session 149). Read-only; gated on the device's
        // file-access opt-in + OS media/SAF permission (else 'declined'). Download is a later phase.
        'GET_STORAGE_INFO', 'LIST_STORAGE_LOCATIONS', 'LIST_FILES', 'GET_GALLERY_THUMBNAILS',
        // Phase 2 (Session 150): the device uploads a chosen file to the backend in chunks.
        'DOWNLOAD_FILE',
        // Session 151: remote camera — capture a still on the device and upload it (behind camera opt-in).
        'CAPTURE_PHOTO',
        // Session 152: record a short video on the device and upload it (behind camera opt-in).
        'CAPTURE_VIDEO',
        // Session 153: record mic-only audio and upload it (behind camera opt-in, which also grants mic).
        'CAPTURE_AUDIO',
    ]);
    // Browse results (file listings, base64 thumbnails) are larger than a device-info result.
    define('REMOTE_RESULT_MAX', 6000000);      // ~6 MB cap on a stored command result
    define('REMOTE_COMMANDS_MAX_CLAIM', 10);   // most a device claims in one poll
    define('REMOTE_DEFAULT_TTL', 180);         // a command not claimed within this many seconds expires
    define('REMOTE_ONLINE_WINDOW', 45);        // last_seen within N seconds ⇒ "online"
    define('REMOTE_DEVICE_TOKEN_DAYS', 365);   // device token lifetime (rotated on every register / revoke)
    // File transfer (Session 150, Phase 2)
    define('REMOTE_CHUNK_SIZE', 1048576);      // 1 MB upload chunk (stays under shared-hosting post limits)
    define('REMOTE_TRANSFER_MAX', 524288000);  // 500 MB hard cap per transfer
    define('REMOTE_TRANSFER_TTL', 3600);       // a temp file is kept this many seconds, then swept
    define('REMOTE_DOWNLOAD_TTL', 900);        // a signed download link is valid this many seconds

    function remoteEnsureSchema(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        $db = Database::getInstance();
        $db->exec(
            "CREATE TABLE IF NOT EXISTS remote_devices (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                device_uid VARCHAR(128) NOT NULL,
                token_stamp CHAR(32) NOT NULL,
                device_name VARCHAR(150) NULL,
                model VARCHAR(120) NULL,
                manufacturer VARCHAR(120) NULL,
                android_version VARCHAR(40) NULL,
                app_version VARCHAR(40) NULL,
                app_kind VARCHAR(20) NULL,
                status ENUM('active','revoked') NOT NULL DEFAULT 'active',
                location_opt_in TINYINT(1) NOT NULL DEFAULT 0,
                file_opt_in TINYINT(1) NOT NULL DEFAULT 0,
                camera_opt_in TINYINT(1) NOT NULL DEFAULT 0,
                last_seen DATETIME NULL,
                last_ip VARCHAR(45) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_device_uid (device_uid),
                KEY idx_user (user_id),
                KEY idx_status_seen (status, last_seen),
                CONSTRAINT fk_rdev_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $db->exec(
            "CREATE TABLE IF NOT EXISTS remote_commands (
                id INT AUTO_INCREMENT PRIMARY KEY,
                command_uuid CHAR(36) NOT NULL,
                device_id INT NOT NULL,
                user_id INT NOT NULL,
                created_by INT NOT NULL,
                command VARCHAR(64) NOT NULL,
                payload TEXT NULL,
                is_custom TINYINT(1) NOT NULL DEFAULT 0,
                status ENUM('pending','processing','completed','failed','expired','cancelled') NOT NULL DEFAULT 'pending',
                expires_at DATETIME NOT NULL,
                claimed_at DATETIME NULL,
                completed_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_cmd_uuid (command_uuid),
                KEY idx_device_status (device_id, status),
                KEY idx_status_exp (status, expires_at),
                KEY idx_user (user_id),
                CONSTRAINT fk_rcmd_device FOREIGN KEY (device_id) REFERENCES remote_devices(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $db->exec(
            "CREATE TABLE IF NOT EXISTS remote_command_results (
                id INT AUTO_INCREMENT PRIMARY KEY,
                command_id INT NOT NULL,
                device_id INT NOT NULL,
                success TINYINT(1) NOT NULL DEFAULT 0,
                result_code VARCHAR(40) NULL,
                result MEDIUMTEXT NULL,
                error TEXT NULL,
                received_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_command (command_id),
                KEY idx_device (device_id),
                CONSTRAINT fk_rres_command FOREIGN KEY (command_id) REFERENCES remote_commands(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $db->exec(
            "CREATE TABLE IF NOT EXISTS remote_command_logs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                command_uuid CHAR(36) NULL,
                device_id INT NULL,
                user_id INT NULL,
                actor VARCHAR(20) NOT NULL,
                event VARCHAR(60) NOT NULL,
                detail TEXT NULL,
                ip VARCHAR(45) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY idx_device (device_id),
                KEY idx_uuid (command_uuid),
                KEY idx_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        // Session 149: add file-access opt-in to devices created before this column existed.
        try { $db->exec("ALTER TABLE remote_devices ADD COLUMN IF NOT EXISTS file_opt_in TINYINT(1) NOT NULL DEFAULT 0"); } catch (\Throwable $e) { /* already present / older MariaDB */ }
        try { $db->exec("ALTER TABLE remote_devices ADD COLUMN IF NOT EXISTS camera_opt_in TINYINT(1) NOT NULL DEFAULT 0"); } catch (\Throwable $e) { /* Session 151 */ }
        // Session 150 (Phase 2): file transfers.
        $db->exec(
            "CREATE TABLE IF NOT EXISTS remote_file_transfers (
                id INT AUTO_INCREMENT PRIMARY KEY,
                transfer_uuid CHAR(36) NOT NULL,
                command_uuid CHAR(36) NULL,
                device_id INT NOT NULL,
                user_id INT NOT NULL,
                created_by INT NOT NULL,
                file_identifier TEXT NOT NULL,
                file_name VARCHAR(255) NOT NULL,
                mime VARCHAR(160) NULL,
                file_size BIGINT NOT NULL DEFAULT 0,
                uploaded_bytes BIGINT NOT NULL DEFAULT 0,
                checksum VARCHAR(80) NULL,
                temp_name VARCHAR(80) NULL,
                status ENUM('requested','uploading','completed','failed','expired','cancelled') NOT NULL DEFAULT 'requested',
                error VARCHAR(400) NULL,
                expires_at DATETIME NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                completed_at DATETIME NULL,
                UNIQUE KEY uniq_transfer (transfer_uuid),
                KEY idx_device (device_id),
                KEY idx_status_exp (status, expires_at),
                CONSTRAINT fk_rtr_device FOREIGN KEY (device_id) REFERENCES remote_devices(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    /** Protected temp directory for in-flight / completed transfer files (never web-served). */
    function remoteTransferDir(): string
    {
        $dir = dirname(__DIR__) . '/storage/transfers';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $ht = dirname(__DIR__) . '/storage/.htaccess';
        if (!file_exists($ht)) @file_put_contents($ht, "Require all denied\nDeny from all\n");
        return $dir;
    }

    /** Sweep expired transfers: delete their temp files and mark them expired. Lazy (no cron needed). */
    function remoteCleanupTransfers(): void
    {
        remoteEnsureSchema();
        $rows = Database::fetchAll("SELECT id, temp_name FROM remote_file_transfers WHERE expires_at < NOW() AND status NOT IN ('expired','cancelled')");
        $dir = remoteTransferDir();
        foreach ($rows as $r) {
            if (!empty($r['temp_name'])) @unlink($dir . '/' . basename($r['temp_name']));
            Database::query("UPDATE remote_file_transfers SET status = 'expired', temp_name = NULL WHERE id = ?", [(int)$r['id']]);
        }
    }

    /** A short-lived signed token that lets a browser GET the finished file without a session. */
    function remoteDownloadToken(string $uuid): string
    {
        $exp = time() + REMOTE_DOWNLOAD_TTL;
        $sig = hash_hmac('sha256', $uuid . '|' . $exp, JWTHandler::derivedKey('file-download'));
        return $exp . '.' . $sig;
    }

    function remoteVerifyDownloadToken(string $uuid, string $token): bool
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) return false;
        [$exp, $sig] = $parts;
        if (!ctype_digit($exp) || (int)$exp < time()) return false;
        $want = hash_hmac('sha256', $uuid . '|' . $exp, JWTHandler::derivedKey('file-download'));
        return hash_equals($want, $sig);
    }

    /**
     * Stream a ZIP of several files to the client without ZipArchive or a temp file (Session 150).
     * Store method (no compression — media is already compressed), 32-bit. $entries = [['path','name'], ...].
     * Caller must have set the Content-Disposition header; this sets Content-Length and echoes the archive.
     */
    function remoteStreamZip(array $entries): void
    {
        $files = [];
        foreach ($entries as $e) {
            if (!is_file($e['path'])) continue;
            $name = $e['name'];
            $files[] = ['path' => $e['path'], 'name' => $name, 'nlen' => strlen($name), 'size' => filesize($e['path']), 'crc' => hexdec(hash_file('crc32b', $e['path']))];
        }
        [$dosTime, $dosDate] = [0, 0x21]; // 1980-01-01, fixed
        $cdSize = 0;
        $total = 0;
        foreach ($files as $f) { $total += 30 + $f['nlen'] + $f['size']; $cdSize += 46 + $f['nlen']; }
        $total += $cdSize + 22;

        while (ob_get_level()) ob_end_clean();
        header('Content-Length: ' . $total);

        $offset = 0;
        $central = '';
        foreach ($files as $f) {
            $local = pack('V', 0x04034b50) . pack('v', 20) . pack('v', 0x0800) . pack('v', 0) . pack('v', $dosTime) . pack('v', $dosDate)
                . pack('V', $f['crc']) . pack('V', $f['size']) . pack('V', $f['size']) . pack('v', $f['nlen']) . pack('v', 0) . $f['name'];
            echo $local;
            $fp = fopen($f['path'], 'rb');
            if ($fp) { fpassthru($fp); fclose($fp); }
            $central .= pack('V', 0x02014b50) . pack('v', 20) . pack('v', 20) . pack('v', 0x0800) . pack('v', 0) . pack('v', $dosTime) . pack('v', $dosDate)
                . pack('V', $f['crc']) . pack('V', $f['size']) . pack('V', $f['size']) . pack('v', $f['nlen']) . pack('v', 0) . pack('v', 0)
                . pack('v', 0) . pack('v', 0) . pack('V', 0) . pack('V', $offset) . $f['name'];
            $offset += 30 + $f['nlen'] + $f['size'];
        }
        echo $central;
        echo pack('V', 0x06054b50) . pack('v', 0) . pack('v', 0) . pack('v', count($files)) . pack('v', count($files))
            . pack('V', $cdSize) . pack('V', $offset) . pack('v', 0);
    }

    function remoteTransferPublic(array $t): array
    {
        return [
            'transfer_uuid' => $t['transfer_uuid'],
            'file_name' => $t['file_name'],
            'mime' => $t['mime'],
            'file_size' => (int)$t['file_size'],
            'uploaded_bytes' => (int)$t['uploaded_bytes'],
            'status' => $t['status'],
            'error' => $t['error'],
            'created_at' => $t['created_at'] ?? null,
            'completed_at' => $t['completed_at'] ?? null,
        ];
    }

    function remoteIp(): string
    {
        return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    }

    function remoteLog(string $actor, string $event, array $ctx = []): void
    {
        try {
            remoteEnsureSchema();
            Database::insert('remote_command_logs', [
                'command_uuid' => $ctx['uuid'] ?? null,
                'device_id' => $ctx['device_id'] ?? null,
                'user_id' => $ctx['user_id'] ?? null,
                'actor' => $actor,
                'event' => $event,
                'detail' => isset($ctx['detail']) ? mb_substr((string)$ctx['detail'], 0, 2000) : null,
                'ip' => remoteIp(),
            ]);
        } catch (\Throwable $e) { /* logging must never break a request */ }
    }

    // ---- command name validation -----------------------------------------

    function remoteIsBuiltin(string $cmd): bool
    {
        return in_array($cmd, REMOTE_BUILTIN, true);
    }

    /** A legal command NAME. Custom commands are allowed, but only as a NAME the device may have a
     *  handler for — never a shell line. Format only; the device decides if it is supported. */
    function remoteValidCommandName(string $cmd): bool
    {
        return (bool)preg_match('/^[A-Z][A-Z0-9_]{1,63}$/', $cmd);
    }

    // ---- device token (separate identity from a user session) -------------

    function remoteDeviceToken(array $device): string
    {
        return JWTHandler::encodeShort([
            'purpose' => 'device',
            'did' => (int)$device['id'],
            'duid' => (string)$device['device_uid'],
            'uid' => (int)$device['user_id'],
            'stamp' => (string)$device['token_stamp'],
        ], REMOTE_DEVICE_TOKEN_DAYS * 86400);
    }

    /** Authenticate the calling DEVICE from its bearer token, or exit 401. Returns the device row. */
    function remoteDeviceAuth(): array
    {
        remoteEnsureSchema();
        $token = Auth::getToken();
        if (!$token) Response::unauthorized('Device authentication required');
        try {
            $d = JWTHandler::decode($token);
        } catch (\Throwable $e) {
            Response::unauthorized('Device session expired. Sign in to the app again.');
        }
        if (($d->purpose ?? '') !== 'device' || empty($d->did)) Response::unauthorized('Invalid device token');
        $device = Database::fetch("SELECT * FROM remote_devices WHERE id = ?", [(int)$d->did]);
        if (!$device) Response::unauthorized('This device is no longer registered.');
        if ($device['status'] !== 'active') Response::forbidden('This device\'s remote access has been revoked.');
        // Rotating token_stamp (on re-register or revoke) invalidates older device tokens.
        if (!hash_equals((string)$device['token_stamp'], (string)($d->stamp ?? ''))) {
            Response::unauthorized('Device session is no longer valid. Sign in to the app again.');
        }
        // The owning user must still be active.
        $owner = Database::fetch("SELECT id FROM users WHERE id = ? AND status = 'active'", [(int)$device['user_id']]);
        if (!$owner) Response::forbidden('The account for this device is not active.');
        return $device;
    }

    // ---- housekeeping -----------------------------------------------------

    /** Mark pending commands that were never claimed in time as expired. Cheap; run on poll/list. */
    function remoteExpireStale(): void
    {
        remoteEnsureSchema();
        Database::query("UPDATE remote_commands SET status = 'expired' WHERE status = 'pending' AND expires_at < NOW()");
    }

    function remoteIsOnline(?string $lastSeen): bool
    {
        if (!$lastSeen) return false;
        return (time() - strtotime($lastSeen)) <= REMOTE_ONLINE_WINDOW;
    }

    function remoteUuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); // version 4
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80); // variant
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** Shape a command row (optionally joined with its result) for the admin panel. */
    function remoteCommandPublic(array $c): array
    {
        $hasResult = array_key_exists('result_code', $c) && ($c['result_code'] !== null || $c['received_at'] !== null);
        return [
            'command_uuid' => $c['command_uuid'],
            'command' => $c['command'],
            'payload' => isset($c['payload']) && $c['payload'] !== null && $c['payload'] !== '' ? json_decode($c['payload'], true) : null,
            'is_custom' => (int)($c['is_custom'] ?? 0) === 1,
            'status' => $c['status'],
            'username' => $c['username'] ?? null,
            'full_name' => $c['full_name'] ?? null,
            'device_id' => (int)$c['device_id'],
            'model' => $c['model'] ?? null,
            'device_name' => $c['device_name'] ?? null,
            'created_at' => $c['created_at'] ?? null,
            'claimed_at' => $c['claimed_at'] ?? null,
            'completed_at' => $c['completed_at'] ?? null,
            'expires_at' => $c['expires_at'] ?? null,
            'result' => $hasResult ? [
                'success' => (int)($c['success'] ?? 0) === 1,
                'result_code' => $c['result_code'] ?? null,
                'result' => $c['result'] ?? null,
                'error' => $c['error'] ?? null,
                'received_at' => $c['received_at'] ?? null,
            ] : null,
        ];
    }

    /** Shape a device row for the admin panel. `seen_ago` (seconds, from MySQL) decides online, so the
     *  comparison uses one clock — never PHP's, which may differ from the DB's timezone. */
    function remoteDevicePublic(array $r): array
    {
        $online = array_key_exists('seen_ago', $r)
            ? ($r['seen_ago'] !== null && (int)$r['seen_ago'] <= REMOTE_ONLINE_WINDOW)
            : remoteIsOnline($r['last_seen'] ?? null);
        return [
            'id' => (int)$r['id'],
            'user_id' => (int)$r['user_id'],
            'username' => $r['username'] ?? null,
            'full_name' => $r['full_name'] ?? null,
            'roles' => isset($r['roles']) && $r['roles'] !== null ? explode(',', $r['roles']) : [],
            'device_uid' => $r['device_uid'],
            'device_name' => $r['device_name'],
            'model' => $r['model'],
            'manufacturer' => $r['manufacturer'],
            'android_version' => $r['android_version'],
            'app_version' => $r['app_version'],
            'app_kind' => $r['app_kind'],
            'status' => $r['status'],
            'location_opt_in' => (int)$r['location_opt_in'] === 1,
            'file_opt_in' => (int)($r['file_opt_in'] ?? 0) === 1,
            'camera_opt_in' => (int)($r['camera_opt_in'] ?? 0) === 1,
            'last_seen' => $r['last_seen'],
            'online' => $online,
            'created_at' => $r['created_at'],
        ];
    }
}
