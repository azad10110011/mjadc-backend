<?php

// Remote Device Control (Session 148) — self-hosted command queue. Helpers: utils/RemoteControl.php.
//   Device endpoints  (device token):   register-device, heartbeat, commands/next, commands/result
//   Admin endpoints   (admin user JWT): devices, commands, commands/status, commands/history, devices/revoke

function remoteBody(): array
{
    return json_decode(file_get_contents('php://input'), true) ?: [];
}

/** The admin may manage remote control. Admin-only (not grantable to other roles). */
function remoteRequireAdmin(): array
{
    $user = Auth::requireRole('admin');
    secretUnlockRequire($user); // Session 65: hidden section — locked until the admin unlocks it
    return $user;
}

// ---------------------------------------------------------------------------
// DEVICE: register after login. Called with the user's own bearer token so we
// know who owns the device; returns a separate long-lived DEVICE token.
// ---------------------------------------------------------------------------
$router->post('/api/remote/register-device', function () {
    $user = Auth::requireAuth();              // any signed-in app user
    remoteEnsureSchema();
    $b = remoteBody();
    $uid = trim((string)($b['device_uid'] ?? ''));
    if ($uid === '' || strlen($uid) > 128) Response::validationError(['device_uid' => 'A device identifier is required']);

    $fields = [
        'user_id' => (int)$user['id'],
        'device_name' => mb_substr(trim((string)($b['device_name'] ?? '')), 0, 150) ?: null,
        'model' => mb_substr(trim((string)($b['model'] ?? '')), 0, 120) ?: null,
        'manufacturer' => mb_substr(trim((string)($b['manufacturer'] ?? '')), 0, 120) ?: null,
        'android_version' => mb_substr(trim((string)($b['android_version'] ?? '')), 0, 40) ?: null,
        'app_version' => mb_substr(trim((string)($b['app_version'] ?? '')), 0, 40) ?: null,
        'app_kind' => in_array(($b['app_kind'] ?? ''), ['staff', 'student'], true) ? $b['app_kind'] : null,
    ];
    $stamp = bin2hex(random_bytes(16)); // rotated on every (re)registration ⇒ old device tokens die
    $existing = Database::fetch("SELECT id FROM remote_devices WHERE device_uid = ?", [$uid]);
    if ($existing) {
        // Re-registration of the SAME physical device: update it, keep its id/history. Never create a
        // duplicate, and registering another device never touches this one (keyed by device_uid).
        Database::update('remote_devices', array_merge($fields, ['token_stamp' => $stamp, 'status' => 'active']), 'id = ?', [(int)$existing['id']]);
        $deviceId = (int)$existing['id'];
    } else {
        $deviceId = Database::insert('remote_devices', array_merge($fields, ['device_uid' => $uid, 'token_stamp' => $stamp, 'status' => 'active']));
    }
    // last_seen via the DB clock so "online" is judged on one timezone (PHP may differ from MySQL).
    Database::query("UPDATE remote_devices SET last_seen = NOW(), last_ip = ? WHERE id = ?", [remoteIp(), $deviceId]);
    $device = Database::fetch("SELECT * FROM remote_devices WHERE id = ?", [$deviceId]);
    remoteLog('device', 'register', ['device_id' => $deviceId, 'user_id' => (int)$user['id'], 'detail' => $fields['model']]);
    Response::success([
        'device_id' => $deviceId,
        'device_token' => remoteDeviceToken($device),
        'poll_open' => 5,
        'poll_background' => 15,
    ], 'Device registered');
});

// ---------------------------------------------------------------------------
// DEVICE: heartbeat — keep the online status fresh and learn the pending count.
// ---------------------------------------------------------------------------
$router->post('/api/remote/heartbeat', function () {
    $device = remoteDeviceAuth();
    $b = remoteBody();
    // The device may report its current opt-ins (OS permission + in-app toggle) for location and files.
    $loc = array_key_exists('location_opt_in', $b) ? ', location_opt_in = ' . (!empty($b['location_opt_in']) ? '1' : '0') : '';
    $fil = array_key_exists('file_opt_in', $b) ? ', file_opt_in = ' . (!empty($b['file_opt_in']) ? '1' : '0') : '';
    $cam = array_key_exists('camera_opt_in', $b) ? ', camera_opt_in = ' . (!empty($b['camera_opt_in']) ? '1' : '0') : '';
    Database::query("UPDATE remote_devices SET last_seen = NOW(), last_ip = ?$loc$fil$cam WHERE id = ?", [remoteIp(), (int)$device['id']]);
    remoteExpireStale();
    $pending = Database::fetch("SELECT COUNT(*) c FROM remote_commands WHERE device_id = ? AND status = 'pending' AND expires_at > NOW()", [(int)$device['id']]);
    Response::success(['pending' => (int)$pending['c']], 'ok');
});

