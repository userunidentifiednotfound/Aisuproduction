// AISU Chat — WhatsApp-style direct chat for all dashboards and accounts.
// Super Admin / Founder control: turn chat on/off, view all chats, delete chats.
(function () {
  'use strict';
  if (window.__aisuChatLoaded) return;
  window.__aisuChatLoaded = true;

  const API = (window.AISU_API_BASE || '/backend-php/api') + '/chat';
  function token() { try { return localStorage.getItem('aisu_token') || ''; } catch (e) { return ''; } }
  function esc(s) {
    return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }
  function api(path, opts) {
    opts = opts || {};
    const headers = Object.assign({ 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + token() }, opts.headers || {});
    return fetch(API + path, Object.assign({}, opts, { headers: headers })).then(function (r) { return r.json(); });
  }
  function askConfirm(msg) {
    // Admin pages replace window.confirm with an async uiConfirm dialog.
    if (typeof window.uiConfirm === 'function') {
      return Promise.resolve(window.uiConfirm(msg)).then(function (v) { return !!v; });
    }
    return Promise.resolve(window.confirm(msg));
  }
  function timeLabel(v) {
    if (!v) return '';
    const d = new Date(String(v).replace(' ', 'T'));
    if (isNaN(d.getTime())) return '';
    const now = new Date();
    const sameDay = d.toDateString() === now.toDateString();
    return sameDay
      ? d.toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' })
      : d.toLocaleDateString('en-IN', { day: '2-digit', month: 'short' });
  }

  const state = {
    open: false,
    view: 'list',      // list | chat | new | groups | newgroup | groupchat | admin
    threads: [],
    contacts: [],
    thread: null,      // active thread {id, other}
    messages: [],
    unread: 0,
    cfg: { enabled: true, can_manage: false, is_staff: false, groups_enabled: true, group_create: true },
    adminThreads: [],
    adminGroups: [],
    adminViewThread: null,
    adminMessages: [],
    groups: [],
    group: null,       // active group {key, name, kind, group_id, member_count}
    groupMessages: [],
    groupUsers: [],
    groupSelected: {},
    groupQuery: '',
    groupUserQuery: '',
    timer: null,
    loading: false,
    recording: false,
    mediaRecorder: null,
    recChunks: [],
    recStream: null,
  };

  function injectStyles() {
    if (document.getElementById('aisu-chat-style')) return;
    const css = document.createElement('style');
    css.id = 'aisu-chat-style';
    css.textContent = `
#aisu-chat-launcher{position:fixed;right:20px;bottom:20px;z-index:10060;width:56px;height:56px;border-radius:50%;border:0;background:#25D366;color:#fff;font-size:1.5rem;box-shadow:0 8px 24px rgba(15,23,42,.28);cursor:pointer;display:flex;align-items:center;justify-content:center;}
#aisu-chat-launcher:hover{background:#1ebe5b;}
#aisu-chat-launcher .aisu-chat-badge{position:absolute;top:-4px;right:-4px;min-width:20px;height:20px;line-height:20px;padding:0 5px;border-radius:999px;background:#dc2626;color:#fff;font-size:.66rem;font-weight:800;border:2px solid #fff;display:none;}
#aisu-chat-launcher .aisu-chat-badge.show{display:block;}
#aisu-chat-panel{position:fixed;right:20px;bottom:86px;z-index:10061;width:370px;max-width:calc(100vw - 24px);height:560px;max-height:calc(100vh - 110px);background:#efeae2;border-radius:14px;box-shadow:0 20px 60px rgba(15,23,42,.35);display:none;flex-direction:column;overflow:hidden;font-family:Inter,system-ui,-apple-system,sans-serif;color:#0f172a;}
#aisu-chat-panel.open{display:flex;}
.aisu-chat-head{background:#075E54;color:#fff;padding:10px 12px;display:flex;align-items:center;gap:8px;min-height:52px;flex-shrink:0;}
.aisu-chat-head .aisu-chat-back,.aisu-chat-head .aisu-chat-iconbtn{background:transparent;border:0;color:#fff;font-size:1.05rem;cursor:pointer;padding:4px 6px;border-radius:6px;}
.aisu-chat-head .aisu-chat-back:hover,.aisu-chat-head .aisu-chat-iconbtn:hover{background:rgba(255,255,255,.15);}
.aisu-chat-head .aisu-chat-title{flex:1;min-width:0;font-weight:700;font-size:.9rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.aisu-chat-head .aisu-chat-sub{font-size:.66rem;color:#d6efe9;font-weight:400;}
.aisu-chat-body{flex:1;overflow-y:auto;background:#efeae2;}
.aisu-chat-row{display:flex;align-items:center;gap:10px;padding:10px 12px;border-bottom:1px solid #f1f5f9;background:#fff;cursor:pointer;}
.aisu-chat-row:hover{background:#f8fafc;}
.aisu-chat-av{width:40px;height:40px;border-radius:50%;background:#075E54;color:#fff;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:.9rem;flex-shrink:0;}
.aisu-chat-av.staff{background:#FF6F0F;}
.aisu-chat-av.sa{background:#075E54;}
.aisu-chat-rowmain{flex:1;min-width:0;}
.aisu-chat-rowname{font-weight:700;font-size:.82rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.aisu-chat-rowlast{font-size:.72rem;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.aisu-chat-rowmeta{text-align:right;flex-shrink:0;}
.aisu-chat-rowtime{font-size:.64rem;color:#94a3b8;}
.aisu-chat-rowunread{display:inline-block;margin-top:3px;min-width:18px;height:18px;line-height:18px;padding:0 5px;border-radius:999px;background:#25D366;color:#fff;font-size:.64rem;font-weight:800;}
.aisu-chat-empty{padding:28px 16px;text-align:center;color:#64748b;font-size:.78rem;background:#fff;}
.aisu-chat-msgs{padding:10px 10px 4px;display:flex;flex-direction:column;gap:5px;background:#efeae2;min-height:100%;}
.aisu-chat-bubble{max-width:82%;padding:6px 9px 4px;border-radius:8px;font-size:.8rem;line-height:1.38;white-space:pre-wrap;word-wrap:break-word;position:relative;box-shadow:0 1px 1px rgba(15,23,42,.08);}
.aisu-chat-bubble.mine{align-self:flex-end;background:#dcf8c6;border-top-right-radius:2px;}
.aisu-chat-bubble.theirs{align-self:flex-start;background:#fff;border-top-left-radius:2px;}
.aisu-chat-meta{font-size:.6rem;color:#667781;text-align:right;margin-top:2px;}
.aisu-chat-meta .tick{margin-left:3px;}
.aisu-chat-bubble.deleted{font-style:italic;color:#94a3b8;}
.aisu-chat-del{border:0;background:transparent;color:#94a3b8;font-size:.62rem;cursor:pointer;padding:0;margin-left:5px;}
.aisu-chat-foot{background:#f0f0f0;padding:7px 8px;display:flex;gap:6px;align-items:center;flex-shrink:0;border-top:1px solid #e2e8f0;}
.aisu-chat-foot input{flex:1;border:0;border-radius:999px;padding:9px 14px;font-size:.82rem;outline:none;background:#fff;}
.aisu-chat-foot button.send{border:0;background:#075E54;color:#fff;border-radius:50%;width:38px;height:38px;cursor:pointer;font-size:.95rem;flex-shrink:0;}
.aisu-chat-foot button.send:disabled{opacity:.5;cursor:default;}
.aisu-chat-foot button.att{border:0;background:transparent;color:#075E54;width:30px;height:38px;cursor:pointer;font-size:1.15rem;flex-shrink:0;padding:0;}
.aisu-chat-foot button.att:hover{background:rgba(7,94,84,.1);border-radius:50%;}
.aisu-chat-foot button.att.rec{color:#dc2626;}
.aisu-chat-attach{margin-top:4px;max-width:230px;}
.aisu-chat-attach img{max-width:100%;max-height:230px;border-radius:6px;display:block;cursor:zoom-in;border:1px solid rgba(15,23,42,.08);}
.aisu-chat-attach audio{max-width:100%;width:220px;height:38px;display:block;}
.aisu-chat-attach a.file{display:inline-flex;align-items:center;gap:6px;text-decoration:underline;color:#0f172a;font-size:.76rem;font-weight:600;}
.aisu-chat-notice{padding:8px 12px;background:#fff3cd;color:#7c5a00;font-size:.72rem;border-bottom:1px solid #ffe69c;flex-shrink:0;}
.aisu-chat-settings{background:#fff;padding:12px;font-size:.8rem;border-bottom:1px solid #e2e8f0;flex-shrink:0;}
.aisu-chat-switch{display:flex;align-items:center;justify-content:space-between;gap:10px;font-weight:600;}
.aisu-chat-settings .form-check-input{cursor:pointer;width:2.4em;height:1.3em;}
.aisu-chat-banner{padding:10px 12px;font-size:.78rem;background:#fff;border-bottom:1px solid #e2e8f0;flex-shrink:0;}
.aisu-chat-banner input{border:1px solid #cbd5e1;border-radius:8px;padding:6px 10px;font-size:.78rem;width:100%;}
.aisu-chat-chip{display:inline-block;padding:0 6px;border-radius:4px;border:1px solid #e2e8f0;background:#f8fafc;font-size:.6rem;color:#64748b;margin-left:4px;}
.aisu-chat-sender{font-size:.66rem;font-weight:700;color:#075E54;margin-bottom:2px;}
@media (max-width:576px){#aisu-chat-panel{right:8px;left:8px;width:auto;bottom:78px;height:calc(100vh - 96px);max-height:none;}}
`;
    document.head.appendChild(css);
  }

  function unreadTotal() {
    return state.threads.reduce(function (n, t) { return n + (Number(t.unread) || 0); }, 0)
      + state.groups.reduce(function (n, g) { return n + (Number(g.unread) || 0); }, 0);
  }

  // ── Notifications (desktop + sound) & message alerts ──
  const seenMsgIds = {};
  const baseTitle = document.title;
  function askNotifyPermission() {
    try {
      if ('Notification' in window && Notification.permission === 'default') Notification.requestPermission();
    } catch (e) {}
  }
  function beep() {
    try {
      const AC = window.AudioContext || window.webkitAudioContext;
      if (!AC) return;
      const ctx = new AC();
      const o = ctx.createOscillator();
      const g = ctx.createGain();
      o.type = 'sine'; o.frequency.value = 880;
      g.gain.value = 0.08;
      o.connect(g); g.connect(ctx.destination);
      o.start();
      setTimeout(function () { try { o.stop(); ctx.close(); } catch (e) {} }, 180);
    } catch (e) {}
  }
  function desktopNotify(title, body) {
    try {
      if ('Notification' in window && Notification.permission === 'granted') {
        const n = new Notification(title, { body: body || '', tag: 'aisu-chat' });
        n.onclick = function () { try { window.focus(); n.close(); } catch (e) {} };
      }
    } catch (e) {}
  }
  function alertNewMessages(msgs, title, notify) {
    if (!msgs || !msgs.length) return;
    let fresh = [];
    msgs.forEach(function (m) {
      if (!m || !m.id || seenMsgIds[m.id]) return;
      seenMsgIds[m.id] = 1;
      if (!m.mine && !m.deleted) fresh.push(m);
    });
    if (!fresh.length || notify === false) return;
    const last = fresh[fresh.length - 1];
    beep();
    desktopNotify(title || 'New AISU chat message', (last.sender_name ? (last.sender_name + ': ') : '') + (last.body || 'New attachment'));
  }
  function refreshTitleBadge() {
    const n = unreadTotal();
    try { document.title = n > 0 ? ('(' + (n > 99 ? '99+' : n) + ') ' + baseTitle) : baseTitle; } catch (e) {}
  }

  function setPolling() {
    if (state.timer) { clearInterval(state.timer); state.timer = null; }
    if (!token()) return;
    if (state.open && state.view === 'chat' && state.thread) {
      state.timer = setInterval(function () { if (!state.loading) loadMessages(true); }, 3000);
    } else if (state.open && state.view === 'groupchat' && state.group) {
      state.timer = setInterval(function () { if (!state.loading) loadGroupMessages(true); }, 3000);
    } else if (state.open && (state.view === 'list' || state.view === 'groups')) {
      state.timer = setInterval(function () { loadThreads(); loadGroups(); }, 4000);
    } else if (!state.open) {
      // Keep polling in the background so notifications arrive for new messages.
      state.timer = setInterval(function () { loadThreads(); loadGroups(); }, 8000);
    }
  }

  function loadConfig() {
    return api('/config').then(function (j) {
      if (j && j.success && j.data) state.cfg = j.data;
      render();
    }).catch(function () {});
  }

  function loadThreads() {
    return api('/threads').then(function (j) {
      if (j && j.success) {
        state.threads = j.data || [];
        renderLauncher();
        if (state.open && (state.view === 'list')) render();
      }
    }).catch(function () {});
  }

  function loadContacts(q) {
    return api('/contacts' + (q ? ('?q=' + encodeURIComponent(q)) : '')).then(function (j) {
      if (j && j.success) { state.contacts = j.data || []; if (state.open && state.view === 'new') render(); }
    }).catch(function () {});
  }

  function loadMessages(silent) {
    if (!state.thread) return Promise.resolve();
    state.loading = true;
    return api('/threads/' + encodeURIComponent(state.thread.id) + '/messages').then(function (j) {
      state.loading = false;
      if (j && j.success && j.data) {
        const grew = (j.data.messages || []).length !== state.messages.length;
        state.messages = j.data.messages || [];
        if (j.data.thread && j.data.thread.other) state.thread.other = j.data.thread.other;
        alertNewMessages(state.messages, 'New message from ' + ((state.thread.other && state.thread.other.name) || 'AISU'), !!silent);
        if (!silent || grew) { renderMessages(); }
        loadThreads();
      }
    }).catch(function () { state.loading = false; });
  }

  function openThread(t) {
    state.thread = { id: t.id, other: t.other };
    state.messages = [];
    state.view = 'chat';
    render();
    loadMessages(false);
    setPolling();
  }

  function openNewChat() {
    state.view = 'new';
    render();
    loadContacts('');
  }

  function openAdmin() {
    state.view = 'admin';
    render();
    api('/admin/threads').then(function (j) {
      if (j && j.success) { state.adminThreads = j.data || []; if (state.view === 'admin') render(); }
    }).catch(function () {});
    api('/admin/groups').then(function (j) {
      if (j && j.success) { state.adminGroups = j.data || []; if (state.view === 'admin') render(); }
    }).catch(function () {});
  }

  function loadGroups() {
    return api('/groups').then(function (j) {
      if (j && j.success) {
        state.groups = j.data || [];
        renderLauncher();
        if (state.open && (state.view === 'groups' || state.view === 'list')) render();
      }
    }).catch(function () {});
  }

  function openGroups() {
    state.view = 'groups';
    state.settingsOpen = false;
    state.group = null;
    render();
    loadGroups();
    setPolling();
  }

  function openGroup(g) {
    state.group = { key: g.key, name: g.name, kind: g.kind, type: g.type, group_id: g.group_id || '', member_count: g.member_count || 0 };
    state.groupMessages = [];
    state.view = 'groupchat';
    render();
    loadGroupMessages(false);
    setPolling();
  }

  function loadGroupMessages(silent) {
    if (!state.group) return Promise.resolve();
    state.loading = true;
    return api('/groups/messages?key=' + encodeURIComponent(state.group.key)).then(function (j) {
      state.loading = false;
      if (j && j.success && j.data) {
        const grew = (j.data.messages || []).length !== state.groupMessages.length;
        state.groupMessages = j.data.messages || [];
        if (j.data.group) {
          state.group.name = j.data.group.name || state.group.name;
          state.group.member_count = j.data.group.member_count || state.group.member_count;
          if (j.data.group.type) state.group.type = j.data.group.type;
        }
        alertNewMessages(state.groupMessages, 'New message in ' + (state.group.name || 'group'), !!silent);
        if (!silent || grew) renderGroupMessages();
        loadGroups();
      }
    }).catch(function () { state.loading = false; });
  }

  function loadGroupUsers(q) {
    return api('/group-users' + (q ? ('?q=' + encodeURIComponent(q)) : '')).then(function (j) {
      if (j && j.success) { state.groupUsers = j.data || []; if (state.open && state.view === 'newgroup') render(); }
    }).catch(function () {});
  }

  function openNewGroup() {
    state.view = 'newgroup';
    state.groupSelected = {};
    state.groupQuery = '';
    state.groupUserQuery = '';
    render();
    loadGroupUsers('');
  }

  function createGroup() {
    const nameEl = document.getElementById('aisu-group-name');
    const name = (nameEl && nameEl.value || '').trim();
    if (!name) { alert('Enter a group name.'); return; }
    const ids = Object.keys(state.groupSelected).filter(function (k) { return state.groupSelected[k]; });
    api('/groups', { method: 'POST', body: JSON.stringify({ name: name, member_ids: ids }) }).then(function (j) {
      if (j && j.success && j.data) {
        state.groupSelected = {};
        loadGroups();
        openGroup(j.data);
      } else alert((j && j.message) || 'Could not create group.');
    }).catch(function () {});
  }

  function backToList() {
    state.view = 'list';
    state.thread = null;
    state.group = null;
    loadThreads();
    loadGroups();
    render();
    setPolling();
  }

  function avatar(u) {
    const n = (u && u.name ? u.name : '?').trim();
    const cls = u && (u.role === 'super_admin' || u.is_founder) ? 'sa' : (u && u.role === 'org_member' ? 'staff' : '');
    return '<div class="aisu-chat-av ' + cls + '">' + esc(n.charAt(0).toUpperCase() || '?') + '</div>';
  }
  function roleChip(u) {
    if (!u) return '';
    if (u.is_founder) return '<span class="aisu-chat-chip">Founder</span>';
    if (u.role === 'super_admin') return '<span class="aisu-chat-chip">Super Admin</span>';
    if (u.role === 'org_member') return '<span class="aisu-chat-chip">' + esc(u.designation || 'AISU Staff') + '</span>';
    return '';
  }

  function renderLauncher() {
    const btn = document.getElementById('aisu-chat-launcher');
    if (!btn) return;
    if (!token()) { btn.style.display = 'none'; return; }
    btn.style.display = 'flex';
    const b = btn.querySelector('.aisu-chat-badge');
    const n = unreadTotal();
    if (b) { b.textContent = n > 99 ? '99+' : String(n); b.classList.toggle('show', n > 0); }
    if (state._lastUnread !== undefined && state._lastUnread !== null && n > state._lastUnread) {
      beep();
      desktopNotify('New AISU chat message', n + ' unread message(s). Open AISU Chat to read.');
    }
    state._lastUnread = n;
    refreshTitleBadge();
  }

  function headHtml(title, sub, opts) {
    opts = opts || {};
    return '<div class="aisu-chat-head">' +
      (opts.back ? '<button type="button" class="aisu-chat-back" data-act="back" title="Back"><i class="bi bi-arrow-left"></i></button>' : '<span style="width:22px;font-size:1.1rem;"><i class="bi bi-chat-dots-fill"></i></span>') +
      '<div class="aisu-chat-title">' + title + (sub ? '<div class="aisu-chat-sub">' + sub + '</div>' : '') + '</div>' +
      (opts.gear && state.cfg.can_manage ? '<button type="button" class="aisu-chat-iconbtn" data-act="settings" title="Chat control"><i class="bi bi-sliders"></i></button>' : '') +
      (opts.admin && state.cfg.can_manage ? '<button type="button" class="aisu-chat-iconbtn" data-act="admin" title="All chats & groups"><i class="bi bi-shield-lock"></i></button>' : '') +
      (state.view === 'list' ? '<button type="button" class="aisu-chat-iconbtn" data-act="groups" title="Groups"><i class="bi bi-people-fill"></i></button>' : '') +
      (state.view === 'list' ? '<button type="button" class="aisu-chat-iconbtn" data-act="new" title="New chat"><i class="bi bi-pencil-square"></i></button>' : '') +
      ((state.view === 'groups' || state.view === 'newgroup') && opts.newgroup ? '<button type="button" class="aisu-chat-iconbtn" data-act="newgroup" title="Create group"><i class="bi bi-plus-lg"></i></button>' : '') +
      '<button type="button" class="aisu-chat-iconbtn" data-act="close" title="Close"><i class="bi bi-x-lg"></i></button>' +
      '</div>';
  }

  function render() {
    const panel = document.getElementById('aisu-chat-panel');
    if (!panel) return;
    panel.classList.toggle('open', state.open);
    if (!state.open) { renderLauncher(); return; }
    let html = '';
    const disabledNote = !state.cfg.enabled && !state.cfg.can_manage
      ? '<div class="aisu-chat-notice"><i class="bi bi-pause-circle me-1"></i>Chat is turned OFF by Super Admin.</div>' : '';

    if (state.view === 'list') {
      const total = unreadTotal();
      html += headHtml('AISU Chat', total ? (total + ' unread') : 'All accounts', { admin: true, gear: true });
      if (state.view === 'list' && state.settingsOpen) html += settingsHtml();
      html += disabledNote;
      const rows = state.threads.map(function (t) {
        return '<div class="aisu-chat-row" data-thread="' + esc(t.id) + '">' + avatar(t.other) +
          '<div class="aisu-chat-rowmain"><div class="aisu-chat-rowname">' + esc(t.other.name || 'User') + roleChip(t.other) + '</div>' +
          '<div class="aisu-chat-rowlast">' + esc(t.last_message || 'Start chatting…') + '</div></div>' +
          '<div class="aisu-chat-rowmeta"><div class="aisu-chat-rowtime">' + esc(timeLabel(t.last_message_at)) + '</div>' +
          (t.unread ? '<span class="aisu-chat-rowunread">' + esc(t.unread) + '</span>' : '') + '</div></div>';
      }).join('');
      const gUnread = state.groups.reduce(function (n, g) { return n + (Number(g.unread) || 0); }, 0);
      const groupHint = (state.cfg.groups_enabled !== false || state.cfg.can_manage)
        ? '<div class="aisu-chat-row" data-act="groups" style="background:#f0fdf4;"><div class="aisu-chat-av" style="background:#128C7E;"><i class="bi bi-people-fill"></i></div><div class="aisu-chat-rowmain"><div class="aisu-chat-rowname">Groups</div><div class="aisu-chat-rowlast">' + state.groups.length + ' group(s) for you' + (gUnread ? (' · ' + gUnread + ' unread') : '') + '</div></div><div class="aisu-chat-rowmeta">' + (gUnread ? '<span class="aisu-chat-rowunread">' + esc(gUnread) + '</span>' : '') + '<i class="bi bi-chevron-right text-muted"></i></div></div>'
        : '';
      html += '<div class="aisu-chat-body">' + groupHint + (rows || '<div class="aisu-chat-empty">No direct chats yet. Click the pencil icon to message an organization member, or open Groups.</div>') + '</div>';
    } else if (state.view === 'new') {
      html += headHtml('New chat', 'Organization members', { back: true });
      html += '<div class="aisu-chat-banner"><input type="text" id="aisu-chat-search" placeholder="Search name, username, email or mobile…" value="' + esc(state.contactQuery || '') + '"></div>';
      html += disabledNote;
      if (!state.cfg.is_staff) html += '<div class="aisu-chat-notice">Direct chat is for messaging organization members. To talk to other members, use Groups.</div>';
      const rows = state.contacts.map(function (u) {
        return '<div class="aisu-chat-row" data-contact="' + esc(u.id) + '">' + avatar(u) +
          '<div class="aisu-chat-rowmain"><div class="aisu-chat-rowname">' + esc(u.name || 'User') + roleChip(u) + '</div>' +
          '<div class="aisu-chat-rowlast">' + (u.username ? ('@' + esc(u.username) + ' · ') : '') + esc(u.role === 'super_admin' ? 'Super Admin' : (u.role === 'org_member' ? (u.designation || 'AISU Staff') : (u.role || 'Member'))) + '</div></div></div>';
      }).join('');
      html += '<div class="aisu-chat-body">' + (rows || '<div class="aisu-chat-empty">No accounts found.</div>') + '</div>';
    } else if (state.view === 'groups') {
      const canCreate = state.cfg.can_manage || state.cfg.group_create !== false;
      html += headHtml('Groups', 'State, district, mandal, institute & teams', { back: true, newgroup: canCreate && state.cfg.groups_enabled !== false });
      html += disabledNote;
      if (state.cfg.groups_enabled === false && !state.cfg.can_manage) {
        html += '<div class="aisu-chat-notice"><i class="bi bi-pause-circle me-1"></i>Group chat is turned OFF by Super Admin.</div>';
      } else {
        const q = (state.groupQuery || '').toLowerCase();
        const list = state.groups.filter(function (g) { return !q || (g.name || '').toLowerCase().indexOf(q) >= 0; });
        const rows = list.map(function (g) {
          const chip = g.type === 'team' ? 'Team' : (g.kind === 'auto' ? 'Auto' : 'Custom');
          return '<div class="aisu-chat-row" data-group="' + esc(g.key) + '">' +
            '<div class="aisu-chat-av" style="background:' + (g.type === 'team' ? '#0ea5e9' : (g.kind === 'auto' ? '#128C7E' : '#7c3aed')) + ';"><i class="bi ' + (g.type === 'team' ? 'bi-people-fill' : (g.kind === 'auto' ? 'bi-diagram-3-fill' : 'bi-people-fill')) + '"></i></div>' +
            '<div class="aisu-chat-rowmain"><div class="aisu-chat-rowname">' + esc(g.name) + '<span class="aisu-chat-chip">' + chip + '</span></div>' +
            '<div class="aisu-chat-rowlast">' + esc(g.last_message || (g.member_count + ' member(s)')) + '</div></div>' +
            '<div class="aisu-chat-rowmeta"><div class="aisu-chat-rowtime">' + esc(timeLabel(g.last_message_at)) + '</div>' +
            (g.unread ? '<span class="aisu-chat-rowunread">' + esc(g.unread) + '</span>' : '') + '</div></div>';
        }).join('');
        html += '<div class="aisu-chat-banner"><input type="text" id="aisu-group-search" placeholder="Search groups…" value="' + esc(state.groupQuery || '') + '"></div>';
        html += '<div class="aisu-chat-body">' + (rows || '<div class="aisu-chat-empty">No groups yet.' + (canCreate ? ' Tap + to create a group.' : '') + '</div>') + '</div>';
      }
    } else if (state.view === 'newgroup') {
      html += headHtml('New group', 'Select members and name the group', { back: true });
      html += '<div class="aisu-chat-banner"><input type="text" id="aisu-group-name" placeholder="Group name (required)" value="' + esc(state.groupName || '') + '">' +
        '<input type="text" id="aisu-group-user-search" class="mt-2" placeholder="Search members by name, username or state…" value="' + esc(state.groupUserQuery || '') + '"></div>';
      const nSel = Object.keys(state.groupSelected).filter(function (k) { return state.groupSelected[k]; }).length;
      html += '<div style="padding:6px 12px;background:#fff;border-bottom:1px solid #e2e8f0;display:flex;justify-content:space-between;align-items:center;font-size:.75rem;"><span class="text-muted">' + nSel + ' member(s) selected</span><button type="button" class="btn btn-sm py-0 px-2" style="background:#25D366;color:#fff;border:0;font-size:.75rem;" data-act="create-group">Create Group</button></div>';
      const urows = state.groupUsers.map(function (u) {
        const checked = !!state.groupSelected[u.id];
        return '<div class="aisu-chat-row" data-group-user="' + esc(u.id) + '"><input type="checkbox" class="form-check-input me-1" ' + (checked ? 'checked' : '') + ' onclick="event.stopPropagation();">' + avatar(u) +
          '<div class="aisu-chat-rowmain"><div class="aisu-chat-rowname">' + esc(u.name || 'User') + '</div>' +
          '<div class="aisu-chat-rowlast">' + (u.username ? ('@' + esc(u.username) + ' · ') : '') + esc((u.designation || u.role || '') + (u.state ? (' · ' + u.state) : '')) + '</div></div></div>';
      }).join('');
      html += '<div class="aisu-chat-body">' + (urows || '<div class="aisu-chat-empty">No users found.</div>') + '</div>';
    } else if (state.view === 'groupchat' && state.group) {
      const g = state.group;
      const gkind = g.type === 'team' ? 'Team group' : (g.kind === 'auto' ? 'Auto group' : 'Custom group');
      html += headHtml(esc(g.name), gkind + ' · ' + g.member_count + ' member(s)', { back: true });
      html += '<div class="aisu-chat-body" id="aisu-chat-msgs"></div>';
      html += chatFootHtml('Message ' + esc(g.name));
    } else if (state.view === 'chat' && state.thread) {
      const o = state.thread.other || {};
      html += headHtml(esc(o.name || 'Chat') + roleChip(o), (o.username ? ('@' + esc(o.username) + ' · ') : '') + esc(o.role === 'org_member' ? (o.designation || 'AISU Staff') : (o.role || '')) + ' · <span style="color:#a7f3d0;">online</span>', { back: true });
      // messages rendered inside .aisu-chat-msgs
      html += '<div class="aisu-chat-body" id="aisu-chat-msgs"></div>';
      html += chatFootHtml('Type a message');
    } else if (state.view === 'admin') {
      html += headHtml('All chats', 'Super Admin / Founder control', { back: true });
      if (state.settingsOpen) html += settingsHtml();
      const rows = state.adminThreads.map(function (t) {
        return '<div class="aisu-chat-row">' +
          '<div class="aisu-chat-rowmain" data-admin-thread="' + esc(t.id) + '" style="cursor:pointer;">' +
          '<div class="aisu-chat-rowname">' + esc((t.user_a && t.user_a.name) || 'User') + ' &harr; ' + esc((t.user_b && t.user_b.name) || 'User') + '</div>' +
          '<div class="aisu-chat-rowlast">' + esc(t.last_message || '(no messages)') + '</div></div>' +
          '<div class="aisu-chat-rowmeta"><div class="aisu-chat-rowtime">' + esc(timeLabel(t.last_message_at)) + '</div>' +
          '<button type="button" class="aisu-chat-del" data-del-thread="' + esc(t.id) + '" title="Delete chat"><i class="bi bi-trash"></i></button></div></div>';
      }).join('');
      html += '<div class="aisu-chat-body"><div style="padding:8px 12px;font-size:.72rem;font-weight:700;color:#64748b;background:#f8fafc;border-bottom:1px solid #e2e8f0;">DIRECT CHATS</div>' + (rows || '<div class="aisu-chat-empty">No direct chats on the site yet.</div>');
      const grows = state.adminGroups.map(function (g) {
        return '<div class="aisu-chat-row">' +
          '<div class="aisu-chat-rowmain" data-admin-group="' + esc(g.key) + '" style="cursor:pointer;">' +
          '<div class="aisu-chat-rowname">' + esc(g.name) + '<span class="aisu-chat-chip">' + (g.kind === 'auto' ? 'Auto' : 'Custom') + '</span>' + (g.created_by_name ? ('<span class="aisu-chat-chip">by ' + esc(g.created_by_name) + '</span>') : '') + '</div>' +
          '<div class="aisu-chat-rowlast">' + esc(g.member_count + ' member(s) · ' + g.message_count + ' message(s)') + (g.last_message ? (' · ' + esc(g.last_message).slice(0, 60)) : '') + '</div></div>' +
          '<div class="aisu-chat-rowmeta">' +
          (g.message_count ? '<button type="button" class="aisu-chat-del" data-clear-group="' + esc(g.key) + '" title="Clear messages"><i class="bi bi-eraser"></i></button>' : '') +
          (g.kind === 'custom' ? '<button type="button" class="aisu-chat-del" data-del-group="' + esc(g.group_id) + '" title="Delete group"><i class="bi bi-trash"></i></button>' : '') +
          '</div></div>';
      }).join('');
      html += '<div style="padding:8px 12px;font-size:.72rem;font-weight:700;color:#64748b;background:#f8fafc;border-bottom:1px solid #e2e8f0;">GROUPS (' + state.adminGroups.length + ')</div>' + (grows || '<div class="aisu-chat-empty">No groups yet.</div>') + '</div>';
    }
    if (state.view === 'admin' && state.adminViewThread) {
      // read-only view of one thread for moderation
      const t = state.adminViewThread;
      html = headHtml('Chat review', 'Super Admin / Founder view', { back: true });
      html += '<div class="aisu-chat-body" style="padding:10px;"><div class="aisu-chat-msgs">' +
        (state.adminMessages.map(function (m) {
          return '<div class="aisu-chat-bubble ' + (m.sender_id === t.user_a.id ? 'theirs' : 'mine') + '">' +
            (m.deleted ? '<i>Message deleted</i>' : ((m.body ? '<div>' + esc(m.body) + '</div>' : '') + attHtml(m))) +
            '<div class="aisu-chat-meta">' + (m.deleted ? '' : '<button type="button" class="aisu-chat-del" data-del-msg="' + esc(m.id) + '" title="Delete message"><i class="bi bi-trash"></i></button>') + esc(timeLabel(m.created_at)) + '</div></div>';
        }).join('') || '<div class="aisu-chat-empty">No messages.</div>') + '</div></div>';
    }
    panel.innerHTML = html;
    bindPanel();
    if (state.view === 'chat') renderMessages();
    if (state.view === 'groupchat') renderGroupMessages();
  }

  function settingsHtml() {
    return '<div class="aisu-chat-settings"><label class="aisu-chat-switch mb-0">' +
      '<span>Chat enabled for all accounts</span>' +
      '<input class="form-check-input" type="checkbox" id="aisu-chat-toggle"' + (state.cfg.enabled ? ' checked' : '') + '></label>' +
      '<label class="aisu-chat-switch mb-0 mt-2">' +
      '<span>Group chat enabled</span>' +
      '<input class="form-check-input" type="checkbox" id="aisu-chat-groups-toggle"' + (state.cfg.groups_enabled !== false ? ' checked' : '') + '></label>' +
      '<label class="aisu-chat-switch mb-0 mt-2">' +
      '<span>Members can create groups</span>' +
      '<input class="form-check-input" type="checkbox" id="aisu-chat-groupcreate-toggle"' + (state.cfg.group_create !== false ? ' checked' : '') + '></label>' +
      '<div class="small text-muted mt-1">When OFF, only Super Admin / Founder can chat or create groups. All chats and groups can be reviewed from the shield icon.</div></div>';
  }

  function attHtml(m) {
    if (!m || !m.attachment_url) return '';
    const u = esc(m.attachment_url), n = esc(m.attachment_name || 'Attachment'), t = m.attachment_type || 'file';
    if (t === 'image') {
      return '<div class="aisu-chat-attach"><a href="' + u + '" target="_blank" rel="noopener"><img src="' + u + '" alt="' + n + '" loading="lazy"></a></div>';
    }
    if (t === 'audio') {
      return '<div class="aisu-chat-attach"><audio controls preload="metadata" src="' + u + '"></audio><a class="small" href="' + u + '" target="_blank" rel="noopener" style="font-size:.65rem;">' + n + '</a></div>';
    }
    return '<div class="aisu-chat-attach"><a class="file" href="' + u + '" target="_blank" rel="noopener"><i class="bi bi-paperclip"></i> ' + n + '</a></div>';
  }

  function renderGroupMessages() {
    const wrap = document.getElementById('aisu-chat-msgs');
    if (!wrap) return;
    if (!state.groupMessages.length) {
      wrap.innerHTML = '<div class="aisu-chat-msgs"><div class="aisu-chat-empty" style="border-radius:8px;">No messages yet. Start the conversation!</div></div>';
      return;
    }
    wrap.innerHTML = '<div class="aisu-chat-msgs">' + state.groupMessages.map(function (m) {
      return '<div class="aisu-chat-bubble ' + (m.mine ? 'mine' : 'theirs') + (m.deleted ? ' deleted' : '') + '">' +
        (!m.mine && !m.deleted ? '<div class="aisu-chat-sender">' + esc(m.sender_name || 'Member') + (m.sender_username ? (' <span style="font-weight:400;color:#94a3b8;">@' + esc(m.sender_username) + '</span>') : '') + '</div>' : '') +
        (m.deleted ? '<i>This message was deleted</i>' : ((m.body ? '<div>' + esc(m.body) + '</div>' : '') + attHtml(m))) +
        '<div class="aisu-chat-meta">' +
        (m.deleted ? '' : '<button type="button" class="aisu-chat-del" data-del-group-msg="' + esc(m.id) + '" title="Delete message"><i class="bi bi-trash"></i></button>') +
        esc(timeLabel(m.created_at)) +
        '</div></div>';
    }).join('') + '</div>';
    wrap.scrollTop = wrap.scrollHeight;
    bindPanel();
  }

  function renderMessages() {
    const wrap = document.getElementById('aisu-chat-msgs');
    if (!wrap) return;
    const body = wrap;
    if (!state.messages.length) {
      body.innerHTML = '<div class="aisu-chat-msgs"><div class="aisu-chat-empty" style="border-radius:8px;">No messages yet. Say hello!</div></div>';
      return;
    }
    body.innerHTML = '<div class="aisu-chat-msgs">' + state.messages.map(function (m) {
      return '<div class="aisu-chat-bubble ' + (m.mine ? 'mine' : 'theirs') + (m.deleted ? ' deleted' : '') + '">' +
        (m.deleted ? '<i>This message was deleted</i>' : ((m.body ? '<div>' + esc(m.body) + '</div>' : '') + attHtml(m))) +
        '<div class="aisu-chat-meta">' +
        (m.deleted ? '' : '<button type="button" class="aisu-chat-del" data-del-msg="' + esc(m.id) + '" title="Delete message"><i class="bi bi-trash"></i></button>') +
        esc(timeLabel(m.created_at)) +
        (m.mine && !m.deleted ? '<span class="tick" style="color:' + (m.read ? '#53bdeb' : '#667781') + ';">' + (m.read ? '✓✓' : '✓') + '</span>' : '') +
        '</div></div>';
    }).join('') + '</div>';
    body.scrollTop = body.scrollHeight;
    bindPanel();
  }

  function sendPayload(text, attachment) {
    if (!state.cfg.enabled && !state.cfg.can_manage) return;
    const payload = { body: text || '' };
    if (attachment) payload.attachment = attachment;
    if (state.view === 'groupchat' && state.group) {
      payload.key = state.group.key;
      api('/groups/messages', { method: 'POST', body: JSON.stringify(payload) })
        .then(function (j) {
          if (j && j.success) loadGroupMessages(true);
          else alert(j && j.message ? j.message : 'Message not sent.');
        }).catch(function () { alert('Message not sent. Please check your connection.'); });
      return;
    }
    if (!state.thread) return;
    api('/threads/' + encodeURIComponent(state.thread.id) + '/messages', { method: 'POST', body: JSON.stringify(payload) })
      .then(function (j) {
        if (j && j.success) loadMessages(true);
        else { alert(j && j.message ? j.message : 'Message not sent.'); }
      }).catch(function () { alert('Message not sent. Please check your connection.'); });
  }

  function sendMessage() {
    const inp = document.getElementById('aisu-chat-input');
    if (!inp) return;
    const text = inp.value.trim();
    if (!text) return;
    if (!state.cfg.enabled && !state.cfg.can_manage) return;
    inp.value = '';
    sendPayload(text, null);
  }

  function uploadChatFile(file) {
    const fd = new FormData();
    fd.append('file', file, file.name || ('chat-' + Date.now()));
    return fetch(API + '/upload', {
      method: 'POST',
      headers: { 'Authorization': 'Bearer ' + token() },
      body: fd
    }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j || !j.success || !j.data) throw new Error((j && j.message) || 'Upload failed.');
      return j.data;
    });
  }

  function sendAttachmentFile(file) {
    if (!file) return;
    if (!state.cfg.enabled && !state.cfg.can_manage) { alert('Chat is turned OFF by Super Admin.'); return; }
    const inp = document.getElementById('aisu-chat-input');
    const caption = inp ? inp.value.trim() : '';
    uploadChatFile(file).then(function (att) {
      if (inp) inp.value = '';
      sendPayload(caption, { url: att.url, type: att.type, name: att.name });
    }).catch(function (err) {
      alert((err && err.message) || 'Upload failed.');
    });
  }

  function toggleVoiceRecording() {
    if (state.recording && state.mediaRecorder) {
      try { state.mediaRecorder.stop(); } catch (e) {}
      return;
    }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || typeof MediaRecorder === 'undefined') {
      alert('Voice recording is not supported in this browser. Please use a modern browser.');
      return;
    }
    navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
      const mimes = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/ogg;codecs=opus'];
      const mime = mimes.find(function (m) { return MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(m); }) || '';
      let mr;
      try { mr = mime ? new MediaRecorder(stream, { mimeType: mime }) : new MediaRecorder(stream); } catch (e) { mr = new MediaRecorder(stream); }
      state.mediaRecorder = mr;
      state.recChunks = [];
      state.recStream = stream;
      state.recording = true;
      const vbtn = document.querySelector('#aisu-chat-panel [data-act="voice"]');
      if (vbtn) { vbtn.classList.add('rec'); vbtn.innerHTML = '<i class="bi bi-stop-circle-fill"></i>'; vbtn.title = 'Stop and send voice message'; }
      mr.ondataavailable = function (e) { if (e.data && e.data.size) state.recChunks.push(e.data); };
      mr.onstop = function () {
        state.recording = false;
        const bt = document.querySelector('#aisu-chat-panel [data-act="voice"]');
        if (bt) { bt.classList.remove('rec'); bt.innerHTML = '<i class="bi bi-mic"></i>'; bt.title = 'Record voice message'; }
        try { state.recStream.getTracks().forEach(function (t) { t.stop(); }); } catch (e) {}
        const blob = new Blob(state.recChunks, { type: (mr.mimeType || 'audio/webm') });
        state.recChunks = [];
        state.mediaRecorder = null;
        state.recStream = null;
        if (!blob.size) { alert('No audio recorded.'); return; }
        const ext = (blob.type.indexOf('mp4') >= 0) ? 'm4a' : ((blob.type.indexOf('ogg') >= 0) ? 'ogg' : 'webm');
        sendAttachmentFile(new File([blob], 'voice-' + Date.now() + '.' + ext, { type: blob.type || 'audio/webm' }));
      };
      mr.start();
    }).catch(function (err) {
      alert('Microphone permission is required to record a voice message.');
    });
  }

  function chatFootHtml(placeholder) {
    const disabled = (!state.cfg.enabled && !state.cfg.can_manage) ? ' disabled' : '';
    return '<div class="aisu-chat-foot">' +
      '<button type="button" class="att" data-act="pick-photo" title="Send photo"><i class="bi bi-image"></i></button>' +
      '<button type="button" class="att" data-act="pick-file" title="Send file"><i class="bi bi-paperclip"></i></button>' +
      '<input type="file" id="aisu-chat-photo-input" accept="image/*" style="display:none"' + disabled + '>' +
      '<input type="file" id="aisu-chat-file-input" style="display:none"' + disabled + '>' +
      '<input type="text" id="aisu-chat-input" placeholder="' + placeholder + '" maxlength="4000" autocomplete="off">' +
      '<button type="button" class="att' + (state.recording ? ' rec' : '') + '" data-act="voice" title="' + (state.recording ? 'Stop and send voice message' : 'Record voice message') + '"><i class="bi ' + (state.recording ? 'bi-stop-circle-fill' : 'bi-mic') + '"></i></button>' +
      '<button type="button" class="send" data-act="send" title="Send"' + disabled + '><i class="bi bi-send-fill"></i></button></div>';
  }

  function bindPanel() {
    const panel = document.getElementById('aisu-chat-panel');
    if (!panel) return;
    panel.querySelectorAll('[data-act]').forEach(function (el) {
      el.onclick = function (e) {
        e.stopPropagation();
        const a = el.getAttribute('data-act');
        if (a === 'close') { state.open = false; state.settingsOpen = false; render(); setPolling(); }
        else if (a === 'back') {
          if (state.view === 'admin' && state.adminViewThread) { state.adminViewThread = null; render(); return; }
          if (state.view === 'admin' && state.settingsOpen) { state.settingsOpen = false; render(); return; }
          if (state.view === 'groupchat' || state.view === 'newgroup') { openGroups(); return; }
          state.settingsOpen = false; backToList();
        }
        else if (a === 'new') openNewChat();
        else if (a === 'groups') openGroups();
        else if (a === 'newgroup') openNewGroup();
        else if (a === 'create-group') createGroup();
        else if (a === 'settings') { state.settingsOpen = !state.settingsOpen; render(); }
        else if (a === 'admin') { state.adminViewThread = null; openAdmin(); }
        else if (a === 'send') sendMessage();
        else if (a === 'pick-photo') { const pi = document.getElementById('aisu-chat-photo-input'); if (pi) pi.click(); }
        else if (a === 'pick-file') { const fi = document.getElementById('aisu-chat-file-input'); if (fi) fi.click(); }
        else if (a === 'voice') toggleVoiceRecording();
      };
    });
    const photoInput = document.getElementById('aisu-chat-photo-input');
    if (photoInput) photoInput.onchange = function () {
      const f = photoInput.files && photoInput.files[0];
      photoInput.value = '';
      if (f) sendAttachmentFile(f);
    };
    const fileInput = document.getElementById('aisu-chat-file-input');
    if (fileInput) fileInput.onchange = function () {
      const f = fileInput.files && fileInput.files[0];
      fileInput.value = '';
      if (f) sendAttachmentFile(f);
    };
    const chatInput = document.getElementById('aisu-chat-input');
    if (chatInput) chatInput.onkeydown = function (e) {
      if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendMessage(); }
    };
    panel.querySelectorAll('[data-group]').forEach(function (el) {
      el.onclick = function () {
        const key = el.getAttribute('data-group');
        const g = state.groups.find(function (x) { return x.key === key; });
        if (g) openGroup(g);
      };
    });
    panel.querySelectorAll('[data-group-user]').forEach(function (el) {
      el.onclick = function () {
        const uid = el.getAttribute('data-group-user');
        state.groupSelected[uid] = !state.groupSelected[uid];
        render();
      };
    });
    panel.querySelectorAll('[data-del-group-msg]').forEach(function (el) {
      el.onclick = function (e) {
        e.stopPropagation();
        askConfirm('Delete this message?').then(function (yes) {
          if (!yes) return;
          api('/group-messages/' + encodeURIComponent(el.getAttribute('data-del-group-msg')) + '/delete', { method: 'POST' }).then(function () { loadGroupMessages(false); });
        });
      };
    });
    panel.querySelectorAll('[data-admin-group]').forEach(function (el) {
      el.onclick = function () {
        const key = el.getAttribute('data-admin-group');
        const g = state.adminGroups.find(function (x) { return x.key === key; });
        if (g) openGroup(g);
      };
    });
    panel.querySelectorAll('[data-clear-group]').forEach(function (el) {
      el.onclick = function (e) {
        e.stopPropagation();
        askConfirm('Clear all messages in this group?').then(function (yes) {
          if (!yes) return;
          api('/admin/groups/clear', { method: 'POST', body: JSON.stringify({ key: el.getAttribute('data-clear-group') }) }).then(function () { openAdmin(); loadGroups(); });
        });
      };
    });
    panel.querySelectorAll('[data-del-group]').forEach(function (el) {
      el.onclick = function (e) {
        e.stopPropagation();
        askConfirm('Delete this group and all its messages? This cannot be undone.').then(function (yes) {
          if (!yes) return;
          api('/groups/' + encodeURIComponent(el.getAttribute('data-del-group')), { method: 'DELETE' }).then(function () { openAdmin(); loadGroups(); });
        });
      };
    });
    const gSearch = document.getElementById('aisu-group-search');
    if (gSearch) {
      gSearch.oninput = function () { state.groupQuery = gSearch.value; render(); const el = document.getElementById('aisu-group-search'); if (el) { el.focus(); el.setSelectionRange(el.value.length, el.value.length); } };
    }
    const gName = document.getElementById('aisu-group-name');
    if (gName) gName.oninput = function () { state.groupName = gName.value; };
    const guSearch = document.getElementById('aisu-group-user-search');
    if (guSearch) {
      let gtmr = null;
      guSearch.oninput = function () {
        state.groupUserQuery = guSearch.value;
        clearTimeout(gtmr);
        gtmr = setTimeout(function () { loadGroupUsers(guSearch.value.trim()); }, 300);
      };
    }
    panel.querySelectorAll('[data-thread]').forEach(function (el) {
      el.onclick = function () {
        const id = el.getAttribute('data-thread');
        const t = state.threads.find(function (x) { return x.id === id; });
        if (t) { state.settingsOpen = false; openThread(t); }
      };
    });
    panel.querySelectorAll('[data-contact]').forEach(function (el) {
      el.onclick = function () {
        const uid = el.getAttribute('data-contact');
        api('/threads', { method: 'POST', body: JSON.stringify({ user_id: uid }) }).then(function (j) {
          if (j && j.success && j.data) { state.settingsOpen = false; openThread(j.data); }
          else alert((j && j.message) || 'Could not open chat.');
        }).catch(function () {});
      };
    });
    panel.querySelectorAll('[data-admin-thread]').forEach(function (el) {
      el.onclick = function () {
        const id = el.getAttribute('data-admin-thread');
        const t = state.adminThreads.find(function (x) { return x.id === id; });
        if (!t) return;
        api('/threads/' + encodeURIComponent(id) + '/messages').then(function (j) {
          if (j && j.success && j.data) {
            state.adminViewThread = t;
            state.adminMessages = j.data.messages || [];
            render();
          }
        });
      };
    });
    panel.querySelectorAll('[data-del-thread]').forEach(function (el) {
      el.onclick = function (e) {
        e.stopPropagation();
        askConfirm('Delete this chat and all its messages? This cannot be undone.').then(function (yes) {
          if (!yes) return;
          api('/admin/threads/' + encodeURIComponent(el.getAttribute('data-del-thread')), { method: 'DELETE' }).then(function () { openAdmin(); loadThreads(); });
        });
      };
    });
    panel.querySelectorAll('[data-del-msg]').forEach(function (el) {
      el.onclick = function (e) {
        e.stopPropagation();
        askConfirm('Delete this message?').then(function (yes) {
          if (!yes) return;
          api('/messages/' + encodeURIComponent(el.getAttribute('data-del-msg')) + '/delete', { method: 'POST' }).then(function () {
            if (state.adminViewThread) {
              const id = state.adminViewThread.id;
              api('/threads/' + encodeURIComponent(id) + '/messages').then(function (j) { if (j && j.success) { state.adminMessages = j.data.messages || []; render(); } });
            } else {
              loadMessages(false);
            }
          });
        });
      };
    });
    const search = document.getElementById('aisu-chat-search');
    if (search) {
      let tmr = null;
      search.oninput = function () {
        state.contactQuery = search.value;
        clearTimeout(tmr);
        tmr = setTimeout(function () { loadContacts(search.value.trim()); }, 300);
      };
    }
    const toggle = document.getElementById('aisu-chat-toggle');
    if (toggle) {
      toggle.onchange = function () {
        api('/config', { method: 'POST', body: JSON.stringify({ enabled: toggle.checked }) }).then(function (j) {
          if (j && j.success) { state.cfg.enabled = !!j.data.enabled; render(); } else { toggle.checked = !toggle.checked; alert((j && j.message) || 'Could not update.'); }
        });
      };
    }
    const gToggle = document.getElementById('aisu-chat-groups-toggle');
    if (gToggle) {
      gToggle.onchange = function () {
        api('/config', { method: 'POST', body: JSON.stringify({ groups_enabled: gToggle.checked }) }).then(function (j) {
          if (j && j.success) { state.cfg.groups_enabled = !!j.data.groups_enabled; render(); } else { gToggle.checked = !gToggle.checked; alert((j && j.message) || 'Could not update.'); }
        });
      };
    }
    const gcToggle = document.getElementById('aisu-chat-groupcreate-toggle');
    if (gcToggle) {
      gcToggle.onchange = function () {
        api('/config', { method: 'POST', body: JSON.stringify({ group_create: gcToggle.checked }) }).then(function (j) {
          if (j && j.success) { state.cfg.group_create = !!j.data.group_create; render(); } else { gcToggle.checked = !gcToggle.checked; alert((j && j.message) || 'Could not update.'); }
        });
      };
    }
    const inp = document.getElementById('aisu-chat-input');
    if (inp) {
      inp.onkeydown = function (e) { if (e.key === 'Enter') { e.preventDefault(); sendMessage(); } };
      inp.focus();
    }
  }

  function open() {
    if (!token()) return;
    if (!document.getElementById('aisu-chat-launcher')) mount();
    askNotifyPermission();
    state.open = true;
    state.view = 'list';
    state.settingsOpen = false;
    render();
    loadConfig();
    loadThreads();
    loadGroups();
    setPolling();
  }
  window.AISUChat = { open: open };

  function mount() {
    if (!token()) {
      // Pages that sign in without a reload: try again until the login token exists.
      setTimeout(mount, 1200);
      return;
    }
    injectStyles();
    if (document.getElementById('aisu-chat-launcher')) return;
    const btn = document.createElement('button');
    btn.id = 'aisu-chat-launcher';
    btn.type = 'button';
    btn.title = 'AISU Chat';
    btn.innerHTML = '<i class="bi bi-whatsapp"></i><span class="aisu-chat-badge">0</span>';
    btn.onclick = function (e) {
      e.stopPropagation();
      if (!state.open) askNotifyPermission();
      state.open = !state.open;
      state.view = 'list';
      state.settingsOpen = false;
      render();
      if (state.open) { loadConfig(); loadThreads(); loadGroups(); }
      setPolling();
    };
    const panel = document.createElement('div');
    panel.id = 'aisu-chat-panel';
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-label', 'AISU Chat');
    panel.addEventListener('click', function (e) { e.stopPropagation(); });
    document.body.appendChild(btn);
    document.body.appendChild(panel);
    renderLauncher();
    loadConfig();
    loadThreads();
    loadGroups();
    setPolling();
    try {
      const sp = new URLSearchParams(location.search);
      if (sp.get('openChat') === '1') setTimeout(open, 400);
    } catch (e) {}
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount);
  else mount();
})();
