<?php
// =========================================================================
//  aisu_ai_engine.php — AISU4India Own Self-Hosted AI Engine (v1.0)
//  100% Free | Zero External APIs | Zero API Keys | cPanel Compatible
//  Implements server-side logic for Modules 1–12:
//    1. Trainable TF-IDF / Intent Helpdesk Chatbot (zero PII)
//    2. Smart 36-Q&A Designation Advisor
//    3. Complaint Triage, Priority & Duplicate Finder (cosine similarity)
//    4. Payment Screenshot Duplicate & Tamper Guard (SHA-256 + 64-bit dHash)
//    5. Essay / Slogan / ICell Collusion Checker (n-gram Jaccard + cosine)
//    6. Anti-Cheating & Proctoring Risk Score
//    7. Referral Fraud & Bot Risk Alerts
//    8. Receipt OCR Parser (UTR / Amount / Date from browser Tesseract.js)
//    9. Voice-to-Text & Read-Aloud config toggle (browser Web Speech API)
//   10. Smart Dashboard Insights & Executive Report Builder
//   11. Personalized Student Recommendations
//   12. Smart Excel Jurisdiction Fuzzy Fixer (levenshtein + similar_text)
//  NOTE: Advisory only — NEVER auto-approves, auto-assigns, or pays out.
// =========================================================================

