<?php

// Fee dues — shared by mark entry, mark-entry forms, result / marksheet hold and fee collection (Session 100).
//
// A student's status for one exam:
//   exam fee   paid = (paid + waived) ≥ that exam's fee (Exam Fee Set, "Pre-Test (12th)" or "Pre-Test").
//              When no fee amount is set, any payment counts as paid.
//              Session 46: the fee is owed only by the students it is APPLIED to (Exam Fee Set › Apply,
//              table exam_fee_applies per year + class + exam). Not applied to anyone yet = every student
//              of that class owes it (old behaviour). A student who paid / was waived always counts as applied.
//              A student the fee is not applied to has no exam fee due (exam_paid = true, exam_applied = false).
//   tuition    clear = no outstanding tuition / other fee up to the current month
//              (amount_due − amount_paid − waiver, rows of future months are not due yet)
//   all clear  = exam fee paid AND tuition clear
//
// Admin rules (site_settings "due_rules"):
//   mark_entry   which students subject teachers / exam controller can enter marks for:
//                all | exam_paid | tuition_paid | all_paid
//   result_hold  whose result + marksheet is held (student panel, public result, QR verify, transcripts):
//                none | exam_due | tuition_due | any_due

const DUES_FILTERS = [
    'all' => 'All students',
    'exam_paid' => 'Exam fee paid',
    'tuition_paid' => 'Tuition fee clear (no due)',
    'all_paid' => 'All dues paid',
    'exam_due' => 'Exam fee due',
    'tuition_due' => 'Tuition fee due',
    'any_due' => 'Any due',
];
const DUES_HOLDS = ['none' => 'Do not hold', 'exam_due' => 'Hold if exam fee is due', 'tuition_due' => 'Hold if tuition fee is due', 'any_due' => 'Hold if any fee is due'];

/** Columns the fee pages always used but no migration ever added (fee_type, collected_by). */
if (!function_exists('duesEnsureSchema')) {
function duesEnsureSchema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if (!Database::fetch("SHOW COLUMNS FROM tuition_fees LIKE 'fee_type'")) {
            Database::query("ALTER TABLE tuition_fees ADD COLUMN fee_type VARCHAR(50) NOT NULL DEFAULT 'Tuition Fee' AFTER month");
        }
        $cols = array_column(Database::fetchAll("SHOW INDEX FROM tuition_fees WHERE Key_name = 'unique_fee'"), 'Column_name');
        if ($cols && !in_array('fee_type', $cols, true)) {
            // one row per student / year / month / fee type (an exam or admission fee no longer collides with tuition)
            if (!Database::fetch("SHOW INDEX FROM tuition_fees WHERE Key_name = 'idx_tf_student'")) {
                Database::query("ALTER TABLE tuition_fees ADD KEY idx_tf_student (student_id)");
            }
            Database::query("ALTER TABLE tuition_fees DROP INDEX unique_fee, ADD UNIQUE KEY unique_fee (student_id, year, month, fee_type)");
        }
        if (!Database::fetch("SHOW COLUMNS FROM payments LIKE 'fee_type'")) {
            Database::query("ALTER TABLE payments ADD COLUMN fee_type VARCHAR(50) NULL AFTER payment_type");
        }
        if (!Database::fetch("SHOW COLUMNS FROM payments LIKE 'collected_by'")) {
            Database::query("ALTER TABLE payments ADD COLUMN collected_by VARCHAR(150) NULL");
        }
    } catch (Throwable $e) {
        error_log('duesEnsureSchema: ' . $e->getMessage());
    }
}}

if (!function_exists('duesSettings')) {
function duesSettings(): array
{
    $row = Database::fetch("SELECT setting_value FROM site_settings WHERE setting_key = 'due_rules'");
    $v = $row ? (json_decode((string)$row['setting_value'], true) ?: []) : [];
    return [
        'mark_entry' => in_array($v['mark_entry'] ?? '', ['all', 'exam_paid', 'tuition_paid', 'all_paid'], true) ? $v['mark_entry'] : 'all',
        'result_hold' => isset(DUES_HOLDS[$v['result_hold'] ?? '']) ? $v['result_hold'] : 'none',
        // Session 63: exam fee of a student who was absent — full fee (default), no fee, or a set amount
        'absent_fee' => in_array($v['absent_fee'] ?? '', ['full', 'none', 'amount'], true) ? $v['absent_fee'] : 'full',
        'absent_fee_amount' => max(0, round((float)($v['absent_fee_amount'] ?? 0), 2)),
        // 'whole' = absent in the whole exam (marked absent, no marks in any subject); 'any' = absent in any subject
        'absent_when' => ($v['absent_when'] ?? '') === 'any' ? 'any' : 'whole',
    ];
}}

/** Session 81: mark-entry rule per exam (year + exam, one class or all classes); else the default
 *  (due_rules.mark_entry). Precedence: exam + class → exam all classes → default. */
