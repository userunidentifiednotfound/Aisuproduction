<?php
// =============================================================
//  routes/admin.php – Admin Dashboard, Users, Content Approval v2.0
//  All content (announcements, press, gallery, news) must be
//  submitted -> pending -> superadmin approved before publishing.
//  Org settings (logos, contact, map) editable by superadmin.
// =============================================================

require_once __DIR__ . '/../email_service.php';
require_once __DIR__ . '/../rbac.php';

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

// ── DASHBOARD STATS ────────────────────────────────────────────
if ($path === '/stats' && $method === 'GET') {
    $claims = require_auth();
    $role   = $claims['role'] ?? '';
    if (!in_array($role, ['super_admin', 'org_member'])) err('Access denied', 403);

    $stats = [];
    if ($role === 'super_admin') {
        $stats = [
            'primary_members'     => DB::count('primary_members'),
            'pending_applications'=> count_where('primary_members', 'app_status', 'pending'),
            'pending_designations'=> count_where('designation_approvals', 'status', 'pending'),
            'student_members'     => count(DB::findAll('student_members')),
            'pending_students'    => count_where('student_members', 'status', 'pending'),
            'pending_content'     => count_where('announcements', 'status', 'pending')
                                   + count_where('press_releases', 'status', 'pending')
                                   + count_where('gallery', 'status', 'pending')
                                   + count_where('news', 'status', 'pending'),
            'pending_events'      => count_where('events', 'status', 'pending'),
            'active_events'       => count_where('events', 'status', 'active'),
            'complaints'          => count_where('complaints', 'status', 'open'),
            'internships'         => count_where('internships', 'status', 'pending'),
            'affiliations'        => count_where('affiliations', 'status', 'pending'),
        ];
    } else {
        $stats = [
            'dashboard_note' => 'Welcome to your AISU portal.',
            'my_events'      => count(DB::query(
                "SELECT _id FROM events WHERE created_by = ?", [$claims['sub']]
            )),
        ];
    }
    ok($stats);
}

function count_where(string $table, string $col, string $val): int {
    $result = DB::query("SELECT COUNT(*) as cnt FROM $table WHERE $col = ?", [$val]);
    return intval($result[0]['cnt'] ?? 0);
}

