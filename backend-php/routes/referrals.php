<?php
// =============================================================
//  routes/referrals.php — Share & Earn (Referral & Commission System)
//  Uses each user's existing official ID (member_id / student_id)
//  Enforces the 100-completed-registration block rule server-side
//  API prefix: /api/referrals
// =============================================================

require_once __DIR__ . '/../rbac.php';
require_once __DIR__ . '/../referral_lib.php';

$method = $GLOBALS['METHOD'];
$path   = $GLOBALS['SUB_PATH'];

ensure_referral_tables();

// ── GET /api/referrals/admin/payouts (Super Admin full payout log) ─
if ($path === '/admin/payouts' && $method === 'GET') {
    require_super_admin();
    $rows = DB::query("SELECT * FROM referral_payouts ORDER BY payment_date DESC, created_at DESC LIMIT 300");
    $uMap = [];
    foreach (DB::query("SELECT _id, name, role FROM users") as $u) {
        $uMap[$u['_id']] = $u;
    }
    foreach ($rows as &$r) {
        $u = $uMap[$r['referrer_user_id'] ?? ''] ?? null;
        $r['referrer_name'] = $u['name'] ?? '';
        $r['referrer_role'] = $u['role'] ?? '';
    }
    unset($r);
    ok($rows);
}

// ── GET /api/referrals/admin/eligible-users (dropdown for manual payout) ─
if ($path === '/admin/eligible-users' && $method === 'GET') {
    require_super_admin();
    $candidates = DB::query("SELECT _id, name, role, COALESCE(NULLIF(member_id,''), student_id) AS official_id, state, district FROM users WHERE COALESCE(NULLIF(member_id,''), student_id, '') <> '' ORDER BY name ASC LIMIT 500");
    $eligible = [];
    foreach ($candidates as $u) {
        $sum = compute_referrer_summary($u['_id']);
        $blocks = intval($sum['completed_blocks'] ?? 0);
        $outstanding = floatval($sum['outstanding_payable'] ?? 0);
        if ($blocks < 1 || $outstanding <= 0) continue;
        $u['completed_blocks'] = $blocks;
        $u['outstanding_payable'] = $outstanding;
        $u['payment_status'] = $sum['payment_status'] ?? '';
        $eligible[] = $u;
    }
    ok($eligible);
}

// ── GET /api/referrals/validate/{code} (Public — validate official referral ID without PII) ─
if (preg_match('#^/validate/([^/]+)$#', $path, $m) && $method === 'GET') {
    $code = strtoupper(trim(urldecode($m[1])));
    if ($code === '' || !preg_match('/^AISU[A-Z0-9]{4,24}$/i', $code)) {
        ok(['valid' => false, 'message' => 'Invalid referral ID format.']);
    }
    $u = DB::queryFirst(
        "SELECT _id, name, role, COALESCE(NULLIF(member_id,''), student_id) AS official_id, state FROM users WHERE (UPPER(member_id) = ? OR UPPER(student_id) = ?) AND status = 'active' LIMIT 1",
        [$code, $code]
    );
    if (!$u) {
        ok(['valid' => false, 'message' => 'Referral ID not found or inactive.']);
    }
    ok([
        'valid'       => true,
        'official_id' => strtoupper($u['official_id']),
        'name'        => $u['name'] ?? 'AISU Member',
        'role'        => $u['role'] ?? 'member',
        'state'       => $u['state'] ?? '',
    ]);
}

