<?php

// Fee Due Rules (Session 100) — admin.
//   GET  /api/admin/due-rules            { settings, filters, holds }
//   PUT  /api/admin/due-rules            { mark_entry, result_hold, absent_fee, absent_fee_amount, absent_when }
//   POST /api/admin/due-rules/preview    { year, class, exam_name, group? } → every student's due status + counts
//   GET/PUT /api/admin/due-rules/mark-rules, DELETE …/{id}  (Session 81) mark-entry rule for a selected exam

$router->get('/api/admin/due-rules', function () {
    Auth::requireRole('admin');
    Response::success(['settings' => duesSettings(), 'filters' => DUES_FILTERS, 'holds' => DUES_HOLDS]);
});

$router->put('/api/admin/due-rules', function () {
    $user = Auth::requireRole('admin');
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $cur = duesSettings();
    $mark = $d['mark_entry'] ?? $cur['mark_entry'];
    $hold = $d['result_hold'] ?? $cur['result_hold'];
    $errors = [];
    if (!in_array($mark, ['all', 'exam_paid', 'tuition_paid', 'all_paid'], true)) $errors[] = 'Mark entry rule must be all, exam_paid, tuition_paid or all_paid';
    if (!isset(DUES_HOLDS[$hold])) $errors[] = 'Result hold rule must be none, exam_due, tuition_due or any_due';
    // Session 63: exam fee of an absent student
    $absFee = $d['absent_fee'] ?? $cur['absent_fee'];
    $absAmt = $d['absent_fee_amount'] ?? $cur['absent_fee_amount'];
    $absWhen = $d['absent_when'] ?? $cur['absent_when'];
    if (!in_array($absFee, ['full', 'none', 'amount'], true)) $errors[] = 'Absent fee must be full, none or amount';
    if (!is_numeric($absAmt) || (float)$absAmt < 0) $errors[] = 'Absent fee amount must be 0 or more';
    elseif ($absFee === 'amount' && (float)$absAmt <= 0) $errors[] = 'Enter the exam fee amount for absent students';
    if (!in_array($absWhen, ['whole', 'any'], true)) $errors[] = 'Absent must be whole or any';
    if ($errors) Response::validationError($errors);
    $json = json_encode(['mark_entry' => $mark, 'result_hold' => $hold,
        'absent_fee' => $absFee, 'absent_fee_amount' => round((float)$absAmt, 2), 'absent_when' => $absWhen]);
    if (Database::fetch("SELECT id FROM site_settings WHERE setting_key = 'due_rules'")) {
        Database::query("UPDATE site_settings SET setting_value = ?, updated_by = ? WHERE setting_key = 'due_rules'", [$json, $user['id']]);
    } else {
        Database::query("INSERT INTO site_settings (setting_key, setting_value, updated_by) VALUES ('due_rules', ?, ?)", [$json, $user['id']]);
    }
    Response::success(duesSettings(), 'Due rules saved');
});

$router->post('/api/admin/due-rules/preview', function () {
    Auth::requireRole('admin');
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $year = (int)($d['year'] ?? 0);
    $class = trim((string)($d['class'] ?? ''));
    $exam = trim((string)($d['exam_name'] ?? ''));
    $group = trim((string)($d['group'] ?? ''));
    if (!$year || $class === '' || $exam === '') Response::validationError(['year, class and exam_name are required']);
    $sql = "SELECT id, user_id, student_id, name, class, class_roll, student_group FROM students WHERE class = ?";
    $params = [$class];
    if ($group !== '') { $sql .= " AND student_group = ?"; $params[] = $group; }
    $rows = Database::fetchAll($sql . " ORDER BY " . (function_exists('catalogGroupOrderSql') ? catalogGroupOrderSql('student_group') . ', ' : '') . "CAST(class_roll AS UNSIGNED), student_id", $params);
    $status = duesStatusFor($rows, $year, $exam);
    $rules = duesSettings();
    $markRule = duesMarkRule($year, $exam, $class); // Session 81: this exam's rule, else the default
    $counts = ['total' => count($rows), 'exam_paid' => 0, 'tuition_clear' => 0, 'all_clear' => 0, 'mark_entry_allowed' => 0, 'held' => 0];
    $list = [];
    foreach ($rows as $r) {
        $st = $status[(int)$r['id']];
        $allowed = duesMarkAllowed($st, $markRule);
        $held = duesHeld($st, $rules['result_hold']);
        $counts['exam_paid'] += $st['exam_paid'] ? 1 : 0;
        $counts['tuition_clear'] += $st['tuition_clear'] ? 1 : 0;
        $counts['all_clear'] += $st['all_clear'] ? 1 : 0;
        $counts['mark_entry_allowed'] += $allowed ? 1 : 0;
        $counts['held'] += $held ? 1 : 0;
        $list[] = ['sid' => (int)$r['id'], 'student_id' => $r['student_id'], 'name' => $r['name'], 'class_roll' => $r['class_roll'], 'group' => $r['student_group'],
            'mark_entry_allowed' => $allowed, 'held' => $held] + $st;
    }
    Response::success(['rules' => $rules, 'mark_rule' => $markRule, 'counts' => $counts, 'exam_fee' => duesExamFee($exam, $class, (int)$year ?: null), 'students' => $list]);
});

