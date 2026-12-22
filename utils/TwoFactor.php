<?php

/**
 * Two-factor authentication — Google Authenticator / any TOTP app (Session 146 admins; Session 147 every non-student).
 *
 *   - TOTP per RFC 6238: HMAC-SHA1, 30-second steps, 6 digits, ±1 step clock drift.
 *   - The secret is stored encrypted (AES-256-GCM, key derived from JWT_SECRET), never in plain text.
 *   - A code can be used once (last_step), 5 wrong codes lock 2FA for 15 minutes.
 *   - 10 one-time backup codes, stored hashed.
 *   - Login: password OK -> a 5-minute "challenge" token (not a session) -> code -> real session token
 *     carrying mfa=1. Once 2FA applies to an admin, sessions without mfa=1 are rejected (Auth::getUser).
 *   - site_settings 'admin_2fa_required': '1' = every admin must use it, 'all' = every non-student account.
 *
 * Table user_2fa is excluded from Update History (utils/Audit.php) because it holds secrets.
 */

if (!function_exists('twofaEnsureSchema')) {

    define('TWOFA_ISSUER', 'MJADC');
    define('TWOFA_MAX_FAILS', 5);
    define('TWOFA_LOCK_MINUTES', 15);
    define('TWOFA_CHALLENGE_TTL', 300);
    define('TWOFA_BACKUP_COUNT', 10);

    function twofaEnsureSchema(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        Database::query(
            "CREATE TABLE IF NOT EXISTS user_2fa (
                user_id INT PRIMARY KEY,
                secret_enc TEXT NOT NULL,
                enabled TINYINT(1) NOT NULL DEFAULT 0,
                enabled_at DATETIME NULL,
                last_step BIGINT NOT NULL DEFAULT 0,
                backup_codes TEXT NULL,
                failed_attempts INT NOT NULL DEFAULT 0,
                locked_until DATETIME NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    // ---- base32 + TOTP ----------------------------------------------------

    function twofaBase32Encode(string $bin): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        $out = '';
        foreach (str_split($bits, 5) as $chunk) $out .= $alphabet[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        return $out;
    }

    function twofaBase32Decode(string $b32): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32));
        $bits = '';
        foreach (str_split($b32) as $c) {
            $v = strpos($alphabet, $c);
            if ($v === false) continue;
            $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
        return $out;
    }

    function twofaCodeAt(string $secretB32, int $step): string
    {
        $key = twofaBase32Decode($secretB32);
        $hash = hash_hmac('sha1', pack('N2', ($step >> 32) & 0xFFFFFFFF, $step & 0xFFFFFFFF), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $num = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
        return str_pad((string)($num % 1000000), 6, '0', STR_PAD_LEFT);
    }

    function twofaNewSecret(): string
    {
        return twofaBase32Encode(random_bytes(20)); // 160-bit, 32 base32 chars
    }

    function twofaOtpauthUri(string $secretB32, string $account): string
    {
        $label = rawurlencode(TWOFA_ISSUER . ':' . $account);
        return "otpauth://totp/{$label}?secret={$secretB32}&issuer=" . rawurlencode(TWOFA_ISSUER) . '&algorithm=SHA1&digits=6&period=30';
    }

    // ---- secret encryption ------------------------------------------------

    function twofaEncrypt(string $plain): string
    {
        $key = JWTHandler::derivedKey('2fa-secret');
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        return base64_encode($iv . $tag . $ct);
    }

    function twofaDecrypt(string $enc): ?string
    {
        $raw = base64_decode($enc, true);
        if ($raw === false || strlen($raw) < 29) return null;
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', JWTHandler::derivedKey('2fa-secret'), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $plain === false ? null : $plain;
    }

    // ---- state ------------------------------------------------------------

    function twofaRow(int $userId): ?array
    {
        twofaEnsureSchema();
        return Database::fetch("SELECT * FROM user_2fa WHERE user_id = ?", [$userId]) ?: null;
    }

    function twofaIsEnabled(int $userId): bool
    {
        $r = twofaRow($userId);
        return $r && (int)$r['enabled'] === 1;
    }

    /**
     * Who MUST use 2FA (site setting 'admin_2fa_required'):
     *   'optional' — nobody is forced (value '0' / missing)
     *   'admins'   — every admin            (value '1', Session 146)
     *   'all'      — every account that is not only a student (Session 147)
     */
    function twofaScope(): string
    {
        static $v = null;
        if ($v === null) {
            $row = Database::fetch("SELECT setting_value FROM site_settings WHERE setting_key = 'admin_2fa_required' LIMIT 1");
            $raw = $row ? (string)$row['setting_value'] : '0';
            $v = $raw === 'all' ? 'all' : ($raw === '1' ? 'admins' : 'optional');
        }
        return $v;
    }

    function twofaRolesArray($roles): array
    {
        if (is_string($roles)) $roles = $roles === '' ? [] : explode(',', $roles);
        return array_values(array_filter(array_map('trim', (array)$roles)));
    }

    /** 2FA is available to every account except student-only accounts (Session 147). */
    function twofaApplies($roles): bool
    {
        return count(array_diff(twofaRolesArray($roles), ['student'])) > 0;
    }

    /** Is 2FA mandatory for an account with these roles? */
    function twofaRequiredFor($roles): bool
    {
        if (!twofaApplies($roles)) return false;
        $scope = twofaScope();
        if ($scope === 'all') return true;
        if ($scope === 'admins') return (bool)array_intersect(['admin', 'sub_admin'], twofaRolesArray($roles));
        return false;
    }

    /** Back-compat: is any 2FA requirement switched on? */
    function twofaRequired(): bool
    {
        return twofaScope() !== 'optional';
    }

    /** Must this account pass 2FA to get a session? (enabled, or required by the admin setting) */
    function twofaNeeded(int $userId, $roles): bool
    {
        if (!twofaApplies($roles)) return false;
        return twofaRequiredFor($roles) || twofaIsEnabled($userId);
    }

    /** Called by Auth::getUser — reject a session that skipped a 2FA it needs. */
    function twofaSessionAllowed(array $user, bool $mfaVerified): bool
    {
        $roles = $user['roles'] ?? [];
        if (!twofaApplies($roles)) return true;
        $enabled = twofaIsEnabled((int)$user['id']);
        // Required but not set up (e.g. turned off, or reset by an admin): sign in again and set it up.
        if (twofaRequiredFor($roles) && !$enabled) return false;
        if ($mfaVerified) return true;
        return !$enabled;
    }

    /** Create (or replace) a NOT-yet-enabled secret for set-up. Returns the base32 secret. */
    function twofaStartSetup(int $userId): string
    {
        twofaEnsureSchema();
        $secret = twofaNewSecret();
        Database::query(
            "INSERT INTO user_2fa (user_id, secret_enc, enabled, last_step, backup_codes, failed_attempts, locked_until)
             VALUES (?, ?, 0, 0, NULL, 0, NULL)
             ON DUPLICATE KEY UPDATE secret_enc = VALUES(secret_enc), enabled = 0, enabled_at = NULL,
                 last_step = 0, backup_codes = NULL, failed_attempts = 0, locked_until = NULL",
            [$userId, twofaEncrypt($secret)]
        );
        return $secret;
    }

    /** The pending (not enabled) set-up secret, if any. */
    function twofaPendingSecret(int $userId): ?string
    {
        $r = twofaRow($userId);
        if (!$r || (int)$r['enabled'] === 1) return null;
        return twofaDecrypt((string)$r['secret_enc']);
    }

    /** Generate fresh backup codes; stores hashes, returns the plain codes (shown once). */
    function twofaNewBackupCodes(int $userId): array
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $plain = [];
        $hashes = [];
        for ($i = 0; $i < TWOFA_BACKUP_COUNT; $i++) {
            $c = '';
            for ($j = 0; $j < 8; $j++) $c .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            $plain[] = substr($c, 0, 4) . '-' . substr($c, 4);
            $hashes[] = password_hash($c, PASSWORD_DEFAULT);
        }
        Database::query("UPDATE user_2fa SET backup_codes = ? WHERE user_id = ?", [json_encode($hashes), $userId]);
        return $plain;
    }

    function twofaBackupRemaining(?array $row): int
    {
        if (!$row || empty($row['backup_codes'])) return 0;
        $list = json_decode((string)$row['backup_codes'], true);
        return is_array($list) ? count($list) : 0;
    }

    /**
     * Check a 6-digit TOTP code or a backup code. Applies the lock-out and one-time-use rules.
     * Returns ['ok' => bool, 'message' => string, 'used_backup' => bool].
     */
    function twofaVerify(int $userId, string $input): array
    {
        $row = twofaRow($userId);
        if (!$row) return ['ok' => false, 'message' => 'Two-factor authentication is not set up for this account.', 'used_backup' => false];
        if ($row['locked_until'] && strtotime((string)$row['locked_until']) > time()) {
            $mins = max(1, (int)ceil((strtotime((string)$row['locked_until']) - time()) / 60));
            return ['ok' => false, 'message' => "Too many wrong codes. Try again in {$mins} minute(s).", 'used_backup' => false];
        }
        $secret = twofaDecrypt((string)$row['secret_enc']);
        if ($secret === null) return ['ok' => false, 'message' => 'Two-factor data could not be read. Ask an admin to reset your 2FA.', 'used_backup' => false];

        $clean = strtoupper(preg_replace('/[\s-]/', '', $input));
        $ok = false;
        $usedBackup = false;

        if (preg_match('/^\d{6}$/', $clean)) {
            $now = intdiv(time(), 30);
            $last = (int)$row['last_step'];
            foreach ([0, -1, 1] as $off) {
                $step = $now + $off;
                if ($step <= $last) continue; // one-time use: never accept a code that was already used
                if (hash_equals(twofaCodeAt($secret, $step), $clean)) {
                    Database::query("UPDATE user_2fa SET last_step = ? WHERE user_id = ?", [$step, $userId]);
                    $ok = true;
                    break;
                }
            }
        } elseif ((int)$row['enabled'] === 1 && preg_match('/^[A-Z0-9]{8}$/', $clean)) {
            $list = json_decode((string)($row['backup_codes'] ?? ''), true) ?: [];
            foreach ($list as $i => $hash) {
                if (password_verify($clean, (string)$hash)) {
                    unset($list[$i]);
                    Database::query("UPDATE user_2fa SET backup_codes = ? WHERE user_id = ?", [json_encode(array_values($list)), $userId]);
                    $ok = true;
                    $usedBackup = true;
                    break;
                }
            }
        }

        if ($ok) {
            Database::query("UPDATE user_2fa SET failed_attempts = 0, locked_until = NULL WHERE user_id = ?", [$userId]);
            return ['ok' => true, 'message' => '', 'used_backup' => $usedBackup];
        }
        $fails = (int)$row['failed_attempts'] + 1;
        if ($fails >= TWOFA_MAX_FAILS) {
            Database::query("UPDATE user_2fa SET failed_attempts = 0, locked_until = ? WHERE user_id = ?", [date('Y-m-d H:i:s', time() + TWOFA_LOCK_MINUTES * 60), $userId]);
            return ['ok' => false, 'message' => 'Too many wrong codes. Two-factor sign-in is locked for ' . TWOFA_LOCK_MINUTES . ' minutes.', 'used_backup' => false];
        }
        Database::query("UPDATE user_2fa SET failed_attempts = ? WHERE user_id = ?", [$fails, $userId]);
        return ['ok' => false, 'message' => 'Incorrect code. Check the time on your phone and try the newest code.', 'used_backup' => false];
    }

    function twofaEnable(int $userId): array
    {
        Database::query("UPDATE user_2fa SET enabled = 1, enabled_at = NOW(), failed_attempts = 0, locked_until = NULL WHERE user_id = ?", [$userId]);
        return twofaNewBackupCodes($userId);
    }

    function twofaDisable(int $userId): void
    {
        twofaEnsureSchema();
        Database::query("DELETE FROM user_2fa WHERE user_id = ?", [$userId]);
    }

    // ---- login challenge --------------------------------------------------

    function twofaChallengeToken(array $user, string $client): string
    {
        return JWTHandler::encodeShort([
            'purpose' => '2fa',
            'mfa_uid' => (int)$user['id'],
            'client' => $client === 'app' ? 'app' : 'web',
            'pws' => JWTHandler::passwordStamp((string)$user['password_hash']),
            'sa' => JWTHandler::$superPortal ? 1 : 0, // Session 83
        ], TWOFA_CHALLENGE_TTL);
    }

    /** Validate a challenge token; returns [user row with roles array, client] or exits 401. */
    function twofaChallengeUser(string $challenge): array
    {
        try {
            $d = JWTHandler::decode($challenge);
        } catch (\Throwable $e) {
            Response::unauthorized('Your sign-in expired. Please enter your password again.');
        }
        if (($d->purpose ?? '') !== '2fa' || empty($d->mfa_uid)) Response::unauthorized('Invalid sign-in request.');
        $user = Database::fetch(
            "SELECT u.*, GROUP_CONCAT(ur.role) AS roles FROM users u LEFT JOIN user_roles ur ON u.id = ur.user_id
             WHERE u.id = ? AND u.status = 'active' GROUP BY u.id",
            [(int)$d->mfa_uid]
        );
        if (!$user || !hash_equals(JWTHandler::passwordStamp((string)$user['password_hash']), (string)($d->pws ?? ''))) {
            Response::unauthorized('Your sign-in expired. Please enter your password again.');
        }
        $user['roles'] = $user['roles'] ? explode(',', $user['roles']) : [];
        // Session 83: a Super Admin session is the Super Admin panel only
        JWTHandler::$superPortal = !empty($d->sa);
        if (JWTHandler::$superPortal) $user['roles'] = ['admin'];
        return [$user, (string)($d->client ?? 'web')];
    }

    /** The user object returned to the client after a successful sign-in (same shape as /auth/login). */
    function authUserPayload(array $user): array
    {
        unset($user['password_hash']);
        $user['roles'] = is_array($user['roles']) ? $user['roles'] : ($user['roles'] ? explode(',', $user['roles']) : []);
        $user['must_change_password'] = (int)($user['must_change_password'] ?? 0);
        $user['permissions'] = Permissions::effective($user);
        $user['permission_keys'] = array_column(Permissions::catalog(), 'key');
        return $user;
    }
}
