<?php

// Student ↔ Teacher messaging (Session 27).
//  - A student sees the teachers of HIS subjects ("My Teachers"). Which teacher details are shown is chosen
//    by admin (setting "msg_teacher_fields"); the teacher's name is always shown.
//  - A student can start a conversation with a teacher of one of his subjects.
//    Session 32: a teacher can also start one, or send the same message to many of HIS students at once
//    (one message per student conversation; "My Students" page). Both sides can send text, photo, video, voice.
//  - Only admin (and the two participants) can read a conversation. Admin can remove any message,
//    delete a whole conversation, and freeze messaging for one user, for all students, all teachers or everyone.
//    A frozen user can still READ their conversations but cannot send.
//  - Files are private (uploads/private/messages) and sent only through GET /api/messages/file/{id}.
// Fixed paths are registered before /{id} paths (the router takes the first match).

if (!function_exists('msgEnsureSchema')) {

    define('MSG_MAX_TEXT', 2000);
    define('MSG_LIMIT_MB', ['image' => 8, 'video' => 25, 'audio' => 10]);
    define('MSG_RATE_PER_HOUR', 60);
    // who may message each other in "Staff Messages" (any of these roles, active login)
    define('MSG_STAFF_ROLES', ['teacher', 'staff', 'principal', 'administration', 'exam_controller']);

    function msgEnsureSchema(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        Database::query(
            "CREATE TABLE IF NOT EXISTS msg_threads (
                id INT AUTO_INCREMENT PRIMARY KEY,
                student_user_id INT NOT NULL,
                teacher_user_id INT NOT NULL,
                subject VARCHAR(150) NULL,
                last_message_at TIMESTAMP NULL DEFAULT NULL,
                last_preview VARCHAR(160) NULL,
                student_last_read INT NOT NULL DEFAULT 0,
                teacher_last_read INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_msg_pair (student_user_id, teacher_user_id),
                KEY idx_msg_teacher (teacher_user_id),
                KEY idx_msg_last (last_message_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        Database::query(
            "CREATE TABLE IF NOT EXISTS msg_messages (
                id INT AUTO_INCREMENT PRIMARY KEY,
                thread_id INT NOT NULL,
                sender_user_id INT NOT NULL,
                sender_role VARCHAR(10) NOT NULL,
                kind VARCHAR(10) NOT NULL DEFAULT 'text',
                body TEXT NULL,
                file_path VARCHAR(255) NULL,
                file_mime VARCHAR(100) NULL,
                file_size INT NULL,
                duration_sec INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                deleted_at TIMESTAMP NULL DEFAULT NULL,
                deleted_by INT NULL,
                KEY idx_msg_thread (thread_id, id),
                KEY idx_msg_sender (sender_user_id, created_at),
                CONSTRAINT fk_msg_thread FOREIGN KEY (thread_id) REFERENCES msg_threads(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        Database::query(
            "CREATE TABLE IF NOT EXISTS msg_freezes (
                user_id INT PRIMARY KEY,
                reason VARCHAR(255) NULL,
                frozen_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        // Session 32: messages sent to many students at once share a broadcast_id (= first message id)
        if (!Database::fetch("SHOW COLUMNS FROM msg_messages LIKE 'broadcast_id'")) {
            Database::query("ALTER TABLE msg_messages ADD COLUMN broadcast_id INT NULL DEFAULT NULL, ADD KEY idx_msg_broadcast (broadcast_id)");
        }
        // Session 38: teacher/staff ↔ teacher/staff conversations (thread_type 'staff'). The pair is stored
        // smaller user id in student_user_id, larger in teacher_user_id; 'st' = student ↔ teacher.
        if (!Database::fetch("SHOW COLUMNS FROM msg_threads LIKE 'thread_type'")) {
            Database::query(
                "ALTER TABLE msg_threads ADD COLUMN thread_type VARCHAR(10) NOT NULL DEFAULT 'st' AFTER id,
                 DROP INDEX uq_msg_pair, ADD UNIQUE KEY uq_msg_pair (thread_type, student_user_id, teacher_user_id),
                 ADD KEY idx_msg_student (student_user_id)"
            );
        }
    }

    // ---------------------------------------------------------------- settings

    /** Teacher details admin may show to students. key => [label, teachers column]. Name is always shown. */
    function msgTeacherFieldCatalog(): array
    {
        $all = [
            'photo' => ['Photo', 'photo_path'],
            'designation' => ['Designation', 'designation'],
            'subject' => ['Subject', 'subject'],
            'group' => ['Department / group', 'group'],
            'mobile' => ['Mobile', 'mobile'],
            'whatsapp' => ['WhatsApp', 'whatsapp_number'],
            'email' => ['Email', 'email'],
            'gender' => ['Gender', 'gender'],
            'joining_date' => ['Joining date', 'joining_date'],
            'blood_group' => ['Blood group', 'blood_group'],
            'name_bangla' => ['Name (Bangla)', 'name_bangla'],
        ];
        static $cols = null;
        if ($cols === null) {
            $cols = [];
            try { foreach (Database::fetchAll("SHOW COLUMNS FROM teachers") as $c) $cols[$c['Field']] = true; } catch (\Throwable $e) {}
        }
        // only offer what really exists in this database
        return array_filter($all, fn($v) => !$cols || isset($cols[$v[1]]));
    }

    function msgSettingGet(string $key)
    {
        $r = Database::fetch("SELECT setting_value FROM site_settings WHERE setting_key = ?", [$key]);
        if (!$r) return null;
        $v = json_decode((string)$r['setting_value'], true);
        return $v;
    }

    function msgSettingSet(string $key, $value, int $by): void
    {
        Database::query(
            "INSERT INTO site_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)",
            [$key, json_encode($value, JSON_UNESCAPED_UNICODE), $by]
        );
    }

    /** Selected teacher fields (keys of msgTeacherFieldCatalog). Default: photo, designation, subject. */
    function msgTeacherFields(): array
    {
        $cat = msgTeacherFieldCatalog();
        $v = msgSettingGet('msg_teacher_fields');
        $list = is_array($v) ? $v : ['photo', 'designation', 'subject'];
        return array_values(array_filter($list, fn($k) => is_string($k) && isset($cat[$k])));
    }

    /** Bytes from a php.ini size like "64M" (0 = unlimited / unknown). */
    function msgIniBytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') return 0;
        $n = (float)$v;
        $u = strtolower(substr($v, -1));
        $mul = ['g' => 1073741824, 'm' => 1048576, 'k' => 1024][$u] ?? 1;
        return (int)($n * $mul);
    }

    /** What this server accepts per request, in MB (smaller of upload_max_filesize / post_max_size; 0 = no cap known). */
    function msgServerMaxMb(): float
    {
        $caps = array_filter([msgIniBytes((string)ini_get('upload_max_filesize')), msgIniBytes((string)ini_get('post_max_size'))]);
        return $caps ? round(min($caps) / 1048576, 1) : 0;
    }

    /** Admin-set photo / video size limits in MB, per sender side. Defaults = the old fixed limits. */
    function msgLimits(): array
    {
        $v = msgSettingGet('msg_limits');
        $v = is_array($v) ? $v : [];
        $out = [];
        foreach (['teacher', 'student'] as $side) {
            $s = is_array($v[$side] ?? null) ? $v[$side] : [];
            $out[$side] = [
                'image' => msgClampMb($s['image'] ?? MSG_LIMIT_MB['image'], 100),
                'video' => msgClampMb($s['video'] ?? MSG_LIMIT_MB['video'], 2048),
            ];
        }
        return $out;
    }

    function msgClampMb($v, int $max): float
    {
        $n = is_numeric($v) ? (float)$v : 1;
        return round(max(0.5, min($max, $n)), 1);
    }

    /** Limit in MB for one sender side + kind (voice messages keep the fixed limit). */
    function msgLimitMb(string $side, string $kind): float
    {
        if ($kind === 'audio') return MSG_LIMIT_MB['audio'];
        return msgLimits()[$side === 'teacher' ? 'teacher' : 'student'][$kind] ?? MSG_LIMIT_MB[$kind] ?? 10;
    }

    function msgFmtMb(float $mb): string
    {
        return rtrim(rtrim(number_format($mb, 1, '.', ''), '0'), '.') . ' MB';
    }

    /** Global freeze switches: {all, students, teachers}. */
    function msgGlobalFreeze(): array
    {
        $v = msgSettingGet('msg_freeze');
        $v = is_array($v) ? $v : [];
        return ['all' => !empty($v['all']), 'students' => !empty($v['students']), 'teachers' => !empty($v['teachers'])];
    }

    /** Why this user may not send right now (null = may send). $side = 'student' | 'teacher'. */
    function msgFrozenReason(array $user, string $side): ?string
    {
        $g = msgGlobalFreeze();
        if ($g['all']) return 'Messaging is turned off by the admin for now.';
        if ($side === 'student' && $g['students']) return 'Messaging is turned off for students by the admin for now.';
        if ($side === 'teacher' && $g['teachers']) return 'Messaging is turned off for teachers by the admin for now.';
        $f = Database::fetch("SELECT reason FROM msg_freezes WHERE user_id = ?", [(int)$user['id']]);
        if ($f) return 'Your messaging has been frozen by the admin' . ($f['reason'] ? ': ' . $f['reason'] : '.');
        return null;
    }

    // ---------------------------------------------------------------- subjects

    function msgSameSubject(?string $a, ?string $b): bool
    {
        if (!$a || !$b) return false;
        if (function_exists('teacherResultSameSubject')) return teacherResultSameSubject($a, $b);
        $n = fn($s) => mb_strtolower(trim(function_exists('subjectCanonicalName') ? subjectCanonicalName($s) : $s));
        return $n($a) === $n($b);
    }

    /** The subject names a student takes (compulsory + selective + optional). */
    function msgStudentSubjects(array $st): array
    {
        $out = [];
        $add = function ($v) use (&$out) {
            if (!is_string($v) || trim($v) === '') return;
            foreach ($out as $o) if (msgSameSubject($o, $v)) return;
            $out[] = trim($v);
        };
        $comp = json_decode((string)($st['compulsory_subjects'] ?? ''), true);
        if (!is_array($comp) || !$comp) {
            $comp = ['Bangla', 'English', defined('SUBJECT_ICT') ? SUBJECT_ICT : 'Information and Communications Technology'];
        }
        foreach ($comp as $c) $add($c);
        $sel = json_decode((string)($st['selective_subjects'] ?? ''), true);
        if (is_array($sel)) foreach ($sel as $s) $add($s);
        $add((string)($st['optional_subject'] ?? ''));
        return $out;
    }

    function msgStudentRow(int $userId): ?array
    {
        return Database::fetch("SELECT * FROM students WHERE user_id = ? ORDER BY id DESC LIMIT 1", [$userId]) ?: null;
    }

    /**
     * Teachers (with an active login) who teach one of this student's subjects.
     * Returns rows of the teachers table + 'matched' => [student subject names].
     */
    function msgSubjectTeachers(array $st): array
    {
        $subs = msgStudentSubjects($st);
        if (!$subs) return [];
        $teachers = Database::fetchAll(
            "SELECT t.* FROM teachers t
             JOIN users u ON u.id = t.user_id AND u.status = 'active'
             WHERE EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id = t.user_id AND ur.role = 'teacher')
             ORDER BY t.sort_order, t.name"
        );
        $taught = [];
        foreach (Database::fetchAll("SELECT teacher_id, subject FROM teacher_subjects WHERE type = 'public'") as $r) {
            $taught[(int)$r['teacher_id']][] = (string)$r['subject'];
        }
        $out = [];
        foreach ($teachers as $t) {
            $ts = $taught[(int)$t['id']] ?? [];
            if (!empty($t['subject'])) $ts[] = (string)$t['subject'];
            $matched = [];
            foreach ($subs as $s) {
                foreach ($ts as $x) if (msgSameSubject($x, $s)) { $matched[] = $s; break; }
            }
            if ($matched) { $t['matched'] = $matched; $out[] = $t; }
        }
        return $out;
    }

    /** Is $teacherUserId a teacher of one of this student's subjects? Returns the matched subjects. */
    function msgTeacherOfStudent(array $st, int $teacherUserId): ?array
    {
        foreach (msgSubjectTeachers($st) as $t) if ((int)$t['user_id'] === $teacherUserId) return $t['matched'];
        return null;
    }

    /** The subjects a teacher teaches (same rule as msgSubjectTeachers: public subjects + teachers.subject). */
    function msgTeacherTaught(int $teacherUserId): array
    {
        $t = Database::fetch("SELECT id, subject FROM teachers WHERE user_id = ? LIMIT 1", [$teacherUserId]);
        if (!$t) return [];
        $out = array_column(Database::fetchAll("SELECT subject FROM teacher_subjects WHERE teacher_id = ? AND type = 'public'", [(int)$t['id']]), 'subject');
        if (!empty($t['subject'])) $out[] = (string)$t['subject'];
        return array_values(array_unique(array_filter(array_map('strval', $out), fn($x) => trim($x) !== '')));
    }

    /** Which of the student's subjects this teacher teaches ([] = none). */
    function msgMatchedFor(array $st, array $taught): array
    {
        $m = [];
        foreach (msgStudentSubjects($st) as $s) {
            foreach ($taught as $x) if (msgSameSubject($x, $s)) { $m[] = $s; break; }
        }
        return $m;
    }

    /** A teacher's students in a class (optionally one subject), with login + conversation info. */
    function msgTeacherStudents(int $teacherUserId, string $class, string $subject = ''): array
    {
        $taught = msgTeacherTaught($teacherUserId);
        if (!$taught) return [];
        $rows = Database::fetchAll(
            "SELECT s.id, s.user_id, s.student_id, s.name, s.class, s.class_roll, s.student_group, s.gender, s.academic_session,
                    s.photo_path, s.compulsory_subjects, s.selective_subjects, s.optional_subject,
                    (u.id IS NOT NULL AND u.status = 'active') AS can_message
             FROM students s LEFT JOIN users u ON u.id = s.user_id
             WHERE s.class = ? ORDER BY s.student_id",
            [$class]
        );
        $out = [];
        foreach ($rows as $r) {
            $m = msgMatchedFor($r, $taught);
            if (!$m) continue;
            if ($subject !== '') {
                $hit = false;
                foreach ($m as $x) if (msgSameSubject($x, $subject)) { $hit = true; break; }
                if (!$hit) continue;
            }
            unset($r['compulsory_subjects'], $r['selective_subjects'], $r['optional_subject']);
            $r['id'] = (int)$r['id']; $r['user_id'] = $r['user_id'] !== null ? (int)$r['user_id'] : null;
            $r['can_message'] = (bool)(int)$r['can_message'];
            $r['subjects'] = $m;
            $out[] = $r;
        }
        return $out;
    }

    /** Thread id for (student, teacher), created when missing. */
    function msgEnsureThread(int $studentUid, int $teacherUid, array $matched): int
    {
        $t = Database::fetch("SELECT id FROM msg_threads WHERE thread_type = 'st' AND student_user_id = ? AND teacher_user_id = ?", [$studentUid, $teacherUid]);
        if ($t) return (int)$t['id'];
        return (int)Database::insert('msg_threads', [
            'student_user_id' => $studentUid, 'teacher_user_id' => $teacherUid, 'subject' => mb_substr(implode(', ', $matched), 0, 150),
        ]);
    }

    // ---------------------------------------------------------------- staff ↔ staff (Session 38)

    function msgIsStaff(array $user): bool
    {
        return (bool)array_intersect(MSG_STAFF_ROLES, (array)($user['roles'] ?? []));
    }

    /** Active teachers / staff (any MSG_STAFF_ROLES role), keyed by user id. $only = limit to these ids. */
    function msgColleagues(int $exceptUid, ?array $only = null): array
    {
        $roles = MSG_STAFF_ROLES;
        $p = $roles;
        $sql = "SELECT u.id, u.name, GROUP_CONCAT(DISTINCT ur.role) AS roles,
                       (SELECT t.designation FROM teachers t WHERE t.user_id = u.id LIMIT 1) AS t_desig,
                       (SELECT t.subject FROM teachers t WHERE t.user_id = u.id LIMIT 1) AS t_subject,
                       (SELECT t.photo_path FROM teachers t WHERE t.user_id = u.id LIMIT 1) AS t_photo,
                       (SELECT t.name FROM teachers t WHERE t.user_id = u.id LIMIT 1) AS t_name,
                       (SELECT sf.designation FROM staff sf WHERE sf.user_id = u.id LIMIT 1) AS s_desig,
                       (SELECT sf.photo_path FROM staff sf WHERE sf.user_id = u.id LIMIT 1) AS s_photo,
                       (SELECT sf.name FROM staff sf WHERE sf.user_id = u.id LIMIT 1) AS s_name,
                       (SELECT t.mobile FROM teachers t WHERE t.user_id = u.id LIMIT 1) AS t_mobile,
                       (SELECT sf.mobile FROM staff sf WHERE sf.user_id = u.id LIMIT 1) AS s_mobile
                FROM users u JOIN user_roles ur ON ur.user_id = u.id AND ur.role IN (" . implode(',', array_fill(0, count($roles), '?')) . ")
                WHERE u.status = 'active' AND u.id <> ?";
        $p[] = $exceptUid;
        if ($only !== null) {
            if (!$only) return [];
            $sql .= " AND u.id IN (" . implode(',', array_fill(0, count($only), '?')) . ")";
            $p = array_merge($p, $only);
        }
        $sql .= " GROUP BY u.id, u.name";
        $out = [];
        foreach (Database::fetchAll($sql, $p) as $r) {
            $rl = array_values(array_filter(explode(',', (string)$r['roles'])));
            $out[(int)$r['id']] = [
                'user_id' => (int)$r['id'],
                'name' => (string)($r['t_name'] ?: ($r['s_name'] ?: $r['name'])),
                'kind' => in_array('teacher', $rl, true) ? 'teacher' : 'staff',
                'roles' => $rl,
                'designation' => $r['t_desig'] ?: $r['s_desig'],
                'subject' => $r['t_subject'],
                'photo_path' => $r['t_photo'] ?: $r['s_photo'],
                'mobile' => $r['t_mobile'] ?: $r['s_mobile'], // Session 66: for the call button
            ];
        }
        uasort($out, fn($a, $b) => [$a['kind'] === 'teacher' ? 0 : 1, mb_strtolower($a['name'])] <=> [$b['kind'] === 'teacher' ? 0 : 1, mb_strtolower($b['name'])]);
        return $out;
    }

    /** Staff thread id for two users (created when missing). */
    function msgEnsureStaffThread(int $a, int $b): int
    {
        [$lo, $hi] = $a < $b ? [$a, $b] : [$b, $a];
        $t = Database::fetch("SELECT id FROM msg_threads WHERE thread_type = 'staff' AND student_user_id = ? AND teacher_user_id = ?", [$lo, $hi]);
        if ($t) return (int)$t['id'];
        return (int)Database::insert('msg_threads', ['thread_type' => 'staff', 'student_user_id' => $lo, 'teacher_user_id' => $hi, 'subject' => null]);
    }

    /** Messages sent in the last hour (a message to many students counts once). */
    function msgSentLastHour(int $uid): int
    {
        $r = Database::fetch(
            "SELECT COUNT(DISTINCT COALESCE(broadcast_id, -id)) AS n FROM msg_messages
             WHERE sender_user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)",
            [$uid]
        );
        return (int)($r['n'] ?? 0);
    }

    /** A broadcast shares one file between many messages: delete it only when no live message still uses it. */
    function msgDeleteFileIfUnused(?string $path, int $exceptMessageId = 0, int $exceptThreadId = 0): void
    {
        if (!$path) return;
        $other = Database::fetch(
            "SELECT id FROM msg_messages WHERE file_path = ? AND deleted_at IS NULL AND id <> ? AND thread_id <> ? LIMIT 1",
            [$path, $exceptMessageId, $exceptThreadId]
        );
        if (!$other) privateDelete($path);
    }

    /** Validate + store the posted message (kind/body/file/duration). Returns the columns to insert. */
    function msgReadPosted(int $uid, string $side): array
    {
        $kind = (string)($_POST['kind'] ?? 'text');
        if (!in_array($kind, ['text', 'image', 'video', 'audio'], true)) Response::validationError(['kind' => 'Unknown message type']);
        $body = trim((string)($_POST['body'] ?? ''));
        if (mb_strlen($body) > MSG_MAX_TEXT) Response::validationError(['body' => 'Message is too long (max ' . MSG_MAX_TEXT . ' characters)']);
        if ($kind === 'text' && $body === '') Response::validationError(['body' => 'Write a message']);
        $path = null; $mime = null; $size = null;
        if ($kind === 'image') {
            $imgFile = $_FILES['file'] ?? null;
            $imgLimit = msgLimitMb($side, 'image');
            if ($imgFile && ($imgFile['error'] ?? 0) === UPLOAD_ERR_OK && (int)$imgFile['size'] > $imgLimit * 1048576) {
                Response::validationError(['file' => 'Photo must be ' . msgFmtMb($imgLimit) . ' or smaller']);
            }
            $path = privateSaveImage($imgFile, 'messages', 'u' . $uid, (int)ceil(max($imgLimit, 1)));
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'image/jpeg';
            $size = (int)($_FILES['file']['size'] ?? 0);
        } elseif ($kind === 'video' || $kind === 'audio') {
            [$path, $mime, $size] = msgSaveMedia($_FILES['file'] ?? null, $kind, $uid, msgLimitMb($side, $kind));
        }
        $duration = isset($_POST['duration']) && $_POST['duration'] !== '' ? max(0, min(36000, (int)$_POST['duration'])) : null;
        return [
            'kind' => $kind, 'body' => $body !== '' ? $body : null,
            'file_path' => $path, 'file_mime' => $mime, 'file_size' => $size, 'duration_sec' => $duration,
        ];
    }

    // ---------------------------------------------------------------- media

    function msgUploadTooBig(): bool
    {
        // When the body is bigger than post_max_size PHP drops $_POST and $_FILES entirely.
        return empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
    }

    /** Store a video / voice file. Returns [path, mime, size]. Exits with 422 on a bad file. */
    function msgSaveMedia(?array $file, string $kind, int $uid, float $limit): array
    {
        $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if (in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            Response::validationError(['file' => 'This file is too large for the server (limit ' . ini_get('upload_max_filesize') . ').']);
        }
        if (!$file || $err !== UPLOAD_ERR_OK) Response::validationError(['file' => 'Choose a file to send']);
        if ($file['size'] > $limit * 1024 * 1024) Response::validationError(['file' => ucfirst($kind === 'audio' ? 'voice message' : $kind) . ' must be ' . msgFmtMb($limit) . ' or smaller']);

        $mime = '';
        if (function_exists('finfo_open')) {
            $fi = finfo_open(FILEINFO_MIME_TYPE);
            $mime = (string)finfo_file($fi, $file['tmp_name']);
            finfo_close($fi);
        }
        $nameExt = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
        $video = ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/3gpp' => '3gp', 'video/quicktime' => 'mov', 'video/x-matroska' => 'mkv'];
        $audio = ['audio/webm' => 'webm', 'video/webm' => 'webm', 'audio/ogg' => 'ogg', 'application/ogg' => 'ogg', 'audio/mp4' => 'm4a',
                  'audio/x-m4a' => 'm4a', 'video/mp4' => 'm4a', 'audio/mpeg' => 'mp3', 'audio/aac' => 'aac', 'audio/x-aac' => 'aac',
                  'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'audio/3gpp' => '3gp', 'video/3gpp' => '3gp', 'audio/amr' => 'amr'];
        $map = $kind === 'video' ? $video : $audio;
        $ext = $map[$mime] ?? null;
        if (!$ext && $mime === '') { // no finfo on this server: fall back to the file name
            $ext = in_array($nameExt, array_values($map), true) ? $nameExt : null;
        }
        if (!$ext) {
            Response::validationError(['file' => $kind === 'video' ? 'Use an MP4, WebM, 3GP or MOV video' : 'This voice message format is not supported']);
        }
        $serveMime = $kind === 'video'
            ? (['mp4' => 'video/mp4', 'webm' => 'video/webm', '3gp' => 'video/3gpp', 'mov' => 'video/quicktime', 'mkv' => 'video/x-matroska'][$ext])
            : (['webm' => 'audio/webm', 'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4', 'mp3' => 'audio/mpeg', 'aac' => 'audio/aac', 'wav' => 'audio/wav', '3gp' => 'audio/3gpp', 'amr' => 'audio/amr'][$ext]);
        $name = 'u' . $uid . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], privateDir('messages') . '/' . $name)) Response::error('Could not save the file', 500);
        return ['uploads/private/messages/' . $name, $serveMime, (int)$file['size']];
    }

    /** Stream a message file with its stored type (caller has checked permission). Supports byte ranges. */
    function msgServe(string $rel, string $mime): void
    {
        if (strpos($rel, 'uploads/private/') !== 0 || strpos($rel, '..') !== false) Response::notFound('File not found');
        $path = __DIR__ . '/../' . $rel;
        if (!is_file($path)) Response::notFound('File not found');
        $size = filesize($path);
        $start = 0;
        $end = $size - 1;
        while (ob_get_level()) ob_end_clean();
        if (preg_match('/bytes=(\d*)-(\d*)/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
            if ($m[1] === '') { $start = max(0, $size - (int)$m[2]); } else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
            if ($start > $end) { header('Content-Range: bytes */' . $size); http_response_code(416); exit; }
            http_response_code(206);
            header("Content-Range: bytes $start-$end/$size");
        }
        header('Content-Type: ' . ($mime ?: 'application/octet-stream'));
        header('Content-Length: ' . ($end - $start + 1));
        header('Accept-Ranges: bytes');
        header('Cache-Control: private, max-age=3600');
        header('X-Content-Type-Options: nosniff');
        $fp = fopen($path, 'rb');
        fseek($fp, $start);
        $left = $end - $start + 1;
        while ($left > 0 && !feof($fp)) { $chunk = fread($fp, min(65536, $left)); echo $chunk; $left -= strlen($chunk); }
        fclose($fp);
        exit;
    }

    // ---------------------------------------------------------------- helpers

    function msgPreview(string $kind, ?string $body): string
    {
        $label = ['image' => '📷 Photo', 'video' => '🎬 Video', 'audio' => '🎤 Voice message'][$kind] ?? '';
        $text = trim((string)$body);
        if ($kind === 'text' || $kind === 'call') return mb_substr($text, 0, 150);
        return $label . ($text !== '' ? ': ' . mb_substr($text, 0, 120) : '');
    }

    function msgOut(array $m, bool $admin = false): array
    {
        $deleted = !empty($m['deleted_at']);
        $out = [
            'id' => (int)$m['id'], 'thread_id' => (int)$m['thread_id'], 'sender_user_id' => (int)$m['sender_user_id'],
            'sender_role' => $m['sender_role'], 'kind' => $m['kind'],
            'body' => $deleted && !$admin ? null : $m['body'],
            'has_file' => !$deleted && !empty($m['file_path']),
            'mime' => $m['file_mime'], 'size' => $m['file_size'] !== null ? (int)$m['file_size'] : null,
            'duration' => $m['duration_sec'] !== null ? (int)$m['duration_sec'] : null,
            'created_at' => $m['created_at'], 'deleted' => $deleted,
        ];
        if ($admin && $deleted) { $out['deleted_at'] = $m['deleted_at']; $out['deleted_by'] = $m['deleted_by'] !== null ? (int)$m['deleted_by'] : null; }
        return $out;
    }

    /** Re-compute a thread's last message time + preview (after a message is removed). */
    function msgRefreshThread(int $threadId): void
    {
        $last = Database::fetch("SELECT kind, body, created_at FROM msg_messages WHERE thread_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1", [$threadId]);
        Database::query(
            "UPDATE msg_threads SET last_message_at = ?, last_preview = ? WHERE id = ?",
            [$last['created_at'] ?? null, $last ? msgPreview($last['kind'], $last['body']) : null, $threadId]
        );
    }

    /** The thread if $user takes part in it; exits 404/403 otherwise. Adds 'my_side'. */
    function msgThreadForParticipant(array $user, int $id): array
    {
        $t = Database::fetch("SELECT * FROM msg_threads WHERE id = ?", [$id]);
        if (!$t) Response::notFound('Conversation not found');
        $uid = (int)$user['id'];
        // 'slot' = which column pair is mine; for staff threads both people act as 'teacher' (limits, freeze)
        if ((int)$t['student_user_id'] === $uid) $t['slot'] = 'student';
        elseif ((int)$t['teacher_user_id'] === $uid) $t['slot'] = 'teacher';
        else Response::forbidden('This is not your conversation.');
        $t['is_staff'] = ($t['thread_type'] ?? 'st') === 'staff';
        $t['my_side'] = $t['is_staff'] ? 'teacher' : $t['slot'];
        return $t;
    }

    /** Ask the other side's phone(s) to show a notification (rides the existing remote command queue). */
    function msgPush(int $toUserId, int $fromUserId, string $title, string $body): void
    {
        if (!function_exists('remoteEnsureSchema')) return;
        try {
            remoteEnsureSchema();
            $payload = json_encode(['title' => $title, 'body' => $body, 'text' => $body], JSON_UNESCAPED_UNICODE);
            foreach (Database::fetchAll("SELECT id FROM remote_devices WHERE status = 'active' AND user_id = ?", [$toUserId]) as $d) {
                $uuid = function_exists('remoteUuid') ? remoteUuid() : bin2hex(random_bytes(16));
                Database::query(
                    "INSERT INTO remote_commands (command_uuid, device_id, user_id, created_by, command, payload, is_custom, status, expires_at)
                     VALUES (?, ?, ?, ?, 'SHOW_NOTIFICATION', ?, 0, 'pending', DATE_ADD(NOW(), INTERVAL 2 DAY))",
                    [$uuid, (int)$d['id'], $toUserId, $fromUserId, $payload]
                );
            }
        } catch (\Throwable $e) { error_log('msgPush failed: ' . $e->getMessage()); }
    }

    function msgUnreadSql(): string
    {
        // unread for the viewer (?, ?): messages after my last-read id, not sent by me, not removed
        return "(SELECT COUNT(*) FROM msg_messages m WHERE m.thread_id = t.id AND m.deleted_at IS NULL
                   AND m.sender_user_id <> ? AND m.id > IF(t.student_user_id = ?, t.student_last_read, t.teacher_last_read))";
    }
}