if (!function_exists('ensure_ai_tables')) {
    function ensure_ai_tables(): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            DB::execute("CREATE TABLE IF NOT EXISTS ai_config (
                config_key   VARCHAR(64) PRIMARY KEY,
                config_value TEXT        NOT NULL,
                updated_at   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            DB::execute("CREATE TABLE IF NOT EXISTS ai_knowledge_base (
                _id        VARCHAR(64)  PRIMARY KEY,
                category   VARCHAR(64)  NOT NULL DEFAULT 'general',
                question   VARCHAR(500) NOT NULL,
                keywords   TEXT         DEFAULT NULL,
                answer     TEXT         NOT NULL,
                lang       VARCHAR(16)  NOT NULL DEFAULT 'en',
                is_active  TINYINT(1)   NOT NULL DEFAULT 1,
                hit_count  INT          NOT NULL DEFAULT 0,
                created_by VARCHAR(64)  DEFAULT '',
                created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME     DEFAULT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            DB::execute("CREATE TABLE IF NOT EXISTS ai_usage_log (
                _id        VARCHAR(64)  PRIMARY KEY,
                module     VARCHAR(64)  NOT NULL,
                actor_id   VARCHAR(64)  DEFAULT '',
                actor_role VARCHAR(32)  DEFAULT 'public',
                input_sum  VARCHAR(255) DEFAULT '',
                output_sum VARCHAR(255) DEFAULT '',
                created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_ai_log_mod (module)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            DB::execute("CREATE TABLE IF NOT EXISTS ai_image_hashes (
                _id        VARCHAR(64)  PRIMARY KEY,
                category   VARCHAR(64)  NOT NULL DEFAULT 'payment',
                ref_id     VARCHAR(128) NOT NULL DEFAULT '',
                filename   VARCHAR(255) DEFAULT '',
                sha256     CHAR(64)     NOT NULL,
                dhash      VARCHAR(32)  DEFAULT '',
                created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_aih_sha (sha256),
                KEY idx_aih_cat (category)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // Seed default module toggles (all 12 enabled by default)
            $defaults = [
                'm1_chatbot'         => '1',
                'm2_desig_advisor'   => '1',
                'm3_complaint_triage'=> '1',
                'm4_payment_hash'    => '1',
                'm5_plagiarism'      => '1',
                'm6_proctoring_risk' => '1',
                'm7_referral_fraud'  => '1',
                'm8_ocr_receipt'     => '1',
                'm9_voice_tools'     => '1',
                'm10_insights'       => '1',
                'm11_recommend'      => '1',
                'm12_fuzzy_juri'     => '1',
                'plagiarism_threshold' => '0.45',
                'duplicate_cmp_threshold' => '0.50',
                'dhash_max_distance' => '8',
            ];
            foreach ($defaults as $k => $v) {
                $ex = DB::queryFirst("SELECT config_key FROM ai_config WHERE config_key = ?", [$k]);
                if (!$ex) {
                    DB::execute("INSERT INTO ai_config (config_key, config_value) VALUES (?, ?)", [$k, $v]);
                }
            }

            // Seed starter official knowledge base (idempotent: only when empty)
            $kbCnt = intval(DB::queryFirst("SELECT COUNT(*) AS c FROM ai_knowledge_base")['c'] ?? 0);
            if ($kbCnt === 0) {
                $seeds = [
                    ['membership', 'How do I apply for Primary Membership?', 'primary membership join apply leader member id', 'Visit Primary Membership (/primary-membership), fill all steps including the 36 justification questions, upload ID proof/photo/signature, and complete payment. After Super Admin approval, your official AISU Membership ID is issued automatically.', 'en'],
                    ['membership', 'How do I apply for Student Membership?', 'student membership join college school apply e-id', 'Open Student Membership (/student-membership), complete the form (enter a Referral ID if referred), and submit payment proof. Once approved by Super Admin, your Student ID and digital E-ID Card appear in My Account.', 'en'],
                    ['membership', 'Can a rejected applicant apply again?', 'rejected reapply apply again rejected list', 'Yes. Rejected Primary and Student applicants can submit a fresh application using the same email/mobile with a new payment reference. The previous rejected record remains safely preserved in the Super Admin Rejected list.', 'en'],
                    ['events', 'How do I register for an event or competition?', 'event competition register quiz essay login', 'Open Competitions & Events (/competition), select your event, and click Register. Login is required before completing event registration; after logging in, you are redirected straight back to that exact event form.', 'en'],
                    ['certificates', 'How can I verify an AISU certificate?', 'certificate verify check id authentic fake download', 'Visit Certificate Verification (/cert-verify) and enter the Certificate ID, registered mobile number, or email address. For privacy, public verification masks contact details and does not expose direct download links.', 'en'],
                    ['complaints', 'How do I file or track a complaint?', 'complaint grievance petition track id ragging', 'Go to Complaints (/complaint) to submit a grievance and receive a unique Complaint ID. Track progress using that Complaint ID. Serious issues such as ragging or harassment are automatically prioritized as Critical.', 'en'],
                    ['referrals', 'How does Share & Earn work?', 'refer earn referral commission 100 block payout student event', 'Approved members and students receive an official Referral ID. Share your direct Student Membership link (/student-membership?ref=YOUR_ID) or Paid Event link (/competition?event=EVENT_ID&register=1&ref=YOUR_ID). Commission applies to paid events and student memberships only (never free events) and becomes payable in completed blocks of 100 eligible paid registrations.', 'en'],
                    ['hierarchy', 'Who can assign National President, VP, and General Secretary?', 'founder national president vice president general secretary super admin', 'In AISU4India, Founder (Level 1) is the permanent supreme authority separate from the changeable National President designation. Only the authenticated Founder can appoint, change, or revoke National President, National Vice-President, and National General Secretary designations.', 'en'],
                    ['internship', 'How do I apply for an AISU internship?', 'internship apply opportunity program', 'Open Internships (/internship) to browse all publicly visible programs. Log in to submit your application; statuses update in My Account.', 'en'],
                    ['affiliation', 'How can an organization affiliate with AISU?', 'affiliation partner organization college union apply', 'Visit Organization Affiliation (/affiliation) to view public details and requirements. Log in to submit an official affiliation application.', 'en'],
                    ['icell', 'How do I submit an innovation proposal to ICell?', 'icell innovation cell proposal startup idea submit', 'Visit Innovation Cell (/innovations) to review the 7 required Proposal Form Fields, then log in or register to submit your idea for evaluation.', 'en'],
                    ['contact', 'How can I contact AISU4India?', 'contact email phone address support helpdesk office', 'You can reach AISU4India via the Contact page (/contact) or check our official email and phone number listed in the website footer.', 'en'],
                    ['hindi', 'AISU में सदस्यता कैसे लें?', 'सदस्यता primary student join hindi kaise', 'आप Primary Membership (/primary-membership) या Student Membership (/student-membership) पेज पर जाकर ऑनलाइन आवेदन कर सकते हैं। Super Admin अनुमोदन के बाद आपका आधिकारिक AISU ID जारी किया जाएगा।', 'hi'],
                ];
                foreach ($seeds as [$cat, $q, $kw, $ans, $lang]) {
                    DB::insert('ai_knowledge_base', [
                        'category' => $cat, 'question' => $q, 'keywords' => $kw,
                        'answer' => $ans, 'lang' => $lang, 'is_active' => 1, 'created_by' => 'system',
                    ]);
                }
            }
        } catch (Throwable $e) {
            error_log('ensure_ai_tables error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('ai_get_config')) {
    function ai_get_config(): array {
        ensure_ai_tables();
        $out = [];
        foreach (DB::query("SELECT config_key, config_value FROM ai_config") as $r) {
            $out[$r['config_key']] = $r['config_value'];
        }
        return $out;
    }
}

if (!function_exists('ai_enabled')) {
    function ai_enabled(string $key): bool {
        $cfg = ai_get_config();
        return ($cfg[$key] ?? '1') === '1';
    }
}

if (!function_exists('ai_log')) {
    function ai_log(string $module, string $inputSum, string $outputSum, ?array $claims = null): void {
        try {
            ensure_ai_tables();
            DB::insert('ai_usage_log', [
                'module'     => mb_substr($module, 0, 64),
                'actor_id'   => (string)($claims['sub'] ?? ''),
                'actor_role' => (string)($claims['role'] ?? 'public'),
                'input_sum'  => mb_substr($inputSum, 0, 250),
                'output_sum' => mb_substr($outputSum, 0, 250),
            ]);
        } catch (Throwable $e) {}
    }
}

if (!function_exists('ai_tokenize')) {
    function ai_tokenize(string $text): array {
        static $stop = [
            'the','is','are','am','was','were','be','to','of','and','a','in','that','have','i','it',
            'for','not','on','with','he','as','you','do','at','this','but','his','by','from','they',
            'we','say','her','she','or','an','will','my','one','all','would','there','their','what',
            'so','up','out','if','about','who','get','which','go','me','can','how','please','tell',
        ];
        $clean = mb_strtolower(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text));
        $parts = preg_split('/\s+/u', trim($clean), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        foreach ($parts as $p) {
            if (mb_strlen($p) < 2 || in_array($p, $stop, true)) continue;
            $out[] = $p;
        }
        return $out;
    }
}

if (!function_exists('ai_cosine_sim')) {
    function ai_cosine_sim(string $a, string $b): float {
        $ta = array_count_values(ai_tokenize($a));
        $tb = array_count_values(ai_tokenize($b));
        if (!$ta || !$tb) return 0.0;
        $dot = 0.0; $na = 0.0; $nb = 0.0;
        foreach ($ta as $w => $c) { $na += $c * $c; if (isset($tb[$w])) $dot += $c * $tb[$w]; }
        foreach ($tb as $c) { $nb += $c * $c; }
        if ($na <= 0 || $nb <= 0) return 0.0;
        return round($dot / (sqrt($na) * sqrt($nb)), 4);
    }
}

// ── MODULE 1: Self-Hosted TF-IDF / Intent Helpdesk Chatbot ────
if (!function_exists('ai_chat_answer')) {
    function ai_chat_answer(string $query): array {
        ensure_ai_tables();
        $q = trim($query);
        if ($q === '') return ['answer' => 'Please type a question about AISU4India membership, events, certificates, complaints, or Share & Earn.', 'confidence' => 0, 'source' => 'prompt'];

        $ql = mb_strtolower($q);
        // Live fee intent
        if (preg_match('/\b(fee|fees|cost|price|charge|amount|rs|₹)\b/u', $ql)) {
            $pmFee = get_org_setting('fee_primary_membership', 20);
            $smFee = get_org_setting('fee_student_membership', 10);
            $afFee = get_org_setting('fee_affiliation', 0);
            $inFee = get_org_setting('fee_internship', 0);
            $icFee = get_org_setting('fee_icell', 0);
            return [
                'answer' => "Current AISU4India Fees:\n• Primary Membership: ₹{$pmFee}\n• Student Membership: ₹{$smFee}\n• Affiliation: " . ($afFee > 0 ? "₹{$afFee}" : 'Free') . "\n• Internship: " . ($inFee > 0 ? "₹{$inFee}" : 'Free') . "\n• Innovation Cell: " . ($icFee > 0 ? "₹{$icFee}" : 'Free') . "\n(Fees are pulled live from Super Admin settings.)",
                'confidence' => 0.95,
                'source' => 'live_org_settings',
            ];
        }

        // Live active events intent
        if (preg_match('/\b(upcoming|active|live|latest)\b.*\b(event|events|competition|competitions|quiz)\b/u', $ql)) {
            $evs = DB::query("SELECT event_id, title, is_free, fee_amount, registration_end FROM events WHERE status IN ('active','approved') ORDER BY created_at DESC LIMIT 5");
            if ($evs) {
                $lines = array_map(fn($e) => "• {$e['title']} (" . (intval($e['is_free'] ?? 1) ? 'Free' : ('₹' . $e['fee_amount'])) . ") — /competition?event={$e['event_id']}", $evs);
                return ['answer' => "Active AISU4India Events:\n" . implode("\n", $lines), 'confidence' => 0.92, 'source' => 'live_events'];
            }
        }

        // Match trainable Knowledge Base
        $qTokens = ai_tokenize($q);
        $best = null; $bestScore = 0.0;
        $rows = DB::query("SELECT * FROM ai_knowledge_base WHERE is_active = 1");
        foreach ($rows as $row) {
            $doc = $row['question'] . ' ' . ($row['keywords'] ?? '') . ' ' . $row['category'];
            $cos = ai_cosine_sim($q, $doc);
            $kwHit = 0;
            $kwList = ai_tokenize((string)($row['keywords'] ?? ''));
            foreach ($qTokens as $t) {
                if (in_array($t, $kwList, true)) $kwHit++;
                elseif (stripos($doc, $t) !== false) $kwHit += 0.5;
            }
            $score = ($cos * 0.65) + min(0.35, $kwHit * 0.12);
            if ($score > $bestScore) { $bestScore = $score; $best = $row; }
        }

        if ($best && $bestScore >= 0.22) {
            DB::execute("UPDATE ai_knowledge_base SET hit_count = hit_count + 1 WHERE _id = ?", [$best['_id']]);
            return [
                'answer'     => $best['answer'],
                'confidence' => round(min(0.99, $bestScore), 2),
                'source'     => 'knowledge_base',
                'matched_id' => $best['_id'],
                'category'   => $best['category'],
            ];
        }

        return [
            'answer' => "I couldn't find an exact match in my AISU knowledge base yet. You can ask about: Primary/Student Membership, Fees, Active Events, Certificate Verification, Complaints, Share & Earn, Internships, Affiliations, Innovation Cell, or Founder hierarchy — or reach us via /contact.",
            'confidence' => 0.1,
            'source' => 'fallback',
        ];
    }
}

// ── MODULE 2: 36-Q&A Smart Designation Advisor ────────────────
if (!function_exists('ai_suggest_designation')) {
    function ai_suggest_designation($justifyAnswers, array $member = []): array {
        if (is_string($justifyAnswers)) {
            $decoded = json_decode($justifyAnswers, true);
            $justifyAnswers = is_array($decoded) ? $decoded : ['text' => $justifyAnswers];
        }
        $text = is_array($justifyAnswers) ? implode(' ', array_map(fn($v) => is_scalar($v) ? (string)$v : json_encode($v), $justifyAnswers)) : '';
        $text .= ' ' . ($member['contribution'] ?? '') . ' ' . ($member['institution'] ?? '') . ' ' . ($member['heard_about'] ?? '');
        $tl = mb_strtolower($text);

        $depts = [
            ['dept' => 'IT Cell / Technical Wing', 'sample_titles' => ['State IT Cell Secretary', 'District IT Cell Representative'], 'kw' => ['coding','code','web','website','developer','software','cyber','ms office','excel','tech','technical','computer','it cell','digital','database','python','php']],
            ['dept' => 'Press & Media Department', 'sample_titles' => ['State Media Secretary', 'District Media Secretary', 'Mandal Media Secretary'], 'kw' => ['press','media','journalism','news','fact','article','writing','newspaper','reporter','pr','communication','visibility','misinformation']],
            ['dept' => 'Legal Cell', 'sample_titles' => ['State Legal Cell Secretary', 'District Legal Cell Representative'], 'kw' => ['law','legal','llb','advocate','court','drafting','rti','constitution','petition','rights','act','justice','representation']],
            ['dept' => 'Social Media Department', 'sample_titles' => ['State Media Secretary', 'District Media Secretary'], 'kw' => ['social media','instagram','twitter','facebook','youtube','graphic','graphics','canva','poster','reel','video','editing','design','engagement','content']],
            ['dept' => 'Student Affairs & Mobilization', 'sample_titles' => ['State Organising Secretary', 'District Organising Secretary', 'Mandal Organising Secretary'], 'kw' => ['mobilize','protest','rally','campus','student','leader','leadership','organize','organising','campaign','volunteer','team','union','president']],
            ['dept' => 'Research & Publication', 'sample_titles' => ['State Research & Development Secretary', 'State Publication Secretary'], 'kw' => ['research','paper','survey','publication','policy','analysis','data','report','academic','education','reform']],
            ['dept' => 'Cultural & Sports Wing', 'sample_titles' => ['State Cultural Secretary', 'State Sports Secretary', 'District Cultural Secretary', 'District Sports Secretary'], 'kw' => ['cultural','sports','music','art','dance','debate','quiz','event','festival','tournament','cricket','athletics']],
            ['dept' => 'Finance / Treasury', 'sample_titles' => ['State Treasurer', 'District Treasurer', 'Mandal Treasurer'], 'kw' => ['finance','accounts','accounting','budget','treasurer','fund','audit','commerce','b.com','transparency','money']],
            ['dept' => 'Executive / General Coordination', 'sample_titles' => ['District Representative', 'Mandal Secretary', 'Institution Representative'], 'kw' => ['coordination','deadline','discipline','hours','weekly','collaborate','responsibility','manage','planning','secretary']],
        ];

        $scored = [];
        foreach ($depts as $d) {
            $hits = [];
            foreach ($d['kw'] as $kw) {
                if (stripos($tl, $kw) !== false) $hits[] = $kw;
            }
            $score = count($hits) > 0 ? min(98, 25 + count($hits) * 14) : 0;
            if ($score > 0) {
                $scored[] = [
                    'department'    => $d['dept'],
                    'confidence'    => $score,
                    'sample_titles' => $d['sample_titles'],
                    'matched_terms' => array_slice($hits, 0, 8),
                    'note'          => 'Advisory suggestion only — human administrator must decide and assign.',
                ];
            }
        }
        usort($scored, fn($a, $b) => $b['confidence'] <=> $a['confidence']);
        if (!$scored) {
            $scored[] = [
                'department'    => 'Executive / General Coordination',
                'confidence'    => 30,
                'sample_titles' => ['Institution Representative', 'Mandal Representative', 'District Representative'],
                'matched_terms' => [],
                'note'          => 'General entry-level recommendation based on limited keyword matches.',
            ];
        }
        return ['recommendations' => array_slice($scored, 0, 4), 'input_length' => mb_strlen(trim($text))];
    }
}

// ── MODULE 3: Complaint Triage, Priority & Duplicate Finder ───
if (!function_exists('ai_triage_complaint')) {
    function ai_triage_complaint(string $subject, string $description, string $excludeId = ''): array {
        $text = trim($subject . ' ' . $description);
        $tl = mb_strtolower($text);
        $priority = 'Normal'; $score = 25; $flags = [];
        $critKw = ['ragging','harassment','assault','abuse','sexual','suicide','self-harm','threat','violence','extortion','emergency','life'];
        $highKw = ['scholarship','fee hike','exam leak','fraud','fake','discrimination','illegal','urgent','expelled','suspended','corrupt'];
        foreach ($critKw as $kw) if (stripos($tl, $kw) !== false) { $flags[] = $kw; $priority = 'Critical'; $score = 95; }
        if ($priority !== 'Critical') {
            foreach ($highKw as $kw) if (stripos($tl, $kw) !== false) { $flags[] = $kw; $priority = 'High'; $score = 72; }
        }

        $catMap = [
            'Ragging'              => ['ragging','senior','bully','bullying'],
            'Harassment'           => ['harassment','abuse','stalking','misbehave','sexual'],
            'Fee & Scholarship'    => ['fee','fees','scholarship','refund','tuition','fine','money'],
            'Academic Issue'       => ['exam','marks','result','syllabus','professor','attendance','class','faculty'],
            'Infrastructure'       => ['hostel','water','toilet','library','wifi','classroom','electricity','bus'],
            'Corruption'           => ['bribe','corrupt','fraud','extortion','illegal charge'],
        ];
        $bestCat = 'Other'; $bestHits = 0;
        foreach ($catMap as $cat => $kws) {
            $h = 0;
            foreach ($kws as $kw) if (stripos($tl, $kw) !== false) $h++;
            if ($h > $bestHits) { $bestHits = $h; $bestCat = $cat; }
        }

        $cfg = ai_get_config();
        $dupThresh = floatval($cfg['duplicate_cmp_threshold'] ?? 0.50);
        $dups = [];
        try {
            $existing = DB::query("SELECT _id, complaint_id, subject, description, status FROM complaints ORDER BY created_at DESC LIMIT 200");
            foreach ($existing as $ex) {
                if ($excludeId !== '' && ($ex['_id'] === $excludeId || ($ex['complaint_id'] ?? '') === $excludeId)) continue;
                $sim = ai_cosine_sim($text, ($ex['subject'] ?? '') . ' ' . ($ex['description'] ?? ''));
                if ($sim >= $dupThresh) {
                    $dups[] = ['complaint_id' => $ex['complaint_id'] ?? $ex['_id'], 'subject' => $ex['subject'] ?? '', 'status' => $ex['status'] ?? '', 'similarity' => round($sim * 100, 1)];
                }
            }
            usort($dups, fn($a, $b) => $b['similarity'] <=> $a['similarity']);
        } catch (Throwable $e) {}

        $draft = "Thank you for contacting AISU4India. Your grievance regarding \"$subject\" has been tagged as $bestCat ($priority priority). Please track updates using your unique Complaint ID. Our authorized team will review it confidentially.";
        return [
            'suggested_category' => $bestCat,
            'priority'           => $priority,
            'urgency_score'      => $score,
            'risk_flags'         => $flags,
            'possible_duplicates'=> array_slice($dups, 0, 5),
            'draft_reply'        => $draft,
        ];
    }
}

// ── MODULE 4: Payment Screenshot SHA-256 + 64-bit dHash Guard ─
if (!function_exists('ai_compute_dhash')) {
    function ai_compute_dhash(string $filePath): string {
        if (!file_exists($filePath) || !function_exists('imagecreatefromstring')) return '';
        $data = @file_get_contents($filePath);
        if (!$data) return '';
        $img = @imagecreatefromstring($data);
        if (!$img) return '';
        $thumb = imagecreatetruecolor(9, 8);
        imagecopyresampled($thumb, $img, 0, 0, 0, 0, 9, 8, imagesx($img), imagesy($img));
        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $rgb1 = imagecolorat($thumb, $x, $y);
                $rgb2 = imagecolorat($thumb, $x + 1, $y);
                $g1 = (($rgb1 >> 16) & 0xFF) * 0.299 + (($rgb1 >> 8) & 0xFF) * 0.587 + ($rgb1 & 0xFF) * 0.114;
                $g2 = (($rgb2 >> 16) & 0xFF) * 0.299 + (($rgb2 >> 8) & 0xFF) * 0.587 + ($rgb2 & 0xFF) * 0.114;
                $bits .= ($g1 > $g2) ? '1' : '0';
            }
        }
        imagedestroy($thumb);
        imagedestroy($img);
        $hex = '';
        for ($i = 0; $i < 64; $i += 4) {
            $hex .= dechex(bindec(substr($bits, $i, 4)));
        }
        return $hex;
    }
}

if (!function_exists('ai_hamming_hex')) {
    function ai_hamming_hex(string $h1, string $h2): int {
        if (strlen($h1) !== strlen($h2) || $h1 === '') return 64;
        $dist = 0;
        for ($i = 0; $i < strlen($h1); $i++) {
            $x = hexdec($h1[$i]) ^ hexdec($h2[$i]);
            while ($x) { $dist += $x & 1; $x >>= 1; }
        }
        return $dist;
    }
}

if (!function_exists('ai_check_payment_image')) {
    function ai_check_payment_image(string $filePath, string $refId = '', string $category = 'payment', bool $store = true): array {
        ensure_ai_tables();
        if (!file_exists($filePath)) return ['ok' => false, 'message' => 'File not found.'];
        $sha = hash_file('sha256', $filePath) ?: '';
        $dhash = ai_compute_dhash($filePath);
        $maxDist = intval(ai_get_config()['dhash_max_distance'] ?? 8);

        $matches = [];
        foreach (DB::query("SELECT * FROM ai_image_hashes WHERE category = ?", [$category]) as $row) {
            if ($refId !== '' && $row['ref_id'] === $refId) continue;
            if ($sha !== '' && $row['sha256'] === $sha) {
                $matches[] = ['type' => 'exact_duplicate', 'ref_id' => $row['ref_id'], 'filename' => $row['filename'], 'distance' => 0];
            } elseif ($dhash !== '' && !empty($row['dhash'])) {
                $d = ai_hamming_hex($dhash, $row['dhash']);
                if ($d <= $maxDist) {
                    $matches[] = ['type' => 'visual_similar', 'ref_id' => $row['ref_id'], 'filename' => $row['filename'], 'distance' => $d];
                }
            }
        }
        if ($store && $sha !== '') {
            $ex = DB::queryFirst("SELECT _id FROM ai_image_hashes WHERE sha256 = ? AND ref_id = ? LIMIT 1", [$sha, $refId]);
            if (!$ex) {
                DB::insert('ai_image_hashes', [
                    'category' => $category, 'ref_id' => $refId, 'filename' => basename($filePath),
                    'sha256' => $sha, 'dhash' => $dhash,
                ]);
            }
        }
        return [
            'ok'         => true,
            'sha256'     => $sha,
            'dhash'      => $dhash,
            'gd_enabled' => function_exists('imagecreatefromstring'),
            'suspicious' => count($matches) > 0,
            'matches'    => $matches,
        ];
    }
}

// ── MODULE 5: Essay / Slogan / ICell Collusion Checker ────────
if (!function_exists('ai_check_plagiarism')) {
    function ai_check_plagiarism(string $text, string $sourceType = 'icell', string $excludeId = ''): array {
        $thresh = floatval(ai_get_config()['plagiarism_threshold'] ?? 0.45);
        $matches = [];
        $rows = [];
        try {
            if ($sourceType === 'icell') {
                $rows = DB::query("SELECT _id, title, problem_statement AS t1, proposed_solution AS t2 FROM innovations ORDER BY created_at DESC LIMIT 200");
            } else {
                $rows = DB::query("SELECT _id, subject AS title, description AS t1, '' AS t2 FROM complaints ORDER BY created_at DESC LIMIT 200");
            }
        } catch (Throwable $e) {}
        foreach ($rows as $r) {
            if ($excludeId !== '' && $r['_id'] === $excludeId) continue;
            $other = trim(($r['title'] ?? '') . ' ' . ($r['t1'] ?? '') . ' ' . ($r['t2'] ?? ''));
            $sim = ai_cosine_sim($text, $other);
            if ($sim >= $thresh) {
                $matches[] = ['id' => $r['_id'], 'title' => $r['title'] ?? '', 'similarity_pct' => round($sim * 100, 1)];
            }
        }
        usort($matches, fn($a, $b) => $b['similarity_pct'] <=> $a['similarity_pct']);
        return [
            'source_type'   => $sourceType,
            'threshold_pct' => round($thresh * 100, 1),
            'flagged'       => count($matches) > 0,
            'matches'       => array_slice($matches, 0, 10),
        ];
    }
}

// ── MODULE 6: Proctoring Risk Score ───────────────────────────
if (!function_exists('ai_compute_proctoring_risk')) {
    function ai_compute_proctoring_risk(array $rec): array {
        $tabs = intval($rec['tab_switches'] ?? 0);
        $paste = intval($rec['paste_attempts'] ?? 0);
        $multiFace = intval($rec['multi_face_flags'] ?? 0);
        $noFace = intval($rec['no_face_flags'] ?? 0);
        $fullExit = intval($rec['fullscreen_exits'] ?? 0);
        $score = min(100, ($tabs * 18) + ($paste * 15) + ($multiFace * 25) + ($noFace * 10) + ($fullExit * 12));
        $level = $score >= 70 ? 'Critical' : ($score >= 45 ? 'High' : ($score >= 20 ? 'Medium' : 'Low'));
        $reasons = [];
        if ($tabs) $reasons[] = "$tabs tab switch(es)";
        if ($paste) $reasons[] = "$paste copy/paste event(s)";
        if ($multiFace) $reasons[] = "$multiFace multiple-face alert(s)";
        if ($noFace) $reasons[] = "$noFace face-missing alert(s)";
        if ($fullExit) $reasons[] = "$fullExit fullscreen exit(s)";
        return ['risk_score' => $score, 'risk_level' => $level, 'reasons' => $reasons];
    }
}

// ── MODULE 7: Referral Fraud & Bot Risk Scanner ───────────────
if (!function_exists('ai_scan_referral_risk')) {
    function ai_scan_referral_risk(): array {
        $alerts = [];
        try {
            // Burst pattern: >15 referrals in a single day by one referrer
            $bursts = DB::query("SELECT referrer_official_id, referrer_name, DATE(registration_date) AS dt, COUNT(*) AS c FROM referrals GROUP BY referrer_official_id, referrer_name, DATE(registration_date) HAVING COUNT(*) >= 15 ORDER BY c DESC LIMIT 20");
            foreach ($bursts as $b) {
                $alerts[] = ['severity' => 'high', 'type' => 'velocity_burst', 'referrer' => $b['referrer_official_id'], 'name' => $b['referrer_name'], 'detail' => "{$b['c']} referral registrations on {$b['dt']}"];
            }
            // High pending/unverified ratio
            $ratios = DB::query("SELECT referrer_official_id, referrer_name, COUNT(*) AS total, SUM(CASE WHEN payment_status IN ('pending','rejected') THEN 1 ELSE 0 END) AS bad FROM referrals GROUP BY referrer_official_id, referrer_name HAVING COUNT(*) >= 10");
            foreach ($ratios as $r) {
                $pct = $r['total'] > 0 ? round(($r['bad'] / $r['total']) * 100) : 0;
                if ($pct >= 60) {
                    $alerts[] = ['severity' => 'medium', 'type' => 'high_unpaid_ratio', 'referrer' => $r['referrer_official_id'], 'name' => $r['referrer_name'], 'detail' => "{$pct}% unpaid/rejected ({$r['bad']}/{$r['total']})"];
                }
            }
        } catch (Throwable $e) {}
        return ['alert_count' => count($alerts), 'alerts' => $alerts, 'scanned_at' => gmdate('Y-m-d H:i:s')];
    }
}

// ── MODULE 8: Receipt OCR Field Extractor ─────────────────────
if (!function_exists('ai_extract_receipt_fields')) {
    function ai_extract_receipt_fields(string $ocrText): array {
        $utr = '';
        if (preg_match('/\b(?:UTR|Ref(?:erence)?(?:\s*No\.?)?|TXN|Transaction\s*ID)[\s:#\-]*([A-Z0-9]{10,22})\b/i', $ocrText, $m)) {
            $utr = strtoupper($m[1]);
        } elseif (preg_match('/\b(\d{12})\b/', $ocrText, $m)) {
            $utr = $m[1];
        }
        $amount = '';
        if (preg_match('/(?:₹|Rs\.?|INR)\s*([0-9]+(?:\.[0-9]{1,2})?)/i', $ocrText, $m)) {
            $amount = $m[1];
        }
        $date = '';
        if (preg_match('/\b(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4}|\d{4}[\/\-]\d{1,2}[\/\-]\d{1,2})\b/', $ocrText, $m)) {
            $date = $m[1];
        }
        return ['utr_number' => $utr, 'amount' => $amount, 'date' => $date, 'confidence' => ($utr ? 0.5 : 0) + ($amount ? 0.3 : 0) + ($date ? 0.2 : 0)];
    }
}

// ── MODULE 10: Smart Dashboard Insights & Executive Report ────
if (!function_exists('ai_generate_insights')) {
    function ai_generate_insights(): array {
        $qCount = fn($sql, $p = []) => intval(DB::queryFirst($sql, $p)['c'] ?? 0);
        $pmTotal = $qCount("SELECT COUNT(*) c FROM primary_members WHERE app_status='approved'");
        $pmPend  = $qCount("SELECT COUNT(*) c FROM primary_members WHERE app_status='pending'");
        $smTotal = $qCount("SELECT COUNT(*) c FROM student_members WHERE status='approved'");
        $smPend  = $qCount("SELECT COUNT(*) c FROM student_members WHERE status='pending'");
        $cmpOpen = $qCount("SELECT COUNT(*) c FROM complaints WHERE status IN ('pending','open','in_progress','under_review')");
        $evLive  = $qCount("SELECT COUNT(*) c FROM events WHERE status IN ('active','approved')");
        $certs   = $qCount("SELECT COUNT(*) c FROM certificates");
        $secOpen = $qCount("SELECT COUNT(*) c FROM security_events WHERE status = 'open'");
        $refs    = $qCount("SELECT COUNT(*) c FROM referrals");
        $states  = $qCount("SELECT COUNT(*) c FROM geo_states WHERE is_active = 1");

        $insights = [];
        if ($pmPend + $smPend > 0) $insights[] = ['level' => 'info', 'title' => 'Pending Membership Queue', 'text' => "$pmPend primary and $smPend student application(s) are awaiting Super Admin review."];
        if ($cmpOpen > 0) $insights[] = ['level' => 'warning', 'title' => 'Open Grievances', 'text' => "$cmpOpen complaint(s) remain open/in-progress. Review Critical/Ragging flags first."];
        if ($secOpen > 0) $insights[] = ['level' => 'danger', 'title' => 'Open Security Alerts', 'text' => "$secOpen security incident(s) are marked open in Security Operations."];
        $insights[] = ['level' => 'success', 'title' => 'Platform Snapshot', 'text' => "$pmTotal active primary members, $smTotal approved students, $evLive live events, $certs issued certificates across $states active states."];

        $topStates = DB::query("SELECT state, COUNT(*) AS c FROM primary_members WHERE app_status='approved' AND state != '' GROUP BY state ORDER BY c DESC LIMIT 5");
        return [
            'generated_at' => gmdate('Y-m-d H:i:s'),
            'metrics'      => compact('pmTotal','pmPend','smTotal','smPend','cmpOpen','evLive','certs','secOpen','refs','states'),
            'insights'     => $insights,
            'top_states'   => $topStates,
        ];
    }
}

if (!function_exists('ai_build_executive_report')) {
    function ai_build_executive_report(): array {
        $ins = ai_generate_insights();
        $m = $ins['metrics'];
        $stateLines = array_map(fn($s) => "- {$s['state']}: {$s['c']} approved primary member(s)", $ins['top_states']);
        $report = "AISU4India — Executive Operations Brief (" . gmdate('d M Y') . ")\n"
                . str_repeat('=', 56) . "\n"
                . "• Approved Primary Members: {$m['pmTotal']} (Pending: {$m['pmPend']})\n"
                . "• Approved Student Members: {$m['smTotal']} (Pending: {$m['smPend']})\n"
                . "• Open Complaints/Grievances: {$m['cmpOpen']}\n"
                . "• Active Events & Competitions: {$m['evLive']}\n"
                . "• Certificates Issued: {$m['certs']}\n"
                . "• Referral Registrations Tracked: {$m['refs']}\n"
                . "• Open Security Alerts: {$m['secOpen']}\n"
                . "• Active States / UTs Configured: {$m['states']}\n\n"
                . "Top States by Membership:\n" . ($stateLines ? implode("\n", $stateLines) : "- No regional distribution data yet.") . "\n\n"
                . "Key Recommended Actions:\n"
                . ($m['secOpen'] > 0 ? "1. Review and resolve {$m['secOpen']} open security incident(s).\n" : "1. Security Operations queue is clear.\n")
                . ($m['pmPend'] + $m['smPend'] > 0 ? "2. Process pending membership approvals ({$m['pmPend']} primary, {$m['smPend']} student).\n" : "2. Membership approval queue is clear.\n")
                . ($m['cmpOpen'] > 0 ? "3. Follow up on {$m['cmpOpen']} open grievance(s).\n" : "3. Grievance queue is clear.\n");
        return ['report_text' => $report, 'generated_at' => $ins['generated_at'], 'metrics' => $m];
    }
}

// ── MODULE 11: Personalized Student Recommendations ───────────
if (!function_exists('ai_student_recommendations')) {
    function ai_student_recommendations(string $userId): array {
        $u = DB::findById('users', $userId) ?: [];
        $state = strtolower(trim((string)($u['state'] ?? '')));
        $evs = DB::query("SELECT event_id, title, description, is_free, fee_amount, state, registration_end FROM events WHERE status IN ('active','approved') ORDER BY created_at DESC LIMIT 20");
        $ints = DB::query("SELECT _id, title, domain, duration, state FROM internship_programs WHERE status IN ('active','approved') ORDER BY created_at DESC LIMIT 10");
        $recEvents = [];
        foreach ($evs as $e) {
            $score = 50;
            if ($state !== '' && strtolower(trim((string)($e['state'] ?? ''))) === $state) $score += 35;
            if (intval($e['is_free'] ?? 1) === 1 || ($u['role'] ?? '') === 'student') $score += 10;
            $recEvents[] = ['event_id' => $e['event_id'], 'title' => $e['title'], 'is_free' => intval($e['is_free'] ?? 1), 'fee_amount' => floatval($e['fee_amount'] ?? 0), 'match_score' => min(99, $score), 'reason' => ($state !== '' && strtolower(trim((string)($e['state'] ?? ''))) === $state) ? "Matches your state ({$u['state']})" : 'Open to you'];
        }
        usort($recEvents, fn($a, $b) => $b['match_score'] <=> $a['match_score']);
        return ['events' => array_slice($recEvents, 0, 5), 'internships' => array_slice($ints, 0, 5)];
    }
}

// ── MODULE 12: Smart Jurisdiction Fuzzy Fixer ─────────────────
if (!function_exists('ai_fuzzy_match_jurisdiction')) {
    function ai_fuzzy_match_jurisdiction(string $type, string $value, string $parentId = ''): array {
        $v = trim($value);
        if ($v === '') return [];
        $rows = [];
        if ($type === 'states') $rows = DB::query("SELECT _id, name, code FROM geo_states");
        elseif ($type === 'districts') $rows = DB::query("SELECT _id, name, state_id FROM geo_districts" . ($parentId ? " WHERE state_id = ?" : ""), $parentId ? [$parentId] : []);
        elseif ($type === 'mandals') $rows = DB::query("SELECT _id, name, district_id FROM geo_mandals" . ($parentId ? " WHERE district_id = ?" : ""), $parentId ? [$parentId] : []);
        elseif ($type === 'villages') $rows = DB::query("SELECT _id, name, mandal_id FROM geo_villages" . ($parentId ? " WHERE mandal_id = ?" : ""), $parentId ? [$parentId] : []);
        $vl = strtolower($v);
        $cands = [];
        foreach ($rows as $r) {
            $rl = strtolower((string)$r['name']);
            similar_text($vl, $rl, $pct);
            $lev = levenshtein(substr($vl, 0, 64), substr($rl, 0, 64));
            if ($pct >= 55 || $lev <= 3) {
                $cands[] = ['_id' => $r['_id'], 'name' => $r['name'], 'code' => $r['code'] ?? '', 'similarity_pct' => round($pct, 1), 'edit_distance' => $lev];
            }
        }
        usort($cands, fn($a, $b) => $b['similarity_pct'] <=> $a['similarity_pct']);
        return array_slice($cands, 0, 5);
    }
}

// ── MODULE 13: Scope-Aware Assistant for Admins & Org Members ─
if (!function_exists('ai_assistant_answer')) {
    function ai_assistant_answer(string $query, array $claims = []): array {
        ensure_ai_tables();
        $q = trim($query);
        if ($q === '') return ['answer' => 'Ask about pending approvals, members, events, complaints, colleges, security, or type a help question.', 'confidence' => 0, 'source' => 'prompt'];
        $ql = mb_strtolower($q);
        $isSA = (($claims['role'] ?? '') === 'super_admin');
        $uid = (string)($claims['sub'] ?? '');
        $parts = [];
        $safeCount = function (string $sql, array $params = []) {
            try { return intval(DB::queryFirst($sql, $params)['c'] ?? 0); } catch (Throwable $e) { return 0; }
        };

        $wantsAny = fn(array $words) => (bool) array_filter($words, fn($w) => strpos($ql, $w) !== false);

        if ($isSA) {
            if ($wantsAny(['pending', 'approval', 'queue', 'waiting'])) {
                $pmP = $safeCount("SELECT COUNT(*) c FROM primary_members WHERE app_status='pending'");
                $smP = $safeCount("SELECT COUNT(*) c FROM student_members WHERE status='pending'");
                $evP = $safeCount("SELECT COUNT(*) c FROM events WHERE status='pending'");
                $cmpP = $safeCount("SELECT COUNT(*) c FROM competitions WHERE approval_status='pending'");
                $crP = $safeCount("SELECT COUNT(*) c FROM college_requests WHERE status='pending'");
                $parts[] = "Pending queue: $pmP primary member(s), $smP student member(s), $evP event(s), $cmpP competition(s), and $crP college request(s).";
            }
            if ($wantsAny(['member', 'student', 'membership'])) {
                $pmA = $safeCount("SELECT COUNT(*) c FROM primary_members WHERE app_status='approved'");
                $smA = $safeCount("SELECT COUNT(*) c FROM student_members WHERE status='approved'");
                $parts[] = "Approved members: $pmA primary and $smA student member(s).";
            }
            if ($wantsAny(['event', 'competition', 'registration'])) {
                $evA = $safeCount("SELECT COUNT(*) c FROM events WHERE status IN ('active','approved')");
                $cmpA = $safeCount("SELECT COUNT(*) c FROM competitions");
                $regA = $safeCount("SELECT COUNT(*) c FROM event_registrations");
                $parts[] = "Events: $evA active/approved event(s), $cmpA competition(s), and $regA registration(s).";
            }
            if ($wantsAny(['complaint', 'grievance', 'petition'])) {
                $open = $safeCount("SELECT COUNT(*) c FROM complaints WHERE LOWER(COALESCE(status,'')) IN ('pending','open','in_progress','under_review')");
                $res = $safeCount("SELECT COUNT(*) c FROM complaints WHERE LOWER(COALESCE(status,'')) IN ('resolved','closed')");
                $parts[] = "Complaints: $open open/in-review and $res resolved/closed.";
            }
            if ($wantsAny(['college', 'institute', 'school', 'university'])) {
                $col = $safeCount("SELECT COUNT(*) c FROM colleges");
                $crP = $safeCount("SELECT COUNT(*) c FROM college_requests WHERE status='pending'");
                $parts[] = "Institutes: $col registered and $crP request(s) waiting for approval. Codes follow AISUSCU9[year][serial].";
            }
            if ($wantsAny(['security', 'incident', 'alert', 'blocked', 'threat', 'login'])) {
                $sec = $safeCount("SELECT COUNT(*) c FROM security_events WHERE status='open'");
                $crit = $safeCount("SELECT COUNT(*) c FROM security_events WHERE severity='critical' AND status<>'resolved'");
                $bip = $safeCount("SELECT COUNT(*) c FROM security_blocked_ips WHERE is_active=1");
                $parts[] = "Security: $sec open incident(s), $crit critical unresolved, and $bip blocked IP address(es).";
            }
            if ($wantsAny(['summary', 'status', 'overview', 'report', 'what should', 'priority', 'todo', 'action'])) {
                try {
                    $ins = ai_generate_insights();
                    $m = $ins['metrics'] ?? [];
                    if ($m) {
                        $parts[] = "Overall: {$m['pmTotal']} approved primary members, {$m['smTotal']} approved students, {$m['cmpOpen']} open complaint(s), {$m['evLive']} live event(s), {$m['secOpen']} open security alert(s), {$m['states']} active state(s).";
                    }
                } catch (Throwable $e) {}
            }
        } else {
            // Organization member: scope to own events and own requests
            if ($wantsAny(['event', 'competition', 'registration', 'pending'])) {
                $myEvents = 0; $myLive = 0; $myIds = [];
                try {
                    foreach (DB::findAll('events') as $ev) {
                        $ed = is_array($ev['editor_ids'] ?? null) ? $ev['editor_ids'] : (json_decode((string)($ev['editor_ids'] ?? '[]'), true) ?: []);
                        if (($ev['created_by'] ?? '') === $uid || in_array($uid, $ed, true)) {
                            $myEvents++;
                            if (in_array($ev['status'] ?? '', ['active', 'approved'], true)) $myLive++;
                            if (!empty($ev['event_id'])) $myIds[] = $ev['event_id'];
                        }
                    }
                    $regs = 0;
                    if ($myIds) {
                        $regs = intval(DB::queryFirst("SELECT COUNT(*) c FROM event_registrations WHERE event_id IN (" . implode(',', array_fill(0, count($myIds), '?')) . ")", $myIds)['c'] ?? 0);
                    }
                    $parts[] = "Your events: $myEvents total, $myLive active/approved, and $regs registration(s).";
                } catch (Throwable $e) {}
            }
            if ($wantsAny(['college', 'institute', 'school', 'request'])) {
                $mine = $safeCount("SELECT COUNT(*) c FROM college_requests WHERE submitted_by = ?", [$uid]);
                $parts[] = "Your college requests: $mine submitted. Super Admin approval adds them with an official AISUSCU9 code.";
            }
        }

        $kb = ai_chat_answer($q);
        if (!$parts) {
            if (($kb['source'] ?? '') !== 'fallback') return $kb;
            return ['answer' => ($isSA
                ? 'I can report live status for approvals, members, events, complaints, colleges, security, and summary. Try: "Show pending approvals" or "Give me an overview".'
                : 'I can report your events and college requests, or answer help questions. Try: "Show my events" or ask about membership, events, or certificates."'), 'confidence' => 0.35, 'source' => 'assistant_help'];
        }
        $answer = implode("\n", $parts);
        if (($kb['source'] ?? '') !== 'fallback' && ($kb['confidence'] ?? 0) >= 0.4) {
            $answer .= "\n\nHelp info: " . $kb['answer'];
        }
        return ['answer' => $answer, 'confidence' => 0.9, 'source' => 'live_assistant'];
    }
}
