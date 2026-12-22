<?php

// GET /api/admin-panel/fees/search?student_id=
$router->get('/api/admin-panel/fees/search', function () {
    Auth::requireAnyRole(['administration', 'admin']); // Session 70: admin unified Fee Collection

    $studentId = $_GET['student_id'] ?? '';
    if (!$studentId) {
        Response::validationError(['student_id is required']);
    }

    $student = Database::fetch("SELECT * FROM students WHERE student_id = ?", [$studentId]);
    if (!$student) {
        Response::notFound('Student not found');
    }

    // Session 69: "Unpaid" must include the exam fee due, not only tuition. Use the same figures as the
    // detailed dues list below (duesStudentDetail): tuition due now + exam fee due; Paid = tuition + exam.
    $detail = duesStudentDetail($student);
    $examPaid = 0.0;
    foreach ($detail['exams'] as $e) $examPaid += (float)$e['paid'];
    $student['total_due']      = $detail['total_due'];
    $student['unpaid']         = $detail['total_due'];
    $student['tuition_unpaid'] = $detail['tuition_due_now'];
    $student['exam_unpaid']    = $detail['exam_due'];
    $student['total_paid']     = round((float)$detail['tuition_paid_total'] + $examPaid, 2);

    Response::success($student);
});

// POST /api/admin-panel/fees/collect   { student_id, amount, fee_type?, fee_id? }  (administration, admin)
// Session 63: fee_id pays that unpaid row first (any month / fee type); the rest goes to the oldest dues of fee_type.
$router->post('/api/admin-panel/fees/collect', function () {
    $user = Auth::requireAnyRole(['administration', 'admin']);

    $data = json_decode(file_get_contents('php://input'), true);
    $validator = validate($data);
    $validator->required('student_id', 'Student ID')
        ->required('amount', 'Amount');

    if (!$validator->passes()) {
        Response::validationError($validator->errors());
    }

    $student = Database::fetch("SELECT id FROM students WHERE student_id = ?", [$data['student_id']]);
    if (!$student) {
        Response::notFound('Student not found');
    }

    $currentMonth = (int)date('m');
    $currentYear = (int)date('Y');
    $transactionId = 'CASH' . time() . rand(100, 999);
    $collectedBy = $user['name'] ?? 'Unknown';
    $feeType = $data['fee_type'] ?? 'Tuition Fee';

    $amount = (float)$data['amount'];
    if ($amount <= 0) Response::validationError(['Amount must be more than 0']);
    $left = $amount;
    if (!empty($data['fee_id'])) {
        $row = Database::fetch("SELECT id, fee_type, GREATEST(amount_due - amount_paid - COALESCE(waiver_amount, 0), 0) o FROM tuition_fees WHERE id = ? AND student_id = ?", [(int)$data['fee_id'], $student['id']]);
        if (!$row) Response::notFound('Fee row not found for this student');
        $feeType = $row['fee_type'] ?: $feeType;
        $apply = min($left, (float)$row['o']);
        if ($apply > 0) {
            Database::query("UPDATE tuition_fees SET amount_paid = amount_paid + ?, paid_at = NOW(), payment_method = 'cash', transaction_id = ? WHERE id = ?", [$apply, $transactionId, $row['id']]);
            $left = round($left - $apply, 2);
        }
    }
    // Session 100: pay the oldest outstanding dues of this fee type first; anything left is an advance on the current month
    if ($left > 0) $left = duesApplyToTuition((int)$student['id'], $left, 'amount_paid', $feeType, $transactionId, 'cash');
    $data['amount'] = $left;

    // Update or create fee record for current month/year (advance only)
    $existing = $left <= 0 ? ['skip' => true] : Database::fetch(
        "SELECT id, amount_paid FROM tuition_fees WHERE student_id = ? AND year = ? AND month = ? AND fee_type = ?",
        [$student['id'], $currentYear, $currentMonth, $feeType]
    );

    if (!empty($existing['skip'])) {
        // fully used for outstanding dues
    } elseif ($existing) {
        $newPaid = (float)$existing['amount_paid'] + (float)$data['amount'];
        Database::update('tuition_fees', [
            'amount_paid' => $newPaid,
            'paid_at' => date('Y-m-d H:i:s'),
            'payment_method' => 'cash',
            'transaction_id' => $transactionId,
        ], 'id = ?', ['id' => $existing['id']]);
    } else {
        Database::insert('tuition_fees', [
            'student_id' => $student['id'],
            'year' => $currentYear,
            'month' => $currentMonth,
            'fee_type' => $feeType,
            'amount_due' => 0,
            'amount_paid' => $data['amount'],
            'paid_at' => date('Y-m-d H:i:s'),
            'payment_method' => 'cash',
            'transaction_id' => $transactionId,
        ]);
    }

    // Record payment
    Database::insert('payments', [
        'transaction_id' => $transactionId,
        'student_id' => $student['id'],
        'amount' => $amount,
        'payment_type' => 'tuition_fee',
        'fee_type' => $feeType,
        'payment_method' => 'cash',
        'month_paid' => $currentMonth,
        'year_paid' => $currentYear,
        'status' => 'success',
        'collected_by' => $collectedBy,
    ]);

    Response::success([
        'transaction_id' => $transactionId,
        'collected_by' => $collectedBy,
        'receipt' => "Payment of {$amount} BDT received" . ($left > 0 ? " ({$left} BDT as advance for {$currentMonth}/{$currentYear})" : ''),
    ], 'Payment recorded');
});

