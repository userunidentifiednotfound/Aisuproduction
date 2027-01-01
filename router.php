<?php
// =============================================================
//  AISU Root Router — Serves static files + routes API to backend
//  Usage (dev):  php -S localhost:8000 router.php
//  Supports clean extensionless URLs locally (e.g. /about -> about.html)
// =============================================================

// The PHP built-in dev server is single-threaded; closing each connection
// prevents idle keep-alive sockets from blocking other requests.
header('Connection: close');

// ── Global security headers (static + API responses) ─────────
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), microphone=(self), camera=(self), payment=(self)');
header_remove('X-Powered-By');
$__https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
if ($__https) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    header("Content-Security-Policy: default-src 'self' https: data: blob: 'unsafe-inline' 'unsafe-eval'; connect-src 'self' https: wss: ws:; media-src 'self' blob: data: https:; img-src 'self' data: blob: https:; frame-ancestors 'self'; base-uri 'self'; form-action 'self'; upgrade-insecure-requests");
} else {
    header("Content-Security-Policy: default-src 'self' https: data: blob: 'unsafe-inline' 'unsafe-eval'; connect-src 'self' https: wss: ws:; media-src 'self' blob: data: https:; img-src 'self' data: blob: https:; frame-ancestors 'self'; base-uri 'self'; form-action 'self'");
}

// ── Threat detection: block and log scanners / injection probes ──
require_once __DIR__ . '/backend-php/security_guard.php';
aisu_security_guard_run();

// ── Load .env file if present ────────────────────────────────
$envFile = __DIR__ . '/backend-php/.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0) continue;
        if (strpos($line, '=') !== false) {
            list($key, $val) = explode('=', $line, 2);
            $key = trim($key);
            $val = trim($val);
            if ((strpos($val, '"') === 0 && strrpos($val, '"') === strlen($val)-1) ||
                (strpos($val, "'") === 0 && strrpos($val, "'") === strlen($val)-1)) {
                $val = substr($val, 1, -1);
            }
            if (getenv($key) === false) {
                putenv("$key=$val");
                $_ENV[$key] = $val;
            }
        }
    }
}

$uri = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
if (strpos($uri, "\0") !== false || strpos($uri, '..') !== false) {
    http_response_code(400);
    echo 'Bad Request';
    return true;
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// 1. API requests → backend front controller
if (strpos($uri, '/api/') === 0 || $uri === '/api' || strpos($uri, '/backend-php/api/') === 0 || $uri === '/backend-php/api') {
    // Keep SCRIPT_NAME as the front router so index.php does not strip /api
    $backendFile = __DIR__ . '/backend-php/index.php';
    if (file_exists($backendFile)) {
        require $backendFile;
    } else {
        http_response_code(500);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['success' => false, 'message' => 'Backend not found']);
    }
    return true;
}

// Serve a static file with gzip + cache headers (the built-in server sends none).
function serve_static_file(string $file): bool {
    static $types = [
        'html' => 'text/html; charset=UTF-8', 'css' => 'text/css; charset=UTF-8',
        'js' => 'application/javascript; charset=UTF-8', 'json' => 'application/json; charset=UTF-8',
        'svg' => 'image/svg+xml', 'txt' => 'text/plain; charset=UTF-8', 'xml' => 'application/xml',
        'webp' => 'image/webp', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif', 'ico' => 'image/x-icon', 'woff2' => 'font/woff2', 'woff' => 'font/woff',
        'ttf' => 'font/ttf', 'mp4' => 'video/mp4', 'pdf' => 'application/pdf',
    ];
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    if (!isset($types[$ext])) { return false; }
    $mtime = filemtime($file);
    $size  = filesize($file);
    $etag  = '"' . dechex($mtime) . '-' . dechex($size) . '"';
    header('Content-Type: ' . $types[$ext]);
    header('ETag: ' . $etag);
    header($ext === 'html' ? 'Cache-Control: no-cache' : 'Cache-Control: public, max-age=86400');
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        return true;
    }
    $compressible = in_array($ext, ['html', 'css', 'js', 'json', 'svg', 'txt', 'xml'], true);
    if ($compressible && $size > 1024 && stripos($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip') !== false) {
        header('Content-Encoding: gzip');
        header('Vary: Accept-Encoding');
        echo gzencode((string) file_get_contents($file), 6);
        return true;
    }
    header('Content-Length: ' . $size);
    readfile($file);
    return true;
}

// 2. Root path — serve index.html
if ($uri === '/' || $uri === '') {
    $index = __DIR__ . '/index.html';
    if (is_file($index)) {
        serve_static_file($index);
        return true;
    }
    return false;
}

// 2b. Block hidden/dot files, sensitive files and uploaded script execution even on the PHP built-in server
if (preg_match('#(^|/)\.(?!well-known/)#', $uri)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => false, 'message' => 'Forbidden']);
    return true;
}
if (preg_match('#^/backend-php/uploads/.*\.(php|phtml|php\d|phar|htaccess)$#i', $uri)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => false, 'message' => 'Forbidden']);
    return true;
}
if (preg_match('#^/backend-php/(\.env|env|config\.php|db\.php|utils\.php|rbac\.php|jwt_handler\.php|email_service\.php|email_engine\.php|sms_service\.php|razorpay_helper\.php|points_lib\.php|scheduler\.php|cron_.*\.php|seed_.*\.php|security_guard\.php|routes/|data/|vendor/|composer\.|.*\.(sql|log|md|ini|bak|json)$)#i', $uri)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => false, 'message' => 'Forbidden']);
    return true;
}

// 2b-2. Never execute PHP source files directly (only /api routes go through the front controller).
// Static uploaded assets under /backend-php/uploads/ are allowed (dangerous types were blocked above).
$isUploadAsset = (strpos($uri, '/backend-php/uploads/') === 0);
if (preg_match('#^/.*\.php$#i', $uri) || (!$isUploadAsset && preg_match('#^/(backend-php|includes|config|vendor)(/|$)#i', $uri))) {
    http_response_code(403);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => false, 'message' => 'Forbidden']);
    return true;
}

// 2c. Never show .html in public URLs — redirect /page.html to /page (keep query string)
if (($method === 'GET' || $method === 'HEAD') && preg_match('#^(.+)\.html$#i', $uri, $hm)) {
    $cleanTarget = ($hm[1] === '/index' || $hm[1] === 'index') ? '/' : '/' . ltrim($hm[1], '/');
    $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
    header('Location: ' . $cleanTarget . ($qs !== '' ? '?' . $qs : ''), true, 301);
    return true;
}

// 3. Existing static file — serve with gzip + cache headers
$filePath = __DIR__ . $uri;
if (is_file($filePath)) {
    if (serve_static_file($filePath)) { return true; }
    http_response_code(403);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => false, 'message' => 'Forbidden']);
    return true;
}

// 4. Clean URL → real .html file with a 301 from the .html form
if (preg_match('#^(.+)\.html$#', $uri, $m)) {
    header('Location: /' . $m[1] . (isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== '' ? '?' . $_SERVER['QUERY_STRING'] : ''), true, 301);
    return true;
}
if (!preg_match('/\.\w+$/', $uri)) {
    $htmlPath = __DIR__ . rtrim($uri, '/') . '.html';
    if (is_file($htmlPath)) {
        serve_static_file($htmlPath);
        return true;
    }
    // Direct PHP source execution is never allowed.
}

// 5. Not found
http_response_code(404);
header('Content-Type: text/html; charset=UTF-8');
echo '<!doctype html><title>404 — AISU</title><h1>404 — Page not found</h1><p><a href="/">Return to the AISU home page</a></p>';
return true;
