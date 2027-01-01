<?php
// =============================================================
//  routes/members.php – Primary Membership v2.0
//  Corrected flow:
//    1. Public form submit -> app_status=pending (NO member_id yet)
//    2. Superadmin approves -> member_id auto-generated
//    3. Authorized admin assigns designation -> designation_status=pending
//    4. Superadmin approves designation -> privileges activate
//  Also: safe legacy import (no delete), hierarchical records,
//        resigned/terminated display rules, rejoining.
// =============================================================

require_once __DIR__ . '/../email_service.php';
require_once __DIR__ . '/../rbac.php';

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

function normalize_justify_answers($raw): array {
    $val = $raw;
    for ($i = 0; $i < 3; $i++) {
        if (is_array($val)) return $val;
        if (!is_string($val)) break;
        $trim = trim($val);
        if ($trim === '' || $trim === '[]' || $trim === '{}') return [];
        $decoded = json_decode($trim, true);
        if (json_last_error() !== JSON_ERROR_NONE) break;
        $val = $decoded;
    }
    return is_array($val) ? $val : [];
}

// ── SUBMIT APPLICATION (Public) ───────────────────────────────
if ($path === '/apply' && $method === 'POST') {
    $data = $_POST;
    $REQUIRED = ['fullname','parent_name','dob','age','gender','address','pin',
                 'institution','state','district','city','mobile','email',
                 'govtid_type','govtid_number','heard_about','contribution',
                 'mode_of_submission'];
    $missing = validate_required($data, $REQUIRED);
    if ($missing) err('Missing: ' . implode(', ', $missing));

    $age = validated_age($data['age'] ?? '', 16, 80);

    $mobile = preg_replace('/\D/', '', trim($data['mobile']));
    if (!ctype_digit($mobile) || strlen($mobile) !== 10) err('Mobile must be 10 digits');

    $email = strtolower(trim($data['email']));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) err('Invalid email address');
    if (!email_otp_token_ok($email, (string)($data['email_verify_token'] ?? ''), 'primary_membership')) {
        err('Please verify your email address with OTP before submitting the form.', 422);
    }

    ensure_reapply_schema();
    // Check for existing NON-rejected application (rejected records remain preserved in Rejected list)
    $existingEmail  = DB::queryFirst("SELECT * FROM primary_members WHERE LOWER(email) = ? AND COALESCE(app_status,'') != 'rejected' ORDER BY created_at DESC LIMIT 1", [$email]);
    $existingMobile = DB::queryFirst("SELECT * FROM primary_members WHERE mobile = ? AND COALESCE(app_status,'') != 'rejected' ORDER BY created_at DESC LIMIT 1", [$mobile]);

    // Allow reapplication if previously closed (terminated/resigned)
    if ($existingEmail) {
        $renewal = $existingEmail['renewal_status'] ?? 'active';
        if (!in_array($renewal, ['resigned', 'terminated', 'closed'])) {
            err('An application with this email already exists (ID: ' . ($existingEmail['member_id'] ?? $existingEmail['_id']) . ').');
        }
        // Rejoin: reopen existing record instead of creating new
        return handle_rejoin($existingEmail, $data);
    }
    if ($existingMobile) {
        $renewal = $existingMobile['renewal_status'] ?? 'active';
        if (!in_array($renewal, ['resigned', 'terminated', 'closed'])) {
            err('An application with this mobile already exists.');
        }
        return handle_rejoin($existingMobile, $data);
    }

    $govtidFile  = save_upload($_FILES['govtid_file']   ?? null, 'govtid');
    $paymentFile = save_upload($_FILES['payment_proof']  ?? null, 'payment');
    $photoFile   = save_upload($_FILES['photo']          ?? null, 'photo');
    $signFile    = save_upload($_FILES['sign']            ?? null, 'sign');

    $fee = floatval(get_org_setting('fee_primary_membership', defined('PRIMARY_MEMBERSHIP_FEE') ? PRIMARY_MEMBERSHIP_FEE : 20));
    $payInfo = resolve_submitted_payment($data, $paymentFile, $fee);

    $doc = DB::insert('primary_members', array_merge([
        'member_id'          => '',       // assigned ONLY after superadmin approval
        'fullname'           => strtoupper(trim($data['fullname'])),
        'parent_name'        => trim($data['parent_name'] ?? ''),
        'dob'                => $data['dob'] ?? '',
        'age'                => $age,
        'gender'             => $data['gender'] ?? '',
        'address'            => $data['address'] ?? '',
        'pin'                => $data['pin'] ?? '',
        'institution'        => $data['institution'] ?? '',
        'state'              => $data['state'] ?? '',
        'district'           => $data['district'] ?? '',
        'city'               => $data['city'] ?? '',
        'mobile'             => $mobile,
        'email'              => $email,
        'govtid_type'        => $data['govtid_type'] ?? '',
        'govtid_number'      => $data['govtid_number'] ?? '',
        'govtid_file'        => $govtidFile,
        'payment_proof'      => $paymentFile,
        'photo'              => $photoFile,
        'sign'               => $signFile,
        'heard_about'        => $data['heard_about'] ?? '',
        'contribution'       => $data['contribution'] ?? '',
        'justify_answers'    => json_encode(normalize_justify_answers($data['justify_answers'] ?? []), JSON_UNESCAPED_UNICODE),
        'mode_of_submission' => $data['mode_of_submission'] ?? '',
        'app_status'         => 'pending',
        'designation_status' => 'none',
        'privilege_active'   => 0,
        'renewal_status'     => 'active',
    ], $payInfo));

    try { send_primary_application_received($doc); } catch (Exception $e) {}
    try { notify_roles_inapp(['super_admin'], 'membership_application', 'New Primary Membership Application', ($doc['fullname'] ?? 'New applicant') . ' submitted a primary membership application for review.', 'admin?panel=primary-members'); } catch (Throwable $e) {}

    ok(['application_ref' => $doc['_id']],
       'Application submitted! Your member ID will be shared after superadmin approval.', 201);
}

function ensure_reapply_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $idxs = DB::query("SHOW INDEX FROM primary_members");
        $names = array_unique(array_column($idxs, 'Key_name'));
        if (in_array('uidx_pm_email', $names, true)) {
            DB::execute("ALTER TABLE primary_members DROP INDEX uidx_pm_email");
        }
        if (in_array('uidx_pm_mobile', $names, true)) {
            DB::execute("ALTER TABLE primary_members DROP INDEX uidx_pm_mobile");
        }
        if (!in_array('idx_pm_email', $names, true)) {
            DB::execute("ALTER TABLE primary_members ADD INDEX idx_pm_email (email)");
        }
        if (!in_array('idx_pm_mobile', $names, true)) {
            DB::execute("ALTER TABLE primary_members ADD INDEX idx_pm_mobile (mobile)");
        }
    } catch (Throwable $e) {}
}

function ensure_lifecycle_columns(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        DB::execute("ALTER TABLE primary_members ADD COLUMN IF NOT EXISTS previous_member_id VARCHAR(64) DEFAULT ''");
        DB::execute("ALTER TABLE primary_members ADD COLUMN IF NOT EXISTS previous_designation VARCHAR(255) DEFAULT ''");
        DB::execute("ALTER TABLE primary_members ADD COLUMN IF NOT EXISTS rejoin_status VARCHAR(32) DEFAULT ''");
        DB::execute("ALTER TABLE primary_members ADD COLUMN IF NOT EXISTS termination_date DATE DEFAULT NULL");
        DB::execute("ALTER TABLE primary_members ADD COLUMN IF NOT EXISTS termination_reason TEXT DEFAULT NULL");
        DB::execute("ALTER TABLE primary_members ADD COLUMN IF NOT EXISTS resignation_date DATE DEFAULT NULL");
        DB::execute("ALTER TABLE primary_members ADD COLUMN IF NOT EXISTS resignation_reason TEXT DEFAULT NULL");
    } catch (Throwable $e) {}
}

// ── REJOIN HANDLER (Preserves Terminated/Resigned status until SA approves!) ──
function handle_rejoin(array $existing, array $data): void {
    ensure_lifecycle_columns();
    $govtidFile  = save_upload($_FILES['govtid_file']  ?? null, 'govtid');
    $paymentFile = save_upload($_FILES['payment_proof'] ?? null, 'payment');
    $photoFile   = save_upload($_FILES['photo']         ?? null, 'photo');
    $signFile    = save_upload($_FILES['sign']           ?? null, 'sign');

    $prevMid = (string)($existing['member_id'] ?? '');
    $prevDes = (string)($existing['previous_designation'] ?: ($existing['designation'] ?? ''));
    $prevStatus = (string)($existing['renewal_status'] ?? $existing['role_status'] ?? 'terminated');

    // Keep renewal_status / role_status as terminated or resigned until Super Admin approves rejoining!
    $update = [
        'fullname'             => strtoupper(trim($data['fullname'])),
        'parent_name'          => trim($data['parent_name'] ?? ''),
        'dob'                  => $data['dob'] ?? $existing['dob'],
        'age'                  => validated_age($data['age'] ?? ($existing['age'] ?? 0), 16, 80),
        'gender'               => $data['gender'] ?? $existing['gender'],
        'address'              => $data['address'] ?? $existing['address'],
        'pin'                  => $data['pin'] ?? $existing['pin'],
        'institution'          => $data['institution'] ?? $existing['institution'],
        'state'                => $data['state'] ?? $existing['state'],
        'district'             => $data['district'] ?? $existing['district'],
        'city'                 => $data['city'] ?? $existing['city'],
        'mobile'               => preg_replace('/\D/', '', trim($data['mobile'])),
        'heard_about'          => $data['heard_about'] ?? '',
        'contribution'         => $data['contribution'] ?? '',
        'justify_answers'      => json_encode(normalize_justify_answers($data['justify_answers'] ?? []), JSON_UNESCAPED_UNICODE),
        'mode_of_submission'   => $data['mode_of_submission'] ?? '',
        'app_status'           => 'pending',      // awaits SA approval
        'rejoin_status'        => 'pending',
        'previous_member_id'   => $existing['previous_member_id'] ?: $prevMid,
        'previous_designation' => $prevDes,
        'privilege_active'     => 0,
        // Preserve previous termination/resignation status & dates until SA approves
        'renewal_status'       => $prevStatus,
        'role_status'          => $prevStatus,
    ];
    if ($govtidFile) $update['govtid_file'] = $govtidFile;
    if ($photoFile) $update['photo'] = $photoFile;
    if ($signFile) $update['sign'] = $signFile;
    if (!empty($data['razorpay_payment_id']) || $paymentFile || !empty($data['utr_number']) || ($data['payment_method'] ?? '') === 'phonepe_qr') {
        $fee = floatval(get_org_setting('fee_primary_membership', defined('PRIMARY_MEMBERSHIP_FEE') ? PRIMARY_MEMBERSHIP_FEE : 20));
        $payInfo = resolve_submitted_payment($data, $paymentFile, $fee, 'primary_members', $existing['_id']);
        $update = array_merge($update, $payInfo);
        if ($paymentFile) $update['payment_proof'] = $paymentFile;
    }

    DB::updateOne('primary_members', $existing['_id'], $update);

    log_member_history(
        $prevMid ?: $existing['_id'],
        'primary',
        'rejoin_requested',
        $prevStatus,
        'rejoin_pending',
        "Fresh Primary Membership rejoining application submitted (previous status: $prevStatus, previous ID: $prevMid). Awaits Super Admin approval.",
        ['sub' => $existing['_id'], 'name' => strtoupper(trim($data['fullname'])), 'role' => 'applicant']
    );

    $history = json_decode($existing['notes_history'] ?? '[]', true) ?: [];
    $history[] = ['date' => gmdate('Y-m-d\TH:i:s\Z'), 'action' => 'rejoin_requested', 'note' => "Reapplication linked to previous ID $prevMid ($prevStatus). Previous record preserved."];
    DB::updateOne('primary_members', $existing['_id'], ['notes_history' => json_encode($history)]);

    ok(['application_ref' => $existing['_id'], 'is_rejoin' => true, 'previous_member_id' => $prevMid],
       'Rejoining application submitted and linked to your previous record. You remain inactive until Super Admin approves rejoining.', 201);
}

