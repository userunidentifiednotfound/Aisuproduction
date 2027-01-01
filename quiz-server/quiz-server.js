// =============================================================
//  AISU Quiz Room — WebSocket Server (Node.js + Socket.IO)
//  Provides real-time quiz functionality: rooms, questions,
//  answers, scoring, chat, and moderator controls.
// =============================================================

const { createServer } = require('http');
const { Server } = require('socket.io');
const http = require('http');
const https = require('https');

const PORT = Number(process.env.PORT || 3001);
if (!Number.isInteger(PORT) || PORT < 1 || PORT > 65535) {
    throw new Error('PORT must be a valid TCP port.');
}
// Max people per quiz room (all team members + Quiz Masters + Grand Master). Override with QUIZ_MAX_PARTICIPANTS env.
const MAX_PARTICIPANTS = Math.max(2, Math.min(500, parseInt(process.env.QUIZ_MAX_PARTICIPANTS || '150', 10) || 150));
// PHP API is the single source of truth for roles: super_admin = Grand Master, org_member/evaluator = Master.
const PHP_API = (process.env.AISU_API_URL || 'http://localhost:3000/backend-php/api').replace(/\/$/, '');
const PHP_API_URL = new URL(PHP_API);
const QUIZ_ALLOWED_ORIGINS = (process.env.QUIZ_ALLOWED_ORIGINS || '')
    .split(',')
    .map(origin => origin.trim())
    .filter(Boolean);

if (process.env.NODE_ENV === 'production' && QUIZ_ALLOWED_ORIGINS.length === 0) {
    throw new Error('QUIZ_ALLOWED_ORIGINS must contain the production website origin.');
}
if (!['http:', 'https:'].includes(PHP_API_URL.protocol)) {
    throw new Error('AISU_API_URL must use http or https.');
}
if (process.env.NODE_ENV === 'production' && !process.env.AISU_API_URL) {
    throw new Error('AISU_API_URL must be configured in production.');
}

function getHttpTransport(url) {
    if (url.protocol === 'https:') return https;
    return http;
}

function phpGet(path, token, timeoutMs = 3000) {
    return new Promise((resolve) => {
        try {
            const u = new URL(PHP_API + path);
            const transport = getHttpTransport(u);
            const req = transport.get({
                hostname: u.hostname, port: u.port || (u.protocol === 'https:' ? 443 : 80), path: u.pathname + u.search,
                headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + token }
            }, (res) => {
                let body = '';
                res.on('data', c => { body += c; });
                res.on('end', () => { try { resolve(JSON.parse(body)); } catch (e) { resolve(null); } });
            });
            req.setTimeout(timeoutMs, () => { req.destroy(); resolve(null); });
            req.on('error', () => resolve(null));
        } catch (e) { resolve(null); }
    });
}

async function resolveAccess(roomCode, token) {
    const none = { role: 'participant', is_master: false, is_grand_master: false, my_team: '', my_name: '', user_id: '', level: '', quiz_masters: [], event_creator_id: '' };
    if (!token) return none;
    const roomRes = await phpGet('/quiz/rooms/' + encodeURIComponent(roomCode), token);
    if (roomRes && roomRes.success && roomRes.data) {
        const r = roomRes.data.role_in_room || 'participant';
        return {
            role: r,
            is_master: r === 'master' || r === 'grand_master',
            is_grand_master: r === 'grand_master',
            my_team: roomRes.data.my_team || '',
            my_name: roomRes.data.my_name || '',
            user_id: roomRes.data.current_user_id || '',
            level: '',
            quiz_masters: Array.isArray(roomRes.data.quiz_masters) ? roomRes.data.quiz_masters : [],
            event_creator_id: roomRes.data.event_creator_id || ''
        };
    }
    // Room not in DB yet (socket-only room): fall back to the verified account role.
    const me = await phpGet('/auth/me', token);
    if (me && me.success && me.data) {
        const role = me.data.role || '';
        const isGM = role === 'super_admin';
        const isM = isGM || role === 'org_member' || role === 'evaluator';
        return {
            role: isGM ? 'grand_master' : (isM ? 'master' : 'participant'),
            is_master: isM, is_grand_master: isGM,
            my_team: '', my_name: me.data.name || me.data.name || '',
            user_id: me.data._id || me.data.id || '',
            level: me.data.designation_level || '',
            quiz_masters: [], event_creator_id: ''
        };
    }
    return none;
}

function phpPost(path, token, body, timeoutMs = 4000) {
    return new Promise((resolve) => {
        try {
            const u = new URL(PHP_API + path);
            const data = JSON.stringify(body || {});
            const transport = getHttpTransport(u);
            const req = transport.request({
                hostname: u.hostname, port: u.port || (u.protocol === 'https:' ? 443 : 80), path: u.pathname + u.search, method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + token, 'Content-Length': Buffer.byteLength(data) }
            }, (res) => {
                let body = '';
                res.on('data', c => { body += c; });
                res.on('end', () => { try { resolve(JSON.parse(body)); } catch (e) { resolve(null); } });
            });
            req.setTimeout(timeoutMs, () => { req.destroy(); resolve(null); });
            req.on('error', () => resolve(null));
            req.write(data);
            req.end();
        } catch (e) { resolve(null); }
    });
}

