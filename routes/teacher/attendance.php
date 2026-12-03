<?php

// Teacher attendance + admin attendance view (Session 77).
// Restored from the June live snapshot (mjadc.ac.bd/mjadc-api) — the Teacher → Attendance and
// Admin → Attendance pages call these, but the file was missing from this backend (404 on live too).
// Fixes vs snapshot:
//   * compulsory subjects listed by their real names ('Information and Communication Technology',
//     not 'ICT') — before, an ICT teacher got an empty student list;
//   * helpers renamed + function_exists-guarded; GET /api/teacher/subjects added (also missing).

if (!function_exists('attendanceTeacherId')) {
function attendanceTeacherId($user) {
    $teacherId = $_GET['teacher_id'] ?? null;
    if ($teacherId && in_array('admin', $user['roles'])) {
        return (int) $teacherId;
    }
    $teacher = Database::fetch("SELECT id FROM teachers WHERE user_id = ?", [$user['id']]);
    return $teacher ? (int) $teacher['id'] : null;
}}

if (!function_exists('attendancePostTeacherId')) {
function attendancePostTeacherId($user, $data) {
    $teacherId = $data['teacher_id'] ?? null;
    if ($teacherId && in_array('admin', $user['roles'])) {
        return (int) $teacherId;
    }
    $teacher = Database::fetch("SELECT id FROM teachers WHERE user_id = ?", [$user['id']]);
    return $teacher ? (int) $teacher['id'] : null;
}}

// GET /api/teacher/subjects – result subjects assigned to the logged-in teacher
$router->get('/api/teacher/subjects', function () {
    $user = Auth::requireAnyRole(['teacher', 'exam_controller']);
    $teacher = Database::fetch("SELECT id FROM teachers WHERE user_id = ?", [$user['id']]);
    if (!$teacher) {
        Response::success([]);
    }
    $subjects = array_column(Database::fetchAll(
        "SELECT subject FROM teacher_subjects WHERE teacher_id = ? AND type = 'result' ORDER BY subject",
        [$teacher['id']]
    ), 'subject');
    Response::success(array_values($subjects));
});

// GET /api/admin/attendance/teachers – list teachers with their subjects (admin only)
$router->get('/api/admin/attendance/teachers', function () {
    Auth::requireRole('admin');

    $teachers = Database::fetchAll(
        "SELECT id, name FROM teachers ORDER BY name"
    );

    foreach ($teachers as &$t) {
        $subs = Database::fetchAll(
            "SELECT subject FROM teacher_subjects WHERE teacher_id = ? AND type = 'result' ORDER BY subject",
            [$t['id']]
        );
        $t['subjects'] = array_values(array_column($subs, 'subject'));
    }

    Response::success($teachers);
});

// GET /api/teacher/attendance/students – load students for a subject and class
$router->get('/api/teacher/attendance/students', function () {
    $user = Auth::requireAnyRole(['teacher', 'exam_controller', 'admin']);

    $class = $_GET['class'] ?? '';
    $subject = $_GET['subject'] ?? '';

    if (!$class || !$subject) {
        Response::validationError(['class and subject are required']);
    }

    $subjInfo = Database::fetch(
        "SELECT s.id, s.name, s.`group` FROM subjects s
         JOIN subject_papers sp ON sp.parent_id = s.id WHERE sp.name = ?",
        [$subject]
    );
    if (!$subjInfo) {
        $subjInfo = Database::fetch(
            "SELECT id, name, `group` FROM subjects WHERE name = ?",
            [$subject]
        );
    }

    $compulsorySubjects = ['Bangla', 'English', 'Information and Communications Technology', 'ICT', 'Information and Communication Technology'];

    if ($subjInfo && !in_array($subjInfo['name'], $compulsorySubjects)) {
        $subjName = $subjInfo['name'];
        $students = Database::fetchAll(
            "SELECT id, student_id, name FROM students
             WHERE class = ?
               AND (JSON_CONTAINS(selective_subjects, ?) OR optional_subject = ?)
             ORDER BY student_id",
            [$class, json_encode($subjName), $subjName]
        );
    } else {
        $students = Database::fetchAll(
            "SELECT id, student_id, name FROM students WHERE class = ? ORDER BY student_id",
            [$class]
        );
    }

    Response::success($students);
});

// GET /api/teacher/attendance/records – get existing attendance for a subject, class, and date
$router->get('/api/teacher/attendance/records', function () {
    $user = Auth::requireAnyRole(['teacher', 'exam_controller', 'admin']);

    $teacherId = attendanceTeacherId($user);
    if (!$teacherId) {
        Response::success([]);
        return;
    }

    $subject = $_GET['subject'] ?? '';
    $class = $_GET['class'] ?? '';
    $date = $_GET['date'] ?? '';

    if (!$subject || !$class || !$date) {
        Response::validationError(['subject, class, and date are required']);
    }

    $records = Database::fetchAll(
        "SELECT student_id, status FROM teacher_attendance
         WHERE teacher_id = ? AND subject = ? AND class = ? AND date = ?",
        [$teacherId, $subject, $class, $date]
    );

    $result = [];
    foreach ($records as $r) {
        $result[$r['student_id']] = $r['status'];
    }

    Response::success($result);
});

