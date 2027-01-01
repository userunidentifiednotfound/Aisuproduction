<?php
// =============================================================
//  routes/email_center.php — Email Center (campaigns, senders,
//  daily limits, queue, logs & analytics)
//  API prefix: /api/email-center
// =============================================================

require_once __DIR__ . '/../email_service.php';

$path   = $GLOBALS['SUB_PATH'] ?? '/';
$method = $GLOBALS['METHOD'] ?? 'GET';
if ($path === '') $path = '/';
email_engine_ensure_tables();

// ── Helpers ──────────────────────────────────────────────────
function ec_claims(bool $superOnly = false): array {
    if ($superOnly) return require_super_admin();
    $c = require_auth();
    if (!in_array((string)($c['role'] ?? ''), ['super_admin', 'org_member'], true)) err('Access denied', 403);
    return $c;
}

function ec_ist_local(?string $utc): string {
    if (!$utc) return '';
    try {
        $d = new DateTime($utc, new DateTimeZone('UTC'));
        $d->setTimezone(email_ist_tz());
        return $d->format('Y-m-d H:i:s');
    } catch (Throwable $e) { return (string)$utc; }
}

function ec_input_date_to_utc(string $value): string {
    $value = trim($value);
    if ($value === '') return '';
    try {
        $d = new DateTime($value, email_ist_tz());
        return gmdate('Y-m-d H:i:s', $d->getTimestamp());
    } catch (Throwable $e) { return ''; }
}

function ec_upsert_setting(string $key, string $value, string $userId): void {
    DB::execute(
        "INSERT INTO org_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = ?, updated_by = ?",
        [$key, $value, $userId, $value, $userId]
    );
}

function ec_normalize_default_sender(): void {
    try {
        $rows = email_get_senders(false);
        $active = array_values(array_filter($rows, fn($r) => (int)($r['is_active'] ?? 0) === 1));
        if (!$active) return;
        $hasDefault = false;
        foreach ($active as $r) if ((int)($r['is_default'] ?? 0) === 1) { $hasDefault = true; break; }
        if (!$hasDefault) {
            DB::execute("UPDATE email_senders SET is_default = 0");
            DB::execute("UPDATE email_senders SET is_default = 1 WHERE _id = ?", [$active[0]['_id']]);
        }
    } catch (Throwable $e) {}
}

function ec_parse_email_list($raw): array {
    $items = is_array($raw) ? $raw : preg_split('/[,;\r\n]+/', (string)$raw);
    $out = [];
    foreach ($items as $item) {
        $item = trim((string)$item);
        if ($item === '') continue;
        if (filter_var($item, FILTER_VALIDATE_EMAIL)) $out[] = $item;
    }
    return array_values(array_unique($out));
}

/**
 * Resolve an audience type to a list of ['email' => ..., 'name' => ...]
 */
