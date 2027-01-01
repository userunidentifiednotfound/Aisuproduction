<?php
// =========================================================================
//  routes/jurisdictions_bulk.php — Bulk Excel Import / Export Engine
//  Included from routes/jurisdictions.php when $path starts with /bulk/
//  Strictly Super Admin only; zero formula/macro execution.
// =========================================================================

if (!function_exists('ensure_juri_bulk_table')) {
    function ensure_juri_bulk_table(): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            DB::execute("CREATE TABLE IF NOT EXISTS jurisdiction_import_history (
                _id               VARCHAR(64)  PRIMARY KEY,
                import_type       VARCHAR(32)  NOT NULL,
                filename          VARCHAR(255) NOT NULL DEFAULT '',
                total_rows        INT          NOT NULL DEFAULT 0,
                imported_count    INT          NOT NULL DEFAULT 0,
                existing_count    INT          NOT NULL DEFAULT 0,
                duplicate_count   INT          NOT NULL DEFAULT 0,
                invalid_count     INT          NOT NULL DEFAULT 0,
                status            VARCHAR(32)  NOT NULL DEFAULT 'completed',
                backup_file       VARCHAR(255) DEFAULT '',
                imported_by       VARCHAR(64)  DEFAULT '',
                imported_by_name  VARCHAR(255) DEFAULT '',
                summary_note      TEXT         DEFAULT NULL,
                created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Throwable $e) {
            error_log('ensure_juri_bulk_table error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('juri_clean_cell')) {
    /**
     * Neutralize spreadsheet formula prefixes and trim whitespace.
     */
    function juri_clean_cell($val): string {
        if ($val === null || is_array($val) || is_object($val)) return '';
        $s = trim((string)$val);
        // Strip null bytes & leading formula execution characters
        $s = str_replace("\0", '', $s);
        while ($s !== '' && in_array($s[0], ['=', '+', '@', "\t", "\r"], true)) {
            $s = ltrim(substr($s, 1));
        }
        return mb_substr($s, 0, 250);
    }
}

if (!function_exists('juri_norm_key')) {
    function juri_norm_key(string $s): string {
        return strtolower(preg_replace('/\s+/', ' ', trim($s)));
    }
}

if (!function_exists('juri_template_defs')) {
    function juri_template_defs(): array {
        return [
            'states' => [
                'title' => 'States & State Codes',
                'headers' => ['state_name', 'state_code', 'is_active'],
                'sample' => [
                    ['state_name' => 'Example State', 'state_code' => 'EX', 'is_active' => 1],
                ],
                'notes' => 'state_name (required), state_code (required, 2-6 alphanumeric chars, unique), is_active (1=Active, 0=Inactive, default 1).',
            ],
            'districts' => [
                'title' => 'Districts',
                'headers' => ['state_code', 'state_name', 'district_name', 'is_active'],
                'sample' => [
                    ['state_code' => 'AP', 'state_name' => 'Andhra Pradesh', 'district_name' => 'Visakhapatnam', 'is_active' => 1],
                ],
                'notes' => 'Provide state_code OR state_name matching an existing State, plus district_name (required, unique within state).',
            ],
            'mandals' => [
                'title' => 'Mandals',
                'headers' => ['state_code', 'state_name', 'district_name', 'mandal_name', 'is_active'],
                'sample' => [
                    ['state_code' => 'AP', 'state_name' => 'Andhra Pradesh', 'district_name' => 'Srikakulam', 'mandal_name' => 'Palasa', 'is_active' => 1],
                ],
                'notes' => 'State + district_name must match existing records; mandal_name is required and unique within district.',
            ],
            'villages' => [
                'title' => 'Villages',
                'headers' => ['state_code', 'state_name', 'district_name', 'mandal_name', 'village_name', 'is_active'],
                'sample' => [
                    ['state_code' => 'AP', 'state_name' => 'Andhra Pradesh', 'district_name' => 'Srikakulam', 'mandal_name' => 'Tekkali', 'village_name' => 'Raghunathpur', 'is_active' => 1],
                ],
                'notes' => 'State + district_name + mandal_name must match existing records; village_name is required and unique within mandal.',
            ],
            'institutes' => [
                'title' => 'Institutes / Colleges',
                'headers' => ['institute_code', 'institute_name', 'institute_type', 'state_code', 'state_name', 'district_name', 'mandal_name', 'village_name', 'head_name', 'head_contact', 'email', 'office_contact', 'address', 'is_active'],
                'sample' => [
                    [
                        'institute_code' => 'INST001', 'institute_name' => 'Example Degree College', 'institute_type' => 'College',
                        'state_code' => 'AP', 'state_name' => 'Andhra Pradesh', 'district_name' => 'Srikakulam', 'mandal_name' => 'Tekkali', 'village_name' => '',
                        'head_name' => '', 'head_contact' => '', 'email' => '', 'office_contact' => '', 'address' => '', 'is_active' => 1,
                    ],
                ],
                'notes' => 'institute_code & institute_name required (unique code). State must exist; district/mandal/village mapped if provided and present.',
            ],
            'combined' => [
                'title' => 'Combined Hierarchy (State → Institute)',
                'headers' => ['state_name', 'state_code', 'district_name', 'mandal_name', 'village_name', 'institute_code', 'institute_name', 'institute_type', 'email', 'office_contact', 'address', 'is_active'],
                'sample' => [
                    [
                        'state_name' => 'Andhra Pradesh', 'state_code' => 'AP', 'district_name' => 'Srikakulam',
                        'mandal_name' => 'Tekkali', 'village_name' => 'Sample Village',
                        'institute_code' => 'SAMPLE01', 'institute_name' => 'Sample Junior College', 'institute_type' => 'College',
                        'email' => '', 'office_contact' => '', 'address' => '', 'is_active' => 1,
                    ],
                ],
                'notes' => 'Automatically creates missing States, Districts, Mandals, Villages, and Institutes in strict parent-child order without overwriting existing records.',
            ],
        ];
    }
}

if (!function_exists('juri_map_row')) {
    /**
     * Normalize varied spreadsheet header spellings into canonical snake_case keys.
     */
    function juri_map_row(array $raw): array {
        $norm = [];
        foreach ($raw as $k => $v) {
            $ck = strtolower(preg_replace('/[^a-z0-9]+/', '_', trim((string)$k)));
            $ck = trim($ck, '_');
            $norm[$ck] = juri_clean_cell($v);
        }
        $pick = function (array $keys) use ($norm): string {
            foreach ($keys as $k) {
                if (isset($norm[$k]) && $norm[$k] !== '') return $norm[$k];
            }
            return '';
        };
        return [
            'state_name'     => $pick(['state_name', 'state', 'state_ut', 'state_ut_name']),
            'state_code'     => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $pick(['state_code', 'code', 'state_shortcut']))),
            'district_name'  => $pick(['district_name', 'district']),
            'mandal_name'    => $pick(['mandal_name', 'mandal', 'block', 'tehsil', 'taluka']),
            'village_name'   => $pick(['village_name', 'village', 'town', 'city_village']),
            'institute_code' => strtoupper($pick(['institute_code', 'college_code', 'code_inst', 'school_code'])),
            'institute_name' => $pick(['institute_name', 'college_name', 'school_name', 'institution', 'institute']),
            'institute_type' => $pick(['institute_type', 'college_type', 'type']) ?: 'College',
            'head_name'      => $pick(['head_name', 'principal', 'principal_name']),
            'head_contact'   => $pick(['head_contact', 'principal_contact']),
            'email'          => strtolower($pick(['email', 'mail', 'official_email'])),
            'office_contact' => $pick(['office_contact', 'contact', 'phone', 'mobile']),
            'address'        => $pick(['address', 'location']),
            'is_active'      => isset($norm['is_active']) && $norm['is_active'] !== '' ? ((in_array(strtolower($norm['is_active']), ['0','no','false','inactive'], true)) ? 0 : 1) : 1,
        ];
    }
}

