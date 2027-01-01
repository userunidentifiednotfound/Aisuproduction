<?php
// =============================================================
//  email_service.php — AISU Email Automation (PHPMailer via SMTP)
// =============================================================

require_once __DIR__ . '/config.php';

// Autoload PHPMailer from Composer
$autoload = __DIR__ . '/vendor/autoload.php';
if (file_exists($autoload)) {
    require_once $autoload;
}

require_once __DIR__ . '/email_engine.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

function get_app_base_url(): string {
    $envUrl = rtrim(trim((string)getenv('APP_URL')), '/');
    if ($envUrl !== '') return $envUrl;
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host !== '' && (stripos($host, 'localhost') !== false || stripos($host, '127.0.0.1') !== false)) {
        return 'http://localhost:3000';
    }
    if ($host !== '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        return $scheme . '://' . $host;
    }
    return 'https://aisu4india.in';
}

function ensure_email_logs_table(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if (!class_exists('DB')) return;
        DB::execute("CREATE TABLE IF NOT EXISTS email_logs (
            _id            VARCHAR(64)  PRIMARY KEY,
            recipient      VARCHAR(255) NOT NULL,
            subject        VARCHAR(255) NOT NULL DEFAULT '',
            email_type     VARCHAR(64)  NOT NULL DEFAULT 'general',
            related_id     VARCHAR(64)  DEFAULT '',
            status         VARCHAR(32)  NOT NULL DEFAULT 'pending',
            error_message  TEXT         DEFAULT NULL,
            created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_el_rec (recipient),
            KEY idx_el_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        DB::execute("CREATE TABLE IF NOT EXISTS account_activation_tokens (
            _id           VARCHAR(64)  PRIMARY KEY,
            user_id       VARCHAR(64)  NOT NULL,
            email         VARCHAR(255) NOT NULL,
            member_id     VARCHAR(64)  DEFAULT '',
            member_type   VARCHAR(32)  DEFAULT 'student',
            token_hash    VARCHAR(64)  NOT NULL,
            expires_at    DATETIME     NOT NULL,
            used_at       DATETIME     DEFAULT NULL,
            created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uidx_aat_hash (token_hash),
            KEY idx_aat_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        email_engine_ensure_tables();
    } catch (Throwable $e) {}
}

function record_email_log(string $recipient, string $subject, string $status, string $error = '', string $type = 'general', string $relatedId = '', string $senderId = '', string $campaignId = '', string $tag = ''): void {
    try {
        ensure_email_logs_table();
        if (!class_exists('DB')) return;
        if (defined('SMTP_PASS') && SMTP_PASS !== '') $error = str_replace(SMTP_PASS, '[REDACTED]', $error);
        DB::insert('email_logs', [
            'recipient'     => mb_substr($recipient, 0, 255),
            'subject'       => mb_substr($subject, 0, 255),
            'email_type'    => $type,
            'related_id'    => $relatedId,
            'status'        => $status,
            'error_message' => $error !== '' ? mb_substr($error, 0, 1000) : null,
            'sender_id'     => $senderId,
            'campaign_id'   => $campaignId,
            'tag'           => mb_substr($tag, 0, 64),
            'created_at'    => gmdate('Y-m-d H:i:s'),
        ]);
    } catch (Throwable $e) {}
}

function create_activation_token(string $userId, string $email, string $memberType = 'student', string $memberId = ''): string {
    ensure_email_logs_table();
    $raw = bin2hex(random_bytes(24));
    $hash = hash('sha256', $raw);
    $exp = gmdate('Y-m-d H:i:s', time() + 72 * 3600); // 72-hour expiry
    // Invalidate previous unused tokens for this user
    try {
        DB::execute("UPDATE account_activation_tokens SET used_at = ? WHERE user_id = ? AND used_at IS NULL", [gmdate('Y-m-d H:i:s'), $userId]);
        DB::insert('account_activation_tokens', [
            'user_id'     => $userId,
            'email'       => strtolower(trim($email)),
            'member_id'   => $memberId,
            'member_type' => $memberType,
            'token_hash'  => $hash,
            'expires_at'  => $exp,
            'created_at'  => gmdate('Y-m-d H:i:s'),
        ]);
    } catch (Throwable $e) {
        error_log('[ACTIVATION TOKEN ERROR] ' . $e->getMessage());
    }
    return $raw;
}

/**
 * Send email via SMTP using PHPMailer.
 * Logs every attempt to email_logs (sent_to_mail_service vs failed).
 */
function smtp_is_configured(): bool {
    return function_exists('email_engine_is_configured') ? email_engine_is_configured() : (SMTP_HOST !== '' && SMTP_USER !== '' && SMTP_PASS !== '');
}

$GLOBALS['_LAST_EMAIL_ERROR'] = '';
function get_last_email_error(): string { return (string)($GLOBALS['_LAST_EMAIL_ERROR'] ?? ''); }

function send_email(array $toList, string $subject, string $htmlBody, array $ccList = [], string $emailType = 'general', string $relatedId = ''): bool {
    return email_engine_send_auto($toList, $subject, $htmlBody, $ccList, $emailType, $relatedId);
}

/**
 * Send secure one-time Account Activation & Password Setup link (NO plaintext password!).
 * Returns ['sent' => bool, 'status' => 'sent_to_mail_service'|'failed', 'error' => string, 'activation_url' => string].
 */
function send_account_activation_email(string $userId, string $email, string $name, string $memberId, string $memberType = 'Student', string $designation = ''): array {
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        record_email_log($email, 'Account Activation', 'failed', 'Invalid recipient email address', 'account_activation', $memberId);
        return ['sent' => false, 'status' => 'failed', 'error' => 'Invalid email address', 'activation_url' => ''];
    }
    $token = create_activation_token($userId, $email, strtolower($memberType), $memberId);
    $base  = get_app_base_url();
    $loginUrl = $base . '/login';
    $actUrl   = $base . '/login?activate=' . urlencode($token);
    $safeName = htmlspecialchars($name ?: 'Member', ENT_QUOTES, 'UTF-8');
    $safeMid  = htmlspecialchars($memberId, ENT_QUOTES, 'UTF-8');
    $safeType = htmlspecialchars($memberType, ENT_QUOTES, 'UTF-8');
    $safeDes  = $designation !== '' ? ('<tr><td style="padding:10px 14px;background:#f8f9fa;border:1px solid #dee2e6;"><strong>Designation</strong></td><td style="padding:10px 14px;border:1px solid #dee2e6;">' . htmlspecialchars($designation, ENT_QUOTES, 'UTF-8') . '</td></tr>') : '';

    $content = <<<HTML
    <p>Dear <strong>$safeName</strong>,</p>
    <p>Congratulations! Your <strong>AISU $safeType Membership</strong> is now active. Set your password using the secure one-time link below to log in to your portal account.</p>
    <div style="background:#f0fff4;border:2px solid #28a745;border-radius:8px;padding:20px;margin:20px 0;">
      <table style="border-collapse:collapse;width:100%;">
        <tr><td style="padding:10px 14px;background:#f8f9fa;border:1px solid #dee2e6;width:35%;"><strong>Member / Student ID</strong></td><td style="padding:10px 14px;border:1px solid #dee2e6;font-weight:bold;color:#ff6f0f;letter-spacing:1px;">$safeMid</td></tr>
        <tr><td style="padding:10px 14px;background:#f8f9fa;border:1px solid #dee2e6;"><strong>Login Email</strong></td><td style="padding:10px 14px;border:1px solid #dee2e6;">$email</td></tr>
        $safeDes
        <tr><td style="padding:10px 14px;background:#f8f9fa;border:1px solid #dee2e6;"><strong>Portal Login URL</strong></td><td style="padding:10px 14px;border:1px solid #dee2e6;"><a href="$loginUrl" style="color:#ff6f0f;">$loginUrl</a></td></tr>
      </table>
    </div>
    <p style="text-align:center;margin:26px 0;">
      <a href="$actUrl" style="background:#ff6f0f;color:#fff;padding:13px 28px;border-radius:8px;text-decoration:none;font-weight:bold;display:inline-block;">Activate Account &amp; Set Password</a>
    </p>
    <p style="color:#6c757d;font-size:12px;">For security, we never email passwords in plaintext. This one-time setup link expires in <strong>72 hours</strong>. If it expires, request a fresh link from the administrator or use Forgot Password on the login page.</p>
HTML;
    $subj = "Activate Your AISU $memberType Account ($memberId)";
    $okSent = send_email([$email], $subj, base_template('Activate Your Account', $content), [], 'account_activation', $memberId);
    try {
        DB::updateOne('users', $userId, ['credentials_sent' => $okSent ? 1 : 0]);
    } catch (Throwable $e) {}
    return [
        'sent'   => $okSent,
        'status' => $okSent ? 'sent_to_mail_service' : 'failed',
        'error'  => $okSent ? '' : get_last_email_error(),
    ];
}

