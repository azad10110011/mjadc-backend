<?php

// POST /api/principal/teachers
$router->post('/api/principal/teachers', function () {
    $user = Auth::requireRole('principal');

    $data = json_decode(file_get_contents('php://input'), true);
    $validator = validate($data);
    $validator->required('name', 'Name')
        ->required('designation', 'Designation')
        ->required('gender', 'Gender')
        ->required('joining_date', 'Joining Date')
        ->required('mobile', 'Mobile')
        ->required('email', 'Email');

    if (!$validator->passes()) {
        Response::validationError($validator->errors());
    }

    // Create user account (Session 112: random temp password, forced change on first login)
    [$pwHash, $mustChange, $tempPw] = newAccountPassword($data['password'] ?? null);
    $userId = Database::insert('users', [
        'name' => $data['name'],
        'email' => $data['email'],
        'password_hash' => $pwHash,
        'must_change_password' => $mustChange,
        'gender' => $data['gender'],
        'date_of_birth' => $data['date_of_birth'] ?? null,
        'default_role' => $data['default_role'] ?? null,
    ]);

    // Assign roles
    // Session 83: the Principal can give only these roles (never Super Admin / Admin)
    $roles = array_values(array_intersect((array)($data['roles'] ?? ['teacher']), ['teacher', 'exam_controller', 'administration', 'staff']));
    if (!$roles) $roles = ['teacher'];
    foreach ($roles as $role) {
        Database::insert('user_roles', ['user_id' => $userId, 'role' => $role]);
    }

    // Create teacher record
    $teacherId = Database::insert('teachers', [
        'user_id' => $userId,
        'name' => $data['name'],
        'gender' => $data['gender'],
        'designation' => $data['designation'],
        'subject' => $data['subject'] ?? null,
        'group' => $data['group'] ?? null,
        'joining_date' => $data['joining_date'],
        'mobile' => $data['mobile'],
        'email' => $data['email'],
        'photo_path' => $data['photo_path'] ?? null,
        'name_bangla' => $data['name_bangla'] ?? null,
        'name_english' => $data['name_english'] ?? null,
        'first_mpo_date' => $data['first_mpo_date'] ?? null,
        'nid_number' => $data['nid_number'] ?? null,
        'whatsapp_number' => $data['whatsapp_number'] ?? null,
        'present_address' => $data['present_address'] ?? null,
        'permanent_address' => $data['permanent_address'] ?? null,
        'pds_id' => $data['pds_id'] ?? null,
        'mpo_index' => $data['mpo_index'] ?? null,
        'blood_group' => $data['blood_group'] ?? null,
        'emergency_contact' => $data['emergency_contact'] ?? null,
    ]);

    Response::created(['id' => $teacherId, 'user_id' => $userId, 'temp_password' => $tempPw], $tempPw ? 'Teacher added. Temporary password: ' . $tempPw : 'Teacher added successfully');
});

// GET /api/principal/teachers
$router->get('/api/principal/teachers', function () {
    Auth::requireRole('principal');

    $teachers = Database::fetchAll(
        "SELECT t.id, t.name, t.name_bangla, t.name_english, t.designation, t.subject, t.`group`, t.joining_date, t.first_mpo_date, t.nid_number, t.mobile, t.whatsapp_number, t.email, t.photo_path, t.present_address, t.permanent_address, u.date_of_birth, t.pds_id, t.mpo_index
         FROM teachers t LEFT JOIN users u ON t.user_id = u.id ORDER BY t.name"
    );
    Response::success($teachers);
});
