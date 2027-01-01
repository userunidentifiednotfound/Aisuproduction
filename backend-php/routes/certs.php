<?php
// =============================================================
//  routes/certs.php — Certificate Issuance & Verification (PHP)
//  Frontend: cert-verify
//  Admin panel: Generate / Issue tab
//  API prefix: /api/certs
// =============================================================

require_once __DIR__ . '/../email_service.php';

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

function normalize_cert_date($raw): string {
    $s = trim((string)$raw);
    if ($s === '') return gmdate('Y-m-d\TH:i:s\Z');
    if (is_numeric($s) && floatval($s) > 20000 && floatval($s) < 80000) {
        $unix = intval((floatval($s) - 25569) * 86400);
        return gmdate('Y-m-d\TH:i:s\Z', $unix);
    }
    if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $s, $dm)) {
        return sprintf('%04d-%02d-%02dT00:00:00Z', intval($dm[3]), intval($dm[2]), intval($dm[1]));
    }
    $ts = strtotime($s);
    return $ts ? gmdate('Y-m-d\TH:i:s\Z', $ts) : gmdate('Y-m-d\TH:i:s\Z');
}

function cert_rate_limit_check(string $bucket = 'verify', int $limit = 30, int $windowSec = 300): void {
    $ip = preg_replace('/[^0-9a-fA-F:._-]/', '_', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $f = sys_get_temp_dir() . "/aisu_rl_{$bucket}_{$ip}.json";
    $now = time();
    $hits = [];
    if (is_file($f)) {
        $raw = @json_decode((string)@file_get_contents($f), true);
        if (is_array($raw)) $hits = array_values(array_filter($raw, fn($t) => is_int($t) && ($now - $t) < $windowSec));
    }
    if (count($hits) >= $limit) {
        record_security_event('rate_limit_exceeded', "GET /api/certs ($bucket)", 'medium', ['ip' => $ip], 'Blocked (429)');
        err('Too many verification attempts. Please try again in a few minutes.', 429);
    }
    $hits[] = $now;
    @file_put_contents($f, json_encode($hits));
}

function mask_mobile_public(string $m): string {
    $d = preg_replace('/\D/', '', $m);
    if (strlen($d) < 4) return '';
    return str_repeat('*', max(0, strlen($d) - 4)) . substr($d, -4);
}

function mask_email_public(string $e): string {
    $e = trim($e);
    if ($e === '' || strpos($e, '@') === false) return '';
    [$local, $domain] = explode('@', $e, 2);
    $ml = strlen($local) <= 1 ? '*' : (substr($local, 0, 1) . str_repeat('*', min(5, max(1, strlen($local) - 1))));
    $dParts = explode('.', $domain);
    $d0 = $dParts[0] ?? '';
    $dParts[0] = strlen($d0) <= 1 ? '*' : (substr($d0, 0, 1) . str_repeat('*', min(4, max(1, strlen($d0) - 1))));
    return $ml . '@' . implode('.', $dParts);
}

function cert_norm_text($s): string {
    $s = strtolower(trim((string)$s));
    $s = preg_replace('/[\s_]+/', ' ', $s);
    return trim((string)$s);
}

/** Resolve the event/competition context from ids, with title fallbacks. */
function cert_resolve_context(array $data): array {
    $eventId = trim((string)($data['event_id'] ?? ''));
    $compId  = trim((string)($data['comp_id'] ?? ''));
    $eventRow = null;
    $compRow  = null;
    if ($compId !== '') $compRow = DB::findOne('competitions', 'comp_id', $compId);
    if ($compRow && $eventId === '') $eventId = trim((string)($compRow['event_id'] ?? ''));
    if ($eventId !== '') $eventRow = DB::findOne('events', 'event_id', $eventId);
    return [
        'event_id'         => $eventId,
        'comp_id'          => $compId,
        'event_name'       => trim((string)($eventRow['title'] ?? $data['event_name'] ?? '')),
        'competition_name' => trim((string)($compRow['title'] ?? $data['competition_name'] ?? '')),
    ];
}

/** Keep uploaded data-URI images/signatures on disk so the record stays small and reusable. */
function cert_persist_image_value($source, string $prefix = 'cert'): string {
    $source = trim((string)$source);
    if ($source !== '' && preg_match('#^data:image/[a-z0-9.+-]+;base64,#i', $source)) {
        $data = cert_load_image_bytes($source);
        if ($data) {
            $dir = UPLOAD_DIR . '/photo';
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            $fname = $prefix . '_' . bin2hex(random_bytes(8)) . '.' . $data['ext'];
            if (@file_put_contents($dir . '/' . $fname, $data['bytes']) !== false) {
                return 'uploads/photo/' . $fname;
            }
        }
    }
    return $source;
}

/** Merge submitted fields with registration/user data and normalize image fields. */
function cert_resolve_participant(array $data): array {
    $extra = is_array($data['extra'] ?? null) ? $data['extra'] : [];
    $p = array_merge($extra, $data);
    $regId = trim((string)($p['registration_id'] ?? $extra['registration_id'] ?? ''));
    if ($regId === '' && !empty($p['participant_id']) && preg_match('/^RD\d+/i', (string)$p['participant_id'])) {
        $regId = (string)$p['participant_id'];
    }
    $reg = $regId !== '' ? DB::findOne('event_registrations', 'registration_id', $regId) : null;
    $userId = trim((string)($p['user_id'] ?? $extra['user_id'] ?? $reg['user_id'] ?? ''));
    $user = null;
    if ($userId !== '') $user = DB::findById('users', $userId);
    if (!$user) {
        $em = strtolower(trim((string)($p['participant_email'] ?? $p['email'] ?? $reg['participant_email'] ?? '')));
        if ($em !== '') $user = DB::findOne('users', 'email', $em);
    }
    if (!$user && !empty($p['participant_id'])) {
        foreach (['member_id', 'student_id', 'username'] as $f) {
            $u = DB::findOne('users', $f, $p['participant_id']);
            if ($u) { $user = $u; break; }
        }
    }
    $setIfEmpty = function ($key, $val) use (&$p) {
        if (!isset($p[$key]) || trim((string)$p[$key]) === '') $p[$key] = $val;
    };
    $setIfEmpty('participant_name', $reg['participant_name'] ?? $user['name'] ?? '');
    $setIfEmpty('participant_email', $reg['participant_email'] ?? $user['email'] ?? '');
    $setIfEmpty('participant_mobile', $reg['participant_mobile'] ?? $user['mobile'] ?? '');
    if ($regId === '' && !empty($reg['registration_id'])) $regId = (string)$reg['registration_id'];
    $setIfEmpty('registration_id', $regId);
    if ($regId !== '') $setIfEmpty('participant_id', $regId);
    $setIfEmpty('user_id', $userId);
    $setIfEmpty('state', $reg['state'] ?? $user['state'] ?? '');
    $setIfEmpty('district', $user['district'] ?? '');
    $setIfEmpty('institution', $reg['institution_name'] ?? $user['institution'] ?? '');
    $setIfEmpty('institution_name', $reg['institution_name'] ?? $user['institution'] ?? '');
    $setIfEmpty('dob', $reg['dob'] ?? '');
    $setIfEmpty('username', $user['username'] ?? '');
    $setIfEmpty('member_id', $user['member_id'] ?? '');
    $setIfEmpty('student_id', $user['student_id'] ?? '');
    $setIfEmpty('name', $p['participant_name'] ?? '');
    $setIfEmpty('email', $p['participant_email'] ?? '');
    $setIfEmpty('mobile', $p['participant_mobile'] ?? '');
    if (empty($p['image'])) {
        foreach (['Photo_URL', 'photo_url', 'photo', 'Photo', 'image', 'Image'] as $ik) {
            if (!empty($p[$ik])) { $p['image'] = $p[$ik]; break; }
        }
    }
    if (empty($p['signature'])) {
        foreach (['Sign_URL', 'sign_url', 'signature', 'Signature', 'sign'] as $sk) {
            if (!empty($p[$sk])) { $p['signature'] = $p[$sk]; break; }
        }
    }
    if (!empty($p['image'])) {
        $stored = cert_persist_image_value((string)$p['image'], 'photo');
        $p['image'] = $stored;
        foreach (['Photo_URL', 'photo_url', 'photo', 'Photo', 'Image'] as $ik) {
            if (!empty($p[$ik]) && preg_match('#^data:#i', (string)$p[$ik])) $p[$ik] = $stored;
        }
    }
    if (!empty($p['signature'])) {
        $stored = cert_persist_image_value((string)$p['signature'], 'sign');
        $p['signature'] = $stored;
        foreach (['Sign_URL', 'sign_url', 'Signature', 'sign'] as $sk) {
            if (!empty($p[$sk]) && preg_match('#^data:#i', (string)$p[$sk])) $p[$sk] = $stored;
        }
    }
    return $p;
}

/** Find an existing certificate for the same participant + event + competition + type. */
function cert_find_existing_cert(array $p, array $ctx, string $certType, ?string $ignoreId = null): ?array {
    $all = DB::findAll('certificates');
    $cTypeN = cert_norm_text($certType);
    $pReg   = trim((string)($p['registration_id'] ?? $p['participant_id'] ?? ''));
    $pPid   = trim((string)($p['participant_id'] ?? ''));
    $pEmail = strtolower(trim((string)($p['participant_email'] ?? $p['email'] ?? '')));
    $pName  = cert_norm_text($p['participant_name'] ?? $p['name'] ?? '');
    $pMob   = preg_replace('/\D/', '', (string)($p['participant_mobile'] ?? $p['mobile'] ?? ''));
    $ctxEvId = trim((string)($ctx['event_id'] ?? ''));
    $ctxCpId = trim((string)($ctx['comp_id'] ?? ''));
    $ctxEvName = cert_norm_text($ctx['event_name'] ?? '');
    $ctxCpName = cert_norm_text($ctx['competition_name'] ?? '');
    foreach ($all as $c) {
        if ($ignoreId && ($c['_id'] ?? '') === $ignoreId) continue;
        $st = strtolower((string)($c['status'] ?? 'valid'));
        if (in_array($st, ['rejected', 'revoked'], true)) continue;
        $cEvId = trim((string)($c['event_id'] ?? ''));
        $cCpId = trim((string)($c['comp_id'] ?? ''));
        $cEvName = cert_norm_text($c['event_name'] ?? '');
        $cCpName = cert_norm_text($c['competition_name'] ?? '');
        $ctxOk = false;
        if ($ctxCpId !== '' && $cCpId !== '' && $cCpId === $ctxCpId) {
            if ($ctxEvId === '' || $cEvId === '' || $cEvId === $ctxEvId) $ctxOk = true;
        }
        if (!$ctxOk && $ctxCpName !== '' && $cCpName === $ctxCpName) {
            if ($ctxEvName === '' || $cEvName === '' || $cEvName === $ctxEvName) $ctxOk = true;
        }
        if (!$ctxOk) continue;
        $cReg = trim((string)($c['registration_id'] ?? ''));
        $cPid = trim((string)($c['participant_id'] ?? ''));
        $partOk = false;
        if ($pReg !== '' && ($cReg === $pReg || $cPid === $pReg)) $partOk = true;
        if (!$partOk && $pPid !== '' && ($cReg === $pPid || $cPid === $pPid)) $partOk = true;
        $cEmail = strtolower(trim((string)($c['participant_email'] ?? '')));
        if (!$partOk && $pEmail !== '' && $cEmail === $pEmail) $partOk = true;
        if (!$partOk && $pName !== '') {
            $cName = cert_norm_text($c['participant_name'] ?? $c['holder_name'] ?? '');
            $cMob = preg_replace('/\D/', '', (string)($c['participant_mobile'] ?? ''));
            if ($cName === $pName && ($pMob === '' || $cMob === '' || $cMob === $pMob)) $partOk = true;
        }
        if (!$partOk) continue;
        $cType = cert_norm_text($c['cert_type'] ?? 'Participation');
        if ($cTypeN !== '' && $cType !== '' && $cType !== $cTypeN) continue;
        return $c;
    }
    return null;
}

/** List certificates for one event/competition context. */
function cert_context_matches(array $c, array $ctx): bool {
    $ctxEvId = trim((string)($ctx['event_id'] ?? ''));
    $ctxCpId = trim((string)($ctx['comp_id'] ?? ''));
    $ctxEvName = cert_norm_text($ctx['event_name'] ?? '');
    $ctxCpName = cert_norm_text($ctx['competition_name'] ?? '');
    $cEvId = trim((string)($c['event_id'] ?? ''));
    $cCpId = trim((string)($c['comp_id'] ?? ''));
    $cEvName = cert_norm_text($c['event_name'] ?? '');
    $cCpName = cert_norm_text($c['competition_name'] ?? '');
    if ($ctxCpId !== '' && $cCpId !== '' && $cCpId === $ctxCpId) {
        return ($ctxEvId === '' || $cEvId === '' || $cEvId === $ctxEvId);
    }
    if ($ctxCpName !== '' && $cCpName === $ctxCpName) {
        return ($ctxEvName === '' || $cEvName === '' || $cEvName === $ctxEvName);
    }
    return false;
}

function build_cert_verify_payload(array $c, bool $includeDownload = false): array {
    $evName = trim((string)($c['event_name'] ?? ''));
    $cpName = trim((string)($c['competition_name'] ?? ''));
    $prog   = trim((string)($c['program'] ?? $c['event'] ?? $c['competition'] ?? ''));
    if ($prog === '' && ($evName !== '' || $cpName !== '')) {
        $prog = trim($evName . ($evName && $cpName ? ' — ' : '') . $cpName);
    }
    $payload = [
        'cert_number'      => $c['cert_number'] ?? $c['cert_id'] ?? '',
        'participant_name' => $c['participant_name'] ?? $c['holder_name'] ?? '',
        'event_name'       => $evName,
        'competition_name' => $cpName,
        'program'          => $prog,
        'cert_type'        => $c['cert_type'] ?? $c['type'] ?? 'Participation',
        'issued_at'        => $c['issued_at'] ?? $c['issued_on'] ?? '',
        'status'           => $c['status'] ?? 'valid',
        'issuer'           => 'All India Students Union (AISU)',
        'masked_mobile'    => mask_mobile_public((string)($c['participant_mobile'] ?? $c['mobile'] ?? '')),
        'masked_email'     => mask_email_public((string)($c['participant_email'] ?? $c['email'] ?? '')),
    ];
    if ($includeDownload) {
        $certLink = trim((string)($c['cert_link'] ?? $c['file_path'] ?? ''));
        $dlUrl = null;
        if ($certLink !== '' && preg_match('#^https?://#i', $certLink)) {
            $dlUrl = $certLink;
        } elseif (!empty($c['filename']) && !empty($c['_id'])) {
            $dlUrl = "/api/cert-templates/download/{$c['_id']}";
        } elseif (!empty($c['file']) && !empty($c['_id'])) {
            $dlUrl = "/api/cert-templates/download/{$c['_id']}";
        }
        $payload['cert_link']    = $certLink;
        $payload['download_url'] = $dlUrl;
    }
    return $payload;
}

// ── PUBLIC: Verify by Certificate Number (NO download link!) ──
if (preg_match('#^/verify/(.+)$#', $path, $matches) && $method === 'GET') {
    cert_rate_limit_check('verify_no');
    $certNum = trim(urldecode($matches[1]));
    $c = DB::findOne('certificates', 'cert_number', $certNum)
      ?: DB::findById('certificates', $certNum);
    if (!$c) err('Certificate not found or invalid certificate number', 404);
    if (in_array(strtolower((string)($c['status'] ?? 'valid')), ['pending_approval', 'rejected', 'changes_requested'], true)) {
        err('Certificate is pending official approval and is not yet valid for verification.', 404);
    }

    ok(build_cert_verify_payload($c, false), strtolower((string)($c['status'] ?? 'valid')) === 'revoked' ? 'Certificate is REVOKED' : 'Certificate is VALID');
}

// ── PUBLIC: Search by Certificate Number, Mobile, or Email (NO download link!) ────
if ($path === '/' && $method === 'GET') {
    $identifier = trim($_GET['identifier'] ?? '');
    if ($identifier) {
        cert_rate_limit_check('verify_id');
        $allCerts = DB::findAll('certificates');
        $idLower  = strtolower($identifier);
        $idDigits = preg_replace('/\D/', '', $identifier);
        $idMob10  = strlen($idDigits) >= 10 ? substr($idDigits, -10) : '';
        $results  = [];
        foreach ($allCerts as $c) {
            if (in_array(strtolower((string)($c['status'] ?? 'valid')), ['pending_approval', 'rejected', 'changes_requested'], true)) continue;
            $certNo = strtoupper(trim($c['cert_number'] ?? $c['cert_id'] ?? ''));
            $mobDigits = preg_replace('/\D/', '', (string)($c['participant_mobile'] ?? $c['mobile'] ?? ''));
            $mob10  = strlen($mobDigits) >= 10 ? substr($mobDigits, -10) : $mobDigits;
            $email  = strtolower(trim($c['participant_email'] ?? $c['email'] ?? ''));
            $match  = (strtoupper($identifier) === $certNo && $certNo !== '')
                   || ($idMob10 !== '' && $mob10 === $idMob10)
                   || ($identifier === $mobDigits && $mobDigits !== '')
                   || ($idLower === $email && $email !== '');
            if ($match) {
                $results[] = build_cert_verify_payload($c, false);
            }
        }
        ok($results, count($results) . ' certificate(s) found');
    }

    // Admin-only: full list for super_admin, own-issued for org_member
    $claims = JWTHandler::verifyRequest();
    if (!$claims || !in_array($claims['role'] ?? '', ['super_admin','org_member'])) {
        err('Use ?identifier=<mobile|email> for public lookup, or authorize as admin', 400);
    }
    $all = DB::findAll('certificates');
    if (($claims['role'] ?? '') !== 'super_admin') {
        $uid = $claims['sub'];
        $all = array_values(array_filter($all, fn($c) => ($c['issued_by'] ?? '') === $uid));
    }
    ok($all);
}

// ── AUTH: MY CERTIFICATES (User, Student, Admin, Super Admin) ─
if ($path === '/mine' && $method === 'GET') {
    $claims = require_auth();
    $u = DB::findById('users', $claims['sub']) ?: [];
    $email  = strtolower(trim((string)($u['email'] ?? $claims['email'] ?? '')));
    $mobRaw = preg_replace('/\D/', '', (string)($u['mobile'] ?? ''));
    $mob10  = strlen($mobRaw) >= 10 ? substr($mobRaw, -10) : $mobRaw;
    $ids    = array_filter([$claims['sub'], $u['member_id'] ?? '', $u['student_id'] ?? '']);
    $all    = DB::findAll('certificates');
    $mine   = [];
    foreach ($all as $c) {
        if (in_array(strtolower((string)($c['status'] ?? 'valid')), ['pending_approval', 'rejected', 'changes_requested'], true)) continue;
        $cEmail = strtolower(trim((string)($c['participant_email'] ?? $c['email'] ?? '')));
        $cMob   = preg_replace('/\D/', '', (string)($c['participant_mobile'] ?? $c['mobile'] ?? ''));
        $cMob10 = strlen($cMob) >= 10 ? substr($cMob, -10) : $cMob;
        $cPid   = trim((string)($c['participant_id'] ?? $c['holder_user_id'] ?? ''));
        if (($email !== '' && $cEmail === $email) || ($mob10 !== '' && $cMob10 === $mob10) || ($cPid !== '' && in_array($cPid, $ids, true))) {
            $mine[] = build_cert_verify_payload($c, true);
        }
    }
    ok($mine);
}

/**
 * Returns true when the recipient details belong to the issuer themselves.
 * An individual cannot issue (or reissue) a certificate to their own account.
 */
function cert_is_self_participant(array $claims, string $email, string $mobile, string $name, string $pid = ''): bool {
    $u = !empty($claims['sub']) ? (DB::findById('users', (string)$claims['sub']) ?: []) : [];
    $ue = strtolower(trim((string)($u['email'] ?? ($claims['email'] ?? ''))));
    $um = preg_replace('/\D/', '', (string)($u['mobile'] ?? ''));
    $um10 = strlen($um) >= 10 ? substr($um, -10) : $um;
    $un = cert_norm_text($u['name'] ?? ($claims['name'] ?? ''));
    $em = strtolower(trim($email));
    $mm = preg_replace('/\D/', '', $mobile);
    $mm10 = strlen($mm) >= 10 ? substr($mm, -10) : $mm;
    $pn = cert_norm_text($name);
    if ($ue !== '' && $em !== '' && $ue === $em) return true;
    if ($um10 !== '' && $mm10 !== '' && $um10 === $mm10) return true;
    if ($pid !== '') {
        $ids = array_filter([
            (string)($claims['sub'] ?? ''),
            (string)($u['member_id'] ?? ''),
            (string)($u['student_id'] ?? ''),
            (string)($u['username'] ?? ''),
        ]);
        if (in_array($pid, $ids, true)) return true;
    }
    if ($un !== '' && $pn !== '' && $un === $pn) return true;
    return false;
}

// ── MANUAL ADD PREVIOUSLY ISSUED CERTIFICATE ───────────────────
if ($path === '/manual' && $method === 'POST') {
    $claims = require_role('super_admin', 'org_member');
    $data = get_request_data();
    $certNum = trim((string)($data['cert_number'] ?? ''));
    $name    = trim((string)($data['participant_name'] ?? $data['name'] ?? ''));
    if ($certNum === '' || $name === '') err('Certificate No and Name are required');

    $existing = DB::findOne('certificates', 'cert_number', $certNum);
    if ($existing) err("Certificate No '{$certNum}' already exists", 409);

    $mName  = $name;
    $mEmail = trim((string)($data['participant_email'] ?? $data['email'] ?? ''));
    $mMob   = trim((string)($data['participant_mobile'] ?? $data['mobile'] ?? ''));
    if (cert_is_self_participant($claims, $mEmail, $mMob, $mName, trim((string)($data['participant_id'] ?? '')))) {
        err('You cannot issue a certificate to yourself. Please ask another authorised member to issue it.', 403);
    }

    $evName   = trim((string)($data['event_name'] ?? ''));
    $compName = trim((string)($data['competition_name'] ?? $data['competition'] ?? ''));
    $prog     = trim($evName . ($evName && $compName ? ' — ' : '') . $compName);
    $certLink = trim((string)($data['cert_link'] ?? $data['link'] ?? ''));
    $issuedAt = normalize_cert_date($data['issued_at'] ?? $data['date_of_issue'] ?? '');
    $isSa     = ($claims['role'] ?? '') === 'super_admin';
    $issuerName = trim(($claims['name'] ?? $claims['sub']) . (!empty($claims['designation']) ? ' (' . $claims['designation'] . ')' : ''));

    $doc = DB::insert('certificates', [
        'cert_number'        => $certNum,
        'participant_name'   => $name,
        'holder_name'        => $name,
        'participant_email'  => trim((string)($data['participant_email'] ?? $data['email'] ?? '')),
        'participant_mobile' => trim((string)($data['participant_mobile'] ?? $data['mobile'] ?? '')),
        'event_name'         => $evName,
        'competition_name'   => $compName,
        'program'            => $prog,
        'cert_type'          => trim((string)($data['cert_type'] ?? 'Participation')) ?: 'Participation',
        'issued_at'          => $issuedAt,
        'issued_by'          => $claims['sub'],
        'issued_by_name'     => $issuerName,
        'cert_link'          => $certLink,
        'file_path'          => $certLink,
        'status'             => $isSa ? 'valid' : 'pending_approval',
    ]);
    ok(['cert_number' => $certNum, '_id' => $doc['_id'], 'status' => $doc['status']], $isSa ? 'Issued certificate record added' : 'Submitted for Super Admin approval', 201);
}

// ── BULK IMPORT PREVIOUSLY ISSUED CERTIFICATES ─────────────────
if ($path === '/import' && $method === 'POST') {
    $claims = require_role('super_admin', 'org_member');
    $data = get_request_data();
    $items = $data['items'] ?? [];
    if (!is_array($items) || !count($items)) err('No certificate rows provided');

    $isSa = ($claims['role'] ?? '') === 'super_admin';
    $issuerName = trim(($claims['name'] ?? $claims['sub']) . (!empty($claims['designation']) ? ' (' . $claims['designation'] . ')' : ''));
    $inserted = 0;
    $skipped  = 0;
    foreach ($items as $row) {
        if (!is_array($row)) { $skipped++; continue; }
        $norm = [];
        foreach ($row as $rk => $rv) {
            $norm[strtolower(preg_replace('/[^a-z0-9]+/i', '_', trim((string)$rk)))] = trim((string)$rv);
        }
        $certNum  = $norm['cert_number'] ?? $norm['certificate_no'] ?? $norm['certificate_number'] ?? $norm['cert_no'] ?? '';
        $name     = $norm['participant_name'] ?? $norm['name'] ?? $norm['recipient_name'] ?? '';
        if ($certNum === '' || $name === '') { $skipped++; continue; }
        if (DB::findOne('certificates', 'cert_number', $certNum)) { $skipped++; continue; }

        $evName   = $norm['event_name'] ?? $norm['event'] ?? '';
        $compName = $norm['competition_name'] ?? $norm['competition'] ?? '';
        $prog     = trim($evName . ($evName && $compName ? ' — ' : '') . $compName);
        $email    = $norm['participant_email'] ?? $norm['mail_id'] ?? $norm['email'] ?? $norm['email_id'] ?? '';
        $mobile   = $norm['participant_mobile'] ?? $norm['contact_number'] ?? $norm['mobile'] ?? $norm['phone'] ?? '';
        if (cert_is_self_participant($claims, $email, $mobile, $name, $norm['participant_id'] ?? $norm['user_id'] ?? '')) { $skipped++; continue; }
        $certType = $norm['cert_type'] ?? $norm['type_of_certificate'] ?? $norm['type'] ?? 'Participation';
        $certLink = $norm['cert_link'] ?? $norm['link_of_certificate'] ?? $norm['link'] ?? $norm['url'] ?? '';
        $issuedAt = normalize_cert_date($norm['issued_at'] ?? $norm['date_of_issue'] ?? $norm['issue_date'] ?? '');

        DB::insert('certificates', [
            'cert_number'        => $certNum,
            'participant_name'   => $name,
            'holder_name'        => $name,
            'participant_email'  => $email,
            'participant_mobile' => $mobile,
            'event_name'         => $evName,
            'competition_name'   => $compName,
            'program'            => $prog,
            'cert_type'          => $certType ?: 'Participation',
            'issued_at'          => $issuedAt,
            'issued_by'          => $claims['sub'],
            'issued_by_name'     => $issuerName,
            'cert_link'          => $certLink,
            'file_path'          => $certLink,
            'status'             => $isSa ? 'valid' : 'pending_approval',
        ]);
        $inserted++;
    }
    ok(['inserted' => $inserted, 'skipped' => $skipped], ($isSa ? "Imported" : "Submitted for Super Admin approval:") . " {$inserted} certificate(s) ({$skipped} skipped)");
}

// ── SUPER ADMIN APPROVE / REJECT / REQUEST CHANGES ───────────
if (preg_match('#^/([^/]+)/approve$#', $path, $matches) && $method === 'POST') {
    $claims = require_super_admin();
    $_id = $matches[1];
    $c = DB::findOne('certificates', '_id', $_id);
    if (!$c) err('Not found', 404);
    $data = get_request_data();
    $now = gmdate('Y-m-d\TH:i:s\Z');
    DB::updateOne('certificates', $_id, [
        'status'           => 'valid',
        'approved_by'      => $claims['sub'],
        'approved_by_name' => $claims['name'] ?? '',
        'approved_at'      => $now,
        'rejection_reason' => '',
    ]);
    log_approval_audit('certificate', $_id, 'approved', $claims, trim((string)($data['comment'] ?? '')));
    try {
        if (!empty($c['participant_email'])) {
            send_certificate_issued(
                $c['participant_email'],
                $c['participant_name'] ?? '',
                $c['cert_number'] ?? '',
                $c['cert_type'] ?? 'Participation',
                $c['program'] ?? ''
            );
        }
    } catch (Throwable $e) {}
    ok(null, 'Certificate approved and active for verification.');
}

if (preg_match('#^/([^/]+)/reject$#', $path, $matches) && $method === 'POST') {
    $claims = require_super_admin();
    $_id = $matches[1];
    $data = get_request_data();
    $reason = trim((string)($data['reason'] ?? ''));
    if ($reason === '') err('Rejection reason is required.', 422);
    $c = DB::findOne('certificates', '_id', $_id);
    if (!$c) err('Not found', 404);
    DB::updateOne('certificates', $_id, [
        'status'           => 'rejected',
        'approved_by'      => $claims['sub'],
        'approved_by_name' => $claims['name'] ?? '',
        'approved_at'      => gmdate('Y-m-d\TH:i:s\Z'),
        'rejection_reason' => $reason,
    ]);
    log_approval_audit('certificate', $_id, 'rejected', $claims, $reason);
    ok(null, 'Certificate issuance rejected.');
}

if (preg_match('#^/([^/]+)/request-changes$#', $path, $matches) && $method === 'POST') {
    $claims = require_super_admin();
    $_id = $matches[1];
    $data = get_request_data();
    $note = trim((string)($data['note'] ?? $data['reason'] ?? ''));
    if ($note === '') err('Modification note is required.', 422);
    $c = DB::findOne('certificates', '_id', $_id);
    if (!$c) err('Not found', 404);
    DB::updateOne('certificates', $_id, [
        'status'                 => 'changes_requested',
        'changes_requested_note' => $note,
    ]);
    log_approval_audit('certificate', $_id, 'changes_requested', $claims, $note);
    ok(null, 'Modifications requested for certificate.');
}

// ── BULK ISSUE (Multiple members & multiple events; Org Admin -> pending_approval, SA -> valid) ─
if ($path === '/bulk-issue' && $method === 'POST') {
    $claims = require_role('super_admin', 'org_member');
    $data = get_request_data();
    $items = $data['items'] ?? [];
    if (!is_array($items) || !count($items)) err('Please provide at least one certificate entry.', 422);
    if (count($items) > 200) err('Maximum 200 certificates can be submitted per batch.', 422);

    $isSa = ($claims['role'] ?? '') === 'super_admin';
    $startSerial = intval($data['start_serial'] ?? 0);
    if ($startSerial > 0) DB::setSeqStart('certificates', $startSerial);
    $issuerName = trim(($claims['name'] ?? $claims['sub']) . (!empty($claims['designation']) ? ' (' . $claims['designation'] . ')' : ''));
    $existingCerts = DB::query("SELECT participant_name, participant_email, event_name, competition_name, cert_type, status FROM certificates WHERE status NOT IN ('rejected','revoked')");
    $dupSet = [];
    foreach ($existingCerts as $ec) {
        $k = strtolower(trim($ec['participant_name'] ?? '') . '|' . trim($ec['participant_email'] ?? '') . '|' . trim($ec['event_name'] ?? '') . '|' . trim($ec['competition_name'] ?? '') . '|' . trim($ec['cert_type'] ?? ''));
        $dupSet[$k] = true;
    }

    $created = [];
    $skipped = [];
    foreach ($items as $idx => $it) {
        if (!is_array($it)) { $skipped[] = ['index' => $idx, 'reason' => 'Invalid row']; continue; }
        $name = trim((string)($it['participant_name'] ?? ''));
        $ctype = trim((string)($it['cert_type'] ?? 'Participation')) ?: 'Participation';
        if ($name === '') { $skipped[] = ['index' => $idx, 'reason' => 'Missing recipient name']; continue; }
        $email = trim((string)($it['participant_email'] ?? ''));
        $mobile = trim((string)($it['participant_mobile'] ?? ''));
        $pidItem = trim((string)($it['participant_id'] ?? ''));
        if (cert_is_self_participant($claims, $email, $mobile, $name, $pidItem)) {
            $skipped[] = ['index' => $idx, 'name' => $name, 'reason' => 'You cannot issue a certificate to yourself'];
            continue;
        }
        $evName = trim((string)($it['event_name'] ?? ''));
        $cpName = trim((string)($it['competition_name'] ?? ''));
        $program = trim((string)($it['program'] ?? '')) ?: trim($evName . ($evName && $cpName ? ' — ' : '') . $cpName);
        if ($program === '') $program = 'AISU Official Activity';
        $progCode = strtoupper(trim((string)($it['prog_code'] ?? 'CERT'))) ?: 'CERT';
        $dupKey = strtolower($name . '|' . $email . '|' . $evName . '|' . $cpName . '|' . $ctype);
        if (isset($dupSet[$dupKey])) {
            $skipped[] = ['index' => $idx, 'name' => $name, 'reason' => 'Duplicate certificate already exists'];
            continue;
        }
        $dupSet[$dupKey] = true;

        $certNum = DB::genCertId($progCode);
        $doc = DB::insert('certificates', [
            'cert_number'           => $certNum,
            'participant_name'      => $name,
            'holder_name'           => $name,
            'participant_email'     => $email,
            'participant_mobile'    => $mobile,
            'participant_id'        => trim((string)($it['participant_id'] ?? '')),
            'event_name'            => $evName,
            'competition_name'      => $cpName,
            'program'               => $program,
            'prog_code'             => $progCode,
            'cert_type'             => $ctype,
            'template_id'           => trim((string)($it['template_id'] ?? '')),
            'issued_at'             => gmdate('Y-m-d\TH:i:s\Z'),
            'issued_by'             => $claims['sub'],
            'issued_by_name'        => $issuerName,
            'issued_by_designation' => $claims['designation'] ?? '',
            'issued_by_level'       => $claims['designation_level'] ?? '',
            'issued_by_state'       => $claims['state'] ?? '',
            'issued_by_district'    => $claims['district'] ?? '',
            'issued_by_mandal'      => $claims['mandal'] ?? '',
            'issued_by_village'     => $claims['village'] ?? '',
            'approved_by'           => $isSa ? $claims['sub'] : null,
            'approved_by_name'      => $isSa ? ($claims['name'] ?? '') : '',
            'approved_at'           => $isSa ? gmdate('Y-m-d\TH:i:s\Z') : null,
            'status'                => $isSa ? 'valid' : 'pending_approval',
        ]);
        $created[] = ['_id' => $doc['_id'], 'cert_number' => $certNum, 'name' => $name, 'status' => $doc['status']];
        if ($isSa && $email !== '') {
            try { send_certificate_issued($email, $name, $certNum, $ctype, $program); } catch (Throwable $e) {}
        }
    }
    audit_log('bulk_issue_certs', 'certificates', 'batch', 'Created: ' . count($created) . ', Skipped: ' . count($skipped), $claims);
    ok([
        'created_count' => count($created),
        'skipped_count' => count($skipped),
        'created'       => $created,
        'skipped'       => $skipped,
    ], ($isSa ? 'Issued ' : 'Submitted for Super Admin approval: ') . count($created) . ' certificate(s)' . (count($skipped) ? ' (' . count($skipped) . ' duplicate/invalid skipped)' : ''), 201);
}

// ── ISSUE (Admin — non-super_admin requires approval) ──────────
// ── TEST ISSUE (Super Admin / Founder — one-click verification certificate) ──
function cert_test_placeholder_image(string $label, int $w, int $h): string {
    if (!function_exists('imagecreatetruecolor')) return '';
    $w = max(20, min(2000, $w)); $h = max(20, min(2000, $h));
    $im = imagecreatetruecolor($w, $h);
    $bg = imagecolorallocate($im, 241, 245, 249);
    $border = imagecolorallocate($im, 148, 163, 184);
    $ink = imagecolorallocate($im, 30, 41, 59);
    imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, $bg);
    imagerectangle($im, 0, 0, $w - 1, $h - 1, $border);
    $font = 5;
    $tw = imagefontwidth($font) * strlen($label);
    $th = imagefontheight($font);
    imagestring($im, $font, max(0, intval(($w - $tw) / 2)), max(0, intval(($h - $th) / 2)), $label, $ink);
    ob_start();
    imagepng($im);
    $png = (string)ob_get_clean();
    imagedestroy($im);
    return 'data:image/png;base64,' . base64_encode($png);
}