// ================================================================= participants (student / teacher)

// GET /api/messages/status — freeze state + total unread (for menus and banners)
$router->get('/api/messages/status', function () {
    $user = Auth::requireAnyRole(array_merge(['student'], MSG_STAFF_ROLES));
    msgEnsureSchema();
    $uid = (int)$user['id'];
    $side = msgIsStaff($user) && !in_array('student', $user['roles'], true) ? 'teacher' : 'student';
    $row = Database::fetch(
        "SELECT COALESCE(SUM(x.unread), 0) AS unread FROM (
            SELECT " . msgUnreadSql() . " AS unread FROM msg_threads t WHERE t.student_user_id = ? OR t.teacher_user_id = ?
         ) x",
        [$uid, $uid, $uid, $uid]
    );
    $staffRow = Database::fetch(
        "SELECT COALESCE(SUM(x.unread), 0) AS unread FROM (
            SELECT " . msgUnreadSql() . " AS unread FROM msg_threads t WHERE t.thread_type = 'staff' AND (t.student_user_id = ? OR t.teacher_user_id = ?)
         ) x",
        [$uid, $uid, $uid, $uid]
    );
    $reason = msgFrozenReason($user, $side);
    Response::success([
        'unread' => (int)($row['unread'] ?? 0), 'staff_unread' => (int)($staffRow['unread'] ?? 0), 'frozen' => $reason !== null, 'reason' => $reason,
        'limits' => msgLimits()[$side], 'server_max_mb' => msgServerMaxMb(),
    ]);
});

