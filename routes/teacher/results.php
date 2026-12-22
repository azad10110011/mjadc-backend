<?php

function teacherResultNormSubject(string $name): string
{
    $n = trim($name);
    $n = preg_replace('/^(compulsory|selective|optional)\s*:\s*/i', '', $n);
    $n = preg_replace('/\s*\([^)]*\)\s*$/', '', $n);
    $n = preg_replace('/\s*-(?:1st|2nd|1|2|first|second)\s*(?:paper)?\b/i', '', $n);
    $n = preg_replace('/\s+(?:1st|2nd|first|second)\s*(?:paper)?\b/i', '', $n);
    $n = preg_replace('/\s+paper\b/i', '', $n);
    $n = preg_replace('/\s+/', ' ', $n);
    return mb_strtolower(trim($n));
}

function teacherResultCanonicalize(string $name): string
{
    $norm = teacherResultNormSubject($name);
    $aliases = [
        'bangla' => 'bangla',
        'bengali' => 'bangla',
        'english' => 'english',
        'ict' => 'ict',
        'information and communication technology' => 'ict',
        'information & communication technology' => 'ict',
        'information and communications technology' => 'ict', // official name (Session 124)
        'information & communications technology' => 'ict',
        'physics' => 'physics',
        'chemistry' => 'chemistry',
        'biology' => 'biology',
        'higher math' => 'higher mathematics',
        'higher mathematics' => 'higher mathematics',
    ];
    return $aliases[$norm] ?? $norm;
}

function teacherResultSameSubject(?string $a, ?string $b): bool
{
    if (!$a || !$b) {
        return false;
    }
    return teacherResultCanonicalize($a) === teacherResultCanonicalize($b);
}

function teacherResultSelectionKey(int $subjectId, $paperId): string
{
    return $paperId ? ('paper-' . (int)$paperId) : ('subject-' . $subjectId);
}

function teacherResultPartsCandidates(string $subjectName, ?string $paperName): array
{
    $candidates = [];
    if ($paperName) {
        $candidates[] = $paperName;
        $candidates[] = $subjectName . '-' . trim(str_ireplace('paper', '', $paperName));
    }
    $candidates[] = $subjectName;
    if (teacherResultSameSubject($subjectName, 'ICT')) {
        $candidates[] = 'Information and Communications Technology'; // official name (Session 124), older spellings below
        $candidates[] = 'ICT';
        $candidates[] = 'Information and Communication Technology';
    }

    return array_values(array_unique(array_filter($candidates, function ($c) {
        return $c !== null && trim((string)$c) !== '';
    })));
}

/**
 * Returns the subjects/papers an admin configured for the exam
 * (Exam Management -> Exam Paper Selection -> exam_subject_config).
 *
 * Config values are keyed by exam_id. A year/class/exam_name triple is resolved to the
 * exam row first; if that row does not exist yet (nothing uploaded for the exam), the
 * config is resolved by matching year/class/exam_name instead. Never returns every
 * subject in the college - an unconfigured exam returns an empty list.
 */
