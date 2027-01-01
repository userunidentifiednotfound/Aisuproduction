<?php
// =========================================================================
//  routes/founder_leadership.php — Exclusive Founder Authority Module
//  Separates permanent Founder identity (Level 1) from changeable
//  National Leadership designations carrying super_admin privileges:
//    - Level 2: National President (single holder)
//    - Level 3: National Vice-President (multiple allowed)
//    - Level 4: National General Secretary (single holder)
//  ALL endpoints strictly require authenticated Founder (is_founder = 1).
// =========================================================================

if (!function_exists('ensure_national_leadership_table')) {
    function ensure_national_leadership_table(): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            DB::execute("CREATE TABLE IF NOT EXISTS national_leadership_appointments (
                _id                VARCHAR(64)  PRIMARY KEY,
                position           VARCHAR(128) NOT NULL,
                hierarchy_level    INT          NOT NULL DEFAULT 2,
                user_id            VARCHAR(64)  NOT NULL,
                member_internal_id VARCHAR(64)  DEFAULT '',
                member_id          VARCHAR(64)  DEFAULT '',
                member_name        VARCHAR(255) NOT NULL DEFAULT '',
                member_email       VARCHAR(255) DEFAULT '',
                status             VARCHAR(32)  NOT NULL DEFAULT 'active',
                appointed_by       VARCHAR(64)  DEFAULT '',
                appointed_by_name  VARCHAR(255) DEFAULT '',
                appointed_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                revoked_by         VARCHAR(64)  DEFAULT '',
                revoked_by_name    VARCHAR(255) DEFAULT '',
                revoked_at         DATETIME     DEFAULT NULL,
                reason             TEXT         DEFAULT NULL,
                created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_nl_pos_status (position, status),
                KEY idx_nl_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // Idempotently seed any existing active super_admin leadership holders into the tracking table
            $existingActive = DB::query("SELECT user_id, position FROM national_leadership_appointments WHERE status = 'active'");
            $seen = [];
            foreach ($existingActive as $ea) $seen[$ea['user_id'] . '|' . $ea['position']] = true;
            $levelMap = [
                'National President'         => 2,
                'National Vice-President'    => 3,
                'National General Secretary' => 4,
            ];
            foreach (DB::query("SELECT * FROM users WHERE role = 'super_admin' AND status = 'active'") as $su) {
                $desig = trim((string)($su['designation'] ?? ''));
                if (!isset($levelMap[$desig])) continue;
                $k = $su['_id'] . '|' . $desig;
                if (isset($seen[$k])) continue;
                $pm = DB::queryFirst("SELECT _id, member_id FROM primary_members WHERE user_id = ? OR LOWER(email) = LOWER(?) LIMIT 1", [$su['_id'], $su['email'] ?? '']);
                DB::insert('national_leadership_appointments', [
                    'position'           => $desig,
                    'hierarchy_level'    => $levelMap[$desig],
                    'user_id'            => $su['_id'],
                    'member_internal_id' => $pm['_id'] ?? '',
                    'member_id'          => $su['member_id'] ?: ($pm['member_id'] ?? ''),
                    'member_name'        => $su['name'] ?? '',
                    'member_email'       => $su['email'] ?? '',
                    'status'             => 'active',
                    'appointed_by'       => $su['_id'],
                    'appointed_by_name'  => 'Founder (Initial Record)',
                    'appointed_at'       => gmdate('Y-m-d H:i:s'),
                    'reason'             => 'Existing officeholder registered separately from permanent Founder identity.',
                ]);
            }
        } catch (Throwable $e) {
            error_log('ensure_national_leadership_table error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('nl_position_meta')) {
    function nl_position_meta(): array {
        return [
            'National President'         => ['level' => 2, 'single' => true],
            'National Vice-President'    => ['level' => 3, 'single' => false],
            'National General Secretary' => ['level' => 4, 'single' => true],
        ];
    }
}

ensure_national_leadership_table();
$claims = require_founder($method . ' /api/rbac' . $path);
$meta = nl_position_meta();

// ── GET /api/rbac/national-leadership ─────────────────────────
if ($path === '/national-leadership' && $method === 'GET') {
    $founderRow = DB::queryFirst("SELECT _id, name, email, member_id, designation, designation_level, role, status, created_at FROM users WHERE is_founder = 1 LIMIT 1");
    $allAppts = DB::query("SELECT * FROM national_leadership_appointments ORDER BY appointed_at DESC, created_at DESC LIMIT 200");
    $current = [];
    $previous = [];
    foreach ($allAppts as $a) {
        if ($a['status'] === 'active') $current[] = $a;
        else $previous[] = $a;
    }
    $eligible = DB::query(
        "SELECT pm._id AS member_internal_id, pm.member_id, pm.fullname, pm.email, pm.state, pm.district, pm.designation, pm.user_id, u._id AS linked_user_id, u.role AS user_role, u.is_founder
         FROM primary_members pm
         LEFT JOIN users u ON (u._id = pm.user_id OR LOWER(u.email) = LOWER(pm.email))
         WHERE pm.app_status = 'approved' AND COALESCE(pm.renewal_status, 'active') NOT IN ('terminated','resigned','dismissed','closed')
         ORDER BY pm.fullname ASC LIMIT 500"
    );
    ok([
        'founder'          => $founderRow,
        'hierarchy_levels' => [
            ['level' => 1, 'title' => 'Founder', 'permanent' => true, 'notes' => 'Permanent supreme authority. Independent of National President designation.'],
            ['level' => 2, 'title' => 'National President', 'permanent' => false, 'single' => true, 'notes' => 'Changeable Super Admin designation appointed exclusively by Founder.'],
            ['level' => 3, 'title' => 'National Vice-President', 'permanent' => false, 'single' => false, 'notes' => 'Changeable Super Admin designation appointed exclusively by Founder.'],
            ['level' => 4, 'title' => 'National General Secretary', 'permanent' => false, 'single' => true, 'notes' => 'Changeable Super Admin designation appointed exclusively by Founder.'],
        ],
        'current'          => $current,
        'previous'         => $previous,
        'eligible_members' => $eligible,
        'history'          => $allAppts,
    ]);
}

// ── POST /api/rbac/national-leadership/assign ─────────────────
if ($path === '/national-leadership/assign' && $method === 'POST') {
    $data = get_request_data();
    $position = trim((string)($data['designation'] ?? $data['position'] ?? ''));
    $memberInternalId = trim((string)($data['member_internal_id'] ?? $data['id'] ?? ''));
    $targetUserId = trim((string)($data['user_id'] ?? ''));
    $replaceUserId = trim((string)($data['replace_user_id'] ?? ''));
    $reason = trim((string)($data['reason'] ?? 'Appointed by Founder'));
    $confirmed = !empty($data['confirm']);

    if (!$confirmed) err('Explicit confirmation is required for National Leadership appointments.', 422);
    if (is_founder_designation($position)) {
        err('The permanent Founder identity cannot be assigned via National Leadership appointments.', 403);
    }
    if (!isset($meta[$position])) {
        err('Only National President, National Vice-President, or National General Secretary can be assigned here.', 422);
    }

    $pm = null; $targetUser = null;
    if ($memberInternalId !== '') {
        $pm = DB::findById('primary_members', $memberInternalId) ?: DB::findOne('primary_members', 'member_id', strtoupper($memberInternalId));
    }
    if ($targetUserId !== '') {
        $targetUser = DB::findById('users', $targetUserId);
    }
    if ($pm && !$targetUser) {
        $targetUser = (!empty($pm['user_id']) ? DB::findById('users', $pm['user_id']) : null)
            ?: (!empty($pm['email']) ? DB::findOne('users', 'email', strtolower($pm['email'])) : null);
    }
    if ($targetUser && !$pm) {
        $pm = DB::queryFirst("SELECT * FROM primary_members WHERE user_id = ? OR LOWER(email) = LOWER(?) LIMIT 1", [$targetUser['_id'], $targetUser['email'] ?? '']);
    }
    if (!$targetUser) {
        err('Eligible member must have an active user login account before receiving Super Admin leadership privileges.', 422);
    }
    if ($pm && ($pm['app_status'] ?? '') !== 'approved') {
        err('Primary membership application must be approved before appointing to national leadership.', 422);
    }
    if ($pm && in_array(strtolower((string)($pm['renewal_status'] ?? 'active')), ['terminated','resigned','dismissed','closed'], true)) {
        err('Terminated or resigned members cannot be appointed without completing rejoining approval first.', 422);
    }

    $posInfo = $meta[$position];
    $now = gmdate('Y-m-d H:i:s');
    $revokedHolders = [];

    // 1. Revoke previous holder(s) if single-holder office (or explicit replace_user_id)
    $toRevoke = [];
    if ($posInfo['single']) {
        $toRevoke = DB::query(
            "SELECT * FROM national_leadership_appointments WHERE position = ? AND status = 'active' AND user_id != ?",
            [$position, $targetUser['_id']]
        );
    } elseif ($replaceUserId !== '' && $replaceUserId !== $targetUser['_id']) {
        $toRevoke = DB::query(
            "SELECT * FROM national_leadership_appointments WHERE position = ? AND status = 'active' AND user_id = ?",
            [$position, $replaceUserId]
        );
    }
    foreach ($toRevoke as $prev) {
        $prevUser = DB::findById('users', $prev['user_id']);
        $prevIsFounder = is_founder_user($prevUser);
        DB::updateOne('national_leadership_appointments', $prev['_id'], [
            'status'          => 'replaced',
            'revoked_by'      => $claims['sub'] ?? '',
            'revoked_by_name' => $claims['name'] ?? 'Founder',
            'revoked_at'      => $now,
            'reason'          => trim(($prev['reason'] ?? '') . " | Replaced by {$targetUser['name']} ($reason)"),
        ]);
        if ($prevUser) {
            if ($prevIsFounder) {
                // CRITICAL: Founder retains PERMANENT Founder privileges & super_admin access even when National President changes!
                DB::updateOne('users', $prevUser['_id'], [
                    'designation'       => FOUNDER_DESIGNATION,
                    'designation_level' => 'founder',
                    'is_founder'        => 1,
                    'role'              => 'super_admin',
                    'status'            => 'active',
                ]);
            } else {
                // Non-Founder previous leader loses Super Admin & national leadership privileges immediately (record preserved!)
                $nextSv = intval($prevUser['session_version'] ?? 1) + 1;
                DB::updateOne('users', $prevUser['_id'], [
                    'role'              => 'org_member',
                    'designation'       => 'Primary Member',
                    'designation_level' => '',
                    'session_version'   => $nextSv,
                ]);
            }
        }
        if (!empty($prev['member_internal_id']) && !$prevIsFounder) {
            DB::updateOne('primary_members', $prev['member_internal_id'], [
                'designation'       => 'Primary Member',
                'designation_level' => '',
                'level'             => '',
            ]);
        }
        log_member_history(
            $prev['member_id'] ?: $prev['member_internal_id'] ?: $prev['user_id'],
            'primary',
            'national_leadership_replaced',
            $position,
            $prevIsFounder ? 'FOUNDER (Retained)' : 'Primary Member',
            "Replaced from $position by {$targetUser['name']} by Founder." . ($prevIsFounder ? ' Permanent Founder authority retained.' : ' Previous membership record preserved; Super Admin privileges revoked.'),
            $claims
        );
        $revokedHolders[] = $prev['member_name'] ?: $prev['user_id'];
    }

    // 2. Grant the requested position + Super Admin privileges to the target user
    $oldDesig = (string)($targetUser['designation'] ?? '');
    $targetIsFounder = is_founder_user($targetUser);
    DB::updateOne('users', $targetUser['_id'], [
        'role'              => 'super_admin',
        'designation'       => $position,
        'designation_level' => 'national',
        'status'            => 'active',
        'is_founder'        => $targetIsFounder ? 1 : 0, // Never grant Founder flag here!
    ]);
    if ($pm) {
        DB::updateOne('primary_members', $pm['_id'], [
            'designation'                  => $position,
            'designation_level'            => 'national',
            'level'                        => 'national',
            'designation_status'           => 'approved',
            'designation_assigned_by'      => $claims['sub'] ?? '',
            'designation_assigned_by_name' => $claims['name'] ?? 'Founder',
            'designation_assigned_at'      => $now,
            'designation_approved_by'      => $claims['sub'] ?? '',
            'designation_approved_by_name' => $claims['name'] ?? 'Founder',
            'designation_approved_at'      => $now,
            'privilege_active'             => 1,
            'role_status'                  => 'active',
            'renewal_status'               => 'active',
        ]);
    }

    // Ensure no duplicate active appointment row for same user + same position
    $already = DB::queryFirst("SELECT _id FROM national_leadership_appointments WHERE user_id = ? AND position = ? AND status = 'active'", [$targetUser['_id'], $position]);
    if ($already) {
        $appt = DB::findById('national_leadership_appointments', $already['_id']);
    } else {
        $appt = DB::insert('national_leadership_appointments', [
            'position'           => $position,
            'hierarchy_level'    => $posInfo['level'],
            'user_id'            => $targetUser['_id'],
            'member_internal_id' => $pm['_id'] ?? '',
            'member_id'          => $targetUser['member_id'] ?: ($pm['member_id'] ?? ''),
            'member_name'        => $targetUser['name'] ?? ($pm['fullname'] ?? ''),
            'member_email'       => $targetUser['email'] ?? '',
            'status'             => 'active',
            'appointed_by'       => $claims['sub'] ?? '',
            'appointed_by_name'  => $claims['name'] ?? 'Founder',
            'appointed_at'       => $now,
            'reason'             => $reason,
        ]);
    }

    log_member_history(
        ($targetUser['member_id'] ?: ($pm['member_id'] ?? ($pm['_id'] ?? $targetUser['_id']))),
        'primary',
        'national_leadership_appointed',
        $oldDesig,
        $position,
        "Appointed as $position (Level {$posInfo['level']}, Super Admin) directly by Founder. Reason: $reason",
        $claims
    );
    audit_log(
        'founder.national_leadership_assign',
        'national_leadership_appointments',
        $appt['_id'],
        "Appointed {$targetUser['name']} as $position" . ($revokedHolders ? (' | Replaced: ' . implode(', ', $revokedHolders)) : ''),
        $claims
    );

    ok([
        'appointment'     => $appt,
        'replaced_holders'=> $revokedHolders,
    ], "{$targetUser['name']} appointed as $position with Super Admin privileges." . ($revokedHolders ? ' Previous holder revoked (records preserved).' : ''), 201);
}

// ── POST /api/rbac/national-leadership/revoke ─────────────────
if ($path === '/national-leadership/revoke' && $method === 'POST') {
    $data = get_request_data();
    $apptId = trim((string)($data['appointment_id'] ?? $data['id'] ?? ''));
    $reason = trim((string)($data['reason'] ?? 'Revoked by Founder'));
    $confirmed = !empty($data['confirm']);

    if (!$confirmed) err('Explicit confirmation is required to revoke a National Leadership appointment.', 422);
    if ($apptId === '') err('appointment_id is required.', 422);

    $appt = DB::findById('national_leadership_appointments', $apptId);
    if (!$appt) err('Appointment not found.', 404);
    if ($appt['status'] !== 'active') err('This appointment is no longer active.', 400);

    $targetUser = DB::findById('users', $appt['user_id']);
    $targetIsFounder = is_founder_user($targetUser);
    $now = gmdate('Y-m-d H:i:s');

    DB::updateOne('national_leadership_appointments', $appt['_id'], [
        'status'          => 'revoked',
        'revoked_by'      => $claims['sub'] ?? '',
        'revoked_by_name' => $claims['name'] ?? 'Founder',
        'revoked_at'      => $now,
        'reason'          => trim(($appt['reason'] ?? '') . " | Revoked: $reason"),
    ]);

    if ($targetUser) {
        if ($targetIsFounder) {
            // Permanent Founder identity & privileges remain completely untouched!
            DB::updateOne('users', $targetUser['_id'], [
                'designation'       => FOUNDER_DESIGNATION,
                'designation_level' => 'founder',
                'is_founder'        => 1,
                'role'              => 'super_admin',
                'status'            => 'active',
            ]);
        } else {
            $nextSv = intval($targetUser['session_version'] ?? 1) + 1;
            DB::updateOne('users', $targetUser['_id'], [
                'role'              => 'org_member',
                'designation'       => 'Primary Member',
                'designation_level' => '',
                'session_version'   => $nextSv,
            ]);
        }
    }
    if (!empty($appt['member_internal_id']) && !$targetIsFounder) {
        DB::updateOne('primary_members', $appt['member_internal_id'], [
            'designation'       => 'Primary Member',
            'designation_level' => '',
            'level'             => '',
        ]);
    }

    log_member_history(
        $appt['member_id'] ?: $appt['member_internal_id'] ?: $appt['user_id'],
        'primary',
        'national_leadership_revoked',
        $appt['position'],
        $targetIsFounder ? 'FOUNDER (Retained)' : 'Primary Member',
        "Revoked from {$appt['position']} by Founder. Reason: $reason" . ($targetIsFounder ? ' Permanent Founder authority retained.' : ' Membership record preserved; Super Admin privileges revoked.'),
        $claims
    );
    audit_log(
        'founder.national_leadership_revoke',
        'national_leadership_appointments',
        $appt['_id'],
        "Revoked {$appt['member_name']} from {$appt['position']}: $reason",
        $claims
    );

    ok(null, $targetIsFounder
        ? "Removed {$appt['position']} designation from Founder account. Permanent Founder privileges remain fully active."
        : "Revoked {$appt['member_name']} from {$appt['position']}. Super Admin privileges removed and membership record preserved.");
}

err('National Leadership endpoint not found', 404);
