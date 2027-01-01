<?php
// =============================================================
//  routes/track.php — Public visitor counter + content view counter
//  API prefix: /api/track
//  Security: only aggregate counters are exposed; no PII is stored.
// =============================================================

$path   = $GLOBALS['SUB_PATH'] ?? '/';
$method = $GLOBALS['METHOD'] ?? 'GET';

function track_ensure_tables(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        DB::execute("CREATE TABLE IF NOT EXISTS site_visits (
            _id VARCHAR(64) PRIMARY KEY,
            visitor_id VARCHAR(80) NOT NULL DEFAULT '',
            ip_hash VARCHAR(64) NOT NULL DEFAULT '',
            path VARCHAR(512) NOT NULL DEFAULT '',
            consent_choice VARCHAR(16) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_sv_created (created_at),
            KEY idx_sv_visitor (visitor_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        DB::execute("CREATE TABLE IF NOT EXISTS content_views (
            _id VARCHAR(64) PRIMARY KEY,
            entity_type VARCHAR(32) NOT NULL DEFAULT '',
            entity_id VARCHAR(160) NOT NULL DEFAULT '',
            viewer_id VARCHAR(80) NOT NULL DEFAULT '',
            ip_hash VARCHAR(64) NOT NULL DEFAULT '',
            view_date DATE NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uidx_cv_once (entity_type, entity_id, viewer_id, view_date),
            KEY idx_cv_entity (entity_type, entity_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {}
}

function track_viewer_id(string $provided = ''): string {
    $vid = trim($provided);
    if ($vid === '' && !empty($_COOKIE['aisu_visitor_id'])) $vid = preg_replace('/[^a-zA-Z0-9_.-]/', '', (string)$_COOKIE['aisu_visitor_id']);
    if ($vid === '') {
        $ip = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
        $ip = trim(explode(',', $ip)[0]);
        $vid = 'ip_' . substr(hash('sha256', $ip . '|aisu-visitor'), 0, 24);
    }
    return substr($vid, 0, 75);
}

function track_visitor_stats(): array {
    track_ensure_tables();
    $visitors = 0; $total = 0;
    try {
        $r = DB::queryFirst("SELECT COUNT(DISTINCT visitor_id) AS v, COUNT(*) AS t FROM site_visits");
        $visitors = (int)($r['v'] ?? 0);
        $total = (int)($r['t'] ?? 0);
    } catch (Throwable $e) {}
    return ['visitors' => $visitors, 'total_visits' => $total];
}

// ── GET /api/track/visitors ───────────────────────────────────
if ($path === '/visitors' && $method === 'GET') {
    ok(track_visitor_stats());
}

// ── POST /api/track/visit ─────────────────────────────────────
if ($path === '/visit' && $method === 'POST') {
    track_ensure_tables();
    $data = get_request_data();
    $vid = track_viewer_id((string)($data['visitor_id'] ?? ''));
    $ip = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
    $ip = trim(explode(',', $ip)[0]);
    $ipHash = substr(hash('sha256', $ip), 0, 64);
    $p = mb_substr(trim((string)($data['path'] ?? '')), 0, 500);
    $consent = mb_substr(trim((string)($data['consent'] ?? '')), 0, 16);
    try {
        // One visit row per visitor per day to keep the table small and fast.
        $today = gmdate('Y-m-d');
        $exists = DB::queryFirst("SELECT _id FROM site_visits WHERE visitor_id = ? AND DATE(created_at) = ? LIMIT 1", [$vid, $today]);
        if (!$exists) {
            DB::insert('site_visits', [
                '_id' => DB::makeId(),
                'visitor_id' => $vid,
                'ip_hash' => $ipHash,
                'path' => $p,
                'consent_choice' => $consent,
            ]);
        }
    } catch (Throwable $e) {}
    ok(track_visitor_stats());
}

// ── POST /api/track/view ──────────────────────────────────────
if ($path === '/view' && $method === 'POST') {
    track_ensure_tables();
    $data = get_request_data();
    $type = strtolower(trim((string)($data['type'] ?? '')));
    $id = trim((string)($data['id'] ?? ''));
    if (!in_array($type, ['content', 'publication', 'survey', 'event', 'competition', 'gallery', 'press'], true)) $type = 'content';
    $id = mb_substr($id, 0, 150);
    if ($id === '') err('id is required', 422);
    $viewer = track_viewer_id((string)($data['viewer_id'] ?? ''));
    $ip = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
    $ipHash = substr(hash('sha256', trim(explode(',', $ip)[0])), 0, 64);
    try {
        DB::execute("INSERT IGNORE INTO content_views (_id, entity_type, entity_id, viewer_id, ip_hash, view_date) VALUES (?, ?, ?, ?, ?, ?)", [
            DB::makeId(), $type, $id, $viewer, $ipHash, gmdate('Y-m-d')
        ]);
    } catch (Throwable $e) {}
    $count = 0;
    try {
        $r = DB::queryFirst("SELECT COUNT(DISTINCT viewer_id) AS c FROM content_views WHERE entity_type = ? AND entity_id = ?", [$type, $id]);
        $count = (int)($r['c'] ?? 0);
    } catch (Throwable $e) {}
    ok(['views' => $count]);
}

// ── GET /api/track/views?type=content&id=... OR ?type=content (map) ──
if ($path === '/views' && $method === 'GET') {
    track_ensure_tables();
    $type = strtolower(trim((string)($_GET['type'] ?? 'content')));
    $id = trim((string)($_GET['id'] ?? ''));
    if ($id !== '') {
        $r = DB::queryFirst("SELECT COUNT(DISTINCT viewer_id) AS c FROM content_views WHERE entity_type = ? AND entity_id = ?", [$type, $id]);
        ok(['views' => (int)($r['c'] ?? 0)]);
    }
    $map = [];
    try {
        foreach (DB::query("SELECT entity_id, COUNT(DISTINCT viewer_id) AS c FROM content_views WHERE entity_type = ? GROUP BY entity_id", [$type]) as $row) {
            $map[(string)$row['entity_id']] = (int)$row['c'];
        }
    } catch (Throwable $e) {}
    ok($map);
}

err('Endpoint not found', 404);