// POST /api/teacher/attendance/save – save or update attendance for a date
$router->post('/api/teacher/attendance/save', function () {
    $user = Auth::requireAnyRole(['teacher', 'exam_controller', 'admin']);

    $data = json_decode(file_get_contents('php://input'), true);
    $teacherId = attendancePostTeacherId($user, $data);
    if (!$teacherId) {
        Response::error('Teacher not found', 404);
        return;
    }

    $subject = $data['subject'] ?? '';
    $class = $data['class'] ?? '';
    $date = $data['date'] ?? '';
    $records = $data['records'] ?? [];

    if (!$subject || !$class || !$date || !is_array($records)) {
        Response::validationError(['subject, class, date, and records are required']);
    }
    // Any date may be taken (past days included) — but it must be a real calendar date (Session 79)
    $d = DateTime::createFromFormat('!Y-m-d', (string)$date);
    if (!$d || $d->format('Y-m-d') !== $date) {
        Response::validationError(['date must be a valid date (YYYY-MM-DD)']);
    }

    $saved = 0;

    foreach ($records as $r) {
        $studentId = (int) ($r['student_id'] ?? 0);
        $status = ($r['status'] ?? '') === 'present' ? 'present' : 'absent';

        if ($studentId <= 0) continue;

        Database::query(
            "INSERT INTO teacher_attendance (teacher_id, student_id, subject, class, `date`, `status`)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE `status` = VALUES(`status`), updated_at = NOW()",
            [$teacherId, $studentId, $subject, $class, $date, $status]
        );

        $saved++;
    }

    Response::success(['saved' => $saved]);
});

// GET /api/teacher/attendance/stats – get attendance stats per student for a subject
$router->get('/api/teacher/attendance/stats', function () {
    $user = Auth::requireAnyRole(['teacher', 'exam_controller', 'admin']);

    $teacherId = attendanceTeacherId($user);
    if (!$teacherId) {
        Response::success([]);
        return;
    }

    $subject = $_GET['subject'] ?? '';
    $class = $_GET['class'] ?? '';

    if (!$subject || !$class) {
        Response::validationError(['subject and class are required']);
    }

    $totalClasses = Database::fetch(
        "SELECT COUNT(DISTINCT date) as total FROM teacher_attendance
         WHERE teacher_id = ? AND subject = ? AND class = ?",
        [$teacherId, $subject, $class]
    );
    $totalDays = (int) ($totalClasses['total'] ?? 0);

    $attendance = Database::fetchAll(
        "SELECT ta.student_id, s.student_id as sid, s.name,
                SUM(CASE WHEN ta.status = 'present' THEN 1 ELSE 0 END) as attended
         FROM teacher_attendance ta
         JOIN students s ON s.id = ta.student_id
         WHERE ta.teacher_id = ? AND ta.subject = ? AND ta.class = ?
         GROUP BY ta.student_id
         ORDER BY s.student_id",
        [$teacherId, $subject, $class]
    );

    $result = [];
    foreach ($attendance as $a) {
        $attended = (int) $a['attended'];
        $percentage = $totalDays > 0 ? round(($attended / $totalDays) * 100, 1) : 0;
        $result[] = [
            'student_id' => $a['sid'],
            'name' => $a['name'],
            'total_classes' => $totalDays,
            'attended' => $attended,
            'percentage' => $percentage,
        ];
    }

    Response::success($result);
});

// GET /api/teacher/attendance/dates?subject=&class=[&teacher_id=]   (Session 79)
// Dates this teacher already took attendance for (newest first) with present/absent counts,
// so a past day can be reopened and corrected.
$router->get('/api/teacher/attendance/dates', function () {
    $user = Auth::requireAnyRole(['teacher', 'exam_controller', 'admin']);
    $teacherId = attendanceTeacherId($user);
    if (!$teacherId) {
        Response::success([]);
    }
    $subject = $_GET['subject'] ?? '';
    $class = $_GET['class'] ?? '';
    if (!$subject || !$class) {
        Response::validationError(['subject and class are required']);
    }
    Response::success(Database::fetchAll(
        "SELECT `date`, SUM(status = 'present') AS present, SUM(status = 'absent') AS absent
         FROM teacher_attendance
         WHERE teacher_id = ? AND subject = ? AND class = ?
         GROUP BY `date`
         ORDER BY `date` DESC
         LIMIT 400",
        [$teacherId, $subject, $class]
    ));
});

// ---------------------------------------------------------------------------------------------
// Attendance reports (Session 30) — Teacher/Admin → Attendance Report (PDF / Excel built in browser).

