<?php
// =============================================================
//  routes/icell.php — Innovation Cell (PHP port)
//  Frontend: innovations.html
//  Admin panel: Innovation Cell tab
//  API prefix: /api/icell
// =============================================================

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

$REQUIRED = ['title','problem_statement','proposed_solution',
             'implementation_plan','expected_impact'];

$VALID_STATUSES = ['submitted','under_review','modification_requested','approved','rejected'];

function ensure_icell_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $cols = [
        'team_size'            => "INT DEFAULT 1",
        'team_details'         => "TEXT DEFAULT NULL",
        'has_prototype'        => "VARCHAR(32) DEFAULT ''",
        'prototype_details'    => "TEXT DEFAULT NULL",
        'mentor_name'          => "VARCHAR(255) DEFAULT ''",
        'mentor_designation'   => "VARCHAR(255) DEFAULT ''",
        'mentor_organization'  => "VARCHAR(255) DEFAULT ''",
        'mentor_email'         => "VARCHAR(255) DEFAULT ''",
        'mentor_contact'       => "VARCHAR(32) DEFAULT ''",
        'course_department'    => "VARCHAR(255) DEFAULT ''",
        'year_of_study'        => "VARCHAR(64) DEFAULT ''",
        'other_info'           => "TEXT DEFAULT NULL",
        'reference_link'       => "VARCHAR(500) DEFAULT ''",
        'approved_amount'      => "DECIMAL(12,2) DEFAULT NULL",
        'approved_amount_at'   => "DATETIME DEFAULT NULL",
        'approved_amount_by'   => "VARCHAR(255) DEFAULT ''",
    ];
    foreach ($cols as $col => $def) {
        try { DB::execute("ALTER TABLE innovations ADD COLUMN IF NOT EXISTS `$col` $def"); } catch (Throwable $e) {}
    }
}
ensure_icell_schema();

