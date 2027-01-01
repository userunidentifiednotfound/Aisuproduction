<?php
// =============================================================
//  scheduler.php — Membership Renewal Checker (PHP cron job)
//
//  Run via cron:  0 6 * * * php /path/to/backend-php/scheduler.php
//  Or via Windows Task Scheduler to run daily at 06:00
// =============================================================

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/email_service.php';

echo "[" . date('Y-m-d H:i:s') . "] AISU Renewal Scheduler Running...\n";

// ── Check Primary Members (3-year validity) ──────────────────────────
function checkPrimaryRenewals(): void {
    $members = DB::findAll('primary_members');
    $checked = 0;
    $reminded = 0;

    foreach ($members as $m) {
        $status = $m['status'] ?? '';
        if (!in_array($status, ['approved', 'expired'])) continue;
        if (empty($m['approved_at'])) continue;

        $days = DB::daysUntilExpiry($m['approved_at'], 3);
        if ($days === null) continue;
        $checked++;

        if ($status === 'approved' && in_array($days, [90, 30, 7, 1])) {
            // Proactive renewal reminder at 90, 30, 7, 1 days before expiry
            try {
                send_renewal_reminder($m, $days, 'primary');
                $reminded++;
                echo "  [REMINDER] {$m['member_id']} — {$days} days left\n";
            } catch (Exception $e) {
                echo "  [EMAIL ERROR] {$m['member_id']}: {$e->getMessage()}\n";
            }
        } elseif ($status === 'approved' && $days <= 0) {
            // Just expired — mark expired and deactivate user account
            DB::updateOne('primary_members', $m['_id'], [
                'status'      => 'expired',
                'role_status' => 'expired',
                'expired_at'  => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
            $user = DB::findOne('users', 'email', $m['email'] ?? '');
            if ($user) {
                DB::updateOne('users', $user['_id'], ['status' => 'inactive']);
            }
            echo "  [EXPIRED] {$m['member_id']} — {$m['fullname']}\n";
        } elseif ($status === 'expired' && $days <= -30) {
            // 30 days after expiry with no renewal action — route to superadmin renewal_queue
            $existing = DB::findOne('renewal_queue', 'member_id', $m['member_id'] ?? '');
            if (!$existing) {
                DB::insert('renewal_queue', [
                    'member_id'   => $m['member_id'],
                    'member_type' => 'primary',
                    'member_name' => $m['fullname'] ?? '',
                    'email'       => $m['email'] ?? '',
                    'expired_at'  => $m['expired_at'] ?? '',
                    'status'      => 'pending_decision',
                    'queued_at'   => gmdate('Y-m-d\TH:i:s\Z'),
                    'decision'    => '',
                    'decided_by'  => '',
                    'decided_at'  => '',
                    'remarks'     => '',
                ]);
                echo "  [RENEWAL_QUEUE] {$m['member_id']} — routed to superadmin for decision\n";
            }
        }
    }
    echo "  Primary: checked $checked, reminded $reminded\n";
}

// ── Check Student Members (1-year validity) ──────────────────────────
function checkStudentRenewals(): void {
    $students = DB::findAll('student_members');
    $checked = 0;
    $reminded = 0;

    foreach ($students as $s) {
        $status = $s['status'] ?? '';
        if (!in_array($status, ['approved', 'expired'])) continue;
        if (empty($s['approved_at'])) continue;

        $days = DB::daysUntilExpiry($s['approved_at'], 1);
        if ($days === null) continue;
        $checked++;

        if ($status === 'approved' && in_array($days, [30, 7, 1])) {
            try {
                send_renewal_reminder($s, $days, 'student');
                $reminded++;
                echo "  [REMINDER] {$s['student_id']} — {$days} days left\n";
            } catch (Exception $e) {
                echo "  [EMAIL ERROR] {$s['student_id']}: {$e->getMessage()}\n";
            }
        } elseif ($status === 'approved' && $days <= 0) {
            DB::updateOne('student_members', $s['_id'], [
                'status'     => 'expired',
                'expired_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
            $user = DB::findOne('users', 'email', $s['email'] ?? '');
            if ($user) {
                DB::updateOne('users', $user['_id'], ['status' => 'inactive']);
            }
            echo "  [EXPIRED] {$s['student_id']} — {$s['fullname']}\n";
        } elseif ($status === 'expired' && $days <= -30) {
            $existing = DB::findOne('renewal_queue', 'member_id', $s['student_id'] ?? '');
            if (!$existing) {
                DB::insert('renewal_queue', [
                    'member_id'   => $s['student_id'],
                    'member_type' => 'student',
                    'member_name' => $s['fullname'] ?? '',
                    'email'       => $s['email'] ?? '',
                    'expired_at'  => $s['expired_at'] ?? '',
                    'status'      => 'pending_decision',
                    'queued_at'   => gmdate('Y-m-d\TH:i:s\Z'),
                    'decision'    => '',
                    'decided_by'  => '',
                    'decided_at'  => '',
                    'remarks'     => '',
                ]);
                echo "  [RENEWAL_QUEUE] {$s['student_id']} — routed to superadmin for decision\n";
            }
        }
    }
    echo "  Student: checked $checked, reminded $reminded\n";
}

// ── Execute ────────────────────────────────────────────────────────
checkPrimaryRenewals();
checkStudentRenewals();

echo "[" . date('Y-m-d H:i:s') . "] Scheduler complete.\n";
