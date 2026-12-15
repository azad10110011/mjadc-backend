<?php

// Audio / video calls (Session 40) — student ↔ teacher and teacher/staff ↔ teacher/staff.
//  - A call belongs to a message conversation (msg_threads): the same people who may message each other
//    may call (same freeze rules). Admin switches calls on/off and allows video per type
//    ('st' = student ↔ teacher, 'staff' = teacher/staff ↔ teacher/staff).
//  - Media goes phone ↔ phone (WebRTC). This server only passes the setup messages ("signals":
//    offer / answer / ICE candidates) by short polling — no websockets needed on shared hosting.
//  - A TURN relay (Metered.ca app + API key, or any TURN server) makes calls connect on mobile data.
//    The key is kept in table call_config (NOT site_settings, which is public) and never sent to browsers;
//    only the short-lived ICE server list is.
//  - Each finished call leaves a line in the conversation ("📞 Missed audio call", "📹 Video call · 3:12")
//    and a row in call_sessions (admin › Call Log). Nothing is recorded.
// Fixed paths are registered before /{id} paths (the router takes the first match).

if (!function_exists('callEnsureSchema')) {

    define('CALL_RING_SECONDS', 45);
    define('CALL_LOST_SECONDS', 30);

    function callEnsureSchema(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        if (function_exists('msgEnsureSchema')) msgEnsureSchema();
        Database::query(
            "CREATE TABLE IF NOT EXISTS call_sessions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                thread_id INT NOT NULL,
                call_type VARCHAR(10) NOT NULL DEFAULT 'st',
                caller_user_id INT NOT NULL,
                callee_user_id INT NOT NULL,
                media VARCHAR(10) NOT NULL DEFAULT 'audio',
                status VARCHAR(12) NOT NULL DEFAULT 'ringing',
                end_reason VARCHAR(20) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                answered_at TIMESTAMP NULL DEFAULT NULL,
                ended_at TIMESTAMP NULL DEFAULT NULL,
                caller_seen TIMESTAMP NULL DEFAULT NULL,
                callee_seen TIMESTAMP NULL DEFAULT NULL,
                KEY idx_call_callee (callee_user_id, status),
                KEY idx_call_caller (caller_user_id, status),
                KEY idx_call_thread (thread_id),
                KEY idx_call_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        Database::query(
            "CREATE TABLE IF NOT EXISTS call_signals (
                id INT AUTO_INCREMENT PRIMARY KEY,
                call_id INT NOT NULL,
                from_user_id INT NOT NULL,
                to_user_id INT NOT NULL,
                type VARCHAR(10) NOT NULL,
                payload MEDIUMTEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY idx_sig_call (call_id, to_user_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        Database::query(
            "CREATE TABLE IF NOT EXISTS call_config (
                k VARCHAR(40) PRIMARY KEY,
                v MEDIUMTEXT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    function callConfigGet(string $k)
    {
        $r = Database::fetch("SELECT v FROM call_config WHERE k = ?", [$k]);
        return $r ? json_decode((string)$r['v'], true) : null;
    }

    function callConfigSet(string $k, $v): void
    {
        Database::query(
            "INSERT INTO call_config (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)",
            [$k, json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
        );
    }

    /** Admin settings with defaults: calls on, video allowed, no TURN. */
    function callSettings(): array
    {
        $v = callConfigGet('settings');
        $v = is_array($v) ? $v : [];
        $out = [];
        foreach (['st', 'staff'] as $t) {
            $s = is_array($v[$t] ?? null) ? $v[$t] : [];
            $out[$t] = ['enabled' => array_key_exists('enabled', $s) ? (bool)$s['enabled'] : true, 'video' => array_key_exists('video', $s) ? (bool)$s['video'] : true];
        }
        $turn = is_array($v['turn'] ?? null) ? $v['turn'] : [];
        $mode = in_array($turn['mode'] ?? '', ['none', 'metered', 'custom'], true) ? $turn['mode'] : 'none';
        $out['turn'] = [
            'mode' => $mode,
            'metered_domain' => (string)($turn['metered_domain'] ?? ''),
            'metered_key' => (string)($turn['metered_key'] ?? ''),
            'urls' => (string)($turn['urls'] ?? ''),
            'username' => (string)($turn['username'] ?? ''),
            'credential' => (string)($turn['credential'] ?? ''),
        ];
        return $out;
    }

    /** ICE servers for a call: free public STUN + the admin's TURN (Metered list cached for 1 hour). */
    function callIceServers(bool $fresh = false): array
    {
        $stun = [['urls' => ['stun:stun.l.google.com:19302', 'stun:stun1.l.google.com:19302']]];
        $turn = callSettings()['turn'];
        if ($turn['mode'] === 'custom' && $turn['urls'] !== '') {
            $urls = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $turn['urls']))));
            if ($urls) $stun[] = ['urls' => $urls, 'username' => $turn['username'], 'credential' => $turn['credential']];
            return $stun;
        }
        if ($turn['mode'] === 'metered' && $turn['metered_domain'] !== '' && $turn['metered_key'] !== '') {
            $cache = callConfigGet('ice_cache');
            if (!$fresh && is_array($cache) && ($cache['expires'] ?? 0) > time() && !empty($cache['servers'])) {
                return array_merge($stun, $cache['servers']);
            }
            $servers = callFetchMetered($turn['metered_domain'], $turn['metered_key']);
            if ($servers) {
                callConfigSet('ice_cache', ['expires' => time() + 3600, 'servers' => $servers]);
                return array_merge($stun, $servers);
            }
            if (is_array($cache) && !empty($cache['servers'])) return array_merge($stun, $cache['servers']); // stale beats none
        }
        return $stun;
    }

    /** GET https://<app>.metered.live/api/v1/turn/credentials?apiKey=… → ICE server list (or [] on failure). */
    function callFetchMetered(string $domain, string $key): array
    {
        $domain = strtolower(trim(preg_replace('#^https?://#i', '', $domain), '/ '));
        if (!preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*$/', $domain)) return [];
        if (strpos($domain, '.') === false) $domain .= '.metered.live';
        $url = "https://$domain/api/v1/turn/credentials?apiKey=" . rawurlencode($key);
        $body = false;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code !== 200) $body = false;
        } else {
            $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 6]]));
        }
        $list = $body ? json_decode((string)$body, true) : null;
        if (!is_array($list)) return [];
        $out = [];
        foreach ($list as $s) {
            if (!is_array($s) || empty($s['urls'])) continue;
            $e = ['urls' => $s['urls']];
            if (isset($s['username'])) $e['username'] = (string)$s['username'];
            if (isset($s['credential'])) $e['credential'] = (string)$s['credential'];
            $out[] = $e;
        }
        return $out;
    }

    /** Why $user may not call in this thread right now (null = may call). */
    function callBlockedReason(array $user, array $t, string $media): ?string
    {
        $type = $t['is_staff'] ? 'staff' : 'st';
        $s = callSettings()[$type];
        if (!$s['enabled']) return 'Calls are turned off by the admin.';
        if ($media === 'video' && !$s['video']) return 'Video calls are turned off by the admin. You can make an audio call.';
        $reason = msgFrozenReason($user, $t['my_side']);
        if ($reason !== null) return $reason;
        $uid = (int)$user['id'];
        $other = $t['slot'] === 'student' ? (int)$t['teacher_user_id'] : (int)$t['student_user_id'];
        if ($t['is_staff']) {
            if (!msgIsStaff($user) || !msgColleagues($uid, [$other])) return 'This person is no longer an active teacher or staff member.';
        } elseif ($t['my_side'] === 'student') {
            $st = msgStudentRow($uid);
            if (!$st || msgTeacherOfStudent($st, (int)$t['teacher_user_id']) === null) return 'This teacher no longer teaches one of your subjects.';
        }
        return null;
    }

    /** Close ringing calls nobody answered and active calls whose other side vanished. */
    function callExpireStale(): void
    {
        foreach (Database::fetchAll(
            "SELECT * FROM call_sessions WHERE (status = 'ringing' AND created_at < DATE_SUB(NOW(), INTERVAL " . CALL_RING_SECONDS . " SECOND))
                OR (status = 'active' AND (LEAST(COALESCE(caller_seen, answered_at), COALESCE(callee_seen, answered_at)) < DATE_SUB(NOW(), INTERVAL " . CALL_LOST_SECONDS . " SECOND)))
             LIMIT 50"
        ) as $c) {
            callFinish($c, $c['status'] === 'ringing' ? 'missed' : 'ended', $c['status'] === 'ringing' ? 'no_answer' : 'lost');
        }
        // the caller closed the app / lost the network while it was still ringing
        foreach (Database::fetchAll(
            "SELECT * FROM call_sessions WHERE status = 'ringing' AND caller_seen < DATE_SUB(NOW(), INTERVAL 15 SECOND) LIMIT 50"
        ) as $c) {
            callFinish($c, 'cancelled', 'caller_left');
        }
        // tidy: setup messages are only needed while a call is being set up
        if (random_int(1, 50) === 1) Database::query("DELETE FROM call_signals WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");
    }

    /** Move a call to a final status (once), drop its signals, write the line in the conversation. */
    function callFinish(array $c, string $status, string $reason): void
    {
        $n = Database::query(
            "UPDATE call_sessions SET status = ?, end_reason = ?, ended_at = NOW() WHERE id = ? AND status IN ('ringing', 'active')",
            [$status, $reason, (int)$c['id']]
        )->rowCount();
        if (!$n) return; // someone else finished it first
        Database::query("DELETE FROM call_signals WHERE call_id = ?", [(int)$c['id']]);
        $c = Database::fetch("SELECT * FROM call_sessions WHERE id = ?", [(int)$c['id']]) ?: $c;
        $video = $c['media'] === 'video';
        $icon = $video ? '📹' : '📞';
        $what = $video ? 'video call' : 'audio call';
        if ($c['answered_at']) {
            $secs = max(0, strtotime((string)$c['ended_at']) - strtotime((string)$c['answered_at']));
            $body = $icon . ' ' . ucfirst($what) . ' · ' . sprintf('%d:%02d', intdiv($secs, 60), $secs % 60);
        } elseif ($status === 'rejected') {
            $body = $icon . ' ' . ucfirst($what) . ' declined';
        } elseif ($status === 'cancelled') {
            $body = $icon . ' ' . ucfirst($what) . ' — no answer';
        } else {
            $body = $icon . ' Missed ' . $what;
        }
        try {
            $t = Database::fetch("SELECT * FROM msg_threads WHERE id = ?", [(int)$c['thread_id']]);
            if (!$t) return;
            $callerUid = (int)$c['caller_user_id'];
            $role = ($t['thread_type'] ?? 'st') === 'staff' ? 'staff' : ((int)$t['student_user_id'] === $callerUid ? 'student' : 'teacher');
            $mid = (int)Database::insert('msg_messages', [
                'thread_id' => (int)$t['id'], 'sender_user_id' => $callerUid, 'sender_role' => $role, 'kind' => 'call', 'body' => $body,
            ]);
            $col = (int)$t['student_user_id'] === $callerUid ? 'student_last_read' : 'teacher_last_read';
            Database::query(
                "UPDATE msg_threads SET last_message_at = NOW(), last_preview = ?, $col = GREATEST($col, ?) WHERE id = ?",
                [mb_substr($body, 0, 150), $mid, (int)$t['id']]
            );
            if (!$c['answered_at'] && $status !== 'rejected') {
                msgPush((int)$c['callee_user_id'], $callerUid, 'Missed call', $body);
            }
        } catch (\Throwable $e) { error_log('callFinish log failed: ' . $e->getMessage()); }
    }

    /** The call if $user takes part in it (adds 'me' = caller|callee and 'other_user_id'); exits otherwise. */
    function callForParticipant(array $user, int $id): array
    {
        $c = Database::fetch("SELECT * FROM call_sessions WHERE id = ?", [$id]);
        if (!$c) Response::notFound('Call not found');
        $uid = (int)$user['id'];
        if ((int)$c['caller_user_id'] === $uid) { $c['me'] = 'caller'; $c['other_user_id'] = (int)$c['callee_user_id']; }
        elseif ((int)$c['callee_user_id'] === $uid) { $c['me'] = 'callee'; $c['other_user_id'] = (int)$c['caller_user_id']; }
        else Response::forbidden('This is not your call.');
        return $c;
    }

    function callUserName(int $uid): string
    {
        $t = Database::fetch("SELECT name FROM teachers WHERE user_id = ? LIMIT 1", [$uid]) ?: Database::fetch("SELECT name FROM staff WHERE user_id = ? LIMIT 1", [$uid]);
        if ($t && $t['name']) return (string)$t['name'];
        $u = Database::fetch("SELECT name FROM users WHERE id = ?", [$uid]);
        return (string)($u['name'] ?? '');
    }

    function callOut(array $c): array
    {
        return [
            'id' => (int)$c['id'], 'thread_id' => (int)$c['thread_id'], 'type' => $c['call_type'], 'media' => $c['media'],
            'status' => $c['status'], 'end_reason' => $c['end_reason'], 'me' => $c['me'] ?? null,
            'caller_user_id' => (int)$c['caller_user_id'], 'callee_user_id' => (int)$c['callee_user_id'],
            'other_name' => isset($c['other_user_id']) ? callUserName((int)$c['other_user_id']) : null,
            'created_at' => $c['created_at'], 'answered_at' => $c['answered_at'], 'ended_at' => $c['ended_at'],
        ];
    }

    function callRoles(): array
    {
        return array_merge(['student'], MSG_STAFF_ROLES);
    }
}

