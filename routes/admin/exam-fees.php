<?php
// Exam fee collection: partial payments, waivers, dues, will-pay-within, reports.
// Roles: admin + exam_controller collect & waive; administration collects via the Exam Fee Collection permission (Session 111).
// Reports: admin / exam_controller see every collector; everyone else only their own collections.
// QR verification remains in routes/public/exam-fee-verify.php (sums paid installments).

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------
$examFeeTotal = function (string $examName, ?string $class = null, ?int $year = null): float {
    // Session 100: Exam Fee Set saves "Pre-Test (12th)"; collection uses "Pre-Test" — try the class key first.
    // Session 60: a fee set for one year only wins over the all-years fee.
    return duesExamFee($examName, $class, $year ?: null);
};

$examFeeStatus = function (int $studentUserId, string $year, string $examName) use ($examFeeTotal): array {
    $rows = Database::fetchAll(
        "SELECT id, amount, payment_method, collected_by, collected_at FROM exam_fees
         WHERE student_user_id = ? AND year = ? AND exam_name = ? ORDER BY id",
        [$studentUserId, $year, $examName]
    );
    $paid = 0.0;
    foreach ($rows as $r) $paid += (float)$r['amount'];
    $waiverRows = Database::fetchAll(
        "SELECT amount FROM exam_fee_waivers WHERE student_user_id = ? AND year = ? AND exam_name = ?",
        [$studentUserId, $year, $examName]
    );
    $waived = 0.0;
    foreach ($waiverRows as $r) $waived += (float)$r['amount'];
    $installments = [];
    $last = null;
    foreach ($rows as $r) {
        $installments[] = [
            'id' => (int)$r['id'],
            'amount' => (float)$r['amount'],
            'payment_method' => $r['payment_method'],
            'collected_at' => $r['collected_at'],
        ];
        $last = $r;
    }
    $cls = Database::fetch("SELECT class FROM students WHERE user_id = ?", [$studentUserId])['class'] ?? null;
    $sf = duesStudentExamFee($examName, $studentUserId, $cls, (int)$year); // Session 63: absent rule
    $total = $sf['fee'];
    $due = $total > 0 ? max(0, $total - $paid - $waived) : 0.0;
    return [
        'absent' => $sf['absent'],
        'applied' => duesIsApplied(duesAppliedFor((int)$year, $examName), $cls, $studentUserId, $paid, $waived), // Session 46
        'records' => count($rows) > 0,
        'paid' => count($rows) > 0,
        'paid_total' => $paid,
        'waived_total' => $waived,
        'total_fee' => $total,
        'due' => $due,
        'fully_paid' => $total > 0 ? ($paid + $waived >= $total) : (count($rows) > 0 || $sf['absent']),
        'will_pay_within' => $last['will_pay_within'] ?? null,
        'installments' => $installments,
    ];
};

// ---------------------------------------------------------------------------
// POST /api/admin/exam-fees/collect - record a payment (admin / exam_controller; administration via permission)
// Accepts partial payment: amount, will_pay_within (date), payment_method
// ---------------------------------------------------------------------------
$router->post('/api/admin/exam-fees/collect', function () use ($examFeeStatus) {
    $user = Auth::requireAnyRole(['admin', 'exam_controller']);
    $data = json_decode(file_get_contents('php://input'), true);
    $studentUserId = (int)($data['student_user_id'] ?? 0);
    $year = (int)($data['year'] ?? 0);
    $examName = trim($data['exam_name'] ?? '');
    $amount = (float)($data['amount'] ?? 0);
    $method = in_array($data['payment_method'] ?? 'cash', ['cash', 'online']) ? $data['payment_method'] : 'cash';
    $transactionId = trim($data['transaction_id'] ?? '') ?: null;
    $willPayWithin = trim($data['will_pay_within'] ?? '') ?: null;

    if (!$studentUserId || !$year || !$examName || $amount <= 0) {
        Response::validationError(['student_user_id, year, exam_name and a positive amount are required']);
    }
    // Session 64: a finished exam's fee is collected by the admin only
    $stClass = Database::fetch("SELECT class FROM students WHERE user_id = ?", [$studentUserId])['class'] ?? null;
    examFinishedGuard($user, examIsFinished($year, $stClass, $examName), "$examName $year", 'collect its fee');

    $st = $examFeeStatus($studentUserId, $year, $examName);
    if ($st['total_fee'] > 0 && $st['fully_paid']) {
        Response::error('This student has already paid the full exam fee', 409);
    }

    // Single-row-per-student-exam model: first collect creates the row, subsequent partials accumulate
    $existing = Database::fetch(
        "SELECT id, amount FROM exam_fees WHERE student_user_id = ? AND year = ? AND exam_name = ?",
        [$studentUserId, $year, $examName]
    );
    if ($existing) {
        Database::update('exam_fees', ['amount' => (float)$existing['amount'] + $amount], 'id = ?', [(int)$existing['id']]);
        $feeId = (int)$existing['id'];
    } else {
        Database::insert('exam_fees', [
            'student_user_id' => $studentUserId,
            'year' => $year,
            'exam_name' => $examName,
            'amount' => $amount,
            'payment_method' => $method,
            'transaction_id' => $transactionId,
            'will_pay_within' => $willPayWithin,
            'collected_by' => $user['id'],
        ]);
        $feeId = (int)Database::getInstance()->lastInsertId();
    }
    $st2 = $examFeeStatus($studentUserId, $year, $examName);
    Response::success(['collected' => true, 'fee_id' => $feeId, 'status' => $st2], 'Payment recorded');
});

