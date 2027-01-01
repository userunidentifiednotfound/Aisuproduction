<?php
// =============================================================
//  routes/events.php – Events & Competitions System v2.0
//  Implements: event lifecycle, competition sub-system,
//  evaluator blindness, payment (Razorpay + PhonePe QR),
//  dashboard access control, result approval workflow.
// =============================================================

require_once __DIR__ . '/../email_service.php';
require_once __DIR__ . '/../rbac.php';

$path = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

if (!function_exists('event_whatsapp_link_for_level')) {
    function event_whatsapp_link_for_level($event, int $level): string {
        if (!is_array($event)) return '';
        $raw = $event['whatsapp_links'] ?? [];
        $links = is_array($raw) ? $raw : (json_decode((string)$raw ?: '{}', true) ?: []);
        if (!is_array($links)) return '';
        $keys = ['level' . $level, 'level-' . $level, 'Level-' . $level, 'Level' . $level, (string)$level];
        foreach ($keys as $k) {
            if (isset($links[$k]) && is_string($links[$k]) && trim($links[$k]) !== '') return trim($links[$k]);
        }
        if (isset($links[$level - 1]) && is_string($links[$level - 1]) && trim($links[$level - 1]) !== '') return trim($links[$level - 1]);
        return '';
    }
}

// Restore prefix for /api/events, /api/competitions, /api/register
$reqUri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$reqUri = (string)$reqUri;
if (preg_match('#^/backend-php(?=/api(?:/|$))#', $reqUri)) {
    $reqUri = substr($reqUri, strlen('/backend-php'));
}
if (strpos($reqUri, '/api/events/competitions') === 0) {
    $path = substr($reqUri, strlen('/api/events'));
} elseif (strpos($reqUri, '/api/events') === 0 && strpos($path, '/events') !== 0) {
    $path = '/events' . ($path === '/' ? '' : $path);
} elseif (strpos($reqUri, '/api/competitions') === 0 && strpos($path, '/competitions') !== 0) {
    $path = '/competitions' . ($path === '/' ? '' : $path);
} elseif (strpos($reqUri, '/api/register') === 0 && strpos($path, '/register') !== 0) {
    $path = '/register' . ($path === '/' ? '' : $path);
}

if (!function_exists('save_validated_event_logo')) {
    /**
     * Validate format (JPG/PNG/WEBP/GIF) and size (<= 5 MB) and store event logo under gallery/.
     */
    function save_validated_event_logo(?array $fileObj): ?string {
        if (!$fileObj || empty($fileObj['tmp_name'])) return null;
        $ext = strtolower(pathinfo((string)($fileObj['name'] ?? ''), PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            err('Invalid event logo format. Allowed: JPG, JPEG, PNG, WEBP, GIF.', 400);
        }
        if (intval($fileObj['size'] ?? 0) > 5 * 1024 * 1024) {
            err('Event logo must be 5 MB or smaller.', 400);
        }
        $saved = save_upload($fileObj, 'gallery');
        if (!$saved) err('Failed to save event logo.', 500);
        return $saved;
    }
}

// Competition type codes
const COMP_TYPE_CODES = [
    'quiz' => 'qz',
    'group_quiz' => 'gq',
    'essay' => 'es',
    'poster' => 'pm',
    'poster_series' => 'ps',
    'slogan' => 'sw',
    'debate' => 'db',
    'speech' => 'sp',
    'art' => 'ar',
    'photography' => 'ph',
    'other' => 'ot',
];

// ── Runtime schema (team-up window, extensions, multi-evaluator scores, SA override) ──
if (!function_exists('ensure_comp_runtime_schema')) {
    function ensure_comp_runtime_schema(): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            DB::execute("ALTER TABLE competitions ADD COLUMN IF NOT EXISTS team_formation_start DATETIME DEFAULT NULL");
            DB::execute("ALTER TABLE competitions ADD COLUMN IF NOT EXISTS team_formation_end DATETIME DEFAULT NULL");
            DB::execute("ALTER TABLE competitions ADD COLUMN IF NOT EXISTS extension_minutes INT NOT NULL DEFAULT 0");
            DB::execute("ALTER TABLE competitions ADD COLUMN IF NOT EXISTS meeting_link VARCHAR(512) NOT NULL DEFAULT ''");
            DB::execute("ALTER TABLE competitions ADD COLUMN IF NOT EXISTS max_participants INT NOT NULL DEFAULT 150");
            DB::execute("ALTER TABLE quiz_rooms ADD COLUMN IF NOT EXISTS max_participants INT NOT NULL DEFAULT 150");
            DB::execute("ALTER TABLE event_registrations ADD COLUMN IF NOT EXISTS sa_override_score DECIMAL(8,2) DEFAULT NULL");
            DB::execute("ALTER TABLE event_registrations ADD COLUMN IF NOT EXISTS sa_override_by VARCHAR(64) DEFAULT NULL");
            DB::execute("ALTER TABLE event_registrations ADD COLUMN IF NOT EXISTS sa_override_at DATETIME DEFAULT NULL");
            DB::execute("ALTER TABLE event_registrations ADD COLUMN IF NOT EXISTS sa_override_note TEXT DEFAULT NULL");
            DB::execute("CREATE TABLE IF NOT EXISTS submission_evaluations (
                _id VARCHAR(64) PRIMARY KEY,
                comp_id VARCHAR(128) NOT NULL,
                registration_id VARCHAR(64) NOT NULL,
                evaluator_id VARCHAR(64) NOT NULL,
                score DECIMAL(8,2) DEFAULT NULL,
                comment TEXT DEFAULT NULL,
                decision VARCHAR(32) DEFAULT '',
                status VARCHAR(16) NOT NULL DEFAULT 'draft',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                finalized_at DATETIME DEFAULT NULL,
                UNIQUE KEY uq_sub_eval (registration_id, evaluator_id),
                KEY idx_sub_eval_comp (comp_id),
                KEY idx_sub_eval_eval (evaluator_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) {
            error_log('ensure_comp_runtime_schema: ' . $e->getMessage());
        }
    }
}
ensure_comp_runtime_schema();

if (!function_exists('comp_effective_window')) {
    /**
     * Return [startTs, endTs] for a competition attempt window, including any
     * Super Admin / creator granted extension minutes. 0 means no limit.
     */
    function comp_effective_window(?array $comp, ?array $reg = null): array {
        if (!$comp) return [0, 0];
        $startTs = !empty($comp['conduct_datetime']) ? (strtotime((string)$comp['conduct_datetime']) ?: 0) : 0;
        $endTs = !empty($comp['end_datetime']) ? (strtotime((string)$comp['end_datetime']) ?: 0) : 0;
        $extMin = max(0, intval($comp['extension_minutes'] ?? 0));
        if ($reg && !empty($reg['quiz_extended_minutes'])) $extMin += max(0, intval($reg['quiz_extended_minutes']));
        if ($endTs > 0 && $extMin > 0) $endTs += $extMin * 60;
        return [$startTs, $endTs];
    }
}

if (!function_exists('ensure_event_reg_id_col')) {
    /**
     * Each participant gets ONE shared registration ID per event. Every competition
     * registration row for the same participant in the same event stores that same ID
     * in event_reg_id (the internal per-competition registration_id stays unique).
     */
    function ensure_event_reg_id_col(): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try { DB::execute("ALTER TABLE event_registrations ADD COLUMN IF NOT EXISTS event_reg_id VARCHAR(64) NOT NULL DEFAULT ''"); } catch (Throwable $e) {}
        try {
            $need = DB::query("SELECT _id, event_id, user_id, registration_id FROM event_registrations WHERE event_reg_id = '' OR event_reg_id IS NULL ORDER BY created_at ASC, _id ASC");
            if ($need) {
                $shared = [];
                foreach ($need as $row) {
                    $k = (string)$row['event_id'] . '|' . (string)$row['user_id'];
                    if (!isset($shared[$k])) {
                        $ex = DB::queryFirst("SELECT event_reg_id FROM event_registrations WHERE event_id = ? AND user_id = ? AND event_reg_id <> '' ORDER BY created_at ASC, _id ASC LIMIT 1", [$row['event_id'], $row['user_id']]);
                        $shared[$k] = ($ex && !empty($ex['event_reg_id'])) ? (string)$ex['event_reg_id'] : (string)$row['registration_id'];
                    }
                    DB::execute("UPDATE event_registrations SET event_reg_id = ? WHERE _id = ?", [$shared[$k], $row['_id']]);
                }
            }
        } catch (Throwable $e) {}
    }
}
ensure_event_reg_id_col();

if (!function_exists('recalc_registration_eval')) {
    /**
     * Recalculate aggregate evaluator score on a registration.
     * Only finalized evaluator scores count. A Super Admin / Founder override,
     * when present, becomes the effective score.
     */
    function recalc_registration_eval(string $registrationId, ?array $comp = null): void {
        $reg = DB::findOne('event_registrations', 'registration_id', $registrationId);
        if (!$reg) return;
        if (!$comp) $comp = DB::findOne('competitions', 'comp_id', $reg['comp_id'] ?? '');
        $isQuiz = in_array((string)($comp['comp_type'] ?? ''), ['quiz', 'group_quiz'], true);
        $rows = DB::query(
            "SELECT * FROM submission_evaluations WHERE registration_id = ? AND status = 'finalized' ORDER BY finalized_at ASC",
            [$registrationId]
        );
        $sum = 0.0; $cnt = 0; $lastBy = ''; $lastAt = null; $lastComment = ''; $lastDecision = '';
        foreach ($rows as $r) {
            $sum += floatval($r['score'] ?? 0);
            $cnt++;
            $lastBy = $r['evaluator_id'] ?? '';
            $lastAt = $r['finalized_at'] ?? null;
            $lastComment = $r['comment'] ?? '';
            $lastDecision = $r['decision'] ?? '';
        }
        $override = $reg['sa_override_score'] ?? null;
        $hasOverride = ($override !== null && $override !== '');
        $upd = [
            'eval_comment'  => $lastComment,
            'eval_decision' => $lastDecision,
            'evaluated_by'  => $lastBy !== '' ? $lastBy : ($reg['evaluated_by'] ?? null),
            'evaluated_at'  => $lastAt ?: ($reg['evaluated_at'] ?? null),
        ];
        if ($hasOverride) {
            // Super Admin / Founder override becomes the effective score.
            $upd['eval_score'] = floatval($override);
        } elseif (!$isQuiz) {
            $upd['eval_score'] = $cnt > 0 ? $sum : null;
        }
        DB::updateOne('event_registrations', $reg['_id'], $upd);
    }
}

if (!function_exists('is_sa_or_founder')) {
    function is_sa_or_founder(array $claims): bool {
        return is_super_admin($claims) || (function_exists('is_founder') && is_founder($claims));
    }
}

if (!function_exists('finalize_competition_rankings')) {
    /**
     * Rank submissions by effective score (SA override > quiz score for quiz comps,
     * else evaluator total), assign result_rank / result_category for the configured
     * number of winners and runners, and store a result snapshot on the competition.
     */
    function finalize_competition_rankings(array $comp, array $claims): array {
        $compId = (string)$comp['comp_id'];
        $isQuiz = in_array((string)($comp['comp_type'] ?? ''), ['quiz', 'group_quiz'], true);
        $isTeam = intval($comp['is_team'] ?? 0) === 1;
        $scoreExpr = $isQuiz
            ? 'COALESCE(sa_override_score, quiz_score, eval_score, 0)'
            : 'COALESCE(sa_override_score, eval_score, quiz_score, 0)';
        $regs = DB::query(
            "SELECT registration_id, user_id, participant_name, team_id, team_name, level, state, institution_name,
                    $scoreExpr AS final_score, quiz_score, eval_score, sa_override_score,
                    COALESCE(quiz_time_taken_ms, quiz_time_taken_sec * 1000, 999999999) AS sort_ms
             FROM event_registrations
             WHERE comp_id = ? AND reg_status = 'confirmed'
             ORDER BY final_score DESC, sort_ms ASC, _id ASC",
            [$compId]
        );
        $winnersCount = max(1, intval($comp['winners_count'] ?? 1));
        $runnersCount = max(0, intval($comp['runners_count'] ?? 2));
        $results = [];
        if ($isTeam) {
            // Rank unique teams (fallback: individual registration as its own group)
            $groups = [];
            foreach ($regs as $r) {
                $key = !empty($r['team_id']) ? ('T:' . $r['team_id']) : ('R:' . $r['registration_id']);
                if (!isset($groups[$key])) {
                    $groups[$key] = [
                        'key' => $key,
                        'team_name' => $r['team_name'] ?: ($r['participant_name'] ?? $r['registration_id']),
                        'score' => floatval($r['final_score'] ?? 0),
                        'sort_ms' => intval($r['sort_ms'] ?? 999999999),
                        'regs' => [],
                    ];
                }
                $groups[$key]['regs'][] = $r['registration_id'];
                // Team score is the highest member score (shared submission)
                if (floatval($r['final_score'] ?? 0) > $groups[$key]['score']) {
                    $groups[$key]['score'] = floatval($r['final_score'] ?? 0);
                }
            }
            $groupList = array_values($groups);
            usort($groupList, function ($a, $b) {
                if ($b['score'] != $a['score']) return $b['score'] <=> $a['score'];
                return $a['sort_ms'] <=> $b['sort_ms'];
            });
            foreach ($groupList as $idx => $g) {
                $rank = $idx + 1;
                $cat = $rank <= $winnersCount ? 'winner' : ($rank <= ($winnersCount + $runnersCount) ? 'runner' : 'participant');
                $results[] = [
                    'rank' => $rank, 'category' => $cat, 'team_name' => $g['team_name'],
                    'registration_id' => $g['regs'][0] ?? '', 'score' => $g['score'],
                    'members' => $g['regs'],
                ];
                foreach ($g['regs'] as $rid) {
                    DB::execute("UPDATE event_registrations SET result_rank = ?, result_category = ? WHERE comp_id = ? AND registration_id = ?", [$rank, $cat, $compId, $rid]);
                }
            }
        } else {
            foreach ($regs as $idx => $r) {
                $rank = $idx + 1;
                $cat = $rank <= $winnersCount ? 'winner' : ($rank <= ($winnersCount + $runnersCount) ? 'runner' : 'participant');
                $results[] = [
                    'rank' => $rank, 'category' => $cat,
                    'registration_id' => $r['registration_id'],
                    'participant_name' => $r['participant_name'] ?? '',
                    'score' => floatval($r['final_score'] ?? 0),
                ];
                DB::execute("UPDATE event_registrations SET result_rank = ?, result_category = ? WHERE comp_id = ? AND registration_id = ?", [$rank, $cat, $compId, $r['registration_id']]);
            }
        }
        DB::updateOne('competitions', $comp['_id'], ['results' => json_encode($results)]);
        return $results;
    }
}