function teacherResultGetConfiguredItems(int $year, string $class, string $examName): array
{
    $exam = Database::fetch(
        "SELECT id FROM exams WHERE year = ? AND class = ? AND exam_name = ?",
        [$year, $class, $examName]
    );

    $configs = [];
    if ($exam) {
        $configs = Database::fetchAll(
            "SELECT esc.id as config_id, esc.subject_id, esc.paper_selection, esc.selected_paper_id,
                    s.name as subject_name, s.code as subject_code,
                    p.name as paper_name, p.code as paper_code
             FROM exam_subject_config esc
             JOIN subjects s ON esc.subject_id = s.id
             LEFT JOIN subject_papers p ON esc.selected_paper_id = p.id
             WHERE esc.exam_id = ?
             ORDER BY s.id ASC, p.id ASC, esc.id ASC",
            [$exam['id']]
        );
    }

    if (empty($configs)) {
        $configs = Database::fetchAll(
            "SELECT esc.id as config_id, esc.subject_id, esc.paper_selection, esc.selected_paper_id,
                    s.name as subject_name, s.code as subject_code,
                    p.name as paper_name, p.code as paper_code
             FROM exam_subject_config esc
             JOIN exams e ON e.id = esc.exam_id
             JOIN subjects s ON esc.subject_id = s.id
             LEFT JOIN subject_papers p ON esc.selected_paper_id = p.id
             WHERE e.year = ? AND e.class = ? AND e.exam_name = ?
             ORDER BY s.id ASC, p.id ASC, esc.id ASC",
            [$year, $class, $examName]
        );
    }

    $items = [];
    // Session 124: a subject with no paper or only ONE paper is listed by its MAIN name, with the subject's
    // code (or that paper's code). The stored result key (subject - paper) is unchanged.
    $paperCount = function (int $sid): int {
        static $cache = [];
        if (!isset($cache[$sid])) $cache[$sid] = (int)(Database::fetch("SELECT COUNT(*) AS n FROM subject_papers WHERE parent_id = ?", [$sid])['n'] ?? 0);
        return $cache[$sid];
    };
    // code of a subject's only paper (used when the subject itself has no code, e.g. ICT → 275)
    $onlyPaperCode = function (int $sid): ?string {
        $p = Database::fetchAll("SELECT code FROM subject_papers WHERE parent_id = ? LIMIT 2", [$sid]);
        return count($p) === 1 ? ($p[0]['code'] ?: null) : null;
    };
    $mainLabel = function (array $c, ?string $paperCode) {
        $code = ($c['subject_code'] ?? '') ?: ($paperCode ?? '');
        return trim(($code ? $code . ' ' : '') . (function_exists('subjectCanonicalName') ? subjectCanonicalName((string)$c['subject_name']) : $c['subject_name']));
    };
    foreach ($configs as $c) {
        $subjectId = (int)$c['subject_id'];
        $subjectName = (string)$c['subject_name'];
        $singlePaper = $paperCount($subjectId) <= 1;
        $hasSelectedPaper = !empty($c['selected_paper_id']) && !empty($c['paper_name']);

        if ($hasSelectedPaper) {
            $items[] = [
                'key' => teacherResultSelectionKey($subjectId, $c['selected_paper_id']),
                'label' => $singlePaper ? $mainLabel($c, $c['paper_code']) : trim(($c['paper_code'] ? $c['paper_code'] . ' ' : '') . $c['paper_name']),
                'subject_id' => $subjectId,
                'subject_name' => $subjectName,
                'paper_id' => (int)$c['selected_paper_id'],
                'paper_name' => $c['paper_name'],
                'code' => $c['paper_code'] ?: $c['subject_code'],
            ];
            continue;
        }

        if ($c['paper_selection'] === 'all') {
            // Every paper of the subject counts for this exam
            $papers = Database::fetchAll(
                "SELECT id, name, code FROM subject_papers WHERE parent_id = ? ORDER BY id ASC",
                [$subjectId]
            );
            foreach ($papers as $p) {
                $items[] = [
                    'key' => teacherResultSelectionKey($subjectId, $p['id']),
                    'label' => count($papers) <= 1 ? $mainLabel($c, $p['code']) : trim(($p['code'] ? $p['code'] . ' ' : '') . $p['name']),
                    'subject_id' => $subjectId,
                    'subject_name' => $subjectName,
                    'paper_id' => (int)$p['id'],
                    'paper_name' => $p['name'],
                    'code' => $p['code'] ?: $c['subject_code'],
                ];
            }
            if (empty($papers)) {
                $items[] = [
                    'key' => teacherResultSelectionKey($subjectId, null),
                    'label' => $mainLabel($c, $onlyPaperCode($subjectId)),
                    'subject_id' => $subjectId,
                    'subject_name' => $subjectName,
                    'paper_id' => null,
                    'paper_name' => null,
                    'code' => $c['subject_code'] ?: $onlyPaperCode($subjectId),
                ];
            }
            continue;
        }

        // Single selection without a paper row: whole subject (e.g. ICT)
        $items[] = [
            'key' => teacherResultSelectionKey($subjectId, null),
            'label' => $mainLabel($c, $onlyPaperCode($subjectId)),
            'subject_id' => $subjectId,
            'subject_name' => $subjectName,
            'paper_id' => null,
            'paper_name' => null,
            'code' => $c['subject_code'] ?: $onlyPaperCode($subjectId),
        ];
    }

    return $items;
}

/**
 * Students of the class (or one group) ordered Science -> Business Studies -> Humanities,
 * then class roll, then student id.
 */
function teacherResultFetchClassStudents(string $class, string $group = ''): array
{
    $groupCase = "CASE
        WHEN LOWER(TRIM(COALESCE(student_group, ''))) LIKE '%science%' THEN 1
        WHEN LOWER(TRIM(COALESCE(student_group, ''))) LIKE '%business%' THEN 2
        WHEN LOWER(TRIM(COALESCE(student_group, ''))) LIKE '%humanities%' THEN 3
        ELSE 4
    END";

    $sql = "SELECT id, user_id, student_id, name, class_roll, class, section, student_group,
                   compulsory_subjects, selective_subjects, optional_subject
            FROM students
            WHERE class = ?";
    $params = [$class];
    if ($group !== '') {
        $sql .= " AND student_group = ?";
        $params[] = $group;
    }
    $sql .= " ORDER BY {$groupCase} ASC, CAST(class_roll AS UNSIGNED) ASC, class_roll ASC, student_id ASC";

    return Database::fetchAll($sql, $params);
}

/**
 * Keeps only students who actually take the subject/paper.
 *
 * - Compulsory subjects (Bangla, English, ICT, ...) are taken by every student of the class.
 * - Selective / optional subjects only by students who listed them (paper name or parent subject).
 * - Students without any subject selection are only included when an existing result row
 *   already exists for that subject (never load a whole class into an unrelated subject).
 */
