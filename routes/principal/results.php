<?php

// GET /api/principal/results/publish   (rewritten Session 88)
// One card per student group (from the admin catalog). Each shows the newest exam that has APPROVED
// results for that group's students. Before: a hard-coded 3-department list and a join on teacher
// subjects that never matched stored result subjects ("Bangla - Bangla-2"), so it was always empty.
$router->get('/api/principal/results/publish', function () {
    Auth::requireRole('principal');
    $data = [];
    foreach (catalogGroupNames() as $group) {
        $exam = Database::fetch(
            "SELECT e.id, e.exam_name, e.class, e.year FROM exam_results er
             JOIN exams e ON e.id = er.exam_id JOIN students s ON s.id = er.student_id
             WHERE er.status = 'approved' AND s.student_group = ?
             GROUP BY e.id ORDER BY e.year DESC, e.id DESC LIMIT 1",
            [$group]
        );
        $results = [];
        if ($exam) {
            // Session 41: GPA and failed subjects come from the transcript builder (optional-subject bonus,
            // fail → GPA 0, absent, multi-paper subjects) — before: a plain AVG of subject GPAs and no fail count.
            $approved = [];
            foreach (Database::fetchAll(
                "SELECT s.student_id, COUNT(*) AS n FROM exam_results er JOIN students s ON s.id = er.student_id
                 WHERE er.exam_id = ? AND er.status = 'approved' AND s.student_group = ?
                 GROUP BY s.student_id",
                [$exam['id'], $group]
            ) as $r) $approved[(string)$r['student_id']] = (int)$r['n'];
            $built = $approved ? transcriptBuild($exam, '', $group, true) : [];
            foreach ($built as $t) {
                $sid = (string)$t['student_id'];
                if (!isset($approved[$sid]) || empty($t['subjects'])) continue;
                $fails = resultFailSubjects($t);
                $results[] = [
                    'student_id' => $t['student_id'],
                    'name' => $t['name'],
                    'gpa' => number_format((float)$t['overall_gpa'], 2),
                    'grade' => $t['overall_grade'],
                    'total_mark' => transcriptTotalMarks($t),
                    'fail_count' => count($fails),
                    'fail_subjects' => $fails,
                    'status' => 'approved',
                    'subjects' => count($t['subjects']),
                ];
            }
        }
        $data[] = [
            'department' => $group,
            'exam_name' => $exam['exam_name'] ?? '',
            'class' => $exam['class'] ?? '',
            'year' => $exam['year'] ?? '',
            'results' => $results,
        ];
    }
    Response::success($data);
});

if (!function_exists('principalPublishExam')) {
/** Newest exam with this name (+ class) that has results in the given status for the group. */
function principalPublishExam(string $examName, string $class, string $group, string $status): ?array
{
    return Database::fetch(
        "SELECT e.id, e.year FROM exams e
         WHERE e.exam_name = ? AND (? = '' OR e.class = ?)
           AND EXISTS (SELECT 1 FROM exam_results er JOIN students s ON s.id = er.student_id
                       WHERE er.exam_id = e.id AND er.status = ? AND (? = '' OR s.student_group = ?))
         ORDER BY e.year DESC, e.id DESC LIMIT 1",
        [$examName, $class, $class, $status, $group, $group]
    );
}}

// POST /api/principal/results/publish  { exam_name, class?, group? }
// Publishes the approved results of THAT group in the newest matching exam only (before: every
// approved result with that exam name, all classes / groups / years).
$router->post('/api/principal/results/publish', function () {
    $user = Auth::requireRole('principal');
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $examName = trim((string)($data['exam_name'] ?? ''));
    $class = trim((string)($data['class'] ?? ''));
    $group = trim((string)($data['group'] ?? $data['department'] ?? ''));
    if ($examName === '') {
        Response::validationError(['exam_name is required']);
    }
    $exam = principalPublishExam($examName, $class, $group, 'approved');
    if (!$exam) {
        Response::success(['updated' => 0], 'No approved results to publish');
    }
    $stmt = Database::query(
        "UPDATE exam_results er JOIN students s ON s.id = er.student_id
         SET er.status = 'published', er.published_at = NOW(), er.published_by = ?
         WHERE er.exam_id = ? AND er.status = 'approved' AND (? = '' OR s.student_group = ?)",
        [$user['id'], $exam['id'], $group, $group]
    );
    Response::success(['updated' => $stmt->rowCount()], $stmt->rowCount() . ' results published');
});

// POST /api/principal/results/back-to-exam-controller  { exam_name, subject? , class?, group? }
// Year-safe (newest matching exam). Without a subject, the whole group's approved results go back.
$router->post('/api/principal/results/back-to-exam-controller', function () {
    Auth::requireRole('principal');
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $examName = trim((string)($data['exam_name'] ?? ''));
    $subject = trim((string)($data['subject'] ?? ''));
    $class = trim((string)($data['class'] ?? ''));
    $group = trim((string)($data['group'] ?? ''));
    if ($examName === '') {
        Response::validationError(['exam_name is required']);
    }
    $exam = principalPublishExam($examName, $class, $group, 'approved');
    if (!$exam) {
        Response::success(['updated' => 0], 'Nothing to send back');
    }
    $stmt = Database::query(
        "UPDATE exam_results er JOIN students s ON s.id = er.student_id
         SET er.status = 'submitted', er.approved_by = NULL
         WHERE er.exam_id = ? AND er.status = 'approved' AND (? = '' OR er.subject = ?) AND (? = '' OR s.student_group = ?)",
        [$exam['id'], $subject, $subject, $group, $group]
    );
    Response::success(['updated' => $stmt->rowCount()], $stmt->rowCount() . ' results returned to Exam Controller');
});
