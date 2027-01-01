<?php
// =============================================================
//  routes/cert_templates.php — Certificate Template Mgmt (PHP)
//  Frontend: (admin only)
//  Admin panel: Templates tab, Generate / Issue tab
//  API prefix: /api/cert-templates
// =============================================================

require_once __DIR__ . '/../email_service.php';

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

$UPLOAD_DIR_TPL = UPLOAD_DIR . '/cert_templates';
$CERT_OUT       = UPLOAD_DIR . '/certificates';
$ALLOWED_EXT    = ['.docx','.pptx'];

// ── Upload a certificate template ────────────────────────────
if ($path === '/templates' && $method === 'POST') {
    $claims = require_auth();
    if (!in_array($claims['role'] ?? '', ['super_admin'])) err('Unauthorized', 403);

    // Ensure schema columns for custom page size / output format exist.
    foreach ([
        "ALTER TABLE cert_templates ADD COLUMN IF NOT EXISTS has_qr_placeholder TINYINT(1) DEFAULT 0",
        "ALTER TABLE cert_templates ADD COLUMN IF NOT EXISTS qr_width INT DEFAULT 120",
        "ALTER TABLE cert_templates ADD COLUMN IF NOT EXISTS qr_height INT DEFAULT 120",
        "ALTER TABLE cert_templates ADD COLUMN IF NOT EXISTS page_size VARCHAR(32) DEFAULT 'A4'",
        "ALTER TABLE cert_templates ADD COLUMN IF NOT EXISTS page_width VARCHAR(32) DEFAULT ''",
        "ALTER TABLE cert_templates ADD COLUMN IF NOT EXISTS page_height VARCHAR(32) DEFAULT ''",
        "ALTER TABLE cert_templates ADD COLUMN IF NOT EXISTS page_unit VARCHAR(8) DEFAULT 'mm'",
        "ALTER TABLE cert_templates ADD COLUMN IF NOT EXISTS output_format VARCHAR(16) DEFAULT 'pdf'",
    ] as $sql) { try { DB::execute($sql); } catch (Throwable $e) {} }

    $name      = trim($_POST['name'] ?? '');
    $progCode  = strtoupper(trim($_POST['prog_code'] ?? 'COMP'));
    $desc      = $_POST['description'] ?? '';
    $orientation = strtolower(trim((string)($_POST['orientation'] ?? 'landscape')));
    if (!in_array($orientation, ['portrait', 'landscape'], true)) $orientation = 'landscape';
    $file      = $_FILES['template_file'] ?? null;
    $fileOk    = $file && !empty($file['tmp_name']) && (int)($file['error'] ?? 0) === UPLOAD_ERR_OK;
    $tplLink   = trim((string)($_POST['template_link'] ?? ''));

    if (!$name || (!$fileOk && $tplLink === '')) err('Template name and template file or template link are required');

    if ($fileOk) {
        $ext = strtolower('.' . pathinfo((string)$file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, $ALLOWED_EXT, true)) err('Unsupported format. Upload a DOCX (Google Docs) or PPTX (Google Slides) template. Allowed: ' . implode(', ', $ALLOWED_EXT), 422);

        $filename = bin2hex(random_bytes(16)) . $ext;
        $filepath = $UPLOAD_DIR_TPL . '/' . $filename;
        if (!move_uploaded_file($file['tmp_name'], $filepath)) err('Could not save the uploaded template file.', 500);
    } else {
        $resolved = cert_resolve_template_link($tplLink);
        if (!empty($resolved['error'])) err($resolved['error'], 422);
        $downloaded = cert_download_template_link($resolved['url'], $UPLOAD_DIR_TPL);
        if (!empty($downloaded['error'])) err($downloaded['error'], 422);
        $filename = $downloaded['filename'];
        $ext = $downloaded['ext'];
        $filepath = $downloaded['path'];
    }

    // Detect placeholders in text-based templates (DOCX/PPTX are ZIP packages).
    $foundRaw = []; // raw token used in template => mapped detail field
    $detectedImage = false;
    $detectedSignature = false;
    $detectedQr = false;
    $scanText = '';
    if (in_array($ext, ['.docx', '.pptx'], true) && class_exists('ZipArchive')) {
        $z = new ZipArchive();
        if ($z->open($filepath) === true) {
            if ($ext === '.pptx') {
                for ($si = 1; $si <= 30; $si++) {
                    $one = $z->getFromName('ppt/slides/slide' . $si . '.xml');
                    if ($one !== false) $scanText .= ' ' . strip_tags($one);
                }
            } else {
                $xml = $z->getFromName('word/document.xml');
                if ($xml !== false) $scanText = strip_tags($xml);
            }
            $z->close();
        }
        if ($scanText !== '') {
            if (preg_match_all('/\{\{\s*([^{}]+?)\s*\}\}|\{\s*([^{}]+?)\s*\}|<<\s*([^>]+?)\s*>>/', $scanText, $pm, PREG_SET_ORDER)) {
                foreach ($pm as $one) {
                    $raw = trim((string)($one[1] !== '' ? $one[1] : ($one[2] !== '' ? $one[2] : ($one[3] ?? ''))));
                    if ($raw === '') continue;
                    $ck = cert_canonical_key($raw);
                    if ($ck === 'image') $detectedImage = true;
                    if ($ck === 'signature') $detectedSignature = true;
                    if ($ck === 'qr') $detectedQr = true;
                    $foundRaw[$raw] = $ck;
                }
            }
        }
    }
    $useImage = !empty($_POST['has_image_placeholder']) || $detectedImage;
    $imageWidth = intval($_POST['image_width'] ?? 0);
    $imageHeight = intval($_POST['image_height'] ?? 0);
    if ($useImage) {
        if ($imageWidth <= 0 || $imageHeight <= 0) {
            err('Template uses {image}. Please provide candidate photo width and height in pixels.', 422);
        }
        $imageWidth = max(10, min(2000, $imageWidth));
        $imageHeight = max(10, min(2000, $imageHeight));
        if (!isset($foundRaw['image'])) {
            $hasImageToken = false;
            foreach ($foundRaw as $rawTok => $ck) { if ($ck === 'image') { $hasImageToken = true; break; } }
            if (!$hasImageToken) $foundRaw['image'] = 'image';
        }
    }
    $useSignature = !empty($_POST['has_signature_placeholder']) || $detectedSignature;
    $signatureWidth = intval($_POST['signature_width'] ?? 200) ?: 200;
    $signatureHeight = intval($_POST['signature_height'] ?? 60) ?: 60;
    if ($useSignature) {
        $signatureWidth = max(10, min(2000, $signatureWidth));
        $signatureHeight = max(10, min(2000, $signatureHeight));
        if (!isset($foundRaw['signature'])) {
            $hasSignToken = false;
            foreach ($foundRaw as $rawTok => $ck) { if ($ck === 'signature') { $hasSignToken = true; break; } }
            if (!$hasSignToken) $foundRaw['signature'] = 'signature';
        }
    }
    $useQr = !empty($_POST['has_qr_placeholder']) || $detectedQr;
    $qrWidth = intval($_POST['qr_width'] ?? 120) ?: 120;
    $qrHeight = intval($_POST['qr_height'] ?? 120) ?: 120;
    if ($useQr) {
        $qrWidth = max(10, min(2000, $qrWidth));
        $qrHeight = max(10, min(2000, $qrHeight));
        if (!isset($foundRaw['qr'])) {
            $hasQrToken = false;
            foreach ($foundRaw as $rawTok => $ck) { if ($ck === 'qr') { $hasQrToken = true; break; } }
            if (!$hasQrToken) $foundRaw['qr'] = 'qr';
        }
    }

    // Optional image to add on the certificate (logo, seal, signature, photo, etc.).
    $imageFilename = '';
    $imageExt = '';
    $imgFile = $_FILES['cert_image'] ?? null;
    if ($imgFile && !empty($imgFile['tmp_name']) && (int)($imgFile['error'] ?? 0) === 0) {
        $iext = strtolower('.' . pathinfo((string)$imgFile['name'], PATHINFO_EXTENSION));
        if (in_array($iext, ['.png', '.jpg', '.jpeg', '.webp'], true)) {
            $imageFilename = bin2hex(random_bytes(16)) . $iext;
            move_uploaded_file($imgFile['tmp_name'], $UPLOAD_DIR_TPL . '/' . $imageFilename);
            $imageExt = $iext;
        }
    }

    $tpl = DB::insert('cert_templates', [
        'name'           => $name,
        'prog_code'      => $progCode,
        'description'    => $desc,
        'filename'       => $filename,
        'ext'            => $ext,
        'orientation'    => $orientation,
        'page_size'      => trim((string)($_POST['page_size'] ?? 'A4')) ?: 'A4',
        'page_width'     => trim((string)($_POST['page_width'] ?? '')),
        'page_height'    => trim((string)($_POST['page_height'] ?? '')),
        'page_unit'      => trim((string)($_POST['page_unit'] ?? 'mm')) ?: 'mm',
        'output_format'  => 'pdf',
        'image_filename' => $imageFilename,
        'image_ext'      => $imageExt,
        'uploaded_by'    => $claims['email'] ?? '',
        'placeholders'   => array_keys($foundRaw),
        'placeholder_map' => $foundRaw,
        'has_image_placeholder' => $useImage ? 1 : 0,
        'image_width'    => $useImage ? $imageWidth : 120,
        'image_height'   => $useImage ? $imageHeight : 150,
        'has_signature_placeholder' => $useSignature ? 1 : 0,
        'signature_width' => $signatureWidth,
        'signature_height' => $signatureHeight,
        'has_qr_placeholder' => $useQr ? 1 : 0,
        'qr_width' => $useQr ? $qrWidth : 120,
        'qr_height' => $useQr ? $qrHeight : 120,
    ]);
    $tpl['placeholders'] = array_keys($foundRaw);
    $tpl['placeholder_map'] = $foundRaw;
    ok($tpl, 'Template uploaded successfully', 201);
}