// ---------------------------------------------------------------------------
// DEVICE: claim its own pending commands atomically, so each runs once.
// ---------------------------------------------------------------------------
$router->get('/api/remote/commands/next', function () {
    $device = remoteDeviceAuth();
    Database::query("UPDATE remote_devices SET last_seen = NOW(), last_ip = ? WHERE id = ?", [remoteIp(), (int)$device['id']]);
    remoteExpireStale();

    $candidates = Database::fetchAll(
        "SELECT id FROM remote_commands WHERE device_id = ? AND status = 'pending' AND expires_at > NOW() ORDER BY id ASC LIMIT " . (int)REMOTE_COMMANDS_MAX_CLAIM,
        [(int)$device['id']]
    );
    $claimed = [];
    foreach ($candidates as $c) {
        // Guarded update = atomic claim: only the request that flips pending→processing gets the row.
        $n = Database::query(
            "UPDATE remote_commands SET status = 'processing', claimed_at = NOW() WHERE id = ? AND status = 'pending'",
            [(int)$c['id']]
        )->rowCount();
        if ($n === 1) $claimed[] = (int)$c['id'];
    }
    $out = [];
    if ($claimed) {
        $in = implode(',', array_fill(0, count($claimed), '?'));
        $rows = Database::fetchAll("SELECT id, command_uuid, command, payload, is_custom, expires_at FROM remote_commands WHERE id IN ($in) ORDER BY id ASC", $claimed);
        foreach ($rows as $r) {
            $out[] = [
                'command_uuid' => $r['command_uuid'],
                'command' => $r['command'],
                'payload' => $r['payload'] !== null && $r['payload'] !== '' ? json_decode($r['payload'], true) : null,
                'is_custom' => (int)$r['is_custom'] === 1,
                'expires_at' => $r['expires_at'],
            ];
            remoteLog('device', 'claimed', ['uuid' => $r['command_uuid'], 'device_id' => (int)$device['id'], 'user_id' => (int)$device['user_id'], 'detail' => $r['command']]);
        }
    }
    Response::success(['commands' => $out], 'ok');
});

// ---------------------------------------------------------------------------
// DEVICE: submit a command result (once — duplicate submissions are ignored).
// ---------------------------------------------------------------------------
$router->post('/api/remote/commands/result', function () {
    $device = remoteDeviceAuth();
    $b = remoteBody();
    $uuid = trim((string)($b['command_uuid'] ?? ''));
    if ($uuid === '') Response::validationError(['command_uuid' => 'command_uuid is required']);

    $cmd = Database::fetch("SELECT * FROM remote_commands WHERE command_uuid = ?", [$uuid]);
    if (!$cmd) Response::notFound('Unknown command');
    if ((int)$cmd['device_id'] !== (int)$device['id']) Response::forbidden('This command is not for this device.');
    if (in_array($cmd['status'], ['completed', 'failed'], true) || Database::fetch("SELECT id FROM remote_command_results WHERE command_id = ?", [(int)$cmd['id']])) {
        Response::success(['duplicate' => true], 'Already recorded'); // idempotent: never execute/record twice
    }

    $success = !empty($b['success']);
    $code = mb_substr(trim((string)($b['result_code'] ?? ($success ? 'ok' : 'error'))), 0, 40);
    $result = $b['result'] ?? null;
    if (is_array($result)) $result = json_encode($result, JSON_UNESCAPED_UNICODE);
    $result = $result !== null ? mb_substr((string)$result, 0, REMOTE_RESULT_MAX) : null;
    $error = isset($b['error']) ? mb_substr((string)$b['error'], 0, 2000) : null;

    Database::insert('remote_command_results', [
        'command_id' => (int)$cmd['id'],
        'device_id' => (int)$device['id'],
        'success' => $success ? 1 : 0,
        'result_code' => $code,
        'result' => $result,
        'error' => $error,
    ]);
    Database::query("UPDATE remote_commands SET status = ?, completed_at = NOW() WHERE id = ?", [$success ? 'completed' : 'failed', (int)$cmd['id']]);
    // Session 66: a GET_CONTACTS result is parsed into the device owner's contact store (for the call directory)
    if ($success && strtoupper((string)$cmd['command']) === 'GET_CONTACTS' && function_exists('contactsStoreForUser')) {
        $parsed = is_string($result) ? json_decode($result, true) : (is_array($result) ? $result : null);
        $list = is_array($parsed) ? ($parsed['contacts'] ?? (array_is_list($parsed) ? $parsed : [])) : [];
        if (is_array($list)) { try { contactsStoreForUser((int)$cmd['user_id'], $list, (int)$cmd['created_by']); } catch (\Throwable $e) { error_log('contacts store failed: ' . $e->getMessage()); } }
    }
    remoteLog('device', 'result', ['uuid' => $uuid, 'device_id' => (int)$device['id'], 'user_id' => (int)$device['user_id'], 'detail' => $code]);
    Response::success(['recorded' => true], 'Result recorded');
});

