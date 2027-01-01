<?php
// =============================================================
//  routes/reports.php — Reports & CSV Exports (from devaisu-main)
//  API prefix: /api/reports
//  Super Admin only (reports.view / reports.export).
// =============================================================

$path   = $GLOBALS['SUB_PATH'] ?? '/';
$method = $GLOBALS['METHOD'] ?? 'GET';
if ($path === '') $path = '/';

function reports_year_param(): int {
    $year = (int)($_GET['year'] ?? date('Y'));
    if ($year < 2000 || $year > 2100) $year = (int)date('Y');
    return $year;
}

function reports_csv_download(string $prefix, array $headers, array $rows): void {
    $filename = preg_replace('/[^a-z0-9\-_]/i', '', $prefix) . '-' . date('Ymd-His') . '.csv';
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'w');
    if (!$out) exit;
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers, ',', '"', '');
    foreach ($rows as $row) {
        $line = [];
        foreach ($row as $v) {
            if (is_scalar($v) || $v === null) $line[] = (string)($v ?? '');
            else $line[] = json_encode($v, JSON_UNESCAPED_UNICODE);
        }
        fputcsv($out, $line, ',', '"', '');
    }
    fclose($out);
    exit;
}

// ── SUMMARY ──────────────────────────────────────────────────
if ($path === '/summary' && $method === 'GET') {
    require_permission('reports.view');
    $year = reports_year_param();
    $today = date('Y-m-d');
    $in60 = date('Y-m-d', strtotime('+60 days'));

    $primaryByStatus = DB::query("SELECT COALESCE(NULLIF(app_status, ''), 'pending') AS status, COUNT(*) AS total FROM primary_members GROUP BY COALESCE(NULLIF(app_status, ''), 'pending') ORDER BY total DESC");
    $studentByStatus = DB::query("SELECT COALESCE(NULLIF(status, ''), 'pending') AS status, COUNT(*) AS total FROM student_members GROUP BY COALESCE(NULLIF(status, ''), 'pending') ORDER BY total DESC");
    $applicationsByState = DB::query("SELECT COALESCE(NULLIF(state, ''), 'Not specified') AS state, COUNT(*) AS total FROM primary_members GROUP BY COALESCE(NULLIF(state, ''), 'Not specified') ORDER BY total DESC LIMIT 15");

    $pv = DB::queryFirst(
        "SELECT
            SUM(CASE WHEN app_status = 'approved' AND role_status NOT IN ('resigned','terminated','inactive') AND renewal_status NOT IN ('resigned','terminated','closed') AND expiry_date IS NOT NULL AND expiry_date >= ? THEN 1 ELSE 0 END) AS valid_count,
            SUM(CASE WHEN app_status = 'approved' AND role_status NOT IN ('resigned','terminated','inactive') AND renewal_status NOT IN ('resigned','terminated','closed') AND expiry_date BETWEEN ? AND ? THEN 1 ELSE 0 END) AS expiring_count,
            SUM(CASE WHEN app_status = 'approved' AND renewal_status NOT IN ('resigned','terminated','closed') AND expiry_date IS NOT NULL AND expiry_date < ? THEN 1 ELSE 0 END) AS expired_count,
            SUM(CASE WHEN app_status = 'approved' AND expiry_date IS NULL THEN 1 ELSE 0 END) AS no_expiry_count
         FROM primary_members",
        [$today, $today, $in60, $today]
    ) ?: [];
    $sv = DB::queryFirst(
        "SELECT
            SUM(CASE WHEN status = 'approved' AND (expiry_date IS NULL OR expiry_date >= ?) THEN 1 ELSE 0 END) AS valid_count,
            SUM(CASE WHEN status = 'approved' AND expiry_date BETWEEN ? AND ? THEN 1 ELSE 0 END) AS expiring_count,
            SUM(CASE WHEN status = 'approved' AND expiry_date IS NOT NULL AND expiry_date < ? THEN 1 ELSE 0 END) AS expired_count
         FROM student_members",
        [$today, $today, $in60, $today]
    ) ?: [];

    $complaintsByCategory = DB::query("SELECT COALESCE(NULLIF(category, ''), 'other') AS category, COUNT(*) AS total, SUM(CASE WHEN status IN ('resolved','closed') THEN 1 ELSE 0 END) AS resolved FROM complaints GROUP BY COALESCE(NULLIF(category, ''), 'other') ORDER BY total DESC");
    $complaintsTotal = DB::queryFirst("SELECT COUNT(*) AS total, SUM(CASE WHEN status IN ('resolved','closed') THEN 1 ELSE 0 END) AS resolved, SUM(CASE WHEN status IN ('pending','under_review') THEN 1 ELSE 0 END) AS open_count FROM complaints") ?: [];

    $eventsTop = DB::query(
        "SELECT COALESCE(NULLIF(e.title, ''), e.event_id) AS title, COUNT(r._id) AS registrations,
                SUM(CASE WHEN r.payment_status = 'verified' AND r.amount > 0 THEN r.amount ELSE 0 END) AS revenue,
                SUM(CASE WHEN r.submission_at IS NOT NULL THEN 1 ELSE 0 END) AS submissions
         FROM events e LEFT JOIN event_registrations r ON r.event_id = e.event_id
         GROUP BY e._id, e.title, e.event_id ORDER BY registrations DESC LIMIT 10"
    );
    $competitionsTop = DB::query(
        "SELECT COALESCE(NULLIF(c.title, ''), c.comp_id) AS title, COUNT(r._id) AS registrations,
                SUM(CASE WHEN r.quiz_started_at IS NOT NULL THEN 1 ELSE 0 END) AS quiz_attempts,
                SUM(CASE WHEN r.submission_at IS NOT NULL OR r.quiz_submitted_at IS NOT NULL THEN 1 ELSE 0 END) AS submissions
         FROM competitions c LEFT JOIN event_registrations r ON r.comp_id = c.comp_id
         GROUP BY c._id, c.title, c.comp_id ORDER BY registrations DESC LIMIT 10"
    );

    $certificatesByType = DB::query("SELECT COALESCE(NULLIF(cert_type, ''), 'other') AS cert_type, COUNT(*) AS total, SUM(CASE WHEN is_revoked = 1 THEN 1 ELSE 0 END) AS revoked FROM certificates GROUP BY COALESCE(NULLIF(cert_type, ''), 'other') ORDER BY total DESC");
    $certTotals = DB::queryFirst("SELECT COUNT(*) AS total, SUM(CASE WHEN is_revoked = 0 THEN 1 ELSE 0 END) AS active FROM certificates") ?: [];

    $quizRow = DB::queryFirst(
        "SELECT COUNT(*) AS attempts,
                SUM(CASE WHEN quiz_submitted_at IS NOT NULL THEN 1 ELSE 0 END) AS submitted,
                COALESCE(AVG(CASE WHEN quiz_submitted_at IS NOT NULL THEN quiz_score END), 0) AS average_score,
                COALESCE(SUM(quiz_tab_switches), 0) AS focus_losses,
                SUM(CASE WHEN quiz_disqualified = 1 THEN 1 ELSE 0 END) AS disqualified
         FROM event_registrations WHERE quiz_started_at IS NOT NULL"
    ) ?: [];
    $quizStats = [
        'attempts'      => (int)($quizRow['attempts'] ?? 0),
        'submitted'     => (int)($quizRow['submitted'] ?? 0),
        'average_score' => round((float)($quizRow['average_score'] ?? 0), 2),
        'focus_losses'  => (int)($quizRow['focus_losses'] ?? 0),
        'disqualified'  => (int)($quizRow['disqualified'] ?? 0),
        'rooms'         => (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM quiz_rooms")['c'] ?? 0),
    ];

    $internshipStats = DB::query("SELECT COALESCE(NULLIF(status, ''), 'pending') AS status, COUNT(*) AS total FROM internships GROUP BY COALESCE(NULLIF(status, ''), 'pending') ORDER BY total DESC");
    $petitionStats = DB::query("SELECT COALESCE(NULLIF(status, ''), 'open') AS status, COUNT(*) AS total, COALESCE(SUM(support_count), 0) AS supports FROM petitions GROUP BY COALESCE(NULLIF(status, ''), 'open') ORDER BY total DESC");
    $petitionTotals = DB::queryFirst("SELECT COUNT(*) AS total, COALESCE(SUM(support_count), 0) AS supports FROM petitions") ?: [];

    $newsletterActive = (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM newsletter_subscriptions WHERE status NOT IN ('unsubscribed','bounced','disabled')")['c'] ?? 0);
    $newsletterTotal = (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM newsletter_subscriptions")['c'] ?? 0);
    $broadcastsTotal = (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM newsletter_broadcasts")['c'] ?? 0);
    $broadcastsSent = (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM newsletter_broadcasts WHERE status = 'completed'")['c'] ?? 0);

    $from = sprintf('%04d-01-01', $year);
    $to   = sprintf('%04d-01-01', $year + 1);
    $manualRow = DB::queryFirst(
        "SELECT COALESCE(SUM(CASE WHEN entry_type = 'income' THEN amount ELSE 0 END), 0) AS income,
                COALESCE(SUM(CASE WHEN entry_type = 'expense' THEN amount ELSE 0 END), 0) AS expense
         FROM finance_entries WHERE entry_date >= ? AND entry_date < ?",
        [$from, $to]
    ) ?: [];
    $memberRev = DB::queryFirst(
        "SELECT COALESCE(SUM(amount), 0) AS total FROM primary_members WHERE payment_status = 'verified' AND amount > 0
           AND COALESCE(payment_verified_at, app_approved_at, created_at) >= ? AND COALESCE(payment_verified_at, app_approved_at, created_at) < ?",
        [$from, $to]
    ) ?: [];
    $studentRev = DB::queryFirst(
        "SELECT COALESCE(SUM(amount), 0) AS total FROM student_members WHERE payment_status = 'verified' AND amount > 0
           AND COALESCE(payment_verified_at, approved_at, created_at) >= ? AND COALESCE(payment_verified_at, approved_at, created_at) < ?",
        [$from, $to]
    ) ?: [];
    $eventRev = DB::queryFirst(
        "SELECT COALESCE(SUM(amount), 0) AS total FROM event_registrations
         WHERE payment_status = 'verified' AND payment_method IN ('razorpay','phonepe_qr') AND amount > 0
           AND COALESCE(payment_verified_at, confirmed_at, created_at) >= ? AND COALESCE(payment_verified_at, confirmed_at, created_at) < ?",
        [$from, $to]
    ) ?: [];

    ok([
        'year'                => $year,
        'generated_at'        => gmdate('Y-m-d\TH:i:s\Z'),
        'primary_by_status'   => $primaryByStatus,
        'student_by_status'   => $studentByStatus,
        'applications_by_state' => $applicationsByState,
        'primary_validity'    => [
            'valid'    => (int)($pv['valid_count'] ?? 0),
            'expiring' => (int)($pv['expiring_count'] ?? 0),
            'expired'  => (int)($pv['expired_count'] ?? 0),
            'no_expiry'=> (int)($pv['no_expiry_count'] ?? 0),
        ],
        'student_validity'    => [
            'valid'    => (int)($sv['valid_count'] ?? 0),
            'expiring' => (int)($sv['expiring_count'] ?? 0),
            'expired'  => (int)($sv['expired_count'] ?? 0),
        ],
        'complaints_by_category' => $complaintsByCategory,
        'complaints_totals'   => [
            'total'    => (int)($complaintsTotal['total'] ?? 0),
            'resolved' => (int)($complaintsTotal['resolved'] ?? 0),
            'open'     => (int)($complaintsTotal['open_count'] ?? 0),
        ],
        'events_top'          => $eventsTop,
        'competitions_top'    => $competitionsTop,
        'certificates_by_type'=> $certificatesByType,
        'certificates_totals' => ['total' => (int)($certTotals['total'] ?? 0), 'active' => (int)($certTotals['active'] ?? 0)],
        'quiz_stats'          => $quizStats,
        'internship_stats'    => $internshipStats,
        'petition_stats'      => $petitionStats,
        'petition_totals'     => ['total' => (int)($petitionTotals['total'] ?? 0), 'supports' => (int)($petitionTotals['supports'] ?? 0)],
        'newsletter_stats'    => ['active' => $newsletterActive, 'total' => $newsletterTotal, 'broadcasts' => $broadcastsTotal, 'broadcasts_completed' => $broadcastsSent],
        'finance_summary'     => [
            'year'                => $year,
            'manual_income'       => round((float)($manualRow['income'] ?? 0), 2),
            'manual_expense'      => round((float)($manualRow['expense'] ?? 0), 2),
            'membership_income'   => round((float)($memberRev['total'] ?? 0) + (float)($studentRev['total'] ?? 0), 2),
            'event_income'        => round((float)($eventRev['total'] ?? 0), 2),
            'net'                 => round((float)($manualRow['income'] ?? 0) + (float)($memberRev['total'] ?? 0) + (float)($studentRev['total'] ?? 0) + (float)($eventRev['total'] ?? 0) - (float)($manualRow['expense'] ?? 0), 2),
        ],
    ]);
}

// ── CSV EXPORTS ──────────────────────────────────────────────
if ($path === '/export' && $method === 'GET') {
    $claims = require_permission('reports.export');
    $report = strtolower(trim((string)($_GET['report'] ?? 'primary_members')));
    $year = reports_year_param();

    $headers = [];
    $rows = [];
    $prefix = $report;

    if ($report === 'primary_members') {
        $headers = ['Member ID', 'Full Name', 'Email', 'Mobile', 'State', 'District', 'Designation', 'Designation Level', 'Application Status', 'Role Status', 'Renewal Status', 'Privilege Active', 'Appointment Date', 'Expiry Date', 'Created At'];
        foreach (DB::query("SELECT * FROM primary_members ORDER BY created_at DESC") as $r) {
            $rows[] = [$r['member_id'] ?? '', $r['fullname'] ?? '', $r['email'] ?? '', $r['mobile'] ?? '', $r['state'] ?? '', $r['district'] ?? '', $r['designation'] ?? '', $r['designation_level'] ?? '', $r['app_status'] ?? '', $r['role_status'] ?? '', $r['renewal_status'] ?? '', $r['privilege_active'] ?? '', $r['appointment_date'] ?? '', $r['expiry_date'] ?? '', $r['created_at'] ?? ''];
        }
    } elseif ($report === 'students') {
        $headers = ['Student ID', 'Full Name', 'Email', 'Mobile', 'State', 'District', 'Institution', 'Status', 'Renewal Status', 'Expiry Date', 'Created At'];
        foreach (DB::query("SELECT * FROM student_members ORDER BY created_at DESC") as $r) {
            $rows[] = [$r['student_id'] ?? '', $r['fullname'] ?? '', $r['email'] ?? '', $r['mobile'] ?? '', $r['state'] ?? '', $r['district'] ?? '', $r['institution'] ?? '', $r['status'] ?? '', $r['renewal_status'] ?? '', $r['expiry_date'] ?? '', $r['created_at'] ?? ''];
        }
    } elseif ($report === 'applications') {
        $headers = ['Type', 'Record ID', 'Name', 'Email', 'Mobile', 'State', 'District', 'Status', 'Submitted At', 'Approved At'];
        $apps = [];
        foreach (DB::query("SELECT * FROM primary_members") as $r) {
            $apps[] = ['Primary Membership', $r['_id'] ?? '', $r['fullname'] ?? '', $r['email'] ?? '', $r['mobile'] ?? '', $r['state'] ?? '', $r['district'] ?? '', $r['app_status'] ?? '', $r['created_at'] ?? '', $r['app_approved_at'] ?? ''];
        }
        foreach (DB::query("SELECT * FROM student_members") as $r) {
            $apps[] = ['Student Membership', $r['_id'] ?? '', $r['fullname'] ?? '', $r['email'] ?? '', $r['mobile'] ?? '', $r['state'] ?? '', $r['district'] ?? '', $r['status'] ?? '', $r['created_at'] ?? '', $r['approved_at'] ?? ''];
        }
        usort($apps, fn($a, $b) => strcmp((string)$b[8], (string)$a[8]));
        $rows = $apps;
    } elseif ($report === 'registrations') {
        $headers = ['Registration ID', 'Event ID', 'Competition ID', 'Participant', 'Email', 'Mobile', 'Amount', 'Payment Method', 'Payment Status', 'Registration Status', 'Created At'];
        foreach (DB::query("SELECT * FROM event_registrations ORDER BY created_at DESC") as $r) {
            $rows[] = [$r['registration_id'] ?? '', $r['event_id'] ?? '', $r['comp_id'] ?? '', $r['participant_name'] ?? '', $r['participant_email'] ?? '', $r['participant_mobile'] ?? '', $r['amount'] ?? '', $r['payment_method'] ?? '', $r['payment_status'] ?? '', $r['reg_status'] ?? '', $r['created_at'] ?? ''];
        }
    } elseif ($report === 'complaints') {
        $headers = ['Complaint ID', 'Category', 'Subject', 'Submitter Name', 'Submitter Email', 'Status', 'Created At', 'Resolved At'];
        foreach (DB::query("SELECT * FROM complaints ORDER BY created_at DESC") as $r) {
            $rows[] = [$r['complaint_id'] ?? '', $r['category'] ?? '', $r['subject'] ?? '', $r['is_anonymous'] ? 'Anonymous' : ($r['submitter_name'] ?? ''), $r['is_anonymous'] ? '' : ($r['submitter_email'] ?? ''), $r['status'] ?? '', $r['created_at'] ?? '', $r['resolved_at'] ?? ''];
        }
    } elseif ($report === 'certificates') {
        $headers = ['Certificate No', 'Certificate Type', 'Holder Name', 'Event ID', 'Competition ID', 'Issued At', 'Revoked', 'Revoke Reason'];
        foreach (DB::query("SELECT * FROM certificates ORDER BY issued_at DESC") as $r) {
            $rows[] = [$r['cert_number'] ?? '', $r['cert_type'] ?? '', $r['holder_name'] ?? '', $r['event_id'] ?? '', $r['comp_id'] ?? '', $r['issued_at'] ?? '', !empty($r['is_revoked']) ? 'Yes' : 'No', $r['revoke_reason'] ?? ''];
        }
    } elseif ($report === 'quiz') {
        $headers = ['Registration ID', 'Participant', 'Email', 'Event ID', 'Competition ID', 'Score', 'Tab Switches', 'Disqualified', 'Started At', 'Submitted At'];
        foreach (DB::query("SELECT * FROM event_registrations WHERE quiz_started_at IS NOT NULL ORDER BY quiz_started_at DESC") as $r) {
            $rows[] = [$r['registration_id'] ?? '', $r['participant_name'] ?? '', $r['participant_email'] ?? '', $r['event_id'] ?? '', $r['comp_id'] ?? '', $r['quiz_score'] ?? '', $r['quiz_tab_switches'] ?? '', !empty($r['quiz_disqualified']) ? 'Yes' : 'No', $r['quiz_started_at'] ?? '', $r['quiz_submitted_at'] ?? ''];
        }
    } elseif ($report === 'finance') {
        $headers = ['Entry Date', 'Type', 'Category', 'Title', 'Amount', 'Reference', 'Notes', 'Recorded By', 'Created At'];
        $params = [];
        $sql = "SELECT * FROM finance_entries WHERE YEAR(entry_date) = ? ORDER BY entry_date DESC, created_at DESC";
        $params[] = $year;
        $prefix = 'finance-' . $year;
        foreach (DB::query($sql, $params) as $r) {
            $rows[] = [$r['entry_date'] ?? '', $r['entry_type'] ?? '', $r['category'] ?? '', $r['title'] ?? '', $r['amount'] ?? '', $r['reference'] ?? '', $r['notes'] ?? '', $r['created_by_name'] ?? '', $r['created_at'] ?? ''];
        }
    } elseif ($report === 'petitions') {
        $headers = ['Reference No', 'Title', 'Category', 'State', 'District', 'Status', 'Supporters', 'Petitioner', 'Petitioner Email', 'Created At'];
        foreach (DB::query("SELECT * FROM petitions ORDER BY created_at DESC") as $r) {
            $anon = !empty($r['is_anonymous']);
            $rows[] = [$r['reference_no'] ?? '', $r['title'] ?? '', $r['category'] ?? '', $r['state'] ?? '', $r['district'] ?? '', $r['status'] ?? '', $r['support_count'] ?? 0, $anon ? 'Anonymous' : ($r['petitioner_name'] ?? ''), $anon ? '' : ($r['petitioner_email'] ?? ''), $r['created_at'] ?? ''];
        }
    } elseif ($report === 'newsletter') {
        $headers = ['Email', 'Name', 'Status', 'Subscribed At'];
        foreach (DB::query("SELECT * FROM newsletter_subscriptions ORDER BY created_at DESC") as $r) {
            $rows[] = [$r['email'] ?? '', $r['name'] ?? '', $r['status'] ?? '', $r['created_at'] ?? ''];
        }
    } else {
        err('Unknown report type. Use one of: primary_members, students, applications, registrations, complaints, certificates, quiz, finance, petitions, newsletter.');
    }

    audit_log('report_exported', 'reports', $report, 'Rows: ' . count($rows), $claims);
    reports_csv_download($prefix, $headers, $rows);
}

err('Endpoint not found', 404);
