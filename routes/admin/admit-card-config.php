<?php
// GET /api/admin/admit-card-config - current admit card configuration
$router->get('/api/admin/admit-card-config', function () {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    $row = Database::fetch(
        "SELECT setting_value FROM site_settings WHERE setting_key = 'admit_card_config'"
    );
    if ($row) {
        $decoded = json_decode($row['setting_value'], true);
        if (is_array($decoded)) {
            Response::success($decoded);
        }
    }
    Response::success(null);
});

// PUT /api/admin/admit-card-config - save admit card configuration
$router->put('/api/admin/admit-card-config', function () {
    $user = Auth::requireRole('admin');
    $data = json_decode(file_get_contents('php://input'), true);
    if (!isset($data['fields']) || !is_array($data['fields'])) {
        Response::validationError(['fields array is required']);
    }
    $config = [
        'fields' => array_values(array_map('strval', $data['fields'])),
        'per_page' => max(1, min(2, (int)($data['per_page'] ?? 2))),
        'photo' => !empty($data['photo']),
        'signatures' => !empty($data['signatures']),
        'college_name' => (string)($data['college_name'] ?? 'Miah Jinnah Alam Degree College'),
        'college_address' => (string)($data['college_address'] ?? 'Garaganj, Shailkupa, Jhenaidah'),
    ];
    $json = json_encode($config, JSON_UNESCAPED_UNICODE);
    $existing = Database::fetch("SELECT id FROM site_settings WHERE setting_key = 'admit_card_config'");
    if ($existing) {
        Database::update('site_settings', [
            'setting_value' => $json,
            'updated_by' => $user['id'],
        ], 'setting_key = ?', ['setting_key' => 'admit_card_config']);
    } else {
        Database::insert('site_settings', [
            'setting_key' => 'admit_card_config',
            'setting_value' => $json,
            'updated_by' => $user['id'],
        ]);
    }
    Response::success($config, 'Admit card configuration saved');
});

// Session 63: admit card PAGE SETUP — paper size, orientation, the four page margins and the gap between cards.
//   GET /api/admin/admit-card-config/page   (admin, exam controller)
//   PUT /api/admin/admit-card-config/page   (admin) { size, width_mm, height_mm, orientation, margin_top, margin_right, margin_bottom, margin_left, gap, slots }
if (!function_exists('admitPageSetup')) {
function admitPageSetup(?array $in = null): array
{
    if ($in === null) {
        $row = Database::fetch("SELECT setting_value FROM site_settings WHERE setting_key = 'admit_page_setup'");
        $in = $row ? (json_decode((string)$row['setting_value'], true) ?: []) : [];
    }
    $sizes = ['A4' => [210, 297], 'A5' => [148, 210], 'A3' => [297, 420], 'Letter' => [215.9, 279.4], 'Legal' => [215.9, 355.6]];
    $num = fn($v, $min, $max, $def) => is_numeric($v) ? max($min, min($max, round((float)$v, 1))) : $def;
    $size = isset($sizes[$in['size'] ?? '']) || ($in['size'] ?? '') === 'custom' ? $in['size'] : 'A4';
    [$w, $h] = $size === 'custom'
        ? [$num($in['width_mm'] ?? 210, 50, 1000, 210), $num($in['height_mm'] ?? 297, 50, 1000, 297)]
        : $sizes[$size];
    return [
        'size' => $size, 'width_mm' => $w, 'height_mm' => $h,
        'orientation' => in_array($in['orientation'] ?? '', ['auto', 'portrait', 'landscape'], true) ? $in['orientation'] : 'auto',
        'margin_top' => $num($in['margin_top'] ?? 8, 0, 100, 8),
        'margin_right' => $num($in['margin_right'] ?? 8, 0, 100, 8),
        'margin_bottom' => $num($in['margin_bottom'] ?? 8, 0, 100, 8),
        'margin_left' => $num($in['margin_left'] ?? 8, 0, 100, 8),
        'gap' => $num($in['gap'] ?? 5, 0, 100, 5),
        // card places set by hand in Print preview (mm from the page's top-left); empty = automatic rows
        'slots' => array_values(array_slice(array_map(fn($p) => [
            'x' => $num(is_array($p) ? ($p['x'] ?? 0) : 0, 0, 1000, 0),
            'y' => $num(is_array($p) ? ($p['y'] ?? 0) : 0, 0, 1000, 0),
        ], array_filter(is_array($in['slots'] ?? null) ? $in['slots'] : [], 'is_array')), 0, 60)),
    ];
}}

$router->get('/api/admin/admit-card-config/page', function () {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    Response::success(admitPageSetup());
});

$router->put('/api/admin/admit-card-config/page', function () {
    $user = Auth::requireRole('admin');
    $d = json_decode(file_get_contents('php://input'), true);
    if (!is_array($d)) Response::validationError(['Page setup is required']);
    $setup = admitPageSetup($d);
    $json = json_encode($setup);
    if (Database::fetch("SELECT id FROM site_settings WHERE setting_key = 'admit_page_setup'")) {
        Database::query("UPDATE site_settings SET setting_value = ?, updated_by = ? WHERE setting_key = 'admit_page_setup'", [$json, $user['id']]);
    } else {
        Database::query("INSERT INTO site_settings (setting_key, setting_value, updated_by) VALUES ('admit_page_setup', ?, ?)", [$json, $user['id']]);
    }
    Response::success($setup, 'Page setup saved');
});
