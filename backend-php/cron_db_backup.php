<?php
// =============================================================
//  cron_db_backup.php — Daily MySQL Backup (11:50 PM – 12:30 AM Night Window)
//  cPanel Cron (11:55 PM): 55 23 * * * /usr/local/bin/php /home/user/public_html/backend-php/cron_db_backup.php
//  cPanel Cron (12:00 AM): 0 0 * * * /usr/local/bin/php /home/user/public_html/backend-php/cron_db_backup.php
//  cPanel Cron (12:15 AM): 15 0 * * * /usr/local/bin/php /home/user/public_html/backend-php/cron_db_backup.php
// =============================================================
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

function run_daily_db_backup(): array {
    $backupDir = dirname(__DIR__, 2) . '/private_backups';
    if (!is_dir($backupDir)) @mkdir($backupDir, 0750, true);
    $ht = $backupDir . '/.htaccess';
    if (!is_file($ht)) @file_put_contents($ht, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");

    $pdo = DB::conn();
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $out = "-- AISU DB Backup " . gmdate('Y-m-d\TH:i:s\Z') . "\nSET FOREIGN_KEY_CHECKS=0;\n\n";
    foreach ($tables as $t) {
        $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_ASSOC);
        $out .= "DROP TABLE IF EXISTS `$t`;\n" . ($create['Create Table'] ?? '') . ";\n\n";
        $stmt = $pdo->query("SELECT * FROM `$t`");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $cols = array_map(fn($c) => "`$c`", array_keys($row));
            $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), array_values($row));
            $out .= "INSERT INTO `$t` (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ");\n";
        }
        $out .= "\n";
    }
    $out .= "SET FOREIGN_KEY_CHECKS=1;\n";

    $fname = 'aisu_db_' . date('Y-m-d_His') . '.sql';
    $fpath = $backupDir . '/' . $fname;
    if (function_exists('gzopen')) {
        $fname .= '.gz';
        $fpath .= '.gz';
        $gz = gzopen($fpath, 'wb9');
        gzwrite($gz, $out);
        gzclose($gz);
    } else {
        file_put_contents($fpath, $out);
    }

    // Retain last 14 daily backups
    $files = glob($backupDir . '/aisu_db_*.sql*') ?: [];
    rsort($files);
    foreach (array_slice($files, 14) as $old) @unlink($old);

    return ['file' => $fname, 'size_bytes' => @filesize($fpath) ?: 0, 'tables' => count($tables)];
}

if (php_sapi_name() === 'cli' && basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    echo json_encode(['success' => true, 'data' => run_daily_db_backup()], JSON_PRETTY_PRINT) . PHP_EOL;
}
