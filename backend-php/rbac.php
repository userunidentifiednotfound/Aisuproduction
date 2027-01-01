<?php
// =============================================================
//  rbac.php – Role-Based Access Control Engine v2.0
//  Implements: super_admin role for ONLY 3 national officers,
//  77-title designation catalogue, hierarchical permissions.
// =============================================================

/**
 * ROLES
 * - super_admin  : National President, VP, General Secretary ONLY
 * - org_member   : Any approved organization member with a designation
 * - evaluator    : External evaluator (event-scoped access only)
 * - student      : Approved student member
 * - user         : General registered user (no org privileges)
 */
define('ROLE_HIERARCHY', [
    'user'        => 0,
    'student'     => 1,
    'evaluator'   => 2,
    'org_member'  => 3,
    'super_admin' => 10,
]);

// Designation levels (hierarchy order: low to high)
define('DESIG_LEVEL_HIERARCHY', [
    'institutional' => 1,
    'mandal'        => 2,
    'divisional'    => 3,
    'district'      => 3,
    'zonal'         => 4,
    'state'         => 4,
    'regional'      => 5,
    'national'      => 5,
    'founder'       => 10,
]);

/**
 * PERMISSIONS MATRIX
 * Permissions are additive by role.
 * Further fine-grained control is enforced inside each route
 * by jurisdiction (state/district) and designation level.
 */
define('ROLE_PERMISSIONS', [

    // ── super_admin: full organization-wide access ──────────
    'super_admin' => [
        'dashboard.view', 'dashboard.stats',
        // Members
        'members.list', 'members.view', 'members.view_history',
        'members.approve_application', 'members.reject_application',
        'members.assign_designation',
        'members.approve_designation', 'members.reject_designation',
        'members.promote', 'members.demote', 'members.transfer',
        'members.terminate', 'members.resign',
        'members.view_private', // activity/application details
        // Students
        'students.list', 'students.view',
        'students.approve', 'students.reject',
        'students.add_manual', // any org_member also has this
        // Import (safe, no-delete)
        'members.import_legacy',
        // Content (approval required, superadmin approves)
        'content.submit',
        'content.approve', 'content.reject', 'content.delete',
        // Events
        'events.create', 'events.view_all',
        'events.approve', 'events.reject',
        'events.manage', 'events.close', 'events.cancel',
        'events.view_identity_mapping', // participant name ↔ reg ID
        'events.view_monitoring',       // IP/device/camera data
        // Competitions
        'competitions.create', 'competitions.manage',
        'competitions.approve_result', 'competitions.publish_result',
        // Payments
        'payments.verify_qr', 'payments.refund',
        // Certificates
        'certificates.issue', 'certificates.revoke', 'certificates.templates',
        // Complaints (can see submitter identity)
        'complaints.list', 'complaints.update', 'complaints.resolve',
        'complaints.view_identity',
        // Admin
        'internships.list', 'internships.approve',
        'affiliations.list', 'affiliations.approve',
        'innovations.list', 'innovations.approve',
        'users.list', 'users.create', 'users.update', 'users.deactivate',
        'org_settings.update',
        'audit.view',
        'renewals.manage',
        'finance.view', 'finance.manage',
        'newsletter.send',
        'emailing.campaigns', 'emailing.senders',
        'reports.view', 'reports.export',
        'rbac.manage',
    ],

    // ── org_member: approved organization member ─────────────
    // Fine-grained access additionally controlled by:
    //   - designation_level (national > state > district > mandal > institutional)
    //   - jurisdiction (state, district)
    'org_member' => [
        'dashboard.view',
        // Can see members below in hierarchy / jurisdiction
        'members.list', 'members.view',
        'members.assign_designation', // then requires superadmin approval
        // Can add student members manually (requires superadmin approval)
        'students.add_manual',
        'students.list', 'students.view',
        // Can submit content (goes to pending queue)
        'content.submit',
        // Can propose events (goes to pending approval)
        'events.create',
        // Can see events assigned to them & propose competitions
        'events.view_assigned',
        'competitions.create',
        // Competition: can register, submit
        'competitions.view', 'competitions.register',
        // Complaints: can submit, view & update within jurisdiction
        'complaints.submit', 'complaints.list', 'complaints.update',
        // Certificates: download own & submit certificate issuance requests for approval
        'certificates.view_own', 'certificates.issue',
        // Email campaigns: can request, needs superadmin approval
        'emailing.request',
        // Colleges: view within assigned jurisdiction
        'colleges.view',
        // Team: view & submit promotion/designation change requests for approval
        'team.manage',
        // Internship / affiliation / innovation: submit & propose programs
        'internships.submit', 'internships.list',
        'affiliations.submit',
        'innovations.submit',
    ],

    // ── evaluator: assigned per competition ──────────────────
    'evaluator' => [
        'dashboard.view',
        'evaluations.view_assigned',   // see assigned submissions (blinded)
        'evaluations.score',           // submit scores/comments
    ],

    // ── student: approved student member ─────────────────────
    'student' => [
        'dashboard.view',
        'competitions.view',
        'competitions.register',   // free if valid student member
        'certificates.view_own',
        'complaints.submit',
        'internships.submit',
        'innovations.submit',
    ],

    // ── user: general registered user ────────────────────────
    'user' => [
        'competitions.view',
        'competitions.register',  // paid only
        'complaints.submit',
    ],
]);

/**
 * SIDEBAR PANELS – what each role can see in the portal
 */