// GET /api/messages/my-teachers — the student's subject teachers with the details admin allows
$router->get('/api/messages/my-teachers', function () {
    $user = Auth::requireRole('student');
    msgEnsureSchema();
    $st = msgStudentRow((int)$user['id']);
    if (!$st) Response::success(['teachers' => [], 'fields' => [], 'frozen' => false, 'reason' => null]);
    $cat = msgTeacherFieldCatalog();
    $fields = msgTeacherFields();
    $threads = [];
    foreach (Database::fetchAll(
        "SELECT t.id, t.teacher_user_id, " . msgUnreadSql() . " AS unread FROM msg_threads t WHERE t.thread_type = 'st' AND t.student_user_id = ?",
        [(int)$user['id'], (int)$user['id'], (int)$user['id']]
    ) as $r) $threads[(int)$r['teacher_user_id']] = $r;

    $out = [];
    foreach (msgSubjectTeachers($st) as $t) {
        $info = [];
        foreach ($fields as $k) {
            $v = $t[$cat[$k][1]] ?? null;
            if ($v !== null && $v !== '') $info[$k] = (string)$v;
        }
        $th = $threads[(int)$t['user_id']] ?? null;
        $out[] = [
            'user_id' => (int)$t['user_id'], 'name' => $t['name'], 'subjects' => $t['matched'], 'info' => $info,
            'thread_id' => $th ? (int)$th['id'] : null, 'unread' => $th ? (int)$th['unread'] : 0,
        ];
    }
    $labels = [];
    foreach ($fields as $k) $labels[$k] = $cat[$k][0];
    $reason = msgFrozenReason($user, 'student');
    Response::success(['teachers' => $out, 'fields' => $labels, 'frozen' => $reason !== null, 'reason' => $reason]);
});

