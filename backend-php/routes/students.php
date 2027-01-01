<?php
// =============================================================
//  routes/students.php – Student Membership v2.0
//  - Public self-apply
//  - ANY org_member can add student manually (offline)
//  - All additions require superadmin approval
//  - Student ID generated only after approval
// =============================================================

require_once __DIR__ . '/../email_service.php';
require_once __DIR__ . '/../rbac.php';

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

$REQUIRED = ['fullname','parent_name','dob','age','gender','address','pin',
             'institution','state','district','city','mobile','email',
             'heard_about','mode_of_submission'];

// ── SUBMIT (Public self-apply) ─────────────────────────────────
if ($path === '/apply' && $method === 'POST') {
    $data = $_POST;
    $missing = validate_required($data, $REQUIRED);
    if ($missing) err('Missing: ' . implode(', ', $missing));

    $age = validated_age($data['age'] ?? '', 10, 35);

    $mobile = preg_replace('/\D/', '', trim($data['mobile']));
    if (!ctype_digit($mobile) || strlen($mobile) !== 10) err('Mobile must be 10 digits');

    $email = strtolower(trim($data['email']));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) err('Invalid email address');
    if (!email_otp_token_ok($email, (string)($data['email_verify_token'] ?? ''), 'student_membership')) {
        err('Please verify your email address with OTP before submitting the form.', 422);
    }

    // Allow rejected students to reapply while keeping rejected records intact in Rejected list
    if (DB::queryFirst("SELECT _id FROM student_members WHERE LOWER(email) = ? AND COALESCE(status,'') != 'rejected' LIMIT 1", [$email])) {
        err('An application with this email already exists.');
    }

    $paymentFile = save_upload($_FILES['payment_proof'] ?? null, 'payment');
    $fee = floatval(get_org_setting('fee_student_membership', defined('STUDENT_MEMBERSHIP_FEE') ? STUDENT_MEMBERSHIP_FEE : 10));
    $payInfo = resolve_submitted_payment($data, $paymentFile, $fee);

    $doc = DB::insert('student_members', array_merge([
        'student_id'          => '',  // set after superadmin approval
        'fullname'            => strtoupper(trim($data['fullname'])),
        'parent_name'         => trim($data['parent_name'] ?? ''),
        'dob'                 => $data['dob'] ?? '',
        'age'                 => $age,
        'gender'              => $data['gender'] ?? '',
        'address'             => $data['address'] ?? '',
        'pin'                 => $data['pin'] ?? '',
        'institution'         => $data['institution'] ?? '',
        'state'               => $data['state'] ?? '',
        'district'            => $data['district'] ?? '',
        'mandal'              => trim((string)($data['mandal'] ?? '')),
        'village'             => trim((string)($data['village'] ?? '')),
        'city'                => $data['city'] ?? '',
        'mobile'              => $mobile,
        'email'               => $email,
        'heard_about'         => $data['heard_about'] ?? '',
        'payment_proof'       => $paymentFile,
        'mode_of_submission'  => $data['mode_of_submission'] ?? '',
        'referral_code'       => strtoupper(trim((string)($data['referral_code'] ?? ''))),
        'added_by'            => null,
        'added_method'        => 'self',
        'status'              => 'pending',
    ], $payInfo));

    try { send_student_application_received($doc); } catch (Exception $e) {}
    try { notify_roles_inapp(['super_admin'], 'student_application', 'New Student Membership Application', ($doc['fullname'] ?? 'New applicant') . ' submitted a student membership application for review.', 'admin?panel=student-members'); } catch (Throwable $e) {}
    ok(['application_ref' => $doc['_id']],
       'Application submitted! Your Student ID will be emailed after superadmin approval.', 201);
}