if ($path === '/test-issue' && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $tid = trim((string)($data['template_id'] ?? ''));
    if ($tid === '') err('Please select a certificate template before issuing a test certificate.', 422);
    $tplDoc = DB::findOne('cert_templates', '_id', $tid);
    if (!$tplDoc || empty($tplDoc['filename'])) err('Selected certificate template was not found.', 404);

    $name = trim((string)($data['participant_name'] ?? '')) ?: 'Test Certificate';
    $staticName = trim((string)($data['event_name'] ?? '')) ?: 'Certificate Test Issue';
    $compName = trim((string)($data['competition_name'] ?? '')) ?: 'Template Verification';
    $certType = trim((string)($data['cert_type'] ?? '')) ?: 'Test';
    $progCode = strtoupper(trim((string)($data['prog_code'] ?? 'TEST')));
    if (!preg_match('/^[A-Z0-9]{2,12}$/', $progCode)) $progCode = 'TEST';

    $testEmail = trim((string)($data['participant_email'] ?? '')) ?: 'test@example.com';
    $testMobile = trim((string)($data['participant_mobile'] ?? '')) ?: '9999999999';
    $todayText = gmdate('d F Y');
    $p = [
        'participant_name' => $name,
        'name' => $name,
        'participant_email' => $testEmail,
        'email' => $testEmail,
        'participant_mobile' => $testMobile,
        'mobile' => $testMobile,
        'participant_id' => 'AISU-TEST-001',
        'userid' => 'AISU-TEST-001',
        'date' => $todayText,
        'declarationdate' => $todayText,
        'position' => $certType,
        'registration_id' => '',
        'user_id' => '',
        'event_id' => '',
        'comp_id' => '',
        'event_name' => $staticName,
        'competition_name' => $compName,
        'program' => $staticName . ' — ' . $compName,
        'cert_type' => $certType,
        'parentname' => 'Test Parent',
        'gender' => 'Other',
        'dob' => '01 January 2000',
        'age' => '26',
        'address' => 'Test Address, India',
        'pin' => '845451',
        'state' => 'Bihar',
        'district' => 'West Champaran',
        'institution' => 'AISU Test Institution',
        'govttype' => 'Test ID',
        'govtnumber' => 'TEST-0001',
        'modeofsubmission' => 'Online',
    ];
    $tplMap = cert_template_map($tplDoc);
    $managedKeys = ['image', 'signature', 'certificateno', 'date', 'declarationdate', 'program', 'event', 'competition', 'position', 'name', 'email', 'mobile', 'userid'];
    foreach ($tplMap as $rawTok => $targetKey) {
        if (in_array($targetKey, $managedKeys, true)) continue;
        if (!isset($p[$targetKey]) || trim((string)$p[$targetKey]) === '') $p[$targetKey] = 'Test';
    }
    if (in_array('image', $tplMap, true) && empty($p['image'])) {
        $p['image'] = cert_test_placeholder_image('TEST PHOTO', 240, 300);
    }
    if (in_array('signature', $tplMap, true) && empty($p['signature'])) {
        $p['signature'] = cert_test_placeholder_image('TEST SIGN', 300, 90);
    }
    if (!empty($data['image_width'])) $tplDoc['image_width'] = max(10, min(2000, intval($data['image_width'])));
    if (!empty($data['image_height'])) $tplDoc['image_height'] = max(10, min(2000, intval($data['image_height'])));
    if (!empty($data['placeholder_map'])) $tplDoc = cert_template_apply_map($tplDoc, $data['placeholder_map']);

    $p = cert_resolve_participant($p);
    $certNum = DB::genCertId($progCode);
    $genFilename = cert_generate_from_template($tplDoc, $p, $certNum, $progCode);
    if (!$genFilename) err('Could not generate the test certificate file. Check the selected template file.', 500);

    $issuerName = trim(($claims['name'] ?? $claims['sub']) . (!empty($claims['designation']) ? ' (' . $claims['designation'] . ')' : ''));
    $replacements = cert_build_vars($p, $certNum, $progCode);
    $doc = DB::insert('certificates', [
        'cert_number'           => $certNum,
        'participant_name'      => $name,
        'holder_name'           => $name,
        'participant_email'     => $p['participant_email'] ?? '',
        'participant_mobile'    => $p['participant_mobile'] ?? '',
        'participant_id'        => $p['participant_id'] ?? '',
        'event_id'              => '',
        'comp_id'               => '',
        'event_name'            => $staticName,
        'competition_name'      => $compName,
        'program'               => $p['program'] ?? '',
        'prog_code'             => $progCode,
        'cert_type'             => $certType,
        'template_id'           => $tid,
        'filename'              => $genFilename,
        'replacements'          => $replacements,
        'manual_fields'         => [],
        'issued_at'             => gmdate('Y-m-d\TH:i:s\Z'),
        'issued_by'             => $claims['sub'],
        'issued_by_name'        => $issuerName,
        'issued_by_designation' => $claims['designation'] ?? '',
        'issued_by_level'       => $claims['designation_level'] ?? '',
        'issued_by_state'       => $claims['state'] ?? '',
        'issued_by_district'    => $claims['district'] ?? '',
        'approved_by'           => $claims['sub'],
        'approved_by_name'      => $claims['name'] ?? '',
        'approved_at'           => gmdate('Y-m-d\TH:i:s\Z'),
        'status'                => 'valid',
    ]);
    audit_log('test_issue_cert', 'certificates', $doc['_id'], "Template: $tid | Cert: $certNum", $claims);
    ok([
        '_id' => $doc['_id'],
        'cert_number' => $certNum,
        'status' => 'valid',
        'filename' => $genFilename,
        'download_url' => '/backend-php/api/cert-templates/download/' . rawurlencode((string)$doc['_id']),
        'verify_url' => '/cert-verify?id=' . rawurlencode((string)$doc['_id']),
    ], 'Test certificate issued successfully.', 201);
}