// ── LIST (Admin) ──────────────────────────────────────────────
if ($path === '/' && $method === 'GET') {
    $claims = require_auth();
    $role = $claims['role'] ?? '';

    if (!in_array($role, ['super_admin', 'org_member'])) {
        err('Access denied', 403);
    }

    $status = $_GET['status'] ?? 'active_all';
    $search = trim($_GET['search'] ?? '');
    $limit  = min(500, max(1, intval($_GET['limit'] ?? 200)));

    $where  = [];
    $params = [];
    $reqStatus = strtolower(trim((string)($status ?? '')));
    if ($reqStatus === 'active_all') {
        $where[]  = "app_status NOT IN ('rejected','deleted')";
    } elseif ($reqStatus === 'pending_initial' || $reqStatus === 'pending') {
        $where[]  = "app_status = 'pending'";
    } elseif ($reqStatus === 'pending_designation') {
        $where[]  = "app_status = 'approved' AND (designation IS NULL OR TRIM(designation) = '' OR LOWER(TRIM(designation)) = 'primary member') AND COALESCE(privilege_active, 0) = 0";
    } elseif ($reqStatus === 'pending_final') {
        $where[]  = "app_status = 'approved' AND COALESCE(privilege_active, 0) = 0 AND designation IS NOT NULL AND TRIM(designation) != '' AND LOWER(TRIM(designation)) != 'primary member'";
    } elseif ($reqStatus === 'active') {
        $where[]  = "app_status = 'approved' AND COALESCE(privilege_active, 0) = 1 AND LOWER(COALESCE(renewal_status,'active')) NOT IN ('suspended','terminated','resigned','dismissed','closed','inactive') AND LOWER(COALESCE(role_status,'active')) NOT IN ('suspended','terminated','resigned','dismissed','closed','inactive')";
    } elseif ($reqStatus !== 'all' && !in_array($reqStatus, ['resigned','terminated','dismissed','suspended'], true)) {
        $where[]  = "app_status = ?";
        $params[] = $status;
    }
    $actorLvl = strtolower(trim((string)($claims['designation_level'] ?? '')));
    $actorState = trim((string)($claims['state'] ?? ''));
    if ($role === 'org_member' && $actorLvl !== 'national' && $actorLvl !== 'founder' && $actorState !== '' && !in_array(strtoupper($actorState), ['ALL','NATIONAL'], true)) {
        $where[]  = "LOWER(state) = LOWER(?)";
        $params[] = $actorState;
    }
    if ($search !== '') {
        $like = '%' . $search . '%';
        $where[]  = "(fullname LIKE ? OR member_id LIKE ? OR email LIKE ? OR mobile LIKE ?)";
        $params[] = $like; $params[] = $like; $params[] = $like; $params[] = $like;
    }

    // Deleted records (soft-deleted by Super Admin) must never appear in any listing.
    $where[] = "COALESCE(app_status,'') != 'deleted' AND COALESCE(role_status,'') != 'deleted' AND COALESCE(renewal_status,'') != 'deleted'";

    $sql = "SELECT * FROM primary_members"
         . ($where ? (" WHERE " . implode(' AND ', $where)) : '')
         . " ORDER BY created_at DESC LIMIT $limit";
    $allM = DB::query($sql, $params);

    // Exclude resigned/terminated/dismissed/suspended from default active/pending list unless specifically requested
    if (!in_array($reqStatus, ['resigned', 'terminated', 'dismissed', 'suspended', 'all'], true)) {
        $allM = array_values(array_filter($allM, function($m) {
            $rst = strtolower((string)($m['renewal_status'] ?? 'active'));
            $ros = strtolower((string)($m['role_status'] ?? 'active'));
            $app = strtolower((string)($m['app_status'] ?? ''));
            return $app !== 'deleted'
                && !in_array($rst, ['resigned', 'terminated', 'dismissed', 'suspended', 'closed', 'inactive', 'deleted'], true)
                && !in_array($ros, ['resigned', 'terminated', 'dismissed', 'suspended', 'closed', 'inactive', 'deleted'], true);
        }));
    } elseif (in_array($reqStatus, ['resigned', 'terminated', 'dismissed', 'suspended'], true)) {
        $allM = array_values(array_filter($allM, function($m) use ($reqStatus) {
            $rst = strtolower((string)($m['renewal_status'] ?? ''));
            $ros = strtolower((string)($m['role_status'] ?? ''));
            return $rst === $reqStatus || $ros === $reqStatus;
        }));
    }

    if ($role === 'org_member') {
        // Organization dashboard shows only active members in the actor's level and jurisdiction.
        $allM = array_values(array_filter($allM, fn($m) => !is_inactive_member_record($m) && can_access_member_record($claims, $m)));
    }

    $pendingDesigMap = [];
    try {
        foreach (DB::query("SELECT member_id FROM designation_approvals WHERE status = 'pending'") as $da) {
            $pendingDesigMap[strtoupper((string)$da['member_id'])] = true;
        }
    } catch (Throwable $e) {}

    // Attach workflow_stage & strip private/payment fields from non-superadmins
    $allM = array_map(function($m) use ($role, $pendingDesigMap) {
        $appSt = strtolower((string)($m['app_status'] ?? 'pending'));
        $rst   = strtolower((string)($m['renewal_status'] ?? $m['role_status'] ?? 'active'));
        $midU  = strtoupper((string)($m['member_id'] ?? ''));
        if ($appSt === 'pending') $stage = '1st Approval Pending';
        elseif ($appSt === 'rejected') $stage = 'Rejected';
        elseif (in_array($rst, ['resigned', 'terminated', 'dismissed'], true)) $stage = ucfirst($rst);
        elseif (!empty($pendingDesigMap[$midU])) $stage = 'Designation Assigned — Waiting Final Approval';
        elseif (empty($m['designation'])) $stage = 'Approved — Designation Assignment Pending';
        elseif (intval($m['privilege_active'] ?? 0) === 1) $stage = 'Active Team Member';
        else $stage = 'Designation Assigned — Waiting Final Approval';
        $m['workflow_stage'] = $stage;

        $m['justify_answers'] = normalize_justify_answers($m['justify_answers'] ?? []);
        if ($role !== 'super_admin') {
            unset($m['govtid_number'], $m['govtid_file'], $m['payment_proof'],
                  $m['razorpay_payment_id'], $m['razorpay_order_id'], $m['payment_status'],
                  $m['payment_method'], $m['amount'], $m['fee_paid'],
                  $m['sign'], $m['reports']);
        }
        return $m;
    }, $allM);

    // Flag super admin records so organization members cannot offer edit/role actions on them.
    try {
        $saUsers = DB::query("SELECT _id, LOWER(email) AS email FROM users WHERE role = 'super_admin' OR COALESCE(is_founder,0) = 1");
        $saIds = []; $saEmails = [];
        foreach ($saUsers as $su) {
            $saIds[(string)$su['_id']] = true;
            if (!empty($su['email'])) $saEmails[strtolower((string)$su['email'])] = true;
        }
        foreach ($allM as &$mm) {
            $uid = (string)($mm['user_id'] ?? '');
            $memEmail = strtolower(trim((string)($mm['email'] ?? '')));
            $mm['is_super_admin'] = ($uid !== '' && isset($saIds[$uid])) || ($memEmail !== '' && isset($saEmails[$memEmail]));
        }
        unset($mm);
    } catch (Throwable $e) {}

    ok($allM);
}

// ── HIERARCHY MEMBER COUNT (STRICT ACTIVE TEAM MEMBERS ONLY) ─
if ($path === '/hierarchy-count' && $method === 'GET') {
    $claims = require_auth();
    $all = DB::query("SELECT member_id, state, district, designation_level, renewal_status, role_status FROM primary_members WHERE app_status = 'approved' AND COALESCE(privilege_active, 0) = 1");
    $cnt = 0;
    foreach ($all as $m) {
        $rst = strtolower((string)($m['renewal_status'] ?? 'active'));
        $ros = strtolower((string)($m['role_status'] ?? 'active'));
        if (in_array($rst, ['resigned', 'terminated', 'dismissed', 'suspended', 'closed', 'inactive', 'deleted'], true)) continue;
        if (in_array($ros, ['resigned', 'terminated', 'dismissed', 'suspended', 'closed', 'inactive', 'deleted'], true)) continue;
        if (can_view_jurisdiction_record($claims, $m)) $cnt++;
    }
    ok(['count' => $cnt, 'level' => $claims['designation_level'] ?? 'national', 'state' => $claims['state'] ?? '']);
}

