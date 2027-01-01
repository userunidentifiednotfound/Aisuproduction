<?php
// =============================================================
//  AISU Backend — config.php (Configuration)
// =============================================================

// ── Load .env file if present (cPanel deployment) ────────────
$envFile = __DIR__ . '/.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0) continue;
        if (strpos($line, '=') !== false) {
            list($key, $val) = explode('=', $line, 2);
            $key = trim($key);
            $val = trim($val);
            // Remove surrounding quotes
            if ((strpos($val, '"') === 0 && strrpos($val, '"') === strlen($val)-1) ||
                (strpos($val, "'") === 0 && strrpos($val, "'") === strlen($val)-1)) {
                $val = substr($val, 1, -1);
            }
            if (getenv($key) === false) {
                putenv("$key=$val");
                $_ENV[$key] = $val;
            }
        }
    }
}

define('BASE_DIR', __DIR__);
define('DATA_DIR', BASE_DIR . '/data');
define('UPLOAD_DIR', BASE_DIR . '/uploads');

// Create writable runtime directories before generating persistent secrets.
$dirs = [
    DATA_DIR,
    UPLOAD_DIR . '/govtid',
    UPLOAD_DIR . '/payment',
    UPLOAD_DIR . '/photo',
    UPLOAD_DIR . '/sign',
    UPLOAD_DIR . '/complaint',
    UPLOAD_DIR . '/cert_templates',
    UPLOAD_DIR . '/certificates',
    UPLOAD_DIR . '/resume',
    UPLOAD_DIR . '/submissions',
    UPLOAD_DIR . '/innovations',
    UPLOAD_DIR . '/press',
    UPLOAD_DIR . '/gallery',
    UPLOAD_DIR . '/content',
    UPLOAD_DIR . '/email_attachments',
];
foreach ($dirs as $d) {
    if (!is_dir($d) && !mkdir($d, 0755, true) && !is_dir($d)) {
        throw new RuntimeException('Unable to create runtime directory: ' . $d);
    }
}

// JWT Configuration — secret must come from environment (.env), never hardcoded.
$jwtSecret = getenv('JWT_SECRET_KEY') ?: '';
if ($jwtSecret === '') {
    // Fallback: persist a random secret outside the web root's code path (data dir)
    $secretFile = DATA_DIR . '/.jwt_secret';
    if (is_file($secretFile)) {
        $jwtSecret = trim((string) file_get_contents($secretFile));
    }
    if ($jwtSecret === '') {
        $generatedSecret = bin2hex(random_bytes(32));
        $secretHandle = fopen($secretFile, 'x');
        if ($secretHandle !== false) {
            $written = fwrite($secretHandle, $generatedSecret);
            fclose($secretHandle);
            if ($written !== strlen($generatedSecret)) {
                unlink($secretFile);
                throw new RuntimeException('Unable to persist the generated JWT secret; configure JWT_SECRET_KEY.');
            }
            if (DIRECTORY_SEPARATOR !== '\\' && !chmod($secretFile, 0600)) {
                throw new RuntimeException('Unable to restrict permissions on the generated JWT secret; configure JWT_SECRET_KEY.');
            }
            $jwtSecret = $generatedSecret;
        } elseif (is_file($secretFile)) {
            $jwtSecret = trim((string) file_get_contents($secretFile));
        } else {
            throw new RuntimeException('Unable to create a persistent JWT secret; configure JWT_SECRET_KEY.');
        }
        if ($jwtSecret === '') {
            throw new RuntimeException('The persisted JWT secret is empty; configure JWT_SECRET_KEY.');
        }
    }
}
define('JWT_SECRET', $jwtSecret);
define('JWT_ACCESS_EXPIRY', 12 * 3600);    // 12 hours
define('JWT_REFRESH_EXPIRY', 30 * 86400);  // 30 days

// SMTP Configuration
define('SMTP_HOST', getenv('SMTP_HOST') ?: 'smtp.gmail.com');
define('SMTP_PORT', getenv('SMTP_PORT') ?: 587);
define('SMTP_USER', getenv('SMTP_USER') ?: 'aisu.itcell.web@gmail.com');
define('SMTP_PASS', getenv('SMTP_PASS') ?: '');
define('FROM_NAME', 'All India Students Union (AISU)');

// Max upload size
define('MAX_UPLOAD_SIZE', 50 * 1024 * 1024); // 50MB

// Allowed file extensions (images, videos, documents)
define('ALLOWED_EXTENSIONS', ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'ppt', 'pptx', 'docx', 'mp4', 'webm', 'mov', 'ogg', 'm4v', 'mp3', 'wav', 'm4a', 'aac', 'opus']);

// National officer emails
define('NATIONAL_EMAILS', [
    'president'       => 'president.aisu@gmail.com',
    'vice_president'  => 'vicepresident.aisu@gmail.com',
    'gen_secretary'   => 'secretary.aisu@gmail.com',
    'joint_secretary' => 'jointsec.aisu@gmail.com',
    'treasurer'       => 'treasurer.aisu@gmail.com',
    'it_cell'         => 'itcell.aisu@gmail.com',
    'admin'           => 'aisu4india@gmail.com',
]);

// Official organization contact number (shown for national team on public page)
define('ORG_OFFICIAL_PHONE', '+91 80748 53717');

// Razorpay Payment Gateway
define('RAZORPAY_KEY_ID', getenv('RAZORPAY_KEY_ID') ?: '');
define('RAZORPAY_KEY_SECRET', getenv('RAZORPAY_KEY_SECRET') ?: '');

// Membership Fee
define('PRIMARY_MEMBERSHIP_FEE', 20);
define('STUDENT_MEMBERSHIP_FEE', 10);

// Database Configuration (MySQL only)
define('DB_DRIVER', 'mysql');
define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_NAME', getenv('DB_NAME') ?: 'aisu_db');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');
define('DB_CHARSET', 'utf8mb4');

// Twilio SMS Configuration (for phone OTP delivery)
define('TWILIO_ACCOUNT_SID', getenv('TWILIO_ACCOUNT_SID') ?: '');
define('TWILIO_AUTH_TOKEN',  getenv('TWILIO_AUTH_TOKEN')  ?: '');
define('TWILIO_PHONE_NUMBER', getenv('TWILIO_PHONE_NUMBER') ?: '');

// LiveKit SFU Server (Group Quiz Video / Audio / Screen Share)
define('LIVEKIT_URL',        getenv('LIVEKIT_URL')        ?: '');
define('LIVEKIT_API_KEY',    getenv('LIVEKIT_API_KEY')    ?: '');
define('LIVEKIT_API_SECRET', getenv('LIVEKIT_API_SECRET') ?: '');
