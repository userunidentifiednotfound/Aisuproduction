<?php
// =============================================================
//  routes/finance.php — Finance Ledger (integrated from devaisu-main)
//  API prefix: /api/finance
//  Super Admin only (finance.view / finance.manage).
//  Shows manual income/expense entries plus verified membership
//  and event payments. Manual entries support create/edit/delete.
// =============================================================

$path   = $GLOBALS['SUB_PATH'] ?? '/';
$method = $GLOBALS['METHOD'] ?? 'GET';
if ($path === '') $path = '/';

function finance_claims_name(array $claims): string {
    $name = trim((string)($claims['name'] ?? ''));
    if ($name !== '') return $name;
    $user = DB::findById('users', (string)($claims['sub'] ?? ''));
    return trim((string)($user['name'] ?? $user['email'] ?? 'Super Admin'));
}

function finance_valid_date(string $date): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return false;
    [$y, $m, $d] = array_map('intval', explode('-', $date));
    if ($y < 2000 || $y > 2100) return false;
    return checkdate($m, $d, $y);
}

function finance_parse_entry(array $data, ?array $existing = null): array {
    $base = $existing ?: [
        'entry_type' => 'expense',
        'category'   => '',
        'title'      => '',
        'amount'     => '',
        'entry_date' => date('Y-m-d'),
        'reference'  => '',
        'notes'      => '',
    ];
    $entryType = strtolower(trim((string)($data['entry_type'] ?? $base['entry_type'])));
    if (!in_array($entryType, ['income', 'expense'], true)) {
        err('Entry type must be income or expense.');
    }
    $category = trim((string)($data['category'] ?? $base['category']));
    if ($category === '' || mb_strlen($category) > 80) {
        err('Category is required and must be 80 characters or fewer.');
    }
    $title = trim((string)($data['title'] ?? $base['title']));
    if (mb_strlen($title) < 2 || mb_strlen($title) > 190) {
        err('Title is required and must be between 2 and 190 characters.');
    }
    $rawAmount = $data['amount'] ?? $base['amount'];
    if (!is_numeric($rawAmount)) err('Amount must be a valid number.');
    $amount = round((float)$rawAmount, 2);
    if ($amount <= 0) err('Amount must be greater than zero.');
    if ($amount > 1000000000) err('Amount is too large.');
    $entryDate = trim((string)($data['entry_date'] ?? $base['entry_date']));
    if (!finance_valid_date($entryDate)) err('Entry date must be a valid date (YYYY-MM-DD).');
    $reference = trim((string)($data['reference'] ?? $base['reference'] ?? ''));
    if (mb_strlen($reference) > 120) err('Reference must be 120 characters or fewer.');
    $notes = trim((string)($data['notes'] ?? $base['notes'] ?? ''));
    if (mb_strlen($notes) > 2000) err('Notes must be 2000 characters or fewer.');
    return [
        'entry_type' => $entryType,
        'category'   => $category,
        'title'      => $title,
        'amount'     => $amount,
        'entry_date' => $entryDate,
        'reference'  => $reference,
        'notes'      => $notes,
    ];
}

