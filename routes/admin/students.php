<?php

// GET /api/admin/students
$router->get('/api/admin/students', function () {
    Auth::requireRole('admin');
    $students = Database::fetchAll(
        "SELECT s.*, u.status as user_status, u.id as user_id
         FROM students s
         LEFT JOIN users u ON s.user_id = u.id
         ORDER BY s.sort_order, s.name"
    );
    foreach ($students as &$s) {
        // decode; if result is still a JSON string (legacy double-encoded rows), decode again
        foreach (['compulsory_subjects', 'selective_subjects'] as $col) {
            $v = $s[$col] ? json_decode($s[$col], true) : [];
            if (is_string($v)) $v = json_decode($v, true);
            $s[$col] = is_array($v) ? $v : [];
        }
    }
    Response::success($students);
});

// GET /api/admin/students/lookup?id=X - quick lookup (BEFORE {id} to avoid collision)
$router->get('/api/admin/students/lookup', function () {
    Auth::requireAnyRole(['admin', 'exam_controller', 'administration']);
    $id = trim($_GET['id'] ?? '');
    if (!$id) Response::validationError(['id is required']);
    $s = Database::fetch(
        "SELECT s.id, s.user_id, s.student_id, s.name, s.father_name, s.class, s.student_group
         FROM students s WHERE s.student_id = ? LIMIT 1",
        [$id]
    );
    if (!$s) Response::error('Student not found', 404);
    // Session 67: the exam(s) actually running for this student's class drive fee collection,
    // not a hardcoded guess. Newest year first; the first one is the default. If the request names a
    // year with a running exam for the class, that one wins as the default.
    $reqYear = (int)($_GET['year'] ?? 0);
    $runs = Database::fetchAll(
        "SELECT exam_name, year FROM exams WHERE class = ? AND status = 'running' ORDER BY year DESC, id DESC",
        [$s['class']]
    );
    $s['exams'] = array_map(fn($r) => ['exam_name' => $r['exam_name'], 'year' => (int)$r['year']], $runs);
    $default = null;
    if ($reqYear) foreach ($runs as $r) { if ((int)$r['year'] === $reqYear) { $default = $r; break; } }
    if (!$default && $runs) $default = $runs[0];
    $fallbackName = ['12th' => 'Pre-Test', '11th' => 'Half Yearly'][$s['class']] ?? 'Pre-Test';
    $s['default_exam'] = $default['exam_name'] ?? $fallbackName;
    $s['default_year'] = $default ? (int)$default['year'] : ($reqYear ?: (int)date('Y'));
    Response::success($s);
});

// GET /api/admin/students/{id} â€” single student (for edit page)
$router->get('/api/admin/students/{id}', function (array $params) {
    Auth::requireRole('admin');
    $student = Database::fetch(
        "SELECT s.*, u.status as user_status, u.id as user_id
         FROM students s
         LEFT JOIN users u ON s.user_id = u.id
         WHERE s.id = ?",
        [$params['id']]
    );
    if (!$student) {
        Response::notFound('Student not found');
    }
    foreach (['compulsory_subjects', 'selective_subjects'] as $col) {
        $v = $student[$col] ? json_decode($student[$col], true) : [];
        if (is_string($v)) $v = json_decode($v, true); // legacy double-encoded
        $student[$col] = is_array($v) ? $v : [];
    }
    Response::success($student);
});

// Session 63: a student's dues — tuition / other fees still unpaid, and every exam fee (fee, paid, waived, due)
// GET /api/admin/students/{id}/dues
$router->get('/api/admin/students/{id}/dues', function (array $params) {
    Auth::requireRole('admin');
    $st = Database::fetch("SELECT id, user_id, student_id, class FROM students WHERE id = ?", [(int)$params['id']]);
    if (!$st) Response::notFound('Student not found');
    Response::success(duesStudentDetail($st, !empty($_GET['all']))); // ?all=1: paid rows too (admin edit)
});

