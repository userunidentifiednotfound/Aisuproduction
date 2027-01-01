<?php
// =============================================================
//  routes/chat.php — WhatsApp-style chat: direct chats + groups
//  API prefix: /api/chat
//  Direct chat: allowed only with organization members (org_member / super_admin / founder).
//  Non-staff accounts cannot start direct chats with each other; they can message in groups.
//  Groups: automatic hierarchy groups (state, district, mandal, village, institution,
//  designation, level, role and combinations) + custom groups.
//  Super Admin / Founder control: on/off switches, view all chats/groups, delete.
// =============================================================

$path   = $GLOBALS['SUB_PATH'] ?? '/';
$method = $GLOBALS['METHOD'] ?? 'GET';

function chat_ensure_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    DB::execute("CREATE TABLE IF NOT EXISTS chat_threads (
        _id VARCHAR(64) PRIMARY KEY,
        user_a VARCHAR(64) NOT NULL,
        user_b VARCHAR(64) NOT NULL,
        created_by VARCHAR(64) DEFAULT '',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_message_at DATETIME NULL,
        last_message VARCHAR(500) DEFAULT '',
        UNIQUE KEY uniq_pair (user_a, user_b)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    DB::execute("CREATE TABLE IF NOT EXISTS chat_messages (
        _id VARCHAR(64) PRIMARY KEY,
        thread_id VARCHAR(64) NOT NULL,
        sender_id VARCHAR(64) NOT NULL,
        body TEXT,
        created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        read_at DATETIME NULL,
        deleted TINYINT(1) NOT NULL DEFAULT 0,
        KEY idx_thread (thread_id),
        KEY idx_sender (sender_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    DB::execute("CREATE TABLE IF NOT EXISTS chat_groups (
        _id VARCHAR(64) PRIMARY KEY,
        name VARCHAR(191) NOT NULL,
        group_key VARCHAR(191) NOT NULL,
        is_auto TINYINT(1) NOT NULL DEFAULT 0,
        rule_json TEXT,
        created_by VARCHAR(64) DEFAULT '',
        created_by_name VARCHAR(191) DEFAULT '',
        deleted TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_group_key (group_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    DB::execute("CREATE TABLE IF NOT EXISTS chat_group_members (
        _id VARCHAR(64) PRIMARY KEY,
        group_id VARCHAR(64) NOT NULL,
        user_id VARCHAR(64) NOT NULL,
        is_admin TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_group_member (group_id, user_id),
        KEY idx_gm_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    DB::execute("CREATE TABLE IF NOT EXISTS chat_group_messages (
        _id VARCHAR(64) PRIMARY KEY,
        group_key VARCHAR(191) NOT NULL,
        group_id VARCHAR(64) NOT NULL DEFAULT '',
        sender_id VARCHAR(64) NOT NULL,
        body TEXT,
        created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        deleted TINYINT(1) NOT NULL DEFAULT 0,
        KEY idx_ggm_key (group_key),
        KEY idx_ggm_sender (sender_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    DB::execute("CREATE TABLE IF NOT EXISTS chat_group_reads (
        _id VARCHAR(64) PRIMARY KEY,
        group_key VARCHAR(191) NOT NULL,
        user_id VARCHAR(64) NOT NULL,
        last_read_at DATETIME(3) NULL,
        UNIQUE KEY uniq_group_read (group_key, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (function_exists('ensure_username_column')) ensure_username_column();
    chat_ensure_attachment_columns();
}

function chat_ensure_attachment_columns(): void {
    foreach (['chat_messages', 'chat_group_messages'] as $tbl) {
        try {
            if (!DB::queryFirst("SHOW COLUMNS FROM `$tbl` LIKE 'attachment_url'")) {
                DB::execute("ALTER TABLE `$tbl` ADD COLUMN attachment_url VARCHAR(500) NOT NULL DEFAULT ''");
                DB::execute("ALTER TABLE `$tbl` ADD COLUMN attachment_type VARCHAR(20) NOT NULL DEFAULT ''");
                DB::execute("ALTER TABLE `$tbl` ADD COLUMN attachment_name VARCHAR(255) NOT NULL DEFAULT ''");
            }
        } catch (Throwable $e) {}
    }
}

function chat_attachment_payload($data): array {
    $att = is_array($data['attachment'] ?? null) ? $data['attachment'] : [];
    $url = trim((string)($att['url'] ?? ''));
    if ($url === '' || strpos($url, '/uploads/chat/') !== 0 || strpos($url, '..') !== false) {
        return ['', '', ''];
    }
    $type = strtolower(trim((string)($att['type'] ?? 'file')));
    if (!in_array($type, ['image', 'audio', 'file'], true)) $type = 'file';
    $name = mb_substr(preg_replace('/[\r\n\t]/', ' ', trim((string)($att['name'] ?? 'Attachment'))), 0, 200);
    if ($name === '') $name = 'Attachment';
    return [$url, $type, $name];
}

function chat_attachment_label(string $type, string $name): string {
    if ($type === 'image') return '📷 Photo';
    if ($type === 'audio') return '🎤 Voice message';
    return '📎 ' . ($name !== '' ? $name : 'File');
}

function chat_is_control(array $claims): bool {
    return is_super_admin($claims) || (function_exists('is_founder') && is_founder($claims));
}

function chat_is_staff(array $claims): bool {
    return chat_is_control($claims) || ($claims['role'] ?? '') === 'org_member';
}

function chat_setting(string $key, string $default = '1'): string {
    $row = DB::queryFirst("SELECT setting_value FROM org_settings WHERE setting_key = ? LIMIT 1", [$key]);
    if (!$row) return $default;
    return (string)($row['setting_value'] ?? $default);
}

function chat_enabled(): bool {
    return chat_setting('chat_enabled', '1') !== '0';
}
function chat_groups_enabled(): bool {
    return chat_setting('chat_groups_enabled', '1') !== '0';
}
function chat_group_create_allowed(): bool {
    return chat_setting('chat_group_create', '1') !== '0';
}

function chat_save_setting(string $key, string $val, array $claims): void {
    $row = DB::queryFirst("SELECT * FROM org_settings WHERE setting_key = ? LIMIT 1", [$key]);
    if ($row) DB::updateOne('org_settings', $row['_id'], ['setting_value' => $val, 'updated_by' => $claims['sub'], 'updated_at' => gmdate('Y-m-d H:i:s')]);
    else DB::insert('org_settings', ['setting_key' => $key, 'setting_value' => $val, 'updated_by' => $claims['sub'], 'updated_at' => gmdate('Y-m-d H:i:s')]);
    audit_log('chat.settings', 'org_settings', $key, $val, $claims);
}

function chat_role_label(string $role): string {
    $r = strtolower(trim($role));
    return match ($r) {
        'super_admin' => 'Super Admins',
        'org_member' => 'Organization Members',
        'student' => 'Student Members',
        'evaluator' => 'Evaluators',
        default => 'General Users',
    };
}

/** Returns a label that depicts who is in the group: Student Members / General Users / both. */
function chat_user_role_mix(array $userIds): string {
    $userIds = array_values(array_unique(array_filter(array_map('strval', $userIds), fn($x) => $x !== '')));
    if (!$userIds) return '';
    $in = implode(',', array_fill(0, count($userIds), '?'));
    $rows = DB::query("SELECT _id, role FROM users WHERE _id IN ($in)", $userIds);
    $studentIds = [];
    try {
        $srows = DB::query("SELECT DISTINCT user_id FROM student_members WHERE status = 'approved' AND user_id IN ($in)", $userIds);
        foreach ($srows as $sr) $studentIds[(string)$sr['user_id']] = true;
    } catch (Throwable $e) {}
    $hasStudent = false; $hasGeneral = false;
    foreach ($rows as $u) {
        $role = strtolower(trim((string)($u['role'] ?? '')));
        $isStudent = ($role === 'student') || isset($studentIds[(string)$u['_id']]);
        if ($isStudent) $hasStudent = true;
        elseif (in_array($role, ['user', ''], true)) $hasGeneral = true;
    }
    $parts = [];
    if ($hasStudent) $parts[] = 'Student Members';
    if ($hasGeneral) $parts[] = 'General Users';
    return implode(' & ', $parts);
}

/** Group display name that shows the member mix (student members / general users). */
function chat_group_display_name(string $name, array $members): string {
    $mix = chat_user_role_mix($members);
    if ($mix === '') return $name;
    if (stripos($name, 'Student Members') !== false || stripos($name, 'General Users') !== false) return $name;
    return $name . ' (' . $mix . ')';
}

/** Notify chat recipients (inserts rows in the notifications table). */
function chat_notify_users(array $userIds, string $excludeId, string $title, string $body, string $link): void {
    try {
        $uids = array_values(array_unique(array_filter(array_map('strval', $userIds), fn($x) => $x !== '' && $x !== $excludeId)));
        if (!$uids) return;
        $now = gmdate('Y-m-d\TH:i:s\Z');
        foreach (array_slice($uids, 0, 500) as $uid) {
            try {
                DB::insert('notifications', [
                    'user_id' => $uid, 'type' => 'chat_message', 'title' => mb_substr($title, 0, 190),
                    'body' => mb_substr($body, 0, 400), 'link' => $link, 'created_at' => $now,
                ]);
            } catch (Throwable $e) {}
        }
    } catch (Throwable $e) {}
}

/** Team communication groups: one group per team per competition (approved/pending teams). */
function chat_team_groups(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $out = [];
    try {
        $rows = DB::query("SELECT er.comp_id, er.team_id, er.team_name, er.user_id, c.title AS comp_title
            FROM event_registrations er JOIN competitions c ON c.comp_id = er.comp_id
            WHERE COALESCE(er.team_id, '') != '' AND er.reg_status = 'confirmed' AND COALESCE(c.is_team, 0) = 1
              AND COALESCE(er.team_status, '') IN ('approved', 'pending_approval')");
        $groups = [];
        foreach ($rows as $r) {
            $key = 'team:' . $r['comp_id'] . ':' . $r['team_id'];
            if (!isset($groups[$key])) $groups[$key] = [
                'comp_id' => $r['comp_id'], 'team_id' => $r['team_id'],
                'team_name' => ($r['team_name'] ?: $r['team_id']), 'comp_title' => ($r['comp_title'] ?: $r['comp_id']), 'members' => [],
            ];
            if (!empty($r['user_id']) && !in_array((string)$r['user_id'], $groups[$key]['members'], true)) $groups[$key]['members'][] = (string)$r['user_id'];
        }
        foreach ($groups as $key => $g) {
            if (empty($g['members'])) continue;
            $mix = chat_user_role_mix($g['members']);
            $name = 'Team: ' . $g['team_name'] . ' — ' . $g['comp_title'];
            if ($mix !== '') $name .= ' (' . $mix . ')';
            $out[$key] = ['key' => $key, 'name' => $name, 'kind' => 'auto', 'type' => 'team', 'group_id' => '', 'members' => $g['members'], 'comp_id' => $g['comp_id'], 'team_id' => $g['team_id']];
        }
    } catch (Throwable $e) {}
    $cache = $out;
    return $out;
}

function chat_user_card(string $uid): array {
    $u = DB::findById('users', $uid);
    if (!$u) return ['id' => $uid, 'name' => 'Deleted user', 'username' => '', 'role' => '', 'designation' => '', 'photo' => ''];
    return [
        'id' => $u['_id'], 'name' => $u['name'] ?? '', 'username' => $u['username'] ?? '',
        'role' => $u['role'] ?? '', 'designation' => $u['designation'] ?? '',
        'email' => $u['email'] ?? '', 'photo' => $u['photo'] ?? '',
        'is_founder' => intval($u['is_founder'] ?? 0), 'state' => $u['state'] ?? '',
    ];
}

function chat_is_staff_user(string $uid): bool {
    $u = DB::findById('users', $uid);
    if (!$u) return false;
    if (intval($u['is_founder'] ?? 0) === 1) return true;
    return in_array((string)($u['role'] ?? ''), ['super_admin', 'org_member'], true);
}

function chat_other_id(array $thread, string $me): string {
    return $thread['user_a'] === $me ? $thread['user_b'] : $thread['user_a'];
}

function chat_thread_payload(array $t, string $me): array {
    $other = chat_other_id($t, $me);
    $unread = DB::queryFirst("SELECT COUNT(*) AS c FROM chat_messages WHERE thread_id = ? AND sender_id != ? AND read_at IS NULL AND deleted = 0", [$t['_id'], $me]);
    return [
        'id' => $t['_id'],
        'other' => chat_user_card($other),
        'last_message' => $t['last_message'] ?? '',
        'last_message_at' => $t['last_message_at'] ?? $t['created_at'] ?? '',
        'unread' => intval($unread['c'] ?? 0),
    ];
}

// ── AUTOMATIC HIERARCHY GROUPS ───────────────────────────────
function chat_auto_groups(): array {
    $users = DB::query("SELECT _id, name, username, role, designation, designation_level, state, district, mandal, village, institution, is_founder FROM users WHERE status = 'active' AND COALESCE(is_active,1) = 1");
    $groups = [];
    $add = function (string $key, string $name, string $type, string $uid) use (&$groups) {
        if (!isset($groups[$key])) {
            $groups[$key] = ['key' => $key, 'name' => $name, 'kind' => 'auto', 'type' => $type, 'group_id' => '', 'members' => []];
        }
        if (!in_array($uid, $groups[$key]['members'], true)) $groups[$key]['members'][] = $uid;
    };
    $clean = fn($v) => trim((string)$v);
    foreach ($users as $u) {
        $uid = $u['_id'];
        $st = $clean($u['state'] ?? '');
        $ds = $clean($u['district'] ?? '');
        $mn = $clean($u['mandal'] ?? '');
        $vl = $clean($u['village'] ?? '');
        $des = $clean($u['designation'] ?? '');
        $lvl = strtolower($clean($u['designation_level'] ?? ''));
        $inst = $clean($u['institution'] ?? '');
        $role = strtolower($clean($u['role'] ?? ''));
        $isNational = ($lvl === 'national') || intval($u['is_founder'] ?? 0) === 1 || $role === 'super_admin' || $st === '' || strtoupper($st) === 'ALL';

        if ($isNational) $add('level:national', 'National Level Members', 'level', $uid);
        if ($lvl !== '' && $lvl !== 'national') $add('level:' . $lvl, 'All ' . ucfirst($lvl) . ' Level Members', 'level', $uid);
        if ($role !== '') $add('role:' . $role, 'All ' . chat_role_label($role), 'role', $uid);
        if ($des !== '') {
            $plural = str_ends_with($des, 'y') ? (substr($des, 0, -1) . 'ies') : (str_ends_with($des, 's') ? $des : ($des . 's'));
            $add('designation:' . $des, 'All ' . $plural, 'designation', $uid);
        }

        if ($st !== '' && strtoupper($st) !== 'ALL') {
            $add('state:' . $st, 'State: ' . $st, 'state', $uid);
            if ($des !== '') $add('state_desig:' . $st . '|' . $des, $des . ' — ' . $st, 'state_designation', $uid);
            if ($lvl !== '' && $lvl !== 'national') $add('state_level:' . $st . '|' . $lvl, ucfirst($lvl) . ' Team — ' . $st, 'state_level', $uid);
        }
        if ($ds !== '') $add('district:' . $ds . '|' . $st, 'District: ' . $ds . ($st ? ' (' . $st . ')' : ''), 'district', $uid);
        if ($mn !== '') $add('mandal:' . $mn . '|' . $ds, 'Mandal: ' . $mn . ($ds ? ' (' . $ds . ')' : ''), 'mandal', $uid);
        if ($vl !== '') $add('village:' . $vl . '|' . $mn, 'Village: ' . $vl . ($mn ? ' (' . $mn . ')' : ''), 'village', $uid);
        if ($inst !== '') $add('institution:' . $inst, 'Institution: ' . $inst, 'institution', $uid);
    }
    // Combination groups need at least 2 members to be useful.
    foreach ($groups as $k => $g) {
        if ((str_starts_with($k, 'state_desig:') || str_starts_with($k, 'state_level:')) && count($g['members']) < 2) {
            unset($groups[$k]);
        }
    }
    return $groups;
}

function chat_custom_group(string $idOrKey): ?array {
    $id = str_starts_with($idOrKey, 'grp:') ? substr($idOrKey, 4) : $idOrKey;
    $g = DB::findById('chat_groups', $id);
    if (!$g || intval($g['deleted'] ?? 0) === 1) return null;
    if (empty($g['group_key'])) $g['group_key'] = 'grp:' . $g['_id'];
    $members = DB::query("SELECT user_id FROM chat_group_members WHERE group_id = ?", [$g['_id']]);
    $g['members'] = array_map(fn($m) => $m['user_id'], $members);
    return $g;
}

/** Resolve a group key and confirm this user can access it. */
function chat_group_for_user(string $key, array $claims): ?array {
    $uid = (string)$claims['sub'];
    $control = chat_is_control($claims);
    if (str_starts_with($key, 'grp:')) {
        $g = chat_custom_group($key);
        if (!$g) return null;
        if (!$control && !in_array($uid, $g['members'], true)) return null;
        return ['key' => $g['group_key'], 'name' => chat_group_display_name((string)$g['name'], $g['members']), 'kind' => 'custom', 'type' => 'custom', 'group_id' => $g['_id'], 'members' => $g['members'], 'created_by' => $g['created_by'] ?? ''];
    }
    if (str_starts_with($key, 'team:')) {
        $teams = chat_team_groups();
        if (!isset($teams[$key])) return null;
        $g = $teams[$key];
        if (!$control && !in_array($uid, $g['members'], true)) return null;
        return $g;
    }
    $auto = chat_auto_groups();
    if (!isset($auto[$key])) return null;
    $g = $auto[$key];
    if (!$control && !in_array($uid, $g['members'], true)) return null;
    return ['key' => $g['key'], 'name' => chat_group_display_name((string)$g['name'], $g['members']), 'kind' => 'auto', 'type' => $g['type'], 'group_id' => '', 'members' => $g['members'], 'created_by' => ''];
}

function chat_groups_for_user(array $claims): array {
    $me = (string)$claims['sub'];
    $staff = chat_is_staff($claims);
    $out = [];
    foreach (chat_auto_groups() as $g) {
        if (!in_array($me, $g['members'], true)) continue;
        $out[] = ['key' => $g['key'], 'name' => chat_group_display_name((string)$g['name'], $g['members']), 'kind' => 'auto', 'type' => $g['type'], 'group_id' => '', 'member_count' => count($g['members']), 'last_message' => '', 'last_message_at' => '', 'unread' => 0];
    }
    // Team communication groups: every team member sees their own team group; control accounts see all.
    foreach (chat_team_groups() as $tg) {
        if (!chat_is_control($claims) && !in_array($me, $tg['members'], true)) continue;
        $out[] = ['key' => $tg['key'], 'name' => $tg['name'], 'kind' => 'auto', 'type' => 'team', 'group_id' => '', 'member_count' => count($tg['members']), 'last_message' => '', 'last_message_at' => '', 'unread' => 0];
    }
    $rows = $staff
        ? DB::query("SELECT * FROM chat_groups WHERE COALESCE(deleted,0)=0 ORDER BY created_at DESC")
        : DB::query("SELECT g.* FROM chat_groups g JOIN chat_group_members m ON m.group_id = g._id WHERE m.user_id = ? AND COALESCE(g.deleted,0)=0 ORDER BY g.created_at DESC", [$me]);
    foreach ($rows as $g) {
        $key = !empty($g['group_key']) ? $g['group_key'] : ('grp:' . $g['_id']);
        $mrows = DB::query("SELECT user_id FROM chat_group_members WHERE group_id = ?", [$g['_id']]);
        $gmIds = array_map(fn($m) => (string)$m['user_id'], $mrows);
        $out[] = ['key' => $key, 'name' => chat_group_display_name((string)$g['name'], $gmIds), 'kind' => 'custom', 'type' => 'custom', 'group_id' => $g['_id'], 'member_count' => count($gmIds), 'last_message' => '', 'last_message_at' => '', 'unread' => 0, 'created_by' => $g['created_by'] ?? ''];
    }
    foreach ($out as &$g) {
        $last = DB::queryFirst("SELECT body, created_at FROM chat_group_messages WHERE group_key = ? AND deleted = 0 ORDER BY created_at DESC LIMIT 1", [$g['key']]);
        if ($last) { $g['last_message'] = (string)$last['body']; $g['last_message_at'] = $last['created_at']; }
        $read = DB::queryFirst("SELECT last_read_at FROM chat_group_reads WHERE group_key = ? AND user_id = ?", [$g['key'], $me]);
        $since = $read['last_read_at'] ?? null;
        $un = $since
            ? DB::queryFirst("SELECT COUNT(*) c FROM chat_group_messages WHERE group_key = ? AND sender_id <> ? AND deleted = 0 AND created_at > ?", [$g['key'], $me, $since])
            : DB::queryFirst("SELECT COUNT(*) c FROM chat_group_messages WHERE group_key = ? AND sender_id <> ? AND deleted = 0", [$g['key'], $me]);
        $g['unread'] = intval($un['c'] ?? 0);
    }
    unset($g);
    usort($out, fn($a, $b) => strcmp((string)($b['last_message_at'] ?? ''), (string)($a['last_message_at'] ?? '')));
    return $out;
}

chat_ensure_schema();

// ── CONFIG ───────────────────────────────────────────────────
if ($path === '/config' && $method === 'GET') {
    $claims = require_auth();
    ok([
        'enabled' => chat_enabled(),
        'can_manage' => chat_is_control($claims),
        'is_staff' => chat_is_staff($claims),
        'groups_enabled' => chat_groups_enabled(),
        'group_create' => chat_group_create_allowed(),
    ]);
}

if ($path === '/config' && $method === 'POST') {
    $claims = require_auth();
    if (!chat_is_control($claims)) err('Only Super Admin / Founder can change chat settings.', 403);
    $data = get_request_data();
    if (array_key_exists('enabled', $data) && $data['enabled'] !== '') {
        $val = !empty($data['enabled']) && $data['enabled'] !== '0' ? '1' : '0';
        chat_save_setting('chat_enabled', $val, $claims);
    }
    if (array_key_exists('groups_enabled', $data) && $data['groups_enabled'] !== '') {
        $val = !empty($data['groups_enabled']) && $data['groups_enabled'] !== '0' ? '1' : '0';
        chat_save_setting('chat_groups_enabled', $val, $claims);
    }
    if (array_key_exists('group_create', $data) && $data['group_create'] !== '') {
        $val = !empty($data['group_create']) && $data['group_create'] !== '0' ? '1' : '0';
        chat_save_setting('chat_group_create', $val, $claims);
    }
    ok([
        'enabled' => chat_enabled(),
        'groups_enabled' => chat_groups_enabled(),
        'group_create' => chat_group_create_allowed(),
    ], 'Chat settings saved.');
}

// ── CONTACTS (people you can start a direct chat with) ───────
if ($path === '/contacts' && $method === 'GET') {
    $claims = require_auth();
    $me = (string)$claims['sub'];
    $q = trim((string)($_GET['q'] ?? ''));
    $out = [];
    $card = fn($u) => [
        'id' => $u['_id'], 'name' => $u['name'] ?? '', 'username' => $u['username'] ?? '',
        'role' => $u['role'] ?? '', 'designation' => $u['designation'] ?? '', 'is_founder' => intval($u['is_founder'] ?? 0),
    ];
    if (chat_is_staff($claims)) {
        // Staff can message any active account directly.
        $rows = $q !== ''
            ? DB::query("SELECT * FROM users WHERE _id != ? AND (name LIKE ? OR email LIKE ? OR mobile LIKE ? OR username LIKE ?) AND COALESCE(is_active,1) = 1 AND status = 'active' ORDER BY name ASC LIMIT 100", [$me, "%$q%", "%$q%", "%$q%", "%$q%"])
            : DB::query("SELECT * FROM users WHERE _id != ? AND COALESCE(is_active,1) = 1 AND status = 'active' ORDER BY role ASC, name ASC LIMIT 100", [$me]);
        foreach ($rows as $u) $out[] = $card($u);
    } else {
        // Non-staff accounts can start direct chats with organization members only.
        $rows = $q !== ''
            ? DB::query("SELECT * FROM users WHERE _id != ? AND role IN ('super_admin','org_member') AND status = 'active' AND (name LIKE ? OR email LIKE ? OR mobile LIKE ? OR username LIKE ?) ORDER BY (role = 'super_admin') DESC, name ASC LIMIT 50", [$me, "%$q%", "%$q%", "%$q%", "%$q%"])
            : DB::query("SELECT * FROM users WHERE _id != ? AND role IN ('super_admin','org_member') AND status = 'active' ORDER BY (role = 'super_admin') DESC, name ASC LIMIT 50", [$me]);
        foreach ($rows as $u) $out[] = $card($u);
    }
    ok($out);
}

// ── MY DIRECT THREADS ────────────────────────────────────────
if ($path === '/threads' && $method === 'GET') {
    $claims = require_auth();
    $me = (string)$claims['sub'];
    $rows = DB::query("SELECT * FROM chat_threads WHERE user_a = ? OR user_b = ? ORDER BY COALESCE(last_message_at, created_at) DESC LIMIT 100", [$me, $me]);
    ok(array_map(fn($t) => chat_thread_payload($t, $me), $rows));
}

if ($path === '/threads' && $method === 'POST') {
    $claims = require_auth();
    $me = (string)$claims['sub'];
    if (!chat_enabled() && !chat_is_control($claims)) err('Chat is turned OFF by Super Admin.', 403);
    $data = get_request_data();
    $otherId = trim((string)($data['user_id'] ?? ''));
    if ($otherId === '' || $otherId === $me) err('Choose a valid user to chat with.', 422);
    $other = DB::findById('users', $otherId);
    if (!$other) err('User not found.', 404);
    // Direct chat is allowed only when at least one side is an organization member.
    $meStaff = chat_is_staff($claims);
    $otherStaff = chat_is_staff_user($otherId);
    if (!$meStaff && !$otherStaff) {
        err('Direct chat is only allowed with organization members. Use a group to message other members.', 403);
    }
    $a = min($me, $otherId); $b = max($me, $otherId);
    $thread = DB::queryFirst("SELECT * FROM chat_threads WHERE user_a = ? AND user_b = ?", [$a, $b]);
    if (!$thread) {
        $row = DB::insert('chat_threads', [
            'user_a' => $a, 'user_b' => $b, 'created_by' => $me,
            'created_at' => gmdate('Y-m-d H:i:s'), 'last_message' => '', 'last_message_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $thread = DB::findById('chat_threads', $row['_id']);
    }
    ok(chat_thread_payload($thread, $me));
}

// ── THREAD MESSAGES ──────────────────────────────────────────
if (preg_match('#^/threads/([^/]+)/messages$#', $path, $m) && $method === 'GET') {
    $claims = require_auth();
    $me = (string)$claims['sub'];
    $thread = DB::findById('chat_threads', $m[1]);
    if (!$thread) err('Chat not found.', 404);
    $isMember = in_array($me, [$thread['user_a'], $thread['user_b']], true);
    if (!$isMember && !chat_is_control($claims)) err('Access denied.', 403);
    if ($isMember) {
        DB::execute("UPDATE chat_messages SET read_at = ? WHERE thread_id = ? AND sender_id != ? AND read_at IS NULL", [gmdate('Y-m-d H:i:s'), $thread['_id'], $me]);
    }
    $rows = DB::query("SELECT _id, sender_id, body, attachment_url, attachment_type, attachment_name, created_at, read_at, deleted FROM chat_messages WHERE thread_id = ? ORDER BY created_at ASC LIMIT 500", [$thread['_id']]);
    $msgs = array_map(fn($r) => [
        'id' => $r['_id'],
        'mine' => $r['sender_id'] === $me,
        'sender_id' => $r['sender_id'],
        'body' => $r['deleted'] ? '' : (string)$r['body'],
        'attachment_url' => intval($r['deleted']) === 1 ? '' : (string)($r['attachment_url'] ?? ''),
        'attachment_type' => intval($r['deleted']) === 1 ? '' : (string)($r['attachment_type'] ?? ''),
        'attachment_name' => intval($r['deleted']) === 1 ? '' : (string)($r['attachment_name'] ?? ''),
        'deleted' => intval($r['deleted']) === 1,
        'read' => !empty($r['read_at']),
        'created_at' => $r['created_at'],
    ], $rows);
    ok(['thread' => ['id' => $thread['_id'], 'other' => chat_user_card(chat_other_id($thread, $me))], 'messages' => $msgs]);
}

if (preg_match('#^/threads/([^/]+)/messages$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $me = (string)$claims['sub'];
    if (!chat_enabled() && !chat_is_control($claims)) err('Chat is turned OFF by Super Admin.', 403);
    $thread = DB::findById('chat_threads', $m[1]);
    if (!$thread) err('Chat not found.', 404);
    $isMember = in_array($me, [$thread['user_a'], $thread['user_b']], true);
    if (!$isMember && !chat_is_control($claims)) err('Access denied.', 403);
    // Enforce the direct-chat rule: both sides non-staff is not allowed.
    if (!chat_is_staff_user($thread['user_a']) && !chat_is_staff_user($thread['user_b'])) {
        err('Direct chat between members is not allowed. Please use a group.', 403);
    }
    $data = get_request_data();
    $body = trim((string)($data['body'] ?? ''));
    [$attUrl, $attType, $attName] = chat_attachment_payload($data);
    if ($body === '' && $attUrl === '') err('Message cannot be empty.', 422);
    if (mb_strlen($body) > 4000) err('Message is too long (max 4000 characters).', 422);
    $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
    $row = DB::insert('chat_messages', [
        'thread_id' => $thread['_id'], 'sender_id' => $me, 'body' => $body,
        'attachment_url' => $attUrl, 'attachment_type' => $attType, 'attachment_name' => $attName,
        'created_at' => $now, 'deleted' => 0,
    ]);
    $preview = $body !== '' ? $body : chat_attachment_label($attType, $attName);
    DB::updateOne('chat_threads', $thread['_id'], ['last_message' => mb_substr($preview, 0, 500), 'last_message_at' => $now]);
    // Notify the other participant(s) about the new direct message.
    $otherId = chat_other_id($thread, $me);
    $recipients = $otherId !== $me ? [$otherId] : [$thread['user_a'], $thread['user_b']];
    chat_notify_users($recipients, $me, 'New chat message from ' . ($claims['name'] ?? 'AISU'), $preview, 'my-account?openChat=1');
    ok(['id' => $row['_id'], 'created_at' => $now, 'read' => false], 'Message sent.');
}

// ── GROUPS: LIST MY GROUPS ───────────────────────────────────
if ($path === '/groups' && $method === 'GET') {
    $claims = require_auth();
    ok(chat_groups_for_user($claims));
}

// ── GROUPS: USER SEARCH FOR ADDING GROUP MEMBERS ─────────────
if ($path === '/group-users' && $method === 'GET') {
    require_auth();
    $q = trim((string)($_GET['q'] ?? ''));
    $rows = $q !== ''
        ? DB::query("SELECT _id, name, username, role, designation, state FROM users WHERE status = 'active' AND COALESCE(is_active,1) = 1 AND (name LIKE ? OR username LIKE ? OR email LIKE ? OR designation LIKE ? OR state LIKE ?) ORDER BY name ASC LIMIT 100", ["%$q%", "%$q%", "%$q%", "%$q%", "%$q%"])
        : DB::query("SELECT _id, name, username, role, designation, state FROM users WHERE status = 'active' AND COALESCE(is_active,1) = 1 ORDER BY name ASC LIMIT 100");
    ok(array_map(fn($u) => [
        'id' => $u['_id'], 'name' => $u['name'] ?? '', 'username' => $u['username'] ?? '',
        'role' => $u['role'] ?? '', 'designation' => $u['designation'] ?? '', 'state' => $u['state'] ?? '',
    ], $rows));
}

// ── GROUPS: CREATE CUSTOM GROUP ──────────────────────────────
if ($path === '/groups' && $method === 'POST') {
    $claims = require_auth();
    $uid = (string)$claims['sub'];
    if (!chat_enabled() && !chat_is_control($claims)) err('Chat is turned OFF by Super Admin.', 403);
    if (!chat_groups_enabled() && !chat_is_control($claims)) err('Group chat is turned OFF by Super Admin.', 403);
    if (!chat_group_create_allowed() && !chat_is_control($claims)) err('Group creation is turned OFF by Super Admin.', 403);
    $data = get_request_data();
    $name = trim((string)($data['name'] ?? ''));
    if ($name === '') err('Group name is required.', 422);
    if (mb_strlen($name) > 150) err('Group name is too long.', 422);
    $memberIds = is_array($data['member_ids'] ?? null) ? $data['member_ids'] : [];
    $id = DB::makeId();
    $key = 'grp:' . $id;
    DB::insert('chat_groups', [
        '_id' => $id, 'name' => $name, 'group_key' => $key, 'is_auto' => 0,
        'created_by' => $uid, 'created_by_name' => $claims['name'] ?? '',
        'deleted' => 0, 'created_at' => gmdate('Y-m-d H:i:s'),
    ]);
    $added = [];
    $addMember = function (string $mid, int $isAdmin = 0) use ($id, &$added) {
        if ($mid === '' || in_array($mid, $added, true)) return;
        $u = DB::findById('users', $mid);
        if (!$u) return;
        DB::insert('chat_group_members', ['_id' => DB::makeId(), 'group_id' => $id, 'user_id' => $mid, 'is_admin' => $isAdmin, 'created_at' => gmdate('Y-m-d H:i:s')]);
        $added[] = $mid;
    };
    $addMember($uid, 1);
    // Org members creating a group: super admins are added automatically with admin privileges.
    if (($claims['role'] ?? '') === 'org_member') {
        $saRows = DB::query("SELECT _id FROM users WHERE role = 'super_admin' AND status = 'active' AND COALESCE(is_active,1) = 1");
        foreach ($saRows as $sa) $addMember((string)$sa['_id'], 1);
    }
    foreach ($memberIds as $mid) $addMember(trim((string)$mid), 0);
    audit_log('chat.group_create', 'chat_groups', $id, "Group: $name", $claims);
    ok(['key' => $key, 'group_id' => $id, 'name' => $name, 'kind' => 'custom', 'type' => 'custom', 'member_count' => count($added), 'added' => count($added)], 'Group created.', 201);
}

// ── GROUPS: DELETE CUSTOM GROUP (creator or SA/Founder) ──────
if (preg_match('#^/groups/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_auth();
    $g = chat_custom_group($m[1]);
    if (!$g) err('Group not found.', 404);
    if (!chat_is_control($claims) && ($g['created_by'] ?? '') !== $claims['sub']) err('Only the group creator or Super Admin can delete this group.', 403);
    DB::execute("DELETE FROM chat_group_messages WHERE group_key = ?", [$g['group_key']]);
    DB::execute("DELETE FROM chat_group_members WHERE group_id = ?", [$g['_id']]);
    DB::execute("DELETE FROM chat_group_reads WHERE group_key = ?", [$g['group_key']]);
    DB::deleteOne('chat_groups', $g['_id']);
    audit_log('chat.group_delete', 'chat_groups', $g['_id'], 'Group removed', $claims);
    ok(null, 'Group deleted.');
}

// ── GROUPS: MESSAGES (GET + POST) ────────────────────────────
if ($path === '/groups/messages' && $method === 'GET') {
    $claims = require_auth();
    $me = (string)$claims['sub'];
    $key = trim((string)($_GET['key'] ?? ''));
    if ($key === '') err('Group key is required.', 422);
    $g = chat_group_for_user($key, $claims);
    if (!$g) err('Group not found or you are not a member.', 404);
    $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
    $rd = DB::queryFirst("SELECT _id FROM chat_group_reads WHERE group_key = ? AND user_id = ?", [$key, $me]);
    if ($rd) DB::updateOne('chat_group_reads', $rd['_id'], ['last_read_at' => $now]);
    else DB::insert('chat_group_reads', ['_id' => DB::makeId(), 'group_key' => $key, 'user_id' => $me, 'last_read_at' => $now]);
    $rows = DB::query(
        "SELECT m._id, m.sender_id, m.body, m.attachment_url, m.attachment_type, m.attachment_name, m.created_at, m.deleted, u.name AS sender_name, u.username AS sender_username
         FROM chat_group_messages m LEFT JOIN users u ON u._id = m.sender_id
         WHERE m.group_key = ? ORDER BY m.created_at ASC LIMIT 500",
        [$key]
    );
    $msgs = array_map(fn($r) => [
        'id' => $r['_id'], 'mine' => $r['sender_id'] === $me, 'sender_id' => $r['sender_id'],
        'sender_name' => $r['sender_name'] ?? 'Member', 'sender_username' => $r['sender_username'] ?? '',
        'body' => $r['deleted'] ? '' : (string)$r['body'],
        'attachment_url' => intval($r['deleted']) === 1 ? '' : (string)($r['attachment_url'] ?? ''),
        'attachment_type' => intval($r['deleted']) === 1 ? '' : (string)($r['attachment_type'] ?? ''),
        'attachment_name' => intval($r['deleted']) === 1 ? '' : (string)($r['attachment_name'] ?? ''),
        'deleted' => intval($r['deleted']) === 1,
        'created_at' => $r['created_at'],
    ], $rows);
    ok([
        'group' => ['key' => $g['key'], 'name' => $g['name'], 'kind' => $g['kind'], 'type' => $g['type'], 'group_id' => $g['group_id'], 'member_count' => count($g['members'])],
        'messages' => $msgs,
    ]);
}

if ($path === '/groups/messages' && $method === 'POST') {
    $claims = require_auth();
    $me = (string)$claims['sub'];
    if (!chat_enabled() && !chat_is_control($claims)) err('Chat is turned OFF by Super Admin.', 403);
    if (!chat_groups_enabled() && !chat_is_control($claims)) err('Group chat is turned OFF by Super Admin.', 403);
    $data = get_request_data();
    $key = trim((string)($data['key'] ?? ''));
    $body = trim((string)($data['body'] ?? ''));
    [$attUrl, $attType, $attName] = chat_attachment_payload($data);
    if ($key === '') err('Group key is required.', 422);
    if ($body === '' && $attUrl === '') err('Message cannot be empty.', 422);
    if (mb_strlen($body) > 4000) err('Message is too long (max 4000 characters).', 422);
    $g = chat_group_for_user($key, $claims);
    if (!$g) err('Group not found or you are not a member.', 404);
    $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
    $row = DB::insert('chat_group_messages', [
        '_id' => DB::makeId(), 'group_key' => $g['key'], 'group_id' => $g['group_id'] ?? '',
        'sender_id' => $me, 'body' => $body,
        'attachment_url' => $attUrl, 'attachment_type' => $attType, 'attachment_name' => $attName,
        'created_at' => $now, 'deleted' => 0,
    ]);
    $preview = $body !== '' ? $body : chat_attachment_label($attType, $attName);
    $members = $g['members'] ?? [];
    chat_notify_users($members, $me, 'New message in ' . ($g['name'] ?? 'group chat'), ($claims['name'] ?? 'Member') . ': ' . $preview, 'my-account?openChat=1');
    ok(['id' => $row['_id'], 'created_at' => $now], 'Message sent.');
}

// ── UPLOAD ATTACHMENT (photo / voice / file) ─────────────────
if ($path === '/upload' && $method === 'POST') {
    $claims = require_auth();
    if (!chat_enabled() && !chat_is_control($claims)) err('Chat is turned OFF by Super Admin.', 403);
    $file = $_FILES['file'] ?? null;
    if (!$file) err('No file uploaded.', 422);
    $low = strtolower((string)($file['name'] ?? ''));
    $ext = strtolower(pathinfo($low, PATHINFO_EXTENSION));
    $imgExt = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    $audExt = ['webm', 'ogg', 'mp3', 'wav', 'm4a', 'aac', 'opus', 'mp4'];
    $mime = strtolower((string)($file['type'] ?? ''));
    // Authenticate content type for images/audio so a renamed executable cannot pass.
    if (in_array($ext, $imgExt, true) || in_array($ext, $audExt, true)) {
        $tmp = (string)($file['tmp_name'] ?? '');
        $fi = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : null;
        $realMime = $fi && $tmp ? (string)finfo_file($fi, $tmp) : $mime;
        if ($fi) finfo_close($fi);
        if (in_array($ext, $imgExt, true) && strpos($realMime, 'image/') !== 0) err('Invalid image file.', 422);
        if (in_array($ext, $audExt, true) && strpos($realMime, 'audio/') !== 0 && strpos($realMime, 'video/webm') !== 0 && strpos($realMime, 'application/octet-stream') !== 0) err('Invalid audio file.', 422);
    }
    $fname = save_upload($file, 'chat');
    if (!$fname) err('Upload failed. Allowed: images, audio, PDF, Office docs and short videos (max ' . round(MAX_UPLOAD_SIZE / 1048576) . ' MB).', 422);
    $type = in_array($ext, $imgExt, true) ? 'image' : (in_array($ext, $audExt, true) ? 'audio' : 'file');
    ok(['url' => '/uploads/chat/' . $fname, 'type' => $type, 'name' => (string)($file['name'] ?? 'Attachment'), 'size' => (int)($file['size'] ?? 0)], 'Uploaded.');
}

// ── GROUP MESSAGE DELETE (own, or any for SA/Founder) ────────
if (preg_match('#^/group-messages/([^/]+)/delete$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $me = (string)$claims['sub'];
    $msg = DB::findById('chat_group_messages', $m[1]);
    if (!$msg) err('Message not found.', 404);
    if ($msg['sender_id'] !== $me && !chat_is_control($claims)) err('Access denied.', 403);
    DB::updateOne('chat_group_messages', $msg['_id'], ['deleted' => 1, 'body' => '', 'attachment_url' => '', 'attachment_type' => '', 'attachment_name' => '']);
    audit_log('chat.group_message_delete', 'chat_group_messages', $msg['_id'], 'Group message removed', $claims);
    ok(null, 'Message deleted.');
}

// ── DIRECT MESSAGE DELETE (own, or any for SA/Founder) ───────
if (preg_match('#^/messages/([^/]+)/delete$#', $path, $m) && $method === 'POST') {
    $claims = require_auth();
    $me = (string)$claims['sub'];
    $msg = DB::findById('chat_messages', $m[1]);
    if (!$msg) err('Message not found.', 404);
    if ($msg['sender_id'] !== $me && !chat_is_control($claims)) err('Access denied.', 403);
    DB::updateOne('chat_messages', $msg['_id'], ['deleted' => 1, 'body' => '', 'attachment_url' => '', 'attachment_type' => '', 'attachment_name' => '']);
    audit_log('chat.message_delete', 'chat_messages', $msg['_id'], 'Message removed', $claims);
    ok(null, 'Message deleted.');
}

// ── SUPER ADMIN / FOUNDER: ALL DIRECT THREADS (moderation) ───
if ($path === '/admin/threads' && $method === 'GET') {
    $claims = require_auth();
    if (!chat_is_control($claims)) err('Only Super Admin / Founder can view all chats.', 403);
    $rows = DB::query("SELECT * FROM chat_threads ORDER BY COALESCE(last_message_at, created_at) DESC LIMIT 200");
    $out = array_map(function ($t) {
        return [
            'id' => $t['_id'],
            'user_a' => chat_user_card($t['user_a']),
            'user_b' => chat_user_card($t['user_b']),
            'last_message' => $t['last_message'] ?? '',
            'last_message_at' => $t['last_message_at'] ?? $t['created_at'] ?? '',
            'message_count' => intval((DB::queryFirst("SELECT COUNT(*) AS c FROM chat_messages WHERE thread_id = ? AND deleted = 0", [$t['_id']])['c'] ?? 0)),
        ];
    }, $rows);
    ok($out);
}

if (preg_match('#^/admin/threads/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_auth();
    if (!chat_is_control($claims)) err('Only Super Admin / Founder can delete chats.', 403);
    $thread = DB::findById('chat_threads', $m[1]);
    if (!$thread) err('Chat not found.', 404);
    DB::execute("DELETE FROM chat_messages WHERE thread_id = ?", [$thread['_id']]);
    DB::deleteOne('chat_threads', $thread['_id']);
    audit_log('chat.thread_delete', 'chat_threads', $thread['_id'], 'Thread removed by SA', $claims);
    ok(null, 'Chat deleted.');
}

// ── SUPER ADMIN / FOUNDER: ALL GROUPS (moderation) ───────────
if ($path === '/admin/groups' && $method === 'GET') {
    $claims = require_auth();
    if (!chat_is_control($claims)) err('Only Super Admin / Founder can view all groups.', 403);
    $out = [];
    foreach (chat_auto_groups() as $g) {
        $last = DB::queryFirst("SELECT body, created_at FROM chat_group_messages WHERE group_key = ? AND deleted = 0 ORDER BY created_at DESC LIMIT 1", [$g['key']]);
        $cnt = intval(DB::queryFirst("SELECT COUNT(*) c FROM chat_group_messages WHERE group_key = ? AND deleted = 0", [$g['key']])['c'] ?? 0);
        $out[] = ['key' => $g['key'], 'name' => $g['name'], 'kind' => 'auto', 'type' => $g['type'], 'group_id' => '', 'member_count' => count($g['members']), 'message_count' => $cnt, 'last_message' => $last['body'] ?? '', 'last_message_at' => $last['created_at'] ?? ''];
    }
    foreach (chat_team_groups() as $g) {
        $last = DB::queryFirst("SELECT body, created_at FROM chat_group_messages WHERE group_key = ? AND deleted = 0 ORDER BY created_at DESC LIMIT 1", [$g['key']]);
        $cnt = intval(DB::queryFirst("SELECT COUNT(*) c FROM chat_group_messages WHERE group_key = ? AND deleted = 0", [$g['key']])['c'] ?? 0);
        $out[] = ['key' => $g['key'], 'name' => $g['name'], 'kind' => 'auto', 'type' => 'team', 'group_id' => '', 'member_count' => count($g['members']), 'message_count' => $cnt, 'last_message' => $last['body'] ?? '', 'last_message_at' => $last['created_at'] ?? ''];
    }
    foreach (DB::query("SELECT * FROM chat_groups WHERE COALESCE(deleted,0)=0 ORDER BY created_at DESC LIMIT 300") as $g) {
        $key = !empty($g['group_key']) ? $g['group_key'] : ('grp:' . $g['_id']);
        $last = DB::queryFirst("SELECT body, created_at FROM chat_group_messages WHERE group_key = ? AND deleted = 0 ORDER BY created_at DESC LIMIT 1", [$key]);
        $cnt = intval(DB::queryFirst("SELECT COUNT(*) c FROM chat_group_messages WHERE group_key = ? AND deleted = 0", [$key])['c'] ?? 0);
        $mc = intval(DB::queryFirst("SELECT COUNT(*) c FROM chat_group_members WHERE group_id = ?", [$g['_id']])['c'] ?? 0);
        $out[] = ['key' => $key, 'name' => $g['name'], 'kind' => 'custom', 'type' => 'custom', 'group_id' => $g['_id'], 'member_count' => $mc, 'message_count' => $cnt, 'last_message' => $last['body'] ?? '', 'last_message_at' => $last['created_at'] ?? '', 'created_by_name' => $g['created_by_name'] ?? ''];
    }
    usort($out, fn($a, $b) => strcmp((string)($b['last_message_at'] ?? ''), (string)($a['last_message_at'] ?? '')));
    ok($out);
}

if ($path === '/admin/groups/clear' && $method === 'POST') {
    $claims = require_auth();
    if (!chat_is_control($claims)) err('Only Super Admin / Founder can clear group messages.', 403);
    $data = get_request_data();
    $key = trim((string)($data['key'] ?? ''));
    if ($key === '') err('Group key is required.', 422);
    DB::execute("DELETE FROM chat_group_messages WHERE group_key = ?", [$key]);
    audit_log('chat.group_clear', 'chat_group_messages', $key, 'Group messages cleared by SA', $claims);
    ok(null, 'Group messages cleared.');
}

err('Endpoint not found', 404);
