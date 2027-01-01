<?php
// =========================================================================
//  routes/surveys.php — Dynamic Surveys & Form Builder System
//  Mounted at /api/surveys in index.php
//  Public login-free access ONLY for published surveys via public_token.
//  Strict backend RBAC, versioning, analytics, exports & audit logging.
// =========================================================================

require_once __DIR__ . '/../rbac.php';

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

const SURVEY_QUESTION_TYPES = [
    'short_text', 'paragraph', 'single_choice', 'multi_choice', 'dropdown',
    'yes_no', 'date_time', 'time', 'number', 'email', 'phone', 'url', 'rating',
    'linear_scale', 'file_upload', 'section_heading', 'choice_grid', 'checkbox_grid'
];

function ensure_surveys_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        DB::execute("CREATE TABLE IF NOT EXISTS surveys (
            _id                 VARCHAR(64)   PRIMARY KEY,
            survey_id           VARCHAR(64)   NOT NULL,
            public_token        VARCHAR(64)   NOT NULL,
            title               VARCHAR(255)  NOT NULL,
            description         TEXT          DEFAULT NULL,
            header_image        VARCHAR(255)  DEFAULT '',
            org_label           VARCHAR(255)  DEFAULT 'AISU4India',
            start_at            DATETIME      DEFAULT NULL,
            end_at              DATETIME      DEFAULT NULL,
            status              VARCHAR(32)   NOT NULL DEFAULT 'draft',
            version             INT           NOT NULL DEFAULT 1,
            questions_json      LONGTEXT      DEFAULT NULL,
            confirmation_msg    TEXT          DEFAULT NULL,
            allow_duplicates    TINYINT(1)    NOT NULL DEFAULT 1,
            require_captcha     TINYINT(1)    NOT NULL DEFAULT 1,
            privacy_notice      TEXT          DEFAULT NULL,
            created_by          VARCHAR(64)   NOT NULL,
            created_by_name     VARCHAR(255)  DEFAULT '',
            creator_designation VARCHAR(255)  DEFAULT '',
            org_level           VARCHAR(64)   DEFAULT '',
            state               VARCHAR(64)   DEFAULT '',
            district            VARCHAR(64)   DEFAULT '',
            sa_remarks          TEXT          DEFAULT NULL,
            approved_by         VARCHAR(64)   DEFAULT NULL,
            approved_by_name    VARCHAR(255)  DEFAULT '',
            approved_at         DATETIME      DEFAULT NULL,
            published_at        DATETIME      DEFAULT NULL,
            closed_at           DATETIME      DEFAULT NULL,
            response_count      INT           NOT NULL DEFAULT 0,
            created_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at          DATETIME      DEFAULT NULL,
            UNIQUE KEY uidx_survey_id (survey_id),
            UNIQUE KEY uidx_survey_token (public_token),
            KEY idx_survey_status (status),
            KEY idx_survey_creator (created_by)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        DB::execute("CREATE TABLE IF NOT EXISTS survey_versions (
            _id             VARCHAR(64)   PRIMARY KEY,
            survey_id       VARCHAR(64)   NOT NULL,
            version_num     INT           NOT NULL,
            title           VARCHAR(255)  NOT NULL,
            description     TEXT          DEFAULT NULL,
            questions_json  LONGTEXT      DEFAULT NULL,
            saved_by        VARCHAR(64)   DEFAULT '',
            saved_by_name   VARCHAR(255)  DEFAULT '',
            created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uidx_sv_ver (survey_id, version_num)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        DB::execute("CREATE TABLE IF NOT EXISTS survey_permissions (
            _id                 VARCHAR(64)   PRIMARY KEY,
            survey_id           VARCHAR(64)   NOT NULL,
            user_id             VARCHAR(64)   NOT NULL,
            user_name           VARCHAR(255)  DEFAULT '',
            user_email          VARCHAR(255)  DEFAULT '',
            can_view_responses  TINYINT(1)    NOT NULL DEFAULT 1,
            can_view_analytics  TINYINT(1)    NOT NULL DEFAULT 1,
            can_export          TINYINT(1)    NOT NULL DEFAULT 0,
            can_edit            TINYINT(1)    NOT NULL DEFAULT 0,
            granted_by          VARCHAR(64)   DEFAULT '',
            granted_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uidx_sp_su (survey_id, user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        DB::execute("CREATE TABLE IF NOT EXISTS survey_responses (
            _id                 VARCHAR(64)   PRIMARY KEY,
            response_id         VARCHAR(64)   NOT NULL,
            survey_id           VARCHAR(64)   NOT NULL,
            version_num         INT           NOT NULL DEFAULT 1,
            answers_json        LONGTEXT      NOT NULL,
            ip_hash             VARCHAR(64)   DEFAULT '',
            ua_hash             VARCHAR(64)   DEFAULT '',
            respondent_user_id  VARCHAR(64)   DEFAULT '',
            submitted_at        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uidx_sr_rid (response_id),
            KEY idx_sr_survey (survey_id),
            KEY idx_sr_sub (submitted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        DB::execute("CREATE TABLE IF NOT EXISTS survey_audit_logs (
            _id         VARCHAR(64)   PRIMARY KEY,
            survey_id   VARCHAR(64)   NOT NULL,
            action      VARCHAR(64)   NOT NULL,
            actor_id    VARCHAR(64)   DEFAULT '',
            actor_name  VARCHAR(255)  DEFAULT '',
            actor_role  VARCHAR(64)   DEFAULT '',
            details     TEXT          DEFAULT NULL,
            created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_sal_survey (survey_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('ensure_surveys_schema error: ' . $e->getMessage());
    }
}

ensure_surveys_schema();

function survey_log(string $surveyId, string $action, array $claims, string $details = ''): void {
    try {
        DB::insert('survey_audit_logs', [
            'survey_id'  => $surveyId,
            'action'     => $action,
            'actor_id'   => (string)($claims['sub'] ?? ''),
            'actor_name' => (string)($claims['name'] ?? 'Public'),
            'actor_role' => (string)($claims['role'] ?? 'public'),
            'details'    => mb_substr($details, 0, 2000),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    } catch (Throwable $e) {}
}

function survey_decode_questions($raw): array {
    if (is_array($raw)) return array_values($raw);
    if (is_string($raw) && trim($raw) !== '') {
        $d = json_decode($raw, true);
        if (is_array($d)) return array_values($d);
    }
    return [];
}

function survey_normalize_questions($raw): array {
    $arr = is_array($raw) ? $raw : (is_string($raw) ? (json_decode($raw, true) ?: []) : []);
    $out = [];
    foreach ($arr as $idx => $q) {
        if (!is_array($q)) continue;
        $type = strtolower(trim((string)($q['type'] ?? 'short_text')));
        if (!in_array($type, SURVEY_QUESTION_TYPES, true)) $type = 'short_text';
        $label = trim((string)($q['label'] ?? ($q['question'] ?? '')));
        if ($label === '') continue;
        $qid = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($q['id'] ?? ''));
        if ($qid === '') $qid = 'q' . ($idx + 1) . '_' . substr(bin2hex(random_bytes(3)), 0, 5);
        $opts = [];
        if (in_array($type, ['single_choice', 'multi_choice', 'dropdown', 'choice_grid', 'checkbox_grid'], true)) {
            $rawOpts = is_array($q['options'] ?? null) ? $q['options'] : [];
            foreach ($rawOpts as $o) {
                $ot = trim((string)$o);
                if ($ot !== '') $opts[] = mb_substr($ot, 0, 300);
            }
        } elseif ($type === 'yes_no') {
            $opts = ['Yes', 'No'];
        }
        $rows = [];
        if (in_array($type, ['choice_grid', 'checkbox_grid'], true)) {
            $rawRows = is_array($q['rows'] ?? null) ? $q['rows'] : [];
            foreach ($rawRows as $r) {
                $rt = trim((string)$r);
                if ($rt !== '') $rows[] = mb_substr($rt, 0, 300);
            }
        }
        $scaleMin = isset($q['scale_min']) ? intval($q['scale_min']) : ($type === 'rating' ? 1 : 1);
        $scaleMax = isset($q['scale_max']) ? intval($q['scale_max']) : ($type === 'rating' ? 5 : 10);
        if ($scaleMax <= $scaleMin) $scaleMax = $scaleMin + 4;
        $showIf = null;
        if (!empty($q['show_if']) && is_array($q['show_if']) && !empty($q['show_if']['question_id'])) {
            $showIf = [
                'question_id' => preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)$q['show_if']['question_id']),
                'equals'      => trim((string)($q['show_if']['equals'] ?? '')),
            ];
        }
        $out[] = [
            'id'          => $qid,
            'type'        => $type,
            'label'       => mb_substr($label, 0, 500),
            'description' => mb_substr(trim((string)($q['description'] ?? '')), 0, 1000),
            'required'    => $type === 'section_heading' ? false : !empty($q['required']),
            'options'     => $opts,
            'rows'        => $rows,
            'shuffle'     => !empty($q['shuffle']),
            'min'         => isset($q['min']) && $q['min'] !== '' ? $q['min'] : null,
            'max'         => isset($q['max']) && $q['max'] !== '' ? $q['max'] : null,
            'pattern'     => mb_substr(trim((string)($q['pattern'] ?? '')), 0, 200),
            'scale_min'   => $scaleMin,
            'scale_max'   => min(100, $scaleMax),
            'scale_low'   => mb_substr(trim((string)($q['scale_low'] ?? '')), 0, 80),
            'scale_high'  => mb_substr(trim((string)($q['scale_high'] ?? '')), 0, 80),
            'show_if'     => $showIf,
        ];
    }
    return $out;
}

function survey_captcha_secret(): string {
    return defined('JWT_SECRET') && JWT_SECRET ? JWT_SECRET : (getenv('JWT_SECRET') ?: 'aisu_survey_fallback_key');
}

function survey_make_captcha(): array {
    $a = random_int(2, 9);
    $b = random_int(1, 9);
    $exp = time() + 1800;
    $sig = hash_hmac('sha256', ($a + $b) . '|' . $exp, survey_captcha_secret());
    return [
        'captcha_question' => "What is $a + $b?",
        'captcha_token'    => base64_encode($exp . '.' . $sig),
    ];
}

function survey_verify_captcha(string $token, string $answer): bool {
    $raw = base64_decode($token, true);
    if (!$raw || strpos($raw, '.') === false) return false;
    [$exp, $sig] = explode('.', $raw, 2);
    if (intval($exp) < time()) return false;
    $ans = trim($answer);
    if (!preg_match('/^\d+$/', $ans)) return false;
    $expected = hash_hmac('sha256', intval($ans) . '|' . intval($exp), survey_captcha_secret());
    return hash_equals($expected, $sig);
}

function survey_find(string $idOrCode): ?array {
    return DB::queryFirst("SELECT * FROM surveys WHERE survey_id = ? OR _id = ? LIMIT 1", [$idOrCode, $idOrCode]);
}

function survey_perm_for_user(array $survey, array $claims): array {
    if (is_super_admin($claims)) {
        return ['owner' => true, 'super_admin' => true, 'can_view' => true, 'can_view_responses' => true, 'can_view_analytics' => true, 'can_export' => true, 'can_edit' => true];
    }
    $uid = (string)($claims['sub'] ?? '');
    if (($survey['created_by'] ?? '') === $uid) {
        return ['owner' => true, 'super_admin' => false, 'can_view' => true, 'can_view_responses' => true, 'can_view_analytics' => true, 'can_export' => true, 'can_edit' => true];
    }
    $perm = DB::queryFirst("SELECT * FROM survey_permissions WHERE survey_id = ? AND user_id = ? LIMIT 1", [$survey['survey_id'], $uid]);
    if ($perm) {
        return [
            'owner'              => false,
            'super_admin'        => false,
            'can_view'           => true,
            'can_view_responses' => intval($perm['can_view_responses'] ?? 0) === 1,
            'can_view_analytics' => intval($perm['can_view_analytics'] ?? 0) === 1,
            'can_export'         => intval($perm['can_export'] ?? 0) === 1,
            'can_edit'           => intval($perm['can_edit'] ?? 0) === 1,
        ];
    }
    return ['owner' => false, 'super_admin' => false, 'can_view' => false, 'can_view_responses' => false, 'can_view_analytics' => false, 'can_export' => false, 'can_edit' => false];
}

function survey_csv_safe($val): string {
    if (is_array($val)) $val = implode('; ', array_map('strval', $val));
    $s = trim(str_replace(["\r\n", "\r", "\n"], ' ', (string)$val));
    if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t"], true)) $s = "'" . $s;
    return $s;
}

function survey_save_header_image(?array $file): string {
    if (!$file || empty($file['tmp_name'])) return '';
    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) err('Header image must be JPG, PNG, WEBP, or GIF.', 422);
    if (intval($file['size'] ?? 0) > 5 * 1024 * 1024) err('Header image must be 5 MB or smaller.', 422);
    $dir = UPLOAD_DIR . '/surveys';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $name = 'sh_' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) err('Could not store header image.', 500);
    return $name;
}

function survey_public_payload(array $s): array {
    $now = time();
    $startTs = !empty($s['start_at']) ? strtotime($s['start_at']) : 0;
    $endTs   = !empty($s['end_at']) ? strtotime($s['end_at']) : 0;
    $status  = strtolower((string)$s['status']);
    $isOpen  = ($status === 'published') && (!$startTs || $now >= $startTs) && (!$endTs || $now <= $endTs);
    $stateMsg = '';
    if ($status === 'closed' || ($endTs && $now > $endTs)) $stateMsg = 'This survey is closed and is no longer accepting responses.';
    elseif ($startTs && $now < $startTs) $stateMsg = 'This survey has not opened yet. It opens on ' . $s['start_at'] . ' UTC.';
    return [
        'survey_id'        => $s['survey_id'],
        'public_token'     => $s['public_token'],
        'title'            => $s['title'],
        'description'      => $s['description'] ?? '',
        'header_image'     => $s['header_image'] ?? '',
        'org_label'        => $s['org_label'] ?? 'AISU4India',
        'start_at'         => $s['start_at'] ?? null,
        'end_at'           => $s['end_at'] ?? null,
        'status'           => $status,
        'version'          => intval($s['version'] ?? 1),
        'is_open'          => $isOpen,
        'state_message'    => $stateMsg,
        'confirmation_msg' => $s['confirmation_msg'] ?: 'Thank you! Your response has been recorded.',
        'privacy_notice'   => $s['privacy_notice'] ?: 'Your response is stored securely by AISU4India and accessible only to authorized administrators.',
        'require_captcha'  => intval($s['require_captcha'] ?? 1) === 1,
        'questions'        => survey_decode_questions($s['questions_json'] ?? '[]'),
    ];
}

// ═════════════════════════════════════════════════════════════
//  PUBLIC ROUTES (LOGIN-FREE FOR RESPONDENTS)
// ═════════════════════════════════════════════════════════════

// ── GET /api/surveys/public — List published public surveys ───
if ($path === '/public' && $method === 'GET') {
    $rows = DB::query("SELECT survey_id, public_token, title, description, header_image, org_label, start_at, end_at, status, version, response_count, published_at FROM surveys WHERE status IN ('published','closed') ORDER BY COALESCE(published_at, created_at) DESC LIMIT 200");
    $now = time();
    $out = [];
    foreach ($rows as $r) {
        $endTs = !empty($r['end_at']) ? strtotime($r['end_at']) : 0;
        $startTs = !empty($r['start_at']) ? strtotime($r['start_at']) : 0;
        $r['is_open'] = ($r['status'] === 'published') && (!$startTs || $now >= $startTs) && (!$endTs || $now <= $endTs);
        $r['response_count'] = intval($r['response_count'] ?? 0);
        $out[] = $r;
    }
    ok($out);
}

// ── GET /api/surveys/public/{token} — Open a single public survey ─
if (preg_match('#^/public/([^/]+)$#', $path, $m) && $method === 'GET') {
    $token = trim($m[1]);
    $s = DB::queryFirst("SELECT * FROM surveys WHERE public_token = ? LIMIT 1", [$token]);
    if (!$s || !in_array(strtolower((string)$s['status']), ['published', 'closed'], true)) {
        err('Survey not found or not publicly available.', 404);
    }
    $payload = survey_public_payload($s);
    if ($payload['is_open'] && $payload['require_captcha']) {
        $cap = survey_make_captcha();
        $payload['captcha_question'] = $cap['captcha_question'];
        $payload['captcha_token']    = $cap['captcha_token'];
    }
    ok($payload);
}

// ── POST /api/surveys/public/{token}/submit — Submit response (no login required) ─
if (preg_match('#^/public/([^/]+)/submit$#', $path, $m) && $method === 'POST') {
    $token = trim($m[1]);
    $s = DB::queryFirst("SELECT * FROM surveys WHERE public_token = ? LIMIT 1", [$token]);
    if (!$s || !in_array(strtolower((string)$s['status']), ['published', 'closed'], true)) {
        err('Survey not found or not publicly available.', 404);
    }
    $pub = survey_public_payload($s);
    if (!$pub['is_open']) {
        err($pub['state_message'] ?: 'This survey is not accepting responses right now.', 403);
    }

    $data = !empty($_POST) ? $_POST : get_request_data();
    // Honeypot check
    if (!empty($data['_hp'])) err('Submission blocked.', 400);

    // Rate limiting by IP hash (20 submissions / 10 min / survey)
    $ipRaw = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    $ipHash = hash('sha256', $ipRaw . '|aisu_sv|' . $s['survey_id']);
    $uaHash = hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    $recent = DB::queryFirst(
        "SELECT COUNT(*) AS c FROM survey_responses WHERE survey_id = ? AND ip_hash = ? AND submitted_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)",
        [$s['survey_id'], $ipHash]
    );
    if (intval($recent['c'] ?? 0) >= 20) {
        err('Too many submissions from your network. Please wait a few minutes.', 429);
    }

    // CAPTCHA check
    if (intval($s['require_captcha'] ?? 1) === 1) {
        if (!survey_verify_captcha((string)($data['captcha_token'] ?? ''), (string)($data['captcha_answer'] ?? ''))) {
            err('Security verification failed. Please solve the math check accurately.', 422);
        }
    }

    // Optional logged-in respondent ID
    $respUid = '';
    $authHdr = getallheaders()['Authorization'] ?? getallheaders()['authorization'] ?? '';
    if (preg_match('/^Bearer\s+/i', $authHdr)) {
        try { $c = require_auth(); $respUid = (string)($c['sub'] ?? ''); } catch (Throwable $e) {}
    }

    // Duplicate check if disallowed
    if (intval($s['allow_duplicates'] ?? 1) === 0) {
        $dup = $respUid !== ''
            ? DB::queryFirst("SELECT _id FROM survey_responses WHERE survey_id = ? AND (respondent_user_id = ? OR ip_hash = ?) LIMIT 1", [$s['survey_id'], $respUid, $ipHash])
            : DB::queryFirst("SELECT _id FROM survey_responses WHERE survey_id = ? AND ip_hash = ? LIMIT 1", [$s['survey_id'], $ipHash]);
        if ($dup) err('A response from you has already been recorded for this survey.', 409);
    }

    $rawAnswers = $data['answers'] ?? [];
    if (is_string($rawAnswers)) $rawAnswers = json_decode($rawAnswers, true) ?: [];
    if (!is_array($rawAnswers)) $rawAnswers = [];

    $questions = survey_decode_questions($s['questions_json'] ?? '[]');
    $cleanAnswers = [];

    // First pass: capture plain values to evaluate conditional branching
    $rawMap = [];
    foreach ($questions as $q) {
        $qid = $q['id'];
        if (array_key_exists($qid, $rawAnswers)) $rawMap[$qid] = $rawAnswers[$qid];
        elseif (array_key_exists('q_' . $qid, $data)) $rawMap[$qid] = $data['q_' . $qid];
    }

    foreach ($questions as $q) {
        if ($q['type'] === 'section_heading') continue;
        $qid = $q['id'];

        // Respect conditional visibility: skip validation if parent condition not met
        if (!empty($q['show_if']['question_id'])) {
            $pVal = $rawMap[$q['show_if']['question_id']] ?? '';
            $pMatch = is_array($pVal)
                ? in_array($q['show_if']['equals'], array_map('strval', $pVal), true)
                : (strcasecmp(trim((string)$pVal), trim((string)$q['show_if']['equals'])) === 0);
            if (!$pMatch) continue;
        }

        $val = $rawMap[$qid] ?? null;

        // Secure file upload handling
        if ($q['type'] === 'file_upload') {
            $fileKey = 'file_' . $qid;
            if (!empty($_FILES[$fileKey]['tmp_name'])) {
                $f = $_FILES[$fileKey];
                $ext = strtolower(pathinfo((string)($f['name'] ?? ''), PATHINFO_EXTENSION));
                $allowed = ['pdf','doc','docx','jpg','jpeg','png','webp','txt','csv','xlsx','ppt','pptx'];
                if (!in_array($ext, $allowed, true)) err("Unsupported file type for \"{$q['label']}\".", 422);
                if (intval($f['size'] ?? 0) > 10 * 1024 * 1024) err("File for \"{$q['label']}\" exceeds 10 MB limit.", 422);
                $subDir = UPLOAD_DIR . '/surveys';
                if (!is_dir($subDir)) @mkdir($subDir, 0755, true);
                $fname = 'srf_' . bin2hex(random_bytes(10)) . '.' . $ext;
                if (!move_uploaded_file($f['tmp_name'], $subDir . '/' . $fname)) err('Failed to store uploaded file.', 500);
                $cleanAnswers[$qid] = $fname;
            } elseif (!empty($q['required'])) {
                err("Please upload a file for \"{$q['label']}\".", 422);
            }
            continue;
        }

        if (in_array($q['type'], ['choice_grid', 'checkbox_grid'], true)) {
            $rows = is_array($q['rows'] ?? null) ? $q['rows'] : [];
            $cols = is_array($q['options'] ?? null) ? $q['options'] : [];
            $map = is_array($val) ? $val : [];
            $clean = [];
            foreach ($rows as $rIdx => $rowLabel) {
                $rv = $map[$rowLabel] ?? ($map[(string)$rIdx] ?? null);
                if ($q['type'] === 'checkbox_grid') {
                    $picked = is_array($rv) ? array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 300), $rv), fn($x) => $x !== '')) : [];
                    foreach ($picked as $p) { if ($cols && !in_array($p, $cols, true)) err("Invalid option selected for \"{$q['label']}\" row \"$rowLabel\".", 422); }
                    if (!empty($q['required']) && empty($picked)) err("Please select at least one option for row \"$rowLabel\" in \"{$q['label']}\".", 422);
                    if ($picked) $clean[$rowLabel] = $picked;
                } else {
                    $sv = trim((string)(is_array($rv) ? '' : ($rv ?? '')));
                    if (!empty($q['required']) && $sv === '') err("Please select an option for row \"$rowLabel\" in \"{$q['label']}\".", 422);
                    if ($sv !== '') {
                        if ($cols && !in_array($sv, $cols, true)) err("Invalid option selected for \"{$q['label']}\" row \"$rowLabel\".", 422);
                        $clean[$rowLabel] = mb_substr($sv, 0, 300);
                    }
                }
            }
            if ($clean) $cleanAnswers[$qid] = $clean;
            continue;
        }
        if ($q['type'] === 'multi_choice') {
            $arr = is_array($val) ? array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 500), $val), fn($x) => $x !== '')) : [];
            if (!empty($q['required']) && empty($arr)) err("Please select at least one option for \"{$q['label']}\".", 422);
            if ($arr) $cleanAnswers[$qid] = $arr;
            continue;
        }

        $str = trim(str_replace("\0", '', (string)(is_array($val) ? implode(', ', $val) : ($val ?? ''))));
        if (!empty($q['required']) && $str === '') {
            err("Question \"{$q['label']}\" is required.", 422);
        }
        if ($str === '') continue;

        if ($q['type'] === 'email' && !filter_var($str, FILTER_VALIDATE_EMAIL)) {
            err("Please enter a valid email address for \"{$q['label']}\".", 422);
        }
        if ($q['type'] === 'phone' && !preg_match('/^[+\d\s\-()]{7,20}$/', $str)) {
            err("Please enter a valid phone number for \"{$q['label']}\".", 422);
        }
        if ($q['type'] === 'url' && !filter_var($str, FILTER_VALIDATE_URL)) {
            err("Please enter a valid URL for \"{$q['label']}\".", 422);
        }
        if ($q['type'] === 'time' && !preg_match('/^([01]?\d|2[0-3]):[0-5]\d(\s?[AaPp][Mm])?$/', $str)) {
            err("Please enter a valid time for \"{$q['label']}\".", 422);
        }
        if ($q['type'] === 'number' || $q['type'] === 'rating' || $q['type'] === 'linear_scale') {
            if (!is_numeric($str)) err("\"{$q['label']}\" must be a number.", 422);
            $num = floatval($str);
            if ($q['type'] === 'rating' || $q['type'] === 'linear_scale') {
                if ($num < $q['scale_min'] || $num > $q['scale_max']) err("\"{$q['label']}\" must be between {$q['scale_min']} and {$q['scale_max']}.", 422);
            } else {
                if ($q['min'] !== null && $num < floatval($q['min'])) err("\"{$q['label']}\" must be at least {$q['min']}.", 422);
                if ($q['max'] !== null && $num > floatval($q['max'])) err("\"{$q['label']}\" must be at most {$q['max']}.", 422);
            }
            $cleanAnswers[$qid] = $num;
            continue;
        }
        if ($q['type'] === 'single_choice' || $q['type'] === 'dropdown' || $q['type'] === 'yes_no') {
            if (!empty($q['options']) && !in_array($str, $q['options'], true)) {
                err("Invalid choice selected for \"{$q['label']}\".", 422);
            }
        }
        if (!empty($q['pattern']) && @preg_match('/' . str_replace('/', '\/', $q['pattern']) . '/', $str) === 0) {
            err("Answer for \"{$q['label']}\" does not match required format.", 422);
        }
        $cleanAnswers[$qid] = mb_substr($str, 0, 5000);
    }

    $respId = 'SR-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
    $now = gmdate('Y-m-d H:i:s');
    DB::insert('survey_responses', [
        'response_id'        => $respId,
        'survey_id'          => $s['survey_id'],
        'version_num'        => intval($s['version'] ?? 1),
        'answers_json'       => json_encode($cleanAnswers, JSON_UNESCAPED_UNICODE),
        'ip_hash'            => $ipHash,
        'ua_hash'            => $uaHash,
        'respondent_user_id' => $respUid,
        'submitted_at'       => $now,
    ]);
    DB::execute("UPDATE surveys SET response_count = response_count + 1 WHERE survey_id = ?", [$s['survey_id']]);

    ok([
        'response_id'      => $respId,
        'confirmation_msg' => $pub['confirmation_msg'],
        'submitted_at'     => $now,
    ], $pub['confirmation_msg'], 201);
}