// ================================================================= participants

// GET /api/calls/config — which call types / video are allowed (for showing the call buttons)
$router->get('/api/calls/config', function () {
    Auth::requireAnyRole(callRoles());
    callEnsureSchema();
    $s = callSettings();
    Response::success(['st' => $s['st'], 'staff' => $s['staff'], 'ring_seconds' => CALL_RING_SECONDS]);
});

// GET /api/calls/poll — calls ringing for me right now (the app/site polls this while open)
$router->get('/api/calls/poll', function () {
    $user = Auth::requireAnyRole(callRoles());
    callEnsureSchema();
    callExpireStale();
    $uid = (int)$user['id'];
    $rows = Database::fetchAll(
        "SELECT * FROM call_sessions WHERE callee_user_id = ? AND status = 'ringing' ORDER BY id DESC LIMIT 3",
        [$uid]
    );
    Response::success(['incoming' => array_map(function ($c) {
        $c['me'] = 'callee'; $c['other_user_id'] = (int)$c['caller_user_id'];
        return callOut($c);
    }, $rows)]);
});

// POST /api/calls {thread_id, media: audio|video} — start a call in one of my conversations
$router->post('/api/calls', function () {
    $user = Auth::requireAnyRole(callRoles());
    callEnsureSchema();
    callExpireStale();
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $media = ($data['media'] ?? 'audio') === 'video' ? 'video' : 'audio';
    $t = msgThreadForParticipant($user, (int)($data['thread_id'] ?? 0));
    $reason = callBlockedReason($user, $t, $media);
    if ($reason !== null) Response::forbidden($reason);
    $uid = (int)$user['id'];
    $other = $t['slot'] === 'student' ? (int)$t['teacher_user_id'] : (int)$t['student_user_id'];

    if (Database::fetch("SELECT id FROM call_sessions WHERE caller_user_id = ? AND status IN ('ringing', 'active') LIMIT 1", [$uid])
        || Database::fetch("SELECT id FROM call_sessions WHERE callee_user_id = ? AND status = 'active' LIMIT 1", [$uid])) {
        Response::error('You are already in a call.', 409);
    }
    if (Database::fetch(
        "SELECT id FROM call_sessions WHERE status IN ('ringing', 'active') AND (caller_user_id = ? OR callee_user_id = ?) LIMIT 1",
        [$other, $other]
    )) {
        Response::error('The other person is on another call. Please try again later.', 409);
    }
    $id = Database::insert('call_sessions', [
        'thread_id' => (int)$t['id'], 'call_type' => $t['is_staff'] ? 'staff' : 'st', 'caller_user_id' => $uid, 'callee_user_id' => $other,
        'media' => $media, 'status' => 'ringing',
    ]);
    Database::query("UPDATE call_sessions SET caller_seen = NOW() WHERE id = ?", [(int)$id]);
    $name = callUserName($uid) ?: ($user['name'] ?? 'Someone');
    msgPush($other, $uid, 'Incoming ' . ($media === 'video' ? 'video' : 'audio') . ' call', $name . ' is calling you — open the app to answer.');
    $c = Database::fetch("SELECT * FROM call_sessions WHERE id = ?", [(int)$id]);
    $c['me'] = 'caller'; $c['other_user_id'] = $other;
    Response::created(['call' => callOut($c), 'ice_servers' => callIceServers()], 'Calling…');
});

