<?php

// GET /api/admin/tuition-fees
$router->get('/api/admin/tuition-fees', function () {
    Auth::requireRole('admin');

    $year = $_GET['year'] ?? 'all';
    $month = $_GET['month'] ?? 'all';
    $class = $_GET['class'] ?? 'all';

    $where = [];
    $params = [];

    if ($year !== 'all') { $where[] = 'tf.year = ?'; $params[] = $year; }
    if ($month !== 'all') { $where[] = 'tf.month = ?'; $params[] = $month; }
    if ($class !== 'all') { $where[] = 's.class = ?'; $params[] = $class; }

    $whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $fees = Database::fetchAll(
        "SELECT s.student_id, s.name as student_name, s.class,
                COALESCE(SUM(tf.amount_due), 0) as total_due,
                COALESCE(SUM(tf.amount_paid), 0) as total_paid,
                GREATEST(COALESCE(SUM(tf.amount_due - tf.amount_paid - COALESCE(tf.waiver_amount, 0)), 0), 0) as unpaid
         FROM tuition_fees tf
         JOIN students s ON tf.student_id = s.id
         {$whereClause}
         GROUP BY s.id
         ORDER BY s.student_id",
        $params
    );

    Response::success($fees);
});

// POST /api/admin/fees/add
$router->post('/api/admin/fees/add', function () {
    Auth::requireRole('admin');

    $data = json_decode(file_get_contents('php://input'), true);
    $validator = validate($data);
    $validator->required('fee_type', 'Fee type')
        ->required('amount', 'Amount');

    if (!$validator->passes()) {
        Response::validationError($validator->errors());
    }

    $amount = (float)$data['amount'];
    $feeType = $data['fee_type'];
    $note = $data['note'] ?? '';
    $months = array_values(array_unique(array_filter(array_map('intval', (array)($data['months'] ?? [])), fn($m) => $m >= 1 && $m <= 12)));
    // Session 100: fees can be set for any year (was always the current year)
    $currentYear = (int)($data['year'] ?? date('Y'));
    if ($currentYear < 2000 || $currentYear > 2100) Response::validationError(['Enter a valid year']);
    if ($amount <= 0) Response::validationError(['Amount must be more than 0']);
    if ($feeType === 'Tuition Fee' && !$months) Response::validationError(['Select at least one month for tuition fee']);
    $skipped = 0;

    // Get target student IDs
    $studentIds = [];
    if (!empty($data['student_id'])) {
        $student = Database::fetch("SELECT id FROM students WHERE student_id = ?", [$data['student_id']]);
        if (!$student) Response::notFound('Student not found');
        $studentIds[] = (int)$student['id'];
    } elseif (!empty($data['class'])) {
        $students = Database::fetchAll("SELECT id FROM students WHERE class = ?", [$data['class']]);
        foreach ($students as $s) $studentIds[] = (int)$s['id'];
        if (empty($studentIds)) Response::error('No students found in this class', 404);
    } else {
        Response::error('Student ID or Class is required', 422);
    }

    $created = 0;
    if ($feeType === 'Tuition Fee' && !empty($months)) {
        foreach ($studentIds as $sid) {
            foreach ($months as $m) {
                $existing = Database::fetch(
                    "SELECT id FROM tuition_fees WHERE student_id = ? AND year = ? AND month = ?",
                    [$sid, $currentYear, $m]
                );
                if ($existing) { $skipped++; } else {
                    Database::insert('tuition_fees', [
                        'student_id' => $sid,
                        'year' => $currentYear,
                        'month' => $m,
                        'fee_type' => $feeType,
                        'amount_due' => $amount,
                        'amount_paid' => 0,
                    ]);
                    $created++;
                }
            }
        }
    } else {
        // Other fee types: one record per student per year and fee type (month 0); existing ones are kept
        foreach ($studentIds as $sid) {
            if (Database::fetch("SELECT id FROM tuition_fees WHERE student_id = ? AND year = ? AND month = 0 AND fee_type = ?", [$sid, $currentYear, $feeType])) { $skipped++; continue; }
            Database::insert('tuition_fees', [
                'student_id' => $sid,
                'year' => $currentYear,
                'month' => 0,
                'fee_type' => $feeType,
                'amount_due' => $amount,
                'amount_paid' => 0,
            ]);
            $created++;
        }
    }

    Response::created(['records_created' => $created, 'skipped' => $skipped], "{$created} fee record(s) created" . ($skipped ? ", $skipped already existed" : ''));
});