const httpServer = createServer((req, res) => {
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ status: 'ok', service: 'AISU Quiz WebSocket Server', rooms: Object.keys(rooms).length }));
});

const io = new Server(httpServer, {
    cors: {
        origin: process.env.NODE_ENV === 'production' ? QUIZ_ALLOWED_ORIGINS : '*',
        methods: ['GET', 'POST']
    },
    allowRequest: (request, callback) => {
        const allowed = process.env.NODE_ENV !== 'production'
            || QUIZ_ALLOWED_ORIGINS.includes(request.headers.origin || '');
        callback(null, allowed);
    }
});

// ── In-memory Room Store ─────────────────────────────────────
const rooms = {};

function getRoom(code) {
    return rooms[code] || null;
}

function createRoom(code) {
    rooms[code] = {
        room_code: code,
        room_name: 'Quiz Room ' + code,
        status: 'waiting',         // waiting | in_progress | ended
        participants: [],          // { sid, name, team }
        max_participants: MAX_PARTICIPANTS,
        teams: {},                 // { teamName: { members: [], score: 0 } }
        questions: [],             // loaded by moderator
        currentQuestionIndex: -1,
        answers: {},               // { sid: { answer, correct } } per question
        master_sids: [],           // Quiz Masters (assigned evaluators + event creators)
        real_gm_sids: [],          // Real Grand Master sockets
        auto_gm_sid: null,         // Socket that temporarily holds GM controls
        quiz_masters: [],          // Eligible Quiz Masters from PHP
        event_creator_id: '',      // Event creator user id
        created_at: new Date().toISOString()
    };
    return rooms[code];
}

function isMasterSocket(room, sid) {
    return !!(room && Array.isArray(room.master_sids) && room.master_sids.includes(sid));
}
function isGrandMasterSocket(room, sid) {
    if (!room) return false;
    if (Array.isArray(room.real_gm_sids) && room.real_gm_sids.includes(sid)) return true;
    if (room.auto_gm_sid && room.auto_gm_sid === sid) return true;
    return false;
}
function gmLevelRank(level) {
    const l = String(level || '').toLowerCase();
    if (l === 'national') return 5;
    if (l === 'state') return 4;
    if (l === 'district') return 3;
    if (l === 'mandal') return 2;
    if (l === 'village') return 1;
    return 0;
}
function clearAutoGM(room, code, token) {
    if (!room || !room.auto_gm_sid) return;
    const sid = room.auto_gm_sid;
    room.auto_gm_sid = null;
    if (token) phpPost('/quiz/rooms/' + code + '/state', token, { acting_grand_master_id: '' }).catch(() => {});
    const s = io.sockets.sockets.get(sid);
    if (s) s.data.had_auto_gm = false;
}
function ensureAutoGM(room, code) {
    if (!room) return;
    const realConnected = (room.real_gm_sids || []).filter(s => io.sockets.sockets.get(s));
    if (realConnected.length) return;
    if (room.auto_gm_sid && io.sockets.sockets.get(room.auto_gm_sid)) return;
    const candidates = (room.master_sids || []).filter(s => io.sockets.sockets.get(s));
    if (!candidates.length) {
        if (room.auto_gm_sid) { room.auto_gm_sid = null; }
        return;
    }
    // Prefer event creator
    let chosen = null;
    const ec = room.event_creator_id;
    if (ec) {
        chosen = candidates.find(s => io.sockets.sockets.get(s)?.data?.user_id === ec) || null;
    }
    if (!chosen) {
        // org member with highest level
        let bestRank = -1;
        for (const s of candidates) {
            const sock = io.sockets.sockets.get(s);
            const uid = sock?.data?.user_id;
            const m = (room.quiz_masters || []).find(x => x.user_id === uid);
            const rank = gmLevelRank(m ? m.level : (sock?.data?.level || ''));
            if (rank > bestRank) { bestRank = rank; chosen = s; }
        }
    }
    if (!chosen) return;
    room.auto_gm_sid = chosen;
    const sock = io.sockets.sockets.get(chosen);
    if (sock && sock.data.token && sock.data.user_id) {
        phpPost('/quiz/rooms/' + code + '/state', sock.data.token, { acting_grand_master_id: sock.data.user_id }).catch(() => {});
    } else {
        console.log('[AUTO-GM] missing token/user_id', sock?.data?.token, sock?.data?.user_id);
    }
}
function masterSids(room) {
    if (!room || !Array.isArray(room.master_sids)) return [];
    return room.master_sids.filter(sid => io.sockets.sockets.get(sid));
}
function emitToMasters(room, event, data) {
    masterSids(room).forEach(sid => io.to(sid).emit(event, data));
}
function removeParticipant(room, code, sid, closeSocket) {
    const idx = room.participants.findIndex(p => p.sid === sid);
    let left = null;
    if (idx >= 0) {
        left = room.participants[idx];
        room.participants.splice(idx, 1);
        io.to(code).emit('participant_left', { name: left.name, total: room.participants.length });
        if (left.role !== 'master' && left.role !== 'grand_master' && room.teams[left.team]) {
            room.teams[left.team].members = room.teams[left.team].members.filter(m => m !== left.name);
            if (room.teams[left.team].members.length === 0) delete room.teams[left.team];
        }
    }
    room.master_sids = (room.master_sids || []).filter(s => s !== sid);
    const ts = io.sockets.sockets.get(sid);
    if (ts) {
        ts.leave(code);
        if (!ts.data.role || ts.data.role === 'participant') ts.data.room_code = null;
    }
    return left;
}