if (!function_exists('juri_backup_snapshot')) {
    function juri_backup_snapshot(string $type): string {
        $dir = dirname(__DIR__, 3) . '/backups/jurisdictions';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        if (!is_dir($dir) || !is_writable($dir)) return '';
        $ts = gmdate('Ymd_His');
        $file = "$dir/juri_pre_import_{$type}_{$ts}.json";
        $payload = [
            'created_at' => gmdate('Y-m-d H:i:s'),
            'type'       => $type,
            'states'     => DB::query("SELECT * FROM geo_states"),
            'districts'  => DB::query("SELECT * FROM geo_districts"),
            'mandals'    => DB::query("SELECT * FROM geo_mandals"),
            'villages'   => DB::query("SELECT * FROM geo_villages"),
            'colleges'   => DB::query("SELECT * FROM colleges"),
        ];
        @file_put_contents($file, json_encode($payload, JSON_UNESCAPED_UNICODE));
        return basename($file);
    }
}

if (!function_exists('juri_validate_rows')) {
    /**
     * Validate uploaded rows server-side against live database state.
     */
    function juri_validate_rows(string $type, array $rawRows): array {
        $statesByName = []; $statesByCode = [];
        foreach (DB::query("SELECT _id, name, code FROM geo_states") as $s) {
            $statesByName[juri_norm_key($s['name'])] = $s;
            $statesByCode[strtoupper(trim($s['code']))] = $s;
        }
        $distsByKey = [];
        foreach (DB::query("SELECT _id, state_id, name FROM geo_districts") as $d) {
            $distsByKey[$d['state_id'] . '|' . juri_norm_key($d['name'])] = $d;
        }
        $mandalsByKey = [];
        foreach (DB::query("SELECT _id, state_id, district_id, name FROM geo_mandals") as $m) {
            $mandalsByKey[$m['district_id'] . '|' . juri_norm_key($m['name'])] = $m;
        }
        $villagesByKey = [];
        foreach (DB::query("SELECT _id, state_id, district_id, mandal_id, name FROM geo_villages") as $v) {
            $villagesByKey[$v['mandal_id'] . '|' . juri_norm_key($v['name'])] = $v;
        }
        $instByCode = [];
        foreach (DB::query("SELECT _id, institute_code, institute_name FROM colleges") as $c) {
            $instByCode[strtoupper(trim($c['institute_code']))] = $c;
        }

        // In-file duplicate trackers
        $seenStateNames = []; $seenStateCodes = [];
        $seenDistKeys = []; $seenMandalKeys = []; $seenVillageKeys = []; $seenInstCodes = [];
        // Virtual parent lookup for 'combined' mode so child rows referencing an earlier valid row pass
        $virtStatesByName = []; $virtStatesByCode = []; $virtDists = []; $virtMandals = []; $virtVillages = [];

        $preview = []; $errors = [];
        $counts = ['total' => count($rawRows), 'valid' => 0, 'invalid' => 0, 'duplicate' => 0, 'existing' => 0, 'ready_for_import' => 0];

        foreach ($rawRows as $idx => $raw) {
            $rowNo = isset($raw['_excel_row']) ? intval($raw['_excel_row']) : ($idx + 2);
            $r = juri_map_row(is_array($raw) ? $raw : []);
            $rowErrors = [];
            $status = 'valid'; // valid | existing | duplicate | invalid

            if ($type === 'states') {
                if ($r['state_name'] === '') $rowErrors[] = 'Missing state_name.';
                if ($r['state_code'] === '') $rowErrors[] = 'Missing state_code.';
                elseif (strlen($r['state_code']) < 2 || strlen($r['state_code']) > 6) $rowErrors[] = "Invalid state_code '{$r['state_code']}' (must be 2–6 alphanumeric chars).";

                if (!$rowErrors) {
                    $nk = juri_norm_key($r['state_name']);
                    $ck = $r['state_code'];
                    $exName = $statesByName[$nk] ?? null;
                    $exCode = $statesByCode[$ck] ?? null;
                    if ($exCode && !$exName) {
                        $status = 'invalid';
                        $rowErrors[] = "State code '$ck' is already assigned to '{$exCode['name']}'.";
                    } elseif (isset($seenStateNames[$nk]) || isset($seenStateCodes[$ck])) {
                        $status = 'duplicate';
                        $rowErrors[] = "Duplicate state name or code within uploaded file.";
                    } elseif ($exName && $exCode && $exName['_id'] === $exCode['_id']) {
                        $status = 'existing';
                    } elseif ($exName && !$exCode) {
                        $status = 'existing';
                        $rowErrors[] = "State '{$r['state_name']}' already exists with code '{$exName['code']}' (use Edit State & Code modal to change code).";
                    }
                    $seenStateNames[$nk] = true;
                    $seenStateCodes[$ck] = true;
                }
            } elseif ($type === 'districts') {
                $parentS = ($r['state_code'] && isset($statesByCode[$r['state_code']])) ? $statesByCode[$r['state_code']]
                    : (($r['state_name'] && isset($statesByName[juri_norm_key($r['state_name'])])) ? $statesByName[juri_norm_key($r['state_name'])] : null);
                if (!$parentS) $rowErrors[] = "Parent State not found (state_code='{$r['state_code']}', state_name='{$r['state_name']}').";
                if ($r['district_name'] === '') $rowErrors[] = 'Missing district_name.';
                if (!$rowErrors) {
                    $dk = $parentS['_id'] . '|' . juri_norm_key($r['district_name']);
                    $r['_state_id'] = $parentS['_id'];
                    $r['state_name'] = $parentS['name'];
                    $r['state_code'] = $parentS['code'];
                    if (isset($seenDistKeys[$dk])) {
                        $status = 'duplicate'; $rowErrors[] = "Duplicate district '{$r['district_name']}' in {$parentS['name']} within file.";
                    } elseif (isset($distsByKey[$dk])) {
                        $status = 'existing';
                    }
                    $seenDistKeys[$dk] = true;
                }
            } elseif ($type === 'mandals') {
                $parentS = ($r['state_code'] && isset($statesByCode[$r['state_code']])) ? $statesByCode[$r['state_code']]
                    : (($r['state_name'] && isset($statesByName[juri_norm_key($r['state_name'])])) ? $statesByName[juri_norm_key($r['state_name'])] : null);
                if (!$parentS) $rowErrors[] = "Parent State not found.";
                $parentD = ($parentS && $r['district_name'] !== '') ? ($distsByKey[$parentS['_id'] . '|' . juri_norm_key($r['district_name'])] ?? null) : null;
                if (!$parentD) $rowErrors[] = "Parent District '{$r['district_name']}' not found in State.";
                if ($r['mandal_name'] === '') $rowErrors[] = 'Missing mandal_name.';
                if (!$rowErrors) {
                    $mk = $parentD['_id'] . '|' . juri_norm_key($r['mandal_name']);
                    $r['_state_id'] = $parentS['_id']; $r['_district_id'] = $parentD['_id'];
                    $r['state_name'] = $parentS['name']; $r['state_code'] = $parentS['code'];
                    if (isset($seenMandalKeys[$mk])) {
                        $status = 'duplicate'; $rowErrors[] = "Duplicate mandal '{$r['mandal_name']}' in {$parentD['name']} within file.";
                    } elseif (isset($mandalsByKey[$mk])) {
                        $status = 'existing';
                    }
                    $seenMandalKeys[$mk] = true;
                }
            } elseif ($type === 'villages') {
                $parentS = ($r['state_code'] && isset($statesByCode[$r['state_code']])) ? $statesByCode[$r['state_code']]
                    : (($r['state_name'] && isset($statesByName[juri_norm_key($r['state_name'])])) ? $statesByName[juri_norm_key($r['state_name'])] : null);
                if (!$parentS) $rowErrors[] = "Parent State not found.";
                $parentD = ($parentS && $r['district_name'] !== '') ? ($distsByKey[$parentS['_id'] . '|' . juri_norm_key($r['district_name'])] ?? null) : null;
                if (!$parentD) $rowErrors[] = "Parent District '{$r['district_name']}' not found.";
                $parentM = ($parentD && $r['mandal_name'] !== '') ? ($mandalsByKey[$parentD['_id'] . '|' . juri_norm_key($r['mandal_name'])] ?? null) : null;
                if (!$parentM) $rowErrors[] = "Parent Mandal '{$r['mandal_name']}' not found in District.";
                if ($r['village_name'] === '') $rowErrors[] = 'Missing village_name.';
                if (!$rowErrors) {
                    $vk = $parentM['_id'] . '|' . juri_norm_key($r['village_name']);
                    $r['_state_id'] = $parentS['_id']; $r['_district_id'] = $parentD['_id']; $r['_mandal_id'] = $parentM['_id'];
                    $r['state_name'] = $parentS['name']; $r['state_code'] = $parentS['code'];
                    if (isset($seenVillageKeys[$vk])) {
                        $status = 'duplicate'; $rowErrors[] = "Duplicate village '{$r['village_name']}' in {$parentM['name']} within file.";
                    } elseif (isset($villagesByKey[$vk])) {
                        $status = 'existing';
                    }
                    $seenVillageKeys[$vk] = true;
                }
            } elseif ($type === 'institutes') {
                if ($r['institute_code'] === '') $rowErrors[] = 'Missing institute_code.';
                if ($r['institute_name'] === '') $rowErrors[] = 'Missing institute_name.';
                $parentS = ($r['state_code'] && isset($statesByCode[$r['state_code']])) ? $statesByCode[$r['state_code']]
                    : (($r['state_name'] && isset($statesByName[juri_norm_key($r['state_name'])])) ? $statesByName[juri_norm_key($r['state_name'])] : null);
                if (!$parentS) $rowErrors[] = "Parent State not found for institute.";
                if ($r['email'] !== '' && !filter_var($r['email'], FILTER_VALIDATE_EMAIL)) $rowErrors[] = "Invalid email '{$r['email']}'.";
                $parentD = null; $parentM = null; $parentV = null;
                if ($parentS && $r['district_name'] !== '') {
                    $parentD = $distsByKey[$parentS['_id'] . '|' . juri_norm_key($r['district_name'])] ?? null;
                    if (!$parentD) $rowErrors[] = "District '{$r['district_name']}' not found in {$parentS['name']}.";
                }
                if ($parentD && $r['mandal_name'] !== '') {
                    $parentM = $mandalsByKey[$parentD['_id'] . '|' . juri_norm_key($r['mandal_name'])] ?? null;
                    if (!$parentM) $rowErrors[] = "Mandal '{$r['mandal_name']}' not found in {$parentD['name']}.";
                }
                if ($parentM && $r['village_name'] !== '') {
                    $parentV = $villagesByKey[$parentM['_id'] . '|' . juri_norm_key($r['village_name'])] ?? null;
                    if (!$parentV) $rowErrors[] = "Village '{$r['village_name']}' not found in {$parentM['name']}.";
                }
                if (!$rowErrors) {
                    $ic = $r['institute_code'];
                    $r['_state_id'] = $parentS['_id']; $r['state_name'] = $parentS['name']; $r['state_code'] = $parentS['code'];
                    $r['_district_id'] = $parentD['_id'] ?? '';
                    $r['_mandal_id'] = $parentM['_id'] ?? '';
                    $r['_village_id'] = $parentV['_id'] ?? '';
                    if (isset($seenInstCodes[$ic])) {
                        $status = 'duplicate'; $rowErrors[] = "Duplicate institute_code '$ic' within file.";
                    } elseif (isset($instByCode[$ic])) {
                        $status = 'existing';
                    }
                    $seenInstCodes[$ic] = true;
                }
            } elseif ($type === 'combined') {
                if ($r['state_name'] === '' && $r['state_code'] === '') $rowErrors[] = 'At least state_name or state_code is required.';
                if ($r['state_code'] !== '' && (strlen($r['state_code']) < 2 || strlen($r['state_code']) > 6)) $rowErrors[] = "Invalid state_code '{$r['state_code']}'.";
                $snk = juri_norm_key($r['state_name']);
                $sck = $r['state_code'];
                $sMatch = ($sck && isset($statesByCode[$sck])) ? $statesByCode[$sck]
                    : (($snk && isset($statesByName[$snk])) ? $statesByName[$snk] : null);
                if (!$sMatch && $snk === '') $rowErrors[] = "New state requires state_name.";
                if (!$sMatch && $sck === '') $rowErrors[] = "New state '{$r['state_name']}' requires state_code.";
                if ($r['email'] !== '' && !filter_var($r['email'], FILTER_VALIDATE_EMAIL)) $rowErrors[] = "Invalid email '{$r['email']}'.";
                if (!$rowErrors) {
                    if ($sMatch) {
                        $sKey = $sMatch['_id'];
                    } else {
                        $sKey = 'NEW_S:' . ($sck ?: $snk);
                        $virtStatesByCode[$sck] = $sKey;
                        $virtStatesByName[$snk] = $sKey;
                    }
                    $anyNew = !$sMatch;
                    $dKey = '';
                    if ($r['district_name'] !== '') {
                        $dk = $sKey . '|' . juri_norm_key($r['district_name']);
                        $dEx = $sMatch ? isset($distsByKey[$dk]) : false;
                        if (!$dEx && !isset($virtDists[$dk])) { $anyNew = true; $virtDists[$dk] = true; }
                        $dKey = $dk;
                    }
                    $mKey = '';
                    if ($r['mandal_name'] !== '') {
                        if ($r['district_name'] === '') $rowErrors[] = 'mandal_name requires district_name.';
                        else {
                            $mk = $dKey . '|' . juri_norm_key($r['mandal_name']);
                            $mEx = ($sMatch && isset($distsByKey[$dKey])) ? isset($mandalsByKey[$distsByKey[$dKey]['_id'] . '|' . juri_norm_key($r['mandal_name'])]) : false;
                            if (!$mEx && !isset($virtMandals[$mk])) { $anyNew = true; $virtMandals[$mk] = true; }
                            $mKey = $mk;
                        }
                    }
                    if ($r['village_name'] !== '') {
                        if ($r['mandal_name'] === '') $rowErrors[] = 'village_name requires mandal_name.';
                        else {
                            $vk = $mKey . '|' . juri_norm_key($r['village_name']);
                            $vEx = false;
                            if ($sMatch && isset($distsByKey[$dKey])) {
                                $mdRow = $mandalsByKey[$distsByKey[$dKey]['_id'] . '|' . juri_norm_key($r['mandal_name'])] ?? null;
                                if ($mdRow) $vEx = isset($villagesByKey[$mdRow['_id'] . '|' . juri_norm_key($r['village_name'])]);
                            }
                            if (!$vEx && !isset($virtVillages[$vk])) { $anyNew = true; $virtVillages[$vk] = true; }
                        }
                    }
                    if ($r['institute_code'] !== '' || $r['institute_name'] !== '') {
                        if ($r['institute_code'] === '' || $r['institute_name'] === '') $rowErrors[] = 'Both institute_code and institute_name are required if adding an institute.';
                        elseif (isset($seenInstCodes[$r['institute_code']])) { $status = 'duplicate'; $rowErrors[] = "Duplicate institute_code '{$r['institute_code']}' in file."; }
                        elseif (!isset($instByCode[$r['institute_code']])) { $anyNew = true; $seenInstCodes[$r['institute_code']] = true; }
                    }
                    if (!$rowErrors && $status === 'valid' && !$anyNew) $status = 'existing';
                }
            }

            if ($rowErrors && $status === 'valid') $status = 'invalid';
            if ($status === 'valid') { $counts['valid']++; $counts['ready_for_import']++; }
            elseif ($status === 'existing') $counts['existing']++;
            elseif ($status === 'duplicate') $counts['duplicate']++;
            else $counts['invalid']++;

            if ($rowErrors) {
                $errors[] = ['row' => $rowNo, 'status' => $status, 'message' => implode(' ', $rowErrors), 'data' => $r];
            }
            $preview[] = [
                'row'     => $rowNo,
                'status'  => $status,
                'message' => implode(' ', $rowErrors) ?: ($status === 'existing' ? 'Already exists (will skip)' : 'Ready to import'),
                'data'    => $r,
            ];
        }

        return ['counts' => $counts, 'errors' => $errors, 'preview' => array_slice($preview, 0, 500), 'validated_rows' => $preview];
    }
}

