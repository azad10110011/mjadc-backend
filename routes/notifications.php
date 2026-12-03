<?php

// In-app notification feed for the signed-in user (any role). The companion to the admin sender in
// routes/admin/notifications.php. The mobile app also raises an OS notification via SHOW_NOTIFICATION;
// this feed is the persisted copy a user can re-open and the unread badge in the panel.
//
//   GET  /api/notifications          — my feed (newest first) + unread count
//   GET  /api/notifications/unread   — just the unread count (cheap, for the badge)
//   POST /api/notifications/read     — mark all (or body.ids[]) as read

$router->get('/api/notifications', function () {
    $user = Auth::requireAuth();
    if (function_exists('notifEnsureSchema')) notifEnsureSchema();
    $rows = Database::fetchAll(
        "SELECT n.id, n.title, n.body, n.link, n.created_at, r.read_at
         FROM push_notification_recipients r
         JOIN push_notifications n ON n.id = r.notification_id
         WHERE r.user_id = ?
         ORDER BY n.created_at DESC
         LIMIT 200",
        [(int)$user['id']]
    );
    $unread = 0;
    foreach ($rows as $r) if ($r['read_at'] === null) $unread++;
    Response::success(['items' => $rows, 'unread' => $unread]);
});

$router->get('/api/notifications/unread', function () {
    $user = Auth::requireAuth();
    if (function_exists('notifEnsureSchema')) notifEnsureSchema();
    $row = Database::fetch(
        "SELECT COUNT(*) c FROM push_notification_recipients WHERE user_id = ? AND read_at IS NULL",
        [(int)$user['id']]
    );
    Response::success(['unread' => (int)($row['c'] ?? 0)]);
});

$router->post('/api/notifications/read', function () {
    $user = Auth::requireAuth();
    if (function_exists('notifEnsureSchema')) notifEnsureSchema();
    $b = json_decode(file_get_contents('php://input'), true) ?: [];
    $ids = array_values(array_filter(array_map('intval', (array)($b['ids'] ?? []))));
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        Database::query(
            "UPDATE push_notification_recipients SET read_at = NOW()
             WHERE user_id = ? AND read_at IS NULL AND notification_id IN ($in)",
            array_merge([(int)$user['id']], $ids)
        );
    } else {
        Database::query(
            "UPDATE push_notification_recipients SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL",
            [(int)$user['id']]
        );
    }
    Response::success(null, 'Marked as read');
});