// ── Socket.IO Event Handlers ─────────────────────────────────
io.on('connection', (socket) => {
    console.log(`[CONNECT] ${socket.id}`);

    // ── JOIN ROOM (team comes from pre-assigned registration; role comes from login token) ──
    socket.on('join_quiz_room', async (data) => {
        const { room_code, name, team, token } = data || {};
        if (!room_code || !name) {
            socket.emit('error', { msg: 'Room code and name are required.' });
            return;
        }
        const code = room_code.toUpperCase();
        let room = getRoom(code);
        if (!room) {
            room = createRoom(code);
        }

        if (!token) {
            socket.emit('error', { msg: 'Login is required to join this quiz room.' });
            return;
        }
        const access = await resolveAccess(code, token || '');
        const isMaster = access.is_master;
        const displayName = name || access.my_name || (isMaster ? 'Quiz Master' : 'Participant');
        // Pre-assigned team only. Guests without registration are not allowed.
        if (!isMaster && !(access.my_team || '').trim() && !(team || '').trim()) {
            socket.emit('error', { msg: 'You are not registered for this competition, so you cannot join this quiz room.' });
            return;
        }
        const assignedTeam = isMaster ? 'Staff' : ((access.my_team || '').trim() || (team || '').trim());

        // Remove stale entry for this socket (re-join)
        if (room.participants.some(p => p.sid === socket.id)) {
            room.participants = room.participants.filter(p => p.sid !== socket.id);
            room.master_sids = room.master_sids.filter(s => s !== socket.id);
        }

        const cap = room.max_participants || MAX_PARTICIPANTS;
        if (room.participants.length >= cap) {
            socket.emit('error', { msg: 'This quiz room is full (' + cap + ' participants). Please try another room.' });
            return;
        }

        // Register participant (Grand Master / Masters are in the room but not in a team)
        const participant = { sid: socket.id, name: displayName, team: assignedTeam, role: access.role };
        room.participants.push(participant);

        if (isMaster) {
            if (!room.master_sids.includes(socket.id)) room.master_sids.push(socket.id);
        }
        if (Array.isArray(access.quiz_masters) && access.quiz_masters.length) room.quiz_masters = access.quiz_masters;
        if (access.event_creator_id) room.event_creator_id = access.event_creator_id;
        if (access.is_grand_master) {
            if (!Array.isArray(room.real_gm_sids)) room.real_gm_sids = [];
            if (!room.real_gm_sids.includes(socket.id)) room.real_gm_sids.push(socket.id);
            if (room.auto_gm_sid) {
                const autoSid = room.auto_gm_sid;
                room.auto_gm_sid = null;
                phpPost('/quiz/rooms/' + code + '/state', token || '', { acting_grand_master_id: '' }).catch(() => {});
            }
        }
        if (!isMaster) {
            if (!room.teams[participant.team]) {
                room.teams[participant.team] = { members: [], score: 0 };
            }
            room.teams[participant.team].members.push(displayName);
        }

        // Initialize proctoring data for participants
        if (!room.proctor_data) room.proctor_data = {};
        if (!isMaster) {
            room.proctor_data[socket.id] = {
                name: displayName,
                team: assignedTeam,
                violations: [],
                violation_count: 0,
                disqualified: false,
                pending_review: false,
                chances: 0
            };
        }

        socket.join(code);
        socket.data.room_code = code;
        socket.data.name = displayName;
        socket.data.team = participant.team;
        socket.data.role = access.role;
        socket.data.token = token || '';
        socket.data.user_id = access.user_id || '';
        socket.data.level = access.level || '';
        // Grand Master privileges are never delegated to Quiz Masters.

        // Send room state to joiner
        socket.emit('room_state', {
            room_code: code,
            room_name: room.room_name,
            status: room.status,
            participants: room.participants.map(p => ({ name: p.name, team: p.team })),
            teams: room.teams,
            max_participants: room.max_participants || MAX_PARTICIPANTS,
            role: access.role,
            is_master: isMaster,
            is_grand_master: access.is_grand_master,
            is_moderator: isMaster // legacy field kept for old clients only
        });

        // Notify others
        socket.to(code).emit('participant_joined', {
            name: displayName,
            team: participant.team,
            total: room.participants.length,
            max_participants: room.max_participants || MAX_PARTICIPANTS
        });

        // Notify Grand Master / Masters of new participant
        if (!isMaster) {
            emitToMasters(room, 'proctor_participant_joined', {
                sid: socket.id,
                name: displayName,
                team: participant.team
            });
        }

        console.log(`[JOIN] ${displayName} (${access.role}) → Room ${code} (${room.participants.length}/${cap})`);
    });

    // ── GRAND MASTER / MASTER: START QUIZ ────────────────────
    socket.on('moderator_start_quiz', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room) return;
        if (!isMasterSocket(room, socket.id)) {
            socket.emit('error', { msg: 'Only the Grand Master or a Master can start the quiz.' });
            return;
        }

        const rawQuestions = (Array.isArray(data.questions) && data.questions.length) ? data.questions : getSampleQuestions();
        // Normalize question builder format → socket format (and keep time_limit per question)
        room.questions = rawQuestions.map(q => ({
            text: q.text || q.question || '',
            options: q.options || [],
            correct: q.correct || q.correct_answer || '',
            answer: q.answer || q.correct_answer || q.correct || '',
            points: parseInt(q.points, 10) || 10,
            time_limit: parseInt(q.time_limit, 10) || 30,
            image: q.image || null
        }));
        room.status = 'in_progress';
        room.currentQuestionIndex = 0;
        room.answers = {};

        io.to(code).emit('quiz_started');

        // Send first question
        sendQuestion(code);

        console.log(`[START] Quiz started in ${code} with ${room.questions.length} questions`);
    });

    // ── GRAND MASTER / MASTER: NEXT QUESTION ─────────────────
    socket.on('moderator_next_question', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room) return;
        if (!isMasterSocket(room, socket.id)) return;

        room.currentQuestionIndex++;
        room.answers = {};

        if (room.currentQuestionIndex >= room.questions.length) {
            // Quiz ended
            endQuiz(code);
        } else {
            sendQuestion(code);
        }
    });

    // ── SUBMIT ANSWER ────────────────────────────────────────
    socket.on('submit_answer', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room || room.status !== 'in_progress') return;

        const q = room.questions[room.currentQuestionIndex];
        if (!q) return;

        const isCorrect = data.answer === q.correct;
        const team = socket.data.team || 'Solo';

        room.answers[socket.id] = { answer: data.answer, correct: isCorrect };

        // Update team score
        if (isCorrect && room.teams[team]) {
            room.teams[team].score += (q.points || 10);
        }

        // Notify answerer
        socket.emit('answer_received', {
            correct: isCorrect,
            correct_answer: q.correct,
            team_score: room.teams[team]?.score || 0
        });

        // Notify Grand Master / Masters which team answered
        emitToMasters(room, 'team_answered', {
            team,
            name: socket.data.name,
            answer: data.answer,
            correct: isCorrect
        });
    });

    // ── CHAT ─────────────────────────────────────────────────
    socket.on('quiz_chat', (data) => {
        const code = data.room_code?.toUpperCase();
        if (!code) return;

        io.to(code).emit('chat_message', {
            name: socket.data.name || 'Anonymous',
            message: data.message
        });
    });

    // ── GRAND MASTER / MASTER: MUTE PARTICIPANT ──────────────
    socket.on('moderator_mute', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room || !isMasterSocket(room, socket.id)) return;

        const target = room.participants.find(p => p.name === data.target_name);
        if (target) {
            io.to(target.sid).emit('you_were_muted', { by: socket.data.name });
        }
    });

    // ── GRAND MASTER / MASTER: REMOVE PARTICIPANT ────────────
    socket.on('moderator_remove', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room || !isMasterSocket(room, socket.id)) return;

        const target = room.participants.find(p => p.name === data.target_name);
        if (target) {
            io.to(target.sid).emit('you_were_removed', { reason: data.reason || 'Removed by Grand Master / Master' });
            removeParticipant(room, code, target.sid, true);
        }
    });

    // ── WEBRTC: OFFER ───────────────────────────────────────
    socket.on('webrtc_offer', (data) => {
        const { room_code, target_sid, offer } = data;
        const code = room_code?.toUpperCase();
        if (!code || !target_sid) return;

        const targetSocket = io.sockets.sockets.get(target_sid);
        if (targetSocket) {
            targetSocket.emit('webrtc_offer', {
                from: socket.id,
                from_name: socket.data.name || 'Anonymous',
                offer: offer
            });
        }
    });

    // ── WEBRTC: ANSWER ──────────────────────────────────────
    socket.on('webrtc_answer', (data) => {
        const { room_code, target_sid, answer } = data;
        const code = room_code?.toUpperCase();
        if (!code || !target_sid) return;

        const targetSocket = io.sockets.sockets.get(target_sid);
        if (targetSocket) {
            targetSocket.emit('webrtc_answer', {
                from: socket.id,
                answer: answer
            });
        }
    });

    // ── WEBRTC: ICE CANDIDATE ────────────────────────────────
    socket.on('webrtc_ice_candidate', (data) => {
        const { room_code, target_sid, candidate } = data;
        const code = room_code?.toUpperCase();
        if (!code || !target_sid) return;

        const targetSocket = io.sockets.sockets.get(target_sid);
        if (targetSocket) {
            targetSocket.emit('webrtc_ice_candidate', {
                from: socket.id,
                candidate: candidate
            });
        }
    });

    // ── VIDEO/AUDIO STATUS CHANGE ─────────────────────────────
    socket.on('media_status_change', (data) => {
        const code = data.room_code?.toUpperCase();
        if (!code) return;

        io.to(code).emit('participant_media_status', {
            participant_name: socket.data.name || 'Anonymous',
            video_enabled: data.video_enabled,
            audio_enabled: data.audio_enabled
        });
    });

    // ── MASTER: MUTE PARTICIPANT ─────────────────────────────
    socket.on('admin_mute_participant', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room || !isMasterSocket(room, socket.id)) return;

        const target = room.participants.find(p => p.name === data.target_name);
        if (target) {
            io.to(target.sid).emit('admin_audio_disabled', { 
                by: socket.data.name,
                reason: 'Muted by administrator'
            });
        }
    });

    // ── ADMIN: MUTE TEAM/GROUP ──────────────────────────────
    socket.on('admin_mute_team', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room || !isMasterSocket(room, socket.id)) return;

        const team = room.teams[data.team_name];
        if (team) {
            team.members.forEach(memberName => {
                const member = room.participants.find(p => p.name === memberName);
                if (member) {
                    io.to(member.sid).emit('team_audio_disabled', {
                        by: socket.data.name,
                        reason: 'Team muted by administrator'
                    });
                }
            });
        }
    });

    // ── ADMIN: UNMUTE ───────────────────────────────────────
    socket.on('admin_unmute', (data) => {
        const code = data.room_code?.toUpperCase();
        if (!code) return;

        const target_name = data.target_name;
        const target_type = data.target_type || 'participant'; // 'participant' or 'team'

        const room = getRoom(code);
        if (room && isMasterSocket(room, socket.id)) {
            if (target_type === 'team') {
                const team = room.teams[target_name];
                if (team) {
                    team.members.forEach(memberName => {
                        const member = room.participants.find(p => p.name === memberName);
                        if (member) {
                            io.to(member.sid).emit('audio_enabled', { type: 'team' });
                        }
                    });
                }
            } else {
                const target = room.participants.find(p => p.name === target_name);
                if (target) {
                    io.to(target.sid).emit('audio_enabled', { type: 'participant' });
                }
            }
        }
    });

    // ── VIDEO OFF REQUEST (participant asks Master/GM to turn off their video) ──
    socket.on('video_off_request', (data) => {
        const code = (data.room_code || socket.data.room_code || '').toUpperCase();
        const room = getRoom(code);
        if (!room) return;
        // only non-masters request
        if (isMasterSocket(room, socket.id)) return;
        emitToMasters(room, 'video_off_request', {
            room_code: code,
            requester_sid: socket.id,
            requester_name: socket.data.name || data.name || 'Participant'
        });
    });

    // ── VIDEO OFF APPROVE (Master/GM approves a participant's video off) ──
    socket.on('video_off_approve', (data) => {
        const code = (data.room_code || socket.data.room_code || '').toUpperCase();
        const room = getRoom(code);
        if (!room || !isMasterSocket(room, socket.id)) return;
        const target = data.target_sid;
        if (!target) return;
        io.to(target).emit('video_off_approved', { room_code: code, by: socket.data.name });
    });

    // ── FORCE VIDEO ON (Master/GM turns a participant's video back on) ──
    socket.on('force_video_on', (data) => {
        const code = (data.room_code || socket.data.room_code || '').toUpperCase();
        const room = getRoom(code);
        if (!room || !isMasterSocket(room, socket.id)) return;
        const target = data.target_sid;
        if (!target) return;
        io.to(target).emit('force_video_on', { room_code: code, by: socket.data.name });
    });

    // ── ADMIN: START RECORDING ──────────────────────────────
    socket.on('admin_start_recording', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room || !isGrandMasterSocket(room, socket.id)) return;

        room.recording = {
            started_at: new Date().toISOString(),
            recording_id: 'REC-' + Math.random().toString(36).substr(2, 9),
            admin: socket.data.name
        };

        io.to(code).emit('recording_started', {
            recording_id: room.recording.recording_id,
            admin_name: socket.data.name
        });
        console.log(`[RECORDING] Started in ${code}: ${room.recording.recording_id}`);
    });

    // ── ADMIN: STOP RECORDING ────────────────————————────────
    socket.on('admin_stop_recording', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room || !isGrandMasterSocket(room, socket.id)) return;

        if (room.recording) {
            const recording_id = room.recording.recording_id;
            room.recording.stopped_at = new Date().toISOString();
            room.recording.duration = 
                (new Date(room.recording.stopped_at) - new Date(room.recording.started_at)) / 1000;
            
            io.to(code).emit('recording_stopped', {
                recording_id: recording_id,
                duration: room.recording.duration
            });
            console.log(`[RECORDING] Stopped in ${code}: ${recording_id} (${room.recording.duration}s)`);
        }
    });

    // ── ADMIN: FINAL SCORES ──────────────────────────────────
    socket.on('admin_finalize_scores', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room || !isMasterSocket(room, socket.id)) return;

        // Sort teams by score
        const sortedTeams = Object.entries(room.teams)
            .sort((a, b) => b[1].score - a[1].score)
            .map(([teamName, teamData], index) => ({
                rank: index + 1,
                team_name: teamName,
                score: teamData.score,
                members: teamData.members
            }));

        room.final_scores = sortedTeams;

        // Broadcast to all participants
        io.to(code).emit('final_results', {
            results: sortedTeams,
            announced_by: socket.data.name,
            announced_at: new Date().toISOString()
        });

        console.log(`[SCORES] Finalized in ${code}:`, sortedTeams);
    });

    // ── PROCTOR: VIOLATION ────────────────────────────────────
    // Three violations do NOT auto-disqualify. The case goes to the Grand Master /
    // assigned Master. They choose: disqualify, give one more chance, or warn only.
    socket.on('proctor_violation', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room) return;

        const sid = socket.id;
        if (!room.proctor_data) room.proctor_data = {};
        if (!room.proctor_data[sid]) {
            room.proctor_data[sid] = { name: socket.data.name || 'Unknown', team: socket.data.team || 'Solo', violations: [], violation_count: 0, disqualified: false, pending_review: false, chances: 0 };
        }

        const pd = room.proctor_data[sid];
        if (pd.disqualified || pd.pending_review) return;

        const maxAllowed = parseInt(data.max_allowed, 10) || 3;
        const violation = {
            type: data.violation_type || 'unknown',
            message: data.message || 'Violation',
            count: pd.violation_count + 1,
            max_allowed: maxAllowed,
            timestamp: new Date().toISOString()
        };
        pd.violations.push(violation);
        pd.violation_count = pd.violations.length;

        console.log(`[PROCTOR] ${pd.name} violated: ${violation.type} (${pd.violation_count}/${maxAllowed})`);

        // Send every violation to the Grand Master and Masters
        emitToMasters(room, 'proctor_violation', {
            participant_sid: sid,
            participant_name: pd.name,
            team: pd.team,
            violation_type: violation.type,
            message: violation.message,
            count: pd.violation_count,
            max_allowed: maxAllowed,
            timestamp: violation.timestamp
        });

        if (pd.violation_count >= maxAllowed) {
            pd.pending_review = true;
            // Participant gets a notice only. No action buttons.
            io.to(sid).emit('proctor_notice', {
                count: pd.violation_count,
                max_allowed: maxAllowed,
                message: 'You reached ' + maxAllowed + ' proctoring violations. Your case is sent to the Grand Master / Master. Please wait for their decision.'
            });
            // Grand Master / Master gets a review card with action options.
            emitToMasters(room, 'proctor_review', {
                participant_sid: sid,
                participant_name: pd.name,
                team: pd.team,
                violation_count: pd.violation_count,
                max_allowed: maxAllowed,
                violations: pd.violations.slice(-3),
                requested_at: new Date().toISOString()
            });
            console.log(`[PROCTOR] ${pd.name} reached ${maxAllowed} violations — sent for review in ${code}`);
        }
    });

    // ── PROCTOR: GRAND MASTER / MASTER DECISION ON REVIEW ─────
    socket.on('proctor_review_action', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room || !isMasterSocket(room, socket.id)) return;

        const targetSid = data.target_sid;
        const action = data.action;
        if (!targetSid || !room.proctor_data || !room.proctor_data[targetSid]) return;
        const pd = room.proctor_data[targetSid];

        if (action === 'disqualify') {
            pd.disqualified = true;
            pd.pending_review = false;
            io.to(targetSid).emit('proctor_disqualified', {
                reason: data.reason || ('Disqualified by ' + (socket.data.role === 'grand_master' ? 'Grand Master' : 'Master'))
            });
            removeParticipant(room, code, targetSid, true);
            emitToMasters(room, 'proctor_review_resolved', {
                participant_sid: targetSid, participant_name: pd.name, action: 'disqualified',
                by: socket.data.name || 'Grand Master / Master'
            });
            console.log(`[PROCTOR] ${pd.name} disqualified from ${code} by ${socket.data.name}`);
        } else if (action === 'chance') {
            pd.violations = [];
            pd.violation_count = 0;
            pd.disqualified = false;
            pd.pending_review = false;
            pd.chances = (pd.chances || 0) + 1;
            io.to(targetSid).emit('proctor_chance_granted', {
                message: 'The Grand Master / Master gave you one more chance. Your violation count is reset to 0.',
                chances: pd.chances
            });
            emitToMasters(room, 'proctor_review_resolved', {
                participant_sid: targetSid, participant_name: pd.name, action: 'one_more_chance',
                by: socket.data.name || 'Grand Master / Master'
            });
            console.log(`[PROCTOR] ${pd.name} got one more chance in ${code} (chance #${pd.chances})`);
        } else if (action === 'warn') {
            pd.pending_review = false;
            io.to(targetSid).emit('proctor_warning', {
                message: data.message || 'Final warning from Grand Master / Master. One more violation will be reviewed again.',
                issued_by: socket.data.name || 'Grand Master / Master'
            });
            emitToMasters(room, 'proctor_review_resolved', {
                participant_sid: targetSid, participant_name: pd.name, action: 'warned',
                by: socket.data.name || 'Grand Master / Master'
            });
            console.log(`[PROCTOR] ${pd.name} warned in ${code} by ${socket.data.name}`);
        }
    });

    // ── PROCTOR: SELF-REPORT (legacy) → notify masters, never auto-remove ──
    socket.on('proctor_disqualified', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room) return;
        const sid = socket.id;
        if (room.proctor_data && room.proctor_data[sid]) {
            room.proctor_data[sid].pending_review = true;
        }
        emitToMasters(room, 'proctor_review', {
            participant_sid: sid,
            participant_name: socket.data.name || 'Unknown',
            team: socket.data.team || 'Solo',
            violation_count: room.proctor_data?.[sid]?.violation_count || 0,
            max_allowed: 3,
            violations: room.proctor_data?.[sid]?.violations?.slice(-3) || [],
            reason: data.reason || 'Participant reported an issue',
            requested_at: new Date().toISOString()
        });
    });

    // ── PROCTOR: GRAND MASTER / MASTER REQUEST STATUS ──────────
    socket.on('proctor_request_status', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room || !isMasterSocket(room, socket.id)) return;

        const proctorStatus = [];
        if (room.proctor_data) {
            Object.entries(room.proctor_data).forEach(([sid, pd]) => {
                const participant = room.participants.find(p => p.sid === sid);
                proctorStatus.push({
                    sid: sid,
                    name: pd.name,
                    team: participant?.team || pd.team || 'Solo',
                    violation_count: pd.violation_count,
                    violations: pd.violations.slice(-10),
                    disqualified: pd.disqualified,
                    pending_review: !!pd.pending_review,
                    chances: pd.chances || 0,
                    camera_on: true
                });
            });
        }

        socket.emit('proctor_status_list', { participants: proctorStatus });
    });

    // ── PROCTOR: GRAND MASTER / MASTER MANUAL DISQUALIFY ───────
    socket.on('proctor_admin_disqualify', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room || !isMasterSocket(room, socket.id)) return;

        const targetSid = data.target_sid;
        if (!targetSid) return;
        if (room.proctor_data && room.proctor_data[targetSid]) {
            room.proctor_data[targetSid].disqualified = true;
            room.proctor_data[targetSid].pending_review = false;
        }
        io.to(targetSid).emit('proctor_disqualified', {
            reason: data.reason || 'Disqualified by Grand Master / Master'
        });
        removeParticipant(room, code, targetSid, true);
        emitToMasters(room, 'proctor_review_resolved', {
            participant_sid: targetSid,
            participant_name: room.proctor_data?.[targetSid]?.name || 'Participant',
            action: 'disqualified', by: socket.data.name || 'Grand Master / Master'
        });
        console.log(`[PROCTOR] ${room.proctor_data?.[targetSid]?.name || targetSid} disqualified from ${code} by ${socket.data.name}`);
    });

    // ── PROCTOR: GRAND MASTER / MASTER WARN ────────────────────
    socket.on('proctor_admin_warn', (data) => {
        const code = data.room_code?.toUpperCase();
        const room = getRoom(code);
        if (!room || !isMasterSocket(room, socket.id)) return;

        const targetSid = data.target_sid;
        if (targetSid) {
            io.to(targetSid).emit('proctor_warning', {
                message: data.message || 'Warning from Grand Master / Master',
                issued_by: socket.data.name || 'Grand Master / Master'
            });
        }
    });

    // ── DISCONNECT ───────────────────────────────────────────
    socket.on('disconnect', () => {
        const code = socket.data.room_code;
        if (code) {
            const room = getRoom(code);
            if (room) {
                const idx = room.participants.findIndex(p => p.sid === socket.id);
                if (idx >= 0) {
                    const left = room.participants[idx];
                    room.participants.splice(idx, 1);
                    io.to(code).emit('participant_left', { name: left.name, total: room.participants.length });
                    if (left.role !== 'master' && left.role !== 'grand_master' && room.teams[left.team]) {
                        room.teams[left.team].members = room.teams[left.team].members.filter(m => m !== left.name);
                        if (room.teams[left.team].members.length === 0) delete room.teams[left.team];
                    }
                }
                room.master_sids = (room.master_sids || []).filter(s => s !== socket.id);
                if (Array.isArray(room.real_gm_sids)) room.real_gm_sids = room.real_gm_sids.filter(s => s !== socket.id);
                const wasAutoGM = room.auto_gm_sid === socket.id;
                if (wasAutoGM) {
                    room.auto_gm_sid = null;
                    if (socket.data.token) phpPost('/quiz/rooms/' + code + '/state', socket.data.token, { acting_grand_master_id: '' }).catch(() => {});
                }
                if (room.participants.length > 0) {
                    const realLeft = (room.real_gm_sids || []).filter(s => io.sockets.sockets.get(s));
                    // No automatic Grand Master delegation to Quiz Masters.
                }
                if (room.proctor_data) delete room.proctor_data[socket.id];
                if (room.participants.length === 0) {
                    delete rooms[code];
                    console.log(`[CLEANUP] Room ${code} removed (empty)`);
                }
            }
        }
        console.log(`[DISCONNECT] ${socket.id}`);
    });
});