// ═════════════════════════════════════════════════════════════
//  AUTHENTICATED ADMINISTRATIVE ROUTES
// ═════════════════════════════════════════════════════════════

// ── GET /api/surveys — List surveys (SA: all; Org Member: own + permitted) ─
if ($path === '/' && $method === 'GET') {
    $claims = require_role('super_admin', 'org_member');
    $isSA = is_super_admin($claims);
    $uid = (string)($claims['sub'] ?? '');
    $all = DB::query("SELECT * FROM surveys ORDER BY created_at DESC LIMIT 500");
    $out = [];
    foreach ($all as $s) {
        $perm = survey_perm_for_user($s, $claims);
        if (!$isSA && !$perm['can_view']) continue;
        $s['permissions'] = $perm;
        $s['questions'] = survey_decode_questions($s['questions_json'] ?? '[]');
        unset($s['questions_json']);
        $out[] = $s;
    }
    ok($out);
}

// ── POST /api/surveys — Create survey (SA may publish directly) ─
if ($path === '/' && $method === 'POST') {
    $claims = require_role('super_admin', 'org_member');
    $isSA = is_super_admin($claims);
    $data = !empty($_POST) ? $_POST : get_request_data();
    $title = trim((string)($data['title'] ?? ''));
    if ($title === '') err('Survey title is required.', 422);

    $questions = survey_normalize_questions($data['questions'] ?? ($data['questions_json'] ?? []));
    $surveyId = 'SRV-' . date('Y') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    $publicToken = bin2hex(random_bytes(12));
    $publishNow = $isSA && !empty($data['publish_now']);
    $submitNow  = !$isSA && !empty($data['submit_for_approval']);
    $status = $publishNow ? 'published' : ($submitNow ? 'pending_approval' : 'draft');
    $headerImg = survey_save_header_image($_FILES['header_image'] ?? null);
    $now = gmdate('Y-m-d H:i:s');

    $doc = DB::insert('surveys', [
        'survey_id'           => $surveyId,
        'public_token'        => $publicToken,
        'title'               => mb_substr($title, 0, 255),
        'description'         => trim((string)($data['description'] ?? '')),
        'header_image'        => $headerImg,
        'org_label'           => mb_substr(trim((string)($data['org_label'] ?? 'AISU4India')), 0, 255),
        'start_at'            => !empty($data['start_at']) ? $data['start_at'] : null,
        'end_at'              => !empty($data['end_at']) ? $data['end_at'] : null,
        'status'              => $status,
        'version'             => 1,
        'questions_json'      => json_encode($questions, JSON_UNESCAPED_UNICODE),
        'confirmation_msg'    => trim((string)($data['confirmation_msg'] ?? 'Thank you! Your response has been recorded.')),
        'allow_duplicates'    => isset($data['allow_duplicates']) ? (intval($data['allow_duplicates']) ? 1 : 0) : 1,
        'require_captcha'     => isset($data['require_captcha']) ? (intval($data['require_captcha']) ? 1 : 0) : 1,
        'privacy_notice'      => trim((string)($data['privacy_notice'] ?? 'Your response is stored securely by AISU4India and accessible only to authorized administrators.')),
        'created_by'          => (string)($claims['sub'] ?? ''),
        'created_by_name'     => (string)($claims['name'] ?? ''),
        'creator_designation' => (string)($claims['designation'] ?? ''),
        'org_level'           => (string)($claims['designation_level'] ?? ''),
        'state'               => (string)($claims['state'] ?? ''),
        'district'            => (string)($claims['district'] ?? ''),
        'approved_by'         => $publishNow ? (string)($claims['sub'] ?? '') : null,
        'approved_by_name'    => $publishNow ? (string)($claims['name'] ?? '') : '',
        'approved_at'         => $publishNow ? $now : null,
        'published_at'        => $publishNow ? $now : null,
        'response_count'      => 0,
        'created_at'          => $now,
        'updated_at'          => $now,
    ]);

    DB::insert('survey_versions', [
        'survey_id'      => $surveyId,
        'version_num'    => 1,
        'title'          => mb_substr($title, 0, 255),
        'description'    => trim((string)($data['description'] ?? '')),
        'questions_json' => json_encode($questions, JSON_UNESCAPED_UNICODE),
        'saved_by'       => (string)($claims['sub'] ?? ''),
        'saved_by_name'  => (string)($claims['name'] ?? ''),
        'created_at'     => $now,
    ]);

    survey_log($surveyId, $publishNow ? 'created_and_published' : ($submitNow ? 'created_and_submitted' : 'created_draft'), $claims, "Title: $title | Questions: " . count($questions));
    audit_log('create_survey', 'surveys', $surveyId, "Status: $status | $title", $claims);
    $doc['questions'] = $questions;
    unset($doc['questions_json']);
    ok($doc, $publishNow ? 'Survey created and published!' : ($submitNow ? 'Survey submitted for Super Admin approval.' : 'Survey saved as draft.'), 201);
}