// ── MANUAL ADD by org_member / super_admin (offline data) ──────
if ($path === '/add-manual' && $method === 'POST') {
    $claims = require_permission('students.add_manual');
    $data = get_request_data();
    $isSA = is_super_admin($claims);
    $req = $isSA ? ['fullname', 'email', 'mobile', 'state', 'institution'] : $REQUIRED;
    $missing = validate_required($data, $req);
    if ($missing) err('Missing: ' . implode(', ', $missing));

    $ageRaw = trim((string)($data['age'] ?? ''));
    $ageVal = $ageRaw === '' ? 0 : validated_age($ageRaw, 1, 120);

    $mobile = preg_replace('/\D/', '', trim($data['mobile']));
    if (!ctype_digit($mobile) || strlen($mobile) !== 10) err('Mobile must be 10 digits');

    $email = strtolower(trim($data['email']));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) err('Invalid email address');

    // Allow re-adding previously rejected students while keeping rejected records intact
    if (DB::queryFirst("SELECT _id FROM student_members WHERE LOWER(email) = ? AND COALESCE(status,'') != 'rejected' LIMIT 1", [$email])) {
        err('A student with this email already exists.');
    }

    if (!$isSA) {
        if (!can_view_jurisdiction_record($claims, $data)) {
            record_security_event('jurisdiction_violation', 'POST /api/students/add-manual', 'high', $claims, 'Blocked (403)');
            err('Access denied: student jurisdiction must be within your assigned hierarchy.', 403);
        }
    }
    if ($jErr = validate_jurisdiction_combo(trim((string)($data['state'] ?? '')), trim((string)($data['district'] ?? '')), trim((string)($data['mandal'] ?? '')), trim((string)($data['village'] ?? '')))) {
        err($jErr, 422);
    }

    $providedPwd = trim((string)($data['password'] ?? ''));
    if ($providedPwd !== '' && strlen($providedPwd) < 6) {
        err('Password must be at least 6 characters.');
    }

    if ($isSA) {
        $stateCode = get_state_code_student($data['state']);
        $year      = date('Y');
        $seqKey    = "student_{$stateCode}_{$year}";
        $serial    = DB::nextSequence($seqKey);
        $studentId = 'AISUSM' . $stateCode . $year . str_pad($serial, 4, '0', STR_PAD_LEFT);
        $now       = gmdate('Y-m-d\TH:i:s\Z');
        $plainPwd  = $providedPwd !== '' ? $providedPwd : ('Stu@' . substr(bin2hex(random_bytes(5)), 0, 8));

        $doc = DB::insert('student_members', [
            'student_id'          => $studentId,
            'fullname'            => strtoupper(trim($data['fullname'])),
            'parent_name'         => trim($data['parent_name'] ?? ''),
            'dob'                 => $data['dob'] ?? null,
            'age'                 => $ageVal,
            'gender'              => $data['gender'] ?? '',
            'address'             => $data['address'] ?? '',
            'pin'                 => $data['pin'] ?? '',
            'institution'         => trim($data['institution']),
            'state'               => trim($data['state']),
            'district'            => trim($data['district'] ?? ''),
            'city'                => trim($data['city'] ?? ''),
            'mobile'              => $mobile,
            'email'               => $email,
            'heard_about'         => $data['heard_about'] ?? 'Admin Added',
            'mode_of_submission'  => 'offline',
            'payment_proof'       => '',
            'razorpay_payment_id' => '',
            'payment_status'      => 'manual',
            'added_by'            => $claims['sub'],
            'added_by_name'       => $claims['name'] ?? '',
            'added_method'        => 'manual',
            'status'              => 'approved',
            'approved_by'         => $claims['sub'],
            'approved_by_name'    => $claims['name'] ?? '',
            'approved_at'         => $now,
            'expiry_date'         => date('Y-m-d', strtotime('+1 year')),
        ]);

        $existingUser = DB::findOne('users', 'email', $email);
        if ($existingUser) {
            DB::updateOne('users', $existingUser['_id'], [
                'password'             => hash_password($plainPwd),
                'role'                 => in_array(strtolower((string)($existingUser['role'] ?? '')), ['super_admin','org_member'], true) ? $existingUser['role'] : 'student',
                'student_id'           => $studentId,
                'institution'          => trim($data['institution']),
                'must_change_password' => 1,
                'status'               => 'active',
            ]);
            $uid = $existingUser['_id'];
        } else {
            $newU = DB::insert('users', [
                'name'                 => strtoupper(trim($data['fullname'])),
                'email'                => $email,
                'password'             => hash_password($plainPwd),
                'role'                 => 'student',
                'state'                => trim($data['state']),
                'district'             => trim($data['district'] ?? ''),
                'mobile'               => $mobile,
                'student_id'           => $studentId,
                'institution'          => trim($data['institution']),
                'status'               => 'active',
                'credentials_sent'     => 1,
                'must_change_password' => 1,
            ]);
            $uid = $newU['_id'];
        }
        DB::updateOne('student_members', $doc['_id'], ['user_id' => $uid]);

        $mailSent = false;
        try {
            send_student_account_created($doc, $studentId, $plainPwd);
            $mailSent = true;
        } catch (Throwable $e) {
            error_log('Student automail failed: ' . $e->getMessage());
        }
        audit_log('add_student_superadmin', 'student_members', $doc['_id'], "Student ID: $studentId | Email sent: " . ($mailSent ? 'yes' : 'no'), $claims);

        ok([
            'application_ref' => $doc['_id'],
            'student_id'      => $studentId,
            'email_dispatched'=> $mailSent,
        ], "Student added & approved (ID: $studentId). Login credentials emailed to $email.", 201);
    }

    $doc = DB::insert('student_members', [
        'student_id'          => '',  // set after superadmin approval
        'fullname'            => strtoupper(trim($data['fullname'])),
        'parent_name'         => trim($data['parent_name'] ?? ''),
        'dob'                 => $data['dob'] ?? '',
        'age'                 => $ageVal,
        'gender'              => $data['gender'] ?? '',
        'address'             => $data['address'] ?? '',
        'pin'                 => $data['pin'] ?? '',
        'institution'         => $data['institution'] ?? '',
        'state'               => $data['state'] ?? '',
        'district'            => $data['district'] ?? '',
        'mandal'              => trim((string)($data['mandal'] ?? '')),
        'village'             => trim((string)($data['village'] ?? '')),
        'city'                => $data['city'] ?? '',
        'mobile'              => $mobile,
        'email'               => $email,
        'heard_about'         => $data['heard_about'] ?? '',
        'mode_of_submission'  => 'offline',
        'payment_proof'       => '',
        'razorpay_payment_id' => '',
        'payment_status'      => 'manual',
        'added_by'            => $claims['sub'],
        'added_by_name'       => $claims['name'],
        'added_method'        => 'manual',
        'status'              => 'pending',  // superadmin approval required
    ]);

    // Notify superadmins of pending manual addition
    try { send_student_manual_add_notification($doc, $claims['name']); } catch (Exception $e) {}

    ok(['application_ref' => $doc['_id']],
       'Student added manually. Awaiting superadmin approval to activate.', 201);
}

