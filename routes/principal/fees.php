<?php

// GET /api/principal/fees/summary
$router->get('/api/principal/fees/summary', function () {
    Auth::requireRole('principal');

    $year = $_GET['year'] ?? 'all';
    $month = $_GET['month'] ?? 'all';
    $class = $_GET['class'] ?? 'all';

    $where = [];
    $params = [];

    if ($year !== 'all') { $where[] = 'tf.year = ?'; $params[] = $year; }
    if ($month !== 'all') { $where[] = 'tf.month = ?'; $params[] = $month; }
    if ($class !== 'all') { $where[] = 's.class = ?'; $params[] = $class; }

    $whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $summary = Database::fetchAll(
        "SELECT s.class, s.section,
                COUNT(DISTINCT s.id) as student_count,
                COALESCE(SUM(tf.amount_due), 0) as total_due,
                COALESCE(SUM(tf.amount_paid), 0) as total_paid,
                COALESCE(SUM(tf.waiver_amount), 0) as total_waiver
         FROM tuition_fees tf
         JOIN students s ON tf.student_id = s.id
         {$whereClause}
         GROUP BY s.class, s.section
         ORDER BY s.class, s.section",
        $params
    );

    Response::success($summary);
});

// GET /api/principal/fees/report
$router->get('/api/principal/fees/report', function () {
    Auth::requireRole('principal');

    $year = $_GET['year'] ?? date('Y');
    $class = $_GET['class'] ?? 'all';
    $month = $_GET['month'] ?? 'all';

    $where = ['tf.year = ?'];
    $params = [$year];

    if ($class !== 'all') { $where[] = 's.class = ?'; $params[] = $class; }
    if ($month !== 'all') { $where[] = 'tf.month = ?'; $params[] = $month; }

    $whereClause = 'WHERE ' . implode(' AND ', $where);

    $report = Database::fetchAll(
        "SELECT s.student_id, s.name,
                COALESCE(SUM(tf.amount_due), 0) as total_due,
                COALESCE(SUM(tf.amount_paid), 0) as total_paid,
                GREATEST(COALESCE(SUM(tf.amount_due - tf.amount_paid - COALESCE(tf.waiver_amount, 0)), 0), 0) as unpaid
         FROM tuition_fees tf
         JOIN students s ON tf.student_id = s.id
         {$whereClause}
         GROUP BY s.student_id, s.name
         ORDER BY s.student_id",
        $params
    );

    Response::success($report);
});

// POST /api/principal/fees/waiver
// Session 63: { student_id, amount, fee_type?, fee_id? } — principal (and admin) waive any fee type EXCEPT exam fees
// (exam fees: Exam Fee Waiver page, exam controller / admin only).
$router->post('/api/principal/fees/waiver', function () {
    $user = Auth::requireAnyRole(['principal', 'admin']);

    $data = json_decode(file_get_contents('php://input'), true);
    $validator = validate($data);
    $validator->required('student_id', 'Student ID')
        ->required('amount', 'Waiver Amount')
        ->numeric('amount');

    if (!$validator->passes()) {
        Response::validationError($validator->errors());
    }

    $student = Database::fetch("SELECT id FROM students WHERE student_id = ?", [$data['student_id']]);
    if (!$student) {
        Response::notFound('Student not found');
    }

    // Session 100: the waiver amount is spread over the oldest unpaid dues once (it used to be added to EVERY
    // unpaid month, so a 500 waiver on 6 months waived 3000). Never more than is outstanding.
    if ((float)$data['amount'] <= 0) Response::validationError(['Waiver amount must be more than 0']);
    $isAdmin = Permissions::isAdminLike($user);
    $feeType = trim((string)($data['fee_type'] ?? ''));
    $feeId = (int)($data['fee_id'] ?? 0) ?: null;
    if (!$isAdmin && $feeType !== '' && duesIsExamFeeType($feeType)) Response::forbidden('Exam fees can be waived only by the exam controller or admin');
    if (!$isAdmin && $feeId) {
        $r = Database::fetch("SELECT fee_type FROM tuition_fees WHERE id = ? AND student_id = ?", [$feeId, $student['id']]);
        if (!$r) Response::notFound('Fee row not found for this student');
        if (duesIsExamFeeType($r['fee_type'])) Response::forbidden('Exam fees can be waived only by the exam controller or admin');
    }
    [$applied, $left] = duesWaive((int)$student['id'], (float)$data['amount'], $feeType ?: null, $feeId, $isAdmin);
    if ($applied <= 0) Response::validationError(['Nothing to waive — no unpaid ' . ($feeType ?: 'fee') . ' for this student']);
    if ($left > 0) Response::success(['applied' => $applied, 'not_applied' => $left], "Waiver of $applied applied; $left was more than the unpaid amount and was not applied");

    // Log waiver in settings or a waiver log table
    Response::success(['applied' => $applied], 'Waiver applied successfully');
});