function ensure_icell_receipts_table(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        DB::execute("CREATE TABLE IF NOT EXISTS icell_receipts (
            _id              VARCHAR(64)  PRIMARY KEY,
            innovation_id    VARCHAR(64)  NOT NULL,
            proposal_id      VARCHAR(64)  DEFAULT '',
            amount           DECIMAL(12,2) NOT NULL DEFAULT 0,
            payment_date     DATE         DEFAULT NULL,
            payment_mode     VARCHAR(64)  DEFAULT '',
            reference_no     VARCHAR(128) DEFAULT '',
            remarks          TEXT         DEFAULT NULL,
            receipt_file     VARCHAR(255) DEFAULT '',
            recorded_by      VARCHAR(64)  DEFAULT '',
            recorded_by_name VARCHAR(255) DEFAULT '',
            created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_icell_rcp_innovation (innovation_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {}
}
ensure_icell_receipts_table();

// â”€â”€ SUBMIT (Logged-in user) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
if ($path === '/submit' && $method === 'POST') {
    $claims = require_auth();
    $data = $_POST;
    $uid  = $claims['sub'];
    $user = DB::findOne('users', '_id', $uid);

    $missing = validate_required($data, $REQUIRED);
    if ($missing) err('Missing: ' . implode(', ', $missing));

    $docFile = save_upload($_FILES['supporting_doc'] ?? null, 'innovations');
    $proposalId = DB::genInnovationId();

    $doc = DB::insert('innovations', [
        'proposal_id'          => $proposalId,
        'ref_number'           => $proposalId,
        'user_id'              => $uid,
        'applicant_name'       => $user ? ($user['name'] ?? '') : ($data['applicant_name'] ?? $data['name'] ?? ''),
        'applicant_email'      => $user ? ($user['email'] ?? '') : ($data['applicant_email'] ?? $data['email'] ?? ''),
        'title'                => $data['title'],
        'category'             => $data['category'] ?? '',
        'problem_statement'    => $data['problem_statement'],
        'proposed_solution'    => $data['proposed_solution'],
        'implementation_plan'  => $data['implementation_plan'],
        'expected_impact'      => $data['expected_impact'],
        'required_funds'       => $data['required_funds'] ?? '',
        'institution'          => $data['institution'] ?? '',
        'state'                => $data['state'] ?? '',
        'participant_mobile'   => $data['participant_mobile'] ?? ($data['mobile'] ?? ''),
        'team_size'            => max(1, intval($data['team_size'] ?? 1)),
        'team_details'         => trim((string)($data['team_details'] ?? '')),
        'has_prototype'        => trim((string)($data['has_prototype'] ?? '')),
        'prototype_details'    => trim((string)($data['prototype_details'] ?? '')),
        'mentor_name'          => trim((string)($data['mentor_name'] ?? '')),
        'mentor_designation'   => trim((string)($data['mentor_designation'] ?? '')),
        'mentor_organization'  => trim((string)($data['mentor_organization'] ?? '')),
        'mentor_email'         => trim((string)($data['mentor_email'] ?? '')),
        'mentor_contact'       => trim((string)($data['mentor_contact'] ?? '')),
        'course_department'    => trim((string)($data['course_department'] ?? '')),
        'year_of_study'        => trim((string)($data['year_of_study'] ?? '')),
        'other_info'           => trim((string)($data['other_info'] ?? '')),
        'reference_link'       => trim((string)($data['reference_link'] ?? '')),
        'supporting_doc'       => $docFile,
        'status'               => 'submitted',
        'status_history'       => [[
            'status' => 'submitted',
            'note'   => 'Proposal submitted',
            'by'     => $user ? ($user['name'] ?? '') : ($data['applicant_name'] ?? $data['name'] ?? ''),
            'at'     => gmdate('Y-m-d\TH:i:s\Z'),
        ]],
        'icell_notes'          => '',
        'investor_status'      => '',
        'fund_disbursed'       => 0,
    ]);
    ok(['proposal_id' => $proposalId], "Innovation proposal submitted! Reference: $proposalId", 201);
}

// ── LIST (ICell/Admin, jurisdiction-scoped) ──────────────────
if ($path === '/' && $method === 'GET') {
    $claims = require_role('super_admin','org_member');
    $proposals = array_values(array_filter(DB::findAll('innovations'), fn($p) => can_view_jurisdiction_record($claims, $p)));
    $status = $_GET['status'] ?? null;
    if ($status) $proposals = array_values(array_filter($proposals, fn($p) => ($p['status'] ?? '') === $status));
    // Attach total paid (sum of receipts) to each proposal.
    $paidMap = [];
    try {
        foreach (DB::query("SELECT innovation_id, COALESCE(SUM(amount),0) AS paid, COUNT(*) AS c FROM icell_receipts GROUP BY innovation_id") as $row) {
            $paidMap[$row['innovation_id']] = ['paid' => floatval($row['paid']), 'count' => intval($row['c'])];
        }
    } catch (Throwable $e) {}
    foreach ($proposals as &$p) {
        $pm = $paidMap[$p['_id'] ?? ''] ?? ['paid' => 0, 'count' => 0];
        $p['paid_total'] = $pm['paid'];
        $p['receipts_count'] = $pm['count'];
    }
    unset($p);
    ok($proposals);
}

// â”€â”€ GET MINE â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
if ($path === '/my-proposals' && $method === 'GET') {
    $claims = require_auth();
    $uid  = $claims['sub'];
    $mine = array_values(array_filter(DB::findAll('innovations'), fn($p) => ($p['user_id'] ?? '') === $uid));
    ok($mine);
}

// â”€â”€ GET ONE â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
if (preg_match('#^/([^/]+)$#', $path, $matches) && $method === 'GET') {
    $claims = require_auth();
    $_id = $matches[1];
    $p = DB::findOne('innovations', '_id', $_id) ?: DB::findOne('innovations', 'proposal_id', $_id);
    if (!$p) err('Not found', 404);
    if (($p['user_id'] ?? '') !== $claims['sub'] &&
        !in_array($claims['role'] ?? '', ['super_admin','org_member'])) {
        err('Access denied', 403);
    }
    ok($p);
}

// â”€â”€ UPDATE STATUS â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
if (preg_match('#^/([^/]+)/status$#', $path, $matches) && $method === 'POST') {
    $claims = require_role('super_admin','org_member');
    $_id = $matches[1];
    $data = get_request_data();
    $newStatus = $data['status'] ?? '';
    if (!in_array($newStatus, $VALID_STATUSES)) err('Status must be one of: ' . implode(', ', $VALID_STATUSES));

    $p = DB::findOne('innovations', '_id', $_id);
    if (!$p) err('Not found', 404);

    $upd = [
        'status'      => $newStatus,
        'icell_notes' => $data['notes'] ?? ($p['icell_notes'] ?? ''),
    ];
    $history = is_array($p['status_history'] ?? null) ? $p['status_history'] : (json_decode((string)($p['status_history'] ?? '[]'), true) ?: []);
    $history[] = [
        'status' => $newStatus,
        'note'   => trim((string)($data['notes'] ?? '')),
        'by'     => (string)($claims['name'] ?? $claims['sub'] ?? 'ICell Team'),
        'at'     => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    $upd['status_history'] = $history;
    // When a proposal with a requested amount is approved, record the finalized (approved) amount.
    $reqFundsTxt = preg_replace('/[^0-9.]/', '', (string)($p['required_funds'] ?? ''));
    $reqFundsAmt = $reqFundsTxt !== '' ? floatval($reqFundsTxt) : 0;
    $hasApprovedAmt = array_key_exists('approved_amount', $data) && $data['approved_amount'] !== '' && $data['approved_amount'] !== null;
    if ($newStatus === 'approved') {
        if ($hasApprovedAmt) {
            $approvedAmt = round(floatval($data['approved_amount']), 2);
            if ($approvedAmt <= 0) err('Enter a valid finalized amount greater than 0.', 422);
            $upd['approved_amount']    = $approvedAmt;
            $upd['approved_amount_at'] = gmdate('Y-m-d H:i:s');
            $upd['approved_amount_by'] = (string)($claims['name'] ?? 'Super Admin');
            $upd['fund_amount']        = $approvedAmt;
        } elseif ($reqFundsAmt > 0 && ($p['approved_amount'] ?? '') === '') {
            err('This proposal requested funds (' . $p['required_funds'] . '). Enter the finalized amount to sanction before approving.', 422);
        }
    }
    DB::updateOne('innovations', $_id, $upd);
    try {
        require_once __DIR__ . '/../email_service.php';
        send_icell_status_update($p, $newStatus, $data['notes'] ?? '');
        notify_user_status_update(
            (string)($p['applicant_email'] ?? $p['email'] ?? ''),
            (string)($p['user_id'] ?? ''),
            'icell_update',
            'ICell Proposal Update: ' . ($p['proposal_id'] ?? ''),
            'Your Innovation Cell proposal "' . ($p['title'] ?? '') . '" status is now "' . $newStatus . '". ' . ($data['notes'] ?? ''),
            'my-account'
        );
    } catch (Throwable $e) {}
    ok(null, "Proposal status updated to $newStatus");
}

// â”€â”€ FUND UPDATE â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
if (preg_match('#^/([^/]+)/fund-update$#', $path, $matches) && $method === 'POST') {
    require_role('super_admin','org_member');
    $_id = $matches[1];
    $data = get_request_data();
    $p = DB::findOne('innovations', '_id', $_id);
    if (!$p) err('Not found', 404);
    if (($p['status'] ?? '') !== 'approved') err('Payment/funding is only allowed for approved proposals', 403);

    DB::updateOne('innovations', $_id, [
        'investor_status'    => $data['investor_status'] ?? '',
        'fund_disbursed'     => !empty($data['fund_disbursed']) && !in_array($data['fund_disbursed'], ['0', 'false', 'no'], true) ? 1 : 0,
        'fund_amount'        => $data['fund_amount'] ?? '',
        'fund_account'       => $data['fund_account'] ?? '',
        'fund_transfer_date' => $data['fund_transfer_date'] ?? '',
    ]);
    ok(null, 'Funding details updated');
}

// ── PAID RECEIPTS FOR A PROPOSAL (funds credited manually) ─────
if (preg_match('#^/([^/]+)/receipts$#', $path, $matches) && $method === 'GET') {
    require_role('super_admin','org_member');
    $_id = $matches[1];
    $p = DB::findOne('innovations', '_id', $_id) ?: DB::findOne('innovations', 'proposal_id', $_id);
    if (!$p) err('Not found', 404);
    $rows = DB::query("SELECT * FROM icell_receipts WHERE innovation_id = ? ORDER BY COALESCE(payment_date, DATE(created_at)) DESC, created_at DESC", [$p['_id']]);
    $total = 0.0;
    foreach ($rows as $r) $total += floatval($r['amount'] ?? 0);
    ok([
        'proposal_id'     => $p['proposal_id'] ?? '',
        'required_funds'  => $p['required_funds'] ?? '',
        'approved_amount' => $p['approved_amount'] ?? null,
        'paid_total'      => $total,
        'receipts'        => $rows,
    ]);
}

if (preg_match('#^/([^/]+)/receipts$#', $path, $matches) && $method === 'POST') {
    $claims = require_role('super_admin');
    $_id = $matches[1];
    $p = DB::findOne('innovations', '_id', $_id) ?: DB::findOne('innovations', 'proposal_id', $_id);
    if (!$p) err('Not found', 404);
    $data = get_request_data();
    $amountRaw = trim((string)($data['amount'] ?? ''));
    $amount = round(floatval(preg_replace('/[^0-9.]/', '', $amountRaw)), 2);
    if ($amount <= 0) err('Enter a valid paid amount greater than 0.', 422);
    $paymentDate = trim((string)($data['payment_date'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate)) $paymentDate = gmdate('Y-m-d');
    $mode = trim((string)($data['payment_mode'] ?? ''));
    $refNo = trim((string)($data['reference_no'] ?? ''));
    $remarks = trim((string)($data['remarks'] ?? ''));
    $receiptFile = save_upload($_FILES['receipt_file'] ?? null, 'icell_receipts');
    $doc = DB::insert('icell_receipts', [
        '_id'              => DB::makeId(),
        'innovation_id'    => (string)$p['_id'],
        'proposal_id'      => (string)($p['proposal_id'] ?? ''),
        'amount'           => $amount,
        'payment_date'     => $paymentDate,
        'payment_mode'     => $mode,
        'reference_no'     => $refNo,
        'remarks'          => $remarks,
        'receipt_file'     => $receiptFile ?: '',
        'recorded_by'      => (string)($claims['sub'] ?? ''),
        'recorded_by_name' => (string)($claims['name'] ?? ''),
    ]);
    audit_log('icell_receipt_added', 'icell_receipts', (string)$p['_id'], "Paid receipt ₹$amount (Ref: $refNo)", $claims);
    ok($doc, 'Paid receipt recorded.');
}

if (preg_match('#^/([^/]+)/receipts/([^/]+)$#', $path, $matches) && $method === 'DELETE') {
    $claims = require_role('super_admin');
    $rcp = DB::findById('icell_receipts', $matches[2]);
    if (!$rcp || (string)($rcp['innovation_id'] ?? '') !== (string)$matches[1]) err('Receipt not found', 404);
    if (!empty($rcp['receipt_file'])) {
        $fp = UPLOAD_DIR . '/icell_receipts/' . basename((string)$rcp['receipt_file']);
        if (is_file($fp)) @unlink($fp);
    }
    DB::deleteOne('icell_receipts', $rcp['_id']);
    audit_log('icell_receipt_deleted', 'icell_receipts', $rcp['_id'], 'Receipt deleted', $claims);
    ok(null, 'Receipt deleted.');
}

// ── UPDATE (superadmin) ─────────────────────────────────────────
if (preg_match('#^/([^/]+)$#', $path, $matches) && $method === 'PUT') {
    $claims = require_role('super_admin');
    $data = get_request_data();
    $existing = DB::findById('innovations', $matches[1]);
    $allowed = ['title','category','institution','state','participant_mobile','problem_statement','proposed_solution','implementation_plan','expected_impact','required_funds','team_size','team_details','has_prototype','prototype_details','mentor_name','mentor_designation','mentor_organization','mentor_email','mentor_contact','course_department','year_of_study','other_info','reference_link','status','icell_notes'];
    $upd = [];
    foreach ($allowed as $f) { if (array_key_exists($f, $data)) $upd[$f] = $data[$f]; }
    if ($existing && isset($upd['status']) && (string)$upd['status'] !== (string)($existing['status'] ?? '')) {
        $history = is_array($existing['status_history'] ?? null) ? $existing['status_history'] : (json_decode((string)($existing['status_history'] ?? '[]'), true) ?: []);
        $history[] = [
            'status' => (string)$upd['status'],
            'note'   => trim((string)($upd['icell_notes'] ?? ($existing['icell_notes'] ?? ''))),
            'by'     => (string)($claims['name'] ?? $claims['sub'] ?? 'ICell Team'),
            'at'     => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        $upd['status_history'] = $history;
    }
    if ($upd) DB::updateOne('innovations', $matches[1], $upd);
    ok(null, 'Proposal updated');
}

// ── DELETE (superadmin) ─────────────────────────────────────────
if (preg_match('#^/([^/]+)$#', $path, $matches) && $method === 'DELETE') {
    require_role('super_admin');
    DB::deleteOne('innovations', $matches[1]);
    ok(null, 'Proposal deleted');
}

err('Endpoint not found', 404);
