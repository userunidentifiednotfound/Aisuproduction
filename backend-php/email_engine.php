<?php
// =============================================================
//  email_engine.php — Sender accounts, daily limits, outbox queue
//  Shared by automatic mails and the Email Center campaigns.
// =============================================================

require_once __DIR__ . '/config.php';

function email_engine_ensure_tables(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if (!class_exists('DB')) return;

        DB::execute("CREATE TABLE IF NOT EXISTS email_senders (
            _id              VARCHAR(64) PRIMARY KEY,
            email            VARCHAR(255) NOT NULL DEFAULT '',
            from_name        VARCHAR(255) NOT NULL DEFAULT 'All India Students Union (AISU)',
            smtp_host        VARCHAR(255) NOT NULL DEFAULT 'smtp.gmail.com',
            smtp_port        INT NOT NULL DEFAULT 587,
            smtp_user        VARCHAR(255) NOT NULL DEFAULT '',
            smtp_pass_enc    TEXT DEFAULT NULL,
            smtp_encryption  VARCHAR(16) NOT NULL DEFAULT 'tls',
            daily_limit      INT NOT NULL DEFAULT 500,
            is_active        TINYINT(1) NOT NULL DEFAULT 1,
            is_default       TINYINT(1) NOT NULL DEFAULT 0,
            created_by       VARCHAR(64) DEFAULT '',
            created_at       DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at       DATETIME DEFAULT CURRENT_TIMESTAMP,
            KEY idx_es_active (is_active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        DB::execute("CREATE TABLE IF NOT EXISTS email_campaigns (
            _id               VARCHAR(64) PRIMARY KEY,
            subject           VARCHAR(255) NOT NULL DEFAULT '',
            body_html         MEDIUMTEXT DEFAULT NULL,
            body_text         MEDIUMTEXT DEFAULT NULL,
            format            VARCHAR(10) NOT NULL DEFAULT 'html',
            sender_id         VARCHAR(64) DEFAULT '',
            reply_to          VARCHAR(255) DEFAULT '',
            cc_list           TEXT DEFAULT NULL,
            attachments       TEXT DEFAULT NULL,
            tag               VARCHAR(64) DEFAULT '',
            audience_type     VARCHAR(64) NOT NULL DEFAULT 'custom',
            audience_params   TEXT DEFAULT NULL,
            audience_summary  VARCHAR(255) DEFAULT '',
            status            VARCHAR(32) NOT NULL DEFAULT 'pending_approval',
            created_by        VARCHAR(64) DEFAULT '',
            created_by_name   VARCHAR(255) DEFAULT '',
            created_by_role   VARCHAR(32) DEFAULT '',
            approved_by       VARCHAR(64) DEFAULT '',
            approved_by_name  VARCHAR(255) DEFAULT '',
            approved_at       DATETIME DEFAULT NULL,
            rejection_reason  TEXT DEFAULT NULL,
            total_recipients  INT NOT NULL DEFAULT 0,
            sent_count        INT NOT NULL DEFAULT 0,
            failed_count      INT NOT NULL DEFAULT 0,
            pending_count     INT NOT NULL DEFAULT 0,
            scheduled_for     DATETIME DEFAULT NULL,
            started_at        DATETIME DEFAULT NULL,
            completed_at      DATETIME DEFAULT NULL,
            created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at        DATETIME DEFAULT CURRENT_TIMESTAMP,
            KEY idx_ec_status (status),
            KEY idx_ec_created_by (created_by),
            KEY idx_ec_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        DB::execute("CREATE TABLE IF NOT EXISTS email_outbox (
            _id           VARCHAR(64) PRIMARY KEY,
            campaign_id   VARCHAR(64) DEFAULT '',
            email_type    VARCHAR(32) NOT NULL DEFAULT 'automatic',
            to_email      VARCHAR(255) NOT NULL DEFAULT '',
            to_name       VARCHAR(255) DEFAULT '',
            subject       VARCHAR(255) DEFAULT '',
            body_html     MEDIUMTEXT DEFAULT NULL,
            body_text     MEDIUMTEXT DEFAULT NULL,
            format        VARCHAR(10) NOT NULL DEFAULT 'html',
            sender_id     VARCHAR(64) DEFAULT '',
            reply_to      VARCHAR(255) DEFAULT '',
            cc_list       TEXT DEFAULT NULL,
            tag           VARCHAR(64) DEFAULT '',
            related_id    VARCHAR(64) DEFAULT '',
            status        VARCHAR(20) NOT NULL DEFAULT 'pending',
            error         TEXT DEFAULT NULL,
            attempts      INT NOT NULL DEFAULT 0,
            scheduled_for DATETIME DEFAULT NULL,
            sent_at       DATETIME DEFAULT NULL,
            created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_eo_status (status, scheduled_for),
            KEY idx_eo_campaign (campaign_id),
            KEY idx_eo_to (to_email),
            KEY idx_eo_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Extra columns on the existing email_logs table
        email_engine_add_column('email_campaigns', 'attachments', "TEXT DEFAULT NULL");
        email_engine_add_column('email_logs', 'sender_id', "VARCHAR(64) DEFAULT ''");
        email_engine_add_column('email_logs', 'campaign_id', "VARCHAR(64) DEFAULT ''");
        email_engine_add_column('email_logs', 'tag', "VARCHAR(64) DEFAULT ''");
        try { DB::execute("ALTER TABLE email_logs ADD INDEX idx_el_created (created_at)"); } catch (Throwable $e) {}

        // Seed the first sender account from .env if no sender exists
        $cnt = DB::queryFirst("SELECT COUNT(*) AS c FROM email_senders");
        if ((int)($cnt['c'] ?? 0) === 0) {
            $enc = getenv('SMTP_ENCRYPTION');
            $encVal = $enc === false ? ((int)SMTP_PORT === 465 ? 'ssl' : 'tls') : trim((string)$enc);
            DB::insert('email_senders', [
                '_id'             => DB::makeId(),
                'email'           => SMTP_USER,
                'from_name'       => FROM_NAME,
                'smtp_host'       => SMTP_HOST,
                'smtp_port'       => (int)SMTP_PORT,
                'smtp_user'       => SMTP_USER,
                'smtp_pass_enc'   => email_secret_encrypt((string)SMTP_PASS),
                'smtp_encryption' => $encVal !== '' ? $encVal : 'tls',
                'daily_limit'     => 500,
                'is_active'       => 1,
                'is_default'      => 1,
                'created_by'      => 'system',
                'created_at'      => gmdate('Y-m-d H:i:s'),
                'updated_at'      => gmdate('Y-m-d H:i:s'),
            ]);
        }
    } catch (Throwable $e) {
        error_log('email_engine schema: ' . $e->getMessage());
    }
}

function email_engine_add_column(string $table, string $col, string $ddl): void {
    try {
        $cols = DB::query("SHOW COLUMNS FROM `$table`");
        foreach ($cols as $c) {
            if ((string)($c['Field'] ?? $c['COLUMN_NAME'] ?? '') === $col) return;
        }
        DB::execute("ALTER TABLE `$table` ADD COLUMN `$col` $ddl");
    } catch (Throwable $e) {
        error_log('email_engine_add_column ' . $table . '.' . $col . ': ' . $e->getMessage());
    }
}

// ── Secret encryption (SMTP passwords stored in DB) ──────────
function email_secret_encrypt(string $plain): string {
    if ($plain === '') return '';
    if (function_exists('openssl_encrypt')) {
        $key = hash('sha256', JWT_SECRET, true);
        $iv  = random_bytes(16);
        $c   = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        if ($c !== false) return 'enc:' . base64_encode($iv . $c);
    }
    return 'b64:' . base64_encode($plain);
}

function email_secret_decrypt(?string $stored): string {
    $stored = (string)$stored;
    if ($stored === '') return '';
    if (strpos($stored, 'enc:') === 0) {
        $raw = base64_decode(substr($stored, 4));
        if ($raw !== false && strlen($raw) > 16 && function_exists('openssl_decrypt')) {
            $iv = substr($raw, 0, 16);
            $c  = substr($raw, 16);
            $p  = openssl_decrypt($c, 'AES-256-CBC', hash('sha256', JWT_SECRET, true), OPENSSL_RAW_DATA, $iv);
            return $p === false ? '' : $p;
        }
        return '';
    }
    if (strpos($stored, 'b64:') === 0) return (string)base64_decode(substr($stored, 4));
    return $stored;
}

// ── IST day helpers ──────────────────────────────────────────
function email_ist_tz(): DateTimeZone { return new DateTimeZone('Asia/Kolkata'); }

function email_ist_today(): string {
    return (new DateTime('now', email_ist_tz()))->format('Y-m-d');
}

/**
 * Return [start_utc, end_utc, label] for an IST calendar day.
 */
function email_day_bounds(string $date = ''): array {
    $tz = email_ist_tz();
    if ($date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $d = new DateTime($date . ' 00:00:00', $tz);
    } else {
        $d = new DateTime('now', $tz);
        $d->setTime(0, 0, 0);
    }
    $start = gmdate('Y-m-d H:i:s', $d->getTimestamp());
    $d->modify('+1 day');
    $end = gmdate('Y-m-d H:i:s', $d->getTimestamp());
    return [$start, $end, $d->modify('-1 day')->format('Y-m-d')];
}

function email_next_day_start_utc(int $daysAhead = 1): string {
    $d = new DateTime('now', email_ist_tz());
    $d->setTime(0, 5, 0);
    if ($daysAhead > 0) $d->modify("+$daysAhead day");
    return gmdate('Y-m-d H:i:s', $d->getTimestamp());
}

// ── Limits ───────────────────────────────────────────────────
function email_setting_int(string $key, int $default): int {
    try {
        $r = DB::queryFirst("SELECT setting_value FROM org_settings WHERE setting_key = ? LIMIT 1", [$key]);
        if ($r && isset($r['setting_value']) && $r['setting_value'] !== '' && is_numeric($r['setting_value'])) {
            return max(0, (int)$r['setting_value']);
        }
    } catch (Throwable $e) {}
    return $default;
}

function email_limits(): array {
    $global = email_setting_int('email_global_daily_limit', 500);
    $panel  = email_setting_int('email_panel_daily_limit', 400);
    if ($global <= 0) $global = 500;
    if ($panel <= 0) $panel = 400;
    return ['global' => $global, 'panel' => $panel];
}

function email_count_sent_between(string $start, string $end, string $extra = '', array $params = []): int {
    try {
        $sql = "SELECT COUNT(*) AS c FROM email_logs WHERE status = 'sent_to_mail_service' AND created_at >= ? AND created_at < ? $extra";
        $r = DB::queryFirst($sql, array_merge([$start, $end], $params));
        return (int)($r['c'] ?? 0);
    } catch (Throwable $e) { return 0; }
}

function email_quota_snapshot(string $date = ''): array {
    [$start, $end, $label] = email_day_bounds($date);
    $limits = email_limits();
    $globalUsed = email_count_sent_between($start, $end);
    $panelUsed  = email_count_sent_between($start, $end, "AND email_type IN ('campaign')");
    $failed     = 0;
    try {
        $r = DB::queryFirst("SELECT COUNT(*) AS c FROM email_logs WHERE status = 'failed' AND created_at >= ? AND created_at < ?", [$start, $end]);
        $failed = (int)($r['c'] ?? 0);
    } catch (Throwable $e) {}
    $deferred = 0;
    try {
        $r = DB::queryFirst("SELECT COUNT(*) AS c FROM email_logs WHERE status = 'deferred' AND created_at >= ? AND created_at < ?", [$start, $end]);
        $deferred = (int)($r['c'] ?? 0);
    } catch (Throwable $e) {}
    $globalRemain = max(0, $limits['global'] - $globalUsed);
    $panelRemain  = max(0, min($limits['panel'] - $panelUsed, $globalRemain));
    return [
        'date'              => $label,
        'global_used'       => $globalUsed,
        'global_limit'      => $limits['global'],
        'global_remaining'  => $globalRemain,
        'panel_used'        => $panelUsed,
        'panel_limit'       => $limits['panel'],
        'panel_remaining'   => $panelRemain,
        'failed_today'      => $failed,
        'deferred_today'    => $deferred,
    ];
}

function email_sender_sent_today(string $senderId, string $date = ''): int {
    [$start, $end] = email_day_bounds($date);
    if ($senderId === '') {
        return email_count_sent_between($start, $end, "AND COALESCE(sender_id, '') = ''");
    }
    return email_count_sent_between($start, $end, "AND sender_id = ?", [$senderId]);
}

// ── Sender accounts ──────────────────────────────────────────
function email_row_to_sender(array $row): array {
    return [
        '_id'             => (string)($row['_id'] ?? ''),
        'email'           => strtolower(trim((string)($row['email'] ?? ''))),
        'from_name'       => (string)($row['from_name'] ?? FROM_NAME),
        'smtp_host'       => (string)($row['smtp_host'] ?? 'smtp.gmail.com'),
        'smtp_port'       => (int)($row['smtp_port'] ?? 587),
        'smtp_user'       => (string)($row['smtp_user'] ?? ''),
        'smtp_pass'       => email_secret_decrypt($row['smtp_pass_enc'] ?? ''),
        'smtp_encryption' => (string)($row['smtp_encryption'] ?? 'tls'),
        'daily_limit'     => max(1, (int)($row['daily_limit'] ?? 500)),
        'is_active'       => (int)($row['is_active'] ?? 1),
        'is_default'      => (int)($row['is_default'] ?? 0),
        'created_at'      => (string)($row['created_at'] ?? ''),
        'updated_at'      => (string)($row['updated_at'] ?? ''),
    ];
}

function email_public_sender(array $row): array {
    $s = email_row_to_sender($row);
    $hasPass = $s['smtp_pass'] !== '';
    unset($s['smtp_pass']);
    $s['has_password'] = $hasPass;
    $s['sent_today'] = email_sender_sent_today($s['_id']);
    return $s;
}

function email_env_sender(): array {
    $enc = getenv('SMTP_ENCRYPTION');
    $encVal = $enc === false ? ((int)SMTP_PORT === 465 ? 'ssl' : 'tls') : trim((string)$enc);
    return [
        '_id'             => '',
        'email'           => strtolower(trim((string)SMTP_USER)),
        'from_name'       => FROM_NAME,
        'smtp_host'       => (string)SMTP_HOST,
        'smtp_port'       => (int)SMTP_PORT,
        'smtp_user'       => (string)SMTP_USER,
        'smtp_pass'       => (string)SMTP_PASS,
        'smtp_encryption' => $encVal !== '' ? $encVal : 'tls',
        'daily_limit'     => 500,
        'is_active'       => 1,
        'is_default'      => 1,
        'env_fallback'    => true,
    ];
}

function email_get_senders(bool $activeOnly = false): array {
    email_engine_ensure_tables();
    $rows = DB::query("SELECT * FROM email_senders " . ($activeOnly ? "WHERE is_active = 1 " : "") . "ORDER BY is_default DESC, created_at ASC");
    return $rows ?: [];
}

function email_find_sender(string $id): ?array {
    if ($id === '') return null;
    email_engine_ensure_tables();
    $row = DB::findById('email_senders', $id);
    return $row ?: null;
}

/**
 * Return the default sender as a runtime config array (with smtp_pass).
 * Falls back to .env SMTP settings if no active sender row exists.
 */
function email_default_sender(): array {
    email_engine_ensure_tables();
    $rows = email_get_senders(true);
    foreach ($rows as $r) {
        if ((int)($r['is_default'] ?? 0) === 1) return email_row_to_sender($r);
    }
    if (!empty($rows)) return email_row_to_sender($rows[0]);
    return email_env_sender();
}

function email_engine_is_configured(): bool {
    try {
        $s = email_default_sender();
        return !empty($s['smtp_host']) && !empty($s['smtp_user']) && !empty($s['smtp_pass']);
    } catch (Throwable $e) {
        return SMTP_HOST !== '' && SMTP_USER !== '' && SMTP_PASS !== '';
    }
}

// ── HTML / text helpers ──────────────────────────────────────
function email_html_to_text(string $html): string {
    $t = preg_replace('/<(style|script)[^>]*>.*?<\/\1>/is', '', $html);
    $t = str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>', '</tr>', '</li>', '</h1>', '</h2>', '</h3>'], "\n", (string)$t);
    $t = html_entity_decode(strip_tags((string)$t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace("/[ \t]+/", ' ', $t));
}

function email_campaign_html_body(string $subject, string $html, string $tag = ''): string {
    $html = trim($html);
    $hint = '<p style="font-size:12px;color:#6c757d;text-align:center;margin:18px 0 0;">You are receiving this email from All India Students Union (AISU). To keep future updates in your inbox, add this sender to your contacts or move this email out of Spam.</p>';
    if (stripos($html, '<html') !== false || stripos($html, '<!doctype') !== false) {
        if (stripos($html, '</body>') !== false) return str_ireplace('</body>', $hint . '</body>', $html);
        return $html . $hint;
    }
    $safeTitle = htmlspecialchars($subject, ENT_QUOTES, 'UTF-8');
    return base_template($safeTitle, $html . $hint);
}

function email_campaign_plain_body(string $text, string $subject = ''): string {
    $text = trim($text);
    return $text . "\n\n--\nYou are receiving this email from All India Students Union (AISU). To keep future updates in your inbox, add this sender to your contacts or move this email out of Spam.";
}

/** Placeholders that can be used in Email Center subject and body. */
function email_placeholder_defs(): array {
    return [
        '{name}'      => 'Recipient full name',
        '{firstname}' => 'Recipient first name',
        '{userid}'    => 'User / Member / Student / Registration ID',
        '{email}'     => 'Recipient email address',
        '{mobile}'    => 'Recipient mobile number',
        '{role}'      => 'Account role',
        '{state}'     => 'State',
        '{district}'  => 'District',
        '{institution}' => 'Institution / College name',
    ];
}

function email_placeholder_normalize_key(string $key): string {
    return strtolower(preg_replace('/[^a-z0-9]+/i', '', $key));
}

/**
 * Replace email placeholders such as {name}, {userid}, {email} for one recipient.
 * Generic greetings such as 'Dear Student' / 'Dear General User' become 'Dear {name}'.
 */
function email_render_placeholders(string $text, array $vars, bool $isHtml = false): string {
    if ($text === '') return $text;
    $norm = [];
    foreach ($vars as $k => $v) {
        $nk = email_placeholder_normalize_key((string)$k);
        if ($nk !== '') $norm[$nk] = (string)($v ?? '');
    }
    $name = trim((string)($norm['name'] ?? $norm['fullname'] ?? $norm['participantname'] ?? ''));
    if ($name === '') $name = trim((string)($norm['email'] ?? ''));
    if ($name !== '') {
        $text = preg_replace('/\bDear\s+(?:Student(?:\s+Member)?|General\s+User|Participant|Member|User)\b/i', 'Dear {name}', $text);
    }
    $aliases = [
        'fullname' => 'name', 'participantname' => 'name', 'recipientname' => 'name',
        'id' => 'userid', 'memberid' => 'userid', 'studentid' => 'userid', 'registrationid' => 'userid', 'participantid' => 'userid',
        'mail' => 'email', 'mailid' => 'email', 'emailid' => 'email',
        'phone' => 'mobile', 'contact' => 'mobile', 'mobilenumber' => 'mobile', 'contactnumber' => 'mobile',
        'institute' => 'institution', 'college' => 'institution', 'institutename' => 'institution',
    ];
    $text = preg_replace_callback('/\{\{\s*([a-zA-Z0-9_ -]+)\s*\}\}|\{\s*([a-zA-Z0-9_ -]+)\s*\}/', function ($m) use ($norm, $aliases, $isHtml) {
        $raw = trim((string)($m[1] !== '' ? $m[1] : $m[2]));
        $key = email_placeholder_normalize_key($raw);
        if (isset($aliases[$key])) $key = $aliases[$key];
        if (!array_key_exists($key, $norm)) return $m[0];
        $val = $norm[$key];
        if ($isHtml) $val = htmlspecialchars($val, ENT_QUOTES, 'UTF-8');
        return $val;
    }, $text);
    return $text;
}

function email_recipient_vars(array $rec, string $toEmail = ''): array {
    $name = trim((string)($rec['name'] ?? $rec['to_name'] ?? ''));
    $email = trim((string)($rec['email'] ?? $rec['to_email'] ?? $toEmail));
    $first = '';
    if ($name !== '') { $parts = preg_split('/\s+/', $name); $first = (string)($parts[0] ?? $name); }
    return array_merge($rec, [
        'name' => $name,
        'firstname' => $rec['firstname'] ?? $first,
        'userid' => (string)($rec['userid'] ?? $rec['user_id'] ?? $rec['member_id'] ?? $rec['student_id'] ?? $rec['registration_id'] ?? ''),
        'email' => $email,
        'mobile' => (string)($rec['mobile'] ?? ''),
        'role' => (string)($rec['role'] ?? ''),
        'state' => (string)($rec['state'] ?? ''),
        'district' => (string)($rec['district'] ?? ''),
        'institution' => (string)($rec['institution'] ?? $rec['institution_name'] ?? ''),
    ]);
}

// ── Low-level SMTP delivery ──────────────────────────────────
/**
 * Send one message through SMTP.
 * $cfg = runtime sender array (email, from_name, smtp_host, smtp_port, smtp_user, smtp_pass, smtp_encryption)
 * Returns ['ok' => bool, 'error' => string]
 */
function email_smtp_deliver(array $cfg, array $toList, string $subject, string $body, bool $isHtml = true, array $ccList = [], array $bccList = [], string $replyTo = '', array $attachments = [], array $headers = [], string $altText = ''): array {
    $cleanTo = array_values(array_filter(array_map('trim', $toList), fn($a) => filter_var($a, FILTER_VALIDATE_EMAIL)));
    if (empty($cleanTo)) return ['ok' => false, 'error' => 'No valid recipient email address.'];
    if (empty($cfg['smtp_pass'])) return ['ok' => false, 'error' => 'SMTP password is not configured for this sender.'];
    if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) return ['ok' => false, 'error' => 'PHPMailer library not installed.'];

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host     = (string)$cfg['smtp_host'];
        $mail->SMTPAuth = true;
        $mail->Username = (string)$cfg['smtp_user'];
        $mail->Password = (string)$cfg['smtp_pass'];
        $mail->Port     = (int)$cfg['smtp_port'];

        $secure = strtolower(trim((string)($cfg['smtp_encryption'] ?? '')));
        if ($secure === 'none' || $secure === 'false') {
            $secure = '';
            $mail->SMTPAutoTLS = false;
        } elseif ($secure === 'ssl' || $secure === 'smtps') {
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($secure === 'tls' || $secure === 'starttls') {
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        } elseif ($secure === '') {
            $secure = ((int)$cfg['smtp_port'] === 465) ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->SMTPSecure = $secure;
        }
        $mail->Timeout       = 15;
        $mail->SMTPKeepAlive = false;

        $fromEmail = trim((string)($cfg['smtp_user'] ?: ($cfg['email'] ?? '')));
        if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) $fromEmail = trim((string)($cfg['email'] ?? ''));
        $fromName  = trim((string)($cfg['from_name'] ?? FROM_NAME)) ?: FROM_NAME;
        $mail->setFrom($fromEmail, $fromName);
        $mail->addReplyTo(filter_var($replyTo, FILTER_VALIDATE_EMAIL) ? $replyTo : $fromEmail, $fromName);

        foreach ($cleanTo as $addr) $mail->addAddress($addr);
        foreach ($ccList as $addr) {
            $addr = trim((string)$addr);
            if (filter_var($addr, FILTER_VALIDATE_EMAIL)) $mail->addCC($addr);
        }
        foreach ($bccList as $addr) {
            $addr = trim((string)$addr);
            if (filter_var($addr, FILTER_VALIDATE_EMAIL)) $mail->addBCC($addr);
        }
        foreach ($attachments as $att) {
            if (!empty($att['path']) && is_file($att['path'])) {
                $mail->addAttachment($att['path'], $att['name'] ?? basename($att['path']));
            }
        }

        $mail->CharSet = 'UTF-8';
        $mail->Subject = $subject;
        if ($isHtml) {
            $mail->isHTML(true);
            $mail->Body    = $body;
            $mail->AltBody = $altText !== '' ? $altText : email_html_to_text($body);
        } else {
            $mail->isHTML(false);
            $mail->Body    = $body;
            $mail->AltBody = $body;
        }
        foreach ($headers as $hk => $hv) {
            if ($hk !== '' && $hv !== '') {
                try { $mail->addCustomHeader((string)$hk, (string)$hv); } catch (Throwable $e) {}
            }
        }

        $mail->send();
        return ['ok' => true, 'error' => ''];
    } catch (\Throwable $e) {
        $err = (string)$mail->ErrorInfo;
        if ($err === '') $err = $e->getMessage();
        if (defined('SMTP_PASS') && SMTP_PASS !== '') $err = str_replace(SMTP_PASS, '[REDACTED]', $err);
        return ['ok' => false, 'error' => $err];
    }
}

/**
 * Send an automatic/system mail. Respects the global daily limit.
 * If the daily limit is reached, the mail is queued for the next day.
 */
function email_engine_send_auto(array $toList, string $subject, string $htmlBody, array $ccList = [], string $emailType = 'general', string $relatedId = ''): bool {
    $GLOBALS['_LAST_EMAIL_ERROR'] = '';
    email_engine_ensure_tables();
    $cleanTo = [];
    foreach ($toList as $a) {
        $a = trim((string)$a);
        if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)) $cleanTo[] = $a;
    }
    if (empty($cleanTo)) {
        $GLOBALS['_LAST_EMAIL_ERROR'] = 'No valid recipient email address.';
        return false;
    }
    $sender = email_default_sender();
    $senderId = (string)($sender['_id'] ?? '');
    $snap = email_quota_snapshot();
    $n = count($cleanTo);
    $senderRemain = $senderId !== ''
        ? max(0, (int)$sender['daily_limit'] - email_sender_sent_today($senderId))
        : $snap['global_remaining'];
    $queueType = in_array($emailType, ['campaign', 'newsletter'], true) ? $emailType : 'automatic';

    if ($snap['global_remaining'] < $n || $senderRemain < $n) {
        $schedule = email_next_day_start_utc(1);
        $now = gmdate('Y-m-d H:i:s');
        foreach ($cleanTo as $addr) {
            try {
                DB::insert('email_outbox', [
                    '_id'           => DB::makeId(),
                    'campaign_id'   => '',
                    'email_type'    => $queueType,
                    'to_email'      => $addr,
                    'subject'       => mb_substr($subject, 0, 250),
                    'body_html'     => $htmlBody,
                    'format'        => 'html',
                    'sender_id'     => $senderId,
                    'cc_list'       => $ccList ? json_encode($ccList) : null,
                    'related_id'    => $relatedId,
                    'status'        => 'pending',
                    'scheduled_for' => $schedule,
                    'created_at'    => $now,
                ]);
            } catch (Throwable $e) {}
            record_email_log($addr, $subject, 'deferred', 'Daily limit reached; scheduled for next day', $emailType, $relatedId, $senderId);
        }
        return true;
    }

    $headers = ['X-Auto-Response-Suppress' => 'All'];
    $res = email_smtp_deliver($sender, $cleanTo, $subject, $htmlBody, true, $ccList, [], '', [], $headers);
    if ($res['ok']) {
        foreach ($cleanTo as $addr) record_email_log($addr, $subject, 'sent_to_mail_service', '', $emailType, $relatedId, $senderId);
        return true;
    }
    $GLOBALS['_LAST_EMAIL_ERROR'] = $res['error'];
    foreach ($cleanTo as $addr) record_email_log($addr, $subject, 'failed', $res['error'], $emailType, $relatedId, $senderId);
    return false;
}