if (!function_exists('duesMarkRulesEnsureSchema')) {
function duesMarkRulesEnsureSchema(): void
{
    static $done = false;
    if ($done) return;
    Database::query("CREATE TABLE IF NOT EXISTS dues_mark_rules (
        id INT AUTO_INCREMENT PRIMARY KEY,
        year INT NOT NULL, class VARCHAR(20) NOT NULL DEFAULT '', exam_name VARCHAR(100) NOT NULL,
        rule VARCHAR(20) NOT NULL DEFAULT 'all',
        updated_by INT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_mark_rule (year, class, exam_name)
    )");
    if (function_exists('auditTrackTable')) auditTrackTable('dues_mark_rules');
    $done = true;
}}

if (!function_exists('duesMarkRule')) {
function duesMarkRule(int $year, string $examName, ?string $class = null): string
{
    if ($year && trim($examName) !== '') {
        duesMarkRulesEnsureSchema();
        $row = Database::fetch(
            "SELECT rule FROM dues_mark_rules WHERE year = ? AND LOWER(exam_name) = LOWER(?) AND (class = ? OR class = '')
             ORDER BY class = '' ASC LIMIT 1",
            [$year, duesExamBase(trim($examName)), trim((string)$class)]
        );
        if ($row && in_array($row['rule'], ['all', 'exam_paid', 'tuition_paid', 'all_paid'], true)) return $row['rule'];
    }
    return duesSettings()['mark_entry'];
}}

/** Session 63c: per-exam absent fee rules (year + class + exam; all absent students or selected ones). */
if (!function_exists('duesAbsentRulesEnsureSchema')) {
function duesAbsentRulesEnsureSchema(): void
{
    static $done = false;
    if ($done) return;
    Database::query(
        "CREATE TABLE IF NOT EXISTS exam_absent_fee_rules (
            id INT AUTO_INCREMENT PRIMARY KEY,
            year INT NOT NULL,
            class VARCHAR(20) NOT NULL,
            exam_name VARCHAR(100) NOT NULL,
            student_ids TEXT NULL,
            absent_fee VARCHAR(10) NOT NULL DEFAULT 'full',
            amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            absent_when VARCHAR(10) NOT NULL DEFAULT 'whole',
            updated_by INT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_absent_rule (year, exam_name)
        )"
    );
    $done = true;
}}

/** Session 63e: of the subjects a student was marked absent in, only those the student takes (their own
 *  compulsory / selective / optional subjects). A student with no subject list keeps every subject. */
if (!function_exists('duesAbsentTakenSubjects')) {
function duesAbsentTakenSubjects(array $st, array $subjects): array
{
    $subjects = array_values(array_unique(array_filter(array_map('trim', $subjects), 'strlen')));
    $hasList = !empty($st['selective_subjects']) || !empty($st['compulsory_subjects']) || !empty($st['optional_subject']);
    if (!$hasList || !function_exists('teacherResultTakesSubject')) return $subjects;
    return array_values(array_filter($subjects, fn($sub) => teacherResultTakesSubject($st, $sub, null, false)));
}}

/**
 * Students counted as absent for an exam, each with the fee rule that applies to them => [students.id => rule].
 * Rule order: a rule for SELECTED students that lists the student > the exam's rule for ALL absent students >
 * the default rule (Fee Due Rules). Students whose rule is "full fee" are left out (nothing changes for them).
 * rule = ['mode' => full|none|amount, 'amount' => float, 'when' => whole|any, 'rule_id' => int|null]
 */
if (!function_exists('duesAbsentIds')) {
function duesAbsentIds(int $year, string $examName, ?array $studentIds = null): array
{
    if (!Database::fetch("SHOW TABLES LIKE 'exam_absents'")) return [];
    $base = duesExamBase($examName);
    $sql = "SELECT a.student_id, a.exam_id, e.class, GROUP_CONCAT(a.subject SEPARATOR '\\n') subjects,
                   s.compulsory_subjects, s.selective_subjects, s.optional_subject
            FROM exam_absents a JOIN exams e ON e.id = a.exam_id JOIN students s ON s.id = a.student_id
            WHERE e.year = ? AND e.exam_name = ?";
    $params = [$year, $base];
    if ($studentIds !== null) {
        $studentIds = array_values(array_unique(array_map('intval', $studentIds)));
        if (!$studentIds) return [];
        $sql .= " AND a.student_id IN (" . implode(',', $studentIds) . ")";
    }
    $rows = Database::fetchAll($sql . " GROUP BY a.student_id, a.exam_id, e.class", $params);
    // only absences in subjects the student takes count
    $rows = array_values(array_filter($rows, fn($r) => duesAbsentTakenSubjects($r, explode("\n", (string)$r['subjects'])) !== []));
    if (!$rows) return [];
    $g = duesSettings();
    $default = ['mode' => $g['absent_fee'], 'amount' => (float)$g['absent_fee_amount'], 'when' => $g['absent_when'], 'rule_id' => null];
    duesAbsentRulesEnsureSchema();
    $rules = Database::fetchAll("SELECT * FROM exam_absent_fee_rules WHERE year = ? AND exam_name = ? ORDER BY id", [$year, $base]);
    $out = [];
    foreach ($rows as $r) {
        $sid = (int)$r['student_id'];
        $all = null; $own = null;
        foreach ($rules as $x) {
            if ($x['class'] !== '' && $x['class'] !== (string)$r['class']) continue;
            $rule = ['mode' => $x['absent_fee'], 'amount' => (float)$x['amount'], 'when' => $x['absent_when'], 'rule_id' => (int)$x['id']];
            if ($x['student_ids'] === null || $x['student_ids'] === '') { $all = $rule; continue; }
            $list = json_decode((string)$x['student_ids'], true);
            if (is_array($list) && in_array($sid, array_map('intval', $list), true)) $own = $rule;
        }
        $rule = $own ?? $all ?? $default;
        if ($rule['mode'] === 'full') continue;
        if ($rule['when'] === 'whole' && duesHasRealMarks((int)$r['exam_id'], $sid)) continue; // has marks in some subject — sat the exam
        $out[$sid] = $rule;
    }
    return $out;
}}