// GET /api/messages/threads — my conversations (student or teacher)
$router->get('/api/messages/threads', function () {
    $user = Auth::requireAnyRole(array_merge(['student'], MSG_STAFF_ROLES));
    msgEnsureSchema();
    $uid = (int)$user['id'];
    $type = ($_GET['type'] ?? '') === 'staff' ? 'staff' : 'st';
    $rows = Database::fetchAll(
        "SELECT t.*, su.name AS student_name, tu.name AS teacher_name,
                s.student_id AS student_code, s.class AS student_class, s.class_roll AS student_roll, s.student_group,
                " . msgUnreadSql() . " AS unread
         FROM msg_threads t
         JOIN users su ON su.id = t.student_user_id
         JOIN users tu ON tu.id = t.teacher_user_id
         LEFT JOIN students s ON s.user_id = t.student_user_id
         WHERE t.thread_type = ? AND (t.student_user_id = ? OR t.teacher_user_id = ?)
         ORDER BY COALESCE(t.last_message_at, t.created_at) DESC
         LIMIT 300",
        [$uid, $uid, $type, $uid, $uid]
    );
    $people = [];
    if ($type === 'staff' && $rows) {
        $others = array_map(fn($r) => (int)$r['student_user_id'] === $uid ? (int)$r['teacher_user_id'] : (int)$r['student_user_id'], $rows);
        $people = msgColleagues($uid, array_values(array_unique($others)));
    }
    Response::success(array_map(function ($r) use ($uid, $type, $people) {
        $mine = (int)$r['student_user_id'] === $uid ? 'student' : 'teacher';
        if ($type === 'staff') {
            $otherUid = $mine === 'student' ? (int)$r['teacher_user_id'] : (int)$r['student_user_id'];
            $o = $people[$otherUid] ?? null;
            return [
                'id' => (int)$r['id'], 'my_side' => 'teacher', 'subject' => $o['designation'] ?? null, 'other_user_id' => $otherUid,
                'other_name' => $o['name'] ?? ($mine === 'student' ? $r['teacher_name'] : $r['student_name']),
                'student' => ['name' => '', 'student_id' => null, 'class' => null, 'roll' => null, 'group' => null],
                'teacher' => ['name' => $o['name'] ?? ''],
                'last_message_at' => $r['last_message_at'], 'last_preview' => $r['last_preview'], 'unread' => (int)$r['unread'],
            ];
        }
        return [
            'id' => (int)$r['id'], 'my_side' => $mine, 'subject' => $r['subject'],
            'other_name' => $mine === 'student' ? $r['teacher_name'] : $r['student_name'],
            'student' => ['name' => $r['student_name'], 'student_id' => $r['student_code'], 'class' => $r['student_class'], 'roll' => $r['student_roll'], 'group' => $r['student_group']],
            'teacher' => ['name' => $r['teacher_name']],
            'last_message_at' => $r['last_message_at'], 'last_preview' => $r['last_preview'], 'unread' => (int)$r['unread'],
        ];
    }, $rows));
});

