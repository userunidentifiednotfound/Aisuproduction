<?php
// =============================================================
//  routes/account.php — participant dashboard data
//  API prefix: /api/account
//
//  Points are encouragement, not a ranking: every entry in the
//  ledger is idempotent per (user, reason, ref) so replaying an
//  action never inflates a total.
//
//  Badge tiers: Bronze 100 · Silver 300 · Gold 700 · Platinum 1500
// =============================================================

$path   = $GLOBALS['SUB_PATH'] ?? '/';
$method = $GLOBALS['METHOD'] ?? 'GET';

const BADGE_TIERS = [
    ['key' => 'bronze',   'label' => 'Bronze',   'min' => 100],
    ['key' => 'silver',   'label' => 'Silver',   'min' => 300],
    ['key' => 'gold',     'label' => 'Gold',     'min' => 700],
    ['key' => 'platinum', 'label' => 'Platinum', 'min' => 1500],
];

function badge_for(int $points): array
{
    $earned = ['key' => 'none', 'label' => 'No badge yet', 'min' => 0];
    $next   = null;
    foreach (BADGE_TIERS as $tier) {
        if ($points >= $tier['min']) $earned = $tier;
        elseif ($next === null)      $next = $tier;
    }
    return ['badge' => $earned, 'next' => $next];
}

