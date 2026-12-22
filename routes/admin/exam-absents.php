<?php
// Admin-set absent students (Session 132): admin marks a student absent for an internal exam + subject.
// Once absent, the subject teacher cannot enter marks for that student (enforced in routes/teacher/results.php).
// Students are picked by ID / name / mobile / father's number, or filtered to those with a payment due.

if (!function_exists('examAbsentEnsureSchema')) {
function examAbsentEnsureSchema(): void
{
    static $done = false;
    if ($done) return;
    Database::query(
        "CREATE TABLE IF NOT EXISTS exam_absents (
            id INT AUTO_INCREMENT PRIMARY KEY,
            exam_id INT NOT NULL,
            student_id INT NOT NULL,
            subject VARCHAR(191) NOT NULL,
            note VARCHAR(255) NULL,
            set_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_exam_student_subject (exam_id, student_id, subject),
            KEY idx_exam_subject (exam_id, subject)
        )"
    );
    if (function_exists('auditTrackTable')) auditTrackTable('exam_absents');
    $done = true;
}}

// Canonical BASE subject (ICT-safe). Absence applies to the whole subject, so a paper key reduces to its
// base: "Biology-2" / "Biology - Biology-2" -> "Biology". This lets an admin "absent in Biology" block the
// teacher's "Biology-2" mark entry. Subjects with a real hyphen but no paper (ICT) are left unchanged.
if (!function_exists('examAbsentCanon')) {
function examAbsentCanon(string $s): string
{
    $s = trim($s);
    $s = preg_replace('/\s+-\s+.+$/u', '', $s) ?? $s;   // "Subject - Paper" -> "Subject"
    $s = preg_replace('/-\s*\d+$/u', '', $s) ?? $s;      // "Biology-2" -> "Biology"
    $s = trim($s);
    return function_exists('subjectCanonicalName') ? subjectCanonicalName($s) : $s;
}}

// Session 140: admin toggle — do teacher/EC mark-entry pages SHOW absent students (locked) or HIDE them?
// Stored in site_settings key 'teacher_absent_visibility' as 'show' (default) or 'hide'.
// Session 78: that setting is now the DEFAULT for all exams; the admin can set a different rule for a
// selected exam (year + exam, one class or all classes) in exam_absent_visibility_rules.
if (!function_exists('examAbsentVisibilityEnsureSchema')) {
function examAbsentVisibilityEnsureSchema(): void
{
    static $done = false;
    if ($done) return;
    Database::query(
        "CREATE TABLE IF NOT EXISTS exam_absent_visibility_rules (
            id INT AUTO_INCREMENT PRIMARY KEY,
            year INT NOT NULL,
            class VARCHAR(20) NOT NULL DEFAULT '',
            exam_name VARCHAR(100) NOT NULL,
            visibility VARCHAR(4) NOT NULL DEFAULT 'show',
            updated_by INT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_year_class_exam (year, class, exam_name)
        )"
    );
    if (function_exists('auditTrackTable')) auditTrackTable('exam_absent_visibility_rules');
    $done = true;
}}

if (!function_exists('examAbsentVisibilityDefault')) {
function examAbsentVisibilityDefault(): string
{
    $row = Database::fetch("SELECT setting_value FROM site_settings WHERE setting_key = 'teacher_absent_visibility' LIMIT 1");
    $v = $row ? strtolower(trim((string)$row['setting_value'])) : 'show';
    return $v === 'hide' ? 'hide' : 'show';
}}

/** 'show' | 'hide' for an exam: its own class rule, else its all-classes rule, else the default. */
if (!function_exists('examAbsentVisibility')) {
function examAbsentVisibility(?int $year = null, ?string $class = null, ?string $examName = null): string
{
    if ($year && $examName !== null && trim($examName) !== '') {
        examAbsentVisibilityEnsureSchema();
        $row = Database::fetch(
            "SELECT visibility FROM exam_absent_visibility_rules
             WHERE year = ? AND LOWER(exam_name) = LOWER(?) AND (class = ? OR class = '')
             ORDER BY class = '' ASC LIMIT 1",
            [$year, trim($examName), trim((string)$class)]
        );
        if ($row) return $row['visibility'] === 'hide' ? 'hide' : 'show';
    }
    return examAbsentVisibilityDefault();
}}

// Base subjects configured for an exam (for the admin's subject picker).
if (!function_exists('examAbsentSubjects')) {
function examAbsentSubjects(int $year, string $class, string $examName): array
{
    if (!function_exists('teacherResultGetConfiguredItems')) return [];
    $items = teacherResultGetConfiguredItems($year, $class, $examName);
    $seen = [];
    foreach ($items as $it) {
        $base = examAbsentCanon((string)($it['subject_name'] ?? ''));
        if ($base !== '' && !isset($seen[$base])) $seen[$base] = $base;
    }
    return array_values($seen);
}}

