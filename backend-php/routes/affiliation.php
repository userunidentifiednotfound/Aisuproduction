<?php
// =============================================================
//  routes/affiliation.php — Organization Affiliation (PHP port)
//  Frontend: affiliation.html
//  Admin panel: Affiliations tab
//  API prefix: /api/affiliation
// =============================================================

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

$REQUIRED = ['org_name','contact_name','email','mobile','state','district','address','org_type'];

// Full form responses stored as columns as well as in documents JSON.
(function () {
    foreach (['est_year' => "VARCHAR(16) DEFAULT ''", 'designation' => "VARCHAR(255) DEFAULT ''", 'about' => "TEXT NULL", 'reg_number' => "VARCHAR(255) DEFAULT ''", 'website' => "VARCHAR(500) DEFAULT ''", 'address' => "TEXT NULL", 'reg_document' => "VARCHAR(255) DEFAULT ''"] as $col => $def) {
        try { DB::execute("ALTER TABLE affiliations ADD COLUMN IF NOT EXISTS `$col` $def"); } catch (Throwable $e) {}
    }
})();

// ── APPLY (Must be logged in) ────────────────────────────────
if ($path === '/apply' && $method === 'POST') {
    $claims = require_auth();
    $uid  = $claims['sub'];
    $user = DB::findById('users', $uid);
    if (!$user) err('Authentication required', 401);

    $data = !empty($_POST) ? $_POST : get_request_data();
    $missing = validate_required($data, $REQUIRED);
    if ($missing) err('Missing: ' . implode(', ', $missing));

    $email = strtolower(trim($data['email']));
    if (DB::findOne('affiliations', 'contact_email', $email)) err('Application with this email already exists');

    $regDoc = save_upload($_FILES['reg_document'] ?? null, 'govtid');
    $refNo = 'AISUAFF' . date('Y') . str_pad(DB::nextSequence('affiliation'), 4, '0', STR_PAD_LEFT);

    $doc = DB::insert('affiliations', [
        'user_id'          => $uid,
        'ref_number'       => $refNo,
        'institution_name' => $data['org_name'],
        'institution_type' => $data['org_type'],
        'contact_name'     => $data['contact_name'],
        'contact_email'    => $email,
        'contact_mobile'   => $data['mobile'],
        'state'            => $data['state'],
        'district'         => $data['district'],
        'documents'        => json_encode([
            'address'      => $data['address'],
            'reg_number'   => $data['reg_number'] ?? '',
            'website'      => $data['website'] ?? '',
            'est_year'     => $data['est_year'] ?? '',
            'designation'  => $data['designation'] ?? '',
            'about'        => $data['about'] ?? '',
            'reg_document' => $regDoc,
        ]),
        // Full form responses also stored as top-level fields so every panel can display them.
        'est_year'         => $data['est_year'] ?? '',
        'designation'      => $data['designation'] ?? '',
        'about'            => $data['about'] ?? '',
        'reg_number'       => $data['reg_number'] ?? '',
        'website'          => $data['website'] ?? '',
        'address'          => $data['address'] ?? '',
        'reg_document'     => $regDoc ?? '',
        'status'           => 'pending',
    ]);
    ok(['ref' => $refNo, '_id' => $doc['_id']], 'Affiliation application submitted!', 201);
}

// ── PUBLIC: Approved Organization Affiliations ───────────────
if ($path === '/public' && $method === 'GET') {
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $all = DB::query("SELECT * FROM affiliations WHERE status = 'approved' ORDER BY created_at DESC");
    $rows = array_values(array_filter($all, function($r) use ($now) {
        $su = trim((string)($r['suspended_until'] ?? ''));
        return $su === '' || $su <= $now;
    }));
    ok($rows);
}

// ── LIST (Admin) — super_admin sees all; org_member sees jurisdiction-scoped ─
if ($path === '/' && $method === 'GET') {
    $claims = require_role('super_admin', 'org_member');
    $rows = DB::findAll('affiliations');
    if (($claims['role'] ?? '') !== 'super_admin') {
        $rows = array_values(array_filter($rows, fn($r) => can_view_jurisdiction_record($claims, $r)));
    }
    ok($rows);
}

