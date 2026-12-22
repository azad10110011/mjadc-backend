<?php
// Session 64: exam status (running / finished) and permanent admit-card QR codes.
//
// Status: exams.status = 'running' (default) or 'finished'. On a finished exam only the admin can collect /
// waive its exam fee or enter / change marks; everyone else gets a clear 403.
//
// Admit-card QR codes: a code points at the exam ROW (exams.id) and the student ROW (students.id) instead of a
// year / name / student code, so the code keeps working after the admin changes the exam's year, name or
// class, or the student's ID. The old y / x / s values are kept in the code only as a fallback.

if (!function_exists('examStatusEnsure')) {
function examStatusEnsure(): void
{
    static $done = false;
    if ($done) return;
    $col = Database::fetch("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exams' AND COLUMN_NAME = 'status'");
    if (!$col) Database::query("ALTER TABLE exams ADD COLUMN status VARCHAR(10) NOT NULL DEFAULT 'running'");
    $done = true;
}}

/** Is this exam finished? $class null = finished for any class. Names compare trimmed and case-insensitive,
 *  "Pre-Test (12th)" counts as "Pre-Test". */
if (!function_exists('examIsFinished')) {
function examIsFinished(int $year, ?string $class, string $examName): bool
{
    examStatusEnsure();
    $name = function_exists('duesExamBase') ? duesExamBase($examName) : trim($examName);
    if ($year < 2000 || $name === '') return false;
    $sql = "SELECT id FROM exams WHERE year = ? AND LOWER(TRIM(exam_name)) = LOWER(?) AND status = 'finished'";
    $params = [$year, $name];
    if ($class !== null && $class !== '') { $sql .= " AND class = ?"; $params[] = $class; }
    return (bool)Database::fetch($sql . " LIMIT 1", $params);
}}

if (!function_exists('examIsFinishedId')) {
function examIsFinishedId(int $examId): bool
{
    examStatusEnsure();
    return $examId > 0 && (bool)Database::fetch("SELECT id FROM exams WHERE id = ? AND status = 'finished'", [$examId]);
}}

/** Stop a non-admin on a finished exam. $what = "collect the fee" / "enter marks" … */
if (!function_exists('examFinishedGuard')) {
function examFinishedGuard(array $user, bool $finished, string $examLabel, string $what): void
{
    if (!$finished) return;
    if (array_intersect(['admin', 'sub_admin'], array_map('strval', (array)($user['roles'] ?? [])))) return;
    Response::error("$examLabel is finished — you can no longer $what. Ask the admin.", 403);
}}

// ---------------------------------------------------------------------------
// Admit-card QR codes
// ---------------------------------------------------------------------------

/** The stable code of one student's admit card for one exam row. Reprints keep the same code. */
if (!function_exists('admitCodeFor')) {
function admitCodeFor(int $studentDbId, int $examId, string $studentCode, int $year, string $examName): string
{
    verifyCodeEnsureSchema();
    $hash = verifyCodeHash('admit', ['e' => $examId, 'sid' => $studentDbId]);
    $row = Database::fetch("SELECT code FROM verify_codes WHERE ref_hash = ?", [$hash]);
    if ($row) return $row['code'];
    // an older code for the same card (year / name / student code) → upgrade it, so a reprint keeps that code
    $old = Database::fetch("SELECT code FROM verify_codes WHERE ref_hash = ?",
        [verifyCodeHash('admit', ['s' => $studentCode, 'y' => $year, 'x' => $examName])]);
    $ref = ['e' => $examId, 'sid' => $studentDbId, 's' => $studentCode, 'y' => $year, 'x' => $examName];
    if ($old) {
        Database::query("UPDATE verify_codes SET ref_json = ?, ref_hash = ? WHERE code = ?",
            [json_encode($ref, JSON_UNESCAPED_UNICODE), $hash, $old['code']]);
        return $old['code'];
    }
    for ($i = 0; $i < 6; $i++) {
        $code = verifyCodeRandom();
        try {
            Database::query("INSERT INTO verify_codes (code, kind, ref_hash, ref_json) VALUES (?, 'admit', ?, ?)",
                [$code, $hash, json_encode($ref, JSON_UNESCAPED_UNICODE)]);
            return $code;
        } catch (\Throwable $e) {
            $row = Database::fetch("SELECT code FROM verify_codes WHERE ref_hash = ?", [$hash]);
            if ($row) return $row['code'];
        }
    }
    throw new \RuntimeException('Could not allocate a verify code');
}}

/** Give an old admit code (year / name / student code only) its exam row + student row. Returns the new ref. */
if (!function_exists('admitCodeUpgrade')) {
function admitCodeUpgrade(string $code, array $ref): array
{
    if (isset($ref['e'], $ref['sid'])) return $ref;
    $st = Database::fetch("SELECT id, class FROM students WHERE student_id = ?", [(string)($ref['s'] ?? '')]);
    if (!$st) return $ref;
    $name = trim(preg_replace('/\s+/', ' ', (string)($ref['x'] ?? '')));
    $base = function_exists('duesExamBase') ? duesExamBase($name) : $name;
    $ex = Database::fetch("SELECT id FROM exams WHERE year = ? AND class = ? AND LOWER(TRIM(exam_name)) = LOWER(?) LIMIT 1",
        [(int)($ref['y'] ?? 0), (string)$st['class'], $base]);
    if (!$ex) return $ref;
    $ref['e'] = (int)$ex['id'];
    $ref['sid'] = (int)$st['id'];
    $hash = verifyCodeHash('admit', ['e' => $ref['e'], 'sid' => $ref['sid']]);
    // another code already holds this card: keep both working, this one gets a unique placeholder hash
    if (Database::fetch("SELECT code FROM verify_codes WHERE ref_hash = ? AND code <> ?", [$hash, $code])) {
        $hash = hash('sha256', 'dup|' . $code . '|' . $hash);
    }
    Database::query("UPDATE verify_codes SET ref_json = ?, ref_hash = ? WHERE code = ?",
        [json_encode($ref, JSON_UNESCAPED_UNICODE), $hash, $code]);
    return $ref;
}}

