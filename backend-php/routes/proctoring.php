<?php
// =============================================================
//  routes/proctoring.php — Competition Anti-Cheating & Automatic
//  Proctoring Monitoring & Management (Super Admin only)
//  API prefix: /api/proctoring
// =============================================================

require_once __DIR__ . '/../rbac.php';

$method = $GLOBALS['METHOD'];
$path   = $GLOBALS['SUB_PATH'];

function ensure_proctoring_reviews_table(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        DB::execute("CREATE TABLE IF NOT EXISTS proctoring_reviews (
            _id               VARCHAR(64)   PRIMARY KEY,
            alert_key         VARCHAR(191)  NOT NULL,
            source_type       VARCHAR(32)   NOT NULL,
            comp_id           VARCHAR(64)   DEFAULT '',
            room_code         VARCHAR(64)   DEFAULT '',
            registration_id   VARCHAR(64)   DEFAULT '',
            participant_id    VARCHAR(64)   DEFAULT '',
            participant_name  VARCHAR(255)  DEFAULT '',
            review_status     VARCHAR(32)   NOT NULL DEFAULT 'pending',
            admin_remarks     TEXT          DEFAULT NULL,
            is_deleted        TINYINT(1)    NOT NULL DEFAULT 0,
            reviewed_by       VARCHAR(64)   DEFAULT NULL,
            reviewed_by_name  VARCHAR(255)  DEFAULT '',
            reviewed_at       DATETIME      DEFAULT NULL,
            created_at        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at        DATETIME      DEFAULT NULL,
            UNIQUE KEY uidx_proc_alert_key (alert_key),
            KEY idx_proc_comp (comp_id),
            KEY idx_proc_status (review_status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('ensure_proctoring_reviews_table error: ' . $e->getMessage());
    }
}

ensure_proctoring_reviews_table();

function collect_all_proctoring_records(?array $claims = null): array {
    $claims = $claims ?? require_auth();
    $reviews = [];
    foreach (DB::query("SELECT * FROM proctoring_reviews") as $rv) {
        $reviews[$rv['alert_key']] = $rv;
    }

    $compMap = [];
    foreach (DB::query("SELECT comp_id, event_id, title, comp_type, max_tab_switches, conduct_datetime FROM competitions") as $c) {
        $compMap[$c['comp_id']] = $c;
    }

    $isSA = ($claims['role'] ?? '') === 'super_admin';
    $allowedEventIds = [];
    if (!$isSA) {
        $uid = (string)($claims['sub'] ?? '');
        foreach (DB::findAll('events') as $ev) {
            $ed = is_array($ev['editor_ids'] ?? null) ? $ev['editor_ids'] : (json_decode((string)($ev['editor_ids'] ?? '[]'), true) ?: []);
            if (($ev['created_by'] ?? '') === $uid || in_array($uid, $ed, true)) $allowedEventIds[] = $ev['event_id'];
        }
    }

    $peCounts = []; $peShots = [];
    try {
        foreach (DB::query("SELECT registration_id, event_type, screenshot_file FROM proctoring_events ORDER BY server_ts DESC") as $pe) {
            $rid = $pe['registration_id'];
            $peCounts[$rid] = ($peCounts[$rid] ?? 0) + 1;
            if (!empty($pe['screenshot_file'])) $peShots[$rid][] = $pe['screenshot_file'];
        }
    } catch (Throwable $e) {}

    $records = [];

    // 1. Exam-mode / Competition Attempt Records from event_registrations
    $regs = DB::query("SELECT * FROM event_registrations WHERE quiz_started_at IS NOT NULL OR quiz_submitted_at IS NOT NULL OR COALESCE(quiz_tab_switches, 0) > 0 OR COALESCE(quiz_disqualified, 0) = 1 OR COALESCE(camera_recorded, 0) = 1 ORDER BY created_at DESC LIMIT 500");
    foreach ($regs as $r) {
        $evId = (string)($r['event_id'] ?? ($compMap[$r['comp_id'] ?? '']['event_id'] ?? ''));
        if (!$isSA && !in_array($evId, $allowedEventIds, true)) continue;
        $tabs = intval($r['quiz_tab_switches'] ?? 0);
        $disq = intval($r['quiz_disqualified'] ?? 0) === 1;
        $cam  = intval($r['camera_recorded'] ?? 0) === 1;
        $comp = $compMap[$r['comp_id'] ?? ''] ?? [];
        $maxTabs = intval($comp['max_tab_switches'] ?? 3);

        $alertKey = 'reg_' . ($r['registration_id'] ?: $r['_id']);
        $rv = $reviews[$alertKey] ?? null;
        if ($rv && intval($rv['is_deleted'] ?? 0) === 1) continue;

        $isSuspicious = ($tabs > 0) || $disq || intval($r['quiz_fullscreen_exits'] ?? 0) > 0;
        $flagLabel = $disq ? 'Disqualified (Auto-Flag)' : ($tabs > 0 ? "Tab Switch ($tabs/$maxTabs)" : (intval($r['quiz_fullscreen_exits'] ?? 0) > 0 ? 'Fullscreen Exit' : 'Clean Attempt'));
        $rid = (string)($r['registration_id'] ?? $r['_id']);
        $records[] = [
            'alert_key'        => $alertKey,
            'source_type'      => 'competition_attempt',
            'comp_id'          => (string)($r['comp_id'] ?? ''),
            'comp_title'       => (string)($comp['title'] ?? ($r['comp_id'] ?? '—')),
            'comp_type'        => (string)($comp['comp_type'] ?? 'quiz'),
            'event_id'         => $evId,
            'room_code'        => '',
            'registration_id'  => $rid,
            'participant_id'   => (string)($r['user_id'] ?? ''),
            'participant_name' => (string)($r['participant_name'] ?? 'Participant'),
            'participant_email'=> $isSA ? (string)($r['participant_email'] ?? '') : '',
            'institution'      => (string)($r['institution_name'] ?? ''),
            'state'            => (string)($r['state'] ?? ''),
            'tab_switches'     => $tabs,
            'fullscreen_exits' => intval($r['quiz_fullscreen_exits'] ?? 0),
            'reconnect_count'  => intval($r['quiz_reconnect_count'] ?? 0),
            'max_tab_switches' => $maxTabs,
            'disqualified'     => $disq,
            'camera_recorded'  => $cam,
            'event_log_count'  => intval($peCounts[$rid] ?? 0),
            'screenshots'      => array_slice($peShots[$rid] ?? [], 0, 10),
            'quiz_score'       => $r['quiz_score'] ?? null,
            'time_taken_ms'    => $r['quiz_time_taken_ms'] ?? null,
            'elapsed_time_ms'  => $r['quiz_elapsed_time_ms'] ?? ($r['quiz_time_taken_ms'] ?? null),
            'active_time_ms'   => $r['quiz_active_time_ms'] ?? null,
            'inactive_time_ms' => $r['quiz_inactive_time_ms'] ?? null,
            'device_info'      => (string)($r['device_info'] ?? ''),
            'ip_address'       => $isSA ? (string)($r['ip_address'] ?? '') : '',
            'flag_type'        => $disq ? 'disqualification_flag' : ($tabs > 0 ? 'tab_switch' : 'clean'),
            'flag_label'       => $flagLabel,
            'is_suspicious'    => $isSuspicious,
            'evidence_note'    => trim((string)($r['disqualification_reason'] ?? '')),
            'timestamp'        => (string)($r['quiz_submitted_at'] ?? $r['quiz_started_at'] ?? $r['created_at'] ?? ''),
            'started_at'       => (string)($r['quiz_started_at'] ?? ''),
            'submitted_at'     => (string)($r['quiz_submitted_at'] ?? ''),
            'review_status'    => (string)($rv['review_status'] ?? ($isSuspicious ? 'pending' : 'reviewed')),
            'admin_remarks'    => (string)($rv['admin_remarks'] ?? ''),
            'reviewed_by_name' => (string)($rv['reviewed_by_name'] ?? ''),
            'reviewed_at'      => (string)($rv['reviewed_at'] ?? ''),
        ];
    }

    // 2. Group Quiz Room Anti-Cheat Alerts from quiz_rooms.answers._meta.cheat_alerts
    $rooms = DB::query("SELECT room_code, comp_id, event_id, room_name, status, answers, created_at FROM quiz_rooms ORDER BY created_at DESC LIMIT 200");
    foreach ($rooms as $rm) {
        $ans = is_string($rm['answers']) ? (json_decode($rm['answers'], true) ?: []) : ($rm['answers'] ?? []);
        $alerts = $ans['_meta']['cheat_alerts'] ?? [];
        if (!is_array($alerts)) continue;
        $comp = $compMap[$rm['comp_id'] ?? ''] ?? [];
        $evId = (string)($rm['event_id'] ?? '');
        if (!$isSA && !in_array($evId, $allowedEventIds, true)) continue;
        foreach ($alerts as $idx => $al) {
            $at = (string)($al['at'] ?? '');
            $alertKey = 'qr_' . $rm['room_code'] . '_' . substr(md5($at . '|' . ($al['participant'] ?? '') . '|' . $idx), 0, 12);
            $rv = $reviews[$alertKey] ?? null;
            if ($rv && intval($rv['is_deleted'] ?? 0) === 1) continue;
            $records[] = [
                'alert_key'        => $alertKey,
                'source_type'      => 'quiz_room_alert',
                'comp_id'          => (string)($rm['comp_id'] ?? ''),
                'comp_title'       => (string)($comp['title'] ?? ($rm['room_name'] ?? $rm['room_code'])),
                'comp_type'        => 'group_quiz',
                'event_id'         => (string)($rm['event_id'] ?? ''),
                'room_code'        => (string)$rm['room_code'],
                'registration_id'  => '',
                'participant_id'   => '',
                'participant_name' => (string)($al['participant'] ?? 'Unknown'),
                'participant_email'=> '',
                'institution'      => (string)($al['group'] ?? ''),
                'state'            => '',
                'tab_switches'     => 1,
                'max_tab_switches' => 0,
                'disqualified'     => false,
                'camera_recorded'  => false,
                'quiz_score'       => null,
                'time_taken_ms'    => null,
                'device_info'      => '',
                'ip_address'       => '',
                'flag_type'        => 'room_cheat_alert',
                'flag_label'       => (string)($al['reason'] ?? 'Tab/App switch detected'),
                'is_suspicious'    => true,
                'evidence_note'    => "Live Quiz Room {$rm['room_code']}: " . (string)($al['reason'] ?? ''),
                'timestamp'        => $at ?: (string)$rm['created_at'],
                'started_at'       => '',
                'submitted_at'     => '',
                'review_status'    => (string)($rv['review_status'] ?? 'pending'),
                'admin_remarks'    => (string)($rv['admin_remarks'] ?? ''),
                'reviewed_by_name' => (string)($rv['reviewed_by_name'] ?? ''),
                'reviewed_at'      => (string)($rv['reviewed_at'] ?? ''),
            ];
        }
    }

    usort($records, fn($a, $b) => strcmp($b['timestamp'], $a['timestamp']));
    return $records;
}

// ── GET /api/proctoring/records (SA: all; Event Creator: own events only!) ──
if ($path === '/records' && $method === 'GET') {
    $claims = require_role('super_admin', 'org_member');
    $isSA = ($claims['role'] ?? '') === 'super_admin';
    $eventF   = trim((string)($_GET['event_id'] ?? ''));
    $compF    = trim((string)($_GET['comp_id'] ?? ''));
    $roomF    = strtoupper(trim((string)($_GET['room_code'] ?? '')));
    $partF    = strtolower(trim((string)($_GET['participant'] ?? '')));
    $partIdF  = trim((string)($_GET['participant_id'] ?? ''));
    $dateFrom = trim((string)($_GET['date_from'] ?? ''));
    $dateTo   = trim((string)($_GET['date_to'] ?? ''));
    $revF     = strtolower(trim((string)($_GET['review_status'] ?? '')));
    $suspOnly = ($_GET['suspicious_only'] ?? '') === '1';

    $all = collect_all_proctoring_records($claims);
    $filtered = array_values(array_filter($all, function ($r) use ($eventF, $compF, $roomF, $partF, $partIdF, $dateFrom, $dateTo, $revF, $suspOnly) {
        if ($eventF && ($r['event_id'] ?? '') !== $eventF) return false;
        if ($compF && $r['comp_id'] !== $compF) return false;
        if ($roomF && strtoupper($r['room_code']) !== $roomF) return false;
        if ($partF && stripos($r['participant_name'] . ' ' . $r['participant_email'] . ' ' . $r['registration_id'], $partF) === false) return false;
        if ($partIdF && $r['participant_id'] !== $partIdF && $r['registration_id'] !== $partIdF) return false;
        $d = substr((string)$r['timestamp'], 0, 10);
        if ($dateFrom && $d !== '' && $d < $dateFrom) return false;
        if ($dateTo && $d !== '' && $d > $dateTo) return false;
        if ($revF && strtolower($r['review_status']) !== $revF) return false;
        if ($suspOnly && !$r['is_suspicious']) return false;
        return true;
    }));

    $kpis = [
        'total_records'      => count($filtered),
        'suspicious_alerts'  => count(array_filter($filtered, fn($r) => $r['is_suspicious'])),
        'room_cheat_alerts'  => count(array_filter($filtered, fn($r) => $r['source_type'] === 'quiz_room_alert')),
        'auto_disqualified'  => count(array_filter($filtered, fn($r) => $r['disqualified'])),
        'pending_review'     => count(array_filter($filtered, fn($r) => $r['is_suspicious'] && $r['review_status'] === 'pending')),
        'confirmed_violations'=> count(array_filter($filtered, fn($r) => $r['review_status'] === 'confirmed_violation')),
    ];

    $competitions = DB::query("SELECT comp_id, event_id, title, comp_type FROM competitions ORDER BY created_at DESC LIMIT 500");
    $rooms = DB::query("SELECT room_code, room_name, comp_id, event_id FROM quiz_rooms ORDER BY created_at DESC LIMIT 200");
    $eventsList = DB::query("SELECT event_id, title FROM events ORDER BY created_at DESC LIMIT 300");

    ok([
        'kpis'         => $kpis,
        'records'      => $filtered,
        'competitions' => $competitions,
        'rooms'        => $rooms,
        'events'       => $eventsList,
    ]);
}

// ── GET /api/proctoring/events/{regId} — Full timeline & screenshots (SA or Event Creator) ─
if (preg_match('#^/events/([^/]+)$#', $path, $m) && $method === 'GET') {
    $claims = require_role('super_admin', 'org_member');
    $regId = trim($m[1]);
    $reg = DB::findOne('event_registrations', 'registration_id', $regId) ?? DB::findById('event_registrations', $regId);
    if (!$reg) err('Registration not found.', 404);
    if (($claims['role'] ?? '') !== 'super_admin') {
        $ev = DB::findOne('events', 'event_id', $reg['event_id'] ?? '');
        $ed = is_array($ev['editor_ids'] ?? null) ? $ev['editor_ids'] : (json_decode((string)($ev['editor_ids'] ?? '[]'), true) ?: []);
        if (!$ev || (($ev['created_by'] ?? '') !== $claims['sub'] && !in_array($claims['sub'], $ed, true))) {
            err('Access denied: event is outside your authorization.', 403);
        }
    }
    $events = [];
    try {
        $events = DB::query("SELECT * FROM proctoring_events WHERE registration_id = ? ORDER BY server_ts ASC LIMIT 500", [$reg['registration_id']]);
    } catch (Throwable $e) {}
    ok(['registration_id' => $reg['registration_id'], 'comp_id' => $reg['comp_id'], 'tab_switches' => intval($reg['quiz_tab_switches'] ?? 0), 'fullscreen_exits' => intval($reg['quiz_fullscreen_exits'] ?? 0), 'reconnect_count' => intval($reg['quiz_reconnect_count'] ?? 0), 'elapsed_time_ms' => $reg['quiz_elapsed_time_ms'] ?? $reg['quiz_time_taken_ms'], 'active_time_ms' => $reg['quiz_active_time_ms'] ?? null, 'inactive_time_ms' => $reg['quiz_inactive_time_ms'] ?? null, 'events' => $events]);
}

// ── POST /api/proctoring/review (SA: full review; Event Creator: escalate/flag only!) ─
if ($path === '/review' && $method === 'POST') {
    $claims = require_role('super_admin', 'org_member');
    $isSA = ($claims['role'] ?? '') === 'super_admin';
    $data = get_request_data();
    $alertKey = trim((string)($data['alert_key'] ?? ''));
    $status = strtolower(trim((string)($data['review_status'] ?? ($isSA ? 'reviewed' : 'escalated'))));
    $remarks = trim((string)($data['admin_remarks'] ?? ''));
    if ($alertKey === '') err('alert_key is required.', 422);
    if (!$isSA) {
        if ($status !== 'escalated') err('Event Creators can only flag/escalate incidents to Super Admin.', 403);
        $evIdCheck = trim((string)($data['event_id'] ?? ''));
        $ev = $evIdCheck ? DB::findOne('events', 'event_id', $evIdCheck) : null;
        if (!$ev && !empty($data['registration_id'])) {
            $rg = DB::findOne('event_registrations', 'registration_id', $data['registration_id']);
            if ($rg) $ev = DB::findOne('events', 'event_id', $rg['event_id'] ?? '');
        }
        $ed = $ev ? (is_array($ev['editor_ids'] ?? null) ? $ev['editor_ids'] : (json_decode((string)($ev['editor_ids'] ?? '[]'), true) ?: [])) : [];
        if (!$ev || (($ev['created_by'] ?? '') !== $claims['sub'] && !in_array($claims['sub'], $ed, true))) {
            err('Access denied: event is outside your ownership.', 403);
        }
    }
    if (!in_array($status, ['pending', 'escalated', 'reviewed', 'confirmed_violation', 'dismissed'], true)) {
        err('Invalid review_status.', 422);
    }

    $existing = DB::findOne('proctoring_reviews', 'alert_key', $alertKey);
    $now = gmdate('Y-m-d H:i:s');
    if ($existing) {
        DB::updateOne('proctoring_reviews', $existing['_id'], [
            'review_status'    => $status,
            'admin_remarks'    => $remarks,
            'reviewed_by'      => $claims['sub'] ?? '',
            'reviewed_by_name' => $claims['name'] ?? '',
            'reviewed_at'      => $now,
            'updated_at'       => $now,
        ]);
    } else {
        DB::insert('proctoring_reviews', [
            'alert_key'        => $alertKey,
            'source_type'      => trim((string)($data['source_type'] ?? 'competition_attempt')),
            'comp_id'          => trim((string)($data['comp_id'] ?? '')),
            'room_code'        => trim((string)($data['room_code'] ?? '')),
            'registration_id'  => trim((string)($data['registration_id'] ?? '')),
            'participant_id'   => trim((string)($data['participant_id'] ?? '')),
            'participant_name' => trim((string)($data['participant_name'] ?? '')),
            'review_status'    => $status,
            'admin_remarks'    => $remarks,
            'is_deleted'       => 0,
            'reviewed_by'      => $claims['sub'] ?? '',
            'reviewed_by_name' => $claims['name'] ?? '',
            'reviewed_at'      => $now,
        ]);
    }
    // Confirmed violation of an exam attempt must disqualify the participant and show the violation to them.
    if ($status === 'confirmed_violation') {
        $regId = trim((string)($data['registration_id'] ?? ''));
        if ($regId === '' && strpos($alertKey, 'reg_') === 0) $regId = substr($alertKey, 4);
        try {
            $reg = $regId !== '' ? (DB::findOne('event_registrations', 'registration_id', $regId) ?: DB::findById('event_registrations', $regId)) : null;
            if ($reg) {
                $flagTxt = trim((string)($data['flag_label'] ?? ''));
                $reason = $remarks !== '' ? $remarks : ($flagTxt !== '' ? $flagTxt : 'Violation of exam rules confirmed by Super Admin');
                DB::updateOne('event_registrations', $reg['_id'], [
                    'quiz_disqualified'       => 1,
                    'disqualification_reason' => $reason,
                ]);
                if (!empty($reg['user_id'])) {
                    try {
                        DB::insert('notifications', [
                            'user_id'    => $reg['user_id'],
                            'type'       => 'quiz_disqualified',
                            'title'      => 'Disqualified from Quiz Competition',
                            'body'       => 'You have been disqualified from ' . (string)($data['comp_id'] ?? '') . '. Violation: ' . $reason,
                            'link'       => 'my-account',
                            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                        ]);
                    } catch (Throwable $e) {}
                }
            }
        } catch (Throwable $e) { error_log('proctoring disqualify update failed: ' . $e->getMessage()); }
    }
    audit_log('proctoring_review', 'proctoring_reviews', $alertKey, "Status: $status | Remarks: $remarks", $claims);
    ok(['alert_key' => $alertKey, 'review_status' => $status], 'Proctoring alert review saved.');
}

// ── DELETE /api/proctoring/alert/{alertKey} (Soft delete alert only; preserves attempt/score!) ─
if (preg_match('#^/alert/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_super_admin();
    $alertKey = trim(urldecode($m[1]));
    if ($alertKey === '') err('alert_key required.', 422);
    $existing = DB::findOne('proctoring_reviews', 'alert_key', $alertKey);
    $now = gmdate('Y-m-d H:i:s');
    if ($existing) {
        DB::updateOne('proctoring_reviews', $existing['_id'], [
            'is_deleted'       => 1,
            'reviewed_by'      => $claims['sub'] ?? '',
            'reviewed_by_name' => $claims['name'] ?? '',
            'reviewed_at'      => $now,
            'updated_at'       => $now,
        ]);
    } else {
        DB::insert('proctoring_reviews', [
            'alert_key'        => $alertKey,
            'source_type'      => 'alert',
            'review_status'    => 'dismissed',
            'is_deleted'       => 1,
            'reviewed_by'      => $claims['sub'] ?? '',
            'reviewed_by_name' => $claims['name'] ?? '',
            'reviewed_at'      => $now,
        ]);
    }
    audit_log('proctoring_alert_removed', 'proctoring_reviews', $alertKey, 'Alert removed (competition attempt & score preserved)', $claims);
    ok(null, 'Proctoring alert removed. Competition attempt, score, and audit log preserved.');
}

err('Endpoint not found', 404);