// POST /api/admin/students
$router->post('/api/admin/students', function () {
    Auth::requireRole('admin');

    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    $isMultipart = strpos($contentType, 'multipart/form-data') !== false;

    if ($isMultipart) {
        $data = $_POST;
        if (isset($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION));
            $allowedExts = ['jpg', 'jpeg', 'png', 'gif'];
            if (in_array($ext, $allowedExts)) {
                $filename = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $_FILES['photo']['name']);
                $destDir = __DIR__ . '/../../uploads/profiles';
                if (!is_dir($destDir)) mkdir($destDir, 0755, true);
                move_uploaded_file($_FILES['photo']['tmp_name'], $destDir . '/' . $filename);
                $data['photo_path'] = "uploads/profiles/{$filename}";
            }
        }
    } else {
        $data = json_decode(file_get_contents('php://input'), true);
    }

    $validator = validate($data);
    $validator->required('name', 'Name')
        ->required('student_id', 'Student ID')
        ->required('mobile', 'Mobile')
        ->required('class', 'Class')
        ->required('gender', 'Gender');

    if (!$validator->passes()) {
        Response::validationError($validator->errors());
    }

    $existing = Database::fetch("SELECT id FROM students WHERE student_id = ?", [$data['student_id']]);
    if ($existing) {
        Response::error('Student ID already exists', 409);
    }

    // Create user account (Session 112: mobile is the first-login password; forced change after)
    securityEnsureSchema();
    $userId = Database::insert('users', [
        'name' => $data['name'],
        'email' => $data['student_id'],
        'password_hash' => Auth::hashPassword($data['mobile']),
        'must_change_password' => 1,
        'gender' => $data['gender'],
        'date_of_birth' => $data['date_of_birth'] ?? null,
    ]);
    Database::insert('user_roles', ['user_id' => $userId, 'role' => 'student']);

    $maxSort = Database::fetch("SELECT COALESCE(MAX(sort_order), 0) + 1 as next FROM students");
    $studentId = Database::insert('students', subjectNormalizeStudentRow([
        'user_id' => $userId,
        'student_id' => $data['student_id'],
        'name' => $data['name'],
        'father_name' => $data['father_name'] ?? null,
        'mother_name' => $data['mother_name'] ?? null,
        'date_of_birth' => $data['date_of_birth'] ?? null,
        'class' => $data['class'],
        'section' => $data['section'] ?? null,
        'joining_year' => $data['joining_year'] ?? date('Y'),
        'mobile' => $data['mobile'],
        'email' => $data['email'] ?? null,
        'gender' => $data['gender'],
        'parent_mobile' => $data['parent_mobile'] ?? null,
        'whatsapp' => $data['whatsapp'] ?? null,
        'address' => $data['present_address'] ?? null,
        'present_address' => $data['present_address'] ?? null,
        'permanent_address' => $data['permanent_address'] ?? null,
        'student_group' => $data['student_group'] ?? null,
        'blood_group' => $data['blood_group'] ?? null,
        'academic_session' => $data['academic_session'] ?? null,
        'class_roll' => $data['class_roll'] ?? null,
        // multipart sends arrays as JSON strings; json_encode would double-encode — decode strings first
        'compulsory_subjects' => isset($data['compulsory_subjects']) ? json_encode(is_string($data['compulsory_subjects']) ? json_decode($data['compulsory_subjects'], true) : $data['compulsory_subjects']) : null,
        'selective_subjects' => isset($data['selective_subjects']) ? json_encode(is_string($data['selective_subjects']) ? json_decode($data['selective_subjects'], true) : $data['selective_subjects']) : null,
        'optional_subject' => $data['optional_subject'] ?? null,
        'photo_path' => $data['photo_path'] ?? null,
        // multipart sends custom_fields as a JSON string; accept both string and array
        'custom_fields' => isset($data['custom_fields']) ? json_encode(is_string($data['custom_fields']) ? json_decode($data['custom_fields'], true) : $data['custom_fields']) : null,
        'sort_order' => $maxSort['next'],
    ]));

    Response::created(['id' => $studentId, 'user_id' => $userId], 'Student created');
});