/** Did the student really sit some subject of this exam? Only real marks count: a row saved with 0 marks
 *  (blank grid save, or every part absent) is not "sat"; marks in any part are. Session 63g fix: absent students showed "has marks". */
if (!function_exists('duesHasRealMarks')) {
function duesHasRealMarks(int $examId, int $studentId): bool
{
    return (bool)Database::fetch(
        "SELECT id FROM exam_results WHERE exam_id = ? AND student_id = ? AND COALESCE(total, 0) > 0 LIMIT 1", [$examId, $studentId]);
}}

/** The exam fee an absent student owes under a rule from duesAbsentIds() (default rule when none given). */
if (!function_exists('duesAbsentFee')) {
function duesAbsentFee(float $fee, ?array $rule = null): float
{
    if ($rule === null) { $s = duesSettings(); $rule = ['mode' => $s['absent_fee'], 'amount' => $s['absent_fee_amount']]; }
    if ($rule['mode'] === 'none') return 0.0;
    if ($rule['mode'] === 'amount') return (float)$rule['amount'];
    return $fee;
}}

/** Session 63: exam fee of one student (users.id) — the set fee, changed by the absent rule when absent. */
if (!function_exists('duesStudentExamFee')) {
function duesStudentExamFee(string $examName, int $userId, ?string $class, int $year): array
{
    $fee = duesExamFee($examName, $class, $year ?: null);
    $sid = (int)(Database::fetch("SELECT id FROM students WHERE user_id = ?", [$userId])['id'] ?? 0);
    $rule = $sid ? (duesAbsentIds($year, $examName, [$sid])[$sid] ?? null) : null;
    return ['fee' => $rule ? duesAbsentFee($fee, $rule) : $fee, 'absent' => (bool)$rule];
}}

/** Session 46: which students an exam fee is applied to. Row with student_user_id = 0 marks
 *  "applied to selected students only" for that year + class + exam (so an empty selection still counts). */
if (!function_exists('duesApplyEnsureSchema')) {
function duesApplyEnsureSchema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    Database::query(
        "CREATE TABLE IF NOT EXISTS exam_fee_applies (
            id INT AUTO_INCREMENT PRIMARY KEY,
            year SMALLINT NOT NULL,
            class VARCHAR(20) NOT NULL,
            exam_name VARCHAR(100) NOT NULL,
            student_user_id INT NOT NULL,
            applied_by INT NULL,
            applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_fee_apply (year, class, exam_name, student_user_id),
            KEY idx_fee_apply_exam (year, exam_name)
        )"
    );
}}

/** "Pre-Test (12th)" → "Pre-Test" (fees are collected under the plain exam name + year). */
if (!function_exists('duesExamBase')) {
function duesExamBase(string $examName): string
{
    return preg_match('/^(.*) \((11th|12th|Old)\)$/', trim($examName), $m) ? $m[1] : trim($examName);
}}

/** [class => [user_id => true]] for classes where the fee is applied to selected students only.
 *  A class missing from the result = fee counts for every student of that class. */
if (!function_exists('duesAppliedFor')) {
function duesAppliedFor(int $year, string $examName): array
{
    duesApplyEnsureSchema();
    $out = [];
    foreach (Database::fetchAll(
        "SELECT class, student_user_id FROM exam_fee_applies WHERE year = ? AND exam_name = ?",
        [$year, duesExamBase($examName)]
    ) as $r) {
        $out[(string)$r['class']] ??= [];
        if ((int)$r['student_user_id'] > 0) $out[(string)$r['class']][(int)$r['student_user_id']] = true;
    }
    return $out;
}}

