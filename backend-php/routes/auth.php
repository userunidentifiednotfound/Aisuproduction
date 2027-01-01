<?php
// =============================================================
//  routes/auth.php – Login, Password Reset, Token Refresh v2.0
//  Security: strict input validation, no special characters in
//  non-email fields, secure OTP flow, bcrypt passwords.
// =============================================================

require_once __DIR__ . '/../rbac.php';
require_once __DIR__ . '/../email_service.php';

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

function check_auth_rate_limit(string $bucket, int $max = 15, int $windowSec = 900): void {
    $ip = preg_replace('/[^a-zA-Z0-9_.:-]/', '_', $_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $f  = sys_get_temp_dir() . "/aisu_rl_{$bucket}_{$ip}.json";
    $now = time();
    $hits = [];
    if (is_file($f)) {
        $hits = array_values(array_filter(json_decode((string)@file_get_contents($f), true) ?: [], fn($t) => ($now - $t) < $windowSec));
    }
    if (count($hits) >= $max) {
        if ($bucket === 'login') {
            record_security_event('rate_limit_exceeded', 'POST /api/auth/login (rate limit)', 'high', [
                'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
                'details' => "Exceeded $max attempts in {$windowSec}s window",
            ], 'Blocked (429)');
        }
        err('Too many attempts. Please wait 15 minutes and try again.', 429);
    }
    $hits[] = $now;
    @file_put_contents($f, json_encode($hits));
}

/**
 * Resolve the effective role at request time.
 * - super_admin / org_member whose primary membership is resigned, terminated,
 *   dismissed, currently suspended, or has privileges revoked -> 'user'.
 * - student whose student membership is not approved or has expired -> 'user'.
 * Returns [effectiveRole, restrictedFlag].
 */
function effective_user_role(array $user): array {
    // Permanent Founder always retains supreme super_admin access
    if (function_exists('is_founder_user') && is_founder_user($user)) {
        return ['super_admin', false];
    }
    $role = strtolower((string)($user['role'] ?? 'user'));
    $restricted = false;

    $primary = function () use ($user): ?array {
        $pm = null;
        if (!empty($user['member_id'])) {
            $pm = DB::findOne('primary_members', 'member_id', $user['member_id']);
        }
        if (!$pm && !empty($user['email'])) {
            $pm = DB::queryFirst("SELECT * FROM primary_members WHERE LOWER(email) = ? LIMIT 1", [strtolower((string)$user['email'])]);
        }
        return $pm ?: null;
    };
    $membershipEnded = function (?array $pm): bool {
        if (!$pm) return false;
        $renewal = strtolower((string)($pm['renewal_status'] ?? 'active'));
        $roleSt  = strtolower((string)($pm['role_status'] ?? 'active'));
        if (in_array($renewal, ['resigned', 'terminated', 'dismissed', 'closed'], true)) return true;
        if (in_array($roleSt, ['resigned', 'terminated', 'dismissed', 'inactive', 'closed'], true)) return true;
        $suspUntil = !empty($pm['suspended_until']) ? strtotime((string)$pm['suspended_until']) : 0;
        return ($roleSt === 'suspended' || $renewal === 'suspended') && ($suspUntil === 0 || $suspUntil > time());
    };

    if (in_array($role, ['super_admin', 'org_member'], true)) {
        $pm = $primary();
        if ($pm && ($membershipEnded($pm) || intval($pm['privilege_active'] ?? 1) === 0)) {
            $role = 'user';
            $restricted = true;
        }
    } elseif ($role === 'student') {
        $sm = null;
        if (!empty($user['student_id'])) {
            $sm = DB::queryFirst("SELECT * FROM student_members WHERE student_id = ? LIMIT 1", [$user['student_id']]);
        }
        if (!$sm && !empty($user['email'])) {
            $sm = DB::queryFirst("SELECT * FROM student_members WHERE LOWER(email) = ? LIMIT 1", [strtolower((string)$user['email'])]);
        }
        if ($sm) {
            $st = strtolower((string)($sm['status'] ?? ''));
            $exp = !empty($sm['expiry_date']) ? strtotime((string)$sm['expiry_date']) : 0;
            $valid = in_array($st, ['approved', 'active'], true) && ($exp === 0 || $exp >= strtotime('today'));
            if (!$valid) { $role = 'user'; $restricted = true; }
        } else {
            $pm = $primary();
            if ($membershipEnded($pm)) $restricted = true;
        }
    } else {
        $pm = $primary();
        if ($membershipEnded($pm)) $restricted = true;
    }

    // Live designation-based role: an active approved Primary Membership with final
    // designation approval (or an additional charge) gives Organization Member access.
    // The highest designation level wins; multi-designation holders keep all jurisdictions.
    $liveOrgPriv = false;
    try {
        $pmActive = $primary();
        if ($pmActive) {
            $roleSt = strtolower((string)($pmActive['role_status'] ?? 'active'));
            $renSt  = strtolower((string)($pmActive['renewal_status'] ?? 'active'));
            $endedHard = in_array($roleSt, ['resigned','terminated','dismissed','inactive','closed','deleted'], true)
                   || in_array($renSt, ['resigned','terminated','dismissed','inactive','closed','deleted'], true);
            $suspUntil = !empty($pmActive['suspended_until']) ? strtotime((string)$pmActive['suspended_until']) : 0;
            $suspActive = (in_array($roleSt, ['suspended'], true) || in_array($renSt, ['suspended'], true))
                   && ($suspUntil === 0 || $suspUntil > time());
            $ended  = $endedHard || $suspActive;
            $priv   = strtolower((string)($pmActive['app_status'] ?? '')) === 'approved' && intval($pmActive['privilege_active'] ?? 0) === 1 && !$ended;
            $rows   = function_exists('rbac_member_designation_rows') ? rbac_member_designation_rows($pmActive) : [];
            $high   = $rows ? rbac_highest_designation_row($pmActive) : null;
            if ($priv && $high) {
                $liveOrgPriv = true;
                if (function_exists('designation_is_super_admin') && designation_is_super_admin((string)$high['designation'])) {
                    $role = 'super_admin';
                } elseif (in_array($role, ['user','student','org_member'], true)) {
                    $role = 'org_member';
                }
            }
            if ($high) {
                $user['designation'] = $high['designation'];
                $user['designation_level'] = $high['level'];
            }
        }
    } catch (Throwable $e) {}
    // Suspended / dismissed / inactive accounts keep general-user access only.
    $ust = strtolower((string)($user['status'] ?? 'active'));
    if (!$liveOrgPriv && in_array($ust, ['suspended','inactive','closed'], true)
        && in_array($role, ['super_admin','org_member'], true)) {
        $role = 'user';
        $restricted = true;
    }
    return [$role, $restricted];
}

function apply_live_member_designation(array $user): array {
    if (function_exists('is_founder_user') && is_founder_user($user)) return $user;
    try {
        $pm = null;
        if (!empty($user['member_id'])) $pm = DB::findOne('primary_members', 'member_id', $user['member_id']);
        if (!$pm && !empty($user['email'])) $pm = DB::queryFirst("SELECT * FROM primary_members WHERE LOWER(email) = ? LIMIT 1", [strtolower((string)$user['email'])]);
        if (!$pm) return $user;
        $high = function_exists('rbac_highest_designation_row') ? rbac_highest_designation_row($pm) : null;
        if ($high) {
            $user['designation']       = $high['designation'];
            $user['designation_level'] = $high['level'];
            $user['state']             = $high['state'];
            $user['district']          = $high['district'];
            $user['mandal']            = $high['mandal'];
            $user['village']           = $high['village'];
            $user['institution']       = $high['institution'];
        }
    } catch (Throwable $e) {}
    return $user;
}

function user_status_ok(array $user, string $role, bool $restricted): bool {
    $st = strtolower((string)($user['status'] ?? 'active'));
    if ($st === 'active') return true;
    // Suspended / dismissed members may sign in as general users only.
    // Their org role and designation are stripped by effective_user_role().
    if (in_array($st, ['suspended', 'inactive', 'closed'], true)) return true;
    return false;
}

/**
 * Remove organization designation/security claims for a downgraded general user.
 */
function clear_org_claims(array $user): array {
    $user['designation'] = '';
    $user['designation_level'] = '';
    $user['security_access'] = 0;
    return $user;
}


// ── CAPTCHA CHALLENGE ─────────────────────────────────────────
if ($path === '/captcha' && $method === 'GET') {
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    $code = '';
    for ($i = 0; $i < 6; $i++) $code .= $chars[random_int(0, strlen($chars) - 1)];
    $exp = time() + 600;
    $sig = hash_hmac('sha256', "$code|$exp", JWT_SECRET);
    $token = base64_encode("$exp|$sig");
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="150" height="44" viewBox="0 0 150 44">'
         . '<rect width="150" height="44" rx="8" fill="#f1f5f9"/>'
         . '<line x1="8" y1="12" x2="142" y2="34" stroke="#cbd5e1" stroke-width="1.5"/>'
         . '<line x1="12" y1="36" x2="138" y2="10" stroke="#fed7aa" stroke-width="1.5"/>'
         . '<text x="16" y="30" font-family="monospace" font-size="22" font-weight="bold" letter-spacing="4" fill="#0f172a">' . $code . '</text>'
         . '</svg>';
    ok(['captcha_svg' => 'data:image/svg+xml;base64,' . base64_encode($svg), 'captcha_token' => $token]);
}

// ── EMAIL OTP VERIFICATION (for registration & membership forms) ──
if ($path === '/email-otp/send' && $method === 'POST') {
    check_auth_rate_limit('email_otp_send', 12, 900);
    $data = get_request_data();
    $email = strtolower(trim((string)($data['email'] ?? '')));
    $purpose = email_otp_clean_purpose((string)($data['purpose'] ?? 'general'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) err('Please enter a valid email address.', 422);
    $otp = email_otp_issue($email, $purpose);
    $subject = 'AISU Email Verification OTP';
    $html = '<p>Hello,</p><p>Your AISU email verification OTP is <strong style="font-size:20px;letter-spacing:3px;">' . $otp . '</strong>.</p><p>This OTP is valid for 10 minutes. If you did not request this, ignore this email.</p>';
    $sent = false;
    try { $sent = send_email([$email], $subject, $html, [], 'email_otp', $purpose); } catch (Throwable $e) { $sent = false; }
    if (!$sent) err('Could not send OTP email. Please try again.', 502);
    ok(['email' => $email, 'purpose' => $purpose], 'OTP sent to your email address. Please check your inbox.');
}
if ($path === '/email-otp/verify' && $method === 'POST') {
    check_auth_rate_limit('email_otp_verify', 20, 900);
    $data = get_request_data();
    $email = strtolower(trim((string)($data['email'] ?? '')));
    $otp = trim((string)($data['otp'] ?? ''));
    $purpose = email_otp_clean_purpose((string)($data['purpose'] ?? 'general'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) err('Please enter a valid email address.', 422);
    if ($otp === '') err('Please enter the OTP sent to your email.', 422);
    $token = email_otp_verify_code($email, $otp, $purpose);
    if (!$token) err('Invalid or expired OTP. Please request a new OTP.', 422);
    ok(['verify_token' => $token, 'email' => $email, 'purpose' => $purpose], 'Email verified successfully.');
}
if ($path === '/login-otp-options' && $method === 'GET') {
    $cfg = [];
    try { foreach (DB::findAll('org_settings') as $s) $cfg[$s['setting_key'] ?? ''] = $s['setting_value'] ?? ''; } catch (Throwable $e) {}
    ok([
        'whatsapp_enabled' => intval($cfg['whatsapp_enabled'] ?? 0) === 1 && !empty($cfg['whatsapp_api_url']) && !empty($cfg['whatsapp_api_token']),
        'sms_enabled' => intval($cfg['sms_enabled'] ?? 0) === 1,
    ]);
}

// ── GENERAL USER REGISTRATION (Free Account) ──────────────────
if ($path === '/register' && $method === 'POST') {
    check_auth_rate_limit('register', 20, 900);
    $data     = get_request_data();
    $name     = trim((string)($data['name'] ?? ''));
    $email    = strtolower(trim((string)($data['email'] ?? '')));
    $mobile   = trim((string)($data['mobile'] ?? ''));
    $password = (string)($data['password'] ?? '');
    $state    = trim((string)($data['state'] ?? ''));
    $district = trim((string)($data['district'] ?? ''));

    if ($name === '' || $email === '' || $password === '') {
        err('Name, Email, and Password are required');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        err('Please enter a valid email address');
    }
    if (strlen($password) < 6) {
        err('Password must be at least 6 characters');
    }
    if (!email_otp_token_ok($email, (string)($data['email_verify_token'] ?? ''), 'register')) {
        err('Please verify your email address with OTP before creating your account.', 422);
    }
    if (DB::findOne('users', 'email', $email)) {
        err('An account with this email already exists. Please sign in.', 409);
    }

    $user = DB::insert('users', [
        'name'      => $name,
        'username'  => make_unique_username($email, $name),
        'email'     => $email,
        'mobile'    => $mobile,
        'state'     => $state,
        'district'  => $district,
        'password'  => password_hash($password, PASSWORD_BCRYPT),
        'role'      => 'user',
        'status'    => 'active',
    ]);
    $accessToken = JWTHandler::encode([
        'sub'  => $user['_id'],
        'role' => 'user',
        'name' => $name,
        'type' => 'access',
        'exp'  => time() + 86400,
    ]);
    unset($user['password']);
    ok(['access_token' => $accessToken, 'user' => $user], 'Account created successfully!', 201);
}

// ── LOGIN ─────────────────────────────────────────────────────
if ($path === '/login' && $method === 'POST') {
    check_auth_rate_limit('login', 40, 900);
    $data = get_request_data();

    $cCode = strtoupper(trim((string)($data['captcha_code'] ?? '')));
    $rawTok = base64_decode((string)($data['captcha_token'] ?? ''), true);
    if (!$cCode || !$rawTok || strpos($rawTok, '|') === false) {
        err('Please enter the CAPTCHA text shown.', 400);
    }
    [$exp, $sig] = explode('|', $rawTok, 2);
    if (intval($exp) < time()) err('CAPTCHA expired. Please refresh and try again.', 400);
    $expectedSig = hash_hmac('sha256', "$cCode|$exp", JWT_SECRET);
    if (!hash_equals($expectedSig, $sig)) err('Incorrect CAPTCHA text. Please try again.', 400);

    // Input sanitization – prevent injection via identifier field
    $rawLogin = trim($data['email'] ?? $data['identifier'] ?? '');
    $password = $data['password'] ?? '';

    if (empty($rawLogin) || empty($password)) {
        err('Email/ID and password are required.', 400);
    }

    // Allow only email-safe chars or alphanumeric (member/student IDs)
    // Email: letters, digits, @, ., _, -, +
    // Member/Student IDs: letters and digits only
    if (!preg_match('/^[a-zA-Z0-9@._+\-]{1,255}$/', $rawLogin)) {
        err('Invalid login identifier. Only email addresses or member/student IDs are accepted.', 400);
    }

    $login = strtolower($rawLogin);
    $user  = null;

    // Try email first
    if (filter_var($rawLogin, FILTER_VALIDATE_EMAIL)) {
        $user = DB::findOne('users', 'email', $login);
    }

    // Try member_id or student_id (uppercase)
    if (!$user) {
        $upper = strtoupper($rawLogin);
        $user = DB::queryFirst(
            "SELECT * FROM users WHERE member_id = ? OR student_id = ? LIMIT 1",
            [$upper, $upper]
        );
    }

    if (!$user || !check_password($password, $user['password'] ?? '')) {
        record_login_attempt($login, false, $user ?: null, $user ? 'wrong_password' : 'unknown_account');
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        try {
            $oneHrAgo = gmdate('Y-m-d H:i:s', time() - 3600);
            $accFail = (int)(DB::queryFirst(
                "SELECT COUNT(*) AS c FROM login_attempts WHERE success = 0 AND account_identifier = ? AND created_at >= ?",
                [$login, $oneHrAgo]
            )['c'] ?? 0);
            $ipFail = (int)(DB::queryFirst(
                "SELECT COUNT(*) AS c FROM login_attempts WHERE success = 0 AND ip_address = ? AND created_at >= ?",
                [$ip, $oneHrAgo]
            )['c'] ?? 0);
            if ($accFail > 5 || $ipFail > 5) {
                $actionNote = 'Repeated failed login detected';
                if ($user && !is_founder_user($user) && $accFail >= 10) {
                    $lockUntil = gmdate('Y-m-d H:i:s', time() + 900);
                    DB::updateOne('users', $user['_id'], ['locked_until' => $lockUntil]);
                    $actionNote = 'Temporarily locked for 15 minutes';
                }
                record_security_event('repeated_login_failure', 'POST /api/auth/login', 'high', [
                    'user_id'           => $user['_id'] ?? null,
                    'email'             => $login,
                    'ip'                => $ip,
                    'designation'       => $user['designation'] ?? '',
                    'designation_level' => $user['designation_level'] ?? '',
                    'details'           => "Failed attempts in last 1 hour — account: $accFail, IP: $ipFail",
                ], $actionNote);
            }
        } catch (Throwable $e) {}
        err('Invalid credentials. Please check your email/ID and password.', 401);
    }

    if (!empty($user['locked_until']) && strtotime((string)$user['locked_until'] . ' UTC') > time() && !is_founder_user($user)) {
        record_login_attempt($login, false, $user, 'account_temporarily_locked');
        record_security_event('locked_account_login_attempt', 'POST /api/auth/login', 'medium', [
            'user_id'           => $user['_id'],
            'email'             => $user['email'],
            'ip'                => $_SERVER['REMOTE_ADDR'] ?? '',
            'designation'       => $user['designation'] ?? '',
            'designation_level' => $user['designation_level'] ?? '',
            'details'           => 'Login attempt while temporarily locked until ' . $user['locked_until'],
        ], 'Blocked (403)');
        err('Your account is temporarily locked due to repeated failed attempts. Please try again later or contact administration.', 403);
    }

    record_login_attempt($login, true, $user, 'ok');

    [$role, $adminRestricted] = effective_user_role($user);
    if ($role === 'user' && $adminRestricted) {
        $user = clear_org_claims($user);
    } else {
        $user = apply_live_member_designation($user);
    }
    if (!user_status_ok($user, $role, $adminRestricted)) {
        err('Your account is not active. Please contact the national admin team.', 403);
    }
    $isFounderFlag = is_founder_user($user);
    $claims = [
        'role'              => $role,
        'name'              => $user['name'],
        'email'             => $user['email'],
        'state'             => $user['state'] ?? '',
        'district'          => $user['district'] ?? '',
        'designation'       => $user['designation'] ?? '',
        'designation_level' => $user['designation_level'] ?? '',
        'member_id'         => $user['member_id'] ?? '',
        'student_id'        => $user['student_id'] ?? '',
        'is_evaluator'      => (bool)($user['is_evaluator'] ?? 0),
        'security_access'   => $isFounderFlag ? true : (bool)($user['security_access'] ?? 0),
        'is_founder'        => $isFounderFlag,
        'sv'                => intval($user['session_version'] ?? 1),
    ];

    require_once __DIR__ . '/../jwt_handler.php';

    // Device/session limit: max 5 active logins. On the 6th login, all older logins are logged out.
    $curSv = intval($user['session_version'] ?? 1);
    $maxSessions = 5;
    $activeSessions = user_sessions_count_active($user['_id'], $curSv);
    if ($activeSessions >= $maxSessions) {
        user_sessions_revoke_all($user['_id']);
        $curSv = $curSv + 1;
        DB::updateOne('users', $user['_id'], ['session_version' => $curSv]);
        $user['session_version'] = $curSv;
        $claims['sv'] = $curSv;
    }
    $sid = user_sessions_create($user['_id'], $curSv);
    $claims['sid'] = $sid;

    $access  = JWTHandler::createAccessToken($user['_id'], $claims);
    $refresh = JWTHandler::createRefreshToken($user['_id'], $claims);

    // Log successful login
    audit_log('login', 'users', $user['_id'], 'Successful login', $claims,
        $_SERVER['REMOTE_ADDR'] ?? '');

    ok([
        'access_token'  => $access,
        'refresh_token' => $refresh,
        'user' => [
            'id'                => $user['_id'],
            'name'              => $user['name'],
            'email'             => $user['email'],
            'role'              => $role,
            'designation'       => $user['designation'] ?? '',
            'designation_level' => $user['designation_level'] ?? '',
            'state'             => $user['state'] ?? '',
            'district'          => $user['district'] ?? '',
            'member_id'         => $user['member_id'] ?? '',
            'student_id'        => $user['student_id'] ?? '',
            'is_evaluator'      => (bool)($user['is_evaluator'] ?? 0),
            'must_change_password' => (bool)($user['must_change_password'] ?? 0),
            'security_access'      => $isFounderFlag ? true : (bool)($user['security_access'] ?? 0),
            'is_founder'           => $isFounderFlag,
            'permissions'       => get_permissions($role),
            'panels'            => get_allowed_panels($role),
        ],
    ], 'Login successful.');
}

// ── REFRESH TOKEN ─────────────────────────────────────────────
if ($path === '/refresh' && $method === 'POST') {
    $data = get_request_data();
    $refreshToken = trim($data['refresh_token'] ?? '');
    if (!$refreshToken) err('Refresh token required.', 400);

    require_once __DIR__ . '/../jwt_handler.php';
    $claims = JWTHandler::verifyRefreshToken($refreshToken);
    if (!$claims) err('Invalid or expired refresh token. Please login again.', 401);

    $userId = $claims['sub'] ?? '';
    if (!empty($claims['sid']) && !user_sessions_is_active($userId, (string)$claims['sid'])) {
        err('Your session was revoked. Please login again.', 401);
    }
    $user = DB::findById('users', $userId);
    if (!$user) err('Account not active.', 403);
    [$role, $adminRestricted] = effective_user_role($user);
    if ($role === 'user' && $adminRestricted) {
        $user = clear_org_claims($user);
    } else {
        $user = apply_live_member_designation($user);
    }
    if (!user_status_ok($user, $role, $adminRestricted)) {
        err('Account not active.', 403);
    }
    $isFounderFlag = is_founder_user($user);
    $newClaims = [
        'role'              => $role,
        'name'              => $user['name'],
        'email'             => $user['email'],
        'state'             => $user['state'] ?? '',
        'district'          => $user['district'] ?? '',
        'designation'       => $user['designation'] ?? '',
        'designation_level' => $user['designation_level'] ?? '',
        'member_id'         => $user['member_id'] ?? '',
        'student_id'        => $user['student_id'] ?? '',
        'is_evaluator'      => (bool)($user['is_evaluator'] ?? 0),
        'security_access'   => $isFounderFlag ? true : (bool)($user['security_access'] ?? 0),
        'is_founder'        => $isFounderFlag,
        'sv'                => intval($user['session_version'] ?? 1),
    ];
    if (!empty($claims['sid'])) $newClaims['sid'] = (string)$claims['sid'];

    $newAccess  = JWTHandler::createAccessToken($user['_id'], $newClaims);
    $newRefresh = JWTHandler::createRefreshToken($user['_id'], $newClaims);

    ok(['access_token' => $newAccess, 'refresh_token' => $newRefresh], 'Token refreshed.');
}

// ── CHANGE PASSWORD (authenticated) ───────────────────────────
if ($path === '/change-password' && $method === 'POST') {
    $claims = require_auth();
    $data = get_request_data();
    $current = $data['current_password'] ?? '';
    $newPwd  = $data['new_password'] ?? '';

    if (!$current || !$newPwd) err('Current and new passwords are required.');

    // Password strength
    if (strlen($newPwd) < 8) err('Password must be at least 8 characters.');
    if (!preg_match('/[A-Z]/', $newPwd)) err('Password must contain at least one uppercase letter.');
    if (!preg_match('/[a-z]/', $newPwd)) err('Password must contain at least one lowercase letter.');
    if (!preg_match('/[0-9]/', $newPwd)) err('Password must contain at least one digit.');

    $user = DB::findById('users', $claims['sub']);
    if (!$user) err('User not found', 404);
    if (!check_password($current, $user['password'])) err('Current password is incorrect.', 400);

    DB::updateOne('users', $user['_id'], ['password' => hash_password($newPwd), 'must_change_password' => 0]);
    audit_log('change_password', 'users', $user['_id'], null, $claims);
    ok(null, 'Password changed successfully.');
}

// ── FORGOT PASSWORD – Request OTP ─────────────────────────────
if ($path === '/forgot-password' && $method === 'POST') {
    check_auth_rate_limit('forgot', 10, 900);
    $data = get_request_data();
    $rawIdentifier = trim((string)($data['identifier'] ?? ''));
    $identifier = strtolower($rawIdentifier);
    $via = strtolower(trim((string)($data['via'] ?? 'email')));
    if (!in_array($via, ['email', 'sms'], true)) $via = 'email';

    // Validate identifier – only safe characters
    if (empty($identifier) || !preg_match('/^[a-zA-Z0-9@._+\-]{1,255}$/', $identifier)) {
        err('Invalid identifier.', 400);
    }

    // Find user (don't reveal existence to prevent enumeration timing)
    $user = find_user_by_identifier($identifier);

    // Always return success to prevent user enumeration
    if (!$user) {
        ok(null, 'If this account exists, an OTP has been sent.');
        exit;
    }

    // Rate limiting: max 3 OTPs per hour
    $recentOtps = DB::query(
        "SELECT COUNT(*) as cnt FROM password_otps WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)",
        [$user['_id']]
    );
    if (($recentOtps[0]['cnt'] ?? 0) >= 3) {
        err('Too many OTP requests. Please wait before trying again.', 429);
    }

    // Delete previous OTPs for this user
    DB::execute("DELETE FROM password_otps WHERE user_id = ?", [$user['_id']]);

    $otp     = str_pad(random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
    $expires = gmdate('Y-m-d H:i:s', time() + 600); // 10 min (UTC)
    $mobile10 = substr(preg_replace('/\D/', '', (string)($user['mobile'] ?? '')), -10);
    $email = (string)($user['email'] ?? '');
    $sentVia = '';
    $smsOk = false;
    if ($via === 'sms' && strlen($mobile10) === 10) {
        require_once __DIR__ . '/../sms_service.php';
        try { $smsOk = send_sms_otp('+91' . $mobile10, (string)($user['name'] ?? 'User'), $otp); } catch (Throwable $e) { $smsOk = false; }
        if ($smsOk) $sentVia = 'sms';
    }
    if ($sentVia === '') {
        if ($email === '') err('Failed to send OTP. Please try again later.', 500);
        try { send_forgot_password_otp($email, $user['name'] ?? 'User', $otp); }
        catch (Exception $e) { err('Failed to send OTP. Please try again later.', 500); }
        $sentVia = 'email';
    }

    DB::insert('password_otps', [
        'user_id'    => $user['_id'],
        'otp'        => $otp,
        'via'        => $sentVia,
        'verified'   => 0,
        'expires_at' => $expires,
    ]);

    $masked = preg_replace_callback('/^(.)(.*)(@.*)$/', function($m) {
        return $m[1] . str_repeat('*', max(2, strlen($m[2]))) . $m[3];
    }, $email);
    $maskedMobile = strlen($mobile10) === 10 ? (substr($mobile10, 0, 2) . '******' . substr($mobile10, -4)) : '';

    ok([
        'masked_email'  => $masked,
        'masked_mobile' => $maskedMobile,
        'via'           => $sentVia,
    ], $sentVia === 'sms' ? 'OTP sent to your registered mobile number.' : 'OTP sent to your registered email address.');
}

// ── VERIFY OTP ─────────────────────────────────────────────────
if ($path === '/verify-otp' && $method === 'POST') {
    $data = get_request_data();
    $identifier = strtolower(trim($data['identifier'] ?? ''));
    $enteredOtp = trim($data['otp'] ?? '');

    if (!$identifier || !$enteredOtp) err('Identifier and OTP are required.');
    if (!preg_match('/^\d{6}$/', $enteredOtp)) err('Invalid OTP format.', 400);

    $user = find_user_by_identifier($identifier);
    if (!$user) err('User not found.', 404);

    $otpRecord = DB::queryFirst(
        "SELECT * FROM password_otps WHERE user_id = ? ORDER BY created_at DESC LIMIT 1",
        [$user['_id']]
    );
    if (!$otpRecord) err('No OTP request found. Please request a new OTP.', 400);
    if (strtotime($otpRecord['expires_at'] . ' UTC') < time()) err('OTP expired. Please request a new one.', 400);
    if ($otpRecord['otp'] !== $enteredOtp) err('Incorrect OTP. Please try again.', 400);

    DB::execute("UPDATE password_otps SET verified = 1 WHERE _id = ?", [$otpRecord['_id']]);
    ok(null, 'OTP verified. You may now reset your password.');
}

// ── RESET PASSWORD ─────────────────────────────────────────────
// ── ACCOUNT ACTIVATION / ONE-TIME PASSWORD SETUP ─────────────
if ($path === '/verify-activation' && $method === 'GET') {
    require_once __DIR__ . '/../email_service.php';
    ensure_email_logs_table();
    $raw = trim((string)($_GET['token'] ?? ''));
    if ($raw === '' || strlen($raw) < 20) err('Invalid activation token.', 422);
    $hash = hash('sha256', $raw);
    $row = DB::queryFirst("SELECT * FROM account_activation_tokens WHERE token_hash = ? LIMIT 1", [$hash]);
    if (!$row) err('Activation link is invalid.', 404);
    if (!empty($row['used_at'])) err('This activation link has already been used.', 410);
    if (strtotime($row['expires_at'] . ' UTC') < time()) err('This activation link has expired. Please request a new link.', 410);
    $u = DB::findById('users', $row['user_id']);
    ok([
        'email'       => $row['email'],
        'name'        => $u['name'] ?? '',
        'member_id'   => $row['member_id'] ?: ($u['member_id'] ?? ($u['student_id'] ?? '')),
        'member_type' => $row['member_type'] ?? 'member',
        'expires_at'  => $row['expires_at'],
    ]);
}

if ($path === '/setup-password' && $method === 'POST') {
    require_once __DIR__ . '/../email_service.php';
    ensure_email_logs_table();
    $data = get_request_data();
    $raw = trim((string)($data['token'] ?? ''));
    $newPwd = (string)($data['new_password'] ?? '');
    if ($raw === '' || strlen($newPwd) < 8) err('Valid activation token and password (min 8 characters) are required.', 422);
    $hash = hash('sha256', $raw);
    $row = DB::queryFirst("SELECT * FROM account_activation_tokens WHERE token_hash = ? LIMIT 1", [$hash]);
    if (!$row) err('Activation link is invalid.', 404);
    if (!empty($row['used_at'])) err('This activation link has already been used.', 410);
    if (strtotime($row['expires_at'] . ' UTC') < time()) err('This activation link has expired. Please request a new link.', 410);

    $now = gmdate('Y-m-d H:i:s');
    DB::updateOne('users', $row['user_id'], [
        'password'             => password_hash($newPwd, PASSWORD_BCRYPT),
        'must_change_password' => 0,
        'status'               => 'active',
    ]);
    DB::updateOne('account_activation_tokens', $row['_id'], ['used_at' => $now]);
    audit_log('account_activated', 'users', $row['user_id'], 'Password set via one-time activation link', [
        'sub'  => $row['user_id'],
        'name' => $row['email'],
        'role' => $row['member_type'] ?? 'user',
    ]);
    ok(['email' => $row['email']], 'Password set successfully! You can now log in.');
}

if ($path === '/reset-password' && $method === 'POST') {
    $data = get_request_data();
    $identifier = strtolower(trim($data['identifier'] ?? ''));
    $newPwd     = $data['new_password'] ?? '';

    if (!$identifier || !$newPwd) err('Identifier and new password are required.');

    // Password strength check
    if (strlen($newPwd) < 8)                   err('Password must be at least 8 characters.');
    if (!preg_match('/[A-Z]/', $newPwd))        err('Password must contain at least one uppercase letter.');
    if (!preg_match('/[a-z]/', $newPwd))        err('Password must contain at least one lowercase letter.');
    if (!preg_match('/[0-9]/', $newPwd))        err('Password must contain at least one digit.');
    if (!preg_match('/[\W_]/', $newPwd))        err('Password must contain at least one special character.');

    $user = find_user_by_identifier($identifier);
    if (!$user) err('User not found.', 404);

    // Verify OTP was confirmed
    $otpRecord = DB::queryFirst(
        "SELECT * FROM password_otps WHERE user_id = ? AND verified = 1 ORDER BY created_at DESC LIMIT 1",
        [$user['_id']]
    );
    if (!$otpRecord) err('Please verify your OTP first.', 400);

    DB::updateOne('users', $user['_id'], ['password' => hash_password($newPwd)]);
    DB::execute("DELETE FROM password_otps WHERE user_id = ?", [$user['_id']]);

    audit_log('reset_password', 'users', $user['_id'], null,
        ['sub' => $user['_id'], 'name' => $user['name'], 'role' => $user['role'] ?? '']);
    ok(null, 'Password reset successfully. You can now login.');
}

// ── OTP LOGIN (Mobile / Email / WhatsApp) ─────────────────────
function send_whatsapp_login_otp(string $mobile10, string $text, array $cfg): bool {
    if (intval($cfg['whatsapp_enabled'] ?? 0) !== 1) return false;
    if (empty($cfg['whatsapp_api_url']) || empty($cfg['whatsapp_api_token'])) return false;
    $payload = json_encode([
        'messaging_product' => 'whatsapp',
        'to'   => '91' . $mobile10,
        'type' => 'text',
        'text' => ['body' => $text],
    ]);
    $ctx = stream_context_create([
        'http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/json\r\nAuthorization: Bearer " . $cfg['whatsapp_api_token'] . "\r\n",
            'content' => $payload,
            'timeout' => 8,
            'ignore_errors' => true,
        ]
    ]);
    $res = @file_get_contents($cfg['whatsapp_api_url'], false, $ctx);
    return $res !== false;
}

if ($path === '/send-login-otp' && $method === 'POST') {
    check_auth_rate_limit('login_otp', 10, 900);
    $data = get_request_data();
    $channel = strtolower(trim((string)($data['channel'] ?? 'mobile')));
    if (!in_array($channel, ['mobile', 'email', 'whatsapp'], true)) err('Invalid OTP login method.', 400);
    $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $msg = "Your AISU login OTP is {$otp}. Valid for 10 minutes.";

    if ($channel === 'email') {
        $email = strtolower(trim((string)($data['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) err('Enter a valid registered email address.', 400);
        $user = DB::findOne('users', 'email', $email);
        if (!$user || ($user['status'] ?? '') !== 'active') err('No active account found with this email address.', 404);
        DB::execute("DELETE FROM password_otps WHERE user_id = ?", [$user['_id']]);
        DB::insert('password_otps', [
            'user_id'    => $user['_id'],
            'otp'        => $otp,
            'via'        => 'email',
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 600),
            'verified'   => 0,
        ]);
        $okMail = false;
        try { $okMail = send_email([$email], 'AISU Login OTP', '<p>' . htmlspecialchars($msg, ENT_QUOTES) . '</p>'); } catch (Throwable $e) { $okMail = false; }
        if (!$okMail) err('Could not send OTP email. Please try another login method.', 502);
        ok(['sent' => true, 'channel' => 'email'], 'OTP sent to your registered email address.');
    }

    $mob = substr(preg_replace('/\D/', '', (string)($data['mobile'] ?? '')), -10);
    if (strlen($mob) !== 10) err('Enter a valid 10-digit mobile number.', 400);
    $user = DB::queryFirst("SELECT * FROM users WHERE RIGHT(REPLACE(REPLACE(COALESCE(mobile,''),'+',''),' ',''), 10) = ? LIMIT 1", [$mob]);
    if (!$user || ($user['status'] ?? '') !== 'active') {
        err('No active account found with this mobile number.', 404);
    }

    if ($channel === 'whatsapp') {
        $cfg = [];
        try { foreach (DB::findAll('org_settings') as $s) $cfg[$s['setting_key'] ?? ''] = $s['setting_value'] ?? ''; } catch (Throwable $e) {}
        if (intval($cfg['whatsapp_enabled'] ?? 0) !== 1 || empty($cfg['whatsapp_api_url']) || empty($cfg['whatsapp_api_token'])) {
            err('WhatsApp OTP login is not enabled by Super Admin yet.', 403);
        }
        ensure_user_notification_pref_column();
        $fresh = DB::findOne('users', 'email', (string)$user['email']);
        $pref = strtolower((string)($fresh['notification_preference'] ?? 'email'));
        if (!in_array($pref, ['whatsapp', 'whatsapp_sms', 'all'], true)) {
            err('WhatsApp notifications are not enabled in your profile. Enable WhatsApp in your account settings first.', 403);
        }
        if (!send_whatsapp_login_otp($mob, $msg, $cfg)) err('Could not send WhatsApp OTP. Please try another login method.', 502);
        DB::execute("DELETE FROM password_otps WHERE user_id = ?", [$user['_id']]);
        DB::insert('password_otps', [
            'user_id'    => $user['_id'],
            'otp'        => $otp,
            'via'        => 'whatsapp',
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 600),
            'verified'   => 0,
        ]);
        ok(['sent' => true, 'channel' => 'whatsapp'], 'OTP sent to your registered WhatsApp number.');
    }

    DB::execute("DELETE FROM password_otps WHERE user_id = ?", [$user['_id']]);
    DB::insert('password_otps', [
        'user_id'    => $user['_id'],
        'otp'        => $otp,
        'via'        => 'mobile',
        'expires_at' => gmdate('Y-m-d H:i:s', time() + 600),
        'verified'   => 0,
    ]);
    dispatch_user_notification($user, (string)($user['email'] ?? ''), 'AISU Login OTP', '<p>' . htmlspecialchars($msg, ENT_QUOTES) . '</p>', $msg);
    ok(['sent' => true, 'channel' => 'mobile'], 'OTP sent to your registered channel(s).');
}

if ($path === '/verify-login-otp' && $method === 'POST') {
    check_auth_rate_limit('verify_login_otp', 15, 900);
    $data = get_request_data();
    $mob = substr(preg_replace('/\D/', '', (string)($data['mobile'] ?? '')), -10);
    $email = strtolower(trim((string)($data['email'] ?? '')));
    $otp = trim((string)($data['otp'] ?? ''));
    if ($email === '' && strlen($mob) !== 10) err('Mobile number or email and OTP are required.', 400);
    if ($otp === '') err('Please enter the OTP.', 400);

    if ($email !== '') {
        $user = DB::findOne('users', 'email', $email);
    } else {
        $user = DB::queryFirst("SELECT * FROM users WHERE RIGHT(REPLACE(REPLACE(COALESCE(mobile,''),'+',''),' ',''), 10) = ? LIMIT 1", [$mob]);
    }
    if (!$user) err('Account not found or inactive.', 404);
    [$role, $adminRestricted] = effective_user_role($user);
    if (!user_status_ok($user, $role, $adminRestricted)) err('Account not found or inactive.', 404);
    if ($role === 'user' && $adminRestricted) {
        $user = clear_org_claims($user);
    } else {
        $user = apply_live_member_designation($user);
    }

    $otpRow = DB::queryFirst("SELECT * FROM password_otps WHERE user_id = ? ORDER BY created_at DESC LIMIT 1", [$user['_id']]);
    if (!$otpRow || strtotime($otpRow['expires_at'] . ' UTC') < time() || $otpRow['otp'] !== $otp) {
        err('Invalid or expired OTP.', 401);
    }
    DB::execute("DELETE FROM password_otps WHERE user_id = ?", [$user['_id']]);

    $isFounderFlag = is_founder_user($user);
    $claims = [
        'role'              => $role,
        'name'              => $user['name'],
        'email'             => $user['email'],
        'state'             => $user['state'] ?? '',
        'district'          => $user['district'] ?? '',
        'designation'       => $user['designation'] ?? '',
        'designation_level' => $user['designation_level'] ?? '',
        'member_id'         => $user['member_id'] ?? '',
        'student_id'        => $user['student_id'] ?? '',
        'is_evaluator'      => (bool)($user['is_evaluator'] ?? 0),
        'security_access'   => $isFounderFlag ? true : (bool)($user['security_access'] ?? 0),
        'is_founder'        => $isFounderFlag,
        'sv'                => intval($user['session_version'] ?? 1),
    ];
    require_once __DIR__ . '/../jwt_handler.php';

    // Device/session limit: max 5 active logins. On the 6th login, all older logins are logged out.
    $curSv = intval($user['session_version'] ?? 1);
    $maxSessions = 5;
    if (user_sessions_count_active($user['_id'], $curSv) >= $maxSessions) {
        user_sessions_revoke_all($user['_id']);
        $curSv = $curSv + 1;
        DB::updateOne('users', $user['_id'], ['session_version' => $curSv]);
        $user['session_version'] = $curSv;
        $claims['sv'] = $curSv;
    }
    $claims['sid'] = user_sessions_create($user['_id'], $curSv);

    $access  = JWTHandler::createAccessToken($user['_id'], $claims);
    $refresh = JWTHandler::createRefreshToken($user['_id'], $claims);
    audit_log('login_otp', 'users', $user['_id'], 'OTP login', $claims, $_SERVER['REMOTE_ADDR'] ?? '');
    ok([
        'access_token'  => $access,
        'refresh_token' => $refresh,
        'user' => [
            'id'                   => $user['_id'],
            'name'                 => $user['name'],
            'email'                => $user['email'],
            'role'                 => $role,
            'designation'          => $user['designation'] ?? '',
            'designation_level'    => $user['designation_level'] ?? '',
            'state'                => $user['state'] ?? '',
            'district'             => $user['district'] ?? '',
            'member_id'            => $user['member_id'] ?? '',
            'student_id'           => $user['student_id'] ?? '',
            'is_evaluator'         => (bool)($user['is_evaluator'] ?? 0),
            'must_change_password' => (bool)($user['must_change_password'] ?? 0),
            'security_access'      => (bool)($user['security_access'] ?? 0),
            'permissions'          => get_permissions($role),
            'panels'               => get_allowed_panels($role),
        ],
    ], 'OTP login successful.');
}

// ── MY PROFILE ────────────────────────────────────────────────
if ($path === '/me' && $method === 'GET') {
    $claims = require_auth();
    ensure_username_column();
    $user = DB::findById('users', $claims['sub']);
    if (!$user) err('Not found', 404);
    unset($user['password']);
    $user['username'] = $user['username'] ?? '';
    [$effectiveRole, $restricted] = effective_user_role($user);
    if (!user_status_ok($user, $effectiveRole, $restricted)) err('Your account is not active.', 403);
    if ($effectiveRole === 'user' && $restricted) {
        $user = clear_org_claims($user);
    } else {
        $user = apply_live_member_designation($user);
    }
    $user['role'] = $effectiveRole;
    $user['admin_restricted'] = $restricted;
    $user['is_founder'] = is_founder_user($user);
    $user['security_access'] = $user['is_founder'] ? true : (bool)($user['security_access'] ?? 0);
    if ($user['is_founder']) {
        $user['authority_level'] = 'founder';
        $user['authority_tier']  = 1;
        $user['authority_label'] = 'Founder';
    } elseif (($user['designation'] ?? '') === 'National President') {
        $user['authority_level'] = 'national_president';
        $user['authority_tier']  = 2;
        $user['authority_label'] = 'National President';
    } elseif (($user['designation'] ?? '') === 'National Vice-President') {
        $user['authority_level'] = 'national_vice_president';
        $user['authority_tier']  = 3;
        $user['authority_label'] = 'National Vice-President';
    } elseif (($user['designation'] ?? '') === 'National General Secretary') {
        $user['authority_level'] = 'national_general_secretary';
        $user['authority_tier']  = 4;
        $user['authority_label'] = 'National General Secretary';
    } else {
        $user['authority_level'] = $effectiveRole;
        $user['authority_tier']  = 5;
        $user['authority_label'] = ($user['designation'] ?? '') ?: ucfirst($effectiveRole);
    }
    $user['permissions'] = get_permissions($effectiveRole);
    $user['panels']      = get_allowed_panels($effectiveRole);
    // Include profile photo from user_profiles or linked member record.
    $photo = '';
    try {
        $tp = DB::queryFirst("SELECT photo FROM user_profiles WHERE user_id = ?", [$claims['sub']]);
        if (!empty($tp['photo'])) $photo = (string)$tp['photo'];
        if ($photo === '' && !empty($user['email'])) {
            $pm = DB::queryFirst("SELECT photo FROM primary_members WHERE LOWER(email) = ? LIMIT 1", [strtolower((string)$user['email'])]);
            if (!empty($pm['photo'])) $photo = (string)$pm['photo'];
            if ($photo === '') {
                $sm = DB::queryFirst("SELECT photo FROM student_members WHERE LOWER(email) = ? LIMIT 1", [strtolower((string)$user['email'])]);
                if (!empty($sm['photo'])) $photo = (string)$sm['photo'];
            }
        }
    } catch (Throwable $e) {}
    $user['photo'] = $photo;
    $user['photo_url'] = $photo !== '' ? ('/backend-php/uploads/photo/' . rawurlencode($photo)) : '';
    ok($user);
}

err('Endpoint not found', 404);

// ── Helper ────────────────────────────────────────────────────
function find_user_by_identifier(string $identifier): ?array {
    $user = DB::findOne('users', 'email', $identifier);
    if (!$user) {
        $upper = strtoupper($identifier);
        $user = DB::queryFirst(
            "SELECT * FROM users WHERE member_id = ? OR student_id = ? LIMIT 1",
            [$upper, $upper]
        );
    }
    if (!$user) {
        $digits = preg_replace('/\D/', '', $identifier);
        $mob = strlen($digits) > 10 ? substr($digits, -10) : $digits;
        if (strlen($mob) === 10) {
            $user = DB::queryFirst("SELECT * FROM users WHERE RIGHT(REPLACE(REPLACE(COALESCE(mobile,''),'+',''),' ',''), 10) = ? LIMIT 1", [$mob]);
        }
    }
    return $user ?: null;
}
