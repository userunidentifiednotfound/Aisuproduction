<?php
// =============================================================
//  routes/jurisdictions.php — Structured Jurisdiction Mapping
//  Hierarchy: State -> District -> Mandal -> Village -> Institute (colleges)
//  Plus State Code / Shortcut Configuration & Audit History
//  API prefix: /api/jurisdictions
// =============================================================

require_once __DIR__ . '/../rbac.php';

$method = $GLOBALS['METHOD'];
$path   = $GLOBALS['SUB_PATH'];

ensure_jurisdiction_tables();

// Delegate bulk Excel import / export / templates / history
if (strpos($path, '/bulk/') === 0) {
    require __DIR__ . '/jurisdictions_bulk.php';
    exit;
}

// Optional auth helper for public dropdown endpoints
function juri_optional_claims(): ?array {
    $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(\S+)$/i', $hdr, $m)) return null;
    try { return JWTHandler::verifyAccessToken($m[1]); } catch (Throwable $e) { return null; }
}

function juri_show_inactive(): bool {
    if (($_GET['include_inactive'] ?? '') !== '1') return false;
    $claims = juri_optional_claims();
    return $claims && ($claims['role'] ?? '') === 'super_admin';
}

// ── GET /states ──────────────────────────────────────────────
if ($path === '/states' && $method === 'GET') {
    $sql = juri_show_inactive()
        ? "SELECT * FROM geo_states ORDER BY name ASC"
        : "SELECT * FROM geo_states WHERE is_active = 1 ORDER BY name ASC";
    ok(DB::query($sql));
}

// ── POST /states (Super Admin) ───────────────────────────────
if ($path === '/states' && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $name = trim((string)($data['name'] ?? ''));
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim((string)($data['code'] ?? ''))));
    if ($name === '' || $code === '') err('State name and state code are required.', 422);
    if (strlen($code) < 2 || strlen($code) > 6) err('State code must be 2–6 alphanumeric characters.', 422);

    if (DB::queryFirst("SELECT _id FROM geo_states WHERE LOWER(name) = LOWER(?)", [$name])) {
        err("State '$name' already exists.", 409);
    }
    if (DB::queryFirst("SELECT _id FROM geo_states WHERE UPPER(code) = UPPER(?)", [$code])) {
        err("State code '$code' is already assigned to another state.", 409);
    }

    $doc = DB::insert('geo_states', [
        'name'       => $name,
        'code'       => $code,
        'is_active'  => isset($data['is_active']) ? (intval($data['is_active']) ? 1 : 0) : 1,
        'created_by' => $claims['sub'] ?? '',
    ]);
    DB::insert('state_code_audit', [
        'state_id'        => $doc['_id'],
        'state_name'      => $name,
        'old_code'        => '',
        'new_code'        => $code,
        'reason'          => 'Initial state creation',
        'changed_by'      => $claims['sub'] ?? '',
        'changed_by_name' => $claims['name'] ?? '',
    ]);
    DB::resetStateCodeCache();
    audit_log('jurisdiction.state_create', 'geo_states', $doc['_id'], "$name ($code)", $claims);
    ok($doc, 'State added.', 201);
}

