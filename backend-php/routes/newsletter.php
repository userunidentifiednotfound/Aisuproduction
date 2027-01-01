<?php
// =============================================================
//  routes/newsletter.php — Newsletter Subscriptions + Broadcasts
//  API prefix: /api/newsletter
//  Public: subscribe. Super Admin: list, broadcasts, send test,
//  queue broadcast, process queue in batches.
// =============================================================

$path   = $GLOBALS['SUB_PATH'] ?? '/';
$method = $GLOBALS['METHOD'] ?? 'GET';
if ($path === '') $path = '/';

function newsletter_active_where(): string {
    return "status NOT IN ('unsubscribed', 'bounced', 'disabled')";
}

function newsletter_claims_name(array $claims): string {
    $name = trim((string)($claims['name'] ?? ''));
    if ($name !== '') return $name;
    $user = DB::findById('users', (string)($claims['sub'] ?? ''));
    return trim((string)($user['name'] ?? $user['email'] ?? 'Super Admin'));
}

// ── SUBSCRIBE (Public) ───────────────────────────────────────
if ($path === '/subscribe' && $method === 'POST') {
    $data = get_request_data();
    $missing = validate_required($data, ['email']);
    if ($missing) err('Missing: ' . implode(', ', $missing));

    $email = strtolower(trim((string)$data['email']));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) err('Invalid email address');
    $name = trim((string)($data['name'] ?? ''));
    if (mb_strlen($name) > 255) err('Name is too long.');

    $existing = DB::findOne('newsletter_subscriptions', 'email', $email);
    if ($existing) {
        if (strtolower((string)($existing['status'] ?? '')) !== 'active') {
            DB::updateOne('newsletter_subscriptions', (string)$existing['_id'], ['status' => 'active']);
        }
        ok(['ref' => $existing['_id']], 'Already subscribed');
    }

    $doc = DB::insert('newsletter_subscriptions', [
        '_id'        => DB::makeId(),
        'email'      => $email,
        'name'       => $name,
        'status'     => 'active',
        'created_at' => gmdate('Y-m-d H:i:s'),
    ]);

    ok(['ref' => $doc['_id']], 'Subscribed successfully!', 201);
}

// ── LIST SUBSCRIBERS (Admin) ─────────────────────────────────
if ($path === '/' && $method === 'GET') {
    require_super_admin();
    $rows = DB::query("SELECT * FROM newsletter_subscriptions ORDER BY created_at DESC LIMIT 2000");
    ok($rows);
}

