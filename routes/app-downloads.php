<?php

// Mobile app downloads (Session 35): the admin uploads the Student app and the Staff/Teacher app as .apk
// files with a title. Each file is shown on its own login page:
//   audience 'student' -> Student Login page     audience 'staff' -> Teacher / Staff Login page
// Files are public (a phone downloads them before login), stored in uploads/apps/.

const APP_DL_MAX_MB = 60;          // keep below upload_max_filesize / post_max_size in backend/.htaccess (64M)
const APP_DL_AUDIENCES = ['student', 'staff', 'super']; // 'super' = Super Admin app, shown on the Super Admin login page (Session 91)

function appDlEnsureSchema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    Database::query("CREATE TABLE IF NOT EXISTS app_downloads (
        id INT AUTO_INCREMENT PRIMARY KEY,
        audience VARCHAR(20) NOT NULL,
        title VARCHAR(150) NOT NULL,
        file_path VARCHAR(255) NOT NULL,
        file_name VARCHAR(255) NOT NULL,
        file_size INT NOT NULL DEFAULT 0,
        uploaded_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_app_dl_audience (audience)
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
}

function appDlOut(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'audience' => $r['audience'],
        'title' => $r['title'],
        'file_name' => $r['file_name'],
        'file_size' => (int)$r['file_size'],
        'url' => 'uploads/apps/' . basename($r['file_path']),
        'created_at' => $r['created_at'],
        'updated_at' => $r['updated_at'],
    ];
}

/** The whole request was bigger than post_max_size: PHP then drops $_POST and $_FILES entirely. */
function appDlTooBigForServer(): void
{
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $mb = round((int)$_SERVER['CONTENT_LENGTH'] / 1048576, 1);
        Response::validationError(['file' => "The file ({$mb} MB) is larger than the server allows (" . ini_get('post_max_size') . "). Raise upload_max_filesize and post_max_size in backend/.htaccess or cPanel → MultiPHP INI Editor."]);
    }
}

/** Validate an uploaded .apk and store it. Returns [relative path, original name, size]. Exits 422 on a bad file. */
function appDlSaveApk(?array $file, string $audience): array
{
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if (in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        Response::validationError(['file' => 'The file is larger than the server allows (' . ini_get('upload_max_filesize') . ').']);
    }
    if ($err === UPLOAD_ERR_PARTIAL) Response::validationError(['file' => 'The upload was interrupted. Please try again.']);
    if (!$file || $err !== UPLOAD_ERR_OK) {
        Response::validationError(['file' => 'Choose an .apk file to upload']);
    }
    if ((int)$file['size'] > APP_DL_MAX_MB * 1048576) {
        Response::validationError(['file' => 'The file is ' . round($file['size'] / 1048576, 1) . ' MB. The server accepts at most ' . APP_DL_MAX_MB . ' MB.']);
    }
    $name = (string)($file['name'] ?? 'app.apk');
    if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'apk') {
        Response::validationError(['file' => 'Only .apk files can be uploaded']);
    }
    // an APK is a ZIP archive: it starts with "PK\x03\x04"
    $fh = @fopen($file['tmp_name'], 'rb');
    $magic = $fh ? fread($fh, 4) : '';
    if ($fh) fclose($fh);
    if ($magic !== "PK\x03\x04") Response::validationError(['file' => 'This is not a valid Android app file']);

    $dir = __DIR__ . '/../uploads/apps';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $stored = $audience . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.apk';
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $stored)) {
        Response::error('Could not save the file', 500);
    }
    return ['uploads/apps/' . $stored, preg_replace('/[^\w. -]/u', '_', $name), (int)$file['size']];
}

function appDlDeleteFile(?string $rel): void
{
    if ($rel && strpos($rel, 'uploads/apps/') === 0 && strpos($rel, '..') === false) {
        @unlink(__DIR__ . '/../' . $rel);
    }
}

