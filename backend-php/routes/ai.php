<?php
// =========================================================================
//  routes/ai.php — AISU Own AI Engine REST Endpoints (/api/ai/*)
//  100% Free | Self-Owned | Zero External APIs | Human-in-the-loop
// =========================================================================

require_once __DIR__ . '/../rbac.php';
require_once __DIR__ . '/../aisu_ai_engine.php';

$method = $GLOBALS['METHOD'];
$path   = $GLOBALS['SUB_PATH'];

ensure_ai_tables();

// ── Public config (only boolean toggles for public widgets) ───
if ($path === '/public/config' && $method === 'GET') {
    $cfg = ai_get_config();
    ok([
        'chatbot'     => ($cfg['m1_chatbot'] ?? '1') === '1',
        'voice_tools' => ($cfg['m9_voice_tools'] ?? '1') === '1',
        'ocr_receipt' => ($cfg['m8_ocr_receipt'] ?? '1') === '1',
    ]);
}

// ── Module 1: Public Helpdesk Chatbot ─────────────────────────
if ($path === '/chat' && $method === 'POST') {
    if (!ai_enabled('m1_chatbot')) err('AISU AI Chatbot is currently disabled by administrator.', 503);
    $data = get_request_data();
    $q = trim((string)($data['message'] ?? $data['query'] ?? ''));
    $res = ai_chat_answer($q);
    ai_log('chatbot', $q, "src={$res['source']} conf={$res['confidence']}", null);
    ok($res);
}

// ── Module 8: Receipt OCR Field Parser (Auth or Public forms) ─
if ($path === '/ocr-parse' && $method === 'POST') {
    if (!ai_enabled('m8_ocr_receipt')) err('OCR helper is disabled.', 503);
    $data = get_request_data();
    $txt = (string)($data['text'] ?? '');
    $res = ai_extract_receipt_fields($txt);
    ok($res);
}

// ── Module 11: Personalized Student Recommendations ───────────
if ($path === '/recommendations' && $method === 'GET') {
    $claims = require_auth();
    if (!ai_enabled('m11_recommend')) ok(['events' => [], 'internships' => []]);
    ok(ai_student_recommendations($claims['sub']));
}

// ── Module 2: Smart 36-Q&A Designation Advisor (Org/SA) ───────
if ($path === '/suggest-designation' && $method === 'POST') {
    $claims = require_role('org_member');
    if (!ai_enabled('m2_desig_advisor')) err('Designation Advisor is disabled.', 503);
    $data = get_request_data();
    $member = [];
    if (!empty($data['member_id'])) {
        $member = DB::findById('primary_members', $data['member_id'])
               ?: DB::findOne('primary_members', 'member_id', strtoupper($data['member_id'])) ?: [];
        if ($member && !is_super_admin($claims) && !can_access_member_record($claims, $member)) {
            err('Outside your jurisdiction.', 403);
        }
    }
    $justify = $data['justify_answers'] ?? ($member['justify_answers'] ?? '');
    $res = ai_suggest_designation($justify, $member);
    ai_log('desig_advisor', $data['member_id'] ?? 'manual', $res['recommendations'][0]['department'] ?? '', $claims);
    ok($res);
}

// ── Module 3: Complaint Triage & Duplicate Finder ─────────────
if ($path === '/triage-complaint' && $method === 'POST') {
    $claims = require_role('org_member');
    if (!ai_enabled('m3_complaint_triage')) err('Complaint Triage AI is disabled.', 503);
    $data = get_request_data();
    $res = ai_triage_complaint(trim((string)($data['subject'] ?? '')), trim((string)($data['description'] ?? '')), (string)($data['exclude_id'] ?? ''));
    ai_log('complaint_triage', $data['subject'] ?? '', "{$res['suggested_category']}/{$res['priority']}", $claims);
    ok($res);
}

// ── Module 5: Plagiarism / Collusion Checker ──────────────────
if ($path === '/check-plagiarism' && $method === 'POST') {
    $claims = require_role('org_member');
    if (!ai_enabled('m5_plagiarism')) err('Collusion checker is disabled.', 503);
    $data = get_request_data();
    $res = ai_check_plagiarism((string)($data['text'] ?? ''), (string)($data['source_type'] ?? 'icell'), (string)($data['exclude_id'] ?? ''));
    ai_log('plagiarism_check', $data['source_type'] ?? 'icell', 'flagged=' . ($res['flagged'] ? '1' : '0'), $claims);
    ok($res);
}

// ── Module 6: Proctoring Risk Score ───────────────────────────
if ($path === '/proctoring-risk' && $method === 'POST') {
    $claims = require_role('org_member');
    if (!ai_enabled('m6_proctoring_risk')) err('Proctoring Risk AI is disabled.', 503);
    $res = ai_compute_proctoring_risk(get_request_data());
    ai_log('proctoring_risk', 'attempt', "{$res['risk_level']} ({$res['risk_score']})", $claims);
    ok($res);
}

// ── SUPER ADMIN ONLY ROUTES BELOW ─────────────────────────────
if ($path === '/config' && $method === 'GET') {
    require_super_admin();
    ok(ai_get_config());
}

if ($path === '/config' && $method === 'PUT') {
    $claims = require_super_admin();
    $data = get_request_data();
    foreach ($data as $k => $v) {
        if (!preg_match('/^[a-z0-9_]{3,64}$/', (string)$k)) continue;
        $sv = is_bool($v) ? ($v ? '1' : '0') : (string)$v;
        $ex = DB::queryFirst("SELECT config_key FROM ai_config WHERE config_key = ?", [$k]);
        if ($ex) DB::execute("UPDATE ai_config SET config_value = ?, updated_at = ? WHERE config_key = ?", [$sv, gmdate('Y-m-d H:i:s'), $k]);
        else DB::execute("INSERT INTO ai_config (config_key, config_value) VALUES (?, ?)", [$k, $sv]);
    }
    audit_log('ai.config_update', 'ai_config', 'settings', json_encode(array_keys($data)), $claims);
    ok(ai_get_config(), 'AI settings updated.');
}