// POST /api/messages/threads {teacher_user_id} — a student opens (or re-opens) a conversation
//                             {student_user_id} — a teacher opens one with one of his students (Session 32)
$router->post('/api/messages/threads', function () {
    $user = Auth::requireAnyRole(['student', 'teacher']);
    msgEnsureSchema();
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    if (!empty($data['student_user_id']) && in_array('teacher', $user['roles'], true)) {
        $suid = (int)$data['student_user_id'];
        $st = msgStudentRow($suid);
        $matched = $st ? msgMatchedFor($st, msgTeacherTaught((int)$user['id'])) : [];
        if (!$matched) Response::forbidden('You can message only students of your subjects.');
        Response::success(['id' => msgEnsureThread($suid, (int)$user['id'], $matched)]);
    }
    if (!in_array('student', $user['roles'], true)) Response::forbidden('Choose a student.');
    $teacherUid = (int)($data['teacher_user_id'] ?? 0);
    $st = msgStudentRow((int)$user['id']);
    if (!$st) Response::forbidden('Your student record was not found.');
    $matched = msgTeacherOfStudent($st, $teacherUid);
    if ($matched === null) Response::forbidden('You can message only the teachers of your subjects.');
    $t = Database::fetch("SELECT id FROM msg_threads WHERE thread_type = 'st' AND student_user_id = ? AND teacher_user_id = ?", [(int)$user['id'], $teacherUid]);
    if ($t) Response::success(['id' => (int)$t['id']]);
    $id = Database::insert('msg_threads', [
        'student_user_id' => (int)$user['id'], 'teacher_user_id' => $teacherUid, 'subject' => mb_substr(implode(', ', $matched), 0, 150),
    ]);
    Response::created(['id' => (int)$id], 'Conversation started');
});

// GET /api/messages/my-students?class=&subject= — Teacher › My Students (Session 32)
$router->get('/api/messages/my-students', function () {
    $user = Auth::requireRole('teacher');
    msgEnsureSchema();
    $uid = (int)$user['id'];
    $classes = array_values(array_filter(array_column(Database::fetchAll(
        "SELECT DISTINCT class FROM students WHERE class IS NOT NULL AND class <> '' ORDER BY class"
    ), 'class')));
    $class = trim((string)($_GET['class'] ?? ''));
    if ($class === '') $class = in_array('11th', $classes, true) ? '11th' : ($classes[0] ?? '11th');
    $students = msgTeacherStudents($uid, $class, trim((string)($_GET['subject'] ?? '')));
    $threads = [];
    foreach (Database::fetchAll(
        "SELECT t.id, t.student_user_id, " . msgUnreadSql() . " AS unread FROM msg_threads t WHERE t.thread_type = 'st' AND t.teacher_user_id = ?",
        [$uid, $uid, $uid]
    ) as $r) $threads[(int)$r['student_user_id']] = $r;
    foreach ($students as &$s) {
        $th = $s['user_id'] ? ($threads[$s['user_id']] ?? null) : null;
        $s['thread_id'] = $th ? (int)$th['id'] : null;
        $s['unread'] = $th ? (int)$th['unread'] : 0;
    }
    unset($s);
    $reason = msgFrozenReason($user, 'teacher');
    Response::success([
        'class' => $class, 'classes' => $classes ?: ['11th', '12th'], 'subjects' => msgTeacherTaught($uid),
        'students' => $students, 'frozen' => $reason !== null, 'reason' => $reason,
    ]);
});

