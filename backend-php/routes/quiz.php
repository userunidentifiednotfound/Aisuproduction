<?php
// =============================================================
//  routes/quiz.php — Group Quiz Room REST + State Endpoints (MySQL)
//  API prefix: /api/quiz
//  Roles:
//    super_admin              -> Grand Master (all privileges)
//    org_member / evaluator   -> Master (can view Q&A+explanation, award/pass)
//    student / user           -> Participant (team/group member)
// =============================================================

require_once __DIR__ . '/../rbac.php';

$path   = $GLOBALS['SUB_PATH'];
$method = $GLOBALS['METHOD'];

function getRoomAuthClaims(): ?array {
    $authHeader = getallheaders()['Authorization'] ?? getallheaders()['authorization'] ?? '';
    if (preg_match('/^Bearer\s+/i', $authHeader)) {
        try { return require_auth(); } catch (Throwable $e) {}
    }
    return null;
}

function getRoomState(array $room): array {
    $ans = $room['answers'] ?? [];
    if (is_string($ans)) $ans = json_decode($ans, true) ?: [];
    if (!isset($ans['_meta']) || !is_array($ans['_meta'])) {
        $ans['_meta'] = [
            'round'                  => 1,
            'round_time_limits'      => [1 => 45, 2 => 30, 3 => 20],
            'direct_marks'           => 10,
            'pass_marks'             => 5,
            'acting_grand_master_id' => '',
            'active_master_id'       => '',
            'target_group'           => '',
            'selected_q_index'       => -1,
            'question_started_at'    => null,
            'question_revealed'      => false,
            'buzzer_armed'           => false,
            'buzzer_winner'          => null,
            'selected_questions'     => [],
            'passed_questions'       => [],
            'group_scores'           => [],
            'group_leaders'          => [],
            'active_speakers'        => [],
            'eliminated_groups'      => [],
            'answer_log'             => [],
            'member_answer_counts'   => [],
            'cheat_alerts'           => [],
        ];
    }
    return $ans;
}

function isRoomGrandMaster(?array $claims, array $meta): bool {
    if (!$claims) return false;
    if (($claims['role'] ?? '') === 'super_admin') return true;
    return !empty($meta['acting_grand_master_id']) && $meta['acting_grand_master_id'] === ($claims['sub'] ?? '');
}

function isGroupQuizRoomRow(?array $room): bool {
    if (!$room || empty($room['comp_id'])) return false;
    $comp = DB::queryFirst("SELECT comp_type FROM competitions WHERE comp_id = ?", [$room['comp_id']]);
    return $comp && ($comp['comp_type'] ?? '') === 'group_quiz';
}

function groupQuizMasterIds(?array $room): array {
    if (!$room || empty($room['comp_id'])) return [];
    $comp = DB::queryFirst("SELECT comp_id, event_id, created_by FROM competitions WHERE comp_id = ?", [$room['comp_id']]);
    if (!$comp) return [];
    $ids = [];
    if (!empty($comp['created_by'])) $ids[] = (string)$comp['created_by'];
    if (!empty($comp['event_id'])) {
        $ev = DB::queryFirst("SELECT created_by FROM events WHERE event_id = ?", [$comp['event_id']]);
        if ($ev && !empty($ev['created_by'])) $ids[] = (string)$ev['created_by'];
    }
    $evals = DB::query("SELECT user_id FROM event_evaluators WHERE comp_id = ? OR event_id = ?", [$comp['comp_id'], $comp['event_id'] ?? '']);
    foreach ($evals as $e) {
        if (!empty($e['user_id'])) $ids[] = (string)$e['user_id'];
    }
    return array_values(array_unique($ids));
}

function isRoomMaster(?array $claims, array $meta, ?array $room = null): bool {
    if (!$claims) return false;
    if (isRoomGrandMaster($claims, $meta)) return true;
    if (!in_array($claims['role'] ?? '', ['org_member', 'evaluator'], true)) return false;
    // For group quiz, only evaluators ever assigned and event creators are Quiz Masters.
    if ($room && isGroupQuizRoomRow($room)) {
        if (!in_array((string)($claims['sub'] ?? ''), groupQuizMasterIds($room), true)) return false;
    }
    // When the Grand Master assigns a specific Master to this room, only that Master gets Master controls.
    if (!empty($meta['active_master_id'])) {
        return $meta['active_master_id'] === ($claims['sub'] ?? '');
    }
    return true;
}