// ---------------------------------------------------------------------------
// POST /api/admin/exam-fees/waiver â€” waive part of a student's exam fee
// ---------------------------------------------------------------------------
$router->post('/api/admin/exam-fees/waiver', function () use ($examFeeStatus) {
    $user = Auth::requireAnyRole(['admin', 'exam_controller']);
    $data = json_decode(file_get_contents('php://input'), true);
    $studentUserId = (int)($data['student_user_id'] ?? 0);
    $year = (int)($data['year'] ?? 0);
    $examName = trim($data['exam_name'] ?? '');
    $amount = (float)($data['amount'] ?? 0);
    $reason = trim($data['reason'] ?? '') ?: null;
    if (!$studentUserId || !$year || !$examName || $amount <= 0) {
        Response::validationError(['student_user_id, year, exam_name and a positive amount are required']);
    }
    $stClass = Database::fetch("SELECT class FROM students WHERE user_id = ?", [$studentUserId])['class'] ?? null;
    examFinishedGuard($user, examIsFinished($year, $stClass, $examName), "$examName $year", 'give a waiver on its fee'); // Session 64
    Database::insert('exam_fee_waivers', [
        'student_user_id' => $studentUserId,
        'year' => $year,
        'exam_name' => $examName,
        'amount' => $amount,
        'reason' => $reason,
        'granted_by' => $user['id'],
    ]);
    $st = $examFeeStatus($studentUserId, $year, $examName);
    Response::success(['waived' => true, 'status' => $st], 'Waiver applied');
});

// ---------------------------------------------------------------------------
// POST /api/admin/exam-fees/status â€” per-student status for a whole exam batch
// Also returns the configured fee total per exam (so UI can compute dues)
// ---------------------------------------------------------------------------
$router->post('/api/admin/exam-fees/status', function () use ($examFeeTotal) {
    Auth::requireAnyRole(['admin', 'exam_controller', 'administration']);
    $data = json_decode(file_get_contents('php://input'), true);
    $year = (int)($data['year'] ?? 0);
    $examName = trim($data['exam_name'] ?? '');
    if (!$year || !$examName) Response::validationError(['year and exam_name are required']);

    $total = $examFeeTotal($examName, ($data['class'] ?? null) ?: null, $year);
    $rows = Database::fetchAll(
        "SELECT id, student_user_id, amount, payment_method, will_pay_within, collected_by, collected_at
         FROM exam_fees WHERE year = ? AND exam_name = ?",
        [$year, $examName]
    );
    $paidBy = [];   // uid => sum
    $meta = [];
    foreach ($rows as $r) {
        $uid = (string)$r['student_user_id'];
        $paidBy[$uid] = ($paidBy[$uid] ?? 0) + (float)$r['amount'];
        $meta[$uid] = [
            'fee_id' => (int)$r['id'],
            'payment_method' => $r['payment_method'],
            'collected_by' => (int)$r['collected_by'],
            'collected_at' => $r['collected_at'],
            'will_pay_within' => $r['will_pay_within'],
        ];
    }
    $waivers = Database::fetchAll(
        "SELECT student_user_id, amount FROM exam_fee_waivers WHERE year = ? AND exam_name = ?",
        [$year, $examName]
    );
    $waivedBy = [];
    foreach ($waivers as $w) {
        $uid = (string)$w['student_user_id'];
        $waivedBy[$uid] = ($waivedBy[$uid] ?? 0) + (float)$w['amount'];
    }
    $map = [];
    // Session 63: students absent under the admin's rule get their own (changed) fee too
    $absentUids = [];
    $absMap = duesAbsentIds($year, $examName); // [students.id => rule]
    if ($absMap) foreach (Database::fetchAll("SELECT id, user_id FROM students WHERE id IN (" . implode(',', array_keys($absMap)) . ") AND user_id IS NOT NULL") as $r) $absentUids[(string)$r['user_id']] = $absMap[(int)$r['id']];
    $uids = array_values(array_unique(array_merge(array_keys($paidBy), array_keys($waivedBy), array_keys($absentUids))));
    $classOf = $uids ? array_column(Database::fetchAll("SELECT user_id, class FROM students WHERE user_id IN (" . implode(',', array_map('intval', $uids)) . ")"), 'class', 'user_id') : [];
    foreach ($uids as $uid) {
        $paid = $paidBy[$uid] ?? 0.0;
        $waived = $waivedBy[$uid] ?? 0.0;
        $sTotal = $examFeeTotal($examName, $classOf[$uid] ?? null, $year) ?: $total; // each student's own class fee
        $isAbsent = isset($absentUids[(string)$uid]);
        if ($isAbsent) $sTotal = duesAbsentFee($sTotal, $absentUids[(string)$uid]);
        $due = $sTotal > 0 ? max(0, $sTotal - $paid - $waived) : 0.0;
        $map[$uid] = array_merge($meta[$uid] ?? [], [
            'absent' => $isAbsent,
            'paid' => count($paidBy) > 0 && isset($paidBy[$uid]),
            'paid_total' => $paid,
            'waived_total' => $waived,
            'total_fee' => $sTotal,
            'due' => $due,
            'fully_paid' => $sTotal > 0 ? ($paid + $waived >= $sTotal) : (isset($paidBy[$uid]) || $isAbsent),
            'will_pay_within' => $meta[$uid]['will_pay_within'] ?? null,
        ]);
    }
    // Session 46: classes where the fee is applied to selected students only => [class => [user ids]]
    $applied = array_map(fn($set) => array_keys($set), duesAppliedFor($year, $examName));
    Response::success(['total_fee' => $total, 'students' => $map, 'applied' => (object)$applied]);
});