// [student.id => note] of students marked absent for one exam + subject.
if (!function_exists('examAbsentIdsFor')) {
function examAbsentIdsFor(int $examId, string $subject): array
{
    examAbsentEnsureSchema();
    $canon = examAbsentCanon($subject);
    $rows = Database::fetchAll("SELECT student_id, note FROM exam_absents WHERE exam_id = ? AND subject = ?", [$examId, $canon]);
    $out = [];
    // Coalesce null → '' so isset()/[] presence checks on the caller side don't fail on a null note.
    foreach ($rows as $r) $out[(int)$r['student_id']] = (string)($r['note'] ?? '');
    return $out;
}}

if (!function_exists('examAbsentResolveExam')) {
function examAbsentResolveExam(array $data, bool $create = false): ?array
{
    $year = (int)($data['year'] ?? 0);
    $class = (string)($data['class'] ?? '');
    $examName = (string)($data['exam_name'] ?? '');
    if (!$year || $class === '' || $examName === '') return null;
    $exam = Database::fetch("SELECT id, year, class, exam_name FROM exams WHERE year = ? AND class = ? AND exam_name = ?", [$year, $class, $examName]);
    if (!$exam && $create) {
        $id = Database::insert('exams', ['year' => $year, 'class' => $class, 'exam_name' => $examName]);
        $exam = ['id' => $id, 'year' => $year, 'class' => $class, 'exam_name' => $examName];
    }
    return $exam ?: null;
}}

// ---- Admin routes ----

// GET /api/admin/exam-absents/students?year=&class=&exam_name=&subject=&q=&due_filter=&group=
// Candidate students for the class with search (id/name/mobile/father), an optional payment category
// filter (due_filter: any of DUES_FILTERS, e.g. tuition_due / exam_due / any_due / all_paid), and an
// optional group filter. Each is flagged whether already absent for the chosen subject.
// `due=1` is still accepted (legacy) and maps to "any due".
$router->get('/api/admin/exam-absents/students', function () {
    Auth::requireRole('admin');
    $class = (string)($_GET['class'] ?? '');
    if ($class === '') Response::validationError(['Select a class']);
    $q = trim((string)($_GET['q'] ?? ''));
    $subject = (string)($_GET['subject'] ?? '');
    $group = trim((string)($_GET['group'] ?? ''));
    $year = (int)($_GET['year'] ?? 0);
    $examName = (string)($_GET['exam_name'] ?? '');

    // Payment category filter (canonical dues model). Legacy ?due=1 => any_due.
    $dueFilter = (string)($_GET['due_filter'] ?? '');
    if ($dueFilter === '' && ($_GET['due'] ?? '') === '1') $dueFilter = 'any_due';
    if (!isset(DUES_FILTERS[$dueFilter])) $dueFilter = 'all';

    // user_id is required by duesStatusFor() to resolve the exam-fee side of the dues.
    $sql = "SELECT id, user_id, student_id, name, class, section, student_group, mobile, parent_mobile, father_name FROM students WHERE class = ?";
    $params = [$class];
    if ($group !== '') { $sql .= " AND student_group = ?"; $params[] = $group; }
    if ($q !== '') {
        $sql .= " AND (student_id LIKE ? OR name LIKE ? OR mobile LIKE ? OR parent_mobile LIKE ? OR father_name LIKE ?)";
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like, $like);
    }
    $sql .= " ORDER BY name LIMIT 500";
    $students = Database::fetchAll($sql, $params);

    // Due status for every candidate (COALESCEs the waiver, respects "up to current month" — the single
    // raw-SQL version silently matched nobody when waiver_amount was NULL).
    $status = ($students && function_exists('duesStatusFor')) ? duesStatusFor($students, $year, $examName) : [];
    if ($dueFilter !== 'all') {
        $students = array_values(array_filter($students, fn($s) => duesMatches($status[(int)$s['id']] ?? null, $dueFilter)));
    }

    $absentIds = [];
    $exam = examAbsentResolveExam($_GET);
    if ($exam && $subject === '*') {
        // Session 142: "All subjects" — a student counts as absent only when absent in EVERY configured subject.
        examAbsentEnsureSchema();
        $subs = examAbsentSubjects((int)$exam['year'], (string)$exam['class'], (string)$exam['exam_name']);
        if ($subs) {
            $in = implode(',', array_fill(0, count($subs), '?'));
            $rows2 = Database::fetchAll(
                "SELECT student_id, COUNT(DISTINCT subject) c FROM exam_absents WHERE exam_id = ? AND subject IN ($in) GROUP BY student_id",
                array_merge([(int)$exam['id']], $subs)
            );
            foreach ($rows2 as $r2) if ((int)$r2['c'] >= count($subs)) $absentIds[(int)$r2['student_id']] = '';
        }
    } elseif ($exam && $subject !== '') {
        $absentIds = examAbsentIdsFor((int)$exam['id'], $subject);
    }
    foreach ($students as &$s) {
        $st = $status[(int)$s['id']] ?? null;
        $s['has_due'] = $st ? !$st['all_clear'] : false;
        $s['exam_due'] = $st ? ($st['exam_due'] ?? null) : null;
        $s['tuition_due'] = $st ? ($st['tuition_due'] ?? null) : null;
        $s['is_absent'] = isset($absentIds[(int)$s['id']]);
        unset($s['user_id']); // not needed by the client
    }
    unset($s);
    Response::success(['students' => $students]);
});

