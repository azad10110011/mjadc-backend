<?php

// Admin › Marks Entry Report (Session 77) — admin only (not grantable).
// How many students' marks each teacher entered, per exam + subject. Used when one subject's answer
// scripts are shared between two or more teachers. "Entered by" = exam_results.uploaded_by, which is set
// once by whoever first saves that student's mark (later edits do not change it).
//
//   GET /api/admin/marks-entry-report                         → { exams }
//   GET /api/admin/marks-entry-report?exam_id=&subject=&detail=1
//       → { exams, exam, subjects: [{ subject, total, entries: [{ user_id, name, designation, count,
//            first_at, last_at, students?: [{ student_id, name, class_roll, group }] }] }] }

$router->get('/api/admin/marks-entry-report', function () {
    Auth::requireRole('admin');
    $exams = Database::fetchAll(
        "SELECT e.id, e.year, e.class, e.exam_name, e.status, COUNT(r.id) AS results
         FROM exams e LEFT JOIN exam_results r ON r.exam_id = e.id
         GROUP BY e.id, e.year, e.class, e.exam_name, e.status
         HAVING results > 0
         ORDER BY e.year DESC, e.id DESC");
    foreach ($exams as &$x) { $x['id'] = (int)$x['id']; $x['results'] = (int)$x['results']; }
    unset($x);

    $examId = (int)($_GET['exam_id'] ?? 0);
    if (!$examId) Response::success(['exams' => $exams, 'exam' => null, 'subjects' => []]);
    $exam = Database::fetch("SELECT id, year, class, exam_name, status FROM exams WHERE id = ?", [$examId]);
    if (!$exam) Response::notFound('Exam not found');
    $subject = trim((string)($_GET['subject'] ?? ''));
    $detail = !empty($_GET['detail']) && $_GET['detail'] !== '0';

    $where = 'r.exam_id = ?';
    $params = [$examId];
    if ($subject !== '') { $where .= ' AND r.subject = ?'; $params[] = $subject; }

    $rows = Database::fetchAll(
        "SELECT r.subject, r.uploaded_by AS user_id, u.name, t.designation,
                COUNT(*) AS n, MIN(r.created_at) AS first_at, MAX(r.created_at) AS last_at
         FROM exam_results r
         LEFT JOIN users u ON u.id = r.uploaded_by
         LEFT JOIN teachers t ON t.user_id = r.uploaded_by
         WHERE $where
         GROUP BY r.subject, r.uploaded_by, u.name, t.designation
         ORDER BY r.subject, n DESC", $params);

    $students = [];
    if ($detail) {
        foreach (Database::fetchAll(
            "SELECT r.subject, r.uploaded_by AS user_id, s.student_id, s.name, s.class_roll, s.student_group
             FROM exam_results r JOIN students s ON s.id = r.student_id
             WHERE $where
             ORDER BY r.subject, CAST(s.class_roll AS UNSIGNED), s.class_roll, s.student_id", $params) as $s) {
            $students[$s['subject']][(int)$s['user_id']][] = [
                'student_id' => $s['student_id'], 'name' => trim((string)$s['name']),
                'class_roll' => $s['class_roll'], 'group' => $s['student_group'],
            ];
        }
    }

    $subjects = [];
    foreach ($rows as $r) {
        $key = $r['subject'];
        if (!isset($subjects[$key])) $subjects[$key] = ['subject' => $key, 'total' => 0, 'entries' => []];
        $uid = $r['user_id'] === null ? null : (int)$r['user_id'];
        $entry = [
            'user_id' => $uid,
            'name' => $uid === null ? 'Unknown (user removed)' : (trim((string)$r['name']) ?: "User #$uid"),
            'designation' => $r['designation'],
            'count' => (int)$r['n'],
            'first_at' => $r['first_at'],
            'last_at' => $r['last_at'],
        ];
        if ($detail) $entry['students'] = $students[$key][(int)$uid] ?? [];
        $subjects[$key]['entries'][] = $entry;
        $subjects[$key]['total'] += (int)$r['n'];
    }

    $exam['id'] = (int)$exam['id'];
    Response::success(['exams' => $exams, 'exam' => $exam, 'subjects' => array_values($subjects)]);
});
