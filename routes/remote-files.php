<?php

// Remote File Manager — Phase 2: file transfer (Session 150). Helpers: utils/RemoteControl.php.
//
//   Admin  : download-request → (device uploads) → download-status → download (signed link) / cancel
//   Device : upload/init → upload/chunk (repeat, resumable) → upload/complete
//
// The device reads a file it is allowed to access and uploads it in 1 MB chunks over HTTPS to a
// PROTECTED temp dir (never web-served). The admin then pulls it through a short-lived signed link.
// Nothing is stored publicly; expired temp files are swept lazily.

function rfBody(): array
{
    return json_decode(file_get_contents('php://input'), true) ?: [];
}

// ---------------------------------------------------------------------------
// ADMIN: request a download — creates a transfer + a DOWNLOAD_FILE command.
// ---------------------------------------------------------------------------
$router->post('/api/remote/files/download-request', function () {
    $admin = remoteRequireAdmin(); // Session 65: admin + unlocked
    remoteEnsureSchema();
    remoteCleanupTransfers();
    $b = rfBody();
    $deviceId = (int)($b['device_id'] ?? 0);
    $identifier = trim((string)($b['identifier'] ?? ''));
    $name = mb_substr(trim((string)($b['name'] ?? 'file')), 0, 255) ?: 'file';
    if ($deviceId <= 0 || $identifier === '') Response::validationError(['identifier' => 'A device and file are required']);
    $size = (int)($b['size'] ?? 0);
    if ($size > REMOTE_TRANSFER_MAX) Response::error('That file is larger than the ' . round(REMOTE_TRANSFER_MAX / 1048576) . ' MB transfer limit.', 413);

    $device = Database::fetch("SELECT * FROM remote_devices WHERE id = ? AND status = 'active'", [$deviceId]);
    if (!$device) Response::notFound('Device not found or revoked');

    $transferUuid = remoteUuid();
    $commandUuid = remoteUuid();
    $expiresAt = Database::fetch("SELECT DATE_ADD(NOW(), INTERVAL ? SECOND) e", [REMOTE_TRANSFER_TTL])['e'];
    Database::insert('remote_file_transfers', [
        'transfer_uuid' => $transferUuid,
        'command_uuid' => $commandUuid,
        'device_id' => $deviceId,
        'user_id' => (int)$device['user_id'],
        'created_by' => (int)$admin['id'],
        'file_identifier' => $identifier,
        'file_name' => $name,
        'mime' => mb_substr(trim((string)($b['mime'] ?? '')), 0, 160) ?: null,
        'file_size' => max(0, $size),
        'expires_at' => $expiresAt,
    ]);
    // Queue the command the device will act on (reuses the Session 148 queue).
    $payload = json_encode(['transfer_uuid' => $transferUuid, 'identifier' => $identifier, 'name' => $name], JSON_UNESCAPED_UNICODE);
    Database::query(
        "INSERT INTO remote_commands (command_uuid, device_id, user_id, created_by, command, payload, is_custom, status, expires_at)
         VALUES (?, ?, ?, ?, 'DOWNLOAD_FILE', ?, 0, 'pending', DATE_ADD(NOW(), INTERVAL ? SECOND))",
        [$commandUuid, $deviceId, (int)$device['user_id'], (int)$admin['id'], $payload, REMOTE_TRANSFER_TTL]
    );
    remoteLog('admin', 'download_request', ['uuid' => $commandUuid, 'device_id' => $deviceId, 'user_id' => (int)$admin['id'], 'detail' => $name]);
    Response::created(['transfer_uuid' => $transferUuid, 'command_uuid' => $commandUuid], 'Download requested');
});

// ---------------------------------------------------------------------------
// DEVICE: begin a device-initiated transfer (Session 151) — e.g. a remote camera capture.
// The device creates the transfer (the admin did not request this exact file), then uploads it.
// ---------------------------------------------------------------------------
$router->post('/api/remote/files/capture-begin', function () {
    $device = remoteDeviceAuth();
    $b = rfBody();
    $name = mb_substr(trim((string)($b['name'] ?? 'capture.jpg')), 0, 255) ?: 'capture.jpg';
    $size = (int)($b['size'] ?? 0);
    if ($size > REMOTE_TRANSFER_MAX) Response::error('Capture too large', 413);
    $transferUuid = remoteUuid();
    $expiresAt = Database::fetch("SELECT DATE_ADD(NOW(), INTERVAL ? SECOND) e", [REMOTE_TRANSFER_TTL])['e'];
    Database::insert('remote_file_transfers', [
        'transfer_uuid' => $transferUuid,
        'command_uuid' => mb_substr((string)($b['command_uuid'] ?? ''), 0, 36) ?: null,
        'device_id' => (int)$device['id'],
        'user_id' => (int)$device['user_id'],
        'created_by' => (int)$device['user_id'],
        'file_identifier' => 'capture',
        'file_name' => $name,
        'mime' => mb_substr(trim((string)($b['mime'] ?? 'image/jpeg')), 0, 160) ?: 'image/jpeg',
        'file_size' => max(0, $size),
        'expires_at' => $expiresAt,
    ]);
    remoteLog('device', 'capture_begin', ['device_id' => (int)$device['id'], 'user_id' => (int)$device['user_id'], 'detail' => $name]);
    Response::success(['transfer_uuid' => $transferUuid], 'ok');
});