// ---------------------------------------------------------------------------
// Session 46 — Exam Fee Set › Apply: which students owe an exam fee.
// GET  /api/admin/exam-fees/applies?year=&class=&exam_name=   → mode + every student of the class
// POST /api/admin/exam-fees/applies { year, class, exam_name, mode: 'all'|'selected', user_ids: [] }
//   'all'      = every student of the class owes the fee (also students added later) — removes the list
//   'selected' = only the ticked students owe it (students who already paid / were waived always count)
// ---------------------------------------------------------------------------
$router->get('/api/admin/exam-fees/applies', function () use ($examFeeTotal) {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    $year = (int)($_GET['year'] ?? 0);
    $class = trim((string)($_GET['class'] ?? ''));
    $examName = duesExamBase((string)($_GET['exam_name'] ?? ''));
    if ($year < 2000 || $class === '' || $examName === '') Response::validationError(['year, class and exam_name are required']);

    $applied = duesAppliedFor($year, $examName);
    $fee = $examFeeTotal($examName, $class, $year);
    $paid = []; $waived = [];
    foreach (Database::fetchAll("SELECT student_user_id u, SUM(amount) a FROM exam_fees WHERE year = ? AND exam_name = ? GROUP BY student_user_id", [$year, $examName]) as $r) $paid[(int)$r['u']] = (float)$r['a'];
    foreach (Database::fetchAll("SELECT student_user_id u, SUM(amount) a FROM exam_fee_waivers WHERE year = ? AND exam_name = ? GROUP BY student_user_id", [$year, $examName]) as $r) $waived[(int)$r['u']] = (float)$r['a'];

    $students = [];
    foreach (Database::fetchAll(
        "SELECT user_id, student_id, name, student_group, class_roll FROM students
         WHERE class = ? AND user_id IS NOT NULL ORDER BY student_group, CAST(class_roll AS UNSIGNED), student_id",
        [$class]
    ) as $r) {
        $uid = (int)$r['user_id'];
        $p = $paid[$uid] ?? 0.0; $w = $waived[$uid] ?? 0.0;
        $isApplied = duesIsApplied($applied, $class, $uid, $p, $w);
        $students[] = [
            'user_id' => $uid, 'student_id' => $r['student_id'], 'name' => $r['name'],
            'group' => $r['student_group'], 'class_roll' => $r['class_roll'],
            'applied' => $isApplied, 'selected' => isset($applied[$class][$uid]),
            'paid' => $p, 'waived' => $w,
            'locked' => $p > 0 || $w > 0,
            'due' => $isApplied && $fee > 0 ? max(0, round($fee - $p - $w, 2)) : 0,
        ];
    }
    Response::success([
        'year' => $year, 'class' => $class, 'exam_name' => $examName, 'fee' => $fee,
        // Session 62: 'none' = the fee is cancelled for everyone (only students who paid / were waived count)
        'mode' => !isset($applied[$class]) ? 'all' : (count($applied[$class]) ? 'selected' : 'none'),
        'students' => $students,
    ]);
});

