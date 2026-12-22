<?php
// Design library (Session 59): admin saves any number of NAMED designs per document type and picks one
// for a particular print (e.g. "Exam design 1" for any exam's admit cards). The "default" design of each
// document is unchanged (card_templates / transcript_config / summary_config / doc_designs); a saved
// design is only used where it is picked, or after the admin loads it into a designer and saves it.
//
// Types: admit, id_students, id_teachers, id_staff (card layouts), transcript ({config, design}), summary.
// Needs card-templates.php (cardSanitizeLayout) and doc-designs.php (docDesignClean) loaded first.

if (!function_exists('designLibTypes')) {
function designLibTypes(): array
{
    return ['admit', 'id_students', 'id_teachers', 'id_staff', 'transcript', 'summary', 'attendance']; // attendance: Session 85
}}

if (!function_exists('designLibEnsureSchema')) {
function designLibEnsureSchema(): void
{
    static $done = false;
    if ($done) return;
    Database::query(
        "CREATE TABLE IF NOT EXISTS design_library (
            id INT AUTO_INCREMENT PRIMARY KEY,
            doc_type VARCHAR(24) NOT NULL,
            name VARCHAR(80) NOT NULL,
            data_json MEDIUMTEXT NOT NULL,
            created_by INT NULL,
            updated_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_design_name (doc_type, name),
            KEY idx_design_type (doc_type)
        )"
    );
    $done = true;
}}

// Validate + clean one design for its type. Returns the cleaned array (never trusts the client).
if (!function_exists('designLibClean')) {
function designLibClean(string $type, $data)
{
    if (!is_array($data)) Response::validationError(['Design data is missing']);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    if ($json === false || strlen($json) > 400000) Response::validationError(['Design is too large']);
    if ($type === 'admit' || str_starts_with($type, 'id_')) {
        $aud = $type === 'admit' ? 'admit' : substr($type, 3);
        if (!function_exists('cardSanitizeLayout')) Response::error('Card designer not available', 500);
        return cardSanitizeLayout($data, $aud);
    }
    if ($type === 'transcript') {
        $config = is_array($data['config'] ?? null) ? $data['config'] : [];
        $out = ['config' => $config ?: new stdClass()]; // keep {} (not []) when empty
        if (is_array($data['design'] ?? null) && function_exists('docDesignClean')) {
            $out['design'] = docDesignClean('transcript', $data['design']);
        }
        return $out; // config is normalised by the frontend on every use (normalizeConfig)
    }
    return $data; // summary: normalised by the frontend on every use (normalizeSummaryConfig)
}}

if (!function_exists('designLibName')) {
function designLibName($v): string
{
    $name = trim(preg_replace('/\s+/u', ' ', (string)$v));
    if ($name === '') Response::validationError(['Please give the design a name']);
    if (mb_strlen($name) > 80) Response::validationError(['Name is too long (80 characters max)']);
    return $name;
}}

if (!function_exists('designLibRow')) {
function designLibRow(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'doc_type' => $r['doc_type'],
        'name' => $r['name'],
        'data' => json_decode($r['data_json'], true),
        'updated_at' => $r['updated_at'],
    ];
}}

// GET /api/admin/design-library?type=admit  — list (with data). Exam Controller prints admit cards and
// transcripts, so may read (and pick) saved designs; only admin creates / changes / deletes.
$router->get('/api/admin/design-library', function () {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    designLibEnsureSchema();
    $type = (string)($_GET['type'] ?? '');
    if (!in_array($type, designLibTypes(), true)) Response::validationError(['Invalid design type']);
    $rows = Database::fetchAll("SELECT * FROM design_library WHERE doc_type = ? ORDER BY name", [$type]);
    Response::success(array_map('designLibRow', $rows));
});

// POST /api/admin/design-library  {type, name, data}  — save the current design under a new name
$router->post('/api/admin/design-library', function () {
    $user = Auth::requireRole('admin');
    designLibEnsureSchema();
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $type = (string)($in['type'] ?? '');
    if (!in_array($type, designLibTypes(), true)) Response::validationError(['Invalid design type']);
    $name = designLibName($in['name'] ?? '');
    if (Database::fetch("SELECT id FROM design_library WHERE doc_type = ? AND name = ?", [$type, $name])) {
        Response::validationError(['A design named "' . $name . '" already exists — choose another name or overwrite it']);
    }
    $clean = designLibClean($type, $in['data'] ?? null);
    Database::query(
        "INSERT INTO design_library (doc_type, name, data_json, created_by, updated_by) VALUES (?, ?, ?, ?, ?)",
        [$type, $name, json_encode($clean, JSON_UNESCAPED_UNICODE), (int)$user['id'], (int)$user['id']]
    );
    $row = Database::fetch("SELECT * FROM design_library WHERE doc_type = ? AND name = ?", [$type, $name]);
    Response::success(designLibRow($row), 'Design saved');
});

// PUT /api/admin/design-library/{id}  {name?, data?}  — rename and / or overwrite with the current design
$router->put('/api/admin/design-library/{id}', function (array $params) {
    $user = Auth::requireRole('admin');
    designLibEnsureSchema();
    $id = (int)($params['id'] ?? 0);
    $row = Database::fetch("SELECT * FROM design_library WHERE id = ?", [$id]);
    if (!$row) Response::notFound('Design not found');
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $sets = [];
    $args = [];
    if (array_key_exists('name', $in)) {
        $name = designLibName($in['name']);
        $dupe = Database::fetch("SELECT id FROM design_library WHERE doc_type = ? AND name = ? AND id <> ?", [$row['doc_type'], $name, $id]);
        if ($dupe) Response::validationError(['A design named "' . $name . '" already exists']);
        $sets[] = 'name = ?';
        $args[] = $name;
    }
    if (array_key_exists('data', $in)) {
        $sets[] = 'data_json = ?';
        $args[] = json_encode(designLibClean($row['doc_type'], $in['data']), JSON_UNESCAPED_UNICODE);
    }
    if (!$sets) Response::validationError(['Nothing to change']);
    $sets[] = 'updated_by = ?';
    $args[] = (int)$user['id'];
    $args[] = $id;
    Database::query("UPDATE design_library SET " . implode(', ', $sets) . " WHERE id = ?", $args);
    Response::success(designLibRow(Database::fetch("SELECT * FROM design_library WHERE id = ?", [$id])), 'Design updated');
});

// DELETE /api/admin/design-library/{id}
$router->delete('/api/admin/design-library/{id}', function (array $params) {
    Auth::requireRole('admin');
    designLibEnsureSchema();
    $id = (int)($params['id'] ?? 0);
    if (!Database::fetch("SELECT id FROM design_library WHERE id = ?", [$id])) Response::notFound('Design not found');
    Database::query("DELETE FROM design_library WHERE id = ?", [$id]);
    Response::success(null, 'Design deleted');
});
