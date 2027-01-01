<?php
// ============================================================
//  routes/colleges.php — College / School Database
//  College code format: AISUSCU9[YYYY][NNN]
//  Includes college requests ("Other" option) + super admin approval.
// ============================================================

require_once __DIR__ . '/../rbac.php';

$method = $GLOBALS['METHOD'];
$path   = $GLOBALS['SUB_PATH'];

// ── Helpers ─────────────────────────────────────────────────
if (!function_exists('college_optional_claims')) {
    function college_optional_claims(): ?array {
        $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (!preg_match('/^Bearer\s+(\S+)$/i', $hdr, $m)) return null;
        try { return JWTHandler::verifyAccessToken($m[1]); } catch (Throwable $e) { return null; }
    }
}

if (!function_exists('ensure_college_tables')) {
    function ensure_college_tables(): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            DB::execute("CREATE TABLE IF NOT EXISTS college_requests (
                _id              VARCHAR(64)  PRIMARY KEY,
                institute_name   VARCHAR(255) NOT NULL,
                institute_type   VARCHAR(64)  NOT NULL DEFAULT 'College',
                head_name        VARCHAR(255) DEFAULT '',
                head_contact     VARCHAR(32)  DEFAULT '',
                email            VARCHAR(255) DEFAULT '',
                office_contact   VARCHAR(64)  DEFAULT '',
                state            VARCHAR(64)  DEFAULT '',
                district         VARCHAR(64)  DEFAULT '',
                mandal           VARCHAR(128) DEFAULT '',
                village          VARCHAR(128) DEFAULT '',
                address          TEXT         DEFAULT NULL,
                status           VARCHAR(24)  NOT NULL DEFAULT 'pending',
                matches_json     TEXT         DEFAULT NULL,
                submitted_by     VARCHAR(64)  DEFAULT '',
                submitted_by_name VARCHAR(255) DEFAULT '',
                submitted_by_email VARCHAR(255) DEFAULT '',
                college_id       VARCHAR(64)  DEFAULT NULL,
                college_code     VARCHAR(64)  DEFAULT NULL,
                admin_note       TEXT         DEFAULT NULL,
                reviewed_by      VARCHAR(64)  DEFAULT NULL,
                reviewed_by_name VARCHAR(255) DEFAULT '',
                reviewed_at      DATETIME     DEFAULT NULL,
                created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at       DATETIME     DEFAULT NULL,
                KEY idx_cr_status (status),
                KEY idx_cr_name (institute_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Throwable $e) {
            error_log('ensure_college_tables error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('generate_institute_code')) {
    function generate_institute_code(): string {
        $year = date('Y');
        $prefix = 'AISUSCU9' . $year;
        $last = DB::queryFirst("SELECT institute_code FROM colleges WHERE institute_code LIKE ? ORDER BY institute_code DESC LIMIT 1", [$prefix . '%']);
        $seq = 1;
        if ($last && !empty($last['institute_code'])) {
            $suffix = substr((string)$last['institute_code'], strlen($prefix));
            if (ctype_digit($suffix)) $seq = intval($suffix) + 1;
        }
        do {
            $code = $prefix . str_pad((string)$seq, 3, '0', STR_PAD_LEFT);
            $exists = DB::findOne('colleges', 'institute_code', $code);
            $seq++;
        } while ($exists);
        return $code;
    }
}

if (!function_exists('normalize_phone10')) {
    function normalize_phone10(string $p): string {
        $d = preg_replace('/\D+/', '', $p);
        if (strlen($d) === 12 && substr($d, 0, 2) === '91') $d = substr($d, 2);
        return $d;
    }
}

if (!function_exists('find_similar_colleges')) {
    function find_similar_colleges(string $name, string $state = '', string $district = '', int $limit = 10, bool $publicOnly = false): array {
        $name = trim($name);
        $state = trim($state);
        $district = trim($district);
        $rows = [];
        $sql = "SELECT * FROM colleges WHERE 1=1";
        $params = [];
        if ($name !== '') {
            $like = '%' . $name . '%';
            $sql .= " AND (institute_name LIKE ? OR institute_code LIKE ? OR LOWER(institute_name) LIKE ?)";
            array_push($params, $like, $like, '%' . strtolower($name) . '%');
        }
        if ($state !== '') { $sql .= " AND LOWER(state) = LOWER(?)"; $params[] = $state; }
        if ($district !== '') { $sql .= " AND LOWER(district) = LOWER(?)"; $params[] = $district; }
        if ($name === '' && $state === '' && $district === '') return [];
        $sql .= " ORDER BY institute_name ASC LIMIT 100";
        try { $candidates = DB::query($sql, $params); } catch (Throwable $e) { return []; }
        $nl = strtolower($name);
        $scored = [];
        foreach ($candidates as $c) {
            $cn = strtolower((string)($c['institute_name'] ?? ''));
            $pct = 0.0;
            if ($nl !== '' && $cn !== '') {
                similar_text($nl, $cn, $pct);
                if (strpos($cn, $nl) !== false || strpos($nl, $cn) !== false) $pct = max($pct, 85.0);
            } else {
                $pct = 80.0;
            }
            if ($nl === '' || $pct >= 45) {
                $item = [
                    '_id' => $c['_id'] ?? '',
                    'institute_code' => $c['institute_code'] ?? '',
                    'institute_name' => $c['institute_name'] ?? '',
                    'institute_type' => $c['institute_type'] ?? '',
                    'state' => $c['state'] ?? '',
                    'district' => $c['district'] ?? '',
                    'mandal' => $c['mandal'] ?? '',
                    'village' => $c['village'] ?? '',
                    'similarity_pct' => round($pct, 1),
                ];
                if (!$publicOnly) {
                    $item['head_name'] = $c['head_name'] ?? '';
                    $item['head_contact'] = $c['head_contact'] ?? '';
                    $item['email'] = $c['email'] ?? '';
                    $item['office_contact'] = $c['office_contact'] ?? '';
                }
                $scored[] = $item;
            }
        }
        usort($scored, fn($a, $b) => ($b['similarity_pct'] ?? 0) <=> ($a['similarity_pct'] ?? 0));
        return array_slice($scored, 0, $limit);
    }
}

if (!function_exists('resolve_geo_ids')) {
    function resolve_geo_ids(string $state, string $district, string $mandal, string $village): array {
        $out = ['state_id' => null, 'district_id' => null, 'mandal_id' => null, 'village_id' => null];
        try {
            if ($state !== '') {
                $s = DB::queryFirst("SELECT _id FROM geo_states WHERE LOWER(name) = LOWER(?) LIMIT 1", [$state]);
                if ($s) $out['state_id'] = $s['_id'];
            }
            if ($district !== '') {
                if ($out['state_id']) $d = DB::queryFirst("SELECT _id FROM geo_districts WHERE state_id = ? AND LOWER(name) = LOWER(?) LIMIT 1", [$out['state_id'], $district]);
                else $d = DB::queryFirst("SELECT _id FROM geo_districts WHERE LOWER(name) = LOWER(?) LIMIT 1", [$district]);
                if ($d) $out['district_id'] = $d['_id'];
            }
            if ($mandal !== '') {
                if ($out['district_id']) $m = DB::queryFirst("SELECT _id FROM geo_mandals WHERE district_id = ? AND LOWER(name) = LOWER(?) LIMIT 1", [$out['district_id'], $mandal]);
                else $m = DB::queryFirst("SELECT _id FROM geo_mandals WHERE LOWER(name) = LOWER(?) LIMIT 1", [$mandal]);
                if ($m) $out['mandal_id'] = $m['_id'];
            }
            if ($village !== '') {
                if ($out['mandal_id']) $v = DB::queryFirst("SELECT _id FROM geo_villages WHERE mandal_id = ? AND LOWER(name) = LOWER(?) LIMIT 1", [$out['mandal_id'], $village]);
                else $v = DB::queryFirst("SELECT _id FROM geo_villages WHERE LOWER(name) = LOWER(?) LIMIT 1", [$village]);
                if ($v) $out['village_id'] = $v['_id'];
            }
        } catch (Throwable $e) {}
        return $out;
    }
}

ensure_college_tables();

// ── Auth rules by path ───────────────────────────────────────
$isRequestsPath = strpos($path, '/requests') === 0;
if ($path === '/match' && $method === 'GET') {
    $claims = college_optional_claims() ?? [];
} elseif ($path === '/requests' && $method === 'POST') {
    $claims = college_optional_claims() ?? [];
} elseif ($isRequestsPath) {
    $claims = require_role('super_admin', 'org_member');
    if ($method !== 'GET' && ($claims['role'] ?? '') !== 'super_admin') {
        $claims = require_super_admin();
    }
} elseif ($method === 'GET' && ($path === '' || $path === '/' || preg_match('#^/[^/]+$#', $path))) {
    $claims = require_role('org_member');
} else {
    $claims = require_super_admin();
}

// ── POST /api/colleges/import (Bulk CSV/Excel JSON) ──────────
if ($path === '/import' && $method === 'POST') {
    $data = get_request_data();
    $rows = $data['records'] ?? [];
    if (!is_array($rows) || !$rows) err('No records provided.', 422);
    $added = 0; $skipped = 0;
    foreach ($rows as $r) {
        $name = trim((string)($r['institute_name'] ?? $r['name'] ?? ''));
        if ($name === '') { $skipped++; continue; }
        $state = trim((string)($r['state'] ?? ''));
        $district = trim((string)($r['district'] ?? ''));
        // Duplicate guard on name + state + district
        $dup = DB::queryFirst("SELECT _id FROM colleges WHERE LOWER(institute_name) = LOWER(?) AND LOWER(COALESCE(state,'')) = LOWER(?) AND LOWER(COALESCE(district,'')) = LOWER(?) LIMIT 1", [$name, $state, $district]);
        if ($dup) { $skipped++; continue; }
        $code = generate_institute_code();
        $mandal = trim((string)($r['mandal'] ?? ''));
        $village = trim((string)($r['village'] ?? ''));
        $geo = resolve_geo_ids($state, $district, $mandal, $village);
        $email = strtolower(trim((string)($r['email'] ?? '')));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';
        DB::insert('colleges', [
            'institute_code' => $code,
            'institute_name' => $name,
            'institute_type' => trim((string)($r['institute_type'] ?? $r['type'] ?? 'College')) ?: 'College',
            'head_name'      => trim((string)($r['head_name'] ?? '')),
            'head_contact'   => trim((string)($r['head_contact'] ?? '')),
            'address'        => trim((string)($r['address'] ?? '')),
            'state'          => $state,
            'district'       => $district,
            'mandal'         => $mandal,
            'village'        => $village,
            'state_id'       => $geo['state_id'],
            'district_id'    => $geo['district_id'],
            'mandal_id'      => $geo['mandal_id'],
            'village_id'     => $geo['village_id'],
            'email'          => $email,
            'office_contact' => trim((string)($r['office_contact'] ?? '')),
            'is_active'      => 1,
            'created_by'     => $claims['sub'] ?? '',
        ]);
        $added++;
    }
    audit_log('college.import', 'colleges', 'bulk', "Imported: $added, Skipped: $skipped", $claims);
    ok(['added' => $added, 'skipped' => $skipped], "Imported $added institute(s) ($skipped skipped). All new codes use AISUSCU9[year][serial].");
}

// ── GET /api/colleges/match (public similarity lookup for "Other") ──
if ($path === '/match' && $method === 'GET') {
    $name = trim((string)($_GET['name'] ?? $_GET['q'] ?? ''));
    $state = trim((string)($_GET['state'] ?? ''));
    $district = trim((string)($_GET['district'] ?? ''));
    $rows = find_similar_colleges($name, $state, $district, 10, true);
    ok($rows);
}

// ── GET /api/colleges/requests (SA all; org own) ─────────────
if ($path === '/requests' && $method === 'GET') {
    $status = strtolower(trim((string)($_GET['status'] ?? '')));
    $q = trim((string)($_GET['q'] ?? ''));
    $isSA = ($claims['role'] ?? '') === 'super_admin';
    $sql = "SELECT * FROM college_requests WHERE 1=1";
    $params = [];
    if (!$isSA) { $sql .= " AND submitted_by = ?"; $params[] = (string)($claims['sub'] ?? ''); }
    if ($status !== '' && $status !== 'all') { $sql .= " AND status = ?"; $params[] = $status; }
    if ($q !== '') {
        $like = '%' . $q . '%';
        $sql .= " AND (institute_name LIKE ? OR state LIKE ? OR district LIKE ? OR submitted_by_email LIKE ?)";
        array_push($params, $like, $like, $like, $like);
    }
    $sql .= " ORDER BY created_at DESC LIMIT 500";
    $rows = DB::query($sql, $params);
    $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
    try {
        foreach (DB::query("SELECT status, COUNT(*) AS c FROM college_requests GROUP BY status") as $cr) {
            $counts[$cr['status']] = intval($cr['c']);
        }
    } catch (Throwable $e) {}
    ok(['requests' => $rows, 'counts' => $counts]);
}

// ── POST /api/colleges/requests (submit "Other" college details) ──
if ($path === '/requests' && $method === 'POST') {
    $data = get_request_data();
    $name = trim((string)($data['institute_name'] ?? ''));
    $type = trim((string)($data['institute_type'] ?? ''));
    $headName = trim((string)($data['head_name'] ?? ''));
    $headContactRaw = trim((string)($data['head_contact'] ?? ''));
    $headContact = normalize_phone10($headContactRaw);
    $email = strtolower(trim((string)($data['email'] ?? '')));
    $officeContact = trim((string)($data['office_contact'] ?? ''));
    $state = trim((string)($data['state'] ?? ''));
    $district = trim((string)($data['district'] ?? ''));
    $mandal = trim((string)($data['mandal'] ?? ''));
    $village = trim((string)($data['village'] ?? ''));
    $address = trim((string)($data['address'] ?? ''));

    $missing = [];
    if ($name === '') $missing[] = 'Institute Name';
    if ($type === '') $missing[] = 'Type of Institute';
    if ($headName === '') $missing[] = 'Head of Institute';
    if ($address === '') $missing[] = 'Full Address';
    if ($email === '') $missing[] = 'Official Mail ID';
    if ($headContactRaw === '') $missing[] = 'Head Contact Number';
    if ($missing) err('Required: ' . implode(', ', $missing) . '.', 422);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) err('Official Mail ID is not valid.', 422);
    if (!preg_match('/^\d{10}$/', $headContact)) err('Head Contact Number must be a 10-digit mobile number.', 422);

    $matches = find_similar_colleges($name, $state, $district, 10, false);
    $matchedIds = array_values(array_filter(array_map(fn($m) => $m['_id'] ?? '', $matches)));

    $doc = DB::insert('college_requests', [
        'institute_name'   => $name,
        'institute_type'   => $type,
        'head_name'        => $headName,
        'head_contact'     => $headContact,
        'email'            => $email,
        'office_contact'   => $officeContact,
        'state'            => $state,
        'district'         => $district,
        'mandal'           => $mandal,
        'village'          => $village,
        'address'          => $address,
        'status'           => 'pending',
        'matches_json'     => json_encode($matchedIds),
        'submitted_by'     => (string)($claims['sub'] ?? ''),
        'submitted_by_name' => (string)($claims['name'] ?? $data['submitted_by_name'] ?? ''),
        'submitted_by_email' => (string)($claims['email'] ?? $data['submitted_by_email'] ?? ''),
    ]);
    audit_log('college.request_create', 'college_requests', $doc['_id'], $name . ' (' . $type . ')', $claims ?: []);
    ok([
        'request' => $doc,
        'matches' => $matches,
    ], count($matches) > 0
        ? 'Request sent to Super Admin. ' . count($matches) . ' similar institute(s) found and attached for review.'
        : 'Request sent to Super Admin for approval.', 201);
}

// ── POST /api/colleges/requests/{id}/approve ─────────────────
if (preg_match('#^/requests/([a-f0-9-]+)/approve$#', $path, $m) && $method === 'POST') {
    $req = DB::findById('college_requests', $m[1]);
    if (!$req) err('Request not found.', 404);
    if (($req['status'] ?? '') !== 'pending') err('This request was already reviewed.', 409);

    $data = get_request_data();
    // Allow super admin to adjust fields before adding
    $fields = ['institute_name','institute_type','head_name','head_contact','email','office_contact','state','district','mandal','village','address'];
    foreach ($fields as $f) {
        if (array_key_exists($f, $data) && trim((string)$data[$f]) !== '') $req[$f] = trim((string)$data[$f]);
    }
    $name = trim((string)$req['institute_name']);
    $state = trim((string)$req['state']);
    $district = trim((string)$req['district']);
    $email = strtolower(trim((string)$req['email']));
    $headContact = normalize_phone10((string)($req['head_contact'] ?? ''));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) err('Official Mail ID is not valid.', 422);

    // Duplicate guard so analytics stay clean
    $dup = DB::queryFirst("SELECT * FROM colleges WHERE LOWER(institute_name) = LOWER(?) AND LOWER(COALESCE(state,'')) = LOWER(?) AND LOWER(COALESCE(district,'')) = LOWER(?) LIMIT 1", [$name, $state, $district]);
    if ($dup) {
        err('An institute with the same name and location already exists: ' . ($dup['institute_code'] ?? '') . ' — ' . ($dup['institute_name'] ?? '') . '. Edit the existing record instead.', 409);
    }

    $code = generate_institute_code();
    $mandal = trim((string)($req['mandal'] ?? ''));
    $village = trim((string)($req['village'] ?? ''));
    $geo = resolve_geo_ids($state, $district, $mandal, $village);
    $college = DB::insert('colleges', [
        'institute_code' => $code,
        'institute_name' => $name,
        'institute_type' => trim((string)$req['institute_type']) ?: 'College',
        'head_name'      => trim((string)($req['head_name'] ?? '')),
        'head_contact'   => $headContact,
        'address'        => trim((string)($req['address'] ?? '')),
        'state'          => $state,
        'district'       => $district,
        'mandal'         => $mandal,
        'village'        => $village,
        'state_id'       => $geo['state_id'],
        'district_id'    => $geo['district_id'],
        'mandal_id'      => $geo['mandal_id'],
        'village_id'     => $geo['village_id'],
        'email'          => $email,
        'office_contact' => trim((string)($req['office_contact'] ?? '')),
        'is_active'      => 1,
        'created_by'     => $claims['sub'] ?? '',
    ]);
    $now = gmdate('Y-m-d H:i:s');
    DB::updateOne('college_requests', $req['_id'], [
        'status'           => 'approved',
        'college_id'       => $college['_id'] ?? null,
        'college_code'     => $code,
        'admin_note'       => trim((string)($data['admin_note'] ?? '')),
        'reviewed_by'      => $claims['sub'] ?? '',
        'reviewed_by_name' => $claims['name'] ?? '',
        'reviewed_at'      => $now,
        'updated_at'       => $now,
    ]);
    audit_log('college.request_approve', 'college_requests', $req['_id'], "$code - $name", $claims);
    ok(['college' => $college, 'code' => $code], "Institute approved and added with code $code.");
}

// ── POST /api/colleges/requests/{id}/reject ──────────────────
if (preg_match('#^/requests/([a-f0-9-]+)/reject$#', $path, $m) && $method === 'POST') {
    $req = DB::findById('college_requests', $m[1]);
    if (!$req) err('Request not found.', 404);
    if (($req['status'] ?? '') !== 'pending') err('This request was already reviewed.', 409);
    $data = get_request_data();
    $now = gmdate('Y-m-d H:i:s');
    DB::updateOne('college_requests', $req['_id'], [
        'status'           => 'rejected',
        'admin_note'       => trim((string)($data['admin_note'] ?? $data['reason'] ?? 'Rejected by Super Admin')),
        'reviewed_by'      => $claims['sub'] ?? '',
        'reviewed_by_name' => $claims['name'] ?? '',
        'reviewed_at'      => $now,
        'updated_at'       => $now,
    ]);
    audit_log('college.request_reject', 'college_requests', $req['_id'], (string)($req['institute_name'] ?? ''), $claims);
    ok(null, 'College request rejected.');
}

// ── GET /api/colleges ────────────────────────────────────────
if (($path === '' || $path === '/') && $method === 'GET') {
    $search = trim($_GET['search'] ?? '');
    $type   = trim($_GET['type'] ?? '');
    $state  = trim($_GET['state'] ?? '');
    $district = trim($_GET['district'] ?? '');
    $mandal = trim($_GET['mandal'] ?? '');
    $village = trim($_GET['village'] ?? '');

    $sql = "SELECT * FROM colleges WHERE 1=1";
    $params = [];

    if ($type !== '') { $sql .= " AND institute_type = ?"; $params[] = $type; }
    if ($state !== '') { $sql .= " AND state = ?"; $params[] = $state; }
    if ($district !== '') { $sql .= " AND district = ?"; $params[] = $district; }
    if ($mandal !== '') { $sql .= " AND mandal = ?"; $params[] = $mandal; }
    if ($village !== '') { $sql .= " AND village = ?"; $params[] = $village; }
    if ($search !== '') {
        $like = '%' . $search . '%';
        $sql .= " AND (institute_code LIKE ? OR institute_name LIKE ? OR head_name LIKE ? OR email LIKE ? OR district LIKE ? OR state LIKE ? OR mandal LIKE ? OR village LIKE ? OR office_contact LIKE ?)";
        array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like);
    }

    $sql .= " ORDER BY created_at DESC";
    $rows = DB::query($sql, $params);
    if (($claims['role'] ?? '') !== 'super_admin') {
        $rows = array_values(array_filter($rows, fn($r) => can_view_jurisdiction_record($claims, $r)));
    }
    ok($rows, count($rows) . ' institutes found');
}