// POST /api/calls/{id}/answer — callee picks up
$router->post('/api/calls/{id}/answer', function (array $params) {
    $user = Auth::requireAnyRole(callRoles());
    callEnsureSchema();
    callExpireStale();
    $c = callForParticipant($user, (int)$params['id']);
    if ($c['me'] !== 'callee') Response::forbidden('Only the person being called can answer.');
    $n = Database::query(
        "UPDATE call_sessions SET status = 'active', answered_at = NOW(), callee_seen = NOW(), caller_seen = GREATEST(COALESCE(caller_seen, NOW()), NOW() - INTERVAL 5 SECOND)
         WHERE id = ? AND status = 'ringing'",
        [(int)$c['id']]
    )->rowCount();
    if (!$n) Response::error('This call has ended.', 410);
    $c = callForParticipant($user, (int)$params['id']);
    Response::success(['call' => callOut($c), 'ice_servers' => callIceServers()]);
});

// POST /api/calls/{id}/reject — callee declines
$router->post('/api/calls/{id}/reject', function (array $params) {
    $user = Auth::requireAnyRole(callRoles());
    callEnsureSchema();
    $c = callForParticipant($user, (int)$params['id']);
    if ($c['me'] === 'callee' && $c['status'] === 'ringing') callFinish($c, 'rejected', 'declined');
    Response::success(null, 'Declined');
});

