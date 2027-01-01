<?php
// =========================================================================
//  cron/cron_renewals.php — Automated Membership Renewal Reminders (cPanel)
//  Sends reminders at 30, 7, and 1 day(s) before expiry (deduplicated).
//  Usage (CLI):  php cron_renewals.php [--dry-run]
//  cPanel Cron:  0 8 * * *  /usr/local/bin/php /home/USER/public_html/backend-php/cron/cron_renewals.php
// =========================================================================

$isCli = (PHP_SAPI === 'cli');
if (!$isCli) {
    $expected = getenv('CRON_SECRET') ?: '';
    $provided = (string)($_GET['token'] ?? '');
    if ($expected === '' || !hash_equals($expected, $provided)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'CLI or valid CRON_SECRET required.']);
        exit;
    }
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../email_service.php';

DB::execute("CREATE TABLE IF NOT EXISTS renewal_reminders_sent (
    _id         VARCHAR(64) PRIMARY KEY,
    member_type VARCHAR(20) NOT NULL,
    member_id   VARCHAR(64) NOT NULL,
    days_before INT         NOT NULL,
    expiry_date DATE        NOT NULL,
    sent_at     DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uidx_rrs (member_type, member_id, days_before, expiry_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$opts = $isCli ? getopt('', ['dry-run']) : [];
$dryRun = $isCli ? array_key_exists('dry-run', $opts) : (($_GET['dry_run'] ?? '0') === '1');
$windows = [30, 7, 1];
$found = 0; $sent = 0; $skipped = 0;

foreach ($windows as $dLeft) {
    $targetDate = gmdate('Y-m-d', strtotime("+{$dLeft} days"));
    $pmRows = DB::query("SELECT * FROM primary_members WHERE app_status = 'approved' AND COALESCE(renewal_status,'active') IN ('active','renewed') AND expiry_date = ?", [$targetDate]);
    $smRows = DB::query("SELECT * FROM student_members WHERE status = 'approved' AND expiry_date = ?", [$targetDate]);

    foreach ([['primary', $pmRows], ['student', $smRows]] as [$type, $rows]) {
        foreach ($rows as $row) {
            $mid = ($type === 'primary') ? ($row['member_id'] ?: $row['_id']) : ($row['student_id'] ?: $row['_id']);
            $dup = DB::queryFirst("SELECT _id FROM renewal_reminders_sent WHERE member_type = ? AND member_id = ? AND days_before = ? AND expiry_date = ?", [$type, $mid, $dLeft, $targetDate]);
            if ($dup) { $skipped++; continue; }
            $found++;
            if ($dryRun || !smtp_is_configured()) continue;
            send_renewal_reminder($row, $dLeft, $type);
            DB::insert('renewal_reminders_sent', [
                'member_type' => $type, 'member_id' => $mid, 'days_before' => $dLeft, 'expiry_date' => $targetDate,
            ]);
            $sent++;
        }
    }
}

echo json_encode([
    'success' => true,
    'data'    => ['dry_run' => $dryRun, 'smtp_ready' => smtp_is_configured(), 'matched' => $found, 'sent' => $sent, 'already_sent' => $skipped],
    'message' => $dryRun ? 'Renewal reminder dry run complete.' : "Processed $found reminder(s), sent $sent.",
], JSON_PRETTY_PRINT) . PHP_EOL;
