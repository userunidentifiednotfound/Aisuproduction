<?php
// =========================================================================
//  cron/cron_digest.php — Automated Updates Digest Emailer (cPanel Cron)
//  Sends new Announcements, Press Releases, Active Events & Internships
//  to active newsletter subscribers.
//  Usage (CLI):  php cron_digest.php [--days=7] [--limit=200] [--dry-run]
//  cPanel Cron:  0 9 * * 1  /usr/local/bin/php /home/USER/public_html/backend-php/cron/cron_digest.php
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

$opts = $isCli ? getopt('', ['days::', 'limit::', 'dry-run']) : [];
$days = max(1, min(90, intval($opts['days'] ?? ($_GET['days'] ?? 7))));
$limit = max(1, min(1000, intval($opts['limit'] ?? ($_GET['limit'] ?? 200))));
$dryRun = $isCli ? array_key_exists('dry-run', $opts) : (($_GET['dry_run'] ?? '0') === '1');
$since = gmdate('Y-m-d H:i:s', time() - ($days * 86400));

$ann  = DB::query("SELECT title, type, created_at FROM announcements WHERE created_at >= ? ORDER BY created_at DESC LIMIT 10", [$since]);
$prs  = DB::query("SELECT title, type, created_at FROM press_releases WHERE created_at >= ? ORDER BY created_at DESC LIMIT 10", [$since]);
$evs  = DB::query("SELECT event_id, title, is_free, fee_amount, registration_end FROM events WHERE status IN ('active','approved') AND created_at >= ? ORDER BY created_at DESC LIMIT 10", [$since]);
$ints = DB::query("SELECT title, domain, duration FROM internship_programs WHERE status IN ('active','approved') AND created_at >= ? ORDER BY created_at DESC LIMIT 10", [$since]);

$totalItems = count($ann) + count($prs) + count($evs) + count($ints);
$subs = DB::query("SELECT email, name FROM newsletter_subscriptions WHERE COALESCE(status,'active') = 'active' LIMIT $limit");

$summary = [
    'dry_run'      => $dryRun,
    'since'        => $since,
    'days'         => $days,
    'items'        => ['announcements' => count($ann), 'press_releases' => count($prs), 'events' => count($evs), 'internships' => count($ints)],
    'subscribers'  => count($subs),
    'sent'         => 0,
    'smtp_ready'   => smtp_is_configured(),
];

if ($totalItems === 0 || count($subs) === 0 || $dryRun || !smtp_is_configured()) {
    echo json_encode(['success' => true, 'data' => $summary, 'message' => $dryRun ? 'Dry run complete (no emails sent).' : ($totalItems === 0 ? 'No new updates to mail.' : (count($subs) === 0 ? 'No active subscribers.' : 'SMTP not configured yet.'))], JSON_PRETTY_PRINT) . PHP_EOL;
    exit;
}

$lines = [];
if ($evs)  { $lines[] = "<h3>Active Events &amp; Competitions</h3><ul>" . implode('', array_map(fn($e) => "<li><strong>" . htmlspecialchars($e['title']) . "</strong> (" . (intval($e['is_free']??1)?'Free':'₹'.$e['fee_amount']) . ")</li>", $evs)) . "</ul>"; }
if ($prs)  { $lines[] = "<h3>Press Releases &amp; Circulars</h3><ul>" . implode('', array_map(fn($p) => "<li>" . htmlspecialchars($p['title']) . "</li>", $prs)) . "</ul>"; }
if ($ann)  { $lines[] = "<h3>Announcements</h3><ul>" . implode('', array_map(fn($a) => "<li>" . htmlspecialchars($a['title']) . "</li>", $ann)) . "</ul>"; }
if ($ints) { $lines[] = "<h3>Internship Opportunities</h3><ul>" . implode('', array_map(fn($i) => "<li><strong>" . htmlspecialchars($i['title']) . "</strong> (" . htmlspecialchars($i['domain']??'') . ")</li>", $ints)) . "</ul>"; }
$html = base_template('AISU4India Updates Digest', '<p>Here are the latest updates from the past ' . $days . ' day(s):</p>' . implode('', $lines) . '<p>Visit <a href="https://aisu4india.in">aisu4india.in</a> for full details.</p>');

foreach ($subs as $s) {
    $email = trim((string)($s['email'] ?? ''));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
    if (send_email([$email], "AISU4India Updates Digest — Last $days Days", $html)) $summary['sent']++;
}
echo json_encode(['success' => true, 'data' => $summary, 'message' => "Digest processed: {$summary['sent']} sent."], JSON_PRETTY_PRINT) . PHP_EOL;