function teacherResultTakesSubject(array $st, string $subjectName, ?string $paperName, bool $hasExistingResult = false): bool
{
    $compulsoryList = ['Bangla', 'English', 'Information and Communications Technology', 'ICT', 'Information and Communication Technology'];
    foreach ($compulsoryList as $comp) {
        if (teacherResultSameSubject($subjectName, $comp)) {
            return true;
        }
    }

    $names = [$subjectName];
    if ($paperName) {
        $names[] = $paperName;
    }

    $lists = [];
    if (!empty($st['compulsory_subjects'])) {
        $decoded = json_decode($st['compulsory_subjects'], true);
        if (is_array($decoded)) {
            $lists[] = $decoded;
        }
    }
    if (!empty($st['selective_subjects'])) {
        $decoded = json_decode($st['selective_subjects'], true);
        if (is_array($decoded)) {
            $lists[] = $decoded;
        }
    }
    foreach ($lists as $list) {
        foreach ($list as $enrolled) {
            foreach ($names as $name) {
                if (teacherResultSameSubject($name, $enrolled)) {
                    return true;
                }
            }
        }
    }

    if (!empty($st['optional_subject'])) {
        foreach ($names as $name) {
            if (teacherResultSameSubject($name, $st['optional_subject'])) {
                return true;
            }
        }
    }

    $hasSelection = !empty($st['compulsory_subjects']) || !empty($st['selective_subjects']) || !empty($st['optional_subject']);

    return !$hasSelection && $hasExistingResult;
}

/**
 * Subjects (public names) the logged-in teacher was assigned for result management
 * (Admin -> Users -> "Assign Result Management Subjects (Exam Marks)" -> teacher_subjects.type='result').
 * Returns null when the viewer is not a plain teacher (exam_controller sees every subject).
 */
function teacherResultAssignedSubjects(array $user, bool $actingAsExamController = false): ?array
{
    // A user working inside the Exam Controller panel (asserted by the caller) who really holds the
    // exam_controller role is unrestricted — an EC manages every subject, even if they also teach.
    if ($actingAsExamController && in_array('exam_controller', $user['roles'] ?? [], true)) {
        return null;
    }
    // Admin (Admin › Upload Result, Session 34) manages every subject too, even if the admin also teaches.
    if ($actingAsExamController && function_exists('resultIsAdmin') && resultIsAdmin($user)) {
        return null;
    }
    // Only viewers WITHOUT the teacher role (e.g. a pure exam_controller) are unrestricted;
    // anyone who teaches is limited to the subjects assigned to them.
    if (!in_array('teacher', $user['roles'] ?? [], true)) {
        return null;
    }
    $teacher = Database::fetch("SELECT id FROM teachers WHERE user_id = ?", [$user['id']]);
    if (!$teacher) {
        return [];
    }
    $rows = Database::fetchAll(
        "SELECT subject FROM teacher_subjects WHERE teacher_id = ? AND type = 'result' ORDER BY subject",
        [$teacher['id']]
    );
    return array_column($rows, 'subject');
}

// GET /api/teacher/results/exam-subjects - Returns only subjects configured for the selected exam
$router->get('/api/teacher/results/exam-subjects', function () {
    // admin is included so the Result Images page can list every subject for admin/EC uploads.
    // teacherResultAssignedSubjects() returns null (unrestricted) for a non-teacher, so admin sees all.
    $user = Auth::requireAnyRole(['teacher', 'exam_controller', 'admin']);

    $year = (int)($_GET['year'] ?? 0);
    $class = trim($_GET['class'] ?? '');
    $examName = trim($_GET['exam_name'] ?? '');

    if (!$year || !$class || !$examName) {
        Response::error('year, class, and exam_name are required', 400);
    }

    $items = teacherResultGetConfiguredItems($year, $class, $examName);

    // Plain teachers only see exam-configured subjects they were assigned for result management
    $assigned = teacherResultAssignedSubjects($user, ($_GET['as_ec'] ?? '') === '1');
    if ($assigned !== null) {
        $items = array_values(array_filter($items, function ($item) use ($assigned) {
            foreach ($assigned as $a) {
                if (teacherResultSameSubject($item['subject_name'], $a) || teacherResultSameSubject((string)($item['paper_name'] ?? ''), $a)) {
                    return true;
                }
            }
            return false;
        }));
    }

    Response::success(['subjects' => $items]);
});

// GET /api/teacher/results/subjects - Kept for backwards compatibility
$router->get('/api/teacher/results/subjects', function () {
    $user = Auth::requireAnyRole(['teacher', 'exam_controller']);
    $subjects = Database::fetchAll("SELECT DISTINCT subject FROM teacher_subjects WHERE teacher_id = ? ORDER BY subject", [$user['id']]);
    Response::success(array_column($subjects, 'subject'));
});