define('SIDEBAR_PANELS', [
    'super_admin' => [
        'dashboard', 'my_profile', 'approval_queue', 'primary_members', 'student_members',
        'designations', 'events', 'evaluations',
        'content', 'news', 'gallery', 'press', 'certificates',
        'complaints', 'internships', 'affiliations', 'innovations', 'surveys',
        'security_ops', 'ai_center', 'founder_leadership',
        'users', 'org_settings', 'audit_log', 'renewals',
        'colleges', 'jurisdictions', 'referrals', 'comp-proctoring',
        'finance', 'reports', 'newsletter', 'email_center',
    ],
    'org_member' => [
        'dashboard', 'my_profile', 'members', 'events', 'quiz_rooms', 'proctoring',
        'content_submit', 'my_certificates', 'complaints', 'internships', 'surveys',
        'innovations', 'students_manage', 'colleges', 'teams', 'roles', 'affiliations',
        'my_evaluations', 'referrals', 'email_center',
    ],
    'evaluator' => [
        'dashboard', 'my_evaluations',
    ],
    'student' => [
        'dashboard', 'my_profile', 'competitions', 'my_certificates',
        'complaints', 'internships', 'innovations', 'referrals',
    ],
    'user' => [
        'competitions', 'complaints',
    ],
]);

// ── 77-Title Designation Catalogue ──────────────────────────
// Source: "designations, roles, authority and responsibilities" PDF
define('DESIGNATION_CATALOGUE', [
    'national' => [
        // Founder (permanently protected supreme designation)
        'FOUNDER',
        // 30 national titles
        'National President',
        'National Vice-President',
        'National General Secretary',
        'National Joint Secretary',
        'National Treasurer',
        'National Assistant Treasurer',
        'National Organising Secretary',
        'National Media Secretary',
        'National IT Cell Secretary',
        'National Student Affairs Secretary',
        'National Cultural Secretary',
        'National Sports Secretary',
        'National Legal Cell Secretary',
        'National Research & Development Secretary',
        'National Publication Secretary',
        'National Social Media Secretary',
        'National Campaign Secretary',
        'National Coordination Secretary',
        'National Training Secretary',
        'National Election Secretary',
        'National Discipline Committee Convener',
        'National Advisory Committee Member',
        'National Executive Committee Member',
        'National Central Committee Member',
        'National Working Committee Member',
        'National Representative',
        'National Observer',
        'National Special Invitee',
        'National Patron',
        'National Chief Advisor',
    ],
    'state' => [
        // 20 state titles
        'State President',
        'State Vice-President',
        'State General Secretary',
        'State Joint Secretary',
        'State Treasurer',
        'State Assistant Treasurer',
        'State Organising Secretary',
        'State Media Secretary',
        'State IT Cell Secretary',
        'State Student Affairs Secretary',
        'State Cultural Secretary',
        'State Sports Secretary',
        'State Legal Cell Secretary',
        'State Research & Development Secretary',
        'State Publication Secretary',
        'State Campaign Secretary',
        'State Coordination Secretary',
        'State Executive Committee Member',
        'State Representative',
        'State Observer',
    ],
    'district' => [
        // 14 district titles
        'District President',
        'District Vice-President',
        'District General Secretary',
        'District Joint Secretary',
        'District Treasurer',
        'District Organising Secretary',
        'District Media Secretary',
        'District Student Affairs Secretary',
        'District Cultural Secretary',
        'District Sports Secretary',
        'District Legal Cell Representative',
        'District IT Cell Representative',
        'District Executive Committee Member',
        'District Representative',
    ],
    'mandal' => [
        // 10 mandal titles
        'Mandal President',
        'Mandal Vice-President',
        'Mandal Secretary',
        'Mandal Joint Secretary',
        'Mandal Treasurer',
        'Mandal Organising Secretary',
        'Mandal Media Secretary',
        'Mandal Student Affairs Secretary',
        'Mandal Cultural Secretary',
        'Mandal Representative',
    ],
    'regional' => [
        'Regional Incharge',
    ],
    'zonal' => [
        'Zonal Incharge',
    ],
    'divisional' => [
        'Divisional Incharge',
    ],
    'institutional' => [
        // 3 institution/college titles
        'Institution President',
        'Institution Secretary',
        'Institution Representative',
    ],
]);

// Protected Founder designation (never deletable/modifiable/deactivatable)
define('FOUNDER_DESIGNATION', 'FOUNDER');

// Titles that confer super_admin role (exactly these 3)
define('SUPER_ADMIN_DESIGNATIONS', [
    'National President',
    'National Vice-President',
    'National General Secretary',
]);

// ── RBAC Helper Functions ────────────────────────────────────

function role_rank(string $role): int {
    return ROLE_HIERARCHY[$role] ?? -1;
}

function outranks(string $roleA, string $roleB): bool {
    return role_rank($roleA) > role_rank($roleB);
}

function has_permission(string $role, string $permission): bool {
    $perms = ROLE_PERMISSIONS[$role] ?? [];
    return in_array($permission, $perms);
}

function get_permissions(string $role): array {
    return ROLE_PERMISSIONS[$role] ?? [];
}

function get_allowed_panels(string $role): array {
    return SIDEBAR_PANELS[$role] ?? [];
}

