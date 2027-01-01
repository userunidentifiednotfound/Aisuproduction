<?php
// =============================================================
//  routes/complaint.php — Complaint Portal (PHP port)
//  Frontend: complaint.html
//  Admin panel: Complaints tab
//  API prefix: /api/complaints
// =============================================================

require_once __DIR__ . '/../email_service.php';

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

$CATEGORIES = ['Fee & Scholarship','Ragging','Harassment','Academic Issue',
               'Discrimination','Faculty Misconduct','Infrastructure',
               'Student Rights','Academic Policy','Campus Facilities','Transport','Other'];
$CLASSIFICATIONS = ['General Complaint', 'Petition'];
$SOURCES = ['Website', 'Official Email', 'Written Representation', 'Other'];

// ── SUBMIT (Must be logged in — General Complaint or Petition) ──
if ($path === '/submit' && $method === 'POST') {
    $claims = require_auth();
    $uid  = $claims['sub'];
    $user = DB::findOne('users', '_id', $uid);
    if (!$user) err('Authentication required', 401);

    $data = !empty($_POST) ? $_POST : get_request_data();
    $missing = validate_required($data, ['category','description']);
    if ($missing) err('Missing: ' . implode(', ', $missing));
    if (!in_array($data['category'], $CATEGORIES, true)) err('Invalid category');

    $classification = trim((string)($data['classification'] ?? 'General Complaint'));
    if (!in_array($classification, $CLASSIFICATIONS, true)) $classification = 'General Complaint';
    $subject = trim((string)($data['subject'] ?? ''));
    $demands = trim((string)($data['demands'] ?? ''));

    $proofFile = save_upload($_FILES['proof'] ?? null, 'complaint');
    $cmpltId   = DB::genComplaintId();
    $isAnon    = strtolower((string)($data['is_anonymous'] ?? 'false')) === 'true' || $data['is_anonymous'] === '1';
    $cmpltName = $isAnon ? 'Anonymous' : (!empty($data['complaint_name']) ? trim((string)$data['complaint_name']) : ($user['name'] ?? ''));

    $stVal = $data['state'] ?? ($user['state'] ?? '');
    $diVal = $data['district'] ?? ($user['district'] ?? '');
    $maVal = $data['mandal'] ?? ($user['mandal'] ?? '');
    $viVal = $data['village'] ?? ($user['village'] ?? '');
    if ($jErr = validate_jurisdiction_combo($stVal, $diVal, $maVal, $viVal)) {
        err($jErr, 422);
    }

    $doc = DB::insert('complaints', [
        'complaint_id'    => $cmpltId,
        'user_id'         => $uid,
        'name'            => $cmpltName,
        'mobile'          => $isAnon ? '' : ($user['mobile'] ?? ''),
        'email'           => $isAnon ? '' : ($user['email'] ?? ''),
        'state'           => $stVal,
        'district'        => $diVal,
        'mandal'          => $maVal,
        'village'         => $viVal,
        'institution'     => $data['institution'] ?? ($user['institution'] ?? ''),
        'category'        => $data['category'],
        'classification'  => $classification,
        'subject'         => $subject,
        'description'     => $data['description'],
        'demands'         => $demands,
        'source'          => 'Website',
        'date_received'   => gmdate('Y-m-d'),
        'entry_channel'   => 'user',
        'entered_by'      => $uid,
        'entered_by_name' => $user['name'] ?? '',
        'entered_by_role' => $claims['role'] ?? 'user',
        'proof_file'      => $proofFile,
        'is_anonymous'    => $isAnon ? 1 : 0,
        'status'          => 'open',
        'action_log'      => [],
        'assigned_to'     => '',
        'resolution'      => '',
        'is_confidential' => true,
    ]);
    audit_log('complaint_submitted', 'complaints', $doc['_id'], "$classification filed by user: $cmpltId", $claims);
    try { notify_roles_inapp(['super_admin'], 'complaint_new', 'New ' . $classification . ' Received', ($doc['subject'] ?? 'New complaint/petition') . ' — Ref: ' . $cmpltId, 'admin?panel=complaints'); } catch (Throwable $e) {}
    ok(['complaint_id' => $cmpltId, 'classification' => $classification], "$classification registered. Track using ID: $cmpltId", 201);
}