// POST /api/messages/broadcast (multipart: student_user_ids = "1,2,3", kind, body?, file?, duration?)
// A teacher sends the same message to many of his students: one message in each student's conversation
// (conversations are created when missing). Files are stored once and shared. Counts as ONE message for the rate limit.
$router->post('/api/messages/broadcast', function () {
    $user = Auth::requireRole('teacher');
    msgEnsureSchema();
    if (msgUploadTooBig()) {
        Response::validationError(['file' => 'This file is too large for the server (limit ' . ini_get('post_max_size') . ').']);
    }
    $uid = (int)$user['id'];
    $reason = msgFrozenReason($user, 'teacher');
    if ($reason !== null) Response::forbidden($reason);
    $ids = array_values(array_unique(array_filter(array_map('intval', preg_split('/[^0-9]+/', (string)($_POST['student_user_ids'] ?? ''))))));
    if (!$ids) Response::validationError(['student_user_ids' => 'Choose at least one student']);
    if (count($ids) > 1000) Response::validationError(['student_user_ids' => 'Too many students at once (max 1000)']);
    if (msgSentLastHour($uid) >= MSG_RATE_PER_HOUR) Response::error('You are sending too many messages. Please wait a while.', 429);

    // only this teacher's students with an active login
    $taught = msgTeacherTaught($uid);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $targets = [];
    foreach (Database::fetchAll(
        "SELECT s.* FROM students s JOIN users u ON u.id = s.user_id AND u.status = 'active' WHERE s.user_id IN ($in)", $ids
    ) as $st) {
        $m = msgMatchedFor($st, $taught);
        if ($m) $targets[(int)$st['user_id']] = $m;
    }
    if (!$targets) Response::forbidden('None of the chosen students take your subjects.');

    $msg = msgReadPosted($uid, 'teacher');
    $preview = msgPreview($msg['kind'], $msg['body']);
    $bid = null; $sent = 0;
    foreach ($targets as $suid => $matched) {
        $tid = msgEnsureThread($suid, $uid, $matched);
        $mid = (int)Database::insert('msg_messages', ['thread_id' => $tid, 'sender_user_id' => $uid, 'sender_role' => 'teacher', 'broadcast_id' => $bid] + $msg);
        if ($bid === null) { $bid = $mid; Database::query("UPDATE msg_messages SET broadcast_id = ? WHERE id = ?", [$bid, $mid]); }
        Database::query(
            "UPDATE msg_threads SET last_message_at = NOW(), last_preview = ?, teacher_last_read = GREATEST(teacher_last_read, ?) WHERE id = ?",
            [$preview, $mid, $tid]
        );
        msgPush($suid, $uid, 'New message from ' . ($user['name'] ?? 'your teacher'), $preview);
        $sent++;
    }
    Response::created(['sent' => $sent, 'skipped' => count($ids) - $sent], "Sent to $sent student" . ($sent === 1 ? '' : 's'));
});

// ---------------------------------------------------------------- staff ↔ staff (Session 38)

// GET /api/messages/colleagues — every active teacher / staff member except me, with my conversation + unread
$router->get('/api/messages/colleagues', function () {
    $user = Auth::requireAnyRole(MSG_STAFF_ROLES);
    msgEnsureSchema();
    $uid = (int)$user['id'];
    $threads = [];
    foreach (Database::fetchAll(
        "SELECT t.id, t.student_user_id, t.teacher_user_id, " . msgUnreadSql() . " AS unread
         FROM msg_threads t WHERE t.thread_type = 'staff' AND (t.student_user_id = ? OR t.teacher_user_id = ?)",
        [$uid, $uid, $uid, $uid]
    ) as $r) {
        $other = (int)$r['student_user_id'] === $uid ? (int)$r['teacher_user_id'] : (int)$r['student_user_id'];
        $threads[$other] = $r;
    }
    $people = msgColleagues($uid);
    // Session 66: show the name THIS user saved a colleague's number under (else the official name)
    $savedNames = function_exists('contactsNamesFor')
        ? contactsNamesFor($uid, array_values(array_filter(array_map(fn($c) => $c['mobile'] ?? '', $people))))
        : [];
    $out = [];
    foreach ($people as $c) {
        $th = $threads[$c['user_id']] ?? null;
        $c['thread_id'] = $th ? (int)$th['id'] : null;
        $c['unread'] = $th ? (int)$th['unread'] : 0;
        $norm = function_exists('contactsNormalize') ? contactsNormalize((string)($c['mobile'] ?? '')) : '';
        $c['saved_name'] = ($norm !== '' && isset($savedNames[$norm])) ? $savedNames[$norm] : null;
        $out[] = $c;
    }
    $reason = msgFrozenReason($user, 'teacher');
    Response::success(['people' => $out, 'frozen' => $reason !== null, 'reason' => $reason]);
});

// POST /api/messages/staff-threads {user_id} — open (or re-open) my conversation with a colleague
$router->post('/api/messages/staff-threads', function () {
    $user = Auth::requireAnyRole(MSG_STAFF_ROLES);
    msgEnsureSchema();
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $other = (int)($data['user_id'] ?? 0);
    if (!$other || !msgColleagues((int)$user['id'], [$other])) Response::forbidden('You can message only active teachers and staff.');
    Response::success(['id' => msgEnsureStaffThread((int)$user['id'], $other)]);
});

// POST /api/messages/staff-broadcast (multipart: user_ids = "1,2,3" or all = 1, kind, body?, file?, duration?)
// The same message to one, several or all teachers/staff: one message in each private conversation.
$router->post('/api/messages/staff-broadcast', function () {
    $user = Auth::requireAnyRole(MSG_STAFF_ROLES);
    msgEnsureSchema();
    if (msgUploadTooBig()) {
        Response::validationError(['file' => 'This file is too large for the server (limit ' . ini_get('post_max_size') . ').']);
    }
    $uid = (int)$user['id'];
    $reason = msgFrozenReason($user, 'teacher');
    if ($reason !== null) Response::forbidden($reason);
    $all = !empty($_POST['all']) && $_POST['all'] !== '0';
    $ids = array_values(array_unique(array_filter(array_map('intval', preg_split('/[^0-9]+/', (string)($_POST['user_ids'] ?? ''))))));
    if (!$all && !$ids) Response::validationError(['user_ids' => 'Choose at least one teacher or staff member']);
    if (count($ids) > 1000) Response::validationError(['user_ids' => 'Too many people at once (max 1000)']);
    if (msgSentLastHour($uid) >= MSG_RATE_PER_HOUR) Response::error('You are sending too many messages. Please wait a while.', 429);
    $targets = msgColleagues($uid, $all ? null : $ids);
    if (!$targets) Response::forbidden('None of the chosen people are active teachers or staff.');

    $msg = msgReadPosted($uid, 'teacher');
    $preview = msgPreview($msg['kind'], $msg['body']);
    $bid = null; $sent = 0;
    foreach ($targets as $to => $c) {
        $tid = msgEnsureStaffThread($uid, $to);
        $col = $uid < $to ? 'student_last_read' : 'teacher_last_read';
        $mid = (int)Database::insert('msg_messages', ['thread_id' => $tid, 'sender_user_id' => $uid, 'sender_role' => 'staff', 'broadcast_id' => $bid] + $msg);
        if ($bid === null) { $bid = $mid; Database::query("UPDATE msg_messages SET broadcast_id = ? WHERE id = ?", [$bid, $mid]); }
        Database::query(
            "UPDATE msg_threads SET last_message_at = NOW(), last_preview = ?, $col = GREATEST($col, ?) WHERE id = ?",
            [$preview, $mid, $tid]
        );
        msgPush($to, $uid, 'New message from ' . ($user['name'] ?? 'a colleague'), $preview);
        $sent++;
    }
    $skipped = $all ? 0 : count($ids) - $sent;
    Response::created(['sent' => $sent, 'skipped' => $skipped], "Sent to $sent " . ($sent === 1 ? 'person' : 'people'));
});

// GET /api/messages/file/{id} — a message's photo / video / voice (participants or admin)
$router->get('/api/messages/file/{id}', function (array $params) {
    $user = Auth::requireAnyRole(array_merge(['student', 'admin'], MSG_STAFF_ROLES));
    msgEnsureSchema();
    $m = Database::fetch(
        "SELECT m.file_path, m.file_mime, m.deleted_at, t.student_user_id, t.teacher_user_id
         FROM msg_messages m JOIN msg_threads t ON t.id = m.thread_id WHERE m.id = ?",
        [(int)$params['id']]
    );
    if (!$m || !$m['file_path'] || $m['deleted_at']) Response::notFound('File not found');
    $uid = (int)$user['id'];
    $isAdmin = Permissions::adminFeature($user, '/p_Xk7mN/messages');
    if (!$isAdmin && $uid !== (int)$m['student_user_id'] && $uid !== (int)$m['teacher_user_id']) Response::forbidden('Not your conversation');
    $mime = (string)$m['file_mime'];
    if (strpos($mime, 'image/') === 0) privateServe($m['file_path']);
    msgServe($m['file_path'], $mime);
});

