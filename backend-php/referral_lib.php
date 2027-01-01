<?php
// =============================================================
//  referral_lib.php — Shared Share & Earn Attribution Library
//  Safe to require_once from any route file (no routing logic).
// =============================================================

function ensure_referral_tables(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        DB::execute("CREATE TABLE IF NOT EXISTS referrals (
            _id                      VARCHAR(64)   PRIMARY KEY,
            referrer_user_id         VARCHAR(64)   NOT NULL,
            referrer_official_id     VARCHAR(64)   NOT NULL,
            referrer_name            VARCHAR(255)  NOT NULL DEFAULT '',
            referrer_role            VARCHAR(32)   NOT NULL DEFAULT 'user',
            referrer_level           VARCHAR(64)   DEFAULT '',
            referrer_state           VARCHAR(128)  DEFAULT '',
            referrer_district        VARCHAR(128)  DEFAULT '',
            source                   VARCHAR(64)   DEFAULT 'referral_link',
            referred_user_id         VARCHAR(64)   DEFAULT NULL,
            referred_registration_id VARCHAR(64)   NOT NULL,
            category                 VARCHAR(40)   NOT NULL,
            event_id                 VARCHAR(64)   DEFAULT '',
            payment_amount           DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            payment_status           VARCHAR(32)   NOT NULL DEFAULT 'pending',
            commission_pct           DECIMAL(5,2)  NOT NULL DEFAULT 0.00,
            commission_amount        DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            block_number             INT           NOT NULL DEFAULT 0,
            eligibility_status       VARCHAR(40)   NOT NULL DEFAULT 'pending_payment',
            registration_date        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_at               DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at               DATETIME      DEFAULT NULL,
            UNIQUE KEY uidx_ref_cat_reg (category, referred_registration_id),
            KEY idx_ref_referrer (referrer_user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        DB::execute("CREATE TABLE IF NOT EXISTS referral_payouts (
            _id                  VARCHAR(64)   PRIMARY KEY,
            referrer_user_id     VARCHAR(64)   NOT NULL,
            referrer_official_id VARCHAR(64)   NOT NULL,
            amount_paid          DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            payment_mode         VARCHAR(64)   DEFAULT '',
            payment_ref          VARCHAR(128)  NOT NULL,
            payment_date         DATE          NOT NULL,
            status               VARCHAR(32)   NOT NULL DEFAULT 'paid',
            remarks              TEXT          DEFAULT NULL,
            recorded_by          VARCHAR(64)   DEFAULT NULL,
            recorded_by_name     VARCHAR(255)  DEFAULT '',
            created_at           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uidx_rp_payref (payment_ref),
            KEY idx_rp_referrer (referrer_user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('ensure_referral_tables error: ' . $e->getMessage());
    }
}

function compute_referrer_summary(string $userId): array {
    ensure_referral_tables();
    $refs = DB::query(
        "SELECT * FROM referrals WHERE referrer_user_id = ? ORDER BY registration_date ASC, created_at ASC",
        [$userId]
    );
    $payouts = DB::query(
        "SELECT * FROM referral_payouts WHERE referrer_user_id = ? ORDER BY payment_date DESC, created_at DESC",
        [$userId]
    );

    $totalRefs = count($refs);
    $eligible = [];
    $totalCalculated = 0.0;
    foreach ($refs as $r) {
        $st = strtolower((string)($r['eligibility_status'] ?? ''));
        $paySt = strtolower((string)($r['payment_status'] ?? ''));
        $amt = floatval($r['payment_amount'] ?? 0);
        if ($amt > 0 && in_array($paySt, ['verified', 'paid', 'completed'], true) && !in_array($st, ['refunded', 'reversed'], true)) {
            $eligible[] = $r;
            $totalCalculated += floatval($r['commission_amount'] ?? 0);
        }
    }
    $eligibleCount = count($eligible);
    $completedBlocks = intdiv($eligibleCount, 100);
    $remainingInBlock = $eligibleCount % 100;
    $payableCount = $completedBlocks * 100;

    $payableCommission = 0.0;
    $pendingBlockCommission = 0.0;
    foreach ($eligible as $idx => $r) {
        $cAmt = floatval($r['commission_amount'] ?? 0);
        if ($idx < $payableCount) $payableCommission += $cAmt;
        else $pendingBlockCommission += $cAmt;
    }

    $totalPaid = 0.0;
    foreach ($payouts as $p) {
        if (strtolower((string)($p['status'] ?? '')) !== 'reversed') {
            $totalPaid += floatval($p['amount_paid'] ?? 0);
        }
    }
    $outstanding = max(0.0, round($payableCommission - $totalPaid, 2));

    $paymentStatus = 'Not Eligible';
    if ($completedBlocks === 0 && $eligibleCount > 0) $paymentStatus = 'Pending Eligibility';
    elseif ($completedBlocks > 0 && $totalPaid <= 0) $paymentStatus = 'Eligible for Payment';
    elseif ($completedBlocks > 0 && $outstanding > 0.009) $paymentStatus = 'Partially Paid';
    elseif ($completedBlocks > 0 && $outstanding <= 0.009) $paymentStatus = 'Paid';

    $eventTitles = [];
    try {
        foreach (DB::query("SELECT event_id, title, is_free, fee_amount, referral_commission_pct FROM events") as $evRow) {
            $eventTitles[$evRow['event_id']] = $evRow;
        }
    } catch (Throwable $e) {}

    $byEvent = [];
    foreach ($refs as $r) {
        if (($r['category'] ?? '') !== 'event' || empty($r['event_id'])) continue;
        $eid = $r['event_id'];
        if (!isset($byEvent[$eid])) {
            $evMeta = $eventTitles[$eid] ?? [];
            $byEvent[$eid] = [
                'event_id'              => $eid,
                'event_title'           => $evMeta['title'] ?? $eid,
                'commission_pct'        => floatval($evMeta['referral_commission_pct'] ?? ($r['commission_pct'] ?? 0)),
                'total_registrations'   => 0,
                'eligible_registrations'=> 0,
                'total_earned'          => 0.0,
            ];
        }
        $byEvent[$eid]['total_registrations']++;
        $st = strtolower((string)($r['eligibility_status'] ?? ''));
        $paySt = strtolower((string)($r['payment_status'] ?? ''));
        if (floatval($r['payment_amount'] ?? 0) > 0 && in_array($paySt, ['verified','paid','completed'], true) && !in_array($st, ['refunded','reversed'], true)) {
            $byEvent[$eid]['eligible_registrations']++;
            $byEvent[$eid]['total_earned'] = round($byEvent[$eid]['total_earned'] + floatval($r['commission_amount'] ?? 0), 2);
        }
    }

    return [
        'total_referrals'          => $totalRefs,
        'eligible_registrations'   => $eligibleCount,
        'completed_blocks'         => $completedBlocks,
        'remaining_toward_next'    => $remainingInBlock,
        'needed_for_next_block'    => 100 - $remainingInBlock,
        'total_commission_earned'  => round($totalCalculated, 2),
        'payable_commission'       => round($payableCommission, 2),
        'pending_block_commission' => round($pendingBlockCommission, 2),
        'total_paid'               => round($totalPaid, 2),
        'outstanding_payable'      => $outstanding,
        'payment_status'           => $paymentStatus,
        'event_breakdown'          => array_values($byEvent),
        'referrals'                => $refs,
        'payouts'                  => $payouts,
    ];
}

function record_referral_attribution(
    string $referralCode,
    string $category,
    string $registrationId,
    float $paymentAmount,
    string $paymentStatus,
    string $referredUserId = '',
    string $eventId = '',
    string $source = 'referral_link'
): ?array {
    $code = strtoupper(trim($referralCode));
    if ($code === '' || $registrationId === '' || $paymentAmount <= 0) return null;
    if (!in_array($category, ['event', 'student_membership'], true)) return null;

    ensure_referral_tables();
    $dup = DB::queryFirst(
        "SELECT _id FROM referrals WHERE category = ? AND referred_registration_id = ?",
        [$category, $registrationId]
    );
    if ($dup) return null;

    $referrer = DB::queryFirst(
        "SELECT * FROM users WHERE UPPER(member_id) = ? OR UPPER(student_id) = ? LIMIT 1",
        [$code, $code]
    );
    if (!$referrer) return null;
    if ($referredUserId !== '' && (string)$referrer['_id'] === $referredUserId) return null;

    $pct = 0.0;
    if ($category === 'student_membership') {
        $pct = floatval(get_org_setting('referral_student_commission_pct', 0));
    } elseif ($category === 'event' && $eventId !== '') {
        $ev = DB::findOne('events', 'event_id', $eventId) ?: DB::findById('events', $eventId);
        if (!$ev || intval($ev['is_free'] ?? 1) === 1) return null;
        if (in_array($ev['status'] ?? '', ['approved', 'active'], true)) {
            $pct = floatval($ev['referral_commission_pct'] ?? 0);
        }
    }
    $pct = max(0.0, min(100.0, $pct));
    $commAmt = round(($paymentAmount * $pct) / 100.0, 2);

    $paySt = strtolower($paymentStatus);
    $isVerified = in_array($paySt, ['verified', 'paid', 'completed'], true);

    $eligCntRow = DB::queryFirst(
        "SELECT COUNT(*) AS c FROM referrals WHERE referrer_user_id = ? AND payment_amount > 0 AND payment_status IN ('verified','paid','completed') AND eligibility_status NOT IN ('refunded','reversed')",
        [$referrer['_id']]
    );
    $newPos = intval($eligCntRow['c'] ?? 0) + ($isVerified ? 1 : 0);
    $blockNum = $isVerified ? (intdiv($newPos - 1, 100) + 1) : 0;
    $eligStatus = $isVerified ? 'eligible_pending_block' : 'pending_payment';

    $doc = DB::insert('referrals', [
        'referrer_user_id'         => $referrer['_id'],
        'referrer_official_id'     => $code,
        'referrer_name'            => $referrer['name'] ?? '',
        'referrer_role'            => $referrer['role'] ?? 'user',
        'referrer_level'           => $referrer['designation_level'] ?? '',
        'referrer_state'           => $referrer['state'] ?? '',
        'referrer_district'        => $referrer['district'] ?? '',
        'source'                   => $source,
        'referred_user_id'         => $referredUserId ?: null,
        'referred_registration_id' => $registrationId,
        'category'                 => $category,
        'event_id'                 => $eventId,
        'payment_amount'           => $paymentAmount,
        'payment_status'           => $paySt,
        'commission_pct'           => $pct,
        'commission_amount'        => $commAmt,
        'block_number'             => $blockNum,
        'eligibility_status'       => $eligStatus,
        'registration_date'        => gmdate('Y-m-d H:i:s'),
    ]);

    if ($isVerified && ($newPos % 100 === 0)) {
        DB::execute(
            "UPDATE referrals SET eligibility_status = 'eligible_payable' WHERE referrer_user_id = ? AND block_number <= ? AND eligibility_status = 'eligible_pending_block'",
            [$referrer['_id'], intdiv($newPos, 100)]
        );
    }
    // Share & Earn points: referrer gets points for every attributed referral and a bonus when payment is verified.
    try {
        if (!function_exists('award_points')) require_once __DIR__ . '/points_lib.php';
        $refUid = (string)($referrer['_id'] ?? '');
        if ($refUid !== '') {
            award_points($refUid, 'share_earn_referral', 10, (string)$doc['_id']);
            if ($isVerified) award_points($refUid, 'share_earn_verified', 25, (string)$doc['_id']);
        }
    } catch (Throwable $e) {}
    return $doc;
}

function reverse_referral_attribution(string $category, string $registrationId, string $reason = ''): bool {
    if ($category === '' || $registrationId === '') return false;
    ensure_referral_tables();
    $row = DB::queryFirst(
        "SELECT * FROM referrals WHERE category = ? AND referred_registration_id = ? LIMIT 1",
        [$category, $registrationId]
    );
    if (!$row) return false;
    DB::execute(
        "UPDATE referrals SET payment_status = 'refunded', eligibility_status = 'reversed', block_number = 0, updated_at = ? WHERE _id = ?",
        [gmdate('Y-m-d H:i:s'), $row['_id']]
    );
    // Re-number remaining verified referrals for this referrer so 100-blocks stay accurate
    $uid = $row['referrer_user_id'];
    $rem = DB::query(
        "SELECT _id FROM referrals WHERE referrer_user_id = ? AND payment_amount > 0 AND payment_status IN ('verified','paid','completed') AND eligibility_status NOT IN ('refunded','reversed') ORDER BY registration_date ASC, created_at ASC",
        [$uid]
    );
    $fullBlocks = intdiv(count($rem), 100);
    foreach ($rem as $idx => $r) {
        $blk = intdiv($idx, 100) + 1;
        $st = $blk <= $fullBlocks ? 'eligible_payable' : 'eligible_pending_block';
        DB::execute("UPDATE referrals SET block_number = ?, eligibility_status = ? WHERE _id = ?", [$blk, $st, $r['_id']]);
    }
    return true;
}
