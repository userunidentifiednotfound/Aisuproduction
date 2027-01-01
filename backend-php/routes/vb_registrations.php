<?php
// =============================================================
//  routes/vb_registrations.php — Viksit Bharat @2047 Registrations
//  Stores registrations in a CSV file for easy export.
//  CSV location: DATA_DIR . '/viksit_bharat_registrations.csv'
//  API prefix: /api/viksit-bharat
//  Includes payment routes (create-order, verify-payment)
// =============================================================

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

// Registration fee in INR
const VB_REGISTRATION_FEE = 20;

// CSV file path
$csvDir  = DATA_DIR;
$csvFile = $csvDir . '/viksit_bharat_registrations.csv';

// CSV headers
$CSV_HEADERS = [
    'Registration ID',
    'Full Name',
    'Email',
    'Mobile',
    'DOB',
    'Gender',
    'State',
    'Institution',
    'Level',
    'Selected Competitions',
    'Is Student Member',
    'AISU Registration Number',
    'Payment ID',
    'Fee Status',
    'Registered At',
];

// ── Helper: Append a row to CSV (concurrent-safe) ────────────
function appendToCsv(string $file, array $headers, array $row): bool
{
    $dir = dirname($file);

    // Create directory if missing
    if (!is_dir($dir)) {
        if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
            error_log("Failed to create directory: $dir");
            return false;
        }
    }

    // Open for append — if file doesn't exist, fopen('a') creates it
    // Using 'a' mode avoids the TOCTOU race between file_exists + fopen('w')
    $fp = @fopen($file, 'a');

    if (!$fp) {
        error_log("Cannot open CSV: $file");
        return false;
    }

    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        error_log("Cannot lock CSV: $file");
        return false;
    }

    // Check if file was empty before we opened it (new file)
    $stat = fstat($fp);
    if ($stat['size'] === 0) {
        // Write UTF-8 BOM + headers for a brand-new file
        fwrite($fp, "\xEF\xBB\xBF");
        fputcsv($fp, $headers);
    }

    $result = fputcsv($fp, $row);

    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    return $result !== false;
}

// ── Helper: Generate registration ID (concurrent-safe) ──────
function genVBRegistrationId(): string {
    $seqFile = DATA_DIR . '/vb_registration_seq.txt';

    // Create the file if it doesn't exist
    if (!file_exists($seqFile)) {
        @file_put_contents($seqFile, '0', LOCK_EX);
    }

    $fh = @fopen($seqFile, 'c+');
    if (!$fh) {
        // Fallback: file can't be opened — use timestamp + random
        return 'VB2026-' . gmdate('His') . str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT);
    }

    $locked = false;
    $retries = 5;
    while ($retries > 0) {
        if (flock($fh, LOCK_EX)) {
            $locked = true;
            break;
        }
        usleep(50000); // 50ms
        $retries--;
    }

    if (!$locked) {
        fclose($fh);
        // Fallback: include PID + microtime for uniqueness
        return 'VB2026-' . str_pad((string) getmypid(), 4, '0', STR_PAD_LEFT) . substr((string) microtime(true), -4);
    }

    $size = filesize($seqFile) ?: 0;
    $seq = (int) trim($size > 0 ? fread($fh, $size) : '0');
    $seq++;
    rewind($fh);
    ftruncate($fh, 0);
    fwrite($fh, (string) $seq);
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);

    return 'VB2026-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
}

// ── GET /api/viksit-bharat/registrations — list all (JSON) ──
if ($path === '/registrations' && $method === 'GET') {
    if (!file_exists($csvFile)) {
        ok([], 'No registrations yet');
    }

    $rows = [];
    if (($fh = fopen($csvFile, 'r')) !== false) {
        $header = null;
        while (($line = fgetcsv($fh)) !== false) {
            if ($header === null) {
                $header = $line;
                continue;
            }
            $rows[] = array_combine($header, $line);
        }
        fclose($fh);
    }

    // Optional status filter
    $status = $_GET['status'] ?? null;
    if ($status) {
        $rows = array_values(array_filter($rows, fn($r) => ($r['Fee Status'] ?? '') === $status));
    }

    // Optional state filter
    $state = $_GET['state'] ?? null;
    if ($state) {
        $rows = array_values(array_filter($rows, fn($r) => strcasecmp($r['State'] ?? '', $state) === 0));
    }

    ok($rows, count($rows) . ' registrations');
}