// ── LIST (admin) ───────────────────────────────────────────────
if ($path === '/' && $method === 'GET') {
    $claims = require_auth();
    $role = $claims['role'] ?? '';
    if (!in_array($role, ['super_admin', 'org_member'])) err('Access denied', 403);

    $allS = DB::findAll('student_members');

    // org_member: only their jurisdiction (national sees all; state/district scoped)
    if ($role === 'org_member') {
        $allS = array_values(array_filter($allS, fn($s) => can_view_jurisdiction_record($claims, $s)));
    }

    $status = $_GET['status'] ?? 'active_all';
    if ($status === 'active_all') {
        // Hide rejected applications from default listing
        $allS = array_values(array_filter($allS, fn($s) => ($s['status'] ?? '') !== 'rejected'));
    } elseif ($status !== 'all') {
        $allS = array_values(array_filter($allS, fn($s) => ($s['status'] ?? '') === $status));
    }
    $credMap = [];
    foreach (DB::query("SELECT _id, credentials_sent FROM users") as $u) {
        $credMap[$u['_id']] = intval($u['credentials_sent'] ?? 1);
    }
    $allS = array_map(function($s) use ($credMap, $role) {
        $uid = $s['user_id'] ?? '';
        $s['credentials_sent'] = ($uid && isset($credMap[$uid])) ? $credMap[$uid] : 1;
        if ($role !== 'super_admin') {
            unset($s['payment_proof'], $s['razorpay_payment_id'], $s['razorpay_order_id'],
                  $s['payment_status'], $s['payment_method'], $s['amount'], $s['fee_paid']);
        }
        return $s;
    }, $allS);
    ok($allS);
}