/**
 * Send a newsletter message (plain text body, escaped and wrapped in the AISU template).
 */
function send_broadcast_email(string $email, string $subject, string $bodyText): bool {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
    $safeSubject = trim(str_replace(["\r", "\n"], ' ', $subject));
    if ($safeSubject === '') return false;
    $safeTitle = htmlspecialchars($safeSubject, ENT_QUOTES, 'UTF-8');
    $content = '<p style="color:#334155;font-size:15px;line-height:1.65;margin:0 0 14px;">'
        . nl2br(htmlspecialchars($bodyText, ENT_QUOTES, 'UTF-8')) . '</p>'
        . '<p style="color:#64748b;font-size:12px;margin:18px 0 0;">You are receiving this e-mail because you subscribed to AISU updates.</p>';
    return send_email([$email], $safeSubject, base_template($safeTitle, $content));
}

/**
 * Base HTML email template.
 */
function base_template(string $title, string $content): string {
    $year = date('Y');
    return <<<HTML
<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f4f4f4;font-family:Arial,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:30px 10px;">
<table width="600" style="background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 4px 20px rgba(0,0,0,0.08);">
  <tr><td style="background:linear-gradient(135deg,#0d1b2a,#1a2f45);padding:30px;text-align:center;">
    <h1 style="color:#ff6f0f;margin:0;font-size:24px;letter-spacing:2px;">AISU4India</h1>
    <p style="color:rgba(255,255,255,0.7);margin:4px 0 0;font-size:13px;">All India Students Union</p>
  </td></tr>
  <tr><td style="padding:32px 36px;">
    <h2 style="color:#1a2f45;margin:0 0 20px;font-size:20px;">$title</h2>
    $content
  </td></tr>
  <tr><td style="background:#f8f9fa;padding:20px 36px;border-top:1px solid #e9ecef;text-align:center;">
    <p style="color:#6c757d;font-size:12px;margin:0;">
      &copy; $year All India Students Union (AISU) &mdash;
      Dubwaliya Yadavchapra, Chanpatia, West Champaran, Bihar &ndash; 845450<br>
      <a href="https://aisu4india.in" style="color:#ff6f0f;">aisu4india.in</a> |
      aisu4india@gmail.com | +91 80748 53717
    </p>
  </td></tr>
</table></td></tr></table></body></html>
HTML;
}

