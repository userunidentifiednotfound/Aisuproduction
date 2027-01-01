<?php
// =============================================================
//  routes/rbac.php — RBAC Management Routes
//  Frontend: (admin only)
//  Admin panel: Role Management, Team Management, Promotion History,
//               Designations, Approvals tabs
//  API prefix: /api/rbac
//  Promotion, Demotion, Transfer, History, Team Directory,
//  Permissions API
// =============================================================

require_once __DIR__ . '/../rbac.php';

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

// ── Founder-exclusive National Leadership Management routes ───
if (strpos($path, '/national-leadership') === 0) {
    require __DIR__ . '/founder_leadership.php';
    exit;
}

if (!function_exists('guard_protected_leadership_target')) {
    /**
     * Protect permanent Founder identity unconditionally, and protect National Leadership
     * (National President / VP / Gen Sec / super_admin) from non-Founder modifications.
     */
    function guard_protected_leadership_target(array $member, array $claims, string $action): void {
        guard_super_admin_target($member, $claims, $action);
    }
}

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

if (!function_exists('resolve_authority_tier')) {
    function resolve_authority_tier(array $claims, array $uRow = []): array {
        if (is_founder($claims) || is_founder_user($uRow)) return ['level' => 'founder', 'tier' => 1, 'label' => 'Founder'];
        $d = trim((string)($uRow['designation'] ?? ($claims['designation'] ?? '')));
        if ($d === 'National President') return ['level' => 'national_president', 'tier' => 2, 'label' => 'National President'];
        if ($d === 'National Vice-President') return ['level' => 'national_vice_president', 'tier' => 3, 'label' => 'National Vice-President'];
        if ($d === 'National General Secretary') return ['level' => 'national_general_secretary', 'tier' => 4, 'label' => 'National General Secretary'];
        return ['level' => strtolower((string)($claims['role'] ?? 'user')), 'tier' => 5, 'label' => $d ?: ucfirst((string)($claims['role'] ?? 'User'))];
    }
}

// ── Helper: only the 3 super_admins can approve/manage designations ──
if (!defined('MAX_DESIGNATIONS_PER_PERSON')) {
    define('MAX_DESIGNATIONS_PER_PERSON', 3);
}
if (!function_exists('is_designation_admin')) {
    function is_designation_admin(array $claims): bool {
        return ($claims['role'] ?? '') === 'super_admin';
    }
}
if (!function_exists('can_manage_role')) {
    function can_manage_role(string $myRole, string $targetRole): bool {
        if ($myRole === 'super_admin') return true;
        $myRank = ROLE_HIERARCHY[$myRole] ?? 0;
        $tgRank = ROLE_HIERARCHY[$targetRole] ?? 0;
        return $myRank > $tgRank;
    }
}
if (!function_exists('decode_additional_roles')) {
    function decode_additional_roles($raw): array {
        if (is_array($raw)) return array_values($raw);
        if (is_string($raw) && trim($raw) !== '') {
            $dec = json_decode($raw, true);
            if (is_array($dec)) return array_values($dec);
        }
        return [];
    }
}
if (!function_exists('count_member_designations')) {
    function count_member_designations(array $member): int {
        $seen = [];
        $primary = trim((string)($member['designation'] ?? ''));
        if ($primary !== '' && strcasecmp($primary, 'Primary Member') !== 0) {
            $seen[strtolower($primary)] = true;
        }
        foreach (decode_additional_roles($member['additional_roles'] ?? []) as $r) {
            $d = trim((string)($r['designation'] ?? ''));
            if ($d !== '') $seen[strtolower($d)] = true;
        }
        foreach (['designation_2', 'designation_3'] as $k) {
            $d = trim((string)($member[$k] ?? ''));
            if ($d !== '') $seen[strtolower($d)] = true;
        }
        return count($seen);
    }
}

// ── GET MY PERMISSIONS ──────────────────────────────────────
// Returns current user's role, highest designation level, and additive panels
if ($path === '/my-permissions' && $method === 'GET') {
    $claims = require_auth();
    $role   = $claims['role'] ?? 'user';
    $uid    = $claims['sub'];
    $uRow   = DB::findById('users', $uid) ?: [];
    $panels = get_allowed_panels($role);
    $perms  = get_permissions($role);

    // Resolve highest designation level across multiple designations (Point 18)
    $lvlWeight = [
        'institutional' => 1, 'mandal' => 2,
        'district' => 3, 'divisional' => 3,
        'state' => 4, 'zonal' => 4,
        'national' => 5, 'regional' => 5,
    ];
    $rawLvls = [strtolower(trim((string)($uRow['designation_level'] ?? '')))];
    if (!empty($uRow['member_id'])) {
        $pm = DB::findOne('primary_members', 'member_id', $uRow['member_id']) ?: [];
        $rawLvls[] = strtolower(trim((string)($pm['designation_level'] ?? $pm['level'] ?? '')));
        $addRoles = is_array($pm['additional_roles'] ?? null) ? $pm['additional_roles'] : (json_decode((string)($pm['additional_roles'] ?? '[]'), true) ?: []);
        foreach ($addRoles as $ar) {
            if (!empty($ar['level'])) $rawLvls[] = strtolower(trim((string)$ar['level']));
        }
    }
    $highestLevel = '';
    $bestW = 0;
    foreach ($rawLvls as $lv) {
        $w = $lvlWeight[$lv] ?? 0;
        if ($w > $bestW) { $bestW = $w; $highestLevel = $lv; }
    }

    // Additive privileges: org_member + event_creator / event_editor / event_viewer / evaluator (Points 19, 22, 23, 30)
    if ($role === 'org_member') {
        $panels = array_values(array_unique(array_merge($panels, [
            'dashboard', 'primary-members', 'student-members', 'team-management',
            'designation-management', 'certificates', 'internships', 'complaints',
            'icell', 'announcements', 'colleges', 'events', 'referrals'
        ])));
        $hasEval = !empty($uRow['is_evaluator']) || count(DB::query("SELECT 1 FROM event_evaluators WHERE user_id = ? LIMIT 1", [$uid])) > 0;
        if ($hasEval) {
            $panels[] = 'my-evaluations';
            $perms = array_values(array_unique(array_merge($perms, ['evaluations.view_assigned', 'evaluations.score'])));
        }
        $hasEv = !empty($uRow['is_event_creator']) || count(DB::query("SELECT 1 FROM events WHERE created_by = ? OR editor_ids LIKE ? OR viewer_ids LIKE ? LIMIT 1", [$uid, "%$uid%", "%$uid%"])) > 0;
        if ($hasEv) {
            $panels[] = 'events';
        }
        $panels = array_values(array_unique($panels));
    } elseif ($role === 'evaluator') {
        $panels = ['my-evaluations'];
    }

    $authTier = resolve_authority_tier($claims, $uRow ?: []);
    ok([
        'role'              => $role,
        'is_founder'        => is_founder($claims),
        'authority_level'   => $authTier['level'],
        'authority_tier'    => $authTier['tier'],
        'authority_label'   => $authTier['label'],
        'rank'              => role_rank($role),
        'highest_level'     => $highestLevel ?: ($uRow['designation_level'] ?? ''),
        'permissions'       => $perms,
        'panels'            => $panels,
        'designations'      => get_designations_for_role($role),
    ]);
}

// ── GET ROLE CONFIG ─────────────────────────────────────────
// Public: returns role hierarchy and designation options
if ($path === '/roles' && $method === 'GET') {
    ok([
        'hierarchy'    => ROLE_HIERARCHY,
        'designations' => get_all_designations(),
    ]);
}

// ── PROMOTE MEMBER ──────────────────────────────────────────
if (preg_match('#^/promote/([^/]+)$#', $path, $matches) && $method === 'POST') {
    $claims = require_permission('members.promote');
    $_id = $matches[1];
    $data = get_request_data();

    $newRole        = $data['new_role'] ?? '';
    $newLevel       = $data['new_level'] ?? $newRole;
    $newDesignation = $data['new_designation'] ?? '';
    $note           = $data['note'] ?? '';
    [$refNo, $effDate] = rbac_require_ref($data);

    if (!$newRole || !$newDesignation) {
        err('new_role and new_designation are required');
    }

    // The admin form sends the designation level (national/state/district/...) as new_role.
    // Map that level to the correct account role instead of failing validation.
    $roleRaw = strtolower(trim((string)$newRole));
    if (!isset(ROLE_HIERARCHY[$newRole]) && (isset(DESIG_LEVEL_HIERARCHY[$roleRaw]) || in_array($roleRaw, ['national','state','district','mandal','regional','zonal','divisional','institutional','founder'], true))) {
        $newLevel = $roleRaw;
        $newRole = (designation_is_super_admin(trim((string)$newDesignation)) || is_founder_designation(trim((string)$newDesignation))) ? 'super_admin' : 'org_member';
    }

    // Validate role exists
    if (!isset(ROLE_HIERARCHY[$newRole])) {
        err("Invalid role: $newRole. Valid roles: " . implode(', ', array_keys(ROLE_HIERARCHY)));
    }

    // Ensure promoter outranks the target role and protect Founder/Super Admin
    $myRole = $claims['role'] ?? '';
    if (is_founder_designation($newDesignation)) {
        record_security_event('protected_designation_tamper', 'POST /api/rbac/promote (FOUNDER)', 'critical', $claims, 'Blocked (403)');
        err('The FOUNDER designation can only be transferred using the Founder transfer control.', 403);
    }
    if (!is_valid_designation($newDesignation)) {
        err('Selected designation is deleted or not in the active Designation Catalogue.', 400);
    }
    if (($newRole === 'super_admin' || designation_is_super_admin($newDesignation)) && !is_founder($claims) && !is_super_admin($claims)) {
        record_security_event('super_admin_assignment_denied', 'POST /api/rbac/promote (' . $newDesignation . ')', 'critical', $claims, 'Blocked (403)');
        err('Only the Founder or a Super Admin can assign Super Administrator privileges.', 403);
    }
    if (!can_manage_role($myRole, $newRole) && $myRole !== 'super_admin') {
        err('You cannot assign a role equal to or higher than your own', 403);
    }

    // Find the member
    $member = DB::findOne('primary_members', '_id', $_id)
           ?: DB::findOne('primary_members', 'member_id', $_id);
    if (!$member) err('Member not found', 404);
    guard_super_admin_target($member, $claims, 'promote');
    guard_org_member_self_target($claims, $member, 'promote');

    $jurFields = [];
    foreach (['state', 'district', 'mandal', 'village', 'institution'] as $jf) {
        if (isset($data[$jf]) && trim((string)$data[$jf]) !== '') $jurFields[$jf] = trim((string)$data[$jf]);
    }
    if ($jurFields) {
        guard_assignment_jurisdiction($claims, array_merge($member, $jurFields));
    }
    $juriLabel = history_jurisdiction_label(array_merge($member, $jurFields));

    // Record old values
    $oldRole        = $member['level'] ?? $member['role_status'] ?? 'member';
    $oldDesignation = $member['designation'] ?? 'Primary Member';

    // Create promotion history entry
    $historyEntry = [
        '_id'              => DB::makeId(),
        'member_id'        => $member['member_id'] ?? $member['_id'],
        'member_name'      => $member['fullname'] ?? '',
        'action'           => 'promoted',
        'old_role'         => $oldRole,
        'new_role'         => $newRole,
        'old_level'        => $member['level'] ?? '',
        'new_level'        => $newLevel,
        'old_designation'  => $oldDesignation,
        'new_designation'  => $newDesignation,
        'promoted_by'      => $claims['sub'],
        'promoted_by_name' => $claims['name'] ?? '',
        'note'             => $note,
        'ref_no'           => $refNo,
        'jurisdiction'     => $juriLabel,
        'effective_date'   => $effDate,
        'created_at'       => gmdate('Y-m-d\TH:i:s\Z'),
    ];

    // Save to promotion_history + Consolidated member_history
    $history = DB::loadCollection('promotion_history');
    array_unshift($history, $historyEntry);
    DB::saveCollection('promotion_history', $history);
    $histDesc = 'Promoted as ' . $newDesignation . ($juriLabel !== '' ? ', ' . $juriLabel : '') . '. Ref No.: ' . $refNo . ' dated ' . $effDate . '.' . ($note !== '' ? ' Note: ' . $note : '');
    log_member_history($member['member_id'] ?: $member['_id'], 'primary', 'promoted', $oldDesignation, $newDesignation, $histDesc, $claims, $refNo, $effDate, $juriLabel);
    audit_log('promote_member', 'primary_members', $member['_id'], "$oldDesignation -> $newDesignation ($newLevel)", $claims);

    // Update the member record. The promoted designation becomes the primary designation,
    // so remove any duplicate additional-charge copy of the old primary designation.
    $cleanAddRoles = array_values(array_filter(decode_additional_roles($member['additional_roles'] ?? []), function ($r) use ($oldDesignation, $newDesignation) {
        $d = trim((string)($r['designation'] ?? ''));
        if ($d === '') return false;
        if (strcasecmp($d, trim((string)$oldDesignation)) === 0) return false;
        if (strcasecmp($d, trim((string)$newDesignation)) === 0) return false;
        return true;
    }));
    $memberUpdates = array_merge([
        'designation'       => $newDesignation,
        'designation_level' => $newLevel,
        'level'             => $newLevel,
        'role_status'       => 'promoted',
        'last_promoted_at'  => gmdate('Y-m-d\TH:i:s\Z'),
        'last_promoted_by'  => $claims['sub'],
        'additional_roles'  => $cleanAddRoles,
    ], $jurFields);
    DB::updateOne('primary_members', $member['_id'], $memberUpdates);

    // Update the user account role + designation for portal access
    $user = DB::findOne('users', 'email', $member['email'] ?? '');
    if ($user) {
        DB::updateOne('users', $user['_id'], array_merge([
            'role'        => $newRole,
            'designation' => $newDesignation,
            'designation_level' => $newLevel,
            'level'       => $newLevel,
        ], $jurFields));
    }

    ok($historyEntry, "Member promoted to $newDesignation ($newRole level)");
}