// ── ADMIN CREATE (Register complaint/petition on behalf of individual) ──
if ($path === '/admin-create' && $method === 'POST') {
    $claims = require_auth();
    $role = $claims['role'] ?? '';
    if (!in_array($role, ['super_admin', 'org_member'], true)) {
        record_security_event('restricted_endpoint_attempt', 'POST /api/complaints/admin-create', 'medium', $claims, 'Blocked (403)');
        err('Access denied: administrators only.', 403);
    }

    $data = !empty($_POST) ? $_POST : get_request_data();
    $missing = validate_required($data, ['complainant_name', 'classification', 'subject', 'description', 'source', 'date_received']);
    if ($missing) err('Missing: ' . implode(', ', $missing));

    $classification = trim((string)($data['classification'] ?? 'General Complaint'));
    if (!in_array($classification, $CLASSIFICATIONS, true)) err('Invalid classification. Must be General Complaint or Petition.');

    $source = trim((string)($data['source'] ?? 'Other'));
    if (!in_array($source, $SOURCES, true)) err('Invalid source of complaint.');

    $category = trim((string)($data['category'] ?? 'Other'));
    if (!in_array($category, $CATEGORIES, true)) $category = 'Other';

    $email = strtolower(trim((string)($data['email'] ?? '')));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) err('Invalid complainant email address.');

    $dateReceived = trim((string)($data['date_received'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateReceived)) err('Date received must be YYYY-MM-DD.');

    $proofFile = save_upload($_FILES['proof'] ?? null, 'complaint');
    $cmpltId   = DB::genComplaintId();
    $assignedTo = trim((string)($data['assigned_to'] ?? ''));
    $status = trim((string)($data['status'] ?? 'open'));
    if (!in_array($status, ['open','in_progress','resolved','disposed','invalid'], true)) $status = 'open';

    $actionLog = [[
        'level'     => $role,
        'action'    => "Registered by administrator ({$claims['name']}) — Source: $source, Date Received: $dateReceived",
        'updater'   => $claims['name'] ?? $claims['sub'],
        'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
        'document'  => $proofFile,
    ]];

    $doc = DB::insert('complaints', [
        'complaint_id'    => $cmpltId,
        'user_id'         => null,
        'name'            => trim((string)$data['complainant_name']),
        'email'           => $email,
        'mobile'          => preg_replace('/[^0-9+\- ]/', '', trim((string)($data['mobile'] ?? ''))),
        'state'           => trim((string)($data['state'] ?? ($claims['state'] ?? ''))),
        'district'        => trim((string)($data['district'] ?? ($claims['district'] ?? ''))),
        'mandal'          => trim((string)($data['mandal'] ?? ($claims['mandal'] ?? ''))),
        'village'         => trim((string)($data['village'] ?? ($claims['village'] ?? ''))),
        'institution'     => trim((string)($data['institution'] ?? '')),
        'category'        => $category,
        'classification'  => $classification,
        'subject'         => trim((string)$data['subject']),
        'description'     => trim((string)$data['description']),
        'demands'         => trim((string)($data['demands'] ?? '')),
        'source'          => $source,
        'date_received'   => $dateReceived,
        'entry_channel'   => 'admin',
        'entered_by'      => $claims['sub'],
        'entered_by_name' => $claims['name'] ?? '',
        'entered_by_role' => $role,
        'proof_file'      => $proofFile,
        'is_anonymous'    => 0,
        'status'          => $status,
        'action_log'      => $actionLog,
        'assigned_to'     => $assignedTo,
        'resolution'      => '',
        'is_confidential' => true,
    ]);
    audit_log('complaint_admin_created', 'complaints', $doc['_id'], "$classification registered by admin ({$claims['name']}) | Source: $source | Received: $dateReceived | ID: $cmpltId", $claims);
    ok(['_id' => $doc['_id'], 'complaint_id' => $cmpltId], "$classification registered successfully. Tracking ID: $cmpltId", 201);
}