// ── POST /api/colleges ───────────────────────────────────────
if (($path === '' || $path === '/') && $method === 'POST') {
    $data = get_request_data();
    $name = trim($data['institute_name'] ?? '');
    $type = trim($data['institute_type'] ?? 'College');
    $email = strtolower(trim($data['email'] ?? ''));
    $headContact = normalize_phone10((string)($data['head_contact'] ?? ''));

    if ($name === '') err('Institute name is required.', 422);
    if ($type === '') $type = 'College';
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) err('Invalid email address format.', 422);
    if (!empty($data['head_contact']) && !preg_match('/^\d{10}$/', $headContact)) err('Head Contact Number must be a 10-digit mobile number.', 422);

    $stateVal = trim($data['state'] ?? '');
    $distVal  = trim($data['district'] ?? '');
    $mandVal  = trim($data['mandal'] ?? '');
    $villVal  = trim($data['village'] ?? '');
    if ($jErr = validate_jurisdiction_combo($stateVal, $distVal, $mandVal, $villVal)) err($jErr, 422);

    $dup = DB::queryFirst("SELECT _id FROM colleges WHERE LOWER(institute_name) = LOWER(?) AND LOWER(COALESCE(state,'')) = LOWER(?) AND LOWER(COALESCE(district,'')) = LOWER(?) LIMIT 1", [$name, $stateVal, $distVal]);
    if ($dup) err('A similar institute with the same name and location already exists.', 409);

    // Always use the official format, same as bulk import and request approval.
    $code = generate_institute_code();
    $geo = resolve_geo_ids($stateVal, $distVal, $mandVal, $villVal);

    $doc = [
        'institute_code' => $code,
        'institute_name' => $name,
        'institute_type' => $type,
        'head_name'      => trim($data['head_name'] ?? ''),
        'head_contact'   => $headContact,
        'address'        => trim($data['address'] ?? ''),
        'state'          => $stateVal,
        'district'       => $distVal,
        'mandal'         => $mandVal,
        'village'        => $villVal,
        'state_id'       => $geo['state_id'],
        'district_id'    => $geo['district_id'],
        'mandal_id'      => $geo['mandal_id'],
        'village_id'     => $geo['village_id'],
        'is_active'      => isset($data['is_active']) ? (intval($data['is_active']) ? 1 : 0) : 1,
        'email'          => $email,
        'office_contact' => trim($data['office_contact'] ?? ''),
        'created_by'     => $claims['sub'] ?? '',
    ];

    $created = DB::insert('colleges', $doc);
    audit_log('college.create', 'colleges', $created['_id'], $code . ' - ' . $name, $claims);
    ok($created, "Institute added to database with code $code.", 201);
}