// ── Campaign queue helpers ───────────────────────────────────
function email_campaign_load(string $id): ?array {
    if ($id === '') return null;
    email_engine_ensure_tables();
    $row = DB::findById('email_campaigns', $id);
    return $row ?: null;
}

function email_campaign_materialize(string $campaignId, array $recipients): array {
    $campaign = email_campaign_load($campaignId);
    if (!$campaign) return ['ok' => false, 'error' => 'Campaign not found.'];
    if (empty($recipients)) return ['ok' => false, 'error' => 'No recipients found for this audience.'];

    $now = gmdate('Y-m-d H:i:s');
    $scheduled = !empty($campaign['scheduled_for']) ? (string)$campaign['scheduled_for'] : $now;
    $inserted = 0;
    $seen = [];
    foreach ($recipients as $rec) {
        $email = strtolower(trim((string)($rec['email'] ?? $rec['to_email'] ?? '')));
        if ($email === '' || isset($seen[$email]) || !filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
        $seen[$email] = true;
        try {
            DB::insert('email_outbox', [
                '_id'           => DB::makeId(),
                'campaign_id'   => $campaignId,
                'email_type'    => 'campaign',
                'to_email'      => $email,
                'to_name'       => mb_substr(trim((string)($rec['name'] ?? $rec['to_name'] ?? '')), 0, 250),
                'meta_json'     => json_encode(email_recipient_vars($rec, $email), JSON_UNESCAPED_UNICODE),
                'sender_id'     => (string)($campaign['sender_id'] ?? ''),
                'tag'           => (string)($campaign['tag'] ?? ''),
                'related_id'    => $campaignId,
                'status'        => 'pending',
                'scheduled_for' => $scheduled,
                'created_at'    => $now,
            ]);
            $inserted++;
        } catch (Throwable $e) {}
    }
    if ($inserted === 0) return ['ok' => false, 'error' => 'No valid recipient emails for this audience.'];

    $status = (strtotime($scheduled . ' UTC') > time()) ? 'scheduled' : 'queued';
    DB::execute(
        "UPDATE email_campaigns SET total_recipients = ?, pending_count = ?, status = ?, updated_at = ? WHERE _id = ?",
        [$inserted, $inserted, $status, $now, $campaignId]
    );
    return ['ok' => true, 'queued' => $inserted, 'status' => $status];
}

function email_campaign_refresh(string $campaignId): void {
    $campaign = email_campaign_load($campaignId);
    if (!$campaign) return;
    if (in_array((string)($campaign['status'] ?? ''), ['pending_approval', 'rejected', 'cancelled'], true)) return;
    $r = DB::queryFirst(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END), 0) AS sent,
                COALESCE(SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END), 0) AS failed,
                COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) AS pending,
                MIN(CASE WHEN status = 'pending' THEN scheduled_for END) AS next_at
         FROM email_outbox WHERE campaign_id = ?",
        [$campaignId]
    ) ?: ['total' => 0, 'sent' => 0, 'failed' => 0, 'pending' => 0, 'next_at' => null];
    $total = (int)$r['total']; $sent = (int)$r['sent']; $failed = (int)$r['failed']; $pending = (int)$r['pending'];
    $now = gmdate('Y-m-d H:i:s');
    $status = (string)($campaign['status'] ?? 'queued');
    $completedAt = $campaign['completed_at'] ?? null;
    if ($pending === 0 && $total > 0) {
        $status = 'completed';
        if (!$completedAt) $completedAt = $now;
    } elseif ($pending > 0) {
        $nextAt = (string)($r['next_at'] ?? '');
        $status = ($nextAt !== '' && strtotime($nextAt . ' UTC') > time()) ? 'scheduled' : 'queued';
        if (empty($campaign['started_at']) && ($sent + $failed) > 0) {
            try { DB::execute("UPDATE email_campaigns SET started_at = ? WHERE _id = ?", [$now, $campaignId]); } catch (Throwable $e) {}
        }
    }
    DB::execute(
        "UPDATE email_campaigns SET total_recipients = ?, sent_count = ?, failed_count = ?, pending_count = ?, status = ?, completed_at = ?, updated_at = ? WHERE _id = ?",
        [$total, $sent, $failed, $pending, $status, $completedAt, $now, $campaignId]
    );
}