// ---------------------------------------------------------------------------
// Session 63c: exam fee for ABSENT students, per exam (year + class + exam), for all absent students or selected ones.
//   GET    /api/admin/due-rules/absent-students?year=&class=&exam_name=   students marked absent in that exam
//   GET    /api/admin/due-rules/absent-fee?year=                          saved rules (all years when no year)
//   POST   /api/admin/due-rules/absent-fee  { id?, year, class, exam_name, students: 'all' | [students.id], absent_fee, amount, absent_when }
//   DELETE /api/admin/due-rules/absent-fee/{id}
$router->get('/api/admin/due-rules/absent-students', function () {
    Auth::requireRole('admin');
    $year = (int)($_GET['year'] ?? 0);
    $class = trim((string)($_GET['class'] ?? ''));
    $exam = duesExamBase(trim((string)($_GET['exam_name'] ?? '')));
    if (!$year || $class === '' || $exam === '') Response::validationError(['year, class and exam_name are required']);
    if (!Database::fetch("SHOW TABLES LIKE 'exam_absents'")) Response::success([]);
    $rows = Database::fetchAll(
        "SELECT s.id, s.student_id, s.name, s.class_roll, s.student_group, s.compulsory_subjects, s.selective_subjects, s.optional_subject,
                a.exam_id, GROUP_CONCAT(a.subject ORDER BY a.subject SEPARATOR '\n') subjects
         FROM exam_absents a JOIN exams e ON e.id = a.exam_id JOIN students s ON s.id = a.student_id
         WHERE e.year = ? AND e.class = ? AND e.exam_name = ?
         GROUP BY s.id, a.exam_id ORDER BY CAST(s.class_roll AS UNSIGNED), s.student_id", [$year, $class, $exam]);
    $out = [];
    foreach ($rows as $r) {
        // Session 63e: only the subjects this student takes; skip students absent only in subjects they don't take
        $taken = duesAbsentTakenSubjects($r, explode("\n", (string)$r['subjects']));
        if (!$taken) continue;
        $r['subjects'] = implode(', ', $taken);
        unset($r['compulsory_subjects'], $r['selective_subjects'], $r['optional_subject']);
        $r['has_marks'] = duesHasRealMarks((int)$r['exam_id'], (int)$r['id']);
        $r['id'] = (int)$r['id'];
        unset($r['exam_id']);
        $out[] = $r;
    }
    Response::success($out);
});

$router->get('/api/admin/due-rules/absent-fee', function () {
    Auth::requireRole('admin');
    duesAbsentRulesEnsureSchema();
    $year = (int)($_GET['year'] ?? 0);
    $rows = Database::fetchAll("SELECT * FROM exam_absent_fee_rules" . ($year ? " WHERE year = ?" : "") . " ORDER BY year DESC, class, exam_name, id", $year ? [$year] : []);
    foreach ($rows as &$r) {
        $ids = $r['student_ids'] !== null && $r['student_ids'] !== '' ? array_map('intval', (array)json_decode((string)$r['student_ids'], true)) : null;
        $r['students'] = $ids === null ? 'all' : $ids;
        $r['student_list'] = $ids ? Database::fetchAll("SELECT id, student_id, name FROM students WHERE id IN (" . implode(',', $ids) . ") ORDER BY student_id") : [];
        $r['amount'] = (float)$r['amount'];
        unset($r['student_ids']);
    }
    unset($r);
    Response::success($rows);
});

$router->post('/api/admin/due-rules/absent-fee', function () {
    $user = Auth::requireRole('admin');
    duesAbsentRulesEnsureSchema();
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $year = (int)($d['year'] ?? 0);
    $class = trim((string)($d['class'] ?? ''));
    $exam = duesExamBase(trim(preg_replace('/\s+/', ' ', (string)($d['exam_name'] ?? ''))));
    $mode = (string)($d['absent_fee'] ?? '');
    $amount = $d['amount'] ?? 0;
    $when = (string)($d['absent_when'] ?? 'whole');
    $students = $d['students'] ?? 'all';
    $errors = [];
    if ($year < 2000 || $year > 2100) $errors[] = 'Choose a year';
    if (!in_array($class, ['11th', '12th'], true)) $errors[] = 'Choose a class';
    if ($exam === '') $errors[] = 'Choose an exam';
    if (!in_array($mode, ['full', 'none', 'amount'], true)) $errors[] = 'Choose the exam fee for absent students';
    if (!is_numeric($amount) || (float)$amount < 0) $errors[] = 'Amount must be 0 or more';
    elseif ($mode === 'amount' && (float)$amount <= 0) $errors[] = 'Enter the amount for absent students';
    if (!in_array($when, ['whole', 'any'], true)) $errors[] = 'Choose when a student counts as absent';
    $ids = null;
    if ($students !== 'all') {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)$students))));
        if (!$ids) $errors[] = 'Tick at least one student (or choose all absent students)';
        elseif (count(Database::fetchAll("SELECT id FROM students WHERE id IN (" . implode(',', $ids) . ")")) !== count($ids)) $errors[] = 'Some students were not found';
    }
    if ($errors) Response::validationError($errors);
    $json = $ids === null ? null : json_encode($ids);
    $id = (int)($d['id'] ?? 0);
    if (!$id && $ids === null) {
        // one "all absent students" rule per exam — saving again updates it
        $id = (int)(Database::fetch("SELECT id FROM exam_absent_fee_rules WHERE year = ? AND class = ? AND exam_name = ? AND (student_ids IS NULL OR student_ids = '')", [$year, $class, $exam])['id'] ?? 0);
    }
    if ($id) {
        if (!Database::fetch("SELECT id FROM exam_absent_fee_rules WHERE id = ?", [$id])) Response::notFound('Rule not found');
        Database::query("UPDATE exam_absent_fee_rules SET year = ?, class = ?, exam_name = ?, student_ids = ?, absent_fee = ?, amount = ?, absent_when = ?, updated_by = ? WHERE id = ?",
            [$year, $class, $exam, $json, $mode, round((float)$amount, 2), $when, $user['id'], $id]);
    } else {
        Database::query("INSERT INTO exam_absent_fee_rules (year, class, exam_name, student_ids, absent_fee, amount, absent_when, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            [$year, $class, $exam, $json, $mode, round((float)$amount, 2), $when, $user['id']]);
        $id = (int)Database::getInstance()->lastInsertId();
    }
    // a student has one "ticked students" rule per exam: take these students out of the exam's other such rules
    if ($ids !== null) {
        foreach (Database::fetchAll("SELECT id, student_ids FROM exam_absent_fee_rules WHERE year = ? AND class = ? AND exam_name = ? AND id <> ? AND student_ids IS NOT NULL AND student_ids <> ''", [$year, $class, $exam, $id]) as $o) {
            $rest = array_values(array_diff(array_map('intval', (array)json_decode((string)$o['student_ids'], true)), $ids));
            if (!$rest) Database::query("DELETE FROM exam_absent_fee_rules WHERE id = ?", [$o['id']]);
            else Database::query("UPDATE exam_absent_fee_rules SET student_ids = ? WHERE id = ?", [json_encode($rest), $o['id']]);
        }
    }
    Response::success(['id' => $id], "Saved: $exam $year ($class), " . ($ids === null ? 'all absent students' : count($ids) . ' student(s)'));
});