// ── PUT /api/colleges/{id} ───────────────────────────────────
if (preg_match('#^/([a-f0-9-]+)$#', $path, $m) && $method === 'PUT') {
    $id = $m[1];
    $existing = DB::findById('colleges', $id);
    if (!$existing) err('Institute not found.', 404);

    $data = get_request_data();
    $updates = [];
    foreach (['institute_code', 'institute_name', 'institute_type', 'head_name', 'head_contact', 'address', 'state', 'district', 'mandal', 'village', 'state_id', 'district_id', 'mandal_id', 'village_id', 'office_contact'] as $f) {
        if (array_key_exists($f, $data)) {
            $updates[$f] = trim((string)$data[$f]);
        }
    }
    if (array_key_exists('is_active', $data)) {
        $updates['is_active'] = intval($data['is_active']) ? 1 : 0;
    }
    if (!empty($updates['head_contact'])) {
        $updates['head_contact'] = normalize_phone10($updates['head_contact']);
        if (!preg_match('/^\d{10}$/', $updates['head_contact'])) err('Head Contact Number must be a 10-digit mobile number.', 422);
    }
    // Keep official code format immutable for existing records
    if (isset($updates['institute_code']) && $updates['institute_code'] !== (string)($existing['institute_code'] ?? '')) {
        err('Institute codes are generated automatically and cannot be changed. Current code: ' . ($existing['institute_code'] ?? ''), 422);
    }
    $checkSt = $updates['state'] ?? ($existing['state'] ?? '');
    $checkDi = $updates['district'] ?? ($existing['district'] ?? '');
    $checkMa = $updates['mandal'] ?? ($existing['mandal'] ?? '');
    $checkVi = $updates['village'] ?? ($existing['village'] ?? '');
    if ($jErr = validate_jurisdiction_combo($checkSt, $checkDi, $checkMa, $checkVi)) {
        err($jErr, 422);
    }
    if (array_key_exists('email', $data)) {
        $email = strtolower(trim((string)$data['email']));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            err('Invalid email address format.', 422);
        }
        $updates['email'] = $email;
    }
    if (isset($updates['institute_name']) && $updates['institute_name'] === '') err('Institute name cannot be empty.', 422);
    $geo = resolve_geo_ids($checkSt, $checkDi, $checkMa, $checkVi);
    if (!isset($updates['state_id'])) $updates['state_id'] = $geo['state_id'];
    if (!isset($updates['district_id'])) $updates['district_id'] = $geo['district_id'];
    if (!isset($updates['mandal_id'])) $updates['mandal_id'] = $geo['mandal_id'];
    if (!isset($updates['village_id'])) $updates['village_id'] = $geo['village_id'];
    unset($updates['institute_code']);
    if (empty($updates)) err('No fields to update.', 400);

    $updated = DB::updateOne('colleges', $id, $updates);
    audit_log('college.update', 'colleges', $id, json_encode($updates), $claims);
    ok($updated, 'Institute updated.');
}

// ── DELETE /api/colleges/{id} ────────────────────────────────
if (preg_match('#^/([a-f0-9-]+)$#', $path, $m) && $method === 'DELETE') {
    $id = $m[1];
    $existing = DB::findById('colleges', $id);
    if (!$existing) err('Institute not found.', 404);

    DB::deleteOne('colleges', $id);
    audit_log('college.delete', 'colleges', $id, ($existing['institute_code'] ?? '') . ' - ' . ($existing['institute_name'] ?? ''), $claims);
    ok(null, 'Institute removed from database.');
}

err('Endpoint not found', 404);