// ── EVENT NOTICES & REGISTRATION PROFILE HELPERS ─────────────
if (!function_exists('ensure_event_notices_table')) {
    function ensure_event_notices_table(): void {
        static $done = false;
        if ($done) return;
        $done = true;
        DB::execute("CREATE TABLE IF NOT EXISTS event_notices (
            _id VARCHAR(64) PRIMARY KEY,
            event_id VARCHAR(64) NOT NULL,
            title VARCHAR(255) NOT NULL,
            body TEXT NULL,
            document VARCHAR(255) DEFAULT '',
            document_name VARCHAR(255) DEFAULT '',
            created_by VARCHAR(64) DEFAULT '',
            created_by_name VARCHAR(255) DEFAULT '',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            KEY idx_event (event_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}
function event_notices_for(string $eventId): array {
    ensure_event_notices_table();
    $rows = DB::query("SELECT * FROM event_notices WHERE event_id = ? ORDER BY created_at DESC, _id DESC", [$eventId]);
    return array_map(fn($n) => [
        'id' => $n['_id'], 'event_id' => $n['event_id'], 'title' => $n['title'] ?? '', 'body' => $n['body'] ?? '',
        'document' => $n['document'] ?? '',
        'document_url' => !empty($n['document']) ? ('/backend-php/uploads/notices/' . rawurlencode($n['document'])) : '',
        'document_name' => $n['document_name'] ?? '', 'created_by_name' => $n['created_by_name'] ?? '',
        'created_at' => $n['created_at'] ?? '',
    ], $rows);
}
function event_can_manage(array $claims, array $event): bool {
    if (is_super_admin($claims)) return true;
    if (($event['created_by'] ?? '') === ($claims['sub'] ?? '')) return true;
    $ed = is_array($event['editor_ids'] ?? null) ? $event['editor_ids'] : (json_decode((string)($event['editor_ids'] ?? '[]'), true) ?: []);
    return in_array($claims['sub'] ?? '', $ed, true);
}
function event_registration_profile(string $userId): array {
    $u = DB::findById('users', $userId) ?: [];
    $prof = DB::queryFirst("SELECT * FROM user_profiles WHERE user_id = ?", [$userId]) ?: [];
    $email = strtolower((string)($u['email'] ?? ''));
    $sm = $email !== '' ? DB::queryFirst("SELECT * FROM student_members WHERE LOWER(email) = ? LIMIT 1", [$email]) : null;
    $pm = (!$sm && $email !== '') ? DB::queryFirst("SELECT * FROM primary_members WHERE LOWER(email) = ? LIMIT 1", [$email]) : null;
    $linked = $sm ?: ($pm ?: []);
    $pick = function (...$vals) { foreach ($vals as $v) { if ($v !== null && trim((string)$v) !== '') return trim((string)$v); } return ''; };
    return [
        'name' => $pick($u['name'] ?? '', $linked['fullname'] ?? ''),
        'email' => (string)($u['email'] ?? ''),
        'mobile' => $pick($u['mobile'] ?? '', $linked['mobile'] ?? ''),
        'state' => $pick($u['state'] ?? '', $linked['state'] ?? ''),
        'district' => $pick($u['district'] ?? '', $linked['district'] ?? ''),
        'institution' => $pick($u['institution'] ?? '', $linked['institution'] ?? ''),
        'dob' => $pick($prof['dob'] ?? '', $linked['dob'] ?? ''),
    ];
}
if (!function_exists('notify_ranked_awards_for_comp')) {
    /** Create awards for published winners/runners and ask them to upload a photo. */
    function notify_ranked_awards_for_comp(array $comp, array $claims, string $compId): void {
        $regs = DB::query("SELECT * FROM event_registrations WHERE comp_id = ? AND reg_status = 'confirmed' AND result_category IN ('winner','runner') ORDER BY result_rank ASC", [$compId]);
        if (!$regs) return;
        $existing = DB::findMany('awards', null, null, ['comp_id' => $compId]);
        $has = [];
        foreach ($existing as $a) {
            $k = strtolower(trim((string)($a['user_id'] ?? ''))) ?: strtolower(trim((string)($a['email'] ?? '')));
            if ($k !== '') $has[$k] = true;
        }
        $isTeam = intval($comp['is_team'] ?? 0) === 1 && ($comp['comp_type'] ?? '') !== 'group_quiz';
        foreach ($regs as $r) {
            $uid = (string)($r['user_id'] ?? '');
            $email = strtolower(trim((string)($r['participant_email'] ?? '')));
            $k = $uid !== '' ? $uid : $email;
            if ($k === '' || isset($has[$k])) continue;
            $award = DB::insert('awards', [
                'comp_id' => $compId,
                'user_id' => $uid,
                'name' => mb_substr((string)($r['participant_name'] ?? ''), 0, 120),
                'email' => $email,
                'category' => !empty($r['level']) ? ('Level-' . $r['level']) : '',
                'position' => intval($r['result_rank'] ?? 1),
                'award_type' => ($r['result_category'] ?? 'winner') === 'runner' ? 'runner' : 'winner',
                'team_name' => $isTeam ? (string)($r['team_name'] ?? '') : '',
                'team_id' => $isTeam ? (string)($r['team_id'] ?? '') : '',
                'declared_by' => (string)($claims['sub'] ?? ''),
                'declared_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
            $has[$k] = true;
            $user = $uid !== '' ? DB::findById('users', $uid) : ($email !== '' ? DB::queryFirst("SELECT * FROM users WHERE LOWER(email) = ?", [$email]) : null);
            try { send_blind_award_photo_request($award, $user, true); } catch (Throwable $e) {}
        }
    }
}

// ─────────────────────────────────────────────────────────────
// EVENT ROUTES
// ─────────────────────────────────────────────────────────────

// ── CREATE EVENT (any org_member; pending superadmin approval) ─
if ($path === '/events' && $method === 'POST') {
    $claims = require_permission('events.create');
    $data = get_request_data();
    $missing = validate_required($data, ['title', 'event_code', 'description']);
    if ($missing)
        err('Missing: ' . implode(', ', $missing));

    $eventCode = strtoupper(preg_replace('/[^A-Z0-9]/i', '', trim($data['event_code'])));
    if (strlen($eventCode) < 2 || strlen($eventCode) > 10) {
        err('Event code must be 2-10 alphanumeric characters.');
    }

    // Uniqueness check
    if (DB::findOne('events', 'event_code', $eventCode)) {
        err("Event code '$eventCode' is already taken. Please choose a different code.");
    }

    $year = date('Y');
    $eventId = 'AISU' . $eventCode . $year;

    // Handle logo upload (validate format & <= 5 MB)
    $logo = save_validated_event_logo($_FILES['logo'] ?? null);

    $encJson = function ($v, $default) {
        if (is_string($v)) {
            $decoded = json_decode($v, true);
            if ($decoded !== null) return json_encode($decoded);
        }
        return json_encode($v ?? $default);
    };

    $isSA = is_super_admin($claims);
    $evRank = ['village'=>0,'institutional'=>1,'mandal'=>2,'divisional'=>3,'district'=>3,'zonal'=>4,'state'=>4,'regional'=>5,'national'=>5,'founder'=>10];
    $actorLvl = strtolower((string)($claims['designation_level'] ?? ($isSA ? 'national' : 'institutional')));
    $actorRank = $isSA ? 10 : ($evRank[$actorLvl] ?? 1);
    $targetOrgLvl = strtolower(trim((string)($data['target_org_level'] ?? '')));
    if (!$isSA && $targetOrgLvl !== '' && ($evRank[$targetOrgLvl] ?? 1) > $actorRank) {
        err("You cannot create an event targeting '$targetOrgLvl' level above your assigned '$actorLvl' hierarchy.", 403);
    }
    $evState = $isSA ? trim((string)($data['state'] ?? '')) : trim((string)($data['state'] ?? ($claims['state'] ?? '')));
    $evDistrict = $isSA ? trim((string)($data['district'] ?? '')) : trim((string)($data['district'] ?? ($claims['district'] ?? '')));
    if (!$isSA && !empty($claims['state']) && $evState !== '' && strcasecmp($evState, (string)$claims['state']) !== 0) {
        err('You cannot create an event outside your assigned State jurisdiction.', 403);
    }
    if (!$isSA && in_array($actorLvl, ['district','divisional','mandal','village','institutional'], true) && !empty($claims['district']) && $evDistrict !== '' && strcasecmp($evDistrict, (string)$claims['district']) !== 0) {
        err('You cannot create an event outside your assigned District jurisdiction.', 403);
    }
    $doc = DB::insert('events', [
        'event_id' => $eventId,
        'event_code' => $eventCode,
        'title' => trim($data['title']),
        'description' => $data['description'] ?? '',
        'logo' => $logo,
        'levels' => $encJson($data['levels'] ?? null, ['Level-1: 6th to 12th', 'Level-2: Above 12th (UG & PG)']),
        'level_config' => $encJson($data['level_config'] ?? null, []),
        'target_org_level' => $targetOrgLvl ?: ($isSA ? 'national' : $actorLvl),
        'registration_start' => !empty($data['registration_start']) ? $data['registration_start'] : null,
        'registration_end' => !empty($data['registration_end']) ? $data['registration_end'] : null,
        'event_date' => !empty($data['event_date']) ? $data['event_date'] : null,
        'timezone' => $data['timezone'] ?? 'Asia/Kolkata',
        'is_free' => intval($data['is_free'] ?? 1),
        'fee_amount' => floatval($data['fee_amount'] ?? 0),
        'referral_commission_pct' => max(0, min(100, floatval($data['referral_commission_pct'] ?? 0))),
        'referral_commission_approved' => $isSA ? 1 : 0,
        'max_competitions_per_participant' => max(1, intval($data['max_competitions_per_participant'] ?? 3)),
        'participant_instructions' => $data['participant_instructions'] ?? '',
        'whatsapp_links' => $encJson($data['whatsapp_links'] ?? null, []),
        'state' => $evState,
        'district' => $evDistrict,
        'mandal' => trim((string)($data['mandal'] ?? ($claims['mandal'] ?? ''))),
        'village' => trim((string)($data['village'] ?? ($claims['village'] ?? ''))),
        'institution' => trim((string)($data['institution'] ?? ($claims['institution'] ?? ''))),
        'status' => $isSA ? 'active' : 'pending',
        'created_by' => $claims['sub'],
        'created_by_name' => $claims['name'],
        'approved_by' => $isSA ? $claims['sub'] : null,
        'approved_by_name' => $isSA ? ($claims['name'] ?? '') : '',
        'approved_at' => $isSA ? gmdate('Y-m-d\TH:i:s\Z') : null,
        'viewer_ids' => json_encode([]),
        'editor_ids' => json_encode([$claims['sub']]),
    ]);

    audit_log('create_event', 'events', $doc['_id'], "Event: $eventId", $claims);
    ok(
        ['event_id' => $eventId, 'id' => $doc['_id'], 'status' => $isSA ? 'active' : 'pending'],
        $isSA ? "Event created and published with ID '$eventId'." : "Event created with ID '$eventId'. Awaiting superadmin approval.",
        201
    );
}

// ── LIST EVENTS ────────────────────────────────────────────────
if ($path === '/events' && $method === 'GET') {
    $status = $_GET['status'] ?? 'active';
    $all = DB::findAll('events');

    // Public: only show approved/active events
    $authHeader = getallheaders()['Authorization'] ?? getallheaders()['authorization'] ?? '';
    $isAuth = (bool) preg_match('/^Bearer\s+/i', $authHeader);

    if ($isAuth) {
        $claims = require_auth();
        if (($claims['role'] ?? '') === 'evaluator') {
            $userId = $claims['sub'];
            $assigned = DB::query("SELECT DISTINCT event_id FROM event_evaluators WHERE user_id = ?", [$userId]);
            $assignedEvIds = array_column($assigned, 'event_id');
            $all = array_values(array_filter($all, fn($e) => in_array($e['event_id'] ?? '', $assignedEvIds)));
        } elseif (!is_super_admin($claims)) {
            // org_member sees: all approved + their own pending
            $userId = $claims['sub'];
            $all = array_values(array_filter($all, function ($e) use ($userId, $status) {
                if ($e['status'] === 'approved' || $e['status'] === 'active')
                    return true;
                // own pending events
                if ($e['created_by'] === $userId)
                    return true;
                // assigned editor/viewer
                $editors = is_array($e['editor_ids'] ?? null) ? $e['editor_ids'] : (json_decode($e['editor_ids'] ?? '[]', true) ?: []);
                $viewers = is_array($e['viewer_ids'] ?? null) ? $e['viewer_ids'] : (json_decode($e['viewer_ids'] ?? '[]', true) ?: []);
                return in_array($userId, $editors) || in_array($userId, $viewers);
            }));
        }
    } else {
        $nowTs = time();
        $all = array_values(array_filter($all, function($e) use ($nowTs) {
            if (!in_array($e['status'], ['approved', 'active'])) return false;
            if (isset($e['is_public']) && intval($e['is_public']) === 0) return false;
            if (!empty($e['publish_at']) && strtotime($e['publish_at']) > $nowTs) return false;
            if (!empty($e['unpublish_at']) && strtotime($e['unpublish_at']) <= $nowTs) return false;
            return true;
        }));
    }
    if (isset($_GET['public']) && $_GET['public'] == '1') {
        $nowTs = time();
        $all = array_values(array_filter($all, function($e) use ($nowTs) {
            if (isset($e['is_public']) && intval($e['is_public']) === 0) return false;
            if (!empty($e['publish_at']) && strtotime($e['publish_at']) > $nowTs) return false;
            if (!empty($e['unpublish_at']) && strtotime($e['unpublish_at']) <= $nowTs) return false;
            return true;
        }));
    }

    if ($status !== 'all') {
        if ($status === 'approved') {
            $all = array_values(array_filter($all, fn($e) => in_array($e['status'] ?? '', ['approved', 'active'])));
        } else {
            $all = array_values(array_filter($all, fn($e) => ($e['status'] ?? '') === $status));
        }
    }

    // Attach approved competition cards (no answer keys) for every caller
    $all = array_map(function ($e) {
        $comps = DB::query(
            "SELECT comp_id, title, description, comp_type, levels, conduct_datetime, end_datetime, tentative_result_date,
                    team_formation_start, team_formation_end, is_team, team_size_min, team_size_max,
                    is_free, fee_amount, time_limit_minutes, max_score, status, approval_status, result_status,
                    winners_count, runners_count, quiz_room_code
             FROM competitions WHERE event_id = ? AND COALESCE(approval_status, 'approved') = 'approved'
             ORDER BY conduct_datetime ASC, created_at ASC",
            [$e['event_id'] ?? '']
        );
        // Public callers see only the date of each competition; logged-in participants see the full quiz schedule in My Account.
        $comps = array_map(function ($c) use ($isAuth) {
            $c['conduct_date'] = !empty($c['conduct_datetime']) ? substr((string)$c['conduct_datetime'], 0, 10) : '';
            $c['schedule_start'] = (string)($c['conduct_datetime'] ?? '');
            $c['schedule_end'] = (string)($c['end_datetime'] ?? '');
            if (!$isAuth) {
                $c['conduct_datetime'] = '';
                $c['end_datetime'] = '';
                $c['quiz_room_code'] = '';
            }
            return $c;
        }, $comps);
        $e['competitions'] = $comps;
        $e['notices'] = event_notices_for($e['event_id'] ?? '');
        return $e;
    }, $all);
    if (!$isAuth) {
        $all = array_map(function ($e) {
            unset($e['org_qr_image'], $e['viewer_ids'], $e['editor_ids']);
            return $e;
        }, $all);
    }

    ok($all);
}

// ── EVENTS & COMPETITIONS ANALYTICS (SA: all; Org: own/accessible) ─
if ($path === '/events/analytics' && $method === 'GET') {
    $claims = require_role('super_admin', 'org_member');
    $isSA = is_super_admin($claims);
    $uid = (string)($claims['sub'] ?? '');
    $allEv = DB::findAll('events');
    $events = $isSA ? $allEv : array_values(array_filter($allEv, function ($e) use ($uid) {
        $ed = is_array($e['editor_ids'] ?? null) ? $e['editor_ids'] : (json_decode((string)($e['editor_ids'] ?? '[]'), true) ?: []);
        return ($e['created_by'] ?? '') === $uid || in_array($uid, $ed, true);
    }));
    $eventFilter = trim((string)($_GET['event_id'] ?? ''));
    $fromFilter = trim((string)($_GET['from'] ?? ''));
    $toFilter = trim((string)($_GET['to'] ?? ''));
    $stateFilter = trim((string)($_GET['state'] ?? ''));
    $typeFilter = trim((string)($_GET['comp_type'] ?? ''));
    $searchFilter = strtolower(trim((string)($_GET['search'] ?? '')));
    if ($eventFilter !== '') {
        $events = array_values(array_filter($events, fn($e) => ($e['event_id'] ?? '') === $eventFilter));
    }
    $evIds = array_column($events, 'event_id');
    $comps = empty($evIds) ? [] : DB::query("SELECT * FROM competitions WHERE event_id IN (" . implode(',', array_fill(0, count($evIds), '?')) . ")", $evIds);
    $regs  = empty($evIds) ? [] : DB::query("SELECT * FROM event_registrations WHERE event_id IN (" . implode(',', array_fill(0, count($evIds), '?')) . ")", $evIds);
    if ($typeFilter !== '') {
        $filteredCompIds = [];
        foreach ($comps as $c) { if (strcasecmp((string)($c['comp_type'] ?? ''), $typeFilter) === 0) $filteredCompIds[$c['comp_id']] = true; }
        $comps = array_values(array_filter($comps, fn($c) => isset($filteredCompIds[$c['comp_id']])));
        $regs = array_values(array_filter($regs, fn($r) => isset($filteredCompIds[$r['comp_id'] ?? ''])));
    }
    if ($stateFilter !== '') {
        $regs = array_values(array_filter($regs, fn($r) => strcasecmp(trim((string)($r['state'] ?? '')), $stateFilter) === 0));
    }
    if ($fromFilter !== '' || $toFilter !== '') {
        $regs = array_values(array_filter($regs, function ($r) use ($fromFilter, $toFilter) {
            $d = substr((string)($r['created_at'] ?? ''), 0, 10);
            if ($d === '') return true;
            if ($fromFilter !== '' && $d < $fromFilter) return false;
            if ($toFilter !== '' && $d > $toFilter) return false;
            return true;
        }));
    }
    if ($searchFilter !== '') {
        $regs = array_values(array_filter($regs, function ($r) use ($searchFilter) {
            $hay = strtolower(($r['participant_name'] ?? '') . ' ' . ($r['participant_email'] ?? '') . ' ' . ($r['institution_name'] ?? '') . ' ' . ($r['registration_id'] ?? ''));
            return strpos($hay, $searchFilter) !== false;
        }));
    }

    // A participant who registered for multiple competitions in one event is ONE participant.
    $sharedKey = function ($r): string {
        $er = trim((string)($r['event_reg_id'] ?? ''));
        if ($er !== '') return 'E:' . (string)($r['event_id'] ?? '') . '|' . $er;
        $uid = trim((string)($r['user_id'] ?? ''));
        if ($uid !== '') return 'E:' . (string)($r['event_id'] ?? '') . '|U:' . $uid;
        return 'R:' . (string)($r['registration_id'] ?? '');
    };
    $byState = []; $byType = []; $byStatus = []; $byDay = []; $byCollege = [];
    $seenAll = []; $seenConf = []; $seenPaid = []; $seenState = []; $seenCollege = []; $seenDay = [];
    $paidCount = 0; $revenue = 0.0; $quizSubmitted = 0; $tabFlagged = 0; $scoreSum = 0.0; $scoreCnt = 0;
    $tabSeen = [];
    foreach ($comps as $c) {
        $t = (string)($c['comp_type'] ?? 'other');
        $byType[$t] = ($byType[$t] ?? 0) + 1;
        $rs = (string)($c['result_status'] ?? 'pending');
        $byStatus[$rs] = ($byStatus[$rs] ?? 0) + 1;
    }
    foreach ($regs as $r) {
        $uk = $sharedKey($r);
        $seenAll[$uk] = true;
        if (($r['reg_status'] ?? '') === 'confirmed') $seenConf[$uk] = true;
        if (intval($r['is_free'] ?? 1) === 0 && ($r['payment_status'] ?? '') === 'verified' && !isset($seenPaid[$uk])) {
            $seenPaid[$uk] = true;
            $paidCount++;
            $revenue += floatval($r['amount'] ?? 0);
        }
        $st = trim((string)($r['state'] ?? '')) ?: 'Unspecified';
        $seenState[$st][$uk] = true;
        $col = trim((string)($r['institution_name'] ?? '')) ?: 'Unspecified';
        $seenCollege[$col][$uk] = true;
        $day = substr((string)($r['created_at'] ?? ''), 0, 10);
        if ($day !== '') $seenDay[$day][$uk] = true;
        if (!empty($r['quiz_submitted_at'])) {
            $quizSubmitted++;
            if ($r['quiz_score'] !== null) { $scoreSum += floatval($r['quiz_score']); $scoreCnt++; }
        }
        if (intval($r['quiz_tab_switches'] ?? 0) > 0 || intval($r['quiz_disqualified'] ?? 0) === 1) $tabSeen[$uk . '|' . (string)($r['comp_id'] ?? '')] = true;
    }
    foreach ($seenState as $st => $set) $byState[$st] = count($set);
    foreach ($seenCollege as $col => $set) $byCollege[$col] = count($set);
    foreach ($seenDay as $day => $set) $byDay[$day] = count($set);
    $tabFlagged = count($tabSeen);
    arsort($byState); arsort($byCollege); ksort($byDay);
    ok([
        'kpis' => [
            'total_events'       => count($events),
            'total_competitions' => count($comps),
            'total_registrations'=> count($seenAll),
            'confirmed_regs'     => count($seenConf),
            'paid_registrations' => $paidCount,
            'total_revenue'      => round($revenue, 2),
            'quiz_submitted'     => $quizSubmitted,
            'avg_quiz_score'     => $scoreCnt > 0 ? round($scoreSum / $scoreCnt, 2) : null,
            'flagged_attempts'   => $tabFlagged,
        ],
        'by_comp_type'     => $byType,
        'by_result_status' => $byStatus,
        'by_state'         => array_slice($byState, 0, 15, true),
        'top_institutions' => array_slice($byCollege, 0, 10, true),
        'daily_regs'       => $byDay,
        'events'           => array_map(fn($e) => ['event_id' => $e['event_id'] ?? '', 'title' => $e['title'] ?? ''], $events),
        'states'           => array_values(array_unique(array_filter(array_map(fn($r) => trim((string)($r['state'] ?? '')), $regs)))),
    ]);
}

// ── GET EVENT ──────────────────────────────────────────────────
if (preg_match('#^/events/([^/]+)$#', $path, $m) && $m[1] !== 'my-registrations' && $m[1] !== 'my-evaluations' && $method === 'GET') {
    $eventId = $m[1];
    $event = DB::findOne('events', 'event_id', $eventId)
        ?? DB::findById('events', $eventId);
    if (!$event)
        err('Event not found', 404);

    // Check access
    $authHeader = getallheaders()['Authorization'] ?? getallheaders()['authorization'] ?? '';
    if (preg_match('/^Bearer\s+/i', $authHeader)) {
        $claims = require_auth();
        if (!is_super_admin($claims)) {
            $userId = $claims['sub'];
            $editors = is_array($event['editor_ids'] ?? null) ? $event['editor_ids'] : (json_decode($event['editor_ids'] ?? '[]', true) ?: []);
            $viewers = is_array($event['viewer_ids'] ?? null) ? $event['viewer_ids'] : (json_decode($event['viewer_ids'] ?? '[]', true) ?: []);
            $hasAccess = $event['created_by'] === $userId
                || in_array($userId, $editors)
                || in_array($userId, $viewers)
                || in_array($event['status'], ['approved', 'active']);
            if (!$hasAccess)
                err('Access denied', 403);
        }
    } else {
        if (!in_array($event['status'], ['approved', 'active']))
            err('Event not found', 404);
        unset($event['org_qr_image'], $event['viewer_ids'], $event['editor_ids']);
    }

    // Attach competitions
    $comps = DB::query("SELECT * FROM competitions WHERE event_id = ?", [$event['event_id']]);
    // Strip questions (answer keys) unless caller is Super Admin, event creator, or assigned editor
    $canSeeQuestions = false;
    $evClaims = null;
    $authHeader2 = getallheaders()['Authorization'] ?? getallheaders()['authorization'] ?? '';
    if (preg_match('/^Bearer\s+/i', $authHeader2)) {
        try {
            $evClaims = require_auth();
            $rawEd2 = $event['editor_ids'] ?? [];
            $ed2 = is_array($rawEd2) ? $rawEd2 : (json_decode($rawEd2 ?: '[]', true) ?: []);
            $canSeeQuestions = is_super_admin($evClaims)
                || ($event['created_by'] ?? '') === ($evClaims['sub'] ?? '')
                || in_array($evClaims['sub'] ?? '', $ed2, true);
        } catch (Throwable $e) {
            $canSeeQuestions = false;
        }
    }
    $isAuthedCaller = !empty($authHeader) && preg_match('/^Bearer\s+/i', $authHeader);
    $comps = array_map(function ($c) use ($canSeeQuestions, $isAuthedCaller) {
        if (!$canSeeQuestions) unset($c['questions']);
        $c['conduct_date'] = !empty($c['conduct_datetime']) ? substr((string)$c['conduct_datetime'], 0, 10) : '';
        $c['schedule_start'] = (string)($c['conduct_datetime'] ?? '');
        $c['schedule_end'] = (string)($c['end_datetime'] ?? '');
        if (!$isAuthedCaller) { $c['conduct_datetime'] = ''; $c['end_datetime'] = ''; $c['quiz_room_code'] = ''; }
        return $c;
    }, $comps);
    $event['competitions'] = $comps;
    $event['notices'] = event_notices_for($event['event_id']);

    // Participant-specific helpers for the registration UI (quota, student free benefit)
    $viewerId = $evClaims['sub'] ?? '';
    $event['max_competitions_per_participant'] = intval($event['max_competitions_per_participant'] ?? 1);
    $event['viewer_student_valid'] = false;
    $event['my_registrations'] = [];
    if ($viewerId !== '') {
        $vUser = DB::findById('users', $viewerId);
        if ($vUser && ($vUser['role'] ?? '') === 'student') {
            $sr = DB::findOne('student_members', 'user_id', $viewerId);
            if ($sr && ($sr['status'] ?? '') === 'approved' && (empty($sr['expiry_date']) || strtotime((string)$sr['expiry_date']) > time())) {
                $event['viewer_student_valid'] = true;
            }
        }
        $mine = DB::query(
            "SELECT registration_id, event_reg_id, comp_id, level, reg_status, team_id, team_name, team_status, payment_status, amount, is_free
             FROM event_registrations WHERE event_id = ? AND user_id = ? AND reg_status != 'cancelled'",
            [$event['event_id'], $viewerId]
        );
        $event['my_registrations'] = $mine;
    }

    ok($event);
}

// ── SUPERADMIN: TOGGLE / SCHEDULE PUBLIC VISIBILITY ────────────
if (preg_match('#^/events/([^/]+)/visibility$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    $event = DB::findOne('events', 'event_id', $m[1]) ?? DB::findById('events', $m[1]);
    if (!$event) err('Event not found', 404);
    $data = get_request_data();
    $upd = [
        'is_public'    => isset($data['is_public']) ? (intval($data['is_public']) ? 1 : 0) : (intval($event['is_public'] ?? 1) ? 0 : 1),
        'publish_at'   => !empty($data['publish_at']) ? trim($data['publish_at']) : null,
        'unpublish_at' => !empty($data['unpublish_at']) ? trim($data['unpublish_at']) : null,
    ];
    DB::updateOne('events', $event['_id'], $upd);
    audit_log('visibility_event', 'events', $event['_id'], json_encode($upd), $claims);
    ok($upd, $upd['is_public'] ? 'Event is now Public.' : 'Event is now Private.');
}

// ── SUPERADMIN: APPROVE EVENT ─────────────────────────────────
if (preg_match('#^/events/([^/]+)/approve$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    $eventId = $m[1];
    $event = DB::findOne('events', 'event_id', $eventId) ?? DB::findById('events', $eventId);
    if (!$event)
        err('Event not found', 404);
    if ($event['status'] !== 'pending')
        err('Event is not pending');

    $now = gmdate('Y-m-d\TH:i:s\Z');
    DB::updateOne('events', $event['_id'], [
        'status' => 'active',
        'referral_commission_approved' => 1,
        'approved_by' => $claims['sub'],
        'approved_by_name' => $claims['name'],
        'approved_at' => $now,
    ]);
    audit_log('approve_event', 'events', $event['_id'], "Event: {$event['event_id']}", $claims);
    $notified = 0;
    try {
        require_once __DIR__ . '/../email_service.php';
        $notified = send_event_announcement_email($event);
    } catch (Throwable $e) {
    }
    ok(['notified_count' => $notified], "Event '{$event['title']}' approved and now active. Notified $notified recipients.");
}

// ── SUPERADMIN: REJECT EVENT ───────────────────────────────────
if (preg_match('#^/events/([^/]+)/reject$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $reason = trim($data['reason'] ?? '');
    if (!$reason)
        err('Rejection reason required');
    $eventId = $m[1];
    $event = DB::findOne('events', 'event_id', $eventId) ?? DB::findById('events', $eventId);
    if (!$event)
        err('Event not found', 404);

    DB::updateOne('events', $event['_id'], [
        'status' => 'rejected',
        'approved_by' => $claims['sub'],
        'approved_by_name' => $claims['name'],
        'approved_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'rejection_reason' => $reason,
    ]);
    log_approval_audit('event', $event['_id'], 'rejected', $claims, $reason);
    ok(null, 'Event rejected.');
}

// ── SUPERADMIN: REQUEST CHANGES ON EVENT ───────────────────────
if (preg_match('#^/events/([^/]+)/request-changes$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $note = trim((string)($data['note'] ?? $data['reason'] ?? ''));
    if ($note === '') err('Modification note required.');
    $eventId = $m[1];
    $event = DB::findOne('events', 'event_id', $eventId) ?? DB::findById('events', $eventId);
    if (!$event) err('Event not found', 404);
    DB::updateOne('events', $event['_id'], [
        'status' => 'changes_requested',
        'changes_requested_note' => $note,
    ]);
    log_approval_audit('event', $event['_id'], 'changes_requested', $claims, $note);
    ok(null, 'Modifications requested for event.');
}

// ── UPDATE EVENT (creator or editor or superadmin) ─────────────
if (preg_match('#^/events/([^/]+)$#', $path, $m) && ($method === 'PUT' || ($method === 'POST' && strtoupper((string)($_POST['_method'] ?? $_GET['_method'] ?? '')) === 'PUT'))) {
    $claims = require_auth();
    $eventId = $m[1];
    $event = DB::findOne('events', 'event_id', $eventId) ?? DB::findById('events', $eventId);
    if (!$event)
        err('Event not found', 404);

    $userId = $claims['sub'];
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    $hasEdit = is_super_admin($claims) || $event['created_by'] === $userId || in_array($userId, $editors);
    if (!$hasEdit)
        err('Access denied', 403);

    $data = get_request_data();
    $allowed = [
        'title',
        'description',
        'registration_start',
        'registration_end',
        'event_date',
        'timezone',
        'is_free',
        'fee_amount',
        'referral_commission_pct',
        'max_competitions_per_participant',
        'participant_instructions',
        'whatsapp_links',
        'levels',
        'level_config',
        'target_org_level',
        'state',
        'district',
        'mandal',
        'village',
        'institution'
    ];
    // Superadmin can also update org_qr_image, viewer_ids, editor_ids, status
    if (is_super_admin($claims)) {
        $allowed[] = 'org_qr_image';
        $allowed[] = 'viewer_ids';
        $allowed[] = 'editor_ids';
        $allowed[] = 'status';
    }

    if (!is_super_admin($claims)) {
        $evRank = ['village'=>0,'institutional'=>1,'mandal'=>2,'divisional'=>3,'district'=>3,'zonal'=>4,'state'=>4,'regional'=>5,'national'=>5,'founder'=>10];
        $actorLvl = strtolower((string)($claims['designation_level'] ?? 'institutional'));
        $actorRank = $evRank[$actorLvl] ?? 1;
        if (!empty($data['target_org_level']) && ($evRank[strtolower(trim((string)$data['target_org_level']))] ?? 1) > $actorRank) {
            err("You cannot target an organizational level above your assigned '$actorLvl' hierarchy.", 403);
        }
        if (!empty($claims['state']) && isset($data['state']) && trim((string)$data['state']) !== '' && strcasecmp(trim((string)$data['state']), (string)$claims['state']) !== 0) {
            err('You cannot change event state outside your assigned jurisdiction.', 403);
        }
    }

    $update = [];
    foreach ($allowed as $f) {
        if (array_key_exists($f, $data)) {
            $val = is_array($data[$f]) ? json_encode($data[$f]) : $data[$f];
            if (in_array($f, ['registration_start', 'registration_end', 'event_date'], true)) {
                $val = trim((string)$val);
                if ($val === '') $val = null;
            }
            $update[$f] = $val;
        }
    }
    if (!empty($data['remove_logo']) && $data['remove_logo'] !== '0') {
        $update['logo'] = '';
    }
    if (!empty($_FILES['logo']['tmp_name'])) {
        $update['logo'] = save_validated_event_logo($_FILES['logo']);
    }
    if (is_super_admin($claims) && !empty($_FILES['org_qr_image']['tmp_name'])) {
        $qrFile = save_upload($_FILES['org_qr_image'], 'gallery');
        if ($qrFile) $update['org_qr_image'] = $qrFile;
    }
    if (!is_super_admin($claims) && in_array($event['status'] ?? '', ['changes_requested', 'rejected', 'draft'], true)) {
        $update['status'] = 'pending';
    }
    if ($update)
        DB::updateOne('events', $event['_id'], $update);
    ok(['logo' => $update['logo'] ?? ($event['logo'] ?? '')], 'Event updated.');
}

// ── DELETE EVENT (superadmin only) ─────────────────────────────
if (preg_match('#^/events/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_super_admin();
    $event = DB::findOne('events', 'event_id', $m[1]) ?? DB::findById('events', $m[1]);
    if (!$event)
        err('Event not found', 404);
    DB::execute("DELETE FROM competitions WHERE event_id = ?", [$event['event_id']]);
    DB::deleteOne('events', $event['_id']);
    audit_log('delete_event', 'events', $event['_id'], "Deleted event: {$event['event_id']}", $claims);
    ok(null, 'Event and its competitions deleted.');
}

// ─────────────────────────────────────────────────────────────
// COMPETITION ROUTES
// ─────────────────────────────────────────────────────────────

// ── CREATE COMPETITION ──────────────────────────────────────────
if (($path === '/competitions' || preg_match('#^/events/([^/]+)/competitions$#', $path, $evMatch)) && $method === 'POST') {
    $claims = require_auth();
    $data = get_request_data();
    if (!empty($evMatch[1]) && empty($data['event_id'])) {
        $data['event_id'] = $evMatch[1];
    }
    $missing = validate_required($data, ['event_id', 'comp_type', 'title']);
    if ($missing)
        err('Missing: ' . implode(', ', $missing));

    $eventId = $data['event_id'];
    $event = DB::findOne('events', 'event_id', $eventId) ?? DB::findById('events', $eventId);
    if (!$event)
        err('Event not found', 404);

    // Only creator/editor/superadmin can add competitions
    $userId = $claims['sub'];
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    $hasEdit = is_super_admin($claims) || $event['created_by'] === $userId || in_array($userId, $editors);
    if (!$hasEdit)
        err('Access denied', 403);

    $compType = strtolower(trim($data['comp_type']));
    $typeCode = COMP_TYPE_CODES[$compType] ?? 'ot';
    $evCode = $event['event_code'];
    $year = date('Y');
    $seqKey = "comp_{$evCode}_{$year}_{$typeCode}";
    $serial = DB::nextSequence($seqKey);
    $compId = 'AISU' . $evCode . $year . strtoupper($typeCode) . str_pad($serial, 2, '0', STR_PAD_LEFT);

    $isSA = is_super_admin($claims);
    // Normalise the competition level: the level selector gives e.g. "Level-2: Above 12th (UG & PG)".
    $lvlIn = $data['levels'] ?? null;
    if (is_string($lvlIn)) {
        $lvlDec = json_decode($lvlIn, true);
        $lvlIn = is_array($lvlDec) ? $lvlDec : ($lvlIn !== '' ? [$lvlIn] : []);
    }
    if (!is_array($lvlIn)) $lvlIn = [];
    $lvlIn = array_values(array_filter(array_map(fn($x) => trim((string)$x), $lvlIn), fn($x) => $x !== ''));
    if (!$lvlIn && !empty($data['target_level'])) $lvlIn = [trim((string)$data['target_level'])];
    if (!$lvlIn) $lvlIn = ['Level-1'];
    // Fee rule: a paid event has one event fee. A competition in that event has no separate fee.
    $eventIsPaid = intval($event['is_free'] ?? 1) === 0 && floatval($event['fee_amount'] ?? 0) > 0;
    $compIsFree = $eventIsPaid ? 0 : intval($data['is_free'] ?? ($event['is_free'] ?? 1));
    $compFeeAmt = $eventIsPaid ? floatval($event['fee_amount'] ?? 0) : floatval($data['fee_amount'] ?? ($event['fee_amount'] ?? 0));
    $doc = DB::insert('competitions', [
        'comp_id' => $compId,
        'event_id' => $event['event_id'],
        'event_code' => $evCode,
        'comp_type' => $compType,
        'comp_type_code' => $typeCode,
        'title' => trim($data['title']),
        'description' => $data['description'] ?? '',
        'levels' => $lvlIn,
        'target_level' => $data['target_level'] ?? '',
        'participation_cert_template_id' => $data['participation_cert_template_id'] ?? '',
        'winner_cert_template_id' => $data['winner_cert_template_id'] ?? '',
        'quiz_room_code' => $compType === 'group_quiz' ? ('QR-' . $compId) : '',
        'conduct_datetime' => !empty($data['conduct_datetime']) ? $data['conduct_datetime'] : null,
        'end_datetime' => !empty($data['end_datetime']) ? $data['end_datetime'] : null,
        'team_formation_start' => !empty($data['team_formation_start']) ? $data['team_formation_start'] : null,
        'team_formation_end' => !empty($data['team_formation_end']) ? $data['team_formation_end'] : null,
        'extension_minutes' => max(0, intval($data['extension_minutes'] ?? 0)),
        'meeting_link' => trim((string)($data['meeting_link'] ?? '')),
        'max_participants' => max(2, min(500, intval($data['max_participants'] ?? 150) ?: 150)),
        'tentative_result_date' => !empty($data['tentative_result_date']) ? $data['tentative_result_date'] : null,
        'is_team' => intval($data['is_team'] ?? 0),
        'team_size_min' => intval($data['team_size_min'] ?? 1),
        'team_size_max' => intval($data['team_size_max'] ?? 1),
        'is_free' => $compIsFree,
        'fee_amount' => $compFeeAmt,
        'time_limit_minutes' => intval($data['time_limit_minutes'] ?? 0),
        'max_tab_switches' => intval($data['max_tab_switches'] ?? 3),
        'max_score' => intval($data['max_score'] ?? 0) ?: null,
        'winners_count' => max(1, intval($data['winners_count'] ?? 1)),
        'runners_count' => max(0, intval($data['runners_count'] ?? 2)),
        'auto_submit' => intval($data['auto_submit'] ?? 1),
        'camera_required' => 0, // Always optional per spec
        'status' => $isSA ? 'upcoming' : 'pending',
        'approval_status' => $isSA ? 'approved' : 'pending',
        'submitted_by_name' => $claims['name'] ?? '',
        'approved_by' => $isSA ? $claims['sub'] : null,
        'approved_by_name' => $isSA ? ($claims['name'] ?? '') : '',
        'approved_at' => $isSA ? gmdate('Y-m-d\TH:i:s\Z') : null,
        'state' => trim((string)($data['state'] ?? ($event['state'] ?? ($claims['state'] ?? '')))),
        'district' => trim((string)($data['district'] ?? ($event['district'] ?? ($claims['district'] ?? '')))),
        'mandal' => trim((string)($data['mandal'] ?? ($event['mandal'] ?? ($claims['mandal'] ?? '')))),
        'village' => trim((string)($data['village'] ?? ($event['village'] ?? ($claims['village'] ?? '')))),
        'questions' => json_encode([]),
        'questions_per_participant' => intval($data['questions_per_participant'] ?? 0) ?: null,
        'submissions_allowed' => intval($data['submissions_allowed'] ?? 1),
        'submission_link_allowed' => intval($data['submission_link_allowed'] ?? 0),
        'result_status' => 'pending',
        'created_by' => $claims['sub'],
    ]);

    audit_log('create_competition', 'competitions', $doc['_id'], "Comp: $compId", $claims);
    if ($compType === 'group_quiz') {
        $roomCode = 'QR-' . $compId;
        try {
            DB::insert('quiz_rooms', [
                'room_code' => $roomCode,
                'comp_id' => $compId,
                'event_id' => $event['event_id'],
                'room_name' => trim($data['title']) . ' Quiz Room',
                'max_teams' => 16,
                'max_participants' => max(2, min(500, intval($data['max_participants'] ?? 150) ?: 150)),
                'time_limit_minutes' => intval($data['time_limit_minutes'] ?? 30) ?: 30,
                'status' => 'waiting',
                'participants' => json_encode([]),
                'teams' => json_encode([]),
                'questions' => json_encode([]),
                'current_q' => -1,
                'answers' => json_encode([]),
                'chat' => json_encode([]),
                'created_by' => $claims['sub'],
            ]);
        } catch (Throwable $e) {}
    }
    ok(['comp_id' => $compId, 'id' => $doc['_id'], 'quiz_room_code' => $compType === 'group_quiz' ? ('QR-' . $compId) : ''], "Competition '$compId' created.", 201);
}

// ── LIST COMPETITIONS FOR EVENT ────────────────────────────────
if ((preg_match('#^/competitions/event/([^/]+)$#', $path, $m) || preg_match('#^/events/([^/]+)/competitions$#', $path, $m)) && $method === 'GET') {
    $eventId = $m[1];
    $comps = DB::query("SELECT * FROM competitions WHERE event_id = ?", [$eventId]);

    // Strip questions unless authenticated editor
    $claims = null;
    $authHeader = getallheaders()['Authorization'] ?? getallheaders()['authorization'] ?? '';
    if (preg_match('/^Bearer\s+/i', $authHeader)) {
        try {
            $claims = require_auth();
        } catch (Exception $e) {
        }
    }

    $comps = array_values(array_filter($comps, function ($c) use ($claims) {
        $apSt = strtolower((string)($c['approval_status'] ?? 'approved'));
        if ($apSt === 'approved') return true;
        if (!$claims) return false;
        if (is_super_admin($claims)) return true;
        return ($c['created_by'] ?? '') === ($claims['sub'] ?? '');
    }));

    $parentEv = DB::findOne('events', 'event_id', $eventId) ?? DB::findById('events', $eventId);
    $rawEdP = $parentEv['editor_ids'] ?? [];
    $edP = is_array($rawEdP) ? $rawEdP : (json_decode($rawEdP ?: '[]', true) ?: []);
    $canSeeQ = $claims && (
        is_super_admin($claims)
        || ($parentEv && (($parentEv['created_by'] ?? '') === ($claims['sub'] ?? '') || in_array($claims['sub'] ?? '', $edP, true)))
    );

    $comps = array_map(function ($c) use ($canSeeQ) {
        if (!$canSeeQ) {
            unset($c['questions']);
        }
        return $c;
    }, $comps);

    ok($comps);
}

// ── GET SINGLE COMPETITION (authenticated editor/admin) ────────
if (preg_match('#^/competitions/([^/]+)$#', $path, $m) && $method === 'GET') {
    $claims = require_auth();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp) err('Competition not found', 404);
    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    $hasEdit = is_super_admin($claims) || ($event && ($event['created_by'] === $claims['sub'] || in_array($claims['sub'], $editors)));
    if (!$hasEdit) unset($comp['questions']);
    ok($comp);
}

// ── UPDATE COMPETITION QUESTIONS (admin) ───────────────────────
if (preg_match('#^/competitions/([^/]+)/questions$#', $path, $m) && $method === 'PUT') {
    $claims = require_auth();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp)
        err('Competition not found', 404);

    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    $hasEdit = is_super_admin($claims) || $event['created_by'] === $claims['sub'] || in_array($claims['sub'], $editors);
    if (!$hasEdit)
        err('Access denied', 403);

    $data = get_request_data();
    $rawQs = $data['questions'] ?? [];
    if (!is_array($rawQs)) err('Questions payload must be an array.');
    $normalized = [];
    foreach ($rawQs as $idx => $q) {
        if (!is_array($q)) continue;
        $qText = trim((string)($q['question'] ?? $q['text'] ?? ''));
        $opts = array_values(array_filter(array_map(fn($o) => trim((string)$o), is_array($q['options'] ?? null) ? $q['options'] : []), fn($o) => $o !== ''));
        if ($qText === '') err('Question #' . ($idx + 1) . ' is missing question text.');
        if (count($opts) < 4 || count($opts) > 6) err('Question #' . ($idx + 1) . ' must have 4 to 6 non-empty options.');
        $ans = trim((string)($q['answer'] ?? $q['correct_answer'] ?? ''));
        if ($ans === '' || !in_array($ans, $opts, true)) {
            err('Question #' . ($idx + 1) . ' has an invalid or empty correct answer.');
        }
        $qid = trim((string)($q['id'] ?? ''));
        if ($qid === '') $qid = 'q_' . substr(bin2hex(random_bytes(4)), 0, 8);
        $marks = max(1, intval($q['marks'] ?? 1));
        $normalized[] = [
            'id'          => $qid,
            'question'    => $qText,
            'options'     => $opts,
            'answer'      => $ans,
            'marks'       => $marks,
            'explanation' => trim((string)($q['explanation'] ?? '')),
        ];
    }
    DB::updateOne('competitions', $comp['_id'], ['questions' => json_encode($normalized)]);
    ok(['questions' => $normalized, 'count' => count($normalized)], 'Questions updated.');
}

// ── UPDATE COMPETITION (max_score locked to super_admin once set) ─
if (preg_match('#^/competitions/([^/]+)$#', $path, $m) && $method === 'PUT') {
    $claims = require_auth();
    $comp = DB::findOne('competitions', 'comp_id', $m[1]) ?? DB::findById('competitions', $m[1]);
    if (!$comp) err('Competition not found', 404);

    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    $hasEdit = is_super_admin($claims) || ($event && ($event['created_by'] === $claims['sub'] || in_array($claims['sub'], $editors)));
    if (!$hasEdit) err('Access denied', 403);

    $data = get_request_data();
    if (array_key_exists('max_score', $data)) {
        $existingMax = intval($comp['max_score'] ?? 0);
        $newMax = intval($data['max_score'] ?? 0);
        if ($existingMax > 0 && $newMax !== $existingMax && !is_super_admin($claims)) {
            err('Max score is locked once set. Only Super Admin can edit max score.', 403);
        }
    }

    $allowed = [
        'title','description','comp_type','target_level','levels','conduct_datetime','end_datetime',
        'team_formation_start','team_formation_end','extension_minutes','tentative_result_date',
        'is_team','team_size_min','team_size_max','is_free','fee_amount',
        'time_limit_minutes','max_tab_switches','questions_per_participant','auto_submit','camera_required',
        'max_score','winners_count','runners_count','submissions_allowed','submission_link_allowed',
        'participation_cert_template_id','winner_cert_template_id','status','meeting_link','max_participants'
    ];
    $upd = [];
    foreach ($allowed as $f) {
        if (!array_key_exists($f, $data)) continue;
        $v = $data[$f];
        if (in_array($f, ['conduct_datetime','end_datetime','team_formation_start','team_formation_end','tentative_result_date'], true)) {
            $v = trim((string)$v);
            if ($v === '') $v = null;
        }
        if (in_array($f, ['extension_minutes','team_size_min','team_size_max','is_team','is_free','time_limit_minutes','max_tab_switches','auto_submit','camera_required','winners_count','runners_count','submissions_allowed','submission_link_allowed','max_participants'], true)) {
            $v = ($v === '' || $v === null) ? 0 : intval($v);
        }
        if (in_array($f, ['questions_per_participant','max_score'], true)) {
            $v = ($v === '' || $v === null) ? null : intval($v);
        }
        if ($f === 'fee_amount') {
            $v = ($v === '' || $v === null) ? 0 : floatval($v);
        }
        if ($f === 'levels') {
            if (is_string($v)) {
                $dec = json_decode($v, true);
                $v = is_array($dec) ? $dec : ($v !== '' ? [$v] : []);
            }
            if (!is_array($v)) $v = [];
            $v = array_values(array_filter(array_map(fn($x) => trim((string)$x), $v), fn($x) => $x !== ''));
            if (!$v) $v = ['Level-1'];
            $v = json_encode($v);
        }
        $upd[$f] = $v;
    }
    if ($event && intval($event['is_free'] ?? 1) === 0 && floatval($event['fee_amount'] ?? 0) > 0) {
        $upd['is_free'] = 0;
        $upd['fee_amount'] = floatval($event['fee_amount'] ?? 0);
    }
    if ($upd) DB::updateOne('competitions', $comp['_id'], $upd);
    audit_log('update_competition', 'competitions', $comp['_id'], json_encode(array_keys($upd)), $claims);
    ok(null, 'Competition updated.');
}

// ── UPDATE COMPETITION (superadmin / editor) ───────────────────
if (preg_match('#^/competitions/([^/]+)$#', $path, $m) && $method === 'PUT') {
    $claims = require_auth();
    $comp = DB::findOne('competitions', 'comp_id', $m[1]) ?? DB::findById('competitions', $m[1]);
    if (!$comp)
        err('Competition not found', 404);
    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    $hasEdit = is_super_admin($claims) || ($comp['created_by'] ?? '') === $claims['sub'] || ($event && ($event['created_by'] === $claims['sub'] || in_array($claims['sub'], $editors)));
    if (!$hasEdit)
        err('Access denied', 403);

    $data = get_request_data();
    $allowed = [
        'title',
        'description',
        'comp_type',
        'conduct_datetime',
        'end_datetime',
        'tentative_result_date',
        'is_team',
        'team_size_min',
        'team_size_max',
        'is_free',
        'fee_amount',
        'time_limit_minutes',
        'max_tab_switches',
        'auto_submit',
        'questions_per_participant',
        'winners_count',
        'runners_count',
        'status',
        'instructions'
    ];
    $upd = [];
    foreach ($allowed as $f) {
        if (array_key_exists($f, $data))
            $upd[$f] = $data[$f];
    }
    if ($event && intval($event['is_free'] ?? 1) === 0 && floatval($event['fee_amount'] ?? 0) > 0) {
        $upd['is_free'] = 0;
        $upd['fee_amount'] = floatval($event['fee_amount'] ?? 0);
    }
    if ($upd)
        DB::updateOne('competitions', $comp['_id'], $upd);
    audit_log('update_competition', 'competitions', $comp['_id'], json_encode(array_keys($upd)), $claims);
    ok(null, 'Competition updated.');
}

// ── SUPERADMIN: APPROVE / REJECT / REQUEST CHANGES COMPETITION ─
if (preg_match('#^/competitions/([^/]+)/approve$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    $comp = DB::findOne('competitions', 'comp_id', $m[1]) ?? DB::findById('competitions', $m[1]);
    if (!$comp) err('Competition not found', 404);
    DB::updateOne('competitions', $comp['_id'], [
        'approval_status'  => 'approved',
        'status'           => 'upcoming',
        'approved_by'      => $claims['sub'],
        'approved_by_name' => $claims['name'] ?? '',
        'approved_at'      => gmdate('Y-m-d\TH:i:s\Z'),
        'rejection_reason' => '',
    ]);
    log_approval_audit('competition', $comp['_id'], 'approved', $claims);
    ok(null, 'Competition approved and published.');
}
if (preg_match('#^/competitions/([^/]+)/reject$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $reason = trim((string)($data['reason'] ?? ''));
    if ($reason === '') err('Rejection reason required.');
    $comp = DB::findOne('competitions', 'comp_id', $m[1]) ?? DB::findById('competitions', $m[1]);
    if (!$comp) err('Competition not found', 404);
    DB::updateOne('competitions', $comp['_id'], [
        'approval_status'  => 'rejected',
        'status'           => 'rejected',
        'approved_by'      => $claims['sub'],
        'approved_by_name' => $claims['name'] ?? '',
        'approved_at'      => gmdate('Y-m-d\TH:i:s\Z'),
        'rejection_reason' => $reason,
    ]);
    log_approval_audit('competition', $comp['_id'], 'rejected', $claims, $reason);
    ok(null, 'Competition rejected.');
}
if (preg_match('#^/competitions/([^/]+)/request-changes$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $note = trim((string)($data['note'] ?? $data['reason'] ?? ''));
    if ($note === '') err('Modification note required.');
    $comp = DB::findOne('competitions', 'comp_id', $m[1]) ?? DB::findById('competitions', $m[1]);
    if (!$comp) err('Competition not found', 404);
    DB::updateOne('competitions', $comp['_id'], [
        'approval_status'        => 'changes_requested',
        'status'                 => 'changes_requested',
        'changes_requested_note' => $note,
    ]);
    log_approval_audit('competition', $comp['_id'], 'changes_requested', $claims, $note);
    ok(null, 'Modifications requested for competition.');
}

// ── DELETE COMPETITION (superadmin) ────────────────────────────
if (preg_match('#^/competitions/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_super_admin();
    $comp = DB::findOne('competitions', 'comp_id', $m[1]) ?? DB::findById('competitions', $m[1]);
    if (!$comp)
        err('Competition not found', 404);
    DB::deleteOne('competitions', $comp['_id']);
    try {
        DB::execute("DELETE FROM quiz_rooms WHERE comp_id = ? OR room_code = ?", [$comp['comp_id'], 'QR-' . $comp['comp_id']]);
        DB::execute("DELETE FROM quiz_batches WHERE comp_id = ?", [$comp['comp_id']]);
    } catch (Throwable $e) {}
    audit_log('delete_competition', 'competitions', $comp['_id'], "Deleted: {$comp['comp_id']}", $claims);
    ok(null, 'Competition deleted.');
}

// ─────────────────────────────────────────────────────────────
// REGISTRATION ROUTES
// ─────────────────────────────────────────────────────────────

// ── REGISTER FOR COMPETITION ───────────────────────────────────
// ── EVENT NOTICES & DOCUMENTS (shown under More Details on the event card) ──
if (preg_match('#^/events/([^/]+)/notices$#', $path, $m) && $method === 'GET') {
    $ev = DB::findOne('events', 'event_id', $m[1]) ?? DB::findById('events', $m[1]);
    if (!$ev) err('Event not found', 404);
    ok(event_notices_for($ev['event_id']));
}
if (preg_match('#^/events/([^/]+)/notices$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $ev = DB::findOne('events', 'event_id', $m[1]) ?? DB::findById('events', $m[1]);
    if (!$ev) err('Event not found', 404);
    if (!event_can_manage($claims, $ev)) err('Only the event creator, editor, or Super Admin can add notices.', 403);
    $data = get_request_data();
    $title = mb_substr(trim((string)($data['title'] ?? '')), 0, 255);
    $body  = trim((string)($data['body'] ?? ''));
    if ($title === '') err('Notice title is required.', 422);
    if (mb_strlen($body) > 10000) err('Notice message is too long.', 422);
    $docFile = ''; $docName = '';
    $file = $_FILES['document'] ?? null;
    if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ((int)($file['size'] ?? 0) > 10 * 1024 * 1024) err('Document must be under 10 MB.', 422);
        $saved = save_upload($file, 'notices');
        if (!$saved) err('Use a PDF, DOCX, PPTX, or image file for the document.', 422);
        $docFile = $saved;
        $docName = mb_substr(basename((string)($file['name'] ?? 'Document')), 0, 200);
    }
    DB::insert('event_notices', [
        'event_id' => $ev['event_id'], 'title' => $title, 'body' => $body,
        'document' => $docFile, 'document_name' => $docName,
        'created_by' => (string)($claims['sub'] ?? ''), 'created_by_name' => (string)($claims['name'] ?? ''),
        'created_at' => gmdate('Y-m-d H:i:s'),
    ]);
    // Tell confirmed participants of this event about the new notice.
    try {
        $regUids = DB::query("SELECT DISTINCT user_id FROM event_registrations WHERE event_id = ? AND reg_status = 'confirmed' AND user_id <> ''", [$ev['event_id']]);
        foreach ($regUids as $ru) {
            create_inapp_notification((string)$ru['user_id'], 'event_notice', 'New event notice: ' . $ev['title'], $title . ($body !== '' ? (' — ' . mb_substr($body, 0, 200)) : ''), 'competition?event=' . rawurlencode($ev['event_id']));
        }
    } catch (Throwable $e) {}
    audit_log('event.notice_added', 'events', $ev['event_id'], $title, $claims);
    ok(event_notices_for($ev['event_id']), 'Notice added to the event card.');
}
if (preg_match('#^/events/([^/]+)/notices/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_auth();
    $ev = DB::findOne('events', 'event_id', $m[1]) ?? DB::findById('events', $m[1]);
    if (!$ev) err('Event not found', 404);
    if (!event_can_manage($claims, $ev)) err('Only the event creator, editor, or Super Admin can remove notices.', 403);
    $notice = DB::findById('event_notices', $m[2]);
    if (!$notice || ($notice['event_id'] ?? '') !== $ev['event_id']) err('Notice not found', 404);
    if (!empty($notice['document'])) { @unlink(UPLOAD_DIR . '/notices/' . $notice['document']); }
    DB::deleteOne('event_notices', $notice['_id']);
    audit_log('event.notice_deleted', 'events', $ev['event_id'], $notice['title'] ?? '', $claims);
    ok(event_notices_for($ev['event_id']), 'Notice removed.');
}

if (($path === '/register' || $path === '/events/register') && $method === 'POST') {
    $claims = require_auth();
    $data = get_request_data();
    $missing = validate_required($data, ['comp_id', 'level']);
    if ($missing)
        err('Missing: ' . implode(', ', $missing));
    // Details already saved under the login profile fill the form automatically; the rest comes from the form.
    $profile = event_registration_profile((string)$claims['sub']);
    $stateIn = trim((string)($data['state'] ?? ''));
    $instIn  = trim((string)($data['institution_name'] ?? ''));
    $regState = $stateIn !== '' ? $stateIn : $profile['state'];
    $regInst  = $instIn !== '' ? $instIn : $profile['institution'];
    $regDob   = !empty($data['dob']) ? (string)$data['dob'] : ($profile['dob'] !== '' ? $profile['dob'] : null);
    if ($regInst === '') err('Institution name is required.', 422);

    $compId = $data['comp_id'];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp)
        err('Competition not found', 404);
    if (!in_array($comp['status'], ['upcoming', 'open']))
        err('Registration is not open for this competition.');

    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    if (!$event || !in_array($event['status'], ['active', 'approved'])) {
        err('Event is not active.', 400);
    }

    // Check registration schedule
    $now = time();
    if ($event['registration_start'] && $now < strtotime($event['registration_start'])) {
        err('Registration has not started yet.');
    }
    if ($event['registration_end'] && $now > strtotime($event['registration_end'])) {
        err('Registration has closed.');
    }

    // Check level eligibility
    $rawLvls = $comp['levels'] ?? [];
    $allowedLevels = is_array($rawLvls) ? $rawLvls : (json_decode($rawLvls ?: '[]', true) ?: []);
    $reqLevel = intval($data['level'] ?? 1);
    $levelMatch = empty($allowedLevels) || in_array($reqLevel, $allowedLevels) || in_array("Level-$reqLevel", $allowedLevels) || in_array((string)$reqLevel, $allowedLevels);
    if (!$levelMatch) {
        foreach ($allowedLevels as $al) {
            if (stripos((string)$al, "Level-$reqLevel") !== false || stripos((string)$al, "Level $reqLevel") !== false) { $levelMatch = true; break; }
        }
    }
    if (!$levelMatch) {
        err("Level $reqLevel is not available for this competition.");
    }

    // Level configuration: allowed competition types and per-level registration quota
    $levelCfgRaw = $event['level_config'] ?? [];
    $levelCfg = is_array($levelCfgRaw) ? $levelCfgRaw : (json_decode((string)$levelCfgRaw ?: '{}', true) ?: []);
    $lvlKey = 'Level-' . $reqLevel;
    $lvlCfg = $levelCfg[$lvlKey] ?? null;
    if (is_array($lvlCfg)) {
        $allowedTypes = is_array($lvlCfg['types'] ?? null) ? $lvlCfg['types'] : array_filter(array_map('trim', explode(',', (string)($lvlCfg['types'] ?? ''))));
        if (!empty($allowedTypes) && !in_array(strtolower((string)($comp['comp_type'] ?? '')), array_map('strtolower', $allowedTypes), true)) {
            err('This competition type is not open for ' . $lvlKey . '.');
        }
    }

    // Duplicate check (cancelled registrations do not block a fresh attempt)
    $existing = DB::queryFirst(
        "SELECT _id FROM event_registrations WHERE comp_id = ? AND user_id = ? AND reg_status != 'cancelled' LIMIT 1",
        [$compId, $claims['sub']]
    );
    if ($existing)
        err('You are already registered for this competition.');

    // Max competitions per participant (event default, or stricter per-level cap)
    $maxComp = max(1, intval($event['max_competitions_per_participant'] ?? 1));
    $lvlMax = (is_array($lvlCfg) && !empty($lvlCfg['max_competitions'])) ? max(1, intval($lvlCfg['max_competitions'])) : $maxComp;
    $effMax = min($maxComp, $lvlMax);
    $myRegs = DB::query(
        "SELECT COUNT(*) as cnt FROM event_registrations WHERE event_id = ? AND user_id = ? AND level = ? AND reg_status != 'cancelled'",
        [$comp['event_id'], $claims['sub'], $reqLevel]
    );
    if (($myRegs[0]['cnt'] ?? 0) >= $effMax) {
        err("You can register for at most $effMax competition(s) in $lvlKey.");
    }
    $myRegsAll = DB::query(
        "SELECT COUNT(*) as cnt FROM event_registrations WHERE event_id = ? AND user_id = ? AND reg_status != 'cancelled'",
        [$comp['event_id'], $claims['sub']]
    );
    if (($myRegsAll[0]['cnt'] ?? 0) >= $maxComp) {
        err("You can register for at most $maxComp competition(s) in this event.");
    }

    // Determine if free. If the parent event is paid, use the event fee only.
    $user = DB::findById('users', $claims['sub']);
    $isFree = intval($comp['is_free']);
    $feeAmt = floatval($comp['fee_amount']);
    if ($event && intval($event['is_free'] ?? 1) === 0 && floatval($event['fee_amount'] ?? 0) > 0) {
        $isFree = 0;
        $feeAmt = floatval($event['fee_amount']);
    }

    // Valid student member gets free access
    if (!$isFree && ($user['role'] ?? '') === 'student') {
        $studentRecord = DB::findOne('student_members', 'user_id', $user['_id']);
        if ($studentRecord && ($studentRecord['status'] ?? '') === 'approved') {
            $expiry = $studentRecord['expiry_date'] ?? '';
            if (!$expiry || strtotime($expiry) > $now) {
                $isFree = 1;
                $feeAmt = 0;
            }
        }
    }

    // Payment is per EVENT: once the event fee is paid and verified, other competitions in the same event are included.
    $eventAlreadyPaid = false;
    if (!$isFree && $feeAmt > 0) {
        $prevPaid = DB::queryFirst(
            "SELECT registration_id FROM event_registrations WHERE event_id = ? AND user_id = ? AND reg_status != 'cancelled' AND payment_status = 'verified' AND amount > 0 LIMIT 1",
            [$comp['event_id'], $claims['sub']]
        );
        if ($prevPaid) { $eventAlreadyPaid = true; $isFree = 1; $feeAmt = 0; }
    }
    // Same event, same user: reuse a pending manual payment (one payment form for all selected competitions).
    $eventPendingPay = null;
    if (!$isFree && $feeAmt > 0) {
        $eventPendingPay = DB::queryFirst(
            "SELECT utr_number, phonepe_proof FROM event_registrations WHERE event_id = ? AND user_id = ? AND reg_status != 'cancelled' AND payment_status = 'pending' AND payment_method = 'phonepe_qr' LIMIT 1",
            [$comp['event_id'], $claims['sub']]
        );
    }

    // One shared registration ID per participant per event: reuse the existing event registration ID
    // when this participant already registered for another competition in the same event.
    $prevEventReg = DB::queryFirst(
        "SELECT registration_id, event_reg_id FROM event_registrations WHERE event_id = ? AND user_id = ? AND reg_status != 'cancelled' ORDER BY created_at ASC, _id ASC LIMIT 1",
        [$comp['event_id'], $claims['sub']]
    );
    $evCode = $event['event_code'];
    $year = date('Y');
    $seqKey = "reg_{$evCode}_{$year}";
    $serial = DB::nextSequence($seqKey);
    $regId = $evCode . $year . str_pad($serial, 5, '0', STR_PAD_LEFT);
    $eventRegId = $prevEventReg
        ? ((!empty($prevEventReg['event_reg_id'])) ? (string)$prevEventReg['event_reg_id'] : (string)$prevEventReg['registration_id'])
        : $regId;

    // Payment method
    $payMethod  = trim((string)($data['payment_method'] ?? 'free'));
    $razorpayId = trim((string)($data['razorpay_payment_id'] ?? ''));
    $rzpOrderId = trim((string)($data['razorpay_order_id'] ?? ''));
    $rzpSig     = trim((string)($data['razorpay_signature'] ?? ''));
    $utrNumber  = strtoupper(trim((string)($data['utr_number'] ?? '')));
    $proofFile  = save_upload($_FILES['phonepe_proof'] ?? $_FILES['payment_proof'] ?? null, 'payment');
    $payStatus  = 'pending';
    $regStatus  = 'pending';
    $payVerBy   = null;
    $payVerAt   = null;

    if ($isFree || $feeAmt <= 0) {
        $payMethod = $eventAlreadyPaid ? 'event_paid' : 'free';
        $payStatus = 'verified';
        $regStatus = 'confirmed';
        $payVerBy  = $eventAlreadyPaid ? 'event_payment' : 'auto_free';
        $payVerAt  = gmdate('Y-m-d\TH:i:s\Z');
    } elseif ($razorpayId !== '') {
        verify_razorpay_submission($razorpayId, $rzpOrderId, $rzpSig, $feeAmt);
        $payMethod = 'razorpay';
        $payStatus = 'verified';
        $regStatus = 'confirmed';
        $payVerBy  = 'razorpay_auto';
        $payVerAt  = gmdate('Y-m-d\TH:i:s\Z');
    } elseif ($payMethod === 'phonepe_qr' || $proofFile || $utrNumber !== '') {
        if (!$proofFile && $utrNumber === '') {
            err('Please upload payment screenshot and/or enter UTR reference for manual payment.', 400);
        }
        if ($eventPendingPay) {
            if ($utrNumber === '') $utrNumber = (string)($eventPendingPay['utr_number'] ?? '');
            if (!$proofFile && !empty($eventPendingPay['phonepe_proof'])) $proofFile = (string)$eventPendingPay['phonepe_proof'];
        }
        if (!$eventPendingPay || $utrNumber !== (string)($eventPendingPay['utr_number'] ?? '')) {
            assert_unique_payment_refs('', $utrNumber);
        }
        $payMethod = 'phonepe_qr';
        $payStatus = 'pending'; // manual review by superadmin
        $regStatus = 'pending';
    } else {
        err('Payment is required to register for this paid competition.', 400);
    }

    $doc = DB::insert('event_registrations', [
        'registration_id'     => $regId,
        'event_reg_id'        => $eventRegId,
        'event_id'            => $comp['event_id'],
        'comp_id'             => $compId,
        'user_id'             => $claims['sub'],
        'participant_name'    => $profile['name'] !== '' ? $profile['name'] : ($claims['name'] ?? ''),    // superadmin-only visible
        'participant_email'   => $claims['email'] ?? $profile['email'],   // superadmin-only visible
        'participant_mobile'  => $profile['mobile'] !== '' ? $profile['mobile'] : ($user['mobile'] ?? ''),
        'level'               => $reqLevel,
        'state'               => $regState,
        'institution_name'    => $regInst,
        'institution_contact' => $data['institution_contact'] ?? '',
        'dob'                 => $regDob,
        'team_name'           => $data['team_name'] ?? '',
        'team_members'        => json_encode($data['team_members'] ?? []),
        'is_free'             => $isFree,
        'amount'              => $feeAmt,
        'payment_method'      => $payMethod,
        'payment_status'      => $payStatus,
        'razorpay_payment_id' => $razorpayId,
        'razorpay_order_id'   => $rzpOrderId,
        'razorpay_signature'  => $rzpSig,
        'utr_number'          => $utrNumber,
        'phonepe_proof'       => $proofFile ?? '',
        'referral_code'       => (strtolower(trim((string)($data['share_mode'] ?? ''))) === 'normal' && trim((string)($data['referral_code'] ?? '')) === '')
            ? ''
            : strtoupper(trim((string)($data['referral_code'] ?? ($user['referred_by_code'] ?? '')))),
        'payment_verified_by' => $payVerBy,
        'payment_verified_at' => $payVerAt,
        'reg_status'          => $regStatus,
        'confirmed_at'        => $regStatus === 'confirmed' ? gmdate('Y-m-d\TH:i:s\Z') : null,
        'ip_address'          => $_SERVER['REMOTE_ADDR'] ?? '',
    ]);

    if (function_exists('award_points') && !empty($claims['sub'])) {
        award_points($claims['sub'], 'participation', 10, $doc['_id']);
    }

    if ($regStatus === 'confirmed') {
        if ($payStatus === 'verified' && $feeAmt > 0 && !empty($doc['referral_code'])) {
            try {
                require_once __DIR__ . '/../referral_lib.php';
                record_referral_attribution(
                    (string)$doc['referral_code'],
                    'event',
                    (string)$regId,
                    floatval($feeAmt),
                    'verified',
                    (string)($claims['sub'] ?? ''),
                    (string)($comp['event_id'] ?? '')
                );
            } catch (Throwable $e) { error_log('referral attr err: ' . $e->getMessage()); }
        }
        try {
            send_registration_confirmed($doc, $event, $comp);
        } catch (Exception $e) {
        }
    }

    $msg = $regStatus === 'confirmed'
        ? "Registered! Your registration ID is: $eventRegId"
        : "Registration submitted. Pending payment verification. Registration ID: $eventRegId";

    ok([
        'registration_id' => $eventRegId,
        'event_reg_id' => $eventRegId,
        'row_registration_id' => $regId,
        'reg_status' => $regStatus,
        'payment_status' => $payStatus,
        'level' => $reqLevel,
        'whatsapp_link' => event_whatsapp_link_for_level($event, $reqLevel),
        'org_qr_image' => $payMethod === 'phonepe_qr' ? ($event['org_qr_image'] ?? '') : null,
    ], $msg, 201);
}

// ── VERIFY QR PAYMENT (Super Admin ONLY) ─────────────────────
if (preg_match('#^/(?:events/)?registrations/([^/]+)/verify-payment$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    $regId = $m[1];
    $reg = DB::findOne('event_registrations', 'registration_id', $regId)
        ?? DB::findById('event_registrations', $regId);
    if (!$reg)
        err('Registration not found', 404);

    $event = DB::findOne('events', 'event_id', $reg['event_id']);

    $data = get_request_data();
    $action = strtolower(trim((string)($data['action'] ?? 'approve'))); // approve|reject
    if (!in_array($action, ['approve', 'reject'], true)) err('Invalid action.', 400);

    $curPay = strtolower((string)($reg['payment_status'] ?? 'pending'));
    $pm     = strtolower((string)($reg['payment_method'] ?? ''));
    if ($pm === 'razorpay' && $curPay === 'verified') {
        err('Verified Razorpay transactions do not require manual approval.', 400);
    }

    $now = gmdate('Y-m-d\TH:i:s\Z');
    if ($action === 'approve') {
        if ($curPay === 'verified') err('Payment is already verified.', 409);
        if (empty($reg['phonepe_proof']) && empty($reg['utr_number'])) {
            err('Cannot verify manual payment without uploaded proof or UTR reference.', 400);
        }
        assert_unique_payment_refs('', (string)($reg['utr_number'] ?? ''), 'event_registrations', $reg['_id']);
        DB::updateOne('event_registrations', $reg['_id'], [
            'payment_status'           => 'verified',
            'payment_verified_by'      => $claims['sub'],
            'payment_verified_at'      => $now,
            'payment_rejection_reason' => '',
            'reg_status'               => 'confirmed',
            'confirmed_at'             => $now,
        ]);
        $comp = DB::findOne('competitions', 'comp_id', $reg['comp_id']);
        try {
            send_registration_confirmed($reg, $event, $comp);
        } catch (Exception $e) {
        }
        if (!empty($reg['referral_code']) && floatval($reg['amount'] ?? 0) > 0) {
            try {
                require_once __DIR__ . '/../referral_lib.php';
                record_referral_attribution(
                    (string)$reg['referral_code'],
                    'event',
                    (string)($reg['registration_id'] ?? $reg['_id']),
                    floatval($reg['amount']),
                    'verified',
                    (string)($reg['user_id'] ?? ''),
                    (string)($reg['event_id'] ?? '')
                );
            } catch (Throwable $e) { error_log('referral attr err: ' . $e->getMessage()); }
        }
        audit_log('verify_event_payment_approve', 'event_registrations', $reg['_id'], 'Registration ' . ($reg['registration_id'] ?? ''), $claims);
        ok(null, 'Payment verified. Registration confirmed. Participant notified by email.');
    } else {
        $reason = trim((string)($data['reason'] ?? ''));
        if ($reason === '') err('Rejection reason is required.', 400);
        if ($curPay === 'rejected') err('Payment is already rejected.', 409);
        DB::updateOne('event_registrations', $reg['_id'], [
            'payment_status'           => 'rejected',
            'payment_verified_by'      => $claims['sub'],
            'payment_verified_at'      => $now,
            'payment_rejection_reason' => $reason,
            'reg_status'               => 'cancelled',
        ]);
        try {
            send_payment_rejected($reg);
        } catch (Exception $e) {
        }
        if (!empty($reg['referral_code'])) {
            try {
                require_once __DIR__ . '/../referral_lib.php';
                reverse_referral_attribution('event', (string)($reg['registration_id'] ?? $reg['_id']), $reason);
            } catch (Throwable $e) { error_log('referral rev err: ' . $e->getMessage()); }
        }
        audit_log('verify_event_payment_reject', 'event_registrations', $reg['_id'], "Payment rejected: $reason", $claims);
        ok(null, 'Payment rejected and recorded with reason. Participant notified.');
    }
}

function ensure_evaluator_approval_cols(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        DB::execute("ALTER TABLE event_evaluators ADD COLUMN IF NOT EXISTS status VARCHAR(32) NOT NULL DEFAULT 'approved'");
        DB::execute("ALTER TABLE event_evaluators ADD COLUMN IF NOT EXISTS assigned_by_name VARCHAR(255) DEFAULT ''");
        DB::execute("ALTER TABLE event_evaluators ADD COLUMN IF NOT EXISTS approved_by VARCHAR(64) DEFAULT NULL");
        DB::execute("ALTER TABLE event_evaluators ADD COLUMN IF NOT EXISTS approved_by_name VARCHAR(255) DEFAULT ''");
        DB::execute("ALTER TABLE event_evaluators ADD COLUMN IF NOT EXISTS approved_at DATETIME DEFAULT NULL");
        DB::execute("ALTER TABLE event_evaluators ADD COLUMN IF NOT EXISTS rejection_reason TEXT DEFAULT NULL");
    } catch (Throwable $e) {}
}

// ── EVENT DASHBOARD (identity-protected) ──────────────────────
if (preg_match('#^/events/([^/]+)/dashboard$#', $path, $m) && $method === 'GET') {
    ensure_evaluator_approval_cols();
    $claims = require_auth();
    $eventId = $m[1];
    $event = DB::findOne('events', 'event_id', $eventId) ?? DB::findById('events', $eventId);
    if (!$event)
        err('Event not found', 404);

    $userId = $claims['sub'];
    $rawEd = $event['editor_ids'] ?? [];
    $rawVw = $event['viewer_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    $viewers = is_array($rawVw) ? $rawVw : (json_decode($rawVw ?: '[]', true) ?: []);
    $isAdmin = is_super_admin($claims) || is_founder($claims);
    $comps = DB::query("SELECT * FROM competitions WHERE event_id = ?", [$event['event_id']]);
    $isCompCreator = false;
    foreach ($comps as $c) {
        if (($c['created_by'] ?? '') === $userId) { $isCompCreator = true; break; }
    }
    $hasAccess = $isAdmin || $event['created_by'] === $userId || $isCompCreator || in_array($userId, $editors) || in_array($userId, $viewers);
    if (!$hasAccess)
        err('Access denied', 403);

    $regs = DB::query("SELECT * FROM event_registrations WHERE event_id = ?", [$event['event_id']]);

    // Format subsecond quiz time display for creator / editor / super admin
    foreach ($regs as &$r) {
        if (empty($r['event_reg_id'])) $r['event_reg_id'] = (string)($r['registration_id'] ?? '');
        $r['shared_reg_id'] = (string)$r['event_reg_id'];
        $ms = isset($r['quiz_time_taken_ms']) && $r['quiz_time_taken_ms'] !== null
            ? intval($r['quiz_time_taken_ms'])
            : (isset($r['quiz_time_taken_sec']) && $r['quiz_time_taken_sec'] !== null ? intval($r['quiz_time_taken_sec']) * 1000 : null);
        $r['quiz_time_taken_ms'] = $ms;
        if ($ms !== null) {
            $totalSec = $ms / 1000;
            $mins = intdiv((int)$totalSec, 60);
            $remSec = $totalSec - ($mins * 60);
            $r['quiz_time_display'] = $mins > 0 ? sprintf('%dm %06.3fs', $mins, $remSec) : sprintf('%.3fs', $remSec);
        } else {
            $r['quiz_time_display'] = null;
        }
    }
    unset($r);

    // Multi-evaluator scores and Super Admin override details
    $compById = [];
    foreach ($comps as $c) $compById[$c['comp_id']] = $c;
    $allEvalRows = DB::query(
        "SELECT se.*, u.name AS evaluator_name FROM submission_evaluations se
         LEFT JOIN users u ON se.evaluator_id = u._id
         WHERE se.comp_id IN (SELECT comp_id FROM competitions WHERE event_id = ?)
         ORDER BY se.created_at ASC",
        [$event['event_id']]
    );
    $evalsByReg = [];
    foreach ($allEvalRows as $er) $evalsByReg[$er['registration_id']][] = $er;
    foreach ($regs as &$r) {
        $list = $evalsByReg[$r['registration_id']] ?? [];
        $cRow = $compById[$r['comp_id']] ?? null;
        $maxScorePerEval = intval($cRow['max_score'] ?? 0) ?: 100;
        $fin = array_values(array_filter($list, fn($e) => ($e['status'] ?? '') === 'finalized'));
        $tot = 0.0;
        foreach ($fin as $fe) $tot += floatval($fe['score'] ?? 0);
        $cnt = count($fin);
        $r['evaluations'] = array_map(fn($e) => [
            'evaluator_id' => $e['evaluator_id'],
            'evaluator_name' => $e['evaluator_name'] ?? $e['evaluator_id'],
            'score' => $e['score'],
            'status' => $e['status'],
            'comment' => $e['comment'] ?? '',
            'decision' => $e['decision'] ?? '',
            'finalized_at' => $e['finalized_at'] ?? null,
        ], $list);
        $r['eval_total'] = round($tot, 2);
        $r['eval_finalized_count'] = $cnt;
        $r['eval_max_per_evaluator'] = $maxScorePerEval;
        // Percentage = total ÷ (max score) × 100 (as required; not divided by evaluator count).
        $r['eval_percentage'] = $cnt > 0 ? round(($tot / $maxScorePerEval) * 100, 2) : 0;
        $r['submission_received'] = !empty($r['submitted_at']) || !empty($r['submission_link']) || !empty($r['submission_file']) || !empty($r['submission_desc']) || !empty($r['quiz_submitted_at']);
        $r['quiz_attempted'] = !empty($r['quiz_submitted_at']);
        $r['has_sa_override'] = ($r['sa_override_score'] !== null && $r['sa_override_score'] !== '');
    }
    unset($r);

    // Strip identity fields for non-SA. Event creators/editors (not viewers-only) can see non-PII payment summary.
    $canEditEv = $isAdmin || ($event['created_by'] ?? '') === $userId || in_array($userId, $editors);
    if (!$isAdmin) {
        $regs = array_map(function ($r) use ($canEditEv) {
            unset(
                $r['participant_name'],
                $r['participant_email'],
                $r['participant_mobile'],
                $r['ip_address'],
                $r['device_info'],
                $r['camera_recorded'],
                $r['razorpay_order_id'],
                $r['phonepe_proof'],
                $r['payment_verified_by'],
                $r['sa_override_score'],
                $r['sa_override_by'],
                $r['sa_override_at'],
                $r['sa_override_note'],
                $r['has_sa_override']
            );
            if (!$canEditEv) {
                unset(
                    $r['razorpay_payment_id'],
                    $r['payment_status'],
                    $r['payment_method'],
                    $r['amount'],
                    $r['is_free'],
                    $r['payment_verified_at']
                );
            }
            return $r;
        }, $regs);
    }

    // A participant is ONE person even when registered for multiple competitions in this event.
    $sharedKey = function ($r): string {
        $er = trim((string)($r['event_reg_id'] ?? ''));
        if ($er !== '') return 'E:' . (string)($r['event_id'] ?? '') . '|' . $er;
        $uid = trim((string)($r['user_id'] ?? ''));
        if ($uid !== '') return 'E:' . (string)($r['event_id'] ?? '') . '|U:' . $uid;
        return 'R:' . (string)($r['registration_id'] ?? '');
    };
    $uAll = []; $uConf = []; $uPend = [];
    $uLevel = []; $uState = []; $uCollege = [];
    $stats = [
        'total_registrations' => 0,
        'unique_participants' => 0,
        'confirmed' => 0,
        'pending_payment' => 0,
        'by_level' => [],
        'by_comp' => [],
        'by_state' => [],
        'by_college' => [],
    ];
    foreach ($regs as $r) {
        $uk = $sharedKey($r);
        $uAll[$uk] = true;
        $lvl = $r['level'] ?? 'unknown';
        $uLevel[$lvl][$uk] = true;
        $cid = $r['comp_id'];
        $stats['by_comp'][$cid] = ($stats['by_comp'][$cid] ?? 0) + 1;
        $st = $r['state'] ?? 'unknown';
        $uState[$st][$uk] = true;
        $col = trim((string)($r['institution_name'] ?? $r['institution'] ?? '')) ?: 'Unspecified';
        $uCollege[$col][$uk] = true;
        if (($r['reg_status'] ?? '') === 'confirmed') $uConf[$uk] = true;
        if (($r['payment_status'] ?? '') === 'pending') $uPend[$uk] = true;
    }
    $stats['total_registrations'] = count($uAll);
    $stats['unique_participants'] = count($uAll);
    $stats['confirmed'] = count($uConf);
    $stats['pending_payment'] = $isAdmin ? count($uPend) : null;
    foreach ($uLevel as $lvl => $set) $stats['by_level'][$lvl] = count($set);
    foreach ($uState as $st => $set) $stats['by_state'][$st] = count($set);
    foreach ($uCollege as $col => $set) $stats['by_college'][$col] = count($set);

    $evaluators = DB::query(
        "SELECT ee.*, u.name, u.email FROM event_evaluators ee LEFT JOIN users u ON ee.user_id = u._id WHERE ee.event_id = ?",
        [$event['event_id']]
    );
    $availableEvaluators = DB::query(
        "SELECT _id, name, email, role FROM users WHERE role IN ('evaluator','org_member','super_admin') AND status = 'active' ORDER BY name ASC"
    );

    // Quiz competitions are auto-scored: set a unified score using quiz score first.
    $compTypes = [];
    foreach ($comps as $c) $compTypes[$c['comp_id']] = (string)($c['comp_type'] ?? '');
    foreach ($regs as &$r) {
        $ct = $compTypes[$r['comp_id'] ?? ''] ?? '';
        $isQuizComp = in_array($ct, ['quiz', 'group_quiz'], true);
        $ov = $r['sa_override_score'] ?? null;
        $base = $isQuizComp ? ($r['quiz_score'] ?? $r['eval_score']) : ($r['eval_score'] ?? $r['quiz_score']);
        $r['score'] = ($ov !== null && $ov !== '') ? $ov : $base;
    }
    unset($r);

    // Per-competition evaluator progress & score breakdown (non-quiz only)
    $evaluatorSummary = [];
    foreach ($comps as $c) {
        if (in_array((string)($c['comp_type'] ?? ''), ['quiz', 'group_quiz'], true)) continue;
        $cid = $c['comp_id'];
        $maxScore = floatval($c['max_score'] ?? 100) ?: 100;
        $cEvals = array_values(array_filter($evaluators, fn($e) => ($e['comp_id'] ?? '') === $cid));
        $cRegs  = array_values(array_filter($regs, fn($r) => ($r['comp_id'] ?? '') === $cid && ($r['reg_status'] ?? '') === 'confirmed'));
        $cEvalRows = array_values(array_filter($allEvalRows, fn($e) => ($e['comp_id'] ?? '') === $cid));
        $cFinRows = array_values(array_filter($cEvalRows, fn($e) => ($e['status'] ?? '') === 'finalized'));
        $finByReg = [];
        foreach ($cFinRows as $fr) $finByReg[$fr['registration_id']][] = $fr;
        $completedSubs = array_values(array_filter($cRegs, fn($r) => !empty($finByReg[$r['registration_id']]) || ($r['eval_score'] !== null && $r['eval_score'] !== '' && empty($finByReg))));
        $pendingSubs   = max(0, count($cRegs) - count($completedSubs));
        $evalBreakdown = [];
        foreach ($cEvals as $ev) {
            $evDoneRows = array_values(array_filter($cEvalRows, fn($e) => ($e['evaluator_id'] ?? '') === $ev['user_id'] && ($e['status'] ?? '') === 'finalized'));
            $evDoneRegs = array_map(fn($e) => $e['registration_id'], $evDoneRows);
            $evalBreakdown[] = [
                'user_id'   => $ev['user_id'],
                'name'      => $ev['name'] ?? $ev['user_id'],
                'completed' => count($evDoneRows),
                'pending'   => max(0, count($cRegs) - count($evDoneRows)),
                'scores'    => array_map(fn($e) => ['reg_id' => $e['registration_id'], 'score' => floatval($e['score'] ?? 0)], array_slice($evDoneRows, 0, 50)),
            ];
        }
        // Total score received = sum of all finalized evaluator scores. Percentage = total ÷ (max score) × 100.
        $sumAll = 0.0;
        foreach ($cFinRows as $fr) $sumAll += floatval($fr['score'] ?? 0);
        if (empty($cFinRows)) {
            foreach ($completedSubs as $cr) $sumAll += floatval($cr['eval_score'] ?? 0);
        }
        $denom = $maxScore;
        $avgPct = (count($cFinRows) > 0 || count($completedSubs) > 0) ? round(($sumAll / $denom) * 100, 2) : 0;
        $evaluatorSummary[] = [
            'comp_id'         => $cid,
            'title'           => $c['title'],
            'assigned_count'  => count($cEvals),
            'total_subs'      => count($cRegs),
            'completed_count' => count($completedSubs),
            'pending_count'   => max(0, $pendingSubs),
            'total_score'     => round($sumAll, 2),
            'total_pct'       => $avgPct,
            'max_score_per_evaluator' => $maxScore,
            'evaluators'      => $evalBreakdown,
        ];
    }

    // Per-competition registration and submission counts (shown in Events & Competitions panel)
    foreach ($comps as &$c) {
        $cid = $c['comp_id'];
        $cRegs = array_values(array_filter($regs, fn($r) => ($r['comp_id'] ?? '') === $cid));
        $isQuizC = in_array((string)($c['comp_type'] ?? ''), ['quiz', 'group_quiz'], true);
        if ($isQuizC) {
            // For quizzes, a submission = a user who attempted/submitted the quiz.
            $cSubs = array_values(array_filter($cRegs, fn($r) => !empty($r['quiz_submitted_at'])));
        } else {
            $cSubs = array_values(array_filter($cRegs, fn($r) => !empty($r['submission_received']) || !empty($r['quiz_submitted_at'])));
        }
        $c['registrations_count'] = count($cRegs);
        $c['submissions_count'] = count($cSubs);
        $c['quiz_attempted_count'] = $isQuizC ? count($cSubs) : 0;
        $c['confirmed_count'] = count(array_filter($cRegs, fn($r) => ($r['reg_status'] ?? '') === 'confirmed'));
    }
    unset($c);

    // Team groups (with pending / approved status) for creator and Super Admin review
    $teamMap = [];
    foreach ($regs as $r) {
        $tid = trim((string)($r['team_id'] ?? ''));
        if ($tid === '') continue;
        $key = ($r['comp_id'] ?? '') . '|' . $tid;
        if (!isset($teamMap[$key])) {
            $cRow = $compById[$r['comp_id'] ?? ''] ?? [];
            $teamMap[$key] = [
                'comp_id'            => $r['comp_id'] ?? '',
                'comp_title'         => $cRow['title'] ?? ($r['comp_id'] ?? ''),
                'team_id'            => $tid,
                'team_name'          => $r['team_name'] ?? '',
                'team_status'        => $r['team_status'] ?? '',
                'team_leader_reg_id' => $r['team_leader_reg_id'] ?? '',
                'team_size_min'      => max(1, intval($cRow['team_size_min'] ?? 2)),
                'team_size_max'      => max(1, intval($cRow['team_size_max'] ?? 5)),
                'members'            => [],
            ];
        }
        if (($teamMap[$key]['team_status'] ?? '') === '' && !empty($r['team_status'])) {
            $teamMap[$key]['team_status'] = $r['team_status'];
        }
        $teamMap[$key]['members'][] = [
            'registration_id'  => $r['registration_id'] ?? '',
            'participant_name' => $r['participant_name'] ?? '',
            'level'            => $r['level'] ?? '',
            'institution_name' => $r['institution_name'] ?? '',
            'reg_status'       => $r['reg_status'] ?? '',
            'team_status'      => $r['team_status'] ?? '',
        ];
    }
    $teams = array_values($teamMap);
    $canEdit = $isAdmin || $event['created_by'] === $userId || in_array($userId, $editors);
    ok([
        'event'                => $event,
        'can_edit'             => $canEdit,
        'is_viewer_only'       => !$canEdit && in_array($userId, $viewers),
        'competitions'         => $comps,
        'registrations'        => $regs,
        'teams'                => $teams,
        'stats'                => $stats,
        'evaluators'           => $evaluators,
        'available_evaluators' => $availableEvaluators,
        'evaluator_summary'    => $evaluatorSummary,
    ]);
}

// ── EVALUATOR: SUMMARY DASHBOARD ─────────────────────────────
if ($path === '/events/my-evaluations/summary' && $method === 'GET') {
    ensure_evaluator_approval_cols();
    $claims = require_auth();
    $userId = $claims['sub'];
    $assignments = DB::query("SELECT ee.comp_id, c.title, c.comp_type, c.max_score, c.event_id FROM event_evaluators ee LEFT JOIN competitions c ON ee.comp_id = c.comp_id WHERE ee.user_id = ? AND COALESCE(ee.status, 'approved') = 'approved'", [$userId]);
    $totalComps = count($assignments);
    $completedComps = 0; $pendingSubsTotal = 0; $completedSubsTotal = 0; $subsTotal = 0;
    $items = [];
    foreach ($assignments as $a) {
        $cid = $a['comp_id'];
        $regs = DB::query("SELECT registration_id, submitted_at, submission_link, submission_file, submission_desc FROM event_registrations WHERE comp_id = ? AND reg_status = 'confirmed' AND (team_status IS NULL OR team_status != 'rejected')", [$cid]);
        $received = array_values(array_filter($regs, fn($r) => !empty($r['submitted_at']) || !empty($r['submission_link']) || !empty($r['submission_file']) || !empty($r['submission_desc'])));
        $myRows = DB::query("SELECT registration_id, status FROM submission_evaluations WHERE evaluator_id = ? AND registration_id IN (SELECT registration_id FROM event_registrations WHERE comp_id = ?)", [$userId, $cid]);
        $finIds = [];
        foreach ($myRows as $mr) { if (($mr['status'] ?? '') === 'finalized') $finIds[$mr['registration_id']] = true; }
        $done = 0;
        foreach ($received as $rc) { if (isset($finIds[$rc['registration_id']])) $done++; }
        $pend = max(0, count($received) - $done);
        if (count($regs) > 0 && $pend === 0) $completedComps++;
        $completedSubsTotal += $done;
        $pendingSubsTotal += $pend;
        $subsTotal += count($received);
        $evTitle = '';
        $evId = (string)($a['event_id'] ?? '');
        if ($evId !== '') { $evRow = DB::findOne('events', 'event_id', $evId); $evTitle = $evRow['title'] ?? ''; }
        $items[] = [
            'comp_id' => $cid, 'title' => $a['title'] ?? $cid, 'comp_type' => $a['comp_type'] ?? '',
            'event_id' => $evId, 'event_title' => $evTitle,
            'total' => count($regs), 'submissions' => count($received), 'completed' => $done, 'pending' => $pend,
        ];
    }
    ok([
        'assigned_competitions' => $totalComps,
        'completed_competitions' => $completedComps,
        'pending_competitions' => max(0, $totalComps - $completedComps),
        'completed_submissions' => $completedSubsTotal,
        'pending_submissions' => $pendingSubsTotal,
        'total_submissions' => $subsTotal,
        'subsection_total' => 0,
        'competitions' => $items,
    ]);
}

// ── EVALUATOR: VIEW ASSIGNED SUBMISSIONS (blinded) ─────────────
if (($path === '/my-evaluations' || $path === '/events/my-evaluations') && $method === 'GET') {
    ensure_evaluator_approval_cols();
    $claims = require_auth();
    $userId = $claims['sub'];

    // Find competitions where this user is an APPROVED evaluator
    $assignments = DB::query("SELECT * FROM event_evaluators WHERE user_id = ? AND COALESCE(status, 'approved') = 'approved'", [$userId]);
    if (empty($assignments))
        ok([]);

    $compIds = array_column($assignments, 'comp_id');
    $result = [];
    $mine = DB::query(
        "SELECT registration_id, score, comment, decision, status, finalized_at, updated_at
         FROM submission_evaluations WHERE evaluator_id = ?",
        [$userId]
    );
    $myByReg = [];
    foreach ($mine as $mv) $myByReg[$mv['registration_id']] = $mv;

    foreach ($compIds as $cid) {
        $compRow = DB::findOne('competitions', 'comp_id', $cid);
        $eventRow = $compRow ? DB::findOne('events', 'event_id', $compRow['event_id']) : null;
        $startTs = !empty($compRow['conduct_datetime']) ? (strtotime((string)$compRow['conduct_datetime']) ?: 0) : 0;
        $submissions = DB::query(
            "SELECT registration_id, comp_id, level, state, institution_name,
                    submission_file, submission_link, submission_desc, submitted_at,
                    quiz_score, quiz_time_taken_sec, quiz_tab_switches,
                    eval_score, eval_comment, eval_decision, evaluated_by
             FROM event_registrations
             WHERE comp_id = ? AND reg_status = 'confirmed' AND (team_status IS NULL OR team_status != 'rejected')",
            [$cid]
        );
        // Blinded: NO participant_name, participant_email
        foreach ($submissions as &$s) {
            $m = $myByReg[$s['registration_id']] ?? null;
            $s['my_score'] = $m ? $m['score'] : null;
            $s['my_comment'] = $m ? $m['comment'] : '';
            $s['my_decision'] = $m ? $m['decision'] : '';
            $s['eval_status'] = $m ? $m['status'] : 'none';
            $s['finalized_at'] = $m ? $m['finalized_at'] : null;
            $s['submission_received'] = !empty($s['submitted_at']) || !empty($s['submission_link']) || !empty($s['submission_file']) || !empty($s['submission_desc']);
            $s['evaluation_open'] = ($startTs <= 0 || time() >= $startTs) && $s['submission_received'];
            $s['comp_id'] = $cid;
            $s['comp_title'] = $compRow['title'] ?? $cid;
            $s['comp_type'] = $compRow['comp_type'] ?? '';
            $s['event_id'] = $compRow['event_id'] ?? '';
            $s['event_title'] = $eventRow['title'] ?? '';
            $s['max_score'] = intval($compRow['max_score'] ?? 0) ?: 100;
            if (!$s['submission_received']) $s['display_status'] = 'waiting';
            elseif ($s['eval_status'] === 'finalized') $s['display_status'] = 'evaluated';
            elseif (in_array($s['eval_status'], ['draft', 'saved'], true)) $s['display_status'] = 'draft';
            else $s['display_status'] = 'pending';
        }
        unset($s);
        $result[$cid] = $submissions;
    }

    ok($result);
}

// ── EVALUATOR: SAVE DRAFT / FINALIZE SCORE (multi-evaluator) ─────
if (preg_match('#^/(?:events/)?registrations/([^/]+)/evaluate$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $regId = $m[1];
    $reg = DB::findOne('event_registrations', 'registration_id', $regId)
        ?? DB::findById('event_registrations', $regId);
    if (!$reg)
        err('Registration not found', 404);
    if (($reg['reg_status'] ?? 'confirmed') !== 'confirmed')
        err('Registration is not confirmed.', 403);

    $comp = DB::findOne('competitions', 'comp_id', $reg['comp_id']);
    if (!$comp) err('Competition not found', 404);
    if (in_array((string)($comp['comp_type'] ?? ''), ['quiz', 'group_quiz'], true)) {
        err('Quiz competitions are auto-scored and do not need evaluators.', 400);
    }

    // Verify this user is an APPROVED assigned evaluator for this competition
    ensure_evaluator_approval_cols();
    $assignment = DB::queryFirst(
        "SELECT * FROM event_evaluators WHERE comp_id = ? AND user_id = ? AND COALESCE(status, 'approved') = 'approved' LIMIT 1",
        [$reg['comp_id'], $claims['sub']]
    );
    if (!$assignment && !is_super_admin($claims))
        err('Not assigned as evaluator for this competition', 403);

    // Evaluation can start once the submission window has started and a submission exists.
    $startTs = !empty($comp['conduct_datetime']) ? (strtotime((string)$comp['conduct_datetime']) ?: 0) : 0;
    if ($startTs > 0 && time() < $startTs) {
        err('Evaluation opens when the submission window starts.', 400);
    }
    $hasSub = !empty($reg['submitted_at']) || !empty($reg['submission_link']) || !empty($reg['submission_file']) || !empty($reg['submission_desc']);
    if (!$hasSub) err('No submission has been received for this registration yet.', 400);

    $data = get_request_data();
    $action = strtolower(trim((string)($data['action'] ?? 'save')));
    if ($action === 'submit' || $action === 'finalize') $action = 'finalize'; else $action = 'save';
    $rawScore = $data['score'] ?? null;
    $score = ($rawScore === null || $rawScore === '') ? null : floatval($rawScore);
    $maxScore = intval($comp['max_score'] ?? 0) ?: 100;
    if ($score !== null && ($score < 0 || $score > $maxScore)) {
        err("Score must be between 0 and $maxScore.", 422);
    }
    if ($action === 'finalize' && $score === null) {
        err('Score is required to finalize the evaluation.', 422);
    }

    $existing = DB::queryFirst(
        "SELECT * FROM submission_evaluations WHERE registration_id = ? AND evaluator_id = ? LIMIT 1",
        [$reg['registration_id'], $claims['sub']]
    );
    if ($existing && ($existing['status'] ?? '') === 'finalized') {
        err('This evaluation is finalized and cannot be edited again.', 409);
    }
    $nowSql = gmdate('Y-m-d H:i:s');
    $row = [
        'comp_id' => $reg['comp_id'],
        'registration_id' => $reg['registration_id'],
        'evaluator_id' => $claims['sub'],
        'score' => $score,
        'comment' => (string)($data['comment'] ?? ''),
        'decision' => '',
        'status' => $action === 'finalize' ? 'finalized' : 'draft',
        'finalized_at' => $action === 'finalize' ? $nowSql : null,
    ];
    if ($existing) {
        DB::updateOne('submission_evaluations', $existing['_id'], $row);
    } else {
        $row['created_at'] = $nowSql;
        DB::insert('submission_evaluations', $row);
    }
    recalc_registration_eval($reg['registration_id'], $comp);
    audit_log($action === 'finalize' ? 'finalize_evaluation' : 'save_evaluation_draft', 'submission_evaluations', $reg['registration_id'], "Comp: {$reg['comp_id']} Score: " . ($score ?? '—'), $claims);
    ok(['status' => $row['status'], 'score' => $score], $action === 'finalize' ? 'Evaluation finalized. It is now locked.' : 'Evaluation saved as draft. You can edit it until you finalize.');
}

// ── SUPER ADMIN / FOUNDER: OVERRIDE SCORE (hidden from others) ───
if (preg_match('#^/(?:events/)?registrations/([^/]+)/override-score$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    if (!is_sa_or_founder($claims)) err('Only Super Admin or Founder can override scores.', 403);
    $regId = $m[1];
    $reg = DB::findOne('event_registrations', 'registration_id', $regId)
        ?? DB::findById('event_registrations', $regId);
    if (!$reg) err('Registration not found', 404);
    $comp = DB::findOne('competitions', 'comp_id', $reg['comp_id']);
    if (!$comp) err('Competition not found', 404);
    $data = get_request_data();
    $raw = $data['score'] ?? null;
    $note = trim((string)($data['note'] ?? ''));
    if ($raw === null || $raw === '') {
        DB::updateOne('event_registrations', $reg['_id'], [
            'sa_override_score' => null, 'sa_override_by' => null, 'sa_override_at' => null, 'sa_override_note' => '',
        ]);
        recalc_registration_eval($reg['registration_id'], $comp);
        audit_log('clear_score_override', 'event_registrations', $reg['registration_id'], 'Override cleared', $claims);
        ok(['sa_override_score' => null], 'Score override cleared.');
    }
    $score = floatval($raw);
    $maxScore = intval($comp['max_score'] ?? 0) ?: 100;
    if ($score < 0 || $score > $maxScore) err("Score must be between 0 and $maxScore.", 422);
    DB::updateOne('event_registrations', $reg['_id'], [
        'sa_override_score' => $score,
        'sa_override_by' => (string)($claims['sub'] ?? ''),
        'sa_override_at' => gmdate('Y-m-d H:i:s'),
        'sa_override_note' => $note,
    ]);
    recalc_registration_eval($reg['registration_id'], $comp);
    audit_log('override_score', 'event_registrations', $reg['registration_id'], "Override score: $score ($note)", $claims);
    ok(['sa_override_score' => $score], 'Score override saved. It is visible only to Super Admin and Founder.');
}

// ── RESULT PUBLICATION LIFECYCLE, HISTORY & APPROVAL WORKFLOW ─
if (!function_exists('ensure_result_pub_history_table')) {
    function ensure_result_pub_history_table(): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            DB::execute("CREATE TABLE IF NOT EXISTS result_publication_history (
                _id           VARCHAR(64)   PRIMARY KEY,
                comp_id       VARCHAR(64)   NOT NULL,
                event_id      VARCHAR(64)   DEFAULT '',
                action        VARCHAR(48)   NOT NULL,
                from_status   VARCHAR(48)   DEFAULT '',
                to_status     VARCHAR(48)   DEFAULT '',
                actor_id      VARCHAR(64)   DEFAULT '',
                actor_name    VARCHAR(255)  DEFAULT '',
                actor_role    VARCHAR(32)   DEFAULT '',
                remarks       TEXT          DEFAULT NULL,
                created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_rph_comp (comp_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            DB::execute("ALTER TABLE competitions ADD COLUMN IF NOT EXISTS result_remarks TEXT DEFAULT NULL");
            DB::execute("ALTER TABLE competitions ADD COLUMN IF NOT EXISTS result_requested_by VARCHAR(64) DEFAULT ''");
            DB::execute("ALTER TABLE competitions ADD COLUMN IF NOT EXISTS result_requested_at DATETIME DEFAULT NULL");
            DB::execute("ALTER TABLE competitions ADD COLUMN IF NOT EXISTS result_published_by VARCHAR(64) DEFAULT ''");
            DB::execute("ALTER TABLE competitions ADD COLUMN IF NOT EXISTS result_published_at DATETIME DEFAULT NULL");
        } catch (Throwable $e) {}
    }
}
if (!function_exists('log_result_pub_history')) {
    function log_result_pub_history(string $compId, string $eventId, string $action, string $fromSt, string $toSt, array $claims, string $remarks = ''): void {
        ensure_result_pub_history_table();
        try {
            DB::insert('result_publication_history', [
                'comp_id'     => $compId,
                'event_id'    => $eventId,
                'action'      => $action,
                'from_status' => $fromSt,
                'to_status'   => $toSt,
                'actor_id'    => (string)($claims['sub'] ?? ''),
                'actor_name'  => (string)($claims['name'] ?? ''),
                'actor_role'  => (string)($claims['role'] ?? ''),
                'remarks'     => $remarks,
                'created_at'  => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {}
    }
}

// ── SUBMIT RESULTS FOR APPROVAL (creator or editor; SA publishes directly) ─
if (preg_match('#^/(?:events/)?competitions/([^/]+)/(?:submit-results|request-results-approval)$#', $path, $m) && $method === 'POST') {
    ensure_result_pub_history_table();
    $claims = require_auth();
    $comp = DB::findOne('competitions', 'comp_id', $m[1]) ?? DB::findById('competitions', $m[1]);
    if (!$comp) err('Competition not found', 404);
    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    $isSA = is_super_admin($claims);
    $hasEdit = $isSA || ($event && ($event['created_by'] === $claims['sub'] || in_array($claims['sub'], $editors, true))) || (($comp['created_by'] ?? '') === $claims['sub']);
    if (!$hasEdit) err('Only event creator, editor, or Super Admin can submit results.', 403);

    $data = get_request_data();
    $remarks = trim((string)($data['remarks'] ?? ''));
    $oldStatus = (string)($comp['result_status'] ?? 'pending');
    $newStatus = $isSA ? 'published' : 'pending_approval';
    $now = gmdate('Y-m-d H:i:s');
    $upd = [
        'result_status'       => $newStatus,
        'result_remarks'      => $remarks,
        'result_requested_by' => (string)($claims['sub'] ?? ''),
        'result_requested_at' => $now,
    ];
    if (array_key_exists('results', $data)) $upd['results'] = json_encode($data['results'] ?? []);
    if ($isSA) {
        $upd['result_approved_by']  = (string)($claims['sub'] ?? '');
        $upd['result_approved_at']  = $now;
        $upd['result_published_by'] = (string)($claims['sub'] ?? '');
        $upd['result_published_at'] = $now;
        $upd['status'] = 'completed';
    }
    DB::updateOne('competitions', $comp['_id'], $upd);
    if ($newStatus === 'published') {
        $finalResults = finalize_competition_rankings($comp, $claims);
        notify_ranked_awards_for_comp($comp, $claims, $comp['comp_id']);
        $upd['results'] = json_encode($finalResults);
    }
    log_result_pub_history($comp['comp_id'], $comp['event_id'], $isSA ? 'direct_publish' : 'requested_approval', $oldStatus, $newStatus, $claims, $remarks);
    audit_log($isSA ? 'publish_results' : 'request_results_approval', 'competitions', $comp['comp_id'], "Status: $oldStatus -> $newStatus", $claims);
    ok(['result_status' => $newStatus], $isSA ? 'Results published to participants.' : 'Results submitted for Super Admin approval.');
}

// ── SUPERADMIN: REVIEW RESULT PUBLICATION (approve / request_changes / reject) ─
if (preg_match('#^/(?:events/)?competitions/([^/]+)/review-results$#', $path, $m) && $method === 'POST') {
    ensure_result_pub_history_table();
    $claims = require_super_admin();
    $comp = DB::findOne('competitions', 'comp_id', $m[1]) ?? DB::findById('competitions', $m[1]);
    if (!$comp) err('Competition not found', 404);
    $data = get_request_data();
    $decision = strtolower(trim((string)($data['decision'] ?? '')));
    $remarks = trim((string)($data['remarks'] ?? ''));
    if (!in_array($decision, ['approve', 'publish', 'request_changes', 'reject'], true)) {
        err('decision must be approve, publish, request_changes, or reject.', 422);
    }
    $oldStatus = (string)($comp['result_status'] ?? 'pending');
    $map = [
        'approve'         => 'approved_for_publication',
        'publish'         => 'published',
        'request_changes' => 'changes_requested',
        'reject'          => 'rejected',
    ];
    $newStatus = $map[$decision];
    $now = gmdate('Y-m-d H:i:s');
    $upd = [
        'result_status'      => $newStatus,
        'result_remarks'     => $remarks,
        'result_approved_by' => (string)($claims['sub'] ?? ''),
        'result_approved_at' => $now,
    ];
    if ($newStatus === 'published') {
        $upd['result_published_by'] = (string)($claims['sub'] ?? '');
        $upd['result_published_at'] = $now;
        $upd['status'] = 'completed';
    }
    DB::updateOne('competitions', $comp['_id'], $upd);
    if ($newStatus === 'published') {
        finalize_competition_rankings($comp, $claims);
        notify_ranked_awards_for_comp($comp, $claims, $comp['comp_id']);
    }
    log_result_pub_history($comp['comp_id'], $comp['event_id'], 'sa_' . $decision, $oldStatus, $newStatus, $claims, $remarks);
    audit_log('review_results_' . $decision, 'competitions', $comp['comp_id'], $remarks, $claims);
    try {
        $notifyUid = $comp['result_requested_by'] ?: ($comp['created_by'] ?? '');
        if ($notifyUid) {
            DB::insert('notifications', [
                'user_id' => $notifyUid,
                'type'    => 'result_approval_update',
                'title'   => "Result Review ($newStatus): {$comp['title']}",
                'body'    => $remarks ?: "Super Admin updated result status to $newStatus.",
                'link'    => 'org_members',
            ]);
        }
    } catch (Throwable $e) {}
    ok(['result_status' => $newStatus], "Result status updated to '$newStatus'.");
}

// ── FINAL PUBLISH RESULTS (SA anytime; Creator ONLY after SA approval!) ─
if (preg_match('#^/(?:events/)?competitions/([^/]+)/publish-results$#', $path, $m) && $method === 'POST') {
    ensure_result_pub_history_table();
    $claims = require_auth();
    $comp = DB::findOne('competitions', 'comp_id', $m[1]) ?? DB::findById('competitions', $m[1]);
    if (!$comp) err('Competition not found', 404);
    $isSA = is_super_admin($claims);
    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    $isCreator = ($event && ($event['created_by'] ?? '') === $claims['sub']) || (($comp['created_by'] ?? '') === $claims['sub']);
    $oldStatus = (string)($comp['result_status'] ?? 'pending');
    if (!$isSA) {
        if (!$isCreator) err('Access denied.', 403);
        if ($oldStatus !== 'approved_for_publication') {
            err('Event Creator cannot publish results before Super Admin approves publication.', 403);
        }
    }
    $now = gmdate('Y-m-d H:i:s');
    DB::updateOne('competitions', $comp['_id'], [
        'result_status'       => 'published',
        'result_published_by' => (string)($claims['sub'] ?? ''),
        'result_published_at' => $now,
        'status'              => 'completed',
    ]);
    finalize_competition_rankings($comp, $claims);
    notify_ranked_awards_for_comp($comp, $claims, $comp['comp_id']);
    log_result_pub_history($comp['comp_id'], $comp['event_id'], 'published', $oldStatus, 'published', $claims, 'Results published live to participants.');
    audit_log('publish_results', 'competitions', $comp['comp_id'], 'Published live', $claims);
    ok(['result_status' => 'published'], 'Results published to participants!');
}

// ── GET RESULT PUBLICATION HISTORY (SA or Event Creator/Editor) ─
if (preg_match('#^/(?:events/)?competitions/([^/]+)/result-history$#', $path, $m) && $method === 'GET') {
    ensure_result_pub_history_table();
    $claims = require_auth();
    $comp = DB::findOne('competitions', 'comp_id', $m[1]) ?? DB::findById('competitions', $m[1]);
    if (!$comp) err('Competition not found', 404);
    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    if (!is_super_admin($claims) && !($event && ($event['created_by'] === $claims['sub'] || in_array($claims['sub'], $editors, true))) && ($comp['created_by'] ?? '') !== $claims['sub']) {
        err('Access denied.', 403);
    }
    $hist = DB::query("SELECT * FROM result_publication_history WHERE comp_id = ? ORDER BY created_at DESC LIMIT 100", [$comp['comp_id']]);
    ok(['comp_id' => $comp['comp_id'], 'result_status' => $comp['result_status'] ?? 'pending', 'result_remarks' => $comp['result_remarks'] ?? '', 'history' => $hist]);
}

// ── GET LEADERBOARD (public if published; editor/viewer/superadmin anytime) ─
if (preg_match('#^/competitions/([^/]+)/leaderboard$#', $path, $m) && $method === 'GET') {
    $comp = DB::findOne('competitions', 'comp_id', $m[1]) ?? DB::findById('competitions', $m[1]);
    if (!$comp)
        err('Competition not found', 404);
    $published = in_array($comp['result_status'] ?? '', ['approved', 'published']);
    if (!$published) {
        $claims = require_auth();
        $event = DB::findOne('events', 'event_id', $comp['event_id']);
        $rawEd = $event['editor_ids'] ?? [];
        $rawVw = $event['viewer_ids'] ?? [];
        $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
        $viewers = is_array($rawVw) ? $rawVw : (json_decode($rawVw ?: '[]', true) ?: []);
        if (!is_super_admin($claims) && $event['created_by'] !== $claims['sub'] && !in_array($claims['sub'], $editors) && !in_array($claims['sub'], $viewers)) {
            err('Leaderboard not published yet.', 403);
        }
    }
    $isQuizComp = in_array((string)($comp['comp_type'] ?? ''), ['quiz', 'group_quiz'], true);
    $scoreSql = $isQuizComp
        ? 'COALESCE(sa_override_score, quiz_score, eval_score, 0)'
        : 'COALESCE(sa_override_score, eval_score, quiz_score, 0)';
    $regs = DB::query(
        "SELECT registration_id, participant_name, participant_email, team_id, team_name, level, state, institution_name, institution_name AS institution,
                $scoreSql AS score,
                quiz_score, quiz_tab_switches, quiz_time_taken_sec, quiz_time_taken_ms, result_rank, result_category
         FROM event_registrations
         WHERE comp_id = ? AND reg_status = 'confirmed'
         ORDER BY $scoreSql DESC, COALESCE(quiz_time_taken_ms, quiz_time_taken_sec * 1000, 999999999) ASC, _id ASC",
        [$comp['comp_id']]
    );
    foreach ($regs as $idx => &$rg) {
        $rg['rank'] = ($published && !empty($rg['result_rank'])) ? intval($rg['result_rank']) : ($idx + 1);
        $ms = isset($rg['quiz_time_taken_ms']) && $rg['quiz_time_taken_ms'] !== null
            ? intval($rg['quiz_time_taken_ms'])
            : (isset($rg['quiz_time_taken_sec']) && $rg['quiz_time_taken_sec'] !== null ? intval($rg['quiz_time_taken_sec']) * 1000 : null);
        $rg['quiz_time_taken_ms'] = $ms;
        if ($ms !== null) {
            $totalSec = $ms / 1000;
            $mins = intdiv((int)$totalSec, 60);
            $remSec = $totalSec - ($mins * 60);
            $rg['quiz_time_display'] = $mins > 0 ? sprintf('%dm %06.3fs', $mins, $remSec) : sprintf('%.3fs', $remSec);
        } else {
            $rg['quiz_time_display'] = null;
        }
    }
    unset($rg);
    ok(['competition' => $comp, 'published' => $published, 'leaderboard' => $regs]);
}

// ── SUPERADMIN: APPROVE & PUBLISH RESULTS ───────────────────────
if (preg_match('#^/competitions/([^/]+)/approve-results$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp)
        err('Competition not found', 404);

    DB::updateOne('competitions', $comp['_id'], [
        'result_status' => 'published',
        'result_approved_by' => $claims['sub'],
        'result_approved_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'status' => 'completed',
    ]);
    finalize_competition_rankings($comp, $claims);
    notify_ranked_awards_for_comp($comp, $claims, $comp['comp_id']);
    audit_log('approve_results', 'competitions', $comp['_id'], "Comp: {$comp['comp_id']}", $claims);
    ok(null, 'Results approved and leaderboard published to participants.');
}

// ── ASSIGN EVALUATOR (SA direct; Org Admin requires SA approval) ─
if (preg_match('#^/competitions/([^/]+)/evaluators$#', $path, $m) && $method === 'POST') {
    ensure_evaluator_approval_cols();
    $claims = require_auth();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp)
        err('Competition not found', 404);

    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    $hasEdit = is_super_admin($claims) || ($event['created_by'] ?? '') === $claims['sub'] || ($comp['created_by'] ?? '') === $claims['sub'] || in_array($claims['sub'], $editors);
    if (!$hasEdit)
        err('Access denied', 403);

    $data = get_request_data();
    $userId = $data['user_id'] ?? '';
    if (!$userId)
        err('user_id required');

    $user = DB::findById('users', $userId);
    if (!$user)
        err('User not found', 404);

    // Check if already assigned
    $exists = DB::queryFirst(
        "SELECT _id, status FROM event_evaluators WHERE comp_id = ? AND user_id = ? LIMIT 1",
        [$comp['comp_id'], $userId]
    );
    if ($exists)
        err('Evaluator already assigned (' . ($exists['status'] ?? 'approved') . ').');

    $isSA = is_super_admin($claims);
    $doc = DB::insert('event_evaluators', [
        'comp_id'          => $comp['comp_id'],
        'event_id'         => $comp['event_id'],
        'user_id'          => $userId,
        'assigned_by'      => $claims['sub'],
        'assigned_by_name' => $claims['name'] ?? '',
        'status'           => $isSA ? 'approved' : 'pending_approval',
        'approved_by'      => $isSA ? $claims['sub'] : null,
        'approved_by_name' => $isSA ? ($claims['name'] ?? '') : '',
        'approved_at'      => $isSA ? gmdate('Y-m-d\TH:i:s\Z') : null,
    ]);

    if ($isSA) {
        DB::updateOne('users', $userId, ['is_evaluator' => 1]);
    }
    audit_log($isSA ? 'assign_evaluator' : 'request_evaluator', 'event_evaluators', $doc['_id'], "Comp: {$comp['comp_id']} User: $userId", $claims);
    ok(['_id' => $doc['_id'], 'status' => $doc['status']], $isSA ? 'Evaluator assigned.' : 'Evaluator assignment submitted for Super Admin approval.', 201);
}

// ── SUPERADMIN: APPROVE / REJECT EVALUATOR ASSIGNMENT ─────────
if (preg_match('#^/(?:events/)?evaluators/([^/]+)/approve$#', $path, $m) && $method === 'POST') {
    ensure_evaluator_approval_cols();
    $claims = require_super_admin();
    $ev = DB::findById('event_evaluators', $m[1]);
    if (!$ev) err('Evaluator assignment not found', 404);
    DB::updateOne('event_evaluators', $ev['_id'], [
        'status'           => 'approved',
        'approved_by'      => $claims['sub'],
        'approved_by_name' => $claims['name'] ?? '',
        'approved_at'      => gmdate('Y-m-d\TH:i:s\Z'),
        'rejection_reason' => '',
    ]);
    DB::updateOne('users', $ev['user_id'], ['is_evaluator' => 1]);
    log_approval_audit('evaluator', $ev['_id'], 'approved', $claims, "Comp: {$ev['comp_id']}");
    ok(null, 'Evaluator assignment approved.');
}
if (preg_match('#^/(?:events/)?evaluators/([^/]+)/reject$#', $path, $m) && $method === 'POST') {
    ensure_evaluator_approval_cols();
    $claims = require_super_admin();
    $data = get_request_data();
    $reason = trim((string)($data['reason'] ?? ''));
    if ($reason === '') err('Rejection reason required.', 422);
    $ev = DB::findById('event_evaluators', $m[1]);
    if (!$ev) err('Evaluator assignment not found', 404);
    DB::updateOne('event_evaluators', $ev['_id'], [
        'status'           => 'rejected',
        'approved_by'      => $claims['sub'],
        'approved_by_name' => $claims['name'] ?? '',
        'approved_at'      => gmdate('Y-m-d\TH:i:s\Z'),
        'rejection_reason' => $reason,
    ]);
    log_approval_audit('evaluator', $ev['_id'], 'rejected', $claims, $reason);
    ok(null, 'Evaluator assignment rejected.');
}

// ── DELETE EVALUATOR ASSIGNMENT (Super Admin or event/competition creator/editor) ──
if (preg_match('#^/(?:events/)?evaluators/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    ensure_evaluator_approval_cols();
    $claims = require_auth();
    $ev = DB::findById('event_evaluators', $m[1]);
    if (!$ev) err('Evaluator assignment not found', 404);
    $comp = DB::findOne('competitions', 'comp_id', $ev['comp_id']);
    $event = DB::findOne('events', 'event_id', ($ev['event_id'] ?? '') ?: ($comp['event_id'] ?? ''));
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    $hasEdit = is_super_admin($claims)
        || ($event && ($event['created_by'] ?? '') === $claims['sub'])
        || ($comp && ($comp['created_by'] ?? '') === $claims['sub'])
        || in_array($claims['sub'], $editors, true);
    if (!$hasEdit) err('Access denied', 403);

    // Remove unfinished draft scores for this evaluator on this competition.
    try {
        DB::execute(
            "DELETE FROM submission_evaluations WHERE evaluator_id = ? AND status <> 'finalized' AND registration_id IN (SELECT registration_id FROM event_registrations WHERE comp_id = ?)",
            [$ev['user_id'], $ev['comp_id']]
        );
    } catch (Throwable $e) {}
    DB::deleteOne('event_evaluators', $ev['_id']);
    // Clear the evaluator flag when the user has no other assignment left.
    $others = DB::queryFirst("SELECT COUNT(*) c FROM event_evaluators WHERE user_id = ?", [$ev['user_id']]);
    if (!$others || intval($others['c'] ?? 0) === 0) {
        try {
            $u = DB::findById('users', $ev['user_id']);
            if ($u && ($u['role'] ?? '') === 'evaluator') DB::updateOne('users', $u['_id'], ['is_evaluator' => 0]);
        } catch (Throwable $e) {}
    }
    audit_log('delete_evaluator', 'event_evaluators', $ev['_id'], "Comp: {$ev['comp_id']} User: {$ev['user_id']}", $claims);
    ok(null, 'Evaluator removed from this competition.');
}

// ── EVENT / COMP CREATOR: ASSIGN ORG MEMBERS AS EDITORS/VIEWERS ─
if (preg_match('#^/events/([^/]+)/delegation$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $event = DB::findOne('events', 'event_id', $m[1]) ?? DB::findById('events', $m[1]);
    if (!$event) err('Event not found', 404);
    $uid = $claims['sub'];
    $comps = DB::query("SELECT created_by FROM competitions WHERE event_id = ?", [$event['event_id']]);
    $isCompCreator = false;
    foreach ($comps as $c) { if (($c['created_by'] ?? '') === $uid) { $isCompCreator = true; break; } }
    if (!is_super_admin($claims) && ($event['created_by'] ?? '') !== $uid && !$isCompCreator) {
        err('Only Super Admin or the event/competition creator can manage editors & viewers.', 403);
    }
    $data = get_request_data();
    $validOrgIds = [];
    foreach (DB::query("SELECT _id FROM users WHERE role IN ('org_member','evaluator') AND status = 'active'") as $ou) {
        $validOrgIds[$ou['_id']] = true;
    }
    $cleanList = function ($arr) use ($validOrgIds): array {
        if (!is_array($arr)) return [];
        $out = [];
        foreach ($arr as $id) {
            $id = trim((string)$id);
            if ($id !== '' && isset($validOrgIds[$id]) && !in_array($id, $out, true)) $out[] = $id;
        }
        return $out;
    };
    $upd = [];
    if (array_key_exists('editor_ids', $data)) $upd['editor_ids'] = json_encode($cleanList($data['editor_ids']));
    if (array_key_exists('viewer_ids', $data)) $upd['viewer_ids'] = json_encode($cleanList($data['viewer_ids']));
    if ($upd) DB::updateOne('events', $event['_id'], $upd);
    audit_log('update_event_delegation', 'events', $event['_id'], json_encode($upd), $claims);
    $decodeIdList = function ($v): array {
        if (is_array($v)) return array_values($v);
        $d = json_decode((string)($v ?: '[]'), true);
        return is_array($d) ? array_values($d) : [];
    };
    ok(['editor_ids' => $decodeIdList($upd['editor_ids'] ?? ($event['editor_ids'] ?? [])), 'viewer_ids' => $decodeIdList($upd['viewer_ids'] ?? ($event['viewer_ids'] ?? []))], 'Editors & viewers updated.');
}

// ── ASSIGN EXTERNAL INDIVIDUAL AS EVALUATOR ──────────────────
if (preg_match('#^/competitions/([^/]+)/assign-external-evaluator$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId);
    if (!$comp) err('Competition not found', 404);

    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    $hasEdit = is_super_admin($claims) || ($event['created_by'] ?? '') === $claims['sub'] || in_array($claims['sub'], $editors);
    if (!$hasEdit) err('Access denied', 403);

    $data   = get_request_data();
    $name   = trim((string)($data['name'] ?? ''));
    $email  = strtolower(trim((string)($data['email'] ?? '')));
    $mobile = trim((string)($data['mobile'] ?? ''));
    if ($name === '' || $email === '') err('Name and Email are required for external evaluator');

    $user = DB::findOne('users', 'email', $email);
    $tempPwd = '';
    if (!$user) {
        $tempPwd = 'Eval@' . rand(1000, 9999);
        $user = DB::insert('users', [
            'name'         => $name,
            'email'        => $email,
            'mobile'       => $mobile,
            'password'     => password_hash($tempPwd, PASSWORD_BCRYPT),
            'role'         => 'evaluator',
            'designation'  => 'External Evaluator',
            'is_evaluator' => 1,
            'status'       => 'active',
        ]);
    } else {
        DB::updateOne('users', $user['_id'], ['is_evaluator' => 1]);
    }

    $exists = DB::queryFirst("SELECT _id FROM event_evaluators WHERE comp_id = ? AND user_id = ? LIMIT 1", [$compId, $user['_id']]);
    if (!$exists) {
        DB::insert('event_evaluators', [
            'comp_id'     => $compId,
            'event_id'    => $comp['event_id'],
            'user_id'     => $user['_id'],
            'assigned_by' => $claims['sub'],
        ]);
    }
    ok(['user_id' => $user['_id'], 'temp_password' => $tempPwd], 'External evaluator assigned' . ($tempPwd ? " (Temp Password: {$tempPwd})" : '') . '.');
}

// ── TEAM SHARED RESPONSE (any 1 team member submits; all team members see it) ─
if (preg_match('#^/competitions/([^/]+)/team-response$#', $path, $m) && ($method === 'POST' || $method === 'GET')) {
    $claims = require_auth();
    $compId = $m[1];
    $myReg = DB::queryFirst(
        "SELECT * FROM event_registrations WHERE comp_id = ? AND user_id = ? LIMIT 1",
        [$compId, $claims['sub']]
    );
    if (!$myReg)
        err('You are not registered for this competition', 403);
    if (($myReg['reg_status'] ?? 'confirmed') !== 'confirmed') {
        err('Your registration must be confirmed first.', 403);
    }
    $compRow = DB::findOne('competitions', 'comp_id', $compId);
    if ($compRow && intval($compRow['is_team'] ?? 0) === 1 && !empty($myReg['team_id']) && ($myReg['team_status'] ?? '') !== 'approved') {
        err('Your team is awaiting approval by the event creator or Super Admin. Team-up is complete only after approval.', 403);
    }
    $teamId = (!empty($myReg['team_id']) && ($myReg['team_status'] ?? '') === 'approved') ? $myReg['team_id'] : $myReg['registration_id'];
    if ($method === 'POST') {
        if ($compRow) {
            [$winStart, $winEnd] = comp_effective_window($compRow, $myReg);
            if ($winStart > 0 && time() < $winStart) err('This competition has not started yet.', 400);
            if ($winEnd > 0 && time() > $winEnd) err('The submission deadline for this competition has passed.', 400);
        }
    }

    if ($method === 'GET') {
        $teamRegs = DB::query(
            "SELECT registration_id, participant_name, submission_file, submission_link, submission_desc, submitted_at FROM event_registrations WHERE comp_id = ? AND (team_id = ? OR registration_id = ?)",
            [$compId, $teamId, $teamId]
        );
        ok(['team_id' => $teamId, 'responses' => $teamRegs]);
    } else {
        $data = get_request_data();
        $link = $data['submission_link'] ?? '';
        $desc = $data['submission_desc'] ?? '';
        $now = gmdate('Y-m-d\TH:i:s\Z');
        // Update ALL team members' registration rows with the shared team submission so all 5 see it
        DB::execute(
            "UPDATE event_registrations SET submission_link = ?, submission_desc = ?, submitted_at = ? WHERE comp_id = ? AND (team_id = ? OR registration_id = ?)",
            [$link, $desc, $now, $compId, $teamId, $teamId]
        );
        ok(['team_id' => $teamId], 'Team response saved and shared with all team members.');
    }
}

// ── SUBMIT ENTRY (Individual & Team; File Upload + Link + Description) ──
if (preg_match('#^/(?:events/)?competitions/([^/]+)/submit-entry$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp) err('Competition not found', 404);
    if (in_array($comp['comp_type'] ?? '', ['quiz', 'group_quiz'], true)) {
        err('Quiz competitions must be attempted via Exam Quiz or Quiz Room.', 400);
    }

    $myReg = DB::queryFirst(
        "SELECT * FROM event_registrations WHERE comp_id = ? AND user_id = ? LIMIT 1",
        [$comp['comp_id'], $claims['sub']]
    );
    if (!$myReg) err('You are not registered for this competition.', 403);
    if (($myReg['reg_status'] ?? 'confirmed') !== 'confirmed') {
        err('Your registration must be confirmed before submitting an entry.', 403);
    }
    if (!empty($myReg['disqualified'])) err('You have been disqualified from this competition.', 403);
    if (intval($comp['is_team'] ?? 0) === 1 && !empty($myReg['team_id']) && ($myReg['team_status'] ?? '') !== 'approved') {
        err('Your team is awaiting approval by the event creator or Super Admin. Team-up is complete only after approval.', 403);
    }
    if ($myReg['eval_score'] !== null && $myReg['eval_score'] !== '') {
        err('Your submission has already been evaluated and is locked.', 400);
    }
    // Submission window: only between schedule start and end (+ creator/SA extension).
    [$winStart, $winEnd] = comp_effective_window($comp, $myReg);
    if ($winStart > 0 && time() < $winStart) {
        err('This competition has not started yet. Submissions open at ' . date('d M Y, h:i A', $winStart) . '.', 400);
    }
    if ($winEnd > 0 && time() > $winEnd) {
        err('The submission deadline for this competition has passed. Ask the event creator or Super Admin to extend the time.', 400);
    }

    $data = get_request_data();
    $link = trim((string)($data['submission_link'] ?? ($myReg['submission_link'] ?? '')));
    $desc = trim((string)($data['submission_desc'] ?? ($myReg['submission_desc'] ?? '')));
    if ($link !== '' && !preg_match('#^https?://#i', $link)) {
        err('Submission link must start with http:// or https://.', 422);
    }

    $savedFile = (string)($myReg['submission_file'] ?? '');
    if (!empty($_FILES['submission_file']['tmp_name'])) {
        $f = $_FILES['submission_file'];
        $ext = strtolower(pathinfo((string)($f['name'] ?? ''), PATHINFO_EXTENSION));
        $allowedExt = ['jpg','jpeg','png','webp','pdf','doc','docx','ppt','pptx','txt','mp3','wav','mp4','mov','webm'];
        if (!in_array($ext, $allowedExt, true)) {
            err('Unsupported file type. Allowed: ' . implode(', ', $allowedExt), 422);
        }
        if (intval($f['size'] ?? 0) > 15 * 1024 * 1024) {
            err('Submission file must be 15 MB or smaller.', 422);
        }
        $subDir = UPLOAD_DIR . '/submissions';
        if (!is_dir($subDir)) @mkdir($subDir, 0755, true);
        $fname = 'sub_' . bin2hex(random_bytes(10)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], $subDir . '/' . $fname)) {
            err('Could not save uploaded submission file.', 500);
        }
        $savedFile = $fname;
    }

    if ($savedFile === '' && $link === '' && $desc === '') {
        err('Please upload a file, provide a link, or enter your submission text/description.', 422);
    }

    $now = gmdate('Y-m-d H:i:s');
    $isTeam = intval($comp['is_team'] ?? 0) === 1 && !empty($myReg['team_id']) && ($myReg['team_status'] ?? '') === 'approved';
    if ($isTeam) {
        // Share submission automatically across ALL team members
        DB::execute(
            "UPDATE event_registrations SET submission_file = ?, submission_link = ?, submission_desc = ?, submitted_at = ? WHERE comp_id = ? AND team_id = ?",
            [$savedFile, $link, $desc, $now, $comp['comp_id'], $myReg['team_id']]
        );
    } else {
        DB::updateOne('event_registrations', $myReg['_id'], [
            'submission_file' => $savedFile,
            'submission_link' => $link,
            'submission_desc' => $desc,
            'submitted_at'    => $now,
        ]);
    }
    ok([
        'submission_file' => $savedFile,
        'submission_link' => $link,
        'submission_desc' => $desc,
        'submitted_at'    => $now,
        'shared_with_team'=> $isTeam,
    ], $isTeam ? 'Team entry submitted and shared with all team members!' : 'Your entry has been submitted successfully!');
}

// ── MY REGISTRATIONS ───────────────────────────────────────────
if (!function_exists('ensure_event_team_cols')) {
    function ensure_event_team_cols(): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try { DB::execute("ALTER TABLE event_registrations ADD COLUMN IF NOT EXISTS team_status VARCHAR(32) DEFAULT ''"); } catch (Throwable $e) {}
        try { DB::execute("ALTER TABLE event_registrations ADD COLUMN IF NOT EXISTS team_leader_reg_id VARCHAR(64) DEFAULT ''"); } catch (Throwable $e) {}
    }
}
if (($path === '/my-registrations' || $path === '/events/my-registrations') && $method === 'GET') {
    ensure_event_team_cols();
    $claims = require_auth();
    $regs = DB::query(
        "SELECT * FROM event_registrations WHERE user_id = ? ORDER BY created_at DESC",
        [$claims['sub']]
    );
    foreach ($regs as &$r) {
        if (empty($r['event_reg_id'])) $r['event_reg_id'] = (string)($r['registration_id'] ?? '');
        // A registration row can outlive a deleted competition. Treat it as a placeholder
        // instead of failing the whole registration list for the participant.
        $comp = DB::findOne('competitions', 'comp_id', $r['comp_id'] ?? '') ?: [];
        $published = !empty($comp) && in_array(strtolower((string)($comp['result_status'] ?? '')), ['approved', 'published'], true);
        $r['comp_title']         = $comp['title'] ?? $r['comp_id'];
        $evRow = DB::findOne('events', 'event_id', $r['event_id'] ?? '');
        $r['event_title']        = $evRow['title'] ?? ($r['event_id'] ?? '');
        $r['whatsapp_link']      = event_whatsapp_link_for_level($evRow ?: [], intval($r['level'] ?? 1));
        $r['registration_start'] = $evRow['registration_start'] ?? '';
        $r['registration_end']   = $evRow['registration_end'] ?? '';
        $regEndTs = !empty($evRow['registration_end']) ? strtotime((string)$evRow['registration_end']) : 0;
        $regStartTs = !empty($evRow['registration_start']) ? strtotime((string)$evRow['registration_start']) : 0;
        $r['event_registration_open'] = ($r['reg_status'] ?? '') !== 'cancelled'
            && in_array($evRow['status'] ?? '', ['active', 'approved'], true)
            && ($regStartTs === 0 || time() >= $regStartTs)
            && ($regEndTs === 0 || time() <= $regEndTs);
        $r['can_edit_registration'] = $r['event_registration_open'] && empty($r['team_id']) && empty($r['submitted_at']) && ($r['reg_status'] ?? '') !== 'cancelled';
        $r['comp_type']          = $comp['comp_type'] ?? '';
        $r['is_team']            = intval($comp['is_team'] ?? 0);
        $r['team_size_max']      = intval($comp['team_size_max'] ?? 5);
        $r['quiz_room_code']     = $comp['quiz_room_code'] ?? '';
        $r['time_limit_minutes'] = intval($comp['time_limit_minutes'] ?? 30);
        $r['max_tab_switches']   = intval($comp['max_tab_switches'] ?? 3);
        $r['conduct_datetime']   = $comp['conduct_datetime'] ?? '';
        $r['end_datetime']       = $comp['end_datetime'] ?? '';
        $r['team_formation_start'] = $comp['team_formation_start'] ?? '';
        $r['team_formation_end']   = $comp['team_formation_end'] ?? '';
        $tfs = !empty($comp['team_formation_start']) ? strtotime((string)$comp['team_formation_start']) : 0;
        $tfe = !empty($comp['team_formation_end']) ? strtotime((string)$comp['team_formation_end']) : 0;
        $r['team_formation_open'] = ($tfs > 0 || $tfe > 0) && ($tfs <= 0 || time() >= $tfs) && ($tfe <= 0 || time() <= $tfe);
        [$ws, $we] = comp_effective_window($comp, $r);
        $r['window_open'] = ($ws <= 0 || time() >= $ws) && ($we <= 0 || time() <= $we);
        $r['window_start'] = $ws > 0 ? date('Y-m-d H:i:s', $ws) : '';
        $r['window_end'] = $we > 0 ? date('Y-m-d H:i:s', $we) : '';
        $r['level_config_excerpt'] = '';
        $r['max_score']          = intval($comp['max_score'] ?? 0);
        $r['result_status']      = $comp['result_status'] ?? 'pending';
        $r['results_published']  = $published;
        $r['evaluated']          = !in_array((string)($comp['comp_type'] ?? ''), ['quiz', 'group_quiz'], true)
            && ($r['eval_score'] !== null && $r['eval_score'] !== '');
        // STRICT PRIVACY: hide quiz scores, answers, eval scores & ranks from participants until results are published!
        if (!$published) {
            $r['quiz_score']    = null;
            $r['score']         = null;
            $r['score_percent'] = null;
            $r['eval_score']    = null;
            $r['eval_comment']  = null;
            $r['quiz_answers']  = null;
            $r['rank']          = null;
            $r['result_rank']   = null;
        }
        if (!empty($r['team_id'])) {
            $tm = DB::query(
                "SELECT registration_id, event_reg_id, participant_name, team_leader_reg_id FROM event_registrations WHERE comp_id = ? AND team_id = ?",
                [$r['comp_id'], $r['team_id']]
            );
            $r['team_members'] = array_map(function ($m) {
                if (!empty($m['event_reg_id'])) $m['registration_id'] = $m['event_reg_id'];
                return $m;
            }, $tm);
        } else {
            $r['team_members'] = [];
        }
    }
    unset($r);
    ok($regs);
}

// ── ADMIN / SUPERADMIN: CREATE & ASSIGN TEAM FOR COMPETITION ────
if (preg_match('#^/competitions/([^/]+)/teams$#', $path, $m) && $method === 'POST') {
    ensure_event_team_cols();
    $claims = require_auth();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp) err('Competition not found', 404);

    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    if (!is_super_admin($claims) && ($event['created_by'] ?? '') !== $claims['sub'] && !in_array($claims['sub'], $editors)) {
        err('Access denied', 403);
    }

    $data = get_request_data();
    $teamName = trim($data['team_name'] ?? '');
    $regIds = $data['registration_ids'] ?? [];
    if ($teamName === '' || !is_array($regIds) || empty($regIds)) {
        err('team_name and registration_ids array are required.', 422);
    }

    $cleanRegIds = array_values(array_filter(array_map(fn($x) => trim((string)$x), $regIds), fn($x) => $x !== ''));
    if (intval($comp['is_team'] ?? 0) === 1) {
        $minSz = max(1, intval($comp['team_size_min'] ?? 2));
        $maxSz = max($minSz, intval($comp['team_size_max'] ?? 5));
        if (count($cleanRegIds) < $minSz || count($cleanRegIds) > $maxSz) {
            err("Team size must be between $minSz and $maxSz members.", 422);
        }
    }
    $teamId = 'TEAM-' . strtoupper(substr(uniqid(), -6));
    $updated = 0;
    $isSA = is_super_admin($claims);
    foreach ($cleanRegIds as $rid) {
        $existingReg = DB::queryFirst(
            "SELECT * FROM event_registrations WHERE comp_id = ? AND (registration_id = ? OR _id = ? OR event_reg_id = ?) LIMIT 1",
            [$comp['comp_id'], $rid, $rid, $rid]
        );
        if (!$existingReg) err("Registration '$rid' not found in this competition.", 404);
        if (($existingReg['reg_status'] ?? 'confirmed') !== 'confirmed') err("Registration '$rid' is not confirmed.", 422);
        if (($existingReg['team_status'] ?? '') === 'approved' && ($existingReg['team_id'] ?? '') !== $teamId && !$isSA) {
            err("Participant $rid is already in an approved team. Only Super Admin can reassign.", 403);
        }
        DB::execute(
            "UPDATE event_registrations SET team_id = ?, team_name = ?, team_status = 'approved', team_leader_reg_id = ? WHERE comp_id = ? AND (registration_id = ? OR _id = ? OR event_reg_id = ?)",
            [$teamId, $teamName, $cleanRegIds[0] ?? '', $comp['comp_id'], $rid, $rid, $rid]
        );
        if ($existingReg && !empty($existingReg['user_id']) && !empty($existingReg['team_id']) && $existingReg['team_id'] !== $teamId) {
            try {
                DB::insert('notifications', [
                    'user_id'    => $existingReg['user_id'],
                    'type'       => 'team_reassigned',
                    'title'      => 'Group Reassigned by Super Admin',
                    'body'       => "Your group for {$comp['title']} has been updated to '$teamName' ($teamId).",
                    'link'       => 'my-account',
                    'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                ]);
            } catch (Throwable $e) {}
        }
        $updated++;
    }
    audit_log('create_competition_team', 'competitions', $comp['comp_id'], "Team $teamName ($teamId): $updated members", $claims);
    ok(['team_id' => $teamId, 'team_name' => $teamName, 'members_assigned' => $updated], "Team '$teamName' created with $updated member(s).");
}

// ── PARTICIPANT: TEAM-UP WINDOW + ELIGIBLE TEAMMATES ──────────
if (preg_match('#^/competitions/([^/]+)/team-candidates$#', $path, $m) && $method === 'GET') {
    ensure_event_team_cols();
    $claims = require_auth();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp) err('Competition not found', 404);
    if (!intval($comp['is_team'] ?? 0)) err('This is an individual competition.', 400);

    // Team-up must use the participant's own event registration ID for this competition.
    $regIdParam = trim((string)($_GET['registration_id'] ?? ''));
    if ($regIdParam !== '') {
        $myReg = DB::queryFirst(
            "SELECT * FROM event_registrations WHERE comp_id = ? AND (registration_id = ? OR event_reg_id = ?) AND user_id = ? AND reg_status != 'cancelled' LIMIT 1",
            [$comp['comp_id'], $regIdParam, $regIdParam, $claims['sub']]
        );
        if (!$myReg) err('This registration ID is not yours or is not for this competition.', 403);
    } else {
        $myReg = DB::queryFirst("SELECT * FROM event_registrations WHERE comp_id = ? AND user_id = ? AND reg_status != 'cancelled' LIMIT 1", [$comp['comp_id'], $claims['sub']]);
    }
    if (!$myReg) err('You must be registered in this competition first.', 403);

    $tfStart = !empty($comp['team_formation_start']) ? strtotime((string)$comp['team_formation_start']) : 0;
    $tfEnd = !empty($comp['team_formation_end']) ? strtotime((string)$comp['team_formation_end']) : 0;
    $nowTs = time();
    $open = true; $reason = '';
    if (($myReg['reg_status'] ?? '') !== 'confirmed') { $open = false; $reason = 'Your registration is not confirmed yet.'; }
    elseif (($myReg['team_status'] ?? '') === 'approved') { $open = false; $reason = 'Your team is already approved.'; }
    elseif (($myReg['team_status'] ?? '') === 'pending_approval') { $open = false; $reason = 'Your team is awaiting approval by the event creator or Super Admin.'; }
    elseif ($tfStart <= 0 && $tfEnd <= 0) { $open = false; $reason = 'Team-up schedule is not set by the organiser yet.'; }
    elseif ($tfStart > 0 && $nowTs < $tfStart) { $open = false; $reason = 'Team-up opens on ' . date('d M Y, h:i A', $tfStart) . '.'; }
    elseif ($tfEnd > 0 && $nowTs > $tfEnd) { $open = false; $reason = 'Team-up window closed on ' . date('d M Y, h:i A', $tfEnd) . '.'; }

    $cands = DB::query(
        "SELECT registration_id, event_reg_id, participant_name, team_id, team_name, team_status, level, institution_name
         FROM event_registrations
         WHERE comp_id = ? AND reg_status = 'confirmed'
           AND registration_id != ?
           AND COALESCE(team_id, '') = ''
           AND COALESCE(team_status, '') NOT IN ('approved','pending_approval')
         ORDER BY participant_name ASC",
        [$comp['comp_id'], $myReg['registration_id']]
    );
    $cands = array_map(function ($c) {
        $c['row_registration_id'] = $c['registration_id'];
        if (!empty($c['event_reg_id'])) $c['registration_id'] = $c['event_reg_id'];
        return $c;
    }, $cands);
    $myTeamMembers = [];
    if (!empty($myReg['team_id'])) {
        $myTeamMembers = DB::query(
            "SELECT registration_id, event_reg_id, participant_name, team_status, team_leader_reg_id FROM event_registrations WHERE comp_id = ? AND team_id = ? ORDER BY registration_id ASC",
            [$comp['comp_id'], $myReg['team_id']]
        );
        $myTeamMembers = array_map(function ($c) {
            $c['row_registration_id'] = $c['registration_id'];
            if (!empty($c['event_reg_id'])) $c['registration_id'] = $c['event_reg_id'];
            return $c;
        }, $myTeamMembers);
    }
    $mySharedRegId = !empty($myReg['event_reg_id']) ? $myReg['event_reg_id'] : $myReg['registration_id'];
    ok([
        'comp_id' => $comp['comp_id'],
        'title' => $comp['title'] ?? '',
        'is_team' => 1,
        'team_size_min' => max(2, intval($comp['team_size_min'] ?? 2)),
        'team_size_max' => max(2, intval($comp['team_size_max'] ?? 5)),
        'team_formation_start' => $comp['team_formation_start'] ?? null,
        'team_formation_end' => $comp['team_formation_end'] ?? null,
        'open' => $open,
        'reason' => $reason,
        'my_registration_id' => $mySharedRegId,
        'my_row_registration_id' => $myReg['registration_id'],
        'my_team_id' => $myReg['team_id'] ?? '',
        'my_team_name' => $myReg['team_name'] ?? '',
        'my_team_status' => $myReg['team_status'] ?? '',
        'my_team_members' => $myTeamMembers,
        'candidates' => $cands,
    ]);
}

// ── PARTICIPANT: SELF-FORM TEAM BY REGISTRATION IDs (NEEDS APPROVAL) ──
if (preg_match('#^/competitions/([^/]+)/self-team$#', $path, $m) && $method === 'POST') {
    ensure_event_team_cols();
    $claims = require_auth();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp) err('Competition not found', 404);
    if (!intval($comp['is_team'] ?? 0)) err('This is an individual competition.', 400);

    $data = get_request_data();
    // The participant must send their own event registration ID for THIS competition.
    $leaderRegId = trim((string)($data['registration_id'] ?? ''));
    if ($leaderRegId === '') err('Your event registration ID is required for team-up.', 422);
    $myReg = DB::queryFirst(
        "SELECT * FROM event_registrations WHERE comp_id = ? AND (registration_id = ? OR event_reg_id = ?) LIMIT 1",
        [$comp['comp_id'], $leaderRegId, $leaderRegId]
    );
    if (!$myReg) err("Registration ID '$leaderRegId' is not registered in this competition.", 404);
    if (($myReg['user_id'] ?? '') !== $claims['sub']) err('You can team up only with your own registration ID for this competition.', 403);
    if (($myReg['reg_status'] ?? '') !== 'confirmed') err('Only confirmed registered participants can team up.', 403);
    if (($myReg['team_status'] ?? '') === 'approved') err('Your team is already approved. Only the creator or Super Admin can change it.', 403);
    if (($myReg['team_status'] ?? '') === 'pending_approval') err('Your team is already submitted and awaiting approval by the event creator or Super Admin.', 409);

    // Team-up window is opened and closed by the event creator or Super Admin.
    $tfStart = !empty($comp['team_formation_start']) ? strtotime((string)$comp['team_formation_start']) : 0;
    $tfEnd = !empty($comp['team_formation_end']) ? strtotime((string)$comp['team_formation_end']) : 0;
    if ($tfStart <= 0 && $tfEnd <= 0) {
        err('Team-up schedule is not set by the organiser yet. The creator or Super Admin will make the teams.', 400);
    }
    $nowTs = time();
    if ($tfStart > 0 && $nowTs < $tfStart) {
        err('Team-up opens on ' . date('d M Y, h:i A', $tfStart) . '. Please come back at that time.', 400);
    }
    if ($tfEnd > 0 && $nowTs > $tfEnd) {
        err('The team-up window closed on ' . date('d M Y, h:i A', $tfEnd) . '. The creator or Super Admin will make the teams.', 400);
    }

    $teamName = trim((string)($data['team_name'] ?? ''));
    $rawMembers = $data['member_reg_ids'] ?? [];
    if (!is_array($rawMembers)) $rawMembers = [];
    $memberIds = array_values(array_unique(array_filter(array_map(fn($x) => trim((string)$x), $rawMembers), fn($x) => $x !== '' && $x !== $leaderRegId)));
    $regIds = array_merge([$leaderRegId], $memberIds);
    if ($teamName === '') err('Unique team name is required.', 422);
    if (mb_strlen($teamName) > 100) err('Team name must be 100 characters or less.', 422);

    $minSize = max(2, intval($comp['team_size_min'] ?? 2));
    $maxSize = max($minSize, intval($comp['team_size_max'] ?? 5));
    if (count($regIds) < $minSize) err("A team must have at least $minSize members.", 422);
    if (count($regIds) > $maxSize) err("Team size cannot exceed $maxSize members.", 422);

    $dupName = DB::queryFirst("SELECT _id FROM event_registrations WHERE comp_id = ? AND LOWER(team_name) = ? AND team_name IS NOT NULL AND team_name != '' LIMIT 1", [$comp['comp_id'], strtolower($teamName)]);
    if ($dupName) err("Team name '$teamName' is already taken. Choose a unique name.", 409);

    foreach ($regIds as $rid) {
        $r = DB::queryFirst("SELECT * FROM event_registrations WHERE comp_id = ? AND (registration_id = ? OR event_reg_id = ?) LIMIT 1", [$comp['comp_id'], $rid, $rid]);
        if (!$r) err("Registration ID '$rid' is not registered in this competition.", 404);
        if (($r['reg_status'] ?? '') !== 'confirmed') err("Participant '$rid' does not have a confirmed registration.", 409);
        if ($rid !== $leaderRegId) {
            if (($r['team_status'] ?? '') === 'approved') err("Participant '$rid' is already in an approved team.", 409);
            if (($r['team_status'] ?? '') === 'pending_approval') err("Participant '$rid' is already in a team that is awaiting approval.", 409);
            if (!empty($r['team_id'])) err("Participant '$rid' is already in a team.", 409);
        }
    }

    $teamId = 'TEAM-' . strtoupper(substr(uniqid(), -6));
    $leaderId = $myReg['registration_id'];
    foreach ($regIds as $rid) {
        DB::execute(
            "UPDATE event_registrations SET team_id = ?, team_name = ?, team_status = 'pending_approval', team_leader_reg_id = ? WHERE comp_id = ? AND (registration_id = ? OR event_reg_id = ?)",
            [$teamId, $teamName, $leaderId, $comp['comp_id'], $rid, $rid]
        );
    }
    // Notify the event creator that a team is waiting for approval (if not the leader).
    try {
        $ev = DB::findOne('events', 'event_id', $comp['event_id']);
        if (!empty($ev['created_by']) && $ev['created_by'] !== $claims['sub']) {
            DB::insert('notifications', [
                'user_id'    => $ev['created_by'],
                'type'       => 'team_approval_pending',
                'title'      => 'Team Approval Pending',
                'body'       => "Team '$teamName' ($teamId) for {$comp['title']} is waiting for your approval.",
                'link'       => 'org_members?panel=events',
                'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
        }
    } catch (Throwable $e) {}
    audit_log('submit_team_for_approval', 'competitions', $comp['comp_id'], "Team $teamName ($teamId): " . implode(',', $regIds), $claims);
    ok(['team_id' => $teamId, 'team_name' => $teamName, 'team_status' => 'pending_approval', 'leader' => $leaderId], "Team '$teamName' submitted for approval. Team-up is complete only after the event creator or Super Admin approves it.");
}

// ── ADMIN / CREATOR: APPROVE SELF-FORMED TEAM ───────────────
if (preg_match('#^/competitions/([^/]+)/teams/([^/]+)/approve$#', $path, $m) && $method === 'POST') {
    ensure_event_team_cols();
    $claims = require_auth();
    $compId = $m[1];
    $teamId = $m[2];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp) err('Competition not found', 404);

    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    if (!is_super_admin($claims) && ($event['created_by'] ?? '') !== $claims['sub'] && ($comp['created_by'] ?? '') !== $claims['sub'] && !in_array($claims['sub'], $editors)) {
        err('Only the event creator or Super Admin can approve teams.', 403);
    }

    $teamRows = DB::query("SELECT * FROM event_registrations WHERE comp_id = ? AND team_id = ?", [$comp['comp_id'], $teamId]);
    if (!$teamRows) err('Team not found in this competition.', 404);
    foreach ($teamRows as $tr) {
        if (($tr['reg_status'] ?? '') !== 'confirmed') err('All team members must have confirmed registrations before approval.', 409);
    }
    if (intval($comp['is_team'] ?? 0) === 1) {
        $minSz = max(1, intval($comp['team_size_min'] ?? 2));
        $maxSz = max($minSz, intval($comp['team_size_max'] ?? 5));
        if (count($teamRows) < $minSz || count($teamRows) > $maxSz) {
            err("Team size must be between $minSz and $maxSz members before approval.", 422);
        }
    }

    $allApproved = true;
    foreach ($teamRows as $tr) { if (($tr['team_status'] ?? '') !== 'approved') { $allApproved = false; break; } }
    if ($allApproved) ok(['team_id' => $teamId, 'team_status' => 'approved'], 'Team is already approved.');

    DB::execute("UPDATE event_registrations SET team_status = 'approved' WHERE comp_id = ? AND team_id = ?", [$comp['comp_id'], $teamId]);
    $members = DB::query("SELECT user_id, team_name FROM event_registrations WHERE comp_id = ? AND team_id = ?", [$comp['comp_id'], $teamId]);
    $notified = [];
    foreach ($members as $mb) {
        $muid = (string)($mb['user_id'] ?? '');
        if ($muid !== '' && !isset($notified[$muid])) {
            $notified[$muid] = true;
            try {
                DB::insert('notifications', [
                    'user_id'    => $muid,
                    'type'       => 'team_approved',
                    'title'      => 'Team Approved',
                    'body'       => "Your team '{$mb['team_name']}' ($teamId) has been approved!",
                    'link'       => 'my-account',
                    'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                ]);
            } catch (Throwable $e) {}
        }
    }
    audit_log('approve_team', 'competitions', $comp['comp_id'], "Team $teamId approved", $claims);
    ok(['team_id' => $teamId, 'team_status' => 'approved'], 'Team approved. Team-up is complete.');
}

// ── ADMIN / CREATOR: REJECT SELF-FORMED TEAM (PENDING ONLY) ──
if (preg_match('#^/competitions/([^/]+)/teams/([^/]+)/reject$#', $path, $m) && $method === 'POST') {
    ensure_event_team_cols();
    $claims = require_auth();
    $compId = $m[1];
    $teamId = $m[2];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp) err('Competition not found', 404);

    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    if (!is_super_admin($claims) && ($event['created_by'] ?? '') !== $claims['sub'] && ($comp['created_by'] ?? '') !== $claims['sub'] && !in_array($claims['sub'], $editors)) {
        err('Only the event creator or Super Admin can reject teams.', 403);
    }

    $teamRows = DB::query("SELECT * FROM event_registrations WHERE comp_id = ? AND team_id = ?", [$comp['comp_id'], $teamId]);
    if (!$teamRows) err('Team not found in this competition.', 404);
    foreach ($teamRows as $tr) {
        if (($tr['team_status'] ?? '') === 'approved') err('Approved teams cannot be rejected.', 409);
    }
    $data = get_request_data();
    $reason = trim((string)($data['reason'] ?? ''));
    DB::execute(
        "UPDATE event_registrations SET team_id = '', team_name = '', team_status = '', team_leader_reg_id = '' WHERE comp_id = ? AND team_id = ? AND team_status = 'pending_approval'",
        [$comp['comp_id'], $teamId]
    );
    $notified = [];
    foreach ($teamRows as $mb) {
        $muid = (string)($mb['user_id'] ?? '');
        if ($muid !== '' && !isset($notified[$muid])) {
            $notified[$muid] = true;
            try {
                DB::insert('notifications', [
                    'user_id'    => $muid,
                    'type'       => 'team_rejected',
                    'title'      => 'Team Request Rejected',
                    'body'       => "Your team '{$mb['team_name']}' for {$comp['title']} was not approved." . ($reason ? (' Reason: ' . $reason) : ' You can submit a new team during the team-up window.'),
                    'link'       => 'my-account',
                    'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                ]);
            } catch (Throwable $e) {}
        }
    }
    audit_log('reject_team', 'competitions', $comp['comp_id'], "Team $teamId rejected" . ($reason ? (": $reason") : ''), $claims);
    ok(['team_id' => $teamId, 'team_status' => 'rejected'], 'Team rejected. Participants can submit a new team during the window.');
}

// ── ISSUE PARTICIPATION OR WINNER CERTIFICATES FOR COMPETITION ──
if (preg_match('#^/competitions/([^/]+)/issue-certificates$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp) err('Competition not found', 404);

    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    if (!is_super_admin($claims) && ($event['created_by'] ?? '') !== $claims['sub'] && !in_array($claims['sub'], $editors)) {
        err('Access denied', 403);
    }

    $data = get_request_data();
    $mode = ($data['mode'] ?? 'participation') === 'winner' ? 'winner' : 'participation';
    $tplId = trim($data['template_id'] ?? ($mode === 'winner' ? ($comp['winner_cert_template_id'] ?? '') : ($comp['participation_cert_template_id'] ?? '')));
    if ($tplId === '') err("Please select a $mode certificate template first.", 422);
    $startSerial = intval($data['start_serial'] ?? 0);

    // Number format for event certificates: AISU{EventCode}{CompetitionCode}{Year}{Serial}
    $evCodeForCert = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string)($event['event_code'] ?? ($comp['event_code'] ?? '')))) ?: 'EV';
    $compCodeForCert = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string)($comp['comp_type_code'] ?? ''))) ?: 'CERT';
    $yearForCert = gmdate('Y');
    $certSeqName = 'cert_' . $evCodeForCert . '_' . $compCodeForCert . '_' . $yearForCert;
    if ($startSerial > 0) DB::setSeqStart($certSeqName, $startSerial);
    $certCodePrefix = 'AISU' . $evCodeForCert . $compCodeForCert . $yearForCert;

    $regs = DB::query("SELECT * FROM event_registrations WHERE comp_id = ? AND reg_status = 'confirmed' ORDER BY _id ASC", [$comp['comp_id']]);
    $winnersCount = max(1, intval($comp['winners_count'] ?? 1));
    $runnersCount = max(0, intval($comp['runners_count'] ?? 2));
    $maxAwardRank = $winnersCount + $runnersCount;
    $issued = 0;
    foreach ($regs as $r) {
        $rankVal = intval($r['result_rank'] ?? $r['rank'] ?? 0);
        $isAwardee = ($rankVal >= 1 && $rankVal <= $maxAwardRank);
        if ($mode === 'winner' && !$isAwardee) continue;
        if ($mode === 'participation' && $isAwardee) continue; // Winners & runners get separate winner template

        $certNum = sprintf('%s%06d', $certCodePrefix, DB::nextSequence($certSeqName));
        if ($mode === 'winner') {
            $certType = ($rankVal <= $winnersCount)
                ? ('Winner - Rank #' . $rankVal)
                : ('Runner-up #' . ($rankVal - $winnersCount) . ' (Rank #' . $rankVal . ')');
        } else {
            $certType = 'Participation';
        }
        DB::insert('certificates', [
            'cert_number'        => $certNum,
            'participant_name'   => $r['participant_name'] ?? $r['registration_id'],
            'holder_name'        => $r['participant_name'] ?? $r['registration_id'],
            'participant_email'  => $r['participant_email'] ?? '',
            'participant_mobile' => $r['participant_mobile'] ?? '',
            'participant_id'     => $r['registration_id'],
            'registration_id'    => $r['registration_id'],
            'event_id'           => $event['event_id'] ?? '',
            'comp_id'            => $comp['comp_id'] ?? '',
            'event_name'         => $event['title'] ?? ($event['event_id'] ?? ''),
            'competition_name'   => $comp['title'] ?? ($comp['comp_id'] ?? ''),
            'program'            => $comp['title'] . ' (' . ($event['title'] ?? '') . ')',
            'prog_code'          => $comp['comp_type_code'] ?? 'CERT',
            'cert_type'          => $certType,
            'template_id'        => $tplId,
            'issued_by_name'     => $claims['name'] ?? '',
            'issued_at'          => gmdate('Y-m-d\TH:i:s\Z'),
            'issued_by'          => $claims['sub'],
            'status'             => 'valid',
        ]);
        if (!empty($r['participant_email']) && function_exists('send_certificate_issued')) {
            try {
                send_certificate_issued(
                    $r['participant_email'],
                    $r['participant_name'] ?? $r['registration_id'],
                    $certNum,
                    $certType,
                    $comp['title'] . ' (' . ($event['title'] ?? '') . ')'
                );
            } catch (Throwable $e) {}
        }
        $issued++;
    }
    audit_log('issue_competition_certs', 'competitions', $comp['comp_id'], "Mode: $mode, Issued: $issued, Tpl: $tplId", $claims);
    ok(['issued' => $issued, 'mode' => $mode], "$issued $mode certificate(s) issued.");
}

// ── GROUP QUIZ: GENERATE / SCHEDULE MULTI-BATCHES ────────────
if (preg_match('#^/competitions/([^/]+)/batches$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp) err('Competition not found', 404);

    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    if (!is_super_admin($claims) && ($event['created_by'] ?? '') !== $claims['sub'] && !in_array($claims['sub'], $editors)) {
        err('Access denied', 403);
    }

    $data = get_request_data();
    $maxPerBatch = max(2, min(10, intval($data['max_groups_per_batch'] ?? 10)));
    $winnersLimit = max(1, min(3, intval($data['winners_per_batch'] ?? 1)));
    $stage = max(1, intval($data['stage'] ?? 1));
    $startTime = trim($data['start_datetime'] ?? gmdate('Y-m-d\TH:i'));
    $intervalMins = max(15, intval($data['interval_minutes'] ?? 60));

    $teams = $data['team_names'] ?? null;
    if (!is_array($teams) || empty($teams)) {
        $rows = DB::query("SELECT DISTINCT team_name FROM event_registrations WHERE comp_id = ? AND team_name IS NOT NULL AND team_name <> ''", [$comp['comp_id']]);
        $teams = array_column($rows, 'team_name');
    }
    if (empty($teams)) err('No groups/teams found for this competition.', 422);

    $chunks = array_chunk(array_values($teams), $maxPerBatch);
    $createdBatches = [];
    $baseTs = strtotime($startTime) ?: time();

    foreach ($chunks as $idx => $groupSlice) {
        $bNum = $idx + 1;
        $roomCode = 'QR-' . $comp['comp_id'] . '-S' . $stage . 'B' . $bNum;
        $sched = date('Y-m-d H:i', $baseTs + ($idx * $intervalMins * 60));

        $batchDoc = DB::insert('quiz_batches', [
            'comp_id'         => $comp['comp_id'],
            'stage'           => $stage,
            'batch_number'    => $bNum,
            'room_code'       => $roomCode,
            'scheduled_at'    => $sched,
            'max_groups'      => $maxPerBatch,
            'winners_limit'   => $winnersLimit,
            'is_final'        => count($chunks) === 1 ? 1 : 0,
            'team_ids'        => json_encode($groupSlice),
            'winner_team_ids' => json_encode([]),
            'status'          => 'scheduled',
        ]);

        // Ensure dedicated quiz_room exists for this batch
        $existingRoom = DB::queryFirst("SELECT room_code FROM quiz_rooms WHERE room_code = ?", [$roomCode]);
        if (!$existingRoom) {
            DB::execute(
                "INSERT INTO quiz_rooms (room_code, comp_id, event_id, room_name, max_teams, time_limit_minutes, status, participants, teams, questions, current_q, answers, chat, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, 'waiting', '[]', ?, ?, -1, '{}', '[]', ?)",
                [$roomCode, $comp['comp_id'], $comp['event_id'], $comp['title'] . " (Stage $stage - Batch $bNum)", $maxPerBatch, intval($comp['time_limit_minutes'] ?? 30) ?: 30, json_encode($groupSlice), is_string($comp['questions'] ?? '') ? $comp['questions'] : json_encode($comp['questions'] ?? []), $claims['sub']]
            );
        }
        $createdBatches[] = $batchDoc;
    }

    audit_log('create_quiz_batches', 'competitions', $comp['comp_id'], "Stage $stage: " . count($createdBatches) . " batch(es)", $claims);
    ok($createdBatches, count($createdBatches) . " batch(es) scheduled for Stage $stage.", 201);
}

// ── GROUP QUIZ: LIST BATCHES ─────────────────────────────────
if (preg_match('#^/competitions/([^/]+)/batches$#', $path, $m) && $method === 'GET') {
    $compId = $m[1];
    $batches = DB::query("SELECT * FROM quiz_batches WHERE comp_id = ? ORDER BY stage ASC, batch_number ASC", [$compId]);
    ok($batches);
}

// ── GROUP QUIZ: RECORD WINNERS FOR A BATCH ───────────────────
if (preg_match('#^/(?:events/)?batches/([^/]+)/winners$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $batch = DB::findById('quiz_batches', $m[1]);
    if (!$batch) err('Batch not found', 404);
    $comp = DB::findOne('competitions', 'comp_id', $batch['comp_id']);
    $event = $comp ? DB::findOne('events', 'event_id', $comp['event_id']) : null;
    $rawEd = $event ? ($event['editor_ids'] ?? []) : [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    if (!is_super_admin($claims) && (!$event || (($event['created_by'] ?? '') !== $claims['sub'] && !in_array($claims['sub'], $editors)))) {
        err('Access denied', 403);
    }

    $data = get_request_data();
    $winners = array_values(array_filter(array_map('trim', $data['winner_teams'] ?? [])));
    if (empty($winners)) err('Specify at least one winning team.', 422);

    $isFinal = !empty($batch['is_final']);
    $requestedCount = isset($data['winner_count'])
        ? intval($data['winner_count'])
        : intval($batch['winners_limit'] ?? count($winners));
    $maxAllowed = $isFinal ? max(1, min(4, $requestedCount)) : max(1, min(3, $requestedCount));
    if (count($winners) > $maxAllowed) {
        err(($isFinal ? 'Final batch allows at most ' : 'Batch allows at most ') . "$maxAllowed winner group(s).", 422);
    }

    $titlesMap = [
        1 => ['1st Winner'],
        2 => ['1st Winner', '2nd Winner'],
        3 => ['1st Winner', '2nd Winner', '3rd Runner'],
        4 => ['1st Winner', '2nd Winner', '3rd Winner', '4th Runner'],
    ];
    $labels = $isFinal ? ($titlesMap[count($winners)] ?? $titlesMap[4]) : array_map(fn($i) => "Qualifier #" . ($i + 1), array_keys($winners));
    $ranked = [];
    foreach ($winners as $idx => $teamName) {
        $ranked[] = [
            'rank'      => $idx + 1,
            'title'     => $labels[$idx] ?? ('Winner #' . ($idx + 1)),
            'team_name' => $teamName,
        ];
    }

    DB::updateOne('quiz_batches', $batch['_id'], [
        'winners_limit'   => $maxAllowed,
        'winner_team_ids' => json_encode($winners),
        'status'          => 'completed',
    ]);

    // Auto-link Group Quiz final batch winners & runners to awards + blind photo collection
    $photosRequested = 0;
    if ($isFinal && $comp) {
        foreach (DB::findMany('awards', null, null, ['comp_id' => $comp['comp_id']]) as $old) {
            DB::deleteOne('awards', $old['_id']);
        }
        $isPublished = in_array($comp['result_status'] ?? '', ['approved', 'published'], true);
        $winLimit = max(1, intval($comp['winners_count'] ?? 1));
        foreach ($winners as $idx => $teamName) {
            $pos = $idx + 1;
            $lbl = strtolower((string)($labels[$idx] ?? ''));
            $atype = (strpos($lbl, 'runner') !== false || $pos > $winLimit) ? 'runner' : 'winner';
            $tRegs = DB::query("SELECT * FROM event_registrations WHERE comp_id = ? AND LOWER(team_name) = ?", [$comp['comp_id'], strtolower($teamName)]);
            $targets = [];
            $seen = [];
            foreach ($tRegs as $tr) {
                $em = strtolower(trim((string)($tr['participant_email'] ?? '')));
                $nm = trim((string)($tr['participant_name'] ?? ''));
                if ($nm === '') continue;
                $k = $em ?: strtolower($nm);
                if (isset($seen[$k])) continue;
                $seen[$k] = true;
                $targets[] = ['name' => $nm, 'email' => $em, 'user_id' => $tr['user_id'] ?? '', 'team_id' => $tr['team_id'] ?? '', 'level' => $tr['level'] ?? ''];
            }
            if (!$targets) {
                $targets[] = ['name' => $teamName, 'email' => '', 'user_id' => '', 'team_id' => '', 'level' => ''];
            }
            foreach ($targets as $t) {
                $user = !empty($t['user_id']) ? DB::findOne('users', '_id', $t['user_id']) : ($t['email'] ? DB::queryFirst("SELECT * FROM users WHERE LOWER(email) = ?", [$t['email']]) : null);
                $award = DB::insert('awards', [
                    'comp_id'     => $comp['comp_id'],
                    'user_id'     => $user['_id'] ?? '',
                    'name'        => substr($t['name'], 0, 120),
                    'email'       => $t['email'],
                    'category'    => !empty($t['level']) ? ('Level-' . $t['level']) : '',
                    'position'    => $pos,
                    'award_type'  => $atype,
                    'team_id'     => $t['team_id'],
                    'team_name'   => $teamName,
                    'declared_by' => $claims['sub'] ?? '',
                    'declared_at' => gmdate('Y-m-d\TH:i:s\Z'),
                ]);
                send_blind_award_photo_request($award, $user, $isPublished);
                $photosRequested++;
            }
        }
    }

    ok(['batch_id' => $batch['_id'], 'is_final' => $isFinal, 'winners' => $winners, 'ranked_winners' => $ranked, 'photos_requested' => $photosRequested], 'Batch winners saved.');
}

// ── EXAM-MODE QUIZ: START & SUBMIT (event_registrations) ─────
// ── EXAM-MODE QUIZ: START, PROCTORING EVENTS, EXTENSION & SUBMIT ─
if (!function_exists('ensure_proctoring_events_schema')) {
    function ensure_proctoring_events_schema(): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            DB::execute("CREATE TABLE IF NOT EXISTS proctoring_events (
                _id              VARCHAR(64)   PRIMARY KEY,
                event_id         VARCHAR(64)   DEFAULT '',
                comp_id          VARCHAR(64)   NOT NULL,
                registration_id  VARCHAR(64)   NOT NULL,
                user_id          VARCHAR(64)   DEFAULT '',
                event_type       VARCHAR(48)   NOT NULL,
                inactive_ms      INT           DEFAULT 0,
                screenshot_file  VARCHAR(255)  DEFAULT '',
                meta_json        TEXT          DEFAULT NULL,
                client_ts        VARCHAR(40)   DEFAULT '',
                server_ts        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_pe_reg (registration_id),
                KEY idx_pe_comp (comp_id),
                KEY idx_pe_type (event_type)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            DB::execute("ALTER TABLE event_registrations ADD COLUMN IF NOT EXISTS quiz_session_token VARCHAR(64) DEFAULT ''");
            DB::execute("ALTER TABLE event_registrations ADD COLUMN IF NOT EXISTS quiz_extended_minutes INT DEFAULT 0");
            DB::execute("ALTER TABLE event_registrations ADD COLUMN IF NOT EXISTS quiz_active_time_ms INT DEFAULT NULL");
            DB::execute("ALTER TABLE event_registrations ADD COLUMN IF NOT EXISTS quiz_inactive_time_ms INT DEFAULT NULL");
            DB::execute("ALTER TABLE event_registrations ADD COLUMN IF NOT EXISTS quiz_elapsed_time_ms INT DEFAULT NULL");
            DB::execute("ALTER TABLE event_registrations ADD COLUMN IF NOT EXISTS quiz_reconnect_count INT DEFAULT 0");
            DB::execute("ALTER TABLE event_registrations ADD COLUMN IF NOT EXISTS quiz_fullscreen_exits INT DEFAULT 0");
        } catch (Throwable $e) {}
    }
}

if (preg_match('#^/(?:events/)?competitions/([^/]+)/proctoring-event$#', $path, $m) && $method === 'POST') {
    ensure_proctoring_events_schema();
    $claims = require_auth();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp) err('Competition not found', 404);
    $reg = DB::queryFirst("SELECT * FROM event_registrations WHERE comp_id = ? AND user_id = ? LIMIT 1", [$comp['comp_id'], $claims['sub']]);
    if (!$reg) err('Registration not found', 403);

    $data = !empty($_POST) ? $_POST : get_request_data();
    $allowedTypes = ['tab_switch','blur','focus','fullscreen_exit','fullscreen_enter','reload','reconnect','copy_attempt','context_menu','multi_session','cam_denied','mic_denied','face_missing','multi_face','screenshot','heartbeat'];
    $evType = strtolower(trim((string)($data['event_type'] ?? 'tab_switch')));
    if (!in_array($evType, $allowedTypes, true)) err('Invalid event_type.', 422);
    $inactiveMs = max(0, min(86400000, intval($data['inactive_ms'] ?? 0)));

    // Optional consent-based screenshot (base64 JPEG/PNG OR multipart file <= 1 MB)
    $shotFile = '';
    $shotDir = UPLOAD_DIR . '/proctoring';
    if (!is_dir($shotDir)) @mkdir($shotDir, 0755, true);
    if (!empty($_FILES['screenshot']['tmp_name'])) {
        $f = $_FILES['screenshot'];
        $ext = strtolower(pathinfo((string)($f['name'] ?? ''), PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) && intval($f['size'] ?? 0) <= 1024 * 1024) {
            $fn = 'proc_' . bin2hex(random_bytes(8)) . '.' . $ext;
            if (move_uploaded_file($f['tmp_name'], $shotDir . '/' . $fn)) $shotFile = $fn;
        }
    } elseif (!empty($data['screenshot_data']) && preg_match('#^data:image/(jpeg|jpg|png|webp);base64,(.+)$#i', (string)$data['screenshot_data'], $bm)) {
        $bin = base64_decode($bm[2], true);
        if ($bin && strlen($bin) <= 1024 * 1024) {
            $ext = strtolower($bm[1]) === 'jpeg' ? 'jpg' : strtolower($bm[1]);
            $fn = 'proc_' . bin2hex(random_bytes(8)) . '.' . $ext;
            if (@file_put_contents($shotDir . '/' . $fn, $bin)) $shotFile = $fn;
        }
    }

    DB::insert('proctoring_events', [
        'event_id'        => (string)($comp['event_id'] ?? ''),
        'comp_id'         => (string)$comp['comp_id'],
        'registration_id' => (string)$reg['registration_id'],
        'user_id'         => (string)$claims['sub'],
        'event_type'      => $evType,
        'inactive_ms'     => $inactiveMs,
        'screenshot_file' => $shotFile,
        'meta_json'       => json_encode(array_slice(is_array($data['meta'] ?? null) ? $data['meta'] : [], 0, 10)),
        'client_ts'       => mb_substr((string)($data['client_ts'] ?? ''), 0, 40),
        'server_ts'       => gmdate('Y-m-d H:i:s'),
    ]);

    if ($evType === 'tab_switch') {
        DB::execute("UPDATE event_registrations SET quiz_tab_switches = COALESCE(quiz_tab_switches,0) + 1 WHERE _id = ?", [$reg['_id']]);
    } elseif ($evType === 'fullscreen_exit') {
        DB::execute("UPDATE event_registrations SET quiz_fullscreen_exits = COALESCE(quiz_fullscreen_exits,0) + 1 WHERE _id = ?", [$reg['_id']]);
    } elseif ($evType === 'reload' || $evType === 'reconnect') {
        DB::execute("UPDATE event_registrations SET quiz_reconnect_count = COALESCE(quiz_reconnect_count,0) + 1 WHERE _id = ?", [$reg['_id']]);
    }
    if ($inactiveMs > 0) {
        DB::execute("UPDATE event_registrations SET quiz_inactive_time_ms = COALESCE(quiz_inactive_time_ms,0) + ? WHERE _id = ?", [$inactiveMs, $reg['_id']]);
    }
    if ($shotFile !== '') {
        DB::execute("UPDATE event_registrations SET camera_recorded = 1 WHERE _id = ?", [$reg['_id']]);
    }
    ok(['recorded' => true, 'event_type' => $evType, 'screenshot_file' => $shotFile]);
}

// ── EXTEND EVENT REGISTRATION TIME (creator / editor / Super Admin) ──
if (preg_match('#^/events/([^/]+)/extend-registration$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $eventId = $m[1];
    $event = DB::findOne('events', 'event_id', $eventId) ?? DB::findById('events', $eventId);
    if (!$event) err('Event not found', 404);
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    $hasEdit = is_super_admin($claims) || ($event['created_by'] ?? '') === $claims['sub'] || in_array($claims['sub'] ?? '', $editors, true);
    if (!$hasEdit) err('Only the event creator, editor or Super Admin can extend registration time.', 403);

    $data = get_request_data();
    $extraMin = intval($data['extra_minutes'] ?? 0);
    if ($extraMin < 1 || $extraMin > 60 * 24 * 60) err('extra_minutes must be between 1 and 86400.', 422);
    $base = !empty($event['registration_end']) ? strtotime((string)$event['registration_end']) : time();
    if ($base < time() && empty($data['allow_past'])) {
        // Extending an already-closed window starts from now.
        $base = time();
    }
    $newEnd = date('Y-m-d H:i:s', $base + ($extraMin * 60));
    DB::updateOne('events', $event['_id'], ['registration_end' => $newEnd]);
    audit_log('extend_event_registration', 'events', $event['event_id'], "+$extraMin min, new end $newEnd", $claims);
    ok(['event_id' => $event['event_id'], 'extra_minutes_added' => $extraMin, 'registration_end' => $newEnd], 'Event registration time extended by +' . $extraMin . ' minutes.');
}

// ── EDIT / CANCEL MY EVENT REGISTRATION (before registration end) ──
if (preg_match('#^/(?:events/)?registrations/([^/]+)$#', $path, $m) && in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
    ensure_event_team_cols();
    $claims = require_auth();
    $reg = DB::findOne('event_registrations', 'registration_id', $m[1]) ?? DB::findById('event_registrations', $m[1]);
    if (!$reg) err('Registration not found', 404);
    if (($reg['user_id'] ?? '') !== ($claims['sub'] ?? '')) err('You can only edit your own registration.', 403);
    if (($reg['reg_status'] ?? '') === 'cancelled') err('This registration is cancelled.', 400);
    $event = DB::findOne('events', 'event_id', $reg['event_id'] ?? '');
    if (!$event) err('Event not found.', 404);
    $now = time();
    if (!empty($event['registration_end']) && $now > strtotime((string)$event['registration_end'])) {
        err('Registration has closed for this event. Editing is not allowed now.', 400);
    }
    if (!empty($reg['team_id'])) err('You are part of a team. Contact the event creator to make changes.', 400);

    if ($method === 'DELETE') {
        if (!empty($reg['submitted_at']) || !empty($reg['submission_file']) || !empty($reg['submission_link']) || !empty($reg['submission_desc'])) {
            err('You have already submitted an entry for this competition. Cancel is not allowed.', 400);
        }
        DB::updateOne('event_registrations', $reg['_id'], ['reg_status' => 'cancelled', 'cancelled_at' => gmdate('Y-m-d\TH:i:s\Z'), 'cancelled_by' => 'participant']);
        audit_log('cancel_event_registration', 'event_registrations', $reg['registration_id'], 'Cancelled by participant', $claims);
        ok(['registration_id' => $reg['registration_id'], 'reg_status' => 'cancelled'], 'Registration cancelled.');
    }

    $data = get_request_data();
    $newCompId = trim((string)($data['comp_id'] ?? $reg['comp_id']));
    $reqLevel = intval($data['level'] ?? $reg['level'] ?? 1);
    $comp = DB::findOne('competitions', 'comp_id', $newCompId) ?? DB::findById('competitions', $newCompId);
    if (!$comp) err('Competition not found', 404);
    if (($comp['event_id'] ?? '') !== ($event['event_id'] ?? '')) err('Competition does not belong to this event.', 422);
    if (!in_array($comp['status'], ['upcoming', 'open'])) err('Registration is not open for the selected competition.', 400);
    if ($newCompId !== $reg['comp_id']) {
        $dup = DB::queryFirst(
            "SELECT _id FROM event_registrations WHERE comp_id = ? AND user_id = ? AND reg_status != 'cancelled' LIMIT 1",
            [$newCompId, $claims['sub']]
        );
        if ($dup) err('You are already registered for this competition.');
    }
    // Level eligibility
    $rawLvls = $comp['levels'] ?? [];
    $allowedLevels = is_array($rawLvls) ? $rawLvls : (json_decode($rawLvls ?: '[]', true) ?: []);
    $levelMatch = empty($allowedLevels) || in_array($reqLevel, $allowedLevels) || in_array("Level-$reqLevel", $allowedLevels) || in_array((string)$reqLevel, $allowedLevels);
    if (!$levelMatch) {
        foreach ($allowedLevels as $al) {
            if (stripos((string)$al, "Level-$reqLevel") !== false || stripos((string)$al, "Level $reqLevel") !== false) { $levelMatch = true; break; }
        }
    }
    if (!$levelMatch) err("Level $reqLevel is not available for this competition.", 422);
    $levelCfgRaw = $event['level_config'] ?? [];
    $levelCfg = is_array($levelCfgRaw) ? $levelCfgRaw : (json_decode((string)$levelCfgRaw ?: '{}', true) ?: []);
    $lvlKey = 'Level-' . $reqLevel;
    $lvlCfg = $levelCfg[$lvlKey] ?? null;
    if (is_array($lvlCfg)) {
        $allowedTypes = is_array($lvlCfg['types'] ?? null) ? $lvlCfg['types'] : array_filter(array_map('trim', explode(',', (string)($lvlCfg['types'] ?? ''))));
        if (!empty($allowedTypes) && !in_array(strtolower((string)($comp['comp_type'] ?? '')), array_map('strtolower', $allowedTypes), true)) {
            err('This competition type is not open for ' . $lvlKey . '.', 422);
        }
    }
    // Quota (excluding this registration itself)
    if ($newCompId !== $reg['comp_id'] || $reqLevel !== intval($reg['level'] ?? 1)) {
        $maxComp = max(1, intval($event['max_competitions_per_participant'] ?? 1));
        $lvlMax = (is_array($lvlCfg) && !empty($lvlCfg['max_competitions'])) ? max(1, intval($lvlCfg['max_competitions'])) : $maxComp;
        $effMax = min($maxComp, $lvlMax);
        $cntLvl = DB::queryFirst("SELECT COUNT(*) AS cnt FROM event_registrations WHERE event_id = ? AND user_id = ? AND level = ? AND reg_status != 'cancelled' AND _id != ?", [$event['event_id'], $claims['sub'], $reqLevel, $reg['_id']]);
        if (intval($cntLvl['cnt'] ?? 0) >= $effMax) err("You can register for at most $effMax competition(s) in $lvlKey.");
        $cntAll = DB::queryFirst("SELECT COUNT(*) AS cnt FROM event_registrations WHERE event_id = ? AND user_id = ? AND reg_status != 'cancelled' AND _id != ?", [$event['event_id'], $claims['sub'], $reg['_id']]);
        if (intval($cntAll['cnt'] ?? 0) >= $maxComp) err("You can register for at most $maxComp competition(s) in this event.");
    }
    $profile = event_registration_profile((string)$claims['sub']);
    $upd = ['comp_id' => $newCompId, 'level' => $reqLevel];
    if (isset($data['state'])) $upd['state'] = trim((string)$data['state']) !== '' ? trim((string)$data['state']) : ($profile['state']);
    if (isset($data['institution_name'])) {
        $inst = trim((string)$data['institution_name']);
        if ($inst === '') err('Institution name is required.', 422);
        $upd['institution_name'] = $inst;
    }
    if (isset($data['institution_contact'])) $upd['institution_contact'] = trim((string)$data['institution_contact']);
    if (isset($data['dob'])) $upd['dob'] = trim((string)$data['dob']) !== '' ? trim((string)$data['dob']) : null;
    DB::updateOne('event_registrations', $reg['_id'], $upd);
    audit_log('edit_event_registration', 'event_registrations', $reg['registration_id'], 'Edited by participant', $claims);
    ok(['registration_id' => $reg['registration_id'], 'comp_id' => $newCompId, 'level' => $reqLevel], 'Registration updated.');
}

if (preg_match('#^/(?:events/)?competitions/([^/]+)/grant-extension$#', $path, $m) && $method === 'POST') {
    ensure_proctoring_events_schema();
    $claims = require_auth();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp) err('Competition not found', 404);
    $event = DB::findOne('events', 'event_id', $comp['event_id']);
    $rawEd = $event['editor_ids'] ?? [];
    $editors = is_array($rawEd) ? $rawEd : (json_decode($rawEd ?: '[]', true) ?: []);
    $hasEdit = is_super_admin($claims) || ($event && ($event['created_by'] ?? '') === $claims['sub']) || in_array($claims['sub'] ?? '', $editors, true) || ($comp['created_by'] ?? '') === ($claims['sub'] ?? '');
    if (!$hasEdit) err('Only the event/competition creator or Super Admin can extend the time.', 403);

    $data = get_request_data();
    $regId = trim((string)($data['registration_id'] ?? ''));
    $extraMin = max(1, min(1440, intval($data['extra_minutes'] ?? 0)));
    if ($extraMin <= 0) err('extra_minutes (1-1440) is required.', 422);

    if ($regId === '') {
        // Competition-level extension: extends the attempt window for every participant.
        $newTotal = max(0, intval($comp['extension_minutes'] ?? 0)) + $extraMin;
        DB::updateOne('competitions', $comp['_id'], ['extension_minutes' => $newTotal]);
        audit_log('grant_competition_extension', 'competitions', $comp['comp_id'], "+$extraMin min (total $newTotal)", $claims);
        ok(['comp_id' => $comp['comp_id'], 'extra_minutes_added' => $extraMin, 'extension_minutes' => $newTotal], "Competition time extended by +$extraMin minutes.");
    }

    $reg = DB::queryFirst("SELECT * FROM event_registrations WHERE comp_id = ? AND (registration_id = ? OR _id = ? OR event_reg_id = ?) LIMIT 1", [$compId, $regId, $regId, $regId]);
    if (!$reg) err('Registration not found.', 404);
    DB::execute("UPDATE event_registrations SET quiz_extended_minutes = COALESCE(quiz_extended_minutes,0) + ? WHERE _id = ?", [$extraMin, $reg['_id']]);
    audit_log('grant_quiz_extension', 'event_registrations', $reg['registration_id'], "+$extraMin min", $claims);
    ok(['registration_id' => $reg['registration_id'], 'extra_minutes_added' => $extraMin], "Granted +$extraMin minutes.");
}

if (preg_match('#^/(?:events/)?competitions/([^/]+)/start-quiz$#', $path, $m) && $method === 'POST') {
    ensure_proctoring_events_schema();
    $claims = require_auth();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp) err('Competition not found', 404);
    if (($comp['comp_type'] ?? '') !== 'quiz') err('Not an exam-mode quiz competition', 400);

    $reg = DB::queryFirst(
        "SELECT * FROM event_registrations WHERE comp_id = ? AND user_id = ? AND reg_status = 'confirmed' LIMIT 1",
        [$comp['comp_id'], $claims['sub']]
    );
    if (!$reg) err('Confirmed registration not found for your account', 403);
    if (!empty($reg['quiz_disqualified'])) {
        $dqReason = trim((string)($reg['disqualification_reason'] ?? ''));
        err('You have been disqualified from this quiz' . ($dqReason !== '' ? ': ' . $dqReason : ''), 403);
    }
    if (!empty($reg['quiz_submitted_at'])) err('You have already submitted this quiz', 400);

    // Schedule window: attempts are allowed only between conduct time and end time (+ extension).
    [$winStart, $winEnd] = comp_effective_window($comp, $reg);
    $nowTs = time();
    if ($winStart > 0 && $nowTs < $winStart) {
        err('This quiz is scheduled to start at ' . date('d M Y, h:i A', $winStart) . '. You cannot attempt it before the start time.', 400);
    }
    if ($winEnd > 0 && $nowTs > $winEnd) {
        err('The attempt window for this quiz is over. Ask the event creator or Super Admin to extend the time.', 400);
    }

    $isReconnect = !empty($reg['quiz_started_at']);
    $startedAt = $isReconnect ? (string)$reg['quiz_started_at'] : gmdate('Y-m-d H:i:s');
    $sessToken = bin2hex(random_bytes(16));
    if (!$isReconnect) {
        DB::updateOne('event_registrations', $reg['_id'], [
            'quiz_started_at'    => $startedAt,
            'quiz_session_token' => $sessToken,
        ]);
    } else {
        // Record reconnect / potential concurrent session event
        DB::insert('proctoring_events', [
            'event_id'        => (string)($comp['event_id'] ?? ''),
            'comp_id'         => (string)$comp['comp_id'],
            'registration_id' => (string)$reg['registration_id'],
            'user_id'         => (string)$claims['sub'],
            'event_type'      => !empty($reg['quiz_session_token']) ? 'multi_session' : 'reconnect',
            'inactive_ms'     => 0,
            'meta_json'       => json_encode(['note' => 'Quiz session reopened/reconnected']),
            'server_ts'       => gmdate('Y-m-d H:i:s'),
        ]);
        DB::execute("UPDATE event_registrations SET quiz_reconnect_count = COALESCE(quiz_reconnect_count,0) + 1, quiz_session_token = ? WHERE _id = ?", [$sessToken, $reg['_id']]);
    }

    $limitMin = (intval($comp['time_limit_minutes'] ?? 30) ?: 30)
        + intval($comp['extension_minutes'] ?? 0)
        + intval($reg['quiz_extended_minutes'] ?? 0);
    $expiresTs = strtotime($startedAt . ' UTC') + ($limitMin * 60);
    if ($winEnd > 0 && $winEnd < $expiresTs) $expiresTs = $winEnd;
    $serverRemainingSec = max(0, $expiresTs - time());

    $qs = is_array($comp['questions'] ?? null) ? $comp['questions'] : (json_decode($comp['questions'] ?? '[]', true) ?: []);
    // Assign deterministic IDs before shuffling so grading matches accurately
    foreach ($qs as $origIdx => &$qItem) {
        if (empty($qItem['id'])) $qItem['id'] = 'q_' . $origIdx;
    }
    unset($qItem);
    shuffle($qs);
    $qpp = intval($comp['questions_per_participant'] ?? 0);
    if ($qpp > 0 && count($qs) > $qpp) $qs = array_slice($qs, 0, $qpp);

    $safeQ = [];
    $assignedQids = [];
    $totalMarks = 0;
    foreach ($qs as $idx => $q) {
        $qid = (string)$q['id'];
        $marks = max(1, intval($q['marks'] ?? 1));
        $totalMarks += $marks;
        $assignedQids[] = $qid;
        $opts = is_array($q['options'] ?? null) ? array_values($q['options']) : [];
        if (count($opts) > 1) shuffle($opts); // Anti-cheating option randomization
        $safeQ[] = [
            'idx'      => $idx,
            'id'       => $qid,
            'question' => $q['question'] ?? ($q['text'] ?? ''),
            'options'  => $opts,
            'marks'    => $marks,
        ];
    }
    DB::updateOne('event_registrations', $reg['_id'], [
        'quiz_assigned_qids' => json_encode($assignedQids),
    ]);
    ok([
        'registration_id'      => $reg['registration_id'],
        'comp_id'              => $comp['comp_id'],
        'title'                => $comp['title'],
        'time_limit_minutes'   => $limitMin,
        'server_started_at'    => $startedAt . ' UTC',
        'server_expires_at'    => gmdate('Y-m-d\TH:i:s\Z', $expiresTs),
        'server_remaining_sec' => $serverRemainingSec,
        'session_token'        => $sessToken,
        'max_tab_switches'     => intval($comp['max_tab_switches'] ?? 3),
        'camera_required'      => intval($comp['camera_required'] ?? 0) === 1,
        'auto_submit'          => intval($comp['auto_submit'] ?? 1),
        'total_marks'          => $totalMarks,
        'questions'            => $safeQ,
    ]);
}

if (preg_match('#^/(?:events/)?competitions/([^/]+)/submit-quiz$#', $path, $m) && $method === 'POST') {
    ensure_proctoring_events_schema();
    $claims = require_auth();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp) err('Competition not found', 404);

    $reg = DB::queryFirst(
        "SELECT * FROM event_registrations WHERE comp_id = ? AND user_id = ? LIMIT 1",
        [$comp['comp_id'], $claims['sub']]
    );
    if (!$reg) err('Registration not found', 403);
    if (!empty($reg['quiz_submitted_at'])) err('Quiz already submitted', 400);

    $data = get_request_data();
    $answers = is_array($data['answers'] ?? null) ? $data['answers'] : [];
    $clientTabs = max(0, intval($data['tab_switches'] ?? 0));
    $dbTabs = intval($reg['quiz_tab_switches'] ?? 0);
    $tabSwitches = max($clientTabs, $dbTabs);

    // SERVER-SIDE authoritative elapsed & active/inactive timing (cannot be faked by client clock!)
    [$winStart, $winEnd] = comp_effective_window($comp, $reg);
    $nowTs = time();
    $startedTs = !empty($reg['quiz_started_at']) ? strtotime($reg['quiz_started_at'] . ' UTC') : time();
    $elapsedMs = max(0, (int)round(($nowTs - $startedTs) * 1000));
    $limitMin  = (intval($comp['time_limit_minutes'] ?? 30) ?: 30)
        + intval($comp['extension_minutes'] ?? 0)
        + intval($reg['quiz_extended_minutes'] ?? 0);
    $overtime  = ($elapsedMs > (($limitMin * 60 + 30) * 1000)); // 30s network grace period
    $windowOver = ($winEnd > 0 && $nowTs > $winEnd);
    // Auto-submission at time-up is always accepted: save the answers attempted up to now and flag the attempt.
    if ($windowOver) $overtime = true;
    $inactiveMs = max(intval($reg['quiz_inactive_time_ms'] ?? 0), max(0, intval($data['inactive_time_ms'] ?? 0)));
    $activeMs   = max(0, $elapsedMs - $inactiveMs);
    $timeTakenMs = $elapsedMs;

    $qs = is_array($comp['questions'] ?? null) ? $comp['questions'] : (json_decode($comp['questions'] ?? '[]', true) ?: []);
    foreach ($qs as $origIdx => &$qItem) {
        if (empty($qItem['id'])) $qItem['id'] = 'q_' . $origIdx;
    }
    unset($qItem);

    $assignedRaw = $reg['quiz_assigned_qids'] ?? '';
    $assignedQids = is_array($assignedRaw) ? $assignedRaw : (json_decode((string)$assignedRaw ?: '[]', true) ?: []);
    $gradedQs = $assignedQids
        ? array_values(array_filter($qs, fn($q) => in_array((string)$q['id'], $assignedQids, true)))
        : $qs;

    $score = 0;
    $totalMarks = 0;
    $correctCount = 0;
    foreach ($gradedQs as $idx => $q) {
        $qid = (string)$q['id'];
        $qText = (string)($q['question'] ?? ($q['text'] ?? ''));
        $marks = max(1, intval($q['marks'] ?? 1));
        $totalMarks += $marks;
        $given = $answers[$qid] ?? ($answers[(string)$idx] ?? ($answers[$qText] ?? null));
        $correct = $q['answer'] ?? ($q['correct_answer'] ?? null);
        if ($given !== null && $correct !== null && trim((string)$given) === trim((string)$correct)) {
            $score += $marks;
            $correctCount++;
        }
    }

    // Reaching the allowed tab-switch limit or the time limit auto-submits and flags the attempt.
    $maxTabs = intval($comp['max_tab_switches'] ?? 3);
    $disq = ($maxTabs > 0 && $tabSwitches >= $maxTabs) ? 1 : 0;
    $flagReason = $disq
        ? ("Disqualified: reached the maximum tab switches ($tabSwitches/$maxTabs)" . ($overtime ? ' and the time limit was over.' : ''))
        : ($overtime ? 'Auto-submitted after the time limit was over.' : null);

    $pdo = DB::db();
    $pdo->beginTransaction();
    try {
        DB::updateOne('event_registrations', $reg['_id'], [
            'quiz_submitted_at'       => gmdate('Y-m-d H:i:s'),
            'quiz_answers'            => json_encode($answers, JSON_UNESCAPED_UNICODE),
            'quiz_score'              => $score,
            'quiz_tab_switches'       => $tabSwitches,
            'quiz_time_taken_ms'      => $timeTakenMs,
            'quiz_elapsed_time_ms'    => $elapsedMs,
            'quiz_active_time_ms'     => $activeMs,
            'quiz_inactive_time_ms'   => $inactiveMs,
            'quiz_time_taken_sec'     => (int) round($timeTakenMs / 1000),
            'quiz_disqualified'       => $disq,
            'disqualification_reason' => $flagReason,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    $isPublished = in_array(strtolower((string)($comp['result_status'] ?? '')), ['approved', 'published'], true);
    $resp = [
        'submitted'         => true,
        'results_published' => $isPublished,
        'total_questions'   => count($gradedQs),
        'tab_switches'      => $tabSwitches,
        'elapsed_time_ms'   => $elapsedMs,
        'active_time_ms'    => $activeMs,
        'inactive_time_ms'  => $inactiveMs,
        'time_taken_ms'     => $timeTakenMs,
        'overtime'          => $overtime,
        'disqualified'      => (bool)$disq,
        'disqualification_reason' => $flagReason,
        'flagged_for_review'=> (bool)($disq || $overtime),
    ];
    // Never expose quiz score, total marks or correct count to participant until Super Admin publishes results!
    if ($isPublished) {
        $resp['score'] = $score;
        $resp['total'] = $totalMarks;
        $resp['correct_count'] = $correctCount;
    }
    ok($resp, ($disq || $overtime)
        ? 'Quiz submitted and flagged for administrative review. Results will be visible once officially published.'
        : ($isPublished ? 'Quiz submitted successfully.' : 'Quiz submitted successfully! Your attempt is auto-evaluated and scores/answers will be visible once results are officially published.'));
}

// ── GROUP QUIZ: ADVANCE STAGE WINNERS INTO NEXT BATCHES ──────
if (preg_match('#^/competitions/([^/]+)/batches/advance$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $compId = $m[1];
    $comp = DB::findOne('competitions', 'comp_id', $compId) ?? DB::findById('competitions', $compId);
    if (!$comp) err('Competition not found', 404);

    $data = get_request_data();
    $fromStage = max(1, intval($data['from_stage'] ?? 1));
    $nextStage = $fromStage + 1;
    $maxPerBatch = max(2, min(10, intval($data['max_groups_per_batch'] ?? 10)));
    $startTime = trim($data['start_datetime'] ?? gmdate('Y-m-d\TH:i', time() + 3600));
    $intervalMins = max(15, intval($data['interval_minutes'] ?? 60));

    $prevBatches = DB::query("SELECT * FROM quiz_batches WHERE comp_id = ? AND stage = ?", [$comp['comp_id'], $fromStage]);
    $allWinners = [];
    foreach ($prevBatches as $pb) {
        $w = is_string($pb['winner_team_ids']) ? (json_decode($pb['winner_team_ids'], true) ?: []) : ($pb['winner_team_ids'] ?? []);
        foreach ($w as $tn) {
            if ($tn !== '' && !in_array($tn, $allWinners, true)) $allWinners[] = $tn;
        }
    }
    if (empty($allWinners)) err("No winners recorded in Stage $fromStage yet.", 422);

    $chunks = array_chunk($allWinners, $maxPerBatch);
    $isFinal = count($chunks) === 1;
    $created = [];
    $baseTs = strtotime($startTime) ?: time();

    foreach ($chunks as $idx => $groupSlice) {
        $bNum = $idx + 1;
        $roomCode = 'QR-' . $comp['comp_id'] . '-S' . $nextStage . 'B' . $bNum;
        $sched = date('Y-m-d H:i', $baseTs + ($idx * $intervalMins * 60));

        $bDoc = DB::insert('quiz_batches', [
            'comp_id'         => $comp['comp_id'],
            'stage'           => $nextStage,
            'batch_number'    => $bNum,
            'room_code'       => $roomCode,
            'scheduled_at'    => $sched,
            'max_groups'      => $maxPerBatch,
            'winners_limit'   => $isFinal ? max(1, min(4, intval($data['final_winner_count'] ?? 3))) : max(1, min(3, intval($data['winners_per_batch'] ?? 1))),
            'is_final'        => $isFinal ? 1 : 0,
            'team_ids'        => json_encode($groupSlice),
            'winner_team_ids' => json_encode([]),
            'status'          => 'scheduled',
        ]);

        $existingRoom = DB::queryFirst("SELECT room_code FROM quiz_rooms WHERE room_code = ?", [$roomCode]);
        if (!$existingRoom) {
            DB::execute(
                "INSERT INTO quiz_rooms (room_code, comp_id, event_id, room_name, max_teams, time_limit_minutes, status, participants, teams, questions, current_q, answers, chat, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, 'waiting', '[]', ?, ?, -1, '{}', '[]', ?)",
                [$roomCode, $comp['comp_id'], $comp['event_id'], $comp['title'] . ($isFinal ? ' (FINAL)' : " (Stage $nextStage - Batch $bNum)"), $maxPerBatch, intval($comp['time_limit_minutes'] ?? 30) ?: 30, json_encode($groupSlice), is_string($comp['questions'] ?? '') ? $comp['questions'] : json_encode($comp['questions'] ?? []), $claims['sub']]
            );
        }
        $created[] = $bDoc;
    }

    ok(['next_stage' => $nextStage, 'is_final' => $isFinal, 'batches' => $created], $isFinal ? "Final batch created with " . count($allWinners) . " winning groups!" : "Stage $nextStage created with " . count($created) . " batch(es).");
}

err('Endpoint not found', 404);
