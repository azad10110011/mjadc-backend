<?php
// Two-factor authentication (Google Authenticator) — Session 146 (admins), Session 147 (every non-student account).
// Helpers: utils/TwoFactor.php. Login flow: routes/auth.php returns a challenge; /verify issues the session.

/** The signed-in non-student account, or 403. */
function twofaRequireAdmin(): array
{
    $user = Auth::requireAuth();
    if (!twofaApplies($user['roles'] ?? [])) Response::forbidden('Two-factor authentication is not used for student accounts.');
    return $user;
}

/** Save the 2FA requirement: 'optional' | 'admins' | 'all'. */
function twofaSaveScope(string $scope, int $byUserId): void
{
    $val = $scope === 'all' ? 'all' : ($scope === 'admins' ? '1' : '0');
    if (Database::fetch("SELECT id FROM site_settings WHERE setting_key = 'admin_2fa_required'")) {
        Database::query("UPDATE site_settings SET setting_value = ?, updated_by = ? WHERE setting_key = 'admin_2fa_required'", [$val, $byUserId]);
    } else {
        Database::insert('site_settings', ['setting_key' => 'admin_2fa_required', 'setting_value' => $val, 'updated_by' => $byUserId]);
    }
}

function twofaBody(): array
{
    return json_decode(file_get_contents('php://input'), true) ?: [];
}

// POST /api/auth/2fa/verify  { challenge, code }  -> { token, user, backup_codes? }
// Second step of sign-in. For an admin who must set 2FA up at sign-in, a correct code also enables it.
$router->post('/api/auth/2fa/verify', function () {
    $data = twofaBody();
    $challenge = (string)($data['challenge'] ?? '');
    $code = trim((string)($data['code'] ?? ''));
    if ($challenge === '' || $code === '') Response::validationError(['code' => 'Enter the 6-digit code from Google Authenticator']);

    [$user, $client] = twofaChallengeUser($challenge);
    $uid = (int)$user['id'];
    $row = twofaRow($uid);
    if (!$row) Response::error('Your sign-in expired. Please enter your password again.', 401);

    $res = twofaVerify($uid, $code);
    if (!$res['ok']) Response::error($res['message'], 401);

    $backupCodes = null;
    if ((int)$row['enabled'] !== 1) {
        $backupCodes = twofaEnable($uid); // forced set-up at sign-in completed
    }

    $token = JWTHandler::generateToken($uid, (string)$user['email'], $user['roles'], $client, (string)$user['password_hash'], true);
    $out = ['token' => $token, 'user' => authUserPayload($user)];
    if ($backupCodes) $out['backup_codes'] = $backupCodes;
    if ($res['used_backup']) $out['backup_remaining'] = twofaBackupRemaining(twofaRow($uid));
    Response::success($out, 'Signed in');
});

// GET /api/auth/2fa/status  -> my 2FA state
$router->get('/api/auth/2fa/status', function () {
    $user = twofaRequireAdmin();
    $row = twofaRow((int)$user['id']);
    Response::success([
        'enabled' => $row && (int)$row['enabled'] === 1,
        'enabled_at' => $row['enabled_at'] ?? null,
        'backup_remaining' => twofaBackupRemaining($row),
        'required' => twofaRequiredFor($user['roles'] ?? []),
    ]);
});

// POST /api/auth/2fa/setup  -> { secret, otpauth }  (start; not active until /enable)
$router->post('/api/auth/2fa/setup', function () {
    $user = twofaRequireAdmin();
    if (twofaIsEnabled((int)$user['id'])) Response::error('Two-factor authentication is already on. Turn it off first to set up a new phone.', 409);
    $secret = twofaStartSetup((int)$user['id']);
    Response::success(['secret' => $secret, 'otpauth' => twofaOtpauthUri($secret, (string)$user['email'])]);
});

// POST /api/auth/2fa/enable  { code }  -> { backup_codes, token }
$router->post('/api/auth/2fa/enable', function () {
    $user = twofaRequireAdmin();
    $uid = (int)$user['id'];
    $code = trim((string)(twofaBody()['code'] ?? ''));
    if (!twofaPendingSecret($uid)) Response::error('Start the set-up first.', 409);
    if (!preg_match('/^\d{6}$/', preg_replace('/\s/', '', $code))) Response::validationError(['code' => 'Enter the 6-digit code from Google Authenticator']);
    $res = twofaVerify($uid, $code);
    if (!$res['ok']) Response::error($res['message'], 422);
    $codes = twofaEnable($uid);
    // This device just proved the code — give it a 2FA session so it stays signed in.
    $token = JWTHandler::generateToken($uid, (string)$user['email'], (array)$user['roles'], (string)$user['_token_client'], (string)$user['password_hash'], true);
    Response::success(['backup_codes' => $codes, 'token' => $token], 'Two-factor authentication is on');
});

