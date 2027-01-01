<?php
// =========================================================================
//  cron/cron_executive_brief.php — Weekly AI Executive Brief (cPanel Cron)
//  Emails Module 10 ai_build_executive_report() to Founder & Super Admins.
//  Usage (CLI):  php cron_executive_brief.php [--dry-run]
//  cPanel Cron:  0 8 * * 1  /usr/local/bin/php /home/USER/public_html/backend-php/cron/cron_executive_brief.php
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
require_once __DIR__ . '/../aisu_ai_engine.php';

$opts = $isCli ? getopt('', ['dry-run']) : [];
$dryRun = $isCli ? array_key_exists('dry-run', $opts) : (($_GET['dry_run'] ?? '0') === '1');

$brief = ai_build_executive_report();
$admins = DB::query("SELECT email, name FROM users WHERE (role = 'super_admin' OR is_founder = 1) AND status = 'active'");
$emails = array_values(array_filter(array_column($admins, 'email'), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));

$sent = false;
if (!$dryRun && $emails && smtp_is_configured()) {
    $html = base_template('Weekly Executive Operations Brief', '<pre style="font-family:monospace;white-space:pre-wrap;font-size:13px;line-height:1.5;">' . htmlspecialchars($brief['report_text']) . '</pre>');
    $sent = send_email($emails, 'AISU4India Weekly Executive Brief — ' . gmdate('d M Y'), $html);
}

echo json_encode([
    'success' => true,
    'data'    => ['dry_run' => $dryRun, 'smtp_ready' => smtp_is_configured(), 'recipients_count' => count($emails), 'sent' => $sent, 'metrics' => $brief['metrics']],
    'message' => $dryRun ? 'Executive brief dry run complete.' : ($sent ? 'Executive brief emailed.' : 'Not sent (SMTP not configured or no recipients).'),
], JSON_PRETTY_PRINT) . PHP_EOL;
