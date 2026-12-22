<?php

// Session 80 — Exam Expense (Admin + Exam Controller) and "My Exam Payments" / staff exam duty.
//
// An exam = year + exam name (as seat plans / duty plans), so 11th + 12th sharing an exam name share it.
//
// Heads (exam_expense_heads): kind expense | payment, optional parent (menu → sub-menu), typed entry
// fields [{key,label,type,options,required}], optional quantity × unit price, default rate, calc type.
//   type: text | textarea | number | date | select | subject | subjects
//   calc (payment heads): scripts     rate × answer scripts the teacher entered marks for (exam_results.uploaded_by)
//                         hall_duty   rate × hall duties (finalized duty schedules of the exam)
//                         duty_days   rate × days on duty (hall duty dates + staff duty days)
//                         staff_duty  each appointment's per-day allowance × its days
//                         manual      items added per person (quantity × rate), e.g. exam questions
// Rates per exam (exam_expense_rates) override a head's default rate.
// Admin: heads, rates, staff duty appointments. Admin + Exam Controller: expenses, payment items, payouts.
// Teacher / staff: GET /api/my/exam-payments (own payable + paid), GET /api/my/exam-staff-duties.

if (!function_exists('eeEnsureSchema')) {
function eeEnsureSchema(): void
{
    static $done = false;
    if ($done) return;
    Database::query("CREATE TABLE IF NOT EXISTS exam_expense_heads (
        id INT AUTO_INCREMENT PRIMARY KEY,
        kind ENUM('expense','payment') NOT NULL,
        parent_id INT NULL,
        name VARCHAR(120) NOT NULL,
        calc VARCHAR(20) NOT NULL DEFAULT 'manual',
        fields TEXT NULL,
        use_qty TINYINT(1) NOT NULL DEFAULT 0,
        unit VARCHAR(30) NULL,
        default_rate DECIMAL(12,2) NOT NULL DEFAULT 0,
        system_key VARCHAR(40) NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        sort_order INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_system (system_key),
        KEY idx_kind (kind, parent_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    Database::query("CREATE TABLE IF NOT EXISTS exam_expense_rates (
        id INT AUTO_INCREMENT PRIMARY KEY,
        year INT NOT NULL, exam_name VARCHAR(100) NOT NULL, head_id INT NOT NULL,
        rate DECIMAL(12,2) NOT NULL DEFAULT 0,
        updated_by INT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_rate (year, exam_name, head_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    Database::query("CREATE TABLE IF NOT EXISTS exam_expenses (
        id INT AUTO_INCREMENT PRIMARY KEY,
        year INT NOT NULL, exam_name VARCHAR(100) NOT NULL, head_id INT NOT NULL,
        entry_date DATE NULL, field_values TEXT NULL,
        quantity DECIMAL(12,2) NULL, unit_price DECIMAL(12,2) NULL, amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        note VARCHAR(500) NULL,
        created_by INT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_exam (year, exam_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    Database::query("CREATE TABLE IF NOT EXISTS exam_payment_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        year INT NOT NULL, exam_name VARCHAR(100) NOT NULL, head_id INT NOT NULL, user_id INT NOT NULL,
        field_values TEXT NULL, quantity DECIMAL(12,2) NOT NULL DEFAULT 1, rate DECIMAL(12,2) NOT NULL DEFAULT 0,
        amount DECIMAL(12,2) NOT NULL DEFAULT 0, note VARCHAR(500) NULL,
        created_by INT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_exam_user (year, exam_name, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    Database::query("CREATE TABLE IF NOT EXISTS exam_staff_duties (
        id INT AUTO_INCREMENT PRIMARY KEY,
        year INT NOT NULL, exam_name VARCHAR(100) NOT NULL, user_id INT NOT NULL,
        duty_title VARCHAR(120) NOT NULL DEFAULT 'Exam duty',
        all_days TINYINT(1) NOT NULL DEFAULT 0, days TEXT NULL,
        per_day DECIMAL(12,2) NOT NULL DEFAULT 0, note VARCHAR(500) NULL,
        created_by INT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_exam_user (year, exam_name, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    Database::query("CREATE TABLE IF NOT EXISTS exam_payouts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        year INT NOT NULL, exam_name VARCHAR(100) NOT NULL, user_id INT NOT NULL,
        amount DECIMAL(12,2) NOT NULL, paid_on DATE NOT NULL, method VARCHAR(30) NULL, note VARCHAR(300) NULL,
        created_by INT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_exam_user (year, exam_name, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (function_exists('auditTrackTable')) {
        foreach (['exam_expense_heads', 'exam_expense_rates', 'exam_expenses', 'exam_payment_items', 'exam_staff_duties', 'exam_payouts'] as $t) auditTrackTable($t);
    }
    eeSeedHeads();
    $done = true;
}}

if (!function_exists('eeSeedHeads')) {
/** The standard menus (once; admin can rename / extend / hide them, system ones can't be deleted). */
function eeSeedHeads(): void
{
    if (Database::fetch("SELECT id FROM exam_expense_heads LIMIT 1")) return;
    $f = fn(array $list) => json_encode($list);
    $add = function (array $r) {
        return (int)Database::insert('exam_expense_heads', $r + ['active' => 1]);
    };
    $add(['kind' => 'expense', 'name' => 'Question Typing', 'system_key' => 'exp_typing', 'sort_order' => 1,
        'fields' => $f([['key' => 'subjects', 'label' => 'Subjects', 'type' => 'subjects', 'required' => true]])]);
    $add(['kind' => 'expense', 'name' => 'Question Photocopy', 'system_key' => 'exp_photocopy', 'sort_order' => 2, 'use_qty' => 1, 'unit' => 'copies',
        'fields' => $f([['key' => 'subject', 'label' => 'Subject', 'type' => 'subject']])]);
    $add(['kind' => 'expense', 'name' => 'Press', 'system_key' => 'exp_press', 'sort_order' => 3,
        'fields' => $f([['key' => 'details', 'label' => 'Details', 'type' => 'textarea', 'required' => true]])]);
    $food = $add(['kind' => 'expense', 'name' => 'Food', 'system_key' => 'exp_food', 'sort_order' => 4, 'fields' => '[]']);
    $i = 0;
    foreach (['Biscuit' => 'packets', 'Tea' => 'packets', 'Sugar' => 'kg', 'Toast' => 'packets', 'Fruits' => 'kg'] as $n => $u) {
        $add(['kind' => 'expense', 'parent_id' => $food, 'name' => $n, 'system_key' => 'exp_food_' . strtolower($n), 'sort_order' => ++$i, 'use_qty' => 1, 'unit' => $u, 'fields' => '[]']);
    }
    $add(['kind' => 'expense', 'parent_id' => $food, 'name' => 'Other', 'system_key' => 'exp_food_other', 'sort_order' => ++$i, 'use_qty' => 1,
        'fields' => $f([['key' => 'item', 'label' => 'Item name', 'type' => 'text', 'required' => true]])]);

    $add(['kind' => 'payment', 'name' => 'Grading answer scripts', 'system_key' => 'pay_scripts', 'calc' => 'scripts', 'unit' => 'scripts', 'sort_order' => 1, 'fields' => '[]']);
    $add(['kind' => 'payment', 'name' => 'Exam questions', 'system_key' => 'pay_questions', 'calc' => 'manual', 'use_qty' => 1, 'unit' => 'question sets', 'sort_order' => 2,
        'fields' => $f([['key' => 'subject', 'label' => 'Subject', 'type' => 'subject', 'required' => true]])]);
    $add(['kind' => 'payment', 'name' => 'Hall duty', 'system_key' => 'pay_hall', 'calc' => 'hall_duty', 'unit' => 'duties', 'sort_order' => 3, 'fields' => '[]']);
    $add(['kind' => 'payment', 'name' => 'Conveyance', 'system_key' => 'pay_conveyance', 'calc' => 'duty_days', 'unit' => 'days', 'sort_order' => 4, 'fields' => '[]']);
    $add(['kind' => 'payment', 'name' => 'Staff duty allowance', 'system_key' => 'pay_staff', 'calc' => 'staff_duty', 'unit' => 'days', 'sort_order' => 5, 'fields' => '[]']);
}}

// Session 89: + yesno, checkbox (several). Dropdown / checkbox choices come from the admin's own list, a system
// list (subjects, classes, groups, teachers, staff, rooms) or both; system items can be left out ("hide").
// subject / subjects are the older types (= dropdown / checkbox from the subject list) and still work.
const EE_FIELD_TYPES = ['text', 'textarea', 'number', 'date', 'yesno', 'select', 'checkbox', 'subject', 'subjects'];
const EE_LISTS = ['subjects', 'classes', 'groups', 'teachers', 'staff', 'rooms'];

if (!function_exists('eeSystemLists')) {
/** The system lists a dropdown / checkbox field can use. */
function eeSystemLists(): array
{
    static $l = null;
    if ($l !== null) return $l;
    $col = fn(string $sql) => array_values(array_filter(array_map('strval', array_column(Database::fetchAll($sql), 'v')), 'strlen'));
    $people = eePeople();
    $l = [
        'subjects' => $col("SELECT DISTINCT name v FROM subjects WHERE name IS NOT NULL AND name <> '' ORDER BY name"),
        'classes' => $col("SELECT DISTINCT class v FROM students WHERE class IS NOT NULL ORDER BY class"),
        'groups' => $col("SELECT DISTINCT student_group v FROM students WHERE student_group IS NOT NULL AND student_group <> '' ORDER BY student_group"),
        'teachers' => array_values(array_map(fn($p) => $p['name'], array_filter($people, fn($p) => $p['type'] === 'Teacher'))),
        'staff' => array_values(array_map(fn($p) => $p['name'], array_filter($people, fn($p) => $p['type'] === 'Staff'))),
        'rooms' => $col("SELECT name v FROM exam_rooms ORDER BY name"),
    ];
    return $l;
}}

if (!function_exists('eeChoices')) {
/** The choices of a dropdown / checkbox field: own items and / or a system list (minus left-out items). */
function eeChoices(array $f): array
{
    if ($f['type'] === 'subject' || $f['type'] === 'subjects') return eeSystemLists()['subjects'];
    if ($f['type'] === 'yesno') return ['Yes', 'No'];
    $src = $f['source'] ?? 'own';
    $out = [];
    if ($src !== 'own' && in_array($f['list'] ?? '', EE_LISTS, true)) {
        $hide = (array)($f['hide'] ?? []);
        $out = array_values(array_filter(eeSystemLists()[$f['list']], fn($x) => !in_array($x, $hide, true)));
    }
    if ($src !== 'system') $out = array_merge($out, (array)($f['options'] ?? []));
    return array_values(array_unique($out));
}}
const EE_CALCS = ['manual', 'scripts', 'hall_duty', 'duty_days', 'staff_duty'];

if (!function_exists('eeHeadOut')) {
function eeHeadOut(array $h): array
{
    return [
        'id' => (int)$h['id'], 'kind' => $h['kind'], 'parent_id' => $h['parent_id'] !== null ? (int)$h['parent_id'] : null,
        'name' => $h['name'], 'calc' => $h['calc'], 'fields' => json_decode((string)$h['fields'], true) ?: [],
        'use_qty' => (bool)$h['use_qty'], 'unit' => $h['unit'], 'default_rate' => (float)$h['default_rate'],
        'system' => !empty($h['system_key']), 'active' => (bool)$h['active'], 'sort_order' => (int)$h['sort_order'],
    ];
}}

if (!function_exists('eeHeads')) {
function eeHeads(bool $activeOnly = false): array
{
    eeEnsureSchema();
    $rows = Database::fetchAll("SELECT * FROM exam_expense_heads" . ($activeOnly ? " WHERE active = 1" : '') . " ORDER BY kind, COALESCE(parent_id, id), parent_id IS NOT NULL, sort_order, id");
    return array_map('eeHeadOut', $rows);
}}

if (!function_exists('eeExamParams')) {
/** year + exam_name from the query string / body (validated). */
function eeExamParams(?array $d = null): array
{
    $src = $d ?? $_GET;
    $year = (int)($src['year'] ?? 0);
    $exam = trim(preg_replace('/\s+/', ' ', (string)($src['exam_name'] ?? '')));
    if ($year < 2000 || $year > 2100 || $exam === '' || mb_strlen($exam) > 100) Response::validationError(['Choose the exam (year and exam name)']);
    return [$year, $exam];
}}

if (!function_exists('eeExamDays')) {
/** Exam days (Y-m-d → ['time' => …, 'subjects' => […]]) from the Exam Routine, every class. */
function eeExamDays(int $year, string $exam): array
{
    $out = [];
    foreach (Database::fetchAll("SELECT exam_date, exam_time, subjects FROM exam_routines WHERE year = ? AND exam_name = ? ORDER BY exam_date, exam_time", [(string)$year, $exam]) as $r) {
        $d = $r['exam_date'];
        $out[$d] ??= ['time' => (string)($r['exam_time'] ?? ''), 'subjects' => []];
        $out[$d]['subjects'] = array_values(array_unique(array_merge($out[$d]['subjects'], (array)(json_decode($r['subjects'], true) ?: []))));
    }
    return $out;
}}

if (!function_exists('eePeople')) {
/** Teachers + staff (one row per user) → [user_id => [user_id, name, designation, type, mobile]]. */
function eePeople(): array
{
    $out = [];
    foreach (Database::fetchAll("SELECT user_id, name, designation, mobile FROM teachers WHERE user_id IS NOT NULL ORDER BY sort_order, name") as $t) {
        $out[(int)$t['user_id']] = ['user_id' => (int)$t['user_id'], 'name' => $t['name'], 'designation' => $t['designation'], 'type' => 'Teacher', 'mobile' => $t['mobile']];
    }
    foreach (Database::fetchAll("SELECT user_id, name, designation, mobile FROM staff WHERE user_id IS NOT NULL ORDER BY sort_order, name") as $s) {
        $uid = (int)$s['user_id'];
        if (!isset($out[$uid])) $out[$uid] = ['user_id' => $uid, 'name' => $s['name'], 'designation' => $s['designation'], 'type' => 'Staff', 'mobile' => $s['mobile']];
    }
    return $out;
}}

if (!function_exists('eeRates')) {
/** head_id → rate for this exam (exam rate, else the head's default). */
function eeRates(int $year, string $exam, array $heads): array
{
    $r = [];
    foreach ($heads as $h) $r[$h['id']] = $h['default_rate'];
    foreach (Database::fetchAll("SELECT head_id, rate FROM exam_expense_rates WHERE year = ? AND exam_name = ?", [$year, $exam]) as $x) $r[(int)$x['head_id']] = (float)$x['rate'];
    return $r;
}}

if (!function_exists('eeStaffDutyDays')) {
function eeStaffDutyDays(array $a, array $examDays): array
{
    if ((int)$a['all_days'] === 1) return array_keys($examDays);
    $d = array_values(array_filter((array)(json_decode((string)$a['days'], true) ?: []), fn($x) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$x)));
    sort($d);
    return $d;
}}

if (!function_exists('eeValuesText')) {
/** "Subject: Physics · Item name: Milk" from saved field values. */
function eeValuesText(array $head, array $vals): string
{
    $parts = [];
    foreach ($head['fields'] as $f) {
        $v = $vals[$f['key']] ?? null;
        if ($v === null || $v === '' || $v === []) continue;
        $parts[] = $f['label'] . ': ' . (is_array($v) ? implode(', ', $v) : $v);
    }
    return implode(' · ', $parts);
}}

if (!function_exists('eeComputePayments')) {
/**
 * Payable lines per person for one exam. $onlyUser limits to one person (teacher / staff self view).
 * Returns ['payees' => [...], 'warnings' => [...], 'heads' => payment heads].
 */
function eeComputePayments(int $year, string $exam, ?int $onlyUser = null): array
{
    eeEnsureSchema();
    $heads = array_values(array_filter(eeHeads(), fn($h) => $h['kind'] === 'payment'));
    $byId = [];
    foreach ($heads as $h) $byId[$h['id']] = $h;
    $rates = eeRates($year, $exam, $heads);
    $people = eePeople();
    $examDays = eeExamDays($year, $exam);
    $warnings = [];
    $lines = []; // user_id => list
    $uFilter = $onlyUser ? " AND %s = " . (int)$onlyUser : '';
    $push = function (int $uid, array $line) use (&$lines) { $lines[$uid][] = $line; };

    // data shared by calc types
    $scripts = []; // uid => [subject => n]
    foreach (Database::fetchAll(
        "SELECT r.uploaded_by uid, r.subject, COUNT(*) n FROM exam_results r JOIN exams e ON e.id = r.exam_id
         WHERE e.year = ? AND e.exam_name = ? AND r.uploaded_by IS NOT NULL" . sprintf($uFilter, 'r.uploaded_by') . "
         GROUP BY r.uploaded_by, r.subject ORDER BY r.subject", [$year, $exam]) as $r) {
        $scripts[(int)$r['uid']][$r['subject']] = (int)$r['n'];
    }
    $hall = []; // uid => [[date, time, room]]
    $hasDuty = (bool)Database::fetch("SHOW TABLES LIKE 'exam_duties'");
    $finalizedPlans = 0;
    if ($hasDuty) {
        $finalizedPlans = (int)(Database::fetch(
            "SELECT COUNT(*) n FROM seat_plans p JOIN duty_config c ON c.plan_id = p.id AND c.finalized = 1 WHERE p.year = ? AND p.exam_name = ?",
            [(string)$year, $exam])['n'] ?? 0);
        foreach (Database::fetchAll(
            "SELECT t.user_id uid, d.exam_date, d.exam_time, r.name room FROM exam_duties d
             JOIN seat_plans p ON p.id = d.plan_id JOIN duty_config c ON c.plan_id = p.id AND c.finalized = 1
             JOIN teachers t ON t.id = d.teacher_id LEFT JOIN exam_rooms r ON r.id = d.room_id
             WHERE p.year = ? AND p.exam_name = ? AND t.user_id IS NOT NULL" . sprintf($uFilter, 't.user_id') . "
             ORDER BY d.exam_date, d.exam_time", [(string)$year, $exam]) as $r) {
            $hall[(int)$r['uid']][] = [$r['exam_date'], $r['exam_time'], $r['room']];
        }
    }
    $staff = []; // uid => appointments
    foreach (Database::fetchAll("SELECT * FROM exam_staff_duties WHERE year = ? AND exam_name = ?" . sprintf($uFilter, 'user_id') . " ORDER BY id", [$year, $exam]) as $a) {
        $staff[(int)$a['user_id']][] = $a;
    }

    foreach ($heads as $h) {
        if (!$h['active'] || $h['parent_id'] === null && count(array_filter($heads, fn($x) => $x['parent_id'] === $h['id']))) continue; // menus with sub-menus hold no lines
        $rate = $rates[$h['id']] ?? 0;
        switch ($h['calc']) {
            case 'scripts':
                if ($scripts && $rate <= 0) $warnings[] = "Set the rate for \"{$h['name']}\" (per script).";
                foreach ($scripts as $uid => $subs) {
                    $n = array_sum($subs);
                    // result keys look like "Accounting - Accounting-2": show the paper part
                    $det = implode(', ', array_map(fn($s, $c) => trim(preg_replace('/^.+ - /', '', (string)$s)) . ": $c", array_keys($subs), $subs));
                    $push($uid, ['head_id' => $h['id'], 'head' => $h['name'], 'calc' => 'scripts', 'details' => $det, 'quantity' => $n, 'unit' => $h['unit'] ?: 'scripts', 'rate' => $rate, 'amount' => round($n * $rate, 2)]);
                }
                break;
            case 'hall_duty':
                if ($hall && $rate <= 0) $warnings[] = "Set the rate for \"{$h['name']}\" (per duty).";
                foreach ($hall as $uid => $list) {
                    $det = implode(', ', array_map(fn($x) => date('d M', strtotime($x[0])) . ($x[2] ? " ({$x[2]})" : ''), $list));
                    $push($uid, ['head_id' => $h['id'], 'head' => $h['name'], 'calc' => 'hall_duty', 'details' => $det, 'quantity' => count($list), 'unit' => $h['unit'] ?: 'duties', 'rate' => $rate, 'amount' => round(count($list) * $rate, 2)]);
                }
                break;
            case 'duty_days':
                $days = [];
                foreach ($hall as $uid => $list) foreach ($list as $x) $days[$uid][$x[0]] = true;
                foreach ($staff as $uid => $apps) foreach ($apps as $a) foreach (eeStaffDutyDays($a, $examDays) as $d) $days[$uid][$d] = true;
                if ($days && $rate <= 0) $warnings[] = "Set the rate for \"{$h['name']}\" (per duty day).";
                foreach ($days as $uid => $set) {
                    ksort($set);
                    $det = implode(', ', array_map(fn($d) => date('d M', strtotime($d)), array_keys($set)));
                    $push($uid, ['head_id' => $h['id'], 'head' => $h['name'], 'calc' => 'duty_days', 'details' => $det, 'quantity' => count($set), 'unit' => $h['unit'] ?: 'days', 'rate' => $rate, 'amount' => round(count($set) * $rate, 2)]);
                }
                break;
            case 'staff_duty':
                foreach ($staff as $uid => $apps) foreach ($apps as $a) {
                    $d = eeStaffDutyDays($a, $examDays);
                    $det = $a['duty_title'] . ': ' . ((int)$a['all_days'] ? 'all exam days' : implode(', ', array_map(fn($x) => date('d M', strtotime($x)), $d)));
                    $push($uid, ['head_id' => $h['id'], 'head' => $h['name'], 'calc' => 'staff_duty', 'details' => $det, 'quantity' => count($d), 'unit' => 'days', 'rate' => (float)$a['per_day'], 'amount' => round(count($d) * (float)$a['per_day'], 2), 'appointment_id' => (int)$a['id']]);
                }
                break;
            default: // manual items
                foreach (Database::fetchAll("SELECT * FROM exam_payment_items WHERE year = ? AND exam_name = ? AND head_id = ?" . sprintf($uFilter, 'user_id') . " ORDER BY id", [$year, $exam, $h['id']]) as $it) {
                    $vals = json_decode((string)$it['field_values'], true) ?: [];
                    $det = trim(eeValuesText($h, $vals) . ($it['note'] ? ' · ' . $it['note'] : ''), ' ·');
                    $push((int)$it['user_id'], ['head_id' => $h['id'], 'head' => $h['name'], 'calc' => 'manual', 'details' => $det, 'quantity' => (float)$it['quantity'], 'unit' => $h['unit'] ?: '', 'rate' => (float)$it['rate'], 'amount' => (float)$it['amount'], 'item_id' => (int)$it['id'], 'values' => $vals, 'note' => $it['note']]);
                }
        }
    }
    if ($hasDuty && !$finalizedPlans && !$onlyUser) $warnings[] = 'No finalized hall duty schedule for this exam yet — hall duty and conveyance count only finalized schedules.';

    $paid = [];
    foreach (Database::fetchAll("SELECT user_id, SUM(amount) a FROM exam_payouts WHERE year = ? AND exam_name = ?" . sprintf($uFilter, 'user_id') . " GROUP BY user_id", [$year, $exam]) as $p) $paid[(int)$p['user_id']] = (float)$p['a'];

    $payees = [];
    foreach (array_unique(array_merge(array_keys($lines), array_keys($paid))) as $uid) {
        $p = $people[$uid] ?? null;
        if (!$p) {
            $u = Database::fetch("SELECT name FROM users WHERE id = ?", [$uid]);
            $p = ['user_id' => $uid, 'name' => $u['name'] ?? "User #$uid", 'designation' => '', 'type' => '', 'mobile' => null];
        }
        $total = round(array_sum(array_column($lines[$uid] ?? [], 'amount')), 2);
        $payees[] = $p + ['lines' => $lines[$uid] ?? [], 'total' => $total, 'paid' => round($paid[$uid] ?? 0, 2), 'due' => round($total - ($paid[$uid] ?? 0), 2)];
    }
    usort($payees, fn($a, $b) => strcmp($a['type'], $b['type']) ?: strcasecmp($a['name'], $b['name']));
    return ['payees' => $payees, 'warnings' => array_values(array_unique($warnings)), 'heads' => $heads, 'rates' => $rates];
}}

if (!function_exists('eeCleanValues')) {
/** Keep only the head's fields, typed; required fields enforced. */
function eeCleanValues(array $head, $vals): array
{
    $vals = is_array($vals) ? $vals : [];
    $out = []; $errors = [];
    foreach ($head['fields'] as $f) {
        $v = $vals[$f['key']] ?? null;
        if ($f['type'] === 'subjects' || $f['type'] === 'checkbox') {
            $v = array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 120), is_array($v) ? $v : []), 'strlen'));
            if ($f['type'] === 'checkbox') { $ok = eeChoices($f); $v = array_values(array_filter($v, fn($x) => in_array($x, $ok, true))); }
            if (!$v) $v = null;
        } elseif ($f['type'] === 'number') {
            $v = ($v === null || $v === '') ? null : (is_numeric($v) ? (float)$v : null);
        } else {
            $v = trim((string)($v ?? ''));
            if (($f['type'] === 'select' || $f['type'] === 'yesno') && $v !== '' && !in_array($v, eeChoices($f), true)) $v = '';
            if ($f['type'] === 'date' && $v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $v = '';
            $v = $v === '' ? null : mb_substr($v, 0, $f['type'] === 'textarea' ? 2000 : 300);
        }
        if ($v === null && !empty($f['required'])) $errors[] = "{$f['label']} is required";
        if ($v !== null) $out[$f['key']] = $v;
    }
    if ($errors) Response::validationError($errors);
    return $out;
}}

if (!function_exists('eeMoney')) {
function eeMoney($v, string $label, bool $allowZero = true): float
{
    if ($v === null || $v === '' || !is_numeric($v)) Response::validationError(["$label must be a number"]);
    $n = round((float)$v, 2);
    if ($n < 0 || $n > 100000000 || (!$allowZero && $n == 0)) Response::validationError(["$label is out of range"]);
    return $n;
}}

if (!function_exists('eeHead')) {
function eeHead(int $id, ?string $kind = null): array
{
    foreach (eeHeads() as $h) if ($h['id'] === $id && (!$kind || $h['kind'] === $kind)) return $h;
    Response::notFound('Menu not found');
    return [];
}}

if (!function_exists('eeIsLeaf')) {
function eeIsLeaf(array $h): bool
{
    foreach (eeHeads() as $x) if ($x['parent_id'] === $h['id']) return false;
    return true;
}}

// ================================================================ shared data
$router->get('/api/exam-expense/meta', function () {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    eeEnsureSchema();
    // exams: from exams, routines, seat plans (year + exam name)
    $ex = [];
    foreach (Database::fetchAll("SELECT year, exam_name, MAX(status = 'running') running FROM exams GROUP BY year, exam_name") as $r) $ex["{$r['year']}|{$r['exam_name']}"] = ['year' => (int)$r['year'], 'exam_name' => $r['exam_name'], 'running' => (bool)$r['running']];
    foreach (Database::fetchAll("SELECT DISTINCT year, exam_name FROM exam_routines") as $r) $ex["{$r['year']}|{$r['exam_name']}"] ??= ['year' => (int)$r['year'], 'exam_name' => $r['exam_name'], 'running' => false];
    $ex = array_values($ex);
    usort($ex, fn($a, $b) => $b['year'] <=> $a['year'] ?: strcmp($a['exam_name'], $b['exam_name']));
    $subjects = array_column(Database::fetchAll("SELECT DISTINCT name FROM subjects WHERE name IS NOT NULL AND name <> '' ORDER BY name"), 'name');
    Response::success(['exams' => $ex, 'heads' => eeHeads(), 'people' => array_values(eePeople()), 'subjects' => $subjects,
        'lists' => eeSystemLists(), 'field_types' => EE_FIELD_TYPES, 'calcs' => EE_CALCS]);
});

// ================================================================ heads (admin)
$router->post('/api/exam-expense/heads', function () {
    Auth::requireRole('admin');
    eeEnsureSchema();
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $row = eeHeadInput($d, null);
    $id = Database::insert('exam_expense_heads', $row);
    Response::success(['id' => (int)$id], 'Menu added');
});
$router->put('/api/exam-expense/heads/{id}', function ($params) {
    Auth::requireRole('admin');
    eeEnsureSchema();
    $h = eeHead((int)$params['id']);
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $row = eeHeadInput($d + ['kind' => $h['kind']], $h);
    Database::update('exam_expense_heads', $row, 'id = ?', [(int)$h['id']]);
    Response::success(null, 'Menu saved');
});
$router->delete('/api/exam-expense/heads/{id}', function ($params) {
    Auth::requireRole('admin');
    eeEnsureSchema();
    $h = eeHead((int)$params['id']);
    if ($h['system']) Response::validationError(['Standard menus cannot be deleted — switch them off instead']);
    if (!eeIsLeaf($h)) Response::validationError(['Delete its sub-menus first']);
    $used = (int)(Database::fetch("SELECT COUNT(*) n FROM exam_expenses WHERE head_id = ?", [$h['id']])['n'] ?? 0)
          + (int)(Database::fetch("SELECT COUNT(*) n FROM exam_payment_items WHERE head_id = ?", [$h['id']])['n'] ?? 0);
    if ($used) Response::validationError(["It is used by $used entr" . ($used === 1 ? 'y' : 'ies') . ' — switch it off instead']);
    Database::query("DELETE FROM exam_expense_heads WHERE id = ?", [$h['id']]);
    Database::query("DELETE FROM exam_expense_rates WHERE head_id = ?", [$h['id']]);
    Response::success(null, 'Menu deleted');
});

if (!function_exists('eeHeadInput')) {
function eeHeadInput(array $d, ?array $old): array
{
    $errors = [];
    $kind = in_array($d['kind'] ?? '', ['expense', 'payment'], true) ? $d['kind'] : '';
    if (!$kind) $errors[] = 'Choose Expense or Payment';
    $name = trim(preg_replace('/\s+/', ' ', (string)($d['name'] ?? '')));
    if ($name === '' || mb_strlen($name) > 120) $errors[] = 'Name is required (up to 120 characters)';
    $parent = isset($d['parent_id']) && $d['parent_id'] !== '' && $d['parent_id'] !== null ? (int)$d['parent_id'] : null;
    if ($parent) {
        $p = null;
        foreach (eeHeads() as $x) if ($x['id'] === $parent) $p = $x;
        if (!$p || $p['kind'] !== $kind || $p['parent_id'] !== null) $errors[] = 'A sub-menu must sit under a main menu of the same kind';
        if ($old && $parent === $old['id']) $errors[] = 'A menu cannot be its own sub-menu';
        if ($old && !eeIsLeaf($old)) $errors[] = 'This menu has sub-menus, so it must stay a main menu';
    }
    $calc = $kind === 'payment' ? (in_array($d['calc'] ?? 'manual', EE_CALCS, true) ? ($d['calc'] ?? 'manual') : 'manual') : 'manual';
    if ($old && $old['system'] && $old['calc'] !== $calc) $calc = $old['calc']; // standard payment rules keep their calculation
    $fields = [];
    $keys = [];
    foreach ((array)($d['fields'] ?? []) as $i => $f) {
        $label = trim((string)($f['label'] ?? ''));
        if ($label === '') continue;
        $type = in_array($f['type'] ?? '', EE_FIELD_TYPES, true) ? $f['type'] : 'text';
        $key = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($f['key'] ?? ''))) ?: preg_replace('/[^a-z0-9]+/', '_', strtolower($label));
        $key = trim($key, '_') ?: 'f' . $i;
        while (isset($keys[$key])) $key .= '_' . $i;
        $keys[$key] = true;
        $choice = $type === 'select' || $type === 'checkbox';
        $clean = fn($a) => array_values(array_unique(array_filter(array_map(fn($o) => mb_substr(trim((string)$o), 0, 80), (array)$a), 'strlen')));
        $source = $choice && in_array($f['source'] ?? '', ['own', 'system', 'both'], true) ? $f['source'] : 'own';
        $list = $choice && $source !== 'own' && in_array($f['list'] ?? '', EE_LISTS, true) ? $f['list'] : null;
        if ($choice && $source !== 'own' && !$list) $errors[] = "Field \"$label\": choose which system list to use";
        $opts = $choice && $source !== 'system' ? array_slice($clean($f['options'] ?? []), 0, 300) : [];
        $hide = $list ? array_slice($clean($f['hide'] ?? []), 0, 500) : [];
        $def = ['key' => $key, 'label' => mb_substr($label, 0, 60), 'type' => $type] + ($choice ? ['source' => $source] : []) + ($list ? ['list' => $list] : [])
            + ($opts ? ['options' => $opts] : []) + ($hide ? ['hide' => $hide] : []) + (!empty($f['required']) ? ['required' => true] : []);
        if ($choice && !eeChoices($def)) $errors[] = "Field \"$label\": add at least one choice";
        $fields[] = $def;
    }
    if (count($fields) > 15) $errors[] = 'Up to 15 fields per menu';
    $rate = $d['default_rate'] ?? 0;
    if (!is_numeric($rate) || $rate < 0 || $rate > 100000000) $errors[] = 'Default amount must be a number';
    if ($errors) Response::validationError($errors);
    return [
        'kind' => $kind, 'parent_id' => $parent, 'name' => $name, 'calc' => $calc, 'fields' => json_encode($fields),
        'use_qty' => !empty($d['use_qty']) || $calc === 'manual' && $kind === 'payment' ? 1 : 0,
        'unit' => mb_substr(trim((string)($d['unit'] ?? '')), 0, 30) ?: null,
        'default_rate' => round((float)$rate, 2), 'active' => array_key_exists('active', $d) ? (!empty($d['active']) ? 1 : 0) : ($old ? (int)$old['active'] : 1),
        'sort_order' => (int)($d['sort_order'] ?? ($old['sort_order'] ?? 0)),
    ];
}}

// ================================================================ rates per exam (admin)
$router->put('/api/exam-expense/rates', function () {
    $user = Auth::requireRole('admin');
    eeEnsureSchema();
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    [$year, $exam] = eeExamParams($d);
    $n = 0;
    foreach ((array)($d['rates'] ?? []) as $hid => $rate) {
        $h = eeHead((int)$hid, 'payment');
        $r = eeMoney($rate, "Amount for {$h['name']}");
        Database::query("INSERT INTO exam_expense_rates (year, exam_name, head_id, rate, updated_by) VALUES (?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE rate = VALUES(rate), updated_by = VALUES(updated_by)", [$year, $exam, $h['id'], $r, (int)$user['id']]);
        $n++;
    }
    Response::success(null, "Amounts saved for $exam $year");
});

// ================================================================ expenses (admin + exam controller)
$router->get('/api/exam-expense/expenses', function () {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    eeEnsureSchema();
    [$year, $exam] = eeExamParams();
    $rows = Database::fetchAll(
        "SELECT x.*, u.name AS created_by_name FROM exam_expenses x LEFT JOIN users u ON u.id = x.created_by
         WHERE x.year = ? AND x.exam_name = ? ORDER BY x.entry_date, x.id", [$year, $exam]);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id']; $r['head_id'] = (int)$r['head_id']; $r['amount'] = (float)$r['amount'];
        $r['quantity'] = $r['quantity'] !== null ? (float)$r['quantity'] : null; $r['unit_price'] = $r['unit_price'] !== null ? (float)$r['unit_price'] : null;
        $r['values'] = json_decode((string)$r['field_values'], true) ?: [];
        unset($r['field_values']);
    }
    unset($r);
    Response::success(['expenses' => $rows]);
});

if (!function_exists('eeExpenseInput')) {
function eeExpenseInput(array $d): array
{
    [$year, $exam] = eeExamParams($d);
    $h = eeHead((int)($d['head_id'] ?? 0), 'expense');
    if (!eeIsLeaf($h)) Response::validationError(["Choose an item under \"{$h['name']}\""]);
    $vals = eeCleanValues($h, $d['values'] ?? []);
    $date = trim((string)($d['entry_date'] ?? ''));
    if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) Response::validationError(['Date is not valid']);
    $qty = null; $price = null;
    if ($h['use_qty']) {
        $qty = eeMoney($d['quantity'] ?? null, 'Quantity', false);
        $price = eeMoney($d['unit_price'] ?? 0, 'Unit price');
    }
    $amount = isset($d['amount']) && $d['amount'] !== '' ? eeMoney($d['amount'], 'Amount') : round(($qty ?? 0) * ($price ?? 0), 2);
    if ($amount <= 0) Response::validationError(['Enter the amount']);
    return ['year' => $year, 'exam_name' => $exam, 'head_id' => $h['id'], 'entry_date' => $date ?: null, 'field_values' => json_encode($vals, JSON_UNESCAPED_UNICODE),
        'quantity' => $qty, 'unit_price' => $price, 'amount' => $amount, 'note' => mb_substr(trim((string)($d['note'] ?? '')), 0, 500) ?: null];
}}

$router->post('/api/exam-expense/expenses', function () {
    $user = Auth::requireAnyRole(['admin', 'exam_controller']);
    eeEnsureSchema();
    $row = eeExpenseInput(json_decode(file_get_contents('php://input'), true) ?: []);
    $id = Database::insert('exam_expenses', $row + ['created_by' => (int)$user['id']]);
    Response::success(['id' => (int)$id], 'Expense added');
});
$router->put('/api/exam-expense/expenses/{id}', function ($params) {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    eeEnsureSchema();
    if (!Database::fetch("SELECT id FROM exam_expenses WHERE id = ?", [(int)$params['id']])) Response::notFound('Expense not found');
    $row = eeExpenseInput(json_decode(file_get_contents('php://input'), true) ?: []);
    Database::update('exam_expenses', $row, 'id = ?', [(int)$params['id']]);
    Response::success(null, 'Expense saved');
});
$router->delete('/api/exam-expense/expenses/{id}', function ($params) {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    eeEnsureSchema();
    Database::query("DELETE FROM exam_expenses WHERE id = ?", [(int)$params['id']]);
    Response::success(null, 'Expense deleted');
});

// ================================================================ payments (admin + exam controller)
$router->get('/api/exam-expense/payments', function () {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    [$year, $exam] = eeExamParams();
    $r = eeComputePayments($year, $exam);
    $payouts = Database::fetchAll(
        "SELECT p.id, p.user_id, p.amount, p.paid_on, p.method, p.note, u.name AS by_name FROM exam_payouts p LEFT JOIN users u ON u.id = p.created_by
         WHERE p.year = ? AND p.exam_name = ? ORDER BY p.paid_on, p.id", [$year, $exam]);
    foreach ($payouts as &$p) { $p['id'] = (int)$p['id']; $p['user_id'] = (int)$p['user_id']; $p['amount'] = (float)$p['amount']; }
    unset($p);
    $r['payouts'] = $payouts;
    $r['exam_days'] = eeExamDays($year, $exam);
    Response::success($r);
});

if (!function_exists('eeItemInput')) {
function eeItemInput(array $d): array
{
    [$year, $exam] = eeExamParams($d);
    $h = eeHead((int)($d['head_id'] ?? 0), 'payment');
    if ($h['calc'] !== 'manual') Response::validationError(["\"{$h['name']}\" is calculated automatically"]);
    $uid = (int)($d['user_id'] ?? 0);
    if (!isset(eePeople()[$uid])) Response::validationError(['Choose a teacher or staff member']);
    $vals = eeCleanValues($h, $d['values'] ?? []);
    $qty = eeMoney($d['quantity'] ?? 1, 'Quantity', false);
    $rate = eeMoney($d['rate'] ?? 0, 'Rate');
    $amount = isset($d['amount']) && $d['amount'] !== '' ? eeMoney($d['amount'], 'Amount') : round($qty * $rate, 2);
    return ['year' => $year, 'exam_name' => $exam, 'head_id' => $h['id'], 'user_id' => $uid, 'field_values' => json_encode($vals, JSON_UNESCAPED_UNICODE),
        'quantity' => $qty, 'rate' => $rate, 'amount' => $amount, 'note' => mb_substr(trim((string)($d['note'] ?? '')), 0, 500) ?: null];
}}

$router->post('/api/exam-expense/payment-items', function () {
    $user = Auth::requireAnyRole(['admin', 'exam_controller']);
    eeEnsureSchema();
    $id = Database::insert('exam_payment_items', eeItemInput(json_decode(file_get_contents('php://input'), true) ?: []) + ['created_by' => (int)$user['id']]);
    Response::success(['id' => (int)$id], 'Payment added');
});
$router->put('/api/exam-expense/payment-items/{id}', function ($params) {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    eeEnsureSchema();
    if (!Database::fetch("SELECT id FROM exam_payment_items WHERE id = ?", [(int)$params['id']])) Response::notFound('Payment not found');
    Database::update('exam_payment_items', eeItemInput(json_decode(file_get_contents('php://input'), true) ?: []), 'id = ?', [(int)$params['id']]);
    Response::success(null, 'Payment saved');
});
$router->delete('/api/exam-expense/payment-items/{id}', function ($params) {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    eeEnsureSchema();
    Database::query("DELETE FROM exam_payment_items WHERE id = ?", [(int)$params['id']]);
    Response::success(null, 'Payment removed');
});

// payouts: record money handed over
$router->post('/api/exam-expense/payouts', function () {
    $user = Auth::requireAnyRole(['admin', 'exam_controller']);
    eeEnsureSchema();
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    [$year, $exam] = eeExamParams($d);
    $uid = (int)($d['user_id'] ?? 0);
    if (!isset(eePeople()[$uid])) Response::validationError(['Choose a teacher or staff member']);
    $amount = eeMoney($d['amount'] ?? null, 'Amount', false);
    $date = trim((string)($d['paid_on'] ?? '')) ?: date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) Response::validationError(['Date is not valid']);
    $method = in_array($d['method'] ?? 'cash', ['cash', 'bank', 'mobile_banking', 'cheque'], true) ? ($d['method'] ?? 'cash') : 'cash';
    $id = Database::insert('exam_payouts', ['year' => $year, 'exam_name' => $exam, 'user_id' => $uid, 'amount' => $amount, 'paid_on' => $date,
        'method' => $method, 'note' => mb_substr(trim((string)($d['note'] ?? '')), 0, 300) ?: null, 'created_by' => (int)$user['id']]);
    Response::success(['id' => (int)$id], 'Payment recorded');
});
$router->delete('/api/exam-expense/payouts/{id}', function ($params) {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    eeEnsureSchema();
    Database::query("DELETE FROM exam_payouts WHERE id = ?", [(int)$params['id']]);
    Response::success(null, 'Payment record removed');
});

// ================================================================ staff duty appointments (admin; exam controller can view)
$router->get('/api/exam-expense/staff-duties', function () {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    eeEnsureSchema();
    [$year, $exam] = eeExamParams();
    $days = eeExamDays($year, $exam);
    $people = eePeople();
    $rows = Database::fetchAll("SELECT * FROM exam_staff_duties WHERE year = ? AND exam_name = ? ORDER BY id", [$year, $exam]);
    $out = [];
    foreach ($rows as $a) {
        $p = $people[(int)$a['user_id']] ?? ['name' => 'User #' . $a['user_id'], 'designation' => '', 'type' => '', 'mobile' => null];
        $d = eeStaffDutyDays($a, $days);
        $out[] = ['id' => (int)$a['id'], 'user_id' => (int)$a['user_id'], 'name' => $p['name'], 'designation' => $p['designation'], 'type' => $p['type'],
            'duty_title' => $a['duty_title'], 'all_days' => (bool)$a['all_days'], 'days' => $d, 'per_day' => (float)$a['per_day'],
            'amount' => round(count($d) * (float)$a['per_day'], 2), 'note' => $a['note']];
    }
    Response::success(['duties' => $out, 'exam_days' => $days]);
});

if (!function_exists('eeStaffDutyInput')) {
function eeStaffDutyInput(array $d): array
{
    [$year, $exam] = eeExamParams($d);
    $uid = (int)($d['user_id'] ?? 0);
    if (!isset(eePeople()[$uid])) Response::validationError(['Choose a teacher or staff member']);
    $all = !empty($d['all_days']);
    $valid = array_keys(eeExamDays($year, $exam));
    $days = $all ? [] : array_values(array_unique(array_filter((array)($d['days'] ?? []), fn($x) => in_array($x, $valid, true))));
    sort($days);
    if (!$all && !$days) Response::validationError(['Choose at least one day (or All days)']);
    $title = mb_substr(trim((string)($d['duty_title'] ?? '')), 0, 120) ?: 'Exam duty';
    return ['year' => $year, 'exam_name' => $exam, 'user_id' => $uid, 'duty_title' => $title, 'all_days' => $all ? 1 : 0,
        'days' => json_encode($days), 'per_day' => eeMoney($d['per_day'] ?? 0, 'Per day allowance'), 'note' => mb_substr(trim((string)($d['note'] ?? '')), 0, 500) ?: null];
}}

$router->post('/api/exam-expense/staff-duties', function () {
    $user = Auth::requireRole('admin');
    eeEnsureSchema();
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    // several people at once with the same days / allowance
    $ids = array_values(array_unique(array_map('intval', (array)($d['user_ids'] ?? [($d['user_id'] ?? 0)]))));
    if (!$ids) Response::validationError(['Choose a teacher or staff member']);
    $n = 0;
    foreach ($ids as $uid) {
        Database::insert('exam_staff_duties', eeStaffDutyInput(['user_id' => $uid] + $d) + ['created_by' => (int)$user['id']]);
        $n++;
    }
    Response::success(null, "$n duty appointment(s) added");
});
$router->put('/api/exam-expense/staff-duties/{id}', function ($params) {
    Auth::requireRole('admin');
    eeEnsureSchema();
    if (!Database::fetch("SELECT id FROM exam_staff_duties WHERE id = ?", [(int)$params['id']])) Response::notFound('Appointment not found');
    Database::update('exam_staff_duties', eeStaffDutyInput(json_decode(file_get_contents('php://input'), true) ?: []), 'id = ?', [(int)$params['id']]);
    Response::success(null, 'Appointment saved');
});
$router->delete('/api/exam-expense/staff-duties/{id}', function ($params) {
    Auth::requireRole('admin');
    eeEnsureSchema();
    Database::query("DELETE FROM exam_staff_duties WHERE id = ?", [(int)$params['id']]);
    Response::success(null, 'Appointment removed');
});

// ================================================================ self views (teacher / staff)
// GET /api/my/exam-payments?year= → each exam of the year where the user has something payable or paid.
$router->get('/api/my/exam-payments', function () {
    $user = Auth::requireAuth();
    eeEnsureSchema();
    $year = (int)($_GET['year'] ?? date('Y'));
    $names = [];
    foreach (Database::fetchAll("SELECT DISTINCT exam_name FROM exams WHERE year = ?", [$year]) as $r) $names[$r['exam_name']] = true;
    foreach (Database::fetchAll("SELECT DISTINCT exam_name FROM exam_routines WHERE year = ?", [(string)$year]) as $r) $names[$r['exam_name']] = true;
    $out = [];
    foreach (array_keys($names) as $exam) {
        $r = eeComputePayments($year, $exam, (int)$user['id']);
        $me = $r['payees'][0] ?? null;
        if (!$me) continue;
        $me['lines'] = array_values(array_filter($me['lines'], fn($l) => $l['amount'] > 0 || $l['calc'] === 'manual'));
        if (!$me['lines'] && $me['paid'] <= 0) continue;
        $out[] = ['year' => $year, 'exam_name' => $exam] + $me;
    }
    $p = eePeople()[(int)$user['id']] ?? null;
    Response::success(['me' => $p ?: ['name' => $user['name'] ?? '', 'designation' => '', 'type' => ''], 'exams' => $out]);
});

// GET /api/my/exam-staff-duties → own staff duty appointments (upcoming + recent), with each day's papers.
$router->get('/api/my/exam-staff-duties', function () {
    $user = Auth::requireAuth();
    eeEnsureSchema();
    $rows = Database::fetchAll("SELECT * FROM exam_staff_duties WHERE user_id = ? ORDER BY year DESC, id DESC LIMIT 50", [(int)$user['id']]);
    $out = [];
    foreach ($rows as $a) {
        $days = eeExamDays((int)$a['year'], $a['exam_name']);
        $list = [];
        foreach (eeStaffDutyDays($a, $days) as $d) $list[] = ['date' => $d, 'time' => $days[$d]['time'] ?? '', 'subjects' => $days[$d]['subjects'] ?? []];
        $out[] = ['id' => (int)$a['id'], 'year' => (int)$a['year'], 'exam_name' => $a['exam_name'], 'duty_title' => $a['duty_title'],
            'all_days' => (bool)$a['all_days'], 'days' => $list, 'per_day' => (float)$a['per_day'], 'note' => $a['note']];
    }
    Response::success(['duties' => $out]);
});