// GET /api/teacher/results/load-students - Loads enrolled students for the selected subject
$router->get('/api/teacher/results/load-students', function () {
    $user = Auth::requireAnyRole(['teacher', 'exam_controller', 'admin']);

    $year = (int)($_GET['year'] ?? 0);
    $class = trim($_GET['class'] ?? '');
    $examName = trim($_GET['exam_name'] ?? '');
    $subject = trim($_GET['subject'] ?? '');
    $subjectId = isset($_GET['subject_id']) && $_GET['subject_id'] !== '' ? (int)$_GET['subject_id'] : 0;
    $paperName = trim($_GET['paper_name'] ?? '');
    $group = trim($_GET['group'] ?? '');

    if (!$year || !$class || !$examName || (!$subject && !$subjectId)) {
        Response::error('Year, class, exam_name, and subject are required', 400);
    }

    $configuredItems = teacherResultGetConfiguredItems($year, $class, $examName);

    // Teachers may only load students for subjects assigned to them for result management
    $assigned = teacherResultAssignedSubjects($user, ($_GET['as_ec'] ?? '') === '1');
    if ($assigned !== null) {
        $configuredItems = array_values(array_filter($configuredItems, function ($item) use ($assigned) {
            foreach ($assigned as $a) {
                if (teacherResultSameSubject($item['subject_name'], $a) || teacherResultSameSubject((string)($item['paper_name'] ?? ''), $a)) {
                    return true;
                }
            }
            return false;
        }));
    }

    $matchedItem = null;

    if ($subjectId > 0) {
        foreach ($configuredItems as $item) {
            if ($item['subject_id'] !== $subjectId) {
                continue;
            }
            if ($paperName === '') {
                $matchedItem = $item;
                break;
            }
            if ($item['paper_name'] && strcasecmp($item['paper_name'], $paperName) === 0) {
                $matchedItem = $item;
                break;
            }
        }
    }

    if (!$matchedItem && $subject !== '') {
        foreach ($configuredItems as $item) {
            if (teacherResultSameSubject($item['subject_name'], $subject)) {
                $matchedItem = $item;
                break;
            }
        }
    }

    // Restricted teachers may never fall back to a subject outside their assignment list
    if (!$matchedItem && $assigned !== null) {
        Response::error('This subject is not assigned to you for result management', 403);
    }

    $subjectToMatch = $matchedItem ? $matchedItem['subject_name'] : $subject;
    $subjectIdToMatch = $matchedItem ? (int)$matchedItem['subject_id'] : $subjectId;
    $paperToMatch = $matchedItem ? $matchedItem['paper_name'] : ($paperName !== '' ? $paperName : null);

    // Results are stored under the configured subject + paper key so each paper keeps its own marks
    $subjectKey = $subjectToMatch;
    if ($paperToMatch) {
        $subjectKey = $subjectToMatch . ' - ' . $paperToMatch;
    }

    // Part configuration: paper first, then subject, then ICT fallback
    $partConfigs = [];
    foreach (teacherResultPartsCandidates($subjectToMatch, $paperToMatch) as $candidate) {
        if (teacherResultSameSubject($candidate, 'ICT')) {
            $rows = Database::fetchAll(
                "SELECT part_name, full_mark, pass_mark
                 FROM subject_parts
                 WHERE subject IN ('ICT', 'Information and Communication Technology', 'Information and Communications Technology')
                 ORDER BY sort_order ASC, id ASC"
            );
        } else {
            $rows = Database::fetchAll(
                "SELECT part_name, full_mark, pass_mark
                 FROM subject_parts
                 WHERE subject = ?
                 ORDER BY sort_order ASC, id ASC",
                [$candidate]
            );
        }
        if (!empty($rows)) {
            $partConfigs = $rows;
            break;
        }
    }

    // subject_parts may hold both 'ICT' and 'Information and Communication Technology' rows
    $seenParts = [];
    $partConfigs = array_values(array_filter(array_map(function ($p) use (&$seenParts) {
        $name = (string)$p['part_name'];
        $dedupeKey = strtolower($name);
        if (isset($seenParts[$dedupeKey])) {
            return null;
        }
        $seenParts[$dedupeKey] = true;
        return [
            'part_name' => $name,
            'full_mark' => (float)$p['full_mark'],
            'pass_mark' => (float)$p['pass_mark'],
        ];
    }, $partConfigs)));

    // Find exam_id
    $exam = Database::fetch(
        "SELECT id FROM exams WHERE year = ? AND class = ? AND exam_name = ?",
        [$year, $class, $examName]
    );
    $examId = $exam ? $exam['id'] : null;

    // Existing marks for this subject/paper
    $existingMarks = [];
    if ($examId) {
        $subjectKeys = [(string)$subjectToMatch];
        if ($subjectKey !== $subjectToMatch) {
            $subjectKeys[] = $subjectKey;
        }
        $placeholders = implode(', ', array_fill(0, count($subjectKeys), '?'));
        // NOTE: exam_results has no is_absent column; absence is stored in absent_in (JSON).
        $marksData = Database::fetchAll(
            "SELECT id, student_id, cq, mcq, practical, total, grade, gpa, parts_data, absent_in, status
             FROM exam_results
             WHERE exam_id = ? AND subject IN ({$placeholders})
             ORDER BY (subject = ?) ASC, id ASC",
            // Session 36: a student may have an old row under the plain subject ("Bangla") AND the real
            // paper row ("Bangla - Bangla-2"). The last row wins below, so the paper row (where saves go)
            // must come last — otherwise the reload showed the old row: 0 and no Absent tick.
            array_merge([$examId], $subjectKeys, [$subjectKey])
        );
        foreach ($marksData as $m) {
            $existingMarks[$m['student_id']] = $m;
        }
    }

    // Session 132: students the admin marked absent for this exam + subject (teacher cannot enter their marks).
    $adminAbsentIds = ($examId && function_exists('examAbsentIdsFor')) ? examAbsentIdsFor((int)$examId, (string)$subjectToMatch) : [];
    // Session 140: admin toggle — hide absent students entirely, or show them locked (default).
    // Session 78: the rule can differ per exam (year + exam [+ class]); else the default for all exams.
    $absentHidden = function_exists('examAbsentVisibility') ? (examAbsentVisibility((int)$year, (string)$class, (string)$examName) === 'hide') : false;

    // Class students ordered Science -> Business -> Humanities -> roll
    $allStudents = teacherResultFetchClassStudents($class, $group);
    // Session 100: admin rule — which students subject teachers / exam controller may enter marks for
    // (the admin's own entry is never limited by it — Session 34)
    $markRule = resultIsAdmin($user) ? 'all' : duesMarkRule((int)$year, (string)$examName, (string)$class); // Session 81: per exam, else default
    // Session 63f: plus the admin's per-student Allowed / Not allowed choice (never limits the admin)
    [$allStudents, , $hiddenDue] = resultIsAdmin($user) ? [$allStudents, [], 0] : duesMarkFilterRows($allStudents, (int)$year, (string)$examName, $markRule);

    $result = [];
    foreach ($allStudents as $s) {
        $existing = $existingMarks[$s['id']] ?? null;

        if (!teacherResultTakesSubject($s, $subjectToMatch, $paperToMatch, $existing !== null)) {
            continue;
        }

        // Session 140: when the admin chose to HIDE absent students, drop them from the list entirely.
        if ($absentHidden && isset($adminAbsentIds[(int)$s['id']])) {
            continue;
        }

        $partsData = [];
        $absentIn = [];

        if ($existing && !empty($existing['parts_data'])) {
            $decoded = json_decode($existing['parts_data'], true);
            if (is_array($decoded)) {
                $partsData = $decoded;
            }
        }
        if ($existing && !empty($existing['absent_in'])) {
            $decoded = json_decode($existing['absent_in'], true);
            if (is_array($decoded)) {
                $absentIn = $decoded;
            }
        }
        // Session 36: saved names may differ in case/spacing from the configured parts — align them so
        // the grid's exact-name match shows the absent tick (the transcript already matched loosely).
        $partsData = resultAlignPartNames($partsData, $partConfigs);
        $absentIn = resultAlignPartNames($absentIn, $partConfigs);
        $isAbsent = $existing ?(count($absentIn) > 0 && count($absentIn) >= count($partConfigs)) : false;

        $result[] = [
            'id' => $s['id'],
            'student_id' => $s['student_id'],
            'name' => $s['name'],
            'class_roll' => $s['class_roll'],
            'section' => $s['section'],
            'student_group' => $s['student_group'],
            'subject_id' => $subjectIdToMatch,
            'paper_name' => $paperToMatch,
            'subject_key' => $subjectKey,
            // Session 138: the row id + stage so the teacher UI can show status and lock submitted rows.
            'result_id' => $existing ? (int)$existing['id'] : null,
            'status' => $existing ? (string)$existing['status'] : null,
            'cq' => $existing ? $existing['cq'] : 0,
            'mcq' => $existing ? $existing['mcq'] : 0,
            'practical' => $existing ? $existing['practical'] : 0,
            'total' => $existing ? $existing['total'] : 0,
            'grade' => $existing ? $existing['grade'] : '',
            'gpa' => $existing ? $existing['gpa'] : 0,
            'is_absent' => (bool)$isAbsent,
            'admin_absent' => isset($adminAbsentIds[(int)$s['id']]),
            // Session 36: may THIS user change this row? (upload silently skips rows they can't —
            // e.g. an Exam Controller on an approved row) so the page can show it locked.
            'can_edit' => !isset($adminAbsentIds[(int)$s['id']]) && (!$existing || resultCanEditMarks($user, (string)$existing['status'])),
            'parts_data' => $partsData,
            'absent_in' => $absentIn,
        ];
    }

    Response::success([
        'students' => $result,
        'mark_entry_rule' => $markRule,
        'exam_finished' => !resultIsAdmin($user) && examIsFinished((int)$year, (string)$class, (string)$examName), // Session 64
        'mark_entry_rule_label' => DUES_FILTERS[$markRule] ?? $markRule,
        'hidden_due' => $hiddenDue,
        'part_configs' => $partConfigs,
        'subject_key' => $subjectKey,
        'subject_name' => $subjectToMatch,
        'paper_name' => $paperToMatch,
        'subject_id' => $subjectIdToMatch,
    ]);
});