// ── Email Functions ─────────────────────────────────────────

function send_primary_application_received(array $member): void {
    $name = $member['fullname'] ?? 'Applicant';
    $ref  = strtoupper(substr($member['_id'] ?? '', 0, 8));
    $date = date('d F Y, h:i A');
    $content = <<<HTML
    <p style="color:#495057;">Dear <strong>$name</strong>,</p>
    <p>Thank you for applying for <strong>Primary Membership</strong> with the All India Students Union (AISU).</p>
    <div style="background:#fff8f0;border-left:4px solid #ff6f0f;padding:16px;border-radius:4px;margin:20px 0;">
      <strong>Application Reference:</strong> $ref<br>
      <strong>Submitted On:</strong> $date<br>
      <strong>Status:</strong> Pending Review
    </div>
    <p>Your application will be reviewed by the National Officers. Upon approval, your unique AISU Member ID and login credentials will be sent to this email address.</p>
    <p style="color:#6c757d;font-size:13px;">Please do not reply to this email. For queries, contact us at aisu4india@gmail.com</p>
HTML;
    send_email([$member['email']], 'Primary Membership Application Received — AISU', base_template('Application Received', $content));

    // Notify national team
    $email = $member['email'] ?? '';
    $mobile = $member['mobile'] ?? '';
    $state = $member['state'] ?? '';
    $institution = $member['institution'] ?? '';
    $cc_body = <<<HTML
    <p>A new <strong>Primary Membership</strong> application has been received.</p>
    <table style="border-collapse:collapse;width:100%;">
      <tr><td style="padding:8px;border:1px solid #dee2e6;background:#f8f9fa;"><strong>Name</strong></td><td style="padding:8px;border:1px solid #dee2e6;">$name</td></tr>
      <tr><td style="padding:8px;border:1px solid #dee2e6;background:#f8f9fa;"><strong>Email</strong></td><td style="padding:8px;border:1px solid #dee2e6;">$email</td></tr>
      <tr><td style="padding:8px;border:1px solid #dee2e6;background:#f8f9fa;"><strong>Mobile</strong></td><td style="padding:8px;border:1px solid #dee2e6;">$mobile</td></tr>
      <tr><td style="padding:8px;border:1px solid #dee2e6;background:#f8f9fa;"><strong>State</strong></td><td style="padding:8px;border:1px solid #dee2e6;">$state</td></tr>
      <tr><td style="padding:8px;border:1px solid #dee2e6;background:#f8f9fa;"><strong>Institution</strong></td><td style="padding:8px;border:1px solid #dee2e6;">$institution</td></tr>
    </table>
    <p style="margin-top:20px;">Please log in to the Admin Portal to review and approve/reject this application.</p>
HTML;
    $nationals = [NATIONAL_EMAILS['president'], NATIONAL_EMAILS['vice_president'], NATIONAL_EMAILS['gen_secretary']];
    send_email($nationals, "New Primary Membership Application — $name", base_template('New Application Received', $cc_body));
}

function send_primary_approved(array $member, string $defaultPassword): void {
    $name = $member['fullname'] ?? '';
    $memberId = $member['member_id'] ?? '';
    $email = $member['email'] ?? '';
    $designation = $member['designation'] ?? 'Primary Member';
    $content = <<<HTML
    <p>Dear <strong>$name</strong>,</p>
    <p>Congratulations! Your <strong>Primary Membership</strong> application has been <span style="color:#28a745;font-weight:bold;">APPROVED</span>.</p>
    <div style="background:#f0fff4;border:2px solid #28a745;border-radius:8px;padding:24px;margin:20px 0;text-align:center;">
      <p style="font-size:13px;color:#6c757d;margin:0 0 8px;">Your AISU Member ID</p>
      <p style="font-size:28px;font-weight:bold;color:#ff6f0f;letter-spacing:3px;margin:0;">$memberId</p>
    </div>
    <p><strong>Login Credentials:</strong></p>
    <table style="border-collapse:collapse;width:100%;margin:16px 0;">
      <tr><td style="padding:8px 12px;background:#f8f9fa;border:1px solid #dee2e6;"><strong>Login URL</strong></td><td style="padding:8px 12px;border:1px solid #dee2e6;"><a href="https://aisu4india.in/login">aisu4india.in/login</a></td></tr>
      <tr><td style="padding:8px 12px;background:#f8f9fa;border:1px solid #dee2e6;"><strong>Email</strong></td><td style="padding:8px 12px;border:1px solid #dee2e6;">$email</td></tr>
      <tr><td style="padding:8px 12px;background:#f8f9fa;border:1px solid #dee2e6;"><strong>Password</strong></td><td style="padding:8px 12px;border:1px solid #dee2e6;">$defaultPassword</td></tr>
      <tr><td style="padding:8px 12px;background:#f8f9fa;border:1px solid #dee2e6;"><strong>Designation</strong></td><td style="padding:8px 12px;border:1px solid #dee2e6;">$designation</td></tr>
    </table>
    <p style="color:#dc3545;font-size:13px;"><strong>Important:</strong> Please change your password after first login. Your membership is valid for 3 years.</p>
HTML;
    send_email([$email], 'Primary Membership Approved — Welcome to AISU!', base_template('Membership Approved', $content));
}