if ($path === '/issue' && $method === 'POST') {
    $claims = require_role('super_admin', 'org_member');
    $data = get_request_data();
    $missing = validate_required($data, ['participant_name','cert_type']);
    if ($missing) err('Missing: ' . implode(', ', $missing));

    // Certificate generation is blocked until a template is selected.
    $tid = trim((string)($data['template_id'] ?? ''));
    if ($tid === '') err('Please select a certificate template before generating a certificate.', 422);
    $tplDoc = DB::findOne('cert_templates', '_id', $tid);
    if (!$tplDoc || empty($tplDoc['filename'])) err('Selected certificate template was not found.', 404);

    $ctx = cert_resolve_context($data);
    $p = cert_resolve_participant($data);
    if (cert_is_self_participant($claims, (string)($p['participant_email'] ?? ''), (string)($p['participant_mobile'] ?? ''), (string)($p['participant_name'] ?? ($data['participant_name'] ?? '')), (string)($p['participant_id'] ?? ''))) {
        err('You cannot issue a certificate to yourself. Please ask another authorised member to issue it.', 403);
    }
    if ($ctx['event_name'] !== '') $p['event_name'] = $ctx['event_name'];
    if ($ctx['competition_name'] !== '') $p['competition_name'] = $ctx['competition_name'];
    $derivedProgram = trim($ctx['event_name'] . ($ctx['event_name'] !== '' && $ctx['competition_name'] !== '' ? ' — ' : '') . $ctx['competition_name']);
    if ($derivedProgram !== '' && ($ctx['event_id'] !== '' || $ctx['comp_id'] !== '')) {
        $p['program'] = $derivedProgram;
    } elseif (trim((string)($p['program'] ?? '')) === '') {
        $p['program'] = $derivedProgram;
    }
    $certType = trim((string)($data['cert_type'] ?? $p['cert_type'] ?? 'Participation')) ?: 'Participation';
    $p['cert_type'] = $certType;

    // One certificate per participant + event + competition + certificate type.
    $existing = cert_find_existing_cert($p, $ctx, $certType);
    if ($existing) {
        err('Certificate already generated for this participant in this event/competition. Use Reissue to generate it again with the same certificate number.', 409, [
            'existing' => [
                '_id' => $existing['_id'] ?? '',
                'cert_number' => $existing['cert_number'] ?? '',
                'filename' => $existing['filename'] ?? '',
                'status' => $existing['status'] ?? '',
            ],
        ]);
    }

    $progCode = strtoupper($data['prog_code'] ?? 'CERT');
    $startSerial = intval($data['start_serial'] ?? 0);
    if ($startSerial > 0) DB::setSeqStart('certificates', $startSerial);
    $certNum  = DB::genCertId($progCode);
    $isSa     = ($claims['role'] ?? '') === 'super_admin';
    $issuerName = trim(($claims['name'] ?? $claims['sub']) . (!empty($claims['designation']) ? ' (' . $claims['designation'] . ')' : ''));

    if (!empty($data['image_width'])) $tplDoc['image_width'] = max(10, min(2000, intval($data['image_width'])));
    if (!empty($data['image_height'])) $tplDoc['image_height'] = max(10, min(2000, intval($data['image_height'])));
    if (!empty($data['placeholder_map'])) $tplDoc = cert_template_apply_map($tplDoc, $data['placeholder_map']);

    // Generate the certificate file from the selected template, with placeholders and optional candidate photo/signature.
    $replacements = cert_build_vars($p, $certNum, $progCode);
    $genFilename = cert_generate_from_template($tplDoc, $p, $certNum, $progCode);
    if (!$genFilename) err('Could not generate the certificate file. Check the selected template file.', 500);

    $manualFields = [];
    if (is_array($data['manual_fields'] ?? null)) {
        foreach ($data['manual_fields'] as $mk => $mv) {
            if (is_array($mv) || is_object($mv)) continue;
            $ms = (string)$mv;
            if (preg_match('#^data:#i', $ms)) $ms = '[uploaded file saved]';
            $manualFields[$mk] = $ms;
        }
    }

    $doc = DB::insert('certificates', [
        'cert_number'           => $certNum,
        'participant_name'      => $p['participant_name'] ?? ($data['participant_name'] ?? ''),
        'holder_name'           => $p['participant_name'] ?? ($data['participant_name'] ?? ''),
        'participant_email'     => $p['participant_email'] ?? '',
        'participant_mobile'    => $p['participant_mobile'] ?? '',
        'participant_id'        => $p['participant_id'] ?? '',
        'holder_user_id'        => $p['user_id'] ?? '',
        'registration_id'       => $p['registration_id'] ?? '',
        'event_id'              => $ctx['event_id'],
        'comp_id'               => $ctx['comp_id'],
        'event_name'            => $p['event_name'] ?? '',
        'competition_name'      => $p['competition_name'] ?? '',
        'program'               => $p['program'] ?? '',
        'prog_code'             => $progCode,
        'cert_type'             => $certType,
        'template_id'           => $tid,
        'filename'              => $genFilename,
        'replacements'          => $replacements,
        'manual_fields'         => $manualFields,
        'issued_at'             => gmdate('Y-m-d\TH:i:s\Z'),
        'issued_by'             => $claims['sub'],
        'issued_by_name'        => $issuerName,
        'issued_by_designation' => $claims['designation'] ?? '',
        'issued_by_level'       => $claims['designation_level'] ?? '',
        'issued_by_state'       => $claims['state'] ?? '',
        'issued_by_district'    => $claims['district'] ?? '',
        'issued_by_mandal'      => $claims['mandal'] ?? '',
        'issued_by_village'     => $claims['village'] ?? '',
        'approved_by'           => $isSa ? $claims['sub'] : null,
        'approved_by_name'      => $isSa ? ($claims['name'] ?? '') : '',
        'approved_at'           => $isSa ? gmdate('Y-m-d\TH:i:s\Z') : null,
        'status'                => $isSa ? 'valid' : 'pending_approval',
        'file'                  => $data['file'] ?? '',
    ]);

    if ($isSa) {
        try {
            send_certificate_issued(
                $p['participant_email'] ?? '',
                $p['participant_name'] ?? '',
                $certNum,
                $certType,
                $p['program'] ?? ''
            );
        } catch (Exception $e) {}
    }

    ok(['cert_number' => $certNum, '_id' => $doc['_id'], 'status' => $doc['status'], 'filename' => $genFilename], $isSa ? 'Certificate issued' : 'Submitted for Super Admin approval', 201);
}