$router->post('/api/admin/exam-fees/applies', function () {
    $user = Auth::requireRole('admin');
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $year = (int)($d['year'] ?? 0);
    $class = trim((string)($d['class'] ?? ''));
    $examName = duesExamBase((string)($d['exam_name'] ?? ''));
    $mode = in_array($d['mode'] ?? '', ['selected', 'none'], true) ? $d['mode'] : 'all';
    if ($year < 2000 || $class === '' || $examName === '') Response::validationError(['year, class and exam_name are required']);
    duesApplyEnsureSchema();

    $ids = [];
    if ($mode === 'selected') {
        $want = array_values(array_unique(array_filter(array_map('intval', (array)($d['user_ids'] ?? [])), fn($x) => $x > 0)));
        if ($want) {
            $ph = implode(',', array_fill(0, count($want), '?'));
            $ids = array_map('intval', array_column(Database::fetchAll(
                "SELECT user_id FROM students WHERE class = ? AND user_id IN ($ph)", [$class, ...$want]
            ), 'user_id'));
        }
    }

    $pdo = Database::getInstance();
    $pdo->beginTransaction();
    try {
        Database::query("DELETE FROM exam_fee_applies WHERE year = ? AND class = ? AND exam_name = ?", [$year, $class, $examName]);
        if ($mode !== 'all') { // 'none' = only the marker row (0): nobody owes the fee
            foreach (array_merge([0], $mode === 'selected' ? $ids : []) as $uid) {
                Database::query(
                    "INSERT INTO exam_fee_applies (year, class, exam_name, student_user_id, applied_by) VALUES (?, ?, ?, ?, ?)",
                    [$year, $class, $examName, $uid, $user['id']]
                );
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    Response::success(
        ['mode' => $mode, 'count' => count($ids)],
        $mode === 'all'
            ? "$examName $year ($class): fee applied to all students"
            : ($mode === 'none'
                ? "$examName $year ($class): fee reversed — no student owes it now (students who already paid keep their payment)"
                : "$examName $year ($class): fee applied to " . count($ids) . ' selected student(s)')
    );
});

// GET /api/admin/exam-fees/applies-list?year=  (Session 62) — every saved "selected students only"
// choice (year, class, exam, how many students). Classes / exams not listed = fee for all students.
// Change one in the Apply Fee box; "remove" = POST /applies with mode 'all'.
$router->get('/api/admin/exam-fees/applies-list', function () {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    duesApplyEnsureSchema();
    $year = (int)($_GET['year'] ?? 0);
    $rows = Database::fetchAll(
        "SELECT a.year, a.class, a.exam_name, SUM(a.student_user_id > 0) AS students,
                MAX(a.applied_at) AS applied_at,
                (SELECT u.name FROM exam_fee_applies a2 LEFT JOIN users u ON u.id = a2.applied_by
                  WHERE a2.year = a.year AND a2.class = a.class AND a2.exam_name = a.exam_name
                  ORDER BY a2.applied_at DESC LIMIT 1) AS applied_by_name
         FROM exam_fee_applies a" . ($year ? " WHERE a.year = ?" : "") . "
         GROUP BY a.year, a.class, a.exam_name
         ORDER BY a.year DESC, a.class, a.exam_name",
        $year ? [$year] : []
    );
    foreach ($rows as &$r) { $r['year'] = (int)$r['year']; $r['students'] = (int)$r['students']; }
    Response::success($rows);
});

// ---------------------------------------------------------------------------
// POST /api/admin/exam-fees/report â€” collection report with filters
// Body: { year, exam_name?, date_from?, date_to?, collected_by? , scope: 'all'|'today'|'range'|'user' }
// Roles: admin/exam_controller see everything; administration only sees own collected rows.
// ---------------------------------------------------------------------------
$router->post('/api/admin/exam-fees/report', function () {
    $user = Auth::requireAnyRole(['admin', 'exam_controller', 'administration']);
    $data = json_decode(file_get_contents('php://input'), true);
    $year = (int)($data['year'] ?? date('Y'));
    $examName = trim($data['exam_name'] ?? '') ?: null;
    $dateFrom = trim($data['date_from'] ?? '') ?: null;
    $dateTo = trim($data['date_to'] ?? '') ?: null;
    $collectedBy = isset($data['collected_by']) ? (int)$data['collected_by'] : null;

    // Session 80: only Admin and Exam Controller may see other users' / all collections.
    // Everyone else (administration, or any user granted the permission) is forced to their own rows,
    // whatever collected_by they send. (Before, only the administration role was restricted, and a user
    // who was exam_controller + administration with default panel administration was wrongly restricted.)
    $canSeeAll = (bool)array_intersect(['admin', 'exam_controller', 'sub_admin'], (array)($user['roles'] ?? []));
    if (!$canSeeAll) {
        $collectedBy = (int)$user['id'];
    }

    $sql = "SELECT ef.*, u.name AS collector_name, s.name AS student_name, s.student_id, s.class, s.student_group
            FROM exam_fees ef
            LEFT JOIN users u ON u.id = ef.collected_by
            LEFT JOIN students s ON s.user_id = ef.student_user_id
            WHERE ef.year = ?";
    $params = [$year];
    if ($examName) { $sql .= " AND ef.exam_name = ?"; $params[] = $examName; }
    if ($dateFrom) { $sql .= " AND DATE(ef.collected_at) >= ?"; $params[] = $dateFrom; }
    if ($dateTo) { $sql .= " AND DATE(ef.collected_at) <= ?"; $params[] = $dateTo; }
    if ($collectedBy) { $sql .= " AND ef.collected_by = ?"; $params[] = $collectedBy; }
    $sql .= " ORDER BY ef.collected_at DESC";
    $rows = Database::fetchAll($sql, $params);

    $total = 0.0;
    foreach ($rows as $r) $total += (float)$r['amount'];

    // per-user summary for the same filter
    $sql2 = "SELECT ef.collected_by, u.name, COUNT(*) collections, SUM(ef.amount) total
             FROM exam_fees ef LEFT JOIN users u ON u.id = ef.collected_by
             WHERE ef.year = ?";
    $params2 = [$year];
    if ($examName) { $sql2 .= " AND ef.exam_name = ?"; $params2[] = $examName; }
    if ($dateFrom) { $sql2 .= " AND DATE(ef.collected_at) >= ?"; $params2[] = $dateFrom; }
    if ($dateTo) { $sql2 .= " AND DATE(ef.collected_at) <= ?"; $params2[] = $dateTo; }
    if ($collectedBy) { $sql2 .= " AND ef.collected_by = ?"; $params2[] = $collectedBy; }
    $sql2 .= " GROUP BY ef.collected_by, u.name ORDER BY total DESC";
    $byUser = Database::fetchAll($sql2, $params2);

    // distinct exam names collected this year within the viewer's scope — for the report's Exam filter.
    // Ignores the exam_name/date filters on purpose so the dropdown always lists every exam of the year.
    $sqlEx = "SELECT DISTINCT ef.exam_name FROM exam_fees ef WHERE ef.year = ? AND ef.exam_name <> ''";
    $paramsEx = [$year];
    if ($collectedBy) { $sqlEx .= " AND ef.collected_by = ?"; $paramsEx[] = $collectedBy; }
    $sqlEx .= " ORDER BY ef.exam_name";
    $examNames = array_map(static fn($r) => $r['exam_name'], Database::fetchAll($sqlEx, $paramsEx));

    Response::success([
        'total' => $total,
        'count' => count($rows),
        'rows' => $rows,
        'by_user' => $byUser,
        'exams' => $examNames,
        'restricted_own' => !$canSeeAll,
        'can_see_all' => $canSeeAll,
        'collected_by' => $collectedBy,
    ]);
});

// GET /api/admin/exam-fees/collectors?year=  (Session 80) — users who collected exam fees, for the
// report's user dropdown. Admin and Exam Controller only (others may only see their own report).
$router->get('/api/admin/exam-fees/collectors', function () {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    $year = (int)($_GET['year'] ?? date('Y'));
    Response::success(Database::fetchAll(
        "SELECT ef.collected_by AS id, COALESCE(u.name, CONCAT('User #', ef.collected_by)) AS name, u.email,
                COUNT(*) AS collections, SUM(ef.amount) AS total
         FROM exam_fees ef LEFT JOIN users u ON u.id = ef.collected_by
         WHERE ef.year = ? AND ef.collected_by IS NOT NULL
         GROUP BY ef.collected_by, u.name, u.email
         ORDER BY name",
        [$year]
    ));
});

// ---------------------------------------------------------------------------
// PUT /api/admin/exam-fees/{id} - edit a payment record (admin only)
// Session 60: admin can change every field — year, exam, amount, method, transaction id, paid date,
// "will pay within". Moving it onto a year/exam the student already has a payment for adds the amount
// to that payment (one payment row per student + year + exam).
$router->put('/api/admin/exam-fees/{id}', function ($params) {
    Auth::requireRole('admin');
    $id = (int)$params['id'];
    $row = Database::fetch("SELECT * FROM exam_fees WHERE id = ?", [$id]);
    if (!$row) Response::notFound('Payment not found');
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $updates = [];
    $errors = [];
    if (array_key_exists('amount', $data)) {
        if ((float)$data['amount'] > 0) $updates['amount'] = round((float)$data['amount'], 2); else $errors[] = 'Amount must be above 0';
    }
    if (isset($data['payment_method'])) {
        if (in_array($data['payment_method'], ['cash', 'online'], true)) $updates['payment_method'] = $data['payment_method']; else $errors[] = 'Method must be cash or online';
    }
    if (array_key_exists('transaction_id', $data)) $updates['transaction_id'] = mb_substr(trim((string)$data['transaction_id']), 0, 100) ?: null;
    if (array_key_exists('will_pay_within', $data)) {
        $w = trim((string)$data['will_pay_within']);
        if ($w === '') $updates['will_pay_within'] = null;
        elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $w)) $updates['will_pay_within'] = $w;
        else $errors[] = '"Will pay within" must be a date';
    }
    if (array_key_exists('collected_at', $data)) {
        $c = trim(str_replace('T', ' ', (string)$data['collected_at']));
        if (preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $c) && strtotime($c)) $updates['collected_at'] = date('Y-m-d H:i:s', strtotime($c));
        else $errors[] = 'Paid date is not valid';
    }
    if (array_key_exists('year', $data)) {
        $y = (int)$data['year'];
        if ($y >= 2000 && $y <= 2100) $updates['year'] = $y; else $errors[] = 'Enter a valid year';
    }
    if (array_key_exists('exam_name', $data)) {
        $n = trim(preg_replace('/\s+/', ' ', (string)$data['exam_name']));
        if ($n !== '' && mb_strlen($n) <= 100) $updates['exam_name'] = $n; else $errors[] = 'Exam name is required';
    }
    if ($errors) Response::validationError($errors);
    if (empty($updates)) Response::validationError(['nothing to update']);

    $newYear = (int)($updates['year'] ?? $row['year']);
    $newExam = (string)($updates['exam_name'] ?? $row['exam_name']);
    if ($newYear !== (int)$row['year'] || $newExam !== $row['exam_name']) {
        $other = Database::fetch(
            "SELECT * FROM exam_fees WHERE student_user_id = ? AND year = ? AND exam_name = ? AND id <> ?",
            [$row['student_user_id'], $newYear, $newExam, $id]
        );
        if ($other) {
            $merged = ['amount' => (float)$other['amount'] + (float)($updates['amount'] ?? $row['amount'])];
            foreach (['payment_method', 'transaction_id', 'will_pay_within', 'collected_at'] as $k) {
                if (array_key_exists($k, $updates)) $merged[$k] = $updates[$k];
            }
            Database::update('exam_fees', $merged, 'id = ?', [$other['id']]);
            Database::delete('exam_fees', 'id = ?', [$id]);
            Response::success(['updated' => true, 'merged_into' => (int)$other['id']],
                "Moved — the student already had a payment for $newExam $newYear, so the amounts were added together");
        }
    }
    Database::update('exam_fees', $updates, 'id = ?', [$id]);
    Response::success(['updated' => true], 'Payment record updated');
});