// ── CREATE ROOM ──────────────────────────────────────────────
if ($path === '/rooms' && $method === 'POST') {
    $claims = getRoomAuthClaims();
    $data = get_request_data();
    $code = strtoupper(trim($data['room_code'] ?? substr(bin2hex(random_bytes(3)), 0, 6)));

    $room = [
        'room_code'          => $code,
        'comp_id'            => $data['competition_id'] ?? ($data['comp_id'] ?? null),
        'event_id'           => $data['event_id'] ?? null,
        'room_name'          => $data['room_name'] ?? 'Group Quiz Room',
        'max_teams'          => intval($data['max_teams'] ?? 8),
        'time_limit_minutes' => intval($data['time_limit_minutes'] ?? 30),
        'status'             => 'waiting',
        'participants'       => json_encode([]),
        'teams'              => json_encode($data['teams'] ?? []),
        'questions'          => json_encode($data['questions'] ?? []),
        'current_q'          => -1,
        'answers'            => json_encode(['_meta' => getRoomState([])['_meta']]),
        'chat'               => json_encode([]),
        'created_by'         => $claims['sub'] ?? null,
    ];
    DB::execute(
        "INSERT INTO quiz_rooms (room_code, comp_id, event_id, room_name, max_teams, time_limit_minutes, status, participants, teams, questions, current_q, answers, chat, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
        array_values($room)
    );
    ok(['room_code' => $code, 'room' => $room], 'Quiz room created');
}

// ── LIST ROOMS (exclude orphaned rooms whose competition was deleted) ─
if ($path === '/rooms' && $method === 'GET') {
    $validComps = [];
    foreach (DB::query("SELECT comp_id FROM competitions") as $c) $validComps[$c['comp_id']] = true;
    $rows = DB::query("SELECT room_code, comp_id, event_id, room_name, max_teams, time_limit_minutes, status, participants, created_at FROM quiz_rooms ORDER BY created_at DESC");
    $out = [];
    foreach ($rows as $r) {
        if (!empty($r['comp_id']) && !isset($validComps[$r['comp_id']])) continue;
        $p = is_string($r['participants']) ? (json_decode($r['participants'], true) ?: []) : ($r['participants'] ?? []);
        $out[] = [
            'code'         => $r['room_code'],
            'room_code'    => $r['room_code'],
            'comp_id'      => $r['comp_id'],
            'room_name'    => $r['room_name'],
            'status'       => $r['status'],
            'participants' => count($p),
            'max_teams'    => intval($r['max_teams']),
        ];
    }
    ok($out);
}