// POST /api/teacher/results/upload - Upload and save results for exam-configured subject
$router->post('/api/teacher/results/upload', function () {
    $user = Auth::requireAnyRole(['teacher', 'exam_controller', 'admin']);

    $data = json_decode(file_get_contents('php://input'), true);
    $year = $data['year'] ?? '';
    $class = $data['class'] ?? '';
    $examName = $data['exam_name'] ?? '';
    $subject = $data['subject'] ?? '';
    $subjectId = isset($data['subject_id']) ? (int)$data['subject_id'] : 0;
    $paperName = trim((string)($data['paper_name'] ?? ''));
    $status = ($data['status'] ?? '') === 'draft' ? 'draft' : null;
    $marks = $data['marks'] ?? [];

    if (!$year || !$class || !$examName || (!$subject && !$subjectId) || empty($marks)) {
        Response::error('All fields and marks are required', 400);
    }
    // Session 64: a finished exam takes marks from the admin only
    examFinishedGuard($user, examIsFinished((int)$year, (string)$class, (string)$examName), "$examName $year ($class)", 'enter or change its marks');

    // Verify subject is configured for this exam if subject_id is supplied
    $configuredItems = teacherResultGetConfiguredItems((int)$year, $class, $examName);

    // Teachers may only save marks for subjects assigned to them for result management
    $assigned = teacherResultAssignedSubjects($user, !empty($data['as_ec']));
    if ($assigned !== null) {
        $configuredItems = array_values(array_filter($configuredItems, function ($item) use ($assigned) {
            foreach ($assigned as $a) {
                if (teacherResultSameSubject($item['subject_name'], $a) || teacherResultSameSubject((string)($item['paper_name'] ?? ''), $a)) {
                    return true;
                }
            }
            return false;
        }));
    }

    if (!empty($configuredItems)) {
        $valid = false;
        foreach ($configuredItems as $item) {
            if ($subjectId > 0 && $item['subject_id'] === $subjectId) {
                $valid = true;
                $subject = $item['subject_name'];
                $paperName = $item['paper_name'];
                break;
            } elseif ($subject && teacherResultSameSubject($item['subject_name'], $subject)) {
                $valid = true;
                $subject = $item['subject_name'];
                $paperName = $item['paper_name'];
                break;
            }
        }
        if (!$valid) {
            Response::error($assigned === null ? 'Selected subject is not configured for this exam' : 'This subject is not assigned to you for result management', 403);
        }
    } elseif ($assigned !== null) {
        Response::error('No subjects are assigned to you for result management', 403);
    }

    $exam = Database::fetch(
        "SELECT id FROM exams WHERE year = ? AND class = ? AND exam_name = ?",
        [$year, $class, $examName]
    );

    if (!$exam) {
        $examId = Database::insert(
            "INSERT INTO exams (year, class, exam_name) VALUES (?, ?, ?)",
            [$year, $class, $examName]
        );
    } else {
        $examId = $exam['id'];
    }

    // Results key: configured subject + paper (same key used by load-students)
    $subjectKey = $subject;
    if ($paperName !== '') {
        $subjectKey = $subject . ' - ' . $paperName;
    }

    $partConfigs = [];
    foreach (teacherResultPartsCandidates($subject, $paperName !== '' ? $paperName : null) as $candidate) {
        if (teacherResultSameSubject($candidate, 'ICT')) {
            $rows = Database::fetchAll(
                "SELECT part_name, full_mark, pass_mark FROM subject_parts
                 WHERE subject IN ('ICT', 'Information and Communication Technology', 'Information and Communications Technology')
                 ORDER BY sort_order ASC, id ASC"
            );
        } else {
            $rows = Database::fetchAll(
                "SELECT part_name, full_mark, pass_mark FROM subject_parts WHERE subject = ? ORDER BY sort_order ASC, id ASC",
                [$candidate]
            );
        }
        if (!empty($rows)) {
            $partConfigs = $rows;
            break;
        }
    }

    // Session 100: marks can only be entered for students allowed by the admin's fee rule (not for the admin)
    $markRule = resultIsAdmin($user) ? 'all' : duesMarkRule((int)$year, (string)$examName, (string)$class); // Session 81: per exam, else default
    $allowedIds = null;
    if (!resultIsAdmin($user)) { // Session 63f: rule + admin's per-student Allowed / Not allowed choice
        $codes = array_values(array_unique(array_filter(array_map(fn($m) => (string)($m['student_id'] ?? ''), $marks))));
        $rows = $codes ? Database::fetchAll("SELECT id, user_id, class FROM students WHERE student_id IN (" . implode(',', array_fill(0, count($codes), '?')) . ")", $codes) : [];
        [$kept] = duesMarkFilterRows($rows, (int)$year, (string)$examName, $markRule);
        $allowedIds = [];
        foreach ($kept as $r) $allowedIds[(int)$r['id']] = true;
    }
    // Session 132: students the admin marked absent for this exam + subject cannot receive marks.
    $absentIds = function_exists('examAbsentIdsFor') ? examAbsentIdsFor((int)$examId, $subject) : [];
    $skippedAbsent = 0;
    $skippedDue = 0;
    $skippedLocked = 0; // Session 113: rows the uploader may no longer edit (already submitted/approved/published)
    // New rows land at this stage: a teacher's entry starts as draft; an Exam Controller entering marks
    // directly puts them straight into the EC review queue (submitted).
    // Admin entry (Session 34) also goes to the EC review queue.
    $newStatus = (in_array('exam_controller', (array)($user['roles'] ?? []), true) || resultIsAdmin($user)) ? 'submitted' : 'draft';

    $saved = 0;
    foreach ($marks as $m) {
        $studentId = $m['student_id'] ?? '';
        if (!$studentId) {
            continue;
        }

        $student = Database::fetch("SELECT id FROM students WHERE student_id = ?", [$studentId]);
        if (!$student) {
            continue;
        }
        if ($allowedIds !== null && !isset($allowedIds[(int)$student['id']])) {
            $skippedDue++;
            continue;
        }
        if (isset($absentIds[(int)$student['id']])) {
            $skippedAbsent++;
            continue; // admin marked this student absent for this subject — no marks allowed
        }

        // Session 36: store part names exactly as configured, so absence matches on every later load.
        $partsData = resultAlignPartNames(is_array($m['parts_data'] ?? null) ? $m['parts_data'] : [], $partConfigs);
        $absentIn = resultAlignPartNames(is_array($m['absent_in'] ?? null) ? $m['absent_in'] : [], $partConfigs);
        // Session 144: part names are "CQ" / "MCQ" / "Practical" — match case-insensitively. The old
        // lowercase-only lookup stored 0 in the cq/mcq/practical columns (Approve Result showed 0s).
        $lowerParts = [];
        foreach ((array)$partsData as $pk => $pv) $lowerParts[strtolower(trim((string)$pk))] = $pv;
        $cq = (float)($m['cq'] ?? ($lowerParts['cq'] ?? 0));
        $mcq = (float)($m['mcq'] ?? ($lowerParts['mcq'] ?? 0));
        $practical = (float)($m['practical'] ?? ($lowerParts['practical'] ?? 0));

        if (!empty($partConfigs)) {
            $total = 0;
            $failed = false;
            $allAbsent = count($partConfigs) > 0;

            foreach ($partConfigs as $p) {
                $pn = $p['part_name'];
                $isAbs = in_array($pn, $absentIn, true);
                if (!$isAbs) {
                    $allAbsent = false;
                }
                $val = (float)($partsData[$pn] ?? 0);
                $total += $val;
                if ($isAbs || $val < (float)$p['pass_mark']) {
                    $failed = true;
                }
            }

            if ($allAbsent) {
                $grade = 'F';
                $gpa = 0.00;
                $isAbsent = 1;
            } elseif ($failed) {
                $grade = 'F';
                $gpa = 0.00;
                $isAbsent = 0;
            } else {
                $gInfo = calculateGradeFromTotal($total);
                $grade = $gInfo['grade'];
                $gpa = $gInfo['points'];
                $isAbsent = 0;
            }
        } else {
            $total = (float)($m['total'] ?? ($cq + $mcq + $practical));
            $isAbsent = !empty($m['is_absent']) ? 1 : 0;
            if ($isAbsent) {
                $grade = 'F';
                $gpa = 0.00;
            } else {
                $gInfo = calculateGradeFromTotal($total);
                $grade = $gInfo['grade'];
                $gpa = $gInfo['points'];
            }
        }

        $existing = Database::fetch(
            "SELECT id, status FROM exam_results WHERE exam_id = ? AND student_id = ? AND subject = ?",
            [$examId, $student['id'], $subjectKey]
        );

        // Session 113: never overwrite a row the uploader may no longer edit.
        if ($existing && !resultCanEditMarks($user, (string)$existing['status'])) {
            $skippedLocked++;
            continue;
        }

        $partsJson = !empty($partsData) ? json_encode($partsData) : null;
        $absentJson = !empty($absentIn) ? json_encode($absentIn) : null;

        if ($existing) {
            // Keep the current workflow status; only the marks change.
            Database::query(
                "UPDATE exam_results SET cq = ?, mcq = ?, practical = ?, total = ?, grade = ?, gpa = ?, parts_data = ?, absent_in = ? WHERE id = ?",
                [$cq, $mcq, $practical, $total, $grade, $gpa, $partsJson, $absentJson, $existing['id']]
            );
        } else {
            Database::query(
                "INSERT INTO exam_results (exam_id, student_id, subject, cq, mcq, practical, total, grade, gpa, parts_data, absent_in, status, uploaded_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$examId, $student['id'], $subjectKey, $cq, $mcq, $practical, $total, $grade, $gpa, $partsJson, $absentJson, $newStatus, $user['id']]
            );
        }
        $saved++;
    }

    $notes = [];
    if ($skippedAbsent) $notes[] = "$skippedAbsent marked absent by admin (no marks allowed)";
    if ($skippedDue) $notes[] = "$skippedDue skipped (fee rule)";
    if ($skippedLocked) $notes[] = "$skippedLocked locked (already submitted/approved)";
    Response::success([
        'message' => 'Results saved' . ($notes ? ' — ' . implode(', ', $notes) : ''),
        'saved_count' => $saved,
        'skipped_absent' => $skippedAbsent,
        'skipped_due' => $skippedDue,
        'skipped_locked' => $skippedLocked,
        'subject_key' => $subjectKey,
    ], 'Results saved');
});