// POST /api/calls/{id}/end {reason?} — hang up (caller while ringing = cancel)
$router->post('/api/calls/{id}/end', function (array $params) {
    $user = Auth::requireAnyRole(callRoles());
    callEnsureSchema();
    $c = callForParticipant($user, (int)$params['id']);
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $reason = preg_replace('/[^a-z_]/', '', (string)($data['reason'] ?? 'hangup')) ?: 'hangup';
    if ($c['status'] === 'ringing') {
        callFinish($c, $c['me'] === 'caller' ? 'cancelled' : 'rejected', $c['me'] === 'caller' ? 'cancelled' : 'declined');
    } elseif ($c['status'] === 'active') {
        callFinish($c, 'ended', substr($reason, 0, 20));
    }
    Response::success(null, 'Call ended');
});

// POST /api/calls/{id}/signal {type: offer|answer|ice, payload} — WebRTC setup message for the other side
$router->post('/api/calls/{id}/signal', function (array $params) {
    $user = Auth::requireAnyRole(callRoles());
    callEnsureSchema();
    $c = callForParticipant($user, (int)$params['id']);
    if (!in_array($c['status'], ['ringing', 'active'], true)) Response::error('This call has ended.', 410);
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $type = (string)($data['type'] ?? '');
    if (!in_array($type, ['offer', 'answer', 'ice'], true)) Response::validationError(['type' => 'Unknown signal']);
    $payload = json_encode($data['payload'] ?? null, JSON_UNESCAPED_SLASHES);
    if (strlen((string)$payload) > 60000) Response::validationError(['payload' => 'Signal too large']);
    Database::insert('call_signals', [
        'call_id' => (int)$c['id'], 'from_user_id' => (int)$user['id'], 'to_user_id' => (int)$c['other_user_id'], 'type' => $type, 'payload' => $payload,
    ]);
    Response::success(null);
});