// GET /api/admin/exam-absents/subjects?year=&class=&exam_name=  -> base subjects configured for the exam
$router->get('/api/admin/exam-absents/subjects', function () {
    Auth::requireRole('admin');
    $year = (int)($_GET['year'] ?? 0);
    $class = (string)($_GET['class'] ?? '');
    $examName = (string)($_GET['exam_name'] ?? '');
    if (!$year || $class === '' || $examName === '') Response::success(['subjects' => []]);
    Response::success(['subjects' => examAbsentSubjects($year, $class, $examName)]);
});

// GET /api/admin/exam-absents?year=&class=&exam_name=&subject=  -> current absent list for the exam (+ subject)
$router->get('/api/admin/exam-absents', function () {
    Auth::requireRole('admin');
    $exam = examAbsentResolveExam($_GET);
    if (!$exam) Response::success(['exam' => null, 'absents' => []]);
    examAbsentEnsureSchema();
    $subject = (string)($_GET['subject'] ?? '');
    $sql = "SELECT a.id, a.subject, a.note, a.created_at, s.id AS student_db_id, s.student_id, s.name, s.class, s.section, s.student_group, s.mobile, s.father_name
            FROM exam_absents a JOIN students s ON s.id = a.student_id WHERE a.exam_id = ?";
    $params = [(int)$exam['id']];
    if ($subject !== '') { $sql .= " AND a.subject = ?"; $params[] = examAbsentCanon($subject); }
    $sql .= " ORDER BY a.subject, s.name";
    Response::success(['exam' => $exam, 'absents' => Database::fetchAll($sql, $params)]);
});

// POST /api/admin/exam-absents  { year, class, exam_name, subject, student_ids:[], note }
$router->post('/api/admin/exam-absents', function () {
    $user = Auth::requireRole('admin');
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $subject = trim((string)($data['subject'] ?? ''));
    if ($subject === '') Response::validationError(['Select a subject']);
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($data['student_ids'] ?? [])), fn($i) => $i > 0)));
    // 2026-12-12: also accept Student IDs typed by the admin (student_codes: ["271001","271002"] or "271001, 271002"),
    // matched against students of this exam's class. Unknown IDs are reported back, not fatal.
    $codesIn = $data['student_codes'] ?? [];
    if (is_string($codesIn)) $codesIn = preg_split('/[\s,;]+/', $codesIn);
    $codes = array_values(array_unique(array_filter(array_map(fn($c) => trim((string)$c), (array)$codesIn), fn($c) => $c !== '')));
    $notFound = [];
    if ($codes) {
        $in = implode(',', array_fill(0, count($codes), '?'));
        $found = Database::fetchAll("SELECT id, student_id FROM students WHERE class = ? AND student_id IN ($in)", array_merge([(string)($data['class'] ?? '')], $codes));
        $map = [];
        foreach ($found as $f) $map[(string)$f['student_id']] = (int)$f['id'];
        foreach ($codes as $c) {
            if (isset($map[$c])) $ids[] = $map[$c]; else $notFound[] = $c;
        }
        $ids = array_values(array_unique($ids));
    }
    if (!$ids) Response::validationError([$notFound ? 'No student found in this class for: ' . implode(', ', $notFound) : 'Select at least one student']);
    $exam = examAbsentResolveExam($data, true);
    if (!$exam) Response::validationError(['Year, class and exam name are required']);
    examAbsentEnsureSchema();
    $note = mb_substr(trim((string)($data['note'] ?? '')), 0, 255);

    // Session 142: subject '*' = mark absent in EVERY subject configured for this exam.
    if ($subject === '*') {
        $targets = examAbsentSubjects((int)$exam['year'], (string)$exam['class'], (string)$exam['exam_name']);
        if (!$targets) Response::validationError(['No subjects are configured for this exam yet.']);
    } else {
        $targets = [examAbsentCanon($subject)];
    }

    $n = 0;
    foreach ($ids as $pid) {
        foreach ($targets as $subj) {
            $r = Database::query(
                "INSERT IGNORE INTO exam_absents (exam_id, student_id, subject, note, set_by) VALUES (?, ?, ?, ?, ?)",
                [(int)$exam['id'], $pid, $subj, $note !== '' ? $note : null, (int)$user['id']]
            );
            $n += $r->rowCount();
        }
    }
    $label = count($targets) > 1 ? 'all subjects' : $targets[0];
    $miss = $notFound ? ' — not found in this class: ' . implode(', ', $notFound) : '';
    Response::success(['added' => $n, 'students' => count($ids), 'not_found' => $notFound, 'subject' => $subject === '*' ? '*' : $targets[0]], "$n absence record(s) added for " . count($ids) . " student(s) ($label)$miss");
});