// ── GET /api/surveys/share-users — Members available for access sharing ──
if ($path === '/share-users' && $method === 'GET') {
    require_role('super_admin', 'org_member');
    $rows = DB::query("SELECT _id, name, email, designation, role FROM users WHERE role IN ('super_admin','org_member') AND COALESCE(status,'active') = 'active' ORDER BY name ASC LIMIT 500");
    ok($rows);
}

// ── GET /api/surveys/{id} — Full details + versions + perms + logs ─
if (preg_match('#^/([^/]+)$#', $path, $m) && $method === 'GET') {
    $claims = require_role('super_admin', 'org_member');
    $s = survey_find($m[1]);
    if (!$s) err('Survey not found.', 404);
    $perm = survey_perm_for_user($s, $claims);
    if (!$perm['can_view']) err('Access denied to this survey.', 403);
    $s['permissions'] = $perm;
    $s['questions']   = survey_decode_questions($s['questions_json'] ?? '[]');
    unset($s['questions_json']);
    $s['versions']    = DB::query("SELECT version_num, title, saved_by_name, created_at FROM survey_versions WHERE survey_id = ? ORDER BY version_num DESC", [$s['survey_id']]);
    $s['assigned_users'] = $perm['super_admin'] || $perm['owner']
        ? DB::query("SELECT * FROM survey_permissions WHERE survey_id = ? ORDER BY granted_at DESC", [$s['survey_id']])
        : [];
    $s['audit_logs']  = DB::query("SELECT * FROM survey_audit_logs WHERE survey_id = ? ORDER BY created_at DESC LIMIT 100", [$s['survey_id']]);
    ok($s);
}