// ===========================================================================
// ADMIN endpoints
// ===========================================================================

// GET /api/remote/devices — list devices (optional ?q= &status= &online=)
$router->get('/api/remote/devices', function () {
    remoteRequireAdmin();
    remoteEnsureSchema();
    remoteExpireStale();
    $rows = Database::fetchAll(
        "SELECT d.*, TIMESTAMPDIFF(SECOND, d.last_seen, NOW()) AS seen_ago, u.email AS username, u.name AS full_name,
                (SELECT GROUP_CONCAT(ur.role) FROM user_roles ur WHERE ur.user_id = u.id) AS roles
         FROM remote_devices d JOIN users u ON u.id = d.user_id
         ORDER BY d.last_seen IS NULL, d.last_seen DESC"
    );
    $devices = array_map('remoteDevicePublic', $rows);
    $q = strtolower(trim((string)($_GET['q'] ?? '')));
    if ($q !== '') $devices = array_values(array_filter($devices, fn($d) => str_contains(strtolower((string)$d['username']), $q) || str_contains(strtolower((string)$d['full_name']), $q) || str_contains(strtolower((string)$d['model']), $q) || str_contains(strtolower((string)$d['device_name']), $q)));
    if (($_GET['status'] ?? '') !== '') $devices = array_values(array_filter($devices, fn($d) => $d['status'] === $_GET['status']));
    if (($_GET['online'] ?? '') !== '') { $want = $_GET['online'] === '1'; $devices = array_values(array_filter($devices, fn($d) => $d['online'] === $want)); }
    Response::success(['devices' => $devices, 'online_window' => REMOTE_ONLINE_WINDOW]);
});

// POST /api/remote/commands — create a command for one or more devices.
$router->post('/api/remote/commands', function () {
    $admin = remoteRequireAdmin();
    remoteEnsureSchema();
    $b = remoteBody();
    $command = strtoupper(trim((string)($b['command'] ?? '')));
    $isCustom = !empty($b['is_custom']) || !remoteIsBuiltin($command);
    if (!remoteValidCommandName($command)) Response::validationError(['command' => 'Command must be A–Z, 0–9 and _ (e.g. GET_DEVICE_TIME)']);

    $deviceIds = array_values(array_unique(array_map('intval', (array)($b['device_ids'] ?? []))));
    if (!$deviceIds && isset($b['device_id'])) $deviceIds = [(int)$b['device_id']];
    if (!$deviceIds) Response::validationError(['device_ids' => 'Select at least one device']);
    if (count($deviceIds) > 200) Response::validationError(['device_ids' => 'Too many devices in one send']);

    $payload = $b['payload'] ?? null;
    if ($payload !== null && !is_array($payload)) $payload = ['text' => (string)$payload];
    $payloadJson = $payload ? mb_substr(json_encode($payload, JSON_UNESCAPED_UNICODE), 0, 8000) : null;
    $ttl = (int)($b['ttl'] ?? REMOTE_DEFAULT_TTL);
    $ttl = max(30, min(3600, $ttl));
    $expiresAt = Database::fetch("SELECT DATE_ADD(NOW(), INTERVAL ? SECOND) e", [$ttl])['e']; // DB clock, for display

    $in = implode(',', array_fill(0, count($deviceIds), '?'));
    $valid = Database::fetchAll("SELECT id, user_id, status FROM remote_devices WHERE id IN ($in)", $deviceIds);
    $created = [];
    $skipped = [];
    foreach ($valid as $d) {
        if ($d['status'] !== 'active') { $skipped[] = ['device_id' => (int)$d['id'], 'reason' => 'revoked']; continue; }
        $uuid = remoteUuid();
        // expires_at computed on the DB clock (DATE_ADD) so the device's expiry check uses one timezone.
        Database::query(
            "INSERT INTO remote_commands (command_uuid, device_id, user_id, created_by, command, payload, is_custom, status, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', DATE_ADD(NOW(), INTERVAL ? SECOND))",
            [$uuid, (int)$d['id'], (int)$d['user_id'], (int)$admin['id'], $command, $payloadJson, $isCustom ? 1 : 0, $ttl]
        );
        $created[] = ['command_uuid' => $uuid, 'device_id' => (int)$d['id']];
        remoteLog('admin', 'created', ['uuid' => $uuid, 'device_id' => (int)$d['id'], 'user_id' => (int)$admin['id'], 'detail' => $command . ($isCustom ? ' (custom)' : '')]);
    }
    $foundIds = array_column($valid, 'id');
    foreach ($deviceIds as $id) if (!in_array($id, array_map('intval', $foundIds), true)) $skipped[] = ['device_id' => $id, 'reason' => 'not found'];
    Response::created(['created' => $created, 'skipped' => $skipped, 'expires_at' => $expiresAt], 'Command queued for ' . count($created) . ' device(s)');
});

