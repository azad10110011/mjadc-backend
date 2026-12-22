<?php

// Permission catalog (Session 80) — every menu item of every panel is one permission.
//   key       = the page's frontend path (also what the sidebar uses)
//   group     = shown as a heading in Admin → Users → User Permissions
//   roles     = roles that have it by default (keeps existing behaviour; admin always has everything)
//   apis      = backend endpoints that page needs: "METHOD /api/path" (METHOD may be *).
//               A path matches itself and anything below it ("/api/x" matches "/api/x/5").
//               Only list what the page really calls — e.g. Exam Fee Collection deliberately does NOT
//               include PUT/DELETE /api/admin/exam-fees/{id} (payment edit/delete stays admin-only).
//   grantable = false → admin-only, can never be given to another user (user management, permissions,
//               and the admin-exclusive exam modules).
// Dashboards are not listed: a role's dashboard is always available to that role.

return [
    // ---------------- Admin → Exam Management ----------------
    ['key' => '/p_Xk7mN/results', 'label' => 'All Results', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['* /api/admin/results', 'GET /api/admin/subjects/tree']],
    ['key' => '/p_Xk7mN/result-summary', 'label' => 'Result Summary', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['POST /api/admin/result-summary', 'GET /api/admin/design-library']],
    ['key' => '/p_Xk7mN/transcript', 'label' => 'Transcript', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['POST /api/admin/transcript', 'GET /api/admin/design-library', '* /api/admin/doc-design']],
    ['key' => '/p_Xk7mN/transcript-verify', 'label' => 'Transcript QR Verify', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['* /api/admin/transcript-verify']],
    ['key' => '/p_Xk7mN/exams-groups', 'label' => 'Exams & Groups', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['* /api/admin/exams', '* /api/admin/catalog'], 'grantable' => false],
    ['key' => '/p_Xk7mN/exam-routine', 'label' => 'Exam Routine', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['* /api/admin/exam-routines']],
    ['key' => '/p_Xk7mN/exam-paper-selection', 'label' => 'Exam Paper Selection', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['* /api/admin/exam-papers', 'GET /api/admin/subjects/tree']],
    ['key' => '/p_Xk7mN/admit-card', 'label' => 'Admit Card', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['* /api/admin/admit-card', '* /api/admin/admit-card-config', 'GET /api/admin/exam-papers', 'GET /api/admin/design-library', 'GET /api/admin/card-templates', 'PUT /api/admin/card-templates', 'POST /api/admin/card-templates/reset']],
    ['key' => '/p_Xk7mN/app-downloads', 'label' => 'Mobile App Downloads', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/app-downloads'], 'grantable' => false], // Session 35: admin only
    ['key' => '/p_Xk7mN/upload-result', 'label' => 'Upload Marks (Bulk, any subject)', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['* /api/teacher/results'], 'grantable' => false], // Session 34: admin only
    ['key' => '/p_Xk7mN/mark-entry-form', 'label' => 'Mark Entry Form', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['* /api/admin/mark-entry-form']],
    ['key' => '/p_Xk7mN/running-exams', 'label' => 'Running Exams', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['GET /api/admin/exams/list-all', 'POST /api/admin/exams/status'], 'grantable' => false], // Session 64b
    ['key' => '/p_Xk7mN/exam-fee-set', 'label' => 'Exam Fee Set', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['* /api/admin/exam-fees/amount', 'GET /api/admin/exam-fees/amounts', 'GET /api/admin/exam-fees/year-amounts', 'GET /api/admin/exam-fees/applies-list', 'GET /api/admin/exams', 'POST /api/admin/exams']],
    ['key' => '/p_Xk7mN/due-rules', 'label' => 'Fee Due Rules (mark entry + result hold)', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['* /api/admin/due-rules'], 'grantable' => false],
    ['key' => '/p_Xk7mN/exam-fee-paid-list', 'label' => 'Exam Fee Paid List (subject-wise)', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['POST /api/admin/exam-fees/paid-by-subject']],
    ['key' => '/p_Xk7mN/exam-fee-waiver', 'label' => 'Exam Fee Waiver', 'group' => 'Admin › Internal Exam Management', 'roles' => ['exam_controller'], 'apis' => ['POST /api/admin/exam-fees/waiver', 'GET /api/admin/exam-fees/waivers', 'GET /api/admin/students/lookup', 'POST /api/admin/exam-fees/status']],
    // Session 111: Administration collects too (own report only). Seeing ALL collectors' reports is decided by role in
    // routes/admin/exam-fees.php (admin / exam_controller only), not by this permission. The old "Reports only" item is gone.
    ['key' => '/p_Xk7mN/exam-fee-collection', 'label' => 'Exam Fee Collection (collect + own report)', 'group' => 'Admin › Internal Exam Management', 'roles' => ['exam_controller', 'administration'], 'apis' => ['POST /api/admin/exam-fees/collect', 'POST /api/admin/exam-fees/report', 'POST /api/admin/exam-fees/status', 'GET /api/admin/students/lookup']],
    ['key' => '/p_Xk7mN/seat-plan', 'label' => 'Exam Seat Plan', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['* /api/admin/seat-plan'], 'grantable' => false],
    ['key' => '/p_Xk7mN/marks-entry-report', 'label' => 'Marks Entry Report (per teacher)', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['GET /api/admin/marks-entry-report'], 'grantable' => false], // Session 77
    ['key' => '/p_Xk7mN/exam-attendance', 'label' => 'Exam Attendance Sheet', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['GET /api/admin/exam-attendance', 'GET /api/admin/design-library'], 'grantable' => false], // Session 79 (+ saved designs, Session 85)
    ['key' => '/p_Xk7mN/exam-expense', 'label' => 'Exam Expense (expenses, payments, staff duty)', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['* /api/exam-expense'], 'grantable' => false], // Session 80
    ['key' => '/p_Xk7mN/exam-duty', 'label' => 'Hall Duty Allocation', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['* /api/admin/exam-duty', '* /api/admin/exam-duty-settings'], 'grantable' => false],
    ['key' => '/p_Xk7mN/duty-letters', 'label' => 'Duty Appointment Letters', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['* /api/admin/exam-duty/letters'], 'grantable' => false],
    // ---------------- Admin → Board Exam Management (Session 99) ----------------
    ['key' => '/p_Xk7mN/board/exams', 'label' => 'Board Exams & Venues', 'group' => 'Admin › Board Exam Management', 'roles' => [], 'apis' => ['* /api/admin/board-exams', '* /api/admin/board-venues', '* /api/admin/board-rooms'], 'grantable' => false],
    ['key' => '/p_Xk7mN/board/candidates', 'label' => 'Board Candidates', 'group' => 'Admin › Board Exam Management', 'roles' => [], 'apis' => ['* /api/admin/board-exams', '* /api/admin/board-candidates'], 'grantable' => false],
    ['key' => '/p_Xk7mN/board/routine', 'label' => 'Board Routine', 'group' => 'Admin › Board Exam Management', 'roles' => [], 'apis' => ['* /api/admin/board-exams', '* /api/admin/board-routine'], 'grantable' => false],
    ['key' => '/p_Xk7mN/board/seat-plan', 'label' => 'Board Seat Plan', 'group' => 'Admin › Board Exam Management', 'roles' => [], 'apis' => ['* /api/admin/board-exams'], 'grantable' => false],
    ['key' => '/p_Xk7mN/board/attendance', 'label' => 'Board Attendance Sheets', 'group' => 'Admin › Board Exam Management', 'roles' => [], 'apis' => ['GET /api/admin/board-exams'], 'grantable' => false],
    ['key' => '/p_Xk7mN/board/external-teachers', 'label' => 'External Teachers', 'group' => 'Admin › Board Exam Management', 'roles' => [], 'apis' => ['* /api/admin/board-external-teachers'], 'grantable' => false],
    ['key' => '/p_Xk7mN/board/hall-duty', 'label' => 'Board Hall Duty', 'group' => 'Admin › Board Exam Management', 'roles' => [], 'apis' => ['GET /api/admin/board-exams', '* /api/admin/board-duty'], 'grantable' => false],
    ['key' => '/p_Xk7mN/board/duty-letters', 'label' => 'Board Duty Letters', 'group' => 'Admin › Board Exam Management', 'roles' => [], 'apis' => ['GET /api/admin/board-exams', '* /api/admin/board-duty'], 'grantable' => false],

    // ---------------- Admin → content & people ----------------
    // Session 83: so the Super Admin can give them to the Admin panel (never to other users)
    ['key' => '/p_Xk7mN/notifications', 'label' => 'Push Notifications', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/notifications'], 'grantable' => false],
    ['key' => '/p_Xk7mN/messages', 'label' => 'Messages (All) — read every conversation', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/messages'], 'grantable' => false],
    ['key' => '/p_Xk7mN/notices', 'label' => 'Notices', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/notices']],
    ['key' => '/p_Xk7mN/custom-fields', 'label' => 'Custom Entry Fields', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/custom-fields']],
    ['key' => '/p_Xk7mN/subjects', 'label' => 'Subjects', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/subjects', '* /api/admin/subject-parts']],
    ['key' => '/p_Xk7mN/user-history', 'label' => 'User History', 'group' => 'Admin', 'roles' => [], 'apis' => ['GET /api/admin/changelog']],
    ['key' => '/p_Xk7mN/update-history', 'label' => 'Update History (all changes, restore)', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/audit'], 'grantable' => false], // Session 121: admin only
    ['key' => '/p_Xk7mN/exam-absent', 'label' => 'Absent Students (exam/subject)', 'group' => 'Admin › Internal Exam Management', 'roles' => [], 'apis' => ['* /api/admin/exam-absents'], 'grantable' => false], // Session 132: admin only
    ['key' => '/p_Xk7mN/routines', 'label' => 'Routines', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/routines']],
    ['key' => '/p_Xk7mN/syllabus', 'label' => 'Syllabus', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/syllabus']],
    ['key' => '/p_Xk7mN/teachers', 'label' => 'Teachers', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/teachers-staff/teacher', 'GET /api/admin/teachers-staff/teachers', 'GET /api/admin/permissions/catalog']],
    ['key' => '/p_Xk7mN/staff', 'label' => 'Staff', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/teachers-staff/staff', 'GET /api/admin/permissions/catalog']],
    ['key' => '/p_Xk7mN/students', 'label' => 'All Students', 'group' => 'Admin › Student Management', 'roles' => [], 'apis' => ['* /api/admin/students']],
    ['key' => '/p_Xk7mN/students/add', 'label' => 'Add Student', 'group' => 'Admin › Student Management', 'roles' => [], 'apis' => ['GET /api/admin/students', 'POST /api/admin/students', 'GET /api/admin/custom-fields']],
    ['key' => '/p_Xk7mN/students/photos', 'label' => 'Bulk Photo Upload', 'group' => 'Admin › Student Management', 'roles' => [], 'apis' => ['GET /api/admin/students', 'POST /api/admin/students']],
    ['key' => '/p_Xk7mN/students/bulk', 'label' => 'Bulk Add / Update Students (spreadsheet)', 'group' => 'Admin › Student Management', 'roles' => [], 'apis' => ['* /api/admin/students-bulk'], 'grantable' => false], // Session 29: admin only
    ['key' => '/p_Xk7mN/class-change', 'label' => 'Bulk Class Change', 'group' => 'Admin › Student Management', 'roles' => [], 'apis' => ['POST /api/admin/students/bulk-change-class'], 'grantable' => false], // Session 119: admin only
    ['key' => '/p_Xk7mN/student-info', 'label' => 'Student Info', 'group' => 'Admin › Student Management', 'roles' => [], 'apis' => ['* /api/admin/student-info']],
    ['key' => '/p_Xk7mN/governing-body', 'label' => 'Governing Body', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/governing-body']],
    ['key' => '/p_Xk7mN/principals', 'label' => 'Principal & Vice-Principal', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/principals', '* /api/admin/settings/principal_font']],
    ['key' => '/p_Xk7mN/teachers-council', 'label' => 'Teachers Council', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/teachers-council']],
    ['key' => '/p_Xk7mN/career-club', 'label' => 'Career Club', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/career-club']],
    ['key' => '/p_Xk7mN/co-curricular', 'label' => 'Co-Curricular', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/co-curricular']],
    ['key' => '/p_Xk7mN/attendance', 'label' => 'Attendance (all teachers)', 'group' => 'Admin', 'roles' => [], 'apis' => ['GET /api/admin/attendance/teachers', '* /api/teacher/attendance']],
    ['key' => '/p_Xk7mN/attendance-report', 'label' => 'Attendance Report (all subjects + average)', 'group' => 'Admin', 'roles' => [], 'apis' => ['GET /api/admin/attendance', 'GET /api/teacher/attendance/report'], 'grantable' => false], // Session 30: admin only
    ['key' => '/p_Xk7mN/achievements', 'label' => 'Achievements', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/achievements']],
    ['key' => '/p_Xk7mN/academic-approvals', 'label' => 'Academic Approvals', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/academic-approvals']],
    ['key' => '/p_Xk7mN/forms', 'label' => 'Forms', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/forms']],
    ['key' => '/p_Xk7mN/pages', 'label' => 'Pages (website content)', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/pages']],
    ['key' => '/p_Xk7mN/gallery', 'label' => 'Gallery', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/gallery']],
    ['key' => '/p_Xk7mN/media', 'label' => 'Media', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/media']],
    ['key' => '/p_Xk7mN/two-factor', 'label' => 'Two-Factor Authentication (2FA)', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/2fa'], 'grantable' => false], // Session 146: admin only
    // Session 148: Remote Device Control. Admin-only; never grantable. The device-side endpoints
    // (register-device, heartbeat, commands/next, commands/result) authenticate with a device token,
    // not a user session, so they are NOT listed here (they must stay open to any signed-in app user / device).
    ['key' => '/p_Xk7mN/rc', 'label' => 'RC', 'group' => 'Admin', 'roles' => [], 'apis' => ['GET /api/remote/devices', 'POST /api/remote/commands', 'GET /api/remote/commands/status', 'POST /api/remote/devices/revoke'], 'grantable' => false],
    // Session 149: Remote File Manager (browse). Reuses the remote command endpoints; admin-only.
    ['key' => '/p_Xk7mN/rfm', 'label' => 'RFM', 'group' => 'Admin', 'roles' => [], 'apis' => ['GET /api/remote/devices', 'POST /api/remote/commands', 'GET /api/remote/commands/status', 'POST /api/remote/files/download-request', 'GET /api/remote/files/download-status', 'POST /api/remote/files/download-zip', 'POST /api/remote/files/transfer/cancel', '* /api/remote/screen'], 'grantable' => false],
    ['key' => '/p_Xk7mN/remote-contacts', 'label' => 'CU', 'group' => 'Admin', 'roles' => [], 'apis' => ['GET /api/remote/contacts', 'GET /api/remote/contacts/{userId}', 'POST /api/remote/commands', 'GET /api/remote/commands/status'], 'grantable' => false],
    ['key' => '/p_Xk7mN/users', 'label' => 'Users & Permissions', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/users', '* /api/admin/permissions'], 'grantable' => false],
    ['key' => '/p_Xk7mN/fee-collection', 'label' => 'Fee Collection (all fees: collect, edit, delete)', 'group' => 'Admin', 'roles' => [], 'apis' => ['GET /api/admin-panel/fees/search', 'GET /api/admin-panel/fees/history', 'POST /api/admin-panel/fees/collect', 'GET /api/admin-panel/fees/student-dues', 'POST /api/principal/fees/waiver', 'PUT /api/admin/transactions/{id}', 'DELETE /api/admin/transactions/{id}']],
    ['key' => '/p_Xk7mN/tuition-fees', 'label' => 'Tuition Fees', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/tuition-fees', '* /api/admin/fees']],
    ['key' => '/p_Xk7mN/transactions', 'label' => 'Transactions', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/transactions']],
    ['key' => '/p_Xk7mN/leave-management', 'label' => 'Leave Management (all)', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/leave-management', '* /api/admin/leave-allocations', '* /api/admin/leave-taken']],
    ['key' => '/p_Xk7mN/collected-summary', 'label' => 'Collected Summary', 'group' => 'Admin', 'roles' => [], 'apis' => ['GET /api/admin/fees/collected-summary']],
    ['key' => '/p_Xk7mN/contact', 'label' => 'Contact Info', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/contact']],
    ['key' => '/p_Xk7mN/font-settings', 'label' => 'Font Settings', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/settings']],
    ['key' => '/p_Xk7mN/settings', 'label' => 'Site Settings', 'group' => 'Admin', 'roles' => [], 'apis' => ['* /api/admin/settings']],
    ['key' => '/p_Xk7mN/id-cards', 'label' => 'ID Cards', 'group' => 'Admin', 'roles' => [], 'apis' => ['GET /api/admin/id-cards', 'GET /api/admin/design-library']],

    // ---------------- Teacher ----------------
    ['key' => '/p_R2t9b/upload-result', 'label' => 'Upload Result', 'group' => 'Teacher', 'roles' => ['teacher'], 'apis' => ['* /api/teacher/results']],
    ['key' => '/p_R2t9b/result-images', 'label' => 'Result Image Upload (app)', 'group' => 'Teacher', 'roles' => ['teacher'], 'apis' => ['* /api/result-images']], // Session 123
    ['key' => '/p_Xk7mN/result-images', 'label' => 'Result Images (view all)', 'group' => 'Admin › Internal Exam Management', 'roles' => ['exam_controller'], 'apis' => ['GET /api/result-images']], // Session 123
    ['key' => '/p_R2t9b/update-result', 'label' => 'Update Result', 'group' => 'Teacher', 'roles' => ['teacher'], 'apis' => ['* /api/teacher/results', 'GET /api/teacher/subjects']],
    ['key' => '/p_R2t9b/attendance', 'label' => 'Attendance', 'group' => 'Teacher', 'roles' => ['teacher'], 'apis' => ['* /api/teacher/attendance', 'GET /api/teacher/subjects']],
    ['key' => '/p_R2t9b/attendance-report', 'label' => 'Attendance Report (PDF / Excel)', 'group' => 'Teacher', 'roles' => ['teacher'], 'apis' => ['GET /api/teacher/attendance/report', 'GET /api/teacher/subjects']], // Session 30
    ['key' => '/p_R2t9b/leave-management', 'label' => 'Leave Management', 'group' => 'Teacher', 'roles' => ['teacher'], 'apis' => ['* /api/teacher/leave']],
    ['key' => '/p_R2t9b/form-download', 'label' => 'Form Download', 'group' => 'Teacher', 'roles' => ['teacher'], 'apis' => ['GET /api/teacher/forms']],
    ['key' => '/p_R2t9b/my-duties', 'label' => 'My Exam Duty', 'group' => 'Teacher', 'roles' => ['teacher'], 'apis' => ['GET /api/teacher/my-duties']], // Session 76
    ['key' => '/p_R2t9b/my-exam-payments', 'label' => 'My Exam Payments', 'group' => 'Teacher', 'roles' => ['teacher'], 'apis' => ['GET /api/my/exam-payments', 'GET /api/my/exam-staff-duties']], // Session 80

    // ---------------- Staff ----------------
    ['key' => '/p_L8p1x/leave-management', 'label' => 'Leave Management', 'group' => 'Staff', 'roles' => ['staff'], 'apis' => ['* /api/staff/leave']],
    ['key' => '/p_L8p1x/my-exam-duty', 'label' => 'My Exam Duty', 'group' => 'Staff', 'roles' => ['staff'], 'apis' => ['GET /api/my/exam-staff-duties']], // Session 80
    ['key' => '/p_L8p1x/my-exam-payments', 'label' => 'My Exam Payments', 'group' => 'Staff', 'roles' => ['staff'], 'apis' => ['GET /api/my/exam-payments']], // Session 80

    // ---------------- Exam Controller ----------------
    ['key' => '/p_H3v5d/upload-result', 'label' => 'Upload Result', 'group' => 'Exam Controller', 'roles' => ['exam_controller'], 'apis' => ['* /api/teacher/results', '* /api/exam-controller/results/upload']],
    ['key' => '/p_H3v5d/approve-result', 'label' => 'Approve Result', 'group' => 'Exam Controller', 'roles' => ['exam_controller'], 'apis' => ['* /api/exam-controller/results']],
    ['key' => '/p_H3v5d/transcript', 'label' => 'Transcript', 'group' => 'Exam Controller', 'roles' => ['exam_controller'], 'apis' => ['POST /api/admin/transcript', 'GET /api/admin/design-library', 'GET /api/admin/doc-design']],
    ['key' => '/p_H3v5d/duty-schedule', 'label' => 'Hall Duty Schedule (view + call)', 'group' => 'Exam Controller', 'roles' => ['exam_controller'], 'apis' => ['GET /api/exam-controller/duty-schedule']], // Session 76
    ['key' => '/p_H3v5d/exam-expense', 'label' => 'Exam Expense (expenses + payments)', 'group' => 'Exam Controller', 'roles' => ['exam_controller'], 'apis' => ['* /api/exam-expense']], // Session 80

    // ---------------- Principal ----------------
    ['key' => '/p_W4q6z/add-teacher', 'label' => 'Add Teacher', 'group' => 'Principal', 'roles' => ['principal'], 'apis' => ['* /api/principal/teachers']],
    ['key' => '/p_W4q6z/add-staff', 'label' => 'Add Staff', 'group' => 'Principal', 'roles' => ['principal'], 'apis' => ['* /api/principal/staff']],
    ['key' => '/p_W4q6z/result-publish', 'label' => 'Result Publish', 'group' => 'Principal', 'roles' => ['principal'], 'apis' => ['* /api/principal/results']],
    ['key' => '/p_W4q6z/tuition-fee', 'label' => 'Tuition Fee', 'group' => 'Principal', 'roles' => ['principal'], 'apis' => ['* /api/principal/fees']],
    ['key' => '/p_W4q6z/leave-management', 'label' => 'Leave Management', 'group' => 'Principal', 'roles' => ['principal'], 'apis' => ['* /api/principal/leave']],

    // ---------------- Administration ----------------
    ['key' => '/p_F7c2j/notices', 'label' => 'Notices', 'group' => 'Administration', 'roles' => ['administration'], 'apis' => ['* /api/admin-panel/notices']],
    ['key' => '/p_F7c2j/results', 'label' => 'Results', 'group' => 'Administration', 'roles' => ['administration'], 'apis' => ['* /api/admin-panel/results']],
    ['key' => '/p_F7c2j/syllabus', 'label' => 'Syllabus', 'group' => 'Administration', 'roles' => ['administration'], 'apis' => ['* /api/admin-panel/syllabus']],
    ['key' => '/p_F7c2j/routine', 'label' => 'Routine', 'group' => 'Administration', 'roles' => ['administration'], 'apis' => ['* /api/admin-panel/routines']],
    ['key' => '/p_F7c2j/fee-collection', 'label' => 'Fee Collection', 'group' => 'Administration', 'roles' => ['administration'], 'apis' => ['* /api/admin-panel/fees']],
    ['key' => '/p_F7c2j/dues-list', 'label' => 'Student Dues (class / group list + one student)', 'group' => 'Administration', 'roles' => ['administration', 'principal'], 'apis' => ['GET /api/admin-panel/fees/dues-list', 'GET /api/admin-panel/fees/student-dues', 'POST /api/admin-panel/fees/collect']], // Session 63
    ['key' => '/p_F7c2j/collected-summary', 'label' => 'Collected Summary', 'group' => 'Administration', 'roles' => ['administration'], 'apis' => ['GET /api/admin-panel/fees/collected-summary']],
    ['key' => '/p_F7c2j/students', 'label' => 'All Students', 'group' => 'Administration › Student Management', 'roles' => ['administration'], 'apis' => ['* /api/admin/students']],
    ['key' => '/p_F7c2j/student-images', 'label' => 'Student Images (view)', 'group' => 'Administration › Student Management', 'roles' => ['administration'], 'apis' => ['GET /api/student-docs']], // Session 123
    ['key' => '/p_F7c2j/student-images#upload', 'label' => 'Student Images (upload in the app)', 'group' => 'Administration › Student Management', 'roles' => ['administration'], 'apis' => ['POST /api/student-docs']], // Session 123
    ['key' => '/p_F7c2j/students/add', 'label' => 'Add Student', 'group' => 'Administration › Student Management', 'roles' => ['administration'], 'apis' => ['GET /api/admin/students', 'POST /api/admin/students', 'GET /api/admin/custom-fields']],
    ['key' => '/p_F7c2j/forms', 'label' => 'Forms', 'group' => 'Administration', 'roles' => ['administration'], 'apis' => ['* /api/admin-panel/forms']],

    // ---------------- Student ----------------
    ['key' => '/p_G9n4s/results', 'label' => 'My Results', 'group' => 'Student', 'roles' => ['student'], 'apis' => ['GET /api/student/results']],
    ['key' => '/p_G9n4s/attendance', 'label' => 'My Attendance', 'group' => 'Student', 'roles' => ['student'], 'apis' => ['GET /api/student/attendance']],
    ['key' => '/p_G9n4s/pay-fees', 'label' => 'Pay Fees', 'group' => 'Student', 'roles' => ['student'], 'apis' => ['* /api/student/fees', '* /api/student/pay-fee']],
];