/** Is the exam fee applied to this student? $applied from duesAppliedFor(). */
if (!function_exists('duesIsApplied')) {
function duesIsApplied(array $applied, ?string $class, int $userId, float $paid = 0, float $waived = 0): bool
{
    if ($paid > 0 || $waived > 0) return true;
    $set = $applied[(string)$class] ?? null;
    return $set === null || isset($set[$userId]);
}}

/** site_settings key of an exam fee: all years, or (Session 60) one year only. */
if (!function_exists('duesFeeKey')) {
function duesFeeKey(string $examName, ?int $year = null): string
{
    $k = strtolower(str_replace(' ', '_', $examName));
    return $year ? "exam_fee_year_amount_{$year}_$k" : "exam_fee_amount_$k";
}}

/** Configured fee of an exam: "Pre-Test (12th)" first, then plain "Pre-Test". With $year, a fee set
 *  for that year only (Session 60) wins over the all-years fee. */
if (!function_exists('duesExamFee')) {
function duesExamFee(string $examName, ?string $class = null, ?int $year = null): float
{
    static $cache = [];
    $keys = [];
    if ($class) $keys[] = "$examName ($class)";
    $keys[] = $examName;
    if (preg_match('/^(.*) \((11th|12th|Old)\)$/', $examName, $m)) $keys[] = $m[1];
    $skeys = [];
    if ($year) foreach ($keys as $k) $skeys[] = duesFeeKey($k, $year);
    foreach ($keys as $k) $skeys[] = duesFeeKey($k);
    foreach ($skeys as $sk) {
        if (!array_key_exists($sk, $cache)) {
            $row = Database::fetch("SELECT setting_value FROM site_settings WHERE setting_key = ? LIMIT 1", [$sk]);
            $cache[$sk] = $row ? (float)$row['setting_value'] : 0.0;
        }
        if ($cache[$sk] > 0) return $cache[$sk];
    }
    return 0.0;
}}

/** Session 63f: admin's per-student choices for one exam — result hold ('hold' always on hold / 'show' always
 *  visible) and mark entry ('allow' / 'block'); NULL = follow the Fee Due Rules. */
if (!function_exists('duesOverrideEnsureSchema')) {
function duesOverrideEnsureSchema(): void
{
    static $done = false;
    if ($done) return;
    Database::query(
        "CREATE TABLE IF NOT EXISTS student_exam_overrides (
            id INT AUTO_INCREMENT PRIMARY KEY,
            student_id INT NOT NULL,
            year INT NOT NULL,
            exam_name VARCHAR(100) NOT NULL,
            hold_mode VARCHAR(10) NULL,
            mark_mode VARCHAR(10) NULL,
            set_by INT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_student_exam (student_id, year, exam_name)
        )"
    );
    $done = true;
}}

/** [students.id => ['hold' => 'hold'|'show'|null, 'mark' => 'allow'|'block'|null]] */
if (!function_exists('duesOverrides')) {
function duesOverrides(int $year, string $examName, array $studentIds): array
{
    $studentIds = array_values(array_unique(array_map('intval', $studentIds)));
    if (!$studentIds) return [];
    duesOverrideEnsureSchema();
    $out = [];
    foreach (Database::fetchAll("SELECT student_id, hold_mode, mark_mode FROM student_exam_overrides WHERE year = ? AND exam_name = ? AND student_id IN (" . implode(',', $studentIds) . ")",
        [$year, duesExamBase($examName)]) as $r) $out[(int)$r['student_id']] = ['hold' => $r['hold_mode'], 'mark' => $r['mark_mode']];
    return $out;
}}

/** Mark entry allowed for this student under the rule, unless the admin chose allow / block for them. */
if (!function_exists('duesMarkAllowed')) {
function duesMarkAllowed(?array $st, string $rule): bool
{
    if ($st && ($st['mark_override'] ?? null) === 'allow') return true;
    if ($st && ($st['mark_override'] ?? null) === 'block') return false;
    return duesMatches($st, $rule);
}}

/** Mark entry rows: keep the students mark entry is allowed for. Returns [kept, status, hidden count]. */
if (!function_exists('duesMarkFilterRows')) {
function duesMarkFilterRows(array $rows, int $year, string $examName, string $rule): array
{
    if (!$rows) return [$rows, [], 0];
    if ($rule === 'all' || !isset(DUES_FILTERS[$rule])) {
        // no fee rule: only students the admin blocked are left out (cheap: overrides only)
        $ov = duesOverrides($year, $examName, array_map(fn($r) => (int)$r['id'], $rows));
        $kept = array_values(array_filter($rows, fn($r) => ($ov[(int)$r['id']]['mark'] ?? null) !== 'block'));
        return [$kept, [], count($rows) - count($kept)];
    }
    $status = duesStatusFor($rows, $year, $examName);
    $kept = array_values(array_filter($rows, fn($r) => duesMarkAllowed($status[(int)$r['id']] ?? null, $rule)));
    return [$kept, $status, count($rows) - count($kept)];
}}