function ensure_designation_tables(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        DB::execute("CREATE TABLE IF NOT EXISTS designation_deleted (
            _id        VARCHAR(64)  PRIMARY KEY,
            level      VARCHAR(64)  NOT NULL,
            title      VARCHAR(255) NOT NULL,
            deleted_by VARCHAR(64)  DEFAULT NULL,
            deleted_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uidx_dd_level_title (level, title)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {}
}

function ensure_security_tables(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        DB::execute("CREATE TABLE IF NOT EXISTS login_attempts (
            _id                VARCHAR(64)  PRIMARY KEY,
            account_identifier VARCHAR(255) NOT NULL DEFAULT '',
            user_id            VARCHAR(64)  DEFAULT NULL,
            ip_address         VARCHAR(64)  NOT NULL DEFAULT '',
            success            TINYINT(1)   NOT NULL DEFAULT 0,
            designation        VARCHAR(128) DEFAULT '',
            org_level          VARCHAR(64)  DEFAULT '',
            reason             VARCHAR(255) DEFAULT '',
            created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_la_ident_time (account_identifier, created_at),
            KEY idx_la_ip_time (ip_address, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        DB::execute("CREATE TABLE IF NOT EXISTS security_events (
            _id                VARCHAR(64)  PRIMARY KEY,
            event_id           VARCHAR(32)  NOT NULL,
            user_id            VARCHAR(64)  DEFAULT NULL,
            account_identifier VARCHAR(255) NOT NULL DEFAULT '',
            ip_address         VARCHAR(64)  NOT NULL DEFAULT '',
            event_type         VARCHAR(64)  NOT NULL DEFAULT '',
            attempted_action   VARCHAR(255) NOT NULL DEFAULT '',
            designation        VARCHAR(128) DEFAULT '',
            org_level          VARCHAR(64)  DEFAULT '',
            severity           VARCHAR(20)  NOT NULL DEFAULT 'medium',
            status             VARCHAR(24)  NOT NULL DEFAULT 'open',
            action_taken       VARCHAR(255) DEFAULT '',
            details            TEXT         DEFAULT NULL,
            reviewed_by        VARCHAR(64)  DEFAULT NULL,
            reviewed_by_name   VARCHAR(255) DEFAULT '',
            reviewed_at        DATETIME     DEFAULT NULL,
            created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uidx_se_event_id (event_id),
            KEY idx_se_type (event_type),
            KEY idx_se_status (status),
            KEY idx_se_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        DB::execute("CREATE TABLE IF NOT EXISTS security_blocked_ips (
            _id         VARCHAR(64)  PRIMARY KEY,
            ip_address  VARCHAR(64)  NOT NULL,
            reason      VARCHAR(255) DEFAULT '',
            blocked_by  VARCHAR(64)  DEFAULT '',
            blocked_by_name VARCHAR(255) DEFAULT '',
            expires_at  DATETIME     DEFAULT NULL,
            is_active   TINYINT(1)   NOT NULL DEFAULT 1,
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uidx_sbi_ip (ip_address)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {}
}

function record_security_event(
    string $eventType,
    string $attemptedAction,
    string $severity = 'medium',
    array $ctx = [],
    string $actionTaken = 'Logged'
): void {
    ensure_security_tables();
    try {
        $eid = 'SEC-' . gmdate('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        DB::insert('security_events', [
            'event_id'           => $eid,
            'user_id'            => $ctx['user_id'] ?? ($ctx['sub'] ?? null),
            'account_identifier' => (string)($ctx['email'] ?? $ctx['identifier'] ?? $ctx['name'] ?? ''),
            'ip_address'         => (string)($ctx['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? '')),
            'event_type'         => $eventType,
            'attempted_action'   => mb_substr($attemptedAction, 0, 250),
            'designation'        => (string)($ctx['designation'] ?? ''),
            'org_level'          => (string)($ctx['designation_level'] ?? $ctx['org_level'] ?? ''),
            'severity'           => in_array($severity, ['low','medium','high','critical'], true) ? $severity : 'medium',
            'status'             => 'open',
            'action_taken'       => mb_substr($actionTaken, 0, 250),
            'details'            => isset($ctx['details']) && trim((string)$ctx['details']) !== ''
                ? mb_substr((string)$ctx['details'], 0, 2000)
                : mb_substr("Event: $eventType | What happened: $attemptedAction | Result: $actionTaken | Request: " . ($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . ($_SERVER['REQUEST_URI'] ?? '') . ' | Severity: ' . $severity . ' | Account: ' . (string)($ctx['email'] ?? $ctx['identifier'] ?? $ctx['name'] ?? 'unknown') . ' | IP: ' . (string)($ctx['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 2000),
        ]);
    } catch (Throwable $e) {
        error_log('security_events insert failed: ' . $e->getMessage());
    }
}

function record_login_attempt(string $identifier, bool $success, ?array $user = null, string $reason = ''): void {
    ensure_security_tables();
    try {
        DB::insert('login_attempts', [
            'account_identifier' => strtolower(trim($identifier)),
            'user_id'            => $user['_id'] ?? null,
            'ip_address'         => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            'success'            => $success ? 1 : 0,
            'designation'        => (string)($user['designation'] ?? ''),
            'org_level'          => (string)($user['designation_level'] ?? ''),
            'reason'             => mb_substr($reason, 0, 250),
        ]);
    } catch (Throwable $e) {
        error_log('login_attempts insert failed: ' . $e->getMessage());
    }
}

function is_founder_designation(string $title): bool {
    return strtoupper(trim($title)) === FOUNDER_DESIGNATION;
}

function is_founder_user(?array $user): bool {
    if (!$user) return false;
    return intval($user['is_founder'] ?? 0) === 1 || !empty($user['is_founder']);
}

function is_founder(array $claims): bool {
    if (!empty($claims['is_founder'])) return true;
    $uid = (string)($claims['sub'] ?? '');
    if ($uid === '') return false;
    try {
        $u = DB::findById('users', $uid);
        return is_founder_user($u);
    } catch (Throwable $e) {
        return false;
    }
}

function require_founder(string $attemptedAction = 'Founder-only action'): array {
    $claims = require_auth();
    if (!is_founder($claims)) {
        record_security_event('founder_only_access_attempt', $attemptedAction, 'critical', array_merge($claims, [
            'details' => 'Non-Founder attempted Founder-only action: ' . $attemptedAction,
        ]), 'Blocked (403)');
        audit_log('founder_access_denied', 'security', (string)($claims['sub'] ?? ''), $attemptedAction, $claims);
        err('Access denied: Founder authority required.', 403);
    }
    return $claims;
}

function get_deleted_designations_map(): array {
    ensure_designation_tables();
    $map = [];
    try {
        foreach (DB::findAll('designation_deleted') as $row) {
            $lvl = strtolower(trim((string)($row['level'] ?? '')));
            $title = trim((string)($row['title'] ?? ''));
            if ($lvl && $title && !is_founder_designation($title)) {
                $map[$lvl][strtolower($title)] = true;
            }
        }
    } catch (Throwable $e) {}
    $deletedFile = DATA_DIR . '/designations_deleted.json';
    if (file_exists($deletedFile)) {
        $deleted = json_decode((string)file_get_contents($deletedFile), true) ?: [];
        foreach ($deleted as $lvl => $titles) {
            $k = strtolower((string)$lvl);
            foreach ((array)$titles as $t) {
                $t = trim((string)$t);
                if ($t !== '' && !is_founder_designation($t)) {
                    $map[$k][strtolower($t)] = true;
                }
            }
        }
    }
    return $map;
}

function get_designations_for_role(string $role): array {
    if ($role === 'super_admin' || $role === 'org_member') return get_all_designations();
    return [];
}

function get_all_designations(): array {
    $all = [];
    foreach (DESIGNATION_CATALOGUE as $lvl => $titles) {
        $all[strtolower($lvl)] = array_values($titles);
    }
    try {
        foreach (DB::findAll('designation_catalog') as $row) {
            $lvl = strtolower(trim((string)($row['level'] ?? '')));
            $title = trim((string)($row['title'] ?? ''));
            if ($lvl && $title) {
                if (!isset($all[$lvl])) $all[$lvl] = [];
                if (!in_array($title, $all[$lvl], true)) $all[$lvl][] = $title;
            }
        }
    } catch (Throwable $e) {}
    $customFile  = DATA_DIR . '/designations_custom.json';
    $custom  = file_exists($customFile)  ? (json_decode(file_get_contents($customFile), true)  ?: []) : [];
    foreach ($custom as $lvl => $titles) {
        $k = strtolower((string)$lvl);
        if (!isset($all[$k])) $all[$k] = [];
        foreach ((array)$titles as $t) {
            if (!in_array($t, $all[$k], true)) $all[$k][] = $t;
        }
    }
    $deletedMap = get_deleted_designations_map();
    foreach ($all as $lvl => &$titles) {
        $k = strtolower((string)$lvl);
        $titles = array_values(array_filter($titles, function ($t) use ($deletedMap, $k) {
            if (is_founder_designation((string)$t)) return true; // Founder is NEVER deleted
            return !isset($deletedMap[$k][strtolower(trim((string)$t))]);
        }));
    }
    unset($titles);
    return $all;
}

/**
 * Require authentication. Returns JWT claims array.
 * Exits with 401 if not authenticated.
 */
function rbac_decode_additional_roles($raw): array {
    if (is_array($raw)) return array_values($raw);
    if (is_string($raw) && trim($raw) !== '') {
        $dec = json_decode($raw, true);
        if (is_array($dec)) return array_values($dec);
    }
    return [];
}

function rbac_level_weight(string $lvl): int {
    $w = [
        'founder' => 6, 'national' => 5, 'regional' => 5, 'zonal' => 4,
        'state' => 4, 'divisional' => 3, 'district' => 3, 'mandal' => 2,
        'institutional' => 2, 'village' => 1,
    ];
    return $w[strtolower(trim($lvl))] ?? 0;
}

/**
 * All designations of a member (primary + additional charges) with their own jurisdiction.
 */
function rbac_member_designation_rows(array $member): array {
    $rows = [];
    $primary = trim((string)($member['designation'] ?? ''));
    if ($primary !== '' && strcasecmp($primary, 'Primary Member') !== 0) {
        $lvl = strtolower(trim((string)($member['designation_level'] ?? '')));
        if ($lvl === '') $lvl = strtolower(trim((string)level_for_designation($primary)));
        $rows[] = [
            'designation' => $primary,
            'level'       => $lvl,
            'state'       => trim((string)($member['state'] ?? '')),
            'district'    => trim((string)($member['district'] ?? '')),
            'mandal'      => trim((string)($member['mandal'] ?? '')),
            'village'     => trim((string)($member['village'] ?? '')),
            'institution' => trim((string)($member['institution'] ?? '')),
            'primary'     => true,
        ];
    }
    foreach (rbac_decode_additional_roles($member['additional_roles'] ?? []) as $ar) {
        $d = trim((string)($ar['designation'] ?? $ar['title'] ?? ''));
        if ($d === '') continue;
        $lvl = strtolower(trim((string)($ar['level'] ?? '')));
        if ($lvl === '') $lvl = strtolower(trim((string)level_for_designation($d)));
        $rows[] = [
            'designation' => $d,
            'level'       => $lvl,
            'state'       => trim((string)($ar['state'] ?? ($member['state'] ?? ''))),
            'district'    => trim((string)($ar['district'] ?? ($member['district'] ?? ''))),
            'mandal'      => trim((string)($ar['mandal'] ?? ($member['mandal'] ?? ''))),
            'village'     => trim((string)($ar['village'] ?? ($member['village'] ?? ''))),
            'institution' => trim((string)($ar['institution'] ?? ($member['institution'] ?? ''))),
            'primary'     => false,
        ];
    }
    return $rows;
}

/**
 * Highest designation row by level weight (ties keep the primary first).
 */
function rbac_highest_designation_row(array $member): ?array {
    $rows = rbac_member_designation_rows($member);
    $best = null; $bestW = -1;
    foreach ($rows as $r) {
        $w = rbac_level_weight((string)($r['level'] ?? ''));
        if ($w > $bestW) { $bestW = $w; $best = $r; }
    }
    return $best;
}

/**
 * Sync login account role / designation / level / jurisdiction from the member's
 * full designation set (primary + additional charges). The highest level wins.
 */
function rbac_sync_user_privileges(array $member): void {
    $u = (!empty($member['user_id']) ? DB::findById('users', $member['user_id']) : null)
      ?: (!empty($member['email']) ? DB::findOne('users', 'email', strtolower((string)$member['email'])) : null);
    if (!$u) return;
    if (is_founder_user($u)) return;
    $rows = rbac_member_designation_rows($member);
    if (!$rows) {
        // No designations remain: remove organization role from the login account.
        $curRole = strtolower((string)($u['role'] ?? 'user'));
        $upd = ['designation' => '', 'designation_level' => ''];
        if (in_array($curRole, ['super_admin', 'org_member'], true)) $upd['role'] = 'user';
        DB::updateOne('users', $u['_id'], $upd);
        return;
    }
    $highest = rbac_highest_designation_row($member);
    if (!$highest) return;
    $appSt = strtolower((string)($member['app_status'] ?? 'approved'));
    $roleSt = strtolower((string)($member['role_status'] ?? 'active'));
    $renSt = strtolower((string)($member['renewal_status'] ?? 'active'));
    $inactive = in_array($roleSt, ['resigned','terminated','dismissed','suspended','inactive','closed','deleted'], true)
             || in_array($renSt, ['resigned','terminated','dismissed','suspended','inactive','closed','deleted'], true);
    $activePriv = ($appSt === 'approved' && intval($member['privilege_active'] ?? 0) === 1 && !$inactive);
    $upd = [
        'designation'       => $highest['designation'],
        'designation_level' => $highest['level'],
        'state'             => $highest['state'],
        'district'          => $highest['district'],
        'mandal'            => $highest['mandal'],
        'village'           => $highest['village'],
        'institution'       => $highest['institution'],
    ];
    if ($activePriv) {
        $curRole = (string)($u['role'] ?? 'user');
        if (designation_is_super_admin($highest['designation'])) {
            $upd['role'] = 'super_admin';
        } elseif (in_array($curRole, ['user','student','org_member'], true)) {
            $upd['role'] = 'org_member';
        }
        $upd['status'] = (($u['status'] ?? 'active') === 'inactive') ? 'active' : ($u['status'] ?? 'active');
    }
    DB::updateOne('users', $u['_id'], $upd);
}

function require_auth(): array {
    $headers = getallheaders();
    $auth = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    if (!$auth && !empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $auth = $_SERVER['HTTP_AUTHORIZATION'];
    }
    if (!$auth) {
        // Also check query param (for downloads)
        $auth = 'Bearer ' . ($_GET['token'] ?? '');
    }
    $token = '';
    if (preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
        $token = $m[1];
    }
    if (!$token) err('Authentication required. Please login.', 401);

    require_once __DIR__ . '/jwt_handler.php';
    $claims = JWTHandler::verifyAccessToken($token);
    if (!$claims) err('Session expired or invalid token. Please login again.', 401);

    // Enforce live session revocation & account lock from DB
    $uid = (string)($claims['sub'] ?? '');
    if ($uid !== '') {
        try {
            $u = DB::findById('users', $uid);
            if (!$u) err('Account not found. Please login again.', 401);
            $dbSv = intval($u['session_version'] ?? 1);
            $tkSv = intval($claims['sv'] ?? 1);
            if ($dbSv !== $tkSv && isset($claims['sv'])) {
                err('Your session was revoked. Please login again.', 401);
            }
            if (!empty($claims['sid']) && !user_sessions_is_active($uid, (string)$claims['sid'])) {
                err('Your session was revoked. Please login again.', 401);
            }
            if (!empty($u['locked_until']) && strtotime((string)$u['locked_until'] . ' UTC') > time()) {
                err('Your account is temporarily restricted. Please try again later or contact administration.', 403);
            }
            if (is_founder_user($u)) {
                $claims['is_founder'] = true;
                $claims['role'] = 'super_admin';
            } else {
                $claims['is_founder'] = false;
                $claims['role'] = $u['role'] ?? ($claims['role'] ?? 'user');
            }
            // Refresh live jurisdiction & designation from DB so any admin change takes effect immediately
            $claims['designation']       = $u['designation'] ?? ($claims['designation'] ?? '');
            $claims['designation_level'] = $u['designation_level'] ?? ($claims['designation_level'] ?? '');
            $claims['state']             = $u['state'] ?? ($claims['state'] ?? '');
            $claims['district']          = $u['district'] ?? ($claims['district'] ?? '');
            $claims['mandal']            = $u['mandal'] ?? ($claims['mandal'] ?? '');
            $claims['village']           = $u['village'] ?? ($claims['village'] ?? '');
            $claims['institution']       = $u['institution'] ?? ($claims['institution'] ?? '');
            // Live multi-designation privileges: highest level wins, all jurisdictions are kept.
            if (!is_founder_user($u)) {
                $hasPmLive = false;
                $liveOrgActive = false;
                try {
                    $pmLive = null;
                    if (!empty($u['member_id'])) $pmLive = DB::findOne('primary_members', 'member_id', $u['member_id']);
                    if (!$pmLive && !empty($u['email'])) $pmLive = DB::queryFirst("SELECT * FROM primary_members WHERE LOWER(email) = ? LIMIT 1", [strtolower((string)$u['email'])]);
                    if ($pmLive) {
                        $hasPmLive = true;
                        $liveRows = rbac_member_designation_rows($pmLive);
                        $highestLive = rbac_highest_designation_row($pmLive);
                        $appStL = strtolower((string)($pmLive['app_status'] ?? 'approved'));
                        $roleStL = strtolower((string)($pmLive['role_status'] ?? 'active'));
                        $renStL = strtolower((string)($pmLive['renewal_status'] ?? 'active'));
                        $endedHardL = in_array($roleStL, ['resigned','terminated','dismissed','inactive','closed','deleted'], true)
                                   || in_array($renStL, ['resigned','terminated','dismissed','inactive','closed','deleted'], true);
                        $suspUntilL = !empty($pmLive['suspended_until']) ? strtotime((string)$pmLive['suspended_until']) : 0;
                        $suspActiveL = (in_array($roleStL, ['suspended'], true) || in_array($renStL, ['suspended'], true))
                                   && ($suspUntilL === 0 || $suspUntilL > time());
                        $inactiveL = $endedHardL || $suspActiveL;
                        $liveOrgActive = ($appStL === 'approved' && intval($pmLive['privilege_active'] ?? 0) === 1 && !$inactiveL);
                        if ($liveOrgActive && $highestLive) {
                            $claims['jurisdictions'] = $liveRows;
                            $claims['designation']       = $highestLive['designation'];
                            $claims['designation_level'] = $highestLive['level'];
                            $claims['state']             = $highestLive['state'];
                            $claims['district']          = $highestLive['district'];
                            $claims['mandal']            = $highestLive['mandal'];
                            $claims['village']           = $highestLive['village'];
                            $claims['institution']       = $highestLive['institution'];
                            if (designation_is_super_admin($highestLive['designation'])) $claims['role'] = 'super_admin';
                            elseif (in_array((string)$claims['role'], ['user','student','org_member'], true)) $claims['role'] = 'org_member';
                        }
                    }
                } catch (Throwable $e) {}
                $uStatusL = strtolower((string)($u['status'] ?? 'active'));
                $isOrgRoleL = in_array(strtolower((string)($claims['role'] ?? 'user')), ['super_admin','org_member'], true);
                // Suspended / dismissed / inactive members, and members whose organization
                // privileges are no longer active, get general-user access only.
                if ($isOrgRoleL && !$liveOrgActive && ($hasPmLive || in_array($uStatusL, ['suspended','inactive','closed'], true))) {
                    $claims['role'] = 'user';
                    $claims['designation'] = '';
                    $claims['designation_level'] = '';
                    $claims['state'] = $u['state'] ?? '';
                    $claims['district'] = $u['district'] ?? '';
                    $claims['mandal'] = $u['mandal'] ?? '';
                    $claims['village'] = $u['village'] ?? '';
                    $claims['institution'] = $u['institution'] ?? '';
                    $claims['jurisdictions'] = [];
                } elseif ($hasPmLive && !$liveOrgActive) {
                    $claims['designation'] = '';
                    $claims['designation_level'] = '';
                    $claims['jurisdictions'] = [];
                }
            }
        } catch (Throwable $e) {}
    }

    return $claims;
}

/**
 * Require specific role(s). Returns claims.
 * @param string ...$roles  Acceptable roles (any match = allowed)
 */
function require_role(string ...$roles): array {
    $claims = require_auth();
    $userRole = $claims['role'] ?? '';
    // Role hierarchy: super_admin > org_member > student > user
    $hierarchy = ['super_admin' => 4, 'org_member' => 3, 'student' => 2, 'user' => 1];
    $userLevel = $hierarchy[$userRole] ?? 0;
    // Allow if user has exact role OR has a higher-level role
    $allowed = false;
    foreach ($roles as $r) {
        $reqLevel = $hierarchy[$r] ?? 0;
        if ($userRole === $r || $userLevel > $reqLevel) { $allowed = true; break; }
    }
    if (!$allowed) {
        err('Access denied: insufficient role.', 403);
    }
    return $claims;
}

/**
 * Require super_admin. Returns claims.
 */
function require_super_admin(): array {
    return require_role('super_admin');
}

/**
 * Require permission. Returns claims.
 */
function require_permission(string $permission): array {
    $claims = require_auth();
    $role = $claims['role'] ?? '';
    if (!has_permission($role, $permission)) {
        err("Permission denied: $permission", 403);
    }
    return $claims;
}

/**
 * Is caller a super_admin?
 */
function is_super_admin(array $claims): bool {
    return ($claims['role'] ?? '') === 'super_admin';
}

/**
 * Check whether a designation title maps to super_admin role.
 */
function designation_is_super_admin(string $designation): bool {
    return in_array($designation, SUPER_ADMIN_DESIGNATIONS);
}

/**
 * Protect Super Admin accounts from changes by ordinary members.
 * Only the Founder, or another Super Admin, can change a Super Admin's role/designation.
 * The Founder account itself stays protected.
 */
if (!function_exists('rbac_require_ref')) {
    /**
     * Each appointment / promotion / suspension / charge change needs a manual order reference.
     * The same reference can be used for many members in one order.
     */
    function rbac_require_ref(array $data): array {
        $ref = trim((string)($data['ref_no'] ?? $data['reference_no'] ?? ''));
        if ($ref === '') err('Reference number (ref_no) is required.', 422);
        $date = trim((string)($data['effective_date'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = gmdate('Y-m-d');
        return [$ref, $date];
    }
}

function guard_super_admin_target(array $member, array $claims, string $action = 'change'): void {
    $u = (!empty($member['user_id']) ? DB::findById('users', $member['user_id']) : null)
      ?: (!empty($member['email']) ? DB::findOne('users', 'email', strtolower((string)$member['email'])) : null);
    $targetDesig = trim((string)($member['designation'] ?? ($u['designation'] ?? '')));
    if (is_founder_user($u) || is_founder_designation($targetDesig)) {
        if (!is_founder($claims)) {
            record_security_event('founder_account_tamper', "$action on Founder account", 'critical', $claims, 'Blocked (403)');
            err('The permanent Founder account and privileges cannot be modified except by the Founder.', 403);
        }
        return;
    }
    $targetIsSuperAdmin = (($u['role'] ?? '') === 'super_admin') || designation_is_super_admin($targetDesig);
    if (!$targetIsSuperAdmin) return;
    $actorFounder = is_founder($claims);
    $actorRole    = (string)($claims['role'] ?? '');
    $actorUid     = (string)($claims['sub'] ?? '');
    $targetUid    = (string)($u['_id'] ?? '');
    $isOtherSuperAdmin = ($actorRole === 'super_admin' && $actorUid !== '' && $actorUid !== $targetUid);
    if (!$actorFounder && !$isOtherSuperAdmin) {
        record_security_event('super_admin_assignment_denied', "$action on Super Admin ($targetDesig)", 'critical', $claims, 'Blocked (403)');
        audit_log('super_admin_tamper_blocked', 'primary_members', (string)($member['_id'] ?? ''), "$action ($targetDesig)", $claims);
        err('Only the Founder or another Super Admin can change a Super Admin designation or role.', 403);
    }
}

/**
 * Determine the RBAC role for an approved designation.
 */
function role_for_designation(string $designation): string {
    if (designation_is_super_admin($designation)) return 'super_admin';
    return 'org_member';
}

/**
 * Get designation level from designation title.
 */
function level_for_designation(string $designation): string {
    $target = strtolower(trim($designation));
    if ($target === '') return '';
    foreach (get_all_designations() as $level => $titles) {
        foreach ($titles as $t) {
            if (strtolower(trim((string)$t)) === $target) return (string)$level;
        }
    }
    return '';
}

/**
 * Validate that a designation title exists in the static or custom DB catalog.
 */
function is_valid_designation(string $designation): bool {
    return level_for_designation($designation) !== '';
}

/**
 * Get all designations for a given level.
 */
function get_designations_for_level(string $level): array {
    $all = get_all_designations();
    $k = strtolower(trim($level));
    return $all[$k] ?? DESIGNATION_CATALOGUE[$level] ?? [];
}

/**
 * Hierarchical scope check: can actor access target member?
 * Actor can access members in jurisdictions at or below their level.
 */
function can_access_member_record(array $actorClaims, array $targetMember): bool {
    if (is_super_admin($actorClaims)) return true;

    $actorLevel = strtolower(trim((string)($actorClaims['designation_level'] ?? '')));
    $targetLevel = strtolower(trim((string)($targetMember['designation_level'] ?? '')));

    $actorRank = DESIG_LEVEL_HIERARCHY[$actorLevel] ?? 0;
    $targetRank = DESIG_LEVEL_HIERARCHY[$targetLevel] ?? 0;

    // Can only access members at same or lower level
    if ($actorRank < $targetRank) return false;

    return can_view_jurisdiction_record($actorClaims, $targetMember);
}

/**
 * True when the target member record belongs to the acting user.
 */
function is_own_member_record(array $claims, array $member): bool {
    $uid = (string)($claims['sub'] ?? '');
    if ($uid !== '' && !empty($member['user_id']) && (string)$member['user_id'] === $uid) return true;
    $mid = strtoupper(trim((string)($claims['member_id'] ?? '')));
    if ($mid !== '' && !empty($member['member_id']) && strtoupper(trim((string)$member['member_id'])) === $mid) return true;
    $email = strtolower(trim((string)($claims['email'] ?? '')));
    if ($email !== '' && !empty($member['email']) && strtolower(trim((string)$member['email'])) === $email) return true;
    return false;
}

/**
 * True when a member record is inactive (resigned / terminated / suspended / deleted, etc.).
 * Inactive records must not appear in admin or organization dashboards.
 */
function is_inactive_member_record(array $m): bool {
    $inactive = ['resigned', 'terminated', 'dismissed', 'suspended', 'closed', 'inactive', 'deleted'];
    foreach (['role_status', 'renewal_status', 'app_status', 'designation_status'] as $k) {
        if (in_array(strtolower(trim((string)($m[$k] ?? ''))), $inactive, true)) return true;
    }
    return false;
}

/**
 * Organization members cannot manage their own role or update their own consolidated data.
 */
function guard_org_member_self_target(array $claims, array $member, string $action = 'manage'): void {
    if (is_super_admin($claims)) return;
    if (is_own_member_record($claims, $member)) {
        err("You cannot $action your own record or role.", 403);
    }
}

/**
 * Target jurisdiction must be inside the actor's jurisdiction (Super Admin: anywhere).
 */
function guard_assignment_jurisdiction(array $claims, array $target): void {
    if (is_super_admin($claims)) return;
    if (!can_view_jurisdiction_record($claims, $target)) {
        record_security_event('jurisdiction_violation', 'Assignment outside actor jurisdiction', 'high', $claims, 'Blocked (403)');
        err('Target jurisdiction / area is outside your assigned jurisdiction.', 403);
    }
}

/**
 * Turn jurisdiction fields into one readable line: State, District, Mandal, Village, Institution.
 */
function history_jurisdiction_label(array $data): string {
    $parts = [];
    foreach (['state', 'district', 'mandal', 'village', 'institution'] as $k) {
        $v = trim((string)($data[$k] ?? ''));
        if ($v !== '' && strtoupper($v) !== 'ALL') $parts[] = $v;
    }
    return implode(', ', $parts);
}

/**
 * Append an audit history entry to member_history table.
 */
function log_member_history(
    string $memberId,
    string $recordType,
    string $action,
    ?string $oldValue,
    ?string $newValue,
    ?string $description,
    array $actorClaims,
    ?string $refNo = null,
    ?string $effectiveDate = null,
    ?string $jurisdiction = null
): void {
    try {
        DB::insert('member_history', [
            'member_id'      => $memberId,
            'record_type'    => $recordType,
            'action'         => $action,
            'old_value'      => $oldValue,
            'new_value'      => $newValue,
            'description'    => $description,
            'ref_no'         => $refNo,
            'effective_date' => $effectiveDate,
            'jurisdiction'   => $jurisdiction,
            'actor_id'       => $actorClaims['sub'] ?? '',
            'actor_name'     => $actorClaims['name'] ?? '',
            'actor_role'     => $actorClaims['role'] ?? '',
        ]);
    } catch (Exception $e) {
        // History logging must not block the main action
        error_log('member_history insert failed: ' . $e->getMessage());
    }
}

/**
 * Append to audit_log table.
 */
function audit_log(
    string $action,
    string $resource,
    string $resourceId,
    ?string $details,
    array $actorClaims,
    string $ip = ''
): void {
    try {
        DB::insert('audit_log', [
            'user_id'     => $actorClaims['sub'] ?? '',
            'user_name'   => $actorClaims['name'] ?? '',
            'user_role'   => $actorClaims['role'] ?? '',
            'action'      => $action,
            'resource'    => $resource,
            'resource_id' => $resourceId,
            'details'     => $details,
            'ip_address'  => $ip ?: ($_SERVER['REMOTE_ADDR'] ?? ''),
        ]);
    } catch (Exception $e) {
        error_log('audit_log insert failed: ' . $e->getMessage());
    }
}

// ── Device session limit helpers (max 5 active logins per user) ──
function user_sessions_ensure(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        DB::execute("CREATE TABLE IF NOT EXISTS user_sessions (
            _id VARCHAR(64) PRIMARY KEY,
            user_id VARCHAR(64) NOT NULL,
            sid VARCHAR(80) NOT NULL,
            sv INT DEFAULT 1,
            ip VARCHAR(64) DEFAULT '',
            user_agent VARCHAR(255) DEFAULT '',
            created_at VARCHAR(32) DEFAULT NULL,
            last_seen VARCHAR(32) DEFAULT NULL,
            revoked TINYINT(1) DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {}
}
function user_sessions_count_active(string $userId, int $sv): int {
    user_sessions_ensure();
    try {
        $r = DB::queryFirst("SELECT COUNT(*) AS c FROM user_sessions WHERE user_id = ? AND revoked = 0 AND sv = ?", [$userId, $sv]);
        return intval($r['c'] ?? 0);
    } catch (Throwable $e) { return 0; }
}
function user_sessions_revoke_all(string $userId): void {
    user_sessions_ensure();
    try { DB::execute("UPDATE user_sessions SET revoked = 1 WHERE user_id = ? AND revoked = 0", [$userId]); } catch (Throwable $e) {}
}
function user_sessions_create(string $userId, int $sv): string {
    user_sessions_ensure();
    $sid = bin2hex(random_bytes(16));
    try {
        DB::execute("INSERT INTO user_sessions (_id, user_id, sid, sv, ip, user_agent, created_at, last_seen, revoked) VALUES (?,?,?,?,?,?,?,?,0)", [
            bin2hex(random_bytes(12)), $userId, $sid, $sv,
            substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64),
            substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250),
            gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s'),
        ]);
    } catch (Throwable $e) {}
    return $sid;
}
function user_sessions_is_active(string $userId, string $sid): bool {
    user_sessions_ensure();
    try {
        $r = DB::queryFirst("SELECT COUNT(*) AS c FROM user_sessions WHERE user_id = ? AND sid = ? AND revoked = 0", [$userId, $sid]);
        return intval($r['c'] ?? 0) > 0;
    } catch (Throwable $e) { return true; }
}