// ── GET /api/viksit-bharat/export — download CSV ────────────
if ($path === '/export' && $method === 'GET') {
    if (!file_exists($csvFile)) {
        err('No registrations yet', 404);
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="viksit_bharat_registrations_' . gmdate('Y-m-d') . '.csv"');
    header('Content-Length: ' . filesize($csvFile));
    readfile($csvFile);
    exit;
}

// ── GET /api/viksit-bharat/stats — summary stats ────────────
if ($path === '/stats' && $method === 'GET') {
    if (!file_exists($csvFile)) {
        ok(['total' => 0, 'free' => 0, 'paid' => 0, 'by_state' => []]);
    }

    $rows = [];
    if (($fh = fopen($csvFile, 'r')) !== false) {
        $header = null;
        while (($line = fgetcsv($fh)) !== false) {
            if ($header === null) {
                $header = $line;
                continue;
            }
            $rows[] = array_combine($header, $line);
        }
        fclose($fh);
    }

    $total = count($rows);
    $free = count(array_filter($rows, fn($r) => ($r['Fee Status'] ?? '') === 'Free'));
    $paid = count(array_filter($rows, fn($r) => ($r['Fee Status'] ?? '') === 'Paid'));

    $byState = [];
    foreach ($rows as $r) {
        $state = $r['State'] ?? 'Unknown';
        $byState[$state] = ($byState[$state] ?? 0) + 1;
    }

    ok([
        'total'   => $total,
        'free'    => $free,
        'paid'    => $paid,
        'by_state' => $byState,
    ]);
}

// ── POST /api/viksit-bharat/register — save to CSV ──────────
if ($path === '/register' && $method === 'POST') {
    $data = get_request_data();

    // Validate required fields
    $required = ['fullname', 'email', 'mobile', 'dob', 'gender', 'state', 'institution', 'level'];
    $missing = validate_required($data, $required);
    if ($missing) {
        err('Missing required fields: ' . implode(', ', $missing));
    }

    $email = strtolower(trim($data['email']));
    $mobile = trim($data['mobile']);

    // ── Server-side mobile validation ──
    if (!preg_match('/^[6-9]\d{9}$/', $mobile)) {
        err('Invalid mobile number. Must be a 10-digit Indian mobile number starting with 6-9.');
    }

    $selectedComp = $data['selected_competitions'] ?? [];

    // Normalize competitions to a pipe-separated string
    if (is_array($selectedComp)) {
        $selectedCompStr = implode(' | ', $selectedComp);
    } else {
        $selectedCompStr = (string) $selectedComp;
    }

    $isStudentMember = !empty($data['is_student_member']) && $data['is_student_member'] !== 'false';
    $aisuRegNumber   = trim($data['aisu_reg_number'] ?? '');
    $paymentId       = trim($data['payment_id'] ?? '');
    $feeStatus       = !empty($paymentId) ? 'Paid' : ($isStudentMember ? 'Free' : 'Unpaid');

    $regId = genVBRegistrationId();
    $now   = gmdate('Y-m-d H:i:s') . ' UTC';

    $row = [
        $regId,
        trim($data['fullname']),
        $email,
        $mobile,
        trim($data['dob']),
        trim($data['gender']),
        trim($data['state']),
        trim($data['institution']),
        trim($data['level']),
        $selectedCompStr,
        $isStudentMember ? 'Yes' : 'No',
        $aisuRegNumber,
        $paymentId,
        $feeStatus,
        $now,
    ];

    $written = appendToCsv($csvFile, $CSV_HEADERS, $row);

    if ($written) {
        ok([
            'registration_id' => $regId,
            'fee_status'      => $feeStatus,
        ], 'Registration saved successfully!', 201);
    } else {
        err('Failed to save registration. Please try again.', 500);
    }
}

// ── POST /api/viksit-bharat/create-order — Create Razorpay order ──
if ($path === '/create-order' && $method === 'POST') {

    require_once __DIR__ . '/../razorpay_helper.php';

    $razorpay = new RazorpayHelper();

    if (!$razorpay->isConfigured()) {
        err('Payment gateway is not configured.', 500);
    }

    $amount = VB_REGISTRATION_FEE;

    $order = $razorpay->createOrder(
        $amount,
        'INR',
        [
            'source' => 'viksit_bharat_2047'
        ]
    );

    if (!$order) {
        err('Unable to create payment order.', 500);
    }

    ok([
        'order_id' => $order['id'],
        'amount'   => $order['amount'],
        'currency' => $order['currency'],
        'key_id'   => RAZORPAY_KEY_ID
    ]);
}

// ── POST /api/viksit-bharat/verify-payment — Verify Razorpay signature ──
if ($path === '/verify-payment' && $method === 'POST') {

    $data = get_request_data();

    require_once __DIR__ . '/../razorpay_helper.php';

    $razorpay = new RazorpayHelper();

    $verified = $razorpay->verifyPayment(
        $data['razorpay_order_id'] ?? '',
        $data['razorpay_payment_id'] ?? '',
        $data['razorpay_signature'] ?? ''
    );

    if (!$verified) {
        err('Payment verification failed.', 400);
    }

    ok([
        'verified'   => true,
        'payment_id' => $data['razorpay_payment_id']
    ]);
}

// ── Fallback ─────────────────────────────────────────────────
err('Endpoint not found', 404);