// ── BROADCAST SUMMARY + HISTORY (Admin) ──────────────────────
if ($path === '/broadcasts' && $method === 'GET') {
    require_super_admin();
    require_once __DIR__ . '/../email_service.php';
    $total = (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM newsletter_subscriptions")['c'] ?? 0);
    $active = (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM newsletter_subscriptions WHERE " . newsletter_active_where())['c'] ?? 0);
    $broadcasts = DB::query("SELECT * FROM newsletter_broadcasts ORDER BY created_at DESC LIMIT 25");
    ok([
        'subscribers_total'  => $total,
        'subscribers_active' => $active,
        'broadcasts'         => $broadcasts,
        'smtp_configured'    => smtp_is_configured(),
    ]);
}

// ── SEND TEST OR QUEUE BROADCAST (Admin) ─────────────────────
if ($path === '/broadcast' && $method === 'POST') {
    $claims = require_super_admin();
    require_once __DIR__ . '/../email_service.php';
    $data = get_request_data();

    $subject = trim(str_replace(["\r", "\n"], ' ', (string)($data['subject'] ?? '')));
    $body = trim((string)($data['body'] ?? ''));
    if (mb_strlen($subject) < 3 || mb_strlen($subject) > 180) {
        err('Subject must be between 3 and 180 characters.');
    }
    if (mb_strlen($body) < 10 || mb_strlen($body) > 20000) {
        err('Message must be between 10 and 20000 characters.');
    }
    if (!smtp_is_configured()) {
        err('Email delivery is not configured on this server. Set SMTP_HOST, SMTP_USER and SMTP_PASS in backend-php/.env.', 503);
    }

    // Test email: send one copy and do not create a broadcast record.
    $testEmail = strtolower(trim((string)($data['test_email'] ?? '')));
    if ($testEmail !== '') {
        if (!filter_var($testEmail, FILTER_VALIDATE_EMAIL)) err('Test email address is invalid.');
        $sent = send_broadcast_email($testEmail, $subject, $body);
        audit_log('newsletter_test_sent', 'newsletter_broadcasts', 'test',
            ($sent ? 'Sent test to ' : 'Failed test to ') . $testEmail, $claims);
        if (!$sent) err('Test email could not be sent. Check the SMTP settings and server error log.', 502);
        ok(['test_email' => $testEmail, 'sent' => true], 'Test email sent to ' . $testEmail);
    }

    // Snapshot active subscribers into a per-recipient queue.
    $subs = DB::query("SELECT email, name FROM newsletter_subscriptions WHERE " . newsletter_active_where() . " ORDER BY created_at ASC");
    $seen = [];
    $recipients = [];
    foreach ($subs as $s) {
        $email = strtolower(trim((string)($s['email'] ?? '')));
        if ($email === '' || isset($seen[$email]) || !filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
        $seen[$email] = true;
        $recipients[] = ['email' => $email, 'name' => mb_substr(trim((string)($s['name'] ?? '')), 0, 255)];
    }
    if (!$recipients) err('No active subscribers to send to.', 400);

    $broadcastId = DB::makeId();
    $now = gmdate('Y-m-d H:i:s');
    $total = count($recipients);

    DB::insert('newsletter_broadcasts', [
        '_id'              => $broadcastId,
        'subject'          => $subject,
        'body'             => $body,
        'status'           => 'sending',
        'total_recipients' => $total,
        'sent_count'       => 0,
        'failed_count'     => 0,
        'created_by'       => (string)($claims['sub'] ?? ''),
        'created_by_name'  => newsletter_claims_name($claims),
        'created_at'       => $now,
    ]);

    // Bulk-insert recipients in chunks of 100 for speed.
    foreach (array_chunk($recipients, 100) as $chunk) {
        $ph = [];
        $params = [];
        foreach ($chunk as $r) {
            $ph[] = '(?, ?, ?, ?, ?, ?, ?)';
            array_push($params, DB::makeId(), $broadcastId, $r['email'], $r['name'], 'pending', '', $now);
        }
        DB::execute(
            'INSERT INTO newsletter_broadcast_recipients (_id, broadcast_id, email, name, status, error, created_at) VALUES ' . implode(', ', $ph),
            $params
        );
    }

    audit_log('newsletter_broadcast_started', 'newsletter_broadcasts', $broadcastId,
        'Queued for ' . $total . ' subscriber(s): ' . $subject, $claims);

    ok([
        'broadcast_id'     => $broadcastId,
        'status'           => 'sending',
        'total_recipients' => $total,
        'sent_count'       => 0,
        'failed_count'     => 0,
    ], 'Broadcast queued for ' . $total . ' subscriber(s). Sending started.', 201);
}

// ── PROCESS QUEUE IN BATCHES (Admin) ─────────────────────────
if ($path === '/broadcast/process' && $method === 'POST') {
    $claims = require_super_admin();
    require_once __DIR__ . '/../email_service.php';
    $data = get_request_data();
    $broadcastId = trim((string)($data['broadcast_id'] ?? ''));
    if ($broadcastId === '') err('Broadcast ID is required.');
    $broadcast = DB::findById('newsletter_broadcasts', $broadcastId);
    if (!$broadcast) err('Broadcast not found.', 404);

    $limit = (int)($data['limit'] ?? 10);
    if ($limit < 1) $limit = 10;
    if ($limit > 25) $limit = 25;

    if (($broadcast['status'] ?? '') === 'completed') {
        ok([
            'broadcast_id' => $broadcastId,
            'status'       => 'completed',
            'total'        => (int)($broadcast['total_recipients'] ?? 0),
            'sent'         => (int)($broadcast['sent_count'] ?? 0),
            'failed'       => (int)($broadcast['failed_count'] ?? 0),
            'pending'      => 0,
            'processed'    => 0,
        ], 'Broadcast already completed.');
    }

    // Prevent two workers from sending the same recipient at the same time.
    $lockKey = 'aisu_newsletter_' . substr(md5($broadcastId), 0, 24);
    $lock = DB::queryFirst('SELECT GET_LOCK(?, 0) AS locked', [$lockKey]);
    if ((int)($lock['locked'] ?? 0) !== 1) {
        err('This broadcast is already being processed. Please wait and try again.', 409);
    }

    try {
        $pending = DB::query(
            "SELECT * FROM newsletter_broadcast_recipients WHERE broadcast_id = ? AND status = 'pending' ORDER BY created_at ASC, _id ASC LIMIT " . $limit,
            [$broadcastId]
        );
        $processed = 0;
        foreach ($pending as $recipient) {
            $sent = send_broadcast_email((string)$recipient['email'], (string)$broadcast['subject'], (string)$broadcast['body']);
            if ($sent) {
                DB::execute(
                    "UPDATE newsletter_broadcast_recipients SET status = 'sent', sent_at = ?, error = '' WHERE _id = ?",
                    [gmdate('Y-m-d H:i:s'), $recipient['_id']]
                );
            } else {
                DB::execute(
                    "UPDATE newsletter_broadcast_recipients SET status = 'failed', error = ? WHERE _id = ?",
                    ['Email delivery failed', $recipient['_id']]
                );
            }
            $processed++;
        }

        $counts = DB::queryFirst(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent,
                    SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending
             FROM newsletter_broadcast_recipients WHERE broadcast_id = ?",
            [$broadcastId]
        ) ?: ['total' => 0, 'sent' => 0, 'failed' => 0, 'pending' => 0];
        $total = (int)($counts['total'] ?? 0);
        $sentCount = (int)($counts['sent'] ?? 0);
        $failedCount = (int)($counts['failed'] ?? 0);
        $pendingCount = (int)($counts['pending'] ?? 0);
        $done = $pendingCount === 0;
        $status = $done ? 'completed' : 'sending';

        DB::execute(
            "UPDATE newsletter_broadcasts SET sent_count = ?, failed_count = ?, status = ?, completed_at = ? WHERE _id = ?",
            [$sentCount, $failedCount, $status, $done ? gmdate('Y-m-d H:i:s') : null, $broadcastId]
        );

        if ($done && empty($broadcast['completed_at'])) {
            audit_log('newsletter_broadcast_completed', 'newsletter_broadcasts', $broadcastId,
                'Sent: ' . $sentCount . ', Failed: ' . $failedCount . ' — ' . ($broadcast['subject'] ?? ''), $claims);
        }

        ok([
            'broadcast_id' => $broadcastId,
            'status'       => $status,
            'total'        => $total,
            'sent'         => $sentCount,
            'failed'       => $failedCount,
            'pending'      => $pendingCount,
            'processed'    => $processed,
        ], $done ? 'Broadcast completed.' : 'Batch processed.');
    } finally {
        try { DB::queryFirst('SELECT RELEASE_LOCK(?) AS released', [$lockKey]); } catch (Throwable $e) {}
    }
}

err('Endpoint not found', 404);
