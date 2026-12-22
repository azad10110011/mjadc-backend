<?php

// Bulk students from a spreadsheet (Session 29) — admin only.
//   GET  /api/admin/students-bulk/columns   every column the Add Student form has (built-in + admin custom fields),
//                                           with the allowed values (groups, subjects per group, blood groups …)
//   POST /api/admin/students-bulk           {mode: create|update, dry_run: bool, rows: [{__row, <column key>: value}]}
//        create : new students, exactly like Add Student (login = Student ID, first password = mobile, forced change).
//                 Student ID is built from HSC batch + group code + roll (same as the form) unless the sheet gives one.
//        update : matched by Student ID; only non-empty cells change; a cell with just "-" clears an optional field.
//        dry_run: validate only (nothing is written) — the page shows the result before importing.
// Rows are sent in small chunks by the page (shared-hosting time limit: each new login hashes a password).
// NOTE: the path is /students-bulk, not /students/bulk — POST /api/admin/students/{id} would swallow "bulk".

if (!function_exists('sbColumns')) {

    define('SB_BLOOD', ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-']);
    define('SB_COMPULSORY', ['Bangla', 'English', 'Information and Communications Technology']);

    /** Admin's custom student fields: built-in ones (label overrides) and added ones. */
    function sbCustomFieldRows(): array
    {
        try {
            return Database::fetchAll("SELECT * FROM custom_entry_fields WHERE target = 'student' ORDER BY sort_order, id");
        } catch (\Throwable $e) { return []; }
    }

    /** Column catalogue. key = what the page sends; label = sheet header. */
    function sbColumns(): array
    {
        $labelOf = [];
        $custom = [];
        foreach (sbCustomFieldRows() as $r) {
            if (!empty($r['is_builtin']) && !empty($r['field_key'])) { $labelOf[$r['field_key']] = $r['label']; continue; }
            $opts = array_values(array_filter(array_map('trim', explode(',', (string)($r['options'] ?? ''))), 'strlen'));
            $custom[] = [
                'key' => 'custom:' . $r['label'], 'label' => $r['label'], 'type' => $r['field_type'] ?: 'text',
                'options' => $r['field_type'] === 'yes_no' ? ['Yes', 'No'] : $opts, 'required' => (bool)$r['required'], 'custom' => true,
            ];
        }
        $L = fn($k, $d) => $labelOf[$k] ?? $d;
        $cols = [
            ['key' => 'student_id', 'label' => 'Student ID', 'type' => 'text', 'help' => 'Create: leave empty to build it from HSC batch + group + roll (like the form). Update: required — finds the student.'],
            ['key' => 'name', 'label' => $L('name', 'Name'), 'type' => 'text', 'required' => true],
            ['key' => 'father_name', 'label' => $L('father_name', "Father's Name"), 'type' => 'text'],
            ['key' => 'mother_name', 'label' => $L('mother_name', "Mother's Name"), 'type' => 'text'],
            ['key' => 'date_of_birth', 'label' => $L('date_of_birth', 'Date of Birth'), 'type' => 'date', 'help' => 'Day first: 25/12/2008, or 2008-12-25'],
            ['key' => 'gender', 'label' => $L('gender', 'Gender'), 'type' => 'dropdown', 'options' => ['Male', 'Female'], 'required' => true],
            ['key' => 'mobile', 'label' => $L('mobile', 'Mobile'), 'type' => 'text', 'required' => true, 'help' => '11 digits (01…). Also the first login password.'],
            ['key' => 'parent_mobile', 'label' => $L('parent_mobile', 'Parent Mobile'), 'type' => 'text'],
            ['key' => 'whatsapp', 'label' => $L('whatsapp', 'WhatsApp'), 'type' => 'text'],
            ['key' => 'email', 'label' => $L('email', 'Email'), 'type' => 'text'],
            ['key' => 'present_address', 'label' => $L('present_address', 'Present Address'), 'type' => 'text'],
            ['key' => 'permanent_address', 'label' => $L('permanent_address', 'Permanent Address'), 'type' => 'text'],
            ['key' => 'class', 'label' => $L('class', 'Class'), 'type' => 'dropdown', 'options' => ['11th', '12th', 'Old'], 'help' => 'Empty = 11th (create)'],
            ['key' => 'academic_session', 'label' => $L('academic_session', 'HSC Batch'), 'type' => 'text', 'required_id' => true, 'help' => 'Year, e.g. 2027'],
            ['key' => 'student_group', 'label' => $L('student_group', 'Group'), 'type' => 'dropdown', 'options' => catalogGroupNamesSafe(), 'required_id' => true],
            ['key' => 'class_roll', 'label' => $L('class_roll', 'Class Roll'), 'type' => 'text', 'required_id' => true],
            ['key' => 'section', 'label' => $L('section', 'Section'), 'type' => 'text'],
            ['key' => 'blood_group', 'label' => $L('blood_group', 'Blood Group'), 'type' => 'dropdown', 'options' => SB_BLOOD],
            ['key' => 'selective_subjects', 'label' => $L('selective_subjects', 'Selective Subjects'), 'type' => 'list', 'help' => 'Paper / subject codes (e.g. 174 175 176 177 178 179 — compulsory codes like 101 102 107 108 275 may be included, they are skipped) or names with commas: Physics, Chemistry, Biology'],
            ['key' => 'optional_subject', 'label' => $L('optional_subject', 'Optional Subject'), 'type' => 'text', 'help' => 'One subject: its codes (e.g. 265 266) or its name'],
        ];
        foreach ($cols as &$c) { $c += ['required' => false, 'required_id' => false, 'options' => [], 'custom' => false, 'help' => '']; }
        unset($c);
        foreach ($custom as $c) $cols[] = $c + ['required_id' => false, 'help' => ''];
        return $cols;
    }

    function catalogGroupNamesSafe(): array
    {
        if (function_exists('catalogGroupNames')) return catalogGroupNames();
        return ['Science', 'Business Studies', 'Humanities'];
    }

    function sbGroupCodes(): array
    {
        $out = [];
        if (function_exists('catalogGroups')) foreach (catalogGroups() as $g) $out[(string)$g['name']] = (string)($g['code'] ?? '');
        else $out = ['Science' => '1', 'Business Studies' => '2', 'Humanities' => '3'];
        return $out;
    }

    /** Subjects a student of $group can take (same list as GET /api/subjects?group=). */
    function sbSubjectsFor(string $group): array
    {
        static $cache = [];
        if (isset($cache[$group])) return $cache[$group];
        $names = $group !== ''
            ? array_merge(
                array_column(Database::fetchAll("SELECT DISTINCT name FROM subjects WHERE type IN ('public','both') AND (`group` = ? OR `group` = 'General')", [$group]), 'name'),
                array_column(Database::fetchAll("SELECT DISTINCT sp.name FROM subject_papers sp JOIN subjects s ON sp.parent_id = s.id WHERE s.type IN ('result','both') AND (s.`group` = ? OR s.`group` = 'General')", [$group]), 'name'))
            : array_merge(
                array_column(Database::fetchAll("SELECT DISTINCT name FROM subjects WHERE type IN ('public','both')"), 'name'),
                array_column(Database::fetchAll("SELECT DISTINCT sp.name FROM subject_papers sp JOIN subjects s ON sp.parent_id = s.id WHERE s.type IN ('result','both')"), 'name'));
        $names = array_values(array_unique(array_filter($names, 'strlen')));
        sort($names);
        return $cache[$group] = $names;
    }

    function sbKey(string $s): string
    {
        $s = function_exists('subjectCanonicalName') ? subjectCanonicalName(trim($s)) : trim($s);
        return mb_strtolower(preg_replace('/\s+/', ' ', $s));
    }

    function sbIsCompulsory(string $s): bool
    {
        foreach (SB_COMPULSORY as $c) if (sbKey($c) === sbKey($s)) return true;
        return false;
    }

    // ---------------------------------------------------------------- normalisers (null = invalid)

    function sbGender(string $v): ?string
    {
        $v = mb_strtolower(trim($v));
        if (in_array($v, ['male', 'm', 'boy', 'ছেলে', 'ছাত্র', 'পুরুষ'], true)) return 'male';
        if (in_array($v, ['female', 'f', 'girl', 'মেয়ে', 'ছাত্রী', 'মহিলা'], true)) return 'female';
        return null;
    }

    function sbBlood(string $v): ?string
    {
        $v = strtoupper(preg_replace('/\s+/', '', $v));
        $v = preg_replace(['/(POSITIVE|POS|\(\+\)|VE\+)$/', '/(NEGATIVE|NEG|\(-\)|VE-)$/'], ['+', '-'], $v);
        $v = str_replace(['0+', '0-'], ['O+', 'O-'], $v);
        return in_array($v, SB_BLOOD, true) ? $v : null;
    }

    /** Bangladesh mobile → 01XXXXXXXXX (Excel often drops the leading 0; +880 accepted). */
    function sbMobile(string $v): ?string
    {
        $d = preg_replace('/\D/', '', $v);
        if (strpos($d, '880') === 0 && strlen($d) === 13) $d = '0' . substr($d, 3);
        if (strlen($d) === 10 && $d[0] === '1') $d = '0' . $d;
        return preg_match('/^01\d{9}$/', $d) ? $d : null;
    }

    /** Date → Y-m-d. Day-first (25/12/2008, 25-12-2008, 25.12.2008) or ISO 2008-12-25. */
    function sbDate(string $v): ?string
    {
        $v = trim($v);
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/', $v, $m)) { $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3]; }
        elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $v, $m)) { $d = (int)$m[1]; $mo = (int)$m[2]; $y = (int)$m[3]; }
        else return null;
        if (!checkdate($mo, $d, $y) || $y < 1900 || $y > (int)date('Y')) return null;
        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    function sbClass(string $v): string
    {
        $k = mb_strtolower(trim($v));
        if (in_array($k, ['11', '11th', 'xi', 'eleven', 'first year', '1st year'], true)) return '11th';
        if (in_array($k, ['12', '12th', 'xii', 'twelve', 'second year', '2nd year'], true)) return '12th';
        if ($k === 'old') return 'Old';
        return trim($v);
    }

    function sbGroup(string $v): ?string
    {
        $k = mb_strtolower(trim($v));
        $names = catalogGroupNamesSafe();
        foreach ($names as $n) if (mb_strtolower($n) === $k) return $n;
        $hits = array_values(array_filter($names, fn($n) => strpos(mb_strtolower($n), $k) === 0));
        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * Code → subject name. Paper codes (subject_papers.code, e.g. 174, 175) map to their parent subject;
     * a subject without papers is found by its own code (subjects.code, e.g. 275). Same codes as the
     * "253_254 Accounting" labels of the Add Student form (GET /api/subjects-with-codes).
     */
    function sbCodeIndex(): array
    {
        static $idx = null;
        if ($idx !== null) return $idx;
        $idx = [];
        $subs = Database::fetchAll("SELECT id, name, code, type FROM subjects");
        $nameById = [];
        foreach ($subs as $s) $nameById[(int)$s['id']] = (string)$s['name'];
        foreach (Database::fetchAll("SELECT parent_id, code FROM subject_papers WHERE code IS NOT NULL AND code <> ''") as $p) {
            $n = $nameById[(int)$p['parent_id']] ?? null;
            if ($n === null) continue;
            foreach (preg_split('/\D+/', (string)$p['code'], -1, PREG_SPLIT_NO_EMPTY) as $t) if (!isset($idx[$t])) $idx[$t] = $n;
        }
        // public subjects first, so a shared code resolves to the subject students choose
        usort($subs, fn($a, $b) => (int)($a['type'] === 'result') <=> (int)($b['type'] === 'result'));
        foreach ($subs as $s) {
            foreach (preg_split('/\D+/', (string)$s['code'], -1, PREG_SPLIT_NO_EMPTY) as $t) if (!isset($idx[$t])) $idx[$t] = (string)$s['name'];
        }
        return $idx;
    }

    /** "174_175" / "275" label code for a subject name (for the Help sheet). */
    function sbCodesOf(string $name): string
    {
        $codes = [];
        foreach (sbCodeIndex() as $code => $n) if (sbKey($n) === sbKey($name)) $codes[] = $code;
        return implode('_', $codes);
    }

    /**
     * A Selective/Optional subjects cell → official subject names. Two ways of writing it:
     *  - codes  : "101 102 107, 108 174 175 176 177 275 178 179" — every number is looked up on its own,
     *             whatever separates them (space, comma, _ …); compulsory subjects are skipped
     *  - names  : "Physics, Chemistry, Biology" (commas / ; / | / new lines)
     */
    function sbParseSubjects(string $text, array $allowed, string $group, string $what, array &$errors): array
    {
        $out = [];
        $add = function (string $hit) use (&$out) { if (!in_array($hit, $out, true)) $out[] = $hit; };
        $where = $group !== '' ? $group : 'any group';
        if (!preg_match('/\p{L}/u', $text)) {
            $idx = sbCodeIndex();
            $unknown = [];
            $bad = [];
            foreach (preg_split('/\D+/', $text, -1, PREG_SPLIT_NO_EMPTY) as $t) {
                $n = $idx[$t] ?? ($idx[ltrim($t, '0')] ?? null);
                if ($n === null) { $unknown[$t] = true; continue; }
                if (sbIsCompulsory($n)) continue;
                $hit = sbSubject($n, $allowed);
                if ($hit) $add($hit); else $bad[$n][] = $t;
            }
            foreach ($bad as $n => $ts) $errors[] = "$what '$n' (code " . implode(', ', $ts) . ") is not a subject of $where";
            if ($unknown) $errors[] = "$what code(s) not found: " . implode(', ', array_keys($unknown)) . ' (see the subject codes in Subjects)';
            return $out;
        }
        foreach (preg_split('/\s*[,;|\n]\s*/u', $text) as $s) {
            if ($s === '' || sbIsCompulsory($s)) continue; // compulsory subjects are added automatically
            $hit = sbSubject($s, $allowed);
            if ($hit) $add($hit); else $errors[] = "$what '$s' is not a subject of $where";
        }
        return $out;
    }

    /** Match a subject name to the official spelling in $allowed (case/ICT-spelling insensitive). */
    function sbSubject(string $v, array $allowed): ?string
    {
        $k = sbKey($v);
        foreach ($allowed as $a) if (sbKey($a) === $k) return $a;
        return null;
    }

    function sbCustomValue(array $col, string $v, ?string &$err): ?string
    {
        $err = null;
        $v = trim($v);
        switch ($col['type']) {
            case 'number':
                if (!is_numeric($v)) { $err = "{$col['label']}: '$v' is not a number"; return null; }
                return $v;
            case 'date':
                $d = sbDate($v);
                if (!$d) { $err = "{$col['label']}: '$v' is not a valid date"; return null; }
                return $d;
            case 'yes_no':
            case 'dropdown':
                foreach ($col['options'] as $o) if (mb_strtolower($o) === mb_strtolower($v)) return $o;
                if ($col['type'] === 'yes_no') {
                    if (in_array(mb_strtolower($v), ['y', 'true', '1', 'হ্যাঁ'], true)) return 'Yes';
                    if (in_array(mb_strtolower($v), ['n', 'false', '0', 'না'], true)) return 'No';
                }
                if (!$col['options']) return $v;
                $err = "{$col['label']}: '$v' is not one of " . implode(', ', $col['options']);
                return null;
            default:
                return mb_substr($v, 0, 500);
        }
    }

    /**
     * Validate + normalise one sheet row.
     * Returns ['data' => students columns, 'custom' => [label => value], 'clear' => [cols], 'existing' => row|null,
     *          'student_id' => string, 'errors' => [..]]
     */
    function sbPrepareRow(array $raw, string $mode, array $cols, array &$seenIds): array
    {
        $errors = [];
        $data = [];
        $custom = [];
        $clear = [];
        $val = fn(string $k) => trim((string)($raw[$k] ?? ''));
        $byKey = [];
        foreach ($cols as $c) $byKey[$c['key']] = $c;

        $existing = null;
        $sid = $val('student_id');
        if ($mode === 'update') {
            if ($sid === '') $errors[] = 'Student ID is required to update a student';
            else {
                $existing = Database::fetch("SELECT * FROM students WHERE student_id = ?", [$sid]) ?: null;
                if (!$existing) $errors[] = "No student has Student ID $sid";
            }
        }

        // simple text columns
        foreach (['name', 'father_name', 'mother_name', 'parent_mobile', 'whatsapp', 'email', 'present_address', 'permanent_address', 'section', 'class_roll', 'academic_session'] as $k) {
            $v = $val($k);
            if ($v === '') continue;
            if ($v === '-' && $mode === 'update') { if ($k !== 'name') $clear[] = $k; continue; }
            $data[$k] = mb_substr($v, 0, $k === 'present_address' || $k === 'permanent_address' ? 500 : 150);
        }
        if (isset($data['parent_mobile'])) { $m = sbMobile($data['parent_mobile']); if ($m) $data['parent_mobile'] = $m; }
        if (isset($data['whatsapp'])) { $m = sbMobile($data['whatsapp']); if ($m) $data['whatsapp'] = $m; }
        if (isset($data['class_roll'])) {
            if (!preg_match('/^\d{1,4}$/', $data['class_roll'])) $errors[] = "Class Roll '{$data['class_roll']}' must be a number";
            else $data['class_roll'] = (string)(int)$data['class_roll'];
        }
        if (isset($data['academic_session']) && !preg_match('/^(19|20)\d{2}$/', $data['academic_session'])) {
            $errors[] = "HSC Batch '{$data['academic_session']}' must be a year like 2027";
        }
        if (isset($data['email']) && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) $errors[] = "Email '{$data['email']}' is not valid";

        if (($v = $val('mobile')) !== '') {
            $m = sbMobile($v);
            if ($m) $data['mobile'] = $m; else $errors[] = "Mobile '$v' must be an 11-digit number starting with 01";
        }
        if (($v = $val('gender')) !== '') {
            $g = sbGender($v);
            if ($g) $data['gender'] = $g; else $errors[] = "Gender '$v' must be Male or Female";
        }
        if (($v = $val('date_of_birth')) !== '') {
            if ($v === '-' && $mode === 'update') $clear[] = 'date_of_birth';
            elseif ($d = sbDate($v)) $data['date_of_birth'] = $d;
            else $errors[] = "Date of Birth '$v' is not a valid date (use 25/12/2008)";
        }
        if (($v = $val('blood_group')) !== '') {
            if ($v === '-' && $mode === 'update') $clear[] = 'blood_group';
            elseif ($b = sbBlood($v)) $data['blood_group'] = $b;
            else $errors[] = "Blood Group '$v' must be one of " . implode(', ', SB_BLOOD);
        }
        if (($v = $val('class')) !== '') $data['class'] = mb_substr(sbClass($v), 0, 50);
        if (($v = $val('student_group')) !== '') {
            $g = sbGroup($v);
            if ($g) $data['student_group'] = $g; else $errors[] = "Group '$v' must be one of " . implode(', ', catalogGroupNamesSafe());
        }

        // subjects — checked against the student's (new or current) group
        $group = $data['student_group'] ?? ($existing['student_group'] ?? '');
        $allowed = sbSubjectsFor((string)$group);
        $selRaw = $val('selective_subjects');
        if ($selRaw !== '') {
            if ($selRaw === '-' && $mode === 'update') $clear[] = 'selective_subjects';
            else {
                $sel = sbParseSubjects($selRaw, $allowed, (string)$group, 'Selective subject', $errors);
                $data['selective_subjects'] = json_encode($sel, JSON_UNESCAPED_UNICODE);
            }
        }
        if (($v = $val('optional_subject')) !== '') {
            if ($v === '-' && $mode === 'update') $clear[] = 'optional_subject';
            else {
                $optErr = [];
                $opt = sbParseSubjects($v, $allowed, (string)$group, 'Optional subject', $optErr);
                $hit = null;
                if ($optErr) $errors = array_merge($errors, $optErr);
                elseif (count($opt) > 1) $errors[] = "Optional subject must be ONE subject — '$v' gives " . implode(', ', $opt);
                elseif (!$opt) $errors[] = "Optional subject '$v' is not a subject of " . ($group ?: 'any group');
                else $hit = $opt[0];
                if ($hit) {
                    $data['optional_subject'] = $hit;
                    $selNow = isset($data['selective_subjects']) ? json_decode($data['selective_subjects'], true)
                        : (json_decode((string)($existing['selective_subjects'] ?? '[]'), true) ?: []);
                    if (is_array($selNow) && in_array($hit, $selNow, true)) $errors[] = "Optional subject '$hit' is also a selective subject";
                }
            }
        }

        // admin custom fields
        foreach ($cols as $c) {
            if (empty($c['custom'])) continue;
            $v = $val($c['key']);
            if ($v === '') continue;
            if ($v === '-' && $mode === 'update') { $custom[$c['label']] = ''; continue; }
            $e = null;
            $cv = sbCustomValue($c, $v, $e);
            if ($e) $errors[] = $e; else $custom[$c['label']] = $cv;
        }

        if ($mode === 'create') {
            $data['class'] = $data['class'] ?? '11th';
            foreach (['name' => 'Name', 'mobile' => 'Mobile', 'gender' => 'Gender'] as $k => $label) {
                if (!isset($data[$k]) && $val($k) === '') $errors[] = "$label is required";
            }
            foreach ($cols as $c) {
                if (!empty($c['custom']) && $c['required'] && !isset($custom[$c['label']])) $errors[] = "{$c['label']} is required";
            }
            if ($sid === '') {
                $codes = sbGroupCodes();
                $yy = isset($data['academic_session']) ? substr($data['academic_session'], -2) : '';
                $gc = isset($data['student_group']) ? ($codes[$data['student_group']] ?? '') : '';
                $roll = isset($data['class_roll']) ? str_pad($data['class_roll'], 3, '0', STR_PAD_LEFT) : '';
                if ($yy === '' || $roll === '' || $gc === '') {
                    $errors[] = 'Student ID is empty: give HSC Batch, Group and Class Roll (or a Student ID)';
                } else {
                    $sid = $yy . $gc . $roll;
                }
            } elseif (!preg_match('/^[A-Za-z0-9_-]{3,20}$/', $sid)) {
                $errors[] = "Student ID '$sid' may contain only letters and numbers (max 20)";
            }
            if ($sid !== '') {
                if (Database::fetch("SELECT id FROM students WHERE student_id = ?", [$sid])) $errors[] = "Student ID $sid already exists";
                elseif (Database::fetch("SELECT id FROM users WHERE email = ?", [$sid])) $errors[] = "A login named $sid already exists";
            }
        }
        if ($sid !== '') {
            if (isset($seenIds[$sid])) $errors[] = "Student ID $sid is repeated in this file (row {$seenIds[$sid]})";
            else $seenIds[$sid] = (int)($raw['__row'] ?? 0);
        }

        return ['data' => $data, 'custom' => $custom, 'clear' => array_values(array_unique($clear)), 'existing' => $existing, 'student_id' => $sid, 'errors' => $errors];
    }

    function sbCreate(array $p): int
    {
        $d = $p['data'];
        securityEnsureSchema();
        $userId = Database::insert('users', [
            'name' => $d['name'], 'email' => $p['student_id'], 'password_hash' => Auth::hashPassword($d['mobile']),
            'must_change_password' => 1, 'gender' => $d['gender'], 'date_of_birth' => $d['date_of_birth'] ?? null,
        ]);
        try {
            Database::insert('user_roles', ['user_id' => $userId, 'role' => 'student']);
            $maxSort = Database::fetch("SELECT COALESCE(MAX(sort_order), 0) + 1 AS next FROM students");
            $row = [
                'user_id' => $userId, 'student_id' => $p['student_id'], 'name' => $d['name'],
                'father_name' => $d['father_name'] ?? null, 'mother_name' => $d['mother_name'] ?? null,
                'date_of_birth' => $d['date_of_birth'] ?? null, 'class' => $d['class'], 'section' => $d['section'] ?? null,
                'joining_year' => date('Y'), 'mobile' => $d['mobile'], 'email' => $d['email'] ?? null, 'gender' => $d['gender'],
                'parent_mobile' => $d['parent_mobile'] ?? null, 'whatsapp' => $d['whatsapp'] ?? null,
                'address' => $d['present_address'] ?? null, 'present_address' => $d['present_address'] ?? null,
                'permanent_address' => $d['permanent_address'] ?? null, 'student_group' => $d['student_group'] ?? null,
                'blood_group' => $d['blood_group'] ?? null, 'academic_session' => $d['academic_session'] ?? null,
                'class_roll' => $d['class_roll'] ?? null,
                'compulsory_subjects' => json_encode(SB_COMPULSORY, JSON_UNESCAPED_UNICODE),
                'selective_subjects' => $d['selective_subjects'] ?? json_encode([]),
                'optional_subject' => $d['optional_subject'] ?? null,
                'custom_fields' => $p['custom'] ? json_encode($p['custom'], JSON_UNESCAPED_UNICODE) : null,
                'sort_order' => $maxSort['next'],
            ];
            return (int)Database::insert('students', function_exists('subjectNormalizeStudentRow') ? subjectNormalizeStudentRow($row) : $row);
        } catch (\Throwable $e) {
            // don't leave a login without a student record
            Database::query("DELETE FROM user_roles WHERE user_id = ?", [$userId]);
            Database::query("DELETE FROM users WHERE id = ?", [$userId]);
            throw $e;
        }
    }

    /** Work out (and unless $dry, apply) an update; returns the list of columns that really change. */
    function sbUpdate(array $p, bool $dry = false): array
    {
        $ex = $p['existing'];
        $upd = [];
        foreach ($p['data'] as $k => $v) {
            if ($k === 'selective_subjects') { // compare as lists, not JSON text
                $old = json_decode((string)($ex[$k] ?? '[]'), true);
                if (is_string($old)) $old = json_decode($old, true);
                if ((is_array($old) ? $old : []) !== json_decode($v, true)) $upd[$k] = $v;
                continue;
            }
            if ((string)($ex[$k] ?? '') !== (string)$v) $upd[$k] = $v;
        }
        foreach ($p['clear'] as $k) if (($ex[$k] ?? null) !== null && (string)$ex[$k] !== '') $upd[$k] = $k === 'selective_subjects' ? json_encode([]) : null;
        if (isset($upd['present_address']) || in_array('present_address', $p['clear'], true)) $upd['address'] = $upd['present_address'] ?? null;
        if ($p['custom']) {
            $cf = json_decode((string)($ex['custom_fields'] ?? ''), true);
            $cf = is_array($cf) ? $cf : [];
            $before = $cf;
            foreach ($p['custom'] as $label => $v) { if ($v === '') unset($cf[$label]); else $cf[$label] = $v; }
            if ($cf != $before) $upd['custom_fields'] = json_encode($cf, JSON_UNESCAPED_UNICODE);
        }
        if (!$upd || $dry) return array_keys($upd);
        Database::update('students', function_exists('subjectNormalizeStudentRow') ? subjectNormalizeStudentRow($upd) : $upd, 'id = ?', [(int)$ex['id']]);
        // keep the login account in step
        $u = [];
        if (isset($upd['name'])) $u['name'] = $upd['name'];
        if (isset($upd['gender'])) $u['gender'] = $upd['gender'];
        if (array_key_exists('date_of_birth', $upd)) $u['date_of_birth'] = $upd['date_of_birth'];
        if ($u && !empty($ex['user_id'])) Database::update('users', $u, 'id = ?', [(int)$ex['user_id']]);
        return array_keys($upd);
    }

    function sbRequireAdmin(): array
    {
        $user = Auth::requireRole('admin');
        // requireRole() also admits users whose permissions cover the URL; bulk changes stay admin-only
        if (!Permissions::adminFeature($user, '/p_Xk7mN/students/bulk')) Response::forbidden('Only an admin can import students in bulk.');
        return $user;
    }
}

// GET /api/admin/students-bulk/columns
$router->get('/api/admin/students-bulk/columns', function () {
    sbRequireAdmin();
    $groups = catalogGroupNamesSafe();
    $subjects = [];
    // "174_175 Physics" — the same code + name labels as the Add Student form
    $label = function (string $s) { $c = sbCodesOf($s); return ($c !== '' ? $c . ' ' : '') . $s; };
    foreach ($groups as $g) $subjects[$g] = array_values(array_map($label, array_filter(sbSubjectsFor($g), fn($s) => !sbIsCompulsory($s))));
    $compulsory = array_map($label, SB_COMPULSORY);
    Response::success([
        'columns' => sbColumns(), 'groups' => $groups, 'group_codes' => sbGroupCodes(), 'blood_groups' => SB_BLOOD,
        'subjects_by_group' => $subjects, 'compulsory' => $compulsory,
    ]);
});

// POST /api/admin/students-bulk {mode, dry_run, rows}
$router->post('/api/admin/students-bulk', function () {
    sbRequireAdmin();
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $mode = ($body['mode'] ?? '') === 'update' ? 'update' : 'create';
    $dry = !empty($body['dry_run']);
    $rows = is_array($body['rows'] ?? null) ? $body['rows'] : [];
    if (!$rows) Response::validationError(['rows' => 'No rows to import']);
    if (count($rows) > 300) Response::validationError(['rows' => 'Send at most 300 rows at a time']);
    @set_time_limit(120);

    $cols = sbColumns();
    // IDs already used earlier in the same file (sent by the page for chunked imports)
    $seen = [];
    foreach ((array)($body['seen_ids'] ?? []) as $id => $rowNo) if (is_string($id) || is_int($id)) $seen[(string)$id] = (int)$rowNo;

    $results = [];
    foreach ($rows as $raw) {
        if (!is_array($raw)) continue;
        $rowNo = (int)($raw['__row'] ?? 0);
        $p = sbPrepareRow($raw, $mode, $cols, $seen);
        $res = ['row' => $rowNo, 'student_id' => $p['student_id'], 'name' => $p['data']['name'] ?? ($p['existing']['name'] ?? ''), 'errors' => $p['errors'], 'changes' => []];
        if ($p['errors']) { $res['status'] = 'error'; $results[] = $res; continue; }
        if ($mode === 'update') {
            try {
                $changes = sbUpdate($p, $dry);
                $res['status'] = $changes ? ($dry ? 'will_update' : 'updated') : 'no_change';
                $res['changes'] = $changes;
            } catch (\Throwable $e) { $res['status'] = 'error'; $res['errors'][] = 'Could not save: ' . $e->getMessage(); }
        } else {
            if ($dry) $res['status'] = 'will_create';
            else {
                try { sbCreate($p); $res['status'] = 'created'; }
                catch (\Throwable $e) { $res['status'] = 'error'; $res['errors'][] = 'Could not save: ' . $e->getMessage(); }
            }
        }
        $results[] = $res;
    }
    Response::success(['results' => $results, 'seen_ids' => (object)$seen]);
});
