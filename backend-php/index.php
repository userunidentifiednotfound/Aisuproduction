<?php
// =============================================================
//  AISU Backend — index.php (PHP Router / Entry Point)
//  Mirrors Flask app.py with all blueprint routes
// =============================================================

// Never expose PHP errors or stack traces to clients
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED);
header('Content-Type: application/json; charset=UTF-8');
header_remove('X-Powered-By');

set_exception_handler(function (Throwable $e) {
    error_log('[AISU API] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => false, 'message' => 'Server error. Please try again later.']);
    exit;
});
// Security headers
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Cache-Control: no-store');
// The PHP built-in dev server is single-threaded; closing each connection
// prevents idle keep-alive sockets from blocking other requests.
if (PHP_SAPI === 'cli-server') {
    header('Connection: close');
}

// ── CORS: same-origin by default, plus explicit allowlist from .env ──
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $originHost = parse_url($origin, PHP_URL_HOST) ?: '';
    $originPort = parse_url($origin, PHP_URL_PORT);
    $sameHost = ($originHost === parse_url('http://' . $host, PHP_URL_HOST));
    $isLocalDev = in_array($originHost, ['localhost', '127.0.0.1', '::1'], true);
    $extra = array_filter(array_map('trim', explode(',', getenv('CORS_ALLOWED_ORIGINS') ?: '')));
    if ($sameHost || $isLocalDev || in_array($origin, $extra, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
        header('Access-Control-Max-Age: 3600');
    }
    unset($originPort);
}

// Handle preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/security_guard.php';
aisu_security_guard_run();
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/utils.php';
require_once __DIR__ . '/jwt_handler.php';
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/points_lib.php';

// ── BLOCKED IP ENFORCEMENT (Security Operations) ─────────────
try {
    ensure_security_tables();
    $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if ($clientIp !== '' && !in_array($clientIp, ['127.0.0.1', '::1'], true)) {
        $blockedRow = DB::queryFirst("SELECT _id FROM security_blocked_ips WHERE ip_address = ? AND is_active = 1 AND (expires_at IS NULL OR expires_at > NOW()) LIMIT 1", [$clientIp]);
        if ($blockedRow) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access blocked by Security Operations.']);
            exit;
        }
    }
} catch (Throwable $e) {}


// ── Parse request ────────────────────────────────────────────
$method = $_SERVER['REQUEST_METHOD'];
$uri    = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// Remove base path if running in subdirectory
$basePath = dirname($_SERVER['SCRIPT_NAME']);
if ($basePath !== '/' && $basePath !== '\\') {
    $uri = substr($uri, strlen($basePath));
}
$uri = '/' . ltrim($uri, '/');
// Normalize /backend-php/api prefix (root router and Apache rewrite)
if (strpos($uri, '/backend-php/api') === 0) {
    $uri = substr($uri, strlen('/backend-php'));
}
if ($uri === '' || $uri === '/backend-php') $uri = '/';
if (strpos($uri, '/backend-php/api') === 0) $uri = substr($uri, strlen('/backend-php'));

// ── Route map ────────────────────────────────────────────────
// Root
if ($uri === '/' && $method === 'GET') {
    echo json_encode([
        'status'  => 'AISU Backend Running (PHP)',
        'version' => '2.1.0-php',
        'docs'    => '/api/health',
    ]);
    exit;
}