// Session 119: these two must be registered BEFORE POST /api/admin/students/{id} — the router takes the
// first match, so {id} used to swallow "reorder" and "bulk-change-class" (neither ever ran).
// POST /api/admin/students/reorder â€“ batch reorder students
$router->post('/api/admin/students/reorder', function () {
    Auth::requireRole('admin');
    $data = json_decode(file_get_contents('php://input'), true);
    $ids = $data['ids'] ?? [];
    if (!is_array($ids) || empty($ids)) Response::validationError(['ids' => 'ids array required']);
    foreach ($ids as $i => $id) {
        Database::update('students', ['sort_order' => $i + 1], 'id = ?', ['id' => (int)$id]);
    }
    Response::success(null, 'Reordered');
});

// POST /api/admin/students/bulk-change-class â€“ change class for selected students, or all students of a class
$router->post('/api/admin/students/bulk-change-class', function () {
    $user = Auth::requireRole('admin');
    // Session 119: admin accounts only. requireRole() also lets in non-admins whose permissions cover
    // the URL (e.g. Administration "All Students" = "* /api/admin/students"), so check the role itself.
    if (!Permissions::adminFeature($user, '/p_Xk7mN/class-change')) {
        Response::forbidden('Only an admin can change classes in bulk.');
    }
    $data = json_decode(file_get_contents('php://input'), true);
    $toClass = $data['to_class'] ?? '';
    $studentIds = $data['student_ids'] ?? null; // array of ids = selected students; null = whole class
    $fromClass = $data['from_class'] ?? '';
    if (!$toClass) Response::validationError(['to_class' => 'to_class required']);

    if (is_array($studentIds) && count($studentIds) > 0) {
        // Selected mode â€” move only the given students
        $ids = array_map('intval', $studentIds);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $affected = Database::query("UPDATE students SET class = ? WHERE id IN ($placeholders)", array_merge([$toClass], $ids))->rowCount();
        Response::success(['affected' => (int)$affected], "Moved $affected student(s) to $toClass");
    } else {
        // Whole-class mode
        if (!$fromClass) Response::validationError(['from_class' => 'from_class required (or provide student_ids)']);
        if ($fromClass === $toClass) Response::error('Source and target class are the same', 400);
        $count = Database::fetch("SELECT COUNT(*) as cnt FROM students WHERE class = ?", [$fromClass])['cnt'];
        if ($count == 0) Response::error('No students found in source class', 400);
        Database::query("UPDATE students SET class = ? WHERE class = ?", [$toClass, $fromClass]);
        Response::success(['affected' => (int)$count], "Moved $count students from $fromClass to $toClass");
    }
});

