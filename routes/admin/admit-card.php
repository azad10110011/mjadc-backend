<?php
// Shared helpers for exam form generation (admit cards + blank mark entry sheets)

if (!function_exists('examFormStudents')) {
    function examFormStudents(array $data): array
    {
        $class = $data['class'] ?? '';
        $studentIdFilter = $data['student_id'] ?? '';
        $groupFilter = $data['group'] ?? '';
        if (!$class) {
            Response::validationError(['class is required']);
        }
        $where = 's.class = ?';
        $params = [$class];
        if ($studentIdFilter) {
            $where .= ' AND s.student_id = ?';
            $params[] = $studentIdFilter;
        }
        if ($groupFilter) {
            $where .= ' AND s.student_group = ?';
            $params[] = $groupFilter;
        }
        $rows = Database::fetchAll(
            "SELECT s.id AS sid, s.user_id, s.student_id, s.name, s.name_bn, s.father_name, s.mother_name,
                    s.date_of_birth, s.registration_no, s.class, s.section,
                    s.student_group, s.student_type, s.academic_session, s.class_roll,
                    s.photo_path, s.optional_subject, s.selective_subjects, s.custom_fields
             FROM students s
             WHERE $where
             ORDER BY s.class_roll + 0, s.student_id",
            $params
        );
        // Session 84 distinction: the real academic session (e.g. "2026-27") lives in the custom field
        // "Session"; the academic_session column holds the HSC batch YEAR (e.g. 2028). The admit card's
        // "Session" field should show the session string, so override it with the custom value when set
        // (falling back to the column). The batch year stays available as hsc_batch.
        foreach ($rows as &$r) {
            $custom = json_decode((string)($r['custom_fields'] ?? ''), true);
            $session = '';
            if (is_array($custom)) {
                foreach (['Session', 'Academic Session'] as $label) {
                    foreach ($custom as $k => $v) {
                        if (is_scalar($v) && strcasecmp(trim((string)$k), $label) === 0 && trim((string)$v) !== '') {
                            $session = trim((string)$v);
                            break 2;
                        }
                    }
                }
            }
            $r['hsc_batch'] = $r['academic_session'] ?? '';
            if ($session !== '') $r['academic_session'] = $session;
            unset($r['custom_fields']);
        }
        unset($r);
        // Opaque QR code per student+exam — the printed admit-card QR carries this, never student_id (Session 134).
        $year = (int)($data['year'] ?? 0);
        $examName = (string)($data['exam_name'] ?? '');
        if ($year && $examName !== '' && function_exists('verifyCodeFor')) {
            // Session 64: the code points at the exam row + student row, so it keeps working after the exam's
            // year / name / class or the student's ID is changed
            $examIds = [];
            foreach ($rows as &$r) {
                $cls = (string)($r['class'] ?? ($data['class'] ?? ''));
                $examIds[$cls] ??= (function_exists('catalogEnsureExam') ? catalogEnsureExam((string)$year, $cls, duesExamBase($examName)) : null);
                $r['verify_code'] = ($examIds[$cls] && !empty($r['sid']) && function_exists('admitCodeFor'))
                    ? admitCodeFor((int)$r['sid'], (int)$examIds[$cls], (string)$r['student_id'], $year, $examName)
                    : verifyCodeFor('admit', ['s' => $r['student_id'], 'y' => $year, 'x' => $examName]);
            }
            unset($r);
        }
        return $rows;
    }
}

if (!function_exists('examFormSubjects')) {
    function examFormSubjects(string $groupFilter): array
    {
        if ($groupFilter) {
            $subjects = Database::fetchAll(
                "SELECT * FROM subjects WHERE `group` = ? OR `group` = 'General' ORDER BY `group`, name",
                [$groupFilter]
            );
        } else {
            $subjects = Database::fetchAll("SELECT * FROM subjects ORDER BY `group`, name");
        }
        $out = [];
        foreach ($subjects as $s) {
            $papers = Database::fetchAll(
                "SELECT * FROM subject_papers WHERE parent_id = ? ORDER BY name",
                [$s['id']]
            );
            if (count($papers) > 0) {
                foreach ($papers as $p) {
                    $out[] = [
                        'name' => $p['name'],
                        'subject_name' => $s['name'],
                        'parts' => Database::fetchAll(
                            "SELECT part_name, full_mark, pass_mark FROM subject_parts
                             WHERE subject = ? ORDER BY sort_order, id",
                            [$p['name']]
                        ),
                    ];
                }
            } else {
                $out[] = [
                    'name' => $s['name'],
                    'subject_name' => $s['name'],
                    'parts' => Database::fetchAll(
                        "SELECT part_name, full_mark, pass_mark FROM subject_parts
                         WHERE subject = ? ORDER BY sort_order, id",
                        [$s['name']]
                    ),
                ];
            }
        }
        return $out;
    }
}

if (!function_exists('examFormSubjectStudents')) {
    // Students who take a given subject:
    //  - subject belongs to student's group, OR subject is General, OR
    //  - subject name is listed in the student's selective_subjects JSON
    function examFormSubjectStudents(array $students, string $subjectName, string $subjectGroup): array
    {
        $out = [];
        foreach ($students as $s) {
            $taken = false;
            $sel = json_decode($s['selective_subjects'] ?? '[]', true);
            if (is_array($sel) && in_array($subjectName, $sel, true)) {
                $taken = true;
            }
            if (!$taken && ($subjectGroup === 'General' || $subjectGroup === null || $subjectGroup === '')) {
                $taken = true;
            }
            if (!$taken && $subjectGroup !== '' && $s['student_group'] === $subjectGroup) {
                $taken = true;
            }
            if ($taken) {
                $out[] = $s;
            }
        }
        usort($out, function ($a, $b) {
            return ((int)($a['class_roll'] ?: 0)) <=> ((int)($b['class_roll'] ?: 0));
        });
        return $out;
    }
}

// POST /api/admin/admit-card - students for admit card generation
$router->post('/api/admin/admit-card', function () {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    $data = json_decode(file_get_contents('php://input'), true);
    $students = examFormStudents($data);
    Response::success($students);
});