// ── GET ROOM DETAILS (Master/GM see Q&A+explanation; participants see active Q only) ─
if (preg_match('#^/rooms/([^/]+)$#', $path, $matches) && $method === 'GET') {
    $code = strtoupper($matches[1]);
    $room = DB::queryFirst("SELECT * FROM quiz_rooms WHERE room_code = ?", [$code]);
    if (!$room) err('Room not found', 404);

    $claims = getRoomAuthClaims();
    $answers = getRoomState($room);
    $meta = $answers['_meta'];
    $isMaster = isRoomMaster($claims, $meta, $room);
    $isGM = isRoomGrandMaster($claims, $meta);

    $questions = is_string($room['questions']) ? (json_decode($room['questions'], true) ?: []) : ($room['questions'] ?? []);
    if (empty($questions) && !empty($room['comp_id'])) {
        $comp = DB::findOne('competitions', 'comp_id', $room['comp_id']);
        if ($comp && !empty($comp['questions'])) {
            $questions = is_string($comp['questions']) ? (json_decode($comp['questions'], true) ?: []) : $comp['questions'];
        }
    }

    $selIdx = intval($meta['selected_q_index'] ?? -1);
    $revealed = !empty($meta['question_revealed']);
    $compRow = !empty($room['comp_id']) ? DB::findOne('competitions', 'comp_id', $room['comp_id']) : null;
    $meetingLink = trim((string)($compRow['meeting_link'] ?? ''));
    $maxParticipants = intval($compRow['max_participants'] ?? 0) ?: 150;
    $maxTeams = intval($compRow['max_teams'] ?? 0) ?: 16;
    $isGroupQuiz = $compRow && (($compRow['comp_type'] ?? '') === 'group_quiz');
    $gqMasterIds = $isGroupQuiz ? groupQuizMasterIds($room) : [];
    $quizMasters = [];
    $eventCreatorId = (string)($compRow['created_by'] ?? '');
    if ($isGroupQuiz) {
        foreach ($gqMasterIds as $mid) {
            $u = DB::queryFirst("SELECT _id, name, role, designation_level, level FROM users WHERE _id = ?", [$mid]);
            if ($u) {
                $quizMasters[] = [
                    'user_id'          => (string)$u['_id'],
                    'name'             => (string)$u['name'],
                    'role'             => (string)$u['role'],
                    'level'            => (string)($u['designation_level'] ?: ($u['level'] ?? '')),
                    'is_event_creator' => ($mid === $eventCreatorId),
                ];
            }
        }
        if ($eventCreatorId === '' && !empty($room['event_id'])) {
            $ev = DB::queryFirst("SELECT created_by FROM events WHERE event_id = ?", [$room['event_id']]);
            if ($ev && !empty($ev['created_by'])) $eventCreatorId = (string)$ev['created_by'];
        }
    }

    // Team assigned before the quiz (from event registration). The room does not ask for a team name.
    $myTeam = '';
    $myName = (string)($claims['name'] ?? '');
    if ($claims && !empty($room['comp_id'])) {
        try {
            $reg = DB::queryFirst(
                "SELECT participant_name, team_name, team_id FROM event_registrations
                 WHERE comp_id = ? AND user_id = ? AND reg_status <> 'cancelled'
                 ORDER BY (team_name IS NOT NULL AND team_name <> '') DESC, _id DESC LIMIT 1",
                [$room['comp_id'], $claims['sub'] ?? '']
            );
            if ($reg) {
                $myTeam = trim((string)($reg['team_name'] ?? ''));
                if (!empty($reg['participant_name'])) $myName = (string)$reg['participant_name'];
            }
        } catch (Throwable $e) {}
    }

    $activeQ = ($selIdx >= 0 && isset($questions[$selIdx])) ? $questions[$selIdx] : null;
    $roundLimit = intval($meta['round_time_limits'][$meta['round']] ?? 30) ?: 30;
    $questionTimeLimit = intval($activeQ['time_limit'] ?? 0) ?: $roundLimit;

    if ($isMaster) {
        $visibleQuestions = $questions; // Masters & Grand Master see all questions, answers & explanations
    } else {
        // Participants only see question numbers + active question (with answer ONLY after revealed/time complete)
        $visibleQuestions = [];
        foreach ($questions as $idx => $q) {
            if ($idx === $selIdx) {
                $qCopy = [
                    'index'    => $idx,
                    'question' => $q['question'] ?? $q['text'] ?? '',
                    'options'  => $q['options'] ?? [],
                ];
                if ($revealed) {
                    $qCopy['answer'] = $q['answer'] ?? $q['correct_answer'] ?? '';
                    $qCopy['explanation'] = $q['explanation'] ?? '';
                }
                $visibleQuestions[$idx] = $qCopy;
            }
        }
    }

    ok([
        'room_code'       => $room['room_code'],
        'comp_id'         => $room['comp_id'],
        'room_name'       => $room['room_name'],
        'status'          => $room['status'],
        'total_questions' => count($questions),
        'questions'       => $visibleQuestions,
        'meta'            => $meta,
        'role_in_room'    => $isGM ? 'grand_master' : ($isMaster ? 'master' : 'participant'),
        'meeting_link'    => $meetingLink,
        'max_participants'=> $maxParticipants,
        'max_teams'       => $maxTeams,
        'comp_title'      => (string)($compRow['title'] ?? ''),
        'my_team'         => $myTeam,
        'my_name'         => $myName,
        'question_time_limit' => $questionTimeLimit,
        'server_time'     => gmdate('Y-m-d\TH:i:s\Z'),
        'is_group_quiz'   => (bool)$isGroupQuiz,
        'quiz_masters'    => $quizMasters,
        'event_creator_id'=> $eventCreatorId,
        'current_user_id' => (string)($claims['sub'] ?? ''),
    ]);
}