// ---------------------------------------------------------------------------
// Waivers (Session 60): list, change, delete — admin
// GET    /api/admin/exam-fees/waivers?year=&exam_name=&student_user_id=
// PUT    /api/admin/exam-fees/waivers/{id}  { amount?, reason?, year?, exam_name? }
// DELETE /api/admin/exam-fees/waivers/{id}
// ---------------------------------------------------------------------------
$router->get('/api/admin/exam-fees/waivers', function () {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    $where = []; $args = [];
    $year = (int)($_GET['year'] ?? 0);
    if ($year) { $where[] = 'w.year = ?'; $args[] = $year; }
    $exam = trim((string)($_GET['exam_name'] ?? ''));
    if ($exam !== '') {
        // fees / waivers may be saved as "Pre-Test" or "Pre-Test (12th)"
        $base = duesExamBase($exam);
        $where[] = '(w.exam_name = ? OR w.exam_name = ? OR w.exam_name LIKE ?)';
        array_push($args, $exam, $base, $base . ' (%)');
    }
    $uid = (int)($_GET['student_user_id'] ?? 0);
    if ($uid) { $where[] = 'w.student_user_id = ?'; $args[] = $uid; }
    $rows = Database::fetchAll(
        "SELECT w.id, w.student_user_id, w.year, w.exam_name, w.amount, w.reason, w.created_at,
                s.student_id, s.name, s.class, u.name AS granted_by_name
         FROM exam_fee_waivers w
         LEFT JOIN students s ON s.user_id = w.student_user_id
         LEFT JOIN users u ON u.id = w.granted_by
         " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
         ORDER BY w.created_at DESC, w.id DESC LIMIT 500",
        $args
    );
    foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['amount'] = (float)$r['amount']; $r['year'] = (int)$r['year']; }
    Response::success($rows);
});