// GET /api/admin-panel/fees/history?student_id=
$router->get('/api/admin-panel/fees/history', function () {
    Auth::requireAnyRole(['administration', 'admin']);

    $studentId = $_GET['student_id'] ?? '';
    if (!$studentId) {
        Response::validationError(['student_id is required']);
    }

    $student = Database::fetch("SELECT id FROM students WHERE student_id = ?", [$studentId]);
    if (!$student) {
        Response::notFound('Student not found');
    }

    $payments = Database::fetchAll(
        "SELECT * FROM payments WHERE student_id = ? ORDER BY created_at DESC",
        [$student['id']]
    );

    Response::success($payments);
});

// GET /api/admin-panel/fees/collected-summary?from=&to=&collected_by=&fee_type=&year=
$router->get('/api/admin-panel/fees/collected-summary', function () {
    Auth::requireAnyRole(['administration', 'admin']);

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

    // Get distinct collectors for filter dropdown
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
// Session 63: dues — one student in full, or a class / group list (administration, principal, admin)
// GET /api/admin-panel/fees/student-dues?student_id=
$router->get('/api/admin-panel/fees/student-dues', function () {
    Auth::requireAnyRole(['administration', 'principal', 'admin']);
    $code = trim((string)($_GET['student_id'] ?? ''));
    if ($code === '') Response::validationError(['student_id is required']);
    $st = Database::fetch("SELECT id, user_id, student_id, name, class, student_group, class_roll, mobile, photo_path FROM students WHERE student_id = ?", [$code]);
    if (!$st) Response::notFound('Student not found');
    $types = array_column(Database::fetchAll("SELECT DISTINCT fee_type FROM tuition_fees WHERE fee_type IS NOT NULL AND fee_type <> '' ORDER BY fee_type"), 'fee_type');
    Response::success(['student' => $st, 'fee_types' => $types] + duesStudentDetail($st));
});

// GET /api/admin-panel/fees/dues-list?class=&group=
$router->get('/api/admin-panel/fees/dues-list', function () {
    Auth::requireAnyRole(['administration', 'principal', 'admin']);
    $class = trim((string)($_GET['class'] ?? ''));
    if (!in_array($class, ['11th', '12th'], true)) Response::validationError(['Choose a class']);
    Response::success(duesClassList($class, trim((string)($_GET['group'] ?? ''))));
});