// ── GET /api/referrals/me (Logged-in user's own Share & Earn) ─
if ($path === '/me' && $method === 'GET') {
    $claims = require_auth();
    $u = DB::findById('users', $claims['sub']) ?: [];
    $officialId = strtoupper(trim((string)($u['member_id'] ?: ($u['student_id'] ?: ''))));
    $summary = compute_referrer_summary($claims['sub']);
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'aisu4india.in';
    if (strpos($host, 'localhost:8000') !== false) $host = 'localhost:3000';
    $shareLink = $officialId !== '' ? "{$scheme}://{$host}/student-membership?ref=" . urlencode($officialId) : '';
    $paidEvents = [];
    $evStatMap = [];
    foreach ($summary['event_breakdown'] ?? [] as $eb) {
        $evStatMap[$eb['event_id']] = $eb;
    }
    if ($officialId !== '') {
        try {
            $evs = DB::query("SELECT event_id, title, fee_amount, referral_commission_pct FROM events WHERE status IN ('active','approved') AND COALESCE(is_free,1) = 0 AND COALESCE(fee_amount,0) > 0 ORDER BY created_at DESC LIMIT 50");
            foreach ($evs as $ev) {
                $eid = $ev['event_id'];
                $es = $evStatMap[$eid] ?? ['total_registrations' => 0, 'eligible_registrations' => 0, 'total_earned' => 0.0];
                $paidEvents[] = [
                    'event_id'              => $eid,
                    'title'                 => $ev['title'],
                    'fee_amount'            => floatval($ev['fee_amount'] ?? 0),
                    'commission_pct'        => floatval($ev['referral_commission_pct'] ?? 0),
                    'normal_share_url'      => "{$scheme}://{$host}/competition?event=" . urlencode($eid) . "&register=1&share=normal",
                    'share_url'             => "{$scheme}://{$host}/competition?event=" . urlencode($eid) . "&register=1&ref=" . urlencode($officialId),
                    'total_registrations'   => intval($es['total_registrations'] ?? 0),
                    'eligible_registrations'=> intval($es['eligible_registrations'] ?? 0),
                    'total_earned'          => floatval($es['total_earned'] ?? 0),
                ];
            }
        } catch (Throwable $e) {}
    }
    ok(array_merge([
        'official_id'      => $officialId,
        'role'             => $u['role'] ?? ($claims['role'] ?? 'user'),
        'share_link'       => $shareLink,
        'student_pct'      => floatval(get_org_setting('referral_student_commission_pct', 0)),
        'student_join_url' => $officialId !== '' ? "{$scheme}://{$host}/student-membership?ref=" . urlencode($officialId) : '',
        'event_share_url'  => !empty($paidEvents) ? $paidEvents[0]['share_url'] : ($officialId !== '' ? "{$scheme}://{$host}/competition?register=1&ref=" . urlencode($officialId) : ''),
        'paid_events'      => $paidEvents,
    ], $summary));
}

// ── GET/PUT /api/referrals/config (Super Admin only) ─────────
if ($path === '/config' && $method === 'GET') {
    require_super_admin();
    ok([
        'referral_student_commission_pct' => floatval(get_org_setting('referral_student_commission_pct', 0)),
    ]);
}
if ($path === '/config' && $method === 'PUT') {
    $claims = require_super_admin();
    $data = get_request_data();
    $newPct = floatval($data['referral_student_commission_pct'] ?? -1);
    if ($newPct < 0 || $newPct > 100) err('Commission percentage must be between 0 and 100.', 422);
    $oldPct = floatval(get_org_setting('referral_student_commission_pct', 0));
    $existing = DB::findOne('org_settings', 'setting_key', 'referral_student_commission_pct');
    if ($existing) {
        DB::updateOne('org_settings', $existing['_id'], ['setting_value' => (string)$newPct]);
    } else {
        DB::insert('org_settings', [
            'setting_key'   => 'referral_student_commission_pct',
            'setting_value' => (string)$newPct,
        ]);
    }
    audit_log(
        'referral.student_pct_update',
        'org_settings',
        'referral_student_commission_pct',
        "Changed from {$oldPct}% to {$newPct}%",
        $claims
    );
    ok(['referral_student_commission_pct' => $newPct], "Student membership referral commission updated to {$newPct}%.");
}