function send_student_application_received(array $student): void {
    $name = $student['fullname'] ?? 'Student';
    $ref  = strtoupper(substr($student['_id'] ?? '', 0, 8));
    $content = <<<HTML
    <p>Dear <strong>$name</strong>,</p>
    <p>Thank you for applying for <strong>Student Membership</strong> with AISU.</p>
    <div style="background:#fff8f0;border-left:4px solid #ff6f0f;padding:16px;border-radius:4px;margin:20px 0;">
      <strong>Reference:</strong> $ref<br>
      <strong>Status:</strong> Under Review
    </div>
    <p>Upon approval, your unique Student ID and login credentials will be emailed to you.</p>
HTML;
    send_email([$student['email']], 'Student Membership Application Received — AISU', base_template('Application Received', $content));
}

function send_student_approved(array $student, string $defaultPassword): void {
    $name = $student['fullname'] ?? '';
    $studentId = $student['student_id'] ?? '';
    $email = $student['email'] ?? '';
    $content = <<<HTML
    <p>Dear <strong>$name</strong>,</p>
    <p>Your <strong>Student Membership</strong> has been <span style="color:#28a745;font-weight:bold;">APPROVED</span>!</p>
    <div style="background:#f0fff4;border:2px solid #28a745;border-radius:8px;padding:24px;margin:20px 0;text-align:center;">
      <p style="font-size:13px;color:#6c757d;margin:0 0 8px;">Your AISU Student ID</p>
      <p style="font-size:26px;font-weight:bold;color:#ff6f0f;letter-spacing:2px;margin:0;">$studentId</p>
    </div>
    <p>Login: <a href="https://aisu4india.in/login">aisu4india.in/login</a> &mdash; Email: $email &mdash; Password: $defaultPassword</p>
    <p>You have <strong>free access to all competitions for 1 year</strong> from today.</p>
HTML;
    send_email([$email], 'Student Membership Approved — AISU', base_template('Welcome to AISU!', $content));
}

function send_complaint_update(array $complaint, string $actionTaken, string $updaterName): void {
    if (!empty($complaint['is_anonymous'])) return;
    $cmpId = $complaint['complaint_id'] ?? '';
    $category = $complaint['category'] ?? '';
    $status = ucfirst($complaint['status'] ?? '');
    $cmpName = trim((string)($complaint['name'] ?? $complaint['submitter_name'] ?? ''));
    if ($cmpName === '') $cmpName = 'Complainant';
    $cmpName = htmlspecialchars($cmpName, ENT_QUOTES, 'UTF-8');
    $content = <<<HTML
    <p>Dear <strong>$cmpName</strong>,</p>
    <p>An update has been recorded for your complaint:</p>
    <div style="background:#f8f9fa;border-left:4px solid #ff6f0f;padding:16px;border-radius:4px;margin:20px 0;">
      <strong>Complaint ID:</strong> $cmpId<br>
      <strong>Category:</strong> $category<br>
      <strong>New Status:</strong> $status<br>
      <strong>Action Taken By:</strong> $updaterName<br>
      <strong>Details:</strong> $actionTaken
    </div>
HTML;
    send_email([$complaint['email']], "Complaint Update — $cmpId", base_template('Complaint Status Update', $content));
}

function send_complaint_disposed(array $complaint): void {
    if (!empty($complaint['is_anonymous'])) return;
    $cmpId = $complaint['complaint_id'] ?? '';
    $resolution = $complaint['resolution'] ?? 'Matter resolved.';
    $category = $complaint['category'] ?? '';
    $cmpName = trim((string)($complaint['name'] ?? $complaint['submitter_name'] ?? ''));
    if ($cmpName === '') $cmpName = 'Complainant';
    $cmpName = htmlspecialchars($cmpName, ENT_QUOTES, 'UTF-8');
    $content = <<<HTML
    <p>Dear <strong>$cmpName</strong>,</p>
    <p>Your complaint has been <span style="color:#28a745;font-weight:bold;">DISPOSED / RESOLVED</span>.</p>
    <div style="background:#f0fff4;border:1px solid #28a745;padding:16px;border-radius:4px;margin:20px 0;">
      <strong>Complaint ID:</strong> $cmpId<br>
      <strong>Resolution:</strong> $resolution<br>
      <strong>Category:</strong> $category
    </div>
    <p>Thank you for bringing this matter to AISU's attention.</p>
HTML;
    send_email([$complaint['email']], "Complaint Resolved — $cmpId", base_template('Complaint Disposed', $content));
}