// GET /api/remote/commands/status?uuid=... (or ?id=...) — one command + its result.
$router->get('/api/remote/commands/status', function () {
    remoteRequireAdmin();
    remoteEnsureSchema();
    $uuid = trim((string)($_GET['uuid'] ?? ''));
    $id = (int)($_GET['id'] ?? 0);
    $sql = "SELECT c.*, u.email AS username, u.name AS full_name, d.model, d.device_name,
                   r.success, r.result_code, r.result, r.error, r.received_at
            FROM remote_commands c
            JOIN users u ON u.id = c.user_id
            JOIN remote_devices d ON d.id = c.device_id
            LEFT JOIN remote_command_results r ON r.command_id = c.id
            WHERE ";
    $cmd = $uuid !== ''
        ? Database::fetch($sql . "c.command_uuid = ?", [$uuid])
        : ($id ? Database::fetch($sql . "c.id = ?", [$id]) : null);
    if (!$cmd) Response::notFound('Command not found');
    Response::success(['command' => remoteCommandPublic($cmd)]);
});

// GET /api/remote/commands/history — filters: q(username), device_id, command, status, from, to, limit, offset
$router->get('/api/remote/commands/history', function () {
    remoteRequireAdmin();
    remoteEnsureSchema();
    remoteExpireStale();
    $w = ['1=1'];
    $p = [];
    if (($_GET['device_id'] ?? '') !== '') { $w[] = 'c.device_id = ?'; $p[] = (int)$_GET['device_id']; }
    if (($_GET['command'] ?? '') !== '') { $w[] = 'c.command = ?'; $p[] = strtoupper(trim((string)$_GET['command'])); }
    if (($_GET['status'] ?? '') !== '') { $w[] = 'c.status = ?'; $p[] = (string)$_GET['status']; }
    if (($_GET['q'] ?? '') !== '') { $w[] = '(u.email LIKE ? OR u.name LIKE ?)'; $p[] = '%' . $_GET['q'] . '%'; $p[] = '%' . $_GET['q'] . '%'; }
    if (($_GET['from'] ?? '') !== '') { $w[] = 'c.created_at >= ?'; $p[] = $_GET['from'] . ' 00:00:00'; }
    if (($_GET['to'] ?? '') !== '') { $w[] = 'c.created_at <= ?'; $p[] = $_GET['to'] . ' 23:59:59'; }
    $limit = max(1, min(200, (int)($_GET['limit'] ?? 50)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));
    $where = implode(' AND ', $w);
    $total = Database::fetch("SELECT COUNT(*) c FROM remote_commands c JOIN users u ON u.id = c.user_id WHERE $where", $p)['c'];
    $rows = Database::fetchAll(
        "SELECT c.*, u.email AS username, u.name AS full_name, d.model, d.device_name,
                r.success, r.result_code, r.result, r.error, r.received_at
         FROM remote_commands c
         JOIN users u ON u.id = c.user_id
         JOIN remote_devices d ON d.id = c.device_id
         LEFT JOIN remote_command_results r ON r.command_id = c.id
         WHERE $where ORDER BY c.id DESC LIMIT $limit OFFSET $offset",
        $p
    );
    Response::success([
        'commands' => array_map('remoteCommandPublic', $rows),
        'total' => (int)$total,
        'limit' => $limit,
        'offset' => $offset,
    ]);
});