// ── DEMOTE MEMBER ───────────────────────────────────────────
if (preg_match('#^/demote/([^/]+)$#', $path, $matches) && $method === 'POST') {
    $claims = require_permission('members.demote');
    $_id = $matches[1];
    $data = get_request_data();

    $newRole        = $data['new_role'] ?? 'member';
    $newLevel       = $data['new_level'] ?? $newRole;
    $newDesignation = $data['new_designation'] ?? 'Primary Member';
    $note           = $data['note'] ?? '';
    [$refNo, $effDate] = rbac_require_ref($data);

    $member = DB::findOne('primary_members', '_id', $_id)
           ?: DB::findOne('primary_members', 'member_id', $_id);
    if (!$member) err('Member not found', 404);
    guard_protected_leadership_target($member, $claims, "POST /api/rbac/demote/$_id");
    guard_org_member_self_target($claims, $member, 'demote');

    $jurFields = [];
    foreach (['state', 'district', 'mandal', 'village', 'institution'] as $jf) {
        if (isset($data[$jf]) && trim((string)$data[$jf]) !== '') $jurFields[$jf] = trim((string)$data[$jf]);
    }
    if ($jurFields) guard_assignment_jurisdiction($claims, array_merge($member, $jurFields));
    $juriLabel = history_jurisdiction_label(array_merge($member, $jurFields));
    if (is_founder_designation($newDesignation)) err('FOUNDER designation cannot be assigned via demote.', 403);
    if (($newRole === 'super_admin' || designation_is_super_admin($newDesignation)) && !is_founder($claims) && !is_super_admin($claims)) {
        record_security_event('super_admin_assignment_denied', "POST /api/rbac/demote/$_id ($newDesignation)", 'critical', $claims, 'Blocked (403)');
        err('Only the Founder or a Super Admin can assign Super Administrator leadership designations.', 403);
    }

    $oldRole        = $member['level'] ?? 'member';
    $oldDesignation = $member['designation'] ?? 'Primary Member';

    $historyEntry = [
        '_id'              => DB::makeId(),
        'member_id'        => $member['member_id'] ?? $member['_id'],
        'member_name'      => $member['fullname'] ?? '',
        'action'           => 'demoted',
        'old_role'         => $oldRole,
        'new_role'         => $newRole,
        'old_level'        => $member['level'] ?? '',
        'new_level'        => $newLevel,
        'old_designation'  => $oldDesignation,
        'new_designation'  => $newDesignation,
        'promoted_by'      => $claims['sub'],
        'promoted_by_name' => $claims['name'] ?? '',
        'note'             => $note,
        'ref_no'           => $refNo,
        'jurisdiction'     => $juriLabel,
        'effective_date'   => $effDate,
        'created_at'       => gmdate('Y-m-d\TH:i:s\Z'),
    ];

    $history = DB::loadCollection('promotion_history');
    array_unshift($history, $historyEntry);
    DB::saveCollection('promotion_history', $history);
    $histDesc = 'Demoted to ' . $newDesignation . ($juriLabel !== '' ? ', ' . $juriLabel : '') . '. Ref No.: ' . $refNo . ' dated ' . $effDate . '.' . ($note !== '' ? ' Note: ' . $note : '');
    log_member_history($member['member_id'] ?: $member['_id'], 'primary', 'demoted', $oldDesignation, $newDesignation, $histDesc, $claims, $refNo, $effDate, $juriLabel);
    audit_log('demote_member', 'primary_members', $member['_id'], "$oldDesignation -> $newDesignation", $claims);

    DB::updateOne('primary_members', $member['_id'], array_merge([
        'designation'       => $newDesignation,
        'designation_level' => $newLevel,
        'level'             => $newLevel,
        'role_status'       => 'demoted',
        'last_promoted_at'  => gmdate('Y-m-d\TH:i:s\Z'),
        'last_promoted_by'  => $claims['sub'],
    ], $jurFields));

    $user = DB::findOne('users', 'email', $member['email'] ?? '');
    if ($user) {
        DB::updateOne('users', $user['_id'], array_merge([
            'role'              => $newRole,
            'designation'       => $newDesignation,
            'designation_level' => $newLevel,
            'level'             => $newLevel,
        ], $jurFields));
    }

    ok($historyEntry, "Member demoted to $newDesignation ($newRole level)");
}

// ── TRANSFER MEMBER ─────────────────────────────────────────
if (preg_match('#^/transfer/([^/]+)$#', $path, $matches) && $method === 'POST') {
    $claims = require_permission('members.transfer');
    $_id = $matches[1];
    $data = get_request_data();

    $newDesignation = $data['new_designation'] ?? '';
    $newState       = $data['new_state'] ?? '';
    $newDistrict    = $data['new_district'] ?? '';
    $note           = $data['note'] ?? '';
    [$refNo, $effDate] = rbac_require_ref($data);

    $member = DB::findOne('primary_members', '_id', $_id)
           ?: DB::findOne('primary_members', 'member_id', $_id);
    if (!$member) err('Member not found', 404);
    guard_protected_leadership_target($member, $claims, "POST /api/rbac/transfer/$_id");
    guard_org_member_self_target($claims, $member, 'transfer');

    $newMandal = trim((string)($data['new_mandal'] ?? $data['mandal'] ?? ''));
    $newVillage = trim((string)($data['new_village'] ?? $data['village'] ?? ''));
    $newInstitution = trim((string)($data['new_institution'] ?? $data['institution'] ?? ''));
    $jurFields = [];
    if ($newState !== '') $jurFields['state'] = $newState;
    if ($newDistrict !== '') $jurFields['district'] = $newDistrict;
    if ($newMandal !== '') $jurFields['mandal'] = $newMandal;
    if ($newVillage !== '') $jurFields['village'] = $newVillage;
    if ($newInstitution !== '') $jurFields['institution'] = $newInstitution;
    if ($jurFields) guard_assignment_jurisdiction($claims, array_merge($member, $jurFields));
    $juriLabel = history_jurisdiction_label(array_merge($member, $jurFields));
    if (is_founder_designation($newDesignation)) err('FOUNDER designation cannot be assigned via transfer.', 403);
    if (designation_is_super_admin($newDesignation) && !is_founder($claims) && !is_super_admin($claims)) {
        record_security_event('super_admin_assignment_denied', "POST /api/rbac/transfer/$_id ($newDesignation)", 'critical', $claims, 'Blocked (403)');
        err('Only the Founder or a Super Admin can assign National Leadership Super Admin designations.', 403);
    }

    $historyEntry = [
        '_id'              => DB::makeId(),
        'member_id'        => $member['member_id'] ?? $member['_id'],
        'member_name'      => $member['fullname'] ?? '',
        'action'           => 'transferred',
        'old_role'         => $member['level'] ?? '',
        'new_role'         => $member['level'] ?? '',
        'old_level'        => $member['level'] ?? '',
        'new_level'        => $member['level'] ?? '',
        'old_designation'  => $member['designation'] ?? '',
        'new_designation'  => $newDesignation ?: ($member['designation'] ?? ''),
        'old_state'        => $member['state'] ?? '',
        'new_state'        => $newState ?: ($member['state'] ?? ''),
        'old_district'     => $member['district'] ?? '',
        'new_district'     => $newDistrict ?: ($member['district'] ?? ''),
        'promoted_by'      => $claims['sub'],
        'promoted_by_name' => $claims['name'] ?? '',
        'note'             => $note,
        'ref_no'           => $refNo,
        'jurisdiction'     => $juriLabel,
        'effective_date'   => $effDate,
        'created_at'       => gmdate('Y-m-d\TH:i:s\Z'),
    ];

    $history = DB::loadCollection('promotion_history');
    array_unshift($history, $historyEntry);
    DB::saveCollection('promotion_history', $history);
    $histDesc = 'Transferred' . ($newDesignation ? ' as ' . $newDesignation : '') . ($juriLabel !== '' ? ' to ' . $juriLabel : '') . '. Ref No.: ' . $refNo . ' dated ' . $effDate . '.' . ($note !== '' ? ' Note: ' . $note : '');
    log_member_history($member['member_id'] ?: $member['_id'], 'primary', 'transferred', ($member['state'] ?? '') . '/' . ($member['district'] ?? ''), ($newState ?: ($member['state'] ?? '')) . '/' . ($newDistrict ?: ($member['district'] ?? '')), $histDesc, $claims, $refNo, $effDate, $juriLabel);
    audit_log('transfer_member', 'primary_members', $member['_id'], "To: $newState / $newDistrict", $claims);

    $updates = array_merge(['role_status' => 'transferred'], $jurFields);
    if ($newDesignation) $updates['designation'] = $newDesignation;
    // Remove any duplicate additional-charge copy of the designation that becomes primary.
    $oldPrimary = trim((string)($member['designation'] ?? ''));
    $transferAdd = array_values(array_filter(decode_additional_roles($member['additional_roles'] ?? []), function ($r) use ($oldPrimary, $newDesignation) {
        $d = trim((string)($r['designation'] ?? ''));
        if ($d === '') return false;
        if ($oldPrimary !== '' && strcasecmp($d, $oldPrimary) === 0) return false;
        if ($newDesignation !== '' && strcasecmp($d, trim((string)$newDesignation)) === 0) return false;
        return true;
    }));
    $updates['additional_roles'] = $transferAdd;

    DB::updateOne('primary_members', $member['_id'], $updates);

    $user = DB::findOne('users', 'email', $member['email'] ?? '');
    if ($user) {
        $userUpdates = $jurFields;
        if ($newDesignation) $userUpdates['designation'] = $newDesignation;
        if ($userUpdates) DB::updateOne('users', $user['_id'], $userUpdates);
    }

    ok($historyEntry, 'Member transferred successfully');
}

// ── ADD ADDITIONAL RESPONSIBILITY ───────────────────────────
if (preg_match('#^/additional-role/([^/]+)$#', $path, $matches) && $method === 'POST') {
    $claims = require_permission('members.assign_designation');
    $_id = $matches[1];
    $data = get_request_data();

    $additionalDesignation = trim((string)($data['additional_designation'] ?? ''));
    $note = $data['note'] ?? '';
    [$refNo, $effDate] = rbac_require_ref($data);
    if ($additionalDesignation === '') err('additional_designation is required', 422);

    $member = DB::findOne('primary_members', '_id', $_id)
           ?: DB::findOne('primary_members', 'member_id', $_id);
    if (!$member) err('Member not found', 404);
    guard_protected_leadership_target($member, $claims, "POST /api/rbac/additional-role/$_id");
    $currentCount = count_member_designations($member);
    if ($currentCount >= MAX_DESIGNATIONS_PER_PERSON) {
        err('Maximum ' . MAX_DESIGNATIONS_PER_PERSON . ' designations allowed per individual. This member already has ' . $currentCount, 400);
    }
    guard_org_member_self_target($claims, $member, 'assign an additional charge to');

    // Optional area for this additional charge (may be a different state / district).
    $chargeJuri = [];
    foreach (['state', 'district', 'mandal', 'village', 'institution'] as $jf) {
        if (isset($data[$jf]) && trim((string)$data[$jf]) !== '') $chargeJuri[$jf] = trim((string)$data[$jf]);
    }
    if ($chargeJuri) guard_assignment_jurisdiction($claims, array_merge($member, $chargeJuri));
    $juriLabel = history_jurisdiction_label($chargeJuri ?: $member);
    if (is_founder_designation($additionalDesignation)) {
        record_security_event('protected_designation_tamper', "POST /api/rbac/additional-role/$_id (FOUNDER)", 'critical', $claims, 'Blocked (403)');
        err('FOUNDER cannot be assigned as an additional responsibility.', 403);
    }
    if (designation_is_super_admin($additionalDesignation) && !is_founder($claims) && !is_super_admin($claims)) {
        record_security_event('super_admin_assignment_denied', "POST /api/rbac/additional-role/$_id ($additionalDesignation)", 'critical', $claims, 'Blocked (403)');
        err('Only the Founder or a Super Admin can assign National Leadership Super Admin designations.', 403);
    }

    $historyEntry = [
        '_id'              => DB::makeId(),
        'member_id'        => $member['member_id'] ?? $member['_id'],
        'member_name'      => $member['fullname'] ?? '',
        'action'           => 'additional_responsibility',
        'old_designation'  => $member['designation'] ?? '',
        'new_designation'  => ($member['designation'] ?? '') . ' + ' . $additionalDesignation,
        'old_role'         => $member['level'] ?? '',
        'new_role'         => $member['level'] ?? '',
        'old_level'        => $member['level'] ?? '',
        'new_level'        => $member['level'] ?? '',
        'promoted_by'      => $claims['sub'],
        'promoted_by_name' => $claims['name'] ?? '',
        'note'             => $note,
        'ref_no'           => $refNo,
        'jurisdiction'     => $juriLabel,
        'effective_date'   => $effDate,
        'created_at'       => gmdate('Y-m-d\TH:i:s\Z'),
    ];

    $history = DB::loadCollection('promotion_history');
    array_unshift($history, $historyEntry);
    DB::saveCollection('promotion_history', $history);
    $histDesc = 'Additional designation assigned: ' . $additionalDesignation . ($juriLabel !== '' ? ', ' . $juriLabel : '') . '. Ref No.: ' . $refNo . ' dated ' . $effDate . '.' . ($note !== '' ? ' Note: ' . $note : '');
    log_member_history($member['member_id'] ?: $member['_id'], 'primary', 'additional_charge', $member['designation'] ?? '', $additionalDesignation, $histDesc, $claims, $refNo, $effDate, $juriLabel);
    audit_log('additional_charge', 'primary_members', $member['_id'], "Added: $additionalDesignation", $claims);

    $additionalRoles = decode_additional_roles($member['additional_roles'] ?? []);
    $addLevel = strtolower(trim((string)level_for_designation($additionalDesignation)));
    $additionalRoles[] = array_merge([
        'designation' => $additionalDesignation,
        'level'       => $addLevel,
        'assigned_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'assigned_by' => $claims['sub'],
    ], $chargeJuri);

    DB::updateOne('primary_members', $member['_id'], [
        'additional_roles' => $additionalRoles,
        'role_status'      => 'additional_responsibility',
        'designation_status' => 'approved',
        'privilege_active' => 1,
    ]);
    rbac_sync_user_privileges(array_merge($member, ['additional_roles' => $additionalRoles, 'designation_status' => 'approved', 'privilege_active' => 1]));

    ok($historyEntry, "Additional responsibility assigned: $additionalDesignation");
}