ensure_juri_bulk_table();
$claims = require_super_admin();
$validTypes = ['states', 'districts', 'mandals', 'villages', 'institutes', 'combined'];

// ── GET /bulk/templates/{type} ────────────────────────────────
if (preg_match('#^/bulk/templates/([^/]+)$#', $path, $tm) && $method === 'GET') {
    $type = strtolower($tm[1]);
    $defs = juri_template_defs();
    if (!isset($defs[$type])) err('Invalid template type.', 400);
    ok($defs[$type]);
}

// ── GET /bulk/history ─────────────────────────────────────────
if ($path === '/bulk/history' && $method === 'GET') {
    ok(DB::query("SELECT * FROM jurisdiction_import_history ORDER BY created_at DESC LIMIT 100"));
}

// ── POST /bulk/validate ───────────────────────────────────────
if ($path === '/bulk/validate' && $method === 'POST') {
    $data = get_request_data();
    $type = strtolower(trim((string)($data['type'] ?? '')));
    if (!in_array($type, $validTypes, true)) err('Invalid import type.', 422);
    $filename = juri_clean_cell($data['filename'] ?? 'upload.xlsx');
    if (preg_match('/\.(xlsm|xlsb|exe|php|js|sh|bat|cmd|vbs)$/i', $filename)) {
        err('Macro-enabled or executable files are not allowed. Upload .xlsx, .xls, or .csv only.', 422);
    }
    $rows = $data['rows'] ?? [];
    if (!is_array($rows) || !$rows) err('No rows found in uploaded file.', 422);
    if (count($rows) > 10000) err('Maximum 10,000 rows allowed per upload. Split large files into smaller batches.', 422);

    $res = juri_validate_rows($type, $rows);
    unset($res['validated_rows']);
    ok($res);
}

