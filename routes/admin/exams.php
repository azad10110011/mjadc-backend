<?php
// Exam name/options endpoints for fee collection & routine pages.

// GET /api/admin/exams?year=X — list exams (id, name, year, class)
$router->get('/api/admin/exams', function () {
    Auth::requireAnyRole(['admin', 'exam_controller', 'administration']);
    $year = trim($_GET['year'] ?? '');
    examStatusEnsure(); // Session 64: status column
    if ($year && preg_match('/^\d{4}$/', $year)) {
        // Session 88: exams that only have a routine so far are created too, so every exam shows up
        Database::query("INSERT IGNORE INTO exams (year, class, exam_name)
                         SELECT DISTINCT year, class, exam_name FROM exam_routines
                         WHERE year = ? AND class IN ('11th','12th') AND exam_name <> ''", [$year]);
    }
    if ($year) {
        $rows = Database::fetchAll("SELECT id, year, class, exam_name, status FROM exams WHERE year = ? ORDER BY id DESC", [(int)$year]);
    } else {
        $rows = Database::fetchAll("SELECT id, year, class, exam_name, status FROM exams ORDER BY id DESC LIMIT 100");
    }
    Response::success($rows);
});

// POST /api/admin/exams  { year, class, exam_name }   — create an exam (Session 88). The name is also
// added to the class's exam-name list in the catalog.
$router->post('/api/admin/exams', function () {
    $user = Auth::requireRole('admin');
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $year = trim((string)($d['year'] ?? ''));
    $class = trim((string)($d['class'] ?? ''));
    $name = trim(preg_replace('/\s+/', ' ', (string)($d['exam_name'] ?? '')));
    $errors = [];
    if (!preg_match('/^\d{4}$/', $year) || (int)$year < 2000 || (int)$year > 2100) $errors[] = 'Enter a valid year';
    if (!in_array($class, ['11th', '12th'], true)) $errors[] = 'Class must be 11th or 12th';
    if ($name === '' || mb_strlen($name) > 50) $errors[] = 'Exam name is required (max 50 characters)';
    elseif (!preg_match('/^[\p{L}\p{N} ().,\'&\/-]+$/u', $name)) $errors[] = 'Exam name contains characters that are not allowed';
    if ($errors) Response::validationError($errors);
    if (Database::fetch("SELECT id FROM exams WHERE year = ? AND class = ? AND exam_name = ?", [$year, $class, $name])) {
        Response::validationError(["$name $year ($class) already exists"]);
    }
    $id = catalogEnsureExam($year, $class, $name);
    $all = catalogSetting('catalog_exam_names', catalogDefaults()['exam_names']);
    $list = (array)($all[$class] ?? []);
    if (!in_array(mb_strtolower($name), array_map('mb_strtolower', $list), true)) {
        $list[] = $name;
        $all[$class] = $list;
        catalogSave('catalog_exam_names', $all, (int)$user['id']);
    }
    Response::success(['id' => $id, 'year' => $year, 'class' => $class, 'exam_name' => $name], "Exam created: $name $year ($class)");
});

// DELETE /api/admin/exams/{id} — only when nothing uses it yet (no results / fees)   (Session 88)
$router->delete('/api/admin/exams/{id}', function ($params) {
    Auth::requireRole('admin');
    $exam = Database::fetch("SELECT * FROM exams WHERE id = ?", [(int)$params['id']]);
    if (!$exam) Response::notFound('Exam not found');
    $uses = [];
    $n = (int)(Database::fetch("SELECT COUNT(*) n FROM exam_results WHERE exam_id = ?", [$exam['id']])['n'] ?? 0);
    if ($n) $uses[] = "$n result(s)";
    $n = (int)(Database::fetch("SELECT COUNT(*) n FROM exam_routines WHERE year = ? AND class = ? AND exam_name = ?", [$exam['year'], $exam['class'], $exam['exam_name']])['n'] ?? 0);
    if ($n) $uses[] = "$n routine day(s)";
    $fees = Database::fetch("SHOW TABLES LIKE 'exam_fees'") ? (int)(Database::fetch("SELECT COUNT(*) n FROM exam_fees WHERE year = ? AND exam_name IN (?, ?)", [$exam['year'], $exam['exam_name'], "{$exam['exam_name']} ({$exam['class']})"])['n'] ?? 0) : 0;
    if ($fees) $uses[] = "$fees fee payment(s)";
    if ($uses) Response::validationError(["Cannot delete {$exam['exam_name']} {$exam['year']} ({$exam['class']}): it has " . implode(', ', $uses)]);
    Database::query("DELETE FROM exams WHERE id = ?", [$exam['id']]);
    Response::success(null, 'Exam deleted');
});

// ---------------------------------------------------------------------------
// POST /api/admin/exams/move  (Session 60)
// { class, from_year, exam_name, to_year, to_exam_name? }  — admin
// Moves / renames ONE class's exam and everything saved under it: the exam itself (results, absents,
// paper selection and transcript links follow its id), routine, result images, seat plans for that class
// only, exam fee payments, waivers, "apply fee to" choices, a fee set for that year only, and the QR
// codes on admit cards already printed (so they verify under the new year / name without a reprint).
// A payment the student already has under the new year / name gets this amount added to it.
// ---------------------------------------------------------------------------
// Session 63 / 64: printed admit-card QR codes. New codes point at the exam row + student row and follow
// every change by themselves; old codes (year / name / student code only) are linked to their rows first.
// Re-point the codes of one class / year / exam(s) to a new year and name. $names maps old name => new
// name (compared trimmed, case-insensitive). Returns how many codes changed.
if (!function_exists('examMoveAdmitCodes')) {
function examMoveAdmitCodes(string $class, int $fy, array $names, int $ty): int
{
    if (!function_exists('admitCodesAll')) return 0;
    $norm = fn($n) => mb_strtolower(trim(preg_replace('/\s+/', ' ', (string)$n)));
    $map = [];
    foreach ($names as $from => $to) $map[$norm($from)] = $to;
    $eids = [];
    $codes = 0;
    foreach (admitCodesAll() as $v) {
        if ($v['y'] !== $fy || $v['c'] !== $class) continue;
        $to = $map[$norm($v['x'])] ?? null;
        if ($to === null) continue;
        $ref = $v['ref'];
        if (!empty($ref['e']) && !empty($ref['sid'])) {
            $eids[$to] ??= catalogEnsureExam((string)$ty, $class, $to);
            if (!$eids[$to] || (int)$ref['e'] === $eids[$to]) continue;
            $ref['e'] = $eids[$to];
            $hash = verifyCodeHash('admit', ['e' => $ref['e'], 'sid' => (int)$ref['sid']]);
        } else {
            if ($v['y'] === $ty && $v['x'] === $to) continue;
            $hash = verifyCodeHash('admit', ['s' => $v['s'], 'y' => $ty, 'x' => $to]);
        }
        $ref['y'] = $ty;
        $ref['x'] = $to;
        // another code already holds the target card: keep both working (unique placeholder hash)
        if (Database::fetch("SELECT code FROM verify_codes WHERE ref_hash = ? AND code <> ?", [$hash, $v['code']])) {
            $hash = hash('sha256', 'moved|' . $v['code'] . '|' . $hash);
        }
        Database::query("UPDATE verify_codes SET ref_json = ?, ref_hash = ? WHERE code = ?", [json_encode($ref, JSON_UNESCAPED_UNICODE), $hash, $v['code']]);
        $codes++;
    }
    return $codes;
}}

// ---------------------------------------------------------------------------
// Move / rename / change the class of ONE exam and everything saved under it (Session 60; class: Session 64).
// A class can be changed only while no marks or fee payments of that class's students are saved under it.
if (!function_exists('examMoveAll')) {
function examMoveAll(string $class, int $fy, string $fn, int $ty, string $tn, ?string $tc = null, bool $keepFee = true): array
{
    $tc = $tc ?: $class;
    $classChange = $tc !== $class;
    $done = [];
    static $tables = null;
    if ($tables === null) $tables = array_map(fn($r) => (string)array_values($r)[0], Database::fetchAll("SHOW TABLES"));
    $has = fn(string $t) => in_array($t, $tables, true);
    // CREATE / ALTER TABLE end a transaction, so all of them first
    if (function_exists('verifyCodeEnsureSchema')) verifyCodeEnsureSchema();
    if (function_exists('duesApplyEnsureSchema')) duesApplyEnsureSchema();
    if (function_exists('examStatusEnsure')) examStatusEnsure();
    if (function_exists('admitCodesUpgradeAll')) admitCodesUpgradeAll(); // old printed codes follow the exam row from now on
    $feeBefore = function_exists('duesExamFee') ? duesExamFee(trim($fn), $class, $fy) : 0.0;
    $pdo = Database::getInstance();
    $pdo->beginTransaction();
    try {
        $src = Database::fetch("SELECT * FROM exams WHERE year = ? AND class = ? AND exam_name = ?", [$fy, $class, $fn]);
        $dst = Database::fetch("SELECT * FROM exams WHERE year = ? AND class = ? AND exam_name = ?", [$ty, $tc, $tn]);
        if ($src && $dst && (int)$src['id'] === (int)$dst['id']) $dst = null; // same row, only spaces / case differ

        // 0. a class change only while nothing of the old class's students is saved under it
        if ($classChange) {
            $why = [];
            $n = $src ? (int)(Database::fetch("SELECT COUNT(*) n FROM exam_results WHERE exam_id = ?", [$src['id']])['n'] ?? 0) : 0;
            if ($n) $why[] = "$n mark(s)";
            if ($has('exam_fees')) {
                $n = (int)(Database::fetch("SELECT COUNT(*) n FROM exam_fees f JOIN students s ON s.user_id = f.student_user_id
                    WHERE f.year = ? AND f.exam_name IN (?, ?) AND s.class = ?", [$fy, $fn, "$fn ($class)", $class])['n'] ?? 0);
                if ($n) $why[] = "$n fee payment(s)";
            }
            if ($why) throw new RuntimeException(trim($fn) . " $fy ($class) already has " . implode(' and ', $why) . " of $class students — its class can no longer be changed. Change its year or name instead.");
        }

        // 1. the exam row (+ everything linked by exam_id; printed QR codes follow the row)
        if ($src && $dst) {
            foreach (['exam_results', 'exam_absents', 'exam_subject_config', 'transcript_verifications'] as $t) {
                if (!$has($t)) continue;
                $n = Database::query("UPDATE IGNORE $t SET exam_id = ? WHERE exam_id = ?", [$dst['id'], $src['id']])->rowCount();
                $left = (int)(Database::fetch("SELECT COUNT(*) n FROM $t WHERE exam_id = ?", [$src['id']])['n'] ?? 0);
                if ($left) throw new RuntimeException("$tn $ty ($tc) already has " . str_replace('_', ' ', $t) . " for the same students — cannot join the two exams");
                if ($n) $done[] = "$n " . str_replace(['exam_', '_'], ['', ' '], $t);
            }
            if (function_exists('admitCodesRepoint')) {
                $n = admitCodesRepoint((int)$src['id'], (int)$dst['id']);
                if ($n) $done[] = "$n printed admit card QR code(s)";
            }
            if (($src['status'] ?? 'running') === 'running') Database::query("UPDATE exams SET status = 'running' WHERE id = ?", [$dst['id']]);
            Database::query("DELETE FROM exams WHERE id = ?", [$src['id']]);
        } elseif ($src) {
            Database::query("UPDATE exams SET year = ?, class = ?, exam_name = ? WHERE id = ?", [$ty, $tc, $tn, $src['id']]);
            $n = (int)(Database::fetch("SELECT COUNT(*) n FROM exam_results WHERE exam_id = ?", [$src['id']])['n'] ?? 0);
            if ($n) $done[] = "$n result mark(s)";
        } elseif (!$dst) {
            Database::query("INSERT INTO exams (year, class, exam_name) VALUES (?, ?, ?)", [$ty, $tc, $tn]);
        }

        // 2. routine + result images (by year / class / name)
        $hasRoutine = (int)(Database::fetch("SELECT COUNT(*) n FROM exam_routines WHERE year = ? AND class = ? AND exam_name = ?", [$ty, $tc, $tn])['n'] ?? 0);
        $n = (int)(Database::fetch("SELECT COUNT(*) n FROM exam_routines WHERE year = ? AND class = ? AND exam_name = ?", [$fy, $class, $fn])['n'] ?? 0);
        if ($n && $hasRoutine && !($fy === $ty && $class === $tc && $fn === $tn)) throw new RuntimeException("$tn $ty ($tc) already has a routine — delete one of the two routines first");
        if ($n) { Database::query("UPDATE exam_routines SET year = ?, class = ?, exam_name = ? WHERE year = ? AND class = ? AND exam_name = ?", [$ty, $tc, $tn, $fy, $class, $fn]); $done[] = "$n routine day(s)"; }
        $n = $has('result_images') ? Database::query("UPDATE result_images SET year = ?, class = ?, exam_name = ? WHERE year = ? AND class = ? AND exam_name = ?", [$ty, $tc, $tn, $fy, $class, $fn])->rowCount() : 0;
        if ($n) $done[] = "$n result image(s)";

        // 3. seat plans made for this class only
        foreach ($has('seat_plans') ? Database::fetchAll("SELECT id, classes FROM seat_plans WHERE year = ? AND exam_name = ?", [(string)$fy, $fn]) : [] as $p) {
            $raw = json_decode((string)$p['classes'], true);
            $cls = is_array($raw) ? array_values(array_unique(array_map('strval', $raw))) : array_values(array_filter(array_map('trim', explode(',', (string)$p['classes']))));
            if ($cls === [$class]) {
                Database::query("UPDATE seat_plans SET year = ?, exam_name = ?, classes = ? WHERE id = ?",
                    [(string)$ty, $tn, is_array($raw) ? json_encode([$tc]) : $tc, $p['id']]);
                $done[] = 'seat plan';
            }
        }

        // 4. fees — saved as "Name" or "Name (11th)"; plain names are shared by both classes, so only
        //    this class's students are moved (a class change has none — checked above).
        $names = [$fn => $tn, "$fn ($class)" => "$tn ($tc)"];
        $paid = 0; $merged = 0; $waived = 0;
        foreach ($names as $from => $to) {
            foreach (!$has('exam_fees') ? [] : Database::fetchAll(
                "SELECT f.* FROM exam_fees f JOIN students s ON s.user_id = f.student_user_id
                 WHERE f.year = ? AND f.exam_name = ? AND s.class = ?", [$fy, $from, $class]) as $f) {
                $other = Database::fetch("SELECT id, amount FROM exam_fees WHERE student_user_id = ? AND year = ? AND exam_name = ? AND id <> ?", [$f['student_user_id'], $ty, $to, $f['id']]);
                if ($other) {
                    Database::query("UPDATE exam_fees SET amount = amount + ? WHERE id = ?", [$f['amount'], $other['id']]);
                    Database::query("DELETE FROM exam_fees WHERE id = ?", [$f['id']]);
                    $merged++;
                } else {
                    Database::query("UPDATE exam_fees SET year = ?, exam_name = ? WHERE id = ?", [$ty, $to, $f['id']]);
                }
                $paid++;
            }
            if ($has('exam_fee_waivers')) $waived += Database::query(
                "UPDATE exam_fee_waivers w JOIN students s ON s.user_id = w.student_user_id
                 SET w.year = ?, w.exam_name = ? WHERE w.year = ? AND w.exam_name = ? AND s.class = ?",
                [$ty, $to, $fy, $from, $class])->rowCount();
        }
        if ($paid) $done[] = "$paid fee payment(s)" . ($merged ? " ($merged added to an existing payment)" : '');
        if ($waived) $done[] = "$waived waiver(s)";
        if ($classChange) {
            // the ticked students belong to the old class — the fee applies to all students of the new class
            $n = Database::query("DELETE FROM exam_fee_applies WHERE year = ? AND class = ? AND exam_name = ?", [$fy, $class, $fn])->rowCount();
            if ($n) $done[] = '"apply fee to" reset to all students';
        } else {
            $n = Database::query("UPDATE IGNORE exam_fee_applies SET year = ?, exam_name = ? WHERE year = ? AND class = ? AND exam_name = ?", [$ty, $tn, $fy, $class, $fn])->rowCount();
            Database::query("DELETE FROM exam_fee_applies WHERE year = ? AND class = ? AND exam_name = ?", [$fy, $class, $fn]);
            if ($n) $done[] = '"apply fee to" choice';
        }

        // 4b. Session 64: absent fee rules and the admin's per-student result / mark entry choices
        if ($has('exam_absent_fee_rules')) {
            $n = Database::query("UPDATE exam_absent_fee_rules SET year = ?, class = ?, exam_name = ? WHERE year = ? AND class = ? AND exam_name = ?",
                [$ty, $tc, $tn, $fy, $class, $fn])->rowCount();
            if ($n) $done[] = "$n absent fee rule(s)";
        }
        if ($has('student_exam_overrides') && !$classChange) {
            $n = Database::query("UPDATE IGNORE student_exam_overrides o JOIN students s ON s.id = o.student_id
                SET o.year = ?, o.exam_name = ? WHERE o.year = ? AND o.exam_name = ? AND s.class = ?", [$ty, $tn, $fy, $fn, $class])->rowCount();
            if ($n) $done[] = "$n per-student result / mark entry choice(s)";
        }

        // 5. a fee set for the old year only → the new year (unless that year already has its own)
        if (function_exists('duesFeeKey')) {
            foreach ($names as $from => $to) {
                $ok = duesFeeKey($from, $fy); $nk = duesFeeKey($to, $ty);
                if ($ok !== $nk && Database::fetch("SELECT id FROM site_settings WHERE setting_key = ?", [$ok])
                    && !Database::fetch("SELECT id FROM site_settings WHERE setting_key = ?", [$nk])) {
                    Database::query("UPDATE site_settings SET setting_key = ? WHERE setting_key = ?", [$nk, $ok]);
                    $done[] = "fee for $fy only → $ty";
                }
            }
            // 5b. Session 64: keep the fee — after a new name or class the all-years fee may not match any more;
            //     then the old fee is saved as the new exam's fee for the new year
            $newKeys = [duesFeeKey("$tn ($tc)", $ty), duesFeeKey($tn, $ty), duesFeeKey("$tn ($tc)"), duesFeeKey($tn)];
            $ph = implode(',', array_fill(0, count($newKeys), '?'));
            if ($keepFee && $feeBefore > 0 && !Database::fetch("SELECT id FROM site_settings WHERE setting_key IN ($ph) AND CAST(setting_value AS DECIMAL(12,2)) > 0", $newKeys)) {
                Database::query("INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?)", [duesFeeKey("$tn ($tc)", $ty), (string)$feeBefore]);
                $done[] = "fee ৳" . round($feeBefore) . " kept";
            }
        }

        // 6. printed admit cards: old codes that could not be linked to the exam row
        $codes = examMoveAdmitCodes($class, $fy, $names, $ty);
        if ($codes) $done[] = "$codes printed admit card QR code(s)";
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $done;
}}

/** Session 64: join exams listed twice (same year + class, names differing only in spaces / line breaks) and
 *  clean stray characters from names. $year null = every year. Returns notes for the admin. */
if (!function_exists('examJoinDuplicates')) {
function examJoinDuplicates(?int $year = null): array
{
    $norm = fn($n) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$n)));
    $clean = fn($n) => trim(preg_replace('/\s+/u', ' ', (string)$n));
    $notes = [];
    $seen = [];
    $rows = $year ? Database::fetchAll("SELECT id, year, class, exam_name FROM exams WHERE year = ? ORDER BY id", [$year])
                  : Database::fetchAll("SELECT id, year, class, exam_name FROM exams ORDER BY id");
    foreach ($rows as $r) {
        $k = $r['year'] . '|' . $r['class'] . '|' . $norm($r['exam_name']);
        if (!isset($seen[$k])) { $seen[$k] = $r; continue; }
        $keep = $seen[$k]; $drop = $r;
        if ($keep['exam_name'] !== $clean($keep['exam_name']) && $drop['exam_name'] === $clean($drop['exam_name'])) [$keep, $drop] = [$drop, $keep];
        try {
            examMoveAll((string)$r['class'], (int)$r['year'], (string)$drop['exam_name'], (int)$r['year'], (string)$keep['exam_name']);
            $seen[$k] = $keep;
            $notes[] = 'Joined the duplicate "' . $clean($drop['exam_name']) . "\" {$r['year']} ({$r['class']}) into one";
        } catch (\Throwable $e) {
            $notes[] = '"' . $clean($drop['exam_name']) . "\" {$r['year']} ({$r['class']}) is listed twice but could not be joined: " . $e->getMessage();
        }
    }
    foreach ($seen as $r) {
        if ($r['exam_name'] === $clean($r['exam_name'])) continue;
        try { examMoveAll((string)$r['class'], (int)$r['year'], (string)$r['exam_name'], (int)$r['year'], $clean($r['exam_name'])); }
        catch (\Throwable $e) { /* leave it */ }
    }
    return $notes;
}}

/** Add an exam name to a class's list in the catalog (Exams & Groups). */
if (!function_exists('examCatalogAdd')) {
function examCatalogAdd(string $class, string $name, int $userId): void
{
    if (!function_exists('catalogSetting')) return;
    $all = catalogSetting('catalog_exam_names', catalogDefaults()['exam_names']);
    $list = (array)($all[$class] ?? []);
    if (!in_array(mb_strtolower($name), array_map('mb_strtolower', $list), true)) {
        $list[] = $name; $all[$class] = $list;
        catalogSave('catalog_exam_names', $all, $userId);
    }
}}

/** After a rename / class change: drop the old name from the class's list when no exam (any year) uses it. */
if (!function_exists('examCatalogDropUnused')) {
function examCatalogDropUnused(string $class, string $name, int $userId): void
{
    if (!function_exists('catalogSetting')) return;
    $name = trim(preg_replace('/\s+/', ' ', $name));
    if (Database::fetch("SELECT id FROM exams WHERE class = ? AND LOWER(TRIM(exam_name)) = LOWER(?) LIMIT 1", [$class, $name])) return;
    $all = catalogSetting('catalog_exam_names', catalogDefaults()['exam_names']);
    $list = (array)($all[$class] ?? []);
    $keep = array_values(array_filter($list, fn($n) => mb_strtolower(trim((string)$n)) !== mb_strtolower($name)));
    if (count($keep) !== count($list)) { $all[$class] = $keep; catalogSave('catalog_exam_names', $all, $userId); }
}}

$router->post('/api/admin/exams/move', function () {
    $user = Auth::requireRole('admin');
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $class = trim((string)($d['class'] ?? ''));
    $tc = trim((string)($d['to_class'] ?? '')) ?: $class;
    $fy = (int)($d['from_year'] ?? 0);
    $ty = (int)($d['to_year'] ?? 0);
    $fn = (string)($d['exam_name'] ?? '');
    $tn = trim(preg_replace('/\s+/', ' ', (string)($d['to_exam_name'] ?? ''))) ?: trim(preg_replace('/\s+/', ' ', $fn));
    $errors = [];
    if (!in_array($class, ['11th', '12th'], true) || !in_array($tc, ['11th', '12th'], true)) $errors[] = 'Class must be 11th or 12th';
    if ($fy < 2000 || $fy > 2100 || $ty < 2000 || $ty > 2100) $errors[] = 'Enter valid years';
    if (trim($fn) === '') $errors[] = 'Exam name is required';
    if ($tn === '' || mb_strlen($tn) > 50) $errors[] = 'New exam name is required (max 50 characters)';
    elseif (!preg_match('/^[\p{L}\p{N} ().,\'&\/-]+$/u', $tn)) $errors[] = 'Exam name contains characters that are not allowed';
    if ($errors) Response::validationError($errors);
    // the stored name may carry stray spaces / line breaks — find the real row
    $row = Database::fetch("SELECT exam_name FROM exams WHERE year = ? AND class = ? AND exam_name = ?", [$fy, $class, $fn])
        ?: Database::fetch("SELECT exam_name FROM exams WHERE year = ? AND class = ? AND LOWER(TRIM(REPLACE(REPLACE(exam_name, '\r', ''), '\n', ''))) = LOWER(?) LIMIT 1", [$fy, $class, trim($fn)]);
    if ($row) $fn = (string)$row['exam_name'];
    if ($fy === $ty && $fn === $tn && $class === $tc) Response::validationError(['Nothing to change — pick another year, class or name']);
    try {
        $done = examMoveAll($class, $fy, $fn, $ty, $tn, $tc, ($d['keep_fee'] ?? true) !== false); // Exam Fee Set's Edit saves the fees itself
    } catch (\RuntimeException $e) {
        Response::validationError([$e->getMessage()]);
    }
    if ($tn !== $fn || $tc !== $class) {
        examCatalogAdd($tc, $tn, (int)$user['id']);
        // Session 66b: the old name stays in Exams & Groups — names are picked from that list everywhere now,
        // so dropping it would make it impossible to move the exam back. Remove names in Exams & Groups.
    }
    Response::success(['moved' => $done],
        trim($fn) . " $fy ($class) → $tn $ty ($tc)" . ($done ? ': moved ' . implode(', ', $done) : ' (nothing was saved under it yet)'));
});

// ---------------------------------------------------------------------------
// Session 64: running / finished. POST /api/admin/exams/status { year, class, exam_name, status }
// Finished: only the admin can collect / waive its fee or enter / change its marks. Reversible any time.
$router->post('/api/admin/exams/status', function () {
    Auth::requireRole('admin');
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $year = (int)($d['year'] ?? 0);
    $class = trim((string)($d['class'] ?? ''));
    $name = trim(preg_replace('/\s+/', ' ', (string)($d['exam_name'] ?? '')));
    $status = (string)($d['status'] ?? '');
    $errors = [];
    if ($year < 2000 || $year > 2100) $errors[] = 'Enter a valid year';
    if (!in_array($class, ['11th', '12th'], true)) $errors[] = 'Class must be 11th or 12th';
    if ($name === '') $errors[] = 'Exam name is required';
    if (!in_array($status, ['running', 'finished'], true)) $errors[] = 'Status must be running or finished';
    if ($errors) Response::validationError($errors);
    examStatusEnsure();
    $id = catalogEnsureExam((string)$year, $class, $name);
    if (!$id) Response::validationError(['Exam not found']);
    Database::query("UPDATE exams SET status = ? WHERE year = ? AND class = ? AND LOWER(TRIM(exam_name)) = LOWER(?)", [$status, $year, $class, $name]);
    Response::success(['status' => $status], $status === 'finished'
        ? "$name $year ($class) is finished — only the admin can now collect its fee or enter marks"
        : "$name $year ($class) is running again");
});

// ---------------------------------------------------------------------------
// Session 64: GET /api/admin/exams/overview?year= — every exam of the year per class with its status, fees,
// who the fee applies to and what was collected. Exams listed twice (same name apart from spaces / case) are
// joined into one first. 'other_fees' = saved all-years fees that match no exam name any more.
$router->get('/api/admin/exams/overview', function () {
    Auth::requireRole('admin');
    $year = (int)($_GET['year'] ?? 0);
    if ($year < 2000 || $year > 2100) Response::validationError(['Enter a valid year']);
    examStatusEnsure();
    duesApplyEnsureSchema();
    $norm = fn($n) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$n)));
    $clean = fn($n) => trim(preg_replace('/\s+/u', ' ', (string)$n));

    // exams that only have a routine so far
    Database::query("INSERT IGNORE INTO exams (year, class, exam_name)
                     SELECT DISTINCT year, class, exam_name FROM exam_routines
                     WHERE year = ? AND class IN ('11th','12th') AND exam_name <> ''", [$year]);

    // 1. remove duplicates (names that differ only in spaces / line breaks) — joined into one
    $notes = examJoinDuplicates($year);

    // 2. every exam of the year + the class's names from Exams & Groups (not created for this year yet)
    $exams = [];
    foreach (Database::fetchAll("SELECT id, class, exam_name, status FROM exams WHERE year = ? AND class IN ('11th','12th') ORDER BY id", [$year]) as $r) {
        $exams[$r['class'] . '|' . $norm($r['exam_name'])] = ['id' => (int)$r['id'], 'class' => $r['class'], 'exam_name' => $clean($r['exam_name']), 'status' => $r['status'] ?: 'running'];
    }
    $catalog = function_exists('catalogExamNames') ? catalogExamNames() : [];
    foreach (['11th', '12th'] as $c) {
        foreach ((array)($catalog[$c] ?? []) as $n) {
            $k = "$c|" . $norm($n);
            if (!isset($exams[$k]) && $clean($n) !== '') $exams[$k] = ['id' => null, 'class' => $c, 'exam_name' => $clean($n), 'status' => 'running'];
        }
    }

    // 3. fees, apply choice, collection
    $setting = function (string $key): ?float {
        $r = Database::fetch("SELECT setting_value FROM site_settings WHERE setting_key = ?", [$key]);
        return $r ? (float)$r['setting_value'] : null;
    };
    $count = [];
    foreach (Database::fetchAll("SELECT class, COUNT(*) n FROM students GROUP BY class") as $r) $count[(string)$r['class']] = (int)$r['n'];
    $out = [];
    foreach ($exams as $e) {
        $n = $e['exam_name']; $c = $e['class'];
        $feeAll = $setting(duesFeeKey("$n ($c)")) ?? $setting(duesFeeKey($n));
        $feeYear = $setting(duesFeeKey("$n ($c)", $year)) ?? $setting(duesFeeKey($n, $year));
        $ap = Database::fetchAll("SELECT student_user_id FROM exam_fee_applies WHERE year = ? AND class = ? AND exam_name = ?", [$year, $c, $n]);
        $picked = count(array_filter($ap, fn($a) => (int)$a['student_user_id'] > 0));
        $applyMode = !$ap ? 'all' : ($picked ? 'selected' : 'none');
        $pay = Database::fetch("SELECT COUNT(DISTINCT f.student_user_id) n, COALESCE(SUM(f.amount), 0) a FROM exam_fees f JOIN students s ON s.user_id = f.student_user_id
                                WHERE f.year = ? AND f.exam_name IN (?, ?) AND s.class = ?", [$year, $n, "$n ($c)", $c]);
        $out[] = $e + [
            'year' => $year,
            'fee_all' => $feeAll, 'fee_year' => $feeYear, 'fee' => $feeYear ?? $feeAll ?? 0,
            'apply' => $applyMode, 'apply_count' => $applyMode === 'selected' ? $picked : ($applyMode === 'all' ? ($count[$c] ?? 0) : 0),
            'students' => $count[$c] ?? 0,
            'paid_students' => (int)($pay['n'] ?? 0), 'paid_total' => round((float)($pay['a'] ?? 0), 2),
        ];
    }
    usort($out, fn($a, $b) => [$a['class'], $a['id'] === null ? 1 : 0, $a['id'] ?? 0] <=> [$b['class'], $b['id'] === null ? 1 : 0, $b['id'] ?? 0]);

    // 4. saved all-years fees that no exam name of either class uses any more
    $used = [];
    foreach (Database::fetchAll("SELECT DISTINCT class, exam_name FROM exams") as $r) { $used[duesFeeKey($clean($r['exam_name']) . " ({$r['class']})")] = 1; $used[duesFeeKey($clean($r['exam_name']))] = 1; }
    foreach (['11th', '12th'] as $c) foreach ((array)($catalog[$c] ?? []) as $n) { $used[duesFeeKey($clean($n) . " ($c)")] = 1; $used[duesFeeKey($clean($n))] = 1; }
    $other = [];
    foreach (Database::fetchAll("SELECT setting_key, setting_value FROM site_settings WHERE setting_key LIKE 'exam_fee_amount_%' ORDER BY setting_key") as $r) {
        if (isset($used[$r['setting_key']])) continue;
        $name = ucwords(str_replace('_', ' ', preg_replace('/^exam_fee_amount_/', '', $r['setting_key'])));
        $other[] = ['exam_name' => $name, 'key' => $r['setting_key'], 'amount' => (float)$r['setting_value']];
    }
    Response::success(['exams' => $out, 'other_fees' => $other, 'notes' => $notes]);
});

// Session 64b: GET /api/admin/exams/list-all — every exam of every year with its status, routine dates, fee,
// payments and marks so far. Used by the "Running Exams" page (running ones; finished ones on request).
$router->get('/api/admin/exams/list-all', function () {
    Auth::requireRole('admin');
    examStatusEnsure();
    $notes = examJoinDuplicates();
    $count = [];
    foreach (Database::fetchAll("SELECT class, COUNT(*) n FROM students GROUP BY class") as $r) $count[(string)$r['class']] = (int)$r['n'];
    $dates = [];
    foreach (Database::fetchAll("SELECT year, class, exam_name, MIN(exam_date) d1, MAX(exam_date) d2, COUNT(*) n FROM exam_routines GROUP BY year, class, exam_name") as $r) {
        $dates[$r['year'] . '|' . $r['class'] . '|' . mb_strtolower(trim($r['exam_name']))] = $r;
    }
    $marks = [];
    foreach (Database::fetchAll("SELECT exam_id, COUNT(*) n, COUNT(DISTINCT student_id) st FROM exam_results GROUP BY exam_id") as $r) $marks[(int)$r['exam_id']] = $r;
    // fees set for all years / for this year only (Running Exams › Edit shows both, like Exam Fee Set)
    $setting = function (string $key): ?float {
        $r = Database::fetch("SELECT setting_value FROM site_settings WHERE setting_key = ?", [$key]);
        return $r ? (float)$r['setting_value'] : null;
    };
    $out = [];
    foreach (Database::fetchAll("SELECT id, year, class, exam_name, status FROM exams WHERE class IN ('11th','12th') ORDER BY year DESC, class, id") as $e) {
        $n = trim(preg_replace('/\s+/u', ' ', (string)$e['exam_name'])); $c = (string)$e['class']; $y = (int)$e['year'];
        $d = $dates["$y|$c|" . mb_strtolower($n)] ?? null;
        $pay = Database::fetch("SELECT COUNT(DISTINCT f.student_user_id) n, COALESCE(SUM(f.amount), 0) a FROM exam_fees f JOIN students s ON s.user_id = f.student_user_id
                                WHERE f.year = ? AND f.exam_name IN (?, ?) AND s.class = ?", [$y, $n, "$n ($c)", $c]);
        $out[] = [
            'id' => (int)$e['id'], 'year' => $y, 'class' => $c, 'exam_name' => $n, 'status' => $e['status'] ?: 'running',
            'first_date' => $d['d1'] ?? null, 'last_date' => $d['d2'] ?? null, 'routine_days' => (int)($d['n'] ?? 0),
            'fee' => duesExamFee($n, $c, $y), 'students' => $count[$c] ?? 0,
            'fee_all' => $setting(duesFeeKey("$n ($c)")) ?? $setting(duesFeeKey($n)),
            'fee_year' => $setting(duesFeeKey("$n ($c)", $y)) ?? $setting(duesFeeKey($n, $y)),
            'paid_students' => (int)($pay['n'] ?? 0), 'paid_total' => round((float)($pay['a'] ?? 0), 2),
            'marks' => (int)($marks[(int)$e['id']]['n'] ?? 0), 'marked_students' => (int)($marks[(int)$e['id']]['st'] ?? 0),
        ];
    }
    Response::success(['exams' => $out, 'notes' => $notes]);
});

// Session 63 / 64: printed admit-card QR codes grouped by the year / exam they show now (and the class),
// so a batch can be moved by itself — e.g. cards printed for the wrong exam.
$router->get('/api/admin/exams/admit-codes', function () {
    Auth::requireRole('admin');
    if (!function_exists('admitCodesAll')) Response::success([]);
    $g = [];
    foreach (admitCodesAll() as $v) {
        $k = "{$v['y']}|{$v['c']}|{$v['x']}";
        if (!isset($g[$k])) $g[$k] = ['year' => $v['y'], 'class' => $v['c'], 'exam_name' => $v['x'], 'cards' => 0];
        $g[$k]['cards']++;
    }
    $rows = array_values($g);
    usort($rows, fn($a, $b) => [$b['year'], $a['class'], $a['exam_name']] <=> [$a['year'], $b['class'], $b['exam_name']]);
    Response::success($rows);
});

$router->post('/api/admin/exams/admit-codes/move', function () {
    Auth::requireRole('admin');
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $class = trim((string)($d['class'] ?? ''));
    $fy = (int)($d['from_year'] ?? 0);
    $ty = (int)($d['to_year'] ?? 0);
    $fn = (string)($d['exam_name'] ?? '');
    $tn = trim(preg_replace('/\s+/', ' ', (string)($d['to_exam_name'] ?? ''))) ?: trim($fn);
    $errors = [];
    if (!in_array($class, ['11th', '12th'], true)) $errors[] = 'Class must be 11th or 12th';
    if ($fy < 2000 || $fy > 2100 || $ty < 2000 || $ty > 2100) $errors[] = 'Enter valid years';
    if (trim($fn) === '') $errors[] = 'Exam name is required';
    if ($tn === '' || mb_strlen($tn) > 50) $errors[] = 'New exam name is required (max 50 characters)';
    elseif (!preg_match('/^[\p{L}\p{N} ().,\'&\/-]+$/u', $tn)) $errors[] = 'Exam name contains characters that are not allowed';
    if ($errors) Response::validationError($errors);
    if ($fy === $ty && trim($fn) === $tn) Response::validationError(['Nothing to change — pick another year or name']);
    verifyCodeEnsureSchema(); // CREATE TABLE would end the transaction, so before it
    admitCodesUpgradeAll();
    $pdo = Database::getInstance();
    $pdo->beginTransaction();
    try {
        $n = examMoveAdmitCodes($class, $fy, [$fn => $tn], $ty);
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    Response::success(['moved' => $n], $n
        ? "$n printed admit card QR code(s) of $fn $fy ($class) now show $tn $ty"
        : "No printed admit card QR codes found for $fn $fy ($class)");
});