// ── GET /api/referrals/admin/summary (Super Admin dashboard) ──
if ($path === '/admin/summary' && $method === 'GET') {
    require_super_admin();
    $roleF     = strtolower(trim((string)($_GET['role'] ?? '')));
    $stateF    = strtolower(trim((string)($_GET['state'] ?? '')));
    $distF     = strtolower(trim((string)($_GET['district'] ?? '')));
    $mandalF   = strtolower(trim((string)($_GET['mandal'] ?? '')));
    $instF     = strtolower(trim((string)($_GET['institute'] ?? '')));
    $levelF    = strtolower(trim((string)($_GET['level'] ?? '')));
    $catF      = strtolower(trim((string)($_GET['category'] ?? '')));
    $evF       = trim((string)($_GET['event_id'] ?? ''));
    $dateFrom  = trim((string)($_GET['date_from'] ?? ''));
    $dateTo    = trim((string)($_GET['date_to'] ?? ''));
    $payStF    = strtolower(trim((string)($_GET['payment_status'] ?? '')));
    $eligF     = strtolower(trim((string)($_GET['eligibility'] ?? '')));
    $q         = strtolower(trim((string)($_GET['search'] ?? '')));

    $allRefs = DB::query("SELECT * FROM referrals ORDER BY registration_date DESC");
    $allPayouts = DB::query("SELECT * FROM referral_payouts ORDER BY payment_date DESC");
    $userMeta = [];
    foreach (DB::query("SELECT _id, mandal, institution, designation_level, state, district FROM users") as $um) {
        $userMeta[$um['_id']] = $um;
    }

    $filtered = array_values(array_filter($allRefs, function ($r) use ($roleF, $stateF, $distF, $mandalF, $instF, $levelF, $catF, $evF, $dateFrom, $dateTo, $q, $userMeta) {
        $um = $userMeta[$r['referrer_user_id'] ?? ''] ?? [];
        if ($roleF && strtolower((string)($r['referrer_role'] ?? '')) !== $roleF) return false;
        if ($stateF && strtolower((string)($r['referrer_state'] ?? ($um['state'] ?? ''))) !== $stateF) return false;
        if ($distF && stripos((string)($r['referrer_district'] ?? ($um['district'] ?? '')), $distF) === false) return false;
        if ($mandalF && stripos((string)($um['mandal'] ?? ''), $mandalF) === false) return false;
        if ($instF && stripos((string)($um['institution'] ?? ''), $instF) === false) return false;
        if ($levelF && strtolower((string)($r['referrer_level'] ?? ($um['designation_level'] ?? ''))) !== $levelF) return false;
        if ($catF && strtolower((string)($r['category'] ?? '')) !== $catF) return false;
        if ($evF && (string)($r['event_id'] ?? '') !== $evF) return false;
        $rd = substr((string)($r['registration_date'] ?? ''), 0, 10);
        if ($dateFrom && $rd !== '' && $rd < $dateFrom) return false;
        if ($dateTo && $rd !== '' && $rd > $dateTo) return false;
        if ($q && stripos(($r['referrer_name'] ?? '') . ' ' . ($r['referrer_official_id'] ?? ''), $q) === false) return false;
        return true;
    }));

    $byUser = [];
    foreach ($filtered as $r) {
        $uid = $r['referrer_user_id'];
        if (!isset($byUser[$uid])) {
            $byUser[$uid] = [
                'referrer_user_id'     => $uid,
                'referrer_official_id' => $r['referrer_official_id'],
                'referrer_name'        => $r['referrer_name'],
                'referrer_role'        => $r['referrer_role'],
                'referrer_level'       => $r['referrer_level'],
                'referrer_state'       => $r['referrer_state'],
                'referrer_district'    => $r['referrer_district'],
                'total_referrals'      => 0,
                'eligible_count'       => 0,
                'total_commission'     => 0.0,
            ];
        }
        $byUser[$uid]['total_referrals']++;
        $paySt = strtolower((string)($r['payment_status'] ?? ''));
        $st = strtolower((string)($r['eligibility_status'] ?? ''));
        if (floatval($r['payment_amount'] ?? 0) > 0 && in_array($paySt, ['verified','paid','completed'], true) && !in_array($st, ['refunded','reversed'], true)) {
            $byUser[$uid]['eligible_count']++;
            $byUser[$uid]['total_commission'] += floatval($r['commission_amount'] ?? 0);
        }
    }

    $paidByUser = [];
    foreach ($allPayouts as $p) {
        if (strtolower((string)($p['status'] ?? '')) !== 'reversed') {
            $uid = $p['referrer_user_id'];
            $paidByUser[$uid] = ($paidByUser[$uid] ?? 0.0) + floatval($p['amount_paid'] ?? 0);
        }
    }

    $globalTotalRefs = 0; $globalEligible = 0; $globalBlocks = 0;
    $globalCalc = 0.0; $globalPayable = 0.0; $globalPaid = 0.0; $globalOut = 0.0;
    $userRows = [];
    foreach ($byUser as $uid => $info) {
        $sum = compute_referrer_summary($uid);
        $info['completed_blocks']    = $sum['completed_blocks'];
        $info['remaining_balance']   = $sum['remaining_toward_next'];
        $info['payable_commission']  = $sum['payable_commission'];
        $info['total_paid']          = $sum['total_paid'];
        $info['outstanding_payable'] = $sum['outstanding_payable'];
        $info['payment_status']      = $sum['payment_status'];
        if ($payStF && strtolower($sum['payment_status']) !== $payStF) continue;
        if ($eligF === 'eligible' && $sum['completed_blocks'] < 1) continue;
        if ($eligF === 'pending' && $sum['completed_blocks'] >= 1) continue;
        $userRows[] = $info;

        $globalTotalRefs += $sum['total_referrals'];
        $globalEligible  += $sum['eligible_registrations'];
        $globalBlocks    += $sum['completed_blocks'];
        $globalCalc      += $sum['total_commission_earned'];
        $globalPayable   += $sum['payable_commission'];
        $globalPaid      += $sum['total_paid'];
        $globalOut       += $sum['outstanding_payable'];
    }

    // Per-event + referrer breakdown for Super Admin dashboard
    $evTitleMap = [];
    try {
        foreach (DB::query("SELECT event_id, title, referral_commission_pct, is_free, fee_amount FROM events") as $evm) {
            $evTitleMap[$evm['event_id']] = $evm;
        }
    } catch (Throwable $e) {}
    $evSumMap = [];
    foreach ($filtered as $r) {
        if (($r['category'] ?? '') !== 'event' || empty($r['event_id'])) continue;
        $k = $r['event_id'] . '|' . ($r['referrer_user_id'] ?? '');
        if (!isset($evSumMap[$k])) {
            $evm = $evTitleMap[$r['event_id']] ?? [];
            $uSum = compute_referrer_summary((string)($r['referrer_user_id'] ?? ''));
            $evSumMap[$k] = [
                'event_id'              => $r['event_id'],
                'event_title'           => $evm['title'] ?? $r['event_id'],
                'referrer_user_id'      => $r['referrer_user_id'] ?? '',
                'referrer_official_id'  => $r['referrer_official_id'] ?? '',
                'referrer_name'         => $r['referrer_name'] ?? '',
                'commission_pct'        => floatval($evm['referral_commission_pct'] ?? ($r['commission_pct'] ?? 0)),
                'total_registrations'   => 0,
                'paid_registrations'    => 0,
                'eligible_registrations'=> 0,
                'total_earnings'        => 0.0,
                'amount_paid'           => $uSum['total_paid'],
                'pending_payment'       => $uSum['outstanding_payable'],
                'payment_status'        => $uSum['payment_status'],
            ];
        }
        $evSumMap[$k]['total_registrations']++;
        $paySt = strtolower((string)($r['payment_status'] ?? ''));
        $st = strtolower((string)($r['eligibility_status'] ?? ''));
        if (floatval($r['payment_amount'] ?? 0) > 0 && in_array($paySt, ['verified','paid','completed'], true)) {
            $evSumMap[$k]['paid_registrations']++;
            if (!in_array($st, ['refunded','reversed'], true)) {
                $evSumMap[$k]['eligible_registrations']++;
                $evSumMap[$k]['total_earnings'] = round($evSumMap[$k]['total_earnings'] + floatval($r['commission_amount'] ?? 0), 2);
            }
        }
    }

    ok([
        'kpis' => [
            'total_referrals'       => $globalTotalRefs,
            'eligible_registrations'=> $globalEligible,
            'total_referrers'       => count($userRows),
            'completed_blocks'      => $globalBlocks,
            'total_calculated'      => round($globalCalc, 2),
            'total_payable'         => round($globalPayable, 2),
            'total_paid'            => round($globalPaid, 2),
            'total_pending_payment' => round($globalOut, 2),
        ],
        'student_commission_pct' => floatval(get_org_setting('referral_student_commission_pct', 0)),
        'referrers'              => $userRows,
        'event_summary'          => array_values($evSumMap),
    ]);
}