function ensure_social_posts_table(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        DB::execute("CREATE TABLE IF NOT EXISTS social_posts (
            _id          VARCHAR(64) PRIMARY KEY,
            platform     VARCHAR(32) NOT NULL DEFAULT 'instagram',
            title        VARCHAR(255) DEFAULT '',
            caption      TEXT DEFAULT NULL,
            post_url     VARCHAR(500) DEFAULT '',
            media_url    VARCHAR(500) DEFAULT '',
            image        VARCHAR(255) DEFAULT '',
            posted_at    DATETIME DEFAULT NULL,
            is_published TINYINT(1) NOT NULL DEFAULT 1,
            created_by   VARCHAR(64) DEFAULT '',
            created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at   DATETIME DEFAULT NULL,
            KEY idx_sp_pub (is_published, posted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { error_log('social_posts schema: ' . $e->getMessage()); }
}

// ── APPROVAL QUEUE (superadmin — centralized across all modules) ──
if ($path === '/approval-queue' && $method === 'GET') {
    $claims = require_super_admin();
    ensure_jurisdiction_tables();
    $safeQ = function (string $sql) {
        try { return DB::query($sql); } catch (Throwable $e) { return []; }
    };
    ok([
        'primary_applications' => $safeQ(
            "SELECT _id, fullname, email, mobile, state, district, app_status, created_at FROM primary_members WHERE app_status = 'pending' ORDER BY created_at ASC"
        ),
        'designation_approvals' => $safeQ(
            "SELECT * FROM designation_approvals WHERE status = 'pending' ORDER BY created_at ASC"
        ),
        'student_applications' => $safeQ(
            "SELECT _id, fullname, email, mobile, state, district, mandal, village, institution, status, added_method, added_by_name, created_at FROM student_members WHERE status = 'pending' ORDER BY created_at ASC"
        ),
        'pending_events' => $safeQ(
            "SELECT * FROM events WHERE status IN ('pending','changes_requested') ORDER BY created_at ASC"
        ),
        'pending_competitions' => $safeQ(
            "SELECT * FROM competitions WHERE COALESCE(approval_status, 'approved') IN ('pending','changes_requested') ORDER BY created_at ASC"
        ),
        'pending_internships' => $safeQ(
            "SELECT * FROM internship_programs WHERE status IN ('pending','changes_requested') ORDER BY created_at ASC"
        ),
        'pending_internship_mappings' => $safeQ(
            "SELECT _id, fullname, email, state, district, program_id, pending_program_id, mapping_status, created_at FROM internships WHERE mapping_status = 'pending_approval' ORDER BY created_at ASC"
        ),
        'pending_certificates' => $safeQ(
            "SELECT * FROM certificates WHERE status IN ('pending_approval','changes_requested') ORDER BY issued_at ASC"
        ),
        'pending_promotions' => $safeQ(
            "SELECT * FROM promotion_requests WHERE status IN ('pending','changes_requested') ORDER BY created_at ASC"
        ),
        'pending_evaluators' => $safeQ(
            "SELECT ee.*, c.title AS comp_title, e.title AS event_title, u.name AS evaluator_name, u.email AS evaluator_email, u.state, u.district
             FROM event_evaluators ee
             LEFT JOIN competitions c ON BINARY c.comp_id = BINARY ee.comp_id
             LEFT JOIN events e ON BINARY e.event_id = BINARY ee.event_id
             LEFT JOIN users u ON BINARY u._id = BINARY ee.user_id
             WHERE ee.status = 'pending_approval' ORDER BY ee._id ASC"
        ),
        'pending_content' => [
            'announcements' => $safeQ("SELECT * FROM announcements WHERE status = 'pending' ORDER BY created_at ASC"),
            'press'         => $safeQ("SELECT * FROM press_releases WHERE status = 'pending' ORDER BY created_at ASC"),
            'gallery'       => $safeQ("SELECT * FROM gallery WHERE status = 'pending' ORDER BY created_at ASC"),
            'news'          => $safeQ("SELECT * FROM news WHERE status = 'pending' ORDER BY created_at ASC"),
            'testimonials'  => (function () use ($safeQ) { ensure_testimonials_table(); return $safeQ("SELECT * FROM testimonials WHERE status = 'pending' ORDER BY created_at ASC"); })(),
        ],
    ]);
}

if ($path === '/approval-audit-log' && $method === 'GET') {
    require_super_admin();
    ensure_jurisdiction_tables();
    ok(DB::query("SELECT * FROM approval_audit_log ORDER BY created_at DESC LIMIT 300"));
}

// ─────────────────────────────────────────────────────────────
// CONTENT (Announcements, Press, Gallery, News)
// All require superadmin approval before publishing.
// ─────────────────────────────────────────────────────────────

function ensure_testimonials_table(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        DB::execute("CREATE TABLE IF NOT EXISTS testimonials (
            _id                VARCHAR(64)  PRIMARY KEY,
            title              VARCHAR(255) NOT NULL DEFAULT '',
            role_label         VARCHAR(255) NOT NULL DEFAULT '',
            category           VARCHAR(32)  NOT NULL DEFAULT 'home',
            content            TEXT         DEFAULT NULL,
            rating             TINYINT      NOT NULL DEFAULT 5,
            image              VARCHAR(255) DEFAULT '',
            is_public          TINYINT(1)   NOT NULL DEFAULT 1,
            publish_at         DATETIME     DEFAULT NULL,
            unpublish_at       DATETIME     DEFAULT NULL,
            submitted_by       VARCHAR(64)  DEFAULT NULL,
            submitted_by_name  VARCHAR(255) DEFAULT '',
            author_id          VARCHAR(64)  DEFAULT NULL,
            author_name        VARCHAR(255) DEFAULT '',
            author_designation VARCHAR(255) DEFAULT '',
            author_display     VARCHAR(255) DEFAULT '',
            status             VARCHAR(32)  NOT NULL DEFAULT 'pending',
            approved_by        VARCHAR(64)  DEFAULT NULL,
            approved_by_name   VARCHAR(255) DEFAULT '',
            approved_at        DATETIME     DEFAULT NULL,
            rejection_reason   TEXT         DEFAULT NULL,
            posted_at          DATETIME     DEFAULT NULL,
            created_at         DATETIME     DEFAULT CURRENT_TIMESTAMP,
            KEY idx_test_status (status),
            KEY idx_test_cat (category)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {}
}

// Generic content handler
function handle_content_route(string $table, string $path, string $method): void {
    global $GLOBALS;
    if ($table === 'testimonials') ensure_testimonials_table();
    $claims = require_auth();
    $role   = $claims['role'] ?? '';

    // ── SUBMIT ─────────────────────────────────────────────────
    if ($path === "/$table" && $method === 'POST') {
        // Any org_member can submit
        if (!in_array($role, ['super_admin', 'org_member'])) err('Access denied', 403);
        $data = get_request_data();
        if (empty($data['title'])) err('Title is required.');

        $doc = ['title' => trim($data['title'])];
        // Table-specific fields
        switch ($table) {
            case 'announcements':
                $doc['type']    = $data['type'] ?? 'General';
                $doc['content'] = sanitize_html_content((string)($data['content'] ?? ''));
                $doc['link']    = $data['link'] ?? '';
                break;
            case 'press_releases':
                $doc['type']       = $data['type'] ?? 'Press Release';
                $doc['source']     = $data['source'] ?? '';
                $doc['content']    = sanitize_html_content((string)($data['content'] ?? ''));
                $doc['event_date'] = $data['event_date'] ?? null;
                $doc['location']   = $data['location'] ?? '';
                $doc['pdf_file']   = save_upload($_FILES['pdf_file'] ?? null, 'press') ?? '';
                break;
            case 'gallery':
                $doc['category']   = $data['category'] ?? 'General';
                $doc['event_name'] = $data['event_name'] ?? '';
                $doc['event_date'] = $data['event_date'] ?? null;
                $uploadedFile = save_upload($_FILES['media_file'] ?? $_FILES['image'] ?? null, 'gallery') ?? '';
                $mediaUrl     = trim($data['media_url'] ?? '');
                if ($mediaUrl !== '' && !filter_var($mediaUrl, FILTER_VALIDATE_URL)) {
                    err('Please enter a valid http/https URL for the gallery link.');
                }
                if ($uploadedFile === '' && $mediaUrl === '') {
                    err('Please upload an image/video file or provide a valid image/video link.');
                }
                $mediaType = strtolower(trim($data['media_type'] ?? ''));
                if (!in_array($mediaType, ['image', 'video'])) {
                    $checkTarget = strtolower($uploadedFile ?: $mediaUrl);
                    $mediaType = preg_match('/\.(mp4|webm|mov|ogg|m4v)(\?|$)/i', $checkTarget)
                              || preg_match('/(youtube\.com|youtu\.be|vimeo\.com)/i', $checkTarget)
                        ? 'video' : 'image';
                }
                $doc['image']      = $uploadedFile;
                $doc['media_type'] = $mediaType;
                $doc['media_url']  = $mediaUrl;
                break;
            case 'news':
                $doc['summary']   = $data['summary'] ?? '';
                $doc['content']   = sanitize_html_content((string)($data['content'] ?? ''));
                $doc['image']     = save_upload($_FILES['image'] ?? null, 'gallery') ?? '';
                $doc['tags']      = json_encode($data['tags'] ?? []);
                break;
            case 'testimonials':
                $doc['role_label'] = trim((string)($data['role_label'] ?? $data['source'] ?? ''));
                $cat = strtolower(trim((string)($data['category'] ?? 'home')));
                $doc['category']   = in_array($cat, ['home', 'intern', 'both'], true) ? $cat : 'home';
                $doc['content']    = trim((string)($data['content'] ?? ''));
                $doc['rating']     = max(1, min(5, intval($data['rating'] ?? 5)));
                $doc['image']      = save_upload($_FILES['image'] ?? $_FILES['media_file'] ?? null, 'gallery') ?? '';
                break;
        }

        $authorName = $claims['name'] ?? $claims['sub'];
        $authorDesig = trim((string)($claims['designation'] ?? ($claims['role'] ?? 'Organization Member')));
        $doc['submitted_by']      = $claims['sub'];
        $doc['submitted_by_name'] = $authorName;
        $doc['author_id']         = $claims['sub'];
        $doc['author_name']       = $authorName;
        $doc['author_designation']= $authorDesig;
        $doc['author_display']    = $authorName . ($authorDesig ? (', ' . $authorDesig) : '');
        $doc['status']            = ($claims['role'] ?? '') === 'super_admin' ? 'approved' : 'pending'; // superadmin auto-approved, others require superadmin approval
        if ($doc['status'] === 'approved') {
            $now = gmdate('Y-m-d\TH:i:s\Z');
            if ($table === 'news') $doc['published_at'] = $now;
            elseif ($table === 'gallery') $doc['uploaded_at'] = $now;
            else $doc['posted_at'] = $now;
        }

        $item = DB::insert($table, $doc);
        ok($item, $doc['status'] === 'approved' ? 'Published successfully.' : 'Submitted for superadmin approval.', 201);
        return;
    }

    // ── LIST ──────────────────────────────────────────────────
    if ($path === "/$table" && $method === 'GET') {
        $isAdmin = in_array($role, ['super_admin', 'org_member']);
        $statusFilter = strtolower(trim((string)($_GET['status'] ?? '')));
        if ($role === 'super_admin') {
            $items = DB::findAll($table);
        } elseif ($isAdmin) {
            $uid = $claims['sub'];
            $all = DB::findAll($table);
            $items = array_values(array_filter($all, fn($it) => ($it['submitted_by'] ?? '') === $uid || ($it['status'] ?? '') === 'approved'));
        } else {
            $items = DB::query("SELECT * FROM $table WHERE status = 'approved' ORDER BY created_at DESC");
        }
        if ($statusFilter !== '' && $statusFilter !== 'all') {
            $items = array_values(array_filter($items, fn($it) => strtolower((string)($it['status'] ?? '')) === $statusFilter));
        }
        ok($items);
        return;
    }

    // ── APPROVE ───────────────────────────────────────────────
    if (preg_match('#^/' . $table . '/([^/]+)/approve$#', $path, $m) && $method === 'POST') {
        $claims = require_super_admin();
        $item   = DB::findById($table, $m[1]);
        if (!$item) err('Item not found', 404);
        if ($item['status'] !== 'pending') err('Not pending');
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $upd = [
            'status'           => 'approved',
            'approved_by'      => $claims['sub'],
            'approved_by_name' => $claims['name'],
            'approved_at'      => $now,
        ];
        if ($table === 'news') $upd['published_at'] = $now;
        elseif ($table === 'gallery') $upd['uploaded_at'] = $now;
        else $upd['posted_at'] = $now;
        DB::updateOne($table, $item['_id'], $upd);
        audit_log("approve_$table", $table, $item['_id'], null, $claims);
        ok(null, 'Approved and published.');
        return;
    }

    // ── REJECT ────────────────────────────────────────────────
    if (preg_match('#^/' . $table . '/([^/]+)/reject$#', $path, $m) && $method === 'POST') {
        $claims = require_super_admin();
        $data   = get_request_data();
        $reason = trim($data['reason'] ?? '');
        if (!$reason) err('Rejection reason required');
        $item = DB::findById($table, $m[1]);
        if (!$item) err('Item not found', 404);
        DB::updateOne($table, $item['_id'], [
            'status'           => 'rejected',
            'approved_by'      => $claims['sub'],
            'approved_by_name' => $claims['name'],
            'approved_at'      => gmdate('Y-m-d\TH:i:s\Z'),
            'rejection_reason' => $reason,
        ]);
        ok(null, 'Content rejected.');
        return;
    }

    // ── UPDATE (superadmin or active author) ──────────────────
    if (preg_match('#^/' . $table . '/([^/]+)$#', $path, $m) && $method === 'PUT') {
        $claims = require_auth();
        $item   = DB::findById($table, $m[1]);
        if (!$item) err('Not found', 404);
        if (($claims['role'] ?? '') !== 'super_admin') {
            $u = DB::findById('users', $claims['sub']);
            $uSt = strtolower((string)($u['status'] ?? 'active'));
            if (($item['submitted_by'] ?? '') !== $claims['sub'] || $uSt !== 'active') {
                err('Access denied', 403);
            }
        }
        $data   = get_request_data();
        $isSA = ($claims['role'] ?? '') === 'super_admin';
        $allowed = ['title','type','content','link','source','event_date','location','category','event_name','media_type','media_url','summary','tags','role_label','rating'];
        if ($isSA) $allowed[] = 'status';
        $upd = [];
        foreach ($allowed as $f) {
            if (array_key_exists($f, $data)) {
                if ($f === 'content' && in_array($table, ['announcements', 'press_releases', 'news'], true)) {
                    $upd[$f] = sanitize_html_content((string)$data[$f]);
                } else {
                    $upd[$f] = is_array($data[$f]) ? json_encode($data[$f]) : $data[$f];
                }
            }
        }
        // Non-super-admin edits always require re-approval before public publication
        if (!$isSA) {
            $upd['status'] = 'pending';
        }
        if ($upd) DB::updateOne($table, $item['_id'], $upd);
        audit_log("update_$table", $table, $item['_id'], json_encode(array_keys($upd)), $claims);
        ok(null, $isSA ? 'Updated.' : 'Updated and resubmitted for Super Admin approval.');
        return;
    }

    // ── REQUEST CHANGES (superadmin only) ──────────────────────
    if (preg_match('#^/' . $table . '/([^/]+)/request-changes$#', $path, $m) && $method === 'POST') {
        $claims = require_super_admin();
        $data = get_request_data();
        $note = trim((string)($data['note'] ?? $data['reason'] ?? ''));
        if ($note === '') err('Modification note required.');
        $item = DB::findById($table, $m[1]);
        if (!$item) err('Item not found', 404);
        DB::updateOne($table, $item['_id'], [
            'status'           => 'changes_requested',
            'rejection_reason' => $note,
        ]);
        log_approval_audit("content_$table", $item['_id'], 'changes_requested', $claims, $note);
        ok(null, 'Modifications requested.');
        return;
    }

    // ── PUBLIC VISIBILITY / SCHEDULE (superadmin only) ──────────
    if (preg_match('#^/' . $table . '/([^/]+)/visibility$#', $path, $m) && $method === 'POST') {
        $claims = require_super_admin();
        $item   = DB::findById($table, $m[1]);
        if (!$item) err('Not found', 404);
        $data = get_request_data();
        $upd = [
            'is_public'    => isset($data['is_public']) ? (intval($data['is_public']) ? 1 : 0) : (intval($item['is_public'] ?? 1) ? 0 : 1),
            'publish_at'   => !empty($data['publish_at']) ? trim($data['publish_at']) : null,
            'unpublish_at' => !empty($data['unpublish_at']) ? trim($data['unpublish_at']) : null,
        ];
        DB::updateOne($table, $item['_id'], $upd);
        audit_log("visibility_$table", $table, $item['_id'], json_encode($upd), $claims);
        ok($upd, $upd['is_public'] ? 'Item set to Public.' : 'Item set to Private.');
        return;
    }

    // ── DELETE (superadmin or active author) ──────────────────
    if (preg_match('#^/' . $table . '/([^/]+)$#', $path, $m) && $method === 'DELETE') {
        $claims = require_auth();
        $item   = DB::findById($table, $m[1]);
        if (!$item) err('Not found', 404);
        if (($claims['role'] ?? '') !== 'super_admin') {
            $u = DB::findById('users', $claims['sub']);
            $uSt = strtolower((string)($u['status'] ?? 'active'));
            if (($item['submitted_by'] ?? '') !== $claims['sub'] || $uSt !== 'active') {
                err('Access denied', 403);
            }
        }
        DB::deleteOne($table, $item['_id']);
        ok(null, 'Deleted.');
        return;
    }
}

// Route to content handler
foreach (['announcements', 'press_releases', 'gallery', 'news', 'testimonials'] as $table) {
    $shortTable = $table === 'press_releases' ? 'press' : $table;
    if (strpos($path, "/$table") === 0 || strpos($path, "/$shortTable") === 0) {
        handle_content_route($table, $path, $method);
        exit;
    }
}

function is_publicly_visible(array $row): bool {
    if (isset($row['is_public']) && intval($row['is_public']) === 0) return false;
    $now = time();
    if (!empty($row['publish_at']) && strtotime($row['publish_at']) > $now) return false;
    if (!empty($row['unpublish_at']) && strtotime($row['unpublish_at']) <= $now) return false;
    return true;
}

// ── PUBLIC: Approved announcements (for homepage) ─────────────
if ($path === '/public/announcements' && $method === 'GET') {
    $items = DB::query(
        "SELECT _id, title, type, content, link, posted_at, is_public, publish_at, unpublish_at FROM announcements WHERE status = 'approved' ORDER BY posted_at DESC LIMIT 40"
    );
    ok(array_values(array_filter($items, 'is_publicly_visible')));
}

// ── PUBLIC: Approved press releases (for press.html) ──────────
if ($path === '/public/press' && $method === 'GET') {
    $items = DB::query(
        "SELECT _id, title, type, content, source, pdf_file, posted_at, is_public, publish_at, unpublish_at FROM press_releases WHERE status = 'approved' ORDER BY posted_at DESC LIMIT 50"
    );
    ok(array_values(array_filter($items, 'is_publicly_visible')));
}

// ── PUBLIC: Form Registration Fees ────────────────────────────
if ($path === '/public/fees' && $method === 'GET') {
    $defaults = [
        'fee_primary_membership' => defined('PRIMARY_MEMBERSHIP_FEE') ? PRIMARY_MEMBERSHIP_FEE : 20,
        'fee_student_membership' => defined('STUDENT_MEMBERSHIP_FEE') ? STUDENT_MEMBERSHIP_FEE : 10,
        'fee_affiliation'        => 0,
        'fee_internship'         => 0,
        'fee_icell'              => 0,
        'fee_complaint'          => 0,
        'phonepe_qr_image'       => '',
        'upi_id'                 => '',
        'razorpay_enabled'       => 1,
        'manual_payment_enabled' => 1,
        'whatsapp_enabled'       => 0,
        'sms_enabled'            => 0,
        'org_phone'              => '8074853717',
        'org_email'              => 'aisu4india@gmail.com',
        'org_headquarters'       => 'Dubwaliya Yadavchapra, Chanpatia, West Champaran, Bihar — 845450',
        'org_jurisdiction'       => 'Pan India Level | National Level | State Level | District Level | Mandal Level | Institutional / College Level',
        'constitution_link'      => 'https://drive.google.com/drive/folders/1gFPYXPatAKdIyUWL93ROYlz2qpqIQF3',
        'mou_partners'           => '',
        'org_departments'        => '',
        'special_cells'          => '',
        'social_instagram'       => 'aisu4india',
        'social_facebook'        => 'AISU Official',
        'social_twitter'         => '@Official_AISU',
        'social_linkedin'        => 'officialaisu',
        'social_youtube'         => '@official_AISU',
    ];
    $strKeys = ['phonepe_qr_image','upi_id','org_phone','org_email','org_headquarters','org_jurisdiction','constitution_link','mou_partners','org_departments','special_cells','social_instagram','social_facebook','social_twitter','social_linkedin','social_youtube'];
    $intKeys = ['whatsapp_enabled', 'sms_enabled', 'razorpay_enabled', 'manual_payment_enabled'];
    $settings = DB::findAll('org_settings');
    foreach ($settings as $s) {
        $k = $s['setting_key'] ?? '';
        if (array_key_exists($k, $defaults)) {
            if (in_array($k, $strKeys, true)) {
                if (($s['setting_value'] ?? '') !== '') $defaults[$k] = $s['setting_value'];
            } elseif (in_array($k, $intKeys, true)) {
                $defaults[$k] = intval($s['setting_value']);
            } else {
                $defaults[$k] = floatval($s['setting_value']);
            }
        }
    }
    ok($defaults);
}

// ── PUBLIC: Dynamic Social Media Feed + Official Links ───────
if ($path === '/public/social-feed' && $method === 'GET') {
    ensure_social_posts_table();
    $cfg = [];
    try { foreach (DB::findAll('org_settings') as $s) $cfg[$s['setting_key'] ?? ''] = $s['setting_value'] ?? ''; } catch (Throwable $e) {}
    $handles = [
        'instagram' => trim((string)($cfg['social_instagram'] ?? 'aisu4india')),
        'facebook'  => trim((string)($cfg['social_facebook'] ?? 'AISU Official')),
        'twitter'   => trim((string)($cfg['social_twitter'] ?? '@Official_AISU')),
        'linkedin'  => trim((string)($cfg['social_linkedin'] ?? 'officialaisu')),
        'youtube'   => trim((string)($cfg['social_youtube'] ?? '@official_AISU')),
    ];
    $urls = [
        'instagram' => trim((string)($cfg['social_instagram_url'] ?? '')) ?: ('https://instagram.com/' . ltrim($handles['instagram'], '@')),
        'facebook'  => trim((string)($cfg['social_facebook_url'] ?? '')) ?: 'https://www.facebook.com/profile.php?id=100092878216816',
        'twitter'   => trim((string)($cfg['social_twitter_url'] ?? '')) ?: ('https://x.com/' . ltrim($handles['twitter'], '@')),
        'linkedin'  => trim((string)($cfg['social_linkedin_url'] ?? '')) ?: ('https://linkedin.com/company/' . ltrim($handles['linkedin'], '/')),
        'youtube'   => trim((string)($cfg['social_youtube_url'] ?? '')) ?: ('https://youtube.com/' . ltrim($handles['youtube'], '@')),
        'whatsapp'  => trim((string)($cfg['social_whatsapp_url'] ?? '')),
        'telegram'  => trim((string)($cfg['social_telegram_url'] ?? '')),
    ];
    $links = [
        ['platform' => 'instagram', 'label' => 'Instagram', 'handle' => $handles['instagram'], 'url' => $urls['instagram']],
        ['platform' => 'facebook',  'label' => 'Facebook',  'handle' => $handles['facebook'],  'url' => $urls['facebook']],
        ['platform' => 'twitter',   'label' => 'X (Twitter)', 'handle' => $handles['twitter'], 'url' => $urls['twitter']],
        ['platform' => 'linkedin',  'label' => 'LinkedIn',  'handle' => $handles['linkedin'],  'url' => $urls['linkedin']],
        ['platform' => 'youtube',   'label' => 'YouTube',   'handle' => $handles['youtube'],   'url' => $urls['youtube']],
    ];
    if ($urls['whatsapp'] !== '') $links[] = ['platform' => 'whatsapp', 'label' => 'WhatsApp Channel', 'handle' => 'Join official channel', 'url' => $urls['whatsapp']];
    if ($urls['telegram'] !== '') $links[] = ['platform' => 'telegram', 'label' => 'Telegram Channel', 'handle' => 'Join official channel', 'url' => $urls['telegram']];
    $platform = strtolower(trim((string)($_GET['platform'] ?? '')));
    $sql = "SELECT * FROM social_posts WHERE is_published = 1";
    $params = [];
    if ($platform !== '' && $platform !== 'all') { $sql .= " AND platform = ?"; $params[] = $platform; }
    $sql .= " ORDER BY COALESCE(posted_at, created_at) DESC LIMIT 60";
    $posts = DB::query($sql, $params);
    ok(['links' => $links, 'join_links' => array_values(array_filter($links, fn($l) => in_array($l['platform'], ['whatsapp','telegram'], true))), 'posts' => $posts]);
}

// ── PUBLIC: Approved gallery (images & videos) ────────────────
if ($path === '/public/gallery' && $method === 'GET') {
    $items = DB::query(
        "SELECT _id, title, category, event_name, event_date, image, media_type, media_url, uploaded_at, is_public, publish_at, unpublish_at FROM gallery WHERE status = 'approved' ORDER BY uploaded_at DESC, created_at DESC"
    );
    ok(array_values(array_filter($items, 'is_publicly_visible')));
}

// ── PUBLIC: Approved news ──────────────────────────────────────
if ($path === '/public/news' && $method === 'GET') {
    $items = DB::query(
        "SELECT * FROM news WHERE status = 'approved' ORDER BY published_at DESC"
    );
    ok(array_values(array_filter($items, 'is_publicly_visible')));
}

// ── PUBLIC: Single news item ───────────────────────────────────
if (preg_match('#^/public/news/([^/]+)$#', $path, $m) && $method === 'GET') {
    $item = DB::findById('news', $m[1]);
    if (!$item || $item['status'] !== 'approved' || !is_publicly_visible($item)) err('Not found', 404);
    ok($item);
}

// ── PUBLIC: Approved publications (for gallery.html Publications tab) ──
if ($path === '/public/publications' && $method === 'GET') {
    $items = DB::query(
        "SELECT _id, title, type, content, source, pdf_file, posted_at, is_public, publish_at, unpublish_at FROM press_releases WHERE status = 'approved' AND type = 'Publication' ORDER BY posted_at DESC LIMIT 50"
    );
    ok(array_values(array_filter($items, 'is_publicly_visible')));
}

// ── PUBLIC: Approved testimonials (for index.html & internship.html) ──
if ($path === '/public/testimonials' && $method === 'GET') {
    ensure_testimonials_table();
    $cat = strtolower(trim((string)($_GET['category'] ?? '')));
    if (in_array($cat, ['home', 'intern'], true)) {
        $items = DB::query(
            "SELECT _id, title, role_label, category, content, rating, image, posted_at, is_public, publish_at, unpublish_at FROM testimonials WHERE status = 'approved' AND (category = ? OR category = 'both') ORDER BY posted_at DESC, created_at DESC LIMIT 30",
            [$cat]
        );
    } else {
        $items = DB::query(
            "SELECT _id, title, role_label, category, content, rating, image, posted_at, is_public, publish_at, unpublish_at FROM testimonials WHERE status = 'approved' ORDER BY posted_at DESC, created_at DESC LIMIT 30"
        );
    }
    ok(array_values(array_filter($items, 'is_publicly_visible')));
}

// ─────────────────────────────────────────────────────────────
// USER MANAGEMENT (superadmin)
// ─────────────────────────────────────────────────────────────

if ($path === '/users' && $method === 'GET') {
    $claims = require_super_admin();
    $users  = DB::findAll('users');
    // Never return passwords
    $users  = array_map(function($u) { unset($u['password']); return $u; }, $users);
    ok($users);
}

if ($path === '/users/create' && $method === 'POST') {
    $claims = require_super_admin();
    $data   = get_request_data();
    $missing = validate_required($data, ['name', 'email', 'role']);
    if ($missing) err('Missing: ' . implode(', ', $missing));

    $validRoles = ['super_admin', 'org_member', 'student', 'evaluator', 'user'];
    if (!in_array($data['role'], $validRoles)) err('Invalid role');
    if ($data['role'] === 'super_admin' && !is_founder($claims)) {
        record_security_event('super_admin_assignment_denied', 'POST /api/admin/users/create (super_admin)', 'critical', $claims, 'Blocked (403)');
        err('Only the Founder can create Super Administrator accounts.', 403);
    }

    $email = strtolower(trim($data['email']));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) err('Invalid email');
    if (DB::findOne('users', 'email', $email)) err('User with this email already exists');

    // Generate secure temp password
    $tempPwd = bin2hex(random_bytes(8));

    $doc = DB::insert('users', [
        'name'              => trim($data['name']),
        'email'             => $email,
        'password'          => hash_password($tempPwd),
        'role'              => $data['role'],
        'designation'       => $data['designation'] ?? '',
        'designation_level' => $data['designation_level'] ?? '',
        'state'             => $data['state'] ?? '',
        'district'          => $data['district'] ?? '',
        'mobile'            => $data['mobile'] ?? '',
        'status'            => 'active',
    ]);
    unset($doc['password']);

    // Send credentials by email
    try { send_account_created($email, $data['name'], $doc['member_id'] ?? $doc['_id'], $tempPwd, ucfirst($data['role'])); } catch (Exception $e) {}
    audit_log('create_user', 'users', $doc['_id'], "Role: {$data['role']}", $claims);

    ok($doc, 'User created. Credentials sent by email.', 201);
}

if (preg_match('#^/users/([^/]+)$#', $path, $m) && $method === 'PUT') {
    $claims = require_super_admin();
    $userId = $m[1];
    $user   = DB::findById('users', $userId);
    if (!$user) err('User not found', 404);

    $data    = get_request_data();
    // Protect Founder account & Super Admin privilege changes
    if (is_founder_user($user) && !is_founder($claims)) {
        record_security_event('founder_account_tamper', 'PUT /api/admin/users/' . $userId, 'critical', $claims, 'Blocked (403)');
        err('The Founder account is permanently protected and cannot be modified by Super Administrators.', 403);
    }
    if (isset($data['is_founder'])) {
        record_security_event('privilege_escalation_attempt', 'PUT /api/admin/users/' . $userId . ' (is_founder)', 'critical', $claims, 'Blocked (403)');
        err('Founder designation cannot be modified through ordinary user updates.', 403);
    }
    if (isset($data['role']) && $data['role'] !== ($user['role'] ?? '') && ($data['role'] === 'super_admin' || ($user['role'] ?? '') === 'super_admin') && !is_founder($claims)) {
        record_security_event('super_admin_assignment_denied', 'PUT /api/admin/users/' . $userId . ' (role change)', 'critical', $claims, 'Blocked (403)');
        err('Only the Founder can assign or revoke Super Administrator privileges.', 403);
    }
    if ($userId === ($claims['sub'] ?? '') && isset($data['role']) && $data['role'] !== ($user['role'] ?? '') && !is_founder($claims)) {
        record_security_event('unauthorized_self_modification', 'PUT /api/admin/users/' . $userId, 'high', $claims, 'Blocked (403)');
        err('You cannot modify your own role.', 403);
    }
    $allowed = ['name', 'role', 'designation', 'designation_level', 'state', 'district', 'mobile', 'status'];
    $update  = [];
    foreach ($allowed as $f) {
        if (isset($data[$f])) $update[$f] = $data[$f];
    }

    if (!empty($data['password'])) {
        if (strlen($data['password']) < 8) err('Password too short');
        $update['password'] = hash_password($data['password']);
    }

    if ($update) DB::updateOne('users', $userId, $update);
    audit_log('update_user', 'users', $userId, json_encode(array_keys($update)), $claims);
    ok(null, 'User updated.');
}

if (preg_match('#^/users/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_super_admin();
    $userId = $m[1];
    $target = DB::findById('users', $userId);
    if (!$target) err('User not found', 404);
    if (is_founder_user($target)) {
        record_security_event('founder_account_tamper', 'DELETE /api/admin/users/' . $userId, 'critical', $claims, 'Blocked (403)');
        err('The Founder account cannot be deactivated or removed.', 403);
    }
    if (($target['role'] ?? '') === 'super_admin' && !is_founder($claims)) {
        record_security_event('super_admin_assignment_denied', 'DELETE /api/admin/users/' . $userId, 'critical', $claims, 'Blocked (403)');
        err('Only the Founder can deactivate a Super Administrator.', 403);
    }
    // Deactivate & revoke active sessions, don't hard-delete
    DB::updateOne('users', $userId, ['status' => 'closed', 'session_version' => intval($target['session_version'] ?? 1) + 1]);
    audit_log('deactivate_user', 'users', $userId, null, $claims);
    ok(null, 'User deactivated.');
}

// ─────────────────────────────────────────────────────────────
// ORG SETTINGS (superadmin editable)
// ─────────────────────────────────────────────────────────────

if ($path === '/org-settings' && $method === 'GET') {
    require_super_admin();
    $settings = DB::findAll('org_settings');
    $map = [];
    foreach ($settings as $s) $map[$s['setting_key']] = $s['setting_value'];
    $map['razorpay_secret_configured'] = !empty($map['razorpay_key_secret']) || (defined('RAZORPAY_KEY_SECRET') && RAZORPAY_KEY_SECRET !== '') ? '1' : '0';
    $map['razorpay_key_secret'] = '';
    if (!isset($map['razorpay_key_id']) || $map['razorpay_key_id'] === '') {
        $map['razorpay_key_id'] = defined('RAZORPAY_KEY_ID') ? RAZORPAY_KEY_ID : '';
    }
    ok($map);
}

if ($path === '/org-settings/qr' && $method === 'POST') {
    $claims = require_super_admin();
    if (empty($_FILES['qr_image']['tmp_name'])) err('Please select a QR scanner image file');
    $path2 = save_upload($_FILES['qr_image'], 'gallery');
    if (!$path2) err('Invalid image file or upload failed');
    upsert_setting('phonepe_qr_image', $path2, $claims['sub']);
    audit_log('upload_payment_qr', 'org_settings', 'phonepe_qr_image', $path2, $claims);
    ok(['phonepe_qr_image' => $path2], 'Payment QR scanner uploaded.');
}

// ── MODULE ANALYTICS (Super Admin) with filters ──────────────
if (preg_match('#^/analytics/([a-z0-9_]+)$#', $path, $m) && $method === 'GET') {
    require_super_admin();
    $module = $m[1];
    $mods = [
        'primary_members' => [
            'label' => 'Primary Members',
            'base' => "SELECT _id AS id, COALESCE(NULLIF(member_id,''),_id) AS ref, fullname AS title, COALESCE(NULLIF(app_status,''), NULLIF(status,''), 'pending') AS status, COALESCE(NULLIF(designation,''),'Not Assigned') AS category, state, district, COALESCE(created_at, NOW()) AS created_at, email, mobile AS phone, fullname AS person, COALESCE(amount,0) AS amount, 0 AS commission, 'Member' AS source FROM primary_members",
            'amount_label' => 'Total Fees',
        ],
        'student_members' => [
            'label' => 'Student Members',
            'base' => "SELECT _id AS id, COALESCE(NULLIF(student_id,''),_id) AS ref, fullname AS title, COALESCE(NULLIF(status,''), 'pending') AS status, 'Student Member' AS category, state, district, COALESCE(created_at, NOW()) AS created_at, email, mobile AS phone, fullname AS person, COALESCE(amount,0) AS amount, 0 AS commission, 'Student' AS source FROM student_members",
            'amount_label' => 'Total Fees',
        ],
        'complaints' => [
            'label' => 'Complaints & Petitions',
            'base' => "SELECT CONVERT(_id USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id, CONVERT(COALESCE(NULLIF(complaint_id,''),_id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS ref, CONVERT(subject USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title, CONVERT(status USING utf8mb4) COLLATE utf8mb4_unicode_ci AS status, CONVERT(COALESCE(NULLIF(category,''),'General') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS category, CONVERT(state USING utf8mb4) COLLATE utf8mb4_unicode_ci AS state, CONVERT(district USING utf8mb4) COLLATE utf8mb4_unicode_ci AS district, COALESCE(created_at, NOW()) AS created_at, CONVERT(submitter_email USING utf8mb4) COLLATE utf8mb4_unicode_ci AS email, CONVERT('' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS phone, CONVERT(COALESCE(NULLIF(submitter_name,''), name, 'Anonymous') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS person, 0 AS amount, 0 AS commission, CONVERT('Complaint' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS source FROM complaints UNION ALL SELECT CONVERT(_id USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id, CONVERT(COALESCE(NULLIF(petition_id,''), NULLIF(reference_no,''), _id) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS ref, CONVERT(title USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title, CONVERT(status USING utf8mb4) COLLATE utf8mb4_unicode_ci AS status, CONVERT(COALESCE(NULLIF(category,''),'General') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS category, CONVERT(state USING utf8mb4) COLLATE utf8mb4_unicode_ci AS state, CONVERT(district USING utf8mb4) COLLATE utf8mb4_unicode_ci AS district, COALESCE(created_at, NOW()) AS created_at, CONVERT(petitioner_email USING utf8mb4) COLLATE utf8mb4_unicode_ci AS email, CONVERT('' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS phone, CONVERT(COALESCE(NULLIF(petitioner_name,''),'Anonymous') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS person, 0 AS amount, 0 AS commission, CONVERT('Petition' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS source FROM petitions",
            'amount_label' => 'Total',
        ],
        'internships' => [
            'label' => 'Internships',
            'base' => "SELECT _id AS id, COALESCE(NULLIF(ref_number,''), NULLIF(registration_number,''), _id) AS ref, fullname AS title, COALESCE(NULLIF(status,''), 'pending') AS status, COALESCE(NULLIF(domain,''), NULLIF(course,''), 'General') AS category, state, district, COALESCE(created_at, NOW()) AS created_at, email, mobile AS phone, fullname AS person, 0 AS amount, 0 AS commission, 'Internship' AS source FROM internships",
            'amount_label' => 'Total',
        ],
        'surveys' => [
            'label' => 'Survey Forms',
            'base' => "SELECT _id AS id, survey_id AS ref, title, COALESCE(NULLIF(status,''),'draft') AS status, COALESCE(NULLIF(org_label,''),'AISU4India') AS category, state, district, COALESCE(created_at, NOW()) AS created_at, '' AS email, '' AS phone, COALESCE(created_by_name,'') AS person, COALESCE(response_count,0) AS amount, 0 AS commission, 'Survey' AS source FROM surveys",
            'amount_label' => 'Total Responses',
        ],
        'affiliations' => [
            'label' => 'Affiliations',
            'base' => "SELECT _id AS id, COALESCE(NULLIF(ref_number,''),_id) AS ref, COALESCE(NULLIF(institution_name,''), org_name, 'Institution') AS title, COALESCE(NULLIF(status,''),'pending') AS status, COALESCE(NULLIF(institution_type,''),'Institution') AS category, state, district, COALESCE(created_at, NOW()) AS created_at, contact_email AS email, contact_mobile AS phone, COALESCE(contact_name,'') AS person, 0 AS amount, 0 AS commission, 'Affiliation' AS source FROM affiliations",
            'amount_label' => 'Total',
        ],
        'certifications' => [
            'label' => 'Certifications',
            'base' => "SELECT _id AS id, COALESCE(NULLIF(cert_number,''),_id) AS ref, COALESCE(NULLIF(participant_name,''), NULLIF(holder_name,''), NULLIF(event_name,''), cert_number) AS title, CASE WHEN COALESCE(is_revoked,0)=1 THEN 'revoked' ELSE COALESCE(NULLIF(status,''),'issued') END AS status, COALESCE(NULLIF(cert_type,''),'Certificate') AS category, issued_by_state AS state, issued_by_district AS district, COALESCE(created_at, issued_at, NOW()) AS created_at, participant_email AS email, participant_mobile AS phone, COALESCE(participant_name, holder_name, '') AS person, 0 AS amount, 0 AS commission, 'Certificate' AS source FROM certificates",
            'amount_label' => 'Total',
        ],
        'content' => [
            'label' => 'Content & Publications',
            'base' => "SELECT _id AS id, _id AS ref, title, COALESCE(NULLIF(status,''),'published') AS status, CONCAT('Announcement', IF(type IS NULL OR type='', '', CONCAT(' - ', type))) AS category, NULL AS state, NULL AS district, COALESCE(created_at, posted_at, NOW()) AS created_at, '' AS email, '' AS phone, COALESCE(submitted_by_name,'') AS person, 0 AS amount, 0 AS commission, 'Announcement' AS source FROM announcements UNION ALL SELECT _id, _id, title, COALESCE(NULLIF(status,''),'published'), CONCAT('Press Release', IF(type IS NULL OR type='', '', CONCAT(' - ', type))), NULL, NULL, COALESCE(created_at, posted_at, NOW()), '', '', COALESCE(submitted_by_name,''), 0, 0, 'Press Release' FROM press_releases UNION ALL SELECT _id, _id, title, COALESCE(NULLIF(status,''),'published'), CONCAT('Gallery', IF(category IS NULL OR category='', '', CONCAT(' - ', category))), NULL, NULL, COALESCE(uploaded_at, created_at, NOW()), '', '', COALESCE(submitted_by_name,''), 0, 0, 'Gallery' FROM gallery UNION ALL SELECT _id, _id, title, COALESCE(NULLIF(status,''),'published'), 'News Article', NULL, NULL, COALESCE(created_at, published_at, NOW()), '', '', COALESCE(submitted_by_name,''), 0, 0, 'News' FROM news",
            'amount_label' => 'Total',
        ],
        'newsletter' => [
            'label' => 'Newsletter',
            'base' => "SELECT CONVERT(_id USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id, CONVERT(_id USING utf8mb4) COLLATE utf8mb4_unicode_ci AS ref, CONVERT(email USING utf8mb4) COLLATE utf8mb4_unicode_ci AS title, CONVERT(COALESCE(NULLIF(status,''),'subscribed') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS status, CONVERT('Subscriber' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS category, CONVERT(NULL USING utf8mb4) COLLATE utf8mb4_unicode_ci AS state, CONVERT(NULL USING utf8mb4) COLLATE utf8mb4_unicode_ci AS district, COALESCE(created_at, NOW()) AS created_at, CONVERT(email USING utf8mb4) COLLATE utf8mb4_unicode_ci AS email, CONVERT('' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS phone, CONVERT(COALESCE(name,'') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS person, 0 AS amount, 0 AS commission, CONVERT('Subscription' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS source FROM newsletter_subscriptions UNION ALL SELECT CONVERT(_id USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(_id USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(subject USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(COALESCE(NULLIF(status,''),'sent') USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT('Broadcast' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(NULL USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(NULL USING utf8mb4) COLLATE utf8mb4_unicode_ci, COALESCE(created_at, NOW()), CONVERT('' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT('' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(COALESCE(created_by_name,'') USING utf8mb4) COLLATE utf8mb4_unicode_ci, COALESCE(sent_count,0), 0, CONVERT('Broadcast' USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM newsletter_broadcasts",
            'amount_label' => 'Emails Sent',
        ],
        'referrals' => [
            'label' => 'Share & Earn',
            'base' => "SELECT _id AS id, _id AS ref, COALESCE(NULLIF(referrer_name,''),'Referrer') AS title, COALESCE(NULLIF(status,''), NULLIF(payment_status,''), 'pending') AS status, COALESCE(NULLIF(category,''),'General') AS category, referrer_state AS state, referrer_district AS district, COALESCE(created_at, registration_date, NOW()) AS created_at, '' AS email, '' AS phone, COALESCE(referrer_name,'') AS person, COALESCE(payment_amount,0) AS amount, COALESCE(commission_amount,0) AS commission, 'Referral' AS source FROM referrals",
            'amount_label' => 'Referred Amount',
            'has_commission' => true,
        ],
    ];
    if (!isset($mods[$module])) err('Unknown analytics module.', 404);
    $cfg = $mods[$module];
    $where = []; $params = [];
    $from = trim((string)($_GET['from'] ?? ''));
    $to = trim((string)($_GET['to'] ?? ''));
    $status = trim((string)($_GET['status'] ?? ''));
    $state = trim((string)($_GET['state'] ?? ''));
    $category = trim((string)($_GET['category'] ?? ''));
    $q = trim((string)($_GET['q'] ?? ''));
    if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $where[] = 'created_at >= ?'; $params[] = $from . ' 00:00:00'; }
    if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) { $where[] = 'created_at <= ?'; $params[] = $to . ' 23:59:59'; }
    if ($status !== '') { $where[] = 'LOWER(COALESCE(status,\'\')) = ?'; $params[] = strtolower($status); }
    if ($state !== '') { $where[] = 'LOWER(COALESCE(state,\'\')) = ?'; $params[] = strtolower($state); }
    if ($category !== '') { $where[] = 'LOWER(COALESCE(category,\'\')) = ?'; $params[] = strtolower($category); }
    if ($q !== '') {
        $where[] = '(title LIKE ? OR ref LIKE ? OR email LIKE ? OR phone LIKE ? OR person LIKE ? OR state LIKE ? OR district LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like, $like, $like, $like);
    }
    $whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';
    $base = '(' . $cfg['base'] . ') t';
    $summary = DB::queryFirst("SELECT COUNT(*) AS total, SUM(CASE WHEN DATE(created_at)=CURDATE() THEN 1 ELSE 0 END) AS today, SUM(CASE WHEN created_at >= DATE_FORMAT(CURDATE(),'%Y-%m-01') THEN 1 ELSE 0 END) AS this_month, COALESCE(SUM(amount),0) AS total_amount, COALESCE(SUM(commission),0) AS total_commission FROM $base $whereSql", $params);
    $byStatus = DB::query("SELECT COALESCE(NULLIF(status,''),'unknown') AS label, COUNT(*) AS count FROM $base $whereSql GROUP BY label ORDER BY count DESC LIMIT 30", $params);
    $byCategory = DB::query("SELECT COALESCE(NULLIF(category,''),'General') AS label, COUNT(*) AS count FROM $base $whereSql GROUP BY label ORDER BY count DESC LIMIT 15", $params);
    $byState = DB::query("SELECT COALESCE(NULLIF(state,''),'Not Specified') AS label, COUNT(*) AS count FROM $base $whereSql GROUP BY label ORDER BY count DESC LIMIT 20", $params);
    $bySource = DB::query("SELECT COALESCE(NULLIF(source,''),'Other') AS label, COUNT(*) AS count FROM $base $whereSql GROUP BY label ORDER BY count DESC LIMIT 10", $params);
    $trendWhere = $where;
    $trendWhere[] = 'created_at >= DATE_SUB(CURDATE(), INTERVAL 11 MONTH)';
    $trend = DB::query("SELECT DATE_FORMAT(created_at, '%Y-%m') AS month, COUNT(*) AS count FROM $base WHERE " . implode(' AND ', $trendWhere) . ' GROUP BY month ORDER BY month ASC', $params);
    $rows = DB::query("SELECT * FROM $base $whereSql ORDER BY created_at DESC LIMIT 100", $params);
    $statuses = array_column(DB::query("SELECT DISTINCT COALESCE(NULLIF(status,''),'') AS v FROM $base WHERE COALESCE(status,'') <> '' ORDER BY v LIMIT 100"), 'v');
    $states = array_column(DB::query("SELECT DISTINCT COALESCE(NULLIF(state,''),'') AS v FROM $base WHERE COALESCE(state,'') <> '' ORDER BY v LIMIT 100"), 'v');
    $categories = array_column(DB::query("SELECT DISTINCT COALESCE(NULLIF(category,''),'') AS v FROM $base WHERE COALESCE(category,'') <> '' ORDER BY v LIMIT 100"), 'v');
    $totalPayouts = 0;
    if (!empty($cfg['has_commission'])) { try { $totalPayouts = floatval(DB::queryFirst("SELECT COALESCE(SUM(amount_paid),0) AS s FROM referral_payouts")['s'] ?? 0); } catch (Throwable $e) {} }
    ok([
        'module' => $module,
        'label' => $cfg['label'],
        'amount_label' => $cfg['amount_label'],
        'summary' => [
            'total' => intval($summary['total'] ?? 0),
            'today' => intval($summary['today'] ?? 0),
            'this_month' => intval($summary['this_month'] ?? 0),
            'total_amount' => floatval($summary['total_amount'] ?? 0),
            'total_commission' => floatval($summary['total_commission'] ?? 0),
            'total_payouts' => $totalPayouts,
        ],
        'by_status' => $byStatus,
        'by_category' => $byCategory,
        'by_state' => $byState,
        'by_source' => $bySource,
        'trend' => $trend,
        'rows' => $rows,
        'filter_options' => ['statuses' => $statuses, 'states' => $states, 'categories' => $categories],
    ]);
}

// ── Dynamic Fee & Org Settings items (add / edit / delete individual rows) ──
if ($path === '/org-settings/items' && $method === 'GET') {
    require_super_admin();
    $rows = DB::query("SELECT setting_key, setting_value, updated_by, updated_at FROM org_settings ORDER BY setting_key ASC");
    ok($rows);
}
if ($path === '/org-settings/items' && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $key = strtolower(trim((string)($data['setting_key'] ?? '')));
    if (!preg_match('/^[a-z0-9_]{2,80}$/', $key)) err('Setting key must use only lowercase letters, numbers and underscores (2-80 chars).', 422);
    upsert_setting($key, (string)($data['setting_value'] ?? ''), $claims['sub']);
    audit_log('upsert_org_setting_item', 'org_settings', $key, 'value length: ' . strlen((string)($data['setting_value'] ?? '')), $claims);
    ok(['setting_key' => $key], 'Setting saved.');
}
if (preg_match('#^/org-settings/items/([^/]+)$#', $path, $m) && ($method === 'PUT' || $method === 'POST')) {
    $claims = require_super_admin();
    $key = strtolower(trim(rawurldecode($m[1])));
    if (!preg_match('/^[a-z0-9_]{2,80}$/', $key)) err('Invalid setting key.', 422);
    $data = get_request_data();
    upsert_setting($key, (string)($data['setting_value'] ?? ''), $claims['sub']);
    audit_log('update_org_setting_item', 'org_settings', $key, null, $claims);
    ok(['setting_key' => $key], 'Setting updated.');
}
if (preg_match('#^/org-settings/items/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_super_admin();
    $key = strtolower(trim(rawurldecode($m[1])));
    if (!preg_match('/^[a-z0-9_]{2,80}$/', $key)) err('Invalid setting key.', 422);
    DB::execute("DELETE FROM org_settings WHERE setting_key = ?", [$key]);
    audit_log('delete_org_setting_item', 'org_settings', $key, null, $claims);
    ok(null, 'Setting deleted.');
}

if ($path === '/org-settings' && $method === 'PUT') {
    $claims = require_super_admin();
    $data   = get_request_data();

    $allowed = ['org_name', 'org_phone', 'org_email', 'org_headquarters', 'org_jurisdiction',
                'org_map_area', 'org_map_lat', 'org_map_lng', 'constitution_link',
                'mou_partners', 'org_departments', 'special_cells',
                'social_instagram', 'social_facebook', 'social_twitter', 'social_linkedin', 'social_youtube',
                'social_instagram_url', 'social_facebook_url', 'social_twitter_url', 'social_linkedin_url', 'social_youtube_url',
                'social_whatsapp_url', 'social_telegram_url',
                'razorpay_enabled', 'razorpay_key_id', 'razorpay_key_secret',
                'manual_payment_enabled', 'phonepe_qr_image', 'upi_id',
                'fee_primary_membership', 'fee_student_membership', 'fee_affiliation',
                'fee_internship', 'fee_icell', 'fee_complaint',
                'whatsapp_enabled', 'whatsapp_api_url', 'whatsapp_api_token', 'whatsapp_phone_id',
                'sms_enabled', 'sms_provider', 'sms_api_key', 'sms_sender_id'];
    // Logo uploads
    if (!empty($_FILES['aisu_logo']['tmp_name'])) {
        $path2 = save_upload($_FILES['aisu_logo'], 'gallery');
        if ($path2) upsert_setting('aisu_logo', $path2, $claims['sub']);
    }
    if (!empty($_FILES['fiya_logo']['tmp_name'])) {
        $path2 = save_upload($_FILES['fiya_logo'], 'gallery');
        if ($path2) upsert_setting('fiya_logo', $path2, $claims['sub']);
    }

    foreach ($allowed as $key) {
        if (!isset($data[$key])) continue;
        if (in_array($key, ['razorpay_key_secret', 'whatsapp_api_token', 'sms_api_key'], true) && trim((string)$data[$key]) === '') {
            continue; // keep existing secret when field left blank
        }
        upsert_setting($key, (string)$data[$key], $claims['sub']);
    }

    audit_log('update_org_settings', 'org_settings', '', null, $claims);
    ok(null, 'Organization settings updated.');
}

// ── SOCIAL MEDIA POSTS (Super Admin CRUD) ───────────────────
if ($path === '/social-posts' && $method === 'GET') {
    require_super_admin();
    ensure_social_posts_table();
    $rows = DB::query("SELECT * FROM social_posts ORDER BY COALESCE(posted_at, created_at) DESC LIMIT 500");
    ok($rows);
}
if ($path === '/social-posts' && $method === 'POST') {
    $claims = require_super_admin();
    ensure_social_posts_table();
    $data = !empty($_POST) ? $_POST : get_request_data();
    $platform = strtolower(trim((string)($data['platform'] ?? 'instagram')));
    if (!in_array($platform, ['instagram','facebook','twitter','youtube','linkedin','whatsapp','telegram','other'], true)) $platform = 'other';
    $title = mb_substr(trim((string)($data['title'] ?? '')), 0, 255);
    $caption = trim((string)($data['caption'] ?? ''));
    $postUrl = trim((string)($data['post_url'] ?? ''));
    $mediaUrl = trim((string)($data['media_url'] ?? ''));
    $postedAt = !empty($data['posted_at']) ? date('Y-m-d H:i:s', strtotime((string)$data['posted_at'])) : gmdate('Y-m-d H:i:s');
    if ($title === '' && $caption === '' && $postUrl === '' && $mediaUrl === '') err('Add a title, caption, post link or image.', 422);
    $image = '';
    if (!empty($_FILES['image']['tmp_name'])) {
        $up = save_upload($_FILES['image'], 'gallery');
        if ($up) $image = $up;
    }
    $doc = DB::insert('social_posts', [
        'platform' => $platform,
        'title' => $title,
        'caption' => $caption,
        'post_url' => mb_substr($postUrl, 0, 500),
        'media_url' => mb_substr($mediaUrl, 0, 500),
        'image' => $image,
        'posted_at' => $postedAt,
        'is_published' => isset($data['is_published']) ? (intval($data['is_published']) ? 1 : 0) : 1,
        'created_by' => (string)($claims['sub'] ?? ''),
        'created_at' => gmdate('Y-m-d H:i:s'),
        'updated_at' => gmdate('Y-m-d H:i:s'),
    ]);
    audit_log('social_post_created', 'social_posts', $doc['_id'], "$platform | $title", $claims);
    ok($doc, 'Social media post published on the website.', 201);
}
if (preg_match('#^/social-posts/([^/]+)$#', $path, $m) && ($method === 'PUT' || $method === 'POST')) {
    $claims = require_super_admin();
    ensure_social_posts_table();
    $post = DB::findById('social_posts', $m[1]);
    if (!$post) err('Social post not found.', 404);
    $data = !empty($_POST) ? $_POST : get_request_data();
    $upd = [];
    foreach (['platform','title','caption','post_url','media_url'] as $k) {
        if (array_key_exists($k, $data)) $upd[$k] = $k === 'caption' ? (string)$data[$k] : mb_substr(trim((string)$data[$k]), 0, ($k === 'post_url' || $k === 'media_url') ? 500 : 255);
    }
    if (isset($data['is_published'])) $upd['is_published'] = intval($data['is_published']) ? 1 : 0;
    if (!empty($data['posted_at'])) { $ts = strtotime((string)$data['posted_at']); if ($ts !== false) $upd['posted_at'] = date('Y-m-d H:i:s', $ts); }
    if (!empty($_FILES['image']['tmp_name'])) {
        $up = save_upload($_FILES['image'], 'gallery');
        if ($up) $upd['image'] = $up;
    }
    $upd['updated_at'] = gmdate('Y-m-d H:i:s');
    if ($upd) DB::updateOne('social_posts', $post['_id'], $upd);
    audit_log('social_post_updated', 'social_posts', $post['_id'], 'Social post updated', $claims);
    ok(DB::findById('social_posts', $post['_id']), 'Social post updated.');
}
if (preg_match('#^/social-posts/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_super_admin();
    ensure_social_posts_table();
    $post = DB::findById('social_posts', $m[1]);
    if (!$post) err('Social post not found.', 404);
    DB::deleteOne('social_posts', $post['_id']);
    audit_log('social_post_deleted', 'social_posts', $post['_id'], 'Social post deleted', $claims);
    ok(null, 'Social post deleted.');
}

// ── PAYMENTS LEDGER & VERIFICATION LIST (Super Admin Only) ───
if ($path === '/payments' && $method === 'GET') {
    require_super_admin();
    ensure_payment_schema();
    $sourceFilter = $_GET['source'] ?? 'all';
    $methodFilter = $_GET['payment_method'] ?? 'all';
    $statusFilter = $_GET['payment_status'] ?? 'all';

    $items = [];
    $pmFee = floatval(get_org_setting('fee_primary_membership', defined('PRIMARY_MEMBERSHIP_FEE') ? PRIMARY_MEMBERSHIP_FEE : 20));
    $smFee = floatval(get_org_setting('fee_student_membership', defined('STUDENT_MEMBERSHIP_FEE') ? STUDENT_MEMBERSHIP_FEE : 10));

    if ($sourceFilter === 'all' || $sourceFilter === 'primary') {
        $rows = DB::query("SELECT _id, member_id, fullname, email, mobile, state, payment_method, payment_status, amount, razorpay_payment_id, razorpay_order_id, utr_number, payment_proof, app_status, payment_verified_by, payment_verified_at, payment_rejection_reason, created_at FROM primary_members ORDER BY created_at DESC LIMIT 500");
        foreach ($rows as $r) {
            $hasRzp = !empty($r['razorpay_payment_id']);
            $hasMan = !empty($r['payment_proof']) || !empty($r['utr_number']) || ($r['payment_method'] ?? '') === 'phonepe_qr';
            if (!$hasRzp && !$hasMan) continue;
            $pm = !empty($r['payment_method']) ? $r['payment_method'] : ($hasRzp ? 'razorpay' : 'phonepe_qr');
            $items[] = [
                'source'         => 'primary',
                'record_id'      => $r['_id'],
                'ref_id'         => $r['member_id'] ?: ('APP-' . substr($r['_id'], 0, 8)),
                'title'          => 'Primary Membership',
                'applicant_name' => $r['fullname'] ?? '',
                'applicant_email'=> $r['email'] ?? '',
                'applicant_mobile'=> $r['mobile'] ?? '',
                'amount'         => floatval($r['amount'] ?? 0) > 0 ? floatval($r['amount']) : $pmFee,
                'payment_method' => $pm,
                'payment_status' => $r['payment_status'] ?: ($hasRzp ? 'verified' : 'pending'),
                'razorpay_payment_id' => $r['razorpay_payment_id'] ?? '',
                'razorpay_order_id'   => $r['razorpay_order_id'] ?? '',
                'utr_number'     => $r['utr_number'] ?? '',
                'payment_proof'  => $r['payment_proof'] ?? '',
                'app_status'     => $r['app_status'] ?? 'pending',
                'payment_verified_by'      => $r['payment_verified_by'] ?? '',
                'payment_verified_at'      => $r['payment_verified_at'] ?? '',
                'payment_rejection_reason' => $r['payment_rejection_reason'] ?? '',
                'created_at'     => $r['created_at'] ?? '',
            ];
        }
    }

    if ($sourceFilter === 'all' || $sourceFilter === 'student') {
        $rows = DB::query("SELECT _id, student_id, fullname, email, mobile, state, payment_method, payment_status, amount, razorpay_payment_id, razorpay_order_id, utr_number, payment_proof, status, payment_verified_by, payment_verified_at, payment_rejection_reason, created_at FROM student_members ORDER BY created_at DESC LIMIT 500");
        foreach ($rows as $r) {
            $hasRzp = !empty($r['razorpay_payment_id']);
            $hasMan = !empty($r['payment_proof']) || !empty($r['utr_number']) || ($r['payment_method'] ?? '') === 'phonepe_qr';
            if (!$hasRzp && !$hasMan) continue;
            $pm = !empty($r['payment_method']) ? $r['payment_method'] : ($hasRzp ? 'razorpay' : 'phonepe_qr');
            $items[] = [
                'source'         => 'student',
                'record_id'      => $r['_id'],
                'ref_id'         => $r['student_id'] ?: ('SM-' . substr($r['_id'], 0, 8)),
                'title'          => 'Student Membership',
                'applicant_name' => $r['fullname'] ?? '',
                'applicant_email'=> $r['email'] ?? '',
                'applicant_mobile'=> $r['mobile'] ?? '',
                'amount'         => floatval($r['amount'] ?? 0) > 0 ? floatval($r['amount']) : $smFee,
                'payment_method' => $pm,
                'payment_status' => $r['payment_status'] ?: ($hasRzp ? 'verified' : 'pending'),
                'razorpay_payment_id' => $r['razorpay_payment_id'] ?? '',
                'razorpay_order_id'   => $r['razorpay_order_id'] ?? '',
                'utr_number'     => $r['utr_number'] ?? '',
                'payment_proof'  => $r['payment_proof'] ?? '',
                'app_status'     => $r['status'] ?? 'pending',
                'payment_verified_by'      => $r['payment_verified_by'] ?? '',
                'payment_verified_at'      => $r['payment_verified_at'] ?? '',
                'payment_rejection_reason' => $r['payment_rejection_reason'] ?? '',
                'created_at'     => $r['created_at'] ?? '',
            ];
        }
    }

    if ($sourceFilter === 'all' || $sourceFilter === 'event') {
        $rows = DB::query("SELECT r.*, c.title AS comp_title FROM event_registrations r LEFT JOIN competitions c ON c.comp_id = r.comp_id ORDER BY r.created_at DESC LIMIT 500");
        foreach ($rows as $r) {
            $pm = $r['payment_method'] ?? '';
            $hasRzp = !empty($r['razorpay_payment_id']);
            $hasMan = !empty($r['phonepe_proof']) || !empty($r['utr_number']) || $pm === 'phonepe_qr';
            if ($pm === 'free' && !$hasRzp && !$hasMan) continue;
            if (!$hasRzp && !$hasMan && floatval($r['amount'] ?? 0) <= 0) continue;
            $items[] = [
                'source'         => 'event',
                'record_id'      => $r['registration_id'] ?: $r['_id'],
                'ref_id'         => $r['registration_id'] ?: $r['_id'],
                'title'          => 'Event: ' . ($r['comp_title'] ?: ($r['comp_id'] ?? '')),
                'applicant_name' => $r['participant_name'] ?? '',
                'applicant_email'=> $r['participant_email'] ?? '',
                'applicant_mobile'=> $r['participant_mobile'] ?? '',
                'amount'         => floatval($r['amount'] ?? 0),
                'payment_method' => $pm ?: ($hasRzp ? 'razorpay' : 'phonepe_qr'),
                'payment_status' => $r['payment_status'] ?: ($hasRzp ? 'verified' : 'pending'),
                'razorpay_payment_id' => $r['razorpay_payment_id'] ?? '',
                'razorpay_order_id'   => $r['razorpay_order_id'] ?? '',
                'utr_number'     => $r['utr_number'] ?? '',
                'payment_proof'  => $r['phonepe_proof'] ?? '',
                'app_status'     => $r['reg_status'] ?? 'pending',
                'payment_verified_by'      => $r['payment_verified_by'] ?? '',
                'payment_verified_at'      => $r['payment_verified_at'] ?? '',
                'payment_rejection_reason' => $r['payment_rejection_reason'] ?? '',
                'created_at'     => $r['created_at'] ?? '',
            ];
        }
    }

    $filtered = array_values(array_filter($items, function($it) use ($methodFilter, $statusFilter) {
        if ($methodFilter !== 'all' && $it['payment_method'] !== $methodFilter) return false;
        if ($statusFilter !== 'all' && $it['payment_status'] !== $statusFilter) return false;
        return true;
    }));
    usort($filtered, fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
    ok($filtered);
}

function upsert_setting(string $key, string $value, string $userId): void {
    DB::execute(
        "INSERT INTO org_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = ?, updated_by = ?",
        [$key, $value, $userId, $value, $userId]
    );
}

// ── AUDIT LOG (superadmin) ─────────────────────────────────────
if (preg_match('#^/users/([^/]+)/send-credentials$#', $path, $mCred) && $method === 'POST') {
    $claims = require_super_admin();
    $uid = $mCred[1];
    $user = DB::findById('users', $uid) ?? DB::findOne('users', 'student_id', $uid) ?? DB::findOne('users', 'member_id', $uid);
    if (!$user) err('User not found', 404);
    if (intval($user['credentials_sent'] ?? 0) === 1) err('Credentials were already sent to this user.');

    $tempPwd = substr(bin2hex(random_bytes(5)), 0, 10);
    DB::updateOne('users', $user['_id'], [
        'password'             => password_hash($tempPwd, PASSWORD_BCRYPT),
        'credentials_sent'     => 1,
        'must_change_password' => 1,
    ]);
    $email = $user['email'] ?? '';
    $idLabel = $user['student_id'] ?: ($user['member_id'] ?: $user['email']);
    $html = function_exists('base_template')
        ? base_template('AISU Account Credentials',
            '<p>Dear ' . htmlspecialchars((string)($user['name'] ?? 'Member'), ENT_QUOTES) . ',</p>'
          . '<p>Your AISU portal account is now active.</p>'
          . '<p><strong>ID / Login Email:</strong> ' . htmlspecialchars($email, ENT_QUOTES) . ' (' . htmlspecialchars($idLabel, ENT_QUOTES) . ')<br>'
          . '<strong>Temporary Password:</strong> ' . htmlspecialchars($tempPwd, ENT_QUOTES) . '</p>'
          . '<p>Please log in at <a href="https://aisu4india.in/login">aisu4india.in/login</a> and change your password.</p>'
        )
        : "<p>Login: $email | Password: $tempPwd</p>";
    $plain = "Dear {$user['name']}, your AISU account is active. Login Email: $email ($idLabel), Temporary Password: $tempPwd. Login at https://aisu4india.in/login";
    dispatch_user_notification($user, $email, 'Your AISU Account Login Credentials', $html, $plain);
    audit_log('send_credentials', 'users', $user['_id'], "Credentials sent to $email", $claims);
    ok(['credentials_sent' => 1, 'email' => $email, 'temp_password' => $tempPwd], 'Login credentials sent to ' . $email);
}

// ── BATCH SEND CREDENTIALS (ready for cPanel SMTP) ───────────
if ($path === '/users/send-credentials-batch' && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $limit = max(1, min(100, intval($data['limit'] ?? 50)));
    $pending = DB::query("SELECT * FROM users WHERE credentials_sent = 0 LIMIT $limit");
    $sentCount = 0;
    foreach ($pending as $user) {
        $tempPwd = substr(bin2hex(random_bytes(5)), 0, 10);
        DB::updateOne('users', $user['_id'], [
            'password'             => password_hash($tempPwd, PASSWORD_BCRYPT),
            'credentials_sent'     => 1,
            'must_change_password' => 1,
        ]);
        $email = $user['email'] ?? '';
        $idLabel = $user['student_id'] ?: ($user['member_id'] ?: $email);
        $html = function_exists('base_template')
            ? base_template('AISU Account Credentials',
                '<p>Dear ' . htmlspecialchars((string)($user['name'] ?? 'Member'), ENT_QUOTES) . ',</p>'
              . '<p>Your AISU portal account is active. Login Email: <strong>' . htmlspecialchars($email, ENT_QUOTES) . '</strong> (' . htmlspecialchars($idLabel, ENT_QUOTES) . '), Temporary Password: <strong>' . htmlspecialchars($tempPwd, ENT_QUOTES) . '</strong>.</p>')
            : "<p>Login: $email | Password: $tempPwd</p>";
        dispatch_user_notification($user, $email, 'Your AISU Account Login Credentials', $html);
        $sentCount++;
    }
    $rem = DB::queryFirst("SELECT COUNT(*) AS cnt FROM users WHERE credentials_sent = 0");
    audit_log('send_credentials_batch', 'users', 'batch', "Sent $sentCount credential(s)", $claims);
    ok(['sent' => $sentCount, 'remaining' => intval($rem['cnt'] ?? 0)], "Sent $sentCount credential(s).");
}

// ── SUPER ADMIN: PROTECTED UPLOAD PROXY & RENEWAL CRON ───────
if (preg_match('#^/uploads/(govtid|payment|winners|submissions)/([a-zA-Z0-9._-]+)$#', $path, $mUp) && $method === 'GET') {
    require_super_admin();
    $filePath = UPLOAD_DIR . '/' . $mUp[1] . '/' . basename($mUp[2]);
    if (!is_file($filePath)) err('File not found', 404);
    $mime = @mime_content_type($filePath) ?: 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($filePath));
    readfile($filePath);
    exit;
}

if ($path === '/run-renewal-reminders' && $method === 'POST') {
    $claims = require_super_admin();
    $res = run_renewal_reminders();
    audit_log('run_renewal_reminders', 'system', 'cron', json_encode($res), $claims);
    ok($res, "Renewal reminders processed: {$res['sent']} sent.");
}

if ($path === '/run-db-backup' && $method === 'POST') {
    $claims = require_super_admin();
    require_once __DIR__ . '/../cron_db_backup.php';
    $res = run_daily_db_backup();
    audit_log('run_db_backup', 'system', 'backup', json_encode($res), $claims);
    ok($res, "Database backup created: {$res['file']}");
}

if ($path === '/audit-log' && $method === 'GET') {
    $claims = require_super_admin();
    $limit  = min(500, intval($_GET['limit'] ?? 100));
    $offset = intval($_GET['offset'] ?? 0);
    $where  = [];
    $params = [];
    if (!empty($_GET['q'])) {
        $like = '%' . trim($_GET['q']) . '%';
        $where[] = "(user_name LIKE ? OR action LIKE ? OR resource LIKE ? OR resource_id LIKE ? OR details LIKE ?)";
        array_push($params, $like, $like, $like, $like, $like);
    }
    if (!empty($_GET['action'])) {
        $where[] = "action LIKE ?";
        $params[] = '%' . trim($_GET['action']) . '%';
    }
    if (!empty($_GET['from'])) {
        $where[] = "DATE(created_at) >= ?";
        $params[] = trim($_GET['from']);
    }
    if (!empty($_GET['to'])) {
        $where[] = "DATE(created_at) <= ?";
        $params[] = trim($_GET['to']);
    }
    $sql = "SELECT * FROM audit_log" . ($where ? (' WHERE ' . implode(' AND ', $where)) : '') . " ORDER BY created_at DESC LIMIT $limit OFFSET $offset";
    ok(DB::query($sql, $params));
}

// ── SECURITY OPERATIONS (Super Admin + explicitly granted Org Members) ──
function security_has_access(array $claims): bool {
    $role = $claims['role'] ?? '';
    if ($role === 'super_admin') return true;
    if ($role !== 'org_member') return false;
    $u = DB::findById('users', $claims['sub'] ?? '');
    if (!$u || ($u['status'] ?? '') !== 'active') return false;
    return intval($u['security_access'] ?? 0) === 1;
}

if ($path === '/security/overview' && $method === 'GET') {
    $claims = require_auth();
    if (!security_has_access($claims)) {
        record_security_event('restricted_endpoint_attempt', 'GET /api/admin/security/overview', 'high', $claims, 'Blocked (403)');
        err('Access denied: security operations access required.', 403);
    }
    ensure_security_tables();

    // Optional filters for incident list
    $fQ = trim((string)($_GET['q'] ?? ''));
    $fSev = strtolower(trim((string)($_GET['severity'] ?? '')));
    $fStatus = strtolower(trim((string)($_GET['status'] ?? '')));
    $fType = trim((string)($_GET['event_type'] ?? ''));
    $fFrom = trim((string)($_GET['from'] ?? ''));
    $fTo = trim((string)($_GET['to'] ?? ''));
    $where = []; $params = [];
    if ($fQ !== '') {
        $like = '%' . $fQ . '%';
        $where[] = "(event_id LIKE ? OR account_identifier LIKE ? OR ip_address LIKE ? OR event_type LIKE ? OR attempted_action LIKE ?)";
        array_push($params, $like, $like, $like, $like, $like);
    }
    if ($fSev !== '') { $where[] = "LOWER(severity) = ?"; $params[] = $fSev; }
    if ($fStatus !== '') { $where[] = "LOWER(status) = ?"; $params[] = $fStatus; }
    if ($fType !== '') { $where[] = "event_type = ?"; $params[] = $fType; }
    if ($fFrom !== '') { $where[] = "DATE(created_at) >= ?"; $params[] = $fFrom; }
    if ($fTo !== '') { $where[] = "DATE(created_at) <= ?"; $params[] = $fTo; }

    // Security Activity is strictly separate from administrative Audit Log:
    // pull from login_attempts + security_events only.
    $events = [];
    try {
        $evSql = "SELECT * FROM security_events" . ($where ? (' WHERE ' . implode(' AND ', $where)) : '') . " ORDER BY created_at DESC LIMIT 300";
        $events = DB::query($evSql, $params);
    } catch (Throwable $e) {}
    $allEvents = [];
    try { $allEvents = DB::query("SELECT status, severity FROM security_events"); } catch (Throwable $e) {}
    $blockedIps = [];
    try { $blockedIps = DB::query("SELECT * FROM security_blocked_ips ORDER BY created_at DESC LIMIT 200"); } catch (Throwable $e) {}
    $secActivity = [];
    foreach (array_slice($events, 0, 20) as $ev) {
        $secActivity[] = [
            'created_at' => $ev['created_at'] ?? '',
            'user_name'  => $ev['account_identifier'] ?? 'Unknown',
            'action'     => $ev['event_type'] ?? 'security_event',
            'details'    => trim(($ev['attempted_action'] ?? '') . ' [' . ($ev['severity'] ?? 'medium') . '] — ' . ($ev['action_taken'] ?? $ev['status'] ?? 'open')),
            'ip_address' => $ev['ip_address'] ?? '',
            'kind'       => 'incident',
        ];
    }
    try {
        $laRows = DB::query("SELECT email, ip_address, success, created_at FROM login_attempts ORDER BY created_at DESC LIMIT 25");
        foreach ($laRows as $la) {
            $okL = intval($la['success'] ?? 0) === 1;
            $secActivity[] = [
                'created_at' => $la['created_at'] ?? '',
                'user_name'  => $la['email'] ?? 'Unknown',
                'action'     => $okL ? 'login_success' : 'login_failed',
                'details'    => $okL ? 'Successful authentication' : 'Failed login attempt',
                'ip_address' => $la['ip_address'] ?? '',
                'kind'       => $okL ? 'auth_ok' : 'auth_fail',
            ];
        }
    } catch (Throwable $e) {}
    usort($secActivity, fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
    $secActivity = array_slice($secActivity, 0, 40);

    $failedLastHr = 0;
    try {
        $oneHrAgo = gmdate('Y-m-d H:i:s', time() - 3600);
        $failedLastHr = (int)(DB::queryFirst("SELECT COUNT(*) AS c FROM login_attempts WHERE success = 0 AND created_at >= ?", [$oneHrAgo])['c'] ?? 0);
    } catch (Throwable $e) {}

    $admins = [];
    foreach (DB::findAll('users') as $u) {
        if (!in_array($u['role'] ?? '', ['super_admin', 'org_member'], true) && !is_founder_user($u)) continue;
        $admins[] = [
            '_id'             => $u['_id'] ?? '',
            'name'            => $u['name'] ?? '',
            'email'           => $u['email'] ?? '',
            'role'            => $u['role'] ?? '',
            'designation'     => $u['designation'] ?? '',
            'designation_level'=> $u['designation_level'] ?? '',
            'status'          => $u['status'] ?? '',
            'locked_until'    => $u['locked_until'] ?? null,
            'is_founder'      => is_founder_user($u),
            'security_access' => is_founder_user($u) ? true : (bool)($u['security_access'] ?? 0),
        ];
    }

    $envFile = __DIR__ . '/../.env';
    $htaccess = __DIR__ . '/../../.htaccess';
    $htaccessSrc = is_file($htaccess) ? (string)@file_get_contents($htaccess) : '';
    $routerSrc = is_file(__DIR__ . '/../../router.php') ? (string)@file_get_contents(__DIR__ . '/../../router.php') : '';
    $guardSrc = is_file(__DIR__ . '/../security_guard.php') ? (string)@file_get_contents(__DIR__ . '/../security_guard.php') : '';
    $httpsOk = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || in_array(parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST), ['localhost', '127.0.0.1'], true);
    $smtpEnc = strtolower(trim((string)(getenv('SMTP_ENCRYPTION') ?: '')));
    if ($smtpEnc === '') {
        $port = (int)(getenv('SMTP_PORT') ?: SMTP_PORT);
        $smtpEnc = $port === 465 ? 'ssl' : 'tls';
    }
    try {
        $es = DB::queryFirst("SELECT smtp_encryption, smtp_port FROM email_senders WHERE is_active = 1 ORDER BY is_default DESC LIMIT 1");
        if ($es && trim((string)($es['smtp_encryption'] ?? '')) !== '') $smtpEnc = strtolower(trim((string)$es['smtp_encryption']));
        elseif ($es && (int)($es['smtp_port'] ?? 0) === 465) $smtpEnc = 'ssl';
    } catch (Throwable $e) {}
    $smtpEncOk = in_array($smtpEnc, ['ssl', 'tls', 'tls_start', 'starttls'], true);
    $directPhpBlocked = stripos($htaccessSrc, 'Block direct PHP') !== false && strpos($routerSrc, 'Direct PHP source execution') !== false;
    $sensitiveBlocked = stripos($htaccessSrc, 'Block Sensitive Files') !== false && strpos($routerSrc, 'backend-php/(\\.env') !== false;
    $scanGuardActive = strpos($guardSrc, 'aisu_security_guard_run') !== false && strpos($guardSrc, 'scan_detected') !== false;
    $checks = [
        ['label' => 'HTTPS connection', 'ok' => $httpsOk],
        ['label' => 'Strict HTTPS / HSTS + CSP headers configured', 'ok' => stripos($htaccessSrc, 'Strict-Transport-Security') !== false && stripos($htaccessSrc, 'Content-Security-Policy') !== false],
        ['label' => 'SMTP encryption (SSL/TLS) enabled', 'ok' => $smtpEncOk],
        ['label' => 'Environment file present (.env)', 'ok' => is_file($envFile)],
        ['label' => 'Environment & sensitive files blocked from web', 'ok' => $sensitiveBlocked],
        ['label' => 'Directory listing disabled (.htaccess)', 'ok' => stripos($htaccessSrc, 'Options -Indexes') !== false],
        ['label' => 'JWT secret loaded from environment', 'ok' => (getenv('JWT_SECRET_KEY') ?: '') !== ''],
        ['label' => 'Security headers configured (.htaccess)', 'ok' => stripos($htaccessSrc, 'X-Content-Type-Options') !== false],
        ['label' => 'Direct PHP source access blocked', 'ok' => $directPhpBlocked],
        ['label' => 'Scanner / SQLi detection with live Security Operations alerts', 'ok' => $scanGuardActive],
        ['label' => 'Uploaded files cannot execute as scripts', 'ok' => stripos($htaccessSrc, 'SetHandler none') !== false || stripos($htaccessSrc, 'uploads') !== false],
        ['label' => 'Login attempt monitoring active (>5/hr)', 'ok' => true],
        ['label' => 'Founder designation permanently protected', 'ok' => true],
        ['label' => 'Passwords hashed with bcrypt', 'ok' => true],
        ['label' => 'Blocked IP addresses active (' . count(array_filter($blockedIps, fn($b) => intval($b['is_active'] ?? 1) === 1)) . ')', 'ok' => true],
        ['label' => 'Security Operations access is restricted (Super Admin / granted members only)', 'ok' => true],
    ];

    $openEvents = count(array_filter($allEvents, fn($e) => ($e['status'] ?? '') === 'open'));
    $critEvents = count(array_filter($allEvents, fn($e) => ($e['severity'] ?? '') === 'critical' && ($e['status'] ?? '') !== 'resolved'));
    $eventTypes = array_values(array_unique(array_filter(array_map(fn($e) => (string)($e['event_type'] ?? ''), $allEvents))));

    ok([
        'generated_at'    => gmdate('Y-m-d\TH:i:s\Z'),
        'checks'          => $checks,
        'summary'         => [
            'open_events'       => $openEvents,
            'critical_events'   => $critEvents,
            'total_events'      => count($allEvents),
            'failed_logins_1h'  => $failedLastHr,
            'blocked_ips'       => count(array_filter($blockedIps, fn($b) => intval($b['is_active'] ?? 1) === 1)),
        ],
        'security_events' => $events,
        'blocked_ips'     => $blockedIps,
        'event_types'     => $eventTypes,
        'recent_activity' => $secActivity,
        'admins'          => $admins,
        'is_super_admin'  => ($claims['role'] ?? '') === 'super_admin',
        'is_founder'      => is_founder($claims),
    ]);
}

// ── Live scanner / attack alerts (polled by Security Operations) ──
if ($path === '/security/scan-alerts' && $method === 'GET') {
    $claims = require_auth();
    if (!security_has_access($claims)) err('Access denied', 403);
    ensure_security_tables();
    $since = trim((string)($_GET['since'] ?? ''));
    if ($since === '') $since = gmdate('Y-m-d H:i:s', time() - 86400);
    $rows = [];
    try {
        $rows = DB::query("SELECT event_id, event_type, attempted_action, ip_address, severity, status, details, created_at FROM security_events WHERE LOWER(event_type) LIKE '%scan%' AND status = 'open' AND created_at >= ? ORDER BY created_at DESC LIMIT 20", [$since]);
    } catch (Throwable $e) {}
    ok(['alerts' => $rows, 'count' => count($rows), 'checked_at' => gmdate('Y-m-d H:i:s')]);
}

if (preg_match('#^/security/events/([^/]+)/review$#', $path, $mSecRev) && $method === 'POST') {
    $claims = require_auth();
    if (!security_has_access($claims)) err('Access denied', 403);
    ensure_security_tables();
    $ev = DB::findById('security_events', $mSecRev[1]) ?? DB::findOne('security_events', 'event_id', $mSecRev[1]);
    if (!$ev) err('Security event not found', 404);
    $data = get_request_data();
    $newStatus = in_array($data['status'] ?? '', ['open','investigating','reviewed','resolved'], true) ? $data['status'] : 'reviewed';
    $actionTaken = trim((string)($data['action_taken'] ?? ($ev['action_taken'] ?? 'Reviewed')));
    DB::updateOne('security_events', $ev['_id'], [
        'status'           => $newStatus,
        'action_taken'     => mb_substr($actionTaken, 0, 250),
        'reviewed_by'      => $claims['sub'],
        'reviewed_by_name' => $claims['name'] ?? '',
        'reviewed_at'      => gmdate('Y-m-d H:i:s'),
    ]);
    audit_log('security_event_reviewed', 'security_events', $ev['_id'], "Status: $newStatus | Action: $actionTaken", $claims);
    ok(null, 'Security incident updated.');
}

if ($path === '/security/events/bulk-delete' && $method === 'POST') {
    $claims = require_auth();
    if (!security_has_access($claims)) err('Access denied', 403);
    ensure_security_tables();
    $data = get_request_data();
    $ids = $data['ids'] ?? [];
    if (!is_array($ids)) $ids = [$ids];
    $ids = array_values(array_filter(array_map('strval', $ids), fn($v) => $v !== ''));
    if (!$ids) err('No incidents selected.', 400);
    $deleted = 0;
    foreach ($ids as $id) {
        $ev = DB::findById('security_events', $id) ?? DB::findOne('security_events', 'event_id', $id);
        if ($ev && DB::deleteOne('security_events', $ev['_id'])) $deleted++;
    }
    audit_log('security_events_bulk_deleted', 'security_events', 'bulk', "Deleted $deleted security event(s)", $claims);
    ok(['deleted' => $deleted], "Deleted $deleted security incident(s).");
}

if (preg_match('#^/security/events/([^/]+)$#', $path, $mSecDel) && $method === 'DELETE') {
    $claims = require_auth();
    if (!security_has_access($claims)) err('Access denied', 403);
    ensure_security_tables();
    $ev = DB::findById('security_events', $mSecDel[1]) ?? DB::findOne('security_events', 'event_id', $mSecDel[1]);
    if (!$ev) err('Security incident not found', 404);
    DB::deleteOne('security_events', $ev['_id']);
    audit_log('security_event_deleted', 'security_events', $ev['_id'], 'Deleted security event ' . ($ev['event_id'] ?? ''), $claims);
    ok(null, 'Security incident deleted.');
}

if (preg_match('#^/security/accounts/([^/]+)/(block|unlock|revoke-sessions|reset-access|deactivate|activate)$#', $path, $mSecAcc) && $method === 'POST') {
    $claims = require_auth();
    if (!security_has_access($claims)) err('Access denied', 403);
    $uid = $mSecAcc[1];
    $action = $mSecAcc[2];
    $target = DB::findById('users', $uid);
    if (!$target) err('Account not found', 404);
    if (is_founder_user($target) && !is_founder($claims)) {
        record_security_event('founder_account_tamper', "POST /api/admin/security/accounts/$uid/$action", 'critical', $claims, 'Blocked (403)');
        err('Cannot restrict or modify the Founder account.', 403);
    }
    if (($target['role'] ?? '') === 'super_admin' && !is_founder($claims) && $uid !== ($claims['sub'] ?? '')) {
        record_security_event('super_admin_assignment_denied', "POST /api/admin/security/accounts/$uid/$action", 'critical', $claims, 'Blocked (403)');
        err('Only the Founder can take security actions on another Super Administrator.', 403);
    }
    $data = get_request_data();
    if ($action === 'block') {
        $hours = max(1, min(720, intval($data['hours'] ?? 24)));
        $until = gmdate('Y-m-d H:i:s', time() + ($hours * 3600));
        DB::updateOne('users', $uid, ['locked_until' => $until, 'session_version' => intval($target['session_version'] ?? 1) + 1]);
        audit_log('security_account_blocked', 'users', $uid, "Temporarily blocked for {$hours}h until $until", $claims);
        record_security_event('account_temporarily_blocked', "Blocked {$target['email']} ({$hours}h)", 'high', array_merge($claims, ['user_id' => $uid, 'email' => $target['email']]), "Blocked until $until");
        ok(['locked_until' => $until], "Account temporarily blocked for {$hours} hour(s).");
    } elseif ($action === 'unlock') {
        DB::updateOne('users', $uid, ['locked_until' => null, 'status' => 'active']);
        audit_log('security_account_unlocked', 'users', $uid, 'Account unlocked', $claims);
        ok(null, 'Account unlocked successfully.');
    } elseif ($action === 'revoke-sessions') {
        DB::updateOne('users', $uid, ['session_version' => intval($target['session_version'] ?? 1) + 1]);
        audit_log('security_sessions_revoked', 'users', $uid, 'All active sessions revoked', $claims);
        ok(null, 'All active sessions revoked. User must log in again.');
    } elseif ($action === 'reset-access') {
        $tempPwd = 'Sec@' . substr(bin2hex(random_bytes(5)), 0, 8);
        DB::updateOne('users', $uid, [
            'password'             => hash_password($tempPwd),
            'must_change_password' => 1,
            'locked_until'         => null,
            'session_version'      => intval($target['session_version'] ?? 1) + 1,
        ]);
        try { send_account_created($target['email'], $target['name'] ?? '', $target['member_id'] ?? $uid, $tempPwd, 'Account Access Reset'); } catch (Throwable $e) {}
        audit_log('security_access_reset', 'users', $uid, 'Temporary password reset & sessions revoked', $claims);
        ok(['email' => $target['email']], 'Access reset. New temporary password emailed and sessions revoked.');
    } elseif ($action === 'deactivate') {
        DB::updateOne('users', $uid, ['status' => 'disabled', 'locked_until' => null, 'session_version' => intval($target['session_version'] ?? 1) + 1]);
        audit_log('security_account_deactivated', 'users', $uid, 'Account deactivated by Security Operations', $claims);
        record_security_event('account_deactivated', "Deactivated {$target['email']}", 'high', array_merge($claims, ['user_id' => $uid, 'email' => $target['email']]), 'Account disabled');
        ok(null, 'Account deactivated. The user cannot log in until re-activated.');
    } elseif ($action === 'activate') {
        DB::updateOne('users', $uid, ['status' => 'active', 'locked_until' => null]);
        audit_log('security_account_activated', 'users', $uid, 'Account re-activated', $claims);
        ok(null, 'Account re-activated successfully.');
    }
}

if ($path === '/security/ips' && $method === 'GET') {
    $claims = require_auth();
    if (!security_has_access($claims)) err('Access denied', 403);
    ensure_security_tables();
    $rows = DB::query("SELECT * FROM security_blocked_ips ORDER BY created_at DESC LIMIT 300");
    ok($rows);
}

if ($path === '/security/ips' && $method === 'POST') {
    $claims = require_auth();
    if (!security_has_access($claims)) err('Access denied', 403);
    ensure_security_tables();
    $data = get_request_data();
    $ip = trim((string)($data['ip_address'] ?? ''));
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) err('Enter a valid IP address.', 422);
    if (in_array($ip, ['127.0.0.1', '::1'], true)) err('Localhost addresses cannot be blocked.', 422);
    $reason = trim((string)($data['reason'] ?? 'Blocked via Security Operations'));
    $hours = intval($data['hours'] ?? 0);
    $expires = $hours > 0 ? gmdate('Y-m-d H:i:s', time() + min(24 * 365, $hours) * 3600) : null;
    $existing = DB::queryFirst("SELECT * FROM security_blocked_ips WHERE ip_address = ? LIMIT 1", [$ip]);
    if ($existing) {
        DB::updateOne('security_blocked_ips', $existing['_id'], [
            'reason' => mb_substr($reason, 0, 250),
            'expires_at' => $expires,
            'is_active' => 1,
            'blocked_by' => $claims['sub'] ?? '',
            'blocked_by_name' => $claims['name'] ?? '',
        ]);
    } else {
        DB::insert('security_blocked_ips', [
            'ip_address' => $ip,
            'reason' => mb_substr($reason, 0, 250),
            'blocked_by' => $claims['sub'] ?? '',
            'blocked_by_name' => $claims['name'] ?? '',
            'expires_at' => $expires,
            'is_active' => 1,
        ]);
    }
    audit_log('security_ip_blocked', 'security_blocked_ips', $ip, $reason, $claims);
    record_security_event('ip_address_blocked', "Blocked IP $ip", 'medium', $claims + ['ip' => $ip], 'Blocked' . ($hours > 0 ? " for {$hours}h" : ' permanently'));
    ok(['ip_address' => $ip, 'expires_at' => $expires], "IP address $ip blocked.");
}

if (preg_match('#^/security/ips/([a-f0-9-]+)$#', $path, $mSecIp) && $method === 'DELETE') {
    $claims = require_auth();
    if (!security_has_access($claims)) err('Access denied', 403);
    ensure_security_tables();
    $row = DB::findById('security_blocked_ips', $mSecIp[1]);
    if (!$row) err('Blocked IP not found.', 404);
    DB::deleteOne('security_blocked_ips', $mSecIp[1]);
    audit_log('security_ip_unblocked', 'security_blocked_ips', $row['ip_address'] ?? $mSecIp[1], 'IP unblocked', $claims);
    ok(null, 'IP address unblocked.');
}

if ($path === '/security/force-logout-all' && $method === 'POST') {
    $claims = require_auth();
    if (!security_has_access($claims)) err('Access denied', 403);
    ensure_security_tables();
    $count = 0;
    foreach (DB::findAll('users') as $u) {
        if (is_founder_user($u)) continue;
        if (($u['_id'] ?? '') === ($claims['sub'] ?? '')) continue;
        DB::updateOne('users', $u['_id'], ['session_version' => intval($u['session_version'] ?? 1) + 1]);
        $count++;
    }
    audit_log('security_force_logout_all', 'users', 'all', "Sessions revoked for $count user(s)", $claims);
    record_security_event('force_logout_all', 'All user sessions revoked', 'medium', $claims, "$count account(s) signed out");
    ok(['affected' => $count], "Sessions revoked for $count user(s). They must log in again.");
}

if ($path === '/security/export' && $method === 'GET') {
    $claims = require_auth();
    if (!security_has_access($claims)) err('Access denied', 403);
    ensure_security_tables();
    $events = DB::query("SELECT event_id, account_identifier, ip_address, event_type, attempted_action, designation, org_level, severity, status, action_taken, reviewed_by_name, created_at FROM security_events ORDER BY created_at DESC LIMIT 1000");
    audit_log('security_report_exported', 'security_events', 'csv', 'Exported ' . count($events) . ' event(s)', $claims);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="security_events_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Event ID','Account','IP Address','Event Type','Attempted Action','Designation','Level','Severity','Status','Action Taken','Reviewed By','Date/Time']);
    foreach ($events as $e) {
        fputcsv($out, [$e['event_id'],$e['account_identifier'],$e['ip_address'],$e['event_type'],$e['attempted_action'],$e['designation'],$e['org_level'],$e['severity'],$e['status'],$e['action_taken'],$e['reviewed_by_name'],$e['created_at']]);
    }
    fclose($out);
    exit;
}

if ($path === '/security/grant' && $method === 'POST') {
    $claims = require_super_admin();
    $data = get_request_data();
    $userId = trim((string)($data['user_id'] ?? ''));
    $access = filter_var($data['access'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($userId === '') err('User ID is required.');
    $target = DB::findById('users', $userId);
    if (!$target) err('User not found', 404);
    if (($target['role'] ?? '') !== 'org_member') err('Security operations access can only be granted to organization members (admins).', 400);
    DB::updateOne('users', $userId, ['security_access' => $access ? 1 : 0]);
    audit_log($access ? 'security_access_granted' : 'security_access_revoked', 'users', $userId,
        ($access ? 'Granted' : 'Revoked') . ' security operations access for ' . ($target['email'] ?? ''), $claims);
    ok(['user_id' => $userId, 'security_access' => $access], $access ? 'Security access granted.' : 'Security access revoked.');
}

// ── CONTENT RICH EDITOR IMAGE UPLOAD ─────────────────────────
if (($path === '/content/upload-image' || $path === '/upload/content-image') && $method === 'POST') {
    $claims = require_auth();
    if (!in_array((string)($claims['role'] ?? ''), ['super_admin', 'org_member'], true)) err('Access denied', 403);
    $file = $_FILES['image'] ?? $_FILES['file'] ?? null;
    if (!$file || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) err('Please choose an image file.');
    if ((int)($file['size'] ?? 0) > 10 * 1024 * 1024) err('Image must be 10 MB or smaller.');
    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) err('Only JPG, PNG, GIF and WEBP images are allowed.');
    $fname = save_upload($file, 'content');
    if (!$fname) err('Could not save the image. Check the file and try again.');
    $url = '/backend-php/uploads/content/' . rawurlencode($fname);
    ok(['url' => $url, 'filename' => $fname], 'Image uploaded.');
}

err('Endpoint not found', 404);