// GET /api/messages/threads/{id}?after=<message id> — messages (marks them read)
$router->get('/api/messages/threads/{id}', function (array $params) {
    $user = Auth::requireAnyRole(array_merge(['student'], MSG_STAFF_ROLES));
    msgEnsureSchema();
    $t = msgThreadForParticipant($user, (int)$params['id']);
    $after = max(0, (int)($_GET['after'] ?? 0));
    $rows = $after > 0
        ? Database::fetchAll("SELECT * FROM msg_messages WHERE thread_id = ? AND id > ? ORDER BY id ASC LIMIT 300", [(int)$t['id'], $after])
        : array_reverse(Database::fetchAll("SELECT * FROM msg_messages WHERE thread_id = ? ORDER BY id DESC LIMIT 300", [(int)$t['id']]));
    if ($rows) {
        $maxId = max(array_map(fn($r) => (int)$r['id'], $rows));
        $col = $t['slot'] === 'student' ? 'student_last_read' : 'teacher_last_read';
        Database::query("UPDATE msg_threads SET $col = GREATEST($col, ?) WHERE id = ?", [$maxId, (int)$t['id']]);
    }
    $otherUid = $t['slot'] === 'student' ? (int)$t['teacher_user_id'] : (int)$t['student_user_id'];
    $other = Database::fetch("SELECT name FROM users WHERE id = ?", [$otherUid]);
    $otherName = $other['name'] ?? '';
    $subject = $t['subject'];
    if ($t['is_staff']) {
        $c = msgColleagues((int)$user['id'], [$otherUid])[$otherUid] ?? null;
        if ($c) { $otherName = $c['name']; $subject = $c['designation']; }
    }
    $reason = msgFrozenReason($user, $t['my_side']);
    Response::success([
        'thread' => ['id' => (int)$t['id'], 'subject' => $subject, 'my_side' => $t['my_side'], 'other_name' => $otherName, 'type' => $t['is_staff'] ? 'staff' : 'st'],
        'messages' => array_map(fn($r) => msgOut($r), $rows),
        'can_send' => $reason === null, 'frozen_reason' => $reason,
    ]);
});

// POST /api/messages/threads/{id} (multipart: kind = text|image|video|audio, body?, file?, duration?) — send
$router->post('/api/messages/threads/{id}', function (array $params) {
    $user = Auth::requireAnyRole(array_merge(['student'], MSG_STAFF_ROLES));
    msgEnsureSchema();
    if (msgUploadTooBig()) {
        Response::validationError(['file' => 'This file is too large for the server (limit ' . ini_get('post_max_size') . ').']);
    }
    $t = msgThreadForParticipant($user, (int)$params['id']);
    $side = $t['my_side'];
    $uid = (int)$user['id'];

    $reason = msgFrozenReason($user, $side);
    if ($reason !== null) Response::forbidden($reason);
    if ($t['is_staff']) {
        $otherUid = $t['slot'] === 'student' ? (int)$t['teacher_user_id'] : (int)$t['student_user_id'];
        if (!msgIsStaff($user) || !msgColleagues($uid, [$otherUid])) Response::forbidden('This person is no longer an active teacher or staff member.');
    } elseif ($side === 'student') {
        // still a teacher of one of the student's subjects?
        $st = msgStudentRow($uid);
        if (!$st || msgTeacherOfStudent($st, (int)$t['teacher_user_id']) === null) {
            Response::forbidden('This teacher no longer teaches one of your subjects.');
        }
    }
    if (msgSentLastHour($uid) >= MSG_RATE_PER_HOUR) Response::error('You are sending too many messages. Please wait a while.', 429);

    $msg = msgReadPosted($uid, $side);
    $kind = $msg['kind']; $body = (string)$msg['body'];

    $id = Database::insert('msg_messages', ['thread_id' => (int)$t['id'], 'sender_user_id' => $uid, 'sender_role' => $t['is_staff'] ? 'staff' : $side] + $msg);
    $col = $t['slot'] === 'student' ? 'student_last_read' : 'teacher_last_read';
    Database::query(
        "UPDATE msg_threads SET last_message_at = NOW(), last_preview = ?, $col = GREATEST($col, ?) WHERE id = ?",
        [msgPreview($kind, $body), (int)$id, (int)$t['id']]
    );

    $to = $t['slot'] === 'student' ? (int)$t['teacher_user_id'] : (int)$t['student_user_id'];
    msgPush($to, $uid, 'New message from ' . ($user['name'] ?? 'MJADC'), msgPreview($kind, $body));

    $row = Database::fetch("SELECT * FROM msg_messages WHERE id = ?", [(int)$id]);
    Response::created(msgOut($row), 'Sent');
});

// ================================================================= admin (moderation)

// GET /api/admin/messages/settings
$router->get('/api/admin/messages/settings', function () {
    Auth::requireRole('admin');
    msgEnsureSchema();
    $cat = msgTeacherFieldCatalog();
    $avail = [];
    foreach ($cat as $k => $v) $avail[] = ['key' => $k, 'label' => $v[0]];
    Response::success([
        'available_fields' => $avail, 'teacher_fields' => msgTeacherFields(), 'freeze' => msgGlobalFreeze(),
        'limits' => msgLimits(), 'server_max_mb' => msgServerMaxMb(),
    ]);
});

// PUT /api/admin/messages/settings {teacher_fields?: [], freeze?: {all, students, teachers}}
$router->put('/api/admin/messages/settings', function () {
    $admin = Auth::requireRole('admin');
    msgEnsureSchema();
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    if (isset($data['teacher_fields']) && is_array($data['teacher_fields'])) {
        $cat = msgTeacherFieldCatalog();
        $keep = array_values(array_unique(array_filter($data['teacher_fields'], fn($k) => is_string($k) && isset($cat[$k]))));
        msgSettingSet('msg_teacher_fields', $keep, (int)$admin['id']);
    }
    if (isset($data['freeze']) && is_array($data['freeze'])) {
        $f = $data['freeze'];
        msgSettingSet('msg_freeze', ['all' => !empty($f['all']), 'students' => !empty($f['students']), 'teachers' => !empty($f['teachers'])], (int)$admin['id']);
    }
    if (isset($data['limits']) && is_array($data['limits'])) {
        // msgLimits() clamps; store the requested values and read back the clamped ones
        $cur = msgLimits();
        foreach (['teacher', 'student'] as $side) {
            foreach (['image', 'video'] as $kind) {
                if (isset($data['limits'][$side][$kind]) && is_numeric($data['limits'][$side][$kind])) {
                    $cur[$side][$kind] = msgClampMb($data['limits'][$side][$kind], $kind === 'image' ? 100 : 2048);
                }
            }
        }
        msgSettingSet('msg_limits', $cur, (int)$admin['id']);
    }
    Response::success([
        'teacher_fields' => msgTeacherFields(), 'freeze' => msgGlobalFreeze(),
        'limits' => msgLimits(), 'server_max_mb' => msgServerMaxMb(),
    ], 'Saved');
});

// GET /api/admin/messages/freezes — users whose messaging is frozen
$router->get('/api/admin/messages/freezes', function () {
    Auth::requireRole('admin');
    msgEnsureSchema();
    $rows = Database::fetchAll(
        "SELECT f.user_id, f.reason, f.created_at, u.name, u.email,
                (SELECT GROUP_CONCAT(ur.role) FROM user_roles ur WHERE ur.user_id = f.user_id) AS roles,
                a.name AS frozen_by_name
         FROM msg_freezes f JOIN users u ON u.id = f.user_id LEFT JOIN users a ON a.id = f.frozen_by
         ORDER BY f.created_at DESC"
    );
    Response::success(array_map(fn($r) => [
        'user_id' => (int)$r['user_id'], 'name' => $r['name'], 'email' => $r['email'], 'roles' => $r['roles'] ? explode(',', $r['roles']) : [],
        'reason' => $r['reason'], 'created_at' => $r['created_at'], 'frozen_by' => $r['frozen_by_name'],
    ], $rows));
});