function send_certificate_issued(string $email, string $name, string $certId, string $certType, string $event = ''): void {
    $content = <<<HTML
    <p>Dear <strong>$name</strong>,</p>
    <p>Your <strong>$certType</strong> certificate has been issued for <strong>$event</strong>.</p>
    <div style="background:#f0fff4;border:2px solid #28a745;border-radius:8px;padding:24px;margin:20px 0;text-align:center;">
      <p style="font-size:13px;color:#6c757d;margin:0 0 8px;">Certificate Number</p>
      <p style="font-size:20px;font-weight:bold;color:#ff6f0f;letter-spacing:2px;margin:0;">$certId</p>
    </div>
    <p>To verify this certificate, visit <a href="https://aisu4india.in/cert-verify">our verification page</a>.</p>
HTML;
    send_email([$email], "Certificate Issued — $certType", base_template('Your Certificate is Ready', $content));
}

function send_renewal_reminder(array $member, int $daysLeft, string $memberType = 'primary'): void {
    $name = $member['fullname'] ?? $member['name'] ?? 'Member';
    $validity = $memberType === 'primary' ? '3 years' : '1 year';
    $memberId = $member['member_id'] ?? $member['student_id'] ?? '';
    $type = ucfirst($memberType);
    $content = <<<HTML
    <p>Dear <strong>$name</strong>,</p>
    <p>Your AISU $type Membership expires in <strong>$daysLeft days</strong>.</p>
    <div style="background:#fff3cd;border-left:4px solid #ffc107;padding:16px;border-radius:4px;margin:20px 0;">
      <strong>Member ID:</strong> $memberId<br>
      <strong>Membership Type:</strong> $type<br>
      <strong>Validity Period:</strong> $validity<br>
      <strong>Action Required:</strong> Renew before expiry to avoid service interruption
    </div>
    <p>Please log in to your account to initiate the renewal process.</p>
HTML;
    send_email([$member['email']], "AISU Membership Renewal Due in $daysLeft Days", base_template('Renewal Reminder', $content));
}

/**
 * Notify user that their portal login account has been created.
 * Sent when admin approves a membership application.
 */
function send_account_created(string $email, string $name, string $memberId, string $defaultPassword, string $memberType = 'Primary'): void {
    $loginUrl = 'https://aisu4india.in/login';
    $content = <<<HTML
    <p>Dear <strong>$name</strong>,</p>
    <p>Great news! Your <strong>AISU Portal Account</strong> has been created successfully.</p>
    <div style="background:#f0fff4;border:2px solid #28a745;border-radius:8px;padding:24px;margin:20px 0;">
      <p style="font-size:13px;color:#6c757d;margin:0 0 12px;text-align:center;">Your Login Credentials</p>
      <table style="border-collapse:collapse;width:100%;">
        <tr><td style="padding:10px 14px;background:#f8f9fa;border:1px solid #dee2e6;width:35%;"><strong>Login URL</strong></td><td style="padding:10px 14px;border:1px solid #dee2e6;"><a href="$loginUrl" style="color:#ff6f0f;">$loginUrl</a></td></tr>
        <tr><td style="padding:10px 14px;background:#f8f9fa;border:1px solid #dee2e6;"><strong>Email / Username</strong></td><td style="padding:10px 14px;border:1px solid #dee2e6;">$email</td></tr>
        <tr><td style="padding:10px 14px;background:#f8f9fa;border:1px solid #dee2e6;"><strong>Temporary Password</strong></td><td style="padding:10px 14px;border:1px solid #dee2e6;"><code style="background:#fff3e0;padding:4px 10px;border-radius:4px;font-size:15px;font-weight:bold;">$defaultPassword</code></td></tr>
        <tr><td style="padding:10px 14px;background:#f8f9fa;border:1px solid #dee2e6;"><strong>Member ID</strong></td><td style="padding:10px 14px;border:1px solid #dee2e6;font-weight:bold;color:#ff6f0f;letter-spacing:1px;">$memberId</td></tr>
        <tr><td style="padding:10px 14px;background:#f8f9fa;border:1px solid #dee2e6;"><strong>Membership Type</strong></td><td style="padding:10px 14px;border:1px solid #dee2e6;">$memberType Member</td></tr>
      </table>
    </div>
    <div style="background:#fff3cd;border-left:4px solid #ffc107;padding:14px;border-radius:4px;margin:16px 0;">
      <strong>⚠️ Important:</strong> Please change your password immediately after your first login for security purposes.
    </div>
    <p>You can use the <strong>Forgot Password</strong> option on the login page if you need to reset your password at any time.</p>
    <p style="color:#6c757d;font-size:13px;">This is an automated notification. For support, contact aisu4india@gmail.com</p>
HTML;
    send_email([$email], 'Your AISU Portal Account Has Been Created', base_template('Account Created', $content));
}

/**
 * Send OTP for forgot password flow.
 */
function send_forgot_password_otp(string $email, string $name, string $otp): void {
    $content = <<<HTML
    <p>Dear <strong>$name</strong>,</p>
    <p>You requested a password reset for your AISU account. Use the following OTP to verify your identity:</p>
    <div style="background:#f8f9fa;border:2px solid #ff6f0f;border-radius:12px;padding:28px;margin:24px 0;text-align:center;">
      <p style="font-size:12px;color:#6c757d;margin:0 0 10px;text-transform:uppercase;letter-spacing:2px;">One-Time Password</p>
      <p style="font-size:36px;font-weight:bold;color:#ff6f0f;letter-spacing:10px;margin:0;font-family:monospace;">$otp</p>
    </div>
    <p>This OTP is valid for <strong>2 minutes</strong>. Do not share it with anyone.</p>
    <p style="color:#dc3545;font-size:13px;">If you did not request this reset, please ignore this email. Your account is safe.</p>
HTML;
    send_email([$email], 'AISU Password Reset OTP', base_template('Password Reset', $content));
}