// ── PROFILE (all logged-in users) ────────────────────────────
function ensure_user_profiles_table(): void {
    DB::execute("CREATE TABLE IF NOT EXISTS user_profiles (\n        user_id VARCHAR(64) PRIMARY KEY,\n        address TEXT NULL,\n        city VARCHAR(128) NULL,\n        pin VARCHAR(16) NULL,\n        gender VARCHAR(16) NULL,\n        dob DATE NULL,\n        bio TEXT NULL,\n        photo VARCHAR(255) NULL,\n        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP\n    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function account_first_nonempty(...$vals): string {
    foreach ($vals as $v) {
        if ($v !== null && trim((string)$v) !== '') return trim((string)$v);
    }
    return '';
}

function account_linked_records(string $sub, array $user): array {
    $email = strtolower((string)($user['email'] ?? ''));
    $memberId = strtoupper((string)($user['member_id'] ?? ''));
    $studentId = strtoupper((string)($user['student_id'] ?? ''));
    $pm = DB::queryFirst("SELECT * FROM primary_members WHERE user_id = ? OR (member_id <> '' AND member_id = ?) OR (email <> '' AND LOWER(email) = ?) ORDER BY (user_id = ?) DESC LIMIT 1", [$sub, $memberId, $email, $sub]);
    $sm = null;
    if (!$pm) {
        $sm = DB::queryFirst("SELECT * FROM student_members WHERE user_id = ? OR (student_id <> '' AND student_id = ?) OR (email <> '' AND LOWER(email) = ?) ORDER BY (user_id = ?) DESC LIMIT 1", [$sub, $studentId, $email, $sub]);
    }
    return [$pm ?: null, $sm ?: null];
}

function account_profile_payload(string $sub): array {
    ensure_user_profiles_table();
    $user = DB::findById('users', $sub);
    if (!$user) err('User not found', 404);
    unset($user['password'], $user['password_hash']);
    [$pm, $sm] = account_linked_records($sub, $user);
    $prof = DB::queryFirst("SELECT * FROM user_profiles WHERE user_id = ?", [$sub]) ?: [];
    $linked = $pm ?: ($sm ?: []);
    $photo = account_first_nonempty($prof['photo'] ?? '', $linked['photo'] ?? '', $user['photo'] ?? '');
    return [
        'user_id'      => $sub,
        'name'         => account_first_nonempty($user['name'] ?? '', $linked['fullname'] ?? ''),
        'email'        => (string)($user['email'] ?? ''),
        'role'         => (string)($user['role'] ?? 'user'),
        'designation'  => account_first_nonempty($user['designation'] ?? '', $linked['designation'] ?? ''),
        'member_id'    => account_first_nonempty($user['member_id'] ?? '', $pm['member_id'] ?? ''),
        'student_id'   => account_first_nonempty($user['student_id'] ?? '', $sm['student_id'] ?? ''),
        'mobile'       => account_first_nonempty($user['mobile'] ?? '', $linked['mobile'] ?? ''),
        'state'        => account_first_nonempty($user['state'] ?? '', $linked['state'] ?? ''),
        'district'     => account_first_nonempty($user['district'] ?? '', $linked['district'] ?? ''),
        'mandal'       => account_first_nonempty($user['mandal'] ?? '', $linked['mandal'] ?? ''),
        'village'      => account_first_nonempty($user['village'] ?? '', $linked['village'] ?? ''),
        'institution'  => account_first_nonempty($user['institution'] ?? '', $linked['institution'] ?? ''),
        'address'      => account_first_nonempty($prof['address'] ?? '', $linked['address'] ?? ''),
        'city'         => account_first_nonempty($prof['city'] ?? '', $linked['city'] ?? ''),
        'pin'          => account_first_nonempty($prof['pin'] ?? '', $linked['pin'] ?? ''),
        'gender'       => account_first_nonempty($prof['gender'] ?? '', $linked['gender'] ?? ''),
        'dob'          => account_first_nonempty($prof['dob'] ?? '', $linked['dob'] ?? ''),
        'bio'          => (string)($prof['bio'] ?? ''),
        'photo'        => $photo,
        'photo_url'    => $photo !== '' ? ('/backend-php/uploads/photo/' . rawurlencode($photo)) : '',
        'has_primary'  => (bool)$pm,
        'has_student'  => (bool)$sm,
        'email_readonly' => true,
    ];
}

if ($path === '/profile' && $method === 'GET') {
    $claims = require_auth();
    ok(account_profile_payload((string)$claims['sub']));
}

if ($path === '/profile' && $method === 'POST') {
    $claims = require_auth();
    $sub = (string)$claims['sub'];
    ensure_user_profiles_table();
    $user = DB::findById('users', $sub);
    if (!$user) err('User not found', 404);
    $data = get_request_data();
    $str = fn(string $k, int $max = 255): string => mb_substr(trim((string)($data[$k] ?? '')), 0, $max);
    $name = $str('name', 255);
    if ($name === '') err('Full name is required.', 422);
    $mobileRaw = preg_replace('/\D/', '', (string)($data['mobile'] ?? ''));
    if ($mobileRaw !== '' && strlen($mobileRaw) !== 10) err('Mobile number must be 10 digits.', 422);
    $pin = trim((string)($data['pin'] ?? ''));
    if ($pin !== '' && !preg_match('/^\d{4,8}$/', $pin)) err('PIN code must be 4 to 8 digits.', 422);
    $gender = $str('gender', 16);
    if ($gender !== '' && !in_array($gender, ['Male', 'Female', 'Other', 'Prefer not to say'], true)) $gender = $str('gender', 16);
    $dobRaw = trim((string)($data['dob'] ?? ''));
    $dob = null;
    if ($dobRaw !== '') {
        $ts = strtotime($dobRaw);
        if ($ts === false) err('Date of birth is not valid.', 422);
        $dob = date('Y-m-d', $ts);
    }
    $address = $str('address', 1000);
    $city = $str('city', 128);
    $bio = $str('bio', 1000);
    $state = $str('state', 64);
    $district = $str('district', 64);
    $mandal = $str('mandal', 128);
    $village = $str('village', 128);
    $institution = $str('institution', 255);

    $userUpd = [
        'name' => $name,
        'mobile' => $mobileRaw,
        'state' => $state,
        'district' => $district,
        'mandal' => $mandal,
        'village' => $village,
        'institution' => $institution,
    ];
    DB::updateOne('users', $sub, $userUpd);

    $profExists = DB::queryFirst("SELECT user_id FROM user_profiles WHERE user_id = ?", [$sub]);
    if ($profExists) {
        DB::execute("UPDATE user_profiles SET address = ?, city = ?, pin = ?, gender = ?, dob = ?, bio = ? WHERE user_id = ?", [$address, $city, $pin, $gender, $dob, $bio, $sub]);
    } else {
        DB::execute("INSERT INTO user_profiles (user_id, address, city, pin, gender, dob, bio) VALUES (?, ?, ?, ?, ?, ?, ?)", [$sub, $address, $city, $pin, $gender, $dob, $bio]);
    }

    // Keep linked member / student record in sync with self-service edits.
    [$pm, $sm] = account_linked_records($sub, $user);
    if ($pm) {
        $pmUpd = [
            'fullname' => $name,
            'state' => $state,
            'district' => $district,
            'mandal' => $mandal,
            'village' => $village,
            'institution' => $institution,
            'address' => $address,
            'city' => $city,
            'pin' => $pin,
            'gender' => $gender,
            'dob' => $dob,
        ];
        if ($mobileRaw !== '') $pmUpd['mobile'] = $mobileRaw;
        DB::updateOne('primary_members', $pm['_id'], $pmUpd);
        DB::execute("UPDATE primary_members SET user_id = ? WHERE _id = ? AND (user_id IS NULL OR user_id = '')", [$sub, $pm['_id']]);
    } elseif ($sm) {
        $smUpd = [
            'fullname' => $name,
            'state' => $state,
            'district' => $district,
            'mandal' => $mandal,
            'village' => $village,
            'institution' => $institution,
            'address' => $address,
            'city' => $city,
            'pin' => $pin,
            'gender' => $gender,
            'dob' => $dob,
        ];
        if ($mobileRaw !== '') $smUpd['mobile'] = $mobileRaw;
        DB::updateOne('student_members', $sm['_id'], $smUpd);
        DB::execute("UPDATE student_members SET user_id = ? WHERE _id = ? AND (user_id IS NULL OR user_id = '')", [$sub, $sm['_id']]);
    }
    audit_log('profile_updated', 'users', $sub, 'Self-service profile update', $claims);
    ok(account_profile_payload($sub), 'Profile updated successfully.');
}

if ($path === '/profile/photo' && $method === 'POST') {
    $claims = require_auth();
    $sub = (string)$claims['sub'];
    ensure_user_profiles_table();
    $user = DB::findById('users', $sub);
    if (!$user) err('User not found', 404);
    $file = $_FILES['photo'] ?? $_FILES['image'] ?? null;
    if (!$file) err('No photograph uploaded.', 422);
    if (($file['size'] ?? 0) > 5 * 1024 * 1024) err('Photo must be under 5 MB.', 422);
    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) err('Use a JPG, PNG, WEBP, or GIF image.', 422);
    if (class_exists('finfo')) {
        $fi = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$fi->file($file['tmp_name'] ?? '');
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) err('The uploaded file is not a valid image.', 422);
    }
    $fname = save_upload($file, 'photo');
    if (!$fname) err('Could not save the photo. Try a smaller image.', 422);
    $exists = DB::queryFirst("SELECT user_id FROM user_profiles WHERE user_id = ?", [$sub]);
    if ($exists) DB::execute("UPDATE user_profiles SET photo = ? WHERE user_id = ?", [$fname, $sub]);
    else DB::execute("INSERT INTO user_profiles (user_id, photo) VALUES (?, ?)", [$sub, $fname]);
    [$pm, $sm] = account_linked_records($sub, $user);
    if ($pm) DB::updateOne('primary_members', $pm['_id'], ['photo' => $fname]);
    elseif ($sm) DB::updateOne('student_members', $sm['_id'], ['photo' => $fname]);
    audit_log('profile_photo_updated', 'users', $sub, $fname, $claims);
    ok(['photo' => $fname, 'photo_url' => '/backend-php/uploads/photo/' . rawurlencode($fname)], 'Profile photo updated.');
}

