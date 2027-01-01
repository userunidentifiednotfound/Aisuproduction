<?php
// =============================================================
//  routes/internship.php — Internship Applications (PHP port)
//  Frontend: internship.html
//  Admin panel: Internships tab
//  API prefix: /api/internship
// =============================================================

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

// Circulars / time-to-time updates per internship program.
if (!function_exists('internship_ensure_updates_table')) {
    function internship_ensure_updates_table(): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            DB::execute("CREATE TABLE IF NOT EXISTS internship_updates (
                _id VARCHAR(64) PRIMARY KEY,
                program_id VARCHAR(64) NOT NULL,
                title VARCHAR(255) NOT NULL,
                body TEXT,
                link VARCHAR(500) DEFAULT '',
                document VARCHAR(255) DEFAULT '',
                created_by VARCHAR(64) DEFAULT '',
                created_by_name VARCHAR(255) DEFAULT '',
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                KEY idx_iu_prog (program_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) {}
    }
}
internship_ensure_updates_table();

if (!function_exists('internship_history_append')) {
    function internship_history_append($intern, string $status, string $note = '', string $by = ''): array {
        $hist = is_array($intern['status_history'] ?? null) ? $intern['status_history'] : (json_decode((string)($intern['status_history'] ?? '[]'), true) ?: []);
        $hist[] = [
            'status' => $status,
            'note'   => $note,
            'by'     => $by,
            'at'     => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        return $hist;
    }
}

// ── LIST INTERNSHIP PROGRAMS (public: approved; admin: all) ──
if ($path === '/programs' && $method === 'GET') {
    $all = DB::findAll('internship_programs');
    $claims = null;
    $authHeader = getallheaders()['Authorization'] ?? getallheaders()['authorization'] ?? '';
    if (preg_match('/^Bearer\s+/i', $authHeader)) {
        try { $claims = require_auth(); } catch (Exception $e) {}
    }
    if (!$claims || !in_array($claims['role'] ?? '', ['super_admin', 'org_member'])) {
        $all = array_values(array_filter($all, fn($p) => ($p['status'] ?? '') === 'approved'));
    }
    // Attach circulars / updates (newest first) to each program.
    foreach ($all as &$prog) {
        try {
            $prog['updates'] = DB::query("SELECT * FROM internship_updates WHERE program_id = ? ORDER BY created_at DESC", [$prog['_id']]);
        } catch (Throwable $e) { $prog['updates'] = []; }
    }
    unset($prog);
    ok($all);
}

// ── CREATE INTERNSHIP PROGRAM (org_member -> pending; super_admin -> approved) ─
if ($path === '/programs' && $method === 'POST') {
    $claims = require_role('super_admin', 'org_member');
    $data   = get_request_data();
    $missing = validate_required($data, ['title', 'domain']);
    if ($missing) err('Missing: ' . implode(', ', $missing));

    $isSA   = ($claims['role'] ?? '') === 'super_admin';
    $progId = 'AISUIP' . date('Y') . str_pad(DB::nextSequence('internship_programs'), 3, '0', STR_PAD_LEFT);
    $doc = DB::insert('internship_programs', [
        'program_id'      => $progId,
        'title'           => trim($data['title']),
        'domain'          => trim($data['domain']),
        'duration'        => $data['duration'] ?? '1-3 Months',
        'description'     => $data['description'] ?? '',
        'eligibility'     => $data['eligibility'] ?? '',
        'stipend'         => $data['stipend'] ?? 'Unpaid',
        'reg_start_date'  => $data['reg_start_date'] ?: null,
        'reg_end_date'    => $data['reg_end_date'] ?: null,
        'last_date'       => $data['reg_end_date'] ?? $data['last_date'] ?? '',
        'state'           => trim((string)($data['state'] ?? ($claims['state'] ?? ''))),
        'district'        => trim((string)($data['district'] ?? ($claims['district'] ?? ''))),
        'mandal'          => trim((string)($data['mandal'] ?? ($claims['mandal'] ?? ''))),
        'village'         => trim((string)($data['village'] ?? ($claims['village'] ?? ''))),
        'status'          => $isSA ? 'approved' : 'pending',
        'created_by'      => $claims['sub'],
        'created_by_name' => $claims['name'] ?? '',
        'approved_by'     => $isSA ? $claims['sub'] : null,
        'approved_by_name'=> $isSA ? ($claims['name'] ?? '') : '',
        'approved_at'     => $isSA ? gmdate('Y-m-d\TH:i:s\Z') : null,
    ]);
    audit_log('create_internship_program', 'internship_programs', $doc['_id'], $progId, $claims);
    ok($doc, $isSA ? 'Internship program created and published.' : 'Internship program submitted for superadmin approval.', 201);
}

// ── APPROVE / REJECT / REQUEST CHANGES / UPDATE / DELETE ─────
if (preg_match('#^/programs/([^/]+)/approve$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    DB::updateOne('internship_programs', $m[1], [
        'status'           => 'approved',
        'approved_by'      => $claims['sub'],
        'approved_by_name' => $claims['name'] ?? '',
        'approved_at'      => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
    log_approval_audit('internship_program', $m[1], 'approved', $claims);
    ok(null, 'Internship program approved.');
}
if (preg_match('#^/programs/([^/]+)/reject$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $reason = trim((string)($data['reason'] ?? ''));
    DB::updateOne('internship_programs', $m[1], ['status' => 'rejected', 'rejection_reason' => $reason]);
    log_approval_audit('internship_program', $m[1], 'rejected', $claims, $reason);
    ok(null, 'Internship program rejected.');
}
if (preg_match('#^/programs/([^/]+)/request-changes$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $note = trim((string)($data['note'] ?? $data['reason'] ?? ''));
    if ($note === '') err('Modification note is required.', 422);
    DB::updateOne('internship_programs', $m[1], ['status' => 'changes_requested', 'changes_requested_note' => $note]);
    log_approval_audit('internship_program', $m[1], 'changes_requested', $claims, $note);
    ok(null, 'Modifications requested.');
}
if (preg_match('#^/programs/([^/]+)$#', $path, $m) && $method === 'PUT') {
    $claims = require_role('super_admin', 'org_member');
    $prog = DB::findById('internship_programs', $m[1]);
    if (!$prog) err('Internship program not found.', 404);
    $isSA = ($claims['role'] ?? '') === 'super_admin';
    if (!$isSA) {
        if (($prog['created_by'] ?? '') !== $claims['sub']) {
            err('Access denied: you can only edit internship programs you created.', 403);
        }
    }
    $data = get_request_data();
    $allowed = ['title','domain','duration','description','eligibility','stipend','last_date','reg_start_date','reg_end_date','state','district','mandal','village'];
    if ($isSA) $allowed[] = 'status';
    $upd = [];
    foreach ($allowed as $f) { if (array_key_exists($f, $data)) $upd[$f] = $data[$f]; }
    if (!$isSA) $upd['status'] = 'pending'; // re-submit for super admin approval
    if ($upd) DB::updateOne('internship_programs', $m[1], $upd);
    ok(null, $isSA ? 'Internship program updated.' : 'Internship program updated and resubmitted for approval.');
}
if (preg_match('#^/programs/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    require_super_admin();
    try { DB::execute("DELETE FROM internship_updates WHERE program_id = ?", [$m[1]]); } catch (Throwable $e) {}
    DB::deleteOne('internship_programs', $m[1]);
    ok(null, 'Internship program deleted.');
}

// ── CIRCULARS / UPDATES PER INTERNSHIP PROGRAM ───────────────
if (preg_match('#^/programs/([^/]+)/updates$#', $path, $m) && $method === 'GET') {
    $prog = DB::findById('internship_programs', $m[1]);
    if (!$prog) err('Internship program not found.', 404);
    $rows = DB::query("SELECT * FROM internship_updates WHERE program_id = ? ORDER BY created_at DESC", [$m[1]]);
    ok($rows);
}
if (preg_match('#^/programs/([^/]+)/updates$#', $path, $m) && $method === 'POST') {
    $claims = require_role('super_admin', 'org_member');
    $prog = DB::findById('internship_programs', $m[1]);
    if (!$prog) err('Internship program not found.', 404);
    $isSA = ($claims['role'] ?? '') === 'super_admin';
    if (!$isSA && ($prog['created_by'] ?? '') !== $claims['sub']) err('Access denied: you can only add updates to programs you created.', 403);
    $data = !empty($_POST) ? $_POST : get_request_data();
    $title = trim((string)($data['title'] ?? ''));
    $body  = trim((string)($data['body'] ?? ''));
    $link  = trim((string)($data['link'] ?? ''));
    if ($title === '') err('Update title is required.', 422);
    $doc = save_upload($_FILES['document'] ?? null, 'circulars');
    $row = DB::insert('internship_updates', [
        '_id' => DB::makeId(),
        'program_id' => $m[1],
        'title' => $title,
        'body' => $body,
        'link' => $link,
        'document' => $doc ?: '',
        'created_by' => $claims['sub'],
        'created_by_name' => $claims['name'] ?? '',
        'created_at' => gmdate('Y-m-d H:i:s'),
    ]);
    audit_log('internship_update_add', 'internship_programs', $m[1], "Update: $title", $claims);
    ok($row, 'Internship update / circular added.', 201);
}
if (preg_match('#^/updates/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_role('super_admin', 'org_member');
    $upd = DB::findById('internship_updates', $m[1]);
    if (!$upd) err('Update not found.', 404);
    $isSA = ($claims['role'] ?? '') === 'super_admin';
    if (!$isSA && ($upd['created_by'] ?? '') !== $claims['sub']) err('Access denied.', 403);
    DB::deleteOne('internship_updates', $m[1]);
    ok(null, 'Internship update removed.');
}

// ── APPLY (Must be logged in) ────────────────────────────────
if ($path === '/apply' && $method === 'POST') {
    $claims = require_auth();
    $uid  = $claims['sub'];
    $user = DB::findById('users', $uid);
    if (!$user) err('Authentication required', 401);

    $data = !empty($_POST) ? $_POST : get_request_data();
    if (empty($data['fullname']) && !empty($data['name'])) $data['fullname'] = $data['name'];
    if (empty($data['fullname']) && !empty($user['name'])) $data['fullname'] = $user['name'];
    if (empty($data['email']) && !empty($user['email'])) $data['email'] = $user['email'];
    $REQUIRED = ['fullname','email','mobile','state','institution','course','year','domain','duration'];
    $missing = validate_required($data, $REQUIRED);
    if ($missing) err('Missing: ' . implode(', ', $missing));

    $email = strtolower(trim($data['email']));
    $resume = save_upload($_FILES['resume'] ?? null, 'resume');

    $doc = DB::insert('internships', [
        'user_id'             => $uid,
        'program_id'          => $data['program_id'] ?? '',
        'registration_number' => '',
        'fullname'            => $data['fullname'],
        'email'               => $email,
        'mobile'              => $data['mobile'],
        'state'               => $data['state'],
        'institution'         => $data['institution'],
        'course'              => $data['course'],
        'year'                => $data['year'],
        'domain'              => $data['domain'],
        'duration'            => $data['duration'],
        'motivation'          => $data['motivation'] ?? '',
        'student_id'          => $data['student_id'] ?? ($user['student_id'] ?? ''),
        'resume'              => $resume ?? '',
        'partner'             => $data['partner'] ?? 'AISU',
        'status'              => 'pending',
        'status_history'      => [[
            'status' => 'pending',
            'note'   => 'Application submitted',
            'by'     => $data['fullname'],
            'at'     => gmdate('Y-m-d\TH:i:s\Z'),
        ]],
    ]);
    ok(['ref' => $doc['_id']], 'Internship application submitted!', 201);
}

// ── MY APPLICATIONS (Logged-in user) ─────────────────────────
if ($path === '/mine' && $method === 'GET') {
    $claims = require_auth();
    DB::ensureSchemaColumns('internships', ['user_id' => '', 'status_history' => '']);
    $rows = DB::findMany('internships', null, null, ['user_id' => $claims['sub']]);
    usort($rows, fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
    foreach ($rows as &$r) {
        $prog = !empty($r['program_id']) ? DB::findById('internship_programs', (string)$r['program_id']) : null;
        $r['program_title']  = $prog['title'] ?? '';
        $r['program_domain'] = $prog['domain'] ?? ($r['domain'] ?? '');
    }
    unset($r);
    ok($rows);
}

// ── LIST (Admin, jurisdiction-scoped) ────────────────────────
if ($path === '/' && $method === 'GET') {
    $claims = require_role('super_admin', 'org_member');
    $rows = array_values(array_filter(DB::findAll('internships'), fn($r) => can_view_jurisdiction_record($claims, $r)));
    $progId = $_GET['program_id'] ?? '';
    $status = $_GET['status'] ?? '';
    if ($progId) $rows = array_values(array_filter($rows, fn($r) => ($r['program_id'] ?? '') === $progId || ($r['domain'] ?? '') === $progId));
    if ($status) $rows = array_values(array_filter($rows, fn($r) => ($r['status'] ?? '') === $status));
    else $rows = array_values(array_filter($rows, fn($r) => ($r['status'] ?? '') !== 'rejected'));
    ok($rows);
}

// ── APPROVE (generates unique Registration Number) ───────────
if (preg_match('#^/([^/]+)/approve$#', $path, $matches) && $method === 'POST') {
    $claims = require_role('super_admin');
    $intern = DB::findById('internships', $matches[1]);
    if (!$intern) err('Application not found', 404);
    if (($claims['role'] ?? '') !== 'super_admin' && !can_view_jurisdiction_record($claims, $intern)) {
        record_security_event('jurisdiction_violation', "POST /api/internship/{$matches[1]}/assign-program", 'high', $claims, 'Blocked (403)');
        err('Access denied: candidate is outside your assigned jurisdiction.', 403);
    }
    $regNo = !empty($intern['registration_number'])
        ? $intern['registration_number']
        : ('AISUINT' . date('Y') . str_pad(DB::nextSequence('internship_reg_' . date('Y')), 4, '0', STR_PAD_LEFT));
    DB::updateOne('internships', $matches[1], [
        'status'              => 'approved',
        'registration_number' => $regNo,
        'status_history'      => internship_history_append($intern, 'approved', 'Approved. Registration No: ' . $regNo, (string)($claims['name'] ?? '')),
        'approved_by'         => $claims['sub'],
        'approved_at'         => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
    audit_log('approve_internship', 'internships', $matches[1], "Reg: $regNo", $claims);
    try {
        require_once __DIR__ . '/../email_service.php';
        send_internship_status_update($intern, 'approved', $regNo);
        notify_user_status_update(
            (string)($intern['email'] ?? ''),
            (string)($intern['user_id'] ?? ''),
            'internship_update',
            'Internship Approved: ' . $regNo,
            'Congratulations! Your internship application has been approved. Registration Number: ' . $regNo,
            'my-account'
        );
    } catch (Throwable $e) {}
    ok(['registration_number' => $regNo], "Internship approved! Registration Number: $regNo");
}

// ── REJECT ───────────────────────────────────────────────────
if (preg_match('#^/([^/]+)/reject$#', $path, $matches) && $method === 'POST') {
    $claims = require_role('super_admin');
    $data = get_request_data();
    $intern = DB::findById('internships', $matches[1]);
    $reason = $data['reason'] ?? '';
    $rejUpd = ['status' => 'rejected', 'reason' => $reason];
    if ($intern) {
        $rejUpd['status_history'] = internship_history_append($intern, 'rejected', (string)$reason, (string)($claims['name'] ?? ''));
    }
    DB::updateOne('internships', $matches[1], $rejUpd);
    if ($intern) {
        try {
            require_once __DIR__ . '/../email_service.php';
            send_internship_status_update($intern, 'rejected', '', $reason);
            notify_user_status_update(
                (string)($intern['email'] ?? ''),
                (string)($intern['user_id'] ?? ''),
                'internship_update',
                'Internship Application Update',
                'Your internship application status is now "rejected". ' . ($reason ? ('Reason: ' . $reason) : ''),
                'my-account'
            );
        } catch (Throwable $e) {}
    }
    ok(null, 'Rejected');
}

// ── UPDATE (superadmin) ─────────────────────────────────────────
if (preg_match('#^/([^/]+)$#', $path, $matches) && $method === 'PUT') {
    $claims = require_role('super_admin');
    $data = get_request_data();
    $intern = DB::findById('internships', $matches[1]);
    $allowed = ['name','email','mobile','state','institution','course','year','domain','duration','status','reason'];
    $upd = [];
    foreach ($allowed as $f) { if (array_key_exists($f, $data)) $upd[$f] = $data[$f]; }
    if ($intern && isset($upd['status']) && (string)$upd['status'] !== (string)($intern['status'] ?? '')) {
        $upd['status_history'] = internship_history_append($intern, (string)$upd['status'], (string)($upd['reason'] ?? ($intern['reason'] ?? '')), (string)($claims['name'] ?? ''));
    }
    if ($upd) {
        DB::updateOne('internships', $matches[1], $upd);
        if ($intern && isset($upd['status'])) {
            try {
                require_once __DIR__ . '/../email_service.php';
                send_internship_status_update($intern, $upd['status'], $intern['registration_number'] ?? '', $upd['reason'] ?? '');
            } catch (Throwable $e) {}
        }
    }
    ok(null, 'Internship updated');
}

// ── MAP ANY CANDIDATE TO AN INTERNSHIP PROGRAM ─────────────────
if (preg_match('#^/([^/]+)/assign-program$#', $path, $matches) && $method === 'POST') {
    $claims = require_role('super_admin', 'org_member');
    $intern = DB::findById('internships', $matches[1]);
    if (!$intern) err('Application not found', 404);
    if (($claims['role'] ?? '') !== 'super_admin' && !can_view_jurisdiction_record($claims, $intern)) {
        record_security_event('jurisdiction_violation', "POST /api/internship/{$matches[1]}/assign-program", 'high', $claims, 'Blocked (403)');
        err('Access denied: candidate is outside your assigned jurisdiction.', 403);
    }
    $data = get_request_data();
    $progId = trim($data['program_id'] ?? '');
    if ($progId === '') err('program_id is required.', 422);
    $prog = DB::findOne('internship_programs', 'program_id', $progId) ?? DB::findById('internship_programs', $progId);
    if (!$prog) err('Internship program not found.', 404);
    if (($prog['status'] ?? 'pending') !== 'approved') err('Internship program must be approved by Super Admin first.', 403);
    if (($claims['role'] ?? '') !== 'super_admin') {
        DB::updateOne('internships', $matches[1], [
            'pending_program_id' => $prog['program_id'],
            'mapping_status'     => 'pending_approval',
        ]);
        audit_log('request_internship_mapping', 'internships', $matches[1], "Requested mapping to {$prog['program_id']}", $claims);
        ok(['program_id' => $prog['program_id'], 'pending_approval' => true], "Mapping request submitted for Super Admin approval.");
    }
    DB::updateOne('internships', $matches[1], [
        'program_id'         => $prog['program_id'],
        'pending_program_id' => '',
        'mapping_status'     => 'approved',
        'domain'             => $prog['domain'] ?: ($intern['domain'] ?? ''),
    ]);
    audit_log('assign_internship_program', 'internships', $matches[1], "Mapped to {$prog['program_id']}", $claims);
    ok(['program_id' => $prog['program_id']], "Candidate mapped to {$prog['title']} ({$prog['program_id']}).");
}

if (preg_match('#^/([^/]+)/approve-mapping$#', $path, $matches) && $method === 'POST') {
    $claims = require_role('super_admin');
    $intern = DB::findById('internships', $matches[1]);
    if (!$intern) err('Application not found', 404);
    $progId = trim((string)($intern['pending_program_id'] ?? ''));
    if ($progId === '') err('No pending program mapping.', 422);
    $prog = DB::findOne('internship_programs', 'program_id', $progId);
    DB::updateOne('internships', $matches[1], [
        'program_id'         => $progId,
        'pending_program_id' => '',
        'mapping_status'     => 'approved',
        'domain'             => ($prog['domain'] ?? '') ?: ($intern['domain'] ?? ''),
    ]);
    audit_log('approve_internship_mapping', 'internships', $matches[1], "Approved mapping to {$progId}", $claims);
    ok(['program_id' => $progId], "Candidate mapping approved.");
}

// ── INTERNSHIP ATTENDANCE (Schema + Mark + Bulk + Summary) ───
function ensure_internship_attendance_table(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        DB::execute("CREATE TABLE IF NOT EXISTS internship_attendance (
            _id              VARCHAR(64)  PRIMARY KEY,
            internship_id    VARCHAR(64)  NOT NULL,
            program_id       VARCHAR(64)  DEFAULT '',
            user_id          VARCHAR(64)  DEFAULT '',
            intern_name      VARCHAR(255) DEFAULT '',
            reg_number       VARCHAR(64)  DEFAULT '',
            state            VARCHAR(64)  DEFAULT '',
            district         VARCHAR(64)  DEFAULT '',
            attendance_date  DATE         NOT NULL,
            status           VARCHAR(20)  NOT NULL DEFAULT 'present',
            remarks          TEXT         DEFAULT NULL,
            marked_by        VARCHAR(64)  DEFAULT '',
            marked_by_name   VARCHAR(255) DEFAULT '',
            created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at       DATETIME     DEFAULT NULL,
            UNIQUE KEY uidx_int_att (internship_id, attendance_date),
            KEY idx_int_att_prog (program_id),
            KEY idx_int_att_user (user_id),
            KEY idx_int_att_date (attendance_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('ensure_internship_attendance_table: ' . $e->getMessage());
    }
}

if ($path === '/attendance' && $method === 'GET') {
    ensure_internship_attendance_table();
    $claims = require_auth();
    $role = $claims['role'] ?? 'user';
    $progId = trim((string)($_GET['program_id'] ?? ''));
    $intId  = trim((string)($_GET['internship_id'] ?? ''));
    $date   = trim((string)($_GET['date'] ?? ''));
    $rows = DB::query("SELECT * FROM internship_attendance ORDER BY attendance_date DESC, intern_name ASC LIMIT 2000");

    if (!in_array($role, ['super_admin', 'org_member'], true) || ($_GET['mine'] ?? '') === '1') {
        $rows = array_values(array_filter($rows, fn($r) => ($r['user_id'] ?? '') === ($claims['sub'] ?? '')));
    } elseif ($role !== 'super_admin') {
        $rows = array_values(array_filter($rows, fn($r) => can_view_jurisdiction_record($claims, $r)));
    }
    if ($progId !== '') $rows = array_values(array_filter($rows, fn($r) => ($r['program_id'] ?? '') === $progId));
    if ($intId !== '')  $rows = array_values(array_filter($rows, fn($r) => ($r['internship_id'] ?? '') === $intId));
    if ($date !== '')   $rows = array_values(array_filter($rows, fn($r) => ($r['attendance_date'] ?? '') === $date));
    ok($rows);
}

if ($path === '/attendance/summary' && $method === 'GET') {
    ensure_internship_attendance_table();
    $claims = require_auth();
    $role = $claims['role'] ?? 'user';
    $interns = DB::query("SELECT * FROM internships WHERE status = 'approved' ORDER BY created_at DESC LIMIT 1000");
    if (!in_array($role, ['super_admin', 'org_member'], true) || ($_GET['mine'] ?? '') === '1') {
        $interns = array_values(array_filter($interns, fn($r) => ($r['user_id'] ?? '') === ($claims['sub'] ?? '')));
    } elseif ($role !== 'super_admin') {
        $interns = array_values(array_filter($interns, fn($r) => can_view_jurisdiction_record($claims, $r)));
    }
    $attRows = DB::query("SELECT internship_id, status FROM internship_attendance");
    $stats = [];
    foreach ($attRows as $a) {
        $id = $a['internship_id'];
        if (!isset($stats[$id])) $stats[$id] = ['total' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0];
        $stats[$id]['total']++;
        $st = strtolower((string)($a['status'] ?? 'present'));
        if ($st === 'present') $stats[$id]['present']++;
        elseif ($st === 'late') $stats[$id]['late']++;
        elseif ($st === 'absent') $stats[$id]['absent']++;
        else $stats[$id]['leave']++;
    }
    $out = [];
    foreach ($interns as $i) {
        $id = $i['_id'];
        $s = $stats[$id] ?? ['total' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0];
        $attended = $s['present'] + $s['late'];
        $pct = $s['total'] > 0 ? round(($attended / $s['total']) * 100, 1) : 0;
        $out[] = [
            'internship_id'       => $id,
            'registration_number' => $i['registration_number'] ?? '',
            'program_id'          => $i['program_id'] ?? '',
            'fullname'            => $i['fullname'] ?? '',
            'domain'              => $i['domain'] ?? '',
            'state'               => $i['state'] ?? '',
            'total_days'          => $s['total'],
            'present_days'        => $s['present'],
            'late_days'           => $s['late'],
            'absent_days'         => $s['absent'],
            'leave_days'          => $s['leave'],
            'attendance_pct'      => $pct,
        ];
    }
    ok($out);
}

if (($path === '/attendance' || $path === '/attendance/bulk') && $method === 'POST') {
    ensure_internship_attendance_table();
    $claims = require_role('super_admin', 'org_member');
    $isSA = ($claims['role'] ?? '') === 'super_admin';
    $data = get_request_data();
    $records = ($path === '/attendance/bulk' && is_array($data['records'] ?? null)) ? $data['records'] : [$data];
    if (empty($records)) err('No attendance records provided.', 422);
    $validStatuses = ['present', 'absent', 'late', 'excused', 'leave'];
    $saved = 0; $now = gmdate('Y-m-d H:i:s');
    foreach ($records as $rec) {
        $intId = trim((string)($rec['internship_id'] ?? ''));
        $attDate = trim((string)($rec['attendance_date'] ?? ($data['attendance_date'] ?? gmdate('Y-m-d'))));
        $status = strtolower(trim((string)($rec['status'] ?? 'present')));
        $remarks = trim((string)($rec['remarks'] ?? ''));
        if ($intId === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $attDate)) continue;
        if (!in_array($status, $validStatuses, true)) $status = 'present';
        $intern = DB::findById('internships', $intId);
        if (!$intern || ($intern['status'] ?? '') !== 'approved') continue;
        if (!$isSA && !can_view_jurisdiction_record($claims, $intern)) {
            if ($path === '/attendance') err('Access denied: intern is outside your assigned jurisdiction.', 403);
            continue;
        }
        $existing = DB::queryFirst("SELECT _id FROM internship_attendance WHERE internship_id = ? AND attendance_date = ? LIMIT 1", [$intId, $attDate]);
        if ($existing) {
            DB::updateOne('internship_attendance', $existing['_id'], [
                'status' => $status, 'remarks' => $remarks,
                'marked_by' => $claims['sub'] ?? '', 'marked_by_name' => $claims['name'] ?? '',
                'updated_at' => $now,
            ]);
        } else {
            DB::insert('internship_attendance', [
                'internship_id'   => $intId,
                'program_id'      => $intern['program_id'] ?? '',
                'user_id'         => $intern['user_id'] ?? '',
                'intern_name'     => $intern['fullname'] ?? '',
                'reg_number'      => $intern['registration_number'] ?? '',
                'state'           => $intern['state'] ?? '',
                'district'        => $intern['district'] ?? '',
                'attendance_date' => $attDate,
                'status'          => $status,
                'remarks'         => $remarks,
                'marked_by'       => $claims['sub'] ?? '',
                'marked_by_name'  => $claims['name'] ?? '',
                'created_at'      => $now,
            ]);
        }
        $saved++;
    }
    audit_log('mark_internship_attendance', 'internship_attendance', $saved . '_rows', "Date: " . ($data['attendance_date'] ?? ''), $claims);
    ok(['saved' => $saved], "$saved attendance record(s) saved.");
}

// ── DELETE (superadmin) ─────────────────────────────────────────
if (preg_match('#^/([^/]+)$#', $path, $matches) && $method === 'DELETE') {
    require_role('super_admin');
    DB::deleteOne('internships', $matches[1]);
    ok(null, 'Internship deleted');
}

err('Endpoint not found', 404);