// ─── NEW STUBS FOR MEMBERS / STUDENTS / EVENTS ROUTES ─────────────────────

/**
 * Notify member their primary membership application was approved,
 * account created, and member ID assigned.
 */
function send_membership_approved(array $member, string $memberId, string $tempPwd): void {
    $name  = $member['fullname'] ?? $member['name'] ?? 'Applicant';
    $email = $member['email'] ?? '';
    if (!$email) return;
    // Delegate to send_account_created which builds the full credentials email
    send_account_created($email, $name, $memberId, $tempPwd, 'Primary');
}

/**
 * Notify applicant their application was rejected.
 */
function send_application_rejected(array $member, string $reason): void {
    $name  = $member['fullname'] ?? $member['name'] ?? 'Applicant';
    $email = $member['email'] ?? '';
    if (!$email) return;
    $safeReason = htmlspecialchars($reason ?: 'Application did not meet current requirements.');
    $content = <<<HTML
    <p>Dear <strong>$name</strong>,</p>
    <p>We regret to inform you that your AISU membership application has been reviewed and <strong style="color:#dc3545;">rejected</strong>.</p>
    <div style="background:#fff3cd;border-left:4px solid #ffc107;padding:16px;border-radius:4px;margin:20px 0;">
      <strong>Reason:</strong><br>$safeReason
    </div>
    <p>If you believe this decision is incorrect or have additional information to provide, please contact us at <a href="mailto:aisu4india@gmail.com">aisu4india@gmail.com</a>.</p>
    <p style="color:#6c757d;font-size:13px;">This is an automated notification from the AISU Portal.</p>
HTML;
    send_email([$email], 'AISU Membership Application — Decision', base_template('Application Status Update', $content));
}

/**
 * Notify member their designation was approved and privileges are now active.
 */
function send_designation_approved(array $member, string $designation): void {
    $name  = $member['fullname'] ?? $member['name'] ?? 'Member';
    $email = $member['email'] ?? '';
    if (!$email) return;
    $memberId = $member['member_id'] ?? '';
    $safeDes  = htmlspecialchars($designation);
    $content = <<<HTML
    <p>Dear <strong>$name</strong>,</p>
    <p>Congratulations! Your designation within AISU has been officially approved and activated.</p>
    <div style="background:#f0fff4;border:2px solid #28a745;border-radius:8px;padding:24px;margin:20px 0;text-align:center;">
      <p style="font-size:13px;color:#6c757d;margin:0 0 8px;">Your Designation</p>
      <p style="font-size:20px;font-weight:bold;color:#ff6f0f;margin:0;">$safeDes</p>
      <p style="font-size:13px;color:#6c757d;margin:8px 0 0;">Member ID: <strong>$memberId</strong></p>
    </div>
    <p>Your organizational privileges are now active. Please log in to the portal to access your dashboard and responsibilities.</p>
    <p><a href="https://aisu4india.in/login" style="background:#ff6f0f;color:#fff;padding:10px 24px;border-radius:4px;text-decoration:none;font-weight:bold;">Go to Portal</a></p>
    <p style="color:#6c757d;font-size:13px;">This is an automated notification from the AISU Portal.</p>
HTML;
    send_email([$email], 'AISU Designation Approved — Privileges Activated', base_template('Designation Approved', $content));
}

/**
 * Notify superadmins that an org_member has manually added a student record
 * pending superadmin approval.
 */
function send_student_manual_add_notification(array $student, string $addedByName): void {
    $stuName  = $student['fullname'] ?? $student['name'] ?? 'Unknown';
    $stuEmail = $student['email'] ?? '';
    $safeBy   = htmlspecialchars($addedByName);
    $safeName = htmlspecialchars($stuName);
    $content = <<<HTML
    <p>An organisational administrator has manually added a student record pending your approval.</p>
    <div style="background:#f8f9fa;border:1px solid #dee2e6;border-radius:8px;padding:20px;margin:20px 0;">
      <strong>Student Name:</strong> $safeName<br>
      <strong>Email:</strong> $stuEmail<br>
      <strong>Added By:</strong> $safeBy
    </div>
    <p>Please log in to the portal to review and approve or reject this entry.</p>
    <p><a href="https://aisu4india.in/login" style="background:#ff6f0f;color:#fff;padding:10px 24px;border-radius:4px;text-decoration:none;font-weight:bold;">Review in Portal</a></p>
HTML;
    // Notify all superadmin addresses (email from org_settings or hardcoded for now)
    $admins = ['aisu4india@gmail.com'];
    send_email($admins, 'AISU — Student Record Awaiting Superadmin Approval', base_template('Action Required: Student Approval', $content));
}

/**
 * Confirm event/competition registration to participant.
 */