// ── GRAND MASTER / MASTER: UPDATE STATE, ROUND, DELEGATION, SELECT QUESTION ─
if (preg_match('#^/rooms/([^/]+)/state$#', $path, $matches) && $method === 'POST') {
    $code = strtoupper($matches[1]);
    $room = DB::queryFirst("SELECT * FROM quiz_rooms WHERE room_code = ?", [$code]);
    if (!$room) err('Room not found', 404);

    $claims = require_auth();
    $answers = getRoomState($room);
    $meta = $answers['_meta'];
    $isGM = isRoomGrandMaster($claims, $meta);
    $isMaster = isRoomMaster($claims, $meta, $room);
    if (!$isMaster) err('Only Master or Grand Master can control the Group Quiz.', 403);

    $data = get_request_data();

    // Grand Master-only controls
    if (array_key_exists('acting_grand_master_id', $data)) {
        $newVal = (string)$data['acting_grand_master_id'];
        // Only Super Admin (Grand Master) may set or clear Grand Master delegation.
        // Quiz Masters (org members / evaluators) can never become Grand Master.
        if (($claims['role'] ?? '') !== 'super_admin') {
            err('Only Super Admin (Grand Master) can change Grand Master delegation.', 403);
        }
        $meta['acting_grand_master_id'] = $newVal;
    }
    if (array_key_exists('active_master_id', $data)) {
        if (!$isGM) err('Only Grand Master can assign which Master selects questions.', 403);
        $meta['active_master_id'] = (string)$data['active_master_id'];
    }
    if (isset($data['round'])) {
        $meta['round'] = max(1, min(3, intval($data['round'])));
        $meta['buzzer_armed'] = false;
        $meta['buzzer_winner'] = null;
    }
    if (isset($data['round_time_limits']) && is_array($data['round_time_limits'])) {
        $meta['round_time_limits'] = $data['round_time_limits'];
    }
    if (isset($data['direct_marks'])) $meta['direct_marks'] = intval($data['direct_marks']);
    if (isset($data['pass_marks']))   $meta['pass_marks']   = intval($data['pass_marks']);

    // Select a question for a group (or change question mid-group by Grand Master)
    if (array_key_exists('selected_q_index', $data)) {
        $isMidChange = ($meta['selected_q_index'] >= 0 && !$meta['question_revealed']);
        if ($isMidChange && !$isGM) {
            err('Only Grand Master can change a question in the middle of a group turn.', 403);
        }
        if (!$isGM && !empty($meta['active_master_id']) && $meta['active_master_id'] !== ($claims['sub'] ?? '')) {
            err('Another Master is currently authorized by the Grand Master to select questions.', 403);
        }
        $qIdx = intval($data['selected_q_index']);
        $meta['selected_q_index'] = $qIdx;
        $meta['target_group'] = (string)($data['target_group'] ?? $meta['target_group'] ?? '');
        $meta['question_started_at'] = gmdate('Y-m-d\TH:i:s\Z');
        $meta['question_revealed'] = false;
        $meta['buzzer_winner'] = null;
        $meta['buzzer_armed'] = ($meta['round'] === 3 && $qIdx >= 0);
        if ($qIdx >= 0 && !in_array($qIdx, $meta['selected_questions'], true)) {
            $meta['selected_questions'][] = $qIdx;
        }
    }

    if (array_key_exists('question_revealed', $data)) {
        $meta['question_revealed'] = (bool)$data['question_revealed'];
    }

    // Pass question to another group
    if (!empty($data['pass_to_group'])) {
        $meta['target_group'] = (string)$data['pass_to_group'];
        if ($meta['selected_q_index'] >= 0 && !in_array($meta['selected_q_index'], $meta['passed_questions'], true)) {
            $meta['passed_questions'][] = $meta['selected_q_index'];
        }
        $meta['question_started_at'] = gmdate('Y-m-d\TH:i:s\Z');
    }

    // Award direct or passed marks to a group
    if (!empty($data['award_group']) && isset($data['award_points'])) {
        $grp = (string)$data['award_group'];
        $pts = intval($data['award_points']);
        $meta['group_scores'][$grp] = ($meta['group_scores'][$grp] ?? 0) + $pts;
    }

    // Designate Group Leader
    if (!empty($data['set_leader_group']) && !empty($data['set_leader_name'])) {
        $meta['group_leaders'][(string)$data['set_leader_group']] = trim((string)$data['set_leader_name']);
    }

    // Eliminate lowest-scoring groups at end of a round (receive Participation Certificates only)
    if (isset($data['eliminate_groups']) && is_array($data['eliminate_groups'])) {
        foreach ($data['eliminate_groups'] as $eg) {
            $eg = trim((string)$eg);
            if ($eg !== '' && !in_array($eg, $meta['eliminated_groups'], true)) {
                $meta['eliminated_groups'][] = $eg;
            }
        }
    }

    // Mark active question as answered (stops timer, records chosen option & responder)
    if (!empty($data['mark_answered'])) {
        $grp = trim((string)($data['responder_group'] ?? $meta['target_group'] ?? ''));
        $responder = trim((string)($data['responder_name'] ?? ($meta['active_speakers'][$grp] ?? 'Team Member')));
        $chosen = trim((string)($data['chosen_option'] ?? ''));
        $isCorrect = !empty($data['is_correct']);
        $meta['question_revealed'] = true;
        $meta['buzzer_armed'] = false;
        $meta['answer_log'][] = [
            'round'         => intval($meta['round'] ?? 1),
            'q_index'       => intval($meta['selected_q_index'] ?? -1),
            'group'         => $grp,
            'responder'     => $responder,
            'chosen_option' => $chosen,
            'is_correct'    => $isCorrect,
            'answered_at'   => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        if ($grp !== '' && $responder !== '') {
            if (!isset($meta['member_answer_counts'][$grp])) $meta['member_answer_counts'][$grp] = [];
            $meta['member_answer_counts'][$grp][$responder] = ($meta['member_answer_counts'][$grp][$responder] ?? 0) + 1;
        }
    }

    $answers['_meta'] = $meta;
    $newStatus = $data['status'] ?? $room['status']; // waiting | active | break | ended
    DB::execute(
        "UPDATE quiz_rooms SET status = ?, current_q = ?, answers = ? WHERE room_code = ?",
        [$newStatus, intval($meta['selected_q_index']), json_encode($answers), $code]
    );
    ok(['meta' => $meta, 'status' => $newStatus], 'Room state updated');
}

// ── ROUND 3 BUZZER CLICK (Participant) ────────────────────────
if (preg_match('#^/rooms/([^/]+)/buzz$#', $path, $matches) && $method === 'POST') {
    $code = strtoupper($matches[1]);
    $room = DB::queryFirst("SELECT * FROM quiz_rooms WHERE room_code = ?", [$code]);
    if (!$room) err('Room not found', 404);

    $answers = getRoomState($room);
    $meta = $answers['_meta'];
    if (intval($meta['round']) !== 3 || empty($meta['buzzer_armed'])) {
        err('Buzzer is not armed yet. Wait for Master/Grand Master to select a question.', 400);
    }
    if (!empty($meta['buzzer_winner'])) {
        err('Buzzer already pressed by ' . ($meta['buzzer_winner']['group'] ?? 'another team'), 409);
    }
    $data = get_request_data();
    $meta['buzzer_winner'] = [
        'name'  => trim($data['name'] ?? 'Participant'),
        'group' => trim($data['group'] ?? 'Team'),
        'at'    => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    $meta['target_group'] = $meta['buzzer_winner']['group'];
    $answers['_meta'] = $meta;
    DB::execute("UPDATE quiz_rooms SET answers = ? WHERE room_code = ?", [json_encode($answers), $code]);
    ok($meta['buzzer_winner'], 'Buzzer locked!');
}

// ── TEAM LEADER: DESIGNATE SPEAKER FOR THEIR GROUP ────────────
if (preg_match('#^/rooms/([^/]+)/speaker$#', $path, $matches) && $method === 'POST') {
    $code = strtoupper($matches[1]);
    $room = DB::queryFirst("SELECT * FROM quiz_rooms WHERE room_code = ?", [$code]);
    if (!$room) err('Room not found', 404);

    $claims = require_auth();
    $data = get_request_data();
    $grp = trim((string)($data['group'] ?? ''));
    $speaker = trim((string)($data['speaker_name'] ?? ''));
    if ($grp === '' || $speaker === '') err('group and speaker_name are required.', 422);

    $answers = getRoomState($room);
    $meta = $answers['_meta'];
    $isMaster = isRoomMaster($claims, $meta, $room);
    $leaderName = $meta['group_leaders'][$grp] ?? '';
    $isLeader = ($leaderName === '' || strcasecmp($leaderName, (string)($claims['name'] ?? '')) === 0);
    if (!$isMaster && !$isLeader) {
        err('Only the Team Leader or Master/Grand Master can assign the answering member.', 403);
    }

    $meta['active_speakers'][$grp] = $speaker;
    $answers['_meta'] = $meta;
    DB::execute("UPDATE quiz_rooms SET answers = ? WHERE room_code = ?", [json_encode($answers), $code]);
    ok(['group' => $grp, 'speaker' => $speaker, 'counts' => $meta['member_answer_counts'][$grp] ?? []], "Assigned $speaker to answer for $grp.");
}

// ── LIVEKIT SFU ACCESS TOKEN (HS256 JWT) ────────────────────
if (preg_match('#^/rooms/([^/]+)/livekit-token$#', $path, $matches) && $method === 'POST') {
    $code = strtoupper($matches[1]);
    $room = DB::queryFirst("SELECT * FROM quiz_rooms WHERE room_code = ?", [$code]);
    if (!$room) err('Room not found', 404);

    $claims = getRoomAuthClaims();
    $data = get_request_data();
    $answers = getRoomState($room);
    $meta = $answers['_meta'];
    $isMaster = isRoomMaster($claims, $meta, $room);
    $isGM = isRoomGrandMaster($claims, $meta);

    if (LIVEKIT_URL === '' || LIVEKIT_API_KEY === '' || LIVEKIT_API_SECRET === '') {
        err('LiveKit is not configured', 503);
    }

    $identity = $claims['sub'] ?? ('guest_' . substr(bin2hex(random_bytes(4)), 0, 8));
    $name = $claims['name'] ?? trim((string)($data['name'] ?? 'Participant'));
    $now = time();

    $b64 = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $header = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $payload = $b64(json_encode([
        'iss'   => LIVEKIT_API_KEY,
        'sub'   => $identity,
        'name'  => $name,
        'nbf'   => $now - 5,
        'exp'   => $now + 14400,
        'metadata' => json_encode(['role' => $isGM ? 'grand_master' : ($isMaster ? 'master' : 'participant')]),
        'video' => [
            'roomJoin'       => true,
            'room'           => $code,
            'canPublish'     => true,
            'canSubscribe'   => true,
            'canPublishData' => true,
            'roomAdmin'      => $isMaster,
            'roomRecord'     => $isGM,
        ],
    ]));
    $sig = $b64(hash_hmac('sha256', "$header.$payload", LIVEKIT_API_SECRET, true));

    ok([
        'url'   => LIVEKIT_URL,
        'token' => "$header.$payload.$sig",
        'room'  => $code,
        'role'  => $isGM ? 'grand_master' : ($isMaster ? 'master' : 'participant'),
    ], 'LiveKit token issued');
}

// ── ANTI-CHEAT EXTERNAL SCREEN / TAB ALERT ───────────────────
if (preg_match('#^/rooms/([^/]+)/cheat-alert$#', $path, $matches) && $method === 'POST') {
    $code = strtoupper($matches[1]);
    $room = DB::queryFirst("SELECT * FROM quiz_rooms WHERE room_code = ?", [$code]);
    if (!$room) err('Room not found', 404);

    $data = get_request_data();
    $answers = getRoomState($room);
    $meta = $answers['_meta'];
    $meta['cheat_alerts'][] = [
        'participant' => trim($data['participant'] ?? 'Unknown'),
        'group'       => trim($data['group'] ?? ''),
        'reason'      => trim($data['reason'] ?? 'Tab/App switch detected'),
        'at'          => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    $meta['cheat_alerts'] = array_slice($meta['cheat_alerts'], -30);
    $answers['_meta'] = $meta;
    DB::execute("UPDATE quiz_rooms SET answers = ? WHERE room_code = ?", [json_encode($answers), $code]);
    ok(null, 'Alert recorded');
}

// ── RECORDINGS: list (Super Admin + Masters) ─────────────────
if ($path === '/recordings' && $method === 'GET') {
    $claims = require_auth();
    $role = $claims['role'] ?? '';
    if (!in_array($role, ['super_admin','org_member','evaluator'], true)) err('Forbidden', 403);
    $roomCode = strtoupper(trim($_GET['room_code'] ?? ''));
    $rows = $roomCode !== ''
        ? DB::query("SELECT * FROM quiz_recordings WHERE room_code = ? ORDER BY created_at DESC", [$roomCode])
        : DB::query("SELECT * FROM quiz_recordings ORDER BY created_at DESC LIMIT 100");
    ok(['data' => $rows ?: []], 'OK');
}

// ── RECORDINGS: upload (Super Admin / Grand Master only) ─────
if ($path === '/recordings/upload' && $method === 'POST') {
    $claims = require_auth();
    if (($claims['role'] ?? '') !== 'super_admin') err('Forbidden', 403);
    if (empty($_FILES['file'])) err('No file uploaded', 400);
    $file = $_FILES['file'];
    if ($file['error'] !== UPLOAD_ERR_OK) err('Upload error', 400);
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['webm','mp4','ogg'], true)) err('Invalid file type', 400);
    $dir = UPLOAD_DIR . '/recordings';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $id = 'REC-' . bin2hex(random_bytes(8));
    $fname = $id . '.' . $ext;
    $dest = $dir . '/' . $fname;
    if (!move_uploaded_file($file['tmp_name'], $dest)) err('Could not store file', 500);
    $roomCode = strtoupper(trim($_POST['room_code'] ?? ''));
    $recId = trim($_POST['recording_id'] ?? $id);
    $dur = (int)($_POST['duration'] ?? 0);
    DB::execute("INSERT INTO quiz_recordings (id, room_code, recording_id, file_name, file_path, duration_sec, recorded_by, recorded_by_role, created_at) VALUES (?,?,?,?,?,?,?,?,NOW())", [
        $id, $roomCode, $recId, $file['name'], 'uploads/recordings/' . $fname, $dur, $claims['name'] ?? $claims['sub'], $claims['role']
    ]);
    ok(['id' => $id, 'file' => 'uploads/recordings/' . $fname], 'Recording stored');
}

// ── RECORDINGS: download (Super Admin only) ──────────────────
if (preg_match('#^/recordings/([^/]+)/download$#', $path, $matches) && $method === 'GET') {
    $claims = require_auth();
    if (($claims['role'] ?? '') !== 'super_admin') err('Forbidden', 403);
    $id = $matches[1];
    $row = DB::queryFirst("SELECT * FROM quiz_recordings WHERE id = ?", [$id]);
    if (!$row) err('Not found', 404);
    $full = BASE_DIR . '/' . ltrim($row['file_path'], '/');
    if (!is_file($full)) err('File missing', 404);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . basename($row['file_name']) . '"');
    header('Content-Length: ' . filesize($full));
    readfile($full);
    exit;
}

