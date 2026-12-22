<?php
// Session 65: unlock / check / lock the hidden admin section (Remote Device Control + Remote File Manager).
//   GET    /api/admin/secret-unlock   → { unlocked, seconds }
//   POST   /api/admin/secret-unlock   → unlock this login for SECRET_UNLOCK_MINUTES
//   DELETE /api/admin/secret-unlock   → lock again now

$router->get('/api/admin/secret-unlock', function () {
    $user = Auth::requireRole('admin');
    $s = secretUnlockSeconds((int)$user['id']);
    Response::success(['unlocked' => $s > 0, 'seconds' => $s]);
});

$router->post('/api/admin/secret-unlock', function () {
    $user = Auth::requireRole('admin');
    secretUnlockEnsure();
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    Database::query(
        "INSERT INTO admin_secret_unlocks (user_id, token_hash, unlocked_at, unlocked_until, ip)
         VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL " . SECRET_UNLOCK_MINUTES . " MINUTE), ?)
         ON DUPLICATE KEY UPDATE token_hash = VALUES(token_hash), unlocked_at = VALUES(unlocked_at),
                                 unlocked_until = VALUES(unlocked_until), ip = VALUES(ip)",
        [(int)$user['id'], secretUnlockTokenHash(), $ip]
    );
    error_log('[secret-unlock] admin user ' . (int)$user['id'] . ' unlocked the remote section from ' . $ip);
    Response::success(['unlocked' => true, 'seconds' => SECRET_UNLOCK_MINUTES * 60]);
});

$router->delete('/api/admin/secret-unlock', function () {
    $user = Auth::requireRole('admin');
    secretUnlockEnsure();
    Database::query("DELETE FROM admin_secret_unlocks WHERE user_id = ?", [(int)$user['id']]);
    Response::success(['unlocked' => false, 'seconds' => 0]);
});
