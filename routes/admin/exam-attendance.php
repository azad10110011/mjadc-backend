<?php

// Session 79 — Admin › Exam Attendance Sheet (internal exams). Read-only, admin only (not grantable).
//
// GET /api/admin/exam-attendance?year=&exam_name=[&plan_id=][&fee=all|exam_paid|all_paid]
//   → { year, exam_name, classes, sessions:[{date, time, papers:{class:[subjects]}}],
//       plans:[{id,name,classes,seated}], plan|null, rooms:[…], students:[…] }
// Exam days come from the Exam Routine (year + exam name, every class that has one). A student is listed
// on a day only for the papers of their own class they actually take (own compulsory / selective /
// optional subjects; a student with no subject list takes every paper of the class). With a seat plan
// (plan_id) each student carries room + seat; students the plan did not seat have room_id null.
// fee: all students (default), only exam-fee paid students, or only students with every due paid (exam
// fee + tuition) — same rule as the rest of the system (utils/Dues.php duesFilterRows).

if (!function_exists('examAttendanceTakes')) {
function examAttendanceTakes(array $st, array $subjects): array
{
    if (function_exists('duesAbsentTakenSubjects')) return duesAbsentTakenSubjects($st, $subjects);
    $has = !empty($st['selective_subjects']) || !empty($st['compulsory_subjects']) || !empty($st['optional_subject']);
    if (!$has || !function_exists('teacherResultTakesSubject')) return $subjects;
    return array_values(array_filter($subjects, fn($s) => teacherResultTakesSubject($st, $s, null, false)));
}}

$router->get('/api/admin/exam-attendance', function () {
    Auth::requireRole('admin');
    $year = trim((string)($_GET['year'] ?? ''));
    $exam = trim((string)($_GET['exam_name'] ?? ''));
    $planId = (int)($_GET['plan_id'] ?? 0);
    $fee = in_array($_GET['fee'] ?? '', ['exam_paid', 'all_paid'], true) ? $_GET['fee'] : 'all';
    if (!preg_match('/^\d{4}$/', $year) || $exam === '') Response::validationError(['Choose year and exam']);

    // exam days from the routine
    $routine = Database::fetchAll(
        "SELECT class, exam_date, exam_time, subjects FROM exam_routines WHERE year = ? AND exam_name = ? ORDER BY exam_date, exam_time, class",
        [$year, $exam]
    );
    $sessions = [];
    $classes = [];
    foreach ($routine as $r) {
        $subs = array_values(array_filter(array_map('trim', (array)(json_decode($r['subjects'], true) ?: [])), 'strlen'));
        if (!$subs) continue;
        $k = $r['exam_date'] . '|' . ($r['exam_time'] ?? '');
        if (!isset($sessions[$k])) $sessions[$k] = ['date' => $r['exam_date'], 'time' => (string)($r['exam_time'] ?? ''), 'papers' => []];
        $sessions[$k]['papers'][$r['class']] = array_values(array_unique(array_merge($sessions[$k]['papers'][$r['class']] ?? [], $subs)));
        $classes[$r['class']] = true;
    }
    $sessions = array_values($sessions);
    $classes = array_keys($classes);
    usort($classes, fn($a, $b) => strnatcmp($a, $b));

    // seat plans for this exam (internal seat plan tables may not exist yet)
    $plans = [];
    $hasSeatPlan = (bool)Database::fetch("SHOW TABLES LIKE 'seat_plans'");
    if ($hasSeatPlan) {
        $plans = Database::fetchAll(
            "SELECT p.id, p.name, p.classes, (SELECT COUNT(*) FROM seat_assignments a WHERE a.plan_id = p.id) AS seated
             FROM seat_plans p WHERE p.year = ? AND p.exam_name = ? ORDER BY p.id DESC",
            [$year, $exam]
        );
        foreach ($plans as &$p) { $p['id'] = (int)$p['id']; $p['seated'] = (int)$p['seated']; $p['classes'] = json_decode($p['classes'], true) ?: []; }
        unset($p);
    }
    $plan = null;
    $seatOf = [];
    $rooms = [];
    if ($planId) {
        foreach ($plans as $p) if ($p['id'] === $planId) $plan = $p;
        if (!$plan) Response::notFound('Seat plan not found for this exam');
        foreach (Database::fetchAll("SELECT student_id, room_id, seat_no FROM seat_assignments WHERE plan_id = ?", [$planId]) as $a) {
            $seatOf[(int)$a['student_id']] = ['room_id' => (int)$a['room_id'], 'seat_no' => (int)$a['seat_no']];
        }
        $roomIds = array_values(array_unique(array_column($seatOf, 'room_id')));
        if ($roomIds) {
            $rooms = Database::fetchAll("SELECT id, name, sort_order FROM exam_rooms WHERE id IN (" . implode(',', array_map('intval', $roomIds)) . ") ORDER BY sort_order, name");
            foreach ($rooms as &$rm) { $rm['id'] = (int)$rm['id']; unset($rm['sort_order']); }
            unset($rm);
        }
    }

    // students of every class with a routine, each with the papers they sit day by day
    $students = [];
    $feeHidden = 0;
    if ($classes) {
        $ph = implode(',', array_fill(0, count($classes), '?'));
        $rows = Database::fetchAll(
            "SELECT id, user_id, student_id, registration_no, name, father_name, mother_name, class, section, class_roll, student_group, gender, mobile, photo_path,
                    compulsory_subjects, selective_subjects, optional_subject
             FROM students WHERE class IN ($ph)
             ORDER BY class, " . (function_exists('catalogGroupOrderSql') ? catalogGroupOrderSql('student_group') . ', ' : '') . "CAST(class_roll AS UNSIGNED), class_roll, student_id",
            $classes
        );
        $totalAll = count($rows);
        if ($fee !== 'all' && function_exists('duesFilterRows')) [$rows] = duesFilterRows($rows, (int)$year, $exam, $fee);
        $feeHidden = $totalAll - count($rows);
        foreach ($rows as $st) {
            $days = [];
            foreach ($sessions as $i => $s) {
                $papers = $s['papers'][$st['class']] ?? [];
                if (!$papers) continue;
                $take = examAttendanceTakes($st, $papers);
                if ($take) $days[$i] = $take;
            }
            if (!$days) continue;
            $sid = (int)$st['id'];
            $students[] = [
                'id' => $sid,
                'student_id' => $st['student_id'],
                'registration_no' => $st['registration_no'],
                'name' => $st['name'],
                'class' => $st['class'],
                'class_roll' => $st['class_roll'],
                'group' => $st['student_group'],
                // Session 79: extra details the admin can choose to print (Attendance sheet › columns)
                'father_name' => $st['father_name'], 'mother_name' => $st['mother_name'], 'section' => $st['section'],
                'gender' => $st['gender'], 'mobile' => $st['mobile'], 'photo_path' => $st['photo_path'],
                'room_id' => $seatOf[$sid]['room_id'] ?? null,
                'seat_no' => $seatOf[$sid]['seat_no'] ?? null,
                'days' => (object)$days, // session index → subjects that day
            ];
        }
    }

    Response::success([
        'year' => (int)$year, 'exam_name' => $exam, 'classes' => $classes, 'sessions' => $sessions,
        'plans' => $plans, 'plan' => $plan, 'fee' => $fee, 'fee_hidden' => $feeHidden, 'rooms' => $rooms, 'students' => $students,
    ]);
});