// GET /api/calls/{id}/signals?after=<signal id> — new setup messages for me + call status (also my heartbeat)
$router->get('/api/calls/{id}/signals', function (array $params) {
    $user = Auth::requireAnyRole(callRoles());
    callEnsureSchema();
    $c = callForParticipant($user, (int)$params['id']);
    if (in_array($c['status'], ['ringing', 'active'], true)) {
        $col = $c['me'] === 'caller' ? 'caller_seen' : 'callee_seen';
        Database::query("UPDATE call_sessions SET $col = NOW() WHERE id = ?", [(int)$c['id']]);
        callExpireStale();
        $c = callForParticipant($user, (int)$params['id']);
    }
    $after = max(0, (int)($_GET['after'] ?? 0));
    $rows = Database::fetchAll(
        "SELECT id, type, payload FROM call_signals WHERE call_id = ? AND to_user_id = ? AND id > ? ORDER BY id ASC LIMIT 200",
        [(int)$c['id'], (int)$user['id'], $after]
    );
    Response::success([
        'call' => callOut($c),
        'signals' => array_map(fn($r) => ['id' => (int)$r['id'], 'type' => $r['type'], 'payload' => json_decode((string)$r['payload'], true)], $rows),
    ]);
});

// ================================================================= admin

// GET /api/admin/calls/settings — switches + TURN (the key is never sent back, only whether one is saved)
$router->get('/api/admin/calls/settings', function () {
    Auth::requireRole('admin');
    callEnsureSchema();
    $s = callSettings();
    $s['turn']['has_key'] = $s['turn']['metered_key'] !== '';
    $s['turn']['has_credential'] = $s['turn']['credential'] !== '';
    $s['turn']['metered_key'] = '';
    $s['turn']['credential'] = '';
    Response::success($s);
});