// ── Helper Functions ─────────────────────────────────────────

function sendQuestion(code) {
    const room = getRoom(code);
    if (!room) return;

    const q = room.questions[room.currentQuestionIndex];
    if (!q) return;

    io.to(code).emit('question', {
        index: room.currentQuestionIndex,
        total: room.questions.length,
        text: q.text,
        options: q.options,
        image: q.image || null,
        time_limit: q.time_limit || 30
    });
}

function endQuiz(code) {
    const room = getRoom(code);
    if (!room) return;

    room.status = 'ended';

    // Build leaderboard sorted by score
    const leaderboard = Object.entries(room.teams)
        .map(([team, data]) => ({ team, score: data.score, members: data.members.length }))
        .sort((a, b) => b.score - a.score);

    io.to(code).emit('quiz_ended', { leaderboard });
    console.log(`[END] Quiz ended in ${code}. Winner: ${leaderboard[0]?.team || 'N/A'}`);
}

function getSampleQuestions() {
    return [
        {
            text: 'What does AISU stand for?',
            options: ['All India Students Union', 'All India Social Unity', 'Association of Indian Student Unions', 'Allied Indian Students United'],
            correct: 'All India Students Union',
            points: 10,
            time_limit: 30
        },
        {
            text: 'Under which act is AISU registered?',
            options: ['Indian Trust Act, 1882', 'Societies Registration Act, 1860', 'Companies Act, 2013', 'Cooperative Societies Act, 1912'],
            correct: 'Indian Trust Act, 1882',
            points: 10,
            time_limit: 30
        },
        {
            text: 'What is the AISU NITI Aayog Registration Number?',
            options: ['BR/2023/0335557', 'BR/2022/0123456', 'DL/2023/0987654', 'MH/2022/0456789'],
            correct: 'BR/2023/0335557',
            points: 10,
            time_limit: 30
        },
        {
            text: 'Where is AISU headquarters located?',
            options: ['West Champaran, Bihar', 'New Delhi', 'Mumbai, Maharashtra', 'Lucknow, Uttar Pradesh'],
            correct: 'West Champaran, Bihar',
            points: 10,
            time_limit: 30
        },
        {
            text: 'AISU is a division of which parent organization?',
            options: ['Federation of Indian Youth Association', 'National Student Forum', 'Youth Congress India', 'Bharatiya Yuva Sangh'],
            correct: 'Federation of Indian Youth Association',
            points: 10,
            time_limit: 30
        }
    ];
}

// ── Start Server ─────────────────────────────────────────────
httpServer.listen(PORT, () => {
    console.log(`\n  🎯 AISU Quiz WebSocket Server`);
    console.log(`  ─────────────────────────────`);
    console.log(`  ✓ Listening on http://localhost:${PORT}`);
    console.log(`  ✓ Socket.IO ready for connections`);
    console.log(`  ✓ CORS: all origins allowed\n`);
});