// ── SUSPEND MEMBER ──────────────────────────────────────────
if (preg_match('#^/suspend/([^/]+)$#', $path, $matches) && $method === 'POST') {
    $claims = require_permission('members.promote');
    $_id = $matches[1];
    $data = get_request_data();
    $days = intval($data['days'] ?? 0);
    $note = $data['note'] ?? '';
    [$refNo, $effDate] = rbac_require_ref($data);
    if ($days <= 0) err('Number of suspension days is required and must be > 0');

    $member = DB::findOne('primary_members', '_id', $_id)
           ?: DB::findOne('primary_members', 'member_id', $_id);
    if (!$member) err('Member not found', 404);
    guard_protected_leadership_target($member, $claims, "POST /api/rbac/suspend/$_id");
    guard_org_member_self_target($claims, $member, 'suspend');

    $juriLabel = history_jurisdiction_label($member);
    $suspendUntil = gmdate('Y-m-d', strtotime("+{$days} days"));
    $historyEntry = [
        '_id' => DB::makeId(),
        'member_id' => $member['member_id'] ?? $member['_id'],
        'member_name' => $member['fullname'] ?? '',
        'action' => 'suspended',
        'old_role' => $member['level'] ?? '', 'new_role' => $member['level'] ?? '',
        'old_level' => $member['level'] ?? '', 'new_level' => $member['level'] ?? '',
        'old_designation' => $member['designation'] ?? '', 'new_designation' => $member['designation'] ?? '',
        'promoted_by' => $claims['sub'], 'promoted_by_name' => $claims['name'] ?? '',
        'note' => "Suspended for $days days until $suspendUntil. " . $note,
        'ref_no' => $refNo, 'jurisdiction' => $juriLabel,
        'effective_date' => $effDate, 'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    $history = DB::loadCollection('promotion_history');
    array_unshift($history, $historyEntry);
    DB::saveCollection('promotion_history', $history);
    $histDesc = 'Suspended for ' . $days . ' days until ' . $suspendUntil . ($juriLabel !== '' ? ', ' . $juriLabel : '') . '. Ref No.: ' . $refNo . ' dated ' . $effDate . '.' . ($note !== '' ? ' Note: ' . $note : '');
    log_member_history($member['member_id'] ?: $member['_id'], 'primary', 'suspended', $member['designation'] ?? '', "suspended ($days days)", $histDesc, $claims, $refNo, $effDate, $juriLabel);
    audit_log('suspend_member', 'primary_members', $member['_id'], "Suspended $days days until $suspendUntil", $claims);

    DB::updateOne('primary_members', $member['_id'], [
        'role_status' => 'suspended',
        'suspended_until' => $suspendUntil,
        'suspended_days' => $days,
        'suspended_by' => $claims['sub'],
        'suspended_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ]);

    // Suspended member: general-user login only, all organization roles/privileges removed.
    $user = DB::findOne('users', 'email', $member['email'] ?? '');
    if ($user) {
        $upd = ['status' => 'suspended', 'designation' => '', 'designation_level' => ''];
        if (in_array(strtolower((string)($user['role'] ?? 'user')), ['super_admin', 'org_member'], true) && !is_founder_user($user)) {
            $upd['role'] = 'user';
        }
        DB::updateOne('users', $user['_id'], $upd);
    }

    ok($historyEntry, "Member suspended for $days days until $suspendUntil");
}

// ── DISMISS MEMBER ──────────────────────────────────────────
if (preg_match('#^/dismiss/([^/]+)$#', $path, $matches) && $method === 'POST') {
    $claims = require_permission('members.terminate');
    $_id = $matches[1];
    $data = get_request_data();
    $note = $data['note'] ?? '';
    [$refNo, $effDate] = rbac_require_ref($data);

    $member = DB::findOne('primary_members', '_id', $_id)
           ?: DB::findOne('primary_members', 'member_id', $_id);
    if (!$member) err('Member not found', 404);
    guard_protected_leadership_target($member, $claims, "POST /api/rbac/dismiss/$_id");
    guard_org_member_self_target($claims, $member, 'terminate');

    $juriLabel = history_jurisdiction_label($member);
    $historyEntry = [
        '_id' => DB::makeId(),
        'member_id' => $member['member_id'] ?? $member['_id'],
        'member_name' => $member['fullname'] ?? '',
        'action' => 'dismissed',
        'old_role' => $member['level'] ?? '', 'new_role' => 'none',
        'old_level' => $member['level'] ?? '', 'new_level' => 'none',
        'old_designation' => $member['designation'] ?? '', 'new_designation' => 'None',
        'promoted_by' => $claims['sub'], 'promoted_by_name' => $claims['name'] ?? '',
        'note' => $note, 'ref_no' => $refNo, 'jurisdiction' => $juriLabel,
        'effective_date' => $effDate, 'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    $history = DB::loadCollection('promotion_history');
    array_unshift($history, $historyEntry);
    DB::saveCollection('promotion_history', $history);

    $prevDesig = (string)($member['designation'] ?? '');
    $today = $effDate;
    DB::updateOne('primary_members', $member['_id'], [
        'role_status'          => 'terminated',
        'renewal_status'       => 'terminated',
        'privilege_active'     => 0,
        'designation_status'   => 'terminated',
        'previous_designation' => $prevDesig ?: ($member['previous_designation'] ?? ''),
        'termination_date'     => $today,
        'termination_reason'   => $note,
    ]);
    $histDesc = 'Terminated' . ($prevDesig ? ' (previous designation: ' . $prevDesig . ')' : '') . ($juriLabel !== '' ? ', ' . $juriLabel : '') . '. Ref No.: ' . $refNo . ' dated ' . $effDate . '.' . ($note !== '' ? ' Reason: ' . $note : '');
    log_member_history($member['member_id'] ?: $member['_id'], 'primary', 'terminated', $prevDesig, 'terminated', $histDesc, $claims, $refNo, $effDate, $juriLabel);
    audit_log('terminate_member', 'primary_members', $member['_id'], "Terminated ($prevDesig): $note", $claims);

    $user = DB::findOne('users', 'email', $member['email'] ?? '');
    if ($user) {
        DB::updateOne('users', $user['_id'], ['status' => 'inactive', 'role' => 'user', 'designation' => '', 'designation_level' => '']);
    }

    ok($historyEntry, 'Member terminated. Record, ID, and complete history preserved.');
}

// ── APPROVE RESIGNATION ─────────────────────────────────────
if (preg_match('#^/approve-resignation/([^/]+)$#', $path, $matches) && $method === 'POST') {
    $claims = require_permission('members.terminate');
    $_id = $matches[1];
    $data = get_request_data();
    $note = $data['note'] ?? '';
    [$refNo, $effDate] = rbac_require_ref($data);

    $member = DB::findOne('primary_members', '_id', $_id)
           ?: DB::findOne('primary_members', 'member_id', $_id);
    if (!$member) err('Member not found', 404);
    guard_protected_leadership_target($member, $claims, "POST /api/rbac/approve-resignation/$_id");
    guard_org_member_self_target($claims, $member, 'process the resignation of');

    $juriLabel = history_jurisdiction_label($member);
    $historyEntry = [
        '_id' => DB::makeId(),
        'member_id' => $member['member_id'] ?? $member['_id'],
        'member_name' => $member['fullname'] ?? '',
        'action' => 'resignation_approved',
        'old_role' => $member['level'] ?? '', 'new_role' => 'none',
        'old_level' => $member['level'] ?? '', 'new_level' => 'none',
        'old_designation' => $member['designation'] ?? '', 'new_designation' => 'None',
        'promoted_by' => $claims['sub'], 'promoted_by_name' => $claims['name'] ?? '',
        'note' => $note, 'ref_no' => $refNo, 'jurisdiction' => $juriLabel,
        'effective_date' => $effDate, 'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    $history = DB::loadCollection('promotion_history');
    array_unshift($history, $historyEntry);
    DB::saveCollection('promotion_history', $history);

    $prevDesig = (string)($member['designation'] ?? '');
    $today = $effDate;
    DB::updateOne('primary_members', $member['_id'], [
        'role_status'          => 'resigned',
        'renewal_status'       => 'resigned',
        'privilege_active'     => 0,
        'designation_status'   => 'resigned',
        'previous_designation' => $prevDesig ?: ($member['previous_designation'] ?? ''),
        'resignation_date'     => $today,
        'resignation_reason'   => $note,
    ]);
    $histDesc = 'Resignation approved' . ($prevDesig ? ' (previous designation: ' . $prevDesig . ')' : '') . ($juriLabel !== '' ? ', ' . $juriLabel : '') . '. Ref No.: ' . $refNo . ' dated ' . $effDate . '.' . ($note !== '' ? ' Note: ' . $note : '');
    log_member_history($member['member_id'] ?: $member['_id'], 'primary', 'resigned', $prevDesig, 'resigned', $histDesc, $claims, $refNo, $effDate, $juriLabel);
    audit_log('resign_member', 'primary_members', $member['_id'], "Resigned ($prevDesig): $note", $claims);

    $user = DB::findOne('users', 'email', $member['email'] ?? '');
    if ($user) DB::updateOne('users', $user['_id'], ['status' => 'inactive', 'role' => 'user']);

    ok($historyEntry, 'Resignation approved. Record, ID, and complete history preserved.');
}

// ── REMOVE ADDITIONAL CHARGE ────────────────────────────────
if (preg_match('#^/remove-additional-role/([^/]+)$#', $path, $matches) && $method === 'POST') {
    $claims = require_permission('members.assign_designation');
    $_id = $matches[1];
    $data = get_request_data();
    $designationToRemove = $data['designation'] ?? '';
    if (!$designationToRemove) err('designation to remove is required');
    [$refNo, $effDate] = rbac_require_ref($data);

    $member = DB::findOne('primary_members', '_id', $_id)
           ?: DB::findOne('primary_members', 'member_id', $_id);
    if (!$member) err('Member not found', 404);
    guard_super_admin_target($member, $claims, 'remove an additional charge from');
    guard_org_member_self_target($claims, $member, 'remove an additional charge from');

    $designationToRemove = trim((string)$designationToRemove);
    $additionalRoles = decode_additional_roles($member['additional_roles'] ?? []);
    // Match one additional charge only; never remove every same-titled entry.
    $matchJuri = [];
    foreach (['state','district','mandal','village','institution'] as $jf) {
        if (isset($data[$jf]) && trim((string)$data[$jf]) !== '') $matchJuri[$jf] = trim((string)$data[$jf]);
    }
    $removeIndex = -1;
    foreach ($additionalRoles as $i => $r) {
        if (strcasecmp(trim((string)($r['designation'] ?? '')), $designationToRemove) !== 0) continue;
        $juriOk = true;
        foreach ($matchJuri as $jf => $val) {
            if (isset($r[$jf]) && trim((string)$r[$jf]) !== '' && strcasecmp(trim((string)$r[$jf]), $val) !== 0) { $juriOk = false; break; }
        }
        if ($juriOk) { $removeIndex = $i; break; }
    }
    $newRoles = $additionalRoles;
    $removedFromAdditional = false;
    if ($removeIndex >= 0) {
        array_splice($newRoles, $removeIndex, 1);
        $removedFromAdditional = true;
    }
    $primaryDesig = trim((string)($member['designation'] ?? ''));
    $isPrimaryMatch = !$removedFromAdditional && $primaryDesig !== '' && strcasecmp($primaryDesig, $designationToRemove) === 0;
    if (!$removedFromAdditional && !$isPrimaryMatch) err('Designation not found in this member\'s designations');

    // If the primary designation is removed, promote the first remaining additional charge to primary.
    $promoteToPrimary = null;
    if ($isPrimaryMatch && count($newRoles) > 0) {
        $promoteToPrimary = $newRoles[0];
        $newRoles = array_slice($newRoles, 1);
    }
    $newPrimaryDesig = $isPrimaryMatch ? (string)($promoteToPrimary['designation'] ?? '') : $primaryDesig;

    $juriLabel = history_jurisdiction_label($member);
    $historyEntry = [
        '_id' => DB::makeId(),
        'member_id' => $member['member_id'] ?? $member['_id'],
        'member_name' => $member['fullname'] ?? '',
        'action' => 'additional_charge_removed',
        'old_role' => $member['level'] ?? '', 'new_role' => $member['level'] ?? '',
        'old_level' => $member['level'] ?? '', 'new_level' => $member['level'] ?? '',
        'old_designation' => $designationToRemove, 'new_designation' => $newPrimaryDesig,
        'promoted_by' => $claims['sub'], 'promoted_by_name' => $claims['name'] ?? '',
        'note' => "Removed additional charge: $designationToRemove",
        'ref_no' => $refNo, 'jurisdiction' => $juriLabel,
        'effective_date' => $effDate, 'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    $history = DB::loadCollection('promotion_history');
    array_unshift($history, $historyEntry);
    DB::saveCollection('promotion_history', $history);
    $histDesc = 'Removed additional designation: ' . $designationToRemove . ($juriLabel !== '' ? ', ' . $juriLabel : '') . '. Ref No.: ' . $refNo . ' dated ' . $effDate . '.';
    log_member_history($member['member_id'] ?: $member['_id'], 'primary', 'additional_charge_removed', $designationToRemove, $newPrimaryDesig, $histDesc, $claims, $refNo, $effDate, $juriLabel);

    $pmUpd = ['additional_roles' => $newRoles, 'role_status' => count($newRoles) ? 'additional_responsibility' : 'active'];
    if ($promoteToPrimary) {
        $pmUpd['designation'] = (string)($promoteToPrimary['designation'] ?? '');
        $pmLevel = strtolower(trim((string)($promoteToPrimary['level'] ?? '')));
        if ($pmLevel === '') $pmLevel = strtolower(trim((string)level_for_designation((string)$pmUpd['designation'])));
        $pmUpd['designation_level'] = $pmLevel;
        $pmUpd['level'] = $pmLevel;
        $pmUpd['designation_status'] = 'approved';
        $pmUpd['privilege_active'] = 1;
        foreach (['state','district','mandal','village','institution'] as $jf) {
            if (isset($promoteToPrimary[$jf]) && trim((string)$promoteToPrimary[$jf]) !== '') $pmUpd[$jf] = trim((string)$promoteToPrimary[$jf]);
        }
    } elseif ($isPrimaryMatch && !$promoteToPrimary) {
        $pmUpd['designation'] = '';
        $pmUpd['designation_level'] = '';
        $pmUpd['level'] = '';
        $pmUpd['privilege_active'] = 0;
        $pmUpd['designation_status'] = 'none';
    }
    DB::updateOne('primary_members', $member['_id'], $pmUpd);
    rbac_sync_user_privileges(array_merge($member, $pmUpd));
    ok($historyEntry, "Designation '$designationToRemove' removed");
}

// ── GET PROMOTION HISTORY (All or for a specific member) ────
if ($path === '/history' && $method === 'GET') {
    $claims = require_permission('members.view_history');
    $history = DB::loadCollection('promotion_history');

    // Optional filters
    $memberId = $_GET['member_id'] ?? null;
    $action   = $_GET['action'] ?? null;
    $level    = $_GET['level'] ?? null;
    $limit    = intval($_GET['limit'] ?? 50);

    if ($memberId) {
        $history = array_values(array_filter($history, fn($h) =>
            ($h['member_id'] ?? '') === $memberId
        ));
    }
    if ($action) {
        $history = array_values(array_filter($history, fn($h) =>
            ($h['action'] ?? '') === $action
        ));
    }
    if ($level) {
        $history = array_values(array_filter($history, fn($h) =>
            ($h['new_level'] ?? '') === $level
        ));
    }

    $history = array_slice($history, 0, $limit);
    ok($history, count($history) . ' records');
}

// ── GET MEMBER HISTORY ──────────────────────────────────────
if (preg_match('#^/history/([^/]+)$#', $path, $matches) && $method === 'GET') {
    $claims = require_permission('members.view_history');
    $memberId = $matches[1];
    $history = DB::loadCollection('promotion_history');
    $memberHistory = array_values(array_filter($history, fn($h) =>
        ($h['member_id'] ?? '') === $memberId
    ));
    ok($memberHistory, count($memberHistory) . ' records');
}

// ── TEAM DIRECTORY (Public — for "Our Team" page) ───────────
// Returns active + resigned members (never terminated) grouped by level
if ($path === '/team-directory' && $method === 'GET') {
    // Exclude terminated / dismissed / suspended / deleted publicly (unless ?include_inactive=1 for admin Team Management)
    $includeInactive = ($_GET['include_inactive'] ?? '') === '1';
    if ($includeInactive) {
        // Admin Team Management must also list dismissed / terminated / resigned members,
        // even though their designation_status and privilege_active were cleared on exit.
        $allMembers = DB::query(
            "SELECT * FROM primary_members WHERE app_status = 'approved' AND designation != '' AND (LOWER(COALESCE(designation_status,'')) = 'approved' OR COALESCE(privilege_active,0) = 1 OR LOWER(COALESCE(role_status,'')) IN ('terminated','dismissed','resigned') OR LOWER(COALESCE(renewal_status,'')) IN ('terminated','dismissed','resigned')) LIMIT 1000"
        );
    } else {
        $allMembers = DB::query(
            "SELECT * FROM primary_members WHERE app_status = 'approved' AND designation != '' AND (LOWER(COALESCE(designation_status,'')) = 'approved' OR COALESCE(privilege_active,0) = 1) LIMIT 1000"
        );
    }
    $visible = [];
    $seenKeys = [];
    foreach ($allMembers as $m) {
        $appSt = strtolower(trim((string)($m['app_status'] ?? '')));
        $rst   = strtolower(trim((string)($m['role_status'] ?? '')));
        $ren   = strtolower(trim((string)($m['renewal_status'] ?? '')));
        if ($appSt === 'deleted' || $rst === 'deleted' || $ren === 'deleted') continue;
        if ($rst === '') $rst = ($ren !== '' ? $ren : 'active');
        if (!$includeInactive && in_array($rst, ['terminated', 'dismissed', 'suspended'], true)) continue;
        $m['role_status'] = $rst;
        $m['level'] = $m['designation_level'] ?: ($m['level'] ?? 'state');
        // Deduplicate by member_id / email so Super Admins + primary members never duplicate
        $dk = strtolower(trim((string)($m['email'] ?? ''))) ?: strtolower(trim((string)($m['member_id'] ?? $m['_id'])));
        if ($dk !== '') $seenKeys[$dk] = true;
        $visible[] = $m;
    }

    // Ensure Super Administrators (National President, VP, General Secretary) always appear on Our Team
    // even if their primary_members record wasn't linked yet — without duplicating profiles.
    $superUsers = DB::query("SELECT * FROM users WHERE role = 'super_admin' AND status = 'active' AND designation != ''");
    foreach ($superUsers as $su) {
        $emailKey = strtolower(trim((string)($su['email'] ?? '')));
        if ($emailKey !== '' && isset($seenKeys[$emailKey])) continue;
        $midKey = strtolower(trim((string)($su['member_id'] ?? '')));
        if ($midKey !== '' && isset($seenKeys[$midKey])) continue;
        $desigDisplay = trim((string)($su['designation'] ?? 'National Officer'));
        // Never display a duplicate "FOUNDER" profile; Founder is shown under their National President title
        if (is_founder_designation($desigDisplay)) $desigDisplay = 'National President';
        $visible[] = [
            '_id'               => 'usr_' . ($su['_id'] ?? ''),
            'fullname'          => $su['name'] ?? '',
            'designation'       => $desigDisplay,
            'designation_level' => strtolower((string)($su['designation_level'] ?: 'national')),
            'level'             => strtolower((string)($su['designation_level'] ?: 'national')),
            'state'             => (strtoupper((string)($su['state'] ?? '')) === 'ALL' || trim((string)($su['state'] ?? '')) === '') ? 'National' : $su['state'],
            'district'          => $su['district'] ?? '',
            'institution'       => $su['institution'] ?? '',
            'photo'             => '',
            'member_id'         => $su['member_id'] ?? '',
            'email'             => $su['email'] ?? '',
            'org_email'         => '',
            'mobile'            => $su['mobile'] ?? '',
            'role_status'       => 'active',
            'is_super_admin'    => true,
        ];
        if ($emailKey !== '') $seenKeys[$emailKey] = true;
    }

    // Optional filter by level or state
    $level = strtolower(trim((string)($_GET['level'] ?? '')));
    $state = strtolower(trim((string)($_GET['state'] ?? '')));
    if ($level !== '' && $level !== 'all') {
        $visible = array_values(array_filter($visible, fn($m) => strtolower((string)($m['level'] ?? '')) === $level));
    }
    if ($state !== '' && $state !== 'all') {
        $visible = array_values(array_filter($visible, fn($m) => strtolower(trim((string)($m['state'] ?? ''))) === $state));
    }

    /**
     * Rank a designation title by importance within its level.
     * Higher number = appears first.
     */
    $designationRank = function(string $designation): int {
        $d = strtoupper($designation);
        if (preg_match('/\bPRESIDENT\b/', $d) && !preg_match('/VICE|VICE\s*PRESIDENT/i', $d)) return 100;
        if (preg_match('/\bVICE\s*-?\s*PRESIDENT\b/i', $d)) return 95;
        if (preg_match('/\bGENERAL\s+SECRETARY\b/', $d)) return 90;
        if (preg_match('/\bTREASURER\b/', $d)) return 85;
        if (preg_match('/\bSECRETARY\b/', $d) && !preg_match('/GENERAL|JOINT|ADDITIONAL|ORGANIZING|SPOKE/i', $d)) return 80;
        if (preg_match('/\bSPOKE\s*(PERSON|SPERSON)?\b/i', $d)) return 78;
        if (preg_match('/\bJOINT\s+SECRETARY\b/', $d)) return 75;
        if (preg_match('/\bADDITIONAL\s+(JOINT|ORGANIZING)?\s*SECRETARY\b/', $d)) return 70;
        if (preg_match('/\b(CONVENOR|CO\s*-?\s*CONVENOR)\b/i', $d)) return 65;
        if (preg_match('/\bCOORDINATOR\b/', $d) && !preg_match('/ADDITIONAL|JOINT|ORGANIZING/i', $d)) return 60;
        if (preg_match('/\bADDITIONAL\s+COORDINATOR\b/', $d)) return 55;
        if (preg_match('/\bORGANIZING\s+SECRETARY\b/', $d)) return 50;
        if (preg_match('/\bINCHARGE\b/i', $d)) return 45;
        if (preg_match('/\b(?:COLLEGE|CAMPUS|INSTITUTE|SCHOOL|DEPT|DIVISIONAL)?\s*(HEAD|DIRECTOR)\b/i', $d)) return 40;
        if (preg_match('/\bAMBASSADOR\b/i', $d)) return 35;
        if (preg_match('/\bMEMBER\b/', $d)) return 20;
        return 10;
    };

    // Sort by hierarchy: level first (national → member), then designation importance within each level
    usort($visible, function($a, $b) use ($designationRank) {
        // 1. Active members before resigned/terminated
        $statusOrder = ['active'=>0,'promoted'=>0,'additional_responsibility'=>0,'resigned'=>1,'terminated'=>2];
        $sa = $statusOrder[$a['role_status'] ?? 'active'] ?? 0;
        $sb = $statusOrder[$b['role_status'] ?? 'active'] ?? 0;
        if ($sa !== $sb) return $sa - $sb;

        // 2. Sort by level (national = highest priority; regional=national, zonal=state, divisional=district)
        $lvlRankMap = [
            'super_admin' => 100, 'national' => 90, 'regional' => 90,
            'state' => 70, 'zonal' => 70,
            'district' => 50, 'divisional' => 50,
            'mandal' => 30, 'institutional' => 20, 'member' => 10,
        ];
        $rankA = $lvlRankMap[strtolower((string)($a['level'] ?? 'member'))] ?? (ROLE_HIERARCHY[strtolower((string)($a['level'] ?? 'member'))] ?? 0);
        $rankB = $lvlRankMap[strtolower((string)($b['level'] ?? 'member'))] ?? (ROLE_HIERARCHY[strtolower((string)($b['level'] ?? 'member'))] ?? 0);
        if ($rankA !== $rankB) return $rankB - $rankA;

        // 3. Within same level, sort by designation importance
        $da = $designationRank($a['designation'] ?? '');
        $db = $designationRank($b['designation'] ?? '');
        return $db - $da;
    });

    // Designations that get full contact info (mobile + email)
    // President and General Secretary at each level
    $fullContactKeywords = ['president', 'general secretary'];

    // Shape data for public display
    $team = array_values(array_map(function($m) use ($fullContactKeywords) {
        $designation = $m['designation'] ?? 'Primary Member';
        $roleStatus = strtolower((string)($m['renewal_status'] ?? $m['role_status'] ?? 'active'));
        if ($roleStatus === 'dismissed') $roleStatus = 'terminated';
        $isInactive = in_array($roleStatus, ['resigned', 'terminated']);

        // Check if designation is President or General Secretary
        $desigLower = strtolower($designation);
        $showFullContact = false;
        foreach ($fullContactKeywords as $kw) {
            // Match "President" or "General Secretary" but not "Vice-President"
            if ($kw === 'president') {
                if (preg_match('/\bpresident\b/i', $desigLower) && !preg_match('/vice/i', $desigLower)) {
                    $showFullContact = true;
                    break;
                }
            } else {
                if (strpos($desigLower, $kw) !== false) {
                    $showFullContact = true;
                    break;
                }
            }
        }

        $entry = [
            '_id'           => $m['_id'] ?? '',
            'name'          => $m['fullname'] ?? '',
            'designation'   => $designation,
            'level'         => $m['level'] ?? 'member',
            'state'         => $m['state'] ?? '',
            'district'      => $m['district'] ?? '',
            'institution'   => $m['institution'] ?? '',
            'photo'         => $m['photo'] ?? '',
            'member_id'     => $m['member_id'] ?? '',
            'role_status'          => $roleStatus,
            'renewal_status'       => $m['renewal_status'] ?? $roleStatus,
            'previous_designation' => $m['previous_designation'] ?? '',
            'resignation_date'     => $m['resignation_date'] ?? '',
            'termination_date'     => $m['termination_date'] ?? '',
            'rejoin_status'        => $m['rejoin_status'] ?? '',
            'resigned_at'          => $m['resignation_date'] ?? $m['resigned_at'] ?? $m['updated_at'] ?? '',
        ];

        // Contact info rules:
        // Resigned/Terminated: no contact info at all
        // National level President/General Secretary: org official phone + email
        // Other level President/General Secretary: personal mobile + email
        // Everyone else: email only
        $memberLevel = strtolower((string)($m['level'] ?? 'member'));
        $desigLow    = strtolower((string)$designation);
        $orgEmail    = trim((string)($m['org_email'] ?? ''));
        if ($orgEmail === '') {
            if (str_contains($desigLow, 'national president') && !str_contains($desigLow, 'vice')) {
                $orgEmail = 'president.aisu@gmail.com';
            } elseif (str_contains($desigLow, 'national vice')) {
                $orgEmail = 'vicepresident.aisu@gmail.com';
            } elseif (str_contains($desigLow, 'national general secretary')) {
                $orgEmail = 'aisu4india@gmail.com';
            } else {
                $orgEmail = 'member@aisu.in';
            }
        }
        if ($isInactive) {
            $entry['email'] = '';
            $entry['mobile'] = '';
        } elseif ($showFullContact && $memberLevel === 'national') {
            $entry['email'] = $orgEmail;
            $entry['mobile'] = ORG_OFFICIAL_PHONE;
        } elseif ($showFullContact) {
            $entry['email'] = $orgEmail;
            $entry['mobile'] = $m['mobile'] ?? '';
        } else {
            $entry['email'] = $orgEmail;
            $entry['mobile'] = '';
        }

        return $entry;
    }, $visible));

    ok($team, count($team) . ' team members');
}

// ── GET DESIGNATIONS FOR A ROLE / LEVEL + VACANT + ROLE COUNTS ─
if ($path === '/role-counts' && $method === 'GET') {
    require_auth();
    $counts = ['super_admin' => 0, 'org_member' => 0, 'evaluator' => 0, 'student' => 0, 'user' => 0];
    foreach (DB::query("SELECT role, is_evaluator, COUNT(*) AS c FROM users WHERE status = 'active' GROUP BY role, is_evaluator") as $r) {
        $rl = $r['role'] ?? 'user';
        if ($rl === 'student') continue; // student role count comes from approved student memberships below
        if (isset($counts[$rl])) $counts[$rl] += intval($r['c']);
        if (intval($r['is_evaluator'] ?? 0) === 1 && $rl !== 'evaluator') $counts['evaluator'] += intval($r['c']);
    }
    // Count only approved student memberships, not pending student login accounts.
    $studentCount = DB::queryFirst("SELECT COUNT(DISTINCT COALESCE(NULLIF(user_id,''), LOWER(TRIM(email)))) AS c FROM student_members WHERE LOWER(COALESCE(status,'')) IN ('approved','active')");
    $counts['student'] = intval($studentCount['c'] ?? 0);
    ok($counts);
}

// ── ROLE OCCUPANCY (Occupied vs Vacant roles in actor's jurisdiction) ──
if ($path === '/role-occupancy' && $method === 'GET') {
    $claims = require_auth();
    if (!in_array($claims['role'] ?? '', ['super_admin', 'org_member'], true)) err('Access denied', 403);
    $isSA = is_super_admin($claims);
    $actorRank = DESIG_LEVEL_HIERARCHY[strtolower((string)($claims['designation_level'] ?? ''))] ?? 0;
    $allCat = get_all_designations();
    $allMembers = DB::query("SELECT _id, member_id, fullname, designation, designation_level, state, district, mandal, village, institution, privilege_active, designation_status, renewal_status, role_status FROM primary_members WHERE app_status = 'approved'");
    $occMap = [];
    foreach ($allMembers as $m) {
        if (is_inactive_member_record($m)) continue;
        $dTitle = strtolower(trim((string)($m['designation'] ?? '')));
        if ($dTitle === '' || $dTitle === 'primary member') continue;
        if (!$isSA && !can_access_member_record($claims, $m)) continue;
        if (!isset($occMap[$dTitle])) $occMap[$dTitle] = [];
        $occMap[$dTitle][] = [
            '_id' => $m['_id'],
            'member_id' => $m['member_id'] ?? '',
            'fullname' => $m['fullname'] ?? '',
            'state' => $m['state'] ?? '',
            'district' => $m['district'] ?? '',
            'mandal' => $m['mandal'] ?? '',
            'institution' => $m['institution'] ?? '',
            'status' => intval($m['privilege_active'] ?? 0) === 1 ? 'active' : ($m['designation_status'] ?? 'pending'),
        ];
    }
    // Always count permanent Founder (users.is_founder = 1) as holding the FOUNDER identity!
    foreach (DB::query("SELECT _id, member_id, name, state, district, mandal, institution, status FROM users WHERE is_founder = 1") as $fu) {
        $occMap['founder'][] = [
            '_id' => $fu['_id'],
            'member_id' => $fu['member_id'] ?? '',
            'fullname' => $fu['name'] ?? 'Founder',
            'state' => (strtoupper((string)($fu['state'] ?? '')) === 'ALL' || trim((string)($fu['state'] ?? '')) === '') ? 'National' : $fu['state'],
            'district' => $fu['district'] ?? '',
            'mandal' => $fu['mandal'] ?? '',
            'institution' => $fu['institution'] ?? 'AISU National HQ',
            'status' => 'active (permanent)',
        ];
    }
    $out = [];
    foreach ($allCat as $lvl => $titles) {
        $lvlRank = DESIG_LEVEL_HIERARCHY[strtolower($lvl)] ?? 0;
        if (!$isSA && $actorRank > 0 && $lvlRank > $actorRank) continue;
        $items = [];
        foreach (($titles ?? []) as $t) {
            if (!$isSA && strcasecmp($t, 'FOUNDER') === 0) continue;
            $holders = $occMap[strtolower(trim($t))] ?? [];
            $items[] = [
                'title'   => $t,
                'level'   => $lvl,
                'vacant'  => count($holders) === 0,
                'holders' => $holders,
                'can_assign' => $isSA || ($lvlRank < $actorRank && strcasecmp($t, 'FOUNDER') !== 0),
            ];
        }
        $out[$lvl] = $items;
    }
    ok($out);
}

if ($path === '/vacant-designations' && $method === 'GET') {
    require_auth();
    $lvl = strtolower(trim((string)($_GET['level'] ?? 'national')));
    $state = strtolower(trim((string)($_GET['state'] ?? '')));
    $all = get_all_designations();
    $list = $all[$lvl] ?? ($all['state'] ?? []);
    $occupied = [];
    // Permanent Founder identity (users.is_founder = 1) is ALWAYS occupied
    if (DB::queryFirst("SELECT _id FROM users WHERE is_founder = 1 LIMIT 1")) {
        $occupied['founder'] = true;
    }
    foreach (DB::query("SELECT designation, state, role_status, renewal_status FROM primary_members WHERE app_status='approved' AND privilege_active=1 AND designation <> ''") as $pm) {
        if (is_inactive_member_record($pm)) continue;
        if ($state !== '' && strtolower(trim((string)($pm['state'] ?? ''))) !== $state) continue;
        $occupied[strtolower(trim((string)$pm['designation']))] = true;
    }
    $out = array_map(fn($d) => ['title' => $d, 'vacant' => !isset($occupied[strtolower(trim($d))])], $list);
    ok($out);
}

if (preg_match('#^/designations/([^/]+)$#', $path, $matches) && $method === 'GET') {
    $role = $matches[1];
    $designations = get_designations_for_role($role);
    ok($designations);
}

// ── BULK UPDATE (for sync operations) ───────────────────────
if ($path === '/sync-team' && $method === 'POST') {
    $claims = require_permission('team.manage');
    // This endpoint ensures all user accounts reflect their member data
    $members = DB::findAll('primary_members');
    $synced = 0;
    foreach ($members as $m) {
        if (($m['app_status'] ?? $m['status'] ?? '') !== 'approved') continue;
        if (is_inactive_member_record($m)) continue;
        $user = DB::findOne('users', 'email', $m['email'] ?? '');
        if ($user) {
            $updates = [];
            if (!empty($m['designation']) && ($user['designation'] ?? '') !== $m['designation']) {
                $updates['designation'] = $m['designation'];
            }
            if (!empty($m['level']) && ($user['role'] ?? '') !== $m['level']) {
                // Only sync if member level is a valid role and higher than current
                if (isset(ROLE_HIERARCHY[$m['level']])) {
                    $updates['role'] = $m['level'];
                }
            }
            if ($updates) {
                DB::updateOne('users', $user['_id'], $updates);
                $synced++;
            }
        }
    }
    ok(['synced' => $synced], "$synced user accounts synchronized");
}

// ── ASSIGN DESIGNATION(S) TO A MEMBER ───────────────────────
// Handles the max-3 rule and approval workflow for multiple designations
if (preg_match('#^/assign-designation/([^/]+)$#', $path, $matches) && $method === 'POST') {
    $claims = require_permission('members.assign_designation');
    $_id = $matches[1];
    $data = get_request_data();
    $newDesignation = trim($data['designation'] ?? '');
    $level = $data['level'] ?? '';
    $note = $data['note'] ?? '';
    if (!$newDesignation) err('designation is required');
    [$refNo, $effDate] = rbac_require_ref($data);

    // Validate designation is active (not deleted) and protect Founder
    if (is_founder_designation($newDesignation)) {
        record_security_event('protected_designation_tamper', 'POST /api/rbac/assign-designation (FOUNDER)', 'critical', $claims, 'Blocked (403)');
        err('The FOUNDER designation cannot be assigned via ordinary designation requests.', 403);
    }
    if (!is_valid_designation($newDesignation)) {
        err('This designation has been deleted or is not available in the active Designation Catalogue.', 400);
    }
    if (designation_is_super_admin($newDesignation) && !is_founder($claims) && !is_super_admin($claims)) {
        record_security_event('super_admin_assignment_denied', 'POST /api/rbac/assign-designation (' . $newDesignation . ')', 'critical', $claims, 'Blocked (403)');
        err('Only the Founder or a Super Admin can assign Super Administrator designations.', 403);
    }

    $member = DB::findOne('primary_members', '_id', $_id)
           ?: DB::findOne('primary_members', 'member_id', $_id);
    if (!$member) err('Member not found', 404);
    guard_super_admin_target($member, $claims, 'assign a designation to');
    guard_org_member_self_target($claims, $member, 'assign a designation to');
    if (($member['app_status'] ?? '') !== 'approved') err('Application must be approved first', 400);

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

    // Count current designations
    $currentCount = count_member_designations($member);

    // Check max 3
    if ($currentCount >= MAX_DESIGNATIONS_PER_PERSON) {
        err('Maximum ' . MAX_DESIGNATIONS_PER_PERSON . ' designations allowed per individual. This member already has ' . $currentCount, 400);
    }

    // Every designation assignment (1st, 2nd, or 3rd) requires Super Admin approval
    $additionalRoles = decode_additional_roles($member['additional_roles'] ?? []);
    $curDesigs = array_values(array_filter(array_merge(
        [!empty($member['designation']) ? $member['designation'] : null],
        array_map(fn($r) => $r['designation'] ?? null, $additionalRoles)
    )));
    $resolvedLevel = level_for_designation($newDesignation);
    if ($resolvedLevel === '') $resolvedLevel = strtolower(trim((string)($level ?: ($member['designation_level'] ?? $member['level'] ?? 'member'))));
    if (!is_super_admin($claims)) {
        $actorLevel = strtolower(trim((string)($claims['designation_level'] ?? '')));
        $actorRank = DESIG_LEVEL_HIERARCHY[$actorLevel] ?? 0;
        $targetRank = DESIG_LEVEL_HIERARCHY[$resolvedLevel] ?? 0;
        if ($targetRank >= $actorRank) {
            err('You can only assign designations below your own level.', 403);
        }
        if (!can_access_member_record($claims, $member)) {
            record_security_event('jurisdiction_violation', 'POST /api/rbac/assign-designation', 'high', $claims, 'Blocked (403)');
            err('Access denied: member is outside your assigned hierarchy or jurisdiction.', 403);
        }
        guard_assignment_jurisdiction($claims, $targetJuri);
    }

    // Part 9: If Super Admin personally assigns the designation, execute DIRECTLY — NO duplicate self-approval request!
    if (is_super_admin($claims)) {
        $nowIso = gmdate('Y-m-d H:i:s');
        $curPrimary = trim((string)($member['designation'] ?? ''));
        $isFirst = ($curPrimary === '' || strcasecmp($curPrimary, 'Primary Member') === 0);
        if ($isFirst) {
            DB::updateOne('primary_members', $member['_id'], array_merge([
                'designation'                  => $newDesignation,
                'designation_level'            => $resolvedLevel,
                'level'                        => $resolvedLevel,
                'designation_assigned_by'      => $claims['sub'],
                'designation_assigned_by_name' => $claims['name'] ?? '',
                'designation_assigned_at'      => $nowIso,
                'designation_approved_by'      => $claims['sub'],
                'designation_approved_by_name' => $claims['name'] ?? '',
                'designation_approved_at'      => $nowIso,
                'designation_status'           => 'approved',
                'privilege_active'             => 1,
                'role_status'                  => 'active',
                'renewal_status'               => 'active',
            ], $jurFields));
        } else {
            $additionalRoles[] = array_merge([
                'designation' => $newDesignation,
                'level'       => $resolvedLevel,
                'assigned_at' => $nowIso,
                'assigned_by' => $claims['sub'],
            ], $jurFields);
            DB::updateOne('primary_members', $member['_id'], array_merge([
                'additional_roles'   => $additionalRoles,
                'role_status'        => 'additional_responsibility',
                'designation_status' => 'approved',
                'privilege_active'   => 1,
            ], $isFirst ? [] : $jurFields));
        }
        $mailRes = ['sent' => false, 'status' => 'skipped', 'error' => ''];
        $u = (!empty($member['user_id']) ? DB::findById('users', $member['user_id']) : null)
            ?: DB::findOne('users', 'email', strtolower(trim((string)($member['email'] ?? ''))));
        if ($u) {
            $newRole = designation_is_super_admin($newDesignation) ? 'super_admin' : (($u['role'] ?? '') === 'super_admin' ? 'super_admin' : 'org_member');
            DB::updateOne('users', $u['_id'], ['role' => $newRole, 'status' => 'active']);
            $freshMember = DB::findById('primary_members', $member['_id']) ?: array_merge($member, $isFirst ? array_merge(['designation' => $newDesignation, 'designation_level' => $resolvedLevel, 'privilege_active' => 1, 'designation_status' => 'approved'], $jurFields) : ['additional_roles' => $additionalRoles, 'privilege_active' => 1, 'designation_status' => 'approved']);
            rbac_sync_user_privileges($freshMember);
            if (intval($u['credentials_sent'] ?? 0) === 0) {
                require_once __DIR__ . '/../email_service.php';
                $mailRes = send_account_activation_email($u['_id'], $u['email'], $member['fullname'], $member['member_id'], 'Primary', $newDesignation);
            }
        }
        $histNote = ($isFirst || !$curPrimary)
            ? "Designation assigned: $newDesignation — assigned directly by " . ($claims['name'] ?? 'Super Admin') . " on " . gmdate('Y-m-d H:i') . " UTC."
            : "Designation changed/added from $curPrimary to $newDesignation — assigned directly by " . ($claims['name'] ?? 'Super Admin') . " on " . gmdate('Y-m-d H:i') . " UTC.";
        $histDesc = ($isFirst || !$curPrimary ? 'Appointed as ' : 'Additional designation assigned: ') . $newDesignation . ($juriLabel !== '' ? ', ' . $juriLabel : '') . '. Ref No.: ' . $refNo . ' dated ' . $effDate . '.' . ($note !== '' ? ' Note: ' . $note : '');
        $history = DB::loadCollection('promotion_history');
        array_unshift($history, [
            '_id' => DB::makeId(), 'member_id' => $member['member_id'] ?? $member['_id'],
            'member_name' => $member['fullname'] ?? '',
            'action' => $isFirst ? 'designation_assigned' : 'additional_responsibility',
            'old_designation' => $curPrimary, 'new_designation' => $isFirst ? $newDesignation : ($curPrimary . ' + ' . $newDesignation),
            'old_role' => $member['designation_level'] ?? '', 'new_role' => $resolvedLevel,
            'old_level' => $member['designation_level'] ?? '', 'new_level' => $resolvedLevel,
            'promoted_by' => $claims['sub'], 'promoted_by_name' => $claims['name'] ?? '',
            'note' => $histNote . ($note ? " | $note" : ''),
            'ref_no' => $refNo, 'jurisdiction' => $juriLabel,
            'effective_date' => $effDate, 'created_at' => $nowIso,
        ]);
        DB::saveCollection('promotion_history', $history);
        log_member_history($member['member_id'] ?: $member['_id'], 'primary', $isFirst ? 'designation_assigned' : 'additional_charge', $curPrimary, $newDesignation, $histDesc, $claims, $refNo, $effDate, $juriLabel);
        audit_log('assign_designation_direct', 'primary_members', $member['_id'], "$histNote | Email: {$mailRes['status']}", $claims);
        ok(['designation_status' => 'approved', 'privilege_active' => 1, 'email_status' => $mailRes['status']],
            "Designation '$newDesignation' assigned and activated immediately!" . ($mailRes['status'] === 'sent_to_mail_service' ? ' Activation email sent to mail service.' : ($mailRes['status'] === 'failed' ? ' (Warning: email failed — ' . $mailRes['error'] . ')' : '')));
    }

    // Organization member assignment: record the proposed designation and send it for Super Admin approval.
    $curPrimaryPending = trim((string)($member['designation'] ?? ''));
    $isFirstPending = ($curPrimaryPending === '' || strcasecmp($curPrimaryPending, 'Primary Member') === 0);
    if ($isFirstPending) {
        DB::updateOne('primary_members', $member['_id'], array_merge([
            'designation'                  => $newDesignation,
            'designation_level'            => $resolvedLevel,
            'level'                        => $resolvedLevel,
            'designation_assigned_by'      => $claims['sub'],
            'designation_assigned_by_name' => $claims['name'] ?? '',
            'designation_assigned_at'      => gmdate('Y-m-d H:i:s'),
            'designation_status'           => 'pending',
            'privilege_active'             => 0,
        ], $jurFields));
    }

    $approval = array_merge([
        '_id'                  => DB::makeId(),
        'member_id'            => $member['member_id'] ?? $member['_id'],
        'member_name'          => $member['fullname'] ?? '',
        'member_internal_id'   => $member['_id'],
        'designation'          => $newDesignation,
        'level'                => $resolvedLevel,
        'designation_level'    => $resolvedLevel,
        'current_designations' => $curDesigs,
        'designation_number'   => $currentCount + 1,
        'requested_by'         => $claims['sub'],
        'requested_by_name'    => $claims['name'] ?? '',
        'state'                => $targetJuri['state'],
        'district'             => $targetJuri['district'],
        'mandal'               => $targetJuri['mandal'],
        'village'              => $targetJuri['village'],
        'institution'          => $targetJuri['institution'],
        'note'                 => $note,
        'ref_no'               => $refNo,
        'effective_date'       => $effDate,
        'status'               => 'pending',
        'created_at'           => gmdate('Y-m-d\TH:i:s\Z'),
    ], $jurFields);
    $approvals = DB::loadCollection('designation_approvals');
    array_unshift($approvals, $approval);
    DB::saveCollection('designation_approvals', $approvals);
    $pendDesc = 'Appointment requested: ' . $newDesignation . ($juriLabel !== '' ? ', ' . $juriLabel : '') . '. Ref No.: ' . $refNo . ' dated ' . $effDate . '. Pending Super Admin approval.' . ($note !== '' ? ' Note: ' . $note : '');
    log_member_history($member['member_id'] ?: $member['_id'], 'primary', 'designation_assigned_pending', $curPrimaryPending, $newDesignation, $pendDesc, $claims, $refNo, $effDate, $juriLabel);
    ok($approval, 'Approval required from Super Admin. Designation #' . ($currentCount + 1) . ' submitted for Super Admin approval.');
}

// ── TEAM PROMOTION / DESIGNATION CHANGE REQUESTS (Org Admin -> Super Admin) ──
if ($path === '/promotion-requests' && $method === 'POST') {
    $claims = require_role('super_admin', 'org_member');
    ensure_jurisdiction_tables();
    $data = get_request_data();
    $memberId = trim((string)($data['member_id'] ?? $data['id'] ?? ''));
    $newDesig = trim((string)($data['new_designation'] ?? ''));
    $actionType = trim((string)($data['action_type'] ?? 'promote'));
    if (!in_array($actionType, ['promote', 'designation_change', 'transfer', 'demote', 'additional', 'remove-additional'], true)) $actionType = 'promote';
    if ($memberId === '' || $newDesig === '') err('member_id and new_designation are required.', 422);
    [$refNo, $effDate] = rbac_require_ref($data);
    if (is_founder_designation($newDesig)) {
        record_security_event('protected_designation_tamper', 'POST /api/rbac/promotion-requests (FOUNDER)', 'critical', $claims, 'Blocked (403)');
        err('The FOUNDER designation cannot be requested through this flow.', 403);
    }
    if (!is_valid_designation($newDesig)) err('Invalid designation. Choose from the active Designation Catalogue.', 422);
    if (designation_is_super_admin($newDesig) && !is_founder($claims) && !is_super_admin($claims)) {
        err('Only the Founder or a Super Admin can request or assign Super Administrator designations.', 403);
    }

    $member = DB::findOne('primary_members', '_id', $memberId) ?: DB::findOne('primary_members', 'member_id', $memberId);
    if (!$member) err('Member not found.', 404);
    guard_super_admin_target($member, $claims, 'change the role of');
    guard_org_member_self_target($claims, $member, 'change the role of');
    if (!is_super_admin($claims) && !can_access_member_record($claims, $member)) {
        record_security_event('jurisdiction_violation', 'POST /api/rbac/promotion-requests', 'high', $claims, 'Blocked (403)');
        err('Access denied: member is outside your assigned hierarchy or jurisdiction.', 403);
    }
    if ($actionType === 'remove-additional') {
        $curAdd = array_map(fn($r) => strtolower(trim((string)($r['designation'] ?? ''))), decode_additional_roles($member['additional_roles'] ?? []));
        $curAdd[] = strtolower(trim((string)($member['designation'] ?? '')));
        if (!in_array(strtolower(trim($newDesig)), $curAdd, true)) {
            err('Selected designation is not held by this member.', 422);
        }
    }
    $targetJuri = [
        'state'       => trim((string)($data['state'] ?? ($member['state'] ?? ''))),
        'district'    => trim((string)($data['district'] ?? ($member['district'] ?? ''))),
        'mandal'      => trim((string)($data['mandal'] ?? ($member['mandal'] ?? ''))),
        'village'     => trim((string)($data['village'] ?? ($member['village'] ?? ''))),
        'institution' => trim((string)($data['institution'] ?? ($member['institution'] ?? ''))),
    ];
    if (!is_super_admin($claims)) guard_assignment_jurisdiction($claims, $targetJuri);
    $newLevel = trim((string)($data['new_level'] ?? level_for_designation($newDesig)));
    if ($actionType === 'remove-additional') {
        $newLevel = (string)($member['designation_level'] ?? ($member['level'] ?? ''));
    }
    if (!is_super_admin($claims) && $actionType !== 'remove-additional') {
        $actorRank = DESIG_LEVEL_HIERARCHY[strtolower((string)($claims['designation_level'] ?? ''))] ?? 0;
        $targetRank = DESIG_LEVEL_HIERARCHY[strtolower($newLevel)] ?? 0;
        if ($targetRank >= $actorRank) {
            err('You can only request promotions/designations below your own organizational level.', 403);
        }
    }
    $doc = DB::insert('promotion_requests', [
        'member_id'                => $member['member_id'] ?? $member['_id'],
        'member_internal_id'       => $member['_id'],
        'member_name'              => $member['fullname'] ?? '',
        'action_type'              => $actionType,
        'old_role'                 => $member['level'] ?? $member['role_status'] ?? 'org_member',
        'new_role'                 => role_for_designation($newDesig),
        'old_level'                => $member['designation_level'] ?? ($member['level'] ?? ''),
        'new_level'                => $newLevel,
        'old_designation'          => $member['designation'] ?? 'Primary Member',
        'new_designation'          => $newDesig,
        'state'                    => trim((string)($data['state'] ?? ($member['state'] ?? ''))),
        'district'                 => trim((string)($data['district'] ?? ($member['district'] ?? ''))),
        'mandal'                   => trim((string)($data['mandal'] ?? ($member['mandal'] ?? ''))),
        'village'                  => trim((string)($data['village'] ?? ($member['village'] ?? ''))),
        'institution'              => trim((string)($data['institution'] ?? ($member['institution'] ?? ''))),
        'requested_by'             => $claims['sub'],
        'requested_by_name'        => $claims['name'] ?? '',
        'requested_by_designation' => $claims['designation'] ?? '',
        'requested_by_level'       => $claims['designation_level'] ?? '',
        'note'                     => trim((string)($data['note'] ?? '')),
        'ref_no'                   => $refNo,
        'effective_date'           => $effDate,
        'status'                   => 'pending',
    ]);
    log_approval_audit('promotion_request', $doc['_id'], 'submitted', $claims, trim((string)($data['note'] ?? '')));
    try { notify_roles_inapp(['super_admin'], 'promotion_request', 'Team Change Approval Required', ($claims['name'] ?? 'Organization Member') . ' requested ' . $actionType . ' for ' . ($member['fullname'] ?? 'a member') . ': ' . $newDesig . ' (Ref: ' . $refNo . ').', 'admin?panel=approval-queue'); } catch (Throwable $e) {}
    ok($doc, 'Promotion / designation change request submitted for Super Admin approval.', 201);
}

if ($path === '/promotion-requests' && $method === 'GET') {
    $claims = require_role('super_admin', 'org_member');
    ensure_jurisdiction_tables();
    if (is_super_admin($claims)) {
        $rows = DB::query("SELECT * FROM promotion_requests ORDER BY created_at DESC");
    } else {
        $rows = DB::query("SELECT * FROM promotion_requests WHERE requested_by = ? ORDER BY created_at DESC", [$claims['sub']]);
    }
    ok($rows);
}

if (preg_match('#^/promotion-requests/([^/]+)/approve$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    ensure_jurisdiction_tables();
    $req = DB::findById('promotion_requests', $m[1]);
    if (!$req) err('Promotion request not found.', 404);
    if (($req['status'] ?? '') !== 'pending') err('Request is not pending.');
    if (designation_is_super_admin((string)($req['new_designation'] ?? '')) && !is_founder($claims) && !is_super_admin($claims)) {
        err('Only the Founder or a Super Admin can approve Super Administrator designations.', 403);
    }
    $member = DB::findById('primary_members', $req['member_internal_id'])
           ?: DB::findOne('primary_members', 'member_id', $req['member_id']);
    if (!$member) err('Member record not found.', 404);
    guard_super_admin_target($member, $claims, 'approve a role change for');
    $data = get_request_data();
    $comment = trim((string)($data['comment'] ?? ''));
    $refNo = trim((string)($data['ref_no'] ?? ($req['ref_no'] ?? '')));
    if ($refNo === '') err('Reference number (ref_no) is required.', 422);
    $effDate = trim((string)($data['effective_date'] ?? ($req['effective_date'] ?? '')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $effDate)) $effDate = gmdate('Y-m-d');
    $now = gmdate('Y-m-d\TH:i:s\Z');

    $reqAction = strtolower(trim((string)($req['action_type'] ?? 'promote')));
    $curPrimaryBefore = trim((string)($member['designation'] ?? ''));
    $hadApprovedBefore = (strtolower((string)($member['designation_status'] ?? '')) === 'approved' || intval($member['privilege_active'] ?? 0) === 1)
        && $curPrimaryBefore !== '' && strcasecmp($curPrimaryBefore, 'Primary Member') !== 0;
    $isFirstAppointment = in_array($reqAction, ['promote', 'designation_change'], true) && !$hadApprovedBefore;
    if ($reqAction === 'remove-additional') {
        $additionalRoles = decode_additional_roles($member['additional_roles'] ?? []);
        $reqDesig = trim((string)($req['new_designation'] ?? ''));
        // Match one additional charge only; never remove every same-titled entry.
        $candidates = [];
        foreach ($additionalRoles as $i => $r) {
            if (strcasecmp(trim((string)($r['designation'] ?? '')), $reqDesig) === 0) $candidates[] = $i;
        }
        $removeIndex = -1;
        if ($candidates) {
            $matchJuri = [];
            foreach (['state','district','mandal','village','institution'] as $jf) {
                if (isset($req[$jf]) && trim((string)$req[$jf]) !== '') $matchJuri[$jf] = trim((string)$req[$jf]);
            }
            if ($matchJuri) {
                foreach ($candidates as $i) {
                    $r = $additionalRoles[$i]; $juriOk = true;
                    foreach ($matchJuri as $jf => $val) {
                        if (isset($r[$jf]) && trim((string)$r[$jf]) !== '' && strcasecmp(trim((string)$r[$jf]), $val) !== 0) { $juriOk = false; break; }
                    }
                    if ($juriOk) { $removeIndex = $i; break; }
                }
            }
            if ($removeIndex < 0) $removeIndex = $candidates[0];
        }
        $newRoles = $additionalRoles;
        $removedFromAdditional = false;
        if ($removeIndex >= 0) {
            array_splice($newRoles, $removeIndex, 1);
            $removedFromAdditional = true;
        }
        $primaryDesig = trim((string)($member['designation'] ?? ''));
        $isPrimaryReq = !$removedFromAdditional && $primaryDesig !== '' && strcasecmp($primaryDesig, $reqDesig) === 0;
        if (!$removedFromAdditional && !$isPrimaryReq) err("Designation not found in this member's designations", 400);
        $remUpd = ['additional_roles' => $newRoles, 'role_status' => count($newRoles) ? 'additional_responsibility' : 'active'];
        if ($isPrimaryReq) {
            if (count($newRoles) > 0) {
                $prom = $newRoles[0];
                $newRoles = array_slice($newRoles, 1);
                $remUpd['additional_roles'] = $newRoles;
                $remUpd['role_status'] = count($newRoles) ? 'additional_responsibility' : 'active';
                $remUpd['designation'] = (string)($prom['designation'] ?? '');
                $pl = strtolower(trim((string)($prom['level'] ?? '')));
                if ($pl === '') $pl = strtolower(trim((string)level_for_designation((string)$remUpd['designation'])));
                $remUpd['designation_level'] = $pl;
                $remUpd['level'] = $pl;
                $remUpd['designation_status'] = 'approved';
                $remUpd['privilege_active'] = 1;
                foreach (['state','district','mandal','village','institution'] as $jf) {
                    if (isset($prom[$jf]) && trim((string)$prom[$jf]) !== '') $remUpd[$jf] = trim((string)$prom[$jf]);
                }
            } else {
                $remUpd['designation'] = '';
                $remUpd['designation_level'] = '';
                $remUpd['level'] = '';
                $remUpd['privilege_active'] = 0;
                $remUpd['designation_status'] = 'none';
            }
        }
        DB::updateOne('primary_members', $member['_id'], $remUpd);
        $member = array_merge($member, $remUpd);
        rbac_sync_user_privileges($member);
    } elseif ($reqAction === 'additional') {
        $addRoles = decode_additional_roles($member['additional_roles'] ?? []);
        $addRoles[] = [
            'designation' => $req['new_designation'],
            'level'       => $req['new_level'],
            'state'       => $req['state'] ?: ($member['state'] ?? ''),
            'district'    => $req['district'] ?: ($member['district'] ?? ''),
            'mandal'      => $req['mandal'] ?: ($member['mandal'] ?? ''),
            'village'     => $req['village'] ?: ($member['village'] ?? ''),
            'institution' => $req['institution'] ?: ($member['institution'] ?? ''),
            'assigned_at' => $now,
            'assigned_by' => $claims['sub'],
        ];
        DB::updateOne('primary_members', $member['_id'], [
            'additional_roles'  => $addRoles,
            'role_status'       => 'additional_responsibility',
            'designation_status'=> 'approved',
            'privilege_active'  => 1,
        ]);
        $member = array_merge($member, ['additional_roles' => $addRoles, 'designation_status' => 'approved', 'privilege_active' => 1]);
        rbac_sync_user_privileges($member);
    } else {
        $reqDesigTrim = trim((string)($req['new_designation'] ?? ''));
        $cleanAddRoles = array_values(array_filter(decode_additional_roles($member['additional_roles'] ?? []), function ($r) use ($curPrimaryBefore, $reqDesigTrim) {
            $d = trim((string)($r['designation'] ?? ''));
            if ($d === '') return false;
            if ($curPrimaryBefore !== '' && strcasecmp($d, $curPrimaryBefore) === 0) return false;
            if ($reqDesigTrim !== '' && strcasecmp($d, $reqDesigTrim) === 0) return false;
            return true;
        }));
        DB::updateOne('primary_members', $member['_id'], [
            'designation'       => $req['new_designation'],
            'designation_level' => $req['new_level'],
            'level'             => $req['new_level'],
            'state'             => $req['state'] ?: ($member['state'] ?? ''),
            'district'          => $req['district'] ?: ($member['district'] ?? ''),
            'mandal'            => $req['mandal'] ?: ($member['mandal'] ?? ''),
            'village'           => $req['village'] ?: ($member['village'] ?? ''),
            'institution'       => $req['institution'] ?: ($member['institution'] ?? ''),
            'additional_roles'  => $cleanAddRoles,
            'role_status'       => $reqAction === 'demote' ? 'demoted' : ($isFirstAppointment ? 'active' : 'promoted'),
            'renewal_status'    => $isFirstAppointment ? 'active' : ($member['renewal_status'] ?? 'active'),
            'designation_status'=> 'approved',
            'privilege_active'  => 1,
            'last_promoted_at'  => $now,
            'last_promoted_by'  => $claims['sub'],
        ]);
        $member = array_merge($member, [
            'designation' => $req['new_designation'], 'designation_level' => $req['new_level'], 'level' => $req['new_level'],
            'state' => $req['state'] ?: ($member['state'] ?? ''), 'district' => $req['district'] ?: ($member['district'] ?? ''),
            'mandal' => $req['mandal'] ?: ($member['mandal'] ?? ''), 'village' => $req['village'] ?: ($member['village'] ?? ''),
            'institution' => $req['institution'] ?: ($member['institution'] ?? ''), 'additional_roles' => $cleanAddRoles,
            'designation_status' => 'approved', 'privilege_active' => 1,
        ]);
        rbac_sync_user_privileges($member);
    }
    if ($reqAction !== 'remove-additional') {
        rbac_sync_user_privileges($member);
    }
    $jurLabel = history_jurisdiction_label([
        'state' => $req['state'] ?: ($member['state'] ?? ''),
        'district' => $req['district'] ?: ($member['district'] ?? ''),
        'mandal' => $req['mandal'] ?: ($member['mandal'] ?? ''),
        'village' => $req['village'] ?: ($member['village'] ?? ''),
        'institution' => $req['institution'] ?: ($member['institution'] ?? ''),
    ]);
    $reqActionLabel = $reqAction === 'demote' ? 'Demoted to'
        : ($reqAction === 'additional' ? 'Additional designation assigned:'
        : ($reqAction === 'remove-additional' ? 'Removed additional designation:'
        : ($reqAction === 'transfer' ? 'Transferred as'
        : ($reqAction === 'designation_change' ? ($isFirstAppointment ? 'Appointed as' : 'Designation changed to')
        : ($isFirstAppointment ? 'Appointed as' : 'Promoted as')))));
    $histAction = ($isFirstAppointment || ($reqAction === 'designation_change' && !$hadApprovedBefore)) ? 'designation_approved' : (string)($req['action_type'] ?: 'promoted');
    $pHistDesc = $reqActionLabel . ' ' . $req['new_designation'] . ($jurLabel !== '' ? ', ' . $jurLabel : '') . '. Ref No.: ' . $refNo . ' dated ' . $effDate . '.' . (!empty($req['note']) ? ' Note: ' . $req['note'] : '') . ($comment ? ' Approval note: ' . $comment : '');
    DB::insert('promotion_history', [
        'member_id'        => $req['member_id'],
        'member_name'      => $req['member_name'],
        'action'           => $histAction,
        'old_role'         => $req['old_role'],
        'new_role'         => $req['new_role'],
        'old_level'        => $req['old_level'],
        'new_level'        => $req['new_level'],
        'old_designation'  => $isFirstAppointment ? '' : $req['old_designation'],
        'new_designation'  => $req['new_designation'],
        'promoted_by'      => $claims['sub'],
        'promoted_by_name' => $claims['name'] ?? '',
        'note'             => trim(($req['note'] ?? '') . ($comment ? " | Approval note: $comment" : '')),
        'ref_no'           => $refNo,
        'jurisdiction'     => $jurLabel,
        'effective_date'   => $effDate,
    ]);
    log_member_history($req['member_id'], 'primary', $histAction, $isFirstAppointment ? '' : ($req['old_designation'] ?? ''), $req['new_designation'] ?? '', $pHistDesc, $claims, $refNo, $effDate, $jurLabel);
    DB::updateOne('promotion_requests', $req['_id'], [
        'status'           => 'approved',
        'reviewed_by'      => $claims['sub'],
        'reviewed_by_name' => $claims['name'] ?? '',
        'reviewed_at'      => $now,
        'review_comment'   => $comment,
    ]);
    log_approval_audit('promotion_request', $req['_id'], 'approved', $claims, $comment);
    ok(null, 'Promotion request approved and applied.');
}

if (preg_match('#^/promotion-requests/([^/]+)/reject$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    ensure_jurisdiction_tables();
    $req = DB::findById('promotion_requests', $m[1]);
    if (!$req) err('Promotion request not found.', 404);
    $data = get_request_data();
    $reason = trim((string)($data['reason'] ?? ''));
    if ($reason === '') err('Rejection reason is required.', 422);
    DB::updateOne('promotion_requests', $req['_id'], [
        'status'           => 'rejected',
        'reviewed_by'      => $claims['sub'],
        'reviewed_by_name' => $claims['name'] ?? '',
        'reviewed_at'      => gmdate('Y-m-d\TH:i:s\Z'),
        'review_comment'   => $reason,
    ]);
    log_approval_audit('promotion_request', $req['_id'], 'rejected', $claims, $reason);
    ok(null, 'Promotion request rejected.');
}

if (preg_match('#^/promotion-requests/([^/]+)/request-changes$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    ensure_jurisdiction_tables();
    $req = DB::findById('promotion_requests', $m[1]);
    if (!$req) err('Promotion request not found.', 404);
    $data = get_request_data();
    $note = trim((string)($data['note'] ?? $data['reason'] ?? ''));
    if ($note === '') err('Modification note is required.', 422);
    DB::updateOne('promotion_requests', $req['_id'], [
        'status'           => 'changes_requested',
        'reviewed_by'      => $claims['sub'],
        'reviewed_by_name' => $claims['name'] ?? '',
        'reviewed_at'      => gmdate('Y-m-d\TH:i:s\Z'),
        'review_comment'   => $note,
    ]);
    log_approval_audit('promotion_request', $req['_id'], 'changes_requested', $claims, $note);
    ok(null, 'Modifications requested for promotion request.');
}

// ── GET PENDING APPROVALS ───────────────────────────────────
if ($path === '/pending-approvals' && $method === 'GET') {
    $claims = require_permission('members.approve_designation');
    $approvals = DB::loadCollection('designation_approvals');
    $pending = array_values(array_filter($approvals, fn($a) => ($a['status'] ?? '') === 'pending'));
    ok($pending, count($pending) . ' pending approvals');
}

// ── APPROVE A DESIGNATION REQUEST ───────────────────────────
if (preg_match('#^/approve-designation/([^/]+)$#', $path, $matches) && $method === 'POST') {
    $claims = require_permission('members.approve_designation');
    if (!is_designation_admin($claims)) {
        err('Only National President, Vice-President, General Secretary, or Joint Secretary can approve', 403);
    }
    $approvalId = $matches[1];
    $data = get_request_data();
    $approvals = DB::loadCollection('designation_approvals');
    $found = false;
    foreach ($approvals as &$a) {
        if (($a['_id'] ?? '') === $approvalId && ($a['status'] ?? '') === 'pending') {
            if (designation_is_super_admin((string)($a['designation'] ?? '')) && !is_founder($claims) && !is_super_admin($claims)) {
                err('Only the Founder or a Super Admin can approve Super Administrator designations.', 403);
            }
            $member = DB::findOne('primary_members', '_id', $a['member_internal_id'] ?? '')
                   ?: DB::findOne('primary_members', 'member_id', $a['member_id'] ?? '');
            if ($member) guard_super_admin_target($member, $claims, 'approve a designation for');
            $a['status'] = 'approved';
            $a['approved_by'] = $claims['sub'];
            $a['approved_by_name'] = $claims['name'] ?? '';
            $a['approved_at'] = gmdate('Y-m-d\TH:i:s\Z');
            $found = true;
            // Apply the designation
            if ($member) {
                $curPrimary = trim((string)($member['designation'] ?? ''));
                $aDesigTrim = trim((string)($a['designation'] ?? ''));
                $hadApprovedDesig = (strtolower((string)($member['designation_status'] ?? '')) === 'approved' || intval($member['privilege_active'] ?? 0) === 1)
                    && $curPrimary !== '' && strcasecmp($curPrimary, 'Primary Member') !== 0;
                $isFirstDesignation = !$hadApprovedDesig || $curPrimary === '' || strcasecmp($curPrimary, 'Primary Member') === 0;
                $desigLvl = strtolower(trim((string)($a['level'] ?? $member['designation_level'] ?? $member['level'] ?? 'national')));
                if ($desigLvl === '') $desigLvl = strtolower((string)level_for_designation($aDesigTrim));
                $nowIso = gmdate('Y-m-d\TH:i:s\Z');
                $aJur = [];
                foreach (['state', 'district', 'mandal', 'village', 'institution'] as $jf) {
                    if (isset($a[$jf]) && trim((string)$a[$jf]) !== '') $aJur[$jf] = trim((string)$a[$jf]);
                }
                $refNo = trim((string)($data['ref_no'] ?? ($a['ref_no'] ?? '')));
                if ($refNo === '') err('Reference number (ref_no) is required.', 422);
                $effDate = trim((string)($data['effective_date'] ?? ($a['effective_date'] ?? '')));
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $effDate)) $effDate = gmdate('Y-m-d');
                $a['ref_no'] = $refNo;
                $a['effective_date'] = $effDate;
                $juriLabel = history_jurisdiction_label(array_merge($member, $aJur));
                if ($isFirstDesignation) {
                    // First appointment: this designation is the primary designation, never an additional charge.
                    $cleanAdd = array_values(array_filter(decode_additional_roles($member['additional_roles'] ?? []), function ($r) use ($aDesigTrim) {
                        return strcasecmp(trim((string)($r['designation'] ?? '')), $aDesigTrim) !== 0;
                    }));
                    DB::updateOne('primary_members', $member['_id'], array_merge([
                        'designation'                  => $a['designation'],
                        'designation_level'            => $desigLvl,
                        'level'                        => $desigLvl,
                        'designation_status'           => 'approved',
                        'privilege_active'             => 1,
                        'role_status'                  => 'active',
                        'renewal_status'               => 'active',
                        'additional_roles'             => $cleanAdd,
                        'designation_approved_by'      => $claims['sub'],
                        'designation_approved_by_name' => $claims['name'] ?? '',
                        'designation_approved_at'      => $nowIso,
                    ], $aJur));
                } else {
                    $additionalRoles = array_values(array_filter(decode_additional_roles($member['additional_roles'] ?? []), function ($r) use ($curPrimary, $aDesigTrim) {
                        $d = trim((string)($r['designation'] ?? ''));
                        return $d !== '' && strcasecmp($d, $aDesigTrim) !== 0 && strcasecmp($d, $curPrimary) !== 0;
                    }));
                    $additionalRoles[] = array_merge([
                        'designation' => $a['designation'],
                        'level'       => $desigLvl,
                        'assigned_at' => $nowIso,
                        'assigned_by' => $claims['sub'],
                        'approval_id' => $approvalId,
                    ], $aJur);
                    DB::updateOne('primary_members', $member['_id'], [
                        'additional_roles'        => $additionalRoles,
                        'role_status'             => 'additional_responsibility',
                        'designation_status'      => 'approved',
                        'privilege_active'        => 1,
                    ]);
                }
                // Sync linked user account role and designation metadata
                $u = !empty($member['user_id']) ? DB::findById('users', $member['user_id']) : null;
                if (!$u && !empty($member['email'])) $u = DB::findOne('users', 'email', $member['email']);
                if ($u) {
                    $newRole = designation_is_super_admin($a['designation']) ? 'super_admin' : (($u['role'] ?? '') === 'super_admin' ? 'super_admin' : 'org_member');
                    DB::updateOne('users', $u['_id'], ['role' => $newRole]);
                }
                // Live sync: highest designation level / jurisdiction across all designations
                $freshMember = DB::findById('primary_members', $member['_id']) ?: array_merge($member, $isFirstDesignation ? array_merge(['designation' => $a['designation'], 'designation_level' => $desigLvl], $aJur) : ['additional_roles' => $additionalRoles ?? decode_additional_roles($member['additional_roles'] ?? [])]);
                rbac_sync_user_privileges($freshMember);
                // History (Part 10: include actual designation, previous designation & actor details!)
                $detailedNote = ($isFirstDesignation || !$curPrimary)
                    ? "Designation assigned: {$a['designation']} — approved by " . ($claims['name'] ?? 'Super Admin') . " on " . gmdate('Y-m-d H:i') . " UTC."
                    : "Designation changed/added from $curPrimary to {$a['designation']} — approved by " . ($claims['name'] ?? 'Super Admin') . " on " . gmdate('Y-m-d H:i') . " UTC.";
                $historyEntry = [
                    '_id' => DB::makeId(), 'member_id' => $a['member_id'],
                    'member_name' => $a['member_name'],
                    'action' => $isFirstDesignation ? 'designation_approved' : 'additional_responsibility',
                    'old_designation' => $isFirstDesignation ? '' : $curPrimary,
                    'new_designation' => $aDesigTrim,
                    'old_role' => $member['designation_level'] ?? $member['level'] ?? '',
                    'new_role' => $desigLvl,
                    'old_level' => $member['designation_level'] ?? $member['level'] ?? '',
                    'new_level' => $desigLvl,
                    'promoted_by' => $claims['sub'], 'promoted_by_name' => $claims['name'] ?? '',
                    'note' => $detailedNote,
                    'ref_no' => $refNo, 'jurisdiction' => $juriLabel,
                    'effective_date' => $effDate, 'created_at' => $nowIso,
                ];
                // Send secure one-time activation email if credentials not sent yet
                if ($u && intval($u['credentials_sent'] ?? 0) === 0) {
                    require_once __DIR__ . '/../email_service.php';
                    send_account_activation_email($u['_id'], $u['email'], $member['fullname'], $member['member_id'], 'Primary', (string)$a['designation']);
                }
                // Remove the earlier pending request line so Consolidated History shows only the approved appointment.
                try {
                    DB::execute("DELETE FROM member_history WHERE member_id = ? AND action = 'designation_assigned_pending' AND LOWER(TRIM(new_value)) = ?", [(string)$a['member_id'], strtolower($aDesigTrim)]);
                } catch (Throwable $e) {}
                $history = DB::loadCollection('promotion_history');
                array_unshift($history, $historyEntry);
                DB::saveCollection('promotion_history', $history);
                $histDesc = ($isFirstDesignation ? 'Appointed as ' : 'Additional designation approved: ') . $a['designation'] . ($juriLabel !== '' ? ', ' . $juriLabel : '') . '. Ref No.: ' . $refNo . ' dated ' . $effDate . '.';
                log_member_history($a['member_id'], 'primary', $isFirstDesignation ? 'designation_approved' : 'additional_responsibility', $curPrimary, $a['designation'], $histDesc, $claims, $refNo, $effDate, $juriLabel);
            }
            break;
        }
    }
    unset($a);
    if (!$found) err('Approval not found or already processed', 404);
    DB::saveCollection('designation_approvals', $approvals);
    ok(null, 'Designation approved and applied successfully');
}

// ── REJECT A DESIGNATION REQUEST ────────────────────────────
if (preg_match('#^/reject-designation/([^/]+)$#', $path, $matches) && $method === 'POST') {
    $claims = require_permission('members.approve_designation');
    if (!is_designation_admin($claims)) {
        err('Only National President, Vice-President, General Secretary, or Joint Secretary can reject', 403);
    }
    $approvalId = $matches[1];
    $data = get_request_data();
    $approvals = DB::loadCollection('designation_approvals');
    $found = false;
    foreach ($approvals as &$a) {
        if (($a['_id'] ?? '') === $approvalId && ($a['status'] ?? '') === 'pending') {
            $a['status'] = 'rejected';
            $a['rejected_by'] = $claims['sub'];
            $a['rejected_by_name'] = $claims['name'] ?? '';
            $a['rejected_at'] = gmdate('Y-m-d\TH:i:s\Z');
            $a['rejection_reason'] = $data['reason'] ?? '';
            $member = DB::findOne('primary_members', '_id', $a['member_internal_id'] ?? '')
                   ?: DB::findOne('primary_members', 'member_id', $a['member_id'] ?? '');
            if ($member) {
                $curP = trim((string)($member['designation'] ?? ''));
                $aDesig = trim((string)($a['designation'] ?? ''));
                $wasApproved = (strtolower((string)($member['designation_status'] ?? '')) === 'approved' || intval($member['privilege_active'] ?? 0) === 1);
                if (!$wasApproved && ($curP === '' || strcasecmp($curP, $aDesig) === 0)) {
                    DB::updateOne('primary_members', $member['_id'], [
                        'designation'                  => '',
                        'designation_level'            => '',
                        'level'                        => '',
                        'designation_status'           => 'rejected',
                        'designation_rejection_reason' => $a['rejection_reason'],
                        'privilege_active'             => 0,
                    ]);
                }
            }
            // A rejected request must not stay in Consolidated History; only approved actions are shown.
            try {
                DB::execute("DELETE FROM member_history WHERE member_id = ? AND action = 'designation_assigned_pending' AND LOWER(TRIM(new_value)) = ?", [(string)($a['member_id'] ?? ''), strtolower(trim((string)($a['designation'] ?? '')))]);
            } catch (Throwable $e) {}
            $found = true;
            break;
        }
    }
    unset($a);
    if (!$found) err('Approval not found or already processed', 404);
    DB::saveCollection('designation_approvals', $approvals);
    ok(null, 'Designation request rejected');
}

// ── GET /rbac/designations-catalog — Active catalog (excludes deleted designations) ──
if ($path === '/designations-catalog' && $method === 'GET') {
    $claims = require_auth();
    ok(get_all_designations());
}

// ── POST /rbac/designations — Add (or re-enable) a designation in catalog ──────────
if ($path === '/designations' && $method === 'POST') {
    $claims = require_super_admin();
    ensure_designation_tables();
    $data = get_request_data();
    $level = strtolower(trim($data['level'] ?? ''));
    $title = trim($data['title'] ?? '');
    if (!$level || !$title) err('Level and title are required.');
    if (is_founder_designation($title)) err('FOUNDER is a permanent protected designation.');

    // If previously deleted, remove from designation_deleted to restore it
    DB::execute("DELETE FROM designation_deleted WHERE LOWER(level) = ? AND LOWER(title) = ?", [$level, strtolower($title)]);

    $static = DESIGNATION_CATALOGUE[$level] ?? [];
    if (in_array($title, $static, true)) {
        audit_log('restore_designation', 'designations', $level, "Restored static designation: $title", $claims);
        ok(null, "Designation \"$title\" restored to $level level catalog.");
    }
    // Check not already in DB
    $existing = DB::findAll('designation_catalog');
    foreach ($existing as $row) {
        if (strtolower($row['level'] ?? '') === $level && strtolower(trim($row['title'] ?? '')) === strtolower($title)) {
            err('Designation already exists.');
        }
    }
    DB::insert('designation_catalog', ['level' => $level, 'title' => $title, 'created_by' => $claims['sub']]);
    audit_log('add_designation', 'designations', $level, "Added: $title", $claims);
    ok(null, "Designation \"$title\" added to $level level catalog.");
}

// ── DELETE /rbac/designations — Remove static OR custom designation (protects FOUNDER) ──
if ($path === '/designations' && $method === 'DELETE') {
    $claims = require_super_admin();
    ensure_designation_tables();
    $data = get_request_data();
    $level = strtolower(trim($data['level'] ?? ''));
    $title = trim($data['title'] ?? '');
    if (!$level || !$title) err('Level and title are required.');

    // HARD BLOCK: FOUNDER designation can NEVER be deleted even by Super Admins
    if (is_founder_designation($title)) {
        record_security_event('protected_designation_tamper', 'DELETE /api/rbac/designations (FOUNDER)', 'critical', $claims, 'Blocked (403)');
        audit_log('founder_designation_delete_blocked', 'designations', $level, 'Blocked attempt to delete FOUNDER designation', $claims);
        err('The FOUNDER designation is permanently protected and can never be deleted or deactivated.', 403);
    }

    // Remove from custom DB catalog if present
    $rows = DB::findAll('designation_catalog');
    foreach ($rows as $row) {
        if (strtolower($row['level'] ?? '') === $level && strtolower(trim($row['title'] ?? '')) === strtolower($title)) {
            DB::deleteOne('designation_catalog', $row['_id']);
        }
    }
    // Mark as deleted in designation_deleted so it NEVER appears in active catalog or dropdowns
    // while historical member/appointment records remain completely untouched!
    DB::execute(
        "INSERT IGNORE INTO designation_deleted (_id, level, title, deleted_by) VALUES (?, ?, ?, ?)",
        [DB::makeId(), $level, $title, $claims['sub']]
    );
    audit_log('delete_designation', 'designations', $level, "Deleted from active catalog (history preserved): $title", $claims);
    ok(null, "Designation \"$title\" removed from active catalog. Historical records are preserved.");
}

// ── TRANSFER FOUNDER (Exclusive to current Founder!) ─────────────────────────
if ($path === '/transfer-founder' && $method === 'POST') {
    $claims = require_founder('POST /api/rbac/transfer-founder');
    $data = get_request_data();
    $targetUserId = trim((string)($data['target_user_id'] ?? ''));
    if ($targetUserId === '') err('target_user_id is required.');
    $target = DB::findById('users', $targetUserId);
    if (!$target) err('Target user not found.', 404);
    if (($target['status'] ?? '') !== 'active') err('Target user must be active.');
    if ($target['_id'] === $claims['sub']) err('You are already the Founder.');

    DB::updateOne('users', $target['_id'], ['is_founder' => 1, 'role' => 'super_admin', 'security_access' => 1]);
    DB::updateOne('users', $claims['sub'], ['is_founder' => 0, 'session_version' => intval(DB::findById('users', $claims['sub'])['session_version'] ?? 1) + 1]);
    audit_log('founder_transferred', 'users', $target['_id'], 'Founder authority transferred to ' . ($target['email'] ?? ''), $claims);
    record_security_event('founder_transferred', 'POST /api/rbac/transfer-founder', 'critical', array_merge($claims, [
        'details' => 'Transferred Founder designation to ' . ($target['email'] ?? ''),
    ]), 'Completed');
    ok(['new_founder_email' => $target['email']], 'Founder authority transferred successfully.');
}

// ── DELETE TEAM MEMBER (Super Admin / Founder — revokes all privileges & hides from Our Team) ──
if (preg_match('#^/team-member/([^/]+)$#', $path, $mDelTm) && $method === 'DELETE') {
    $claims = require_super_admin();
    $id = $mDelTm[1];
    $member = DB::findById('primary_members', $id)
           ?? DB::findOne('primary_members', 'member_id', strtoupper($id));
    $linkedUser = null;
    if ($member) {
        $linkedUser = !empty($member['user_id']) ? DB::findById('users', $member['user_id']) : null;
        if (!$linkedUser && !empty($member['email'])) $linkedUser = DB::findOne('users', 'email', strtolower($member['email']));
    } elseif (strpos($id, 'usr_') === 0) {
        $linkedUser = DB::findById('users', substr($id, 4));
    } else {
        $linkedUser = DB::findById('users', $id);
    }
    if (!$member && !$linkedUser) err('Team member not found.', 404);

    if (is_founder_user($linkedUser)) {
        record_security_event('founder_account_tamper', 'DELETE /api/rbac/team-member/' . $id, 'critical', $claims, 'Blocked (403)');
        err('The Founder account cannot be deleted or stripped of privileges.', 403);
    }
    if ($linkedUser && ($linkedUser['role'] ?? '') === 'super_admin' && !is_founder($claims)) {
        record_security_event('super_admin_assignment_denied', 'DELETE /api/rbac/team-member/' . $id, 'critical', $claims, 'Blocked (403)');
        err('Only the Founder can delete a Super Administrator.', 403);
    }

    if ($linkedUser) {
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
    if ($member) {
        DB::updateOne('primary_members', $member['_id'], [
            'role_status'          => 'deleted',
            'renewal_status'       => 'deleted',
            'designation_status'   => 'deleted',
            'app_status'           => 'deleted',
            'privilege_active'     => 0,
            'designation'          => '',
            'designation_level'    => '',
            'level'                => '',
            'additional_roles'     => [],
        ]);
    }
    $label = $member['fullname'] ?? ($linkedUser['name'] ?? $id);
    audit_log('team_member_deleted', 'primary_members', $member['_id'] ?? ($linkedUser['_id'] ?? $id), "Deleted from Our Team & revoked privileges: $label", $claims);
    ok(null, 'Team member deleted, all privileges revoked, and removed from public Our Team display.');
}

err('Endpoint not found', 404);