// GET /api/admin/fees/student-due?student_id=
$router->get('/api/admin/fees/student-due', function () {
    Auth::requireRole('admin');

    $studentId = $_GET['student_id'] ?? '';
    if (!$studentId) {
        Response::error('Student ID is required', 422);
    }

    $student = Database::fetch("SELECT id, student_id, name, class FROM students WHERE student_id = ?", [$studentId]);
    if (!$student) {
        Response::notFound('Student not found');
    }

    $records = Database::fetchAll(
        "SELECT id, year, month, amount_due, amount_paid, 
                COALESCE(waiver_amount, 0) as waiver_amount,
                GREATEST(amount_due - amount_paid - COALESCE(waiver_amount, 0), 0) as outstanding
         FROM tuition_fees 
         WHERE student_id = ?
         ORDER BY year DESC, month DESC",
        [$student['id']]
    );

    $totalDue = 0;
    $totalPaid = 0;
    $totalWaiver = 0;
    $totalOutstanding = 0;
    foreach ($records as $r) {
        $totalDue += (float)$r['amount_due'];
        $totalPaid += (float)$r['amount_paid'];
        $totalWaiver += (float)$r['waiver_amount'];
        $totalOutstanding += (float)$r['outstanding'];
    }

    Response::success([
        'student' => $student,
        'records' => $records,
        'summary' => [
            'total_due' => $totalDue,
            'total_paid' => $totalPaid,
            'total_waiver' => $totalWaiver,
            'total_outstanding' => $totalOutstanding,
        ],
    ]);
});

// POST /api/admin/fees/waiver
$router->post('/api/admin/fees/waiver', function () {
    Auth::requireRole('admin');

    $data = json_decode(file_get_contents('php://input'), true);
    $validator = validate($data);
    $validator->required('student_id', 'Student ID')
        ->required('amount', 'Amount');

    if (!$validator->passes()) {
        Response::validationError($validator->errors());
    }

    $student = Database::fetch("SELECT id FROM students WHERE student_id = ?", [$data['student_id']]);
    if (!$student) Response::notFound('Student not found');

    $amount = (float)$data['amount'];
    if ($amount <= 0) Response::validationError(['Waiver amount must be more than 0']);
    // Session 100: one shared rule — the waiver covers the oldest outstanding dues first, never more than is due
    // Session 63: optional fee_type / fee_id (admin may waive any type, exam fee rows included)
    [, $left] = duesWaive((int)$student['id'], $amount, trim((string)($data['fee_type'] ?? '')) ?: null, (int)($data['fee_id'] ?? 0) ?: null, true);
    Response::success(['waiver_amount' => $amount - $left, 'not_applied' => $left], $left > 0 ? 'Waiver applied; ' . $left . ' was more than the outstanding dues and was not applied' : 'Waiver applied successfully');
});

// GET /api/admin/fees/collected-summary?from=&to=&collected_by=&fee_type=&year=
$router->get('/api/admin/fees/collected-summary', function () {
    Auth::requireRole('admin');

    $from = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
    $to = $_GET['to'] ?? date('Y-m-d');
    $collectedBy = $_GET['collected_by'] ?? '';
    $feeType = $_GET['fee_type'] ?? '';
    $year = $_GET['year'] ?? '';

    $where = "DATE(p.created_at) >= ? AND DATE(p.created_at) <= ?";
    $params = [$from, $to];

    if ($collectedBy !== '') {
        $where .= " AND p.collected_by = ?";
        $params[] = $collectedBy;
    }

    if ($feeType !== '') {
        $where .= " AND p.fee_type = ?";
        $params[] = $feeType;
    }

    if ($year !== '') {
        $where .= " AND p.year_paid = ?";
        $params[] = $year;
    }

    $payments = Database::fetchAll(
        "SELECT p.id, p.transaction_id, p.amount, p.payment_method, p.fee_type, p.year_paid, p.collected_by, p.created_at,
                s.student_id, s.name as student_name
         FROM payments p
         JOIN students s ON p.student_id = s.id
         WHERE {$where}
         ORDER BY p.created_at DESC",
        $params
    );

    $totalAmount = 0;
    foreach ($payments as $p) {
        $totalAmount += (float)$p['amount'];
    }

    $collectors = Database::fetchAll(
        "SELECT DISTINCT collected_by FROM payments WHERE collected_by IS NOT NULL AND collected_by != '' ORDER BY collected_by"
    );

    Response::success([
        'from' => $from,
        'to' => $to,
        'total_amount' => $totalAmount,
        'total_transactions' => count($payments),
        'payments' => $payments,
        'collectors' => array_map(fn($c) => $c['collected_by'], $collectors),
    ]);
});

