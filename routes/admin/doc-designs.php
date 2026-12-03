<?php
// Document design (added 2026-11-24): admin-chosen look for the printable Transcript and Admit Card —
// orientation (portrait/landscape), background, text/accent/title colors, table colors, font and size.
// The academic layout and data are unchanged; only CSS variables + orientation are applied to the output.

if (!function_exists('docDesignEnsureSchema')) {
function docDesignEnsureSchema(): void
{
    static $done = false;
    if ($done) return;
    Database::query(
        "CREATE TABLE IF NOT EXISTS doc_designs (
            doc_type VARCHAR(24) PRIMARY KEY,
            settings_json MEDIUMTEXT NOT NULL,
            updated_by INT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )"
    );
    $done = true;
}}

if (!function_exists('docDesignTypes')) {
function docDesignTypes(): array { return ['transcript', 'admit_card']; }}

// Built-in defaults that reproduce the current look of each document.
if (!function_exists('docDesignDefault')) {
function docDesignDefault(string $type): array
{
    if ($type === 'admit_card') {
        return [
            'orientation' => 'portrait',
            'bg' => '#ffffff', 'text' => '#1f2937',
            'accent' => '#1e3a5f', 'accent_text' => '#ffffff',
            'title' => '#b45309', 'border' => '#9ca3af',
            'font' => 'serif', 'scale' => 100, 'watermark_opacity' => 8,
        ];
    }
    // transcript
    return [
        'orientation' => 'portrait',
        'bg' => '#ffffff', 'text' => '#0f172a',
        'accent' => '#1e3a8a', 'accent_text' => '#ffffff',
        'title' => '#b91c1c', 'border' => '#94a3b8',
        'font' => 'serif', 'scale' => 100, 'watermark_opacity' => 12,
    ];
}}

// Validate + clamp settings coming from the client (merged over the defaults).
if (!function_exists('docDesignClean')) {
function docDesignClean(string $type, array $in): array
{
    $d = docDesignDefault($type);
    $color = function ($v, $def) { $v = is_string($v) ? trim($v) : ''; return preg_match('/^#[0-9a-fA-F]{3,8}$/', $v) ? $v : $def; };
    $out = $d;
    $out['orientation'] = in_array($in['orientation'] ?? '', ['portrait', 'landscape'], true) ? $in['orientation'] : $d['orientation'];
    foreach (['bg', 'text', 'accent', 'accent_text', 'title', 'border'] as $k) {
        $out[$k] = $color($in[$k] ?? null, $d[$k]);
    }
    $out['font'] = in_array($in['font'] ?? '', ['serif', 'sans'], true) ? $in['font'] : $d['font'];
    $out['scale'] = max(70, min(130, (int)($in['scale'] ?? $d['scale'])));
    $out['watermark_opacity'] = max(0, min(40, (int)($in['watermark_opacity'] ?? $d['watermark_opacity'])));
    return $out;
}}

if (!function_exists('docDesignFor')) {
function docDesignFor(string $type): array
{
    docDesignEnsureSchema();
    $row = Database::fetch("SELECT settings_json FROM doc_designs WHERE doc_type = ?", [$type]);
    if ($row) {
        $s = json_decode($row['settings_json'], true);
        if (is_array($s)) return docDesignClean($type, $s);
    }
    return docDesignDefault($type);
}}

// ---- Admin routes ----

$router->get('/api/admin/doc-design', function () {
    Auth::requireRole('admin');
    $type = $_GET['type'] ?? '';
    if (!in_array($type, docDesignTypes(), true)) Response::validationError(['Invalid document type']);
    Response::success(['type' => $type, 'design' => docDesignFor($type)]);
});

$router->put('/api/admin/doc-design', function () {
    $user = Auth::requireRole('admin');
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $type = $data['type'] ?? '';
    if (!in_array($type, docDesignTypes(), true)) Response::validationError(['Invalid document type']);
    $clean = docDesignClean($type, $data);
    docDesignEnsureSchema();
    Database::query(
        "INSERT INTO doc_designs (doc_type, settings_json, updated_by) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE settings_json = VALUES(settings_json), updated_by = VALUES(updated_by)",
        [$type, json_encode($clean, JSON_UNESCAPED_UNICODE), (int)$user['id']]
    );
    Response::success(['design' => $clean], ucfirst(str_replace('_', ' ', $type)) . ' design saved');
});

$router->post('/api/admin/doc-design/reset', function () {
    Auth::requireRole('admin');
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $type = $data['type'] ?? '';
    if (!in_array($type, docDesignTypes(), true)) Response::validationError(['Invalid document type']);
    docDesignEnsureSchema();
    Database::query("DELETE FROM doc_designs WHERE doc_type = ?", [$type]);
    Response::success(['design' => docDesignDefault($type)], 'Reset to the default design');
});