// ── GET /api/referrals/admin/user/{id} ───────────────────────
if (preg_match('#^/admin/user/([^/]+)$#', $path, $m) && $method === 'GET') {
    require_super_admin();
    $u = DB::findById('users', $m[1]);
    if (!$u) err('User not found.', 404);
    ok([
        'user' => [
            '_id'               => $u['_id'],
            'name'              => $u['name'],
            'role'              => $u['role'],
            'official_id'       => $u['member_id'] ?: ($u['student_id'] ?: ''),
            'designation_level' => $u['designation_level'] ?? '',
            'state'             => $u['state'] ?? '',
            'district'          => $u['district'] ?? '',
        ],
        'summary' => compute_referrer_summary($m[1]),
    ]);
}

// ── POST /api/referrals/admin/payout (Super Admin manual payout) ─
if ($path === '/admin/payout' && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $uid = trim((string)($data['referrer_user_id'] ?? ''));
    $amt = round(floatval($data['amount_paid'] ?? 0), 2);
    $payRef = trim((string)($data['payment_ref'] ?? ''));
    $payDate = trim((string)($data['payment_date'] ?? gmdate('Y-m-d')));
    $payMode = trim((string)($data['payment_mode'] ?? 'Bank Transfer / UPI'));
    $status = trim((string)($data['status'] ?? 'paid'));
    $remarks = trim((string)($data['remarks'] ?? ''));

    if ($uid === '' || $amt <= 0 || $payRef === '') {
        err('referrer_user_id, amount_paid (> 0), and payment_ref are required.', 422);
    }
    if (!in_array($status, ['paid', 'partially_paid', 'on_hold', 'reversed'], true)) {
        err('Invalid payout status.', 422);
    }
    if (DB::queryFirst("SELECT _id FROM referral_payouts WHERE payment_ref = ?", [$payRef])) {
        err("Duplicate payment reference '$payRef'.", 409);
    }

    $u = DB::findById('users', $uid);
    if (!$u) err('Referring user not found.', 404);

    $pdo = DB::db();
    $pdo->beginTransaction();
    try {
        // Lock user's payout rows to prevent race-condition double payouts
        $stLock = $pdo->prepare("SELECT _id FROM referral_payouts WHERE referrer_user_id = ? FOR UPDATE");
        $stLock->execute([$uid]);
        $summary = compute_referrer_summary($uid);
        if ($summary['completed_blocks'] < 1) {
            $pdo->rollBack();
            err('User has not completed a 100-registration eligible block yet.', 422);
        }
        if ($status !== 'reversed' && $amt > ($summary['outstanding_payable'] + 0.01)) {
            $pdo->rollBack();
            err("Amount (₹$amt) exceeds eligible outstanding payable balance (₹{$summary['outstanding_payable']}).", 422);
        }

        $doc = DB::insert('referral_payouts', [
            'referrer_user_id'     => $uid,
            'referrer_official_id' => $u['member_id'] ?: ($u['student_id'] ?: ''),
            'amount_paid'          => $amt,
            'payment_mode'         => $payMode,
            'payment_ref'          => $payRef,
            'payment_date'         => $payDate,
            'status'               => $status,
            'remarks'              => $remarks,
            'recorded_by'          => $claims['sub'] ?? '',
            'recorded_by_name'     => $claims['name'] ?? '',
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    audit_log('referral.payout_recorded', 'referral_payouts', $doc['_id'], "User: $uid | Amount: ₹$amt | Ref: $payRef | Status: $status", $claims);
    ok($doc, 'Referral payout recorded.', 201);
}

err('Endpoint not found', 404);