$router->put('/api/admin/exam-fees/waivers/{id}', function ($params) {
    Auth::requireRole('admin');
    $id = (int)$params['id'];
    if (!Database::fetch("SELECT id FROM exam_fee_waivers WHERE id = ?", [$id])) Response::notFound('Waiver not found');
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $u = []; $errors = [];
    if (array_key_exists('amount', $d)) { if ((float)$d['amount'] > 0) $u['amount'] = round((float)$d['amount'], 2); else $errors[] = 'Amount must be above 0'; }
    if (array_key_exists('reason', $d)) $u['reason'] = mb_substr(trim((string)$d['reason']), 0, 255) ?: null;
    if (array_key_exists('year', $d)) { $y = (int)$d['year']; if ($y >= 2000 && $y <= 2100) $u['year'] = $y; else $errors[] = 'Enter a valid year'; }
    if (array_key_exists('exam_name', $d)) {
        $n = trim(preg_replace('/\s+/', ' ', (string)$d['exam_name']));
        if ($n !== '' && mb_strlen($n) <= 100) $u['exam_name'] = $n; else $errors[] = 'Exam name is required';
    }
    if ($errors) Response::validationError($errors);
    if (!$u) Response::validationError(['nothing to update']);
    Database::update('exam_fee_waivers', $u, 'id = ?', [$id]);
    Response::success(['updated' => true], 'Waiver updated');
});

$router->delete('/api/admin/exam-fees/waivers/{id}', function ($params) {
    Auth::requireRole('admin');
    $id = (int)$params['id'];
    if (!Database::fetch("SELECT id FROM exam_fee_waivers WHERE id = ?", [$id])) Response::notFound('Waiver not found');
    Database::delete('exam_fee_waivers', 'id = ?', [$id]);
    Response::success(['deleted' => true], 'Waiver removed');
});

// DELETE /api/admin/exam-fees/by-student/{uid}/{year}/{exam} â€” undo all partials for a student (admin)
// ---------------------------------------------------------------------------
$router->delete('/api/admin/exam-fees/by-student/{uid}/{year}/{exam}', function ($uid, $year, $exam) {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    Database::delete('exam_fees', 'student_user_id = ? AND year = ? AND exam_name = ?', [(int)$uid, (int)$year, urldecode($exam)]);
    Response::success(['deleted' => true]);
});

// Session 66b: registered before /exam-fees/{id} — that route matched "amount" as an id, so removing a fee
// amount never ran (the request deleted exam_fees row 0 and said "Fee record removed").
// DELETE /api/admin/exam-fees/amount?exam_name=X — remove a fee amount (admin)
$router->delete('/api/admin/exam-fees/amount', function () {
    Auth::requireRole('admin');
    $examName = trim($_GET['exam_name'] ?? '');
    if (!$examName) Response::validationError(['exam_name is required']);
    $year = (int)($_GET['year'] ?? 0); // Session 60: ?year= removes the fee set for that year only
    Database::delete('site_settings', 'setting_key = ?', [duesFeeKey($examName, $year >= 2000 ? $year : null)]);
    Response::success(['deleted' => true], 'Fee amount removed');
});