function send_registration_confirmed(array $reg, array $event, array $comp): void {
    $email  = $reg['email'] ?? '';
    if (!$email) return;
    $name   = $reg['name'] ?? 'Participant';
    $regId  = $reg['registration_id'] ?? $reg['_id'] ?? '';
    $eName  = htmlspecialchars($event['title'] ?? 'Event');
    $cName  = htmlspecialchars($comp['title'] ?? 'Competition');
    $safeName = htmlspecialchars($name);
    $safeId   = htmlspecialchars($regId);
    $content = <<<HTML
    <p>Dear <strong>$safeName</strong>,</p>
    <p>Your registration for <strong>$cName</strong> under <strong>$eName</strong> has been confirmed.</p>
    <div style="background:#f0fff4;border:2px solid #28a745;border-radius:8px;padding:24px;margin:20px 0;text-align:center;">
      <p style="font-size:13px;color:#6c757d;margin:0 0 8px;">Your Registration ID</p>
      <p style="font-size:20px;font-weight:bold;color:#ff6f0f;letter-spacing:2px;margin:0;">$safeId</p>
    </div>
    <p>Please save your Registration ID — you will need it at the venue for verification.</p>
    <p style="color:#6c757d;font-size:13px;">This is an automated notification from the AISU Portal.</p>
HTML;
    send_email([$email], "AISU Registration Confirmed — $cName", base_template('Registration Confirmed', $content));
}

/**
 * Notify participant their payment was rejected / QR payment not verified.
 */
function send_payment_rejected(array $reg): void {
    $email = $reg['email'] ?? '';
    if (!$email) return;
    $name  = $reg['name'] ?? 'Participant';
    $regId = $reg['registration_id'] ?? $reg['_id'] ?? '';
    $safeName = htmlspecialchars($name);
    $safeId   = htmlspecialchars($regId);
    $content = <<<HTML
    <p>Dear <strong>$safeName</strong>,</p>
    <p>Unfortunately, the payment associated with your registration <strong>$safeId</strong> could not be verified and has been <strong style="color:#dc3545;">rejected</strong>.</p>
    <p>Possible reasons include an incorrect UTR/reference number, payment not received, or amount mismatch.</p>
    <p>Please log in to the portal to re-submit your payment details or contact us at <a href="mailto:aisu4india@gmail.com">aisu4india@gmail.com</a> with your payment proof.</p>
    <p style="color:#6c757d;font-size:13px;">This is an automated notification from the AISU Portal.</p>
HTML;
    send_email([$email], "AISU — Payment Verification Failed ($safeId)", base_template('Payment Rejected', $content));
}

/**
 * Override/wrapper: notify student their online application was approved.
 * Signature updated to match new students.php calls: (array $student, string $studentId, string $tempPwd)
 * The old send_student_approved(array, string defaultPassword) is replaced below.
 */
// NOTE: The original send_student_approved is defined earlier in this file with signature
// (array $student, string $defaultPassword). We alias/override it here with the new 3-arg signature.
// Since PHP doesn't support overloading, we rename the old one conceptually and add the new version.
// The old calls in the file (if any) must be updated. New routes/students.php calls:
//   send_student_approved($student, $studentId, $tempPwd)
// This function is defined after the original, so it will not conflict — we simply undefine the old
// approach by using a wrapper that accepts the third arg.
// Because PHP can't redefine functions, we use a unique name below and update students.php to call it.
// Actually we wrap through send_account_created which accepts all needed args.
// The authoritative new function:
function send_student_account_created(array $student, string $studentId, string $tempPwd): void {
    $email = $student['email'] ?? '';
    $name  = $student['fullname'] ?? $student['name'] ?? 'Student';
    if (!$email) return;
    send_account_created($email, $name, $studentId, $tempPwd, 'Student');
}

/**
 * Notify all earlier participants and registered colleges/schools when an event goes active.
 */
function send_event_announcement_email(array $event): int {
    $title = htmlspecialchars($event['title'] ?? 'New AISU Event');
    $code  = htmlspecialchars($event['event_id'] ?? $event['event_code'] ?? '');
    $date  = htmlspecialchars($event['event_date'] ?? 'TBA');
    $desc  = nl2br(htmlspecialchars($event['description'] ?? ''));
    $url   = 'https://aisu4india.in/competition';

    $recipients = [];
    try {
        $pRows = DB::query("SELECT participant_email AS email, MAX(participant_name) AS name FROM event_registrations WHERE participant_email IS NOT NULL AND participant_email <> '' GROUP BY participant_email");
        foreach ($pRows as $r) {
            $e = strtolower(trim($r['email'] ?? ''));
            if ($e && filter_var($e, FILTER_VALIDATE_EMAIL) && !isset($recipients[$e])) $recipients[$e] = trim((string)($r['name'] ?? ''));
        }
    } catch (Throwable $e) {}
    try {
        $cRows = DB::query("SELECT email, COALESCE(NULLIF(head_name,''), institute_name) AS name FROM colleges WHERE email IS NOT NULL AND email <> ''");
        foreach ($cRows as $r) {
            $e = strtolower(trim($r['email'] ?? ''));
            if ($e && filter_var($e, FILTER_VALIDATE_EMAIL) && !isset($recipients[$e])) $recipients[$e] = trim((string)($r['name'] ?? ''));
        }
    } catch (Throwable $e) {}

    if (empty($recipients)) return 0;

    $contentTpl = <<<HTML
    <p>Dear <strong>{name}</strong>,</p>
    <p>AISU is excited to announce a new event / competition: <strong>$title</strong> ($code).</p>
    <div style="background:#f8f9fa;border-left:4px solid #ff6f0f;padding:16px;border-radius:4px;margin:20px 0;">
      <strong>Event:</strong> $title<br>
      <strong>Date:</strong> $date<br>
      <strong>Details:</strong> $desc
    </div>
    <p><a href="$url" style="display:inline-block;padding:10px 20px;background:#ff6f0f;color:#fff;text-decoration:none;border-radius:6px;font-weight:bold;">View &amp; Register Now</a></p>
    <p style="color:#6c757d;font-size:13px;">You are receiving this because you participated in a previous AISU event or your institution is registered in the AISU College/School Database.</p>
HTML;

    $sent = 0;
    foreach ($recipients as $recipient => $rName) {
        try {
            $displayName = $rName !== '' ? $rName : 'Participant';
            $content = email_render_placeholders($contentTpl, ['name' => $displayName, 'email' => $recipient], true);
            send_email([$recipient], "New AISU Event: $title", base_template('New AISU Event Announcement', $content));
            $sent++;
        } catch (Throwable $e) {}
    }
    return $sent;
}

