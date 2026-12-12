<?php
/**
 * Bulk password reset (admin only) — 2026-12-11, Session 36.
 *
 * Admin picks a user type (student / teacher / staff / any role), narrows it down (class, group,
 * session, designation, or any field = value), and picks where each user's NEW password comes from:
 * one of the user's own fields (NID, mobile, WhatsApp, student ID, …), one fixed password for all,
 * or a random password per user.
 *
 *   GET  /api/admin/password-reset/options            → types, source fields, filter values
 *   POST /api/admin/password-reset/preview            → matched users + the password each would get
 *   POST /api/admin/password-reset/apply  {user_ids}  → resets a batch (≤ 25; bcrypt is slow, the page
 *                                                       sends batches) and returns the new passwords
 *
 * The admin's own account is never touched. Frozen accounts stay frozen. No schema change.
 */

if (!function_exists('pwrTypes')) {

/** Source/filter fields per type: key => [label, SQL expression]. 'cf:<label>' keys read custom_fields JSON. */
function pwrFields(string $type): array
{
    $person = [
        'nid_number' => ['NID Number', 'p.nid_number'],
        'mobile' => ['Mobile', 'p.mobile'],
        'whatsapp_number' => ['WhatsApp Number', 'p.whatsapp_number'],
        'emergency_contact' => ['Emergency Contact', 'p.emergency_contact'],
        'email' => ['E-mail', 'COALESCE(NULLIF(p.email, \'\'), u.email)'],
        'pds_id' => ['PDS ID', 'p.pds_id'],
        'mpo_index' => ['MPO Index', 'p.mpo_index'],
        'date_of_birth' => ['Date of Birth', 'u.date_of_birth'],
        'designation' => ['Designation', 'p.designation'],
        'subject' => ['Subject', 'p.subject'],
        'blood_group' => ['Blood Group', 'p.blood_group'],
        'gender' => ['Gender', 'COALESCE(NULLIF(p.gender, \'\'), u.gender)'],
    ];
    switch ($type) {
        case 'student':
            $f = [
                'student_id' => ['Student ID', 's.student_id'],
                'registration_no' => ['Registration No', 's.registration_no'],
                'class_roll' => ['Class Roll', 's.class_roll'],
                'mobile' => ['Mobile', 's.mobile'],
                'whatsapp' => ['WhatsApp', 's.whatsapp'],
                'parent_mobile' => ['Parent Mobile', 's.parent_mobile'],
                'email' => ['E-mail', 'COALESCE(NULLIF(s.email, \'\'), u.email)'],
                'date_of_birth' => ['Date of Birth', 'COALESCE(s.date_of_birth, u.date_of_birth)'],
                'class' => ['Class', 's.class'],
                'student_group' => ['Group', 's.student_group'],
                'academic_session' => ['Session', 's.academic_session'],
                'joining_year' => ['Joining Year', 's.joining_year'],
                'section' => ['Section', 's.section'],
                'student_type' => ['Student Type', 's.student_type'],
                'optional_subject' => ['Optional Subject', 's.optional_subject'],
                'blood_group' => ['Blood Group', 's.blood_group'],
                'gender' => ['Gender', 'COALESCE(NULLIF(s.gender, \'\'), u.gender)'],
            ];
            break;
        case 'teacher':
            $f = $person + ['group' => ['Group', 'p.`group`']];
            break;
        case 'staff':
            $f = $person;
            break;
        default: // any role: only the users table
            $f = [
                'email' => ['E-mail', 'u.email'],
                'date_of_birth' => ['Date of Birth', 'u.date_of_birth'],
                'gender' => ['Gender', 'u.gender'],
            ];
    }
    // Login ID (what the user types to sign in): Student ID for students, the account e-mail otherwise.
    $f = ['login' => ['Login ID', $type === 'student' ? 's.student_id' : 'u.email']] + $f;
    // Custom (non built-in) fields the admin added for this type.
    if (in_array($type, ['student', 'teacher', 'staff'], true)) {
        try {
            $rows = Database::fetchAll("SELECT label FROM custom_entry_fields WHERE target = ? AND is_builtin = 0 ORDER BY sort_order, id", [$type]);
            foreach ($rows as $r) {
                $label = trim((string)$r['label']);
                if ($label === '') continue;
                $taken = in_array(mb_strtolower($label), array_map(fn($x) => mb_strtolower($x[0]), $f), true);
                $f['cf:' . $label] = [$taken ? "$label (custom field)" : $label, null];
            }
        } catch (Throwable $e) { /* table missing: no custom fields */ }
    }
    return $f;
}

/** Roles selectable under "Other users" (students/teachers/staff have their own types). */
function pwrRoles(): array
{
    $rows = Database::fetchAll("SELECT DISTINCT role FROM user_roles ORDER BY role");
    return array_values(array_filter(array_map(fn($r) => (string)$r['role'], $rows), fn($r) => $r !== ''));
}

/** Base FROM/JOIN + identity columns for a type. */
function pwrBase(string $type, string $role): array
{
    switch ($type) {
        case 'student':
            return ["FROM students s JOIN users u ON u.id = s.user_id",
                "u.id AS user_id, s.student_id AS ident, s.name, CONCAT_WS(' · ', s.class, s.student_group, s.academic_session) AS info, s.custom_fields, u.status", [], 's.class, s.student_group, CAST(s.class_roll AS UNSIGNED), s.student_id'];
        case 'teacher':
        case 'staff':
            $t = $type === 'teacher' ? 'teachers' : 'staff';
            return ["FROM $t p JOIN users u ON u.id = p.user_id",
                "u.id AS user_id, u.email AS ident, p.name, p.designation AS info, p.custom_fields, u.status", [], 'p.sort_order, p.name'];
        default:
            return ["FROM users u JOIN user_roles r ON r.user_id = u.id AND r.role = ?",
                "u.id AS user_id, u.email AS ident, u.name, u.default_role AS info, NULL AS custom_fields, u.status", [$role], 'u.name'];
    }
}

/** Value of one field for a fetched row (handles custom fields). */
function pwrFieldValue(array $row, string $key): string
{
    if (str_starts_with($key, 'cf:')) {
        $cf = json_decode((string)($row['custom_fields'] ?? ''), true);
        $v = is_array($cf) ? ($cf[substr($key, 3)] ?? '') : '';
        return is_scalar($v) ? trim((string)$v) : '';
    }
    return trim((string)($row['f_' . $key] ?? ''));
}

/** Turn a raw field value into a password according to the chosen format. */
function pwrFormat(string $v, string $format): string
{
    $v = preg_replace('/\s+/u', '', $v);
    if ($format === 'digits') $v = preg_replace('/\D+/', '', $v);
    if ($format === 'last6' || $format === 'last8') {
        $n = $format === 'last6' ? 6 : 8;
        $d = preg_replace('/\D+/', '', $v);
        $v = strlen($d) > $n ? substr($d, -$n) : $d;
    }
    if ($format === 'lower') $v = mb_strtolower($v);
    return (string)$v;
}

/** Parse + validate the request; returns [type, role, fields, source, format, fixed]. */
function pwrRequest(array $d): array
{
    $type = (string)($d['type'] ?? '');
    if (!in_array($type, ['student', 'teacher', 'staff', 'role'], true)) Response::validationError(['Choose a user type']);
    $role = trim((string)($d['role'] ?? ''));
    if ($type === 'role' && !in_array($role, pwrRoles(), true)) Response::validationError(['Choose a role']);
    $fields = pwrFields($type);
    $source = (string)($d['source'] ?? '');
    if (!in_array($source, ['fixed', 'random'], true) && !isset($fields[$source])) Response::validationError(['Choose where the new password comes from']);
    $format = (string)($d['format'] ?? 'as_is');
    if (!in_array($format, ['as_is', 'digits', 'last6', 'last8', 'lower'], true)) $format = 'as_is';
    $fixed = (string)($d['fixed_password'] ?? '');
    if ($source === 'fixed' && strlen($fixed) < 4) Response::validationError(['The fixed password must be at least 4 characters']);
    return [$type, $role, $fields, $source, $format, $fixed];
}

/**
 * Fetch matching users. $filters: [{field, value}] (value may be comma-separated = any of), $ids limits to
 * those user ids. Every field that is used gets selected as f_<key>.
 */
function pwrFetch(string $type, string $role, array $fields, array $filters, ?array $ids, int $selfId, array $needKeys): array
{
    [$from, $cols, $params, $order] = pwrBase($type, $role);
    $where = ['u.id <> ?']; $params[] = $selfId;
    $select = [$cols];
    foreach (array_unique($needKeys) as $k) {
        if (isset($fields[$k]) && $fields[$k][1] !== null) $select[] = $fields[$k][1] . ' AS `f_' . $k . '`';
    }
    $post = []; // custom-field filters run in PHP
    foreach ($filters as $flt) {
        $k = (string)($flt['field'] ?? '');
        $vals = array_values(array_filter(array_map('trim', explode(',', (string)($flt['value'] ?? ''))), fn($x) => $x !== ''));
        if ($k === '' || !$vals || !isset($fields[$k])) continue;
        if ($fields[$k][1] === null) { $post[] = [$k, $vals]; continue; }
        $where[] = 'TRIM(' . $fields[$k][1] . ') IN (' . implode(',', array_fill(0, count($vals), '?')) . ')';
        array_push($params, ...$vals);
    }
    if ($ids !== null) {
        if (!$ids) return [];
        $where[] = 'u.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        array_push($params, ...$ids);
    }
    $sql = 'SELECT ' . implode(', ', $select) . " $from WHERE " . implode(' AND ', $where) . " ORDER BY $order";
    $rows = Database::fetchAll($sql, $params);
    if ($post) {
        $rows = array_values(array_filter($rows, function ($r) use ($post) {
            foreach ($post as [$k, $vals]) {
                $v = mb_strtolower(pwrFieldValue($r, $k));
                if (!in_array($v, array_map('mb_strtolower', $vals), true)) return false;
            }
            return true;
        }));
    }
    return $rows;
}

function pwrFilters(array $d): array
{
    $out = [];
    foreach ((array)($d['filters'] ?? []) as $f) if (is_array($f)) $out[] = $f;
    return $out;
}

}