// POST /api/auth/2fa/disable  { code, password }
$router->post('/api/auth/2fa/disable', function () {
    $user = twofaRequireAdmin();
    $uid = (int)$user['id'];
    if (twofaRequiredFor($user['roles'] ?? [])) Response::error('2FA is required for your account, so it cannot be turned off.', 409);
    $data = twofaBody();
    $db = Database::fetch("SELECT password_hash FROM users WHERE id = ?", [$uid]);
    if (!$db || !Auth::verifyPassword((string)($data['password'] ?? ''), (string)$db['password_hash'])) Response::error('Password is incorrect', 401);
    if (twofaIsEnabled($uid)) {
        $res = twofaVerify($uid, (string)($data['code'] ?? ''));
        if (!$res['ok']) Response::error($res['message'], 422);
    }
    twofaDisable($uid);
    Response::success(null, 'Two-factor authentication is off');
});

// POST /api/auth/2fa/backup-codes  { code }  -> new codes (old ones stop working)
$router->post('/api/auth/2fa/backup-codes', function () {
    $user = twofaRequireAdmin();
    $uid = (int)$user['id'];
    if (!twofaIsEnabled($uid)) Response::error('Turn on two-factor authentication first.', 409);
    $res = twofaVerify($uid, (string)(twofaBody()['code'] ?? ''));
    if (!$res['ok']) Response::error($res['message'], 422);
    Response::success(['backup_codes' => twofaNewBackupCodes($uid)], 'New backup codes created');
});

// ---- admin management ----

// GET /api/admin/2fa  -> { scope, required, me_enabled, users: [...], admins: [...] }
// users = every active non-student account (admins first).
$router->get('/api/admin/2fa', function () {
    $me = Auth::requireRole('admin');
    twofaEnsureSchema();
    $rows = Database::fetchAll(
        "SELECT u.id, u.name, u.email, GROUP_CONCAT(DISTINCT r.role ORDER BY r.role) AS roles,
                MAX(f.enabled) AS enabled, MAX(f.enabled_at) AS enabled_at, MAX(f.backup_codes) AS backup_codes
         FROM users u JOIN user_roles r ON r.user_id = u.id
         LEFT JOIN user_2fa f ON f.user_id = u.id
         WHERE u.status = 'active' GROUP BY u.id
         HAVING SUM(r.role <> 'student') > 0
         ORDER BY SUM(r.role = 'admin') DESC, u.name"
    );
    $users = array_map(fn($r) => [
        'id' => (int)$r['id'], 'name' => $r['name'], 'email' => $r['email'],
        'roles' => $r['roles'] ? explode(',', $r['roles']) : [],
        'enabled' => (int)($r['enabled'] ?? 0) === 1, 'enabled_at' => $r['enabled_at'],
        'backup_remaining' => twofaBackupRemaining($r), 'is_me' => (int)$r['id'] === (int)$me['id'],
        'required' => twofaRequiredFor($r['roles'] ?? ''),
    ], $rows);
    Response::success([
        'scope' => twofaScope(),
        'required' => twofaRequired(),
        'me_enabled' => twofaIsEnabled((int)$me['id']),
        'users' => $users,
        'admins' => array_values(array_filter($users, fn($u) => in_array('admin', $u['roles'], true))),
    ]);
});

// PUT /api/admin/2fa/settings  { scope: 'optional'|'admins'|'all' }  (legacy: { required: bool } = admins)
$router->put('/api/admin/2fa/settings', function () {
    $me = Auth::requireRole('admin');
    $body = twofaBody();
    $scope = (string)($body['scope'] ?? (!empty($body['required']) ? 'admins' : 'optional'));
    if (!in_array($scope, ['optional', 'admins', 'all'], true)) Response::validationError(['scope' => 'Choose optional, admins or all']);
    if ($scope !== 'optional' && !twofaIsEnabled((int)$me['id'])) {
        Response::error('Turn on 2FA for your own account first, so you cannot be locked out.', 409);
    }
    twofaSaveScope($scope, (int)$me['id']);
    $msg = [
        'optional' => '2FA is now optional',
        'admins' => '2FA is now required for every admin',
        'all' => '2FA is now required for every account except students',
    ][$scope];
    Response::success(['scope' => $scope, 'required' => $scope !== 'optional'], $msg);
});

// POST /api/admin/2fa/reset  { user_id }  — for someone who lost their phone and backup codes
$router->post('/api/admin/2fa/reset', function () {
    $me = Auth::requireRole('admin');
    $target = (int)(twofaBody()['user_id'] ?? 0);
    if ($target <= 0) Response::validationError(['user_id' => 'Choose a user']);
    if ($target === (int)$me['id']) Response::error('Use "Turn off" on your own 2FA instead.', 409);
    if (!twofaIsEnabled((int)$me['id'])) Response::error('Only an admin who uses 2FA can reset someone else\'s 2FA.', 403);
    twofaDisable($target);
    Response::success(null, '2FA was reset. If 2FA is required for that account, they set it up again at their next sign-in.');
});
