<?php
// =============================================================
//  db.php — PDO data store (MySQL)
//  Configure the MySQL connection through backend-php/.env.
//  All route files work without modification.
// =============================================================

require_once __DIR__ . '/config.php';

class DB {

    private static ?PDO $pdo = null;
    private static ?string $driver = null;

    // ── Collection → Table name mapping ────────────────────────
    private const TABLE_MAP = [
        'newsletter' => 'newsletter_subscriptions',
    ];

    // ── Known boolean columns (to restore proper types on read) ─
    private const BOOL_COLUMNS = [
        'verified', 'quiz_started', 'quiz_submitted', 'disqualified',
        'is_anonymous', 'is_confidential', 'quiz_disqualified',
    ];

    // ── Store initialized tables so we only CREATE TABLE once ──
    private static array $initDone = [];

    // ── Database driver ──────────────────────────────────────────
    private static function driver(): string {
        return 'mysql';
    }

    // ── PDO Connection (lazy, with auto-schema init) ──────────
    public static function db(): PDO {
        if (self::$pdo === null) {
            $opts = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];
            $dsn = sprintf(
                'mysql:host=%s;dbname=%s;charset=%s',
                DB_HOST, DB_NAME, DB_CHARSET
            );
            self::$pdo = new PDO($dsn, DB_USER, DB_PASS, $opts);
            self::$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        }
        return self::$pdo;
    }

    // ── Table name resolution ─────────────────────────────────
    private static function tableName(string $collection): string {
        return self::TABLE_MAP[$collection] ?? $collection;
    }

    // ── Check if table exists ─────────────────────────────────
    private static function tableExists(PDO $db, string $table): bool {
        $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?");
        $stmt->execute([DB_NAME, $table]);
        return (bool) $stmt->fetchColumn();
    }

    // ── Auto-create table if it doesn't exist ─────────────────
    private static function ensureTable(string $table): void {
        if (isset(self::$initDone[$table])) return;
        self::$initDone[$table] = true;

        $db = self::db();
        if (self::tableExists($db, $table)) return;

        $schemaFile = __DIR__ . '/schema_mysql.sql';
        static::tryCreateFromSchema($db, $table, $schemaFile);
    }

    /**
     * Look up the CREATE TABLE statement for this table from schema_mysql.sql
     * and execute it, plus any CREATE INDEX statements.
     */
    private static function tryCreateFromSchema(PDO $db, string $table, string $schemaFile): void {
        if (!file_exists($schemaFile)) {
            $db->exec("CREATE TABLE IF NOT EXISTS `$table` (
                _id VARCHAR(64) PRIMARY KEY,
                created_at VARCHAR(32) DEFAULT NULL,
                updated_at VARCHAR(32) DEFAULT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            return;
        }

        $sql = file_get_contents($schemaFile);

        // Look for CREATE TABLE IF NOT EXISTS for this specific table
        $escaped  = preg_quote($table, '/');
        $pattern  = '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?' . $escaped . '`?\s*\(([^;]+)\)/si';
        if (preg_match($pattern, $sql, $m)) {
            $db->exec("CREATE TABLE IF NOT EXISTS `$table` (" . $m[1] . ")");

            // Also execute any CREATE INDEX statements for this table
            $indexPattern = '/CREATE\s+(?:UNIQUE\s+)?INDEX\s+(?:IF\s+NOT\s+EXISTS\s+)?(\S+)\s+ON\s+`?' . $escaped . '`?\s*\(([^)]+)\)/si';
            if (preg_match_all($indexPattern, $sql, $indexMatches)) {
                foreach ($indexMatches[0] as $idxSql) {
                    try { $db->exec($idxSql); } catch (Exception $e) {}
                }
            }
            return;
        }

        // Fallback if not found in schema
        $db->exec("CREATE TABLE IF NOT EXISTS `$table` (
            _id VARCHAR(64) PRIMARY KEY,
            created_at VARCHAR(32) DEFAULT NULL,
            updated_at VARCHAR(32) DEFAULT NULL
        ) DEFAULT CHARSET=utf8mb4");
    }

    // ── Encode values for SQL insert/update ───────────────────
    private static function encode(array $doc): array {
        $encoded = [];
        foreach ($doc as $k => $v) {
            if (is_array($v) || is_object($v)) {
                $encoded[$k] = json_encode($v, JSON_UNESCAPED_UNICODE);
            } elseif (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z$/', $v)) {
                $encoded[$k] = str_replace('T', ' ', substr($v, 0, 19));
            } else {
                $encoded[$k] = $v;
            }
        }
        return $encoded;
    }

    // ── Decode values from SQL select ─────────────────────────
    private static function decode(array $row): array {
        foreach ($row as $k => $v) {
            if (is_string($v) && strlen($v) >= 2) {
                $first = $v[0];
                if (($first === '{' || $first === '[') && in_array($v[strlen($v)-1], ['}', ']'])) {
                    $decoded = json_decode($v, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $row[$k] = $decoded;
                        continue;
                    }
                }
            }
            if (in_array($k, self::BOOL_COLUMNS, true)) {
                $row[$k] = !empty($v);
            }
        }
        return $row;
    }

    // ── Build column list for INSERT ──────────────────────────
    private static function columns(array $doc): array {
        $cols = $vals = $params = [];
        foreach ($doc as $k => $v) {
            $cols[] = "`$k`";
            $vals[] = "?";
            $params[] = $v;
        }
        return [
            'cols'    => implode(', ', $cols),
            'vals'    => implode(', ', $vals),
            'params'  => $params,
        ];
    }

    // ── Get existing columns for a table ───────────────────────
    private static function getColumns(PDO $db, string $table): array {
        if (self::driver() === 'mysql') {
            $stmt = $db->prepare("SHOW COLUMNS FROM `$table`");
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $stmt = $db->prepare("SELECT name FROM pragma_table_info(?)");
            $stmt->execute([$table]);
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        }
    }

    // ── Ensure all columns in the doc exist in the table ──────
    private static function ensureColumns(PDO $db, string $table, array $doc): void {
        $existing = self::getColumns($db, $table);
        foreach ($doc as $k => $v) {
            if (in_array($k, $existing, true)) continue;
            $type = match(true) {
                is_int($v)   => 'INT',
                is_float($v) => 'DOUBLE',
                default      => 'TEXT',
            };
            $db->exec("ALTER TABLE `$table` ADD COLUMN `$k` $type DEFAULT NULL");
        }
    }

    public static function ensureSchemaColumns(string $collection, array $colSample): void {
        $table = self::tableName($collection);
        self::ensureTable($table);
        self::ensureColumns(self::db(), $table, $colSample);
    }

    // ── Insert a single row (used by insert & saveCollection) ──
    private static function insertRow(PDO $db, string $table, array $doc): void {
        self::ensureTable($table);
        $doc = self::encode($doc);
        self::ensureColumns($db, $table, $doc);
        $sql = self::columns($doc);
        $stmt = $db->prepare("INSERT INTO `$table` ({$sql['cols']}) VALUES ({$sql['vals']})");
        $stmt->execute($sql['params']);
    }

    // ── CRUD ──────────────────────────────────────────────────

    public static function insert(string $collection, array $doc): array {
        if (!isset($doc['_id']))        $doc['_id'] = self::makeId();
        if (!isset($doc['created_at'])) $doc['created_at'] = gmdate('Y-m-d\TH:i:s\Z');
        if (!isset($doc['status']))     $doc['status'] = 'pending';

        $table = self::tableName($collection);
        self::insertRow(self::db(), $table, $doc);
        return $doc;
    }

    public static function findAll(string $collection): array {
        $table = self::tableName($collection);
        self::ensureTable($table);
        $stmt = self::db()->query("SELECT * FROM `$table`");
        return array_map([self::class, 'decode'], $stmt->fetchAll());
    }

    public static function findById(string $collection, string $id): ?array {
        return self::findOne($collection, '_id', $id);
    }

    public static function findOne(string $collection, string $field, $value): ?array {
        $table = self::tableName($collection);
        self::ensureTable($table);
        $stmt = self::db()->prepare("SELECT * FROM `$table` WHERE `$field` = ? LIMIT 1");
        $stmt->execute([$value]);
        $row = $stmt->fetch();
        return $row ? self::decode($row) : null;
    }

    public static function findMany(string $collection, ?string $field = null, $value = null, ?array $filters = null): array {
        $table = self::tableName($collection);
        self::ensureTable($table);
        $db = self::db();

        if ($filters) {
            $conditions = $params = [];
            foreach ($filters as $k => $v) { $conditions[] = "`$k` = ?"; $params[] = $v; }
            $stmt = $db->prepare("SELECT * FROM `$table` WHERE " . implode(' AND ', $conditions));
            $stmt->execute($params);
        } elseif ($field) {
            $stmt = $db->prepare("SELECT * FROM `$table` WHERE `$field` = ?");
            $stmt->execute([$value]);
        } else {
            $stmt = $db->query("SELECT * FROM `$table`");
        }
        return array_map([self::class, 'decode'], $stmt->fetchAll());
    }

    public static function updateOne(string $collection, string $_id, array $updates): ?array {
        $table = self::tableName($collection);
        self::ensureTable($table);
        $db = self::db();
        $updates = self::encode($updates);
        self::ensureColumns($db, $table, $updates);

        $sets = $params = [];
        foreach ($updates as $k => $v) { $sets[] = "`$k` = ?"; $params[] = $v; }
        $hasUpdatedAt = (bool) $db->query("SHOW COLUMNS FROM `$table` LIKE 'updated_at'")->fetch();
        if ($hasUpdatedAt) {
            $sets[] = '`updated_at` = ?';
            $params[] = gmdate('Y-m-d H:i:s');
        }
        $params[] = $_id;

        $stmt = $db->prepare("UPDATE `$table` SET " . implode(', ', $sets) . " WHERE `_id` = ?");
        $stmt->execute($params);

        $stmt2 = $db->prepare("SELECT * FROM `$table` WHERE `_id` = ?");
        $stmt2->execute([$_id]);
        $row = $stmt2->fetch();
        return $row ? self::decode($row) : null;
    }

    public static function deleteOne(string $collection, string $_id): bool {
        $table = self::tableName($collection);
        self::ensureTable($table);
        $stmt = self::db()->prepare("DELETE FROM `$table` WHERE `_id` = ?");
        $stmt->execute([$_id]);
        return $stmt->rowCount() > 0;
    }

    // ── Bulk delete by filter ────────────────────────────────
    public static function deleteWhere(string $collection, array $filters): int {
        $table = self::tableName($collection);
        self::ensureTable($table);
        $db = self::db();
        $conditions = $params = [];
        foreach ($filters as $k => $v) { $conditions[] = "`$k` = ?"; $params[] = $v; }
        $stmt = $db->prepare("DELETE FROM `$table` WHERE " . implode(' AND ', $conditions));
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    // ── Delete all rows from a table ──────────────────────────
    public static function deleteAll(string $collection): int {
        $table = self::tableName($collection);
        self::ensureTable($table);
        $stmt = self::db()->prepare("DELETE FROM `$table`");
        $stmt->execute();
        return $stmt->rowCount();
    }

    public static function count(string $collection, ?array $filters = null): int {
        $table = self::tableName($collection);
        self::ensureTable($table);
        $db = self::db();

        if ($filters) {
            $conditions = $params = [];
            foreach ($filters as $k => $v) { $conditions[] = "`$k` = ?"; $params[] = $v; }
            $stmt = $db->prepare("SELECT COUNT(*) as cnt FROM `$table` WHERE " . implode(' AND ', $conditions));
            $stmt->execute($params);
        } else {
            $stmt = $db->query("SELECT COUNT(*) as cnt FROM `$table`");
        }
        return (int) $stmt->fetch()['cnt'];
    }

    public static function loadCollection(string $collection): array {
        return self::findAll($collection);
    }

    public static function saveCollection(string $collection, array $data): void {
        $table = self::tableName($collection);
        self::ensureTable($table);
        $db = self::db();
        $db->beginTransaction();
        try {
            $db->exec("DELETE FROM `$table`");
            foreach ($data as $doc) {
                if (!isset($doc['_id'])) $doc['_id'] = self::makeId();
                if (!isset($doc['created_at'])) $doc['created_at'] = gmdate('Y-m-d\TH:i:s\Z');
                self::insertRow($db, $table, $doc);
            }
            $db->commit();
        } catch (Exception $e) {
            $db->rollBack();
            throw $e;
        }
    }

    // ── Ensure tables referenced in raw SQL exist ─────────────
    private static function ensureTablesInSql(string $sql): void {
        if (preg_match_all('/\b(?:FROM|INTO|UPDATE|JOIN)\s+`?([a-z_][a-z0-9_]*)`?/i', $sql, $matches)) {
            foreach ($matches[1] as $tbl) {
                $low = strtolower($tbl);
                if (!in_array($low, ['sqlite_master', 'information_schema', 'tables', 'sequences'])) {
                    self::ensureTable($tbl);
                }
            }
        }
    }

    // ── Raw query helpers (for complex SELECTs) ───────────────
    public static function query(string $sql, array $params = []): array {
        self::ensureTablesInSql($sql);
        $db   = self::db();
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return array_map([self::class, 'decode'], $stmt->fetchAll());
    }

    public static function queryFirst(string $sql, array $params = []): ?array {
        $rows = self::query($sql, $params);
        return $rows[0] ?? null;
    }

    public static function execute(string $sql, array $params = []): int {
        self::ensureTablesInSql($sql);
        $db   = self::db();
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    // ── Concurrency-safe sequence (alias for nextSeq) ─────────
    public static function nextSequence(string $name): int {
        return self::nextSeq($name);
    }

    public static function makeId(): string {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );
    }

    // ── State Code Map (DB-configurable with safe fallback) ───
    private static ?array $stateCodeCache = null;

    public static function resetStateCodeCache(): void {
        self::$stateCodeCache = null;
    }

    public static function defaultStateCodes(): array {
        return [
            'andhra pradesh' => 'AP', 'arunachal pradesh' => 'AR', 'assam' => 'AS',
            'bihar' => 'BR', 'chhattisgarh' => 'CG', 'goa' => 'GA', 'gujarat' => 'GJ',
            'haryana' => 'HR', 'himachal pradesh' => 'HP', 'jammu and kashmir' => 'JK',
            'jammu & kashmir' => 'JK', 'jharkhand' => 'JH', 'karnataka' => 'KA',
            'kerala' => 'KL', 'madhya pradesh' => 'MP', 'maharashtra' => 'MH',
            'manipur' => 'MN', 'meghalaya' => 'ML', 'mizoram' => 'MZ',
            'nagaland' => 'NL', 'odisha' => 'OR', 'orissa' => 'OR', 'punjab' => 'PB',
            'rajasthan' => 'RJ', 'sikkim' => 'SK', 'tamil nadu' => 'TN',
            'telangana' => 'TS', 'tripura' => 'TR', 'uttarakhand' => 'UK',
            'uttar pradesh' => 'UP', 'west bengal' => 'WB',
            'andaman and nicobar islands' => 'AN', 'andaman & nicobar islands' => 'AN',
            'chandigarh' => 'CH', 'dadra and nagar haveli' => 'DH',
            'dadra and nagar haveli and daman and diu' => 'DH',
            'daman and diu' => 'DD', 'delhi' => 'DL', 'nct of delhi' => 'DL',
            'ladakh' => 'LA', 'lakshadweep' => 'LD',
            'pondicherry' => 'PY', 'puducherry' => 'PY',
        ];
    }

    public static function stateCode(string $stateName): string {
        $key = strtolower(trim($stateName));
        if ($key === '') return 'XX';
        if (self::$stateCodeCache === null) {
            self::$stateCodeCache = self::defaultStateCodes();
            try {
                $db = self::db();
                if (self::tableExists($db, 'geo_states')) {
                    $stmt = $db->query("SELECT name, code FROM geo_states WHERE is_active = 1");
                    foreach ($stmt->fetchAll() as $row) {
                        $rn = strtolower(trim((string)($row['name'] ?? '')));
                        $rc = strtoupper(trim((string)($row['code'] ?? '')));
                        if ($rn !== '' && $rc !== '') {
                            self::$stateCodeCache[$rn] = $rc;
                        }
                    }
                }
            } catch (Throwable $e) {
                // Keep built-in fallback if DB is unreachable or not migrated yet
            }
        }
        return self::$stateCodeCache[$key] ?? (strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $stateName), 0, 2)) ?: 'XX');
    }

    // ── ID Generators ─────────────────────────────────────────

    private static function nextSeq(string $name): int {
        $db = self::db();
        $db->exec("CREATE TABLE IF NOT EXISTS sequences (
            name VARCHAR(64) PRIMARY KEY,
            next_val INT NOT NULL DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $s1 = $db->prepare("INSERT IGNORE INTO sequences (name, next_val) VALUES (?, 1)");
        $s1->execute([$name]);
        $s2 = $db->prepare("UPDATE sequences SET next_val = next_val + 1 WHERE name = ?");
        $s2->execute([$name]);
        $s3 = $db->prepare("SELECT next_val - 1 as val FROM sequences WHERE name = ?");
        $s3->execute([$name]);
        return (int) $s3->fetch()['val'];
    }

    public static function genMemberId(string $stateName): string {
        return sprintf('AISU%s%s%04d', self::stateCode($stateName), gmdate('y'), self::nextSeq('primary_members'));
    }

    public static function genStudentId(string $stateName): string {
        return sprintf('AISUSM%s%s%06d', self::stateCode($stateName), gmdate('Y'), self::nextSeq('student_members'));
    }

    public static function genAffiliationId(): string {
        return sprintf('FIYAOA%s%04d', gmdate('Y'), self::nextSeq('affiliations'));
    }

    public static function genComplaintId(): string {
        return sprintf('AISUCMP%s%05d', gmdate('y'), self::nextSeq('complaints'));
    }

    public static function genCertId(string $progCode = 'COMP'): string {
        // General format: AISU{ProgramCode}{Year}{Serial}
        return sprintf('AISU%s%s%06d', strtoupper($progCode), gmdate('Y'), self::nextSeq('certificates'));
    }

    /**
     * Number format for event competitions: AISU{EventCode}{CompetitionCode}{Year}{Serial}.
     * Each event + competition code pair keeps its own serial sequence.
     */
    public static function genEventCertNumber(string $eventCode, string $compCode, int $startSerial = 0): string {
        $ev = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $eventCode)) ?: 'EV';
        $cc = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $compCode)) ?: 'CERT';
        $year = gmdate('Y');
        $seqName = 'cert_' . $ev . '_' . $cc . '_' . $year;
        if ($startSerial > 0) self::setSeqStart($seqName, $startSerial);
        return sprintf('AISU%s%s%s%06d', $ev, $cc, $year, self::nextSeq($seqName));
    }

    /** Start the next generated number at $start (never moves a higher counter backwards). */
    public static function setSeqStart(string $name, int $start): void {
        if ($start < 1) return;
        $db = self::db();
        $db->exec("CREATE TABLE IF NOT EXISTS sequences (
            name VARCHAR(64) PRIMARY KEY,
            next_val INT NOT NULL DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $s1 = $db->prepare("INSERT IGNORE INTO sequences (name, next_val) VALUES (?, ?)");
        $s1->execute([$name, $start]);
        $s2 = $db->prepare("UPDATE sequences SET next_val = ? WHERE name = ? AND next_val < ?");
        $s2->execute([$start, $name, $start]);
    }

    public static function genInnovationId(): string {
        return sprintf('AISUIC%s%04d', gmdate('Y'), self::nextSeq('innovations'));
    }

    public static function genCompetitionId(): string {
        return sprintf('AISUCOMP%s%04d', gmdate('Y'), self::nextSeq('competitions'));
    }

    // ── Expiry Helpers ─────────────────────────────────────────

    public static function daysUntilExpiry(string $approvedAtIso, int $validityYears): ?int {
        try {
            $approved = new DateTime(str_replace('Z', '', $approvedAtIso));
            $expiry = (clone $approved)->modify("+{$validityYears} years");
            return (int) (new DateTime())->diff($expiry)->format('%r%a');
        } catch (Exception $e) { return null; }
    }

    public static function isExpired(string $approvedAtIso, int $validityYears): bool {
        $d = self::daysUntilExpiry($approvedAtIso, $validityYears);
        return $d !== null && $d <= 0;
    }

    public static function getExpiryDate(string $approvedAtIso, int $validityYears): string {
        try {
            $approved = new DateTime(str_replace('Z', '', $approvedAtIso));
            return (clone $approved)->modify("+{$validityYears} years")->format('d-m-Y');
        } catch (Exception $e) { return 'N/A'; }
    }
}