// ── PUT /api/surveys/{id} — Update survey (versioned if responses exist!) ─
if (preg_match('#^/([^/]+)$#', $path, $m) && ($method === 'PUT' || $method === 'POST')) {
    $claims = require_role('super_admin', 'org_member');
    $s = survey_find($m[1]);
    if (!$s) err('Survey not found.', 404);
    $perm = survey_perm_for_user($s, $claims);
    if (!$perm['can_edit']) err('You do not have permission to edit this survey.', 403);

    $data = !empty($_POST) ? $_POST : get_request_data();
    $newTitle = isset($data['title']) ? mb_substr(trim((string)$data['title']), 0, 255) : $s['title'];
    if ($newTitle === '') err('Survey title cannot be empty.', 422);
    $newDesc = array_key_exists('description', $data) ? trim((string)$data['description']) : ($s['description'] ?? '');
    $newQs = array_key_exists('questions', $data) ? survey_normalize_questions($data['questions']) : survey_decode_questions($s['questions_json'] ?? '[]');
    $newHeader = survey_save_header_image($_FILES['header_image'] ?? null);
    $oldQsJson = (string)($s['questions_json'] ?? '[]');
    $newQsJson = json_encode($newQs, JSON_UNESCAPED_UNICODE);

    $curVer = intval($s['version'] ?? 1);
    $hasResponses = intval($s['response_count'] ?? 0) > 0;
    $questionsChanged = ($newQsJson !== $oldQsJson);
    $newVer = ($hasResponses && $questionsChanged) ? ($curVer + 1) : $curVer;
    $now = gmdate('Y-m-d H:i:s');

    $upd = [
        'title'            => $newTitle,
        'description'      => $newDesc,
        'version'          => $newVer,
        'questions_json'   => $newQsJson,
        'org_label'        => array_key_exists('org_label', $data) ? mb_substr(trim((string)$data['org_label']), 0, 255) : ($s['org_label'] ?? 'AISU4India'),
        'start_at'         => array_key_exists('start_at', $data) ? ($data['start_at'] ?: null) : $s['start_at'],
        'end_at'           => array_key_exists('end_at', $data) ? ($data['end_at'] ?: null) : $s['end_at'],
        'confirmation_msg' => array_key_exists('confirmation_msg', $data) ? trim((string)$data['confirmation_msg']) : ($s['confirmation_msg'] ?? ''),
        'allow_duplicates' => array_key_exists('allow_duplicates', $data) ? (intval($data['allow_duplicates']) ? 1 : 0) : intval($s['allow_duplicates'] ?? 1),
        'require_captcha'  => array_key_exists('require_captcha', $data) ? (intval($data['require_captcha']) ? 1 : 0) : intval($s['require_captcha'] ?? 1),
        'privacy_notice'   => array_key_exists('privacy_notice', $data) ? trim((string)$data['privacy_notice']) : ($s['privacy_notice'] ?? ''),
        'updated_at'       => $now,
    ];
    if ($newHeader !== '') $upd['header_image'] = $newHeader;
    if (!$perm['super_admin'] && in_array($s['status'], ['changes_requested', 'rejected'], true)) {
        $upd['status'] = 'draft';
    }
    DB::updateOne('surveys', $s['_id'], $upd);

    if ($newVer > $curVer) {
        DB::insert('survey_versions', [
            'survey_id'      => $s['survey_id'],
            'version_num'    => $newVer,
            'title'          => $newTitle,
            'description'    => $newDesc,
            'questions_json' => $newQsJson,
            'saved_by'       => (string)($claims['sub'] ?? ''),
            'saved_by_name'  => (string)($claims['name'] ?? ''),
            'created_at'     => $now,
        ]);
    } else {
        DB::execute("UPDATE survey_versions SET title = ?, description = ?, questions_json = ? WHERE survey_id = ? AND version_num = ?", [$newTitle, $newDesc, $newQsJson, $s['survey_id'], $newVer]);
    }

    survey_log($s['survey_id'], $newVer > $curVer ? 'edited_new_version' : 'edited', $claims, "Version $newVer | Questions: " . count($newQs));
    ok(['survey_id' => $s['survey_id'], 'version' => $newVer, 'questions' => $newQs], $newVer > $curVer ? "Survey updated as Version $newVer (historical responses preserved!)." : 'Survey updated.');
}

