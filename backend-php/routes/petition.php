<?php
// =============================================================
//  routes/petition.php — Public Petitions (from devaisu-main)
//  API prefix: /api/petitions
//  Supports: list public petitions, create, support, detail,
//  own petitions, and Super Admin moderation.
// =============================================================

$path   = $GLOBALS['SUB_PATH'] ?? '/';
$method = $GLOBALS['METHOD'] ?? 'GET';
if ($path === '') $path = '/';

const PETITION_CATEGORIES = [
    'student_rights'  => 'Student Rights',
    'academic'        => 'Academic Policy',
    'campus_facility' => 'Campus Facilities',
    'fee'             => 'Fees & Scholarships',
    'transport'       => 'Transport',
    'other'           => 'Other',
];
const PETITION_STATUSES = ['open', 'under_review', 'accepted', 'rejected', 'closed'];

function petition_public_row(array $p, string $viewerId = ''): array {
    $anonymous = !empty($p['is_anonymous']);
    $demands = $p['demands'] ?? [];
    if (is_string($demands)) $demands = json_decode($demands, true) ?: [];
    return [
        '_id'             => $p['_id'] ?? '',
        'petition_id'     => $p['petition_id'] ?? '',
        'reference_no'    => $p['reference_no'] ?? '',
        'title'           => $p['title'] ?? '',
        'description'     => $p['description'] ?? '',
        'category'        => $p['category'] ?? 'other',
        'category_label'  => PETITION_CATEGORIES[$p['category'] ?? 'other'] ?? 'Other',
        'state'           => $p['state'] ?? '',
        'district'        => $p['district'] ?? '',
        'institution_name'=> $p['institution_name'] ?? '',
        'demands'         => is_array($demands) ? array_values($demands) : [],
        'status'          => $p['status'] ?? 'open',
        'support_count'   => (int)($p['support_count'] ?? 0),
        'admin_response'  => $p['admin_response'] ?? '',
        'petitioner_name' => $anonymous ? 'Anonymous' : ($p['petitioner_name'] ?? ''),
        'is_anonymous'    => $anonymous,
        'created_at'      => $p['created_at'] ?? '',
        'supported'       => false,
        'is_owner'        => $viewerId !== '' && (($p['user_id'] ?? '') === $viewerId),
    ];
}

function petition_viewer_id(): string {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) return '';
    require_once __DIR__ . '/../jwt_handler.php';
    $claims = JWTHandler::verifyAccessToken($m[1]);
    return $claims['sub'] ?? '';
}

function petition_find(string $idOrRef): ?array {
    $row = DB::findById('petitions', $idOrRef);
    if ($row) return $row;
    $row = DB::findOne('petitions', 'petition_id', $idOrRef);
    if ($row) return $row;
    return DB::findOne('petitions', 'reference_no', $idOrRef) ?: null;
}

// ── CATEGORIES ───────────────────────────────────────────────
if ($path === '/categories' && $method === 'GET') {
    ok(PETITION_CATEGORIES);
}

// ── PUBLIC LIST ──────────────────────────────────────────────
if ($path === '/' && $method === 'GET') {
    $rows = DB::query("SELECT * FROM petitions ORDER BY created_at DESC LIMIT 300");
    $viewer = petition_viewer_id();
    $status = strtolower(trim((string)($_GET['status'] ?? '')));
    $q = strtolower(trim((string)($_GET['q'] ?? '')));
    $out = [];
    foreach ($rows as $p) {
        if ($status !== '' && $status !== 'all' && ($p['status'] ?? '') !== $status) continue;
        if ($q !== '' && strpos(strtolower(($p['title'] ?? '') . ' ' . ($p['description'] ?? '')), $q) === false) continue;
        $out[] = petition_public_row($p, $viewer);
    }
    if ($viewer !== '') {
        $supportRows = DB::findMany('petition_supports', null, null, ['user_id' => $viewer]);
        $set = [];
        foreach ($supportRows as $s) $set[$s['petition_id'] ?? ''] = true;
        foreach ($out as &$o) $o['supported'] = isset($set[$o['_id']]);
        unset($o);
    }
    ok($out, count($out) . ' petition(s)');
}