$router->delete('/api/admin/due-rules/absent-fee/{id}', function ($params) {
    Auth::requireRole('admin');
    duesAbsentRulesEnsureSchema();
    if (!Database::fetch("SELECT id FROM exam_absent_fee_rules WHERE id = ?", [(int)$params['id']])) Response::notFound('Rule not found');
    Database::query("DELETE FROM exam_absent_fee_rules WHERE id = ?", [(int)$params['id']]);
    Response::success(null, 'Rule deleted — the default rule applies again');
});

// Session 63f: admin's per-student choices for one exam.
//   POST /api/admin/due-rules/hold       { student_id (students.id), year, exam_name, mode: 'show' | 'hold' | 'auto' }
//   POST /api/admin/due-rules/mark-entry { student_id (students.id), year, exam_name, mode: 'allow' | 'block' | 'auto' }
// 'auto' clears the choice so the Fee Due Rules apply again.
function dueRulesSetOverride(string $col, array $modes, string $modeError): array
{
    $user = Auth::requireRole('admin');
    duesOverrideEnsureSchema();
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $sid = (int)($d['student_id'] ?? 0);
    $year = (int)($d['year'] ?? 0);
    $exam = duesExamBase(trim((string)($d['exam_name'] ?? '')));
    $mode = (string)($d['mode'] ?? '');
    $errors = [];
    if (!$sid || !Database::fetch("SELECT id FROM students WHERE id = ?", [$sid])) $errors[] = 'Student not found';
    if ($year < 2000 || $year > 2100) $errors[] = 'Enter a valid year';
    if ($exam === '') $errors[] = 'Exam is required';
    if (!in_array($mode, array_merge($modes, ['auto']), true)) $errors[] = $modeError;
    if ($errors) Response::validationError($errors);
    $val = $mode === 'auto' ? null : $mode;
    Database::query("INSERT INTO student_exam_overrides (student_id, year, exam_name, $col, set_by) VALUES (?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE $col = VALUES($col), set_by = VALUES(set_by)", [$sid, $year, $exam, $val, $user['id']]);
    Database::query("DELETE FROM student_exam_overrides WHERE student_id = ? AND year = ? AND exam_name = ? AND hold_mode IS NULL AND mark_mode IS NULL", [$sid, $year, $exam]);
    return [$mode];
}