// ── POST /api/surveys/{id}/submit-approval ───────────────────
if (preg_match('#^/([^/]+)/submit-approval$#', $path, $m) && $method === 'POST') {
    $claims = require_role('super_admin', 'org_member');
    $s = survey_find($m[1]);
    if (!$s) err('Survey not found.', 404);
    $perm = survey_perm_for_user($s, $claims);
    if (!$perm['owner'] && !$perm['super_admin']) err('Only the creator can submit this survey for approval.', 403);
    $qs = survey_decode_questions($s['questions_json'] ?? '[]');
    if (empty($qs)) err('Add at least one question before submitting for approval.', 422);
    DB::updateOne('surveys', $s['_id'], ['status' => 'pending_approval', 'updated_at' => gmdate('Y-m-d H:i:s')]);
    survey_log($s['survey_id'], 'submitted_for_approval', $claims, 'Submitted for Super Admin publication approval.');
    try { notify_roles_inapp(['super_admin'], 'survey_approval', 'Survey Approval Required', ($claims['name'] ?? 'Organization Member') . ' submitted survey "' . ($s['title'] ?? $s['survey_id']) . '" for approval.', 'admin?panel=surveys'); } catch (Throwable $e) {}
    ok(['status' => 'pending_approval'], 'Survey submitted for Super Admin approval.');
}