// DELETE /api/admin/exam-fees/{id} â€” undo a single installment (admin only)
$router->delete('/api/admin/exam-fees/{id}', function ($params) {
    Auth::requireRole('admin');
    Database::delete('exam_fees', 'id = ?', [(int)$params['id']]);
    Response::success(['deleted' => true], 'Fee record removed');
});

// ---------------------------------------------------------------------------
// GET /api/admin/exam-fees/amount?exam_name=X â€” get/set the per-exam fee amount (admin)
// POST { exam_name, amount } (admin only) stores in site_settings
// ---------------------------------------------------------------------------
$router->get('/api/admin/exam-fees/amount', function () {
    Auth::requireAnyRole(['admin', 'exam_controller', 'administration']);
    $examName = trim($_GET['exam_name'] ?? '');
    if (!$examName) Response::validationError(['exam_name is required']);
    $row = Database::fetch("SELECT setting_value FROM site_settings WHERE setting_key = ? LIMIT 1", ['exam_fee_amount_' . strtolower(str_replace(' ', '_', $examName))]);
    Response::success(['exam_name' => $examName, 'amount' => $row ? (float)$row['setting_value'] : 0.0]);
});

$router->get('/api/admin/exam-fees/amounts', function () {
    Auth::requireAnyRole(['admin', 'exam_controller', 'administration']);
    $rows = Database::fetchAll(
        "SELECT setting_key, setting_value FROM site_settings WHERE setting_key LIKE 'exam_fee_amount_%' ORDER BY setting_key"
    );
    $list = [];
    foreach ($rows as $r) {
        $name = preg_replace('/^exam_fee_amount_/', '', $r['setting_key']);
        $name = str_replace('_', ' ', $name);
        // restore "(class)" suffix formatting from underscore-serialized keys
        $name = preg_replace('/\s*\((.*)\)$/u', ' ($1)', $name);
        $name = ucwords($name);
        $list[] = ['exam_name' => $name, 'amount' => (float)$r['setting_value']];
    }
    Response::success($list);
});



$router->post('/api/admin/exam-fees/amount', function () {
    Auth::requireRole('admin');
    $data = json_decode(file_get_contents('php://input'), true);
    $examName = trim($data['exam_name'] ?? '');
    $amount = (float)($data['amount'] ?? 0);
    if (!$examName) Response::validationError(['exam_name is required']);
    if ($amount <= 0) Response::validationError(['Enter a fee amount above 0']);
    $year = (int)($data['year'] ?? 0); // Session 60: with year = a fee for that year only
    if ($year && ($year < 2000 || $year > 2100)) Response::validationError(['Enter a valid year']);
    $key = duesFeeKey($examName, $year ?: null);
    $existing = Database::fetch("SELECT id FROM site_settings WHERE setting_key = ? LIMIT 1", [$key]);
    if ($existing) {
        Database::update('site_settings', ['setting_value' => (string)$amount], 'setting_key = ?', [$key]);
    } else {
        Database::insert('site_settings', ['setting_key' => $key, 'setting_value' => (string)$amount]);
    }
    Response::success(['saved' => true, 'exam_name' => $examName, 'amount' => $amount, 'year' => $year ?: null]);
});

// GET /api/admin/exam-fees/year-amounts?year=2027 (Session 60) — fees set for that year only.
// exam_name comes back lower-case ("half yearly (11th)"); compare case-insensitively.
$router->get('/api/admin/exam-fees/year-amounts', function () {
    Auth::requireAnyRole(['admin', 'exam_controller', 'administration']);
    $year = (int)($_GET['year'] ?? 0);
    if ($year < 2000 || $year > 2100) Response::validationError(['Enter a valid year']);
    $prefix = "exam_fee_year_amount_{$year}_";
    $list = [];
    foreach (Database::fetchAll("SELECT setting_key, setting_value FROM site_settings WHERE setting_key LIKE ? ORDER BY setting_key", [$prefix . '%']) as $r) {
        $list[] = ['exam_name' => str_replace('_', ' ', substr($r['setting_key'], strlen($prefix))), 'amount' => (float)$r['setting_value']];
    }
    Response::success($list);
});

