<?php

// GET /api/student/results?exam_name=&year=   (Session 77)
// The logged-in student's own result for one exam. Restores an endpoint the "My Results" page has
// always called but that was missing from this backend (404 locally and on live).
// Uses transcriptBuild()/transcriptMeritPositions() (routes/admin/transcript.php) so GPA, optional
// subject, absent and fail rules are identical to the official transcript.
// Only shown when ALL of the student's rows for that exam are published.
// Session 115: summary only (GPA, or failed subjects) unless the admin turned ON QR verification
// for this student + exam — then the full transcript is returned for viewing / downloading.

$router->get('/api/student/results', function () {
    $user = Auth::requireRole('student');

    $student = Database::fetch("SELECT id, user_id, student_id, class FROM students WHERE user_id = ?", [$user['id']]);
    if (!$student) {
        Response::notFound('Student profile not found');
    }

    $examName = trim((string)($_GET['exam_name'] ?? ''));
    $year = trim((string)($_GET['year'] ?? ''));
    $examId = (int)($_GET['exam_id'] ?? 0);
    if ($examId > 0) {
        // Session 44: exam picked from the "published results" list
        $row = Database::fetch("SELECT exam_name, year FROM exams WHERE id = ?", [$examId]);
        if (!$row) Response::notFound('Exam not found.');
        $examName = (string)$row['exam_name'];
        $year = (string)$row['year'];
    }
    if ($examName === '') {
        Response::validationError(['exam_name is required']);
    }

    // Exams of that name this student actually has results in (newest first); optional year filter
    $exams = Database::fetchAll(
        "SELECT e.id, e.year, e.class, e.exam_name,
                COUNT(er.id) AS total_rows, SUM(er.status = 'published') AS published_rows
         FROM exams e
         JOIN exam_results er ON er.exam_id = e.id AND er.student_id = ?
         WHERE e.exam_name = ? AND (? = '' OR e.year = ?) AND (? = 0 OR e.id = ?)
         GROUP BY e.id
         ORDER BY e.year DESC, e.id DESC",
        [$student['id'], $examName, $year, $year, $examId, $examId]
    );
    if (!$exams) {
        Response::notFound("No result found for {$examName}" . ($year ? " {$year}" : '') . '.');
    }
    $exam = $exams[0];
    if ((int)$exam['published_rows'] === 0 || (int)$exam['published_rows'] < (int)$exam['total_rows']) {
        Response::notFound("The {$examName} {$exam['year']} result has not been published yet.");
    }

    // Session 100: result + marksheet held while the admin's due rule says so
    $dues = duesStatusFor([$student], (int)$exam['year'], (string)$exam['exam_name']);
    if (duesHeld($dues[(int)$student['id']] ?? null)) {
        Response::error(duesHoldMessage($dues[(int)$student['id']]), 403);
    }

    // Whole class once (for merit position), then this student
    $all = transcriptBuild($exam);
    $merit = transcriptMeritPositions($all);
    $mine = null;
    foreach ($all as $t) {
        if ((string)$t['student_id'] === (string)$student['student_id']) { $mine = $t; break; }
    }
    if (!$mine) {
        // Student has since changed class: build just this student, ignoring class
        $one = transcriptBuild($exam, (string)$student['student_id'], '', true);
        $mine = $one[0] ?? null;
    }
    if (!$mine || empty($mine['subjects'])) {
        Response::notFound('No result found.');
    }

    $failSubjects = resultFailSubjects($mine);
    $passed = strtoupper((string)$mine['overall_grade']) !== 'F';

    // Session 115: by default a student sees only the summary — GPA when passed, the failed subject
    // names when failed. The full transcript (all marks + downloadable copy) is unlocked only when the
    // admin has turned ON online QR verification for this student + exam.
    transcriptVerifyEnsureSchema();
    $unlocked = (bool)Database::fetch(
        "SELECT 1 FROM transcript_verifications WHERE student_id = ? AND exam_id = ?",
        [$student['id'], $exam['id']]
    );

    $out = [
        'student_id' => $mine['student_id'],
        'name' => $mine['name'],
        'class' => $mine['class'],
        'group' => $mine['group'],
        'exam_name' => $exam['exam_name'],
        'year' => $exam['year'],
        'status' => $passed ? 'Passed' : 'Failed',
        'final_gpa' => $passed ? (float)$mine['overall_gpa'] : null,
        'grade' => $passed ? $mine['overall_grade'] : 'F',
        'fail_subjects' => $passed ? [] : $failSubjects,
        'transcript_available' => $unlocked,
    ];

    if ($unlocked) {
        $t = $mine;
        $t['position'] = $merit[(string)$mine['student_id']]['position'] ?? null;
        $t['total_marks'] = $merit[(string)$mine['student_id']]['total_marks'] ?? transcriptTotalMarks($mine);
        $t['position_out_of'] = $merit[(string)$mine['student_id']]['out_of'] ?? count($merit);
        $t['exam_id'] = (int)$exam['id'];
        $t['verify_token'] = transcriptVerifyToken((string)$mine['student_id'], (int)$exam['id']);
        if (function_exists('verifyCodeFor')) $t['verify_code'] = verifyCodeFor('transcript', ['s' => (string)$mine['student_id'], 'e' => (int)$exam['id']]);
        $t['verify_enabled'] = true;
        $out['transcript'] = $t;
    }

    Response::success($out);
});