// ── RECORDINGS: view (Super Admin + Masters, inline) ─────────
if (preg_match('#^/recordings/([^/]+)/view$#', $path, $matches) && $method === 'GET') {
    $claims = require_auth();
    $role = $claims['role'] ?? '';
    if (!in_array($role, ['super_admin','org_member','evaluator'], true)) err('Forbidden', 403);
    $id = $matches[1];
    $row = DB::queryFirst("SELECT * FROM quiz_recordings WHERE id = ?", [$id]);
    if (!$row) err('Not found', 404);
    $full = BASE_DIR . '/' . ltrim($row['file_path'], '/');
    if (!is_file($full)) err('File missing', 404);
    $mime = 'video/webm';
    if (preg_match('/\.mp4$/i', $row['file_name'])) $mime = 'video/mp4';
    if (preg_match('/\.ogg$/i', $row['file_name'])) $mime = 'video/ogg';
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="' . basename($row['file_name']) . '"');
    header('Content-Length: ' . filesize($full));
    readfile($full);
    exit;
}

// ── RECORDINGS: delete (Super Admin only) ────────────────────
if (preg_match('#^/recordings/([^/]+)$#', $path, $matches) && $method === 'DELETE') {
    $claims = require_auth();
    if (($claims['role'] ?? '') !== 'super_admin') err('Forbidden', 403);
    $id = $matches[1];
    $row = DB::queryFirst("SELECT * FROM quiz_recordings WHERE id = ?", [$id]);
    if (!$row) err('Not found', 404);
    $full = BASE_DIR . '/' . ltrim($row['file_path'], '/');
    if (is_file($full)) @unlink($full);
    DB::execute("DELETE FROM quiz_recordings WHERE id = ?", [$id]);
    ok(null, 'Recording deleted');
}

err('Endpoint not found', 404);