// ── POST /api/surveys/{id}/review (Super Admin only) ─────────
if (preg_match('#^/([^/]+)/review$#', $path, $m) && $method === 'POST') {
    $claims = require_super_admin();
    $s = survey_find($m[1]);
    if (!$s) err('Survey not found.', 404);
    $data = get_request_data();
    $decision = strtolower(trim((string)($data['decision'] ?? '')));
    $remarks = trim((string)($data['remarks'] ?? ''));
    if (!in_array($decision, ['approve', 'publish', 'reject', 'request_changes'], true)) {
        err('decision must be approve, publish, reject, or request_changes.', 422);
    }
    $now = gmdate('Y-m-d H:i:s');
    $statusMap = ['approve' => 'approved', 'publish' => 'published', 'reject' => 'rejected', 'request_changes' => 'changes_requested'];
    $newStatus = $statusMap[$decision];
    $upd = [
        'status'           => $newStatus,
        'sa_remarks'       => $remarks,
        'approved_by'      => (string)($claims['sub'] ?? ''),
        'approved_by_name' => (string)($claims['name'] ?? ''),
        'approved_at'      => $now,
        'updated_at'       => $now,
    ];
    if ($newStatus === 'published') $upd['published_at'] = $now;
    DB::updateOne('surveys', $s['_id'], $upd);
    survey_log($s['survey_id'], 'sa_' . $decision, $claims, $remarks ?: "Status -> $newStatus");
    audit_log('survey_review', 'surveys', $s['survey_id'], "$decision | $remarks", $claims);
    try {
        if (!empty($s['created_by'])) {
            DB::insert('notifications', [
                'user_id' => $s['created_by'],
                'type'    => 'survey_update',
                'title'   => "Survey $newStatus: {$s['title']}",
                'body'    => $remarks ? "Super Admin remarks: $remarks" : "Your survey status is now $newStatus.",
                'link'    => 'org_members',
            ]);
        }
    } catch (Throwable $e) {}
    ok(['status' => $newStatus], "Survey marked as $newStatus.");
}

// ── POST /api/surveys/{id}/publish / close / archive / restore ─
if (preg_match('#^/([^/]+)/(publish|close|archive|restore)$#', $path, $m) && $method === 'POST') {
    $claims = require_role('super_admin', 'org_member');
    $s = survey_find($m[1]);
    if (!$s) err('Survey not found.', 404);
    $action = $m[2];
    $perm = survey_perm_for_user($s, $claims);
    $now = gmdate('Y-m-d H:i:s');

    if ($action === 'publish') {
        if (!$perm['super_admin'] && !($perm['owner'] && $s['status'] === 'approved')) {
            err('Only Super Admin can publish directly. Creators may publish only after Super Admin approval.', 403);
        }
        DB::updateOne('surveys', $s['_id'], ['status' => 'published', 'published_at' => $now, 'updated_at' => $now]);
        survey_log($s['survey_id'], 'published', $claims, 'Survey published live.');
        ok(['status' => 'published', 'public_token' => $s['public_token']], 'Survey is now live!');
    }
    if ($action === 'close') {
        if (!$perm['super_admin'] && !$perm['owner']) err('Access denied.', 403);
        DB::updateOne('surveys', $s['_id'], ['status' => 'closed', 'closed_at' => $now, 'updated_at' => $now]);
        survey_log($s['survey_id'], 'closed', $claims, 'Survey closed to new responses.');
        ok(['status' => 'closed'], 'Survey closed.');
    }
    if ($action === 'archive') {
        require_super_admin();
        DB::updateOne('surveys', $s['_id'], ['status' => 'archived', 'updated_at' => $now]);
        survey_log($s['survey_id'], 'archived', $claims, 'Survey archived.');
        ok(['status' => 'archived'], 'Survey archived.');
    }
    if ($action === 'restore') {
        require_super_admin();
        DB::updateOne('surveys', $s['_id'], ['status' => 'draft', 'updated_at' => $now]);
        survey_log($s['survey_id'], 'restored', $claims, 'Survey restored to draft.');
        ok(['status' => 'draft'], 'Survey restored to draft.');
    }
}