if (!function_exists('attRange')) {
/** Validated optional from/to (YYYY-MM-DD) → [sqlFragment, params]. */
function attRange(string $col = 'ta.`date`'): array {
    $sql = ''; $p = [];
    foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
        $v = trim((string)($_GET[$k] ?? ''));
        if ($v === '') continue;
        $d = DateTime::createFromFormat('!Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) Response::validationError(["$k must be a date (YYYY-MM-DD)"]);
        $sql .= " AND $col $op ?"; $p[] = $v;
    }
    return [$sql, $p];
}}

// GET /api/teacher/attendance/report?subject=&class=[&from=&to=][&teacher_id=]
// Day-by-day register for one subject + class. Teacher: own records only.
// Admin: all teachers of that subject (or one, with teacher_id). Two teachers on the same day = one class
// (present if marked present by either).
$router->get('/api/teacher/attendance/report', function () {
    $user = Auth::requireAnyRole(['teacher', 'exam_controller', 'admin']);
    $subject = trim((string)($_GET['subject'] ?? ''));
    $class = trim((string)($_GET['class'] ?? ''));
    if ($subject === '' || $class === '') Response::validationError(['subject and class are required']);

    $where = 'ta.subject = ? AND ta.class = ?';
    $params = [$subject, $class];
    $isAdmin = in_array('admin', $user['roles']);
    if (!$isAdmin || !empty($_GET['teacher_id'])) {
        $tid = attendanceTeacherId($user);
        if (!$tid) Response::success(['dates' => [], 'students' => []]);
        $where .= ' AND ta.teacher_id = ?'; $params[] = $tid;
    }
    [$rs, $rp] = attRange();
    $where .= $rs; $params = array_merge($params, $rp);

    $rows = Database::fetchAll(
        "SELECT ta.student_id AS sid, ta.`date` AS d, MAX(ta.status = 'present') AS p
         FROM teacher_attendance ta WHERE $where GROUP BY ta.student_id, ta.`date`",
        $params
    );
    $dates = []; $marks = [];
    foreach ($rows as $r) {
        $dates[$r['d']] = true;
        $marks[(int)$r['sid']][$r['d']] = ((int)$r['p']) ? 'P' : 'A';
    }
    ksort($dates);
    $students = [];
    if ($marks) {
        $ids = array_keys($marks);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $students = Database::fetchAll(
            "SELECT id, student_id, name, student_group, class_roll FROM students WHERE id IN ($in) ORDER BY student_id",
            $ids
        );
        foreach ($students as &$s) $s['marks'] = (object)($marks[(int)$s['id']] ?? []);
        unset($s);
    }
    Response::success(['dates' => array_keys($dates), 'students' => $students]);
});

// GET /api/admin/attendance/subjects[?class=] – subjects that have attendance records (admin)
$router->get('/api/admin/attendance/subjects', function () {
    Auth::requireRole('admin');
    $class = trim((string)($_GET['class'] ?? ''));
    $rows = $class !== ''
        ? Database::fetchAll("SELECT DISTINCT subject FROM teacher_attendance WHERE class = ? ORDER BY subject", [$class])
        : Database::fetchAll("SELECT DISTINCT subject FROM teacher_attendance ORDER BY subject");
    Response::success(array_values(array_column($rows, 'subject')));
});

// GET /api/admin/attendance/summary?class=[&group=&from=&to=] – every student × every subject (admin)
// held = days that subject's attendance was taken for the student, attended = days present.
$router->get('/api/admin/attendance/summary', function () {
    Auth::requireRole('admin');
    $class = trim((string)($_GET['class'] ?? ''));
    if ($class === '') Response::validationError(['class is required']);
    $where = 'ta.class = ?'; $params = [$class];
    $group = trim((string)($_GET['group'] ?? ''));
    if ($group !== '') { $where .= ' AND s.student_group = ?'; $params[] = $group; }
    [$rs, $rp] = attRange();
    $where .= $rs; $params = array_merge($params, $rp);

    $rows = Database::fetchAll(
        "SELECT ta.student_id AS sid, ta.subject,
                COUNT(DISTINCT ta.`date`) AS held,
                COUNT(DISTINCT CASE WHEN ta.status = 'present' THEN ta.`date` END) AS attended
         FROM teacher_attendance ta JOIN students s ON s.id = ta.student_id
         WHERE $where GROUP BY ta.student_id, ta.subject",
        $params
    );
    $subjects = []; $cells = [];
    foreach ($rows as $r) {
        $subjects[$r['subject']] = true;
        $cells[(int)$r['sid']][$r['subject']] = ['held' => (int)$r['held'], 'attended' => (int)$r['attended']];
    }
    ksort($subjects);
    $students = [];
    if ($cells) {
        $ids = array_keys($cells);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $students = Database::fetchAll(
            "SELECT id, student_id, name, student_group, class_roll FROM students WHERE id IN ($in) ORDER BY student_id",
            $ids
        );
        foreach ($students as &$s) $s['cells'] = (object)($cells[(int)$s['id']] ?? []);
        unset($s);
    }
    Response::success(['subjects' => array_keys($subjects), 'students' => $students]);
});