function appDlCleanTitle($t): string
{
    $t = trim(preg_replace('/\s+/u', ' ', (string)$t));
    if ($t === '') Response::validationError(['title' => 'Write a title']);
    if (mb_strlen($t) > 150) Response::validationError(['title' => 'Title must be 150 characters or fewer']);
    return $t;
}

// GET /api/app-downloads?audience=student|staff|super  — public list for the login pages
$router->get('/api/app-downloads', function () {
    appDlEnsureSchema();
    $aud = (string)($_GET['audience'] ?? '');
    if (!in_array($aud, APP_DL_AUDIENCES, true)) Response::validationError(['audience' => 'Unknown app']);
    $rows = Database::fetchAll("SELECT * FROM app_downloads WHERE audience = ? ORDER BY created_at DESC, id DESC", [$aud]);
    Response::success(array_map('appDlOut', $rows));
});

// GET /api/admin/app-downloads — everything, both apps
$router->get('/api/admin/app-downloads', function () {
    Auth::requireRole('admin');
    appDlEnsureSchema();
    $rows = Database::fetchAll("SELECT * FROM app_downloads ORDER BY audience, created_at DESC, id DESC");
    Response::success(array_map('appDlOut', $rows));
});

// POST /api/admin/app-downloads  (multipart: audience, title, file)
$router->post('/api/admin/app-downloads', function () {
    $user = Auth::requireRole('admin');
    appDlEnsureSchema();
    appDlTooBigForServer();
    $aud = (string)($_POST['audience'] ?? '');
    if (!in_array($aud, APP_DL_AUDIENCES, true)) Response::validationError(['audience' => 'Choose the Student, Staff or Super Admin app']);
    $title = appDlCleanTitle($_POST['title'] ?? '');
    [$path, $name, $size] = appDlSaveApk($_FILES['file'] ?? null, $aud);
    $id = Database::insert('app_downloads', [
        'audience' => $aud, 'title' => $title, 'file_path' => $path, 'file_name' => $name,
        'file_size' => $size, 'uploaded_by' => (int)$user['id'],
    ]);
    $row = Database::fetch("SELECT * FROM app_downloads WHERE id = ?", [(int)$id]);
    Response::created(appDlOut($row), 'Uploaded');
});

// POST /api/admin/app-downloads/{id}/replace  (multipart: title?, file?) — change title and/or the file
$router->post('/api/admin/app-downloads/{id}/replace', function (array $params) {
    Auth::requireRole('admin');
    appDlEnsureSchema();
    $row = Database::fetch("SELECT * FROM app_downloads WHERE id = ?", [(int)$params['id']]);
    if (!$row) Response::notFound('This app file was not found');
    appDlTooBigForServer();
    $set = [];
    if (isset($_POST['title'])) $set['title'] = appDlCleanTitle($_POST['title']);
    if (!empty($_FILES['file']) && ($_FILES['file']['error'] ?? 0) !== UPLOAD_ERR_NO_FILE) {
        [$path, $name, $size] = appDlSaveApk($_FILES['file'], $row['audience']);
        $set += ['file_path' => $path, 'file_name' => $name, 'file_size' => $size];
    }
    if ($set) {
        Database::update('app_downloads', $set, 'id = ?', ['id' => (int)$row['id']]);
        if (isset($set['file_path'])) appDlDeleteFile($row['file_path']); // old file goes once the new one is saved
    }
    $row = Database::fetch("SELECT * FROM app_downloads WHERE id = ?", [(int)$params['id']]);
    Response::success(appDlOut($row), 'Updated');
});

// DELETE /api/admin/app-downloads/{id}
$router->delete('/api/admin/app-downloads/{id}', function (array $params) {
    Auth::requireRole('admin');
    appDlEnsureSchema();
    $row = Database::fetch("SELECT * FROM app_downloads WHERE id = ?", [(int)$params['id']]);
    if (!$row) Response::notFound('This app file was not found');
    Database::query("DELETE FROM app_downloads WHERE id = ?", [(int)$row['id']]);
    appDlDeleteFile($row['file_path']);
    Response::success(null, 'Deleted');
});
