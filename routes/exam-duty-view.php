<?php

// Read-only views of the hall-duty schedule (Session 76). Needs the helpers in routes/admin/exam-duty.php.
//
//   GET /api/teacher/my-duties                    the signed-in teacher's own duties (FINALIZED schedules only —
//                                                 a draft can still change on Regenerate)
//   GET /api/exam-controller/duty-schedule?plan=  Admin + Exam Controller: full schedule of a seat plan (draft or
//                                                 finalized) with each teacher's mobile + user id for calling

/** Subjects/classes per session key "date|time" of a plan (cached per request). */
if (!function_exists('dutyViewSessions')) {
function dutyViewSessions(array $plan): array
{
    static $cache = [];
    if (!isset($cache[$plan['id']])) {
        $cache[$plan['id']] = [];
        foreach (dutySessions($plan) as $s) $cache[$plan['id']][$s['key']] = $s;
    }
    return $cache[$plan['id']];
}}

$router->get('/api/teacher/my-duties', function () {
    $user = Auth::requireAuth();
    dutyEnsureSchema();
    $teacher = Database::fetch("SELECT id, name FROM teachers WHERE user_id = ?", [(int)$user['id']]);
    if (!$teacher) Response::success(['teacher' => null, 'exams' => []]);
    $tid = (int)$teacher['id'];

    $rows = Database::fetchAll(
        "SELECT d.plan_id, d.exam_date, d.exam_time, d.room_id, r.name AS room
         FROM exam_duties d
         JOIN duty_config c ON c.plan_id = d.plan_id AND c.finalized = 1
         JOIN exam_rooms r ON r.id = d.room_id
         WHERE d.teacher_id = ?
         ORDER BY d.exam_date, d.exam_time", [$tid]);

    $exams = [];
    foreach ($rows as $d) {
        $pid = (int)$d['plan_id'];
        if (!isset($exams[$pid])) {
            $plan = dutyLoadPlan($pid);
            $exams[$pid] = ['plan_id' => $pid, 'name' => $plan['name'], 'year' => $plan['year'], 'exam_name' => $plan['exam_name'],
                            'reporting_minutes' => $plan['config']['reporting_minutes'], 'duties' => [], '_plan' => $plan];
        }
        $s = dutyViewSessions($exams[$pid]['_plan'])[$d['exam_date'] . '|' . $d['exam_time']] ?? null;
        // Teachers must NOT see their co-invigilators (user's rule) — only their own duty is returned.
        $exams[$pid]['duties'][] = [
            'exam_date' => $d['exam_date'], 'exam_time' => $d['exam_time'], 'room' => $d['room'],
            'subjects' => $s['subjects'] ?? [], 'classes' => $s['classes'] ?? [],
        ];
    }
    foreach ($exams as &$e) unset($e['_plan']);
    unset($e);
    Response::success(['teacher' => ['id' => $tid, 'name' => trim($teacher['name'])], 'exams' => array_values($exams)]);
});

$router->get('/api/exam-controller/duty-schedule', function () {
    Auth::requireAnyRole(['admin', 'exam_controller']);
    dutyEnsureSchema();
    $plans = Database::fetchAll(
        "SELECT p.id, p.name, p.year, p.exam_name, COALESCE(c.finalized, 0) AS finalized,
                (SELECT COUNT(*) FROM exam_duties d WHERE d.plan_id = p.id) AS duties,
                EXISTS(SELECT 1 FROM exams e WHERE e.year = p.year AND e.exam_name = p.exam_name AND e.status = 'running') AS running
         FROM seat_plans p LEFT JOIN duty_config c ON c.plan_id = p.id ORDER BY p.id DESC");
    foreach ($plans as &$p) { foreach (['id', 'finalized', 'duties', 'running'] as $k) $p[$k] = (int)$p[$k]; }
    unset($p);

    $planId = (int)($_GET['plan'] ?? 0);
    if (!$planId) {
        // default: a running exam that has duties, else the newest plan with duties
        foreach ($plans as $p) if ($p['running'] && $p['duties']) { $planId = $p['id']; break; }
        if (!$planId) foreach ($plans as $p) if ($p['duties']) { $planId = $p['id']; break; }
    }
    if (!$planId) Response::success(['plans' => $plans, 'plan' => null, 'sessions' => [], 'duties' => []]);

    $plan = dutyLoadPlan($planId);
    $sessions = array_map(fn($s) => [
        'key' => $s['key'], 'exam_date' => $s['exam_date'], 'exam_time' => $s['exam_time'],
        'classes' => $s['classes'], 'subjects' => $s['subjects'],
        'rooms' => array_map(fn($r) => ['room_id' => $r['room_id'], 'name' => $r['name'], 'need' => $r['need']], $s['rooms']),
    ], dutySessions($plan));
    $duties = Database::fetchAll(
        "SELECT d.id, d.exam_date, d.exam_time, d.room_id, r.name AS room, d.teacher_id,
                t.name, t.designation, t.subject, t.gender, t.mobile, t.user_id
         FROM exam_duties d JOIN exam_rooms r ON r.id = d.room_id JOIN teachers t ON t.id = d.teacher_id
         WHERE d.plan_id = ? ORDER BY d.exam_date, d.exam_time, r.sort_order, r.name, t.name", [$planId]);
    foreach ($duties as &$d) {
        foreach (['id', 'room_id', 'teacher_id'] as $k) $d[$k] = (int)$d[$k];
        $d['user_id'] = $d['user_id'] === null ? null : (int)$d['user_id'];
        $d['name'] = trim($d['name']);
    }
    unset($d);
    Response::success([
        'plans' => $plans,
        'plan' => ['id' => $plan['id'], 'name' => $plan['name'], 'year' => $plan['year'], 'exam_name' => $plan['exam_name'],
                   'classes' => $plan['classes'], 'finalized' => $plan['config']['finalized']],
        'sessions' => $sessions,
        'duties' => $duties,
    ]);
});