// ── PUT /states/{id} (Super Admin) ───────────────────────────
if (preg_match('#^/states/([^/]+)$#', $path, $m) && $method === 'PUT') {
    $claims = require_super_admin();
    $state = DB::findById('geo_states', $m[1]);
    if (!$state) err('State not found.', 404);
    $data = get_request_data();
    $upd = [];

    if (array_key_exists('name', $data)) {
        $name = trim((string)$data['name']);
        if ($name === '') err('State name cannot be empty.', 422);
        $dup = DB::queryFirst("SELECT _id FROM geo_states WHERE LOWER(name) = LOWER(?) AND _id <> ?", [$name, $m[1]]);
        if ($dup) err("Another state named '$name' already exists.", 409);
        $upd['name'] = $name;
    }
    if (array_key_exists('is_active', $data)) {
        $upd['is_active'] = intval($data['is_active']) ? 1 : 0;
    }
    if (array_key_exists('code', $data)) {
        $newCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim((string)$data['code'])));
        if (strlen($newCode) < 2 || strlen($newCode) > 6) err('State code must be 2–6 alphanumeric characters.', 422);
        if ($newCode !== strtoupper((string)$state['code'])) {
            $dupC = DB::queryFirst("SELECT _id, name FROM geo_states WHERE UPPER(code) = UPPER(?) AND _id <> ?", [$newCode, $m[1]]);
            if ($dupC) err("State code '$newCode' is already used by {$dupC['name']}.", 409);
            $upd['code'] = $newCode;
            DB::insert('state_code_audit', [
                'state_id'        => $m[1],
                'state_name'      => $upd['name'] ?? $state['name'],
                'old_code'        => (string)$state['code'],
                'new_code'        => $newCode,
                'reason'          => trim((string)($data['reason'] ?? 'Updated via State Code Configuration')),
                'changed_by'      => $claims['sub'] ?? '',
                'changed_by_name' => $claims['name'] ?? '',
            ]);
        }
    }
    if (!$upd) err('No changes provided.', 400);
    $upd['updated_at'] = gmdate('Y-m-d H:i:s');
    $updated = DB::updateOne('geo_states', $m[1], $upd);
    DB::resetStateCodeCache();
    audit_log('jurisdiction.state_update', 'geo_states', $m[1], json_encode($upd), $claims);
    ok($updated, 'State updated. Note: state code changes apply only to future ID/reference generation.');
}

// ── GET /state-codes (Super Admin: codes + usage counts) ─────
if ($path === '/state-codes' && $method === 'GET') {
    require_super_admin();
    $states = DB::query("SELECT * FROM geo_states ORDER BY name ASC");
    $pmCounts = [];
    foreach (DB::query("SELECT LOWER(TRIM(state)) AS st, COUNT(*) AS c FROM primary_members GROUP BY LOWER(TRIM(state))") as $r) {
        $pmCounts[$r['st']] = intval($r['c']);
    }
    $smCounts = [];
    foreach (DB::query("SELECT LOWER(TRIM(state)) AS st, COUNT(*) AS c FROM student_members GROUP BY LOWER(TRIM(state))") as $r) {
        $smCounts[$r['st']] = intval($r['c']);
    }
    $colCounts = [];
    foreach (DB::query("SELECT LOWER(TRIM(state)) AS st, COUNT(*) AS c FROM colleges GROUP BY LOWER(TRIM(state))") as $r) {
        $colCounts[$r['st']] = intval($r['c']);
    }
    $cmpCounts = [];
    foreach (DB::query("SELECT LOWER(TRIM(state)) AS st, COUNT(*) AS c FROM complaints GROUP BY LOWER(TRIM(state))") as $r) {
        $cmpCounts[$r['st']] = intval($r['c']);
    }
    $out = array_map(function ($s) use ($pmCounts, $smCounts, $colCounts, $cmpCounts) {
        $key = strtolower(trim((string)$s['name']));
        $s['usage'] = [
            'primary_members' => $pmCounts[$key] ?? 0,
            'student_members' => $smCounts[$key] ?? 0,
            'colleges'        => $colCounts[$key] ?? 0,
            'complaints'      => $cmpCounts[$key] ?? 0,
        ];
        return $s;
    }, $states);
    ok($out);
}

// ── GET /state-codes/audit (Super Admin) ─────────────────────
if ($path === '/state-codes/audit' && $method === 'GET') {
    require_super_admin();
    ok(DB::query("SELECT * FROM state_code_audit ORDER BY created_at DESC LIMIT 200"));
}

// ── GET /districts ───────────────────────────────────────────
if ($path === '/districts' && $method === 'GET') {
    $stateId = trim((string)($_GET['state_id'] ?? ''));
    $stateName = trim((string)($_GET['state'] ?? ''));
    if ($stateId === '' && $stateName !== '') {
        $s = DB::queryFirst("SELECT _id FROM geo_states WHERE LOWER(name) = LOWER(?)", [$stateName]);
        $stateId = $s['_id'] ?? '__none__';
    }
    $sql = "SELECT d.*, s.name AS state_name, s.code AS state_code FROM geo_districts d LEFT JOIN geo_states s ON s._id = d.state_id WHERE 1=1";
    $params = [];
    if (!juri_show_inactive()) $sql .= " AND d.is_active = 1";
    if ($stateId !== '') { $sql .= " AND d.state_id = ?"; $params[] = $stateId; }
    $sql .= " ORDER BY d.name ASC";
    ok(DB::query($sql, $params));
}