// ---------------------------------------------------------------------------
// Session 63: admin add / edit / delete of single fee rows (any month, any fee type)
//   POST   /api/admin/fees/row        { student_id (code), year, month (0 = one-time), fee_type, amount_due }
//   PUT    /api/admin/fees/row/{id}   { year?, month?, fee_type?, amount_due?, amount_paid?, waiver_amount? }
//   DELETE /api/admin/fees/row/{id}
if (!function_exists('feeRowClean')) {
function feeRowClean(array $d, array $cur = []): array
{
    $v = array_merge($cur, array_intersect_key($d, array_flip(['year', 'month', 'fee_type', 'amount_due', 'amount_paid', 'waiver_amount'])));
    $errors = [];
    $year = (int)($v['year'] ?? 0); $month = (int)($v['month'] ?? -1);
    if ($year < 2000 || $year > 2100) $errors[] = 'Enter a valid year';
    if ($month < 0 || $month > 12) $errors[] = 'Month must be 1–12 (or 0 for a one-time fee)';
    $type = trim((string)($v['fee_type'] ?? ''));
    if ($type === '' || mb_strlen($type) > 50) $errors[] = 'Fee type is required (max 50 characters)';
    foreach (['amount_due', 'amount_paid', 'waiver_amount'] as $k) {
        if (isset($v[$k]) && (!is_numeric($v[$k]) || (float)$v[$k] < 0)) $errors[] = str_replace('_', ' ', $k) . ' must be 0 or more';
    }
    if ($errors) Response::validationError($errors);
    return ['year' => $year, 'month' => $month, 'fee_type' => $type,
        'amount_due' => round((float)($v['amount_due'] ?? 0), 2), 'amount_paid' => round((float)($v['amount_paid'] ?? 0), 2),
        'waiver_amount' => round((float)($v['waiver_amount'] ?? 0), 2)];
}}

$router->post('/api/admin/fees/row', function () {
    Auth::requireRole('admin');
    duesEnsureSchema();
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $st = Database::fetch("SELECT id FROM students WHERE student_id = ?", [trim((string)($d['student_id'] ?? ''))]);
    if (!$st) Response::notFound('Student not found');
    $v = feeRowClean($d);
    if ($v['amount_due'] <= 0) Response::validationError(['Amount must be more than 0']);
    if (Database::fetch("SELECT id FROM tuition_fees WHERE student_id = ? AND year = ? AND month = ? AND fee_type = ?", [$st['id'], $v['year'], $v['month'], $v['fee_type']])) {
        Response::validationError(["This student already has {$v['fee_type']} for that month — edit it instead"]);
    }
    Database::query("INSERT INTO tuition_fees (student_id, year, month, fee_type, amount_due, amount_paid, waiver_amount) VALUES (?, ?, ?, ?, ?, ?, ?)",
        [$st['id'], $v['year'], $v['month'], $v['fee_type'], $v['amount_due'], $v['amount_paid'], $v['waiver_amount']]);
    Response::created(['id' => (int)Database::getInstance()->lastInsertId()], 'Fee added');
});

$router->put('/api/admin/fees/row/{id}', function ($params) {
    Auth::requireRole('admin');
    $cur = Database::fetch("SELECT * FROM tuition_fees WHERE id = ?", [(int)$params['id']]);
    if (!$cur) Response::notFound('Fee row not found');
    $v = feeRowClean(json_decode(file_get_contents('php://input'), true) ?: [], $cur);
    if (Database::fetch("SELECT id FROM tuition_fees WHERE student_id = ? AND year = ? AND month = ? AND fee_type = ? AND id <> ?", [$cur['student_id'], $v['year'], $v['month'], $v['fee_type'], $cur['id']])) {
        Response::validationError(["This student already has {$v['fee_type']} for that month"]);
    }
    Database::query("UPDATE tuition_fees SET year = ?, month = ?, fee_type = ?, amount_due = ?, amount_paid = ?, waiver_amount = ? WHERE id = ?",
        [$v['year'], $v['month'], $v['fee_type'], $v['amount_due'], $v['amount_paid'], $v['waiver_amount'], $cur['id']]);
    Response::success($v, 'Fee updated');
});

$router->delete('/api/admin/fees/row/{id}', function ($params) {
    Auth::requireRole('admin');
    if (!Database::fetch("SELECT id FROM tuition_fees WHERE id = ?", [(int)$params['id']])) Response::notFound('Fee row not found');
    Database::query("DELETE FROM tuition_fees WHERE id = ?", [(int)$params['id']]);
    Response::success(null, 'Fee deleted');
});