// ── OVERVIEW ─────────────────────────────────────────────────
if (($path === '/' || $path === '/overview') && $method === 'GET') {
    require_permission('finance.view');
    $currentYear = (int)date('Y');
    $year = (int)($_GET['year'] ?? $currentYear);
    if ($year < 2000 || $year > 2100) $year = $currentYear;

    $from = ($year - 5) . '-01-01';
    $to   = ($year + 2) . '-01-01';

    $entries = DB::query(
        'SELECT * FROM finance_entries WHERE entry_date >= ? AND entry_date < ? ORDER BY entry_date DESC, created_at DESC',
        [$from, $to]
    );

    $primaryPays = DB::query(
        "SELECT amount, COALESCE(payment_verified_at, app_approved_at, created_at) AS paid_on
         FROM primary_members
         WHERE payment_status = 'verified' AND amount > 0
           AND COALESCE(payment_verified_at, app_approved_at, created_at) >= ?
           AND COALESCE(payment_verified_at, app_approved_at, created_at) < ?",
        [$from, $to]
    );
    $studentPays = DB::query(
        "SELECT amount, COALESCE(payment_verified_at, approved_at, created_at) AS paid_on
         FROM student_members
         WHERE payment_status = 'verified' AND amount > 0
           AND COALESCE(payment_verified_at, approved_at, created_at) >= ?
           AND COALESCE(payment_verified_at, approved_at, created_at) < ?",
        [$from, $to]
    );
    $eventPays = DB::query(
        "SELECT amount, COALESCE(payment_verified_at, confirmed_at, created_at) AS paid_on
         FROM event_registrations
         WHERE payment_status = 'verified' AND payment_method IN ('razorpay', 'phonepe_qr') AND amount > 0
           AND COALESCE(payment_verified_at, confirmed_at, created_at) >= ?
           AND COALESCE(payment_verified_at, confirmed_at, created_at) < ?",
        [$from, $to]
    );

    $emptyBucket = fn() => ['event' => 0.0, 'membership' => 0.0, 'income' => 0.0, 'expense' => 0.0];
    $monthly = [];
    for ($m = 1; $m <= 12; $m++) $monthly[$m] = $emptyBucket();
    $yearly = [];
    $membershipCount = 0;
    $eventCount = 0;

    foreach ($entries as $e) {
        $y = (int)substr((string)$e['entry_date'], 0, 4);
        $m = (int)substr((string)$e['entry_date'], 5, 2);
        if (!isset($yearly[$y])) $yearly[$y] = $emptyBucket();
        $type = ($e['entry_type'] ?? '') === 'income' ? 'income' : 'expense';
        $amt = (float)($e['amount'] ?? 0);
        $yearly[$y][$type] += $amt;
        if ($y === $year && isset($monthly[$m])) $monthly[$m][$type] += $amt;
    }
    foreach (array_merge($primaryPays, $studentPays) as $p) {
        $paidOn = (string)($p['paid_on'] ?? '');
        $y = (int)substr($paidOn, 0, 4);
        $m = (int)substr($paidOn, 5, 2);
        if ($y < 2000) continue;
        if (!isset($yearly[$y])) $yearly[$y] = $emptyBucket();
        $amt = (float)($p['amount'] ?? 0);
        $yearly[$y]['membership'] += $amt;
        if ($y === $year && isset($monthly[$m])) $monthly[$m]['membership'] += $amt;
        $membershipCount++;
    }
    foreach ($eventPays as $p) {
        $paidOn = (string)($p['paid_on'] ?? '');
        $y = (int)substr($paidOn, 0, 4);
        $m = (int)substr($paidOn, 5, 2);
        if ($y < 2000) continue;
        if (!isset($yearly[$y])) $yearly[$y] = $emptyBucket();
        $amt = (float)($p['amount'] ?? 0);
        $yearly[$y]['event'] += $amt;
        if ($y === $year && isset($monthly[$m])) $monthly[$m]['event'] += $amt;
        $eventCount++;
    }

    $rows = [];
    $totals = ['event' => 0.0, 'membership' => 0.0, 'income' => 0.0, 'expense' => 0.0, 'total_income' => 0.0, 'net' => 0.0];
    for ($m = 1; $m <= 12; $m++) {
        $v = $monthly[$m];
        $totalIncome = $v['event'] + $v['membership'] + $v['income'];
        $rows[] = [
            'month'        => $m,
            'event'        => round($v['event'], 2),
            'membership'   => round($v['membership'], 2),
            'income'       => round($v['income'], 2),
            'total_income' => round($totalIncome, 2),
            'expense'      => round($v['expense'], 2),
            'net'          => round($totalIncome - $v['expense'], 2),
        ];
        $totals['event'] += $v['event'];
        $totals['membership'] += $v['membership'];
        $totals['income'] += $v['income'];
        $totals['expense'] += $v['expense'];
    }
    $totals['total_income'] = $totals['event'] + $totals['membership'] + $totals['income'];
    $totals['net'] = $totals['total_income'] - $totals['expense'];
    foreach (['event', 'membership', 'income', 'expense', 'total_income', 'net'] as $k) $totals[$k] = round($totals[$k], 2);

    $years = [];
    for ($i = 0; $i < 5; $i++) $years[] = $currentYear - $i;
    foreach (array_keys($yearly) as $knownYear) $years[] = (int)$knownYear;
    $years[] = $year;
    $years = array_values(array_unique($years));
    rsort($years);
    $years = array_slice($years, 0, 7);

    $yearlyRows = [];
    foreach ($years as $y) {
        $v = $yearly[$y] ?? $emptyBucket();
        $totalIncome = $v['event'] + $v['membership'] + $v['income'];
        $yearlyRows[] = [
            'year'         => $y,
            'event'        => round($v['event'], 2),
            'membership'   => round($v['membership'], 2),
            'income'       => round($v['income'], 2),
            'total_income' => round($totalIncome, 2),
            'expense'      => round($v['expense'], 2),
            'net'          => round($totalIncome - $v['expense'], 2),
        ];
    }

    $recent = array_slice($entries, 0, 8);
    ok([
        'year'             => $year,
        'years'            => $years,
        'rows'             => $rows,
        'yearly'           => $yearlyRows,
        'totals'           => $totals,
        'recent'           => $recent,
        'payment_counts'   => ['membership' => $membershipCount, 'events' => $eventCount],
        'generated_at'     => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
}

// ── LIST MANUAL ENTRIES ──────────────────────────────────────
if ($path === '/entries' && $method === 'GET') {
    require_permission('finance.view');
    $where = [];
    $params = [];
    $type = strtolower(trim((string)($_GET['type'] ?? '')));
    if (in_array($type, ['income', 'expense'], true)) {
        $where[] = 'entry_type = ?';
        $params[] = $type;
    }
    $year = (int)($_GET['year'] ?? 0);
    if ($year >= 2000 && $year <= 2100) {
        $where[] = 'YEAR(entry_date) = ?';
        $params[] = $year;
    }
    $month = (int)($_GET['month'] ?? 0);
    if ($month >= 1 && $month <= 12) {
        $where[] = 'MONTH(entry_date) = ?';
        $params[] = $month;
    }
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $where[] = '(title LIKE ? OR category LIKE ? OR reference LIKE ? OR notes LIKE ?)';
        array_push($params, $like, $like, $like, $like);
    }
    $sql = 'SELECT * FROM finance_entries';
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    $sql .= ' ORDER BY entry_date DESC, created_at DESC LIMIT 500';
    $rows = DB::query($sql, $params);
    ok($rows, count($rows) . ' entries');
}

// ── CREATE ENTRY ─────────────────────────────────────────────
if ($path === '/entries' && $method === 'POST') {
    $claims = require_permission('finance.manage');
    $data = get_request_data();
    $entry = finance_parse_entry($data);
    $id = DB::makeId();
    $now = gmdate('Y-m-d H:i:s');
    DB::execute(
        'INSERT INTO finance_entries (_id, entry_type, category, title, amount, entry_date, reference, notes, created_by, created_by_name, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $id, $entry['entry_type'], $entry['category'], $entry['title'], $entry['amount'],
            $entry['entry_date'], $entry['reference'], $entry['notes'],
            (string)($claims['sub'] ?? ''), finance_claims_name($claims), $now,
        ]
    );
    audit_log('finance_entry_create', 'finance_entries', $id,
        $entry['entry_type'] . ': ' . $entry['title'] . ' — ' . number_format($entry['amount'], 2, '.', ''), $claims);
    ok(DB::findById('finance_entries', $id), 'Entry added.', 201);
}