// POST /api/teacher/results/submit  { year, class, exam_name, subject }  (Session 113)
// Teacher submits their DRAFT rows for this exam+subject to the Exam Controller. Once submitted the
// teacher can no longer edit them. Only the newest matching exam and the teacher's assigned subject.
$router->post('/api/teacher/results/submit', function () {
    $user = Auth::requireAnyRole(['teacher', 'exam_controller']);
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $year = (int)($data['year'] ?? 0);
    $class = trim((string)($data['class'] ?? ''));
    $examName = trim((string)($data['exam_name'] ?? ''));
    $subject = trim((string)($data['subject'] ?? ''));
    if (!$year || !$class || !$examName || $subject === '') {
        Response::validationError(['year, class, exam_name and subject are required']);
    }

    // A teacher may only submit subjects assigned to them.
    $assigned = teacherResultAssignedSubjects($user);
    if ($assigned !== null) {
        $ok = false;
        foreach ($assigned as $a) {
            if (teacherResultSameSubject($a, $subject)) { $ok = true; break; }
        }
        if (!$ok) Response::forbidden('This subject is not assigned to you.');
    }

    $exam = Database::fetch(
        "SELECT id FROM exams WHERE exam_name = ? AND class = ? AND year = ? ORDER BY id DESC LIMIT 1",
        [$examName, $class, $year]
    );
    if (!$exam) Response::notFound('Exam not found');

    // Match the subject itself and any of its papers ("Subject - Paper"); only draft rows move.
    $stmt = Database::query(
        "UPDATE exam_results SET status = 'submitted', submitted_by = ?
         WHERE exam_id = ? AND status = 'draft' AND (subject = ? OR subject LIKE ?)",
        [$user['id'], $exam['id'], $subject, $subject . ' - %']
    );
    $n = $stmt->rowCount();
    Response::success(['submitted' => $n], $n > 0 ? "{$n} result(s) submitted to the Exam Controller" : 'Nothing to submit (already submitted or no draft marks).');
});