function email_resolve_audience(string $type, array $p): array {
    $type = strtolower(trim($type));
    $state = trim((string)($p['state'] ?? ''));
    $district = trim((string)($p['district'] ?? ''));
    $rows = [];
    $seen = [];
    $summary = '';
    $addRows = function (array $list, string $emailKey = 'email', string $nameKey = 'name') use (&$rows, &$seen) {
        foreach ($list as $r) {
            $e = strtolower(trim((string)($r[$emailKey] ?? '')));
            if ($e === '' || isset($seen[$e]) || !filter_var($e, FILTER_VALIDATE_EMAIL)) continue;
            $seen[$e] = true;
            $name = trim((string)($r[$nameKey] ?? ''));
            $first = '';
            if ($name !== '') { $parts = preg_split('/\s+/', $name); $first = (string)($parts[0] ?? $name); }
            $userId = '';
            foreach (['userid', 'user_id', 'member_id', 'student_id', 'registration_id', 'institute_code'] as $idKey) {
                if (!empty($r[$idKey])) { $userId = (string)$r[$idKey]; break; }
            }
            if ($userId === '' && !empty($r['_id'])) $userId = (string)$r['_id'];
            $rows[] = array_merge($r, [
                'email' => $e,
                'name' => $name,
                'firstname' => $first,
                'userid' => $userId,
                'mobile' => trim((string)($r['mobile'] ?? '')),
                'role' => trim((string)($r['role'] ?? '')),
                'state' => trim((string)($r['state'] ?? '')),
                'district' => trim((string)($r['district'] ?? '')),
                'institution' => trim((string)($r['institution'] ?? $r['institution_name'] ?? '')),
            ]);
        }
    };

    try {
        switch ($type) {
            case 'custom':
                $emails = email_resolve_custom($p['emails'] ?? ($p['custom_emails'] ?? ''));
                foreach ($emails as &$ce) {
                    try {
                        $u = DB::queryFirst("SELECT _id, name, role, mobile, state, district, institution FROM users WHERE LOWER(email) = ? LIMIT 1", [strtolower((string)$ce['email'])]);
                        if ($u) {
                            if (empty($ce['name'])) $ce['name'] = (string)($u['name'] ?? '');
                            $ce['userid'] = (string)($u['_id'] ?? '');
                            $ce['role'] = (string)($u['role'] ?? '');
                            $ce['mobile'] = (string)($u['mobile'] ?? '');
                            $ce['state'] = (string)($u['state'] ?? '');
                            $ce['district'] = (string)($u['district'] ?? '');
                            $ce['institution'] = (string)($u['institution'] ?? '');
                        }
                    } catch (Throwable $e) {}
                }
                unset($ce);
                $addRows($emails, 'email', 'name');
                $summary = 'Custom email list (' . count($emails) . ')';
                break;

            case 'old_participants':
                $list = DB::query("SELECT participant_email AS email, MAX(participant_name) AS name, MAX(user_id) AS userid, MAX(participant_mobile) AS mobile, MAX(state) AS state, MAX(institution_name) AS institution FROM event_registrations WHERE participant_email IS NOT NULL AND participant_email <> '' GROUP BY participant_email");
                $addRows($list);
                $summary = 'All old event participants';
                break;

            case 'event_participants':
            case 'event_earlier_participants':
                $eventId = trim((string)($p['event_id'] ?? ''));
                $compId  = trim((string)($p['comp_id'] ?? ''));
                $sql = "SELECT participant_email AS email, MAX(participant_name) AS name, MAX(user_id) AS userid, MAX(participant_mobile) AS mobile, MAX(state) AS state, MAX(institution_name) AS institution FROM event_registrations WHERE participant_email IS NOT NULL AND participant_email <> ''";
                $params = [];
                if ($eventId !== '') { $sql .= " AND event_id = ?"; $params[] = $eventId; }
                if ($compId !== '') { $sql .= " AND comp_id = ?"; $params[] = $compId; }
                $sql .= " GROUP BY participant_email";
                $addRows(DB::query($sql, $params));
                $summary = 'Event participants' . ($eventId !== '' ? (' — ' . ec_event_label($eventId)) : ' (all events)') . ($compId !== '' ? (' / ' . ec_comp_label($compId)) : '');
                break;

            case 'colleges':
                $sql = "SELECT email, institute_name AS name, institute_code AS userid, office_contact AS mobile, state, district, institute_name AS institution FROM colleges WHERE email IS NOT NULL AND email <> ''";
                $params = [];
                if ($state !== '') { $sql .= " AND state = ?"; $params[] = $state; }
                if ($district !== '') { $sql .= " AND district = ?"; $params[] = $district; }
                $addRows(DB::query($sql, $params));
                $summary = 'Colleges / Institutions' . ($state !== '' ? (' — ' . $state . ($district !== '' ? (' / ' . $district) : '')) : ' (all)');
                break;

            case 'primary_members':
                $status = trim((string)($p['status'] ?? 'approved'));
                $sql = "SELECT email, fullname AS name, COALESCE(NULLIF(member_id,''), _id) AS userid, mobile, state, district, institution FROM primary_members WHERE email IS NOT NULL AND email <> ''";
                $params = [];
                if ($status !== '' && $status !== 'all') { $sql .= " AND app_status = ?"; $params[] = $status; }
                if ($state !== '') { $sql .= " AND state = ?"; $params[] = $state; }
                if ($district !== '') { $sql .= " AND district = ?"; $params[] = $district; }
                $addRows(DB::query($sql, $params));
                $summary = 'Primary members' . ($status !== '' && $status !== 'all' ? (' — ' . $status) : '') . ec_juri_suffix($state, $district);
                break;

            case 'student_members':
            case 'student':
                $status = trim((string)($p['status'] ?? 'approved'));
                $sql = "SELECT email, fullname AS name, COALESCE(NULLIF(student_id,''), _id) AS userid, mobile, state, district, institution FROM student_members WHERE email IS NOT NULL AND email <> ''";
                $params = [];
                if ($status !== '' && $status !== 'all') { $sql .= " AND status = ?"; $params[] = $status; }
                if ($state !== '') { $sql .= " AND state = ?"; $params[] = $state; }
                if ($district !== '') { $sql .= " AND district = ?"; $params[] = $district; }
                $addRows(DB::query($sql, $params));
                $summary = 'Student members' . ($status !== '' && $status !== 'all' ? (' — ' . $status) : '') . ec_juri_suffix($state, $district);
                break;

            case 'org_members':
            case 'organization_members':
            case 'all_organization_members':
                $status = trim((string)($p['status'] ?? 'active'));
                $level = trim((string)($p['designation_level'] ?? ''));
                $desig = trim((string)($p['designation'] ?? ''));
                $sql = "SELECT _id AS userid, email, name, mobile, role, state, district, institution FROM users WHERE role = 'org_member' AND email IS NOT NULL AND email <> ''";
                $params = [];
                if ($status !== '' && $status !== 'all') { $sql .= " AND status = ?"; $params[] = $status; }
                if ($level !== '') { $sql .= " AND designation_level = ?"; $params[] = $level; }
                if ($desig !== '') { $sql .= " AND designation = ?"; $params[] = $desig; }
                if ($state !== '') { $sql .= " AND state = ?"; $params[] = $state; }
                if ($district !== '') { $sql .= " AND district = ?"; $params[] = $district; }
                $addRows(DB::query($sql, $params));
                $summary = 'Organization members' . ($level !== '' ? (' — ' . ucfirst($level) . ' level') : '') . ($desig !== '' ? (' — ' . $desig) : '') . ec_juri_suffix($state, $district);
                break;

            case 'general_users':
            case 'users':
                $status = trim((string)($p['status'] ?? 'active'));
                $sql = "SELECT _id AS userid, email, name, mobile, role, state, district, institution FROM users WHERE role = 'user' AND email IS NOT NULL AND email <> ''";
                $params = [];
                if ($status !== '' && $status !== 'all') { $sql .= " AND status = ?"; $params[] = $status; }
                if ($state !== '') { $sql .= " AND state = ?"; $params[] = $state; }
                if ($district !== '') { $sql .= " AND district = ?"; $params[] = $district; }
                $addRows(DB::query($sql, $params));
                $summary = 'General users' . ($status !== '' && $status !== 'all' ? (' — ' . $status) : '') . ec_juri_suffix($state, $district);
                break;

            case 'all_members':
                $pm = DB::query("SELECT email, fullname AS name, COALESCE(NULLIF(member_id,''), _id) AS userid, mobile, state, district, institution FROM primary_members WHERE email IS NOT NULL AND email <> '' AND app_status = 'approved'");
                $sm = DB::query("SELECT email, fullname AS name, COALESCE(NULLIF(student_id,''), _id) AS userid, mobile, state, district, institution FROM student_members WHERE email IS NOT NULL AND email <> '' AND status = 'approved'");
                $addRows($pm); $addRows($sm);
                $summary = 'All approved members (primary + student)';
                break;

            case 'newsletter':
            case 'newsletter_subscribers':
                $list = DB::query("SELECT email, name FROM newsletter_subscriptions WHERE status NOT IN ('unsubscribed','bounced','disabled') AND email IS NOT NULL AND email <> ''");
                $addRows($list);
                $summary = 'Active newsletter subscribers';
                break;

            default:
                return ['recipients' => [], 'count' => 0, 'summary' => 'Unknown audience type'];
        }
    } catch (Throwable $e) {
        error_log('audience resolve: ' . $e->getMessage());
        return ['recipients' => [], 'count' => 0, 'summary' => 'Could not resolve audience: ' . $e->getMessage()];
    }

    return ['recipients' => $rows, 'count' => count($rows), 'summary' => $summary];
}

function email_resolve_custom($raw): array {
    $items = is_array($raw) ? $raw : preg_split('/[,;\r\n]+/', (string)$raw);
    $out = [];
    $seen = [];
    foreach ($items as $item) {
        $item = trim((string)$item);
        if ($item === '') continue;
        $name = '';
        $email = $item;
        if (preg_match('/^(.*?)<\s*([^>]+)\s*>$/', $item, $m)) {
            $name = trim($m[1], " \t\"'");
            $email = trim($m[2]);
        }
        $email = strtolower($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || isset($seen[$email])) continue;
        $seen[$email] = true;
        $out[] = ['email' => $email, 'name' => mb_substr($name, 0, 200)];
    }
    return $out;
}

function ec_event_label(string $eventId): string {
    try {
        $r = DB::queryFirst("SELECT title FROM events WHERE event_id = ? LIMIT 1", [$eventId]);
        return (string)($r['title'] ?? $eventId);
    } catch (Throwable $e) { return $eventId; }
}
function ec_comp_label(string $compId): string {
    try {
        $r = DB::queryFirst("SELECT title FROM competitions WHERE comp_id = ? LIMIT 1", [$compId]);
        return (string)($r['title'] ?? $compId);
    } catch (Throwable $e) { return $compId; }
}
function ec_juri_suffix(string $state, string $district): string {
    if ($state === '' && $district === '') return ' (all jurisdictions)';
    return ' — ' . trim($state . ($district !== '' ? (' / ' . $district) : ''));
}

function ec_parse_audience_params($raw): array {
    if (is_array($raw)) return $raw;
    $decoded = json_decode((string)$raw, true);
    return is_array($decoded) ? $decoded : [];
}

function ec_audience_label(string $type): string {
    $map = [
        'custom' => 'Custom email addresses',
        'old_participants' => 'All old participants',
        'event_participants' => 'Event participants (selected / earlier)',
        'event_earlier_participants' => 'Event earlier participants',
        'colleges' => 'Colleges / Institutions',
        'primary_members' => 'Primary members',
        'student_members' => 'Student members',
        'org_members' => 'Organization members',
        'all_organization_members' => 'All organization members',
        'general_users' => 'General users',
        'all_members' => 'All approved members',
        'newsletter' => 'Newsletter subscribers',
    ];
    return $map[$type] ?? $type;
}