// ── POST /districts (Super Admin) ────────────────────────────
if ($path === '/districts' && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $stateId = trim((string)($data['state_id'] ?? ''));
    $name = trim((string)($data['name'] ?? ''));
    if ($stateId === '' || $name === '') err('state_id and district name are required.', 422);
    if (!DB::findById('geo_states', $stateId)) err('Selected state does not exist.', 400);
    if (DB::queryFirst("SELECT _id FROM geo_districts WHERE state_id = ? AND LOWER(name) = LOWER(?)", [$stateId, $name])) {
        err("District '$name' already exists in this state.", 409);
    }
    $doc = DB::insert('geo_districts', [
        'state_id'   => $stateId,
        'name'       => $name,
        'is_active'  => isset($data['is_active']) ? (intval($data['is_active']) ? 1 : 0) : 1,
        'created_by' => $claims['sub'] ?? '',
    ]);
    audit_log('jurisdiction.district_create', 'geo_districts', $doc['_id'], $name, $claims);
    ok($doc, 'District added.', 201);
}

// ── PUT /districts/{id} (Super Admin) ────────────────────────
if (preg_match('#^/districts/([^/]+)$#', $path, $m) && $method === 'PUT') {
    $claims = require_super_admin();
    $row = DB::findById('geo_districts', $m[1]);
    if (!$row) err('District not found.', 404);
    $data = get_request_data();
    $upd = [];
    $targetStateId = trim((string)($data['state_id'] ?? $row['state_id']));
    if (!DB::findById('geo_states', $targetStateId)) err('Invalid parent state.', 400);
    if (array_key_exists('state_id', $data)) $upd['state_id'] = $targetStateId;
    if (array_key_exists('name', $data)) {
        $name = trim((string)$data['name']);
        if ($name === '') err('District name cannot be empty.', 422);
        $dup = DB::queryFirst("SELECT _id FROM geo_districts WHERE state_id = ? AND LOWER(name) = LOWER(?) AND _id <> ?", [$targetStateId, $name, $m[1]]);
        if ($dup) err("District '$name' already exists in this state.", 409);
        $upd['name'] = $name;
    }
    if (array_key_exists('is_active', $data)) $upd['is_active'] = intval($data['is_active']) ? 1 : 0;
    if (!$upd) err('No changes provided.', 400);
    $upd['updated_at'] = gmdate('Y-m-d H:i:s');
    $updated = DB::updateOne('geo_districts', $m[1], $upd);
    audit_log('jurisdiction.district_update', 'geo_districts', $m[1], json_encode($upd), $claims);
    ok($updated, 'District updated.');
}

// ── GET /mandals ─────────────────────────────────────────────
if ($path === '/mandals' && $method === 'GET') {
    $districtId = trim((string)($_GET['district_id'] ?? ''));
    $districtName = trim((string)($_GET['district'] ?? ''));
    $stateName = trim((string)($_GET['state'] ?? ''));
    if ($districtId === '' && $districtName !== '') {
        if ($stateName !== '') {
            $d = DB::queryFirst("SELECT d._id FROM geo_districts d JOIN geo_states s ON s._id = d.state_id WHERE LOWER(s.name) = LOWER(?) AND LOWER(d.name) = LOWER(?)", [$stateName, $districtName]);
        } else {
            $d = DB::queryFirst("SELECT _id FROM geo_districts WHERE LOWER(name) = LOWER(?)", [$districtName]);
        }
        $districtId = $d['_id'] ?? '__none__';
    }
    $sql = "SELECT m.*, d.name AS district_name, s.name AS state_name FROM geo_mandals m LEFT JOIN geo_districts d ON d._id = m.district_id LEFT JOIN geo_states s ON s._id = m.state_id WHERE 1=1";
    $params = [];
    if (!juri_show_inactive()) $sql .= " AND m.is_active = 1";
    if ($districtId !== '') { $sql .= " AND m.district_id = ?"; $params[] = $districtId; }
    $sql .= " ORDER BY m.name ASC";
    ok(DB::query($sql, $params));
}