// ── PARTICIPANT'S OWN COMPLAINTS ────────────────────────────
if ($path === '/mine' && $method === 'GET') {
    $claims = require_auth();
    $rows = DB::findMany('complaints', null, null, ['user_id' => $claims['sub']]);
    usort($rows, fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
    ok(array_map(fn($c) => [
        '_id'            => $c['_id'] ?? '',
        'complaint_id'   => $c['complaint_id'] ?? '',
        'classification' => $c['classification'] ?? 'General Complaint',
        'subject'        => $c['subject'] ?? '',
        'category'       => $c['category'] ?? '',
        'source'         => $c['source'] ?? 'Website',
        'date_received'  => $c['date_received'] ?? '',
        'entry_channel'  => $c['entry_channel'] ?? 'user',
        'status'         => $c['status'] ?? 'open',
        'resolution'     => $c['resolution'] ?? '',
        'assigned_to'    => $c['assigned_to'] ?? '',
        'updates'        => array_map(fn($a) => [
            'action'    => $a['action'] ?? '',
            'status'    => $a['status'] ?? '',
            'level'     => $a['level'] ?? '',
            'updater'   => $a['updater'] ?? '',
            'timestamp' => $a['timestamp'] ?? '',
        ], is_array($c['action_log'] ?? null) ? $c['action_log'] : []),
        'created_at'     => $c['created_at'] ?? '',
    ], $rows));
}

// ── TRACK BY ID (Public) ─────────────────────────────────────
if (preg_match('#^/track/([^/]+)$#', $path, $matches) && $method === 'GET') {
    $complaintId = $matches[1];
    $c = DB::findOne('complaints', 'complaint_id', $complaintId);
    if (!$c) err('Complaint ID not found', 404);

    $storedMobile = trim((string)($c['mobile'] ?? ''));
    $storedEmail  = strtolower(trim((string)($c['email'] ?? '')));
    $hasContact   = ($storedMobile !== '' || $storedEmail !== '');

    $provMobile = trim((string)($_GET['mobile'] ?? ''));
    $provEmail  = strtolower(trim((string)($_GET['email'] ?? '')));

    if ($hasContact) {
        $ok = false;
        if ($storedMobile !== '' && $provMobile !== '' && $provMobile === $storedMobile) $ok = true;
        if ($storedEmail !== '' && $provEmail !== '' && $provEmail === $storedEmail) $ok = true;
        if (!$ok) err('Tracking requires the registered mobile number or email address.', 403);
    }

    $updates = array_map(fn($a) => [
        'action'    => $a['action'] ?? '',
        'timestamp' => $a['timestamp'] ?? '',
        'level'     => $a['level'] ?? '',
    ], $c['action_log'] ?? []);

    ok([
        'complaint_id'   => $c['complaint_id'],
        'classification' => $c['classification'] ?? 'General Complaint',
        'subject'        => $c['subject'] ?? '',
        'category'       => $c['category'],
        'source'         => $c['source'] ?? 'Website',
        'date_received'  => $c['date_received'] ?? '',
        'status'         => $c['status'],
        'created_at'     => $c['created_at'],
        'resolution'     => $c['resolution'] ?? '',
        'updates'        => $updates,
    ]);
}


// ── LIST — tiered access ─────────────────────────────────────
if ($path === '/' && $method === 'GET') {
    $claims = require_auth();
    $role  = $claims['role'] ?? '';
    $allC  = DB::findAll('complaints');
    $status = $_GET['status'] ?? null;
    $classificationFilter = trim((string)($_GET['classification'] ?? ''));
    $channelFilter = trim((string)($_GET['entry_channel'] ?? ''));
    if ($status) $allC = array_values(array_filter($allC, fn($c) => ($c['status'] ?? '') === $status));
    if ($classificationFilter !== '' && $classificationFilter !== 'all') {
        $allC = array_values(array_filter($allC, fn($c) => strtolower((string)($c['classification'] ?? 'General Complaint')) === strtolower($classificationFilter)));
    }
    if ($channelFilter !== '' && $channelFilter !== 'all') {
        $allC = array_values(array_filter($allC, fn($c) => strtolower((string)($c['entry_channel'] ?? 'user')) === strtolower($channelFilter)));
    }
    if ($claims['role'] === 'super_admin') {
        $result = $allC;
    } elseif ($claims['role'] === 'org_member') {
        // Non-superadmin org_members: strip identity fields, scope to their jurisdiction
        $subKeys = ['_id','complaint_id','classification','subject','category','status','created_at','description','demands',
                    'source','date_received','entry_channel','entered_by_name','entered_by_role',
                    'proof_file','action_log','resolution','assigned_to','state','district','institution'];
        $result = [];
        foreach ($allC as $c) {
            if (can_view_jurisdiction_record($claims, $c)) {
                $item = ['name' => 'Hidden (Admin View)', 'email' => '', 'mobile' => ''];
                foreach ($subKeys as $k) $item[$k] = $c[$k] ?? null;
                $result[] = $item;
            }
        }
    } else {
        err('Access denied', 403);
    }
    ok($result, count($result) . ' complaints');
}

// ── UPDATE / ADD ACTION ──────────────────────────────────────
if (preg_match('#^/([^/]+)/update$#', $path, $matches) && $method === 'POST') {
    $claims = require_auth();
    $role = $claims['role'] ?? '';
    $allowed = ['super_admin', 'org_member'];
    if (!in_array($role, $allowed)) err('Access denied', 403);

    $_id = $matches[1];
    $data = !empty($_POST) ? $_POST : get_request_data();
    $c = DB::findOne('complaints', '_id', $_id);
    if (!$c) err('Not found', 404);
    if ($role !== 'super_admin' && !can_view_jurisdiction_record($claims, $c)) {
        record_security_event('jurisdiction_violation', "POST /api/complaints/{$_id}/update", 'high', $claims, 'Blocked (403)');
        err('Access denied: complaint is outside your assigned jurisdiction.', 403);
    }

    $docFile = save_upload($_FILES['support_doc'] ?? null, 'complaint');
    $assignedTeam = trim((string)($data['assigned_team'] ?? ''));
    $assignedTo   = trim((string)($data['assigned_to'] ?? ''));
    $assignedCombined = trim($assignedTeam . ($assignedTeam && $assignedTo ? ' — ' : '') . $assignedTo);
    $actionText = trim((string)($data['action'] ?? $data['action_note'] ?? ''));
    if ($actionText === '' && isset($data['status']) && $data['status'] !== '') {
        $actionText = 'Status updated to ' . $data['status'];
    }
    $actionEntry = [
        'level'         => $role,
        'action'        => $actionText,
        'assigned_team' => $assignedTeam,
        'updater'       => $claims['name'] ?? $claims['sub'],
        'timestamp'     => gmdate('Y-m-d\TH:i:s\Z'),
        'document'      => $docFile,
    ];
    $actionLog = is_array($c['action_log'] ?? null) ? $c['action_log'] : [];
    $updates = [];

    if (isset($data['status']) && $data['status'] !== '') {
        $stMap = ['pending' => 'open', 'under_review' => 'in_progress'];
        $stVal = strtolower(trim((string)$data['status']));
        $stVal = $stMap[$stVal] ?? $stVal;
        $validS = ['open','in_progress','resolved','disposed','invalid'];
        if (!in_array($stVal, $validS, true)) err("Invalid status: {$data['status']}");
        $updates['status'] = $stVal;
        $actionEntry['status'] = $stVal;
    }
    if (isset($data['resolution']))  $updates['resolution']  = $data['resolution'];
    if ($assignedCombined !== '')    $updates['assigned_to'] = $assignedCombined;

    $actionLog[] = $actionEntry;
    $updates['action_log'] = $actionLog;

    DB::updateOne('complaints', $_id, $updates);

    try {
        $c2 = DB::findOne('complaints', '_id', $_id);
        if (($data['status'] ?? '') === 'disposed') {
            send_complaint_disposed($c2);
        } else {
            send_complaint_update($c2, $data['action'] ?? '', $actionEntry['updater']);
        }
        notify_user_status_update(
            (string)($c2['email'] ?? ''),
            (string)($c2['user_id'] ?? ''),
            'complaint_update',
            'Complaint Status Updated: ' . ($c2['complaint_id'] ?? ''),
            'Your complaint (' . ($c2['complaint_id'] ?? '') . ') status is now "' . ($c2['status'] ?? '') . '". ' . ($data['action'] ?? $data['resolution'] ?? ''),
            'my-account'
        );
    } catch (Throwable $e) {}

    ok(null, 'Complaint updated');
}

// ── DISPOSE ──────────────────────────────────────────────────
if (preg_match('#^/([^/]+)/dispose$#', $path, $matches) && $method === 'POST') {
    require_role('super_admin');
    $_id = $matches[1];
    $data = get_request_data();
    $c = DB::findOne('complaints', '_id', $_id);
    if (!$c) err('Not found', 404);

    $resolutionTxt = $data['resolution'] ?? 'Resolved and disposed.';
    $actionLog = is_array($c['action_log'] ?? null) ? $c['action_log'] : [];
    $actionLog[] = [
        'level'     => $claims['role'] ?? 'super_admin',
        'action'    => 'Complaint disposed: ' . $resolutionTxt,
        'status'    => 'disposed',
        'updater'   => $claims['name'] ?? $claims['sub'],
        'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    DB::updateOne('complaints', $_id, [
        'status'      => 'disposed',
        'resolution'  => $resolutionTxt,
        'action_log'  => $actionLog,
        'disposed_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
    try { send_complaint_disposed(DB::findOne('complaints', '_id', $_id)); } catch (Exception $e) {}
    ok(null, 'Complaint disposed');
}

// ── DELETE (superadmin) ─────────────────────────────────────────
if (preg_match('#^/([^/]+)$#', $path, $matches) && $method === 'DELETE') {
    require_role('super_admin');
    DB::deleteOne('complaints', $matches[1]);
    ok(null, 'Complaint deleted');
}

err('Endpoint not found', 404);