// ── SUPERADMIN: LIFECYCLE FILTER COUNTS ──────────────────────
if ($path === '/counts' && $method === 'GET') {
    $claims = require_auth();
    if (!in_array($claims['role'] ?? '', ['super_admin', 'org_member'], true)) err('Access denied', 403);
    $rows = DB::findAll('primary_members');
    // Deleted records never appear in any dashboard or count.
    $rows = array_values(array_filter($rows, fn($m) => strtolower(trim((string)($m['app_status'] ?? ''))) !== 'deleted' && strtolower(trim((string)($m['role_status'] ?? ''))) !== 'deleted'));
    if (($claims['role'] ?? '') === 'org_member') {
        $rows = array_values(array_filter($rows, fn($m) => can_access_member_record($claims, $m)));
    }
    $counts = ['pending_initial' => 0, 'pending_designation' => 0, 'pending_final' => 0, 'active' => 0, 'rejected' => 0, 'all' => count($rows)];
    foreach ($rows as $m) {
        $app = strtolower((string)($m['app_status'] ?? 'pending'));
        $rst = strtolower((string)($m['renewal_status'] ?? 'active'));
        $ros = strtolower((string)($m['role_status'] ?? 'active'));
        $des = trim((string)($m['designation'] ?? ''));
        $priv = intval($m['privilege_active'] ?? 0) === 1;
        $inactive = in_array($rst, ['suspended','terminated','resigned','dismissed','closed','inactive','deleted'], true) || in_array($ros, ['suspended','terminated','resigned','dismissed','closed','inactive','deleted'], true);
        if ($app === 'pending') $counts['pending_initial']++;
        elseif ($app === 'rejected') $counts['rejected']++;
        elseif ($app === 'approved' && !$inactive) {
            if ($priv) $counts['active']++;
            elseif ($des === '' || strcasecmp($des, 'Primary Member') === 0) $counts['pending_designation']++;
            else $counts['pending_final']++;
        }
    }
    ok($counts);
}