/**
 * Notify ICell proposal applicant when proposal status or funding is updated.
 */
function send_icell_status_update(array $proposal, string $newStatus, string $notes = ''): void {
    $email = trim($proposal['email'] ?? $proposal['applicant_email'] ?? '');
    if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) return;
    $name = htmlspecialchars($proposal['applicant_name'] ?? $proposal['name'] ?? 'Innovator');
    $pid  = htmlspecialchars($proposal['proposal_id'] ?? $proposal['_id'] ?? '');
    $title = htmlspecialchars($proposal['title'] ?? '');
    $st   = htmlspecialchars(strtoupper($newStatus));
    $nt   = nl2br(htmlspecialchars($notes ?: ($proposal['icell_notes'] ?? '')));
    $content = <<<HTML
    <p>Dear <strong>$name</strong>,</p>
    <p>There is an update on your AISU Innovation Cell (ICell) proposal <strong>$pid</strong> ($title).</p>
    <div style="background:#f8f9fa;border-left:4px solid #ff6f0f;padding:16px;border-radius:4px;margin:20px 0;">
      <strong>Current Status:</strong> $st<br>
      <strong>Admin Notes:</strong> $nt
    </div>
    <p style="color:#6c757d;font-size:13px;">This is an automated notification from the AISU Innovation Cell.</p>
HTML;
    send_email([$email], "AISU ICell Update — $pid ($st)", base_template('ICell Proposal Status Update', $content));
}

/**
 * Notify internship applicant when application is approved, rejected, or updated.
 */
function send_internship_status_update(array $intern, string $newStatus, string $regNo = '', string $reason = ''): void {
    $email = trim($intern['email'] ?? '');
    if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) return;
    $name = htmlspecialchars($intern['fullname'] ?? $intern['name'] ?? 'Applicant');
    $st   = htmlspecialchars(strtoupper($newStatus));
    $regHtml = $regNo ? "<strong>Registration Number:</strong> " . htmlspecialchars($regNo) . "<br>" : '';
    $rsnHtml = $reason ? "<strong>Remarks:</strong> " . htmlspecialchars($reason) . "<br>" : '';
    $content = <<<HTML
    <p>Dear <strong>$name</strong>,</p>
    <p>Your AISU Internship application status has been updated to <strong>$st</strong>.</p>
    <div style="background:#f8f9fa;border-left:4px solid #ff6f0f;padding:16px;border-radius:4px;margin:20px 0;">
      $regHtml
      <strong>Status:</strong> $st<br>
      $rsnHtml
    </div>
    <p style="color:#6c757d;font-size:13px;">This is an automated notification from the AISU Internship Portal.</p>
HTML;
    send_email([$email], "AISU Internship Status — $st", base_template('Internship Application Update', $content));
}

/**
 * Notify organization when affiliation status is approved, rejected, or updated.
 */
function send_affiliation_status_update(array $aff, string $newStatus, string $reason = ''): void {
    $email = trim($aff['email'] ?? '');
    if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) return;
    $org  = htmlspecialchars($aff['org_name'] ?? 'Organization');
    $aid  = htmlspecialchars($aff['affiliation_id'] ?? $aff['_id'] ?? '');
    $st   = htmlspecialchars(strtoupper($newStatus));
    $rsnHtml = $reason ? "<strong>Remarks:</strong> " . htmlspecialchars($reason) . "<br>" : '';
    $content = <<<HTML
    <p>Dear <strong>$org</strong>,</p>
    <p>Your AISU Organizational Affiliation request (<strong>$aid</strong>) status has been updated to <strong>$st</strong>.</p>
    <div style="background:#f8f9fa;border-left:4px solid #ff6f0f;padding:16px;border-radius:4px;margin:20px 0;">
      <strong>Affiliation ID:</strong> $aid<br>
      <strong>Status:</strong> $st<br>
      $rsnHtml
    </div>
    <p style="color:#6c757d;font-size:13px;">This is an automated notification from AISU.</p>
HTML;
    send_email([$email], "AISU Affiliation Update — $aid ($st)", base_template('Affiliation Status Update', $content));
}