// ── POST /mandals (Super Admin) ──────────────────────────────
if ($path === '/mandals' && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $districtId = trim((string)($data['district_id'] ?? ''));
    $name = trim((string)($data['name'] ?? ''));
    if ($districtId === '' || $name === '') err('district_id and mandal name are required.', 422);
    $dist = DB::findById('geo_districts', $districtId);
    if (!$dist) err('Selected district does not exist.', 400);
    if (DB::queryFirst("SELECT _id FROM geo_mandals WHERE district_id = ? AND LOWER(name) = LOWER(?)", [$districtId, $name])) {
        err("Mandal '$name' already exists in this district.", 409);
    }
    $doc = DB::insert('geo_mandals', [
        'state_id'    => $dist['state_id'],
        'district_id' => $districtId,
        'name'        => $name,
        'is_active'   => isset($data['is_active']) ? (intval($data['is_active']) ? 1 : 0) : 1,
        'created_by'  => $claims['sub'] ?? '',
    ]);
    audit_log('jurisdiction.mandal_create', 'geo_mandals', $doc['_id'], $name, $claims);
    ok($doc, 'Mandal added.', 201);
}

// ── PUT /mandals/{id} (Super Admin) ──────────────────────────
if (preg_match('#^/mandals/([^/]+)$#', $path, $m) && $method === 'PUT') {
    $claims = require_super_admin();
    $row = DB::findById('geo_mandals', $m[1]);
    if (!$row) err('Mandal not found.', 404);
    $data = get_request_data();
    $upd = [];
    $targetDistId = trim((string)($data['district_id'] ?? $row['district_id']));
    $dist = DB::findById('geo_districts', $targetDistId);
    if (!$dist) err('Invalid parent district.', 400);
    if (array_key_exists('district_id', $data)) {
        $upd['district_id'] = $targetDistId;
        $upd['state_id'] = $dist['state_id'];
    }
    if (array_key_exists('name', $data)) {
        $name = trim((string)$data['name']);
        if ($name === '') err('Mandal name cannot be empty.', 422);
        $dup = DB::queryFirst("SELECT _id FROM geo_mandals WHERE district_id = ? AND LOWER(name) = LOWER(?) AND _id <> ?", [$targetDistId, $name, $m[1]]);
        if ($dup) err("Mandal '$name' already exists in this district.", 409);
        $upd['name'] = $name;
    }
    if (array_key_exists('is_active', $data)) $upd['is_active'] = intval($data['is_active']) ? 1 : 0;
    if (!$upd) err('No changes provided.', 400);
    $upd['updated_at'] = gmdate('Y-m-d H:i:s');
    $updated = DB::updateOne('geo_mandals', $m[1], $upd);
    audit_log('jurisdiction.mandal_update', 'geo_mandals', $m[1], json_encode($upd), $claims);
    ok($updated, 'Mandal updated.');
}

// ── GET /villages ────────────────────────────────────────────
if ($path === '/villages' && $method === 'GET') {
    $mandalId = trim((string)($_GET['mandal_id'] ?? ''));
    $mandalName = trim((string)($_GET['mandal'] ?? ''));
    $districtName = trim((string)($_GET['district'] ?? ''));
    if ($mandalId === '' && $mandalName !== '') {
        if ($districtName !== '') {
            $md = DB::queryFirst("SELECT m._id FROM geo_mandals m JOIN geo_districts d ON d._id = m.district_id WHERE LOWER(d.name) = LOWER(?) AND LOWER(m.name) = LOWER(?)", [$districtName, $mandalName]);
        } else {
            $md = DB::queryFirst("SELECT _id FROM geo_mandals WHERE LOWER(name) = LOWER(?)", [$mandalName]);
        }
        $mandalId = $md['_id'] ?? '__none__';
    }
    $sql = "SELECT v.*, m.name AS mandal_name, d.name AS district_name, s.name AS state_name FROM geo_villages v LEFT JOIN geo_mandals m ON m._id = v.mandal_id LEFT JOIN geo_districts d ON d._id = v.district_id LEFT JOIN geo_states s ON s._id = v.state_id WHERE 1=1";
    $params = [];
    if (!juri_show_inactive()) $sql .= " AND v.is_active = 1";
    if ($mandalId !== '') { $sql .= " AND v.mandal_id = ?"; $params[] = $mandalId; }
    $sql .= " ORDER BY v.name ASC";
    ok(DB::query($sql, $params));
}

