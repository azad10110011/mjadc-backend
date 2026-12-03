<?php

// Push Notifications — admin sends a message / notice link to teachers and/or students.
// Delivery is twofold:
//   1) A persisted in-app feed (notifications + push_notification_recipients) every recipient can open
//      in their panel ("Notifications"), with read tracking.
//   2) A system (OS) push on the mobile app by fanning out the existing builtin SHOW_NOTIFICATION
//      command into the remote command queue for each recipient's active device(s). No Firebase —
//      the device raises the notification the next time it polls (expiry is long so offline
//      devices still receive it on their next poll).
//
//   Admin endpoints (admin JWT):
//     GET  /api/admin/notifications               — send history with counts
//     GET  /api/admin/notifications/audience       — pickable teachers / students (?role=teacher|student&q=)
//     POST /api/admin/notifications                — send to a target
//     GET  /api/admin/notifications/{id}/recipients — who got one (read status)

$notifAdminMw = function () { Auth::requireRole('admin'); };

function notifBody(): array
{
    return json_decode(file_get_contents('php://input'), true) ?: [];
}

/** Create the two feed tables once. Cheap (CREATE TABLE IF NOT EXISTS); mirrors remoteEnsureSchema(). */
function notifEnsureSchema(): void
{
    static $done = false;
    if ($done) return;
    $db = Database::getInstance();
    $db->exec(
        "CREATE TABLE IF NOT EXISTS push_notifications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(150) NOT NULL,
            body TEXT NOT NULL,
            link VARCHAR(500) NULL,
            target_type VARCHAR(32) NOT NULL,
            target_label VARCHAR(150) NOT NULL,
            created_by INT NOT NULL,
            recipient_count INT NOT NULL DEFAULT 0,
            device_count INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_created (created_at),
            CONSTRAINT fk_pnotif_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $db->exec(
        "CREATE TABLE IF NOT EXISTS push_notification_recipients (
            id INT AUTO_INCREMENT PRIMARY KEY,
            notification_id INT NOT NULL,
            user_id INT NOT NULL,
            read_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_notif_user (notification_id, user_id),
            KEY idx_user_read (user_id, read_at),
            CONSTRAINT fk_pnrec_notif FOREIGN KEY (notification_id) REFERENCES push_notifications(id) ON DELETE CASCADE,
            CONSTRAINT fk_pnrec_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $done = true;
}

/** Resolve a target selection to a de-duplicated list of recipient user ids. */
function notifResolveRecipients(string $type, array $userIds): array
{
    switch ($type) {
        case 'all_teachers':
            $rows = Database::fetchAll("SELECT DISTINCT user_id FROM user_roles WHERE role = 'teacher'");
            break;
        case 'all_students':
            $rows = Database::fetchAll("SELECT DISTINCT user_id FROM user_roles WHERE role = 'student'");
            break;
        case 'all':
            $rows = Database::fetchAll("SELECT DISTINCT user_id FROM user_roles WHERE role IN ('teacher','student')");
            break;
        case 'select_teachers':
        case 'select_students':
            if (!$userIds) return [];
            $role = $type === 'select_teachers' ? 'teacher' : 'student';
            $in = implode(',', array_fill(0, count($userIds), '?'));
            // Only keep the given ids that actually hold the expected role.
            $rows = Database::fetchAll(
                "SELECT DISTINCT user_id FROM user_roles WHERE role = ? AND user_id IN ($in)",
                array_merge([$role], $userIds)
            );
            break;
        default:
            return [];
    }
    // Keep only active accounts.
    $ids = array_values(array_unique(array_map('intval', array_column($rows, 'user_id'))));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $active = Database::fetchAll("SELECT id FROM users WHERE status = 'active' AND id IN ($in)", $ids);
    return array_values(array_map('intval', array_column($active, 'id')));
}

function notifTargetLabel(string $type, int $count): string
{
    $base = [
        'all_teachers' => 'All Teachers',
        'all_students' => 'All Students',
        'all' => 'All Teachers & Students',
        'select_teachers' => 'Selected Teachers',
        'select_students' => 'Selected Students',
    ][$type] ?? 'Recipients';
    return $base . ' (' . $count . ')';
}

// ---------------------------------------------------------------------------
// GET /api/admin/notifications — history, newest first, with read counts.
// ---------------------------------------------------------------------------
$router->get('/api/admin/notifications', function () {
    Auth::requireRole('admin');
    notifEnsureSchema();
    $rows = Database::fetchAll(
        "SELECT n.*, u.name AS author,
                (SELECT COUNT(*) FROM push_notification_recipients r WHERE r.notification_id = n.id AND r.read_at IS NOT NULL) AS read_count
         FROM push_notifications n
         JOIN users u ON u.id = n.created_by
         ORDER BY n.created_at DESC
         LIMIT 300"
    );
    Response::success($rows);
}, [$notifAdminMw]);

// ---------------------------------------------------------------------------
// GET /api/admin/notifications/audience?role=teacher|student&q=... — pick list.
// ---------------------------------------------------------------------------
$router->get('/api/admin/notifications/audience', function () {
    Auth::requireRole('admin');
    $role = ($_GET['role'] ?? '') === 'student' ? 'student' : 'teacher';
    $q = trim((string)($_GET['q'] ?? ''));
    $params = [$role];
    $like = '';
    if ($q !== '') { $like = ' AND (u.name LIKE ? OR u.email LIKE ?)'; $params[] = "%$q%"; $params[] = "%$q%"; }
    $rows = Database::fetchAll(
        "SELECT u.id, u.name, u.email
         FROM users u
         JOIN user_roles ur ON ur.user_id = u.id AND ur.role = ?
         WHERE u.status = 'active'$like
         GROUP BY u.id
         ORDER BY u.name ASC
         LIMIT 2000",
        $params
    );
    Response::success($rows);
}, [$notifAdminMw]);

// ---------------------------------------------------------------------------
// GET /api/admin/notifications/{id}/recipients — who received one + read status.
// ---------------------------------------------------------------------------
$router->get('/api/admin/notifications/{id}/recipients', function ($params) {
    Auth::requireRole('admin');
    notifEnsureSchema();
    $rows = Database::fetchAll(
        "SELECT r.user_id, u.name, u.email, r.read_at
         FROM push_notification_recipients r
         JOIN users u ON u.id = r.user_id
         WHERE r.notification_id = ?
         ORDER BY (r.read_at IS NULL) DESC, u.name ASC",
        [(int)$params['id']]
    );
    Response::success($rows);
}, [$notifAdminMw]);

// ---------------------------------------------------------------------------
// POST /api/admin/notifications — send.
//   body: { title, body, link?, target_type, user_ids?: int[] }
// ---------------------------------------------------------------------------
$router->post('/api/admin/notifications', function () {
    $admin = Auth::requireRole('admin');
    notifEnsureSchema();
    $b = notifBody();

    $title = mb_substr(trim((string)($b['title'] ?? '')), 0, 150);
    $message = mb_substr(trim((string)($b['body'] ?? '')), 0, 4000);
    $link = trim((string)($b['link'] ?? ''));
    if ($link !== '') {
        if (!preg_match('#^https?://#i', $link) && !preg_match('#^/#', $link)) $link = 'https://' . $link;
        $link = mb_substr($link, 0, 500);
    } else {
        $link = null;
    }
    $type = (string)($b['target_type'] ?? '');
    $allowed = ['all_teachers', 'all_students', 'all', 'select_teachers', 'select_students'];

    $errors = [];
    if ($title === '') $errors['title'] = 'A title is required';
    if ($message === '') $errors['body'] = 'A message is required';
    if (!in_array($type, $allowed, true)) $errors['target_type'] = 'Choose who to send to';
    $userIds = array_values(array_unique(array_map('intval', (array)($b['user_ids'] ?? []))));
    $userIds = array_filter($userIds, fn($x) => $x > 0);
    if (in_array($type, ['select_teachers', 'select_students'], true) && !$userIds) {
        $errors['user_ids'] = 'Select at least one recipient';
    }
    if ($errors) Response::validationError($errors);

    $recipients = notifResolveRecipients($type, $userIds);
    if (!$recipients) Response::validationError(['target_type' => 'No active recipients matched this target']);

    // 1) Persist the notification + per-user feed rows.
    $notifId = Database::insert('push_notifications', [
        'title' => $title,
        'body' => $message,
        'link' => $link,
        'target_type' => $type,
        'target_label' => notifTargetLabel($type, count($recipients)),
        'created_by' => (int)$admin['id'],
        'recipient_count' => count($recipients),
        'device_count' => 0,
    ]);
    foreach ($recipients as $uid) {
        // INSERT IGNORE so a user in two roles isn't inserted twice (unique key guards it).
        Database::query(
            "INSERT IGNORE INTO push_notification_recipients (notification_id, user_id) VALUES (?, ?)",
            [$notifId, $uid]
        );
    }

    // 2) System push: enqueue the builtin SHOW_NOTIFICATION for each recipient's active device(s).
    $deviceCount = 0;
    if (function_exists('remoteEnsureSchema')) {
        remoteEnsureSchema();
        $pushText = $message . ($link ? "\n" . $link : '');
        $payloadJson = mb_substr(
            json_encode(['title' => $title, 'body' => $pushText, 'text' => $pushText, 'link' => $link, 'notification_id' => $notifId], JSON_UNESCAPED_UNICODE),
            0,
            8000
        );
        $in = implode(',', array_fill(0, count($recipients), '?'));
        $devices = Database::fetchAll(
            "SELECT id, user_id FROM remote_devices WHERE status = 'active' AND user_id IN ($in)",
            $recipients
        );
        foreach ($devices as $d) {
            $uuid = function_exists('remoteUuid') ? remoteUuid() : bin2hex(random_bytes(16));
            // 7-day expiry: an offline phone still gets it the next time it polls, within a week.
            Database::query(
                "INSERT INTO remote_commands (command_uuid, device_id, user_id, created_by, command, payload, is_custom, status, expires_at)
                 VALUES (?, ?, ?, ?, 'SHOW_NOTIFICATION', ?, 0, 'pending', DATE_ADD(NOW(), INTERVAL 7 DAY))",
                [$uuid, (int)$d['id'], (int)$d['user_id'], (int)$admin['id'], $payloadJson]
            );
            $deviceCount++;
        }
        if ($deviceCount) Database::update('push_notifications', ['device_count' => $deviceCount], 'id = ?', [$notifId]);
    }

    Response::created([
        'id' => $notifId,
        'recipient_count' => count($recipients),
        'device_count' => $deviceCount,
    ], 'Sent to ' . count($recipients) . ' recipient(s); pushed to ' . $deviceCount . ' device(s)');
}, [$notifAdminMw]);