// POST /api/admin/students/{id} (using POST for multipart support with PHP built-in server)
$router->post('/api/admin/students/{id}', function (array $params) {
    Auth::requireRole('admin');

    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    $isMultipart = strpos($contentType, 'multipart/form-data') !== false;

    if ($isMultipart) {
        $data = $_POST;
        if (isset($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION));
            $allowedExts = ['jpg', 'jpeg', 'png', 'gif'];
            if (in_array($ext, $allowedExts)) {
                $filename = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $_FILES['photo']['name']);
                $destDir = __DIR__ . '/../../uploads/profiles';
                if (!is_dir($destDir)) mkdir($destDir, 0755, true);
                move_uploaded_file($_FILES['photo']['tmp_name'], $destDir . '/' . $filename);
                $data['photo_path'] = "uploads/profiles/{$filename}";
            }
        }
    } else {
        $data = json_decode(file_get_contents('php://input'), true);
    }

    $updateData = [];
    foreach (['name', 'father_name', 'mother_name', 'date_of_birth', 'class', 'section',
              'joining_year', 'mobile', 'email', 'gender', 'parent_mobile', 'whatsapp',
              'student_group', 'academic_session', 'class_roll', 'blood_group', 'photo_path'] as $f) {
        if (isset($data[$f])) $updateData[$f] = $data[$f];
    }
    if (isset($data['compulsory_subjects'])) {
        $updateData['compulsory_subjects'] = is_array($data['compulsory_subjects']) ? json_encode($data['compulsory_subjects']) : $data['compulsory_subjects'];
    }
    if (isset($data['selective_subjects'])) {
        $updateData['selective_subjects'] = is_array($data['selective_subjects']) ? json_encode($data['selective_subjects']) : $data['selective_subjects'];
    }
    if (isset($data['optional_subject'])) {
        $updateData['optional_subject'] = $data['optional_subject'];
    }
    if (isset($data['custom_fields'])) {
        // multipart sends a JSON string; accept both shapes
        $cf = is_string($data['custom_fields']) ? json_decode($data['custom_fields'], true) : $data['custom_fields'];
        if (is_array($cf)) $updateData['custom_fields'] = json_encode($cf);
    }
    if (isset($data['present_address'])) {
        $updateData['present_address'] = $data['present_address'];
        $updateData['address'] = $data['present_address'];
    }
    if (isset($data['permanent_address'])) {
        $updateData['permanent_address'] = $data['permanent_address'];
    }

    if (!empty($updateData)) {
        Database::update('students', subjectNormalizeStudentRow($updateData), 'id = ?', ['id' => $params['id']]);
    }

    Response::success(null, 'Student updated');
});

// PUT /api/admin/students/{id}
$router->put('/api/admin/students/{id}', function (array $params) {
    Auth::requireRole('admin');

    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    $isMultipart = strpos($contentType, 'multipart/form-data') !== false;

    if ($isMultipart) {
        $data = $_POST;
        if (isset($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION));
            $allowedExts = ['jpg', 'jpeg', 'png', 'gif'];
            if (in_array($ext, $allowedExts)) {
                $filename = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $_FILES['photo']['name']);
                $destDir = __DIR__ . '/../../uploads/profiles';
                if (!is_dir($destDir)) mkdir($destDir, 0755, true);
                move_uploaded_file($_FILES['photo']['tmp_name'], $destDir . '/' . $filename);
                $data['photo_path'] = "uploads/profiles/{$filename}";
            }
        }
    } else {
        $data = json_decode(file_get_contents('php://input'), true);
    }

    $updateData = [];
    foreach (['name', 'father_name', 'mother_name', 'date_of_birth', 'class', 'section',
              'joining_year', 'mobile', 'email', 'gender', 'parent_mobile', 'whatsapp',
              'student_group', 'academic_session', 'class_roll', 'blood_group', 'photo_path'] as $f) {
        if (isset($data[$f])) $updateData[$f] = $data[$f];
    }
    if (isset($data['compulsory_subjects'])) {
        $updateData['compulsory_subjects'] = is_array($data['compulsory_subjects']) ? json_encode($data['compulsory_subjects']) : $data['compulsory_subjects'];
    }
    if (isset($data['selective_subjects'])) {
        $updateData['selective_subjects'] = is_array($data['selective_subjects']) ? json_encode($data['selective_subjects']) : $data['selective_subjects'];
    }
    if (isset($data['optional_subject'])) {
        $updateData['optional_subject'] = $data['optional_subject'];
    }
    if (isset($data['custom_fields'])) {
        // multipart sends a JSON string; accept both shapes
        $cf = is_string($data['custom_fields']) ? json_decode($data['custom_fields'], true) : $data['custom_fields'];
        if (is_array($cf)) $updateData['custom_fields'] = json_encode($cf);
    }
    if (isset($data['present_address'])) {
        $updateData['present_address'] = $data['present_address'];
        $updateData['address'] = $data['present_address'];
    }
    if (isset($data['permanent_address'])) {
        $updateData['permanent_address'] = $data['permanent_address'];
    }

    if (!empty($updateData)) {
        Database::update('students', subjectNormalizeStudentRow($updateData), 'id = ?', ['id' => $params['id']]);
    }

    Response::success(null, 'Student updated');
});