// ── CONTEXT CERTIFICATES (for participant generation status) ──
if ($path === '/by-context' && $method === 'GET') {
    require_role('super_admin', 'org_member');
    $data = [
        'event_id' => $_GET['event_id'] ?? '',
        'comp_id' => $_GET['comp_id'] ?? '',
        'event_name' => $_GET['event_name'] ?? '',
        'competition_name' => $_GET['competition_name'] ?? '',
    ];
    if (trim((string)$data['event_id']) === '' && trim((string)$data['comp_id']) === '') {
        err('Event or competition is required.', 422);
    }
    $ctx = cert_resolve_context($data);
    $out = [];
    foreach (DB::findAll('certificates') as $c) {
        $st = strtolower((string)($c['status'] ?? 'valid'));
        if (in_array($st, ['rejected'], true)) continue;
        if (cert_context_matches($c, $ctx)) $out[] = $c;
    }
    ok($out);
}

// â”€â”€ REVOKE (Admin) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
if (preg_match('#^/([^/]+)/revoke$#', $path, $matches) && $method === 'POST') {
    require_role('super_admin');
    $_id = $matches[1];
    $c = DB::findOne('certificates', '_id', $_id);
    if (!$c) err('Not found', 404);
    DB::updateOne('certificates', $_id, ['status' => 'revoked']);
    ok(null, 'Certificate revoked');
}