// ── POST /bulk/import ─────────────────────────────────────────
if ($path === '/bulk/import' && $method === 'POST') {
    $data = get_request_data();
    $type = strtolower(trim((string)($data['type'] ?? '')));
    if (!in_array($type, $validTypes, true)) err('Invalid import type.', 422);
    $filename = juri_clean_cell($data['filename'] ?? 'upload.xlsx');
    if (preg_match('/\.(xlsm|xlsb|exe|php|js|sh|bat|cmd|vbs)$/i', $filename)) {
        err('Macro-enabled or executable files are not allowed.', 422);
    }
    $rows = $data['rows'] ?? [];
    if (!is_array($rows) || !$rows) err('No rows provided.', 422);
    if (count($rows) > 10000) err('Maximum 10,000 rows allowed per upload.', 422);

    // Always re-validate server-side
    $val = juri_validate_rows($type, $rows);
    $backupFile = juri_backup_snapshot($type);

    $imported = 0; $failed = [];
    $pdo = DB::db();
    $chunks = array_chunk($val['validated_rows'], 250);
    $actorId = $claims['sub'] ?? '';
    $actorName = $claims['name'] ?? '';

    foreach ($chunks as $chunk) {
        $pdo->beginTransaction();
        try {
            foreach ($chunk as $item) {
                if ($item['status'] !== 'valid') continue;
                $r = $item['data'];
                try {
                    if ($type === 'states') {
                        DB::insert('geo_states', [
                            'name' => $r['state_name'], 'code' => $r['state_code'],
                            'is_active' => $r['is_active'], 'created_by' => $actorId,
                        ]);
                        $imported++;
                    } elseif ($type === 'districts') {
                        if (!DB::queryFirst("SELECT _id FROM geo_districts WHERE state_id = ? AND LOWER(name) = LOWER(?)", [$r['_state_id'], $r['district_name']])) {
                            DB::insert('geo_districts', [
                                'state_id' => $r['_state_id'], 'name' => $r['district_name'],
                                'is_active' => $r['is_active'], 'created_by' => $actorId,
                            ]);
                            $imported++;
                        }
                    } elseif ($type === 'mandals') {
                        if (!DB::queryFirst("SELECT _id FROM geo_mandals WHERE district_id = ? AND LOWER(name) = LOWER(?)", [$r['_district_id'], $r['mandal_name']])) {
                            DB::insert('geo_mandals', [
                                'state_id' => $r['_state_id'], 'district_id' => $r['_district_id'],
                                'name' => $r['mandal_name'], 'is_active' => $r['is_active'], 'created_by' => $actorId,
                            ]);
                            $imported++;
                        }
                    } elseif ($type === 'villages') {
                        if (!DB::queryFirst("SELECT _id FROM geo_villages WHERE mandal_id = ? AND LOWER(name) = LOWER(?)", [$r['_mandal_id'], $r['village_name']])) {
                            DB::insert('geo_villages', [
                                'state_id' => $r['_state_id'], 'district_id' => $r['_district_id'], 'mandal_id' => $r['_mandal_id'],
                                'name' => $r['village_name'], 'is_active' => $r['is_active'], 'created_by' => $actorId,
                            ]);
                            $imported++;
                        }
                    } elseif ($type === 'institutes') {
                        if (!DB::findOne('colleges', 'institute_code', $r['institute_code'])) {
                            DB::insert('colleges', [
                                'institute_code' => $r['institute_code'], 'institute_name' => $r['institute_name'],
                                'institute_type' => $r['institute_type'],
                                'state' => $r['state_name'], 'district' => $r['district_name'],
                                'mandal' => $r['mandal_name'], 'village' => $r['village_name'],
                                'state_id' => $r['_state_id'], 'district_id' => $r['_district_id'],
                                'mandal_id' => $r['_mandal_id'], 'village_id' => $r['_village_id'],
                                'head_name' => $r['head_name'], 'head_contact' => $r['head_contact'],
                                'email' => $r['email'], 'office_contact' => $r['office_contact'],
                                'address' => $r['address'], 'is_active' => $r['is_active'], 'created_by' => $actorId,
                            ]);
                            $imported++;
                        }
                    } elseif ($type === 'combined') {
                        $rowInserted = false;
                        // 1. State
                        $stRow = ($r['state_code'] ? DB::queryFirst("SELECT * FROM geo_states WHERE UPPER(code) = UPPER(?)", [$r['state_code']]) : null)
                            ?: DB::queryFirst("SELECT * FROM geo_states WHERE LOWER(name) = LOWER(?)", [$r['state_name']]);
                        if (!$stRow) {
                            $stRow = DB::insert('geo_states', [
                                'name' => $r['state_name'], 'code' => $r['state_code'],
                                'is_active' => $r['is_active'], 'created_by' => $actorId,
                            ]);
                            $rowInserted = true;
                        }
                        // 2. District
                        $dtRow = null;
                        if ($r['district_name'] !== '') {
                            $dtRow = DB::queryFirst("SELECT * FROM geo_districts WHERE state_id = ? AND LOWER(name) = LOWER(?)", [$stRow['_id'], $r['district_name']]);
                            if (!$dtRow) {
                                $dtRow = DB::insert('geo_districts', [
                                    'state_id' => $stRow['_id'], 'name' => $r['district_name'],
                                    'is_active' => $r['is_active'], 'created_by' => $actorId,
                                ]);
                                $rowInserted = true;
                            }
                        }
                        // 3. Mandal
                        $mdRow = null;
                        if ($dtRow && $r['mandal_name'] !== '') {
                            $mdRow = DB::queryFirst("SELECT * FROM geo_mandals WHERE district_id = ? AND LOWER(name) = LOWER(?)", [$dtRow['_id'], $r['mandal_name']]);
                            if (!$mdRow) {
                                $mdRow = DB::insert('geo_mandals', [
                                    'state_id' => $stRow['_id'], 'district_id' => $dtRow['_id'],
                                    'name' => $r['mandal_name'], 'is_active' => $r['is_active'], 'created_by' => $actorId,
                                ]);
                                $rowInserted = true;
                            }
                        }
                        // 4. Village
                        $vlRow = null;
                        if ($mdRow && $r['village_name'] !== '') {
                            $vlRow = DB::queryFirst("SELECT * FROM geo_villages WHERE mandal_id = ? AND LOWER(name) = LOWER(?)", [$mdRow['_id'], $r['village_name']]);
                            if (!$vlRow) {
                                $vlRow = DB::insert('geo_villages', [
                                    'state_id' => $stRow['_id'], 'district_id' => $dtRow['_id'], 'mandal_id' => $mdRow['_id'],
                                    'name' => $r['village_name'], 'is_active' => $r['is_active'], 'created_by' => $actorId,
                                ]);
                                $rowInserted = true;
                            }
                        }
                        // 5. Institute
                        if ($r['institute_code'] !== '' && $r['institute_name'] !== '') {
                            if (!DB::findOne('colleges', 'institute_code', $r['institute_code'])) {
                                DB::insert('colleges', [
                                    'institute_code' => $r['institute_code'], 'institute_name' => $r['institute_name'],
                                    'institute_type' => $r['institute_type'],
                                    'state' => $stRow['name'], 'district' => $dtRow['name'] ?? '',
                                    'mandal' => $mdRow['name'] ?? '', 'village' => $vlRow['name'] ?? '',
                                    'state_id' => $stRow['_id'], 'district_id' => $dtRow['_id'] ?? '',
                                    'mandal_id' => $mdRow['_id'] ?? '', 'village_id' => $vlRow['_id'] ?? '',
                                    'email' => $r['email'], 'office_contact' => $r['office_contact'],
                                    'address' => $r['address'], 'is_active' => $r['is_active'], 'created_by' => $actorId,
                                ]);
                                $rowInserted = true;
                            }
                        }
                        if ($rowInserted) $imported++;
                    }
                } catch (Throwable $re) {
                    $failed[] = ['row' => $item['row'], 'message' => $re->getMessage()];
                }
            }
            $pdo->commit();
        } catch (Throwable $be) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            foreach ($chunk as $item) {
                if ($item['status'] === 'valid') $failed[] = ['row' => $item['row'], 'message' => 'Batch rolled back: ' . $be->getMessage()];
            }
        }
    }

    DB::resetStateCodeCache();
    $counts = $val['counts'];
    $status = count($failed) > 0 ? ($imported > 0 ? 'partial' : 'failed') : 'completed';

    $hist = DB::insert('jurisdiction_import_history', [
        'import_type'      => $type,
        'filename'         => $filename,
        'total_rows'       => $counts['total'],
        'imported_count'   => $imported,
        'existing_count'   => $counts['existing'],
        'duplicate_count'  => $counts['duplicate'],
        'invalid_count'    => $counts['invalid'] + count($failed),
        'status'           => $status,
        'backup_file'      => $backupFile,
        'imported_by'      => $actorId,
        'imported_by_name' => $actorName,
        'summary_note'     => "Imported: $imported | Existing skipped: {$counts['existing']} | Duplicates: {$counts['duplicate']} | Invalid/Failed: " . ($counts['invalid'] + count($failed)),
    ]);

    audit_log('jurisdiction.bulk_import', 'jurisdiction_import_history', $hist['_id'], "Type: $type | File: $filename | Imported: $imported | Backup: $backupFile", $claims);
    ok([
        'history_id'      => $hist['_id'],
        'status'          => $status,
        'imported_count'  => $imported,
        'existing_count'  => $counts['existing'],
        'duplicate_count' => $counts['duplicate'],
        'invalid_count'   => $counts['invalid'],
        'failed'          => $failed,
        'errors'          => $val['errors'],
        'backup_file'     => $backupFile,
    ], "Bulk import completed: $imported imported, {$counts['existing']} existing skipped, " . ($counts['invalid'] + $counts['duplicate'] + count($failed)) . " invalid/duplicate/failed.");
}

