<?php
// =============================================================
//  cron/process_email_queue.php — Send due Email Center mails
//
//  Run by cron/Task Scheduler, for example every 10 minutes:
//    */10 * * * * php /path/to/backend-php/cron/process_email_queue.php
//  or daily at 00:10 IST to send the next day's scheduled mails.
//
//  It respects the daily global limit, the Email Center panel limit
//  and each sender's daily limit. Safe to run often.
// =============================================================

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../email_service.php';

if (!class_exists('DB')) {
    fwrite(STDERR, "DB helper not loaded\n");
    exit(1);
}

$maxBatches = isset($argv[1]) ? max(1, (int)$argv[1]) : 20; // each batch sends up to 25 mails
$total = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'deferred' => 0];

for ($i = 0; $i < $maxBatches; $i++) {
    $res = email_outbox_process(25);
    if (!empty($res['busy'])) break;
    $total['processed'] += (int)($res['processed'] ?? 0);
    $total['sent']      += (int)($res['sent'] ?? 0);
    $total['failed']    += (int)($res['failed'] ?? 0);
    $total['deferred']  += (int)($res['deferred'] ?? 0);
    if ((int)($res['processed'] ?? 0) === 0) break;
    if (!empty($res['quota_stop'])) break;
}

echo json_encode([
    'success' => true,
    'time'    => gmdate('c'),
    'totals'  => $total,
    'quota'   => email_quota_snapshot(),
], JSON_PRETTY_PRINT) . PHP_EOL;