function ec_campaign_row(array $c, bool $withSender = true): array {
    $c['status_label'] = ucwords(str_replace('_', ' ', (string)($c['status'] ?? '')));
    $c['audience_label'] = ec_audience_label((string)($c['audience_type'] ?? ''));
    $c['scheduled_for_ist'] = ec_ist_local($c['scheduled_for'] ?? '');
    $c['next_scheduled_at_ist'] = ec_ist_local($c['next_scheduled_at'] ?? '');
    $c['created_at_ist'] = ec_ist_local($c['created_at'] ?? '');
    $c['approved_at_ist'] = ec_ist_local($c['approved_at'] ?? '');
    $c['completed_at_ist'] = ec_ist_local($c['completed_at'] ?? '');
    $c['attachments_list'] = is_array($c['attachments'] ?? null) ? $c['attachments'] : (json_decode((string)($c['attachments'] ?? '[]'), true) ?: []);
    return $c;
}

// ── GET /overview ────────────────────────────────────────────
if ($path === '/overview' && $method === 'GET') {
    $claims = ec_claims();
    $role = (string)($claims['role'] ?? '');
    $isAdmin = ($role === 'super_admin');
    $uid = (string)($claims['sub'] ?? '');
    $snap = email_quota_snapshot();
    $limits = email_limits();

    $where = $isAdmin ? '' : 'WHERE created_by = ?';
    $params = $isAdmin ? [] : [$uid];
    $statusRows = DB::query("SELECT status, COUNT(*) AS c FROM email_campaigns $where GROUP BY status", $params);
    $statusCounts = [];
    foreach ($statusRows as $r) $statusCounts[(string)$r['status']] = (int)$r['c'];
    $campaignTotal = array_sum($statusCounts);

    $pendingApproval = [];
    if ($isAdmin) {
        $pa = DB::query("SELECT * FROM email_campaigns WHERE status = 'pending_approval' ORDER BY created_at ASC LIMIT 20");
        foreach ($pa as $c) $pendingApproval[] = ec_campaign_row($c);
    }

    $pendingOutbox = DB::queryFirst(
        "SELECT COUNT(*) AS c, MIN(scheduled_for) AS next_at FROM email_outbox WHERE status = 'pending'" . ($isAdmin ? '' : " AND campaign_id IN (SELECT _id FROM email_campaigns WHERE created_by = ?)"),
        $isAdmin ? [] : [$uid]
    ) ?: ['c' => 0, 'next_at' => null];

    $scheduledByDay = DB::query(
        "SELECT DATE(DATE_ADD(scheduled_for, INTERVAL 330 MINUTE)) AS day, COUNT(*) AS c FROM email_outbox WHERE status = 'pending' AND campaign_id <> '' GROUP BY day ORDER BY day ASC LIMIT 14"
    );

    $recentFailed = DB::query(
        "SELECT l._id, l.recipient, l.subject, l.email_type, l.error_message, l.sender_id, l.campaign_id, l.created_at, s.email AS sender_email
         FROM email_logs l LEFT JOIN email_senders s ON BINARY s._id = BINARY l.sender_id
         WHERE l.status = 'failed' ORDER BY l.created_at DESC LIMIT 15"
    );

    $senders = [];
    foreach (email_get_senders($isAdmin ? false : true) as $s) {
        $pub = email_public_sender($s);
        if (!$isAdmin) {
            $senders[] = ['_id' => $pub['_id'], 'email' => $pub['email'], 'from_name' => $pub['from_name'], 'is_default' => $pub['is_default']];
        } else {
            $senders[] = $pub;
        }
    }
    // Also show env fallback sender if no sender rows exist
    if (empty($senders)) {
        $env = email_env_sender();
        $senders[] = [
            '_id' => '', 'email' => $env['email'], 'from_name' => $env['from_name'],
            'smtp_host' => $env['smtp_host'], 'smtp_port' => $env['smtp_port'],
            'is_active' => 1, 'is_default' => 1, 'daily_limit' => 500, 'sent_today' => email_sender_sent_today(''),
            'has_password' => $env['smtp_pass'] !== '', 'env_fallback' => true,
        ];
    }

    $daily = [];
    if ($isAdmin) {
        $tz = email_ist_tz();
        for ($i = 6; $i >= 0; $i--) {
            $d = new DateTime('now', $tz);
            $d->modify("-$i day");
            $ymd = $d->format('Y-m-d');
            [$s, $e] = email_day_bounds($ymd);
            $daily[] = [
                'date'     => $ymd,
                'sent'     => email_count_sent_between($s, $e),
                'failed'   => (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM email_logs WHERE status = 'failed' AND created_at >= ? AND created_at < ?", [$s, $e])['c'] ?? 0),
                'deferred' => (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM email_logs WHERE status = 'deferred' AND created_at >= ? AND created_at < ?", [$s, $e])['c'] ?? 0),
            ];
        }
    }

    ok([
        'role'                 => $role,
        'is_super_admin'       => $isAdmin,
        'quota'                => $snap,
        'limits'               => $limits,
        'status_counts'        => $statusCounts,
        'campaign_total'       => $campaignTotal,
        'pending_approval'     => $pendingApproval,
        'pending_outbox'       => (int)($pendingOutbox['c'] ?? 0),
        'next_scheduled_at'    => ec_ist_local($pendingOutbox['next_at'] ?? ''),
        'scheduled_by_day'     => $scheduledByDay,
        'recent_failed'        => $isAdmin ? $recentFailed : [],
        'senders'              => $senders,
        'daily'                => $daily,
        'smtp_configured'      => email_engine_is_configured(),
        'server_now_ist'       => (new DateTime('now', email_ist_tz()))->format('Y-m-d H:i:s'),
    ]);
}

// ── GET /audience-options ────────────────────────────────────
if ($path === '/audience-options' && $method === 'GET') {
    ec_claims();
    $safe = function (string $sql, array $params = []) {
        try { return DB::query($sql, $params); } catch (Throwable $e) { return []; }
    };
    $events = $safe("SELECT event_id, title, event_date, status FROM events ORDER BY COALESCE(event_date, '1970-01-01') DESC, created_at DESC LIMIT 300");
    $comps = $safe("SELECT comp_id, event_id, title FROM competitions ORDER BY _id DESC LIMIT 800");

    $stateSet = [];
    foreach ([['primary_members', 'state'], ['student_members', 'state'], ['colleges', 'state'], ['users', 'state']] as [$tbl, $col]) {
        $rs = $safe("SELECT DISTINCT `$col` AS s FROM `$tbl` WHERE `$col` IS NOT NULL AND `$col` <> ''");
        foreach ($rs as $r) $stateSet[(string)$r['s']] = true;
    }
    $states = array_keys($stateSet);
    sort($states);

    $desigSet = [];
    $rs = $safe("SELECT DISTINCT designation AS d FROM users WHERE role = 'org_member' AND designation IS NOT NULL AND designation <> ''");
    foreach ($rs as $r) $desigSet[(string)$r['d']] = true;
    $rs2 = $safe("SELECT title AS d FROM designation_catalog WHERE title IS NOT NULL AND title <> ''");
    foreach ($rs2 as $r) $desigSet[(string)$r['d']] = true;
    $designations = array_keys($desigSet);
    sort($designations);

    ok([
        'events'       => $events,
        'competitions' => $comps,
        'states'       => $states,
        'designations' => array_slice($designations, 0, 400),
        'levels'       => ['national', 'state', 'district', 'mandal', 'institutional'],
    ]);
}

// ── POST /audience-count ─────────────────────────────────────
if ($path === '/audience-count' && $method === 'POST') {
    ec_claims();
    $data = get_request_data();
    $type = trim((string)($data['audience_type'] ?? ''));
    if ($type === '') err('Audience type is required.');
    $params = ec_parse_audience_params($data['audience_params'] ?? []);
    $res = email_resolve_audience($type, $params);
    $sample = array_slice($res['recipients'], 0, 10);
    ok([
        'count'       => $res['count'],
        'summary'     => $res['summary'],
        'sample'      => $sample,
        'has_more'    => $res['count'] > count($sample),
    ]);
}

// ── GET /settings ────────────────────────────────────────────
if ($path === '/settings' && $method === 'GET') {
    ec_claims(true);
    $limits = email_limits();
    ok([
        'email_global_daily_limit' => $limits['global'],
        'email_panel_daily_limit'  => $limits['panel'],
    ]);
}

// ── PUT/POST /settings ───────────────────────────────────────
if ($path === '/settings' && in_array($method, ['PUT', 'POST'], true)) {
    $claims = ec_claims(true);
    $data = get_request_data();
    $global = (int)($data['email_global_daily_limit'] ?? 0);
    $panel  = (int)($data['email_panel_daily_limit'] ?? 0);
    if ($global < 1 || $global > 100000) err('Global daily limit must be between 1 and 100000.');
    if ($panel < 1 || $panel > 100000) err('Email panel daily limit must be between 1 and 100000.');
    if ($panel > $global) err('Email panel daily limit cannot be more than the global daily limit.');
    ec_upsert_setting('email_global_daily_limit', (string)$global, (string)($claims['sub'] ?? ''));
    ec_upsert_setting('email_panel_daily_limit', (string)$panel, (string)($claims['sub'] ?? ''));
    audit_log('email_limits_updated', 'org_settings', 'email_limits', "Global=$global, Panel=$panel", $claims);
    ok(['email_global_daily_limit' => $global, 'email_panel_daily_limit' => $panel], 'Email daily limits saved.');
}

// ── SENDERS CRUD ─────────────────────────────────────────────
if ($path === '/senders' && $method === 'GET') {
    ec_claims(true);
    $out = [];
    foreach (email_get_senders(false) as $s) $out[] = email_public_sender($s);
    ok($out);
}

if ($path === '/senders' && $method === 'POST') {
    $claims = ec_claims(true);
    $data = get_request_data();
    $email = strtolower(trim((string)($data['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) err('Enter a valid sender email address.');
    $host = trim((string)($data['smtp_host'] ?? ''));
    if ($host === '') err('SMTP host is required.');
    $port = (int)($data['smtp_port'] ?? 587);
    if ($port < 1 || $port > 65535) err('SMTP port is invalid.');
    $user = trim((string)($data['smtp_user'] ?? '')) ?: $email;
    $pass = (string)($data['smtp_pass'] ?? '');
    if ($pass === '') err('SMTP password / app password is required.');
    $enc = strtolower(trim((string)($data['smtp_encryption'] ?? 'tls')));
    if (!in_array($enc, ['tls', 'ssl', 'none', ''], true)) $enc = 'tls';
    $limit = (int)($data['daily_limit'] ?? 500);
    if ($limit < 1 || $limit > 100000) err('Daily limit per sender must be between 1 and 100000.');
    if (DB::queryFirst("SELECT _id FROM email_senders WHERE email = ? LIMIT 1", [$email])) err('This sender email already exists.', 409);

    $id = DB::makeId();
    $isDefault = !empty($data['is_default']) || empty(email_get_senders(false));
    if ($isDefault) DB::execute("UPDATE email_senders SET is_default = 0");
    $row = [
        '_id'             => $id,
        'email'           => $email,
        'from_name'       => trim((string)($data['from_name'] ?? '')) ?: FROM_NAME,
        'smtp_host'       => $host,
        'smtp_port'       => $port,
        'smtp_user'       => $user,
        'smtp_pass_enc'   => email_secret_encrypt($pass),
        'smtp_encryption' => $enc,
        'daily_limit'     => $limit,
        'is_active'       => isset($data['is_active']) ? ((int)$data['is_active'] ? 1 : 0) : 1,
        'is_default'      => $isDefault ? 1 : 0,
        'created_by'      => (string)($claims['sub'] ?? ''),
        'created_at'      => gmdate('Y-m-d H:i:s'),
        'updated_at'      => gmdate('Y-m-d H:i:s'),
    ];
    if ($isDefault) $row['is_active'] = 1;
    DB::insert('email_senders', $row);
    ec_normalize_default_sender();
    audit_log('email_sender_added', 'email_senders', $id, 'Added sender ' . $email, $claims);
    ok(email_public_sender(DB::findById('email_senders', $id)), 'Sender account added.', 201);
}

if (preg_match('#^/senders/([^/]+)/default$#', $path, $m) && $method === 'POST') {
    $claims = ec_claims(true);
    $row = email_find_sender($m[1]);
    if (!$row) err('Sender not found.', 404);
    DB::execute("UPDATE email_senders SET is_default = 0");
    DB::execute("UPDATE email_senders SET is_default = 1, is_active = 1, updated_at = ? WHERE _id = ?", [gmdate('Y-m-d H:i:s'), $m[1]]);
    audit_log('email_sender_default', 'email_senders', $m[1], 'Default sender: ' . ($row['email'] ?? ''), $claims);
    ok(email_public_sender(DB::findById('email_senders', $m[1])), 'Default sender updated.');
}

if (preg_match('#^/senders/([^/]+)/test$#', $path, $m) && $method === 'POST') {
    $claims = ec_claims(true);
    $row = email_find_sender($m[1]);
    if (!$row) err('Sender not found.', 404);
    $data = get_request_data();
    $to = strtolower(trim((string)($data['test_email'] ?? '')));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) err('Enter a valid test email address.');
    $snap = email_quota_snapshot();
    if ($snap['global_remaining'] <= 0) err('Daily global email limit reached. Test email was not sent.', 429);
    $cfg = email_row_to_sender($row);
    $res = email_smtp_deliver($cfg, [$to], 'AISU Email Center — Sender Test', base_template('Sender Test Successful', '<p>This is a test email sent from <strong>' . htmlspecialchars($row['email'], ENT_QUOTES) . '</strong> through the AISU Email Center.</p>'), true, [], [], '', [], ['X-Auto-Response-Suppress' => 'All']);
    record_email_log($to, 'AISU Email Center — Sender Test', $res['ok'] ? 'sent_to_mail_service' : 'failed', $res['ok'] ? '' : $res['error'], 'sender_test', (string)$row['_id'], (string)$row['_id']);
    if (!$res['ok']) err('Test failed: ' . $res['error'], 502);
    ok(['sent_to' => $to], 'Test email sent to ' . $to);
}

if (preg_match('#^/senders/([^/]+)$#', $path, $m) && in_array($method, ['PUT', 'POST'], true)) {
    $claims = ec_claims(true);
    $row = email_find_sender($m[1]);
    if (!$row) err('Sender not found.', 404);
    $data = get_request_data();
    $upd = [];
    if (array_key_exists('email', $data)) {
        $email = strtolower(trim((string)$data['email']));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) err('Enter a valid sender email address.');
        $dup = DB::queryFirst("SELECT _id FROM email_senders WHERE email = ? AND _id <> ? LIMIT 1", [$email, $m[1]]);
        if ($dup) err('Another sender already uses this email address.', 409);
        $upd['email'] = $email;
    }
    if (array_key_exists('from_name', $data)) $upd['from_name'] = trim((string)$data['from_name']) ?: FROM_NAME;
    if (array_key_exists('smtp_host', $data)) {
        $host = trim((string)$data['smtp_host']);
        if ($host === '') err('SMTP host is required.');
        $upd['smtp_host'] = $host;
    }
    if (array_key_exists('smtp_port', $data)) {
        $port = (int)$data['smtp_port'];
        if ($port < 1 || $port > 65535) err('SMTP port is invalid.');
        $upd['smtp_port'] = $port;
    }
    if (array_key_exists('smtp_user', $data)) $upd['smtp_user'] = trim((string)$data['smtp_user']);
    if (array_key_exists('smtp_pass', $data) && (string)$data['smtp_pass'] !== '') $upd['smtp_pass_enc'] = email_secret_encrypt((string)$data['smtp_pass']);
    if (array_key_exists('smtp_encryption', $data)) {
        $enc = strtolower(trim((string)$data['smtp_encryption']));
        if (!in_array($enc, ['tls', 'ssl', 'none', ''], true)) $enc = 'tls';
        $upd['smtp_encryption'] = $enc;
    }
    if (array_key_exists('daily_limit', $data)) {
        $limit = (int)$data['daily_limit'];
        if ($limit < 1 || $limit > 100000) err('Daily limit per sender must be between 1 and 100000.');
        $upd['daily_limit'] = $limit;
    }
    if (array_key_exists('is_active', $data)) $upd['is_active'] = (int)$data['is_active'] ? 1 : 0;
    if (!empty($data['is_default'])) {
        DB::execute("UPDATE email_senders SET is_default = 0");
        $upd['is_default'] = 1;
        $upd['is_active'] = 1;
    }
    $upd['updated_at'] = gmdate('Y-m-d H:i:s');
    DB::updateOne('email_senders', $m[1], $upd);
    ec_normalize_default_sender();
    audit_log('email_sender_updated', 'email_senders', $m[1], 'Updated sender ' . ($row['email'] ?? ''), $claims);
    ok(email_public_sender(DB::findById('email_senders', $m[1])), 'Sender account updated.');
}

if (preg_match('#^/senders/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = ec_claims(true);
    $row = email_find_sender($m[1]);
    if (!$row) err('Sender not found.', 404);
    DB::deleteOne('email_senders', $m[1]);
    ec_normalize_default_sender();
    audit_log('email_sender_deleted', 'email_senders', $m[1], 'Deleted sender ' . ($row['email'] ?? ''), $claims);
    ok(null, 'Sender account deleted.');
}

// ── COMPOSE TEST (not saved) ─────────────────────────────────
if ($path === '/test' && $method === 'POST') {
    $claims = ec_claims(true);
    $data = get_request_data();
    $subject = trim(str_replace(["\r", "\n"], ' ', (string)($data['subject'] ?? '')));
    if (mb_strlen($subject) < 2) err('Subject is required.');
    $format = (strtolower(trim((string)($data['format'] ?? 'html'))) === 'text') ? 'text' : 'html';
    $bodyHtml = (string)($data['body_html'] ?? '');
    $bodyText = (string)($data['body_text'] ?? $bodyHtml);
    if ($format === 'html' && trim($bodyHtml) === '') err('Email body is required.');
    if ($format === 'text' && trim($bodyText) === '') err('Email body is required.');
    $to = strtolower(trim((string)($data['test_email'] ?? '')));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) err('Enter a valid test email address.');
    // Render placeholders for the test recipient so the preview matches a real recipient.
    $testUser = DB::queryFirst("SELECT _id, name, email, role, mobile, state, district, institution FROM users WHERE LOWER(email) = ? LIMIT 1", [$to]);
    $testVars = email_recipient_vars($testUser ?: ['name' => 'Test User', 'email' => $to, 'userid' => 'TESTUSER'], $to);
    $subject = email_render_placeholders($subject, $testVars, false);
    if ($format === 'text') $bodyText = email_render_placeholders($bodyText, $testVars, false);
    else $bodyHtml = email_render_placeholders($bodyHtml, $testVars, true);
    $snap = email_quota_snapshot();
    if ($snap['global_remaining'] <= 0) err('Daily global email limit reached. Test email was not sent.', 429);
    $senderId = trim((string)($data['sender_id'] ?? ''));
    $cfg = null;
    if ($senderId !== '') {
        $sRow = email_find_sender($senderId);
        if (!$sRow || (int)($sRow['is_active'] ?? 0) !== 1) err('Selected sender is not available.');
        $cfg = email_row_to_sender($sRow);
    } else {
        $cfg = email_default_sender();
    }
    $tag = mb_substr(trim((string)($data['tag'] ?? '')), 0, 64);
    $replyTo = trim((string)($data['reply_to'] ?? ''));
    if ($replyTo !== '' && !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $replyTo = '';
    if ($format === 'text') {
        $body = email_campaign_plain_body($bodyText, $subject);
        $isHtml = false;
    } else {
        $body = email_campaign_html_body($subject, $bodyHtml, $tag);
        $isHtml = true;
    }
    $headers = ['X-Auto-Response-Suppress' => 'All'];
    if ($tag !== '') $headers['X-AISU-Tag'] = $tag;
    $res = email_smtp_deliver($cfg, [$to], $subject, $body, $isHtml, [], [], $replyTo, [], $headers);
    record_email_log($to, $subject, $res['ok'] ? 'sent_to_mail_service' : 'failed', $res['ok'] ? '' : $res['error'], 'campaign_test', '', (string)($cfg['_id'] ?? ''), '', $tag);
    if (!$res['ok']) err('Test failed: ' . $res['error'], 502);
    ok(['sent_to' => $to], 'Test email sent to ' . $to);
}

// ── HELPER: parse campaign payload ───────────────────────────
function ec_parse_campaign_payload(array $data, string $uid, bool $isAdmin): array {
    $subject = trim(str_replace(["\r", "\n"], ' ', (string)($data['subject'] ?? '')));
    if (mb_strlen($subject) < 2 || mb_strlen($subject) > 200) err('Subject must be between 2 and 200 characters.');
    $format = (strtolower(trim((string)($data['format'] ?? 'html'))) === 'text') ? 'text' : 'html';
    $bodyHtml = (string)($data['body_html'] ?? '');
    $bodyText = (string)($data['body_text'] ?? '');
    if ($format === 'html' && trim($bodyHtml) === '') err('HTML email body is required.');
    if ($format === 'text' && trim($bodyText) === '') err('Text email body is required.');
    if (strlen($bodyHtml) > 600000 || strlen($bodyText) > 600000) err('Email body is too large.');

    $audienceType = trim((string)($data['audience_type'] ?? ''));
    if ($audienceType === '') err('Audience type is required.');
    $audienceParams = ec_parse_audience_params($data['audience_params'] ?? []);

    $senderId = trim((string)($data['sender_id'] ?? ''));
    if ($senderId !== '') {
        $sRow = email_find_sender($senderId);
        if (!$sRow || (int)($sRow['is_active'] ?? 0) !== 1) err('Selected sender account is not available.');
    } else {
        $default = email_default_sender();
        $senderId = (string)($default['_id'] ?? '');
    }

    $replyTo = trim((string)($data['reply_to'] ?? ''));
    if ($replyTo !== '' && !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) err('Reply-To email address is invalid.');
    $ccList = ec_parse_email_list($data['cc'] ?? '');
    $tag = mb_substr(trim((string)($data['tag'] ?? '')), 0, 64);

    // Scheduled time (datetime-local in IST)
    $scheduledUtc = '';
    if (!empty($data['scheduled_for'])) {
        $scheduledUtc = ec_input_date_to_utc((string)$data['scheduled_for']);
    }
    if ($scheduledUtc === '' || strtotime($scheduledUtc . ' UTC') < time()) $scheduledUtc = gmdate('Y-m-d H:i:s');

    // Attachments (multipart)
    $attachments = [];
    if (!empty($_FILES['attachments']) && is_array($_FILES['attachments']['name'] ?? null)) {
        $names = $_FILES['attachments']['name'];
        $count = count($names);
        if ($count > 5) err('You can attach up to 5 files.');
        $allowedAtt = ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'jpg', 'jpeg', 'png', 'gif', 'webp'];
        for ($i = 0; $i < $count; $i++) {
            if ((int)($_FILES['attachments']['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
            $orig = (string)$names[$i];
            $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedAtt, true)) err('Attachment type is not allowed: ' . $orig);
            if ((int)($_FILES['attachments']['size'][$i] ?? 0) > 15 * 1024 * 1024) err('Attachment is larger than 15 MB: ' . $orig);
            $single = [
                'name'     => $orig,
                'type'     => $_FILES['attachments']['type'][$i] ?? '',
                'tmp_name' => $_FILES['attachments']['tmp_name'][$i] ?? '',
                'error'    => $_FILES['attachments']['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                'size'     => $_FILES['attachments']['size'][$i] ?? 0,
            ];
            $saved = save_upload($single, 'email_attachments');
            if ($saved) $attachments[] = $saved;
        }
    } elseif (!empty($_FILES['attachments']) && is_array($_FILES['attachments']) && !is_array($_FILES['attachments']['name'] ?? null)) {
        $saved = save_upload($_FILES['attachments'], 'email_attachments');
        if ($saved) $attachments[] = $saved;
    }

    // Audience resolve + validate
    $aud = email_resolve_audience($audienceType, $audienceParams);
    if ($aud['count'] <= 0) err('No valid recipients found for the selected audience.');

    return [
        'subject'          => $subject,
        'body_html'        => $format === 'html' ? $bodyHtml : '',
        'body_text'        => $format === 'text' ? $bodyText : '',
        'format'           => $format,
        'sender_id'        => $senderId,
        'reply_to'         => $replyTo,
        'cc_list'          => $ccList ? json_encode($ccList) : null,
        'attachments'      => $attachments ? json_encode($attachments) : null,
        'tag'              => $tag,
        'audience_type'    => $audienceType,
        'audience_params'  => json_encode($audienceParams),
        'audience_summary' => mb_substr($aud['summary'], 0, 250),
        'scheduled_for'    => $scheduledUtc,
        'recipients'       => $aud['recipients'],
        'recipient_count'  => $aud['count'],
    ];
}

// ── CREATE CAMPAIGN ──────────────────────────────────────────
if ($path === '/campaigns' && $method === 'POST') {
    $claims = ec_claims();
    $role = (string)($claims['role'] ?? '');
    $isAdmin = ($role === 'super_admin');
    $uid = (string)($claims['sub'] ?? '');
    $data = get_request_data();
    $p = ec_parse_campaign_payload($data, $uid, $isAdmin);
    $recipients = $p['recipients'];
    unset($p['recipients']);
    $count = (int)$p['recipient_count'];
    unset($p['recipient_count']);

    $id = DB::makeId();
    $now = gmdate('Y-m-d H:i:s');
    $status = $isAdmin ? 'queued' : 'pending_approval';
    $doc = array_merge($p, [
        '_id'               => $id,
        'status'            => $status,
        'created_by'        => $uid,
        'created_by_name'   => (string)($claims['name'] ?? $claims['email'] ?? ''),
        'created_by_role'   => $role,
        'approved_by'       => $isAdmin ? $uid : '',
        'approved_by_name'  => $isAdmin ? (string)($claims['name'] ?? '') : '',
        'approved_at'       => $isAdmin ? $now : null,
        'total_recipients'  => $count,
        'pending_count'     => $isAdmin ? $count : 0,
        'created_at'        => $now,
        'updated_at'        => $now,
    ]);
    DB::insert('email_campaigns', $doc);

    if ($isAdmin) {
        $res = email_campaign_materialize($id, $recipients);
        if (!$res['ok']) {
            try { DB::deleteOne('email_campaigns', $id); } catch (Throwable $e) {}
            err($res['error'] ?? 'Could not queue campaign.', 500);
        }
        audit_log('email_campaign_created', 'email_campaigns', $id, 'Queued ' . $count . ' recipient(s): ' . $p['subject'], $claims);
        $campaign = ec_campaign_row(DB::findById('email_campaigns', $id));
        ok(['campaign' => $campaign, 'queued' => $res['queued']], 'Campaign queued for ' . $count . ' recipient(s).', 201);
    }

    audit_log('email_campaign_requested', 'email_campaigns', $id, 'Approval requested for ' . $count . ' recipient(s): ' . $p['subject'], $claims);
    try { notify_roles_inapp(['super_admin'], 'email_campaign_approval', 'Email Campaign Approval Required', ($claims['name'] ?? 'Organization Member') . ' requested approval for: ' . $p['subject'] . ' (' . $count . ' recipient(s)).', 'admin?panel=email-center'); } catch (Throwable $e) {}
    $campaign = ec_campaign_row(DB::findById('email_campaigns', $id));
    ok(['campaign' => $campaign], 'Campaign submitted for Super Admin approval. You can track its status below.', 201);
}

// ── LIST CAMPAIGNS ───────────────────────────────────────────
if ($path === '/campaigns' && $method === 'GET') {
    $claims = ec_claims();
    $role = (string)($claims['role'] ?? '');
    $isAdmin = ($role === 'super_admin');
    $uid = (string)($claims['sub'] ?? '');
    $where = [];
    $params = [];
    if (!$isAdmin) { $where[] = 'c.created_by = ?'; $params[] = $uid; }
    $status = strtolower(trim((string)($_GET['status'] ?? '')));
    if ($status !== '' && $status !== 'all') { $where[] = 'c.status = ?'; $params[] = $status; }
    $aud = trim((string)($_GET['audience_type'] ?? ''));
    if ($aud !== '') { $where[] = 'c.audience_type = ?'; $params[] = $aud; }
    $senderId = trim((string)($_GET['sender_id'] ?? ''));
    if ($senderId !== '') { $where[] = 'c.sender_id = ?'; $params[] = $senderId; }
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(c.subject LIKE ? OR c.created_by_name LIKE ? OR c.tag LIKE ? OR c.audience_summary LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like);
    }
    if (!empty($_GET['from'])) { [$s] = email_day_bounds((string)$_GET['from']); $where[] = 'c.created_at >= ?'; $params[] = $s; }
    if (!empty($_GET['to'])) { [, $e] = email_day_bounds((string)$_GET['to']); $where[] = 'c.created_at < ?'; $params[] = $e; }
    $w = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
    $page = max(1, (int)($_GET['page'] ?? 1));
    $limit = (int)($_GET['limit'] ?? 25);
    if ($limit < 1) $limit = 25;
    if ($limit > 100) $limit = 100;
    $offset = ($page - 1) * $limit;

    $total = (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM email_campaigns c $w", $params)['c'] ?? 0);
    $rows = DB::query(
        "SELECT c.*, s.email AS sender_email,
                (SELECT MIN(o.scheduled_for) FROM email_outbox o WHERE o.campaign_id = c._id AND o.status = 'pending') AS next_scheduled_at
         FROM email_campaigns c LEFT JOIN email_senders s ON BINARY s._id = BINARY c.sender_id
         $w ORDER BY c.created_at DESC LIMIT $limit OFFSET $offset",
        $params
    );
    $out = [];
    foreach ($rows as $r) $out[] = ec_campaign_row($r);
    ok(['campaigns' => $out, 'total' => $total, 'page' => $page, 'limit' => $limit, 'pages' => (int)ceil($total / $limit)]);
}

// ── CAMPAIGN DETAIL ──────────────────────────────────────────
if (preg_match('#^/campaigns/([^/]+)$#', $path, $m) && $method === 'GET') {
    $claims = ec_claims();
    $role = (string)($claims['role'] ?? '');
    $isAdmin = ($role === 'super_admin');
    $campaign = email_campaign_load($m[1]);
    if (!$campaign) err('Campaign not found.', 404);
    if (!$isAdmin && (string)($campaign['created_by'] ?? '') !== (string)($claims['sub'] ?? '')) err('Access denied', 403);

    $senderEmail = '';
    if (!empty($campaign['sender_id'])) {
        $s = email_find_sender((string)$campaign['sender_id']);
        $senderEmail = (string)($s['email'] ?? '');
    }
    $campaign['sender_email'] = $senderEmail;
    $campaign['next_scheduled_at'] = DB::queryFirst("SELECT MIN(scheduled_for) AS n FROM email_outbox WHERE campaign_id = ? AND status = 'pending'", [$m[1]])['n'] ?? null;
    $campaign = ec_campaign_row($campaign);

    $counts = DB::queryFirst(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN status='sent' THEN 1 ELSE 0 END),0) AS sent,
                COALESCE(SUM(CASE WHEN status='failed' THEN 1 ELSE 0 END),0) AS failed,
                COALESCE(SUM(CASE WHEN status='pending' THEN 1 ELSE 0 END),0) AS pending,
                COALESCE(SUM(CASE WHEN status='cancelled' THEN 1 ELSE 0 END),0) AS cancelled
         FROM email_outbox WHERE campaign_id = ?", [$m[1]]
    ) ?: [];

    $w = ['campaign_id = ?']; $params = [$m[1]];
    $st = strtolower(trim((string)($_GET['rstatus'] ?? '')));
    if ($st !== '' && $st !== 'all') { $w[] = 'status = ?'; $params[] = $st; }
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') { $w[] = '(to_email LIKE ? OR to_name LIKE ?)'; $like = '%' . $q . '%'; array_push($params, $like, $like); }
    $page = max(1, (int)($_GET['page'] ?? 1));
    $limit = (int)($_GET['limit'] ?? 50);
    if ($limit < 1) $limit = 50;
    if ($limit > 200) $limit = 200;
    $offset = ($page - 1) * $limit;
    $wSql = implode(' AND ', $w);
    $rtotal = (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM email_outbox WHERE $wSql", $params)['c'] ?? 0);
    $rows = DB::query("SELECT _id, to_email, to_name, status, error, attempts, scheduled_for, sent_at, created_at FROM email_outbox WHERE $wSql ORDER BY created_at ASC LIMIT $limit OFFSET $offset", $params);
    $recips = [];
    foreach ($rows as $r) {
        $r['scheduled_for_ist'] = ec_ist_local($r['scheduled_for'] ?? '');
        $r['sent_at_ist'] = ec_ist_local($r['sent_at'] ?? '');
        $r['created_at_ist'] = ec_ist_local($r['created_at'] ?? '');
        $recips[] = $r;
    }

    ok([
        'campaign'   => $campaign,
        'counts'     => $counts,
        'recipients' => $recips,
        'total'      => $rtotal,
        'page'       => $page,
        'limit'      => $limit,
        'pages'      => (int)ceil($rtotal / $limit),
    ]);
}

// ── APPROVE CAMPAIGN ─────────────────────────────────────────
if (preg_match('#^/campaigns/([^/]+)/approve$#', $path, $m) && $method === 'POST') {
    $claims = ec_claims(true);
    $campaign = email_campaign_load($m[1]);
    if (!$campaign) err('Campaign not found.', 404);
    if ((string)($campaign['status'] ?? '') !== 'pending_approval') err('Only campaigns waiting for approval can be approved.');
    $params = ec_parse_audience_params($campaign['audience_params'] ?? []);
    $aud = email_resolve_audience((string)$campaign['audience_type'], $params);
    if ($aud['count'] <= 0) err('No valid recipients found for this audience now.');
    $res = email_campaign_materialize($m[1], $aud['recipients']);
    if (!$res['ok']) err($res['error'] ?? 'Could not queue campaign.', 500);
    $now = gmdate('Y-m-d H:i:s');
    DB::execute(
        "UPDATE email_campaigns SET status = ?, approved_by = ?, approved_by_name = ?, approved_at = ?, audience_summary = ?, updated_at = ? WHERE _id = ?",
        [$res['status'], (string)($claims['sub'] ?? ''), (string)($claims['name'] ?? ''), $now, mb_substr($aud['summary'], 0, 250), $now, $m[1]]
    );
    audit_log('email_campaign_approved', 'email_campaigns', $m[1], 'Approved and queued ' . $res['queued'] . ' recipient(s)', $claims);
    ok(['queued' => $res['queued'], 'status' => $res['status']], 'Campaign approved and queued for ' . $res['queued'] . ' recipient(s).');
}

// ── REJECT CAMPAIGN ──────────────────────────────────────────
if (preg_match('#^/campaigns/([^/]+)/reject$#', $path, $m) && $method === 'POST') {
    $claims = ec_claims(true);
    $campaign = email_campaign_load($m[1]);
    if (!$campaign) err('Campaign not found.', 404);
    if (!in_array((string)($campaign['status'] ?? ''), ['pending_approval'], true)) err('Only campaigns waiting for approval can be rejected.');
    $data = get_request_data();
    $reason = trim((string)($data['reason'] ?? ''));
    if ($reason === '') err('Rejection reason is required.');
    DB::execute(
        "UPDATE email_campaigns SET status = 'rejected', rejection_reason = ?, approved_by = ?, approved_by_name = ?, approved_at = ?, updated_at = ? WHERE _id = ?",
        [$reason, (string)($claims['sub'] ?? ''), (string)($claims['name'] ?? ''), gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s'), $m[1]]
    );
    audit_log('email_campaign_rejected', 'email_campaigns', $m[1], 'Rejected: ' . $reason, $claims);
    ok(null, 'Campaign rejected.');
}

// ── CANCEL CAMPAIGN ──────────────────────────────────────────
if (preg_match('#^/campaigns/([^/]+)/cancel$#', $path, $m) && $method === 'POST') {
    $claims = ec_claims();
    $campaign = email_campaign_load($m[1]);
    if (!$campaign) err('Campaign not found.', 404);
    $isAdmin = ((string)($claims['role'] ?? '') === 'super_admin');
    if (!$isAdmin && (string)($campaign['created_by'] ?? '') !== (string)($claims['sub'] ?? '')) err('Access denied', 403);
    $st = (string)($campaign['status'] ?? '');
    if (in_array($st, ['completed', 'cancelled', 'rejected'], true)) err('This campaign is already finished.');
    if (!$isAdmin && !in_array($st, ['pending_approval', 'queued', 'scheduled'], true)) err('Access denied', 403);
    $now = gmdate('Y-m-d H:i:s');
    DB::execute("UPDATE email_outbox SET status = 'cancelled', error = 'Campaign cancelled' WHERE campaign_id = ? AND status = 'pending'", [$m[1]]);
    $counts = DB::queryFirst("SELECT COALESCE(SUM(CASE WHEN status='sent' THEN 1 ELSE 0 END),0) AS sent, COALESCE(SUM(CASE WHEN status='failed' THEN 1 ELSE 0 END),0) AS failed FROM email_outbox WHERE campaign_id = ?", [$m[1]]);
    DB::execute("UPDATE email_campaigns SET status = 'cancelled', pending_count = 0, sent_count = ?, failed_count = ?, updated_at = ?, completed_at = ? WHERE _id = ?", [(int)($counts['sent'] ?? 0), (int)($counts['failed'] ?? 0), $now, $now, $m[1]]);
    audit_log('email_campaign_cancelled', 'email_campaigns', $m[1], 'Cancelled campaign: ' . ($campaign['subject'] ?? ''), $claims);
    ok(null, 'Campaign cancelled.');
}

// ── LOGS & ANALYTICS ─────────────────────────────────────────
if ($path === '/logs' && $method === 'GET') {
    ec_claims(true);
    $where = []; $params = [];
    $status = strtolower(trim((string)($_GET['status'] ?? '')));
    if ($status !== '' && $status !== 'all') {
        if ($status === 'sent') $status = 'sent_to_mail_service';
        $where[] = 'l.status = ?'; $params[] = $status;
    }
    $type = trim((string)($_GET['email_type'] ?? ''));
    if ($type !== '' && $type !== 'all') { $where[] = 'l.email_type = ?'; $params[] = $type; }
    $senderId = trim((string)($_GET['sender_id'] ?? ''));
    if ($senderId !== '') {
        if ($senderId === '__env__') $where[] = "COALESCE(l.sender_id, '') = ''";
        else { $where[] = 'l.sender_id = ?'; $params[] = $senderId; }
    }
    $campaignId = trim((string)($_GET['campaign_id'] ?? ''));
    if ($campaignId !== '') { $where[] = 'l.campaign_id = ?'; $params[] = $campaignId; }
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(l.recipient LIKE ? OR l.subject LIKE ? OR l.error_message LIKE ? OR l.tag LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like);
    }
    $from = trim((string)($_GET['from'] ?? ''));
    $to = trim((string)($_GET['to'] ?? ''));
    if ($from !== '') { [$s] = email_day_bounds($from); $where[] = 'l.created_at >= ?'; $params[] = $s; }
    if ($to !== '') { [, $e] = email_day_bounds($to); $where[] = 'l.created_at < ?'; $params[] = $e; }
    $w = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
    $page = max(1, (int)($_GET['page'] ?? 1));
    $limit = (int)($_GET['limit'] ?? 50);
    if ($limit < 1) $limit = 50;
    if ($limit > 200) $limit = 200;
    $offset = ($page - 1) * $limit;

    $total = (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM email_logs l $w", $params)['c'] ?? 0);
    $rows = DB::query(
        "SELECT l._id, l.recipient, l.subject, l.email_type, l.related_id, l.sender_id, l.campaign_id, l.tag, l.status, l.error_message, l.created_at, s.email AS sender_email
         FROM email_logs l LEFT JOIN email_senders s ON BINARY s._id = BINARY l.sender_id
         $w ORDER BY l.created_at DESC LIMIT $limit OFFSET $offset",
        $params
    );
    $out = [];
    foreach ($rows as $r) {
        $r['created_at_ist'] = ec_ist_local($r['created_at'] ?? '');
        $out[] = $r;
    }

    // Summary (date + type + sender filters, not status filter)
    $sw = []; $sp = [];
    if ($type !== '' && $type !== 'all') { $sw[] = 'l.email_type = ?'; $sp[] = $type; }
    if ($senderId !== '') { if ($senderId === '__env__') $sw[] = "COALESCE(l.sender_id, '') = ''"; else { $sw[] = 'l.sender_id = ?'; $sp[] = $senderId; } }
    if ($from !== '') { [$s] = email_day_bounds($from); $sw[] = 'l.created_at >= ?'; $sp[] = $s; }
    if ($to !== '') { [, $e] = email_day_bounds($to); $sw[] = 'l.created_at < ?'; $sp[] = $e; }
    $swSql = $sw ? ('WHERE ' . implode(' AND ', $sw)) : '';
    $sumRows = DB::query("SELECT l.status, COUNT(*) AS c FROM email_logs l $swSql GROUP BY l.status", $sp);
    $summary = ['sent_to_mail_service' => 0, 'failed' => 0, 'deferred' => 0, 'total' => 0];
    foreach ($sumRows as $r) {
        $stt = (string)$r['status'];
        if (isset($summary[$stt])) $summary[$stt] = (int)$r['c'];
        $summary['total'] += (int)$r['c'];
    }
    $types = DB::query("SELECT DISTINCT email_type FROM email_logs WHERE email_type IS NOT NULL AND email_type <> '' ORDER BY email_type ASC");

    ok([
        'logs'    => $out,
        'total'   => $total,
        'page'    => $page,
        'limit'   => $limit,
        'pages'   => (int)ceil($total / $limit),
        'summary' => $summary,
        'types'   => array_map(fn($r) => (string)$r['email_type'], $types),
    ]);
}

// ── PROCESS QUEUE ────────────────────────────────────────────
if ($path === '/process' && $method === 'POST') {
    ec_claims(true);
    $data = get_request_data();
    $limit = (int)($data['limit'] ?? 20);
    if ($limit < 1) $limit = 20;
    if ($limit > 100) $limit = 100;
    $res = email_outbox_process($limit);
    ok($res, !empty($res['busy']) ? 'Another email queue worker is already running.' : 'Queue processed.');
}

err('Endpoint not found', 404);
