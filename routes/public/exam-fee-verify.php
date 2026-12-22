<?php
// Admit-card (exam fee) verification. The fee-status builder is shared with the opaque-code endpoint
// (routes/public/verify.php, Session 134). The old enumerable GET (student_id in the URL, no token) is
// RETIRED — it let anyone walk student IDs and read names/parents/fee status. New admit-card QRs carry an
// opaque code instead (routes/public/verify.php).

// Build the public fee-status subset for a student + exam. $studentCode = students.student_id (e.g. "271001").
if (!function_exists('examFeeVerifyResult')) {
function examFeeVerifyResult(string $studentCode, int $year, string $exam): array
{
    $student = Database::fetch(
        "SELECT s.id, s.user_id, s.student_id, s.name, s.father_name, s.mother_name, s.class, s.student_group, s.photo_path
         FROM students s WHERE s.student_id = ? LIMIT 1",
        [$studentCode]
    );
    if (!$student) return ['verified' => false, 'message' => 'Student not found'];

    // exam_fees.student_user_id stores the USERS id; fees may be keyed plain ('Pre-Test') or suffixed ('Pre-Test (12th)').
    $examVariants = [$exam];
    $suffix = ' (' . $student['class'] . ')';
    if (substr($exam, -strlen($suffix)) === $suffix) $examVariants[] = substr($exam, 0, -strlen($suffix));
    else $examVariants[] = $exam . $suffix;

    // Session 60: same lookup as everywhere else (one-year fee first, then the all-years fee)
    $total = duesExamFee($exam, (string)$student['class'], $year ?: null);
    // Session 63: an absent student's fee follows the admin's absent rule
    $rule = duesAbsentIds($year, $exam, [(int)$student['id']])[(int)$student['id']] ?? null;
    $absent = (bool)$rule;
    if ($rule) $total = duesAbsentFee($total, $rule);
    $paid = 0.0; $waived = 0.0; $lastPaid = null; $willPayWithin = null;
    foreach ($examVariants as $variant) {
        foreach (Database::fetchAll("SELECT amount, collected_at FROM exam_fees WHERE student_user_id = ? AND year = ? AND exam_name = ?", [$student['user_id'], $year, $variant]) as $r) {
            $paid += (float)$r['amount']; $lastPaid = $r['collected_at'];
        }
        foreach (Database::fetchAll("SELECT amount FROM exam_fee_waivers WHERE student_user_id = ? AND year = ? AND exam_name = ?", [$student['user_id'], $year, $variant]) as $r) {
            $waived += (float)$r['amount'];
        }
        $feeRow = Database::fetch("SELECT will_pay_within FROM exam_fees WHERE student_user_id = ? AND year = ? AND exam_name = ? AND will_pay_within IS NOT NULL ORDER BY id DESC LIMIT 1", [$student['user_id'], $year, $variant]);
        if ($feeRow) $willPayWithin = $feeRow['will_pay_within'];
    }
    $due = $total > 0 ? max(0, $total - $paid - $waived) : 0.0;
    $fullyPaid = $total > 0 ? ($paid + $waived >= $total) : ($paid > 0 || $absent);
    return [
        'verified' => true, 'kind' => 'admit',
        'student_id' => $student['student_id'], 'name' => $student['name'],
        'father_name' => $student['father_name'], 'mother_name' => $student['mother_name'],
        'class' => $student['class'], 'group' => $student['student_group'],
        'exam_name' => $exam, 'year' => $year,
        'fee_paid' => $fullyPaid, 'due' => $due, 'will_pay_within' => $willPayWithin, 'collected_at' => $lastPaid,
    ];
}}

// RETIRED enumerable endpoint. Kept only to give old QRs a clear message instead of leaking data.
$router->get('/api/public/exam-fee-verify', function () {
    Response::error('This admit card QR is outdated. Please scan the QR on your current admit card.', 410);
});
