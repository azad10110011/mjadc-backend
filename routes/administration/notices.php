<?php

$adminMw = function () { Auth::requireRole('administration'); };

// Session 69: Notice Management for the administration panel now supports a PDF attachment,
// the same as the admin panel. Self-contained helpers (closures) so there is no clash with the
// identically-named helpers in routes/admin/notices.php whatever the load order.
$noticeData = function (): array {
    $ct = $_SERVER['CONTENT_TYPE'] ?? '';
    if (preg_match('/multipart\/form-data/i', $ct)) return $_POST; // file upload: fields arrive in $_POST
    return json_decode(file_get_contents('php://input'), true) ?? [];
};
$noticeDir = function (): string {
    $dir = __DIR__ . '/../../uploads/notices/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    return $dir;
};
$noticeDeletePdf = function (?string $pdfPath): void {
    if (!$pdfPath) return;
    $full = __DIR__ . '/../../' . $pdfPath;
    if (is_file($full)) unlink($full);
};
$noticeSavePdf = function (int $id) use ($noticeDir, $noticeDeletePdf): ?string {
    if (!isset($_FILES['pdf']) || $_FILES['pdf']['error'] !== UPLOAD_ERR_OK) return null;
    $old = Database::fetch("SELECT pdf_path FROM notices WHERE id = ?", [$id]);
    if ($old && $old['pdf_path']) $noticeDeletePdf($old['pdf_path']);
    $ext = strtolower(pathinfo($_FILES['pdf']['name'], PATHINFO_EXTENSION)) ?: 'pdf';
    $filename = "notice_{$id}.{$ext}";
    move_uploaded_file($_FILES['pdf']['tmp_name'], $noticeDir() . $filename);
    return "uploads/notices/{$filename}";
};

// GET /api/admin-panel/notices
$router->get('/api/admin-panel/notices', function () {
    Auth::requireRole('administration');
    $notices = Database::fetchAll(
        "SELECT n.*, u.name as author
         FROM notices n JOIN users u ON n.created_by = u.id
         ORDER BY n.created_at DESC"
    );
    Response::success($notices);
}, [$adminMw]);

// POST /api/admin-panel/notices  (create, with optional PDF)
$router->post('/api/admin-panel/notices', function () use ($noticeData, $noticeSavePdf) {
    $user = Auth::requireRole('administration');
    $data = $noticeData();

    $validator = validate($data);
    $validator->required('title', 'Title');
    if (!$validator->passes()) {
        Response::validationError($validator->errors());
    }

    $noticeId = Database::insert('notices', [
        'title' => $data['title'],
        'body' => $data['body'] ?? '',
        'status' => $data['status'] ?? 'draft',
        'published_at' => ($data['status'] ?? 'draft') === 'published' ? date('Y-m-d H:i:s') : null,
        'created_by' => $user['id'],
    ]);

    $pdf = $noticeSavePdf($noticeId);
    if ($pdf !== null) Database::update('notices', ['pdf_path' => $pdf], 'id = ?', ['id' => $noticeId]);

    Response::created(['id' => $noticeId], 'Notice created');
}, [$adminMw]);

// POST /api/admin-panel/notices/{id}  (update WITH a file upload — PHP fills $_FILES only for POST)
$router->post('/api/admin-panel/notices/{id}', function (array $params) use ($noticeData, $noticeSavePdf, $noticeDeletePdf) {
    Auth::requireRole('administration');
    $data = $noticeData();

    $updateData = [];
    foreach (['title', 'body', 'status'] as $f) {
        if (isset($data[$f])) $updateData[$f] = $data[$f];
    }
    if (isset($data['status'])) {
        $updateData['published_at'] = $data['status'] === 'published' ? date('Y-m-d H:i:s') : null;
    }

    $pdf = $noticeSavePdf((int)$params['id']);
    if ($pdf !== null) {
        $updateData['pdf_path'] = $pdf;
    } elseif (!empty($data['remove_pdf'])) {
        $old = Database::fetch("SELECT pdf_path FROM notices WHERE id = ?", [$params['id']]);
        if ($old && $old['pdf_path']) $noticeDeletePdf($old['pdf_path']);
        $updateData['pdf_path'] = null;
    }

    if (!empty($updateData)) {
        Database::update('notices', $updateData, 'id = ?', ['id' => $params['id']]);
    }
    Response::success(null, 'Notice updated');
}, [$adminMw]);

// PUT /api/admin-panel/notices/{id}  (update without a file; can still remove the PDF)
$router->put('/api/admin-panel/notices/{id}', function (array $params) use ($noticeDeletePdf) {
    Auth::requireRole('administration');
    $data = json_decode(file_get_contents('php://input'), true) ?? [];

    $updateData = [];
    foreach (['title', 'body', 'status'] as $field) {
        if (isset($data[$field])) $updateData[$field] = $data[$field];
    }
    if (isset($data['status'])) {
        $updateData['published_at'] = $data['status'] === 'published' ? date('Y-m-d H:i:s') : null;
    }
    if (!empty($data['remove_pdf'])) {
        $old = Database::fetch("SELECT pdf_path FROM notices WHERE id = ?", [$params['id']]);
        if ($old && $old['pdf_path']) $noticeDeletePdf($old['pdf_path']);
        $updateData['pdf_path'] = null;
    }

    if (!empty($updateData)) {
        Database::update('notices', $updateData, 'id = ?', ['id' => $params['id']]);
    }
    Response::success(null, 'Notice updated');
}, [$adminMw]);

// DELETE /api/admin-panel/notices/{id}
$router->delete('/api/admin-panel/notices/{id}', function (array $params) use ($noticeDeletePdf) {
    Auth::requireRole('administration');
    $old = Database::fetch("SELECT pdf_path FROM notices WHERE id = ?", [$params['id']]);
    if ($old && $old['pdf_path']) $noticeDeletePdf($old['pdf_path']);
    Database::delete('notices', 'id = ?', [$params['id']]);
    Response::success(null, 'Notice deleted');
}, [$adminMw]);
