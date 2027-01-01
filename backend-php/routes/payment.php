<?php
// =============================================================
//  routes/payment.php — Razorpay Payment API
//  API prefix: /api/payment
// =============================================================

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

// ── Create Razorpay Order ───────────────────────────────────
if ($path === '/create-order' && $method === 'POST') {
    if (get_org_setting('razorpay_enabled', '1') === '0') {
        err('Online Razorpay payment is currently disabled by administrator.', 400);
    }

    $data = get_request_data();
    $type = $data['type'] ?? ''; // 'primary', 'student', 'affiliation', 'internship', 'icell', 'complaint', 'event'

    $feeKeyMap = [
        'primary'     => ['key' => 'fee_primary_membership', 'default' => defined('PRIMARY_MEMBERSHIP_FEE') ? PRIMARY_MEMBERSHIP_FEE : 20],
        'student'     => ['key' => 'fee_student_membership', 'default' => defined('STUDENT_MEMBERSHIP_FEE') ? STUDENT_MEMBERSHIP_FEE : 10],
        'affiliation' => ['key' => 'fee_affiliation',        'default' => 0],
        'internship'  => ['key' => 'fee_internship',         'default' => 0],
        'icell'       => ['key' => 'fee_icell',              'default' => 0],
        'complaint'   => ['key' => 'fee_complaint',          'default' => 0],
    ];

    $notes = ['membership_type' => $type, 'source' => 'aisu_membership_form'];
    if ($type === 'event') {
        $claims = require_auth();
        $compId = trim($data['comp_id'] ?? '');
        if (!$compId) err('Missing competition ID');
        $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
        if (!$comp) err('Competition not found', 404);
        $event = DB::findOne('events', 'event_id', $comp['event_id']);
        $isFree = intval($comp['is_free'] ?? 1);
        $amount = floatval($comp['fee_amount'] ?? 0);
        // A paid event has one event fee that overrides the individual competition fee.
        if ($event && intval($event['is_free'] ?? 1) === 0 && floatval($event['fee_amount'] ?? 0) > 0) {
            $isFree = 0;
            $amount = floatval($event['fee_amount']);
        }
        if (!$isFree && ($claims['role'] ?? '') === 'student') {
            $sr = DB::findOne('student_members', 'user_id', $claims['sub']);
            if ($sr && ($sr['status'] ?? '') === 'approved' && (empty($sr['expiry_date']) || strtotime($sr['expiry_date']) > time())) {
                $amount = 0;
            }
        }
        $notes = ['comp_id' => $comp['comp_id'], 'event_id' => $comp['event_id'], 'user_id' => $claims['sub'], 'source' => 'aisu_event_registration'];
    } elseif (!isset($feeKeyMap[$type])) {
        err('Invalid form type. Must be one of: ' . implode(', ', array_merge(array_keys($feeKeyMap), ['event'])));
    } else {
        $amount = floatval(get_org_setting($feeKeyMap[$type]['key'], $feeKeyMap[$type]['default']));
    }

    if ($amount <= 0) {
        err('No payment required for this form (fee is ₹0).', 400);
    }

    require_once __DIR__ . '/../razorpay_helper.php';
    $razorpay = new RazorpayHelper();

    if (!$razorpay->isConfigured()) {
        err('Payment gateway is not configured. Please contact admin.', 500);
    }

    $order = $razorpay->createOrder($amount, 'INR', $notes);

    if (!$order || !isset($order['id'])) {
        err('Failed to create payment order. Please try again.', 500);
    }

    ok([
        'order_id' => $order['id'],
        'amount'   => $order['amount'],    // in paise
        'currency' => $order['currency'],
        'key_id'   => $razorpay->getKeyId(),
    ]);
}

// ── Verify Payment (server-side) ─────────────────────────────
if ($path === '/verify' && $method === 'POST') {
    $data = get_request_data();
    $orderId   = $data['razorpay_order_id'] ?? '';
    $paymentId = $data['razorpay_payment_id'] ?? '';
    $signature = $data['razorpay_signature'] ?? '';

    if (!$orderId || !$paymentId || !$signature) {
        err('Missing payment verification parameters');
    }

    require_once __DIR__ . '/../razorpay_helper.php';
    $razorpay = new RazorpayHelper();

    if ($razorpay->verifyPayment($orderId, $paymentId, $signature)) {
        // Fetch payment details to confirm amount
        $payment = $razorpay->fetchPayment($paymentId);
        ok([
            'verified'   => true,
            'payment_id' => $paymentId,
            'order_id'   => $orderId,
            'amount'     => $payment['amount'] ?? null,
            'method'     => $payment['method'] ?? null,
        ], 'Payment verified successfully');
    } else {
        err('Payment verification failed. Invalid signature.', 400);
    }
}

// ── Razorpay Webhook (auto-verify captured payments) ─────────
if ($path === '/webhook' && $method === 'POST') {
    require_once __DIR__ . '/../razorpay_helper.php';
    $razorpay = new RazorpayHelper();
    $rawBody = file_get_contents('php://input');
    $sig = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';
    $secret = defined('RAZORPAY_WEBHOOK_SECRET') ? RAZORPAY_WEBHOOK_SECRET : $razorpay->getKeySecret();
    if ($secret === '' || $sig === '' || !hash_equals(hash_hmac('sha256', $rawBody, $secret), $sig)) {
        err('Invalid webhook signature', 400);
    }
    $ev = json_decode($rawBody, true) ?: [];
    $eventType = $ev['event'] ?? '';
    if (in_array($eventType, ['payment.captured', 'order.paid'], true)) {
        $payEntity = $ev['payload']['payment']['entity'] ?? [];
        $payId = $payEntity['id'] ?? '';
        $orderId = $payEntity['order_id'] ?? '';
        if ($payId !== '' || $orderId !== '') {
            $now = gmdate('Y-m-d\TH:i:s\Z');
            if ($orderId !== '') {
                DB::execute("UPDATE event_registrations SET payment_status='verified', reg_status='confirmed', razorpay_payment_id=COALESCE(NULLIF(razorpay_payment_id,''), ?), payment_verified_by='razorpay_webhook', payment_verified_at=COALESCE(payment_verified_at, ?), confirmed_at=COALESCE(confirmed_at, ?) WHERE razorpay_order_id = ?", [$payId, $now, $now, $orderId]);
            }
            if ($payId !== '') {
                DB::execute("UPDATE event_registrations SET payment_status='verified', reg_status='confirmed', payment_verified_by='razorpay_webhook', payment_verified_at=COALESCE(payment_verified_at, ?), confirmed_at=COALESCE(confirmed_at, ?) WHERE razorpay_payment_id = ?", [$now, $now, $payId]);
            }
        }
    }
    ok(['received' => true], 'Webhook processed');
}

err('Endpoint not found', 404);