// PUT /api/admin/calls/settings {st:{enabled,video}, staff:{enabled,video}, turn:{mode, metered_domain, metered_key?, urls, username, credential?}}
// An empty metered_key / credential keeps the saved one.
$router->put('/api/admin/calls/settings', function () {
    Auth::requireRole('admin');
    callEnsureSchema();
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $cur = callSettings();
    $out = [];
    foreach (['st', 'staff'] as $t) {
        $s = is_array($d[$t] ?? null) ? $d[$t] : [];
        $out[$t] = ['enabled' => !empty($s['enabled']), 'video' => !empty($s['video'])];
    }
    $turn = is_array($d['turn'] ?? null) ? $d['turn'] : [];
    $mode = in_array($turn['mode'] ?? '', ['none', 'metered', 'custom'], true) ? $turn['mode'] : 'none';
    $key = trim((string)($turn['metered_key'] ?? ''));
    $cred = (string)($turn['credential'] ?? '');
    $out['turn'] = [
        'mode' => $mode,
        'metered_domain' => mb_substr(trim((string)($turn['metered_domain'] ?? '')), 0, 120),
        'metered_key' => $key !== '' ? mb_substr($key, 0, 200) : $cur['turn']['metered_key'],
        'urls' => mb_substr(trim((string)($turn['urls'] ?? '')), 0, 500),
        'username' => mb_substr(trim((string)($turn['username'] ?? '')), 0, 200),
        'credential' => $cred !== '' ? mb_substr($cred, 0, 200) : $cur['turn']['credential'],
    ];
    if (!empty($turn['clear_key'])) $out['turn']['metered_key'] = '';
    callConfigSet('settings', $out);
    Database::query("DELETE FROM call_config WHERE k = 'ice_cache'");
    Response::success(null, 'Call settings saved');
});

