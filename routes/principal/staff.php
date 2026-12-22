<?php

// POST /api/principal/staff
$router->post('/api/principal/staff', function () {
    $user = Auth::requireRole('principal');

    $data = json_decode(file_get_contents('php://input'), true);
    $validator = validate($data);
    $validator->required('name', 'Name')
        ->required('designation', 'Designation')
        ->required('gender', 'Gender')
        ->required('joining_date', 'Joining Date')
        ->required('mobile', 'Mobile');

    if (!$validator->passes()) {
        Response::validationError($validator->errors());
    }

    [$pwHash, $mustChange, $tempPw] = newAccountPassword($data['password'] ?? null); // Session 112
    $userId = Database::insert('users', [
        'name' => $data['name'],
        'email' => $data['email'] ?? ($data['name'] . '@mjadc.ac.bd'),
        'password_hash' => $pwHash,
        'must_change_password' => $mustChange,
        'gender' => $data['gender'],
        'date_of_birth' => $data['date_of_birth'] ?? null,
        'default_role' => $data['default_role'] ?? null,
    ]);

    $role = (string)($data['role'] ?? 'administration');
    // Session 83: never Super Admin / Admin from here
    if (!in_array($role, ['administration', 'staff', 'teacher', 'exam_controller'], true)) $role = 'administration';
    Database::insert('user_roles', ['user_id' => $userId, 'role' => $role]);

    $staffId = Database::insert('staff', [
        'user_id' => $userId,
        'name' => $data['name'],
        'gender' => $data['gender'],
        'designation' => $data['designation'],
        'subject' => $data['subject'] ?? null,
        'joining_date' => $data['joining_date'],
        'mobile' => $data['mobile'],
        'email' => $data['email'] ?? null,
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

    Response::created(['id' => $staffId, 'temp_password' => $tempPw], $tempPw ? 'Staff added. Temporary password: ' . $tempPw : 'Staff added successfully');
});

// GET /api/principal/staff
$router->get('/api/principal/staff', function () {
    Auth::requireRole('principal');

    $staff = Database::fetchAll(
        "SELECT s.id, s.name, s.name_bangla, s.name_english, s.designation, s.subject, s.joining_date, s.first_mpo_date, s.nid_number, s.mobile, s.whatsapp_number, s.email, s.photo_path, s.present_address, s.permanent_address, u.date_of_birth, s.pds_id, s.mpo_index
         FROM staff s LEFT JOIN users u ON s.user_id = u.id ORDER BY s.name"
    );
    Response::success($staff);
});