/**
 * Process due outbox rows (campaign mails + deferred automatic mails).
 * Respects: global daily limit, email panel daily limit, per-sender daily limit.
 */
function email_outbox_process(int $max = 25): array {
    email_engine_ensure_tables();
    $max = max(1, min(200, $max));
    try {
        $lock = DB::queryFirst('SELECT GET_LOCK(?, 0) AS l', ['aisu_email_outbox_process']);
        if ((int)($lock['l'] ?? 0) !== 1) {
            return ['busy' => true, 'processed' => 0, 'sent' => 0, 'failed' => 0, 'deferred' => 0, 'quota_stop' => '', 'snapshot' => email_quota_snapshot()];
        }
    } catch (Throwable $e) {}

    try {
        $now = gmdate('Y-m-d H:i:s');
        $snap = email_quota_snapshot();
        $globalRemain = (int)$snap['global_remaining'];
        $panelRemain  = (int)$snap['panel_remaining'];
        $rows = DB::query(
            "SELECT * FROM email_outbox WHERE status = 'pending' AND (scheduled_for IS NULL OR scheduled_for <= ?) ORDER BY (email_type = 'campaign') ASC, scheduled_for ASC, created_at ASC LIMIT " . $max,
            [$now]
        );
        $processed = 0; $sent = 0; $failed = 0; $deferred = 0;
        $quotaStop = ''; $affected = []; $senderCache = []; $campaignCache = [];

        foreach ($rows as $row) {
            if ($processed >= $max) break;
            $type = (string)($row['email_type'] ?? 'automatic');
            $isCampaign = ($type === 'campaign');
            $recVars = [];
            if (!empty($row['meta_json'])) {
                $decodedMeta = is_array($row['meta_json'] ?? null) ? $row['meta_json'] : json_decode((string)($row['meta_json'] ?? ''), true);
                if (is_array($decodedMeta)) $recVars = $decodedMeta;
            }
            $recVars = email_recipient_vars(array_merge($recVars, [
                'name' => (string)($row['to_name'] ?? ($recVars['name'] ?? '')),
                'email' => (string)($row['to_email'] ?? ($recVars['email'] ?? '')),
            ]), (string)($row['to_email'] ?? ''));
            if ($isCampaign) {
                if ($panelRemain <= 0 || $globalRemain <= 0) { $quotaStop = ($globalRemain <= 0) ? 'global' : 'campaign'; break; }
            } else {
                if ($globalRemain <= 0) { $quotaStop = 'global'; break; }
            }

            $campaign = null;
            $cid = (string)($row['campaign_id'] ?? '');
            if ($isCampaign) {
                if (!array_key_exists($cid, $campaignCache)) $campaignCache[$cid] = email_campaign_load($cid);
                $campaign = $campaignCache[$cid];
                if (!$campaign || in_array((string)($campaign['status'] ?? ''), ['cancelled', 'rejected'], true)) {
                    DB::execute("UPDATE email_outbox SET status = 'cancelled', error = ? WHERE _id = ?", ['Campaign cancelled or rejected', $row['_id']]);
                    $processed++; continue;
                }
                $subject   = email_render_placeholders((string)($campaign['subject'] ?? ''), $recVars, false);
                $senderId  = (string)($campaign['sender_id'] ?? '');
                $format    = (string)($campaign['format'] ?? 'html');
                $tag       = (string)($campaign['tag'] ?? '');
                $replyTo   = (string)($campaign['reply_to'] ?? '');
                $ccList    = is_array($campaign['cc_list'] ?? null) ? $campaign['cc_list'] : (json_decode((string)($campaign['cc_list'] ?? ''), true) ?: []);
                $attFiles  = is_array($campaign['attachments'] ?? null) ? $campaign['attachments'] : (json_decode((string)($campaign['attachments'] ?? '[]'), true) ?: []);
                if ($format === 'text') {
                    $body = email_campaign_plain_body(email_render_placeholders((string)($campaign['body_text'] ?? ''), $recVars, false), $subject);
                    $isHtml = false;
                } else {
                    $body = email_campaign_html_body($subject, email_render_placeholders((string)($campaign['body_html'] ?? ''), $recVars, true), $tag);
                    $isHtml = true;
                }
            } else {
                $subject  = email_render_placeholders((string)($row['subject'] ?? ''), $recVars, false);
                $senderId = (string)($row['sender_id'] ?? '');
                $format   = (string)($row['format'] ?? 'html');
                $tag      = (string)($row['tag'] ?? '');
                $replyTo  = (string)($row['reply_to'] ?? '');
                $ccList   = is_array($row['cc_list'] ?? null) ? $row['cc_list'] : (json_decode((string)($row['cc_list'] ?? ''), true) ?: []);
                $attFiles = [];
                if ($format === 'text') {
                    $body = email_render_placeholders((string)($row['body_text'] ?? $row['body_html'] ?? ''), $recVars, false);
                    $isHtml = false;
                } else {
                    $body = email_render_placeholders((string)($row['body_html'] ?? ''), $recVars, true);
                    $isHtml = true;
                }
            }

            // Resolve sender account
            if ($senderId !== '') {
                if (!array_key_exists($senderId, $senderCache)) {
                    $sRow = email_find_sender($senderId);
                    $senderCache[$senderId] = $sRow ? email_row_to_sender($sRow) : null;
                }
                $cfg = $senderCache[$senderId];
                if (!$cfg || (int)($cfg['is_active'] ?? 0) !== 1) {
                    DB::execute("UPDATE email_outbox SET status = 'failed', error = ?, attempts = attempts + 1 WHERE _id = ?", ['Sender account is missing or inactive.', $row['_id']]);
                    record_email_log((string)$row['to_email'], $subject, 'failed', 'Sender account is missing or inactive.', $type, (string)($row['related_id'] ?? $cid), $senderId, $cid, $tag);
                    $failed++; $processed++; if ($cid !== '') $affected[$cid] = 1; continue;
                }
            } else {
                if (!array_key_exists('__env', $senderCache)) $senderCache['__env'] = email_env_sender();
                $cfg = $senderCache['__env'];
            }

            // Per-sender daily limit
            $cfgSenderId = (string)($cfg['_id'] ?? '');
            $sUsed = email_sender_sent_today($cfgSenderId);
            if ($sUsed >= (int)($cfg['daily_limit'] ?? 500)) {
                DB::execute("UPDATE email_outbox SET scheduled_for = ?, error = ? WHERE _id = ? AND status = 'pending'", [email_next_day_start_utc(1), 'Sender daily limit reached; moved to next day', $row['_id']]);
                $deferred++; $processed++; if ($cid !== '') $affected[$cid] = 1; continue;
            }

            $attachments = [];
            foreach ($attFiles as $fn) {
                $base = basename((string)$fn);
                $p = UPLOAD_DIR . '/email_attachments/' . $base;
                if ($base !== '' && is_file($p)) $attachments[] = ['path' => $p, 'name' => $base];
            }
            $headers = ['X-Auto-Response-Suppress' => 'All'];
            if ($tag !== '') $headers['X-AISU-Tag'] = $tag;
            if ($isCampaign) {
                $headers['Precedence'] = 'bulk';
                $headers['List-Unsubscribe'] = '<mailto:' . ($cfg['email'] ?: $cfg['smtp_user']) . '?subject=unsubscribe>';
                $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
                $headers['X-AISU-Campaign'] = $cid;
            }

            $res = email_smtp_deliver($cfg, [(string)$row['to_email']], $subject, $body, $isHtml, $ccList, [], $replyTo, $attachments, $headers);
            if ($res['ok']) {
                DB::execute("UPDATE email_outbox SET status = 'sent', sent_at = ?, error = '', attempts = attempts + 1 WHERE _id = ?", [$now, $row['_id']]);
                record_email_log((string)$row['to_email'], $subject, 'sent_to_mail_service', '', $type, (string)($row['related_id'] ?? $cid), $cfgSenderId, $cid, $tag);
                $sent++; $globalRemain--; if ($isCampaign) $panelRemain--;
            } else {
                DB::execute("UPDATE email_outbox SET status = 'failed', error = ?, attempts = attempts + 1 WHERE _id = ?", [mb_substr($res['error'], 0, 1000), $row['_id']]);
                record_email_log((string)$row['to_email'], $subject, 'failed', $res['error'], $type, (string)($row['related_id'] ?? $cid), $cfgSenderId, $cid, $tag);
                $failed++;
            }
            $processed++;
            if ($cid !== '') $affected[$cid] = 1;
        }

        if ($quotaStop !== '') {
            $next = email_next_day_start_utc(1);
            if ($quotaStop === 'global') {
                DB::execute("UPDATE email_outbox SET scheduled_for = ?, error = ? WHERE status = 'pending' AND (scheduled_for IS NULL OR scheduled_for <= ?)", [$next, 'Daily limit reached; scheduled for next day', $now]);
            } else {
                DB::execute("UPDATE email_outbox SET scheduled_for = ?, error = ? WHERE status = 'pending' AND email_type = 'campaign' AND (scheduled_for IS NULL OR scheduled_for <= ?)", [$next, 'Daily panel limit reached; scheduled for next day', $now]);
            }
            $deferred++;
            try {
                $stillPending = DB::query("SELECT DISTINCT campaign_id FROM email_outbox WHERE status = 'pending' AND campaign_id <> ''");
                foreach ($stillPending as $sp) { if (!empty($sp['campaign_id'])) $affected[(string)$sp['campaign_id']] = 1; }
            } catch (Throwable $e) {}
        }

        foreach (array_keys($affected) as $cid) {
            if ($cid !== '') email_campaign_refresh($cid);
        }

        return [
            'busy'       => false,
            'processed'  => $processed,
            'sent'       => $sent,
            'failed'     => $failed,
            'deferred'   => $deferred,
            'quota_stop' => $quotaStop,
            'snapshot'   => email_quota_snapshot(),
        ];
    } finally {
        try { DB::queryFirst('SELECT RELEASE_LOCK(?)', ['aisu_email_outbox_process']); } catch (Throwable $e) {}
    }
}
