<?php
// =============================================================
//  utils.php — Shared helpers (PHP port of utils.py)
// =============================================================

require_once __DIR__ . '/config.php';

/**
 * Check if file extension is allowed.
 */
function allowed_file(string $filename): bool {
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    return in_array($ext, ALLOWED_EXTENSIONS);
}

/**
 * Save an uploaded file safely. Returns stored filename or null.
 */
function save_upload(?array $fileObj, string $subfolder): ?string {
    if (!$fileObj || ($fileObj['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return null;
    if (!is_uploaded_file($fileObj['tmp_name'])) return null;
    if (($fileObj['size'] ?? 0) <= 0 || ($fileObj['size'] ?? 0) > MAX_UPLOAD_SIZE) return null;
    if (strpos($fileObj['name'], "\0") !== false) return null;
    // Reject dangerous double extensions (e.g. file.php.jpg, file.html.png)
    if (preg_match('/\.(php\d?|phtml|phar|html?|xhtml|svg|js|exe|bat|cmd|sh)(\.|$)/i', $fileObj['name'])) return null;
    if (!allowed_file($fileObj['name'])) return null;

    // Only allow a single safe subfolder name (prevents path traversal)
    $subfolder = preg_replace('/[^a-zA-Z0-9_\-]/', '', $subfolder);
    if ($subfolder === '') return null;

    $ext = strtolower(pathinfo($fileObj['name'], PATHINFO_EXTENSION));
    $fname = bin2hex(random_bytes(16)) . '.' . $ext;
    $dest = UPLOAD_DIR . '/' . $subfolder . '/' . $fname;

    $dir = dirname($dest);
    if (!is_dir($dir)) mkdir($dir, 0755, true);

    if (move_uploaded_file($fileObj['tmp_name'], $dest)) {
        return $fname;
    }
    return null;
}

/**
 * Hash a password using bcrypt.
 */
function hash_password(string $pw): string {
    return password_hash($pw, PASSWORD_BCRYPT);
}

/**
 * Verify a password against a hash.
 */
function check_password(string $pw, string $hashed): bool {
    return password_verify($pw, $hashed);
}

/**
 * Return a success JSON response.
 */
function ok($data = null, string $msg = 'success', int $code = 200): void {
    http_response_code($code);
    $resp = ['success' => true, 'message' => $msg];
    if ($data !== null) $resp['data'] = $data;
    echo json_encode($resp, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Return an error JSON response.
 */
function err(string $msg = 'error', int $code = 400, $details = null): void {
    http_response_code($code);
    $resp = ['success' => false, 'message' => $msg];
    if ($details) $resp['details'] = $details;
    echo json_encode($resp, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Validate required fields. Returns array of missing field names.
 */
function validate_required(array $data, array $fields): array {
    $missing = [];
    foreach ($fields as $f) {
        if (empty($data[$f])) $missing[] = $f;
    }
    return $missing;
}

/**
 * Validate a membership form age value. Returns the age, or stops with a clear error.
 */
function validated_age($raw, int $min, int $max): int {
    $s = trim((string)$raw);
    if (!preg_match('/^\d{1,3}$/', $s)) {
        err('Please enter Age as a number between ' . $min . ' and ' . $max . '.', 422);
    }
    $age = intval($s);
    if ($age < $min || $age > $max) {
        err('Age must be between ' . $min . ' and ' . $max . ' years. Please check your Date of Birth and Age.', 422);
    }
    return $age;
}



/**
 * Get request body as JSON or form data.
 */
function get_request_data(): array {
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'application/json') !== false) {
        $body = file_get_contents('php://input');
        return json_decode($body, true) ?: [];
    }
    return array_merge($_POST, $_GET);
}

/**
 * Sanitize rich HTML content (content & publications, rich emails).
 * Keeps formatting tags, text colours/sizes and images. Removes scripts,
 * event handlers and unsafe URLs.
 */
function sanitize_html_content(string $html): string {
    $html = trim($html);
    if ($html === '') return '';
    $allowedTags = ['p','br','div','span','b','strong','i','em','u','s','strike','del','sub','sup','h1','h2','h3','h4','ul','ol','li','blockquote','a','img','hr','table','thead','tbody','tr','td','th','figure','figcaption','pre','code','font'];
    if (!class_exists('DOMDocument')) {
        $clean = strip_tags($html, '<' . implode('><', $allowedTags) . '>');
        return preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean);
    }
    $prev = libxml_use_internal_errors(true);
    $doc = new DOMDocument('1.0', 'UTF-8');
    $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>';
    $doc->loadHTML($wrapped, LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $body = $doc->getElementsByTagName('body')->item(0);
    if (!$body) return '';

    $allowedStyles = ['color','background','background-color','font-size','font-weight','font-style','font-family','text-decoration','text-align','line-height','width','height','max-width','margin','margin-top','margin-bottom','margin-left','margin-right','padding','padding-top','padding-bottom','padding-left','padding-right','border','border-top','border-bottom','border-left','border-right','border-radius','vertical-align','letter-spacing'];
    $tagAttrs = [
        'a' => ['href','target','rel','title'],
        'img' => ['src','alt','title','width','height'],
        'td' => ['colspan','rowspan','width','height','align','valign'],
        'th' => ['colspan','rowspan','width','height','align','valign'],
        'table' => ['border','cellpadding','cellspacing','width'],
        'font' => ['color','face','size'],
        'div' => ['align'],
        'p' => ['align'],
    ];
    $safeUrl = function (string $u, bool $forImg = false): string {
        $u = trim(html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $low = strtolower(preg_replace('/[\x00-\x20]+/', '', $u));
        if ($low === '') return '';
        if (preg_match('#^(https?://|mailto:|tel:|\#)#', $low)) return $u;
        if ($u[0] === '/' && substr($u, 0, 2) !== '//') return $u;
        if ($forImg && preg_match('#^data:image/(png|jpe?g|gif|webp);base64,#', $low)) return $u;
        return '';
    };
    $cleanStyle = function (string $style) use ($allowedStyles): string {
        $out = [];
        foreach (explode(';', $style) as $part) {
            if (strpos($part, ':') === false) continue;
            [$prop, $val] = explode(':', $part, 2);
            $prop = strtolower(trim($prop));
            $val = trim($val);
            if (!in_array($prop, $allowedStyles, true) || $val === '') continue;
            $low = strtolower($val);
            if (preg_match('/url\s*\(|expression\s*\(|javascript:|@import|behavior\s*:/i', $low)) continue;
            $out[] = $prop . ':' . $val;
        }
        return implode(';', $out);
    };

    $walk = function (DOMNode $node) use (&$walk, $allowedTags, $tagAttrs, $allowedStyles, $cleanStyle, $safeUrl, $doc) {
        $children = [];
        foreach ($node->childNodes as $c) $children[] = $c;
        foreach ($children as $child) {
            if ($child->nodeType === XML_TEXT_NODE) continue;
            if ($child->nodeType === XML_COMMENT_NODE) { $node->removeChild($child); continue; }
            if ($child->nodeType !== XML_ELEMENT_NODE) { $node->removeChild($child); continue; }
            $tag = strtolower($child->nodeName);
            if (in_array($tag, ['script','style','iframe','object','embed','form','input','button','textarea','select','link','meta'], true)) {
                $node->removeChild($child);
                continue;
            }
            if (!in_array($tag, $allowedTags, true)) {
                // Unwrap unknown tags, keep their text content
                $walk($child);
                while ($child->firstChild) $node->insertBefore($child->firstChild, $child);
                $node->removeChild($child);
                continue;
            }
            $allowed = $tagAttrs[$tag] ?? [];
            $attrs = [];
            foreach ($child->attributes as $attr) $attrs[] = $attr->nodeName;
            foreach ($attrs as $an) {
                $a = strtolower($an);
                $val = $child->getAttribute($an);
                if ($a === 'style') {
                    $st = $cleanStyle($val);
                    if ($st !== '') $child->setAttribute('style', $st); else $child->removeAttribute($an);
                    continue;
                }
                if (!in_array($a, $allowed, true)) { $child->removeAttribute($an); continue; }
                if ($a === 'href') {
                    $su = $safeUrl($val, false);
                    if ($su === '') $child->removeAttribute($an); else $child->setAttribute('href', $su);
                } elseif ($a === 'src') {
                    $su = $safeUrl($val, true);
                    if ($su === '') $child->removeAttribute($an); else $child->setAttribute('src', $su);
                } elseif ($a === 'target') {
                    if ($val !== '_blank' && $val !== '_self') $child->removeAttribute($an);
                    else { $child->setAttribute('target', $val); $child->setAttribute('rel', 'noopener noreferrer'); }
                } elseif (in_array($a, ['width','height','colspan','rowspan','border','cellpadding','cellspacing','size','align','valign'], true)) {
                    if (!preg_match('/^[0-9a-zA-Z%\-]+$/', trim($val))) $child->removeAttribute($an);
                }
            }
            $walk($child);
            if ($tag === 'img' && !$child->getAttribute('src')) $node->removeChild($child);
        }
    };
    $walk($body);
    $out = '';
    foreach ($body->childNodes as $c) $out .= $doc->saveHTML($c);
    return trim($out);
}

/**
 * Get state code from state name.
 */
function state_code(string $stateName): string {
    return DB::stateCode($stateName);
}

/**
 * Certificate placeholders. Both single {name} and double {{name}} braces are accepted.
 */
function cert_placeholder_defs(): array {
    return [
        '{name}' => 'Candidate full name',
        '{userid}' => 'User / Member / Student / Registration ID',
        '{email}' => 'Email address',
        '{mobile}' => 'Mobile number',
        '{gender}' => 'Gender',
        '{dob}' => 'Date of birth',
        '{age}' => 'Age',
        '{parentname}' => "Father's / Mother's name",
        '{address}' => 'Full residential address',
        '{pin}' => 'PIN code',
        '{state}' => 'State',
        '{district}' => 'District',
        '{institution}' => 'Institution / College name',
        '{govttype}' => 'Government ID type',
        '{govtnumber}' => 'Government ID number',
        '{declarationdate}' => 'Declaration / submission date',
        '{modeofsubmission}' => 'Mode of submission',
        '{program}' => 'Program / competition name',
        '{event}' => 'Event name',
        '{competition}' => 'Competition name',
        '{position}' => 'Certificate type / position',
        '{certificateno}' => 'Certificate number',
        '{date}' => 'Issue date',
        '{image}' => 'Candidate photo (asks width and height)',
        '{signature}' => 'Signature image (optional)',
    ];
}

function cert_normalize_key(string $key): string {
    return strtolower(preg_replace('/[^a-z0-9]+/i', '', $key));
}

function cert_canonical_key(string $key): string {
    $k = cert_normalize_key($key);
    $aliases = [
        'fullname' => 'name', 'participantname' => 'name', 'candidatename' => 'name', 'candidatefullname' => 'name', 'holdername' => 'name', 'recipientname' => 'name',
        'id' => 'userid', 'memberid' => 'userid', 'studentid' => 'userid', 'registrationid' => 'userid', 'participantid' => 'userid', 'userid' => 'userid',
        'mail' => 'email', 'mailid' => 'email', 'emailid' => 'email',
        'phone' => 'mobile', 'contact' => 'mobile', 'contactnumber' => 'mobile', 'mobilenumber' => 'mobile',
        'fathername' => 'parentname', 'mothername' => 'parentname', 'parentname' => 'parentname',
        'pincode' => 'pin', 'postalcode' => 'pin',
        'collage' => 'institution', 'college' => 'institution', 'institutename' => 'institution', 'institute' => 'institution', 'collegename' => 'institution', 'institutioncollegename' => 'institution', 'school' => 'institution', 'schoolname' => 'institution', 'university' => 'institution', 'universityname' => 'institution',
        'issueddate' => 'date', 'issuedat' => 'date', 'dateofissue' => 'date',
        'govtidtype' => 'govttype', 'governmentidtype' => 'govttype', 'govttype' => 'govttype',
        'govtidnumber' => 'govtnumber', 'governmentidnumber' => 'govtnumber', 'govtnumber' => 'govtnumber',
        'timestamp' => 'declarationdate', 'declarationdate' => 'declarationdate',
        'modeofsubmission' => 'modeofsubmission',
        'certificateno' => 'certificateno', 'certno' => 'certificateno', 'certificatenumber' => 'certificateno', 'certnumber' => 'certificateno',
        'photourl' => 'image', 'photo' => 'image', 'image' => 'image', 'imagephoto' => 'image', 'candidatephoto' => 'image', 'candidateimage' => 'image', 'img' => 'image',
        'signurl' => 'signature', 'sign' => 'signature', 'signature' => 'signature', 'imagesignature' => 'signature',
        'qr' => 'qr', 'qrcode' => 'qr', 'qr_code' => 'qr', 'qrurl' => 'qr', 'qrimage' => 'qr',
        'type' => 'position', 'certtype' => 'position', 'position' => 'position',
        'eventname' => 'event', 'completionname' => 'competition', 'competitionname' => 'competition',
        'programname' => 'program',
    ];
    return $aliases[$k] ?? $k;
}

function cert_vars_normalize(array $vars): array {
    $out = [];
    foreach ($vars as $k => $v) {
        if (is_array($v) || is_object($v)) continue;
        $ck = cert_canonical_key((string)$k);
        if ($ck !== '') $out[$ck] = (string)($v ?? '');
    }
    return $out;
}

function cert_build_vars(array $p, string $certNum, string $progCode = ''): array {
    $extra = is_array($p['extra'] ?? null) ? $p['extra'] : [];
    $merged = array_merge($p, $extra);
    $vars = [
        'name' => (string)($p['name'] ?? $p['participant_name'] ?? $p['fullname'] ?? $p['holder_name'] ?? ''),
        'userid' => (string)($p['userid'] ?? $p['participant_id'] ?? $p['registration_id'] ?? $p['user_id'] ?? ''),
        'email' => (string)($p['email'] ?? $p['participant_email'] ?? ''),
        'mobile' => (string)($p['mobile'] ?? $p['participant_mobile'] ?? ''),
        'program' => trim((string)($p['program'] ?? '')),
        'event' => (string)($p['event_name'] ?? $p['event'] ?? ''),
        'competition' => (string)($p['competition_name'] ?? $p['competition'] ?? ''),
        'position' => (string)($p['cert_type'] ?? $p['position'] ?? $p['type'] ?? ''),
        'certificateno' => $certNum,
        'institution' => trim((string)($p['institution'] ?? $p['institution_name'] ?? $p['college'] ?? $p['college_name'] ?? $p['institute'] ?? '')),
        // Issued date placeholder: {date} always prints a readable issue date.
        'date' => (function () use ($p) {
            $raw = trim((string)($p['date'] ?? $p['issued_date'] ?? $p['issued_at'] ?? ''));
            if ($raw === '') return gmdate('d F Y');
            $ts = strtotime($raw);
            return $ts ? date('d F Y', $ts) : $raw;
        })(),
        'image' => (string)($p['image'] ?? $p['photo_url'] ?? $p['photo'] ?? $p['Photo_URL'] ?? $extra['Photo_URL'] ?? ''),
        'signature' => (string)($p['signature'] ?? $p['sign_url'] ?? $p['Sign_URL'] ?? $extra['Sign_URL'] ?? ''),
    ];
    foreach ($merged as $k => $v) {
        if (is_array($v) || is_object($v)) continue;
        $ck = cert_canonical_key((string)$k);
        if ($ck !== '' && (!isset($vars[$ck]) || $vars[$ck] === '')) $vars[$ck] = trim((string)($v ?? ''));
    }
    if ($vars['program'] === '' && ($vars['event'] !== '' || $vars['competition'] !== '')) {
        $vars['program'] = trim($vars['event'] . ($vars['event'] !== '' && $vars['competition'] !== '' ? ' — ' : '') . $vars['competition']);
    }
    if (($vars['age'] ?? '') === '' && ($vars['dob'] ?? '') !== '') {
        $ts = strtotime($vars['dob']);
        if ($ts) $vars['age'] = (string)max(0, intval((time() - $ts) / 31557600));
    }
    if (($vars['institution'] ?? '') === '') {
        foreach (['institution_name', 'institution', 'college_name', 'college', 'institute', 'school_name'] as $ik) {
            if (!empty($merged[$ik])) { $vars['institution'] = trim((string)$merged[$ik]); break; }
        }
    }
    if (($vars['declarationdate'] ?? '') === '') $vars['declarationdate'] = $vars['date'];
    if ($vars['date'] === '') $vars['date'] = gmdate('d F Y');
    return $vars;
}

function cert_map_target_key($value): string {
    $v = trim((string)$value);
    if ($v === '') return '';
    $v = preg_replace('/^\{\{\s*|\s*\}\}$/', '', $v);
    $v = preg_replace('/^\{\s*|\s*\}$/', '', $v);
    $v = preg_replace('/^<<\s*|\s*>>$/', '', $v);
    $v = trim((string)$v);
    return $v === '' ? '' : cert_canonical_key($v);
}

/** Decode a stored placeholder map (raw token => detail field). */
function cert_placeholder_map_stored($raw): array {
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($raw)) return [];
    $out = [];
    foreach ($raw as $k => $v) {
        $k = trim((string)$k);
        if ($k === '' || in_array($k, ['image_width', 'image_height', 'signature_width', 'signature_height'], true)) continue;
        if (is_array($v) || is_object($v) || $v === null) continue;
        $target = cert_map_target_key($v);
        if ($target === '') continue;
        $out[$k] = $target;
    }
    return $out;
}

/** Normalized lookup table: normalized raw token => canonical detail field. */
function cert_placeholder_map_lookup(array $stored): array {
    $out = [];
    foreach (cert_placeholder_map_stored($stored) as $raw => $target) {
        $nk = cert_normalize_key((string)$raw);
        if ($nk !== '') $out[$nk] = $target;
    }
    return $out;
}

/** Get the placeholder map for a template row, deriving one when it is not stored. */
function cert_template_map(array $tpl): array {
    $map = cert_placeholder_map_stored($tpl['placeholder_map'] ?? []);
    $tokens = $tpl['placeholders'] ?? [];
    if (is_string($tokens)) {
        $decoded = json_decode($tokens, true);
        $tokens = is_array($decoded) ? $decoded : [];
    }
    if (is_array($tokens)) {
        foreach ($tokens as $tok) {
            $tok = trim((string)$tok);
            if ($tok === '') continue;
            $clean = trim((string)preg_replace('/^\{\{\s*|\s*\}\}$|^\{\s*|\s*\}$|^<<\s*|\s*>>$/', '', $tok));
            if ($clean === '') continue;
            if (!isset($map[$clean])) $map[$clean] = cert_canonical_key($clean);
        }
    }
    if (!empty($tpl['has_image_placeholder']) && !isset($map['image'])) $map['image'] = 'image';
    if (!empty($tpl['has_signature_placeholder']) && !isset($map['signature'])) $map['signature'] = 'signature';
    if (!empty($tpl['has_qr_placeholder']) && !isset($map['qr'])) $map['qr'] = 'qr';
    return $map;
}

/** Apply a mapping confirmed at issue time to the template row and refresh image/sign/qr flags. */
function cert_template_apply_map(array $tplDoc, $mapRaw): array {
    $map = cert_placeholder_map_stored($mapRaw);
    if (!$map) return $tplDoc;
    $tplDoc['placeholder_map'] = $map;
    $targets = array_values($map);
    $tplDoc['has_image_placeholder'] = in_array('image', $targets, true) ? 1 : 0;
    $tplDoc['has_signature_placeholder'] = in_array('signature', $targets, true) ? 1 : 0;
    $tplDoc['has_qr_placeholder'] = in_array('qr', $targets, true) ? 1 : 0;
    return $tplDoc;
}

function cert_render_text(string $text, array $vars, bool $xmlEscape = false, array $placeholderMap = []): string {
    if ($text === '') return $text;
    $vars = cert_vars_normalize($vars);
    $lookup = cert_placeholder_map_lookup($placeholderMap);
    return (string)preg_replace_callback('/\{\{\s*([^{}]+?)\s*\}\}|\{\s*([^{}]+?)\s*\}|<<\s*([^>]+?)\s*>>/', function ($m) use ($vars, $xmlEscape, $lookup) {
        $raw = trim((string)($m[1] !== '' ? $m[1] : ($m[2] !== '' ? $m[2] : ($m[3] ?? ''))));
        $nk = cert_normalize_key($raw);
        $key = $lookup[$nk] ?? cert_canonical_key($raw);
        if (in_array($key, ['image', 'signature', 'qr'], true)) return $m[0];
        if (!array_key_exists($key, $vars)) {
            $alt = cert_canonical_key($raw);
            if (array_key_exists($alt, $vars)) $key = $alt;
        }
        if (!array_key_exists($key, $vars)) return $m[0];
        $val = (string)$vars[$key];
        return $xmlEscape ? htmlspecialchars($val, ENT_XML1 | ENT_QUOTES, 'UTF-8') : $val;
    }, $text);
}

/**
 * Run-aware DOCX text placeholder replacement.
 * Word often splits a placeholder across several runs. This finds placeholders in the
 * joined paragraph text and writes the replacement in the run that starts the placeholder.
 * The run properties (font, size, colour, bold, etc.) stay unchanged, so the replaced text
 * keeps the same style and format as the placeholder.
 */
function cert_docx_replace_text_placeholders(string $docXml, array $vars, array $placeholderMap = []): string {
    if ($docXml === '' || stripos($docXml, '<w:p') === false) return $docXml;
    $vars = cert_vars_normalize($vars);
    $lookup = cert_placeholder_map_lookup($placeholderMap);
    $pattern = '/\{\{\s*([^{}]+?)\s*\}\}|\{\s*([^{}]+?)\s*\}|<<\s*([^>]+?)\s*>>/u';
    $resolve = function (string $raw) use ($vars, $lookup): ?string {
        $raw = trim($raw);
        if ($raw === '') return null;
        $nk = cert_normalize_key($raw);
        $key = $lookup[$nk] ?? cert_canonical_key($raw);
        if (in_array($key, ['image', 'signature', 'qr'], true)) return null;
        if (!array_key_exists($key, $vars) || (string)$vars[$key] === '') {
            $alt = cert_canonical_key($raw);
            if ($alt !== $key && array_key_exists($alt, $vars) && (string)$vars[$alt] !== '') $key = $alt;
        }
        if (!array_key_exists($key, $vars)) return null;
        return (string)$vars[$key];
    };
    $xmlEsc = fn(string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $setRunText = function (string $runXml, string $newText) use ($xmlEsc): string {
        $count = 0;
        return (string)preg_replace_callback('/(<w:t(?:\s[^>]*)?>)([^<]*)(<\/w:t>)/u', function ($tm) use (&$count, $newText, $xmlEsc) {
            $count++;
            $val = $count === 1 ? $newText : '';
            $open = $tm[1];
            if ($val !== '' && preg_match('/^\s|\s$/u', $val) && stripos($open, 'xml:space') === false) {
                $open = preg_replace('/^<w:t/', '<w:t xml:space="preserve"', $open);
            }
            return $open . $xmlEsc($val) . $tm[3];
        }, $runXml);
    };

    return (string)preg_replace_callback('/<w:p(?:\s[^>]*)?>.*?<\/w:p>/su', function ($pm) use ($pattern, $resolve, $setRunText) {
        $para = $pm[0];
        if (strpos($para, '{') === false && strpos($para, '<<') === false) return $para;
        if (!preg_match_all('/<w:r(?:\s[^>]*)?>.*?<\/w:r>/su', $para, $rm)) return $para;
        $runs = [];
        $combined = '';
        foreach ($rm[0] as $runXml) {
            $txt = '';
            if (preg_match_all('/<w:t(?:\s[^>]*)?>([^<]*)<\/w:t>/u', $runXml, $tm)) {
                foreach ($tm[1] as $t) $txt .= html_entity_decode($t, ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
            $runs[] = ['xml' => $runXml, 'start' => strlen($combined), 'len' => strlen($txt), 'text' => $txt];
            $combined .= $txt;
        }
        if ($combined === '' || !preg_match_all($pattern, $combined, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return $para;
        $edits = [];
        foreach ($mm as $m) {
            $raw = trim((string)($m[1][0] !== '' ? $m[1][0] : ($m[2][0] !== '' ? $m[2][0] : ($m[3][0] ?? ''))));
            $val = $resolve($raw);
            if ($val === null) continue;
            $edits[] = [$m[0][1], $m[0][1] + strlen($m[0][0]), $val];
        }
        if (!$edits) return $para;
        usort($edits, fn($a, $b) => $b[0] <=> $a[0]);
        $newTexts = [];
        foreach ($runs as $idx => $rn) $newTexts[$idx] = $rn['text'];
        foreach ($edits as [$es, $ee, $val]) {
            foreach ($runs as $idx => $rn) {
                if ($rn['len'] <= 0) continue;
                $rs = $rn['start'];
                $re = $rs + $rn['len'];
                if ($ee <= $rs || $es >= $re) continue;
                $ls = max($es, $rs) - $rs;
                $le = min($ee, $re) - $rs;
                if ($ls >= $le) continue;
                $ins = ($es >= $rs && $es < $re) ? $val : '';
                $cur = $newTexts[$idx];
                $newTexts[$idx] = substr($cur, 0, $ls) . $ins . substr($cur, $le);
            }
        }
        $changed = false;
        foreach ($runs as $idx => $rn) {
            if ($newTexts[$idx] !== $rn['text']) {
                $runs[$idx]['xml'] = $setRunText($rn['xml'], $newTexts[$idx]);
                $changed = true;
            }
        }
        if (!$changed) return $para;
        $ri = 0;
        return (string)preg_replace_callback('/<w:r(?:\s[^>]*)?>.*?<\/w:r>/su', function ($rm2) use (&$ri, $runs) {
            $i = $ri++;
            return isset($runs[$i]) ? $runs[$i]['xml'] : $rm2[0];
        }, $para);
    }, $docXml);
}

/**
 * Run-aware PPTX text placeholder replacement.
 * PowerPoint often splits a placeholder across several runs (<a:r> / <a:t>).
 * This finds placeholders in the joined paragraph text and writes the value into
 * the run that starts the placeholder, so the run formatting (font, size, colour) stays.
 */
function cert_pptx_replace_text_placeholders(string $slideXml, array $vars, array $placeholderMap = []): string {
    if ($slideXml === '' || stripos($slideXml, '<a:p') === false) return $slideXml;
    $vars = cert_vars_normalize($vars);
    $lookup = cert_placeholder_map_lookup($placeholderMap);
    $pattern = '/\{\{\s*([^{}]+?)\s*\}\}|\{\s*([^{}]+?)\s*\}|<<\s*([^>]+?)\s*>>/u';
    $resolve = function (string $raw) use ($vars, $lookup): ?string {
        $raw = trim($raw);
        if ($raw === '') return null;
        $nk = cert_normalize_key($raw);
        $key = $lookup[$nk] ?? cert_canonical_key($raw);
        if (in_array($key, ['image', 'signature', 'qr'], true)) return null;
        if (!array_key_exists($key, $vars) || (string)$vars[$key] === '') {
            $alt = cert_canonical_key($raw);
            if ($alt !== $key && array_key_exists($alt, $vars) && (string)$vars[$alt] !== '') $key = $alt;
        }
        if (!array_key_exists($key, $vars)) return null;
        return (string)$vars[$key];
    };
    $xmlEsc = fn(string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $setRunText = function (string $runXml, string $newText) use ($xmlEsc): string {
        $count = 0;
        return (string)preg_replace_callback('/(<a:t(?:\s[^>]*)?>)([^<]*)(<\/a:t>)/u', function ($tm) use (&$count, $newText, $xmlEsc) {
            $count++;
            $val = $count === 1 ? $newText : '';
            $open = $tm[1];
            if ($val !== '' && preg_match('/^\s|\s$/u', $val) && stripos($open, 'xml:space') === false) {
                $open = preg_replace('/^<a:t/', '<a:t xml:space="preserve"', $open);
            }
            return $open . $xmlEsc($val) . $tm[3];
        }, $runXml);
    };

    return (string)preg_replace_callback('/<a:p(?:\s[^>]*)?>.*?<\/a:p>/su', function ($pm) use ($pattern, $resolve, $setRunText) {
        $para = $pm[0];
        if (strpos($para, '{') === false && strpos($para, '<<') === false) return $para;
        if (!preg_match_all('/<a:r(?:\s[^>]*)?>.*?<\/a:r>/su', $para, $rm)) return $para;
        $runs = [];
        $combined = '';
        foreach ($rm[0] as $runXml) {
            $txt = '';
            if (preg_match_all('/<a:t(?:\s[^>]*)?>([^<]*)<\/a:t>/u', $runXml, $tm)) {
                foreach ($tm[1] as $t) $txt .= html_entity_decode($t, ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
            $runs[] = ['xml' => $runXml, 'start' => strlen($combined), 'len' => strlen($txt), 'text' => $txt];
            $combined .= $txt;
        }
        if ($combined === '' || !preg_match_all($pattern, $combined, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return $para;
        $edits = [];
        foreach ($mm as $m) {
            $raw = trim((string)($m[1][0] !== '' ? $m[1][0] : ($m[2][0] !== '' ? $m[2][0] : ($m[3][0] ?? ''))));
            $val = $resolve($raw);
            if ($val === null) continue;
            $edits[] = [$m[0][1], $m[0][1] + strlen($m[0][0]), $val];
        }
        if (!$edits) return $para;
        usort($edits, fn($a, $b) => $b[0] <=> $a[0]);
        $newTexts = [];
        foreach ($runs as $idx => $rn) $newTexts[$idx] = $rn['text'];
        foreach ($edits as [$es, $ee, $val]) {
            foreach ($runs as $idx => $rn) {
                if ($rn['len'] <= 0) continue;
                $rs = $rn['start'];
                $re = $rs + $rn['len'];
                if ($ee <= $rs || $es >= $re) continue;
                $ls = max($es, $rs) - $rs;
                $le = min($ee, $re) - $rs;
                if ($ls >= $le) continue;
                $ins = ($es >= $rs && $es < $re) ? $val : '';
                $cur = $newTexts[$idx];
                $newTexts[$idx] = substr($cur, 0, $ls) . $ins . substr($cur, $le);
            }
        }
        $changed = false;
        foreach ($runs as $idx => $rn) {
            if ($newTexts[$idx] !== $rn['text']) {
                $runs[$idx]['xml'] = $setRunText($rn['xml'], $newTexts[$idx]);
                $changed = true;
            }
        }
        if (!$changed) return $para;
        $ri = 0;
        return (string)preg_replace_callback('/<a:r(?:\s[^>]*)?>.*?<\/a:r>/su', function ($rm2) use (&$ri, $runs) {
            $i = $ri++;
            return isset($runs[$i]) ? $runs[$i]['xml'] : $rm2[0];
        }, $para);
    }, $slideXml);
}

/** Build the QR image URL for a certificate verification link. */
function cert_build_qr_source(array $vars, int $width = 120, int $height = 120): string {
    $vars = cert_vars_normalize($vars);
    $certNo = trim((string)($vars['certificateno'] ?? ''));
    if ($certNo === '') return '';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $verifyUrl = $scheme . '://' . $host . '/cert-verify?id=' . rawurlencode($certNo);
    $size = max(64, max($width, $height));
    return 'https://api.qrserver.com/v1/create-qr-code/?size=' . $size . 'x' . $size . '&data=' . rawurlencode($verifyUrl);
}

/**
 * Insert {image}, {signature} and {qr} placeholders into a PPTX slide as pictures.
 * The picture takes the position and size of the placeholder shape.
 * $slideRelsXml, $contentTypesXml and $newMedia are updated by reference.
 */
function cert_pptx_insert_images(string $slideXml, ?string &$slideRelsXml, ?string &$contentTypesXml, array $vars, array $placeholderMap = [], array &$newMedia = [], int &$seq = 0, array $opts = []): string {
    if ($slideXml === '' || stripos($slideXml, '<p:sp') === false) return $slideXml;
    if (strpos($slideXml, '{') === false && strpos($slideXml, '<<') === false) return $slideXml;
    $vars = cert_vars_normalize($vars);
    $stored = cert_placeholder_map_stored($placeholderMap);
    $qrW = intval($opts['qr_width'] ?? 120) ?: 120;
    $qrH = intval($opts['qr_height'] ?? 120) ?: 120;
    // Picture size in pixels from the template settings (1 px = 9525 EMU at 96 dpi).
    $picSizes = [
        'image'     => [max(10, min(4000, intval($opts['image_width'] ?? 0) ?: 120)), max(10, min(4000, intval($opts['image_height'] ?? 0) ?: 150))],
        'signature' => [max(10, min(4000, intval($opts['signature_width'] ?? 0) ?: 200)), max(10, min(4000, intval($opts['signature_height'] ?? 0) ?: 60))],
        'qr'        => [max(10, min(4000, $qrW)), max(10, min(4000, $qrH))],
    ];
    $types = [
        'image' => ['defaults' => ['image','photo','photo_url','candidate_photo','candidatephoto'], 'source' => (string)($vars['image'] ?? '')],
        'signature' => ['defaults' => ['sign','signature','sign_url','signature_url','imagesignature'], 'source' => (string)($vars['signature'] ?? '')],
        'qr' => ['defaults' => ['qr','qrcode','qr_code','qrurl'], 'source' => cert_build_qr_source($vars, $qrW, $qrH)],
    ];
    foreach ($types as $type => $cfg) {
        $source = trim((string)$cfg['source']);
        if ($source === '') continue;
        $imgData = cert_load_image_bytes($source);
        if (!$imgData || empty($imgData['bytes'])) continue;
        $imgBytes = $imgData['bytes'];
        $names = $cfg['defaults'];
        foreach ($stored as $rawTok => $target) {
            if ($target === $type) $names[] = trim((string)$rawTok);
        }
        $names = array_values(array_unique(array_filter(array_map(fn($n) => trim((string)$n), $names), fn($n) => $n !== '')));
        if (!$names) continue;
        $alt = implode('|', array_map(fn($n) => preg_quote($n, '/'), $names));
        $rx = '/\{\{\s*(?:' . $alt . ')\s*\}\}|\{\s*(?:' . $alt . ')\s*\}|<<\s*(?:' . $alt . ')\s*>>/i';
        $nextId = 1;
        if (preg_match_all('/<p:cNvPr\b[^>]*\bid="(\d+)"/', $slideXml, $im)) $nextId = max(array_map('intval', $im[1])) + 1;
        $slideXml = (string)preg_replace_callback('/<p:sp\b[^>]*>.*?<\/p:sp>/su', function ($m) use ($rx, $type, $imgBytes, $picSizes, &$slideRelsXml, &$contentTypesXml, &$newMedia, &$seq, &$nextId) {
            $shape = $m[0];
            if (strpos($shape, '{') === false && strpos($shape, '<<') === false) return $shape;
            $text = '';
            if (preg_match_all('/<a:t(?:\s[^>]*)?>([^<]*)<\/a:t>/u', $shape, $tm)) {
                $text = html_entity_decode(implode('', $tm[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
            if ($text === '' || !preg_match($rx, $text)) return $shape;
            // Picture position: centered on the placeholder shape. Picture size: specified in template settings.
            if (!preg_match('/<a:xfrm\b[^>]*>(.*?)<\/a:xfrm>/su', $shape, $xm)) return $shape;
            if (!preg_match('/<a:off\b[^>]*>/', $xm[1], $om) || !preg_match('/<a:ext\b[^>]*>/', $xm[1], $em)) return $shape;
            if (!preg_match('/\bx="(-?\d+)"/', $om[0], $ox) || !preg_match('/\by="(-?\d+)"/', $om[0], $oy)) return $shape;
            if (!preg_match('/\bcx="(\d+)"/', $em[0], $ex) || !preg_match('/\bcy="(\d+)"/', $em[0], $ey)) return $shape;
            $shapeX = intval($ox[1]); $shapeY = intval($oy[1]);
            $shapeW = intval($ex[1]); $shapeH = intval($ey[1]);
            [$picWpx, $picHpx] = $picSizes[$type] ?? [120, 150];
            $picCx = $picWpx * 9525; $picCy = $picHpx * 9525;
            $picX = $shapeX + intdiv($shapeW - $picCx, 2);
            $picY = $shapeY + intdiv($shapeH - $picCy, 2);

            $seq++;
            $mediaName = 'cert_' . $type . '_' . $seq . '.png';
            $newMedia['ppt/media/' . $mediaName] = $imgBytes;

            $ridNum = 1;
            if (is_string($slideRelsXml) && preg_match_all('/Id="rId(\d+)"/', $slideRelsXml, $rm)) $ridNum = max(array_map('intval', $rm[1])) + 1;
            $rid = 'rId' . $ridNum;
            $relEl = '<Relationship Id="' . $rid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/' . $mediaName . '"/>';
            if (!is_string($slideRelsXml) || $slideRelsXml === '') {
                $slideRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $relEl . '</Relationships>';
            } elseif (strpos($slideRelsXml, '</Relationships>') !== false) {
                $slideRelsXml = str_replace('</Relationships>', $relEl . '</Relationships>', $slideRelsXml);
            }
            if (is_string($contentTypesXml) && $contentTypesXml !== '' && strpos($contentTypesXml, 'Extension="png"') === false) {
                $contentTypesXml = str_replace('</Types>', '<Default Extension="png" ContentType="image/png"/></Types>', $contentTypesXml);
            }

            $picId = $nextId++;
            $pic = '<p:pic><p:nvPicPr><p:cNvPr id="' . $picId . '" name="Certificate ' . ucfirst($type) . ' ' . $seq . '"/><p:cNvPicPr><a:picLocks noChangeAspect="1"/></p:cNvPicPr><p:nvPr/></p:nvPicPr><p:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></p:blipFill><p:spPr><a:xfrm><a:off x="' . $picX . '" y="' . $picY . '"/><a:ext cx="' . $picCx . '" cy="' . $picCy . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr></p:pic>';
            // Keep the placeholder shape (its design, fill, border and effects) and only remove the token text.
            // The picture is placed after the shape at the specified size.
            $newShape = (string)preg_replace_callback('/(<a:t(?:\s[^>]*)?>)([^<]*)(<\/a:t>)/u', function ($tm) use ($rx) {
                $txt = html_entity_decode($tm[2], ENT_QUOTES | ENT_XML1, 'UTF-8');
                if (!preg_match($rx, $txt)) return $tm[0];
                $txt = (string)preg_replace($rx, '', $txt);
                return $tm[1] . htmlspecialchars($txt, ENT_XML1 | ENT_QUOTES, 'UTF-8') . $tm[3];
            }, $shape);
            return $newShape . $pic;
        }, $slideXml);
    }
    return $slideXml;
}

/** Convert a PPTX/DOCX file to PDF with Microsoft Office on Windows (COM automation). */
function cert_office_com_to_pdf(string $sourcePath, string $ext, string $target): ?string {
    if (!function_exists('exec') || stripos(PHP_OS_FAMILY, 'Windows') === false) return null;
    $in  = str_replace('/', '\\', realpath($sourcePath) ?: $sourcePath);
    $out = str_replace('/', '\\', $target);
    $ext = strtolower($ext);
    if (in_array($ext, ['.pptx', '.ppt'], true)) {
        $body = '$ErrorActionPreference = "Stop"' . "\r\n"
              . '$in = $args[0]; $out = $args[1]' . "\r\n"
              . '$app = New-Object -ComObject PowerPoint.Application' . "\r\n"
              . 'try { $pres = $app.Presentations.Open($in, $true, $true, $false); try { $pres.SaveAs($out, 32) } finally { $pres.Close() } } finally { $app.Quit() }' . "\r\n";
    } elseif (in_array($ext, ['.docx', '.doc'], true)) {
        $body = '$ErrorActionPreference = "Stop"' . "\r\n"
              . '$in = $args[0]; $out = $args[1]' . "\r\n"
              . '$app = New-Object -ComObject Word.Application' . "\r\n"
              . '$app.Visible = $false' . "\r\n"
              . 'try { $doc = $app.Documents.Open($in, $false, $true); try { $doc.ExportAsFixedFormat($out, 17) } finally { $doc.Close($false) } } finally { $app.Quit() }' . "\r\n";
    } else {
        return null;
    }
    $script = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aisu_cert_conv_' . bin2hex(random_bytes(6)) . '.ps1';
    if (@file_put_contents($script, $body) === false) return null;
    $cmd = 'powershell.exe -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($script) . ' ' . escapeshellarg($in) . ' ' . escapeshellarg($out) . ' 2>&1';
    @exec($cmd);
    @unlink($script);
    return (is_file($target) && filesize($target) > 500) ? $target : null;
}

/** Convert a generated certificate file to PDF. Tries LibreOffice CLI first, then Microsoft Office COM. */
function cert_convert_to_pdf(string $sourcePath, string $ext = ''): ?string {
    if (!is_file($sourcePath)) return null;
    if ($ext === '') $ext = '.' . strtolower((string)pathinfo($sourcePath, PATHINFO_EXTENSION));
    if (strtolower($ext) === '.pdf') return $sourcePath;
    $outDir = dirname($sourcePath);
    $base   = pathinfo($sourcePath, PATHINFO_FILENAME);
    $target = $outDir . '/' . $base . '.pdf';
    if (is_file($target)) @unlink($target);

    // 1) LibreOffice / OpenOffice CLI (Linux hosting, or when installed on Windows).
    $candidates = [];
    $envBin = getenv('AISU_SOFFICE_BIN');
    if ($envBin) $candidates[] = $envBin;
    if (DIRECTORY_SEPARATOR === '/') {
        foreach (['soffice', 'libreoffice'] as $bin) {
            $found = @shell_exec('command -v ' . $bin . ' 2>/dev/null');
            if ($found) $candidates[] = trim((string)$found);
        }
    }
    foreach ([
        '/usr/bin/soffice', '/usr/lib/libreoffice/program/soffice', '/opt/libreoffice/program/soffice',
        'C:/Program Files/LibreOffice/program/soffice.exe',
        'C:/Program Files (x86)/LibreOffice/program/soffice.exe',
    ] as $p) $candidates[] = $p;
    if (function_exists('exec')) {
        foreach (array_unique($candidates) as $bin) {
            if ($bin === '' || !is_file($bin)) continue;
            @exec(escapeshellarg($bin) . ' --headless --norestore --convert-to pdf --outdir ' . escapeshellarg($outDir) . ' ' . escapeshellarg($sourcePath) . ' 2>&1');
            if (is_file($target) && filesize($target) > 500) return $target;
        }
    }

    // 2) Microsoft Office COM automation (Windows).
    $pdf = cert_office_com_to_pdf($sourcePath, $ext, $target);
    if ($pdf && is_file($pdf)) return $pdf;
    return null;
}

function cert_load_image_bytes(string $source): ?array {
    $source = trim($source);
    if ($source === '') return null;
    $bin = null;
    if (preg_match('#^data:image/([a-z0-9.+-]+);base64,(.+)$#is', $source, $m)) {
        $bin = base64_decode(preg_replace('/\s+/', '', $m[2]), true);
        if ($bin === false) return null;
    } elseif (preg_match('#^https?://#i', $source)) {
        if (function_exists('curl_init')) {
            $ch = curl_init($source);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_USERAGENT => 'AISU-Certificate/1.0',
                CURLOPT_MAXFILESIZE => 10 * 1024 * 1024,
            ]);
            $bin = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($bin === false || $code < 200 || $code >= 300) $bin = null;
        }
        if ($bin === null) {
            $ctx = stream_context_create(['http' => ['timeout' => 10, 'follow_location' => 1]]);
            $bin = @file_get_contents($source, false, $ctx);
        }
    } else {
        $candidates = [];
        if (defined('BASE_DIR')) $candidates[] = rtrim(BASE_DIR, '/\\') . '/' . ltrim($source, '/\\');
        if (defined('UPLOAD_DIR')) $candidates[] = rtrim(UPLOAD_DIR, '/\\') . '/' . basename($source);
        foreach ($candidates as $cand) {
            $real = realpath($cand);
            if ($real && is_file($real)) {
                if (defined('BASE_DIR')) {
                    $baseReal = realpath(BASE_DIR);
                    if ($baseReal && strpos(strtolower(str_replace('\\', '/', $real)), strtolower(str_replace('\\', '/', $baseReal))) !== 0) continue;
                }
                $bin = @file_get_contents($real);
                if ($bin !== false) break;
                $bin = null;
            }
        }
    }
    if (!$bin) return null;
    $img = @imagecreatefromstring($bin);
    if (!$img) return null;
    $w = imagesx($img); $h = imagesy($img);
    // Keep the alpha channel of transparent PNG/WebP/GIF images.
    // Without this, transparent areas become opaque when the image is re-saved.
    imagealphablending($img, false);
    imagesavealpha($img, true);
    ob_start();
    imagepng($img);
    $png = ob_get_clean();
    imagedestroy($img);
    return ['bytes' => $png, 'ext' => 'png', 'mime' => 'image/png', 'w' => $w, 'h' => $h];
}

function cert_image_insert_into_docx(string $docXml, string $imageSource, int $widthPx, int $heightPx, ?string &$relXml, ?string &$contentTypesXml, array $extraTokens = [], string $mediaName = 'cert_photo.png', array $defaultNames = ['image','photo','photo_url','candidate_photo','candidatephoto']): ?string {
    $imgData = cert_load_image_bytes($imageSource);
    if (!$imgData) return $docXml;
    $widthPx = max(10, min(2000, $widthPx ?: 120));
    $heightPx = max(10, min(2000, $heightPx ?: 150));

    // Ensure namespaces exist on w:document.
    $ns = [
        'w' => 'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
        'wp' => 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing',
        'a' => 'http://schemas.openxmlformats.org/drawingml/2006/main',
        'pic' => 'http://schemas.openxmlformats.org/drawingml/2006/picture',
        'r' => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
    ];
    foreach ($ns as $pfx => $uri) {
        if (strpos($docXml, 'xmlns:' . $pfx . '=') === false) {
            $docXml = preg_replace('/<w:document\b/', '<w:document xmlns:' . $pfx . '="' . $uri . '"', $docXml, 1);
        }
    }

    // Relationship id
    $ridNum = 1;
    if ($relXml) {
        if (preg_match_all('/Id="rId(\d+)"/', $relXml, $rm)) $ridNum = max(array_map('intval', $rm[1])) + 1;
    }
    $rid = 'rId' . $ridNum;
    $relEl = '<Relationship Id="' . $rid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/' . $mediaName . '"/>';
    if (!$relXml) {
        $relXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $relEl . '</Relationships>';
    } elseif (strpos($relXml, '</Relationships>') !== false) {
        $relXml = str_replace('</Relationships>', $relEl . '</Relationships>', $relXml);
    }
    if ($contentTypesXml && strpos($contentTypesXml, 'Extension="png"') === false) {
        $contentTypesXml = str_replace('</Types>', '<Default Extension="png" ContentType="image/png"/></Types>', $contentTypesXml);
    }

    $cx = $widthPx * 9525; $cy = $heightPx * 9525;
    $docPrId = random_int(1000, 9999);
    $drawingRun = '<w:r xmlns:w="' . $ns['w'] . '" xmlns:wp="' . $ns['wp'] . '" xmlns:a="' . $ns['a'] . '" xmlns:pic="' . $ns['pic'] . '" xmlns:r="' . $ns['r'] . '"><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="' . $cx . '" cy="' . $cy . '"/><wp:effectExtent l="0" t="0" r="0" b="0"/><wp:docPr id="' . $docPrId . '" name="CertificateImage"/><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic><pic:nvPicPr><pic:cNvPr id="0" name="' . htmlspecialchars($mediaName, ENT_XML1) . '"/><pic:cNvPicPr/></pic:nvPicPr><pic:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill><pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';

    $nameAlt = implode('|', array_map(fn($n) => trim((string)$n), $defaultNames));
    if (!empty($extraTokens)) {
        $extraAlt = implode('|', array_map(fn($t) => preg_quote(trim((string)$t), '/'), array_filter($extraTokens, fn($t) => trim((string)$t) !== '')));
        if ($extraAlt !== '') $nameAlt .= '|' . $extraAlt;
    }
    $imageRegex = '/\{\{\s*(?:' . $nameAlt . ')\s*\}\}|\{\s*(?:' . $nameAlt . ')\s*\}|<<\s*(?:Image\s*:\s*)?(?:' . $nameAlt . ')\s*>>/i';
    if (!preg_match($imageRegex, strip_tags($docXml))) return $docXml;

    if (class_exists('DOMDocument')) {
        $prev = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = true;
        if ($dom->loadXML($docXml, LIBXML_NONET)) {
            $xp = new DOMXPath($dom);
            $xp->registerNamespace('w', $ns['w']);
            $nodes = $xp->query('//w:t');
            $tmp = new DOMDocument();
            $tmp->loadXML($drawingRun, LIBXML_NONET);
            $drawNode = $dom->importNode($tmp->documentElement, true);
            $inserted = false;
            foreach ($nodes as $tNode) {
                $txt = $tNode->textContent;
                if (!preg_match($imageRegex, $txt)) continue;
                $newTxt = preg_replace($imageRegex, '', $txt);
                $tNode->textContent = $newTxt;
                $run = $tNode->parentNode;
                if ($run && $run->parentNode) {
                    $clone = $drawNode->cloneNode(true);
                    $run->parentNode->insertBefore($clone, $run->nextSibling);
                    $inserted = true;
                }
            }
            if ($inserted) $docXml = $dom->saveXML();
        }
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
    }
    return $docXml;
}

/**
 * Generate a certificate file from a template by replacing placeholders.
 * Returns the generated filename or null.
 */
function generate_certificate_file(string $templatePath, array $replacements, string $ext, array $opts = []): ?string {
    if (!file_exists($templatePath)) return null;

    $outFilename = bin2hex(random_bytes(16)) . $ext;
    $outPath = UPLOAD_DIR . '/certificates/' . $outFilename;

    $dir = dirname($outPath);
    if (!is_dir($dir)) mkdir($dir, 0755, true);

    // Copy template to output path
    if (!copy($templatePath, $outPath)) return null;

    if ($ext === '.docx' && class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($outPath) === true) {
            $docXml = $zip->getFromName('word/document.xml');
            if ($docXml !== false) {
                $vars = cert_vars_normalize($replacements);
                $relXml = $zip->getFromName('word/_rels/document.xml.rels');
                $contentTypesXml = $zip->getFromName('[Content_Types].xml');
                $mapStored = cert_placeholder_map_stored($opts['placeholder_map'] ?? []);
                $extraImageTokens = [];
                $extraSignTokens = [];
                foreach ($mapStored as $rawTok => $target) {
                    if ($target === 'image') $extraImageTokens[] = (string)$rawTok;
                    if ($target === 'signature') $extraSignTokens[] = (string)$rawTok;
                }
                if (!empty($vars['image']) && !empty($opts['has_image_placeholder'])) {
                    $imgData = cert_load_image_bytes((string)$vars['image']);
                    if ($imgData) {
                        $newXml = cert_image_insert_into_docx($docXml, (string)$vars['image'], intval($opts['image_width'] ?? 120) ?: 120, intval($opts['image_height'] ?? 150) ?: 150, $relXml, $contentTypesXml, $extraImageTokens, 'cert_photo.png');
                        if ($newXml !== null && $newXml !== $docXml) {
                            $docXml = $newXml;
                            $zip->addFromString('word/media/cert_photo.png', $imgData['bytes']);
                            if ($relXml !== null) $zip->addFromString('word/_rels/document.xml.rels', $relXml);
                            if ($contentTypesXml !== null) $zip->addFromString('[Content_Types].xml', $contentTypesXml);
                        }
                    }
                }
                if (!empty($vars['signature']) && !empty($opts['has_signature_placeholder'])) {
                    $sigData = cert_load_image_bytes((string)$vars['signature']);
                    if ($sigData) {
                        $newXml = cert_image_insert_into_docx($docXml, (string)$vars['signature'], intval($opts['signature_width'] ?? 200) ?: 200, intval($opts['signature_height'] ?? 60) ?: 60, $relXml, $contentTypesXml, $extraSignTokens, 'cert_signature.png', ['sign','signature','sign_url','signature_url','imagesignature']);
                        if ($newXml !== null && $newXml !== $docXml) {
                            $docXml = $newXml;
                            $zip->addFromString('word/media/cert_signature.png', $sigData['bytes']);
                            if ($relXml !== null) $zip->addFromString('word/_rels/document.xml.rels', $relXml);
                            if ($contentTypesXml !== null) $zip->addFromString('[Content_Types].xml', $contentTypesXml);
                        }
                    }
                }
                // QR code placeholder (auto-generated from certificate verify URL).
                $extraQrTokens = [];
                foreach ($mapStored as $rawTok => $target) {
                    if ($target === 'qr') $extraQrTokens[] = (string)$rawTok;
                }
                if (!empty($opts['has_qr_placeholder'])) {
                    $certNo = (string)($vars['certificateno'] ?? '');
                    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
                    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                    $verifyUrl = $scheme . '://' . $host . '/cert-verify?id=' . rawurlencode($certNo);
                    $qrSize = max(64, intval($opts['qr_width'] ?? 120) ?: 120);
                    $qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=' . $qrSize . 'x' . $qrSize . '&data=' . rawurlencode($verifyUrl);
                    $qrBytes = cert_load_image_bytes($qrUrl);
                    if ($qrBytes) {
                        $dataUri = 'data:image/png;base64,' . base64_encode($qrBytes['bytes']);
                        $newXml = cert_image_insert_into_docx($docXml, $dataUri, intval($opts['qr_width'] ?? 120) ?: 120, intval($opts['qr_height'] ?? 120) ?: 120, $relXml, $contentTypesXml, $extraQrTokens, 'cert_qr.png', ['qr','qrcode','qr_code','qrurl']);
                        if ($newXml !== null && $newXml !== $docXml) {
                            $docXml = $newXml;
                            $zip->addFromString('word/media/cert_qr.png', $qrBytes['bytes']);
                            if ($relXml !== null) $zip->addFromString('word/_rels/document.xml.rels', $relXml);
                            if ($contentTypesXml !== null) $zip->addFromString('[Content_Types].xml', $contentTypesXml);
                        }
                    }
                }
                // Replace text placeholders (run-aware so Word split runs keep the placeholder style).
                $docXml = cert_docx_replace_text_placeholders($docXml, $vars, $mapStored);
                $zip->addFromString('word/document.xml', $docXml);
            }
            $zip->close();
        }
    }

    // PowerPoint templates: insert image/signature/QR pictures and replace text placeholders.
    if ($ext === '.pptx' && class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($outPath) === true) {
            $vars = cert_vars_normalize($replacements);
            $mapStored = cert_placeholder_map_stored($opts['placeholder_map'] ?? []);
            $contentTypesXml = $zip->getFromName('[Content_Types].xml');
            $slideEntries = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                if (is_string($entryName) && preg_match('#^ppt/(slides/slide\d+|slideMasters/slideMaster\d+|slideLayouts/slideLayout\d+)\.xml$#', $entryName)) {
                    $slideEntries[] = $entryName;
                }
            }
            $newMedia = [];
            $seq = 0;
            foreach ($slideEntries as $entryName) {
                $slideXml = $zip->getFromName($entryName);
                if ($slideXml === false || $slideXml === '') continue;
                $relsName = (string)preg_replace('#^ppt/(slides|slideMasters|slideLayouts)/([^/]+)\.xml$#', 'ppt/$1/_rels/$2.xml.rels', $entryName);
                $slideRels = $zip->getFromName($relsName);
                if ($slideRels === false) $slideRels = null;
                $before = $slideXml;
                $slideXml = cert_pptx_insert_images($slideXml, $slideRels, $contentTypesXml, $vars, $mapStored, $newMedia, $seq, $opts);
                $afterImg = $slideXml;
                $slideXml = cert_pptx_replace_text_placeholders($slideXml, $vars, $mapStored);
                if ($slideXml !== $before) $zip->addFromString($entryName, $slideXml);
                if ($afterImg !== $before && is_string($slideRels)) $zip->addFromString($relsName, $slideRels);
            }
            foreach ($newMedia as $mName => $mBytes) $zip->addFromString($mName, $mBytes);
            if (is_string($contentTypesXml) && $contentTypesXml !== '') $zip->addFromString('[Content_Types].xml', $contentTypesXml);
            $zip->close();
        }
    }

    return $outFilename;
}

/** Generate one certificate from a stored template row. */
function cert_generate_from_template(array $templateDoc, array $participant, string $certNum, string $progCode = ''): ?string {
    if (empty($templateDoc['filename'])) return null;
    $tplPath = UPLOAD_DIR . '/cert_templates/' . $templateDoc['filename'];
    if (!file_exists($tplPath)) return null;
    $ext = strtolower((string)($templateDoc['ext'] ?? ('.' . pathinfo($tplPath, PATHINFO_EXTENSION))));
    $vars = cert_build_vars($participant, $certNum, $progCode);
    $opts = [
        'placeholder_map' => cert_template_map($templateDoc),
        'has_image_placeholder' => (int)($templateDoc['has_image_placeholder'] ?? 0) === 1,
        'image_width' => intval($templateDoc['image_width'] ?? 120) ?: 120,
        'image_height' => intval($templateDoc['image_height'] ?? 150) ?: 150,
        'has_signature_placeholder' => (int)($templateDoc['has_signature_placeholder'] ?? 0) === 1,
        'signature_width' => intval($templateDoc['signature_width'] ?? 200) ?: 200,
        'signature_height' => intval($templateDoc['signature_height'] ?? 60) ?: 60,
        'has_qr_placeholder' => (int)($templateDoc['has_qr_placeholder'] ?? 0) === 1,
        'qr_width' => intval($templateDoc['qr_width'] ?? 120) ?: 120,
        'qr_height' => intval($templateDoc['qr_height'] ?? 120) ?: 120,
    ];
    // Certificate templates are DOCX or PPTX only (Google Docs / Google Slides exports).
    if (!in_array($ext, ['.docx', '.pptx'], true)) return null;
    $genFilename = generate_certificate_file($tplPath, $vars, $ext, $opts);
    if (!$genFilename) return null;

    // Certificates are always generated as PDF.
    if (in_array($ext, ['.pptx', '.docx'], true)) {
        $basePath = UPLOAD_DIR . '/certificates/' . $genFilename;
        $pdfPath = cert_convert_to_pdf($basePath, $ext);
        if ($pdfPath && is_file($pdfPath) && realpath($pdfPath) !== realpath($basePath)) {
            $genFilename = basename($pdfPath);
            @unlink($basePath);
        }
    }
    return $genFilename;
}


/**
 * Resolve a template link to a downloadable URL.
 * Supports Google Docs, Google Slides, Google Drive files and direct DOCX/PPTX links.
 * Returns ['url' => ..., 'ext' => ...] or ['error' => message].
 */
function cert_resolve_template_link(string $link): array {
    $link = trim($link);
    if ($link === '' || !preg_match('#^https?://#i', $link)) {
        return ['error' => 'Enter a valid template link that starts with http:// or https://'];
    }
    $parts = parse_url($link);
    $host = strtolower((string)($parts['host'] ?? ''));
    $path = (string)($parts['path'] ?? '');
    $q = [];
    parse_str((string)($parts['query'] ?? ''), $q);
    if ($host === '') return ['error' => 'The template link is not valid.'];

    // Block local and private network links.
    $host = trim($host, '[]');
    $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : '';
    if ($ip === '' && $host !== 'localhost') {
        $resolved = @gethostbyname($host);
        if ($resolved && filter_var($resolved, FILTER_VALIDATE_IP)) $ip = $resolved;
    }
    if (in_array($host, ['localhost'], true) || preg_match('/\.(local|internal|localhost)$/i', $host)) {
        return ['error' => 'The template link must be a public internet link.'];
    }
    if ($ip !== '' && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return ['error' => 'The template link must be a public internet link.'];
    }

    if ($host === 'canva.com' || str_ends_with($host, '.canva.com')) {
        return ['error' => 'Canva links cannot be downloaded directly. In Canva, click Share → Download → Microsoft PowerPoint (.pptx) for a presentation, or Microsoft Word (.docx) for a Canva Doc. Then upload the downloaded file in Template File above, or paste a direct link to that file.'];
    }

    if ($host === 'docs.google.com' || str_ends_with($host, '.docs.google.com')) {
        if (preg_match('#^/(?:document|presentation)/(?:u/\d+/)?d/e/#', $path)) {
            return ['error' => 'This is a published Google link. Use the normal editor link from the address bar (it contains /d/ and /edit), or use File → Download as Microsoft Word (.docx) or Microsoft PowerPoint (.pptx) and upload that file.'];
        }
        if (preg_match('#^/document/(?:u/\d+/)?d/([a-zA-Z0-9_-]{10,})#', $path, $m)) {
            return ['url' => 'https://docs.google.com/document/d/' . $m[1] . '/export?format=docx', 'ext' => '.docx'];
        }
        if (preg_match('#^/presentation/(?:u/\d+/)?d/([a-zA-Z0-9_-]{10,})#', $path, $m)) {
            return ['url' => 'https://docs.google.com/presentation/d/' . $m[1] . '/export/pptx', 'ext' => '.pptx'];
        }
        if (preg_match('#^/spreadsheets/#', $path)) {
            return ['error' => 'Google Sheets links are not supported. Use Google Docs (.docx) or Google Slides (.pptx).'];
        }
        return ['error' => 'This is not a Google Docs or Google Slides file link. Open the file, copy the link from the address bar, and paste it here.'];
    }

    if ($host === 'drive.google.com' || str_ends_with($host, '.drive.google.com')) {
        $id = '';
        if (!empty($q['id'])) $id = (string)$q['id'];
        elseif (preg_match('#^/(file|document|presentation)/d/([a-zA-Z0-9_-]{10,})#', $path, $m)) $id = $m[2];
        if ($id === '') {
            return ['error' => 'Could not read the Google Drive file link. Open the file in Google Drive, copy the sharing link, and paste it here.'];
        }
        if (str_starts_with($path, '/document/')) {
            return ['url' => 'https://docs.google.com/document/d/' . $id . '/export?format=docx', 'ext' => '.docx'];
        }
        if (str_starts_with($path, '/presentation/')) {
            return ['url' => 'https://docs.google.com/presentation/d/' . $id . '/export/pptx', 'ext' => '.pptx'];
        }
        return ['url' => 'https://drive.google.com/uc?export=download&id=' . rawurlencode($id), 'ext' => ''];
    }

    // Direct link to a DOCX or PPTX file.
    $pathLower = strtolower($path);
    $ext = '';
    if (str_ends_with($pathLower, '.docx')) $ext = '.docx';
    elseif (str_ends_with($pathLower, '.pptx')) $ext = '.pptx';
    if ($ext === '' && !empty($q['format']) && in_array(strtolower((string)$q['format']), ['docx', 'pptx'], true)) {
        $ext = '.' . strtolower((string)$q['format']);
    }
    if ($ext === '') {
        return ['error' => 'The link must be a Google Docs link, a Google Slides link, a Google Drive file link, or a direct link to a .docx or .pptx file.'];
    }
    return ['url' => $link, 'ext' => $ext];
}

/**
 * Download a template file from a resolved link into $dir.
 * Returns ['filename' => ..., 'ext' => ..., 'path' => ...] or ['error' => message].
 */
function cert_download_template_link(string $url, string $dir): array {
    if (!function_exists('curl_init')) return ['error' => 'The server cannot download template links (cURL is not available).'];
    if (!is_dir($dir)) return ['error' => 'The template upload folder is missing.'];
    $tmp = rtrim($dir, '/\\') . '/tpl_' . bin2hex(random_bytes(8)) . '.tmp';
    $fp = @fopen($tmp, 'wb');
    if (!$fp) return ['error' => 'Could not create a temporary template file.'];

    $maxBytes = 25 * 1024 * 1024;
    $ch = curl_init($url);
    $opts = [
        CURLOPT_FILE => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36',
        CURLOPT_MAXFILESIZE => $maxBytes,
    ];
    if (defined('CURLOPT_PROTOCOLS_STR')) {
        $opts[CURLOPT_PROTOCOLS_STR] = 'http,https';
        if (defined('CURLOPT_REDIR_PROTOCOLS_STR')) $opts[CURLOPT_REDIR_PROTOCOLS_STR] = 'http,https';
    } else {
        $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        $opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
    }
    // Use a CA bundle when one is available. Otherwise follow the project fallback and skip peer checks.
    $caFile = ini_get('curl.cainfo') ?: ini_get('openssl.cafile');
    if (!$caFile || !is_file($caFile)) {
        $loc = function_exists('openssl_get_cert_locations') ? openssl_get_cert_locations() : [];
        $caFile = (string)($loc['default_cert_file'] ?? '');
    }
    if ($caFile !== '' && is_file($caFile)) {
        $opts[CURLOPT_CAINFO] = $caFile;
        $opts[CURLOPT_SSL_VERIFYPEER] = true;
        $opts[CURLOPT_SSL_VERIFYHOST] = 2;
    } else {
        $opts[CURLOPT_SSL_VERIFYPEER] = false;
        $opts[CURLOPT_SSL_VERIFYHOST] = 0;
    }
    curl_setopt_array($ch, $opts);
    $ok = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    fclose($fp);

    if (!$ok || $http < 200 || $http >= 300) {
        @unlink($tmp);
        if (in_array($http, [401, 403, 404], true)) {
            return ['error' => 'Could not download the template link (HTTP ' . $http . '). For Google Docs or Google Slides, open Share → General access → Anyone with the link (Viewer), then try again.'];
        }
        return ['error' => 'Could not download the template link. ' . ($curlError !== '' ? $curlError : 'Check that the link is public and try again.')];
    }
    $size = filesize($tmp);
    if ($size === false || $size < 100) {
        @unlink($tmp);
        return ['error' => 'The template link returned an empty file.'];
    }
    if ($size > $maxBytes) {
        @unlink($tmp);
        return ['error' => 'The template file from the link is larger than 25 MB.'];
    }

    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) {
        @unlink($tmp);
        return ['error' => 'The link did not return a DOCX or PPTX file. Check that the link is public and points to a Word file (.docx) or PowerPoint file (.pptx).'];
    }
    $ext = '';
    if ($zip->locateName('word/document.xml') !== false) $ext = '.docx';
    elseif ($zip->locateName('ppt/presentation.xml') !== false) $ext = '.pptx';
    $zip->close();
    if ($ext === '') {
        @unlink($tmp);
        return ['error' => 'The link did not return a DOCX or PPTX file. Check that the link is public and points to a Word file (.docx) or PowerPoint file (.pptx).'];
    }

    $filename = bin2hex(random_bytes(16)) . $ext;
    $dest = rtrim($dir, '/\\') . '/' . $filename;
    if (!@rename($tmp, $dest)) {
        @unlink($tmp);
        return ['error' => 'Could not save the downloaded template file.'];
    }
    return ['filename' => $filename, 'ext' => $ext, 'path' => $dest];
}

/**
 * Every login account must have a username. Adds the column, a unique index and backfills
 * missing usernames from the email local part (with numeric suffix on collision).
 */
function ensure_username_column(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $col = DB::queryFirst("SHOW COLUMNS FROM users LIKE 'username'");
        if (!$col) DB::execute("ALTER TABLE users ADD COLUMN username VARCHAR(64) DEFAULT NULL");
        try { DB::execute("ALTER TABLE users ADD UNIQUE KEY uq_users_username (username)"); } catch (Throwable $e) {}
        $rows = DB::query("SELECT _id, name, email FROM users WHERE username IS NULL OR username = ''");
        foreach ($rows as $u) {
            $base = strtolower((string)strstr((string)($u['email'] ?? ''), '@', true));
            $base = preg_replace('/[^a-z0-9._]/', '', $base);
            $base = trim((string)$base, '._-');
            if (strlen($base) < 3) {
                $base = strtolower(preg_replace('/[^a-z0-9]/', '', (string)($u['name'] ?? '')));
            }
            if (strlen($base) < 3) $base = 'user';
            $base = substr($base, 0, 48);
            $cand = $base;
            $i = 1;
            while (DB::queryFirst("SELECT _id FROM users WHERE username = ? AND _id <> ?", [$cand, $u['_id']])) {
                $cand = substr($base, 0, 44) . $i;
                $i++;
            }
            DB::execute("UPDATE users SET username = ? WHERE _id = ?", [$cand, $u['_id']]);
        }
    } catch (Throwable $e) { error_log('[username] ' . $e->getMessage()); }
}

/** Create a unique username from an email local part. */
function make_unique_username(string $email, string $name = ''): string {
    ensure_username_column();
    $base = strtolower((string)strstr($email, '@', true));
    $base = preg_replace('/[^a-z0-9._]/', '', $base);
    $base = trim((string)$base, '._-');
    if (strlen($base) < 3) $base = strtolower(preg_replace('/[^a-z0-9]/', '', $name));
    if (strlen($base) < 3) $base = 'user';
    $base = substr($base, 0, 48);
    $cand = $base;
    $i = 1;
    while (DB::queryFirst("SELECT _id FROM users WHERE username = ?", [$cand])) {
        $cand = substr($base, 0, 44) . $i;
        $i++;
    }
    return $cand;
}

/**
 * Email OTP verification helpers (used by membership forms and free registration).
 */
function ensure_email_otp_table(): void {
    static $done = false;
    if ($done) return;
    try {
        DB::execute("CREATE TABLE IF NOT EXISTS email_verification_otps (\n            _id VARCHAR(64) PRIMARY KEY,\n            email VARCHAR(190) NOT NULL,\n            otp VARCHAR(10) NOT NULL,\n            purpose VARCHAR(40) NOT NULL DEFAULT 'general',\n            verify_token VARCHAR(80) NULL,\n            verified TINYINT(1) NOT NULL DEFAULT 0,\n            expires_at DATETIME NOT NULL,\n            verified_at DATETIME NULL,\n            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n            INDEX idx_evo_lookup (email, purpose),\n            INDEX idx_evo_token (verify_token)\n        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Migrate older tables where _id was INT AUTO_INCREMENT (DB::insert uses UUIDs).
        $col = DB::queryFirst("SHOW COLUMNS FROM email_verification_otps LIKE '_id'");
        if ($col && stripos((string)($col['Type'] ?? ''), 'varchar') === false) {
            DB::execute("ALTER TABLE email_verification_otps CHANGE COLUMN _id _id VARCHAR(64) NOT NULL");
        }
    } catch (Throwable $e) { error_log('[email_otp] table error: ' . $e->getMessage()); }
    $done = true;
}
function email_otp_clean_purpose(string $purpose): string {
    $purpose = strtolower(trim($purpose));
    $allowed = ['register', 'primary_membership', 'student_membership', 'general'];
    return in_array($purpose, $allowed, true) ? $purpose : 'general';
}
function email_otp_issue(string $email, string $purpose = 'general'): string {
    ensure_email_otp_table();
    $email = strtolower(trim($email));
    $purpose = email_otp_clean_purpose($purpose);
    $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    DB::execute("DELETE FROM email_verification_otps WHERE LOWER(email) = ? AND purpose = ?", [$email, $purpose]);
    DB::insert('email_verification_otps', [
        'email'      => $email,
        'otp'        => $otp,
        'purpose'    => $purpose,
        'expires_at' => gmdate('Y-m-d H:i:s', time() + 600),
        'created_at' => gmdate('Y-m-d H:i:s'),
    ]);
    return $otp;
}
function email_otp_verify_code(string $email, string $otp, string $purpose = 'general'): ?string {
    ensure_email_otp_table();
    $email = strtolower(trim($email));
    $purpose = email_otp_clean_purpose($purpose);
    $row = DB::queryFirst("SELECT * FROM email_verification_otps WHERE LOWER(email) = ? AND purpose = ? ORDER BY _id DESC LIMIT 1", [$email, $purpose]);
    if (!$row || (int)$row['verified'] === 1) return null;
    if (strtotime($row['expires_at'] . ' UTC') < time()) return null;
    if (!hash_equals((string)$row['otp'], trim($otp))) return null;
    $token = bin2hex(random_bytes(20));
    DB::execute("UPDATE email_verification_otps SET verified = 1, verify_token = ?, verified_at = ? WHERE _id = ?", [$token, gmdate('Y-m-d H:i:s'), $row['_id']]);
    return $token;
}
function email_otp_token_ok(string $email, string $token, string $purpose = 'general'): bool {
    ensure_email_otp_table();
    $email = strtolower(trim($email));
    $purpose = email_otp_clean_purpose($purpose);
    $token = trim($token);
    if ($email === '' || $token === '') return false;
    $row = DB::queryFirst("SELECT _id FROM email_verification_otps WHERE LOWER(email) = ? AND purpose = ? AND verify_token = ? AND verified = 1 AND verified_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR) LIMIT 1", [$email, $purpose, $token]);
    return !empty($row);
}
function ensure_user_notification_pref_column(): void {
    static $done = false;
    if ($done) return;
    try {
        $col = DB::queryFirst("SHOW COLUMNS FROM users LIKE 'notification_preference'");
        if (!$col) DB::execute("ALTER TABLE users ADD COLUMN notification_preference VARCHAR(20) NOT NULL DEFAULT 'email'");
    } catch (Throwable $e) {}
    $done = true;
}

/**
 * Dispatch a notification to a user across enabled channels (Email + WhatsApp + SMS).
 */
function dispatch_user_notification(?array $user, string $email, string $subject, string $htmlBody, string $plainText = ''): void {
    if ($email !== '' && function_exists('send_email')) {
        try { send_email([$email], $subject, $htmlBody); } catch (Throwable $e) { error_log('[notify] mail failed: ' . $e->getMessage()); }
    }
    if (!$user) return;

    $pref = strtolower((string)($user['notification_preference'] ?? 'email'));
    $mobile = preg_replace('/\D/', '', (string)($user['mobile'] ?? ''));
    if (strlen($mobile) < 10 || $pref === 'email') return;
    $mobile10 = substr($mobile, -10);
    $textMsg = $plainText !== '' ? $plainText : trim(preg_replace('/\s+/', ' ', strip_tags($htmlBody)));

    $cfg = [];
    try {
        foreach (DB::findAll('org_settings') as $s) {
            $cfg[$s['setting_key'] ?? ''] = $s['setting_value'] ?? '';
        }
    } catch (Throwable $e) { return; }

    $waOn  = intval($cfg['whatsapp_enabled'] ?? 0) === 1;
    $smsOn = intval($cfg['sms_enabled'] ?? 0) === 1;

    if ($waOn && in_array($pref, ['whatsapp', 'whatsapp_sms', 'all'], true) && !empty($cfg['whatsapp_api_url']) && !empty($cfg['whatsapp_api_token'])) {
        $payload = json_encode([
            'messaging_product' => 'whatsapp',
            'to'   => '91' . $mobile10,
            'type' => 'text',
            'text' => ['body' => $textMsg],
        ]);
        $ctx = stream_context_create([
            'http' => [
                'method'  => 'POST',
                'header'  => "Content-Type: application/json\r\nAuthorization: Bearer " . $cfg['whatsapp_api_token'] . "\r\n",
                'content' => $payload,
                'timeout' => 3,
                'ignore_errors' => true,
            ]
        ]);
        @file_get_contents($cfg['whatsapp_api_url'], false, $ctx);
    }

    if ($smsOn && in_array($pref, ['sms', 'whatsapp_sms', 'all'], true) && !empty($cfg['sms_api_key'])) {
        $provider = strtolower((string)($cfg['sms_provider'] ?? ''));
        if (strpos($provider, 'fast2sms') !== false) {
            $ctx = stream_context_create([
                'http' => [
                    'method'  => 'POST',
                    'header'  => "authorization: " . $cfg['sms_api_key'] . "\r\nContent-Type: application/json\r\n",
                    'content' => json_encode(['route' => 'q', 'message' => substr($textMsg, 0, 160), 'numbers' => $mobile10]),
                    'timeout' => 3,
                    'ignore_errors' => true,
                ]
            ]);
            @file_get_contents('https://www.fast2sms.com/dev/bulkV2', false, $ctx);
        }
    }
}

/**
 * Record in-app notification & send blind/published photo request for an awardee.
 */
function send_blind_award_photo_request(array $award, ?array $user, bool $isPublished = false): void {
    $title = $isPublished ? 'You won — we need your photograph' : 'Congratulations — Photograph Required';
    $body  = $isPublished
        ? 'Congratulations! Your entry has been selected as a winner/runner-up. Please upload a clear photograph of yourself from your AISU account so we can publish it and prepare your certificate.'
        : 'Congratulations! Your entry has been shortlisted for an award. Please upload a clear photograph of yourself from your AISU account before results are published. Competition, level, and rank details will remain hidden until official publication.';

    $userId = $award['user_id'] ?? ($user['_id'] ?? '');
    if ($userId !== '') {
        try {
            DB::insert('notifications', [
                'user_id'    => $userId,
                'type'       => 'winner_photo',
                'title'      => $title,
                'body'       => $body,
                'link'       => 'my-account#awards',
                'award_id'   => $award['_id'] ?? '',
                'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
        } catch (Throwable $e) {}
    }

    $email = $award['email'] ?? ($user['email'] ?? '');
    $html = function_exists('base_template')
        ? base_template($title, '<p>Dear ' . htmlspecialchars((string)($award['name'] ?? 'Participant'), ENT_QUOTES) . ',</p><p>' . htmlspecialchars($body, ENT_QUOTES) . '</p><p><a href="https://aisu4india.in/my-account">Open your dashboard</a></p>')
        : ('<p>' . htmlspecialchars($body, ENT_QUOTES) . '</p>');
    dispatch_user_notification($user, $email, $title, $html, $body);
}

/**
 * Notify a student member or registered user (in-app + Email/WhatsApp/SMS) on status updates.
 */
function notify_user_status_update(string $email, string $userId, string $type, string $title, string $body, string $link = 'my-account'): void {
    $user = null;
    if ($userId !== '') $user = DB::findOne('users', '_id', $userId);
    if (!$user && $email !== '') $user = DB::queryFirst("SELECT * FROM users WHERE LOWER(email) = ?", [strtolower(trim($email))]);
    $uid = $user['_id'] ?? $userId;
    if ($uid !== '') {
        try {
            DB::insert('notifications', [
                'user_id'    => $uid,
                'type'       => $type,
                'title'      => $title,
                'body'       => $body,
                'link'       => $link,
                'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
        } catch (Throwable $e) {}
    }
    $targetEmail = $email !== '' ? $email : ($user['email'] ?? '');
    $html = function_exists('base_template')
        ? base_template($title, '<p>' . htmlspecialchars($body, ENT_QUOTES) . '</p><p><a href="https://aisu4india.in/' . htmlspecialchars($link, ENT_QUOTES) . '">View in Your Account</a></p>')
        : ('<p>' . htmlspecialchars($body, ENT_QUOTES) . '</p>');
    dispatch_user_notification($user, $targetEmail, $title, $html, $body);
}

/**
 * Create one in-app notification for a user.
 */
function create_inapp_notification(string $userId, string $type, string $title, string $body, string $link = ''): void {
    if ($userId === '') return;
    try {
        DB::insert('notifications', [
            'user_id'    => $userId,
            'type'       => $type,
            'title'      => mb_substr($title, 0, 200),
            'body'       => $body,
            'link'       => $link,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    } catch (Throwable $e) {}
}

/**
 * Create an in-app notification for every active user in the given roles.
 */
function notify_roles_inapp(array $roles, string $type, string $title, string $body, string $link = ''): void {
    $roles = array_values(array_filter(array_map('strval', $roles)));
    if (!$roles) return;
    try {
        $ph = implode(',', array_fill(0, count($roles), '?'));
        $rows = DB::query("SELECT _id FROM users WHERE status = 'active' AND role IN ($ph)", $roles);
        foreach ($rows as $u) create_inapp_notification((string)$u['_id'], $type, $title, $body, $link);
    } catch (Throwable $e) {}
}

/**
 * Send membership renewal reminders at 30, 7, 3, 2, and 1 days before expiry.
 */
function run_renewal_reminders(): array {
    $milestones = [30, 7, 3, 2, 1];
    $sent = 0;
    $checked = 0;
    $today = date('Y-m-d');

    $sets = [
        ['table' => 'primary_members', 'statusCol' => 'app_status', 'idCol' => 'member_id', 'label' => 'Primary Membership'],
        ['table' => 'student_members', 'statusCol' => 'status',     'idCol' => 'student_id', 'label' => 'Student Membership'],
    ];

    foreach ($sets as $cfg) {
        $rows = DB::query(
            "SELECT *, DATEDIFF(expiry_date, ?) AS days_left FROM {$cfg['table']} WHERE {$cfg['statusCol']} = 'approved' AND expiry_date IS NOT NULL AND DATEDIFF(expiry_date, ?) IN (30, 7, 3, 2, 1)",
            [$today, $today]
        );
        foreach ($rows as $r) {
            $checked++;
            $days = intval($r['days_left'] ?? 0);
            if (!in_array($days, $milestones, true)) continue;
            $memId = $r[$cfg['idCol']] ?? ($r['_id'] ?? '');
            $email = strtolower(trim((string)($r['email'] ?? '')));
            $userId = $r['user_id'] ?? '';
            $nType = "renewal_reminder_{$days}d";
            $already = DB::queryFirst(
                "SELECT _id FROM notifications WHERE type = ? AND link LIKE ? LIMIT 1",
                [$nType, '%' . $memId . '%']
            );
            if ($already) continue;

            $title = "{$cfg['label']} Renewal Reminder ({$days} day" . ($days === 1 ? '' : 's') . " left)";
            $body  = "Dear " . ($r['fullname'] ?? 'Member') . ", your {$cfg['label']} ({$memId}) expires on {$r['expiry_date']} ({$days} day" . ($days === 1 ? '' : 's') . " remaining). Please renew your membership from your AISU account.";
            notify_user_status_update($email, $userId, $nType, $title, $body, 'my-account?ref=' . urlencode($memId));
            $sent++;
        }
    }
    return ['checked' => $checked, 'sent' => $sent, 'milestones' => $milestones, 'date' => $today];
}

/**
 * Ensure jurisdiction mapping, state-code audit, promotion request,
 * and approval audit tables exist (safe, idempotent).
 */
function ensure_jurisdiction_tables(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        DB::execute("CREATE TABLE IF NOT EXISTS geo_states (
            _id        VARCHAR(64)  PRIMARY KEY,
            name       VARCHAR(128) NOT NULL,
            code       VARCHAR(10)  NOT NULL,
            is_active  TINYINT(1)   NOT NULL DEFAULT 1,
            created_by VARCHAR(64)  DEFAULT NULL,
            created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME     DEFAULT NULL,
            UNIQUE KEY uidx_geo_states_name (name),
            UNIQUE KEY uidx_geo_states_code (code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        DB::execute("CREATE TABLE IF NOT EXISTS geo_districts (
            _id        VARCHAR(64)  PRIMARY KEY,
            state_id   VARCHAR(64)  NOT NULL,
            name       VARCHAR(128) NOT NULL,
            is_active  TINYINT(1)   NOT NULL DEFAULT 1,
            created_by VARCHAR(64)  DEFAULT NULL,
            created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME     DEFAULT NULL,
            UNIQUE KEY uidx_geo_districts_state_name (state_id, name),
            KEY idx_geo_districts_state (state_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        DB::execute("CREATE TABLE IF NOT EXISTS geo_mandals (
            _id         VARCHAR(64)  PRIMARY KEY,
            state_id    VARCHAR(64)  NOT NULL,
            district_id VARCHAR(64)  NOT NULL,
            name        VARCHAR(128) NOT NULL,
            is_active   TINYINT(1)   NOT NULL DEFAULT 1,
            created_by  VARCHAR(64)  DEFAULT NULL,
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME     DEFAULT NULL,
            UNIQUE KEY uidx_geo_mandals_district_name (district_id, name),
            KEY idx_geo_mandals_district (district_id),
            KEY idx_geo_mandals_state (state_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        DB::execute("CREATE TABLE IF NOT EXISTS geo_villages (
            _id         VARCHAR(64)  PRIMARY KEY,
            state_id    VARCHAR(64)  NOT NULL,
            district_id VARCHAR(64)  NOT NULL,
            mandal_id   VARCHAR(64)  NOT NULL,
            name        VARCHAR(128) NOT NULL,
            is_active   TINYINT(1)   NOT NULL DEFAULT 1,
            created_by  VARCHAR(64)  DEFAULT NULL,
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME     DEFAULT NULL,
            UNIQUE KEY uidx_geo_villages_mandal_name (mandal_id, name),
            KEY idx_geo_villages_mandal (mandal_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        DB::execute("CREATE TABLE IF NOT EXISTS state_code_audit (
            _id             VARCHAR(64)  PRIMARY KEY,
            state_id        VARCHAR(64)  DEFAULT NULL,
            state_name      VARCHAR(128) NOT NULL DEFAULT '',
            old_code        VARCHAR(10)  NOT NULL DEFAULT '',
            new_code        VARCHAR(10)  NOT NULL DEFAULT '',
            reason          VARCHAR(255) DEFAULT '',
            changed_by      VARCHAR(64)  DEFAULT NULL,
            changed_by_name VARCHAR(255) DEFAULT '',
            created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_sca_state (state_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        DB::execute("CREATE TABLE IF NOT EXISTS approval_audit_log (
            _id          VARCHAR(64)  PRIMARY KEY,
            request_type VARCHAR(64)  NOT NULL,
            request_id   VARCHAR(64)  NOT NULL,
            action       VARCHAR(32)  NOT NULL,
            actor_id     VARCHAR(64)  DEFAULT NULL,
            actor_name   VARCHAR(255) DEFAULT '',
            actor_role   VARCHAR(32)  DEFAULT '',
            comment      TEXT         DEFAULT NULL,
            created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_aal_type_id (request_type, request_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        DB::execute("CREATE TABLE IF NOT EXISTS promotion_requests (
            _id                      VARCHAR(64)  PRIMARY KEY,
            member_id                VARCHAR(64)  NOT NULL DEFAULT '',
            member_internal_id       VARCHAR(64)  NOT NULL DEFAULT '',
            member_name              VARCHAR(255) NOT NULL DEFAULT '',
            action_type              VARCHAR(32)  NOT NULL DEFAULT 'promote',
            old_role                 VARCHAR(64)  DEFAULT '',
            new_role                 VARCHAR(64)  DEFAULT '',
            old_level                VARCHAR(64)  DEFAULT '',
            new_level                VARCHAR(64)  DEFAULT '',
            old_designation          VARCHAR(255) DEFAULT '',
            new_designation          VARCHAR(255) DEFAULT '',
            state                    VARCHAR(128) DEFAULT '',
            district                 VARCHAR(128) DEFAULT '',
            mandal                   VARCHAR(128) DEFAULT '',
            village                  VARCHAR(128) DEFAULT '',
            institution              VARCHAR(255) DEFAULT '',
            requested_by             VARCHAR(64)  DEFAULT NULL,
            requested_by_name        VARCHAR(255) DEFAULT '',
            requested_by_designation VARCHAR(255) DEFAULT '',
            requested_by_level       VARCHAR(64)  DEFAULT '',
            note                     TEXT         DEFAULT NULL,
            status                   VARCHAR(32)  NOT NULL DEFAULT 'pending',
            reviewed_by              VARCHAR(64)  DEFAULT NULL,
            reviewed_by_name         VARCHAR(255) DEFAULT '',
            reviewed_at              DATETIME     DEFAULT NULL,
            review_comment           TEXT         DEFAULT NULL,
            created_at               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_pr_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Seed canonical 36 Indian States & UTs + existing shortcodes if geo_states is empty
        $stCnt = DB::queryFirst("SELECT COUNT(*) AS c FROM geo_states");
        if (intval($stCnt['c'] ?? 0) === 0) {
            $seedStates = [
                'Andhra Pradesh' => 'AP', 'Arunachal Pradesh' => 'AR', 'Assam' => 'AS',
                'Bihar' => 'BR', 'Chhattisgarh' => 'CG', 'Goa' => 'GA', 'Gujarat' => 'GJ',
                'Haryana' => 'HR', 'Himachal Pradesh' => 'HP', 'Jharkhand' => 'JH',
                'Karnataka' => 'KA', 'Kerala' => 'KL', 'Madhya Pradesh' => 'MP',
                'Maharashtra' => 'MH', 'Manipur' => 'MN', 'Meghalaya' => 'ML',
                'Mizoram' => 'MZ', 'Nagaland' => 'NL', 'Odisha' => 'OR', 'Punjab' => 'PB',
                'Rajasthan' => 'RJ', 'Sikkim' => 'SK', 'Tamil Nadu' => 'TN',
                'Telangana' => 'TS', 'Tripura' => 'TR', 'Uttar Pradesh' => 'UP',
                'Uttarakhand' => 'UK', 'West Bengal' => 'WB',
                'Andaman and Nicobar Islands' => 'AN', 'Chandigarh' => 'CH',
                'Dadra and Nagar Haveli and Daman and Diu' => 'DH', 'Delhi' => 'DL',
                'Jammu and Kashmir' => 'JK', 'Ladakh' => 'LA',
                'Lakshadweep' => 'LD', 'Puducherry' => 'PY',
            ];
            foreach ($seedStates as $sName => $sCode) {
                DB::execute(
                    "INSERT IGNORE INTO geo_states (_id, name, code, is_active, created_by) VALUES (?, ?, ?, 1, 'system_seed')",
                    [DB::makeId(), $sName, $sCode]
                );
            }
            if (method_exists('DB', 'resetStateCodeCache')) {
                DB::resetStateCodeCache();
            }
        }
    } catch (Throwable $e) {
        error_log('ensure_jurisdiction_tables error: ' . $e->getMessage());
    }
}

/**
 * Record an approval decision in the centralized approval_audit_log table.
 */
function log_approval_audit(string $requestType, string $requestId, string $action, array $claims, string $comment = ''): void {
    ensure_jurisdiction_tables();
    try {
        DB::insert('approval_audit_log', [
            'request_type' => $requestType,
            'request_id'   => $requestId,
            'action'       => $action,
            'actor_id'     => $claims['sub'] ?? '',
            'actor_name'   => $claims['name'] ?? '',
            'actor_role'   => $claims['role'] ?? '',
            'comment'      => $comment,
        ]);
    } catch (Throwable $e) {
        error_log('approval_audit_log insert failed: ' . $e->getMessage());
    }
}

/**
 * Validate State -> District -> Mandal -> Village mapping consistency
 * when mapped records exist in geo_* tables.
 */
function validate_jurisdiction_combo(string $state, string $district = '', string $mandal = '', string $village = ''): ?string {
    if ($state === '') return null;
    try {
        ensure_jurisdiction_tables();
        $st = DB::queryFirst("SELECT _id FROM geo_states WHERE LOWER(name) = LOWER(?) LIMIT 1", [$state]);
        if (!$st || $district === '') return null;
        $dCount = DB::queryFirst("SELECT COUNT(*) AS c FROM geo_districts WHERE state_id = ?", [$st['_id']]);
        if (intval($dCount['c'] ?? 0) === 0) return null;
        $dist = DB::queryFirst("SELECT _id FROM geo_districts WHERE state_id = ? AND LOWER(name) = LOWER(?) LIMIT 1", [$st['_id'], $district]);
        if (!$dist) return "District '$district' does not belong to state '$state'.";
        if ($mandal === '') return null;
        $mCount = DB::queryFirst("SELECT COUNT(*) AS c FROM geo_mandals WHERE district_id = ?", [$dist['_id']]);
        if (intval($mCount['c'] ?? 0) === 0) return null;
        $man = DB::queryFirst("SELECT _id FROM geo_mandals WHERE district_id = ? AND LOWER(name) = LOWER(?) LIMIT 1", [$dist['_id'], $mandal]);
        if (!$man) return "Mandal '$mandal' does not belong to district '$district'.";
        if ($village === '') return null;
        $vCount = DB::queryFirst("SELECT COUNT(*) AS c FROM geo_villages WHERE mandal_id = ?", [$man['_id']]);
        if (intval($vCount['c'] ?? 0) === 0) return null;
        $vil = DB::queryFirst("SELECT _id FROM geo_villages WHERE mandal_id = ? AND LOWER(name) = LOWER(?) LIMIT 1", [$man['_id'], $village]);
        if (!$vil) return "Village '$village' does not belong to mandal '$mandal'.";
    } catch (Throwable $e) {}
    return null;
}

/**
 * Check whether an admin/org_member can view a jurisdiction-scoped record.
 * Supports super_admin, national (all), state/regional (comma-separated states),
 * district/zonal (state + district), mandal/divisional (state + district + mandal),
 * village (state + district + mandal + village), and institutional (state + district + institution).
 */
function can_view_jurisdiction_record(array $claims, array $row): bool {
    $role = $claims['role'] ?? '';
    if ($role === 'super_admin') return true;
    $lvl = strtolower(trim((string)($claims['designation_level'] ?? '')));
    if ($lvl === 'national' || $lvl === 'founder') return true;

    $rowState  = strtolower(trim((string)($row['state'] ?? '')));
    $rowDist   = strtolower(trim((string)($row['district'] ?? '')));
    $rowMandal = strtolower(trim((string)($row['mandal'] ?? '')));
    $rowVill   = strtolower(trim((string)($row['village'] ?? '')));
    $rowInst   = strtolower(trim((string)($row['institution'] ?? $row['institute_name'] ?? '')));

    $checkOne = function (string $lvl, string $state, string $district, string $mandal, string $village, string $institution) use ($rowState, $rowDist, $rowMandal, $rowVill, $rowInst): bool {
        $actorStates = array_filter(array_map('trim', explode(',', strtolower($state))));
        $actorDists  = array_filter(array_map('trim', explode(',', strtolower($district))));
        $actorMandal = strtolower(trim($mandal));
        $actorVill   = strtolower(trim($village));
        $actorInst   = strtolower(trim($institution));
        if (in_array($lvl, ['state', 'regional'], true)) {
            if (!$actorStates) return false;
            return $rowState !== '' && in_array($rowState, $actorStates, true);
        }
        if (in_array($lvl, ['district', 'zonal'], true)) {
            if (!$actorStates || $rowState === '' || !in_array($rowState, $actorStates, true)) return false;
            if ($actorDists && ($rowDist === '' || !in_array($rowDist, $actorDists, true))) return false;
            return true;
        }
        if (in_array($lvl, ['mandal', 'divisional'], true)) {
            if (!$actorStates || $rowState === '' || !in_array($rowState, $actorStates, true)) return false;
            if ($actorDists && ($rowDist === '' || !in_array($rowDist, $actorDists, true))) return false;
            if ($actorMandal !== '' && ($rowMandal === '' || $rowMandal !== $actorMandal)) return false;
            return true;
        }
        if ($lvl === 'village') {
            if (!$actorStates || $rowState === '' || !in_array($rowState, $actorStates, true)) return false;
            if ($actorDists && ($rowDist === '' || !in_array($rowDist, $actorDists, true))) return false;
            if ($actorMandal !== '' && ($rowMandal === '' || $rowMandal !== $actorMandal)) return false;
            if ($actorVill !== '' && ($rowVill === '' || $rowVill !== $actorVill)) return false;
            return true;
        }
        if ($lvl === 'institutional') {
            if (!$actorStates || $rowState === '' || !in_array($rowState, $actorStates, true)) return false;
            if ($actorDists && ($rowDist === '' || !in_array($rowDist, $actorDists, true))) return false;
            if ($actorInst !== '' && ($rowInst === '' || $rowInst !== $actorInst)) return false;
            return true;
        }
        // Fallback: require matching state when set; never expose global records to unscoped org_member
        if (!$actorStates) return false;
        return $rowState !== '' && in_array($rowState, $actorStates, true);
    };

    // Multi-designation support: if the member holds several designations (possibly in
    // different levels / states), allow access when ANY designation grants jurisdiction.
    $rows = $claims['jurisdictions'] ?? null;
    if (is_array($rows) && count($rows) > 0) {
        foreach ($rows as $r) {
            $rl = strtolower(trim((string)($r['level'] ?? '')));
            if ($rl === 'national' || $rl === 'founder') return true;
            if ($checkOne($rl, (string)($r['state'] ?? ''), (string)($r['district'] ?? ''), (string)($r['mandal'] ?? ''), (string)($r['village'] ?? ''), (string)($r['institution'] ?? ''))) return true;
        }
        return false;
    }

    return $checkOne($lvl, (string)($claims['state'] ?? ''), (string)($claims['district'] ?? ''), (string)($claims['mandal'] ?? ''), (string)($claims['village'] ?? ''), (string)($claims['institution'] ?? ''));
}

/**
 * Read a setting from org_settings with fallback.
 */
function get_org_setting(string $key, $default = '') {
    try {
        $row = DB::findOne('org_settings', 'setting_key', $key);
        if ($row && isset($row['setting_value']) && $row['setting_value'] !== '') {
            return $row['setting_value'];
        }
    } catch (Throwable $e) {}
    return $default;
}

/**
 * Ensure payment/verification columns exist even on pre-existing databases.
 */
function ensure_payment_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $payCols = [
        'amount'                   => 0.0,
        'payment_method'           => '',
        'razorpay_order_id'        => '',
        'razorpay_signature'       => '',
        'utr_number'               => '',
        'payment_verified_by'      => '',
        'payment_verified_at'      => '',
        'payment_rejection_reason' => '',
    ];
    try {
        DB::ensureSchemaColumns('primary_members', $payCols);
        DB::ensureSchemaColumns('student_members', $payCols);
        DB::ensureSchemaColumns('event_registrations', $payCols);
    } catch (Throwable $e) {}
}

/**
 * Prevent duplicate/replay Razorpay payment IDs or UTR numbers across payment tables.
 */
function assert_unique_payment_refs(
    string $razorpayPaymentId = '',
    string $utrNumber = '',
    string $excludeTable = '',
    string $excludeId = ''
): void {
    $tables = ['primary_members', 'student_members', 'event_registrations'];
    $rzpId = trim($razorpayPaymentId);
    $utr   = strtoupper(trim($utrNumber));

    if ($rzpId !== '') {
        foreach ($tables as $tbl) {
            try {
                $cols = DB::query("SHOW COLUMNS FROM `$tbl` LIKE 'razorpay_payment_id'");
                if (!$cols) continue;
                $row = DB::queryFirst(
                    "SELECT _id FROM `$tbl` WHERE razorpay_payment_id = ? LIMIT 1",
                    [$rzpId]
                );
                if ($row && !($tbl === $excludeTable && $row['_id'] === $excludeId)) {
                    err('This Razorpay payment ID has already been used for another registration.', 409);
                }
            } catch (Throwable $e) {}
        }
    }

    if ($utr !== '') {
        foreach ($tables as $tbl) {
            try {
                $cols = DB::query("SHOW COLUMNS FROM `$tbl` LIKE 'utr_number'");
                if (!$cols) continue;
                $row = DB::queryFirst(
                    "SELECT _id, payment_status FROM `$tbl` WHERE UPPER(TRIM(utr_number)) = ? AND COALESCE(payment_status,'pending') != 'rejected' LIMIT 1",
                    [$utr]
                );
                if ($row && !($tbl === $excludeTable && $row['_id'] === $excludeId)) {
                    err('This UTR / Transaction Reference Number has already been submitted.', 409);
                }
            } catch (Throwable $e) {}
        }
    }
}

/**
 * Verify a Razorpay payment server-side via HMAC signature (and API capture check when reachable).
 */
function verify_razorpay_submission(
    string $paymentId,
    string $orderId,
    string $signature,
    float $expectedRupees = 0
): array {
    $paymentId = trim($paymentId);
    $orderId   = trim($orderId);
    $signature = trim($signature);

    if ($paymentId === '' || $orderId === '' || $signature === '') {
        err('Incomplete Razorpay payment verification details (order ID and signature required).', 400);
    }

    assert_unique_payment_refs($paymentId, '');

    require_once __DIR__ . '/razorpay_helper.php';
    $razorpay = new RazorpayHelper();
    if (!$razorpay->isConfigured()) {
        err('Razorpay gateway is not configured.', 500);
    }
    if (!$razorpay->verifyPayment($orderId, $paymentId, $signature)) {
        err('Razorpay payment signature verification failed.', 400);
    }

    $apiPay = $razorpay->fetchPayment($paymentId);
    if ($apiPay) {
        if (!empty($apiPay['order_id']) && $apiPay['order_id'] !== $orderId) {
            err('Razorpay payment does not match the created order.', 400);
        }
        $st = strtolower((string)($apiPay['status'] ?? ''));
        if ($st !== '' && !in_array($st, ['captured', 'authorized'], true)) {
            err('Razorpay payment was not captured (status: ' . $st . ').', 400);
        }
        if ($expectedRupees > 0 && isset($apiPay['amount']) && intval($apiPay['amount']) < intval(round($expectedRupees * 100))) {
            err('Razorpay paid amount is less than the required fee.', 400);
        }
    }

    return [
        'verified' => true,
        'amount'   => ($apiPay && isset($apiPay['amount'])) ? round(intval($apiPay['amount']) / 100, 2) : $expectedRupees,
        'method'   => $apiPay['method'] ?? 'razorpay',
    ];
}

/**
 * Resolve & validate payment fields submitted with Primary/Student/Event forms.
 */
function resolve_submitted_payment(
    array $data,
    ?string $paymentFile,
    float $fee,
    string $excludeTable = '',
    string $excludeId = ''
): array {
    $razorpayId = trim((string)($data['razorpay_payment_id'] ?? ''));
    $rzpOrderId = trim((string)($data['razorpay_order_id'] ?? ''));
    $rzpSig     = trim((string)($data['razorpay_signature'] ?? ''));
    $utr        = strtoupper(trim((string)($data['utr_number'] ?? '')));
    $payMethod  = trim((string)($data['payment_method'] ?? ''));
    $now        = gmdate('Y-m-d\TH:i:s\Z');

    if ($fee <= 0 && $razorpayId === '' && !$paymentFile && $utr === '') {
        return [
            'amount'              => 0.0,
            'payment_method'      => 'free',
            'payment_status'      => 'verified',
            'razorpay_payment_id' => '',
            'razorpay_order_id'   => '',
            'razorpay_signature'  => '',
            'utr_number'          => '',
            'payment_verified_by' => 'auto_free',
            'payment_verified_at' => $now,
        ];
    }

    if ($razorpayId !== '') {
        $v = verify_razorpay_submission($razorpayId, $rzpOrderId, $rzpSig, $fee);
        return [
            'amount'              => $v['amount'],
            'payment_method'      => 'razorpay',
            'payment_status'      => 'verified',
            'razorpay_payment_id' => $razorpayId,
            'razorpay_order_id'   => $rzpOrderId,
            'razorpay_signature'  => $rzpSig,
            'utr_number'          => '',
            'payment_verified_by' => 'razorpay_auto',
            'payment_verified_at' => $now,
        ];
    }

    if ($payMethod === 'phonepe_qr' || $paymentFile || $utr !== '') {
        if ($fee > 0 && !$paymentFile && $utr === '') {
            err('Please upload the manual payment screenshot and enter the UTR / Transaction Reference Number.', 400);
        }
        assert_unique_payment_refs('', $utr, $excludeTable, $excludeId);
        return [
            'amount'              => $fee,
            'payment_method'      => 'phonepe_qr',
            'payment_status'      => 'pending',
            'razorpay_payment_id' => '',
            'razorpay_order_id'   => '',
            'razorpay_signature'  => '',
            'utr_number'          => $utr,
            'payment_verified_by' => null,
            'payment_verified_at' => null,
        ];
    }

    err('Please complete online payment (Razorpay) or submit Manual QR payment proof before submitting.', 400);
}

/**
 * Super Admin manual payment approve/reject helper shared across membership tables.
 */
function process_membership_payment_verification(
    string $table,
    string $appStatusCol,
    string $appRejCol,
    string $targetId,
    array $data,
    array $claims
): void {
    $rec = DB::findById($table, $targetId);
    if (!$rec) err('Record not found', 404);

    $action = strtolower(trim((string)($data['action'] ?? 'approve')));
    if (!in_array($action, ['approve', 'reject'], true)) {
        err('Invalid action. Must be approve or reject.', 400);
    }

    $method = strtolower(trim((string)($rec['payment_method'] ?? '')));
    $curPay = strtolower(trim((string)($rec['payment_status'] ?? 'pending')));

    if ($method === 'razorpay' && $curPay === 'verified') {
        err('Verified Razorpay transactions do not require manual approval and cannot be manually altered.', 400);
    }

    $now = gmdate('Y-m-d\TH:i:s\Z');
    if ($action === 'approve') {
        if ($curPay === 'verified') {
            err('This payment has already been verified.', 409);
        }
        if (empty($rec['payment_proof']) && empty($rec['utr_number'])) {
            err('Cannot verify manual payment: no payment screenshot or UTR reference found.', 400);
        }
        assert_unique_payment_refs('', (string)($rec['utr_number'] ?? ''), $table, $rec['_id']);

        DB::updateOne($table, $rec['_id'], [
            'payment_status'           => 'verified',
            'payment_verified_by'      => $claims['sub'],
            'payment_verified_at'      => $now,
            'payment_rejection_reason' => '',
        ]);
        audit_log("verify_payment_approve", $table, $rec['_id'], 'Manual payment verified. UTR: ' . ($rec['utr_number'] ?? ''), $claims);
        ok(['payment_status' => 'verified'], 'Manual payment verified successfully.');
    } else {
        $reason = trim((string)($data['reason'] ?? ''));
        if ($reason === '') err('Rejection reason is required.', 400);
        if ($curPay === 'rejected') err('Payment is already rejected.', 409);

        $upd = [
            'payment_status'           => 'rejected',
            'payment_verified_by'      => $claims['sub'],
            'payment_verified_at'      => $now,
            'payment_rejection_reason' => $reason,
        ];
        if (($rec[$appStatusCol] ?? 'pending') === 'pending') {
            $upd[$appStatusCol] = 'rejected';
            $upd[$appRejCol]    = 'Payment rejected: ' . $reason;
        }
        DB::updateOne($table, $rec['_id'], $upd);
        if (function_exists('send_application_rejected')) {
            try { send_application_rejected($rec, 'Payment rejected: ' . $reason); } catch (Throwable $e) {}
        }
        audit_log("verify_payment_reject", $table, $rec['_id'], "Payment rejected: $reason", $claims);
        ok(['payment_status' => 'rejected'], 'Manual payment rejected and recorded with reason.');
    }
}