// ── GET /bulk/export ──────────────────────────────────────────
if ($path === '/bulk/export' && $method === 'GET') {
    $type = strtolower(trim((string)($_GET['type'] ?? 'combined')));
    if (!in_array($type, $validTypes, true)) err('Invalid export type.', 422);
    $stId = trim((string)($_GET['state_id'] ?? ''));
    $dtId = trim((string)($_GET['district_id'] ?? ''));
    $mdId = trim((string)($_GET['mandal_id'] ?? ''));
    $vlId = trim((string)($_GET['village_id'] ?? ''));

    $rows = [];
    if ($type === 'states') {
        $sql = "SELECT _id AS state_id, name AS state_name, code AS state_code, is_active, created_at FROM geo_states WHERE 1=1";
        $p = [];
        if ($stId !== '') { $sql .= " AND _id = ?"; $p[] = $stId; }
        $rows = DB::query($sql . " ORDER BY name ASC", $p);
    } elseif ($type === 'districts') {
        $sql = "SELECT d._id AS district_id, s._id AS state_id, s.code AS state_code, s.name AS state_name, d.name AS district_name, d.is_active FROM geo_districts d LEFT JOIN geo_states s ON s._id = d.state_id WHERE 1=1";
        $p = [];
        if ($stId !== '') { $sql .= " AND d.state_id = ?"; $p[] = $stId; }
        if ($dtId !== '') { $sql .= " AND d._id = ?"; $p[] = $dtId; }
        $rows = DB::query($sql . " ORDER BY s.name ASC, d.name ASC", $p);
    } elseif ($type === 'mandals') {
        $sql = "SELECT m._id AS mandal_id, s._id AS state_id, s.code AS state_code, s.name AS state_name, d._id AS district_id, d.name AS district_name, m.name AS mandal_name, m.is_active FROM geo_mandals m LEFT JOIN geo_districts d ON d._id = m.district_id LEFT JOIN geo_states s ON s._id = m.state_id WHERE 1=1";
        $p = [];
        if ($stId !== '') { $sql .= " AND m.state_id = ?"; $p[] = $stId; }
        if ($dtId !== '') { $sql .= " AND m.district_id = ?"; $p[] = $dtId; }
        if ($mdId !== '') { $sql .= " AND m._id = ?"; $p[] = $mdId; }
        $rows = DB::query($sql . " ORDER BY s.name ASC, d.name ASC, m.name ASC", $p);
    } elseif ($type === 'villages') {
        $sql = "SELECT v._id AS village_id, s._id AS state_id, s.code AS state_code, s.name AS state_name, d._id AS district_id, d.name AS district_name, m._id AS mandal_id, m.name AS mandal_name, v.name AS village_name, v.is_active FROM geo_villages v LEFT JOIN geo_mandals m ON m._id = v.mandal_id LEFT JOIN geo_districts d ON d._id = v.district_id LEFT JOIN geo_states s ON s._id = v.state_id WHERE 1=1";
        $p = [];
        if ($stId !== '') { $sql .= " AND v.state_id = ?"; $p[] = $stId; }
        if ($dtId !== '') { $sql .= " AND v.district_id = ?"; $p[] = $dtId; }
        if ($mdId !== '') { $sql .= " AND v.mandal_id = ?"; $p[] = $mdId; }
        if ($vlId !== '') { $sql .= " AND v._id = ?"; $p[] = $vlId; }
        $rows = DB::query($sql . " ORDER BY s.name ASC, d.name ASC, m.name ASC, v.name ASC", $p);
    } elseif ($type === 'institutes') {
        $sql = "SELECT _id AS institute_id, institute_code, institute_name, institute_type, state_id, state AS state_name, district_id, district AS district_name, mandal_id, mandal AS mandal_name, village_id, village AS village_name, head_name, head_contact, email, office_contact, address, COALESCE(is_active,1) AS is_active FROM colleges WHERE 1=1";
        $p = [];
        if ($stId !== '') { $sql .= " AND state_id = ?"; $p[] = $stId; }
        if ($dtId !== '') { $sql .= " AND district_id = ?"; $p[] = $dtId; }
        if ($mdId !== '') { $sql .= " AND mandal_id = ?"; $p[] = $mdId; }
        if ($vlId !== '') { $sql .= " AND village_id = ?"; $p[] = $vlId; }
        $rows = DB::query($sql . " ORDER BY state ASC, district ASC, institute_name ASC", $p);
    } else {
        // Combined complete hierarchy export assembled in PHP (avoids collation mismatches & scales cleanly)
        $states = DB::query("SELECT _id, name, code FROM geo_states" . ($stId !== '' ? " WHERE _id = ?" : "") . " ORDER BY name ASC", $stId !== '' ? [$stId] : []);
        $dists = DB::query("SELECT _id, state_id, name FROM geo_districts" . ($dtId !== '' ? " WHERE _id = ?" : "") . " ORDER BY name ASC", $dtId !== '' ? [$dtId] : []);
        $mandals = DB::query("SELECT _id, state_id, district_id, name FROM geo_mandals" . ($mdId !== '' ? " WHERE _id = ?" : "") . " ORDER BY name ASC", $mdId !== '' ? [$mdId] : []);
        $villages = DB::query("SELECT _id, state_id, district_id, mandal_id, name FROM geo_villages" . ($vlId !== '' ? " WHERE _id = ?" : "") . " ORDER BY name ASC", $vlId !== '' ? [$vlId] : []);
        $colleges = DB::query("SELECT _id, institute_code, institute_name, institute_type, state_id, district_id, mandal_id, village_id FROM colleges ORDER BY institute_name ASC");

        $dByS = []; foreach ($dists as $d) $dByS[$d['state_id']][] = $d;
        $mByD = []; foreach ($mandals as $m) $mByD[$m['district_id']][] = $m;
        $vByM = []; foreach ($villages as $v) $vByM[$v['mandal_id']][] = $v;
        $cByV = []; $cByM = []; $cByD = []; $cByS = [];
        foreach ($colleges as $c) {
            if (!empty($c['village_id'])) $cByV[$c['village_id']][] = $c;
            elseif (!empty($c['mandal_id'])) $cByM[$c['mandal_id']][] = $c;
            elseif (!empty($c['district_id'])) $cByD[$c['district_id']][] = $c;
            elseif (!empty($c['state_id'])) $cByS[$c['state_id']][] = $c;
        }

        $mkRow = fn($s, $d = null, $m = null, $v = null, $c = null) => [
            'state_id'       => $s['_id'], 'state_name' => $s['name'], 'state_code' => $s['code'],
            'district_id'    => $d['_id'] ?? '', 'district_name' => $d['name'] ?? '',
            'mandal_id'      => $m['_id'] ?? '', 'mandal_name' => $m['name'] ?? '',
            'village_id'     => $v['_id'] ?? '', 'village_name' => $v['name'] ?? '',
            'institute_id'   => $c['_id'] ?? '', 'institute_code' => $c['institute_code'] ?? '',
            'institute_name' => $c['institute_name'] ?? '', 'institute_type' => $c['institute_type'] ?? '',
        ];

        $rows = [];
        foreach ($states as $s) {
            $sDists = $dByS[$s['_id']] ?? [];
            $sCols  = $cByS[$s['_id']] ?? [];
            if (!$sDists && !$sCols && $dtId === '' && $mdId === '' && $vlId === '') { $rows[] = $mkRow($s); continue; }
            foreach ($sCols as $c) { if ($dtId === '' && $mdId === '' && $vlId === '') $rows[] = $mkRow($s, null, null, null, $c); }
            foreach ($sDists as $d) {
                $dMandals = $mByD[$d['_id']] ?? [];
                $dCols    = $cByD[$d['_id']] ?? [];
                if (!$dMandals && !$dCols && $mdId === '' && $vlId === '') { $rows[] = $mkRow($s, $d); continue; }
                foreach ($dCols as $c) { if ($mdId === '' && $vlId === '') $rows[] = $mkRow($s, $d, null, null, $c); }
                foreach ($dMandals as $m) {
                    $mVills = $vByM[$m['_id']] ?? [];
                    $mCols  = $cByM[$m['_id']] ?? [];
                    if (!$mVills && !$mCols && $vlId === '') { $rows[] = $mkRow($s, $d, $m); continue; }
                    foreach ($mCols as $c) { if ($vlId === '') $rows[] = $mkRow($s, $d, $m, null, $c); }
                    foreach ($mVills as $v) {
                        $vCols = $cByV[$v['_id']] ?? [];
                        if (!$vCols) { $rows[] = $mkRow($s, $d, $m, $v); continue; }
                        foreach ($vCols as $c) $rows[] = $mkRow($s, $d, $m, $v, $c);
                    }
                }
            }
        }
    }

    audit_log('jurisdiction.bulk_export', 'geo_states', $type, "Exported " . count($rows) . " rows", $claims);
    ok(['type' => $type, 'count' => count($rows), 'rows' => $rows]);
}

err('Bulk endpoint not found', 404);