// ── DELETE (Super Admin only) ─────────────────────────────────
if (preg_match('#^/([^/]+)$#', $path, $matches) && $method === 'DELETE') {
    require_super_admin();
    $_id = $matches[1];
    $c = DB::findOne('certificates', '_id', $_id);
    if (!$c) err('Not found', 404);
    if (!empty($c['filename'])) {
        $fpath = UPLOAD_DIR . '/certificates/' . $c['filename'];
        if (is_file($fpath)) @unlink($fpath);
    }
    DB::deleteOne('certificates', $_id);
    audit_log('delete_cert', 'certificates', $_id, 'Deleted certificate ' . ($c['cert_number'] ?? $_id), ['sub' => $GLOBALS['claims']['sub'] ?? '', 'role' => 'super_admin']);
    ok(null, 'Certificate deleted');
}

// ── REISSUE (same certificate number and earlier details) ─────
if (preg_match('#^/([^/]+)/reissue$#', $path, $matches) && $method === 'POST') {
    $claims = require_super_admin();
    $_id = $matches[1];
    $c = DB::findOne('certificates', '_id', $_id);
    if (!$c) err('Not found', 404);
    if (cert_is_self_participant($claims, (string)($c['participant_email'] ?? ''), (string)($c['participant_mobile'] ?? ''), (string)($c['participant_name'] ?? $c['holder_name'] ?? ''), (string)($c['participant_id'] ?? ''))) {
        err('You cannot reissue a certificate issued to yourself.', 403);
    }

    $tid = trim((string)($c['template_id'] ?? ''));
    if ($tid === '') err('No certificate template is linked to this certificate.', 422);
    $tplDoc = DB::findOne('cert_templates', '_id', $tid);
    if (!$tplDoc || empty($tplDoc['filename'])) err('The linked certificate template was not found.', 404);

    // Reuse the details stored at first issue. Never create a new certificate number.
    $replacements = $c['replacements'] ?? [];
    if (is_string($replacements)) {
        $decoded = json_decode($replacements, true);
        $replacements = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($replacements) || empty($replacements)) {
        $dateText = !empty($c['issued_at']) ? gmdate('d F Y', strtotime((string)$c['issued_at'])) : gmdate('d F Y');
        $replacements = [
            'name' => $c['participant_name'] ?? $c['holder_name'] ?? '',
            'userid' => $c['participant_id'] ?? $c['registration_id'] ?? '',
            'email' => $c['participant_email'] ?? '',
            'mobile' => $c['participant_mobile'] ?? '',
            'event' => $c['event_name'] ?? '',
            'competition' => $c['competition_name'] ?? '',
            'program' => $c['program'] ?? '',
            'position' => $c['cert_type'] ?? 'Participation',
            'certificateno' => $c['cert_number'] ?? '',
            'date' => $dateText,
            'declarationdate' => $dateText,
        ];
    }
    $certNum = (string)($c['cert_number'] ?? '');
    $progCode = (string)($c['prog_code'] ?? 'CERT');
    $genFilename = cert_generate_from_template($tplDoc, $replacements, $certNum, $progCode);
    if (!$genFilename) err('Could not regenerate the certificate file. Check the template file.', 500);

    $oldFile = UPLOAD_DIR . '/certificates/' . ($c['filename'] ?? '');
    if (!empty($c['filename']) && $c['filename'] !== $genFilename && file_exists($oldFile)) @unlink($oldFile);

    $isSa = ($claims['role'] ?? '') === 'super_admin';
    DB::updateOne('certificates', $_id, [
        'filename'      => $genFilename,
        'reissued_at'   => gmdate('Y-m-d\TH:i:s\Z'),
        'reissued_by'   => $claims['sub'],
        'reissue_count' => intval($c['reissue_count'] ?? 0) + 1,
        'status'        => $isSa ? 'valid' : 'pending_approval',
    ]);
    ok([
        'cert_number' => $certNum,
        '_id' => $_id,
        'filename' => $genFilename,
        'status' => $isSa ? 'valid' : 'pending_approval',
        'reissued' => true,
    ], 'Certificate reissued with the same certificate number.');
}

// â”€â”€ LIST ALL (Admin) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
if ($path === '/all' && $method === 'GET') {
    require_role('super_admin');
    ok(DB::findAll('certificates'));
}


// ── COUNT (authenticated) ──────────────────────────────────────────
if ($path === '/count' && $method === 'GET') {
    require_auth();
    ok(['count' => DB::count('certificates')]);
}

err('Endpoint not found', 404);
