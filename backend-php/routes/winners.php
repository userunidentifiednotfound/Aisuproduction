<?php
// =============================================================
//  routes/winners.php — event winners, photo requests & awards
//  API prefix: /api/awards
// =============================================================

if (is_file(__DIR__ . '/../email_service.php')) require_once __DIR__ . '/../email_service.php';
require_once __DIR__ . '/../rbac.php';

$path   = $GLOBALS['SUB_PATH'] ?? '/';
$method = $GLOBALS['METHOD'] ?? 'GET';

const AWARD_POINTS = [1 => 100, 2 => 60, 3 => 40];

function request_winner_photo(array $award, ?array $user, bool $isPublished = false): void
{
    send_blind_award_photo_request($award, $user, $isPublished);
}

// ── DECLARE WINNERS & RUNNERS ────────────────────────────────
if ($path === '/declare' && $method === 'POST') {
    $claims = require_auth();
    $data   = get_request_data();
    $compId = trim(substr(strip_tags((string) ($data['comp_id'] ?? '')), 0, 64));
    $comp   = $compId !== '' ? DB::findOne('competitions', 'comp_id', $compId) : null;
    if (!$comp) err('Competition not found', 404);

    $event = !empty($comp['event_id']) ? DB::findOne('events', 'event_id', $comp['event_id']) : null;
    $editors = is_array($event['editor_ids'] ?? null) ? $event['editor_ids'] : (json_decode($event['editor_ids'] ?? '[]', true) ?: []);
    $isCreatorOrEditor = ($comp['created_by'] ?? '') === ($claims['sub'] ?? '') || ($event && (($event['created_by'] ?? '') === ($claims['sub'] ?? '') || in_array($claims['sub'] ?? '', $editors, true)));
    if (!is_super_admin($claims) && !has_permission($claims['role'] ?? '', 'competitions.manage') && !$isCreatorOrEditor) {
        err('Permission denied: competitions.manage', 403);
    }

    $winnersCount = isset($data['winners_count']) ? max(1, intval($data['winners_count'])) : max(1, intval($comp['winners_count'] ?? 1));
    $runnersCount = isset($data['runners_count']) ? max(0, intval($data['runners_count'])) : max(0, intval($comp['runners_count'] ?? 2));
    if (isset($data['winners_count']) || isset($data['runners_count'])) {
        DB::updateOne('competitions', $comp['_id'], [
            'winners_count' => $winnersCount,
            'runners_count' => $runnersCount,
        ]);
    }
    $maxRank = $winnersCount + $runnersCount;

    $rows = $data['winners'] ?? [];
    if (!is_array($rows) || !$rows) err('Send at least one winner or runner.', 422);
    if (count($rows) > 200) err('Too many entries in one call (max 200).', 422);

    foreach (DB::findMany('awards', null, null, ['comp_id' => $compId]) as $old) {
        DB::deleteOne('awards', $old['_id']);
    }

    $notify = array_key_exists('notify', $data) ? (bool) $data['notify'] : true;
    $isPublished = in_array($comp['result_status'] ?? '', ['approved', 'published'], true);
    $isTeamComp  = intval($comp['is_team'] ?? 0) === 1 && ($comp['comp_type'] ?? '') !== 'group_quiz';
    $saved  = [];
    $mailed = 0;

    foreach ($rows as $i => $r) {
        $position = (int) ($r['position'] ?? ($i + 1));
        if ($position < 1 || $position > $maxRank) {
            err('Entry ' . ($i + 1) . ': position must be between 1 and ' . $maxRank . '.', 422);
        }
        $awardType = in_array(($r['award_type'] ?? ''), ['winner', 'runner'], true)
            ? $r['award_type']
            : ($position <= $winnersCount ? 'winner' : 'runner');

        $teamId   = trim(substr(strip_tags((string) ($r['team_id'] ?? '')), 0, 64));
        $teamName = trim(substr(strip_tags((string) ($r['team_name'] ?? '')), 0, 255));
        $catLabel = trim(substr(strip_tags((string) ($r['category'] ?? '')), 0, 80));

        // Expand team members when team competition (except group_quiz)
        $targets = [];
        if ($isTeamComp || $teamId !== '' || $teamName !== '') {
            if ($teamId !== '') {
                $tRegs = DB::query("SELECT * FROM event_registrations WHERE comp_id = ? AND team_id = ?", [$compId, $teamId]);
            } elseif ($teamName !== '') {
                $tRegs = DB::query("SELECT * FROM event_registrations WHERE comp_id = ? AND LOWER(team_name) = ?", [$compId, strtolower($teamName)]);
            } else {
                $tRegs = [];
            }
            $seenEmails = [];
            foreach ($tRegs as $tr) {
                $em = strtolower(trim((string)($tr['participant_email'] ?? '')));
                $nm = trim((string)($tr['participant_name'] ?? ''));
                if ($nm === '') continue;
                $key = $em ?: strtolower($nm);
                if (isset($seenEmails[$key])) continue;
                $seenEmails[$key] = true;
                $targets[] = [
                    'name'      => $nm,
                    'email'     => $em,
                    'user_id'   => $tr['user_id'] ?? '',
                    'team_id'   => $tr['team_id'] ?? $teamId,
                    'team_name' => $tr['team_name'] ?? $teamName,
                    'category'  => $catLabel ?: (!empty($tr['level']) ? 'Level-' . $tr['level'] : ''),
                ];
            }
            // Also check JSON team_members if passed or stored on registration
            $extraMembers = $r['team_members'] ?? [];
            if (!is_array($extraMembers) && !empty($tRegs[0]['team_members'])) {
                $extraMembers = json_decode($tRegs[0]['team_members'], true) ?: [];
            }
            if (is_array($extraMembers)) {
                foreach ($extraMembers as $tm) {
                    if (!is_array($tm)) continue;
                    $em = strtolower(trim((string)($tm['email'] ?? '')));
                    $nm = trim((string)($tm['name'] ?? ''));
                    if ($nm === '') continue;
                    $key = $em ?: strtolower($nm);
                    if (isset($seenEmails[$key])) continue;
                    $seenEmails[$key] = true;
                    $targets[] = [
                        'name'      => $nm,
                        'email'     => $em,
                        'user_id'   => '',
                        'team_id'   => $teamId,
                        'team_name' => $teamName,
                        'category'  => $catLabel,
                    ];
                }
            }
        }

        if (!$targets) {
            $name  = trim(substr(strip_tags((string) ($r['name'] ?? '')), 0, 120));
            $email = strtolower(trim((string) ($r['email'] ?? '')));
            if ($name === '') err('Entry ' . ($i + 1) . ' needs a name.', 422);
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) err('Entry ' . ($i + 1) . ': invalid email.', 422);
            $targets[] = [
                'name'      => $name,
                'email'     => $email,
                'user_id'   => $r['user_id'] ?? '',
                'team_id'   => $teamId,
                'team_name' => $teamName,
                'category'  => $catLabel,
            ];
        }

        foreach ($targets as $t) {
            $user = null;
            if (!empty($t['user_id'])) $user = DB::findOne('users', '_id', (string) $t['user_id']);
            if (!$user && $t['email'] !== '') $user = DB::queryFirst("SELECT * FROM users WHERE LOWER(email) = ?", [$t['email']]);

            $award = DB::insert('awards', [
                'comp_id'     => $compId,
                'user_id'     => $user['_id'] ?? '',
                'name'        => substr($t['name'], 0, 120),
                'email'       => $t['email'],
                'category'    => substr($t['category'], 0, 80),
                'position'    => $position,
                'award_type'  => $awardType,
                'team_id'     => $t['team_id'],
                'team_name'   => $t['team_name'],
                'declared_by' => $claims['sub'] ?? '',
                'declared_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);

            if ($user && function_exists('award_points')) {
                award_points($user['_id'], $awardType . '.' . $position, AWARD_POINTS[$position] ?? 20, $award['_id']);
            }

            if ($notify && ($t['email'] !== '' || !empty($user['_id']))) {
                request_winner_photo($award, $user, $isPublished);
                $mailed++;
            }

            $saved[] = $award;
        }
    }

    audit_log('event.winners_declared', 'competitions', $compId, json_encode(['winners' => count($saved), 'notified' => $mailed]), $claims);
    ok(['count' => count($saved), 'notified' => $mailed, 'winners' => $saved], 'Winners declared', 201);
}

// ── LIST EVENTS THAT HAVE WINNERS (public, published only) ────
if ($path === '/events' && $method === 'GET') {
    $awards = DB::findAll('awards');
    $comps  = [];
    foreach (DB::findAll('competitions') as $c) $comps[$c['comp_id']] = $c;
    $events = [];
    foreach (DB::findAll('events') as $e) $events[$e['event_id']] = $e;

    $grouped = [];
    foreach ($awards as $a) {
        $comp = $comps[$a['comp_id'] ?? ''] ?? null;
        if ($comp && !in_array($comp['result_status'] ?? '', ['approved', 'published'], true)) {
            continue;
        }
        $evId = $comp['event_id'] ?? ($a['comp_id'] ?? 'OTHER');
        $ev   = $events[$evId] ?? null;
        if (!isset($grouped[$evId])) {
            $grouped[$evId] = [
                'event_id'     => $evId,
                'event_title'  => $ev['title'] ?? ($comp['title'] ?? $evId),
                'event_date'   => $ev['event_date'] ?? '',
                'logo'         => $ev['logo'] ?? '',
                'winner_count' => 0,
            ];
        }
        $grouped[$evId]['winner_count']++;
    }
    ok(array_values($grouped));
}

// ── LIST ALL WINNERS FOR AN EVENT (public, published only) ───
if (preg_match('#^/by-event/([^/]+)$#', $path, $m) && $method === 'GET') {
    $evId = $m[1];
    $ev   = DB::findOne('events', 'event_id', $evId) ?? DB::findById('events', $evId);
    $comps = DB::query("SELECT comp_id, title, comp_type, is_team, result_status FROM competitions WHERE event_id = ?", [$evId]);
    $publishedIds = [];
    $compTitles = [];
    $compIsTeam = [];
    foreach ($comps as $c) {
        $compTitles[$c['comp_id']] = $c['title'];
        $compIsTeam[$c['comp_id']] = intval($c['is_team'] ?? 0) === 1;
        if (in_array($c['result_status'] ?? '', ['approved', 'published'], true)) {
            $publishedIds[] = $c['comp_id'];
        }
    }

    $awards = DB::findAll('awards');
    $out = [];
    $teamBuckets = [];
    foreach ($awards as $a) {
        $cid = $a['comp_id'] ?? '';
        if ($cid !== $evId && !in_array($cid, $publishedIds, true)) continue;
        $pos   = (int)($a['position'] ?? 0);
        $atype = $a['award_type'] ?? ($pos <= 1 ? 'winner' : 'runner');
        $tName = trim((string)($a['team_name'] ?? ''));
        $tId   = trim((string)($a['team_id'] ?? ''));
        if ($tName !== '' || ($compIsTeam[$cid] ?? false)) {
            $bKey = $cid . '|' . $pos . '|' . ($tId ?: strtolower($tName ?: ($a['name'] ?? '')));
            if (!isset($teamBuckets[$bKey])) {
                $teamBuckets[$bKey] = [
                    'name'       => $tName ?: ($a['name'] ?? ''),
                    'team_name'  => $tName ?: ($a['name'] ?? ''),
                    'is_team'    => true,
                    'position'   => $pos,
                    'award_type' => $atype,
                    'comp_id'    => $cid,
                    'category'   => $a['category'] ?? ($compTitles[$cid] ?? ''),
                    'comp_title' => $compTitles[$cid] ?? ($a['category'] ?? ''),
                    'members'    => [],
                    'photo'      => $a['photo'] ?? '',
                    'has_photo'  => !empty($a['photo']),
                ];
            }
            $teamBuckets[$bKey]['members'][] = [
                'name'      => $a['name'] ?? '',
                'photo'     => $a['photo'] ?? '',
                'has_photo' => !empty($a['photo']),
            ];
            if (empty($teamBuckets[$bKey]['photo']) && !empty($a['photo'])) {
                $teamBuckets[$bKey]['photo'] = $a['photo'];
                $teamBuckets[$bKey]['has_photo'] = true;
            }
        } else {
            $out[] = [
                'name'       => $a['name'] ?? '',
                'team_name'  => '',
                'is_team'    => false,
                'position'   => $pos,
                'award_type' => $atype,
                'comp_id'    => $cid,
                'category'   => $a['category'] ?? ($compTitles[$cid] ?? ''),
                'comp_title' => $compTitles[$cid] ?? ($a['category'] ?? ''),
                'members'    => [],
                'photo'      => $a['photo'] ?? '',
                'has_photo'  => !empty($a['photo']),
            ];
        }
    }
    foreach ($teamBuckets as $tb) $out[] = $tb;
    usort($out, fn($a, $b) => ($a['position'] <=> $b['position']) ?: strcmp($a['comp_title'], $b['comp_title']));
    ok(['event_id' => $evId, 'event_title' => $ev['title'] ?? $evId, 'winners' => $out]);
}

// ── RECENT PUBLISHED WINNERS (public — for homepage preview) ──
if ($path === '/recent' && $method === 'GET') {
    $limit = max(1, min(12, intval($_GET['limit'] ?? 6)));
    $rows = DB::query(
        "SELECT a._id, a.comp_id, a.name, a.team_name, a.position, a.category, a.photo, a.declared_at, c.title AS comp_title, c.event_id, c.result_status
         FROM awards a
         INNER JOIN competitions c ON c.comp_id = a.comp_id
         WHERE c.result_status IN ('approved', 'published')
         ORDER BY a.declared_at DESC, a.position ASC
         LIMIT $limit"
    );
    $out = array_map(fn($r) => [
        'name'       => $r['name'] ?? '',
        'team_name'  => $r['team_name'] ?? '',
        'position'   => (int) ($r['position'] ?? 0),
        'award_type' => ((int) ($r['position'] ?? 1) <= 1 ? 'winner' : 'runner'),
        'comp_id'    => $r['comp_id'] ?? '',
        'event_id'   => $r['event_id'] ?? '',
        'comp_title' => $r['comp_title'] ?? ($r['category'] ?? ''),
        'category'   => $r['category'] ?? '',
        'photo'      => $r['photo'] ?? '',
        'has_photo'  => !empty($r['photo']),
    ], $rows ?: []);
    ok($out);
}

// ── LIST WINNERS FOR A COMPETITION (public) ──────────────────
if (preg_match('#^/event/([^/]+)$#', $path, $m) && $method === 'GET') {
    $rows = DB::findMany('awards', null, null, ['comp_id' => $m[1]]);
    usort($rows, fn($a, $b) => ($a['position'] ?? 9) <=> ($b['position'] ?? 9));
    $out = array_map(fn($a) => [
        'name'      => $a['name'] ?? '',
        'position'  => (int) ($a['position'] ?? 0),
        'category'  => $a['category'] ?? '',
        'photo'     => $a['photo'] ?? '',
        'has_photo' => !empty($a['photo']),
    ], $rows);
    ok($out, count($out) . ' winner(s)');
}

// ── MY AWARDS (participant — hides comp/level/rank until published) ─
if ($path === '/mine' && $method === 'GET') {
    $claims = require_auth();
    $me     = DB::findOne('users', '_id', $claims['sub']);
    $email  = strtolower((string) ($me['email'] ?? ''));

    $rows = array_values(array_filter(DB::findAll('awards'), function ($a) use ($claims, $email) {
        if (($a['user_id'] ?? '') === $claims['sub']) return true;
        return $email !== '' && strtolower((string) ($a['email'] ?? '')) === $email;
    }));
    usort($rows, fn($a, $b) => strcmp((string) ($b['declared_at'] ?? ''), (string) ($a['declared_at'] ?? '')));

    $compsById = [];
    foreach (DB::findAll('competitions') as $c) $compsById[$c['comp_id']] = $c;

    $out = array_map(function ($a) use ($compsById) {
        $comp = $compsById[$a['comp_id'] ?? ''] ?? null;
        $isPublished = $comp ? in_array($comp['result_status'] ?? '', ['approved', 'published'], true) : false;
        if (!$isPublished) {
            return [
                'id'                => $a['_id'],
                'results_published' => false,
                'comp_id'           => '',
                'comp_title'        => 'Award Shortlisted (Pending Publication)',
                'position'          => null,
                'award_type'        => 'shortlisted',
                'category'          => '',
                'team_name'         => '',
                'photo'             => $a['photo'] ?? '',
                'has_photo'         => !empty($a['photo']),
                'declared_at'       => $a['declared_at'] ?? '',
            ];
        }
        return [
            'id'                => $a['_id'],
            'results_published' => true,
            'comp_id'           => $a['comp_id'] ?? '',
            'comp_title'        => $comp['title'] ?? '',
            'position'          => (int) ($a['position'] ?? 0),
            'award_type'        => $a['award_type'] ?? (((int)($a['position'] ?? 0) <= 1) ? 'winner' : 'runner'),
            'category'          => $a['category'] ?? '',
            'team_name'         => $a['team_name'] ?? '',
            'photo'             => $a['photo'] ?? '',
            'has_photo'         => !empty($a['photo']),
            'declared_at'       => $a['declared_at'] ?? '',
        ];
    }, $rows);
    ok($out, count($out) . ' award(s)');
}

// ── UPLOAD THE WINNER PHOTO ─────────────────────────────────
if (preg_match('#^/([^/]+)/photo$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $award  = DB::findOne('awards', '_id', $m[1]);
    if (!$award) err('Award not found', 404);

    $me       = DB::findOne('users', '_id', $claims['sub']);
    $isOwner  = ($award['user_id'] ?? '') === $claims['sub']
        || (strtolower((string) ($me['email'] ?? '')) !== ''
            && strtolower((string) ($award['email'] ?? '')) === strtolower((string) ($me['email'] ?? '')));
    $isStaff  = has_permission($claims['role'] ?? '', 'competitions.manage');

    if (!$isOwner && !$isStaff) err('Permission denied', 403);

    $file = $_FILES['photo'] ?? $_FILES['image'] ?? null;
    if (!$file) err('No photo uploaded', 422);
    if ((int) $file['size'] > 4 * 1024 * 1024) err('The photo must be under 4 MB.', 422);

    $name = save_upload($file, 'winners');
    if (!$name) err('Use a JPG, PNG or WEBP image.', 422);

    DB::updateOne('awards', $award['_id'], [
        'photo'    => $name,
        'photo_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'photo_by' => $claims['sub'],
    ]);

    audit_log('award.photo_uploaded', 'awards', $award['_id'], $award['name'] ?? '', $claims);
    ok(['photo' => $name], 'Photo saved');
}

// ── LIST WINNER / RUNNER PHOTOS FOR A COMPETITION (SA, Founder, creator, editor) ──
if ($path === '/photos' && $method === 'GET') {
    $claims = require_auth();
    $compId = trim((string) ($_GET['comp_id'] ?? ''));
    if ($compId === '') err('comp_id is required', 422);
    $comp = DB::findOne('competitions', 'comp_id', $compId);
    if (!$comp) err('Competition not found', 404);
    $event = !empty($comp['event_id']) ? DB::findOne('events', 'event_id', $comp['event_id']) : null;
    $editors = is_array($event['editor_ids'] ?? null) ? $event['editor_ids'] : (json_decode($event['editor_ids'] ?? '[]', true) ?: []);
    $isCreatorOrEditor = ($comp['created_by'] ?? '') === ($claims['sub'] ?? '') || ($event && (($event['created_by'] ?? '') === ($claims['sub'] ?? '') || in_array($claims['sub'] ?? '', $editors, true)));
    $canManage = is_super_admin($claims) || (function_exists('is_founder') && is_founder($claims)) || $isCreatorOrEditor;
    if (!$canManage) err('Permission denied', 403);
    $rows = DB::findMany('awards', null, null, ['comp_id' => $compId]);
    usort($rows, fn($a, $b) => ($a['position'] ?? 9) <=> ($b['position'] ?? 9));
    $out = array_map(fn($a) => [
        'id' => $a['_id'], 'name' => $a['name'] ?? '', 'email' => $a['email'] ?? '',
        'position' => (int)($a['position'] ?? 0), 'award_type' => $a['award_type'] ?? 'winner',
        'team_name' => $a['team_name'] ?? '', 'category' => $a['category'] ?? '',
        'photo' => $a['photo'] ?? '', 'has_photo' => !empty($a['photo']),
        'photo_url' => !empty($a['photo']) ? ('/backend-php/uploads/winners/' . rawurlencode($a['photo'])) : '',
        'photo_at' => $a['photo_at'] ?? '',
    ], $rows);
    ok(['comp_id' => $compId, 'comp_title' => $comp['title'] ?? $compId, 'photos' => $out]);
}

// ── DOWNLOAD ALL WINNER / RUNNER PHOTOS AS ZIP (Super Admin / Founder only) ──
if ($path === '/photos-zip' && $method === 'GET') {
    $claims = require_auth();
    if (!is_super_admin($claims) && !(function_exists('is_founder') && is_founder($claims))) err('Only Super Admin / Founder can download the photo set.', 403);
    if (!class_exists('ZipArchive')) err('ZIP support is not available on this server.', 500);
    $compId = trim((string) ($_GET['comp_id'] ?? ''));
    if ($compId === '') err('comp_id is required', 422);
    $comp = DB::findOne('competitions', 'comp_id', $compId);
    if (!$comp) err('Competition not found', 404);
    $rows = DB::findMany('awards', null, null, ['comp_id' => $compId]);
    usort($rows, fn($a, $b) => ($a['position'] ?? 9) <=> ($b['position'] ?? 9));
    $tmp = tempnam(sys_get_temp_dir(), 'aisu_wphotos_');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) err('Could not build the ZIP file.', 500);
    $manifest = "Position,Type,Name,Team,Email,PhotoFile\n";
    $n = 0;
    foreach ($rows as $i => $a) {
        $photo = (string) ($a['photo'] ?? '');
        $slug = trim(preg_replace('/[^A-Za-z0-9]+/', '_', (string) ($a['name'] ?? 'winner')), '_');
        $ext = $photo !== '' ? strtolower(pathinfo($photo, PATHINFO_EXTENSION)) : 'jpg';
        $file = sprintf('%02d_%s_%s.%s', $i + 1, (string) ($a['award_type'] ?? 'winner'), $slug ?: 'winner', $ext ?: 'jpg');
        $added = false;
        if ($photo !== '' && is_file(UPLOAD_DIR . '/winners/' . $photo)) {
            if ($zip->addFile(UPLOAD_DIR . '/winners/' . $photo, 'photos/' . $file)) $added = true;
        }
        if ($added) $n++;
        $manifest .= sprintf("%d,%s,%s,%s,%s,%s\n", (int) ($a['position'] ?? 0), (string) ($a['award_type'] ?? ''), str_replace(',', ' ', (string) ($a['name'] ?? '')), str_replace(',', ' ', (string) ($a['team_name'] ?? '')), (string) ($a['email'] ?? ''), $added ? ('photos/' . $file) : 'NOT_UPLOADED');
    }
    $zip->addFromString('winners_list.csv', $manifest);
    $zip->close();
    if ($n === 0) { @unlink($tmp); err('No winner photos have been uploaded yet.', 404); }
    $zipName = 'Winners_Photos_' . preg_replace('/[^A-Za-z0-9_-]+/', '_', $compId) . '.zip';
    audit_log('award.photos_zip_download', 'competitions', $compId, "$n photo(s)", $claims);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $zipName . '"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

err('Endpoint not found', 404);