// ── Edit an uploaded template (details, sizes, or replace the design file) ──
// The template ID stays the same, so already issued certificates stay linked.
if (preg_match('#^/templates/([^/]+)$#', $path, $matches) && $method === 'POST') {
    $claims = require_auth();
    if (!in_array($claims['role'] ?? '', ['super_admin'])) err('Unauthorized', 403);
    $tid = $matches[1];
    $tpl = DB::findOne('cert_templates', '_id', $tid);
    if (!$tpl) err('Template not found', 404);
    $data = !empty($_POST) ? $_POST : get_request_data();

    $name = trim((string)($data['name'] ?? ($tpl['name'] ?? '')));
    if ($name === '') err('Template name is required.', 422);
    $progCode = strtoupper(trim((string)($data['prog_code'] ?? ($tpl['prog_code'] ?? 'COMP'))));
    if ($progCode === '') $progCode = 'COMP';
    $orientation = strtolower(trim((string)($data['orientation'] ?? ($tpl['orientation'] ?? 'landscape'))));
    if (!in_array($orientation, ['portrait', 'landscape'], true)) $orientation = 'landscape';

    $upd = [
        'name'        => $name,
        'prog_code'   => $progCode,
        'description' => (string)($data['description'] ?? ($tpl['description'] ?? '')),
        'orientation' => $orientation,
    ];
    if (array_key_exists('page_size', $data) && trim((string)$data['page_size']) !== '') {
        $upd['page_size'] = trim((string)$data['page_size']);
        $upd['page_width']  = trim((string)($data['page_width'] ?? ''));
        $upd['page_height'] = trim((string)($data['page_height'] ?? ''));
        $upd['page_unit']   = trim((string)($data['page_unit'] ?? 'mm')) ?: 'mm';
    }

    // Optional: replace the template design file or link.
    $file = $_FILES['template_file'] ?? null;
    $fileOk = $file && !empty($file['tmp_name']) && (int)($file['error'] ?? 0) === UPLOAD_ERR_OK;
    $tplLink = trim((string)($data['template_link'] ?? ''));
    $oldFpathToDelete = null;
    $replacedDesign = ($fileOk || $tplLink !== '');
    if ($fileOk || $tplLink !== '') {
        if ($fileOk) {
            $ext = strtolower('.' . pathinfo((string)$file['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, $ALLOWED_EXT, true)) err('Unsupported format. Upload a DOCX (Google Docs) or PPTX (Google Slides) template. Allowed: ' . implode(', ', $ALLOWED_EXT), 422);
            $filename = bin2hex(random_bytes(16)) . $ext;
            $filepath = $UPLOAD_DIR_TPL . '/' . $filename;
            if (!move_uploaded_file($file['tmp_name'], $filepath)) err('Could not save the uploaded template file.', 500);
        } else {
            $resolved = cert_resolve_template_link($tplLink);
            if (!empty($resolved['error'])) err($resolved['error'], 422);
            $downloaded = cert_download_template_link($resolved['url'], $UPLOAD_DIR_TPL);
            if (!empty($downloaded['error'])) err($downloaded['error'], 422);
            $filename = $downloaded['filename'];
            $ext = $downloaded['ext'];
            $filepath = $downloaded['path'];
        }

        // Find placeholders in the new design (same rules as upload).
        $foundRaw = [];
        $scanText = '';
        if (class_exists('ZipArchive')) {
            $z = new ZipArchive();
            if ($z->open($filepath) === true) {
                if ($ext === '.pptx') {
                    for ($si = 1; $si <= 30; $si++) {
                        $one = $z->getFromName('ppt/slides/slide' . $si . '.xml');
                        if ($one !== false) $scanText .= ' ' . strip_tags($one);
                    }
                } else {
                    $xml = $z->getFromName('word/document.xml');
                    if ($xml !== false) $scanText = strip_tags($xml);
                }
                $z->close();
            }
            if ($scanText !== '' && preg_match_all('/\{\{\s*([^{}]+?)\s*\}\}|\{\s*([^{}]+?)\s*\}|<<\s*([^>]+?)\s*>>/', $scanText, $pm, PREG_SET_ORDER)) {
                foreach ($pm as $one) {
                    $raw = trim((string)($one[1] !== '' ? $one[1] : ($one[2] !== '' ? $one[2] : ($one[3] ?? ''))));
                    if ($raw === '') continue;
                    $foundRaw[$raw] = cert_canonical_key($raw);
                }
            }
        }
        // Keep existing placeholder mappings for tokens that still exist in the new design.
        $oldMap = cert_placeholder_map_stored($tpl['placeholder_map'] ?? []);
        $newMap = [];
        foreach ($foundRaw as $raw => $ck) {
            $newMap[$raw] = isset($oldMap[$raw]) && $oldMap[$raw] !== '' ? $oldMap[$raw] : $ck;
        }
        $upd['filename'] = $filename;
        $upd['ext'] = $ext;
        $upd['placeholders'] = array_keys($newMap);
        $upd['placeholder_map'] = $newMap;
        $newTargets = array_values($newMap);
        $upd['has_image_placeholder'] = in_array('image', $newTargets, true) ? 1 : 0;
        $upd['has_signature_placeholder'] = in_array('signature', $newTargets, true) ? 1 : 0;
        $upd['has_qr_placeholder'] = in_array('qr', $newTargets, true) ? 1 : 0;
        $oldFpath = $UPLOAD_DIR_TPL . '/' . ($tpl['filename'] ?? '');
        if (($tpl['filename'] ?? '') !== '' && is_file($oldFpath)) $oldFpathToDelete = $oldFpath;
    }

    // Optional flags and picture sizes.
    if (array_key_exists('has_image_placeholder', $data)) $upd['has_image_placeholder'] = !empty($data['has_image_placeholder']) ? 1 : ($replacedDesign ? ($upd['has_image_placeholder'] ?? 0) : 0);
    if (array_key_exists('image_width', $data) && intval($data['image_width']) > 0) $upd['image_width'] = max(10, min(2000, intval($data['image_width'])));
    if (array_key_exists('image_height', $data) && intval($data['image_height']) > 0) $upd['image_height'] = max(10, min(2000, intval($data['image_height'])));
    if (array_key_exists('has_signature_placeholder', $data)) $upd['has_signature_placeholder'] = !empty($data['has_signature_placeholder']) ? 1 : ($replacedDesign ? ($upd['has_signature_placeholder'] ?? 0) : 0);
    if (array_key_exists('signature_width', $data) && intval($data['signature_width']) > 0) $upd['signature_width'] = max(10, min(2000, intval($data['signature_width'])));
    if (array_key_exists('signature_height', $data) && intval($data['signature_height']) > 0) $upd['signature_height'] = max(10, min(2000, intval($data['signature_height'])));
    if (array_key_exists('has_qr_placeholder', $data)) $upd['has_qr_placeholder'] = !empty($data['has_qr_placeholder']) ? 1 : ($replacedDesign ? ($upd['has_qr_placeholder'] ?? 0) : 0);
    if (array_key_exists('qr_width', $data) && intval($data['qr_width']) > 0) $upd['qr_width'] = max(10, min(2000, intval($data['qr_width'])));
    if (array_key_exists('qr_height', $data) && intval($data['qr_height']) > 0) $upd['qr_height'] = max(10, min(2000, intval($data['qr_height'])));

    $usesImage = !empty($upd['has_image_placeholder'] ?? $tpl['has_image_placeholder']);
    $imgW = intval($upd['image_width'] ?? ($tpl['image_width'] ?? 0));
    $imgH = intval($upd['image_height'] ?? ($tpl['image_height'] ?? 0));
    if ($usesImage && ($imgW <= 0 || $imgH <= 0)) err('Template uses {image}. Provide candidate photo width and height in pixels.', 422);

    DB::updateOne('cert_templates', $tid, $upd);
    if ($oldFpathToDelete && is_file($oldFpathToDelete)) @unlink($oldFpathToDelete);

    $fresh = DB::findOne('cert_templates', '_id', $tid);
    if ($fresh) {
        $map = cert_template_map($fresh);
        $fresh['placeholder_map'] = $map;
        $fresh['placeholders'] = array_keys($map);
    }
    ok($fresh ?: $upd, 'Template updated successfully');
}

// ── Placeholder detail definitions ───────────────────────────
if ($path === '/placeholder-defs' && $method === 'GET') {
    require_auth();
    $defs = [];
    foreach (cert_placeholder_defs() as $token => $label) {
        $clean = trim((string)$token, '{}');
        $defs[] = ['key' => cert_canonical_key($clean), 'token' => (string)$token, 'label' => $label];
    }
    ok($defs);
}

// ── List templates ───────────────────────────────────────────
if ($path === '/templates' && $method === 'GET') {
    require_auth();
    $templates = DB::findAll('cert_templates');
    foreach ($templates as &$tplRow) {
        $map = cert_template_map($tplRow);
        $tplRow['placeholder_map'] = $map;
        if (!is_array($tplRow['placeholders'] ?? null)) $tplRow['placeholders'] = array_keys($map);
        else {
            $seen = [];
            foreach ($tplRow['placeholders'] as $tok) {
                $tok = trim((string)$tok);
                if ($tok !== '') $seen[$tok] = true;
            }
            if (!empty($tplRow['has_image_placeholder']) && !isset($seen['image'])) $seen['image'] = true;
            if (!empty($tplRow['has_qr_placeholder']) && !isset($seen['qr'])) $seen['qr'] = true;
            $tplRow['placeholders'] = array_keys($seen);
        }
    }
    unset($tplRow);
    ok($templates);
}

// ── Save placeholder mapping on a template ───────────────────
if (preg_match('#^/templates/([^/]+)/mapping$#', $path, $matches) && $method === 'PUT') {
    require_role('super_admin', 'org_member');
    $data = get_request_data();
    $mapping = $data['placeholder_map'] ?? $data['mapping'] ?? [];
    if (is_string($mapping)) {
        $decodedMap = json_decode($mapping, true);
        $mapping = is_array($decodedMap) ? $decodedMap : [];
    }
    $cleanMap = [];
    if (is_array($mapping)) {
        foreach ($mapping as $rawTok => $target) {
            $rawTok = trim((string)$rawTok);
            if ($rawTok === '') continue;
            $targetKey = cert_map_target_key($target);
            if ($targetKey === '') continue;
            $cleanMap[$rawTok] = $targetKey;
        }
    }
    $upd = ['placeholder_map' => $cleanMap];
    $mapHasImage = in_array('image', $cleanMap, true);
    $mapHasSign = in_array('signature', $cleanMap, true);
    $mapHasQr = in_array('qr', $cleanMap, true);
    if ($mapHasImage || array_key_exists('has_image_placeholder', $data)) {
        $upd['has_image_placeholder'] = ($mapHasImage || !empty($data['has_image_placeholder'])) ? 1 : 0;
    }
    if (array_key_exists('image_width', $data)) $upd['image_width'] = max(10, min(2000, intval($data['image_width']) ?: 120));
    if (array_key_exists('image_height', $data)) $upd['image_height'] = max(10, min(2000, intval($data['image_height']) ?: 150));
    if ($mapHasSign || array_key_exists('has_signature_placeholder', $data)) {
        $upd['has_signature_placeholder'] = ($mapHasSign || !empty($data['has_signature_placeholder'])) ? 1 : 0;
    }
    if (array_key_exists('signature_width', $data)) $upd['signature_width'] = max(10, min(2000, intval($data['signature_width']) ?: 200));
    if (array_key_exists('signature_height', $data)) $upd['signature_height'] = max(10, min(2000, intval($data['signature_height']) ?: 60));
    if ($mapHasQr || array_key_exists('has_qr_placeholder', $data)) {
        $upd['has_qr_placeholder'] = ($mapHasQr || !empty($data['has_qr_placeholder'])) ? 1 : 0;
    }
    if (array_key_exists('qr_width', $data)) $upd['qr_width'] = max(10, min(2000, intval($data['qr_width']) ?: 120));
    if (array_key_exists('qr_height', $data)) $upd['qr_height'] = max(10, min(2000, intval($data['qr_height']) ?: 120));
    DB::updateOne('cert_templates', $matches[1], $upd);
    ok(['placeholder_map' => $cleanMap], 'Placeholder mapping saved.');
}

// ── Get single template ──────────────────────────────────────
if (preg_match('#^/templates/([^/]+)$#', $path, $matches) && $method === 'GET') {
    require_auth();
    $tpl = DB::findOne('cert_templates', '_id', $matches[1]);
    if (!$tpl) err('Template not found', 404);
    ok($tpl);
}

// ── Delete template ──────────────────────────────────────────
if (preg_match('#^/templates/([^/]+)$#', $path, $matches) && $method === 'DELETE') {
    $claims = require_auth();
    if (!in_array($claims['role'] ?? '', ['super_admin'])) err('Unauthorized', 403);
    $tid = $matches[1];
    $tpl = DB::findOne('cert_templates', '_id', $tid);
    if (!$tpl) err('Template not found', 404);
    $fpath = $UPLOAD_DIR_TPL . '/' . ($tpl['filename'] ?? '');
    if (file_exists($fpath)) unlink($fpath);
    DB::deleteOne('cert_templates', $tid);
    ok(null, 'Template deleted');
}

// ── Generate certificates ────────────────────────────────────
if ($path === '/generate' && $method === 'POST') {
    $claims = require_auth();
    if (!in_array($claims['role'] ?? '', ['super_admin'])) err('Unauthorized', 403);

    $data         = get_request_data();
    $tid          = trim((string)($data['template_id'] ?? ''));
    if ($tid === '') err('Please select a certificate template before generating certificates.', 422);
    $templateDoc  = DB::findOne('cert_templates', '_id', $tid);
    if (!$templateDoc || empty($templateDoc['filename'])) err('Certificate template not found.', 404);
    $progCode     = strtoupper($data['prog_code'] ?? 'COMP');
    $mode         = $data['mode'] ?? 'manual';
    $participants = $data['participants'] ?? [];

    // Automatic mode
    if ($mode === 'automatic' && !empty($data['competition_id'])) {
        $comp = DB::findOne('competitions', '_id', $data['competition_id']);
        if (!$comp) err('Competition not found', 404);
        $registrations = DB::findMany('competition_registrations', 'comp_id', $data['competition_id']);
        $participants = array_map(fn($r) => [
            'name'    => $r['name'] ?? '',
            'email'   => $r['email'] ?? '',
            'program' => $comp['title'] ?? '',
        ], $registrations);
    }

    if (empty($participants)) err('No participants provided');

    $generated = [];
    foreach ($participants as $p) {
        $certId  = DB::genCertId($progCode);
        $certNum = $certId;

        $replacements = cert_build_vars($p, $certNum, $progCode);
        if (!empty($data['placeholder_map'])) $templateDoc = cert_template_apply_map($templateDoc, $data['placeholder_map']);

        $genFilename = null;
        if ($templateDoc && !empty($templateDoc['filename'])) {
            $genFilename = cert_generate_from_template($templateDoc, $p, $certNum, $progCode);
        }

        $certRecord = DB::insert('certificates', [
            'cert_number'        => $certNum,
            'participant_name'   => $p['name'] ?? '',
            'participant_email'  => $p['email'] ?? '',
            'program'            => $p['program'] ?? '',
            'prog_code'          => $progCode,
            'cert_type'          => $p['cert_type'] ?? 'Participation',
            'template_id'        => $tid,
            'filename'           => $genFilename,
            'replacements'       => $replacements,
            'status'             => 'issued',
            'issued_at'          => gmdate('Y-m-d\TH:i:s\Z'),
        ]);

        $generated[] = [
            'cert_number' => $certNum,
            'name'        => $p['name'] ?? '',
            'id'          => $certRecord['_id'],
        ];

        try {
            send_certificate_issued($p['email'] ?? '', $p['name'] ?? '', $certNum, $progCode, $p['program'] ?? '');
        } catch (Exception $e) {}
    }

    ok([
        'generated'    => count($generated),
        'certificates' => $generated,
    ], count($generated) . ' certificates generated successfully');
}

// ── Download certificate ─────────────────────────────────────
if (preg_match('#^/download/([^/]+)$#', $path, $matches) && $method === 'GET') {
    require_auth();
    $cert = DB::findOne('certificates', '_id', $matches[1]);
    if (!$cert) err('Certificate not found', 404);
    if (!empty($cert['filename'])) {
        $fpath = $CERT_OUT . '/' . $cert['filename'];
        if (file_exists($fpath)) {
            $ext = strtolower((string)pathinfo($cert['filename'], PATHINFO_EXTENSION));
            $mimes = ['pdf'=>'application/pdf','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif','docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document','doc'=>'application/msword','pptx'=>'application/vnd.openxmlformats-officedocument.presentationml.presentation','xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
            $mime = $mimes[$ext] ?? 'application/octet-stream';
            $view = isset($_GET['view']) && $_GET['view'] === '1';
            // Office files cannot open inline in a browser: show a PDF copy for View.
            if ($view && in_array($ext, ['pptx', 'ppt', 'docx', 'doc'], true)) {
                $pdfPath = cert_convert_to_pdf($fpath, '.' . $ext);
                if ($pdfPath && is_file($pdfPath)) {
                    header('Content-Type: application/pdf');
                    header('Content-Disposition: inline; filename="' . pathinfo($cert['filename'], PATHINFO_FILENAME) . '.pdf"');
                    readfile($pdfPath);
                    @unlink($pdfPath);
                    exit;
                }
            }
            header('Content-Type: ' . $mime);
            header('Content-Disposition: ' . ($view ? 'inline' : 'attachment') . '; filename="' . $cert['filename'] . '"');
            readfile($fpath);
            exit;
        }
    }
    err('Certificate file not yet generated. Contact admin.', 404);
}

// ── Upload participants via Excel ────────────────────────────
if ($path === '/participants/upload' && $method === 'POST') {
    $claims = require_auth();
    if (!in_array($claims['role'] ?? '', ['super_admin'])) err('Unauthorized', 403);

    $file = $_FILES['excel_file'] ?? null;
    if (!$file) err('Excel file required');

    $ext = strtolower('.' . pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['.xlsx','.xls','.csv'])) {
        err('Only .xlsx, .xls, .csv files supported');
    }

    // CSV parsing (basic — for xlsx, use PhpSpreadsheet)
    if ($ext === '.csv') {
        $handle = fopen($file['tmp_name'], 'r');
        $headers = fgetcsv($handle);
        $participants = [];
        while (($row = fgetcsv($handle)) !== false) {
            $p = [];
            foreach ($headers as $i => $h) {
                $p[trim($h)] = trim($row[$i] ?? '');
            }
            if (array_filter($p)) $participants[] = $p;
        }
        fclose($handle);
        ok(['count' => count($participants), 'participants' => $participants, 'headers' => $headers],
           count($participants) . ' participants loaded');
    }

    err('For .xlsx/.xls files, install PhpSpreadsheet. CSV files are supported out of the box.');
}

err('Endpoint not found', 404);