// GET /api/student/results/published   (Session 44)
// The exams whose result is fully published for this student (newest first), so the My Results page
// can list them instead of making the student guess an exam name.
$router->get('/api/student/results/published', function () {
    $user = Auth::requireRole('student');
    $student = Database::fetch("SELECT id FROM students WHERE user_id = ?", [$user['id']]);
    if (!$student) {
        Response::notFound('Student profile not found');
    }
    $rows = Database::fetchAll(
        "SELECT e.id, e.exam_name, e.year, e.class
         FROM exams e
         JOIN exam_results er ON er.exam_id = e.id AND er.student_id = ?
         GROUP BY e.id
         HAVING COUNT(er.id) > 0 AND SUM(er.status = 'published') = COUNT(er.id)
         ORDER BY e.year DESC, e.id DESC",
        [$student['id']]
    );
    Response::success(array_map(fn($r) => [
        'exam_id' => (int)$r['id'],
        'exam_name' => $r['exam_name'],
        'year' => $r['year'],
        'class' => $r['class'],
    ], $rows));
});


// GET /api/student/exam-routines   (Session 49)
// Exam routines of the student's class (this year onward, newest first). Each subject carries its
// label from Exam Paper Selection ("107 English-1", "101 Bangla-1", "253_254 Accounting") and
// `mine` = the student takes it (compulsory / selective / optional; a paper counts for its subject).
$router->get('/api/student/exam-routines', function () {
    $user = Auth::requireRole('student');
    $student = Database::fetch(
        "SELECT id, class, compulsory_subjects, selective_subjects, optional_subject FROM students WHERE user_id = ?",
        [$user['id']]
    );
    if (!$student) {
        Response::notFound('Student profile not found');
    }
    if (!Database::fetch("SHOW TABLES LIKE 'exam_routines'")) {
        Response::success([]);
    }

    $canon = fn($n) => mb_strtolower(trim(function_exists('subjectCanonicalName') ? subjectCanonicalName((string)$n) : (string)$n));
    $list = function ($v): array {
        $a = json_decode((string)$v, true);
        if (!is_array($a)) $a = $v ? explode(',', (string)$v) : [];
        return array_values(array_filter(array_map(fn($x) => trim((string)$x), $a), fn($x) => $x !== '' && stripos($x, 'n/a') !== 0));
    };
    $compulsory = $list($student['compulsory_subjects']);
    if (!$compulsory) $compulsory = ['Bangla', 'English', 'Information and Communications Technology'];
    $mine = [];
    foreach (array_merge($compulsory, $list($student['selective_subjects'])) as $s) $mine[$canon($s)] = 'main';
    $opt = trim((string)$student['optional_subject']);
    if ($opt !== '' && stripos($opt, 'n/a') !== 0) $mine[$canon($opt)] = 'optional';

    // subjects + papers: names, codes, paper → subject
    $subjects = Database::fetchAll("SELECT id, name, code FROM subjects");
    $subjectName = array_column($subjects, 'name', 'id');
    $papers = Database::fetchAll("SELECT id, parent_id, name, code FROM subject_papers ORDER BY id");
    $paperParent = []; $paperCodeByName = []; $codesBySubject = [];
    foreach ($papers as $p) {
        $paperParent[$p['name']] = $subjectName[$p['parent_id']] ?? $p['name'];
        $paperCodeByName[$p['name']] = (string)$p['code'];
        if ($p['code'] !== null && $p['code'] !== '') $codesBySubject[$p['parent_id']][] = $p['code'];
    }
    $codedSubject = [];
    foreach ($subjects as $s) {
        $codes = isset($codesBySubject[$s['id']]) ? implode('_', $codesBySubject[$s['id']]) : (string)$s['code'];
        $codedSubject[$s['name']] = ($codes !== '' ? "$codes " : '') . $s['name'];
    }

    $rows = Database::fetchAll(
        "SELECT year, exam_name, exam_date, exam_time, subjects FROM exam_routines
         WHERE class = ? AND year >= ? ORDER BY year DESC, exam_name, exam_date, exam_time",
        [$student['class'], (int)date('Y')]
    );
    $exams = [];
    foreach ($rows as $r) {
        $k = $r['year'] . '|' . $r['exam_name'];
        if (!isset($exams[$k])) {
            // labels from this exam's paper selection: a subject examined on ONE paper shows that paper
            $single = [];
            $exam = Database::fetch("SELECT id FROM exams WHERE year = ? AND class = ? AND exam_name = ?", [$r['year'], $student['class'], $r['exam_name']]);
            if ($exam) {
                foreach (Database::fetchAll(
                    "SELECT esc.subject_id, sp.name, sp.code FROM exam_subject_config esc
                     JOIN subject_papers sp ON sp.id = esc.selected_paper_id
                     WHERE esc.exam_id = ? AND esc.paper_selection = 'single'", [$exam['id']]) as $c) {
                    $single[$subjectName[$c['subject_id']] ?? ''] = trim(($c['code'] ? $c['code'] . ' ' : '') . $c['name']);
                }
            }
            $exams[$k] = ['year' => (string)$r['year'], 'exam_name' => $r['exam_name'], 'single' => $single, 'entries' => []];
        }
        $subs = [];
        foreach ((json_decode((string)$r['subjects'], true) ?: []) as $name) {
            $name = (string)$name;
            $isPaper = isset($paperParent[$name]);
            $parent = $isPaper ? $paperParent[$name] : $name;
            $label = $isPaper
                ? trim(($paperCodeByName[$name] !== '' ? $paperCodeByName[$name] . ' ' : '') . $name)
                : ($exams[$k]['single'][$name] ?? ($codedSubject[$name] ?? $name));
            $type = $mine[$canon($parent)] ?? null;
            $subs[] = ['name' => $name, 'label' => $label, 'mine' => $type !== null, 'optional' => $type === 'optional'];
        }
        $exams[$k]['entries'][] = [
            'exam_date' => $r['exam_date'],
            'exam_time' => $r['exam_time'],
            'subjects' => $subs,
        ];
    }

    $out = [];
    foreach ($exams as $e) {
        unset($e['single']);
        $dates = array_column($e['entries'], 'exam_date');
        $e['first_date'] = $dates ? min($dates) : null;
        $e['last_date'] = $dates ? max($dates) : null;
        $out[] = $e;
    }
    // upcoming / running exams first (by first date), then finished ones (latest first)
    $today = date('Y-m-d');
    usort($out, function ($a, $b) use ($today) {
        $aDone = $a['last_date'] < $today; $bDone = $b['last_date'] < $today;
        if ($aDone !== $bDone) return $aDone ? 1 : -1;
        return $aDone ? strcmp($b['last_date'], $a['last_date']) : strcmp($a['first_date'], $b['first_date']);
    });
    Response::success($out);
});