// ---------------------------------------------------------------------------
// POST /api/admin/exam-fees/paid-by-subject  (Session 96)
// { year, exam_name, class?, group? } → students who paid this exam's fee, listed under every
// subject they take (compulsory, selective, optional). Used by Exam Management › Exam Fee Paid List.
// ---------------------------------------------------------------------------
$router->post('/api/admin/exam-fees/paid-by-subject', function () use ($examFeeTotal) {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $year = (int)($d['year'] ?? 0);
    $examName = trim((string)($d['exam_name'] ?? ''));
    $class = trim((string)($d['class'] ?? ''));
    $group = trim((string)($d['group'] ?? ''));
    if ($year < 2000 || $examName === '') Response::validationError(['year and exam_name are required']);

    $where = 'f.year = ? AND f.exam_name = ?';
    $params = [$year, $examName];
    if ($class !== '') { $where .= ' AND s.class = ?'; $params[] = $class; }
    if ($group !== '') { $where .= ' AND s.student_group = ?'; $params[] = $group; }
    $rows = Database::fetchAll(
        "SELECT s.id, s.user_id, s.student_id, s.name, s.class, s.student_group, s.class_roll,
                s.compulsory_subjects, s.selective_subjects, s.optional_subject,
                SUM(f.amount) AS paid, MAX(f.collected_at) AS last_paid
         FROM exam_fees f JOIN students s ON s.user_id = f.student_user_id
         WHERE $where GROUP BY s.id",
        $params
    );

    // waivers count towards "fully paid"
    $waived = [];
    foreach (Database::fetchAll("SELECT student_user_id, SUM(amount) w FROM exam_fee_waivers WHERE year = ? AND exam_name = ? GROUP BY student_user_id", [$year, $examName]) as $w) {
        $waived[(int)$w['student_user_id']] = (float)$w['w'];
    }
    $feeFor = function (string $cls) use ($examFeeTotal, $examName, $year): float {
        $t = $examFeeTotal("$examName ($cls)", null, $year);
        return $t > 0 ? $t : $examFeeTotal($examName, null, $year);
    };

    $norm = function (string $s): string {
        $s = trim($s);
        return subjectCanonicalName($s); // ICT → official name (Session 124)
    };
    $list = function ($v): array {
        $a = json_decode((string)$v, true);
        if (!is_array($a)) $a = $v ? explode(',', (string)$v) : [];
        return array_values(array_filter(array_map(fn($x) => trim((string)$x), $a), fn($x) => $x !== '' && stripos($x, 'n/a') !== 0));
    };

    $groupNames = function_exists('catalogGroupNames') ? catalogGroupNames() : ['Science', 'Business Studies', 'Humanities'];
    $groupRank = array_flip($groupNames);
    usort($rows, fn($a, $b) =>
        [($groupRank[$a['student_group']] ?? 99), (int)$a['class_roll'], $a['student_id']]
        <=> [($groupRank[$b['student_group']] ?? 99), (int)$b['class_roll'], $b['student_id']]);

    $subjects = [];   // name => ['types' => [], 'students' => []]
    $students = [];
    $total = 0.0;
    foreach ($rows as $r) {
        $fee = $feeFor((string)$r['class']);
        $paid = (float)$r['paid'];
        $w = $waived[(int)$r['user_id']] ?? 0.0;
        $st = [
            'student_id' => $r['student_id'], 'name' => $r['name'], 'class' => $r['class'],
            'group' => $r['student_group'], 'class_roll' => $r['class_roll'],
            'paid' => $paid, 'waived' => $w, 'fee' => $fee,
            'status' => ($fee <= 0 || $paid + $w >= $fee) ? 'paid' : 'partial',
            'last_paid' => $r['last_paid'],
        ];
        $students[] = $st;
        $total += $paid;
        $take = [];
        foreach ($list($r['compulsory_subjects']) as $s) $take[$norm($s)] = 'compulsory';
        foreach ($list($r['selective_subjects']) as $s) $take[$norm($s)] = $take[$norm($s)] ?? 'selective';
        if (trim((string)$r['optional_subject']) !== '' && stripos((string)$r['optional_subject'], 'n/a') !== 0) {
            $take[$norm((string)$r['optional_subject'])] = $take[$norm((string)$r['optional_subject'])] ?? 'optional';
        }
        foreach ($take as $name => $type) {
            $subjects[$name] ??= ['subject' => $name, 'types' => [], 'students' => []];
            $subjects[$name]['types'][$type] = true;
            $subjects[$name]['students'][] = $st + ['type' => $type];
        }
    }

    // Session 98: subjects grouped by their subject group — General (Bangla, English, ICT first),
    // then the student groups in catalog order (Science, Business Studies, Humanities, …), then others.
    $groupOrder = array_merge(['General'], $groupNames);
    $gRank = array_flip($groupOrder);
    $subjectGroup = []; // lower(name) => group with the best rank (e.g. English: General beats BMT)
    foreach (Database::fetchAll("SELECT name, `group` FROM subjects") as $row) {
        $k = strtolower(trim((string)$row['name']));
        $g = (string)$row['group'];
        if (!isset($subjectGroup[$k]) || ($gRank[$g] ?? 50) < ($gRank[$subjectGroup[$k]] ?? 50)) $subjectGroup[$k] = $g;
    }
    $first = ['bangla' => 0, 'english' => 1, 'information and communication technology' => 2];
    $out = array_values($subjects);
    foreach ($out as &$s) {
        $s['subject_group'] = $subjectGroup[strtolower($s['subject'])] ?? 'Other';
        if (isset($first[strtolower($s['subject'])])) $s['subject_group'] = 'General';
    }
    unset($s);
    usort($out, fn($a, $b) =>
        [($gRank[$a['subject_group']] ?? 50), $a['subject_group'], ($first[strtolower($a['subject'])] ?? 9), $a['subject']]
        <=> [($gRank[$b['subject_group']] ?? 50), $b['subject_group'], ($first[strtolower($b['subject'])] ?? 9), $b['subject']]);
    foreach ($out as &$s) { $s['types'] = array_keys($s['types']); $s['count'] = count($s['students']); }
    unset($s);

    Response::success([
        'year' => $year, 'exam_name' => $examName, 'class' => $class, 'group' => $group,
        'total_students' => count($students), 'total_amount' => $total,
        'students' => $students, 'subjects' => $out,
    ]);
});