// Health + Dashboard Stats
if ($uri === '/api/health' && $method === 'GET') {
    // Part 1: Count ONLY officially active Team Members (approved + privilege_active=1 + not suspended/terminated/resigned/dismissed/closed)
    $pmTotal    = (int)(DB::queryFirst("SELECT COUNT(*) as c FROM primary_members WHERE app_status = 'approved' AND COALESCE(privilege_active, 0) = 1 AND LOWER(COALESCE(renewal_status,'active')) NOT IN ('suspended','terminated','resigned','dismissed','closed','inactive') AND LOWER(COALESCE(role_status,'active')) NOT IN ('suspended','terminated','resigned','dismissed','closed','inactive')")['c'] ?? 0);
    // Performance: aggregate counts in SQL instead of loading full tables.
    $cacheKey = 'aisu_health_base_v1.json';
    $cachePath = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . $cacheKey;
    $basePayload = null;
    if (is_file($cachePath) && (time() - (int)@filemtime($cachePath)) < 20) {
        $cachedRaw = @file_get_contents($cachePath);
        $decoded = $cachedRaw ? json_decode($cachedRaw, true) : null;
        if (is_array($decoded) && !empty($decoded['status'])) $basePayload = $decoded;
    }
    if ($basePayload !== null) {
        $isSuperAdminReq = false;
        $authHdr = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+(\S+)$/i', $authHdr, $mAuth)) {
            $dec = JWTHandler::decode($mAuth[1]);
            if ($dec && ($dec['role'] ?? '') === 'super_admin') $isSuperAdminReq = true;
        }
        if ($isSuperAdminReq) {
            ensure_payment_schema();
            $basePayload['payments'] = aisu_health_payments_snapshot();
        }
        echo json_encode($basePayload);
        exit;
    }

    $smCounts = DB::queryFirst("SELECT COUNT(*) AS total, SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending, SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) AS approved FROM student_members");
    $smTotal    = (int)($smCounts['total'] ?? 0);
    $smPending  = (int)($smCounts['pending'] ?? 0);
    $smApproved = (int)($smCounts['approved'] ?? 0);
    $cmpCounts  = DB::queryFirst("SELECT COUNT(*) AS total, SUM(CASE WHEN status IN ('pending','under_review') THEN 1 ELSE 0 END) AS pending, SUM(CASE WHEN status IN ('resolved','closed') THEN 1 ELSE 0 END) AS resolved FROM complaints");
    $cmpTotal    = (int)($cmpCounts['total'] ?? 0);
    $cmpPending  = (int)($cmpCounts['pending'] ?? 0);
    $cmpResolved = (int)($cmpCounts['resolved'] ?? 0);
    $crtTotal    = (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM certificates")['c'] ?? 0);
    $pmPending  = (int)(DB::queryFirst("SELECT COUNT(*) as c FROM primary_members WHERE app_status = 'pending'")['c'] ?? 0);
    $pmApproved = $pmTotal;
    $pmRejected = (int)(DB::queryFirst("SELECT COUNT(*) as c FROM primary_members WHERE app_status = 'rejected'")['c'] ?? 0);

    ensure_payment_schema();
    $pmFeeAmt = floatval(get_org_setting('fee_primary_membership', PRIMARY_MEMBERSHIP_FEE));
    $smFeeAmt = floatval(get_org_setting('fee_student_membership', STUDENT_MEMBERSHIP_FEE));
    $pmRazorpay = (int)(DB::queryFirst("SELECT COUNT(*) as c FROM primary_members WHERE razorpay_payment_id != '' AND razorpay_payment_id IS NOT NULL AND COALESCE(payment_status,'verified') = 'verified'")['c'] ?? 0);
    $pmQrVerified = (int)(DB::queryFirst("SELECT COUNT(*) as c FROM primary_members WHERE (razorpay_payment_id = '' OR razorpay_payment_id IS NULL) AND (payment_proof != '' AND payment_proof IS NOT NULL OR utr_number != '') AND payment_status = 'verified'")['c'] ?? 0);
    $pmQrPending = (int)(DB::queryFirst("SELECT COUNT(*) as c FROM primary_members WHERE (razorpay_payment_id = '' OR razorpay_payment_id IS NULL) AND (payment_proof != '' AND payment_proof IS NOT NULL OR payment_method = 'phonepe_qr') AND COALESCE(payment_status,'pending') = 'pending'")['c'] ?? 0);

    $smPay = DB::queryFirst("SELECT
        SUM(CASE WHEN razorpay_payment_id <> '' AND razorpay_payment_id IS NOT NULL AND LOWER(COALESCE(payment_status,'')) IN ('','verified') THEN 1 ELSE 0 END) AS rzp,
        SUM(CASE WHEN (razorpay_payment_id = '' OR razorpay_payment_id IS NULL) AND (payment_proof <> '' AND payment_proof IS NOT NULL OR payment_method = 'phonepe_qr') AND LOWER(COALESCE(payment_status,'')) = 'verified' THEN 1 ELSE 0 END) AS qr_ok,
        SUM(CASE WHEN (razorpay_payment_id = '' OR razorpay_payment_id IS NULL) AND (payment_proof <> '' AND payment_proof IS NOT NULL OR payment_method = 'phonepe_qr') AND LOWER(COALESCE(payment_status,'')) IN ('','pending') THEN 1 ELSE 0 END) AS qr_pending
        FROM student_members");
    $smRazorpay   = (int)($smPay['rzp'] ?? 0);
    $smQrVerified = (int)($smPay['qr_ok'] ?? 0);
    $smQrPending  = (int)($smPay['qr_pending'] ?? 0);
    $evAgg = DB::queryFirst("SELECT
        SUM(CASE WHEN payment_method = 'razorpay' AND LOWER(COALESCE(payment_status,'')) = 'verified' THEN 1 ELSE 0 END) AS rzp,
        SUM(CASE WHEN payment_method = 'phonepe_qr' AND LOWER(COALESCE(payment_status,'')) = 'verified' THEN 1 ELSE 0 END) AS qr_ok,
        SUM(CASE WHEN payment_method = 'phonepe_qr' AND LOWER(COALESCE(payment_status,'')) = 'pending' THEN 1 ELSE 0 END) AS qr_pending,
        SUM(CASE WHEN LOWER(COALESCE(payment_status,'')) = 'verified' THEN COALESCE(amount,0) ELSE 0 END) AS revenue
        FROM event_registrations WHERE payment_method IN ('razorpay','phonepe_qr')");
    $evRazorpay   = (int)($evAgg['rzp'] ?? 0);
    $evQrVerified = (int)($evAgg['qr_ok'] ?? 0);
    $evQrPending  = (int)($evAgg['qr_pending'] ?? 0);
    $evRev        = floatval($evAgg['revenue'] ?? 0);
    $razorpayPayments = $pmRazorpay + $smRazorpay + $evRazorpay;
    $qrPayments       = $pmQrVerified + $smQrVerified + $evQrVerified;
    $pendingManualPayments = $pmQrPending + $smQrPending + $evQrPending;
    $totalRevenue = ($pmRazorpay + $pmQrVerified) * $pmFeeAmt + ($smRazorpay + $smQrVerified) * $smFeeAmt + $evRev;

    // Server info
    $phpVersion = phpversion();
    $serverSoftware = $_SERVER['SERVER_SOFTWARE'] ?? 'Built-in PHP Server';
    $serverTime = gmdate('Y-m-d\TH:i:s\Z');

    // Disk / storage info
    $dataDir = DATA_DIR;
    $diskFree = @disk_free_space($dataDir) ?: 0;
    $diskTotal = @disk_total_space($dataDir) ?: 0;
    $diskUsedPercent = $diskTotal > 0 ? round((1 - $diskFree / $diskTotal) * 100, 1) : 0;

    // Count total JSON data files and their sizes
    $dataFiles = glob($dataDir . '/*.json');
    $dataFileCount = count($dataFiles);
    $dataSizeBytes = 0;
    foreach ($dataFiles as $df) {
        $dataSizeBytes += filesize($df);
    }

    // Expiring memberships (within 90 days) — only rows that have an expiry date.
    $expiringCount = 0;
    $now = new DateTime();
    $todayStr = $now->format('Y-m-d');
    $limitStr = (clone $now)->modify('+90 days')->format('Y-m-d');
    foreach (['primary_members' => "app_status = 'approved'", 'student_members' => "status = 'approved'"] as $tbl => $cond) {
        try {
            $expRows = DB::query("SELECT expiry_date FROM `$tbl` WHERE $cond AND expiry_date IS NOT NULL AND expiry_date >= ? AND expiry_date <= ?", [$todayStr, $limitStr]);
            $expiringCount += count($expRows);
        } catch (Throwable $e) {}
    }

    // Admin user count — SQL aggregate, not a full users table scan.
    $userAgg = DB::queryFirst("SELECT COUNT(*) AS total, SUM(CASE WHEN role IN ('super_admin','org_member') THEN 1 ELSE 0 END) AS admins FROM users");
    $userTotal  = (int)($userAgg['total'] ?? 0);
    $adminUsers = (int)($userAgg['admins'] ?? 0);

    $isSuperAdminReq = false;
    $authHdr = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/^Bearer\s+(\S+)$/i', $authHdr, $mAuth)) {
        $dec = JWTHandler::decode($mAuth[1]);
        if ($dec && ($dec['role'] ?? '') === 'super_admin') $isSuperAdminReq = true;
    }

    // Live geographic counts (active records only, actual DB values, 0 when empty)
    $stateSet = [];
    $districtSet = [];
    try {
        foreach (DB::query("SELECT state, district FROM primary_members WHERE app_status = 'approved' AND COALESCE(privilege_active, 0) = 1 AND LOWER(COALESCE(renewal_status,'active')) NOT IN ('suspended','terminated','resigned','dismissed','closed','inactive') AND LOWER(COALESCE(role_status,'active')) NOT IN ('suspended','terminated','resigned','dismissed','closed','inactive') LIMIT 5000") as $r) {
            $st = strtolower(trim((string)($r['state'] ?? '')));
            $ds = strtolower(trim((string)($r['district'] ?? '')));
            if ($st !== '') $stateSet[$st] = true;
            if ($ds !== '') $districtSet[$st . '|' . $ds] = true;
        }
    } catch (Throwable $e) {}
    try {
        foreach (DB::query("SELECT DISTINCT state, district FROM student_members WHERE status = 'approved'") as $s) {
            $st = strtolower(trim((string)($s['state'] ?? '')));
            $ds = strtolower(trim((string)($s['district'] ?? '')));
            if ($st !== '') $stateSet[$st] = true;
            if ($ds !== '') $districtSet[$st . '|' . $ds] = true;
        }
    } catch (Throwable $e) {}

    // Active public statistics (used by the public home counters)
    $countSafe = function (string $sql): int {
        try {
            return (int)(DB::queryFirst($sql)['c'] ?? 0);
        } catch (Throwable $e) {
            return 0;
        }
    };
    $activeStudentMembers   = $smApproved;
    $competitionsCompleted  = $countSafe("SELECT COUNT(*) AS c FROM competitions WHERE LOWER(COALESCE(status,'')) = 'completed'");
    $complaintsSolved       = $cmpResolved;
    $internshipsConducted   = $countSafe("SELECT COUNT(*) AS c FROM internship_programs WHERE LOWER(COALESCE(status,'')) IN ('approved','completed')");
    $internshipParticipants = $countSafe("SELECT COUNT(*) AS c FROM internships WHERE LOWER(COALESCE(status,'')) IN ('approved','completed')");
    $activeSurveys          = $countSafe("SELECT COUNT(*) AS c FROM surveys WHERE LOWER(COALESCE(status,'')) IN ('closed','completed')");
    $activeAffiliations     = $countSafe("SELECT COUNT(*) AS c FROM affiliations WHERE status = 'approved'");
    $activeIcellProposals   = $countSafe("SELECT COUNT(*) AS c FROM innovations WHERE LOWER(COALESCE(status,'')) = 'approved'");

    $healthPayload = [
        'status'      => 'ok',
        'service'     => 'AISU API v2.1 (PHP)',
        'collections' => [
            'primary_members'  => $pmTotal,
            'organization_members' => $pmTotal,
            'active_student_members' => $activeStudentMembers,
            'competitions_completed' => $competitionsCompleted,
            'complaints_solved' => $complaintsSolved,
            'internships_conducted' => $internshipsConducted,
            'internship_participants' => $internshipParticipants,
            'surveys'          => $activeSurveys,
            'organization_affiliations' => $activeAffiliations,
            'icell_proposals'  => $activeIcellProposals,
            'student_members'  => $smTotal,
            'complaints'       => $cmpTotal,
            'competitions'     => DB::count('competitions'),
            'certificates'     => $crtTotal,
            'cert_templates'   => DB::count('cert_templates'),
            'internships'      => DB::count('internships'),
            'innovations'      => DB::count('innovations'),
            'affiliations'     => DB::count('affiliations'),
            'users'            => $userTotal,
            'states_covered'   => count($stateSet),
            'districts_active' => count($districtSet),
        ],
        'breakdown' => [
            'pm_pending'   => $pmPending,
            'pm_approved'  => $pmApproved,
            'pm_rejected'  => $pmRejected,
            'sm_pending'   => $smPending,
            'sm_approved'  => $smApproved,
            'cmp_pending'  => $cmpPending,
            'cmp_resolved' => $cmpResolved,
        ],
        'server' => [
            'php_version'     => $phpVersion,
            'server_software' => $serverSoftware,
            'server_time'     => $serverTime,
            'status'          => 'online',
        ],
        'database' => [
            'collections'    => $dataFileCount,
            'total_records'  => array_sum([
                $pmTotal, $smTotal, $cmpTotal, $crtTotal,
                DB::count('competitions'), DB::count('internships'),
                DB::count('innovations'), DB::count('affiliations'),
                $userTotal, DB::count('cert_templates'),
                DB::count('contacts'), DB::count('newsletter'),
            ]),
            'data_size_kb' => round($dataSizeBytes / 1024, 1),
            'status'       => 'connected',
        ],
        'storage' => [
            'disk_free_kb'     => round($diskFree / 1024, 0),
            'disk_total_kb'    => round($diskTotal / 1024, 0),
            'disk_used_pct'    => $diskUsedPercent,
            'data_files_count' => $dataFileCount,
        ],
        'system' => [
            'expiring_memberships' => $expiringCount,
            'admin_users'           => $adminUsers,
            'upload_dirs'           => count(glob(UPLOAD_DIR . '/*', GLOB_ONLYDIR)),
        ],
    ];
    if ($isSuperAdminReq) {
        $healthPayload['payments'] = [
            'razorpay_count'       => $razorpayPayments,
            'qr_count'             => $qrPayments,
            'pending_manual_count' => $pendingManualPayments,
            'total_payments'       => $razorpayPayments + $qrPayments,
            'estimated_revenue'    => $totalRevenue,
        ];
    }
    // Cache the base payload briefly so dashboard refreshes stay fast.
    try {
        @file_put_contents($cachePath, json_encode($healthPayload), LOCK_EX);
    } catch (Throwable $e) {}
    echo json_encode($healthPayload);
    exit;
}

if (!function_exists('aisu_health_payments_snapshot')) {
    function aisu_health_payments_snapshot(): array {
        $pmFeeAmt = floatval(get_org_setting('fee_primary_membership', PRIMARY_MEMBERSHIP_FEE));
        $smFeeAmt = floatval(get_org_setting('fee_student_membership', STUDENT_MEMBERSHIP_FEE));
        $pmRzp = (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM primary_members WHERE razorpay_payment_id != '' AND razorpay_payment_id IS NOT NULL AND COALESCE(payment_status,'verified') = 'verified'")['c'] ?? 0);
        $pmQr  = (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM primary_members WHERE (razorpay_payment_id = '' OR razorpay_payment_id IS NULL) AND (payment_proof != '' AND payment_proof IS NOT NULL OR utr_number != '') AND payment_status = 'verified'")['c'] ?? 0);
        $pmPend = (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM primary_members WHERE (razorpay_payment_id = '' OR razorpay_payment_id IS NULL) AND (payment_proof != '' AND payment_proof IS NOT NULL OR payment_method = 'phonepe_qr') AND COALESCE(payment_status,'pending') = 'pending'")['c'] ?? 0);
        $smPay = DB::queryFirst("SELECT SUM(CASE WHEN razorpay_payment_id <> '' AND razorpay_payment_id IS NOT NULL AND LOWER(COALESCE(payment_status,'')) IN ('','verified') THEN 1 ELSE 0 END) AS rzp, SUM(CASE WHEN (razorpay_payment_id = '' OR razorpay_payment_id IS NULL) AND (payment_proof <> '' AND payment_proof IS NOT NULL OR payment_method = 'phonepe_qr') AND LOWER(COALESCE(payment_status,'')) = 'verified' THEN 1 ELSE 0 END) AS qr_ok, SUM(CASE WHEN (razorpay_payment_id = '' OR razorpay_payment_id IS NULL) AND (payment_proof <> '' AND payment_proof IS NOT NULL OR payment_method = 'phonepe_qr') AND LOWER(COALESCE(payment_status,'')) IN ('','pending') THEN 1 ELSE 0 END) AS qr_pending FROM student_members");
        $evAgg = DB::queryFirst("SELECT SUM(CASE WHEN payment_method = 'razorpay' AND LOWER(COALESCE(payment_status,'')) = 'verified' THEN 1 ELSE 0 END) AS rzp, SUM(CASE WHEN payment_method = 'phonepe_qr' AND LOWER(COALESCE(payment_status,'')) = 'verified' THEN 1 ELSE 0 END) AS qr_ok, SUM(CASE WHEN payment_method = 'phonepe_qr' AND LOWER(COALESCE(payment_status,'')) = 'pending' THEN 1 ELSE 0 END) AS qr_pending, SUM(CASE WHEN LOWER(COALESCE(payment_status,'')) = 'verified' THEN COALESCE(amount,0) ELSE 0 END) AS revenue FROM event_registrations WHERE payment_method IN ('razorpay','phonepe_qr')");
        $rzp = $pmRzp + (int)($smPay['rzp'] ?? 0) + (int)($evAgg['rzp'] ?? 0);
        $qr  = $pmQr + (int)($smPay['qr_ok'] ?? 0) + (int)($evAgg['qr_ok'] ?? 0);
        $pend = $pmPend + (int)($smPay['qr_pending'] ?? 0) + (int)($evAgg['qr_pending'] ?? 0);
        $rev = ($pmRzp + $pmQr) * $pmFeeAmt + ((int)($smPay['rzp'] ?? 0) + (int)($smPay['qr_ok'] ?? 0)) * $smFeeAmt + floatval($evAgg['revenue'] ?? 0);
        return ['razorpay_count' => $rzp, 'qr_count' => $qr, 'pending_manual_count' => $pend, 'total_payments' => $rzp + $qr, 'estimated_revenue' => $rev];
    }
}

// ── Route to blueprints ──────────────────────────────────────
$routes = [
    '/api/auth'           => 'routes/auth.php',
    '/api/members'        => 'routes/members.php',
    '/api/students'       => 'routes/students.php',
    '/api/complaints'     => 'routes/complaint.php',
    '/api/contact'        => 'routes/contact.php',
    '/api/internship'     => 'routes/internship.php',
    '/api/affiliation'    => 'routes/affiliation.php',
    '/api/certs'          => 'routes/certs.php',
    '/api/admin'          => 'routes/admin.php',
    '/api/events'         => 'routes/events.php',   // new unified events/competitions
    '/api/competitions'   => 'routes/events.php',   // alias
    '/api/register'       => 'routes/events.php',   // alias for registration
    '/api/icell'          => 'routes/icell.php',
    '/api/quiz'           => 'routes/quiz.php',
    '/api/proctoring'     => 'routes/proctoring.php',
        '/api/newsletter'      => 'routes/newsletter.php',
    '/api/email-center'    => 'routes/email_center.php',
    '/api/cert-templates' => 'routes/cert_templates.php',
    '/api/rbac'           => 'routes/rbac.php',
    '/api/colleges'       => 'routes/colleges.php',
    '/api/jurisdictions'  => 'routes/jurisdictions.php',
    '/api/ai'             => 'routes/ai.php',
    '/api/account'        => 'routes/account.php',
    '/api/awards'         => 'routes/winners.php',
    '/api/payment'        => 'routes/payment.php',
    '/api/viksit-bharat'  => 'routes/vb_registrations.php',
    '/api/activity'       => 'routes/activity.php',
    '/api/petitions'      => 'routes/petition.php',
    '/api/finance'        => 'routes/finance.php',
    '/api/reports'        => 'routes/reports.php',
    '/api/referrals'      => 'routes/referrals.php',
    '/api/surveys'        => 'routes/surveys.php',
    '/api/chat'           => 'routes/chat.php',
    '/api/track'          => 'routes/track.php',
];

foreach ($routes as $prefix => $file) {
    if (strpos($uri, $prefix) === 0) {
        // Extract sub-path after prefix
        $subPath = substr($uri, strlen($prefix)) ?: '/';
        if ($subPath === '') $subPath = '/';

        $routeFile = __DIR__ . '/' . $file;
        if (file_exists($routeFile)) {
            // Make $subPath and $method available to route files
            $GLOBALS['SUB_PATH'] = $subPath;
            $GLOBALS['METHOD']   = $method;
            require $routeFile;
        } else {
            err('Route handler not found', 500);
        }
        exit;
    }
}

// ── 404 ──────────────────────────────────────────────────────
http_response_code(404);
echo json_encode(['success' => false, 'message' => 'Endpoint not found']);