// Trainable Knowledge Base CRUD (Module 1)
if ($path === '/knowledge' && $method === 'GET') {
    require_super_admin();
    ok(DB::query("SELECT * FROM ai_knowledge_base ORDER BY hit_count DESC, created_at DESC"));
}
if ($path === '/knowledge' && $method === 'POST') {
    $claims = require_super_admin();
    $d = get_request_data();
    $q = trim((string)($d['question'] ?? ''));
    $a = trim((string)($d['answer'] ?? ''));
    if ($q === '' || $a === '') err('Question and answer are required.', 422);
    $doc = DB::insert('ai_knowledge_base', [
        'category'   => trim((string)($d['category'] ?? 'general')) ?: 'general',
        'question'   => $q,
        'keywords'   => trim((string)($d['keywords'] ?? '')),
        'answer'     => $a,
        'lang'       => trim((string)($d['lang'] ?? 'en')) ?: 'en',
        'is_active'  => isset($d['is_active']) ? (intval($d['is_active']) ? 1 : 0) : 1,
        'created_by' => $claims['sub'] ?? '',
    ]);
    audit_log('ai.kb_add', 'ai_knowledge_base', $doc['_id'], $q, $claims);
    ok($doc, 'Knowledge entry added.', 201);
}
if (preg_match('#^/knowledge/([^/]+)$#', $path, $m) && $method === 'PUT') {
    $claims = require_super_admin();
    $row = DB::findById('ai_knowledge_base', $m[1]);
    if (!$row) err('Entry not found.', 404);
    $d = get_request_data();
    $upd = ['updated_at' => gmdate('Y-m-d H:i:s')];
    foreach (['category','question','keywords','answer','lang'] as $f) if (array_key_exists($f, $d)) $upd[$f] = trim((string)$d[$f]);
    if (array_key_exists('is_active', $d)) $upd['is_active'] = intval($d['is_active']) ? 1 : 0;
    ok(DB::updateOne('ai_knowledge_base', $m[1], $upd), 'Knowledge entry updated.');
}
if (preg_match('#^/knowledge/([^/]+)$#', $path, $m) && $method === 'DELETE') {
    $claims = require_super_admin();
    DB::deleteOne('ai_knowledge_base', $m[1]);
    audit_log('ai.kb_delete', 'ai_knowledge_base', $m[1], 'Deleted KB entry', $claims);
    ok(null, 'Knowledge entry deleted.');
}

// Module 10: Insights & Executive Report
if ($path === '/insights' && $method === 'GET') {
    require_super_admin();
    ok(ai_generate_insights());
}
if ($path === '/executive-report' && $method === 'GET') {
    require_super_admin();
    ok(ai_build_executive_report());
}

// Module 7: Referral Fraud Scan
if ($path === '/fraud-scan' && $method === 'GET') {
    require_super_admin();
    ok(ai_scan_referral_risk());
}

// Module 4: Payment Screenshot Hash Check (Super Admin)
if ($path === '/check-payment-hash' && $method === 'POST') {
    $claims = require_super_admin();
    $d = get_request_data();
    $fn = basename(trim((string)($d['filename'] ?? '')));
    if ($fn === '') err('filename is required.', 422);
    $fp = UPLOAD_DIR . '/payment/' . $fn;
    $res = ai_check_payment_image($fp, (string)($d['ref_id'] ?? $fn), 'payment', !empty($d['store']));
    ai_log('payment_hash', $fn, ($res['suspicious'] ?? false) ? 'SUSPICIOUS' : 'CLEAN', $claims);
    ok($res);
}

// Module 12: Fuzzy Jurisdiction Suggestion
if ($path === '/fuzzy-jurisdiction' && $method === 'POST') {
    require_super_admin();
    $d = get_request_data();
    ok(['suggestions' => ai_fuzzy_match_jurisdiction((string)($d['type'] ?? 'districts'), (string)($d['value'] ?? ''), (string)($d['parent_id'] ?? ''))]);
}

// Scope-aware Assistant for Super Admin and Organization Members
if ($path === '/assistant' && $method === 'POST') {
    $claims = require_role('super_admin', 'org_member');
    $data = get_request_data();
    $q = trim((string)($data['message'] ?? $data['query'] ?? ''));
    if ($q === '') err('Message is required.', 422);
    $res = ai_assistant_answer($q, $claims);
    ai_log('assistant', $q, mb_substr((string)($res['answer'] ?? ''), 0, 200), $claims);
    ok($res);
}

// Training gaps: chatbot questions that fell back to no answer
if ($path === '/learning-gaps' && $method === 'GET') {
    require_super_admin();
    ensure_ai_tables();
    $rows = DB::query("SELECT input_sum AS question, COUNT(*) AS times, MAX(created_at) AS last_seen FROM ai_usage_log WHERE module = 'chatbot' AND output_sum LIKE '%fallback%' AND input_sum <> '' GROUP BY input_sum ORDER BY times DESC, last_seen DESC LIMIT 100");
    ok($rows);
}

// Usage logs
if ($path === '/logs' && $method === 'GET') {
    require_super_admin();
    ok(DB::query("SELECT * FROM ai_usage_log ORDER BY created_at DESC LIMIT 200"));
}

err('AI endpoint not found', 404);
