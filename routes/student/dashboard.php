<?php

// GET /api/student/dashboard
$router->get('/api/student/dashboard', function () {
    $user = Auth::requireRole('student');

    $student = Database::fetch("SELECT * FROM students WHERE user_id = ?", [$user['id']]);
    if (!$student) {
        Response::notFound('Student profile not found');
    }

    // Last exam result — Session 51: the newest exam whose results are FULLY published for this
    // student (same rule as My Results), with the official GPA from transcriptBuild(): optional
    // subject bonus included, 0.00 when failed. (Before: AVG of the subject GPAs — no optional bonus.)
    $lastResult = null;
    $exam = Database::fetch(
        "SELECT e.id, e.exam_name, e.class, e.year
         FROM exams e
         JOIN exam_results er ON er.exam_id = e.id AND er.student_id = ?
         GROUP BY e.id
         HAVING SUM(er.status = 'published') = COUNT(er.id)
         ORDER BY e.year DESC, MAX(COALESCE(er.published_at, er.updated_at)) DESC, e.id DESC
         LIMIT 1",
        [$student['id']]
    );
    if ($exam && function_exists('transcriptBuild')) {
        $one = transcriptBuild($exam, (string)$student['student_id'], '', true);
        $t = $one[0] ?? null;
        if ($t && !empty($t['subjects'])) {
            $passed = strtoupper((string)$t['overall_grade']) !== 'F';
            $lastResult = [
                'exam_name' => $exam['exam_name'],
                'class' => $exam['class'],
                'year' => $exam['year'],
                'gpa' => number_format($passed ? (float)$t['overall_gpa'] : 0, 2, '.', ''),
                'grade' => $passed ? $t['overall_grade'] : 'F',
                'status' => $passed ? 'Passed' : 'Failed',
            ];
        }
    }

    // Fee summary
    $feeSummary = Database::fetch(
        "SELECT COALESCE(SUM(amount_due), 0) as total_due, 
                COALESCE(SUM(amount_paid), 0) as total_paid,
                COALESCE(SUM(waiver_amount), 0) as total_waiver
         FROM tuition_fees WHERE student_id = ?",
        [$student['id']]
    );

    // Session 101: features the admin turned off for this student are not sent at all;
    // a result on hold for unpaid fees (Session 100) is not shown here either.
    $showResults = Permissions::has($user, '/p_G9n4s/results');
    $showFees = Permissions::has($user, '/p_G9n4s/pay-fees');
    if ($lastResult && function_exists('duesHeld')) {
        $dues = duesStatusFor([$student], (int)$lastResult['year'], (string)$lastResult['exam_name']);
        if (duesHeld($dues[(int)$student['id']] ?? null)) $lastResult = null;
    }

    Response::success([
        'student' => $student,
        'last_result' => $showResults ? $lastResult : null,
        'total_due' => $showFees ? ($feeSummary['total_due'] ?? 0) : null,
        'total_paid' => $showFees ? ($feeSummary['total_paid'] ?? 0) : null,
        'outstanding' => $showFees ? max(($feeSummary['total_due'] ?? 0) - ($feeSummary['total_paid'] ?? 0) - ($feeSummary['total_waiver'] ?? 0), 0) : null,
        'features' => ['results' => $showResults, 'fees' => $showFees],
    ]);
});