// ── DELETE /api/surveys/{id} (Super Admin only) ──────────────
if (preg_match('#^/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_super_admin();
    $s = survey_find($m[1]);
    if (!$s) err('Survey not found.', 404);
    DB::execute("DELETE FROM survey_responses WHERE survey_id = ?", [$s['survey_id']]);
    DB::execute("DELETE FROM survey_permissions WHERE survey_id = ?", [$s['survey_id']]);
    DB::execute("DELETE FROM survey_versions WHERE survey_id = ?", [$s['survey_id']]);
    DB::deleteOne('surveys', $s['_id']);
    audit_log('delete_survey', 'surveys', $s['survey_id'], "Deleted survey: {$s['title']}", $claims);
    ok(null, 'Survey permanently deleted.');
}

// ── PERMISSIONS (Super Admin or survey creator assigns/revokes member access) ─
if (preg_match('#^/([^/]+)/permissions$#', $path, $m) && $method === 'POST') {
    $claims = require_role('super_admin', 'org_member');
    $s = survey_find($m[1]);
    if (!$s) err('Survey not found.', 404);
    $permCheck = survey_perm_for_user($s, $claims);
    if (!$permCheck['super_admin'] && !$permCheck['owner']) err('Only the survey creator or Super Admin can share this survey.', 403);
    $data = get_request_data();
    $uid = trim((string)($data['user_id'] ?? ''));
    if ($uid === '') err('user_id is required.', 422);
    $u = DB::findById('users', $uid);
    if (!$u) err('User not found.', 404);
    $existing = DB::queryFirst("SELECT _id FROM survey_permissions WHERE survey_id = ? AND user_id = ? LIMIT 1", [$s['survey_id'], $uid]);
    $row = [
        'can_view_responses' => !empty($data['can_view_responses']) ? 1 : 0,
        'can_view_analytics' => !empty($data['can_view_analytics']) ? 1 : 0,
        'can_export'         => !empty($data['can_export']) ? 1 : 0,
        'can_edit'           => !empty($data['can_edit']) ? 1 : 0,
        'granted_by'         => (string)($claims['sub'] ?? ''),
        'granted_at'         => gmdate('Y-m-d H:i:s'),
    ];
    if ($existing) {
        DB::updateOne('survey_permissions', $existing['_id'], $row);
    } else {
        DB::insert('survey_permissions', array_merge($row, [
            'survey_id'  => $s['survey_id'],
            'user_id'    => $uid,
            'user_name'  => (string)($u['name'] ?? ''),
            'user_email' => (string)($u['email'] ?? ''),
        ]));
    }
    survey_log($s['survey_id'], 'permission_granted', $claims, "User: {$u['name']} ($uid) | " . json_encode($row));
    ok($row, 'Survey permissions updated.');
}

if (preg_match('#^/([^/]+)/permissions/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_role('super_admin', 'org_member');
    $s = survey_find($m[1]);
    if (!$s) err('Survey not found.', 404);
    $permCheck = survey_perm_for_user($s, $claims);
    if (!$permCheck['super_admin'] && !$permCheck['owner']) err('Only the survey creator or Super Admin can revoke access.', 403);
    DB::execute("DELETE FROM survey_permissions WHERE survey_id = ? AND user_id = ?", [$s['survey_id'], $m[2]]);
    survey_log($s['survey_id'], 'permission_revoked', $claims, "Revoked user_id: {$m[2]}");
    ok(null, 'Survey permission revoked.');
}

// ── RESPONSES LISTING + DELETE ───────────────────────────────
if (preg_match('#^/([^/]+)/responses$#', $path, $m) && $method === 'GET') {
    $claims = require_role('super_admin', 'org_member');
    $s = survey_find($m[1]);
    if (!$s) err('Survey not found.', 404);
    $perm = survey_perm_for_user($s, $claims);
    if (!$perm['can_view_responses']) err('You do not have permission to view responses.', 403);

    $q = strtolower(trim((string)($_GET['search'] ?? '')));
    $dateFrom = trim((string)($_GET['date_from'] ?? ''));
    $dateTo   = trim((string)($_GET['date_to'] ?? ''));
    $rows = DB::query("SELECT _id, response_id, survey_id, version_num, answers_json, submitted_at FROM survey_responses WHERE survey_id = ? ORDER BY submitted_at DESC LIMIT 5000", [$s['survey_id']]);
    $out = [];
    foreach ($rows as $r) {
        $d = substr((string)$r['submitted_at'], 0, 10);
        if ($dateFrom !== '' && $d < $dateFrom) continue;
        if ($dateTo !== '' && $d > $dateTo) continue;
        $ans = is_array($r['answers_json'] ?? null) ? $r['answers_json'] : (json_decode((string)($r['answers_json'] ?? ''), true) ?: []);
        if ($q !== '' && stripos($r['response_id'] . ' ' . json_encode($ans), $q) === false) continue;
        $out[] = [
            '_id'          => $r['_id'],
            'response_id'  => $r['response_id'],
            'version_num'  => intval($r['version_num'] ?? 1),
            'answers'      => $ans,
            'submitted_at' => $r['submitted_at'],
        ];
    }
    $vers = DB::query("SELECT version_num, questions_json FROM survey_versions WHERE survey_id = ?", [$s['survey_id']]);
    $verMap = [];
    foreach ($vers as $v) $verMap[$v['version_num']] = survey_decode_questions($v['questions_json'] ?? '[]');
    ok(['survey_id' => $s['survey_id'], 'title' => $s['title'], 'total' => count($out), 'responses' => $out, 'version_questions' => $verMap, 'questions' => survey_decode_questions($s['questions_json'] ?? '[]')]);
}

if (preg_match('#^/([^/]+)/responses/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_super_admin();
    $s = survey_find($m[1]);
    if (!$s) err('Survey not found.', 404);
    DB::execute("DELETE FROM survey_responses WHERE survey_id = ? AND (response_id = ? OR _id = ?)", [$s['survey_id'], $m[2], $m[2]]);
    $cnt = intval((DB::queryFirst("SELECT COUNT(*) c FROM survey_responses WHERE survey_id = ?", [$s['survey_id']])['c'] ?? 0));
    DB::execute("UPDATE surveys SET response_count = ? WHERE survey_id = ?", [$cnt, $s['survey_id']]);
    survey_log($s['survey_id'], 'response_deleted', $claims, "Deleted response: {$m[2]}");
    audit_log('delete_survey_response', 'survey_responses', $m[2], "Survey: {$s['survey_id']}", $claims);
    ok(['response_count' => $cnt], 'Response deleted.');
}

if (preg_match('#^/([^/]+)/responses$#', $path, $m) && $method === 'DELETE') {
    $claims = require_super_admin();
    $s = survey_find($m[1]);
    if (!$s) err('Survey not found.', 404);
    DB::execute("DELETE FROM survey_responses WHERE survey_id = ?", [$s['survey_id']]);
    DB::execute("UPDATE surveys SET response_count = 0 WHERE survey_id = ?", [$s['survey_id']]);
    survey_log($s['survey_id'], 'all_responses_deleted', $claims, 'All responses cleared by Super Admin.');
    audit_log('clear_survey_responses', 'surveys', $s['survey_id'], 'Cleared all responses', $claims);
    ok(['response_count' => 0], 'All responses deleted.');
}

// ── ANALYTICS (Real DB-computed counts, %, trends & keywords) ─
if (preg_match('#^/([^/]+)/analytics$#', $path, $m) && $method === 'GET') {
    $claims = require_role('super_admin', 'org_member');
    $s = survey_find($m[1]);
    if (!$s) err('Survey not found.', 404);
    $perm = survey_perm_for_user($s, $claims);
    if (!$perm['can_view_analytics']) err('You do not have permission to view analytics.', 403);

    $questions = survey_decode_questions($s['questions_json'] ?? '[]');
    $rows = DB::query("SELECT version_num, answers_json, submitted_at FROM survey_responses WHERE survey_id = ? ORDER BY submitted_at ASC", [$s['survey_id']]);
    $total = count($rows);
    $daily = [];
    foreach ($rows as $r) {
        $day = substr((string)$r['submitted_at'], 0, 10);
        $daily[$day] = ($daily[$day] ?? 0) + 1;
    }

    $qStats = [];
    $stop = ['the','and','for','with','that','this','from','have','are','was','were','not','but','you','your','our','can','will','has','all','any','more','about','into','very'];
    foreach ($questions as $q) {
        if ($q['type'] === 'section_heading') continue;
        $qid = $q['id'];
        $answered = 0; $counts = []; $numSum = 0; $numCnt = 0; $texts = []; $words = [];
        foreach ($q['options'] as $opt) $counts[$opt] = 0;

        foreach ($rows as $r) {
            $ans = is_array($r['answers_json'] ?? null) ? $r['answers_json'] : (json_decode((string)($r['answers_json'] ?? ''), true) ?: []);
            if (!array_key_exists($qid, $ans) || $ans[$qid] === '' || $ans[$qid] === null || $ans[$qid] === []) continue;
            $v = $ans[$qid];
            $answered++;
            if ($q['type'] === 'multi_choice' && is_array($v)) {
                foreach ($v as $item) {
                    $k = (string)$item;
                    $counts[$k] = ($counts[$k] ?? 0) + 1;
                }
            } elseif (in_array($q['type'], ['single_choice', 'dropdown', 'yes_no'], true)) {
                $k = (string)$v;
                $counts[$k] = ($counts[$k] ?? 0) + 1;
            } elseif (in_array($q['type'], ['rating', 'linear_scale', 'number'], true)) {
                $num = floatval($v);
                $numSum += $num; $numCnt++;
                $k = (string)$v;
                $counts[$k] = ($counts[$k] ?? 0) + 1;
            } elseif (in_array($q['type'], ['short_text', 'paragraph'], true)) {
                $tv = trim((string)$v);
                if ($tv !== '') {
                    $texts[] = $tv;
                    foreach (preg_split('/[^a-zA-Z0-9]+/', strtolower($tv)) as $w) {
                        if (strlen($w) >= 4 && !in_array($w, $stop, true)) $words[$w] = ($words[$w] ?? 0) + 1;
                    }
                }
            }
        }
        arsort($words);
        $dist = [];
        foreach ($counts as $lbl => $cnt) {
            $dist[] = ['label' => (string)$lbl, 'count' => $cnt, 'pct' => $answered > 0 ? round(($cnt / $answered) * 100, 1) : 0];
        }
        $qStats[] = [
            'id'           => $qid,
            'label'        => $q['label'],
            'type'         => $q['type'],
            'answered'     => $answered,
            'unanswered'   => max(0, $total - $answered),
            'distribution' => $dist,
            'average'      => $numCnt > 0 ? round($numSum / $numCnt, 2) : null,
            'samples'      => array_slice($texts, -15),
            'top_keywords' => array_slice($words, 0, 10, true),
        ];
    }

    ok([
        'survey_id'  => $s['survey_id'],
        'title'      => $s['title'],
        'status'     => $s['status'],
        'total'      => $total,
        'daily'      => $daily,
        'questions'  => $qStats,
    ]);
}

// ── EXPORT (CSV or structured XLSX dataset, audit logged!) ───
if (preg_match('#^/([^/]+)/export$#', $path, $m) && $method === 'GET') {
    $claims = require_role('super_admin', 'org_member');
    $s = survey_find($m[1]);
    if (!$s) err('Survey not found.', 404);
    $perm = survey_perm_for_user($s, $claims);
    if (!$perm['can_export']) err('You do not have export permission for this survey.', 403);

    $format = strtolower((string)($_GET['format'] ?? 'csv'));
    $questions = array_values(array_filter(survey_decode_questions($s['questions_json'] ?? '[]'), fn($q) => $q['type'] !== 'section_heading'));
    $rows = DB::query("SELECT response_id, version_num, answers_json, submitted_at FROM survey_responses WHERE survey_id = ? ORDER BY submitted_at ASC", [$s['survey_id']]);

    $headers = array_merge(['Response ID', 'Form Version', 'Submitted At (UTC)'], array_map(fn($q) => $q['label'], $questions));
    $matrix = [];
    foreach ($rows as $r) {
        $ans = is_array($r['answers_json'] ?? null) ? $r['answers_json'] : (json_decode((string)($r['answers_json'] ?? ''), true) ?: []);
        $line = [$r['response_id'], 'v' . intval($r['version_num'] ?? 1), $r['submitted_at']];
        foreach ($questions as $q) $line[] = survey_csv_safe($ans[$q['id']] ?? '');
        $matrix[] = $line;
    }

    survey_log($s['survey_id'], 'exported_' . $format, $claims, 'Rows: ' . count($matrix));
    if ($format === 'json') {
        ok(['filename' => $s['survey_id'] . '_responses', 'headers' => $headers, 'rows' => $matrix]);
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-zA-Z0-9_\-]/', '', $s['survey_id']) . '_responses.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, "\xEF\xBB\xBF");
    fputcsv($out, array_map('survey_csv_safe', $headers));
    foreach ($matrix as $line) fputcsv($out, $line);
    fclose($out);
    exit;
}

err('Endpoint not found', 404);