// ── MY PETITIONS ─────────────────────────────────────────────
if ($path === '/mine' && $method === 'GET') {
    $claims = require_auth();
    $rows = DB::findMany('petitions', null, null, ['user_id' => $claims['sub']]);
    usort($rows, fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
    $out = array_map(fn($p) => petition_public_row($p, $claims['sub']), $rows);
    ok($out, count($out) . ' petition(s)');
}

// ── CREATE (logged in) ───────────────────────────────────────
if ($path === '/' && $method === 'POST') {
    $claims = require_auth();
    $user = DB::findById('users', $claims['sub']);
    if (!$user) err('Authentication required', 401);

    $data = get_request_data();
    $title       = trim((string)($data['title'] ?? ''));
    $description = trim((string)($data['description'] ?? ''));
    $category    = trim((string)($data['category'] ?? 'other'));
    $state       = trim((string)($data['state'] ?? ''));
    $district    = trim((string)($data['district'] ?? ''));
    $institution = trim((string)($data['institution_name'] ?? ''));
    $anonymous   = filter_var($data['is_anonymous'] ?? false, FILTER_VALIDATE_BOOLEAN);

    if (mb_strlen($title) < 10 || mb_strlen($title) > 190) err('Title must be between 10 and 190 characters.');
    if (mb_strlen($description) < 30 || mb_strlen($description) > 10000) err('Description must be between 30 and 10000 characters.');
    if (!isset(PETITION_CATEGORIES[$category])) err('Invalid category.');

    $rawDemands = $data['demands'] ?? [];
    if (is_string($rawDemands)) $rawDemands = preg_split('/\r?\n/', $rawDemands);
    $demands = [];
    foreach ((array)$rawDemands as $d) {
        $d = trim((string)$d);
        if ($d !== '') $demands[] = mb_substr($d, 0, 300);
    }
    $demands = array_slice($demands, 0, 10);
    if (!$demands) err('Add at least one specific demand.');

    $reference = 'AISUP-' . strtoupper(bin2hex(random_bytes(3)));
    $petitionId = 'PET-' . gmdate('Y') . '-' . strtoupper(bin2hex(random_bytes(2)));

    $doc = DB::insert('petitions', [
        'petition_id'      => $petitionId,
        'reference_no'     => $reference,
        'user_id'          => $claims['sub'],
        'title'            => $title,
        'description'      => $description,
        'category'         => $category,
        'state'            => $state,
        'district'         => $district,
        'institution_name' => $institution,
        'is_anonymous'     => $anonymous ? 1 : 0,
        'petitioner_name'  => $anonymous ? '' : (string)($user['name'] ?? ''),
        'petitioner_email' => $anonymous ? '' : (string)($user['email'] ?? ''),
        'petitioner_mobile'=> $anonymous ? '' : (string)($user['mobile'] ?? ''),
        'demands'          => $demands,
        'status'           => 'open',
        'support_count'    => 0,
        'admin_response'   => '',
    ]);
    audit_log('petition_created', 'petitions', $doc['_id'], 'Petition filed: ' . $reference, $claims, $_SERVER['REMOTE_ADDR'] ?? '');
    ok(['_id' => $doc['_id'], 'petition_id' => $petitionId, 'reference_no' => $reference], 'Petition filed successfully.', 201);
}

// ── ADMIN LIST (Super Admin) ─────────────────────────────────
if ($path === '/admin/all' && $method === 'GET') {
    require_role('super_admin');
    $rows = DB::query("SELECT * FROM petitions ORDER BY created_at DESC LIMIT 500");
    ok(array_map(fn($p) => petition_public_row($p), $rows));
}

// ── ADMIN STATUS UPDATE (Super Admin) ────────────────────────
if (preg_match('#^/admin/([^/]+)/status$#', $path, $m) && $method === 'POST') {
    $claims = require_role('super_admin');
    $petition = petition_find($m[1]);
    if (!$petition) err('Petition not found', 404);
    $data = get_request_data();
    $status = trim((string)($data['status'] ?? ''));
    if (!in_array($status, PETITION_STATUSES, true)) err('Invalid status.');
    $response = trim((string)($data['admin_response'] ?? ''));
    DB::updateOne('petitions', $petition['_id'], [
        'status'         => $status,
        'admin_response' => mb_substr($response, 0, 5000),
    ]);
    audit_log('petition_status', 'petitions', $petition['_id'], "Status -> $status", $claims, $_SERVER['REMOTE_ADDR'] ?? '');
    if (!empty($petition['user_id'])) {
        try {
            DB::insert('notifications', [
                'user_id' => $petition['user_id'],
                'type'    => 'petition_update',
                'title'   => 'Petition update: ' . ($petition['reference_no'] ?? ''),
                'body'    => 'Your petition "' . ($petition['title'] ?? '') . '" is now ' . str_replace('_', ' ', $status) . '.',
                'link'    => 'petitions',
            ]);
        } catch (Throwable $e) {}
    }
    ok(['status' => $status], 'Petition status updated.');
}

// ── SUPPORT / ENDORSE ────────────────────────────────────────
if (preg_match('#^/([^/]+)/support$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $petition = petition_find($m[1]);
    if (!$petition) err('Petition not found', 404);
    if (($petition['status'] ?? '') === 'closed') err('This petition is closed.', 400);
    if (($petition['user_id'] ?? '') === $claims['sub']) err('You cannot support your own petition.', 400);

    $existing = DB::queryFirst(
        "SELECT _id FROM petition_supports WHERE petition_id = ? AND user_id = ? LIMIT 1",
        [$petition['_id'], $claims['sub']]
    );
    if ($existing) {
        ok(['support_count' => (int)($petition['support_count'] ?? 0), 'supported' => true], 'You already support this petition.');
    }
    DB::insert('petition_supports', [
        'petition_id' => $petition['_id'],
        'user_id'     => $claims['sub'],
        'created_at'  => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
    DB::execute("UPDATE petitions SET support_count = COALESCE(support_count, 0) + 1 WHERE _id = ?", [$petition['_id']]);
    $newCount = (int)($petition['support_count'] ?? 0) + 1;
    ok(['support_count' => $newCount, 'supported' => true], 'Support recorded. Thank you!');
}

// ── DETAIL (public) ──────────────────────────────────────────
if ($method === 'GET' && preg_match('#^/([^/]+)$#', $path, $m)) {
    $petition = petition_find($m[1]);
    if (!$petition) err('Petition not found', 404);
    $viewer = petition_viewer_id();
    $row = petition_public_row($petition, $viewer);
    if ($viewer !== '') {
        $s = DB::queryFirst(
            "SELECT _id FROM petition_supports WHERE petition_id = ? AND user_id = ? LIMIT 1",
            [$petition['_id'], $viewer]
        );
        $row['supported'] = (bool)$s;
    }
    ok($row);
}

err('Endpoint not found', 404);