// ── UPDATE / DELETE ENTRY ────────────────────────────────────
if (preg_match('#^/entries/([A-Za-z0-9\-]+)$#', $path, $m)) {
    $entryId = $m[1];
    if ($method === 'PUT' || $method === 'PATCH') {
        $claims = require_permission('finance.manage');
        $existing = DB::findById('finance_entries', $entryId);
        if (!$existing) err('Finance entry not found.', 404);
        $data = get_request_data();
        $entry = finance_parse_entry($data, $existing);
        DB::execute(
            'UPDATE finance_entries SET entry_type = ?, category = ?, title = ?, amount = ?, entry_date = ?, reference = ?, notes = ?, updated_at = ? WHERE _id = ?',
            [
                $entry['entry_type'], $entry['category'], $entry['title'], $entry['amount'],
                $entry['entry_date'], $entry['reference'], $entry['notes'], gmdate('Y-m-d H:i:s'), $entryId,
            ]
        );
        audit_log('finance_entry_update', 'finance_entries', $entryId,
            $entry['entry_type'] . ': ' . $entry['title'] . ' — ' . number_format($entry['amount'], 2, '.', ''), $claims);
        ok(DB::findById('finance_entries', $entryId), 'Entry updated.');
    }
    if ($method === 'DELETE') {
        $claims = require_permission('finance.manage');
        $existing = DB::findById('finance_entries', $entryId);
        if (!$existing) err('Finance entry not found.', 404);
        DB::execute('DELETE FROM finance_entries WHERE _id = ?', [$entryId]);
        audit_log('finance_entry_delete', 'finance_entries', $entryId,
            ($existing['entry_type'] ?? '') . ': ' . ($existing['title'] ?? '') . ' — ' . number_format((float)($existing['amount'] ?? 0), 2, '.', ''), $claims);
        ok(null, 'Entry deleted.');
    }
}

err('Endpoint not found', 404);