// ---------------------------------------------------------------------------
// DEVICE: start the upload (idempotent — returns the resume point).
// ---------------------------------------------------------------------------
$router->post('/api/remote/files/upload/init', function () {
    $device = remoteDeviceAuth();
    $b = rfBody();
    $t = rfOwnedTransfer($b['transfer_uuid'] ?? '', $device);
    $size = (int)($b['file_size'] ?? $t['file_size']);
    if ($size > REMOTE_TRANSFER_MAX) { rfFail($t, 'File exceeds the transfer limit'); Response::error('Too large', 413); }
    if (in_array($t['status'], ['completed', 'cancelled', 'expired'], true)) Response::error('This transfer is closed.', 409);

    $temp = $t['temp_name'] ?: ('tr_' . $t['transfer_uuid'] . '.part');
    $path = remoteTransferDir() . '/' . $temp;
    $have = is_file($path) ? filesize($path) : 0;
    Database::query("UPDATE remote_file_transfers SET status = 'uploading', file_size = ?, mime = COALESCE(?, mime), checksum = ?, temp_name = ?, uploaded_bytes = ? WHERE id = ?",
        [$size, $b['mime'] ?? null, mb_substr((string)($b['checksum'] ?? ''), 0, 80) ?: null, $temp, $have, (int)$t['id']]);
    Response::success(['chunk_size' => REMOTE_CHUNK_SIZE, 'uploaded_bytes' => $have], 'ok');
});

// ---------------------------------------------------------------------------
// DEVICE: upload one chunk. Raw binary body; transfer_uuid + offset in the query.
// ---------------------------------------------------------------------------
$router->post('/api/remote/files/upload/chunk', function () {
    $device = remoteDeviceAuth();
    $t = rfOwnedTransfer($_GET['transfer_uuid'] ?? '', $device);
    if ($t['status'] !== 'uploading') Response::error('Transfer is not open for upload.', 409);
    $offset = (int)($_GET['offset'] ?? -1);
    if ($offset < 0) Response::validationError(['offset' => 'offset required']);

    $data = file_get_contents('php://input');
    $len = strlen($data);
    if ($len === 0) Response::validationError(['chunk' => 'empty chunk']);
    if ($len > REMOTE_CHUNK_SIZE * 2) Response::error('Chunk too large', 413);
    if ($offset + $len > (int)$t['file_size'] + REMOTE_CHUNK_SIZE) Response::error('Chunk past end of file', 400);

    $path = remoteTransferDir() . '/' . basename($t['temp_name']);
    $fh = fopen($path, 'c');
    if (!$fh) { rfFail($t, 'Server could not open the temp file'); Response::error('Storage error', 500); }
    try {
        if (flock($fh, LOCK_EX)) {
            fseek($fh, $offset);
            fwrite($fh, $data);
            fflush($fh);
            flock($fh, LOCK_UN);
        }
    } finally { fclose($fh); }
    $uploaded = max((int)$t['uploaded_bytes'], $offset + $len);
    Database::query("UPDATE remote_file_transfers SET uploaded_bytes = ? WHERE id = ?", [$uploaded, (int)$t['id']]);
    // Keep the device "online" during a long upload (it is busy uploading, not polling).
    Database::query("UPDATE remote_devices SET last_seen = NOW() WHERE id = ?", [(int)$device['id']]);
    Response::success(['uploaded_bytes' => $uploaded], 'ok');
});