$router->post('/api/admin/due-rules/hold', function () {
    [$mode] = dueRulesSetOverride('hold_mode', ['show', 'hold'], 'Choose visible, on hold or automatic');
    Response::success(['mode' => $mode], $mode === 'auto' ? 'Result follows the hold rule again' : ($mode === 'show' ? 'Result set to visible' : 'Result set to on hold'));
});

$router->post('/api/admin/due-rules/mark-entry', function () {
    [$mode] = dueRulesSetOverride('mark_mode', ['allow', 'block'], 'Choose allowed, not allowed or automatic');
    Response::success(['mode' => $mode], $mode === 'auto' ? 'Mark entry follows the rule again' : ($mode === 'allow' ? 'Mark entry allowed' : 'Mark entry not allowed'));
});


// ---------------------------------------------------------------- Session 81: mark-entry rule per exam
$router->get('/api/admin/due-rules/mark-rules', function () {
    Auth::requireRole('admin');
    duesMarkRulesEnsureSchema();
    $rows = Database::fetchAll("SELECT id, year, class, exam_name, rule FROM dues_mark_rules ORDER BY year DESC, exam_name, class");
    foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['year'] = (int)$r['year']; }
    unset($r);
    Response::success(['default' => duesSettings()['mark_entry'], 'rules' => $rows]);
});

$router->put('/api/admin/due-rules/mark-rules', function () {
    $user = Auth::requireRole('admin');
    duesMarkRulesEnsureSchema();
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $year = (int)($d['year'] ?? 0);
    $class = trim((string)($d['class'] ?? ''));
    $exam = trim(preg_replace('/\s+/', ' ', (string)($d['exam_name'] ?? '')));
    $rule = (string)($d['rule'] ?? '');
    $errors = [];
    if ($year < 2000 || $year > 2100) $errors[] = 'Choose a valid year';
    if ($exam === '' || mb_strlen($exam) > 100) $errors[] = 'Choose the exam';
    if (!in_array($class, ['', '11th', '12th', 'Old'], true)) $errors[] = 'Class must be 11th, 12th, Old or all classes';
    if (!in_array($rule, ['all', 'exam_paid', 'tuition_paid', 'all_paid'], true)) $errors[] = 'Rule must be all, exam_paid, tuition_paid or all_paid';
    if ($errors) Response::validationError($errors);
    Database::query(
        "INSERT INTO dues_mark_rules (year, class, exam_name, rule, updated_by) VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE rule = VALUES(rule), updated_by = VALUES(updated_by)",
        [$year, $class, $exam, $rule, (int)$user['id']]
    );
    Response::success(null, "$exam $year" . ($class !== '' ? " ($class)" : ' (all classes)') . ': mark entry for ' . strtolower(DUES_FILTERS[$rule] ?? $rule) . '.');
});

$router->delete('/api/admin/due-rules/mark-rules/{id}', function ($params) {
    Auth::requireRole('admin');
    duesMarkRulesEnsureSchema();
    Database::query("DELETE FROM dues_mark_rules WHERE id = ?", [(int)$params['id']]);
    Response::success(null, 'Rule removed — this exam now follows the default.');
});