// GET /api/admin/password-reset/options
$router->get('/api/admin/password-reset/options', function () {
    Auth::requireRole('admin');
    $types = [];
    foreach (['student', 'teacher', 'staff', 'role'] as $t) {
        $types[$t] = array_map(fn($k, $v) => ['key' => $k, 'label' => $v[0]], array_keys(pwrFields($t)), pwrFields($t));
    }
    $distinct = fn(string $sql) => array_values(array_filter(array_map(fn($r) => trim((string)array_values($r)[0]), Database::fetchAll($sql)), fn($x) => $x !== ''));
    Response::success([
        'fields' => $types,
        'roles' => pwrRoles(),
        'values' => [
            'class' => $distinct("SELECT DISTINCT class FROM students ORDER BY class"),
            'student_group' => $distinct("SELECT DISTINCT student_group FROM students ORDER BY student_group"),
            'academic_session' => $distinct("SELECT DISTINCT academic_session FROM students ORDER BY academic_session DESC"),
            'teacher_designation' => $distinct("SELECT DISTINCT designation FROM teachers ORDER BY designation"),
            'staff_designation' => $distinct("SELECT DISTINCT designation FROM staff ORDER BY designation"),
        ],
    ]);
});

// POST /api/admin/password-reset/preview
$router->post('/api/admin/password-reset/preview', function () {
    $me = Auth::requireRole('admin');
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    [$type, $role, $fields, $source, $format, $fixed] = pwrRequest($d);
    $filters = pwrFilters($d);
    $need = array_merge([$source], array_map(fn($f) => (string)($f['field'] ?? ''), $filters));
    $rows = pwrFetch($type, $role, $fields, $filters, null, (int)$me['id'], $need);

    $out = []; $ready = 0;
    foreach ($rows as $r) {
        $pw = null; $reason = null;
        if ($source === 'fixed') $pw = $fixed;
        elseif ($source === 'random') $pw = null;
        else {
            $pw = pwrFormat(pwrFieldValue($r, $source), $format);
            if ($pw === '') { $reason = 'No ' . $fields[$source][0]; $pw = null; }
            elseif (strlen($pw) < 4) { $reason = 'Too short (' . strlen($pw) . ' chars)'; $pw = null; }
        }
        $ok = $reason === null;
        if ($ok) $ready++;
        $out[] = [
            'user_id' => (int)$r['user_id'], 'ident' => (string)$r['ident'], 'name' => (string)$r['name'],
            'info' => (string)($r['info'] ?? ''), 'status' => (string)$r['status'],
            'password' => $source === 'random' ? '(random)' : $pw, 'ok' => $ok, 'reason' => $reason,
        ];
    }
    Response::success(['users' => $out, 'total' => count($out), 'ready' => $ready]);
});