/** Upgrade every old admit code that can be linked (cheap after the first run: only codes without 'e'). */
if (!function_exists('admitCodesUpgradeAll')) {
function admitCodesUpgradeAll(): int
{
    verifyCodeEnsureSchema();
    $n = 0;
    foreach (Database::fetchAll("SELECT code, ref_json FROM verify_codes WHERE kind = 'admit' AND ref_json NOT LIKE '%\"e\":%'") as $v) {
        $ref = json_decode((string)$v['ref_json'], true);
        if (!is_array($ref)) continue;
        if (isset(admitCodeUpgrade($v['code'], $ref)['e'])) $n++;
    }
    return $n;
}}

/** What an admit code shows now: [student code, year, exam name, class]. Follows the exam / student rows. */
if (!function_exists('admitCodeCurrent')) {
function admitCodeCurrent(array $ref): array
{
    $s = (string)($ref['s'] ?? ''); $y = (int)($ref['y'] ?? 0); $x = (string)($ref['x'] ?? ''); $c = '';
    if (!empty($ref['sid'])) {
        $st = Database::fetch("SELECT student_id, class FROM students WHERE id = ?", [(int)$ref['sid']]);
        if ($st) { $s = (string)$st['student_id']; $c = (string)$st['class']; }
    }
    if (!empty($ref['e'])) {
        $ex = Database::fetch("SELECT year, class, exam_name FROM exams WHERE id = ?", [(int)$ref['e']]);
        if ($ex) { $y = (int)$ex['year']; $x = (string)$ex['exam_name']; $c = (string)$ex['class']; }
    }
    if ($c === '' && $s !== '') $c = (string)(Database::fetch("SELECT class FROM students WHERE student_id = ?", [$s])['class'] ?? '');
    return [$s, $y, $x, $c];
}}

/** Point every admit code of exam row $from at exam row $to (two exams were joined). */
if (!function_exists('admitCodesRepoint')) {
function admitCodesRepoint(int $from, int $to): int
{
    verifyCodeEnsureSchema();
    $n = 0;
    foreach (Database::fetchAll("SELECT code, ref_json FROM verify_codes WHERE kind = 'admit' AND ref_json LIKE ?", ['%"e":' . $from . ',%']) as $v) {
        $ref = json_decode((string)$v['ref_json'], true);
        if (!is_array($ref) || (int)($ref['e'] ?? 0) !== $from) continue;
        $ref['e'] = $to;
        $hash = verifyCodeHash('admit', ['e' => $to, 'sid' => (int)($ref['sid'] ?? 0)]);
        if (Database::fetch("SELECT code FROM verify_codes WHERE ref_hash = ? AND code <> ?", [$hash, $v['code']])) {
            $hash = hash('sha256', 'dup|' . $v['code'] . '|' . $hash);
        }
        Database::query("UPDATE verify_codes SET ref_json = ?, ref_hash = ? WHERE code = ?",
            [json_encode($ref, JSON_UNESCAPED_UNICODE), $hash, $v['code']]);
        $n++;
    }
    return $n;
}}

/** Every admit code with what it shows now: [code, ref, student code, year, exam name, class]. Batched. */
if (!function_exists('admitCodesAll')) {
function admitCodesAll(): array
{
    verifyCodeEnsureSchema();
    admitCodesUpgradeAll();
    $exams = []; $byId = []; $byCode = [];
    foreach (Database::fetchAll("SELECT id, year, class, exam_name FROM exams") as $e) $exams[(int)$e['id']] = $e;
    foreach (Database::fetchAll("SELECT id, student_id, class FROM students") as $s) { $byId[(int)$s['id']] = $s; $byCode[(string)$s['student_id']] = $s; }
    $out = [];
    foreach (Database::fetchAll("SELECT code, ref_json FROM verify_codes WHERE kind = 'admit'") as $v) {
        $ref = json_decode((string)$v['ref_json'], true);
        if (!is_array($ref)) continue;
        $s = (string)($ref['s'] ?? ''); $y = (int)($ref['y'] ?? 0); $x = (string)($ref['x'] ?? '');
        $st = !empty($ref['sid']) ? ($byId[(int)$ref['sid']] ?? null) : ($byCode[$s] ?? null);
        $c = $st ? (string)$st['class'] : '';
        if ($st) $s = (string)$st['student_id'];
        $ex = !empty($ref['e']) ? ($exams[(int)$ref['e']] ?? null) : null;
        if ($ex) { $y = (int)$ex['year']; $x = (string)$ex['exam_name']; $c = (string)$ex['class']; }
        $out[] = ['code' => $v['code'], 'ref' => $ref, 's' => $s, 'y' => $y, 'x' => $x, 'c' => $c];
    }
    return $out;
}}