// DELETE /api/admin/students/{id}
$router->delete('/api/admin/students/{id}', function (array $params) {
    Auth::requireRole('admin');
    $student = Database::fetch("SELECT user_id FROM students WHERE id = ?", [$params['id']]);
    $studentId = $params['id'];

    // Delete related records first to avoid FK constraints
    Database::delete('exam_results', 'student_id = ?', [$studentId]);
    Database::delete('tuition_fees', 'student_id = ?', [$studentId]);
    Database::delete('payments', 'student_id = ?', [$studentId]);

    // Delete user account (clean up all FK references first)
    if ($student && $student['user_id']) {
        $uid = $student['user_id'];
        Database::query("UPDATE exam_results SET uploaded_by = NULL WHERE uploaded_by = ?", [$uid]);
        Database::query("UPDATE exam_results SET approved_by = NULL WHERE approved_by = ?", [$uid]);
        Database::query("UPDATE leave_applications SET reviewed_by = NULL WHERE reviewed_by = ?", [$uid]);
        Database::query("UPDATE syllabus SET uploaded_by = NULL WHERE uploaded_by = ?", [$uid]);
        Database::query("UPDATE routines SET uploaded_by = NULL WHERE uploaded_by = ?", [$uid]);
        Database::query("UPDATE downloadable_forms SET uploaded_by = NULL WHERE uploaded_by = ?", [$uid]);
        Database::query("UPDATE gallery SET uploaded_by = NULL WHERE uploaded_by = ?", [$uid]);
        Database::query("UPDATE events SET created_by = NULL WHERE created_by = ?", [$uid]);
        Database::query("UPDATE site_settings SET updated_by = NULL WHERE updated_by = ?", [$uid]);
        Database::query("UPDATE page_content SET updated_by = NULL WHERE updated_by = ?", [$uid]);
        Database::query("UPDATE notifications SET user_id = NULL WHERE user_id = ?", [$uid]);
        Database::delete('leave_applications', 'applicant_id = ?', [$uid]);
        Database::delete('leave_taken', 'user_id = ?', [$uid]);
        Database::query("UPDATE notices SET created_by = 1 WHERE created_by = ?", [$uid]);
        Database::delete('users', 'id = ?', [$uid]);
    }

    Database::delete('students', 'id = ?', [$studentId]);
    Response::success(null, 'Student deleted');
});

// POST /api/admin/students/{id}/move-up
$router->post('/api/admin/students/{id}/move-up', function (array $params) {
    Auth::requireRole('admin');
    $current = Database::fetch("SELECT id, sort_order FROM students WHERE id = ?", [$params['id']]);
    if (!$current) Response::notFound('Student not found');

    $prev = Database::fetch(
        "SELECT id, sort_order FROM students WHERE sort_order < ? ORDER BY sort_order DESC LIMIT 1",
        [$current['sort_order']]
    );
    if (!$prev) Response::error('Already at top', 400);

    Database::update('students', ['sort_order' => $prev['sort_order']], 'id = ?', ['id' => $current['id']]);
    Database::update('students', ['sort_order' => $current['sort_order']], 'id = ?', ['id' => $prev['id']]);
    Response::success(null, 'Reordered');
});

// POST /api/admin/students/{id}/move-down
$router->post('/api/admin/students/{id}/move-down', function (array $params) {
    Auth::requireRole('admin');
    $current = Database::fetch("SELECT id, sort_order FROM students WHERE id = ?", [$params['id']]);
    if (!$current) Response::notFound('Student not found');

    $next = Database::fetch(
        "SELECT id, sort_order FROM students WHERE sort_order > ? ORDER BY sort_order ASC LIMIT 1",
        [$current['sort_order']]
    );
    if (!$next) Response::error('Already at bottom', 400);

    Database::update('students', ['sort_order' => $next['sort_order']], 'id = ?', ['id' => $current['id']]);
    Database::update('students', ['sort_order' => $current['sort_order']], 'id = ?', ['id' => $next['id']]);
    Response::success(null, 'Reordered');
});