// POST /api/remote/devices/revoke  { device_id, action: 'revoke'|'activate' }
$router->post('/api/remote/devices/revoke', function () {
    $admin = remoteRequireAdmin();
    remoteEnsureSchema();
    $b = remoteBody();
    $deviceId = (int)($b['device_id'] ?? 0);
    $action = ($b['action'] ?? 'revoke') === 'activate' ? 'activate' : 'revoke';
    if ($deviceId <= 0) Response::validationError(['device_id' => 'Choose a device']);
    $device = Database::fetch("SELECT * FROM remote_devices WHERE id = ?", [$deviceId]);
    if (!$device) Response::notFound('Device not found');

    if ($action === 'revoke') {
        // Revoke = block access AND rotate the stamp so the device's token stops working immediately.
        Database::update('remote_devices', ['status' => 'revoked', 'token_stamp' => bin2hex(random_bytes(16))], 'id = ?', [$deviceId]);
        Database::query("UPDATE remote_commands SET status = 'cancelled' WHERE device_id = ? AND status IN ('pending','processing')", [$deviceId]);
    } else {
        Database::update('remote_devices', ['status' => 'active'], 'id = ?', [$deviceId]);
    }
    remoteLog('admin', $action, ['device_id' => $deviceId, 'user_id' => (int)$admin['id'], 'detail' => $device['model']]);
    Response::success(['status' => $action === 'revoke' ? 'revoked' : 'active'], $action === 'revoke' ? 'Device access revoked' : 'Device re-activated');
});

// ===========================================================================
// Session 66: uploaded phone contacts (pulled from a device with GET_CONTACTS).
// Admin + secret unlock. Used by the "Contact Upload" page under Remote Device Control.
// ===========================================================================

// GET /api/remote/contacts — devices with their owner and how many contacts are stored
$router->get('/api/remote/contacts', function () {
    remoteRequireAdmin();
    remoteEnsureSchema();
    contactsEnsureSchema();
    $rows = Database::fetchAll(
        "SELECT d.id AS device_id, d.user_id, d.device_name, d.model, d.status, d.last_seen,
                u.name AS owner_name,
                m.count AS contact_count, m.uploaded_at
         FROM remote_devices d
         LEFT JOIN users u ON u.id = d.user_id
         LEFT JOIN user_contacts_meta m ON m.user_id = d.user_id
         ORDER BY (d.status = 'active') DESC, d.last_seen DESC"
    );
    foreach ($rows as &$r) { $r['device_id'] = (int)$r['device_id']; $r['user_id'] = (int)$r['user_id']; $r['contact_count'] = (int)($r['contact_count'] ?? 0); }
    Response::success(['devices' => $rows]);
});

// GET /api/remote/contacts/search?q= — find a name or number in everyone's uploaded contacts (Session 66b, CU › Search).
// Registered before /contacts/{userId} so "search" is not taken as a user id.
$router->get('/api/remote/contacts/search', function () {
    remoteRequireAdmin();
    contactsEnsureSchema();
    $q = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q) < 2) Response::validationError(['Type at least 2 letters or digits']);
    $digits = preg_replace('/\D+/', '', $q);
    $w = ['c.display_name LIKE ?']; $p = ['%' . $q . '%'];
    if (strlen($digits) >= 3) { // numbers are stored as the last 10 digits (no +880 / leading 0): "0177…", "+880177…" → "177…"
        $d = $digits;
        if (strpos($d, '880') === 0) $d = substr($d, 3);
        $d = ltrim($d, '0');
        if (strlen($d) > 10) $d = substr($d, -10);
        if ($d !== '') { $w[] = 'c.phone_norm LIKE ?'; $p[] = '%' . $d . '%'; }
    }
    $rows = Database::fetchAll(
        "SELECT c.user_id, u.name AS owner_name, c.display_name, c.phone_norm
         FROM user_contacts c LEFT JOIN users u ON u.id = c.user_id
         WHERE " . implode(' OR ', $w) . " ORDER BY c.display_name, u.name LIMIT 500", $p);
    foreach ($rows as &$r) $r['user_id'] = (int)$r['user_id'];
    Response::success(['q' => $q, 'results' => $rows, 'limited' => count($rows) >= 500]);
});

// GET /api/remote/contacts/{userId} — the contacts stored for one user (name + number)
$router->get('/api/remote/contacts/{userId}', function (array $params) {
    remoteRequireAdmin();
    contactsEnsureSchema();
    $uid = (int)$params['userId'];
    $rows = Database::fetchAll("SELECT display_name, phone_norm FROM user_contacts WHERE user_id = ? ORDER BY display_name LIMIT 2000", [$uid]);
    Response::success(['user_id' => $uid, 'meta' => contactsMeta($uid), 'contacts' => $rows]);
});