// ---------------------------------------------------------------------------
// DEVICE: finish — verify size (and checksum if given), mark completed.
// ---------------------------------------------------------------------------
$router->post('/api/remote/files/upload/complete', function () {
    $device = remoteDeviceAuth();
    $b = rfBody();
    $t = rfOwnedTransfer($b['transfer_uuid'] ?? '', $device);
    $path = remoteTransferDir() . '/' . basename((string)$t['temp_name']);
    $actual = is_file($path) ? filesize($path) : 0;
    if ((int)$t['file_size'] > 0 && $actual !== (int)$t['file_size']) {
        rfFail($t, "Size mismatch (" . $actual . " of " . $t['file_size'] . ")");
        Response::error('Size mismatch; please retry.', 422);
    }
    $checksum = mb_substr((string)($b['checksum'] ?? $t['checksum'] ?? ''), 0, 80);
    if ($checksum !== '' && is_file($path)) {
        $have = hash_file('sha256', $path);
        if (!hash_equals(strtolower($checksum), strtolower($have))) {
            rfFail($t, 'Checksum mismatch');
            Response::error('Checksum mismatch; please retry.', 422);
        }
    }
    Database::query("UPDATE remote_file_transfers SET status = 'completed', uploaded_bytes = ?, file_size = ?, checksum = ?, completed_at = NOW() WHERE id = ?",
        [$actual, $actual, $checksum ?: null, (int)$t['id']]);
    remoteLog('device', 'upload_complete', ['device_id' => (int)$device['id'], 'user_id' => (int)$device['user_id'], 'detail' => $t['file_name'] . ' (' . $actual . ' B)']);
    Response::success(['status' => 'completed', 'size' => $actual], 'Upload complete');
});

// ---------------------------------------------------------------------------
// ADMIN: progress / status (and a signed download URL once completed).
// ---------------------------------------------------------------------------
$router->get('/api/remote/files/download-status', function () {
    remoteRequireAdmin(); // Session 65: admin + unlocked
    remoteEnsureSchema();
    $uuids = array_filter(array_map('trim', explode(',', (string)($_GET['transfer_uuid'] ?? ''))));
    if (!$uuids) Response::validationError(['transfer_uuid' => 'transfer_uuid required']);
    $out = [];
    foreach ($uuids as $uuid) {
        $t = Database::fetch("SELECT * FROM remote_file_transfers WHERE transfer_uuid = ?", [$uuid]);
        if (!$t) continue;
        $pub = remoteTransferPublic($t);
        if ($t['status'] === 'completed') {
            $base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');
            $pub['download_url'] = $base . '/api/remote/files/download?transfer_uuid=' . $uuid . '&t=' . remoteDownloadToken($uuid);
        }
        $out[] = $pub;
    }
    Response::success(['transfers' => $out]);
});

// ---------------------------------------------------------------------------
// DOWNLOAD: stream the finished file to the admin's browser via a signed link.
// No session needed (the link itself is the short-lived, unguessable credential).
// ---------------------------------------------------------------------------
$router->get('/api/remote/files/download', function () {
    remoteEnsureSchema();
    $uuid = (string)($_GET['transfer_uuid'] ?? '');
    $token = (string)($_GET['t'] ?? '');
    if ($uuid === '' || !remoteVerifyDownloadToken($uuid, $token)) Response::unauthorized('This download link has expired.');
    $t = Database::fetch("SELECT * FROM remote_file_transfers WHERE transfer_uuid = ? AND status = 'completed'", [$uuid]);
    if (!$t || empty($t['temp_name'])) Response::notFound('File not available');
    $path = remoteTransferDir() . '/' . basename((string)$t['temp_name']);
    if (!is_file($path)) Response::notFound('File no longer available');

    remoteLog('admin', 'download', ['device_id' => (int)$t['device_id'], 'user_id' => (int)$t['created_by'], 'detail' => $t['file_name']]);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: ' . ($t['mime'] ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . rawurlencode((string)$t['file_name']) . '"');
    header('X-Content-Type-Options: nosniff');
    $fp = fopen($path, 'rb');
    if ($fp) { fpassthru($fp); fclose($fp); }
    exit;
});

// ---------------------------------------------------------------------------
// ADMIN: request a ZIP of several completed transfers → returns a signed link.
// ---------------------------------------------------------------------------
$router->post('/api/remote/files/download-zip', function () {
    remoteRequireAdmin(); // Session 65: admin + unlocked
    remoteEnsureSchema();
    $uuids = array_values(array_unique(array_filter(array_map('trim', (array)(rfBody()['transfer_uuids'] ?? [])))));
    if (!$uuids) Response::validationError(['transfer_uuids' => 'Select at least one completed file']);
    if (count($uuids) > 200) Response::error('Too many files for one ZIP (max 200).', 413);

    $dir = remoteTransferDir();
    $valid = [];
    $total = 0;
    foreach ($uuids as $u) {
        $t = Database::fetch("SELECT * FROM remote_file_transfers WHERE transfer_uuid = ? AND status = 'completed'", [$u]);
        if (!$t || empty($t['temp_name'])) continue;
        if (!is_file($dir . '/' . basename((string)$t['temp_name']))) continue;
        $valid[] = $u;
        $total += (int)$t['file_size'];
    }
    if (!$valid) Response::notFound('No completed files to zip');
    if ($total > REMOTE_TRANSFER_MAX * 2) Response::error('The selected files are too large to ZIP together.', 413);

    sort($valid);
    $ids = implode(',', $valid);
    $base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');
    $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string)(rfBody()['name'] ?? 'mjadc-files.zip')) ?: 'mjadc-files.zip';
    if (!preg_match('/\.zip$/i', $name)) $name .= '.zip';
    $url = $base . '/api/remote/files/download-zip-stream?ids=' . rawurlencode($ids) . '&name=' . rawurlencode($name) . '&t=' . remoteDownloadToken($ids);
    Response::success(['download_url' => $url, 'count' => count($valid)], 'ZIP ready');
});