// ── SUPERADMIN: APPROVE (COMBINED PAYMENT + STUDENT APPROVAL!) ─
if (($path === '/approve' || preg_match('#^/([^/]+)/approve$#', $path, $mApp)) && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $targetId = !empty($mApp[1]) ? $mApp[1] : ($data['id'] ?? '');
    if (empty($targetId)) err('Missing student record ID');

    $student = DB::findById('student_members', $targetId);
    if (!$student) err('Student not found', 404);
    if ($student['status'] !== 'pending') err('Not pending');
    $curPay = strtolower((string)($student['payment_status'] ?? 'pending'));
    $fee    = floatval(get_org_setting('fee_student_membership', defined('STUDENT_MEMBERSHIP_FEE') ? STUDENT_MEMBERSHIP_FEE : 10));
    if ($curPay === 'rejected') {
        err('Payment was previously rejected. Cannot approve student application without a valid payment.', 400);
    }

    // Generate student ID after approval
    $stateCode = get_state_code_student($student['state']);
    $year      = date('Y');
    $seqKey    = "student_{$stateCode}_{$year}";
    $serial    = DB::nextSequence($seqKey);
    $studentId = 'AISUSM' . $stateCode . $year . str_pad($serial, 4, '0', STR_PAD_LEFT);

    $now = gmdate('Y-m-d H:i:s');
    $pdo = DB::db();
    $pdo->beginTransaction();
    try {
        // Part 3: Verify & approve associated payment atomically WITH student membership!
        DB::updateOne('student_members', $student['_id'], [
            'student_id'          => $studentId,
            'status'              => 'approved',
            'payment_status'      => 'verified',
            'payment_verified_by' => $claims['sub'],
            'payment_verified_at' => $now,
            'approved_by'         => $claims['sub'],
            'approved_by_name'    => $claims['name'],
            'approved_at'         => $now,
            'expiry_date'         => date('Y-m-d', strtotime('+1 year')),
        ]);

        // Prevent duplicate user accounts if email already exists
        $stuEmail = strtolower(trim((string)$student['email']));
        $existingU = DB::findOne('users', 'email', $stuEmail);
        if ($existingU) {
            DB::updateOne('users', $existingU['_id'], [
                'role'        => in_array(strtolower((string)($existingU['role'] ?? '')), ['super_admin','org_member'], true) ? $existingU['role'] : 'student',
                'student_id'  => $studentId,
                'institution' => $student['institution'],
                'state'       => $student['state'],
                'district'    => $student['district'],
                'status'      => 'active',
            ]);
            $uid = $existingU['_id'];
        } else {
            $newU = DB::insert('users', [
                'name'                 => $student['fullname'],
                'email'                => $stuEmail,
                'password'             => hash_password(bin2hex(random_bytes(16))), // random until activation link used
                'role'                 => 'student',
                'state'                => $student['state'],
                'district'             => $student['district'],
                'mobile'               => $student['mobile'],
                'student_id'           => $studentId,
                'institution'          => $student['institution'],
                'status'               => 'active',
                'credentials_sent'     => 0,
                'must_change_password' => 1,
            ]);
            $uid = $newU['_id'];
        }
        DB::updateOne('student_members', $student['_id'], ['user_id' => $uid]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    // Part 8: Send secure one-time activation/password setup email (NO plaintext password!)
    $mailRes = send_account_activation_email($uid, $stuEmail, $student['fullname'], $studentId, 'Student');

    if (!empty($student['referral_code']) && $fee > 0) {
        try {
            require_once __DIR__ . '/../referral_lib.php';
            record_referral_attribution(
                (string)$student['referral_code'],
                'student_membership',
                (string)$studentId,
                floatval($fee),
                'verified',
                (string)$uid
            );
        } catch (Throwable $e) { error_log('student referral attr err: ' . $e->getMessage()); }
    }
    audit_log('approve_student', 'student_members', $student['_id'], "Student ID: $studentId | Payment: verified | Email: {$mailRes['status']}", $claims);

    ok([
        'student_id'     => $studentId,
        'payment_status' => 'verified',
        'email_status'   => $mailRes['status'],
        'email_sent'     => $mailRes['sent'],
        'email_error'    => $mailRes['error'],
    ], "Approved & payment verified! Student ID: $studentId. " . ($mailRes['sent'] ? 'Activation link sent to mail service.' : ('WARNING: Email failed — ' . $mailRes['error'])));
}

// ── SUPERADMIN: REJECT (COMBINED PAYMENT REJECTION!) ──────────
if (($path === '/reject' || preg_match('#^/([^/]+)/reject$#', $path, $mRej)) && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $targetId = !empty($mRej[1]) ? $mRej[1] : ($data['id'] ?? '');
    if (empty($targetId)) err('Missing ID');
    $reason = trim($data['reason'] ?? '');
    if (!$reason) err('Rejection reason required');

    $student = DB::findById('student_members', $targetId);
    if (!$student) err('Not found', 404);
    if ($student['status'] !== 'pending') err('Not pending');

    $now = gmdate('Y-m-d H:i:s');
    $pdo = DB::db();
    $pdo->beginTransaction();
    try {
        DB::updateOne('student_members', $student['_id'], [
            'status'                   => 'rejected',
            'payment_status'           => 'rejected',
            'payment_verified_by'      => $claims['sub'],
            'payment_verified_at'      => $now,
            'payment_rejection_reason' => 'Application rejected: ' . $reason,
            'approved_by'              => $claims['sub'],
            'approved_by_name'         => $claims['name'],
            'approved_at'              => $now,
            'rejection_reason'         => $reason,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    try { send_application_rejected($student, $reason); } catch (Throwable $e) {}
    if (!empty($student['referral_code'])) {
        try {
            require_once __DIR__ . '/../referral_lib.php';
            reverse_referral_attribution('student_membership', (string)($student['student_id'] ?: $student['_id']), $reason);
        } catch (Throwable $e) { error_log('student referral rev err: ' . $e->getMessage()); }
    }
    audit_log('reject_student', 'student_members', $student['_id'], "Rejected (payment marked rejected): $reason", $claims);
    ok(['payment_status' => 'rejected'], 'Application and associated payment status marked as rejected.');
}

// ── SUPERADMIN: RESEND STUDENT ACTIVATION EMAIL (Part 8 & 13) ─
if (preg_match('#^/([^/]+)/resend-activation$#', $path, $mSra) && $method === 'POST') {
    $claims = require_super_admin();
    $student = DB::findById('student_members', $mSra[1]) ?? DB::findOne('student_members', 'student_id', strtoupper($mSra[1]));
    if (!$student) err('Student not found.', 404);
    if (($student['status'] ?? '') !== 'approved') err('Only approved students can receive activation emails.', 400);
    $u = (!empty($student['user_id']) ? DB::findById('users', $student['user_id']) : null)
        ?: DB::findOne('users', 'email', strtolower(trim((string)($student['email'] ?? ''))));
    if (!$u) err('Linked user account not found.', 404);
    $mailRes = send_account_activation_email($u['_id'], $u['email'], $student['fullname'], $student['student_id'], 'Student');
    audit_log('resend_student_activation', 'student_members', $student['_id'], "Status: {$mailRes['status']}", $claims);
    ok(['email_status' => $mailRes['status'], 'sent' => $mailRes['sent'], 'error' => $mailRes['error']],
        $mailRes['sent'] ? "Activation email sent to mail service ({$u['email']})." : ("Email delivery failed: " . $mailRes['error']));
}

// ── VIEW ───────────────────────────────────────────────────────
if (preg_match('#^/([^/]+)$#', $path, $m) && $method === 'GET') {
    $claims = require_auth();
    $id = $m[1];
    $student = DB::findById('student_members', $id)
            ?? DB::findOne('student_members', 'student_id', strtoupper($id));
    if (!$student) err('Not found', 404);

    $role = $claims['role'] ?? '';
    if ($role !== 'super_admin') {
        // org_member: only own state
        $actorState = $claims['state'] ?? '';
        if ($actorState && $student['state'] !== $actorState) err('Access denied', 403);
    }
    ok($student);
}

// ── CSV EXPORT ─────────────────────────────────────────────────
if ($path === '/export/csv' && $method === 'GET') {
    require_super_admin();
    $allS = DB::findAll('student_members');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="student_members_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Student ID','Full Name','Email','Mobile','State','District','Institution','Status','Added Method','Approved At','Expiry Date']);
    foreach ($allS as $s) {
        fputcsv($out, [$s['student_id'],$s['fullname'],$s['email'],$s['mobile'],
            $s['state'],$s['district'],$s['institution'],$s['status'],
            $s['added_method'],$s['approved_at'],$s['expiry_date']]);
    }
    fclose($out); exit;
}

// ── SUPERADMIN: VERIFY MANUAL PAYMENT ─────────────────────────
if (preg_match('#^/([^/]+)/verify-payment$#', $path, $mVp) && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    process_membership_payment_verification('student_members', 'status', 'rejection_reason', $mVp[1], $data, $claims);
}

// ── UPDATE STUDENT (superadmin) ────────────────────────────────
if (preg_match('#^/([^/]+)$#', $path, $m) && $method === 'PUT') {
    $claims = require_super_admin();
    $student = DB::findById('student_members', $m[1]);
    if (!$student) err('Student not found', 404);
    $data = get_request_data();
    $allowed = ['fullname','parent_name','dob','gender','address','pin','institution','state','district','city','mobile','email','status','expiry_date'];
    $upd = [];
    foreach ($allowed as $f) {
        if (array_key_exists($f, $data)) $upd[$f] = $data[$f];
    }
    if ($upd) DB::updateOne('student_members', $student['_id'], $upd);
    audit_log('update_student', 'student_members', $student['_id'], json_encode(array_keys($upd)), $claims);
    ok(null, 'Student updated.');
}

// ── DELETE STUDENT (superadmin) ────────────────────────────────
if (preg_match('#^/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_super_admin();
    $student = DB::findById('student_members', $m[1]);
    if (!$student) err('Student not found', 404);
    // Deactivate and sign out the linked login account so deleted data is inactive everywhere.
    $linked = (!empty($student['user_id']) ? DB::findById('users', $student['user_id']) : null)
           ?: (!empty($student['email']) ? DB::findOne('users', 'email', strtolower((string)$student['email'])) : null);
    if ($linked && !is_founder_user($linked)) {
        DB::updateOne('users', $linked['_id'], [
            'role'            => 'user',
            'status'          => 'inactive',
            'designation'     => '',
            'designation_level' => '',
            'session_version' => intval($linked['session_version'] ?? 1) + 1,
        ]);
    }
    DB::deleteOne('student_members', $student['_id']);
    audit_log('delete_student', 'student_members', $student['_id'], "Deleted: " . ($student['fullname'] ?? ''), $claims);
    ok(null, 'Student deleted.');
}

err('Endpoint not found', 404);

function get_state_code_student(string $state): string {
    // State code map (inlined to avoid circular dependency with members.php)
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