// ── POST /villages (Super Admin) ─────────────────────────────
if ($path === '/villages' && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $mandalId = trim((string)($data['mandal_id'] ?? ''));
    $name = trim((string)($data['name'] ?? ''));
    if ($mandalId === '' || $name === '') err('mandal_id and village name are required.', 422);
    $mandal = DB::findById('geo_mandals', $mandalId);
    if (!$mandal) err('Selected mandal does not exist.', 400);
    if (DB::queryFirst("SELECT _id FROM geo_villages WHERE mandal_id = ? AND LOWER(name) = LOWER(?)", [$mandalId, $name])) {
        err("Village '$name' already exists in this mandal.", 409);
    }
    $doc = DB::insert('geo_villages', [
        'state_id'    => $mandal['state_id'],
        'district_id' => $mandal['district_id'],
        'mandal_id'   => $mandalId,
        'name'        => $name,
        'is_active'   => isset($data['is_active']) ? (intval($data['is_active']) ? 1 : 0) : 1,
        'created_by'  => $claims['sub'] ?? '',
    ]);
    audit_log('jurisdiction.village_create', 'geo_villages', $doc['_id'], $name, $claims);
    ok($doc, 'Village added.', 201);
}

// ── PUT /villages/{id} (Super Admin) ─────────────────────────
if (preg_match('#^/villages/([^/]+)$#', $path, $m) && $method === 'PUT') {
    $claims = require_super_admin();
    $row = DB::findById('geo_villages', $m[1]);
    if (!$row) err('Village not found.', 404);
    $data = get_request_data();
    $upd = [];
    $targetMandalId = trim((string)($data['mandal_id'] ?? $row['mandal_id']));
    $mandal = DB::findById('geo_mandals', $targetMandalId);
    if (!$mandal) err('Invalid parent mandal.', 400);
    if (array_key_exists('mandal_id', $data)) {
        $upd['mandal_id'] = $targetMandalId;
        $upd['district_id'] = $mandal['district_id'];
        $upd['state_id'] = $mandal['state_id'];
    }
    if (array_key_exists('name', $data)) {
        $name = trim((string)$data['name']);
        if ($name === '') err('Village name cannot be empty.', 422);
        $dup = DB::queryFirst("SELECT _id FROM geo_villages WHERE mandal_id = ? AND LOWER(name) = LOWER(?) AND _id <> ?", [$targetMandalId, $name, $m[1]]);
        if ($dup) err("Village '$name' already exists in this mandal.", 409);
        $upd['name'] = $name;
    }
    if (array_key_exists('is_active', $data)) $upd['is_active'] = intval($data['is_active']) ? 1 : 0;
    if (!$upd) err('No changes provided.', 400);
    $upd['updated_at'] = gmdate('Y-m-d H:i:s');
    $updated = DB::updateOne('geo_villages', $m[1], $upd);
    audit_log('jurisdiction.village_update', 'geo_villages', $m[1], json_encode($upd), $claims);
    ok($updated, 'Village updated.');
}

// ── GET /institutes (Public dropdown lookup from colleges) ───
if ($path === '/institutes' && $method === 'GET') {
    $sql = "SELECT _id, institute_code, institute_name, institute_type, state, district, mandal, village, state_id, district_id, mandal_id, village_id, is_active FROM colleges WHERE 1=1";
    $params = [];
    if (!juri_show_inactive()) $sql .= " AND COALESCE(is_active, 1) = 1";
    foreach (['state', 'district', 'mandal', 'village', 'state_id', 'district_id', 'mandal_id', 'village_id'] as $f) {
        $v = trim((string)($_GET[$f] ?? ''));
        if ($v !== '') {
            if (substr($f, -3) === '_id') {
                $sql .= " AND $f = ?";
                $params[] = $v;
            } else {
                $sql .= " AND LOWER($f) = LOWER(?)";
                $params[] = $v;
            }
        }
    }
    $sql .= " ORDER BY institute_name ASC";
    ok(DB::query($sql, $params));
}

err('Endpoint not found', 404);
