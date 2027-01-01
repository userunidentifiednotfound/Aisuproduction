<?php
// =============================================================
//  security_guard.php — Scanner / attack detection + logging
//  Runs on every request (root router and API front controller).
//  Only loads the database when a threat is detected.
// =============================================================

if (!function_exists('aisu_security_guard_run')) {

    function aisu_security_client_ip(): string {
        $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
        $ip = trim(explode(',', (string)$ip)[0]);
        return substr($ip, 0, 64);
    }

    function aisu_security_guard_run(): void {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = rawurldecode((string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'));
        $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        $target = $uri . ($qs !== '' ? ('?' . $qs) : '');
        $probe = rawurldecode($target);
        $reason = '';

        if ($method === 'TRACE' || $method === 'TRACK') {
            $reason = 'Dangerous HTTP method ' . $method;
        }

        if ($reason === '' && strpos($probe, "\0") !== false) {
            $reason = 'Null byte injection';
        }

        // SQL injection probes
        if ($reason === '' && preg_match('/\bunion(?:\s|\+|%20)+select\b|\bselect\b[\w\s\*,.`]{1,80}\bfrom\b|\binformation_schema\b|\bsleep\s*\(|\bbenchmark\s*\(|\bxp_cmdshell\b|\bload_file\s*\(|\binto\s+(?:out|dump)file\b|\bor\s+1\s*=\s*1\b|[\'"]\s*or\s*[\'"]\s*[\'"]?\s*=|;\s*drop\s+table\b/i', $probe)) {
            $reason = 'SQL injection pattern';
        }

        // Cross-site scripting probes
        if ($reason === '' && preg_match('/<\s*script\b|javascript\s*:|on(?:error|load|mouseover|focus|click)\s*=|document\.cookie|\beval\s*\(|\bprompt\s*\(/i', $probe)) {
            $reason = 'XSS / script injection pattern';
        }

        // Path traversal / local file inclusion probes
        if ($reason === '' && preg_match('/\.\.(?:\/|\\\\|%2f|%5c)|\/etc\/(?:passwd|shadow|hosts|group)\b|win\.ini|boot\.ini|proc\/self\/environ/i', $probe)) {
            $reason = 'Path traversal / LFI probe';
        }

        // Known sensitive file, admin panel and backup probes (web scanner signatures)
        if ($reason === '' && preg_match('#(?:^|/)(?:\.env(?:\.[\w-]+)?|\.git(?:\/|$)|\.svn(?:\/|$)|\.hg(?:\/|$)|wp-admin|wp-login\.php|wp-content|wp-includes|xmlrpc\.php|phpmyadmin|pma|myadmin|adminer(?:\.php)?|vendor(?:\/|$)|composer\.(?:json|lock)|package(?:-lock)?\.json|config\.php|db\.php|utils\.php|rbac\.php|jwt_handler\.php|phpunit(?:\.xml)?|actuator|server-status|server-info|docker|\.aws|\.ssh|id_rsa(?:\.pub)?|web\.config|crossdomain\.xml|eval-stdin\.php|shell\.php|c99\.php|r57\.php|webshell|cgi-bin|backup|backups|dump|database|db_backup|\.DS_Store|\.htaccess|\.htpasswd|error_log|debug\.log|[^/]+\.(?:sql|bak|old|zip|tar|gz|7z|rar|log|ini|cfg))(?:/|$|\?)#i', $probe)) {
            $reason = 'Sensitive file / scanner probe';
        }

        // Known vulnerability scanner user-agents
        if ($reason === '' && preg_match('/\b(sqlmap|nikto|nmap|masscan|dirbuster|gobuster|wfuzz|acunetix|nessus|openvas|nuclei|wpscan|zgrab|whatweb|arachni|skipfish|havij|commix|xsstrike|dalfox)\b/i', $ua)) {
            $reason = 'Scanner user-agent detected';
        }

        if ($reason === '') return;

        // Threat detected: log to Security Operations then block.
        try {
            require_once __DIR__ . '/config.php';
            require_once __DIR__ . '/db.php';
            require_once __DIR__ . '/rbac.php';
            if (function_exists('ensure_security_tables')) ensure_security_tables();
            if (function_exists('record_security_event')) {
                record_security_event(
                    'scan_detected',
                    $method . ' ' . mb_substr($uri, 0, 180),
                    'high',
                    [
                        'ip' => aisu_security_client_ip(),
                        'email' => '',
                        'details' => 'Scanner/attack blocked (' . $reason . ') | Method: ' . $method
                            . ' | URI: ' . mb_substr($target, 0, 600)
                            . ' | User-Agent: ' . mb_substr($ua, 0, 220)
                            . ' | IP: ' . aisu_security_client_ip(),
                    ],
                    'Blocked (403) — scan alert sent to Security Operations'
                );
            }
        } catch (Throwable $e) {
            error_log('[AISU security guard] ' . $e->getMessage());
        }

        http_response_code(403);
        header('Content-Type: application/json; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(['success' => false, 'message' => 'Forbidden: suspicious request blocked and reported.']);
        exit;
    }
}