// POST /api/admin/password-reset/apply  { …same as preview…, user_ids:[≤25], must_change }
$router->post('/api/admin/password-reset/apply', function () {
    $me = Auth::requireRole('admin');
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    [$type, $role, $fields, $source, $format, $fixed] = pwrRequest($d);
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($d['user_ids'] ?? [])), fn($i) => $i > 0)));
    if (!$ids) Response::validationError(['No users selected']);
    if (count($ids) > 25) Response::validationError(['Send at most 25 users per request']);
    $mustChange = !empty($d['must_change']) ? 1 : 0;
    // Re-read from the database: only users of the chosen type/role are reset, and the password
    // always comes from the server-side value (the page never sends field values).
    $rows = pwrFetch($type, $role, $fields, [], $ids, (int)$me['id'], [$source]);

    if (function_exists('auditSetNote')) {
        try { auditSetNote('Bulk password reset (' . ($type === 'role' ? $role : $type) . ', ' . ($fields[$source][0] ?? $source) . ')'); } catch (Throwable $e) {}
    }
    $done = []; $skipped = [];
    foreach ($rows as $r) {
        if ($source === 'fixed') $pw = $fixed;
        elseif ($source === 'random') $pw = bin2hex(random_bytes(4));
        else $pw = pwrFormat(pwrFieldValue($r, $source), $format);
        if (strlen($pw) < 4) { $skipped[] = ['user_id' => (int)$r['user_id'], 'name' => $r['name'], 'reason' => 'No usable value']; continue; }
        Database::update('users', ['password_hash' => Auth::hashPassword($pw), 'must_change_password' => $mustChange], 'id = ?', ['id' => (int)$r['user_id']]);
        $done[] = ['user_id' => (int)$r['user_id'], 'ident' => (string)$r['ident'], 'name' => (string)$r['name'], 'info' => (string)($r['info'] ?? ''), 'password' => $pw];
    }
    if (function_exists('auditSetNote')) { try { auditSetNote(null); } catch (Throwable $e) {} }
    Response::success(['reset' => $done, 'skipped' => $skipped], count($done) . ' password(s) reset');
});