// ── APPROVE ──────────────────────────────────────────────────
if (preg_match('#^/([^/]+)/approve$#', $path, $matches) && $method === 'POST') {
    require_role('super_admin');
    $aff = DB::findById('affiliations', $matches[1]);
    if (!$aff) err('Affiliation not found', 404);
    DB::updateOne('affiliations', $matches[1], ['status' => 'approved']);
    if ($aff) {
        try {
            require_once __DIR__ . '/../email_service.php';
            $affEmail = (string)($aff['contact_email'] ?? $aff['email'] ?? '');
            $affOrg   = (string)($aff['institution_name'] ?? $aff['org_name'] ?? '');
            send_affiliation_status_update($aff, 'approved');
            notify_user_status_update($affEmail, (string)($aff['user_id'] ?? ''), 'affiliation_update', 'Organization Affiliation Approved', 'Your organization affiliation for ' . $affOrg . ' has been approved.', 'my-account');
        } catch (Throwable $e) {}
    }
    ok(null, 'Affiliation approved');
}

// ── REJECT ───────────────────────────────────────────────────
if (preg_match('#^/([^/]+)/reject$#', $path, $matches) && $method === 'POST') {
    require_role('super_admin');
    $data = get_request_data();
    $aff = DB::findById('affiliations', $matches[1]);
    if (!$aff) err('Affiliation not found', 404);
    $reason = $data['reason'] ?? '';
    DB::updateOne('affiliations', $matches[1], ['status' => 'rejected', 'reason' => $reason]);
    if ($aff) {
        try {
            require_once __DIR__ . '/../email_service.php';
            $affEmail = (string)($aff['contact_email'] ?? $aff['email'] ?? '');
            send_affiliation_status_update($aff, 'rejected', $reason);
            notify_user_status_update($affEmail, (string)($aff['user_id'] ?? ''), 'affiliation_update', 'Organization Affiliation Update', 'Your organization affiliation status is now "rejected". ' . ($reason ? ('Reason: ' . $reason) : ''), 'my-account');
        } catch (Throwable $e) {}
    }
    ok(null, 'Rejected');
}

// ── UPDATE (superadmin) ─────────────────────────────────────────
if (preg_match('#^/([^/]+)$#', $path, $matches) && $method === 'PUT') {
    require_role('super_admin');
    $data = get_request_data();
    $aff = DB::findById('affiliations', $matches[1]);
    if (!$aff) err('Affiliation not found', 404);
    $aliasMap = [
        'org_name' => 'institution_name',
        'org_type' => 'institution_type',
        'type'     => 'institution_type',
        'email'    => 'contact_email',
        'mobile'   => 'contact_mobile',
    ];
    foreach ($aliasMap as $oldKey => $newKey) {
        if (array_key_exists($oldKey, $data) && !array_key_exists($newKey, $data)) {
            $data[$newKey] = $data[$oldKey];
        }
    }
    $allowed = ['institution_name','institution_type','state','district','contact_name','contact_email','contact_mobile','status','review_notes','reason','suspended_until','est_year','designation','about','reg_number','website','address','reg_document'];
    $upd = [];
    foreach ($allowed as $f) { if (array_key_exists($f, $data)) $upd[$f] = $data[$f]; }
    if (array_key_exists('suspended_until', $upd) && trim((string)$upd['suspended_until']) === '') $upd['suspended_until'] = null;
    if ($upd) {
        DB::updateOne('affiliations', $matches[1], $upd);
        if ($aff && isset($upd['status'])) {
            try {
                require_once __DIR__ . '/../email_service.php';
                send_affiliation_status_update($aff, $upd['status'], $upd['reason'] ?? ($upd['review_notes'] ?? ''));
            } catch (Throwable $e) {}
        }
    }
    ok(null, 'Affiliation updated');
}

// ── SUSPEND / REINSTATE (superadmin) ────────────────────────────
if (preg_match('#^/([^/]+)/suspend$#', $path, $matches) && $method === 'POST') {
    require_role('super_admin');
    $data = get_request_data();
    $until = trim((string)($data['suspended_until'] ?? ''));
    if ($until !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) err('suspended_until must be in YYYY-MM-DD format.', 422);
    $reason = trim((string)($data['reason'] ?? 'Suspended by Super Admin'));
    DB::updateOne('affiliations', $matches[1], [
        'status'          => 'suspended',
        'suspended_until' => $until === '' ? null : $until,
        'reason'          => $reason,
    ]);
    ok(null, 'Affiliation suspended');
}

if (preg_match('#^/([^/]+)/reinstate$#', $path, $matches) && $method === 'POST') {
    require_role('super_admin');
    DB::updateOne('affiliations', $matches[1], [
        'status'          => 'approved',
        'suspended_until' => null,
        'reason'          => '',
    ]);
    ok(null, 'Affiliation reinstated');
}

// ── DELETE (superadmin) ─────────────────────────────────────────
if (preg_match('#^/([^/]+)$#', $path, $matches) && $method === 'DELETE') {
    require_role('super_admin');
    DB::deleteOne('affiliations', $matches[1]);
    ok(null, 'Affiliation deleted');
}

err('Endpoint not found', 404);