// ── NOTIFICATIONS ────────────────────────────────────────────
if ($path === '/notifications' && $method === 'GET') {
    $claims = require_auth();
    $rows = DB::findMany('notifications', null, null, ['user_id' => $claims['sub']]);
    $unread = count(array_filter($rows, fn($n) => empty($n['read_at'])));
    usort($rows, fn($a, $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
    $rows = array_slice($rows, 0, 50);
    ok([
        'items'  => array_map(fn($n) => [
            'id'         => $n['_id'],
            'type'       => $n['type'] ?? 'general',
            'title'      => $n['title'] ?? '',
            'body'       => $n['body'] ?? '',
            'link'       => $n['link'] ?? '',
            'read'       => !empty($n['read_at']),
            'created_at' => $n['created_at'] ?? '',
        ], $rows),
        'unread' => $unread,
    ], count($rows) . ' notification(s)');
}

if ($path === '/notifications/read' && $method === 'POST') {
    $claims = require_auth();
    $data   = get_request_data();
    $ids    = $data['ids'] ?? null;
    $mine   = DB::findMany('notifications', null, null, ['user_id' => $claims['sub']]);
    $n = 0;
    foreach ($mine as $row) {
        if (is_array($ids) && !in_array($row['_id'], $ids, true)) continue;
        if (!empty($row['read_at'])) continue;
        DB::updateOne('notifications', $row['_id'], ['read_at' => gmdate('Y-m-d\TH:i:s\Z')]);
        $n++;
    }
    ok(['marked' => $n], $n . ' notification(s) marked read');
}

// ── POINTS AND BADGE ─────────────────────────────────────────
if ($path === '/points' && $method === 'GET') {
    $claims = require_auth();
    $rows = DB::findMany('points_ledger', null, null, ['user_id' => $claims['sub']]);
    usort($rows, fn($a, $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

    $total = 0;
    foreach ($rows as $r) $total += (int) ($r['points'] ?? 0);
    $tier = badge_for($total);

    // ── Points & Badges Leaderboard (top users by total points) ──
    $leaderboard = [];
    $myRank = null;
    try {
        $agg = DB::query("SELECT user_id, SUM(points) AS pts FROM points_ledger GROUP BY user_id ORDER BY pts DESC LIMIT 100");
        $uids = array_values(array_unique(array_filter(array_map(fn($a) => (string)($a['user_id'] ?? ''), $agg))));
        $usersMap = [];
        if ($uids) {
            $in = implode(',', array_fill(0, count($uids), '?'));
            foreach (DB::query("SELECT _id, name, username, role, designation FROM users WHERE _id IN ($in)", $uids) as $u) {
                $usersMap[(string)$u['_id']] = $u;
            }
        }
        $rank = 0;
        foreach ($agg as $a) {
            $uid = (string)($a['user_id'] ?? '');
            $pts = (int)($a['pts'] ?? 0);
            if ($uid === '' || $pts <= 0) continue;
            $rank++;
            $u = $usersMap[$uid] ?? null;
            if (!$u) continue;
            $bt = badge_for($pts);
            $row = [
                'rank' => $rank,
                'user_id' => $uid,
                'name' => (string)($u['name'] ?? 'Member'),
                'role' => (string)($u['role'] ?? ''),
                'designation' => (string)($u['designation'] ?? ''),
                'points' => $pts,
                'badge' => $bt['badge'],
                'is_me' => $uid === (string)$claims['sub'],
            ];
            if ($row['is_me']) $myRank = $rank;
            if (count($leaderboard) < 20) $leaderboard[] = $row;
        }
    } catch (Throwable $e) {}

    ok([
        'points' => $total,
        'badge'  => $tier['badge'],
        'next'   => $tier['next'],
        'to_next' => $tier['next'] ? max(0, $tier['next']['min'] - $total) : 0,
        'leaderboard' => $leaderboard,
        'my_rank' => $myRank,
        'ledger' => array_map(fn($r) => [
            'reason'     => $r['reason'] ?? '',
            'points'     => (int) ($r['points'] ?? 0),
            'created_at' => $r['created_at'] ?? '',
        ], array_slice($rows, 0, 50)),
    ], $total . ' points');
}

// ── MEMBERSHIP SUMMARY FOR MY ACCOUNT ────────────────────────
if ($path === '/membership' && $method === 'GET') {
    $claims = require_auth();
    $me = DB::findOne('users', '_id', $claims['sub']);
    $email = strtolower((string) ($me['email'] ?? $claims['email'] ?? ''));
    $pm = DB::queryFirst("SELECT * FROM primary_members WHERE LOWER(email) = ? LIMIT 1", [$email]);
    if ($pm) {
        $expiryTs = !empty($pm['expiry_date']) ? strtotime((string)$pm['expiry_date']) : false;
        $todayTs = strtotime('today');
        if ($expiryTs !== false && $todayTs !== false) {
            $pm['days_to_expiry'] = (int) floor(($expiryTs - $todayTs) / 86400);
        }
        ok(['kind' => 'primary', 'member' => $pm]);
    }
    $sm = DB::queryFirst("SELECT * FROM student_members WHERE LOWER(email) = ? LIMIT 1", [$email]);
    if ($sm) {
        $expiryTs = !empty($sm['expiry_date']) ? strtotime((string)$sm['expiry_date']) : false;
        $todayTs = strtotime('today');
        if ($expiryTs !== false && $todayTs !== false) {
            $sm['days_to_expiry'] = (int) floor(($expiryTs - $todayTs) / 86400);
        }
        ok(['kind' => 'student', 'student' => $sm]);
    }
    ok(['kind' => 'none']);
}

// ── NOTIFICATION PREFERENCES ─────────────────────────────────
function get_notif_channel_flags(): array {
    $wa = false;
    $sms = false;
    foreach (DB::findAll('org_settings') as $s) {
        if (($s['setting_key'] ?? '') === 'whatsapp_enabled') $wa = intval($s['setting_value'] ?? 0) === 1;
        if (($s['setting_key'] ?? '') === 'sms_enabled') $sms = intval($s['setting_value'] ?? 0) === 1;
    }
    return ['whatsapp_enabled' => $wa, 'sms_enabled' => $sms];
}

if ($path === '/notification-preference' && $method === 'GET') {
    $claims = require_auth();
    ensure_user_notification_pref_column();
    $me = DB::findOne('users', '_id', $claims['sub']);
    $flags = get_notif_channel_flags();
    ok([
        'notification_preference' => $me['notification_preference'] ?? 'email',
        'mobile' => $me['mobile'] ?? '',
        'email'  => $me['email'] ?? '',
        'whatsapp_enabled' => $flags['whatsapp_enabled'],
        'sms_enabled'      => $flags['sms_enabled'],
    ]);
}
if ($path === '/notification-preference' && $method === 'POST') {
    $claims = require_auth();
    ensure_user_notification_pref_column();
    $data = get_request_data();
    $pref = trim((string)($data['notification_preference'] ?? 'email'));
    $allowed = ['email', 'whatsapp', 'sms', 'whatsapp_sms', 'all'];
    if (!in_array($pref, $allowed, true)) err('Invalid notification preference');
    $flags = get_notif_channel_flags();
    if (in_array($pref, ['whatsapp', 'whatsapp_sms', 'all'], true) && !$flags['whatsapp_enabled']) {
        err('WhatsApp notifications are not enabled by Super Admin yet.', 403);
    }
    if (in_array($pref, ['sms', 'whatsapp_sms', 'all'], true) && !$flags['sms_enabled']) {
        err('SMS notifications are not enabled by Super Admin yet.', 403);
    }
    $upd = ['notification_preference' => $pref];
    if (!empty($data['mobile'])) {
        $mob = preg_replace('/\D/', '', (string)$data['mobile']);
        if (strlen($mob) === 10) $upd['mobile'] = $mob;
    }
    DB::updateOne('users', $claims['sub'], $upd);
    ok($upd, 'Notification preference updated.');
}

err('Endpoint not found', 404);