// DELETE /api/admin/exam-absents  { year, class, exam_name, subject, student_ids:[] }
$router->delete('/api/admin/exam-absents', function () {
    Auth::requireRole('admin');
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $subject = trim((string)($data['subject'] ?? ''));
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($data['student_ids'] ?? [])), fn($i) => $i > 0)));
    $exam = examAbsentResolveExam($data);
    if (!$exam || $subject === '' || !$ids) Response::validationError(['Exam, subject and students are required']);
    examAbsentEnsureSchema();
    $in = implode(',', array_fill(0, count($ids), '?'));
    if ($subject === '*') {
        // Session 142: remove the student(s) from every subject of this exam.
        $params = array_merge([(int)$exam['id']], $ids);
        $r = Database::query("DELETE FROM exam_absents WHERE exam_id = ? AND student_id IN ($in)", $params);
    } else {
        $params = array_merge([(int)$exam['id'], examAbsentCanon($subject)], $ids);
        $r = Database::query("DELETE FROM exam_absents WHERE exam_id = ? AND subject = ? AND student_id IN ($in)", $params);
    }
    Response::success(['removed' => $r->rowCount()], 'Removed from the absent list');
});

// ---------------------------------------------------------------- Session 78: per-exam absent rule
// GET    /api/admin/exam-absents/visibility-rules            → { default, rules:[{id,year,class,exam_name,visibility}] }
// PUT    /api/admin/exam-absents/visibility-rules            { year, class ('' = all classes), exam_name, visibility }
// DELETE /api/admin/exam-absents/visibility-rules/{id}       → that exam goes back to the default
$router->get('/api/admin/exam-absents/visibility-rules', function () {
    Auth::requireRole('admin');
    examAbsentVisibilityEnsureSchema();
    $rules = Database::fetchAll("SELECT id, year, class, exam_name, visibility, updated_at FROM exam_absent_visibility_rules ORDER BY year DESC, exam_name, class");
    foreach ($rules as &$r) { $r['id'] = (int)$r['id']; $r['year'] = (int)$r['year']; }
    unset($r);
    Response::success(['default' => examAbsentVisibilityDefault(), 'rules' => $rules]);
});

$router->put('/api/admin/exam-absents/visibility-rules', function () {
    $user = Auth::requireRole('admin');
    examAbsentVisibilityEnsureSchema();
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $year = (int)($d['year'] ?? 0);
    $class = trim((string)($d['class'] ?? ''));
    $exam = trim(preg_replace('/\s+/', ' ', (string)($d['exam_name'] ?? '')));
    $vis = (string)($d['visibility'] ?? '');
    $errors = [];
    if ($year < 2000 || $year > 2100) $errors[] = 'Choose a valid year';
    if ($exam === '' || mb_strlen($exam) > 100) $errors[] = 'Choose the exam';
    if (!in_array($class, ['', '11th', '12th', 'Old'], true)) $errors[] = 'Class must be 11th, 12th, Old or all classes';
    if (!in_array($vis, ['show', 'hide'], true)) $errors[] = 'Rule must be show or hide';
    if ($errors) Response::validationError($errors);
    Database::query(
        "INSERT INTO exam_absent_visibility_rules (year, class, exam_name, visibility, updated_by) VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE visibility = VALUES(visibility), updated_by = VALUES(updated_by)",
        [$year, $class, $exam, $vis, (int)$user['id']]
    );
    Response::success(null, "$exam $year" . ($class !== '' ? " ($class)" : ' (all classes)') . ': absent students will be ' . ($vis === 'hide' ? 'HIDDEN' : 'SHOWN (locked)') . ' on teacher pages.');
});

$router->delete('/api/admin/exam-absents/visibility-rules/{id}', function ($params) {
    Auth::requireRole('admin');
    examAbsentVisibilityEnsureSchema();
    Database::query("DELETE FROM exam_absent_visibility_rules WHERE id = ?", [(int)$params['id']]);
    Response::success(null, 'Rule removed — this exam now follows the default.');
});
