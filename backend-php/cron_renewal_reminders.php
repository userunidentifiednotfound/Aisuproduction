<?php
// =============================================================
//  cron_renewal_reminders.php — Daily Membership Renewal Reminders
//  Run via cPanel Cron: php /path/to/backend-php/cron_renewal_reminders.php
//  Milestones: 30, 7, 3, 2, 1 days before expiry_date
// =============================================================
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/utils.php';
if (is_file(__DIR__ . '/email_service.php')) require_once __DIR__ . '/email_service.php';

$res = run_renewal_reminders();
echo json_encode(['success' => true, 'data' => $res], JSON_PRETTY_PRINT) . PHP_EOL;