// PUT /api/teacher/results/update  { result_id, parts_data, absent_in }  (Session 113)
// Edit one already-saved row. Server enforces the stage lock: a teacher can only edit draft rows,
// an Exam Controller draft/submitted rows, an admin anything.
$router->put('/api/teacher/results/update', function () {
    $user = Auth::requireAnyRole(['teacher', 'exam_controller', 'admin']);
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $resultId = (int)($data['result_id'] ?? 0);
    if (!$resultId) Response::validationError(['result_id is required']);

    $row = Database::fetch("SELECT * FROM exam_results WHERE id = ?", [$resultId]);
    if (!$row) Response::notFound('Result not found');
    examFinishedGuard($user, examIsFinishedId((int)$row['exam_id']), 'This exam', 'enter or change its marks'); // Session 64

    if (!resultCanEditMarks($user, (string)$row['status'])) {
        Response::forbidden(resultLockReason((string)$row['status']));
    }

    // A teacher may only edit subjects assigned to them.
    $assigned = teacherResultAssignedSubjects($user);
    if ($assigned !== null) {
        $base = explode(' - ', (string)$row['subject'])[0];
        $ok = false;
        foreach ($assigned as $a) {
            if (teacherResultSameSubject($a, $row['subject']) || teacherResultSameSubject($a, $base)) { $ok = true; break; }
        }
        if (!$ok) Response::forbidden('This subject is not assigned to you.');
    }

    $partsData = is_array($data['parts_data'] ?? null) ? $data['parts_data'] : [];
    $absentIn = is_array($data['absent_in'] ?? null) ? $data['absent_in'] : [];
    [$cq, $mcq, $practical, $total, $grade, $gpa, $partsJson, $absentJson] = resultComputeRow((string)$row['subject'], $partsData, $absentIn);

    Database::query(
        "UPDATE exam_results SET cq = ?, mcq = ?, practical = ?, total = ?, grade = ?, gpa = ?, parts_data = ?, absent_in = ? WHERE id = ?",
        [$cq, $mcq, $practical, $total, $grade, $gpa, $partsJson, $absentJson, $resultId]
    );
    Response::success(['grade' => $grade, 'gpa' => $gpa, 'total' => $total], 'Result updated');
});