// ── SUPERADMIN: APPROVE APPLICATION (COMBINED PAYMENT + MEMBERSHIP!) ──
if (($path === '/approve' || preg_match('#^/([^/]+)/approve$#', $path, $mApp)) && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $targetId = !empty($mApp[1]) ? $mApp[1] : ($data['id'] ?? '');
    if (empty($targetId)) err('Missing member internal ID');

    $member = DB::findById('primary_members', $targetId);
    if (!$member) err('Member not found', 404);
    if ($member['app_status'] !== 'pending') err('Application is not pending');
    $curPay = strtolower((string)($member['payment_status'] ?? 'pending'));
    if ($curPay === 'rejected') {
        err('Payment was previously rejected. Cannot approve application without a valid payment.', 400);
    }

    ensure_lifecycle_columns();
    $isRejoin = (($member['rejoin_status'] ?? '') === 'pending') || !empty($member['member_id']);
    $prevMid  = (string)($member['member_id'] ?: ($member['previous_member_id'] ?? ''));

    // Preserve previous official Member ID on rejoin if present; otherwise allocate new ID
    if ($isRejoin && $prevMid !== '') {
        $memberId = $prevMid;
    } else {
        $stateCode  = get_state_code($member['state']);
        $year       = date('Y');
        $seqKey     = "primary_{$stateCode}_{$year}";
        $serial     = DB::nextSequence($seqKey);
        $memberId   = 'AISU' . $stateCode . $year . str_pad($serial, 4, '0', STR_PAD_LEFT);
    }

    $now = gmdate('Y-m-d H:i:s');
    $pdo = DB::db();
    $pdo->beginTransaction();
    try {
        // Part 2: Verify & approve associated payment atomically WITH membership approval!
        DB::updateOne('primary_members', $member['_id'], [
            'member_id'            => $memberId,
            'app_status'           => 'approved',
            'app_approved_by'      => $claims['sub'],
            'app_approved_by_name' => $claims['name'],
            'app_approved_at'      => $now,
            'payment_status'       => 'verified',
            'payment_verified_by'  => $claims['sub'],
            'payment_verified_at'  => $now,
            'renewal_status'       => 'active',
            'role_status'          => 'active',
            'rejoin_status'        => $isRejoin ? 'approved' : '',
            'designation'          => $isRejoin ? '' : ($member['designation'] ?? ''),
            'designation_status'   => $isRejoin ? 'none' : ($member['designation_status'] ?? 'none'),
            'privilege_active'     => 0,
            'appointment_date'     => date('Y-m-d'),
            'expiry_date'          => date('Y-m-d', strtotime('+1 year')),
        ]);

        // Provision/link user account (DO NOT send final active-member login email until designation + final approval!)
        $existingUser = DB::findOne('users', 'email', strtolower(trim((string)$member['email'])));
        if ($existingUser) {
            DB::updateOne('users', $existingUser['_id'], [
                'role'             => in_array($existingUser['role'] ?? '', ['super_admin'], true) ? 'super_admin' : 'org_member',
                'state'            => $member['state'],
                'district'         => $member['district'],
                'mobile'           => $member['mobile'],
                'member_id'        => $memberId,
                'credentials_sent' => intval($existingUser['credentials_sent'] ?? 0),
                'status'           => 'active',
            ]);
            DB::updateOne('primary_members', $member['_id'], ['user_id' => $existingUser['_id']]);
        } else {
            $newU = DB::insert('users', [
                'name'                 => $member['fullname'],
                'email'                => strtolower(trim((string)$member['email'])),
                'password'             => hash_password(bin2hex(random_bytes(16))), // unusable random pwd until activation link
                'role'                 => 'org_member',
                'state'                => $member['state'],
                'district'             => $member['district'],
                'mobile'               => $member['mobile'],
                'member_id'            => $memberId,
                'status'               => 'active',
                'credentials_sent'     => 0,
                'must_change_password' => 1,
            ]);
            DB::updateOne('primary_members', $member['_id'], ['user_id' => $newU['_id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    log_member_history(
        $memberId, 'primary', $isRejoin ? 'rejoined_approved' : 'approved',
        $isRejoin ? 'rejoin_pending' : 'pending', 'approved',
        "Initial application & payment verified atomically by {$claims['name']}. Member ID generated: $memberId. Moved to Pending Designation Assignment.",
        $claims
    );

    // Send acknowledgement (NOT login password!) that initial approval & ID are issued
    $ackSent = false;
    try {
        $ackHtml = base_template('Initial Approval Completed — ' . htmlspecialchars($memberId),
            '<p>Dear <strong>' . htmlspecialchars($member['fullname']) . '</strong>,</p>' .
            '<p>Your Primary Membership application and payment have been <strong>approved</strong> (Member ID: <strong>' . htmlspecialchars($memberId) . '</strong>).</p>' .
            '<p>Your record has moved to <strong>Designation Assignment</strong>. Once your designation is assigned and activated, you will receive your secure account activation &amp; password setup email.</p>'
        );
        $ackSent = send_email([$member['email']], "Primary Membership Initially Approved — $memberId", $ackHtml, [], 'primary_initial_approved', $memberId);
    } catch (Throwable $e) {}

    audit_log('approve_primary_application', 'primary_members', $member['_id'],
        "Combined approval + payment verified. Member ID: $memberId", $claims);

    ok([
        'member_id'      => $memberId,
        'payment_status' => 'verified',
        'ack_email_sent' => $ackSent,
    ], "Application & payment approved together! Member ID: $memberId. Moved to Pending Designation Assignment (activation email sends upon designation activation).");
}

// ── SUPERADMIN: REJECT APPLICATION (COMBINED PAYMENT REJECTION!) ──
if (($path === '/reject' || preg_match('#^/([^/]+)/reject$#', $path, $mRej)) && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $targetId = !empty($mRej[1]) ? $mRej[1] : ($data['id'] ?? '');
    if (empty($targetId)) err('Missing member ID');
    $reason = trim($data['reason'] ?? '');
    if (!$reason) err('Rejection reason is required');

    $member = DB::findById('primary_members', $targetId);
    if (!$member) err('Member not found', 404);
    if ($member['app_status'] !== 'pending') err('Application is not pending');

    $now = gmdate('Y-m-d H:i:s');
    $pdo = DB::db();
    $pdo->beginTransaction();
    try {
        DB::updateOne('primary_members', $member['_id'], [
            'app_status'               => 'rejected',
            'app_approved_by'          => $claims['sub'],
            'app_approved_by_name'     => $claims['name'],
            'app_approved_at'          => $now,
            'app_rejection_reason'     => $reason,
            'payment_status'           => 'rejected',
            'payment_verified_by'      => $claims['sub'],
            'payment_verified_at'      => $now,
            'payment_rejection_reason' => 'Application rejected: ' . $reason,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    log_member_history($member['member_id'] ?: $member['_id'], 'primary', 'rejected',
        'pending', 'rejected', 'Application & associated payment rejected: ' . $reason, $claims);

    try { send_application_rejected($member, $reason); } catch (Throwable $e) {}
    audit_log('reject_primary_application', 'primary_members', $member['_id'], "Rejected (payment marked rejected): $reason", $claims);

    ok(['payment_status' => 'rejected'], 'Application and associated payment status marked as rejected.');
}

// ── SUPERADMIN: EDIT MEMBERSHIP ID (Part 12 — Unique + Audited!) ──
if (preg_match('#^/([^/]+)/membership-id$#', $path, $mMid) && $method === 'PUT') {
    $claims = require_super_admin();
    $member = DB::findById('primary_members', $mMid[1]) ?? DB::findOne('primary_members', 'member_id', strtoupper($mMid[1]));
    if (!$member) err('Member not found.', 404);
    $data = get_request_data();
    $newMid = strtoupper(trim((string)($data['member_id'] ?? '')));
    $reason = trim((string)($data['reason'] ?? ''));
    if ($newMid === '' || !preg_match('/^[A-Z0-9\-]{6,32}$/', $newMid)) {
        err('Invalid membership ID format. Use 6-32 alphanumeric characters (e.g. AISUIN20220001).', 422);
    }
    if ($reason === '') err('Reason for editing Membership ID is required for audit trail.', 422);

    $oldMid = (string)($member['member_id'] ?? '');
    if ($oldMid === $newMid) ok(['member_id' => $newMid], 'Membership ID unchanged.');

    $dupPm = DB::queryFirst("SELECT _id FROM primary_members WHERE UPPER(member_id) = ? AND _id != ? LIMIT 1", [$newMid, $member['_id']]);
    $dupU  = DB::queryFirst("SELECT _id FROM users WHERE UPPER(member_id) = ? AND LOWER(email) != LOWER(?) LIMIT 1", [$newMid, (string)($member['email'] ?? '')]);
    if ($dupPm || $dupU) err("Membership ID '$newMid' is already assigned to another member.", 409);

    $pdo = DB::db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE primary_members SET member_id = ? WHERE _id = ?")->execute([$newMid, $member['_id']]);
        if (!empty($member['user_id'])) {
            $pdo->prepare("UPDATE users SET member_id = ? WHERE _id = ?")->execute([$newMid, $member['user_id']]);
        } else {
            $pdo->prepare("UPDATE users SET member_id = ? WHERE LOWER(email) = LOWER(?)")->execute([$newMid, (string)($member['email'] ?? '')]);
        }
        try { $pdo->prepare("UPDATE national_leadership_appointments SET member_id = ? WHERE member_internal_id = ? OR member_id = ?")->execute([$newMid, $member['_id'], $oldMid]); } catch (Throwable $e) {}
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    log_member_history($newMid, 'primary', 'member_id_updated', $oldMid, $newMid,
        "Membership ID changed from $oldMid to $newMid by {$claims['name']} on " . gmdate('Y-m-d H:i') . " UTC. Reason: $reason", $claims);
    audit_log('edit_membership_id', 'primary_members', $member['_id'], "$oldMid -> $newMid | Reason: $reason", $claims);
    ok(['old_member_id' => $oldMid, 'member_id' => $newMid], "Membership ID updated from $oldMid to $newMid.");
}

// ── SUPERADMIN: RESEND SECURE ACTIVATION EMAIL (Part 9 & 13!) ─
if (preg_match('#^/([^/]+)/resend-activation$#', $path, $mRa) && $method === 'POST') {
    $claims = require_super_admin();
    $member = DB::findById('primary_members', $mRa[1]) ?? DB::findOne('primary_members', 'member_id', strtoupper($mRa[1]));
    if (!$member) err('Member not found.', 404);
    if (($member['app_status'] ?? '') !== 'approved' || intval($member['privilege_active'] ?? 0) !== 1) {
        err('Primary Member must complete designation assignment and final approval before receiving active-member activation email.', 400);
    }
    $u = (!empty($member['user_id']) ? DB::findById('users', $member['user_id']) : null)
        ?: DB::findOne('users', 'email', strtolower(trim((string)($member['email'] ?? ''))));
    if (!$u) err('Linked user account not found.', 404);
    $mailRes = send_account_activation_email($u['_id'], $u['email'], $member['fullname'], $member['member_id'], 'Primary', (string)($member['designation'] ?? ''));
    audit_log('resend_primary_activation', 'primary_members', $member['_id'], "Status: {$mailRes['status']}", $claims);
    ok(['email_status' => $mailRes['status'], 'sent' => $mailRes['sent'], 'error' => $mailRes['error']],
        $mailRes['sent'] ? "Activation email sent to mail service ({$u['email']})." : ("Email delivery failed: " . $mailRes['error']));
}

// ── ASSIGN DESIGNATION (Authorized admin within hierarchy) ────
if ($path === '/assign-designation' && $method === 'POST') {
    $claims = require_auth();
    $role = $claims['role'] ?? '';
    if (!in_array($role, ['super_admin', 'org_member'])) err('Access denied', 403);

    $data = get_request_data();
    if (empty($data['id']) || empty($data['designation'])) err('Missing id or designation');
    [$refNo, $effDate] = rbac_require_ref($data);

    $designation = trim($data['designation']);
    if (!is_valid_designation($designation)) {
        err('Invalid designation. Must be from the approved 77-title catalogue.');
    }
    if (is_founder_designation($designation)) {
        record_security_event('protected_designation_tamper', 'POST /api/members/assign-designation (FOUNDER)', 'critical', $claims, 'Blocked (403)');
        err('The permanent FOUNDER identity cannot be assigned through ordinary designation management.', 403);
    }
    if (designation_is_super_admin($designation) && !is_founder($claims) && !is_super_admin($claims)) {
        record_security_event('super_admin_assignment_denied', "POST /api/members/assign-designation ($designation)", 'critical', $claims, 'Blocked (403)');
        err('Only the Founder or a Super Admin can assign National President, National Vice-President, or National General Secretary designations.', 403);
    }
    $member = DB::findById('primary_members', $data['id']);
    if (!$member) err('Member not found', 404);
    guard_super_admin_target($member, $claims, 'assign a designation to');
    $targetUserCheck = (!empty($member['user_id']) ? DB::findById('users', $member['user_id']) : null)
                    ?: (!empty($member['email']) ? DB::findOne('users', 'email', strtolower((string)$member['email'])) : null);
    if (is_founder_user($targetUserCheck) && !is_founder($claims)) {
        record_security_event('founder_account_tamper', 'POST /api/members/assign-designation (on Founder)', 'critical', $claims, 'Blocked (403)');
        err('The permanent Founder account cannot be modified by other administrators.', 403);
    }
    // Organization members cannot assign designations to their own record.
    guard_org_member_self_target($claims, $member, 'assign a designation to');

    if ($member['app_status'] !== 'approved') err('Application must be approved first');
    if ($member['designation_status'] === 'approved') err('Designation already approved');

    $desigLevel = level_for_designation($designation);

    // Optional assignment jurisdiction / area (may differ from the member's home state).
    $jurFields = [];
    foreach (['state', 'district', 'mandal', 'village', 'institution'] as $jf) {
        if (isset($data[$jf]) && trim((string)$data[$jf]) !== '') $jurFields[$jf] = trim((string)$data[$jf]);
    }
    $targetJuri = array_merge([
        'state'       => $member['state'] ?? '',
        'district'    => $member['district'] ?? '',
        'mandal'      => $member['mandal'] ?? '',
        'village'     => $member['village'] ?? '',
        'institution' => $member['institution'] ?? '',
    ], $jurFields);
    $juriLabel = history_jurisdiction_label($targetJuri);

    // Org_members can only assign designations within their scope
    if ($role === 'org_member') {
        $actorLevel = $claims['designation_level'] ?? '';
        $actorRank  = DESIG_LEVEL_HIERARCHY[$actorLevel] ?? 0;
        $targetRank = DESIG_LEVEL_HIERARCHY[$desigLevel] ?? 0;
        if ($targetRank >= $actorRank) {
            err('You can only assign designations below your own level.', 403);
        }
        if (!can_access_member_record($claims, $member)) {
            err('Outside your jurisdiction.', 403);
        }
        guard_assignment_jurisdiction($claims, $targetJuri);
    }

    $isSA = ($role === 'super_admin');
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $oldDesig = (string)($member['designation'] ?? '');

    if ($isSA) {
        // Super Admin acts directly — NO unnecessary self-approval request!
        $newRole = role_for_designation($designation);
        DB::updateOne('primary_members', $member['_id'], array_merge([
            'designation'                  => $designation,
            'designation_level'            => $desigLevel,
            'level'                        => $desigLevel,
            'designation_assigned_by'      => $claims['sub'],
            'designation_assigned_by_name' => $claims['name'],
            'designation_assigned_at'      => $now,
            'designation_approved_by'      => $claims['sub'],
            'designation_approved_by_name' => $claims['name'],
            'designation_approved_at'      => $now,
            'designation_status'           => 'approved',
            'privilege_active'             => 1,
            'role_status'                  => 'active',
            'renewal_status'               => 'active',
        ], $jurFields));
        $mailRes = ['sent' => false, 'status' => 'skipped', 'error' => ''];
        $uRow = (!empty($member['user_id']) ? DB::findById('users', $member['user_id']) : null)
            ?: DB::findOne('users', 'email', strtolower(trim((string)($member['email'] ?? ''))));
        if ($uRow) {
            DB::updateOne('users', $uRow['_id'], array_merge([
                'role'              => $newRole,
                'designation'       => $designation,
                'designation_level' => $desigLevel,
                'status'            => 'active',
            ], $jurFields));
            // Part 9: Send secure activation link upon designation activation if not yet sent
            if (intval($uRow['credentials_sent'] ?? 0) === 0) {
                $mailRes = send_account_activation_email($uRow['_id'], $uRow['email'], $member['fullname'], $member['member_id'], 'Primary', $designation);
            }
        }
        $histMsg = ($oldDesig && strcasecmp($oldDesig, 'Primary Member') !== 0)
            ? "Designation changed from $oldDesig to $designation — approved directly by {$claims['name']} on " . gmdate('Y-m-d H:i') . " UTC."
            : "Designation assigned: $designation ($desigLevel) — assigned & activated directly by {$claims['name']} on " . gmdate('Y-m-d H:i') . " UTC.";
        $histMsg .= ($juriLabel !== '' ? ' Jurisdiction: ' . $juriLabel . '.' : '') . ' Ref No.: ' . $refNo . ' dated ' . $effDate . '.';
        log_member_history($member['member_id'] ?: $member['_id'], 'primary', 'appointed',
            $oldDesig, $designation, $histMsg, $claims, $refNo, $effDate, $juriLabel);
        audit_log('assign_designation_direct', 'primary_members', $member['_id'],
            "Direct SA assignment: $designation ($desigLevel) | Email: {$mailRes['status']}", $claims);
        ok(['designation_status' => 'approved', 'privilege_active' => 1, 'email_status' => $mailRes['status']],
            "Designation '$designation' assigned and activated immediately." . ($mailRes['status'] === 'sent_to_mail_service' ? ' Activation email sent to mail service.' : ($mailRes['status'] === 'failed' ? ' (Warning: email failed — ' . $mailRes['error'] . ')' : '')));
    }

    DB::updateOne('primary_members', $member['_id'], array_merge([
        'designation'                  => $designation,
        'designation_level'            => $desigLevel,
        'designation_assigned_by'      => $claims['sub'],
        'designation_assigned_by_name' => $claims['name'],
        'designation_assigned_at'      => $now,
        'designation_status'           => 'pending', // awaits superadmin approval
        'privilege_active'             => 0,         // NOT active yet
    ], $jurFields));

    // Create designation approval request
    DB::insert('designation_approvals', [
        'member_id'                => $member['member_id'],
        'member_internal_id'       => $member['_id'],
        'member_name'              => $member['fullname'],
        'designation'              => $designation,
        'designation_level'        => $desigLevel,
        'requested_by'             => $claims['sub'],
        'requested_by_name'        => $claims['name'],
        'requested_by_designation' => $claims['designation'] ?? '',
        'requested_by_level'       => $claims['designation_level'] ?? '',
        'state'                    => $targetJuri['state'],
        'district'                 => $targetJuri['district'],
        'mandal'                   => $targetJuri['mandal'],
        'village'                  => $targetJuri['village'],
        'institution'              => $targetJuri['institution'],
        'note'                     => $data['note'] ?? '',
        'ref_no'                   => $refNo,
        'effective_date'           => $effDate,
        'status'                   => 'pending',
    ]);

    $pendMsg = "Appointment requested: $designation ($desigLevel)" . ($juriLabel !== '' ? ' — ' . $juriLabel : '') . ". Ref No.: $refNo dated $effDate. Proposed by {$claims['name']}; pending Super Admin approval.";
    log_member_history($member['member_id'] ?: $member['_id'], 'primary', 'designation_assigned_pending',
        $oldDesig, $designation, $pendMsg, $claims, $refNo, $effDate, $juriLabel);

    audit_log('assign_designation', 'primary_members', $member['_id'],
        "Designation: $designation (pending SA approval)", $claims);

    ok(['designation_status' => 'pending', 'privilege_active' => 0],
        "Designation '$designation' assigned. Awaiting Super Admin approval to activate privileges.");
}

// ── SUPERADMIN: APPROVE DESIGNATION ──────────────────────────
if ($path === '/approve-designation' && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    if (empty($data['id'])) err('Missing approval ID');

    $approval = DB::findById('designation_approvals', $data['id']);
    if (!$approval) err('Approval request not found', 404);
    if ($approval['status'] !== 'pending') err('Request is not pending');

    $member = DB::findById('primary_members', $approval['member_internal_id']);
    if (!$member) err('Member record not found', 404);
    guard_super_admin_target($member, $claims, 'approve a designation for');

    $designation = $approval['designation'];
    if (is_founder_designation($designation)) {
        record_security_event('protected_designation_tamper', 'POST /api/members/approve-designation (FOUNDER)', 'critical', $claims, 'Blocked (403)');
        err('The permanent FOUNDER identity cannot be approved through ordinary designation requests.', 403);
    }
    if (designation_is_super_admin($designation) && !is_founder($claims) && !is_super_admin($claims)) {
        record_security_event('super_admin_assignment_denied', "POST /api/members/approve-designation ($designation)", 'critical', $claims, 'Blocked (403)');
        err('Only the Founder or a Super Admin can approve National President, National Vice-President, or National General Secretary designations.', 403);
    }
    $refNo = trim((string)($data['ref_no'] ?? ($approval['ref_no'] ?? '')));
    if ($refNo === '') err('Reference number (ref_no) is required.', 422);
    $effDate = trim((string)($data['effective_date'] ?? ($approval['effective_date'] ?? '')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $effDate)) $effDate = gmdate('Y-m-d');
    $newRole = role_for_designation($designation);
    $desigLevel = $approval['designation_level'];
    $now = gmdate('Y-m-d\TH:i:s\Z');

    // Apply the jurisdiction / area selected when the designation was assigned (if given).
    $jurApply = [];
    foreach (['state', 'district', 'mandal', 'village', 'institution'] as $jf) {
        if (isset($approval[$jf]) && trim((string)$approval[$jf]) !== '') $jurApply[$jf] = trim((string)$approval[$jf]);
    }
    $juriLabel = history_jurisdiction_label(array_merge($member, $jurApply));

    // Activate privileges
    DB::updateOne('primary_members', $member['_id'], array_merge([
        'designation_status'         => 'approved',
        'designation_approved_by'    => $claims['sub'],
        'designation_approved_by_name' => $claims['name'],
        'designation_approved_at'    => $now,
        'privilege_active'           => 1,
    ], $jurApply));

    // Update user account role & send secure activation email if not yet sent
    $mailRes = ['sent' => false, 'status' => 'skipped', 'error' => ''];
    $uRow = !empty($member['user_id']) ? DB::findById('users', $member['user_id']) : DB::findOne('users', 'email', strtolower(trim((string)($member['email'] ?? ''))));
    if ($uRow) {
        DB::updateOne('users', $uRow['_id'], array_merge([
            'role'              => $newRole,
            'designation'       => $designation,
            'designation_level' => $desigLevel,
        ], $jurApply));
        if (intval($uRow['credentials_sent'] ?? 0) === 0) {
            $mailRes = send_account_activation_email($uRow['_id'], $uRow['email'], $member['fullname'], $member['member_id'], 'Primary', $designation);
        }
    }

    // Mark approval record
    DB::updateOne('designation_approvals', $approval['_id'], [
        'status'           => 'approved',
        'approved_by'      => $claims['sub'],
        'approved_by_name' => $claims['name'],
        'approved_at'      => $now,
        'ref_no'           => $refNo,
        'effective_date'   => $effDate,
    ]);

    $prevDes = trim((string)($member['designation'] ?? ''));
    $histNote = ($prevDes && strcasecmp($prevDes, $designation) !== 0)
        ? "Designation changed from $prevDes to $designation — approved by {$claims['name']} on " . gmdate('Y-m-d H:i') . " UTC."
        : "Designation assigned: $designation — approved by {$claims['name']} on " . gmdate('Y-m-d H:i') . " UTC.";
    $histNote .= ($juriLabel !== '' ? ' Jurisdiction: ' . $juriLabel . '.' : '') . ' Ref No.: ' . $refNo . ' dated ' . $effDate . '.';
    log_member_history($member['member_id'], 'primary', 'designation_approved',
        $prevDes, $designation, $histNote, $claims, $refNo, $effDate, $juriLabel);
    audit_log('approve_designation', 'designation_approvals', $approval['_id'],
        "Designation: $designation -> $newRole | Email: {$mailRes['status']}", $claims);
    log_approval_audit('designation', $approval['_id'], 'approved', $claims, trim((string)($data['comment'] ?? '')));

    try { if ($mailRes['status'] === 'skipped') send_designation_approved($member, $designation); } catch (Throwable $e) {}

    ok(['role' => $newRole, 'email_status' => $mailRes['status']],
        "Designation '$designation' approved. Member now has $newRole privileges." . ($mailRes['status'] === 'sent_to_mail_service' ? ' Activation email sent to mail service.' : ($mailRes['status'] === 'failed' ? ' (Warning: email failed — ' . $mailRes['error'] . ')' : '')));
}

// ── SUPERADMIN: REJECT DESIGNATION ───────────────────────────
if ($path === '/reject-designation' && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    if (empty($data['id'])) err('Missing approval ID');
    $reason = trim($data['reason'] ?? '');
    if (!$reason) err('Rejection reason required');

    $approval = DB::findById('designation_approvals', $data['id']);
    if (!$approval) err('Approval not found', 404);
    if ($approval['status'] !== 'pending') err('Not pending');

    $now = gmdate('Y-m-d\TH:i:s\Z');
    DB::updateOne('designation_approvals', $approval['_id'], [
        'status'            => 'rejected',
        'rejected_by'       => $claims['sub'],
        'rejected_by_name'  => $claims['name'],
        'rejected_at'       => $now,
        'rejection_reason'  => $reason,
    ]);
    DB::updateOne('primary_members', $approval['member_internal_id'], [
        'designation_status'         => 'rejected',
        'designation_rejection_reason' => $reason,
        'privilege_active'           => 0,
    ]);

    $member = DB::findById('primary_members', $approval['member_internal_id']);
    log_member_history($member['member_id'] ?? '', 'primary', 'designation_rejected',
        'pending', 'rejected', 'Designation rejected: ' . $reason, $claims);
    log_approval_audit('designation', $approval['_id'], 'rejected', $claims, $reason);

    ok(null, 'Designation rejected.');
}

// ── SUPERADMIN: REQUEST CHANGES ON DESIGNATION ───────────────
if ($path === '/request-changes-designation' && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    if (empty($data['id'])) err('Missing approval ID');
    $note = trim((string)($data['note'] ?? $data['reason'] ?? ''));
    if ($note === '') err('Modification note required.');
    $approval = DB::findById('designation_approvals', $data['id']);
    if (!$approval) err('Approval not found', 404);
    DB::updateOne('designation_approvals', $approval['_id'], [
        'status'                 => 'changes_requested',
        'changes_requested_note' => $note,
    ]);
    log_approval_audit('designation', $approval['_id'], 'changes_requested', $claims, $note);
    ok(null, 'Modifications requested for designation assignment.');
}

// ── PUBLIC DIRECTORY ──────────────────────────────────────────
// Shows approved org members (minus terminated); resigned shown with date
if ($path === '/directory' && $method === 'GET') {
    $allM = DB::query(
        "SELECT member_id, fullname, designation, designation_level, state, district, institution, photo, renewal_status, resignation_date "
      . "FROM primary_members WHERE designation_status = 'approved' AND COALESCE(app_status,'approved') != 'deleted' AND (renewal_status IS NULL OR renewal_status NOT IN ('terminated','deleted')) LIMIT 500"
    );
    $public = [];
    foreach ($allM as $m) {
        $renewal = $m['renewal_status'] ?? 'active';
        $entry = [
            'member_id'   => $m['member_id'],
            'fullname'    => $m['fullname'],
            'designation' => $m['designation'],
            'level'       => $m['designation_level'],
            'state'       => $m['state'],
            'district'    => $m['district'],
            'institution' => $m['institution'],
            'photo'       => $m['photo'],
            'status'      => 'active',
        ];
        if ($renewal === 'resigned') {
            $entry['status']          = 'resigned';
            $entry['resignation_date'] = $m['resignation_date'] ?? '';
        }
        $public[] = $entry;
    }
    ok($public);
}

// ── MEMBER HISTORY (admin) ────────────────────────────────────
if (preg_match('#^/([^/]+)/history$#', $path, $m) && $method === 'GET') {
    $claims = require_auth();
    $memberId = $m[1];
    $member = DB::findById('primary_members', $memberId)
           ?? DB::findOne('primary_members', 'member_id', strtoupper($memberId));
    if (!$member) err('Not found', 404);
    if (!is_super_admin($claims) && !can_access_member_record($claims, $member)) err('Access denied', 403);

    $midKey = $member['member_id'] ?: $member['_id'];
    $history = DB::query(
        "SELECT * FROM member_history WHERE member_id = ? OR member_id = ? ORDER BY created_at ASC",
        [$midKey, $member['_id']]
    );
    foreach ($history as &$hRow) {
        if (empty($hRow['recorded_by'])) $hRow['recorded_by'] = $hRow['actor_name'] ?? '';
    }
    unset($hRow);
    // Merge any promotion_history rows (deduped) so legacy & RBAC actions always appear in Consolidated History
    $normAct = function($a) {
        $a = strtolower(trim((string)$a));
        $alias = [
            'dismissed' => 'terminated',
            'appointed' => 'appoint', 'designation_assigned' => 'appoint', 'designation_approved' => 'appoint',
            'additional_charge' => 'additional', 'additional_responsibility' => 'additional',
            'designation_assigned_pending' => 'appoint_pending',
        ];
        return $alias[$a] ?? $a;
    };
    $seen = [];
    foreach ($history as $h) {
        $seen[$normAct($h['action'] ?? '') . '|' . substr((string)($h['created_at'] ?? ''), 0, 16)] = true;
    }
    try {
        foreach (DB::loadCollection('promotion_history') as $ph) {
            $pm = (string)($ph['member_id'] ?? '');
            if ($pm !== $midKey && $pm !== $member['_id']) continue;
            $k = $normAct($ph['action'] ?? '') . '|' . substr((string)($ph['created_at'] ?? ''), 0, 16);
            if (isset($seen[$k])) continue;
            $seen[$k] = true;
            $history[] = [
                '_id'         => $ph['_id'] ?? '',
                'member_id'   => $pm,
                'record_type' => 'primary',
                'action'      => $ph['action'] ?? 'change',
                'old_value'   => $ph['old_designation'] ?? ($ph['old_role'] ?? ''),
                'new_value'   => $ph['new_designation'] ?? ($ph['new_role'] ?? ''),
                'description' => trim(($ph['note'] ?? '') . (!empty($ph['effective_date']) ? " (Effective: {$ph['effective_date']})" : '')),
                'ref_no'      => $ph['ref_no'] ?? '',
                'effective_date' => $ph['effective_date'] ?? '',
                'jurisdiction'   => $ph['jurisdiction'] ?? '',
                'actor_name'  => $ph['promoted_by_name'] ?? '',
                'recorded_by' => $ph['promoted_by_name'] ?? '',
                'created_at'  => $ph['created_at'] ?? '',
            ];
        }
    } catch (Throwable $e) {}
    // Record actions date and time wise (effective date first, then action time).
    usort($history, function ($a, $b) {
        $ka = (string)($a['effective_date'] ?: substr((string)($a['created_at'] ?? ''), 0, 10)) . '|' . (string)($a['created_at'] ?? '');
        $kb = (string)($b['effective_date'] ?: substr((string)($b['created_at'] ?? ''), 0, 10)) . '|' . (string)($b['created_at'] ?? '');
        return strcmp($ka, $kb);
    });
    ok($history);
}

// ── UPDATE RECORD (admin notes/status – append only) ─────────
if (preg_match('#^/([^/]+)$#', $path, $m) && $method === 'PUT') {
    $claims = require_auth();
    $id = $m[1];
    $member = DB::findById('primary_members', $id) ?? DB::findOne('primary_members', 'member_id', strtoupper($id));
    if (!$member) err('Not found', 404);
    $id = $member['_id'];
    $isSA = is_super_admin($claims);
    if (!$isSA && !can_access_member_record($claims, $member)) err('Access denied', 403);
    guard_org_member_self_target($claims, $member, 'update');

    $linkedUser = (!empty($member['user_id']) ? DB::findById('users', $member['user_id']) : null)
               ?: (!empty($member['email']) ? DB::findOne('users', 'email', strtolower((string)$member['email'])) : null);
    if (is_founder_user($linkedUser) && !is_founder($claims)) {
        record_security_event('founder_account_tamper', "PUT /api/members/$id", 'critical', $claims, 'Blocked (403)');
        err('Only the Founder can update the Founder profile.', 403);
    }

    $data = get_request_data();
    $allowed = ['institution', 'address', 'pin', 'city', 'district', 'department', 'org_email'];
    if ($isSA) {
        $allowed = array_merge($allowed, ['fullname', 'parent_name', 'dob', 'gender', 'email', 'mobile', 'state', 'mandal', 'village']);
    }
    $update = [];
    foreach ($allowed as $f) {
        if (!array_key_exists($f, $data)) continue;
        $val = trim((string)$data[$f]);
        if ($f === 'email') {
            if ($val === '') continue;
            $val = strtolower($val);
            if (!filter_var($val, FILTER_VALIDATE_EMAIL)) err('Invalid email address.', 422);
            $dupPm = DB::queryFirst("SELECT _id FROM primary_members WHERE LOWER(email) = ? AND _id <> ? AND COALESCE(app_status,'') != 'rejected' LIMIT 1", [$val, $id]);
            if ($dupPm) err("Email '$val' is already used by another active member.", 409);
            if ($linkedUser) {
                $dupU = DB::queryFirst("SELECT _id FROM users WHERE LOWER(email) = ? AND _id <> ? LIMIT 1", [$val, $linkedUser['_id']]);
                if ($dupU) err("Email '$val' is already used by another login account.", 409);
            }
        } elseif ($f === 'mobile') {
            if ($val === '') continue;
            $digits = preg_replace('/\D/', '', $val);
            if (!ctype_digit($digits) || strlen($digits) !== 10) err('Contact number must be 10 digits.', 422);
            $val = $digits;
        }
        $update[$f] = $val;
    }

    // Append note to history
    if (!empty($data['note'])) {
        $history = json_decode($member['notes_history'] ?? '[]', true) ?: [];
        $history[] = [
            'date'  => gmdate('Y-m-d\TH:i:s\Z'),
            'note'  => $data['note'],
            'actor' => $claims['name'],
            'role'  => $claims['role'],
        ];
        $update['notes_history'] = json_encode($history);
        log_member_history($member['member_id'], 'primary', 'note_added', null, null, $data['note'], $claims);
    }

    // Status transitions (superadmin only) — only validate when actually changing status!
    $curRenewal = strtolower(trim((string)($member['renewal_status'] ?? 'active')));
    $reqRenewal = strtolower(trim((string)($data['renewal_status'] ?? '')));
    if ($reqRenewal !== '' && $reqRenewal !== $curRenewal && $isSA) {
        $validTransitions = ['active', 'renewed', 'resigned', 'terminated'];
        if (!in_array($reqRenewal, $validTransitions, true)) err('Invalid status: ' . $reqRenewal, 422);
        if (is_founder_user($linkedUser) && in_array($reqRenewal, ['resigned', 'terminated'], true)) {
            err('The permanent Founder account cannot be marked resigned or terminated.', 403);
        }
        $update['renewal_status'] = $reqRenewal;
        if ($reqRenewal === 'resigned') {
            $update['resignation_date'] = date('Y-m-d');
            $update['privilege_active'] = 0;
        } elseif ($reqRenewal === 'terminated') {
            $update['termination_date'] = date('Y-m-d');
            $update['privilege_active'] = 0;
        } elseif (in_array($reqRenewal, ['renewed', 'active'], true)) {
            if ($reqRenewal === 'renewed') $update['expiry_date'] = date('Y-m-d', strtotime('+1 year'));
            $update['privilege_active'] = 1;
        }
        log_member_history($member['member_id'], 'primary', 'status_changed',
            $curRenewal, $reqRenewal, null, $claims);
    }

    if ($update) {
        DB::updateOne('primary_members', $id, $update);
        // Keep linked users account & leadership appointment cards synced when profile changes
        if ($linkedUser) {
            $uUpd = [];
            if (isset($update['fullname'])) $uUpd['name'] = $update['fullname'];
            if (isset($update['email']))    $uUpd['email'] = $update['email'];
            if (isset($update['mobile']))   $uUpd['mobile'] = $update['mobile'];
            if (isset($update['state']))    $uUpd['state'] = $update['state'];
            if (isset($update['district'])) $uUpd['district'] = $update['district'];
            if ($uUpd) {
                DB::updateOne('users', $linkedUser['_id'], $uUpd);
                try {
                    if (isset($uUpd['name']) || isset($uUpd['email'])) {
                        DB::execute(
                            "UPDATE national_leadership_appointments SET member_name = COALESCE(?, member_name), member_email = COALESCE(?, member_email) WHERE user_id = ?",
                            [$uUpd['name'] ?? null, $uUpd['email'] ?? null, $linkedUser['_id']]
                        );
                    }
                } catch (Throwable $e) {}
            }
        }
        audit_log('update_member', 'primary_members', $id, 'Updated: ' . implode(', ', array_keys($update)), $claims);
    }
    ok(null, 'Updated successfully');
}

// ── UPLOAD / UPDATE OWN OR SUBORDINATE MEMBER PHOTOGRAPH ─────
if ($path === '/me/photo' && $method === 'POST') {
    $claims = require_auth();
    $member = null;
    if (!empty($claims['member_id'])) $member = DB::findOne('primary_members', 'member_id', strtoupper($claims['member_id']));
    if (!$member && !empty($claims['sub'])) $member = DB::findOne('primary_members', 'user_id', $claims['sub']);
    if (!$member && !empty($claims['email'])) $member = DB::findOne('primary_members', 'email', strtolower($claims['email']));
    if (!$member) err('No primary/organization member record linked to your account.', 404);

    $file = $_FILES['photo'] ?? $_FILES['image'] ?? null;
    if (!$file) err('No photograph uploaded', 422);
    $fname = save_upload($file, 'photo');
    if (!$fname) err('Invalid image file. Use JPG, PNG, or WEBP.', 422);

    DB::updateOne('primary_members', $member['_id'], ['photo' => $fname]);
    audit_log('member_photo_updated', 'primary_members', $member['_id'], $member['member_id'] ?? '', $claims);
    ok(['photo' => $fname], 'Your photograph has been updated.');
}

if (preg_match('#^/([^/]+)/photo$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $id = $m[1];
    $member = DB::findById('primary_members', $id) ?? DB::findOne('primary_members', 'member_id', $id);
    if (!$member) err('Member not found', 404);

    $isSelf = ($member['user_id'] ?? '') === ($claims['sub'] ?? '')
        || (!empty($claims['member_id']) && strtoupper($claims['member_id']) === strtoupper($member['member_id'] ?? ''))
        || (!empty($claims['email']) && strtolower($claims['email']) === strtolower($member['email'] ?? ''));
    $actorRank  = DESIG_LEVEL_HIERARCHY[$claims['designation_level'] ?? ''] ?? 0;
    $targetRank = DESIG_LEVEL_HIERARCHY[$member['designation_level'] ?? ''] ?? 0;
    $isHigherAdmin = can_access_member_record($claims, $member) && $actorRank > $targetRank;

    if (!is_super_admin($claims) && !$isSelf && !$isHigherAdmin) {
        err('Only the member themselves, a higher-hierarchy admin, or Super Admin can update this photo.', 403);
    }

    $file = $_FILES['photo'] ?? $_FILES['image'] ?? null;
    if (!$file) err('No photograph uploaded', 422);
    $fname = save_upload($file, 'photo');
    if (!$fname) err('Invalid image file. Use JPG, PNG, or WEBP.', 422);

    DB::updateOne('primary_members', $member['_id'], ['photo' => $fname]);
    audit_log('member_photo_updated', 'primary_members', $member['_id'], $member['member_id'] ?? '', $claims);
    ok(['photo' => $fname], 'Member photograph updated.');
}

// ── SAFE IMPORT / SUPERADMIN ADD PRIMARY MEMBER (never deletes existing) ─────
if ($path === '/import' && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $records = $data['records'] ?? [];
    if (!is_array($records) || empty($records)) err('No records provided');

    $imported = 0; $skipped = 0; $emailed = 0;
    foreach ($records as $r) {
        $email = strtolower(trim($r['email'] ?? ''));
        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) { $skipped++; continue; }
        // Never overwrite existing
        if (DB::findOne('primary_members', 'email', $email)) { $skipped++; continue; }

        $plainPwd = trim((string)($r['password'] ?? ''));
        if ($plainPwd !== '' && strlen($plainPwd) < 6) err('Password must be at least 6 characters.');
        unset($r['password']);

        $desig = trim((string)($r['designation'] ?? ''));
        $desigLvl = strtolower(trim((string)($r['designation_level'] ?? 'state')));
        if ($desig !== '' && is_founder_designation($desig)) {
            record_security_event('protected_designation_tamper', 'POST /api/members/import (FOUNDER)', 'critical', $claims, 'Blocked (403)');
            err('The FOUNDER designation cannot be assigned via member import.', 403);
        }
        if ($desig !== '' && designation_is_super_admin($desig) && !is_founder($claims)) {
            record_security_event('super_admin_assignment_denied', 'POST /api/members/import (' . $desig . ')', 'critical', $claims, 'Blocked (403)');
            err('Only the Founder can appoint Super Administrator designations.', 403);
        }

        // Auto-generate member_id if blank
        $memberId = trim((string)($r['member_id'] ?? ''));
        if ($memberId === '') {
            $stateCode = get_state_code((string)($r['state'] ?? 'XX'));
            $year = date('Y');
            $serial = DB::nextSequence("primary_{$stateCode}_{$year}");
            $memberId = 'AISU' . $stateCode . $year . str_pad($serial, 4, '0', STR_PAD_LEFT);
        }

        $roleForUser = ($desig !== '' && designation_is_super_admin($desig)) ? 'super_admin' : 'org_member';
        $memberDoc = DB::insert('primary_members', array_merge($r, [
            'member_id'          => $memberId,
            'fullname'           => strtoupper(trim((string)($r['fullname'] ?? ''))),
            'email'              => $email,
            'app_status'         => 'approved',
            'app_approved_by'    => $claims['sub'],
            'app_approved_at'    => gmdate('Y-m-d\TH:i:s\Z'),
            'designation_status' => $desig !== '' ? 'approved' : 'none',
            'designation_level'  => $desigLvl,
            'privilege_active'   => 1,
            'renewal_status'     => 'active',
            'role_status'        => 'active',
        ]));

        // Create/sync linked login account and automail credentials
        $pwdToUse = $plainPwd !== '' ? $plainPwd : ('Aisu@' . substr(bin2hex(random_bytes(5)), 0, 8));
        $existingUser = DB::findOne('users', 'email', $email);
        if ($existingUser) {
            if (!is_founder_user($existingUser)) {
                DB::updateOne('users', $existingUser['_id'], [
                    'password'             => hash_password($pwdToUse),
                    'member_id'            => $memberId,
                    'designation'          => $desig ?: ($existingUser['designation'] ?? ''),
                    'designation_level'    => $desigLvl,
                    'role'                 => $roleForUser,
                    'status'               => 'active',
                    'credentials_sent'     => 1,
                    'must_change_password' => 1,
                ]);
            }
            $uid = $existingUser['_id'];
        } else {
            $newU = DB::insert('users', [
                'name'                 => strtoupper(trim((string)($r['fullname'] ?? ''))),
                'email'                => $email,
                'password'             => hash_password($pwdToUse),
                'role'                 => $roleForUser,
                'designation'          => $desig,
                'designation_level'    => $desigLvl,
                'state'                => trim((string)($r['state'] ?? '')),
                'district'             => trim((string)($r['district'] ?? '')),
                'mobile'               => trim((string)($r['mobile'] ?? '')),
                'member_id'            => $memberId,
                'status'               => 'active',
                'credentials_sent'     => 1,
                'must_change_password' => 1,
            ]);
            $uid = $newU['_id'];
        }
        DB::updateOne('primary_members', $memberDoc['_id'], ['user_id' => $uid]);

        try {
            send_membership_approved($memberDoc, $memberId, $pwdToUse);
            $emailed++;
        } catch (Throwable $e) {
            error_log('Primary member automail failed: ' . $e->getMessage());
        }
        $imported++;
    }
    audit_log('import_legacy_members', 'primary_members', '', "Imported: $imported, Emailed: $emailed, Skipped: $skipped", $claims);
    ok(['imported' => $imported, 'emailed' => $emailed, 'skipped' => $skipped], "Import complete: $imported added, credentials emailed to $emailed, $skipped skipped.");
}

// ── CSV EXPORT (superadmin) ───────────────────────────────────
if ($path === '/export/csv' && $method === 'GET') {
    require_super_admin();
    $allM = DB::findAll('primary_members');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="primary_members_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $headers = ['Member ID','Full Name','Email','Mobile','State','District','Designation',
                'Designation Level','App Status','Designation Status','Privilege Active',
                'Renewal Status','Appointment Date','Expiry Date','Created At'];
    fputcsv($out, $headers);
    foreach ($allM as $m) {
        fputcsv($out, [
            $m['member_id'], $m['fullname'], $m['email'], $m['mobile'],
            $m['state'], $m['district'], $m['designation'], $m['designation_level'],
            $m['app_status'], $m['designation_status'], $m['privilege_active'],
            $m['renewal_status'], $m['appointment_date'], $m['expiry_date'], $m['created_at'],
        ]);
    }
    fclose($out);
    exit;
}

// ── RENEWAL QUEUE — list (superadmin only) ──────────────────────────────────

// -- DESIGNATIONS PENDING / HISTORY ----------------------------------------------
// GET /members/designations/pending  (superadmin: all; org_member: own/jurisdiction)
if ($path === '/designations/pending' && $method === 'GET') {
    $claims = require_auth();
    $role = $claims['role'] ?? '';
    if (!in_array($role, ['super_admin', 'org_member'], true)) err('Access denied', 403);
    $statusF = strtolower(trim((string)($_GET['status'] ?? 'pending')));
    $rows = DB::query("SELECT * FROM designation_approvals ORDER BY created_at DESC LIMIT 300");
    $out = [];
    foreach ($rows as $r) {
        if ($statusF !== 'all' && strtolower((string)($r['status'] ?? 'pending')) !== $statusF) continue;
        if ($role !== 'super_admin') {
            $isMine = (($r['requested_by'] ?? '') === ($claims['sub'] ?? ''));
            $inJuri = can_access_member_record($claims, $r);
            if (!$isMine && !$inJuri) continue;
        }
        $out[] = $r;
    }
    ok($out, count($out) . ' designation request(s)');
}
if ($path === '/renewal-queue' && $method === 'GET') {
    $claims = require_super_admin();
    $queue = DB::findAll('renewal_queue');
    $pending = array_values(array_filter($queue, fn($r) => ($r['status'] ?? '') === 'pending_decision'));
    ok($pending, count($pending) . ' items awaiting renewal decision');
}

// ── RENEWAL DECISION — superadmin decides: renewed/resigned/terminated ───────
if ($path === '/renewal-decision' && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $renewalId = $data['renewal_id'] ?? '';
    $decision  = $data['decision'] ?? '';
    $remarks   = $data['remarks'] ?? '';

    if (!in_array($decision, ['renewed', 'resigned', 'terminated'])) {
        err('Decision must be: renewed, resigned, or terminated');
    }
    $item = DB::findOne('renewal_queue', '_id', $renewalId);
    if (!$item) err('Renewal queue item not found', 404);

    $table    = $item['member_type'] === 'student' ? 'student_members' : 'primary_members';
    $idField  = $item['member_type'] === 'student' ? 'student_id' : 'member_id';
    $memberId = $item['member_id'];

    $member = DB::findOne($table, $idField, $memberId);
    if (!$member) err("Member record not found for $memberId", 404);

    $now = gmdate('Y-m-d\TH:i:s\Z');

    if ($decision === 'renewed') {
        // Reactivate; set new approval_at to now (validity resets)
        DB::updateOne($table, $member['_id'], [
            'status'          => 'approved',
            'role_status'     => 'active',
            'approved_at'     => $now,
            'renewal_status'  => 'renewed',
            'renewed_at'      => $now,
            'renewed_by'      => $claims['sub'],
        ]);
        $user = DB::findOne('users', 'email', $member['email'] ?? '');
        if ($user) DB::updateOne('users', $user['_id'], ['status' => 'active']);
    } elseif ($decision === 'resigned') {
        DB::updateOne($table, $member['_id'], [
            'status'         => 'resigned',
            'renewal_status' => 'resigned',
            'resigned_at'    => $now,
            'resigned_by'    => $claims['sub'],
        ]);
        $user = DB::findOne('users', 'email', $member['email'] ?? '');
        if ($user) DB::updateOne('users', $user['_id'], ['status' => 'inactive', 'role' => 'user']);
    } else {
        // terminated
        DB::updateOne($table, $member['_id'], [
            'status'          => 'terminated',
            'renewal_status'  => 'terminated',
            'terminated_at'   => $now,
            'terminated_by'   => $claims['sub'],
        ]);
        $user = DB::findOne('users', 'email', $member['email'] ?? '');
        if ($user) DB::updateOne('users', $user['_id'], ['status' => 'inactive', 'role' => 'user']);
    }

    DB::updateOne('renewal_queue', $renewalId, [
        'status'     => 'decided',
        'decision'   => $decision,
        'decided_by' => $claims['sub'],
        'decided_at' => $now,
        'remarks'    => $remarks,
    ]);

    audit_log("renewal_$decision", $table, $member['_id'], $remarks, $claims);
    ok(null, "Member status updated to: $decision");
}

// ── SUPERADMIN: VERIFY MANUAL PAYMENT ─────────────────────────
if (preg_match('#^/([^/]+)/verify-payment$#', $path, $mVp) && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    process_membership_payment_verification('primary_members', 'app_status', 'app_rejection_reason', $mVp[1], $data, $claims);
}

// ── EDIT / DELETE CONSOLIDATED HISTORY ENTRY (super_admin only) ─
if (preg_match('#^/history/([^/]+)$#', $path, $mHist) && $method === 'PUT') {
    $claims = require_super_admin();
    $hid = $mHist[1];
    $data = get_request_data();
    $row = DB::findById('member_history', $hid);
    if ($row) {
        $upd = [];
        if (array_key_exists('description', $data)) $upd['description'] = trim((string)$data['description']);
        if (array_key_exists('action', $data)) $upd['action'] = trim((string)$data['action']);
        if (array_key_exists('effective_date', $data)) $upd['effective_date'] = trim((string)$data['effective_date']);
        if (array_key_exists('ref_no', $data)) $upd['ref_no'] = trim((string)$data['ref_no']);
        if ($upd) DB::updateOne('member_history', $hid, $upd);
        audit_log('edit_member_history', 'member_history', $hid, 'Consolidated history edited by Super Admin', $claims);
        ok(null, 'History entry updated.');
    }
    $ph = DB::loadCollection('promotion_history');
    $changed = false;
    foreach ($ph as &$item) {
        if (($item['_id'] ?? '') !== $hid) continue;
        if (array_key_exists('description', $data)) $item['note'] = trim((string)$data['description']);
        if (array_key_exists('effective_date', $data)) $item['effective_date'] = trim((string)$data['effective_date']);
        if (array_key_exists('ref_no', $data)) $item['ref_no'] = trim((string)$data['ref_no']);
        if (array_key_exists('action', $data)) $item['action'] = trim((string)$data['action']);
        $changed = true;
        break;
    }
    unset($item);
    if (!$changed) err('History entry not found', 404);
    DB::saveCollection('promotion_history', $ph);
    audit_log('edit_member_history', 'promotion_history', $hid, 'Consolidated history edited by Super Admin', $claims);
    ok(null, 'History entry updated.');
}
if (preg_match('#^/history/([^/]+)$#', $path, $mHist) && $method === 'DELETE') {
    $claims = require_super_admin();
    $hid = $mHist[1];
    $row = DB::findById('member_history', $hid);
    if ($row) {
        DB::deleteOne('member_history', $hid);
        audit_log('delete_member_history', 'member_history', $hid, 'Consolidated history deleted by Super Admin', $claims);
        ok(null, 'History entry deleted.');
    }
    $ph = DB::loadCollection('promotion_history');
    $before = count($ph);
    $ph = array_values(array_filter($ph, fn($item) => ($item['_id'] ?? '') !== $hid));
    if (count($ph) === $before) err('History entry not found', 404);
    DB::saveCollection('promotion_history', $ph);
    audit_log('delete_member_history', 'promotion_history', $hid, 'Consolidated history deleted by Super Admin', $claims);
    ok(null, 'History entry deleted.');
}

// ── VIEW SINGLE (wildcard — must be after all named GET routes) ─
if (preg_match('#^/([^/]+)$#', $path, $m) && $method === 'GET') {
    $claims = require_auth();
    $id = $m[1];
    $member = DB::findById('primary_members', $id)
           ?? DB::findOne('primary_members', 'member_id', strtoupper($id));
    if (!$member) err('Member not found', 404);

    if (!is_super_admin($claims) && !can_access_member_record($claims, $member)) {
        err('Access denied: outside your jurisdiction', 403);
    }
    $member['justify_answers'] = normalize_justify_answers($member['justify_answers'] ?? []);
    if (!is_super_admin($claims)) {
        unset($member['govtid_number'], $member['govtid_file'],
              $member['payment_proof'], $member['sign'], $member['reports']);
    }
    ok($member);
}

// ── DESCRIPTIVE UPDATE (org_member -> pending superadmin approval; super_admin -> immediate) ─
if (preg_match('#^/([^/]+)/descriptive-update$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    if (!in_array($claims['role'] ?? '', ['super_admin', 'org_member'])) err('Access denied', 403);
    $member = DB::findById('primary_members', $m[1]) ?? DB::findOne('primary_members', 'member_id', strtoupper($m[1]));
    if (!$member) err('Member not found', 404);
    if (!is_super_admin($claims) && !can_access_member_record($claims, $member)) err('Outside your jurisdiction', 403);
    guard_org_member_self_target($claims, $member, 'update the consolidated data of');

    $data = get_request_data();
    $desc = trim($data['description'] ?? '');
    if (!$desc) err('Description is required');
    $isSA = is_super_admin($claims);

    $hist = DB::insert('member_history', [
        'member_id'   => $member['member_id'] ?: $member['_id'],
        'record_type' => $data['record_type'] ?? 'descriptive_update',
        'description' => $desc,
        'action'      => $isSA ? 'approved' : 'pending_approval',
        'recorded_by' => $claims['name'] ?? $claims['sub'],
        'recorded_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
    ok($hist, $isSA ? 'Descriptive update recorded.' : 'Descriptive update submitted for superadmin approval.', 201);
}

// ── DELETE MEMBER (superadmin only — revokes all privileges & hides from Our Team) ──
if (preg_match('#^/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_super_admin();
    $id = $m[1];
    $member = DB::findById('primary_members', $id)
           ?? DB::findOne('primary_members', 'member_id', strtoupper($id));
    if (!$member) err('Member not found', 404);

    // Protect Founder / Super Admin only if deleting a non-rejected record
    $isRejectedRec = strtolower((string)($member['app_status'] ?? '')) === 'rejected';
    $linkedUser = !empty($member['user_id']) ? DB::findById('users', $member['user_id']) : null;
    if (!$linkedUser && !empty($member['email']) && !$isRejectedRec) $linkedUser = DB::findOne('users', 'email', strtolower($member['email']));
    if (!$isRejectedRec && is_founder_user($linkedUser)) {
        record_security_event('founder_account_tamper', 'DELETE /api/members/' . $id, 'critical', $claims, 'Blocked (403)');
        err('The Founder cannot be deleted or removed.', 403);
    }
    if (!$isRejectedRec && $linkedUser && ($linkedUser['role'] ?? '') === 'super_admin' && !is_founder($claims)) {
        record_security_event('super_admin_assignment_denied', 'DELETE /api/members/' . $id, 'critical', $claims, 'Blocked (403)');
        err('Only the Founder can remove a Super Administrator.', 403);
    }

    // Revoke all privileges on linked user account only if deleting a non-rejected record with no other active membership
    $otherActive = !empty($member['email'])
        ? DB::queryFirst("SELECT _id FROM primary_members WHERE LOWER(email) = ? AND _id != ? AND COALESCE(app_status,'') != 'rejected' LIMIT 1", [strtolower($member['email']), $member['_id']])
        : null;
    if (!$isRejectedRec && !$otherActive && $linkedUser) {
        $nextSv = intval($linkedUser['session_version'] ?? 1) + 1;
        DB::updateOne('users', $linkedUser['_id'], [
            'role'             => 'user',
            'status'           => 'inactive',
            'designation'      => '',
            'designation_level'=> '',
            'security_access'  => 0,
            'is_evaluator'     => 0,
            'session_version'  => $nextSv,
        ]);
    }

    DB::deleteOne('primary_members', $member['_id']);
    audit_log('delete_member', 'primary_members', $member['_id'], "Deleted & privileges revoked: " . ($member['fullname'] ?? ''), $claims);
    ok(null, 'Member deleted, all privileges revoked, and removed from public team display.');
}

// ── COUNT (org_member / super_admin) ───────────────────────────
if ($path === '/count' && $method === 'GET') {
    require_role('org_member');
    ok(['count' => DB::count('primary_members')]);
}

err('Endpoint not found', 404);

// ── Helpers ───────────────────────────────────────────────────
function get_state_code(string $state): string {
    $map = [
        'andhra pradesh' => 'AP', 'arunachal pradesh' => 'AR', 'assam' => 'AS',
        'bihar' => 'BR', 'chhattisgarh' => 'CG', 'goa' => 'GA', 'gujarat' => 'GJ',
        'haryana' => 'HR', 'himachal pradesh' => 'HP', 'jammu and kashmir' => 'JK',
        'jammu & kashmir' => 'JK', 'jharkhand' => 'JH', 'karnataka' => 'KA',
        'kerala' => 'KL', 'madhya pradesh' => 'MP', 'maharashtra' => 'MH',
        'manipur' => 'MN', 'meghalaya' => 'ML', 'mizoram' => 'MZ',
        'nagaland' => 'NL', 'odisha' => 'OR', 'orissa' => 'OR', 'punjab' => 'PB',
        'rajasthan' => 'RJ', 'sikkim' => 'SK', 'tamil nadu' => 'TN',
        'telangana' => 'TS', 'tripura' => 'TR', 'uttarakhand' => 'UK',
        'uttar pradesh' => 'UP', 'west bengal' => 'WB',
        'andaman and nicobar islands' => 'AN', 'andaman & nicobar islands' => 'AN',
        'chandigarh' => 'CH', 'dadra and nagar haveli' => 'DH',
        'dadra and nagar haveli and daman and diu' => 'DH',
        'daman and diu' => 'DD', 'delhi' => 'DL', 'nct of delhi' => 'DL',
        'ladakh' => 'LA', 'lakshadweep' => 'LD',
        'pondicherry' => 'PY', 'puducherry' => 'PY',
    ];
    return strtoupper($map[strtolower(trim($state))] ?? substr(preg_replace('/[^A-Za-z]/', '', $state), 0, 2) ?: 'XX');
}