// POST /api/admin/calls/test-turn — fetch the ICE list now and say what was found
$router->post('/api/admin/calls/test-turn', function () {
    Auth::requireRole('admin');
    callEnsureSchema();
    $mode = callSettings()['turn']['mode'];
    $servers = callIceServers(true);
    $relay = 0;
    foreach ($servers as $s) {
        foreach ((array)$s['urls'] as $u) if (stripos((string)$u, 'turn') === 0) $relay++;
    }
    if ($mode !== 'none' && $relay === 0) {
        Response::error($mode === 'metered' ? 'Could not get TURN servers from Metered — check the app domain and API key.' : 'No turn: / turns: address entered.', 422);
    }
    Response::success(['relay_urls' => $relay, 'mode' => $mode],
        $relay ? "OK — $relay relay (TURN) address" . ($relay === 1 ? '' : 'es') . ' ready.' : 'No TURN relay set: only free STUN is used.');
});

// GET /api/admin/calls/log?q=&type=&status= — every call (latest 500)
$router->get('/api/admin/calls/log', function () {
    Auth::requireRole('admin');
    callEnsureSchema();
    callExpireStale();
    $conds = [];
    $p = [];
    $type = (string)($_GET['type'] ?? '');
    if ($type === 'st' || $type === 'staff') { $conds[] = 'c.call_type = ?'; $p[] = $type; }
    $status = (string)($_GET['status'] ?? '');
    if ($status === 'answered') $conds[] = 'c.answered_at IS NOT NULL';
    elseif ($status === 'missed') $conds[] = "c.answered_at IS NULL AND c.status IN ('missed', 'rejected', 'cancelled')";
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') { $conds[] = '(a.name LIKE ? OR b.name LIKE ?)'; $p[] = "%$q%"; $p[] = "%$q%"; }
    $where = $conds ? 'WHERE ' . implode(' AND ', $conds) : '';
    $rows = Database::fetchAll(
        "SELECT c.*, a.name AS caller_name, b.name AS callee_name
         FROM call_sessions c JOIN users a ON a.id = c.caller_user_id JOIN users b ON b.id = c.callee_user_id
         $where ORDER BY c.id DESC LIMIT 500",
        $p
    );
    Response::success(array_map(function ($r) {
        $secs = $r['answered_at'] && $r['ended_at'] ? max(0, strtotime((string)$r['ended_at']) - strtotime((string)$r['answered_at'])) : null;
        return [
            'id' => (int)$r['id'], 'thread_id' => (int)$r['thread_id'], 'type' => $r['call_type'], 'media' => $r['media'],
            'status' => $r['status'], 'end_reason' => $r['end_reason'],
            'caller' => ['user_id' => (int)$r['caller_user_id'], 'name' => $r['caller_name']],
            'callee' => ['user_id' => (int)$r['callee_user_id'], 'name' => $r['callee_name']],
            'created_at' => $r['created_at'], 'answered_at' => $r['answered_at'], 'ended_at' => $r['ended_at'], 'duration_sec' => $secs,
        ];
    }, $rows));
});