// POST /api/admin/messages/freezes {user_id, reason?}
$router->post('/api/admin/messages/freezes', function () {
    $admin = Auth::requireRole('admin');
    msgEnsureSchema();
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $userId = (int)($data['user_id'] ?? 0);
    if (!$userId || !Database::fetch("SELECT id FROM users WHERE id = ?", [$userId])) Response::validationError(['user_id' => 'Choose a user']);
    $reason = trim((string)($data['reason'] ?? ''));
    Database::query(
        "INSERT INTO msg_freezes (user_id, reason, frozen_by) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), frozen_by = VALUES(frozen_by), created_at = CURRENT_TIMESTAMP",
        [$userId, $reason !== '' ? mb_substr($reason, 0, 255) : null, (int)$admin['id']]
    );
    Response::success(null, 'Messaging frozen for this user');
});

// DELETE /api/admin/messages/freezes/{userId}
$router->delete('/api/admin/messages/freezes/{userId}', function (array $params) {
    Auth::requireRole('admin');
    msgEnsureSchema();
    Database::query("DELETE FROM msg_freezes WHERE user_id = ?", [(int)$params['userId']]);
    Response::success(null, 'Messaging unfrozen');
});

// GET /api/admin/messages/people?role=student|teacher&q= — pick a user to freeze
$router->get('/api/admin/messages/people', function () {
    Auth::requireRole('admin');
    msgEnsureSchema();
    $role = ($_GET['role'] ?? '') === 'teacher' ? 'teacher' : 'student';
    $q = trim((string)($_GET['q'] ?? ''));
    $p = [$role];
    $where = '';
    if ($q !== '') {
        $where = $role === 'student'
            ? "AND (u.name LIKE ? OR u.email LIKE ? OR s.student_id LIKE ? OR s.class_roll = ?)"
            : "AND (u.name LIKE ? OR u.email LIKE ? OR t.mobile LIKE ?)";
        $like = '%' . $q . '%';
        $p = array_merge($p, $role === 'student' ? [$like, $like, $like, $q] : [$like, $like, $like]);
    }
    $join = $role === 'student' ? "LEFT JOIN students s ON s.user_id = u.id" : "LEFT JOIN teachers t ON t.user_id = u.id";
    $extra = $role === 'student' ? "s.student_id AS code, s.class AS class, s.class_roll AS roll" : "t.designation AS code, t.subject AS class, NULL AS roll";
    $rows = Database::fetchAll(
        "SELECT u.id, u.name, u.email, $extra,
                (SELECT 1 FROM msg_freezes f WHERE f.user_id = u.id) AS frozen
         FROM users u JOIN user_roles ur ON ur.user_id = u.id AND ur.role = ?
         $join
         WHERE u.status = 'active' $where
         ORDER BY u.name LIMIT 40",
        $p
    );
    Response::success(array_map(fn($r) => [
        'user_id' => (int)$r['id'], 'name' => $r['name'], 'email' => $r['email'], 'code' => $r['code'], 'class' => $r['class'],
        'roll' => $r['roll'], 'frozen' => (bool)$r['frozen'],
    ], $rows));
});

// GET /api/admin/messages/threads?q= — every conversation
$router->get('/api/admin/messages/threads', function () {
    Auth::requireRole('admin');
    msgEnsureSchema();
    $q = trim((string)($_GET['q'] ?? ''));
    $type = (string)($_GET['type'] ?? '');
    $p = [];
    $conds = [];
    if ($type === 'staff' || $type === 'st') { $conds[] = "t.thread_type = ?"; $p[] = $type; }
    if ($q !== '') {
        $conds[] = "(su.name LIKE ? OR tu.name LIKE ? OR s.student_id LIKE ? OR t.subject LIKE ?)";
        $like = '%' . $q . '%';
        array_push($p, $like, $like, $like, $like);
    }
    $where = $conds ? 'WHERE ' . implode(' AND ', $conds) : '';
    $rows = Database::fetchAll(
        "SELECT t.*, su.name AS student_name, tu.name AS teacher_name, s.student_id AS student_code, s.class AS student_class,
                (SELECT COUNT(*) FROM msg_messages m WHERE m.thread_id = t.id) AS total,
                (SELECT COUNT(*) FROM msg_messages m WHERE m.thread_id = t.id AND m.deleted_at IS NOT NULL) AS removed,
                (SELECT 1 FROM msg_freezes f WHERE f.user_id = t.student_user_id) AS student_frozen,
                (SELECT 1 FROM msg_freezes f WHERE f.user_id = t.teacher_user_id) AS teacher_frozen
         FROM msg_threads t
         JOIN users su ON su.id = t.student_user_id
         JOIN users tu ON tu.id = t.teacher_user_id
         LEFT JOIN students s ON s.user_id = t.student_user_id
         $where
         ORDER BY COALESCE(t.last_message_at, t.created_at) DESC
         LIMIT 500",
        $p
    );
    Response::success(array_map(fn($r) => [
        'id' => (int)$r['id'], 'subject' => $r['subject'], 'type' => $r['thread_type'] ?? 'st',
        'student' => ['user_id' => (int)$r['student_user_id'], 'name' => $r['student_name'], 'student_id' => $r['student_code'], 'class' => $r['student_class'], 'frozen' => (bool)$r['student_frozen']],
        'teacher' => ['user_id' => (int)$r['teacher_user_id'], 'name' => $r['teacher_name'], 'frozen' => (bool)$r['teacher_frozen']],
        'last_message_at' => $r['last_message_at'], 'last_preview' => $r['last_preview'],
        'total' => (int)$r['total'], 'removed' => (int)$r['removed'], 'created_at' => $r['created_at'],
    ], $rows));
});

// GET /api/admin/messages/threads/{id} — a whole conversation, removed messages included
$router->get('/api/admin/messages/threads/{id}', function (array $params) {
    Auth::requireRole('admin');
    msgEnsureSchema();
    $t = Database::fetch(
        "SELECT t.*, su.name AS student_name, tu.name AS teacher_name FROM msg_threads t
         JOIN users su ON su.id = t.student_user_id JOIN users tu ON tu.id = t.teacher_user_id WHERE t.id = ?",
        [(int)$params['id']]
    );
    if (!$t) Response::notFound('Conversation not found');
    $rows = Database::fetchAll("SELECT * FROM msg_messages WHERE thread_id = ? ORDER BY id ASC LIMIT 2000", [(int)$t['id']]);
    Response::success([
        'thread' => [
            'id' => (int)$t['id'], 'subject' => $t['subject'], 'type' => $t['thread_type'] ?? 'st',
            'student' => ['user_id' => (int)$t['student_user_id'], 'name' => $t['student_name']],
            'teacher' => ['user_id' => (int)$t['teacher_user_id'], 'name' => $t['teacher_name']],
        ],
        'messages' => array_map(fn($r) => msgOut($r, true), $rows),
    ]);
});

// DELETE /api/admin/messages/threads/{id} — delete a whole conversation (and its files)
$router->delete('/api/admin/messages/threads/{id}', function (array $params) {
    Auth::requireRole('admin');
    msgEnsureSchema();
    $id = (int)$params['id'];
    if (!Database::fetch("SELECT id FROM msg_threads WHERE id = ?", [$id])) Response::notFound('Conversation not found');
    foreach (Database::fetchAll("SELECT file_path FROM msg_messages WHERE thread_id = ? AND file_path IS NOT NULL", [$id]) as $f) msgDeleteFileIfUnused($f['file_path'], 0, $id);
    Database::query("DELETE FROM msg_messages WHERE thread_id = ?", [$id]);
    Database::query("DELETE FROM msg_threads WHERE id = ?", [$id]);
    Response::success(null, 'Conversation deleted');
});

// DELETE /api/admin/messages/{id} — remove one message (participants then see "removed by admin")
$router->delete('/api/admin/messages/{id}', function (array $params) {
    $admin = Auth::requireRole('admin');
    msgEnsureSchema();
    $m = Database::fetch("SELECT id, thread_id, file_path, deleted_at FROM msg_messages WHERE id = ?", [(int)$params['id']]);
    if (!$m) Response::notFound('Message not found');
    if (!$m['deleted_at']) {
        msgDeleteFileIfUnused($m['file_path'], (int)$m['id']);
        Database::query("UPDATE msg_messages SET deleted_at = NOW(), deleted_by = ?, file_path = NULL WHERE id = ?", [(int)$admin['id'], (int)$m['id']]);
        msgRefreshThread((int)$m['thread_id']);
    }
    Response::success(null, 'Message removed');
});