/**
 * Due status of students for one exam. $students: rows with id (students.id), user_id, class.
 * Returns [students.id => [exam_fee, exam_paid_amount, exam_paid, tuition_due, tuition_clear, all_clear]].
 */
if (!function_exists('duesStatusFor')) {
function duesStatusFor(array $students, int $year, string $examName): array
{
    duesEnsureSchema();
    if (!$students) return [];
    $ids = []; $uids = []; $classes = [];
    foreach ($students as $s) {
        $ids[] = (int)$s['id'];
        if (!empty($s['user_id'])) $uids[] = (int)$s['user_id'];
        $classes[$s['class'] ?? ''] = true;
    }
    $variants = [$examName];
    foreach (array_keys($classes) as $c) if ($c !== '') $variants[] = "$examName ($c)";
    $variants = array_values(array_unique($variants));

    $paid = []; $waived = [];
    if ($uids) {
        $u = implode(',', array_unique($uids));
        $v = implode(',', array_fill(0, count($variants), '?'));
        foreach (Database::fetchAll("SELECT student_user_id, SUM(amount) a FROM exam_fees WHERE year = ? AND exam_name IN ($v) AND student_user_id IN ($u) GROUP BY student_user_id", [$year, ...$variants]) as $r) {
            $paid[(int)$r['student_user_id']] = (float)$r['a'];
        }
        if (Database::fetch("SHOW TABLES LIKE 'exam_fee_waivers'")) {
            foreach (Database::fetchAll("SELECT student_user_id, SUM(amount) a FROM exam_fee_waivers WHERE year = ? AND exam_name IN ($v) AND student_user_id IN ($u) GROUP BY student_user_id", [$year, ...$variants]) as $r) {
                $waived[(int)$r['student_user_id']] = (float)$r['a'];
            }
        }
    }
    $tuition = [];
    $y = (int)date('Y'); $m = (int)date('n');
    foreach (Database::fetchAll(
        "SELECT student_id, SUM(GREATEST(amount_due - amount_paid - COALESCE(waiver_amount, 0), 0)) o FROM tuition_fees
         WHERE student_id IN (" . implode(',', $ids) . ") AND (month = 0 OR year < ? OR (year = ? AND month <= ?))
         GROUP BY student_id", [$y, $y, $m]) as $r) {
        $tuition[(int)$r['student_id']] = round((float)$r['o'], 2);
    }

    $applied = duesAppliedFor($year, $examName);
    $absent = duesAbsentIds($year, $examName, $ids); // [students.id => rule]
    $overrides = duesOverrides($year, $examName, $ids); // [students.id => ['hold' => .., 'mark' => ..]]
    $out = [];
    foreach ($students as $s) {
        $uid = (int)($s['user_id'] ?? 0);
        $fee = duesExamFee($examName, $s['class'] ?? null, $year);
        $isAbsent = isset($absent[(int)$s['id']]);
        if ($isAbsent) $fee = duesAbsentFee($fee, $absent[(int)$s['id']]);
        $p = $paid[$uid] ?? 0.0; $w = $waived[$uid] ?? 0.0;
        $isApplied = duesIsApplied($applied, $s['class'] ?? null, $uid, $p, $w);
        $examPaid = !$isApplied || ($isAbsent && $fee <= 0) || ($fee > 0 ? ($p + $w >= $fee - 0.001) : ($p > 0 || $w > 0));
        $tDue = $tuition[(int)$s['id']] ?? 0.0;
        $out[(int)$s['id']] = [
            'exam_fee' => $isApplied ? $fee : 0.0, 'exam_paid_amount' => $p, 'exam_waived' => $w,
            'exam_applied' => $isApplied, 'exam_absent' => $isAbsent,
            'hold_override' => $overrides[(int)$s['id']]['hold'] ?? null,
            'mark_override' => $overrides[(int)$s['id']]['mark'] ?? null,
            'exam_due' => (!$isApplied || ($isAbsent && $fee <= 0)) ? 0 : ($fee > 0 ? max(0, round($fee - $p - $w, 2)) : ($examPaid ? 0 : null)),
            'exam_paid' => $examPaid,
            'tuition_due' => $tDue, 'tuition_clear' => $tDue <= 0.001,
            'all_clear' => $examPaid && $tDue <= 0.001,
        ];
    }
    return $out;
}}

if (!function_exists('duesMatches')) {
function duesMatches(?array $st, string $filter): bool
{
    if ($filter === 'all' || !isset(DUES_FILTERS[$filter])) return true;
    if (!$st) return false;
    return match ($filter) {
        'exam_paid' => $st['exam_paid'],
        'tuition_paid' => $st['tuition_clear'],
        'all_paid' => $st['all_clear'],
        'exam_due' => !$st['exam_paid'],
        'tuition_due' => !$st['tuition_clear'],
        'any_due' => !$st['all_clear'],
        default => true,
    };
}}

/** Is this student's result / marksheet held under the admin's hold rule? */
if (!function_exists('duesHeld')) {
function duesHeld(?array $st, ?string $rule = null): bool
{
    // Session 63f: the admin's per-student choice wins over the rule
    if ($st && ($st['hold_override'] ?? null) === 'show') return false;
    if ($st && ($st['hold_override'] ?? null) === 'hold') return true;
    $rule ??= duesSettings()['result_hold'];
    if ($rule === 'none' || !$st) return false;
    return match ($rule) {
        'exam_due' => !$st['exam_paid'],
        'tuition_due' => !$st['tuition_clear'],
        'any_due' => !$st['all_clear'],
        default => false,
    };
}}

/** Keep only students matching a filter; returns [kept rows, status map, hidden count]. */
if (!function_exists('duesFilterRows')) {
function duesFilterRows(array $rows, int $year, string $examName, string $filter): array
{
    if ($filter === 'all' || !isset(DUES_FILTERS[$filter]) || !$rows) return [$rows, [], 0];
    $status = duesStatusFor($rows, $year, $examName);
    $kept = array_values(array_filter($rows, fn($r) => duesMatches($status[(int)$r['id']] ?? null, $filter)));
    return [$kept, $status, count($rows) - count($kept)];
}}

if (!function_exists('duesHoldMessage')) {
function duesHoldMessage(?array $st): string
{
    $parts = [];
    if ($st && ($st['hold_override'] ?? null) === 'hold' && $st['exam_paid'] && $st['tuition_clear']) {
        return 'Your result is on hold. Please contact the college office.';
    }
    if ($st && !$st['exam_paid']) $parts[] = 'exam fee';
    if ($st && !$st['tuition_clear']) $parts[] = 'tuition fee';
    return 'Your result is on hold because of unpaid ' . ($parts ? implode(' and ', $parts) : 'fees') . '. Please clear the dues at the college office.';
}}

/**
 * Spread money over a student's outstanding fee rows (oldest first) into amount_paid or waiver_amount.
 * $feeType null = any fee type. Returns the amount that did not fit (advance / overpayment).
 */
if (!function_exists('duesApplyToTuition')) {
function duesApplyToTuition(int $studentId, float $amount, string $column, ?string $feeType = null, ?string $txn = null, string $method = 'cash'): float
{
    duesEnsureSchema();
    if (!in_array($column, ['amount_paid', 'waiver_amount'], true) || $amount <= 0) return $amount;
    $sql = "SELECT id, GREATEST(amount_due - amount_paid - COALESCE(waiver_amount, 0), 0) o FROM tuition_fees
            WHERE student_id = ? AND (amount_due - amount_paid - COALESCE(waiver_amount, 0)) > 0";
    $params = [$studentId];
    if ($feeType !== null && $feeType !== '') { $sql .= " AND fee_type = ?"; $params[] = $feeType; }
    $sql .= " ORDER BY year ASC, month ASC, id ASC";
    $left = $amount;
    foreach (Database::fetchAll($sql, $params) as $row) {
        if ($left <= 0.001) break;
        $apply = min($left, (float)$row['o']);
        if ($column === 'amount_paid') {
            Database::query("UPDATE tuition_fees SET amount_paid = amount_paid + ?, paid_at = NOW(), payment_method = ?, transaction_id = ? WHERE id = ?",
                [$apply, $method, $txn, $row['id']]);
        } else {
            Database::query("UPDATE tuition_fees SET waiver_amount = COALESCE(waiver_amount, 0) + ? WHERE id = ?", [$apply, $row['id']]);
        }
        $left -= $apply;
    }
    return round(max(0, $left), 2);
}}

/**
 * Session 63: everything a student owes — tuition / other fees (each unpaid row: month, fee type) and every exam
 * fee (fee, paid, waived, due; absent rule applied). $st: students row with id, user_id, student_id, class.
 */
if (!function_exists('duesStudentDetail')) {
function duesStudentDetail(array $st, bool $includePaid = false): array
{
    duesEnsureSchema();
    $y = (int)date('Y'); $m = (int)date('n');

    // tuition and other fees: every row with money still owed (upcoming months marked, not counted as due yet)
    $tuition = [];
    $dueNow = 0.0; $upcoming = 0.0; $byType = [];
    foreach (Database::fetchAll(
        "SELECT id, year, month, fee_type, amount_due, amount_paid, COALESCE(waiver_amount, 0) waiver_amount,
                GREATEST(amount_due - amount_paid - COALESCE(waiver_amount, 0), 0) outstanding
         FROM tuition_fees WHERE student_id = ?" . ($includePaid ? '' : " AND amount_due - amount_paid - COALESCE(waiver_amount, 0) > 0.001") . "
         ORDER BY year, month, id", [(int)$st['id']]) as $r) {
        $isDue = (int)$r['month'] === 0 || (int)$r['year'] < $y || ((int)$r['year'] === $y && (int)$r['month'] <= $m);
        $r['is_due'] = $isDue;
        $r['paid_off'] = (float)$r['outstanding'] <= 0.001;
        foreach (['amount_due', 'amount_paid', 'waiver_amount', 'outstanding'] as $k) $r[$k] = round((float)$r[$k], 2);
        if ($isDue && $r['outstanding'] > 0.001) { $dueNow += $r['outstanding']; $byType[$r['fee_type'] ?: 'Tuition Fee'] = round(($byType[$r['fee_type'] ?: 'Tuition Fee'] ?? 0) + $r['outstanding'], 2); }
        elseif (!$isDue) $upcoming += $r['outstanding'];
        $tuition[] = $r;
    }
    $paidTotal = (float)(Database::fetch("SELECT COALESCE(SUM(amount_paid), 0) a FROM tuition_fees WHERE student_id = ?", [(int)$st['id']])['a'] ?? 0);

    // exam fees: exams of the student's class, this year's exam names, and anything the student paid / was waived
    // names are cleaned (stray spaces / line breaks) and compared case-insensitively, so one exam shows once
    $pairs = [];
    $add = function (int $py, string $n) use (&$pairs) {
        $n = trim(preg_replace('/\s+/u', ' ', $n));
        if ($n === '') return;
        $k = $py . '|' . mb_strtolower($n);
        if (!isset($pairs[$k])) $pairs[$k] = [$py, $n];
    };
    foreach (Database::fetchAll("SELECT DISTINCT year, exam_name FROM exams WHERE class = ?", [$st['class']]) as $r) $add((int)$r['year'], (string)$r['exam_name']);
    // Session 63 fix: only exams that really exist for the class (exams table) or have a saved "apply fee to"
    // choice — NOT every catalog name for the current year (a moved exam then showed under its old year).
    duesApplyEnsureSchema();
    foreach (Database::fetchAll("SELECT DISTINCT year, exam_name FROM exam_fee_applies WHERE class = ?", [$st['class']]) as $r) $add((int)$r['year'], (string)$r['exam_name']);
    $uid = (int)($st['user_id'] ?? 0);
    if ($uid) {
        $own = Database::fetchAll("SELECT DISTINCT year, exam_name FROM exam_fees WHERE student_user_id = ?", [$uid]);
        if (Database::fetch("SHOW TABLES LIKE 'exam_fee_waivers'")) {
            $own = array_merge($own, Database::fetchAll("SELECT DISTINCT year, exam_name FROM exam_fee_waivers WHERE student_user_id = ?", [$uid]));
        }
        foreach ($own as $r) $add((int)$r['year'], duesExamBase((string)$r['exam_name']));
    }
    $exams = []; $examDue = 0.0;
    foreach ($pairs as [$py, $pn]) {
        $d = duesStatusFor([$st], $py, $pn)[(int)$st['id']] ?? null;
        if (!$d || ($d['exam_fee'] <= 0 && $d['exam_paid_amount'] <= 0 && $d['exam_waived'] <= 0 && empty($d['exam_absent']))) continue;
        $due = (float)($d['exam_due'] ?? 0);
        $examDue += $due;
        $exams[] = ['year' => $py, 'exam_name' => $pn, 'fee' => $d['exam_fee'], 'paid' => $d['exam_paid_amount'],
            'waived' => $d['exam_waived'], 'due' => round($due, 2), 'applied' => $d['exam_applied'], 'absent' => !empty($d['exam_absent'])];
    }
    usort($exams, fn($a, $b) => [$b['year'], $a['exam_name']] <=> [$a['year'], $b['exam_name']]);

    return [
        'tuition' => $tuition,
        'by_type' => (object)$byType,
        'tuition_due_now' => round($dueNow, 2), 'tuition_upcoming' => round($upcoming, 2), 'tuition_paid_total' => round($paidTotal, 2),
        'exams' => $exams, 'exam_due' => round($examDue, 2),
        'total_due' => round($dueNow + $examDue, 2),
    ];
}}

/**
 * Session 63: due / paid list of a class (optionally one group): every student's fee due now by fee type, exam fee
 * due (every exam of the class, absent rule applied) and total. Batched: one tuition query + one duesStatusFor per exam.
 */
if (!function_exists('duesClassList')) {
function duesClassList(string $class, string $group = ''): array
{
    duesEnsureSchema();
    $sql = "SELECT id, user_id, student_id, name, class, class_roll, student_group, mobile FROM students WHERE class = ?";
    $params = [$class];
    if ($group !== '') { $sql .= " AND student_group = ?"; $params[] = $group; }
    $rows = Database::fetchAll($sql . " ORDER BY CAST(class_roll AS UNSIGNED), student_id", $params);
    if (!$rows) return [];
    $ids = implode(',', array_map(fn($r) => (int)$r['id'], $rows));
    $y = (int)date('Y'); $m = (int)date('n');
    $byType = []; $paid = [];
    foreach (Database::fetchAll(
        "SELECT student_id, fee_type, SUM(GREATEST(amount_due - amount_paid - COALESCE(waiver_amount, 0), 0)) o FROM tuition_fees
         WHERE student_id IN ($ids) AND (month = 0 OR year < ? OR (year = ? AND month <= ?)) GROUP BY student_id, fee_type", [$y, $y, $m]) as $r) {
        if ((float)$r['o'] > 0.001) $byType[(int)$r['student_id']][$r['fee_type'] ?: 'Tuition Fee'] = round((float)$r['o'], 2);
    }
    foreach (Database::fetchAll("SELECT student_id, SUM(amount_paid) p FROM tuition_fees WHERE student_id IN ($ids) GROUP BY student_id") as $r) {
        $paid[(int)$r['student_id']] = round((float)$r['p'], 2);
    }
    // exams of the class (all years)
    $pairs = [];
    $add = function (int $py, string $n) use (&$pairs) {
        $n = trim(preg_replace('/\s+/u', ' ', $n));
        if ($n !== '' && !isset($pairs[$py . '|' . mb_strtolower($n)])) $pairs[$py . '|' . mb_strtolower($n)] = [$py, $n];
    };
    foreach (Database::fetchAll("SELECT DISTINCT year, exam_name FROM exams WHERE class = ?", [$class]) as $r) $add((int)$r['year'], (string)$r['exam_name']);
    // Session 63 fix: only exams that really exist for the class (exams table) or have a saved "apply fee to"
    // choice — NOT every catalog name for the current year (a moved exam then showed under its old year).
    duesApplyEnsureSchema();
    foreach (Database::fetchAll("SELECT DISTINCT year, exam_name FROM exam_fee_applies WHERE class = ?", [$class]) as $r) $add((int)$r['year'], (string)$r['exam_name']);
    $examDue = []; $examList = [];
    foreach ($pairs as [$py, $pn]) {
        foreach (duesStatusFor($rows, $py, $pn) as $sid => $d) {
            $due = (float)($d['exam_due'] ?? 0);
            if ($due > 0.001) { $examDue[$sid] = ($examDue[$sid] ?? 0) + $due; $examList[$sid][] = "$pn $py"; }
        }
    }
    $out = [];
    foreach ($rows as $r) {
        $sid = (int)$r['id'];
        $t = array_sum($byType[$sid] ?? []);
        $e = round($examDue[$sid] ?? 0, 2);
        $out[] = [
            'id' => $sid, 'student_id' => $r['student_id'], 'name' => $r['name'], 'class_roll' => $r['class_roll'],
            'group' => $r['student_group'], 'mobile' => $r['mobile'],
            'by_type' => (object)($byType[$sid] ?? []), 'tuition_due' => round($t, 2), 'tuition_paid' => $paid[$sid] ?? 0,
            'exam_due' => $e, 'exam_due_list' => $examList[$sid] ?? [],
            'total_due' => round($t + $e, 2),
        ];
    }
    return $out;
}}

/** Session 63: is this tuition_fees fee type an exam fee? (exam fees are waived only by exam controller / admin) */
if (!function_exists('duesIsExamFeeType')) {
function duesIsExamFeeType(?string $t): bool
{
    return (bool)preg_match('/\bexam\b/i', (string)$t);
}}

/**
 * Session 63: waive money on a student's fee rows. $feeId = that row only; else $feeType = the oldest dues of that
 * type; else the oldest dues of every type. $allowExam false skips exam-fee rows. Returns [applied, left].
 */
if (!function_exists('duesWaive')) {
function duesWaive(int $studentId, float $amount, ?string $feeType, ?int $feeId, bool $allowExam): array
{
    duesEnsureSchema();
    $sql = "SELECT id, fee_type, GREATEST(amount_due - amount_paid - COALESCE(waiver_amount, 0), 0) o FROM tuition_fees
            WHERE student_id = ? AND (amount_due - amount_paid - COALESCE(waiver_amount, 0)) > 0.001";
    $params = [$studentId];
    if ($feeId) { $sql .= " AND id = ?"; $params[] = $feeId; }
    elseif ($feeType !== null && $feeType !== '') { $sql .= " AND fee_type = ?"; $params[] = $feeType; }
    $left = $amount;
    foreach (Database::fetchAll($sql . " ORDER BY year, month, id", $params) as $row) {
        if ($left <= 0.001) break;
        if (!$allowExam && duesIsExamFeeType($row['fee_type'])) continue;
        $apply = min($left, (float)$row['o']);
        Database::query("UPDATE tuition_fees SET waiver_amount = COALESCE(waiver_amount, 0) + ? WHERE id = ?", [$apply, $row['id']]);
        $left -= $apply;
    }
    return [round($amount - max(0, $left), 2), round(max(0, $left), 2)];
}}