// ---------------------------------------------------------------------------
// DOWNLOAD (signed): build + stream a ZIP of the finished files, then delete it.
// ---------------------------------------------------------------------------
$router->get('/api/remote/files/download-zip-stream', function () {
    remoteEnsureSchema();
    $ids = (string)($_GET['ids'] ?? '');
    $token = (string)($_GET['t'] ?? '');
    if ($ids === '' || !remoteVerifyDownloadToken($ids, $token)) Response::unauthorized('This download link has expired.');
    $uuids = array_filter(array_map('trim', explode(',', $ids)));
    $dir = remoteTransferDir();

    $entries = [];
    $seen = [];
    foreach ($uuids as $u) {
        $t = Database::fetch("SELECT file_name, temp_name FROM remote_file_transfers WHERE transfer_uuid = ? AND status = 'completed'", [$u]);
        if (!$t || empty($t['temp_name'])) continue;
        $path = $dir . '/' . basename((string)$t['temp_name']);
        if (!is_file($path)) continue;
        $local = basename((string)$t['file_name']) ?: 'file';
        if (isset($seen[$local])) { $local = ($p = strrpos($local, '.')) !== false ? substr($local, 0, $p) . ' (' . (++$seen[$local]) . ')' . substr($local, $p) : $local . ' (' . (++$seen[$local]) . ')'; }
        else $seen[$local] = 0;
        $entries[] = ['path' => $path, 'name' => $local];
    }
    if (!$entries) Response::notFound('No files to zip');

    remoteLog('admin', 'download_zip', ['detail' => count($entries) . ' files']);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . rawurlencode((string)($_GET['name'] ?? 'mjadc-files.zip')) . '"');
    header('X-Content-Type-Options: nosniff');
    remoteStreamZip($entries); // pure-PHP streaming ZIP — no extension, no temp file
    exit;
});

// ---------------------------------------------------------------------------
// ADMIN: cancel a transfer and delete its temp file.
// ---------------------------------------------------------------------------
$router->post('/api/remote/files/transfer/cancel', function () {
    remoteRequireAdmin(); // Session 65: admin + unlocked
    remoteEnsureSchema();
    $uuid = (string)(rfBody()['transfer_uuid'] ?? '');
    $t = Database::fetch("SELECT * FROM remote_file_transfers WHERE transfer_uuid = ?", [$uuid]);
    if (!$t) Response::notFound('Transfer not found');
    if (!empty($t['temp_name'])) @unlink(remoteTransferDir() . '/' . basename((string)$t['temp_name']));
    Database::query("UPDATE remote_file_transfers SET status = 'cancelled', temp_name = NULL WHERE id = ?", [(int)$t['id']]);
    Database::query("UPDATE remote_commands SET status = 'cancelled' WHERE command_uuid = ? AND status IN ('pending','processing')", [$t['command_uuid']]);
    Response::success(null, 'Transfer cancelled');
});

// ---- shared helpers ----

/** Load a transfer and make sure it belongs to the calling device, or exit. */
function rfOwnedTransfer($uuid, array $device): array
{
    $uuid = trim((string)$uuid);
    if ($uuid === '') Response::validationError(['transfer_uuid' => 'transfer_uuid required']);
    $t = Database::fetch("SELECT * FROM remote_file_transfers WHERE transfer_uuid = ?", [$uuid]);
    if (!$t) Response::notFound('Transfer not found');
    if ((int)$t['device_id'] !== (int)$device['id']) Response::forbidden('This transfer is not for this device.');
    return $t;
}

function rfFail(array $t, string $why): void
{
    Database::query("UPDATE remote_file_transfers SET status = 'failed', error = ? WHERE id = ?", [mb_substr($why, 0, 400), (int)$t['id']]);
    remoteLog('device', 'transfer_failed', ['device_id' => (int)$t['device_id'], 'detail' => $why]);
}