// GET /api/teacher/results/download
$router->get('/api/teacher/results/download', function () {
    $user = Auth::requireAnyRole(['teacher', 'exam_controller']);

    $year = $_GET['year'] ?? '';
    $class = $_GET['class'] ?? '';
    $examName = $_GET['exam_name'] ?? '';
    $subject = $_GET['subject'] ?? '';

    if (!$year || !$class || !$examName || !$subject) {
        Response::error('All fields are required', 400);
    }

    $results = Database::fetchAll(
        "SELECT s.student_id, s.name, s.class_roll, s.section,
                er.cq, er.mcq, er.practical, er.total, er.grade, er.gpa, er.is_absent
         FROM exam_results er
         JOIN students s ON er.student_id = s.id
         JOIN exams e ON er.exam_id = e.id
         WHERE e.year = ? AND e.class = ? AND e.exam_name = ? AND er.subject = ?
         ORDER BY s.student_id",
        [$year, $class, $examName, $subject]
    );

    Response::success($results);
});

function calculateGradeFromTotal(float $total): array
{
    $grades = [
        ['min' => 80, 'grade' => 'A+', 'points' => 5.00],
        ['min' => 70, 'grade' => 'A', 'points' => 4.00],
        ['min' => 60, 'grade' => 'A-', 'points' => 3.50],
        ['min' => 50, 'grade' => 'B', 'points' => 3.00],
        ['min' => 40, 'grade' => 'C', 'points' => 2.00],
        ['min' => 33, 'grade' => 'D', 'points' => 1.00],
        ['min' => 0, 'grade' => 'F', 'points' => 0.00],
    ];

    foreach ($grades as $g) {
        if ($total >= $g['min']) {
            return $g;
        }
    }

    return ['grade' => 'F', 'points' => 0.00];
}
