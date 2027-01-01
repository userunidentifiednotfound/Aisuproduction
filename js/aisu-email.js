/* =============================================================
   aisu-email.js — AISU Email Center UI (shared)
   Used by admin.html (super admin) and org_members.html (org member).
   Super admin: compose/send, approvals, senders, limits, analytics.
   Org member: compose and request approval; see own campaign status.
   ============================================================= */
(function () {
  'use strict';
  var API_BASE = '/backend-php/api';
  var state = {
    mode: 'admin',
    options: { events: [], competitions: [], states: [], designations: [], levels: [] },
    overview: null,
    campaignsPage: 1,
    logsPage: 1,
    detailId: '',
    detailPage: 1,
    editingSenderId: '',
    inited: false,
    busy: false
  };

  function esc(s) {
    return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (m) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m];
    });
  }
  function $(id) { return document.getElementById(id); }
  function val(id) { var el = $(id); return el ? el.value : ''; }
  function isAdmin() { return state.mode === 'admin'; }

  async function api(path, opts) {
    opts = opts || {};
    var token = localStorage.getItem('aisu_token') || '';
    var headers = Object.assign({ 'Authorization': 'Bearer ' + token }, opts.headers || {});
    var isForm = (typeof FormData !== 'undefined') && (opts.body instanceof FormData);
    if (opts.body && !isForm && !headers['Content-Type']) headers['Content-Type'] = 'application/json';
    var res;
    try {
      res = await fetch(API_BASE + path, { method: opts.method || 'GET', headers: headers, body: opts.body });
    } catch (e) {
      return { success: false, message: 'Network error. Check that the server is running.' };
    }
    var json = null;
    try { json = await res.json(); } catch (e) { json = null; }
    if (!json) return { success: false, message: 'Server returned an invalid response (' + res.status + ').' };
    return json;
  }
  function toast(msg, type) {
    var box = $('ec-msg');
    if (box) {
      box.className = 'small mt-2 ' + (type === 'error' ? 'text-danger' : (type === 'success' ? 'text-success' : 'text-muted'));
      box.textContent = msg || '';
    }
    if (window.showToast) { try { window.showToast(msg, type || 'info'); } catch (e) {} }
  }
  function fmtOpts(list) {
    return list.map(function (o) { return '<option value="' + esc(o[0]) + '">' + esc(o[1]) + '</option>'; }).join('');
  }

  function shellHtml() {
    var admin = isAdmin();
    return '' +
      '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">' +
        '<div>' +
          '<h6 class="fw-700 mb-1"><i class="bi bi-envelope-at me-2" style="color:var(--primary);"></i>Email Center</h6>' +
          '<p class="small text-muted mb-0">' + (admin
            ? 'Send one-time emails to groups or custom addresses. Daily limits: 500 total (including automatic mails) and 400 through this panel. Extra mails are scheduled for the next days. Sender accounts and failed mail details are shown below.'
            : 'Compose an email to members, participants, colleges or custom addresses. Organization member emails need Super Admin approval. You can track the status here.') + '</p>' +
        '</div>' +
        '<div class="d-flex gap-2">' +
          (admin ? '<button type="button" class="btn btn-sm fw-600" style="background:#0f172a;color:#fff;border:0;border-radius:8px;" onclick="EmailCenter.processQueue(false)"><i class="bi bi-play-fill me-1"></i>Process Queue Now</button>' : '') +
          '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="EmailCenter.refreshAll()"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>' +
        '</div>' +
      '</div>' +
      '<div id="ec-alerts"></div>' +
      '<div class="row g-2 mb-3" id="ec-stat-cards"></div>' +
      '<ul class="nav nav-tabs mb-3" id="ec-tabs">' +
        '<li class="nav-item"><button type="button" class="nav-link active" data-ectab="compose"><i class="bi bi-pencil-square me-1"></i>Compose / Send</button></li>' +
        '<li class="nav-item"><button type="button" class="nav-link" data-ectab="campaigns"><i class="bi bi-list-check me-1"></i>' + (admin ? 'Campaigns & Approvals' : 'My Campaigns & Status') + '</button></li>' +
        (admin ? '<li class="nav-item"><button type="button" class="nav-link" data-ectab="senders"><i class="bi bi-at me-1"></i>Senders & Limits</button></li>' : '') +
        (admin ? '<li class="nav-item"><button type="button" class="nav-link" data-ectab="logs"><i class="bi bi-bar-chart-line me-1"></i>Logs & Analytics</button></li>' : '') +
      '</ul>' +

      // ── COMPOSE TAB ──
      '<div class="ec-tab" id="ec-tab-compose">' +
        '<div class="form-card mb-3">' +
          '<div class="row g-2">' +
            '<div class="col-md-8"><label class="form-label small fw-600">Subject *</label><input type="text" class="form-control form-control-sm" id="ec-subject" maxlength="200" placeholder="e.g. AISU National Quiz — Important Update"></div>' +
            '<div class="col-md-4"><label class="form-label small fw-600">Mail Type *</label><select class="form-select form-select-sm" id="ec-format" onchange="EmailCenter.onFormatChange()">' +
              '<option value="html">HTML Mail (images, colours, formatting)</option><option value="text">Plain Text Mail</option></select></div>' +
            '<div class="col-md-4"><label class="form-label small fw-600">Send From (Sender Account)</label><select class="form-select form-select-sm" id="ec-sender"></select></div>' +
            '<div class="col-md-4"><label class="form-label small fw-600">Reply-To Email (optional)</label><input type="email" class="form-control form-control-sm" id="ec-reply" placeholder="reply@example.com"></div>' +
            '<div class="col-md-2"><label class="form-label small fw-600">CC (optional)</label><input type="text" class="form-control form-control-sm" id="ec-cc" placeholder="a@x.com, b@x.com"></div>' +
            '<div class="col-md-2"><label class="form-label small fw-600">Tag / Label</label><input type="text" class="form-control form-control-sm" id="ec-tag" maxlength="64" placeholder="e.g. quiz-2026"></div>' +
          '</div>' +
        '</div>' +

        '<div class="form-card mb-3">' +
          '<h6 class="fw-700 mb-2"><i class="bi bi-people me-2" style="color:var(--primary);"></i>Recipients</h6>' +
          '<div class="row g-2">' +
            '<div class="col-md-6"><label class="form-label small fw-600">Send To *</label><select class="form-select form-select-sm" id="ec-audience" onchange="EmailCenter.onAudienceChange()">' +
              '<option value="custom">Custom email addresses (type any email ID)</option>' +
              '<option value="event_participants">Event participants / earlier participants of an event or competition</option>' +
              '<option value="old_participants">All old participants (all past events)</option>' +
              '<option value="colleges">Colleges / Institutions</option>' +
              '<option value="primary_members">Primary members</option>' +
              '<option value="student_members">Student members</option>' +
              '<option value="all_members">All approved members (primary + student)</option>' +
              '<option value="org_members">Organization members (level / designation / jurisdiction)</option>' +
              '<option value="general_users">General users (free accounts)</option>' +
              '<option value="newsletter">Newsletter subscribers</option>' +
            '</select></div>' +
            '<div class="col-md-6 d-flex align-items-end gap-2">' +
              '<button type="button" class="btn btn-sm btn-outline-primary" onclick="EmailCenter.checkAudience()"><i class="bi bi-search me-1"></i>Check Recipient Count</button>' +
              '<span class="small text-muted" id="ec-audience-count"></span>' +
            '</div>' +
            '<div class="col-12 d-none" id="ec-custom-wrap"><label class="form-label small fw-600">Email IDs * <span class="fw-normal text-muted">(one per line or comma separated. You can write: Name &lt;email@example.com&gt;)</span></label><textarea class="form-control form-control-sm" id="ec-custom-emails" rows="3" placeholder="one@example.com, two@example.com"></textarea></div>' +
            '<div class="col-md-6 d-none" id="ec-event-wrap"><label class="form-label small fw-600">Event</label><select class="form-select form-select-sm" id="ec-event" onchange="EmailCenter.onEventChange()"></select></div>' +
            '<div class="col-md-6 d-none" id="ec-comp-wrap"><label class="form-label small fw-600">Competition (optional)</label><select class="form-select form-select-sm" id="ec-comp"><option value="">All competitions in the selected event</option></select></div>' +
            '<div class="col-md-4 d-none ec-juri-wrap"><label class="form-label small fw-600">State / UT (optional)</label><input type="text" class="form-control form-control-sm" id="ec-state" list="ec-state-list" placeholder="All states"><datalist id="ec-state-list"></datalist></div>' +
            '<div class="col-md-4 d-none ec-juri-wrap"><label class="form-label small fw-600">District (optional)</label><input type="text" class="form-control form-control-sm" id="ec-district" placeholder="All districts"></div>' +
            '<div class="col-md-4 d-none" id="ec-status-wrap"><label class="form-label small fw-600">Status</label><select class="form-select form-select-sm" id="ec-status"></select></div>' +
            '<div class="col-md-4 d-none" id="ec-level-wrap"><label class="form-label small fw-600">Organization Level</label><select class="form-select form-select-sm" id="ec-level"><option value="">All levels</option><option value="national">National</option><option value="state">State</option><option value="district">District</option><option value="mandal">Mandal</option><option value="institutional">Institutional</option></select></div>' +
            '<div class="col-md-4 d-none" id="ec-desig-wrap"><label class="form-label small fw-600">Designation (optional)</label><input type="text" class="form-control form-control-sm" id="ec-designation" list="ec-desig-list" placeholder="All designations"><datalist id="ec-desig-list"></datalist></div>' +
          '</div>' +
        '</div>' +

        '<div class="form-card mb-3">' +
          '<h6 class="fw-700 mb-2"><i class="bi bi-chat-square-text me-2" style="color:var(--primary);"></i>Mail Content</h6>' +
          '<div id="ec-html-wrap">' +
            '<label class="form-label small fw-600">HTML Content * <span class="fw-normal text-muted">(add images, text sizes, colours, links and layout like an HTML email)</span></label>' +
            '<textarea class="form-control" id="ec-body-html" rows="10" placeholder="Write your email content..."></textarea>' +
          '</div>' +
          '<div id="ec-text-wrap" class="d-none">' +
            '<label class="form-label small fw-600">Plain Text Content *</label>' +
            '<textarea class="form-control form-control-sm" id="ec-body-text" rows="9" placeholder="Write your plain text email..."></textarea>' +
          '</div>' +
          '<div class="alert alert-light border small mt-3 mb-0">' +
            '<div class="fw-700 mb-1"><i class="bi bi-braces me-1" style="color:var(--primary);"></i>Personalization placeholders</div>' +
            '<div class="d-flex flex-wrap gap-1 mb-1">' +
              ['{name}','{firstname}','{userid}','{email}','{mobile}','{role}','{state}','{district}','{institution}'].map(function (p) {
                return '<button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2" style="font-size:.74rem;" onclick="EmailCenter.insertPlaceholder(\'' + p + '\')"><code>' + p + '</code></button>';
              }).join('') +
            '</div>' +
            '<div class="text-muted">Placeholders are replaced with each recipient\'s data before sending. Generic greetings like "Dear Student" or "Dear General User" are automatically changed to "Dear {name}".</div>' +
          '</div>' +
          '<div class="row g-2 mt-3">' +
            '<div class="col-md-6"><label class="form-label small fw-600">Attachments (optional, max 5 files, 15 MB each)</label><input type="file" class="form-control form-control-sm" id="ec-attachments" multiple accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.jpg,.jpeg,.png,.gif,.webp"></div>' +
            '<div class="col-md-6"><label class="form-label small fw-600">Schedule Send (IST, optional)</label><input type="datetime-local" class="form-control form-control-sm" id="ec-schedule"><div class="form-text">Leave empty to send now. Daily limits move extra mails to the next day automatically.</div></div>' +
          '</div>' +
          '<div class="d-flex flex-wrap gap-2 align-items-center mt-3">' +
            (admin ? '<input type="email" class="form-control form-control-sm" id="ec-test-email" placeholder="Test email address" style="max-width:240px;">' +
                     '<button type="button" class="btn btn-sm btn-outline-primary" onclick="EmailCenter.sendTestCopy()"><i class="bi bi-send me-1"></i>Send Test Copy</button>' : '') +
            '<button type="button" class="btn btn-sm fw-600" id="ec-send-btn" style="background:var(--primary);color:#fff;border:0;" onclick="EmailCenter.submitCampaign()">' +
              (admin ? '<i class="bi bi-send-fill me-1"></i>Send / Queue Campaign' : '<i class="bi bi-check2-circle me-1"></i>Request Super Admin Approval') + '</button>' +
          '</div>' +
          '<div class="small mt-2" id="ec-compose-msg"></div>' +
        '</div>' +
      '</div>' +

      // ── CAMPAIGNS TAB ──
      '<div class="ec-tab d-none" id="ec-tab-campaigns">' +
        '<div class="d-flex flex-wrap gap-2 align-items-center mb-3">' +
          '<select class="form-select form-select-sm" id="ec-f-status" style="max-width:170px;" onchange="EmailCenter.loadCampaigns(1)">' +
            '<option value="">All Statuses</option><option value="pending_approval">Waiting Approval</option><option value="queued">Queued</option><option value="scheduled">Scheduled</option><option value="completed">Completed</option><option value="rejected">Rejected</option><option value="cancelled">Cancelled</option></select>' +
          '<input type="text" class="form-control form-control-sm" id="ec-f-q" placeholder="Search subject, tag, creator..." style="max-width:230px;" onkeydown="if(event.key===\'Enter\')EmailCenter.loadCampaigns(1)">' +
          '<input type="date" class="form-control form-control-sm" id="ec-f-from" style="max-width:145px;" title="From date">' +
          '<input type="date" class="form-control form-control-sm" id="ec-f-to" style="max-width:145px;" title="To date">' +
          '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="EmailCenter.loadCampaigns(1)"><i class="bi bi-funnel me-1"></i>Filter</button>' +
        '</div>' +
        '<div class="admin-table"><table><thead><tr><th>Created (IST)</th><th>Subject</th><th>Audience</th><th>Created By</th><th>Sender</th><th>Progress</th><th>Next Schedule</th><th>Status</th><th>Actions</th></tr></thead><tbody id="ec-campaigns-body"><tr><td colspan="9" class="text-center py-3 text-muted">Loading...</td></tr></tbody></table></div>' +
        '<div class="d-flex justify-content-between align-items-center mt-2"><span class="small text-muted" id="ec-camp-pageinfo"></span><div class="d-flex gap-2"><button type="button" class="btn btn-sm btn-outline-secondary" id="ec-camp-prev" onclick="EmailCenter.campaignsPrev()">Prev</button><button type="button" class="btn btn-sm btn-outline-secondary" id="ec-camp-next" onclick="EmailCenter.campaignsNext()">Next</button></div></div>' +
      '</div>' +

      // ── SENDERS & LIMITS TAB (admin only) ──
      (admin ? '' +
      '<div class="ec-tab d-none" id="ec-tab-senders">' +
        '<div class="form-card mb-3">' +
          '<h6 class="fw-700 mb-2"><i class="bi bi-sliders me-2" style="color:var(--primary);"></i>Daily Sending Limits</h6>' +
          '<div class="row g-2 align-items-end">' +
            '<div class="col-md-3"><label class="form-label small fw-600">Total Mails Per Day (all mails, including automatic)</label><input type="number" class="form-control form-control-sm" id="ec-global-limit" min="1" max="100000"></div>' +
            '<div class="col-md-3"><label class="form-label small fw-600">Email Panel Mails Per Day</label><input type="number" class="form-control form-control-sm" id="ec-panel-limit" min="1" max="100000"></div>' +
            '<div class="col-md-3"><button type="button" class="btn btn-sm fw-600" style="background:var(--primary);color:#fff;border:0;" onclick="EmailCenter.saveLimits()"><i class="bi bi-check2 me-1"></i>Save Limits</button></div>' +
          '</div>' +
          '<div class="form-text">Default: 500 total per day and 400 through this panel. Extra mails are scheduled for the next days. Automatic mails (OTP, approval, etc.) also count in the 500 total.</div>' +
          '<div class="small mt-2" id="ec-limits-msg"></div>' +
        '</div>' +
        '<div class="form-card mb-3">' +
          '<h6 class="fw-700 mb-2"><i class="bi bi-plus-circle me-2" style="color:var(--primary);"></i><span id="ec-sender-form-title">Add Sender Mail ID</span></h6>' +
          '<input type="hidden" id="ec-sender-id">' +
          '<div class="row g-2">' +
            '<div class="col-md-3"><label class="form-label small fw-600">Sender Email *</label><input type="email" class="form-control form-control-sm" id="ec-s-email" placeholder="mail@example.com"></div>' +
            '<div class="col-md-3"><label class="form-label small fw-600">Display Name</label><input type="text" class="form-control form-control-sm" id="ec-s-name" placeholder="All India Students Union (AISU)"></div>' +
            '<div class="col-md-3"><label class="form-label small fw-600">SMTP Host *</label><input type="text" class="form-control form-control-sm" id="ec-s-host" placeholder="smtp.gmail.com" value="smtp.gmail.com"></div>' +
            '<div class="col-md-3"><label class="form-label small fw-600">SMTP Port *</label><input type="number" class="form-control form-control-sm" id="ec-s-port" placeholder="587" value="587"></div>' +
            '<div class="col-md-3"><label class="form-label small fw-600">SMTP Username</label><input type="text" class="form-control form-control-sm" id="ec-s-user" placeholder="Usually same as email"></div>' +
            '<div class="col-md-3"><label class="form-label small fw-600">SMTP Password / App Password <span id="ec-s-pass-hint" class="fw-normal text-muted"></span></label><input type="password" class="form-control form-control-sm" id="ec-s-pass" placeholder="Gmail App Password" autocomplete="new-password"></div>' +
            '<div class="col-md-2"><label class="form-label small fw-600">Encryption</label><select class="form-select form-select-sm" id="ec-s-enc"><option value="tls">TLS (587)</option><option value="ssl">SSL (465)</option><option value="none">None</option></select></div>' +
            '<div class="col-md-2"><label class="form-label small fw-600">Daily Limit *</label><input type="number" class="form-control form-control-sm" id="ec-s-limit" min="1" max="100000" value="500"></div>' +
            '<div class="col-md-2 d-flex align-items-end gap-3 pb-1"><label class="small"><input type="checkbox" id="ec-s-active" checked> Active</label><label class="small"><input type="checkbox" id="ec-s-default"> Default</label></div>' +
          '</div>' +
          '<div class="d-flex flex-wrap gap-2 mt-3 align-items-center">' +
            '<button type="button" class="btn btn-sm fw-600" style="background:var(--primary);color:#fff;border:0;" onclick="EmailCenter.saveSender()"><i class="bi bi-check2 me-1"></i>Save Sender</button>' +
            '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="EmailCenter.resetSenderForm()">Reset Form</button>' +
            '<span class="small text-muted">For Gmail, use a Google App Password (not the normal account password).</span>' +
          '</div>' +
          '<div class="small mt-2" id="ec-sender-msg"></div>' +
        '</div>' +
        '<div class="admin-table"><table><thead><tr><th>Sender Email</th><th>Display Name</th><th>SMTP</th><th class="text-end">Daily Limit</th><th class="text-end">Sent Today</th><th>Active</th><th>Default</th><th>Actions</th></tr></thead><tbody id="ec-senders-body"><tr><td colspan="8" class="text-center py-3 text-muted">Loading...</td></tr></tbody></table></div>' +
      '</div>' : '') +

      // ── LOGS & ANALYTICS TAB (admin only) ──
      (admin ? '' +
      '<div class="ec-tab d-none" id="ec-tab-logs">' +
        '<div class="row g-3 mb-3">' +
          '<div class="col-lg-7"><div class="form-card h-100"><h6 class="fw-700 mb-2"><i class="bi bi-calendar3 me-2" style="color:var(--primary);"></i>Last 7 Days</h6><div class="admin-table"><table><thead><tr><th>Date (IST)</th><th class="text-end">Sent</th><th class="text-end">Failed</th><th class="text-end">Scheduled / Deferred</th></tr></thead><tbody id="ec-daily-body"><tr><td colspan="4" class="text-center text-muted py-2">Loading...</td></tr></tbody></table></div></div></div>' +
          '<div class="col-lg-5"><div class="form-card h-100"><h6 class="fw-700 mb-2"><i class="bi bi-clock-history me-2" style="color:var(--primary);"></i>Scheduled For Upcoming Days</h6><div id="ec-sched-list" class="small">Loading...</div><hr><div class="small fw-600 mb-1">Recent Failed Mails</div><div id="ec-recent-failed" class="small">Loading...</div></div></div>' +
        '</div>' +
        '<div class="d-flex flex-wrap gap-2 align-items-center mb-2">' +
          '<select class="form-select form-select-sm" id="ec-l-status" style="max-width:150px;" onchange="EmailCenter.loadLogs(1)"><option value="">All Statuses</option><option value="sent">Sent</option><option value="failed">Failed</option><option value="deferred">Scheduled / Deferred</option></select>' +
          '<select class="form-select form-select-sm" id="ec-l-type" style="max-width:180px;" onchange="EmailCenter.loadLogs(1)"><option value="">All Mail Types</option></select>' +
          '<select class="form-select form-select-sm" id="ec-l-sender" style="max-width:210px;" onchange="EmailCenter.loadLogs(1)"><option value="">All Senders</option></select>' +
          '<input type="date" class="form-control form-control-sm" id="ec-l-from" style="max-width:145px;" title="From date">' +
          '<input type="date" class="form-control form-control-sm" id="ec-l-to" style="max-width:145px;" title="To date">' +
          '<input type="text" class="form-control form-control-sm" id="ec-l-q" placeholder="Search recipient, subject, error..." style="max-width:220px;" onkeydown="if(event.key===\'Enter\')EmailCenter.loadLogs(1)">' +
          '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="EmailCenter.loadLogs(1)"><i class="bi bi-funnel me-1"></i>Filter</button>' +
        '</div>' +
        '<div class="small mb-2" id="ec-logs-summary"></div>' +
        '<div class="admin-table"><table><thead><tr><th>Time (IST)</th><th>Recipient</th><th>Subject</th><th>Type</th><th>Sender</th><th>Status</th><th>Tag</th><th>Error / Reason</th></tr></thead><tbody id="ec-logs-body"><tr><td colspan="8" class="text-center py-3 text-muted">Loading...</td></tr></tbody></table></div>' +
        '<div class="d-flex justify-content-between align-items-center mt-2"><span class="small text-muted" id="ec-logs-pageinfo"></span><div class="d-flex gap-2"><button type="button" class="btn btn-sm btn-outline-secondary" onclick="EmailCenter.logsPrev()">Prev</button><button type="button" class="btn btn-sm btn-outline-secondary" onclick="EmailCenter.logsNext()">Next</button></div></div>' +
      '</div>' : '') +

      // ── CAMPAIGN DETAIL MODAL ──
      '<div id="ec-detail-overlay" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:2147483002;align-items:flex-start;justify-content:center;padding:24px;overflow:auto;">' +
        '<div style="background:#fff;width:min(1100px,100%);border-radius:14px;box-shadow:0 20px 60px rgba(0,0,0,.25);overflow:hidden;">' +
          '<div class="d-flex align-items-start justify-content-between px-4 py-3" style="border-bottom:1px solid #eef0f5;">' +
            '<div><h6 class="fw-700 mb-1" id="ec-detail-title">Campaign</h6><div class="small text-muted" id="ec-detail-sub"></div></div>' +
            '<button type="button" class="btn-close" onclick="EmailCenter.closeDetail()"></button>' +
          '</div>' +
          '<div class="p-4" id="ec-detail-body"><div class="text-center text-muted py-4">Loading...</div></div>' +
        '</div>' +
      '</div>';
  }

  function init(opts) {
    opts = opts || {};
    state.mode = opts.mode === 'org' ? 'org' : 'admin';
    var container = $(opts.containerId || (isAdmin() ? 'admin-email-root' : 'org-email-root'));
    if (!container) return;
    if (container.dataset.ecInit === '1') { refreshAll(); return; }
    container.dataset.ecInit = '1';
    container.innerHTML = shellHtml();
    state.inited = true;

    // Tabs
    container.querySelectorAll('[data-ectab]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        container.querySelectorAll('[data-ectab]').forEach(function (b) { b.classList.remove('active'); });
        btn.classList.add('active');
        var tab = btn.getAttribute('data-ectab');
        container.querySelectorAll('.ec-tab').forEach(function (p) { p.classList.add('d-none'); });
        var target = $('ec-tab-' + tab);
        if (target) target.classList.remove('d-none');
        if (tab === 'campaigns') loadCampaigns(state.campaignsPage || 1);
        if (tab === 'senders') { loadSettings(); loadSenders(); }
        if (tab === 'logs') loadLogs(state.logsPage || 1);
      });
    });

    // Rich editor for HTML mail
    try {
      if (window.AisuRTE) {
        var htmlEl = $('ec-body-html');
        if (htmlEl && !htmlEl._aisuRte) AisuRTE.attach(htmlEl, {
          placeholder: 'Write your email here... Add images, headings, colours and links.',
          minHeight: '200px',
          hint: 'Use the toolbar to format text, change colours and sizes, and add images anywhere. This is sent as an HTML email.'
        });
      }
    } catch (e) {}

    loadOptions().then(function () {
      onAudienceChange();
      onFormatChange();
    });
    refreshAll();
    if (isAdmin()) {
      // Process queue in the background while the admin panel is open.
      processQueue(true);
      if (!window.__ecProcessTimer) {
        window.__ecProcessTimer = setInterval(function () {
          var panel = document.getElementById('panel-email-center');
          if (panel && panel.classList.contains('active')) processQueue(true);
        }, 30000);
      }
    }
  }

  async function loadOptions() {
    var res = await api('/email-center/audience-options');
    if (res && res.success && res.data) {
      state.options = res.data;
      var evSel = $('ec-event');
      if (evSel) {
        evSel.innerHTML = '<option value="">All events (all earlier participants)</option>' +
          (res.data.events || []).map(function (e) {
            var label = (e.title || e.event_id) + (e.event_date ? ' — ' + String(e.event_date).slice(0, 10) : '');
            return '<option value="' + esc(e.event_id) + '">' + esc(label) + '</option>';
          }).join('');
      }
      var stList = $('ec-state-list');
      if (stList) stList.innerHTML = (res.data.states || []).map(function (s) { return '<option value="' + esc(s) + '">'; }).join('');
      var dgList = $('ec-desig-list');
      if (dgList) dgList.innerHTML = (res.data.designations || []).map(function (s) { return '<option value="' + esc(s) + '">'; }).join('');
    }
  }

  function onEventChange() {
    var ev = val('ec-event');
    var compSel = $('ec-comp');
    if (!compSel) return;
    var list = (state.options.competitions || []).filter(function (c) { return !ev || String(c.event_id) === String(ev); });
    compSel.innerHTML = '<option value="">All competitions in the selected event</option>' +
      list.map(function (c) { return '<option value="' + esc(c.comp_id) + '">' + esc(c.title || c.comp_id) + '</option>'; }).join('');
  }

  function toggleEl(id, show) {
    var el = $(id);
    if (el) el.classList.toggle('d-none', !show);
  }
  function onAudienceChange() {
    var a = val('ec-audience');
    toggleEl('ec-custom-wrap', a === 'custom');
    var showEvent = (a === 'event_participants');
    toggleEl('ec-event-wrap', showEvent);
    toggleEl('ec-comp-wrap', showEvent);
    var showJuri = ['colleges', 'primary_members', 'student_members', 'org_members', 'general_users'].indexOf(a) >= 0;
    document.querySelectorAll('.ec-juri-wrap').forEach(function (el) { el.classList.toggle('d-none', !showJuri); });
    var statusWrap = $('ec-status-wrap');
    if (statusWrap) {
      var showStatus = ['primary_members', 'student_members', 'org_members', 'general_users'].indexOf(a) >= 0;
      statusWrap.classList.toggle('d-none', !showStatus);
      if (showStatus) {
        var stSel = $('ec-status');
        if (stSel) {
          var isOrgOrUser = (a === 'org_members' || a === 'general_users');
          stSel.innerHTML = isOrgOrUser
            ? '<option value="active">Active</option><option value="suspended">Suspended</option><option value="all">All statuses</option>'
            : '<option value="approved">Approved</option><option value="pending">Pending</option><option value="rejected">Rejected</option><option value="all">All statuses</option>';
        }
      }
    }
    toggleEl('ec-level-wrap', a === 'org_members');
    toggleEl('ec-desig-wrap', a === 'org_members');
    var cnt = $('ec-audience-count');
    if (cnt) cnt.textContent = '';
  }

  function onFormatChange() {
    var f = val('ec-format');
    toggleEl('ec-html-wrap', f !== 'text');
    toggleEl('ec-text-wrap', f === 'text');
  }

  function collectAudienceParams() {
    var a = val('ec-audience');
    var p = {};
    if (a === 'custom') {
      p.emails = val('ec-custom-emails');
    } else if (a === 'event_participants') {
      p.event_id = val('ec-event');
      p.comp_id = val('ec-comp');
    } else if (['colleges', 'primary_members', 'student_members', 'org_members', 'general_users'].indexOf(a) >= 0) {
      p.state = val('ec-state').trim();
      p.district = val('ec-district').trim();
      if (['primary_members', 'student_members', 'org_members', 'general_users'].indexOf(a) >= 0) p.status = val('ec-status');
      if (a === 'org_members') {
        p.designation_level = val('ec-level');
        p.designation = val('ec-designation').trim();
      }
    }
    return p;
  }

  function collectCompose() {
    var format = val('ec-format') === 'text' ? 'text' : 'html';
    var htmlEl = $('ec-body-html');
    if (htmlEl && window.AisuRTE) AisuRTE.sync(htmlEl);
    return {
      subject: val('ec-subject').trim(),
      format: format,
      body_html: format === 'html' ? (htmlEl ? htmlEl.value : '') : '',
      body_text: format === 'text' ? val('ec-body-text') : '',
      sender_id: val('ec-sender'),
      reply_to: val('ec-reply').trim(),
      cc: val('ec-cc').trim(),
      tag: val('ec-tag').trim(),
      audience_type: val('ec-audience'),
      audience_params: JSON.stringify(collectAudienceParams()),
      scheduled_for: val('ec-schedule')
    };
  }

  function validateCompose(c) {
    if (!c.subject) return 'Subject is required.';
    if (c.format === 'html' && !c.body_html.trim()) return 'HTML email content is required.';
    if (c.format === 'text' && !c.body_text.trim()) return 'Plain text email content is required.';
    if (!c.audience_type) return 'Please select recipients.';
    if (c.audience_type === 'custom' && !String(JSON.parse(c.audience_params || '{}').emails || '').trim()) return 'Enter at least one email address.';
    return '';
  }

  async function checkAudience() {
    var cnt = $('ec-audience-count');
    if (cnt) cnt.textContent = 'Checking...';
    var res = await api('/email-center/audience-count', {
      method: 'POST',
      body: JSON.stringify({ audience_type: val('ec-audience'), audience_params: JSON.stringify(collectAudienceParams()) })
    });
    if (!res.success) { if (cnt) cnt.textContent = res.message || 'Could not check.'; return; }
    var d = res.data || {};
    var sample = (d.sample || []).slice(0, 3).map(function (s) { return s.email; }).join(', ');
    if (cnt) cnt.textContent = d.count + ' recipient(s) found' + (sample ? ' — e.g. ' + sample + (d.has_more ? ', ...' : '') : '');
  }

  async function sendTestCopy() {
    var c = collectCompose();
    var testEmail = val('ec-test-email').trim();
    if (!testEmail) { toast('Enter a test email address first.', 'error'); return; }
    var err = validateCompose(c);
    if (err) { toast(err, 'error'); return; }
    c.test_email = testEmail;
    var box = $('ec-compose-msg');
    if (box) { box.className = 'small mt-2 text-muted'; box.textContent = 'Sending test copy...'; }
    var res = await api('/email-center/test', { method: 'POST', body: JSON.stringify(c) });
    if (box) { box.className = 'small mt-2 ' + (res.success ? 'text-success' : 'text-danger'); box.textContent = res.message || (res.success ? 'Test sent.' : 'Test failed.'); }
    if (res.success) refreshAll();
  }

  async function submitCampaign() {
    if (state.busy) return;
    var c = collectCompose();
    var err = validateCompose(c);
    if (err) { toast(err, 'error'); return; }
    state.busy = true;
    var btn = $('ec-send-btn');
    var oldLabel = btn ? btn.innerHTML : '';
    if (btn) { btn.disabled = true; btn.innerHTML = isAdmin() ? 'Queuing...' : 'Submitting...'; }
    var fd = new FormData();
    Object.keys(c).forEach(function (k) { if (c[k] !== '' && c[k] !== null && c[k] !== undefined) fd.append(k, c[k]); });
    var files = $('ec-attachments') && $('ec-attachments').files;
    if (files) { for (var i = 0; i < files.length && i < 5; i++) fd.append('attachments[]', files[i]); }
    var res = await api('/email-center/campaigns', { method: 'POST', body: fd });
    state.busy = false;
    if (btn) { btn.disabled = false; btn.innerHTML = oldLabel; }
    var msg = $('ec-compose-msg');
    if (msg) { msg.className = 'small mt-2 ' + (res.success ? 'text-success' : 'text-danger'); msg.textContent = res.message || ''; }
    if (res.success) {
      try { localStorage.removeItem('ec_draft'); } catch (e) {}
      ['ec-subject', 'ec-tag', 'ec-body-text', 'ec-custom-emails', 'ec-schedule'].forEach(function (id) { if ($(id)) $(id).value = ''; });
      var h = $('ec-body-html');
      if (h) { if (window.AisuRTE) AisuRTE.setValue(h, ''); else h.value = ''; }
      var fl = $('ec-attachments'); if (fl) fl.value = '';
      refreshAll();
      loadCampaigns(1);
    } else {
      toast(res.message || 'Could not send campaign.', 'error');
    }
  }

  // ── Overview ──
  async function refreshAll() {
    await loadOverview();
    if (isAdmin()) {
      await Promise.all([loadSettings(), loadSenders(), loadLogs(state.logsPage || 1), loadCampaigns(state.campaignsPage || 1)]);
    } else {
      await loadCampaigns(state.campaignsPage || 1);
    }
  }

  async function loadOverview() {
    var res = await api('/email-center/overview');
    if (!res.success) {
      var al = $('ec-alerts');
      if (al) al.innerHTML = '<div class="alert alert-danger small">' + esc(res.message || 'Could not load Email Center.') + '</div>';
      return;
    }
    state.overview = res.data;
    renderStats(res.data);
    renderSendersSelect(res.data);
    if (isAdmin()) renderAnalytics(res.data);
  }

  function renderStats(d) {
    var cards = $('ec-stat-cards');
    if (!cards) return;
    if (!isAdmin()) { cards.innerHTML = ''; cards.style.display = 'none'; return; }
    cards.style.display = '';
    var q = d.quota || {};
    var sc = d.status_counts || {};
    var pendingApproval = (d.pending_approval || []).length;
    var card = function (label, value, sub, color) {
      return '<div class="col-6 col-lg-2"><div class="form-card h-100 py-2 px-3"><div class="small text-muted" style="font-size:.72rem;">' + label + '</div><div class="fw-700" style="font-size:1.15rem;color:' + (color || '#0f172a') + ';">' + value + '</div><div class="small text-muted" style="font-size:.68rem;">' + (sub || '') + '</div></div></div>';
    };
    cards.innerHTML =
      card('Today Sent (All Mails)', (q.global_used || 0) + ' / ' + (q.global_limit || 500), 'Remaining: ' + (q.global_remaining || 0), '#0f172a') +
      card('Today Via Email Panel', (q.panel_used || 0) + ' / ' + (q.panel_limit || 400), 'Remaining: ' + (q.panel_remaining || 0), '#ff6f0f') +
      card('Scheduled / Pending', d.pending_outbox || 0, d.next_scheduled_at ? ('Next: ' + esc(d.next_scheduled_at)) : 'Nothing scheduled', '#2563eb') +
      card(isAdmin() ? 'Waiting Approval' : 'My Waiting Approval', isAdmin() ? pendingApproval : (sc.pending_approval || 0), 'Campaigns', '#9333ea') +
      card('Failed Today', q.failed_today || 0, 'Check Logs tab', (q.failed_today || 0) > 0 ? '#dc2626' : '#16a34a') +
      card('Total Campaigns', d.campaign_total || 0, 'Completed: ' + (sc.completed || 0), '#0f172a');
    if (!d.smtp_configured) {
      var al = $('ec-alerts');
      if (al) al.innerHTML = '<div class="alert alert-warning small mb-2"><i class="bi bi-exclamation-triangle-fill me-1"></i>No SMTP password is configured for the active sender. Add a sender account in Senders & Limits or set SMTP settings in .env.</div>';
    }
  }

  function renderSendersSelect(d) {
    var sel = $('ec-sender');
    if (!sel) return;
    var cur = sel.value;
    var list = d.senders || [];
    sel.innerHTML = list.map(function (s) {
      return '<option value="' + esc(s._id) + '">' + esc(s.email) + ' — ' + esc(s.from_name || '') + (Number(s.is_default) ? ' (Default)' : '') + '</option>';
    }).join('');
    if (cur) { sel.value = cur; if (sel.value !== cur && list.length) sel.selectedIndex = 0; }
  }

  function renderAnalytics(d) {
    var daily = $('ec-daily-body');
    if (daily) {
      var rows = d.daily || [];
      daily.innerHTML = rows.length ? rows.map(function (r) {
        return '<tr><td>' + esc(r.date) + '</td><td class="text-end">' + (r.sent || 0) + '</td><td class="text-end ' + ((r.failed || 0) > 0 ? 'text-danger fw-600' : '') + '">' + (r.failed || 0) + '</td><td class="text-end">' + (r.deferred || 0) + '</td></tr>';
      }).join('') : '<tr><td colspan="4" class="text-center text-muted py-2">No data</td></tr>';
    }
    var sched = $('ec-sched-list');
    if (sched) {
      var srows = d.scheduled_by_day || [];
      sched.innerHTML = srows.length ? srows.map(function (r) {
        return '<div class="d-flex justify-content-between border-bottom py-1"><span>' + esc(r.day) + '</span><span class="fw-600">' + esc(r.c) + ' mail(s)</span></div>';
      }).join('') + '<div class="small text-muted mt-1">Pending mail count by IST date. Mails move to next days when daily limits are reached.</div>'
        : '<div class="text-muted">No mails scheduled.</div>';
    }
    var failed = $('ec-recent-failed');
    if (failed) {
      var frows = d.recent_failed || [];
      failed.innerHTML = frows.length ? frows.slice(0, 6).map(function (r) {
        return '<div class="border-bottom py-1"><div class="text-truncate">' + esc(r.recipient) + '</div><div class="text-muted text-truncate" style="font-size:.7rem;">' + esc(r.subject || '') + ' — ' + esc((r.error_message || '').slice(0, 90)) + '</div></div>';
      }).join('') : '<div class="text-muted">No failed mails.</div>';
    }
  }

  // ── Campaigns list ──
  async function loadCampaigns(page) {
    state.campaignsPage = page || 1;
    var tbody = $('ec-campaigns-body');
    if (!tbody) return;
    tbody.innerHTML = '<tr><td colspan="9" class="text-center py-3 text-muted">Loading...</td></tr>';
    var params = ['page=' + state.campaignsPage, 'limit=20'];
    var st = val('ec-f-status'); if (st) params.push('status=' + encodeURIComponent(st));
    var q = val('ec-f-q'); if (q) params.push('q=' + encodeURIComponent(q));
    var from = val('ec-f-from'); if (from) params.push('from=' + encodeURIComponent(from));
    var to = val('ec-f-to'); if (to) params.push('to=' + encodeURIComponent(to));
    var res = await api('/email-center/campaigns?' + params.join('&'));
    if (!res.success) { tbody.innerHTML = '<tr><td colspan="9" class="text-center text-danger py-3">' + esc(res.message || 'Failed to load campaigns.') + '</td></tr>'; return; }
    var d = res.data || {};
    var rows = d.campaigns || [];
    var info = $('ec-camp-pageinfo');
    if (info) info.textContent = 'Page ' + (d.page || 1) + ' of ' + Math.max(1, d.pages || 1) + ' — ' + (d.total || 0) + ' campaign(s)';
    var prev = $('ec-camp-prev'), next = $('ec-camp-next');
    if (prev) prev.disabled = (d.page || 1) <= 1;
    if (next) next.disabled = (d.page || 1) >= (d.pages || 1);
    if (!rows.length) { tbody.innerHTML = '<tr><td colspan="9" class="text-center py-3 text-muted">No campaigns found</td></tr>'; return; }
    tbody.innerHTML = rows.map(function (c) {
      var status = String(c.status || '');
      var badgeColor = status === 'completed' ? '#16a34a' : status === 'pending_approval' ? '#9333ea' : status === 'rejected' ? '#dc2626' : status === 'cancelled' ? '#64748b' : status === 'scheduled' ? '#2563eb' : '#d97706';
      var actions = '<button type="button" class="btn btn-xs" style="font-size:.7rem;padding:3px 8px;background:#0ea5e9;color:#fff;border:0;border-radius:5px;" onclick="EmailCenter.openDetail(\'' + esc(c._id) + '\')">View</button>';
      if (isAdmin() && status === 'pending_approval') {
        actions += ' <button type="button" class="btn btn-xs" style="font-size:.7rem;padding:3px 8px;background:#16a34a;color:#fff;border:0;border-radius:5px;" onclick="EmailCenter.approveCampaign(\'' + esc(c._id) + '\')">Approve</button>';
        actions += ' <button type="button" class="btn btn-xs" style="font-size:.7rem;padding:3px 8px;background:#dc2626;color:#fff;border:0;border-radius:5px;" onclick="EmailCenter.rejectCampaign(\'' + esc(c._id) + '\')">Reject</button>';
      }
      if (['pending_approval', 'queued', 'scheduled'].indexOf(status) >= 0) {
        actions += ' <button type="button" class="btn btn-xs" style="font-size:.7rem;padding:3px 8px;background:#64748b;color:#fff;border:0;border-radius:5px;" onclick="EmailCenter.cancelCampaign(\'' + esc(c._id) + '\')">Cancel</button>';
      }
      return '<tr>' +
        '<td class="small">' + esc(c.created_at_ist || c.created_at || '—') + '</td>' +
        '<td><div class="fw-600">' + esc(c.subject || '—') + '</div><div class="small text-muted">' + esc(c.tag ? ('Tag: ' + c.tag) : '') + '</div></td>' +
        '<td class="small">' + esc(c.audience_summary || c.audience_label || '—') + '</td>' +
        '<td class="small">' + esc(c.created_by_name || '—') + '</td>' +
        '<td class="small">' + esc(c.sender_email || 'Default SMTP') + '</td>' +
        '<td class="small">' + (c.sent_count || 0) + ' sent / ' + (c.failed_count || 0) + ' failed / ' + (c.pending_count || 0) + ' pending<div class="text-muted">Total ' + (c.total_recipients || 0) + '</div></td>' +
        '<td class="small">' + esc(c.next_scheduled_at_ist || '—') + '</td>' +
        '<td><span class="badge" style="background:' + badgeColor + ';color:#fff;">' + esc(c.status_label || status.replace(/_/g, ' ')) + '</span>' + (c.rejection_reason ? '<div class="small text-danger">' + esc(c.rejection_reason) + '</div>' : '') + '</td>' +
        '<td><div class="d-flex flex-wrap gap-1">' + actions + '</div></td>' +
      '</tr>';
    }).join('');
  }
  function campaignsPrev() { if (state.campaignsPage > 1) loadCampaigns(state.campaignsPage - 1); }
  function campaignsNext() { loadCampaigns((state.campaignsPage || 1) + 1); }

  // ── Campaign detail ──
  function openDetail(id) {
    state.detailId = id;
    state.detailPage = 1;
    $('ec-detail-overlay').style.display = 'flex';
    loadDetail();
  }
  function closeDetail() { $('ec-detail-overlay').style.display = 'none'; }

  async function loadDetail() {
    var body = $('ec-detail-body');
    if (!body) return;
    body.innerHTML = '<div class="text-center text-muted py-4">Loading...</div>';
    var params = ['page=' + (state.detailPage || 1), 'limit=100'];
    var st = val('ec-d-rstatus'); if (st) params.push('rstatus=' + encodeURIComponent(st));
    var q = val('ec-d-q'); if (q) params.push('q=' + encodeURIComponent(q));
    var res = await api('/email-center/campaigns/' + encodeURIComponent(state.detailId) + '?' + params.join('&'));
    if (!res.success) { body.innerHTML = '<div class="text-danger">' + esc(res.message || 'Could not load campaign.') + '</div>'; return; }
    var d = res.data || {};
    var c = d.campaign || {};
    var counts = d.counts || {};
    $('ec-detail-title').textContent = c.subject || 'Campaign';
    $('ec-detail-sub').textContent = 'Status: ' + (c.status_label || c.status || '—') + ' — Created by ' + (c.created_by_name || '—') + ' on ' + (c.created_at_ist || '—');
    var actions = '';
    var status = String(c.status || '');
    if (isAdmin() && status === 'pending_approval') {
      actions += '<button type="button" class="btn btn-sm fw-600 me-2" style="background:#16a34a;color:#fff;border:0;" onclick="EmailCenter.approveCampaign(\'' + esc(c._id) + '\')">Approve &amp; Queue</button>';
      actions += '<button type="button" class="btn btn-sm me-2" style="background:#dc2626;color:#fff;border:0;" onclick="EmailCenter.rejectCampaign(\'' + esc(c._id) + '\')">Reject</button>';
    }
    if (['pending_approval', 'queued', 'scheduled'].indexOf(status) >= 0) {
      actions += '<button type="button" class="btn btn-sm btn-outline-secondary me-2" onclick="EmailCenter.cancelCampaign(\'' + esc(c._id) + '\')">Cancel Campaign</button>';
    }
    if (isAdmin()) actions += '<button type="button" class="btn btn-sm btn-outline-primary me-2" onclick="EmailCenter.processQueue(false)">Process Queue Now</button>';
    actions += '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="EmailCenter.loadDetail()"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>';
    var attachments = (c.attachments_list || []).length ? c.attachments_list.map(function (f) { return '<a class="btn btn-xs btn-outline-secondary me-1" style="font-size:.7rem;" target="_blank" href="/backend-php/uploads/email_attachments/' + encodeURIComponent(f) + '">' + esc(f) + '</a>'; }).join('') : '<span class="text-muted">None</span>';
    body.innerHTML =
      '<div class="row g-2 mb-3 small">' +
        '<div class="col-md-4"><strong>Audience:</strong> ' + esc(c.audience_summary || c.audience_label || '—') + '</div>' +
        '<div class="col-md-4"><strong>Sender:</strong> ' + esc(c.sender_email || 'Default SMTP') + '</div>' +
        '<div class="col-md-4"><strong>Format:</strong> ' + esc((c.format || 'html').toUpperCase()) + '</div>' +
        '<div class="col-md-4"><strong>Sent:</strong> ' + (counts.sent || 0) + ' / ' + (counts.total || 0) + '</div>' +
        '<div class="col-md-4"><strong>Failed:</strong> <span class="' + ((counts.failed || 0) > 0 ? 'text-danger fw-600' : '') + '">' + (counts.failed || 0) + '</span></div>' +
        '<div class="col-md-4"><strong>Pending:</strong> ' + (counts.pending || 0) + (c.next_scheduled_at_ist ? (' — next: ' + esc(c.next_scheduled_at_ist)) : '') + '</div>' +
        '<div class="col-md-4"><strong>Scheduled start:</strong> ' + esc(c.scheduled_for_ist || 'Immediately') + '</div>' +
        '<div class="col-md-4"><strong>Tag:</strong> ' + esc(c.tag || '—') + '</div>' +
        '<div class="col-md-4"><strong>Attachments:</strong> ' + attachments + '</div>' +
        (c.rejection_reason ? '<div class="col-12 text-danger"><strong>Rejection reason:</strong> ' + esc(c.rejection_reason) + '</div>' : '') +
        (c.approved_by_name ? '<div class="col-md-4"><strong>Approved by:</strong> ' + esc(c.approved_by_name) + ' at ' + esc(c.approved_at_ist || '') + '</div>' : '') +
      '</div>' +
      '<div class="d-flex flex-wrap gap-2 mb-3">' + actions + '</div>' +
      '<div class="d-flex flex-wrap gap-2 align-items-center mb-2">' +
        '<select class="form-select form-select-sm" id="ec-d-rstatus" style="max-width:160px;" onchange="EmailCenter.loadDetail()"><option value="">All Recipients</option><option value="sent">Sent</option><option value="failed">Failed</option><option value="pending">Pending</option><option value="cancelled">Cancelled</option></select>' +
        '<input type="text" class="form-control form-control-sm" id="ec-d-q" placeholder="Search email or name..." style="max-width:230px;" onkeydown="if(event.key===\'Enter\')EmailCenter.loadDetail()">' +
        '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="EmailCenter.loadDetail()">Filter</button>' +
        '<span class="small text-muted">' + (d.total || 0) + ' row(s)</span>' +
      '</div>' +
      '<div class="admin-table"><table><thead><tr><th>#</th><th>Email</th><th>Name</th><th>Status</th><th>Scheduled / Sent (IST)</th><th>Attempts</th><th>Error / Reason</th></tr></thead><tbody>' +
        ((d.recipients || []).length ? d.recipients.map(function (r, i) {
          var color = r.status === 'sent' ? '#16a34a' : r.status === 'failed' ? '#dc2626' : r.status === 'pending' ? '#2563eb' : '#64748b';
          return '<tr><td>' + ((state.detailPage - 1) * 100 + i + 1) + '</td><td class="small">' + esc(r.to_email) + '</td><td class="small">' + esc(r.to_name || '') + '</td><td><span class="badge" style="background:' + color + ';color:#fff;">' + esc(r.status) + '</span></td><td class="small">' + esc(r.status === 'sent' ? (r.sent_at_ist || '') : (r.scheduled_for_ist || '')) + '</td><td class="small">' + (r.attempts || 0) + '</td><td class="small text-danger">' + esc(r.error || '') + '</td></tr>';
        }).join('') : '<tr><td colspan="7" class="text-center text-muted py-3">No recipients found</td></tr>') +
      '</tbody></table></div>';
  }

  async function approveCampaign(id) {
    if (!window.confirm('Approve this campaign and queue it for sending?')) return;
    var res = await api('/email-center/campaigns/' + encodeURIComponent(id) + '/approve', { method: 'POST', body: JSON.stringify({}) });
    if (window.showToast) { try { window.showToast(res.message, res.success ? 'success' : 'error'); } catch (e) {} } else alert(res.message);
    refreshAll();
    if (state.detailId === id && $('ec-detail-overlay').style.display !== 'none') loadDetail();
  }
  async function rejectCampaign(id) {
    var reason = window.prompt('Enter rejection reason for the organization member:', '');
    if (!reason || !reason.trim()) return;
    var res = await api('/email-center/campaigns/' + encodeURIComponent(id) + '/reject', { method: 'POST', body: JSON.stringify({ reason: reason.trim() }) });
    alert(res.message || (res.success ? 'Rejected.' : 'Failed.'));
    refreshAll();
    if (state.detailId === id && $('ec-detail-overlay').style.display !== 'none') loadDetail();
  }
  async function cancelCampaign(id) {
    if (!window.confirm('Cancel this campaign? Pending mails will not be sent.')) return;
    var res = await api('/email-center/campaigns/' + encodeURIComponent(id) + '/cancel', { method: 'POST', body: JSON.stringify({}) });
    alert(res.message || (res.success ? 'Cancelled.' : 'Failed.'));
    refreshAll();
    if (state.detailId === id && $('ec-detail-overlay').style.display !== 'none') loadDetail();
  }

  // ── Senders & limits ──
  async function loadSettings() {
    var res = await api('/email-center/settings');
    if (res.success && res.data) {
      if ($('ec-global-limit')) $('ec-global-limit').value = res.data.email_global_daily_limit;
      if ($('ec-panel-limit')) $('ec-panel-limit').value = res.data.email_panel_daily_limit;
    }
  }
  async function saveLimits() {
    var body = { email_global_daily_limit: parseInt(val('ec-global-limit'), 10) || 0, email_panel_daily_limit: parseInt(val('ec-panel-limit'), 10) || 0 };
    var res = await api('/email-center/settings', { method: 'PUT', body: JSON.stringify(body) });
    var m = $('ec-limits-msg');
    if (m) { m.className = 'small mt-2 ' + (res.success ? 'text-success' : 'text-danger'); m.textContent = res.message || ''; }
    if (res.success) { loadOverview(); loadSettings(); }
  }
  async function loadSenders() {
    var tbody = $('ec-senders-body');
    if (!tbody) return;
    tbody.innerHTML = '<tr><td colspan="8" class="text-center py-3 text-muted">Loading...</td></tr>';
    var res = await api('/email-center/senders');
    if (!res.success) { tbody.innerHTML = '<tr><td colspan="8" class="text-center text-danger py-3">' + esc(res.message || 'Failed') + '</td></tr>'; return; }
    var rows = res.data || [];
    if (!rows.length) { tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-3">No sender accounts. Add one above.</td></tr>'; return; }
    tbody.innerHTML = rows.map(function (s) {
      return '<tr>' +
        '<td><div class="fw-600">' + esc(s.email) + '</div>' + (s.env_fallback ? '<span class="badge bg-secondary">From .env</span>' : '') + '</td>' +
        '<td class="small">' + esc(s.from_name || '') + '</td>' +
        '<td class="small">' + esc(s.smtp_host || '') + ':' + esc(s.smtp_port || '') + '<div class="text-muted">' + esc(s.smtp_encryption || '') + '</div></td>' +
        '<td class="text-end">' + esc(s.daily_limit) + '</td>' +
        '<td class="text-end">' + esc(s.sent_today || 0) + '</td>' +
        '<td>' + (Number(s.is_active) ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Off</span>') + '</td>' +
        '<td>' + (Number(s.is_default) ? '<span class="badge" style="background:#ff6f0f;color:#fff;">Default</span>' : '') + '</td>' +
        '<td><div class="d-flex flex-wrap gap-1">' +
          (s.env_fallback ? '<span class="small text-muted">Set .env values</span>' :
            '<button type="button" class="btn btn-xs" style="font-size:.7rem;padding:3px 8px;background:#0ea5e9;color:#fff;border:0;border-radius:5px;" onclick="EmailCenter.editSender(\'' + esc(s._id) + '\')">Edit</button>' +
            '<button type="button" class="btn btn-xs" style="font-size:.7rem;padding:3px 8px;background:#16a34a;color:#fff;border:0;border-radius:5px;" onclick="EmailCenter.testSender(\'' + esc(s._id) + '\')">Test</button>' +
            (Number(s.is_default) ? '' : '<button type="button" class="btn btn-xs" style="font-size:.7rem;padding:3px 8px;background:#9333ea;color:#fff;border:0;border-radius:5px;" onclick="EmailCenter.setDefaultSender(\'' + esc(s._id) + '\')">Make Default</button>') +
            '<button type="button" class="btn btn-xs" style="font-size:.7rem;padding:3px 8px;background:#dc2626;color:#fff;border:0;border-radius:5px;" onclick="EmailCenter.deleteSender(\'' + esc(s._id) + '\',\'' + esc(s.email) + '\')">Delete</button>') +
        '</div></td>' +
      '</tr>';
    }).join('');
  }
  function resetSenderForm() {
    state.editingSenderId = '';
    if ($('ec-sender-id')) $('ec-sender-id').value = '';
    if ($('ec-sender-form-title')) $('ec-sender-form-title').textContent = 'Add Sender Mail ID';
    ['ec-s-email', 'ec-s-name', 'ec-s-user', 'ec-s-pass'].forEach(function (id) { if ($(id)) $(id).value = ''; });
    if ($('ec-s-host')) $('ec-s-host').value = 'smtp.gmail.com';
    if ($('ec-s-port')) $('ec-s-port').value = '587';
    if ($('ec-s-enc')) $('ec-s-enc').value = 'tls';
    if ($('ec-s-limit')) $('ec-s-limit').value = '500';
    if ($('ec-s-active')) $('ec-s-active').checked = true;
    if ($('ec-s-default')) $('ec-s-default').checked = false;
    if ($('ec-s-pass-hint')) $('ec-s-pass-hint').textContent = '';
    if ($('ec-s-email')) $('ec-s-email').disabled = false;
  }
  function editSender(id) {
    var rows = (state.overview && state.overview.senders) || [];
    var s = rows.filter(function (x) { return String(x._id) === String(id); })[0];
    if (!s) {
      api('/email-center/senders').then(function (res) {
        if (res.success) {
          var found = (res.data || []).filter(function (x) { return String(x._id) === String(id); })[0];
          if (found) { state.overview.senders = res.data; editSender(id); }
        }
      });
      return;
    }
    state.editingSenderId = id;
    if ($('ec-sender-id')) $('ec-sender-id').value = id;
    if ($('ec-sender-form-title')) $('ec-sender-form-title').textContent = 'Edit Sender: ' + s.email;
    if ($('ec-s-email')) $('ec-s-email').value = s.email || '';
    if ($('ec-s-name')) $('ec-s-name').value = s.from_name || '';
    if ($('ec-s-host')) $('ec-s-host').value = s.smtp_host || '';
    if ($('ec-s-port')) $('ec-s-port').value = s.smtp_port || 587;
    if ($('ec-s-user')) $('ec-s-user').value = s.smtp_user || '';
    if ($('ec-s-pass')) $('ec-s-pass').value = '';
    if ($('ec-s-pass-hint')) $('ec-s-pass-hint').textContent = '(leave blank to keep current password)';
    if ($('ec-s-enc')) $('ec-s-enc').value = s.smtp_encryption || 'tls';
    if ($('ec-s-limit')) $('ec-s-limit').value = s.daily_limit || 500;
    if ($('ec-s-active')) $('ec-s-active').checked = !!Number(s.is_active);
    if ($('ec-s-default')) $('ec-s-default').checked = !!Number(s.is_default);
    var form = $('ec-sender-id') && $('ec-sender-id').closest('.form-card');
    if (form && form.scrollIntoView) form.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
  async function saveSender() {
    var id = state.editingSenderId || val('ec-sender-id');
    var payload = {
      email: val('ec-s-email').trim(),
      from_name: val('ec-s-name').trim(),
      smtp_host: val('ec-s-host').trim(),
      smtp_port: parseInt(val('ec-s-port'), 10) || 587,
      smtp_user: val('ec-s-user').trim(),
      smtp_encryption: val('ec-s-enc'),
      daily_limit: parseInt(val('ec-s-limit'), 10) || 500,
      is_active: $('ec-s-active') && $('ec-s-active').checked ? 1 : 0,
      is_default: $('ec-s-default') && $('ec-s-default').checked ? 1 : 0
    };
    if (val('ec-s-pass')) payload.smtp_pass = val('ec-s-pass');
    if (!payload.email) { setSenderMsg('Sender email is required.', true); return; }
    if (!id && !payload.smtp_pass) { setSenderMsg('SMTP password / app password is required for a new sender.', true); return; }
    var res;
    if (id) res = await api('/email-center/senders/' + encodeURIComponent(id), { method: 'PUT', body: JSON.stringify(payload) });
    else res = await api('/email-center/senders', { method: 'POST', body: JSON.stringify(payload) });
    setSenderMsg(res.message || (res.success ? 'Saved.' : 'Failed.'), !res.success);
    if (res.success) { resetSenderForm(); await loadOverview(); loadSenders(); }
  }
  function setSenderMsg(msg, isErr) {
    var el = $('ec-sender-msg');
    if (el) { el.className = 'small mt-2 ' + (isErr ? 'text-danger' : 'text-success'); el.textContent = msg || ''; }
  }
  async function setDefaultSender(id) {
    var res = await api('/email-center/senders/' + encodeURIComponent(id) + '/default', { method: 'POST', body: JSON.stringify({}) });
    alert(res.message || (res.success ? 'Default updated.' : 'Failed.'));
    if (res.success) { await loadOverview(); loadSenders(); }
  }
  async function testSender(id) {
    var email = window.prompt('Send a test email to this address using this sender:', '');
    if (!email || !email.trim()) return;
    var res = await api('/email-center/senders/' + encodeURIComponent(id) + '/test', { method: 'POST', body: JSON.stringify({ test_email: email.trim() }) });
    alert(res.message || (res.success ? 'Test sent.' : 'Test failed.'));
    if (res.success) { await loadOverview(); loadSenders(); }
  }
  async function deleteSender(id, email) {
    if (!window.confirm('Delete sender account ' + email + '?\nPending scheduled mails that use this sender will fail. Consider making another sender default first.')) return;
    var res = await api('/email-center/senders/' + encodeURIComponent(id), { method: 'DELETE' });
    alert(res.message || (res.success ? 'Deleted.' : 'Failed.'));
    if (res.success) { if (state.editingSenderId === id) resetSenderForm(); await loadOverview(); loadSenders(); }
  }

  // ── Logs ──
  async function loadLogs(page) {
    state.logsPage = page || 1;
    var tbody = $('ec-logs-body');
    if (!tbody) return;
    tbody.innerHTML = '<tr><td colspan="8" class="text-center py-3 text-muted">Loading...</td></tr>';
    var params = ['page=' + state.logsPage, 'limit=50'];
    var st = val('ec-l-status'); if (st) params.push('status=' + encodeURIComponent(st));
    var ty = val('ec-l-type'); if (ty) params.push('email_type=' + encodeURIComponent(ty));
    var sd = val('ec-l-sender'); if (sd) params.push('sender_id=' + encodeURIComponent(sd));
    var from = val('ec-l-from'); if (from) params.push('from=' + encodeURIComponent(from));
    var to = val('ec-l-to'); if (to) params.push('to=' + encodeURIComponent(to));
    var q = val('ec-l-q'); if (q) params.push('q=' + encodeURIComponent(q));
    var res = await api('/email-center/logs?' + params.join('&'));
    if (!res.success) { tbody.innerHTML = '<tr><td colspan="8" class="text-center text-danger py-3">' + esc(res.message || 'Failed to load logs.') + '</td></tr>'; return; }
    var d = res.data || {};
    // Populate type + sender filters once
    var typeSel = $('ec-l-type');
    if (typeSel && d.types && typeSel.options.length <= 1) {
      typeSel.innerHTML = '<option value="">All Mail Types</option>' + d.types.map(function (t) { return '<option value="' + esc(t) + '">' + esc(t) + '</option>'; }).join('');
    }
    var senderSel = $('ec-l-sender');
    if (senderSel && state.overview && senderSel.options.length <= 1) {
      senderSel.innerHTML = '<option value="">All Senders</option>' + (state.overview.senders || []).map(function (s) {
        var v = s._id || '__env__';
        return '<option value="' + esc(v) + '">' + esc(s.email) + '</option>';
      }).join('');
    }
    var summary = d.summary || {};
    var sumEl = $('ec-logs-summary');
    if (sumEl) sumEl.innerHTML = '<span class="badge bg-success me-1">Sent: ' + (summary.sent_to_mail_service || 0) + '</span><span class="badge bg-danger me-1">Failed: ' + (summary.failed || 0) + '</span><span class="badge bg-primary me-1">Scheduled / Deferred: ' + (summary.deferred || 0) + '</span><span class="badge bg-dark">Total: ' + (summary.total || 0) + '</span>';
    var info = $('ec-logs-pageinfo');
    if (info) info.textContent = 'Page ' + (d.page || 1) + ' of ' + Math.max(1, d.pages || 1) + ' — ' + (d.total || 0) + ' row(s)';
    var rows = d.logs || [];
    if (!rows.length) { tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-3">No mail logs found</td></tr>'; return; }
    tbody.innerHTML = rows.map(function (r) {
      var stt = String(r.status || '');
      var color = stt === 'sent_to_mail_service' ? '#16a34a' : stt === 'failed' ? '#dc2626' : stt === 'deferred' ? '#2563eb' : '#64748b';
      var label = stt === 'sent_to_mail_service' ? 'Sent' : stt;
      return '<tr>' +
        '<td class="small">' + esc(r.created_at_ist || r.created_at || '—') + '</td>' +
        '<td class="small">' + esc(r.recipient || '') + '</td>' +
        '<td class="small">' + esc(r.subject || '') + '</td>' +
        '<td class="small">' + esc(r.email_type || '') + '</td>' +
        '<td class="small">' + esc(r.sender_email || 'Default SMTP') + '</td>' +
        '<td><span class="badge" style="background:' + color + ';color:#fff;">' + esc(label) + '</span></td>' +
        '<td class="small">' + esc(r.tag || '') + '</td>' +
        '<td class="small text-danger">' + esc(r.error_message || '') + '</td>' +
      '</tr>';
    }).join('');
  }
  function logsPrev() { if (state.logsPage > 1) loadLogs(state.logsPage - 1); }
  function logsNext() { loadLogs((state.logsPage || 1) + 1); }

  // ── Queue processor ──
  async function processQueue(silent) {
    if (!isAdmin()) return;
    var res = await api('/email-center/process', { method: 'POST', body: JSON.stringify({ limit: silent ? 10 : 25 }) });
    if (!res.success) { if (!silent) alert(res.message || 'Could not process queue.'); return; }
    var d = res.data || {};
    if (!silent) {
      alert('Queue processed.\nSent: ' + (d.sent || 0) + '\nFailed: ' + (d.failed || 0) + '\nDeferred: ' + (d.deferred || 0) + (d.quota_stop ? ('\nDaily limit reached (' + d.quota_stop + '); remaining mails moved to next day.') : ''));
    }
    if (!d.busy && ((d.processed || 0) > 0 || d.deferred)) {
      await loadOverview();
      var panel = $('ec-tab-campaigns');
      if (panel && !panel.classList.contains('d-none')) loadCampaigns(state.campaignsPage || 1);
      var logsPanel = $('ec-tab-logs');
      if (logsPanel && !logsPanel.classList.contains('d-none')) loadLogs(state.logsPage || 1);
      var openDetail = $('ec-detail-overlay');
      if (state.detailId && openDetail && openDetail.style.display !== 'none') loadDetail();
    }
  }

  function insertPlaceholder(token) {
    if (!token) return;
    var fmt = val('ec-format') === 'text' ? 'text' : 'html';
    if (fmt === 'text') {
      var t = $('ec-body-text');
      if (t) { t.value = (t.value || '') + ' ' + token; t.focus(); }
      return;
    }
    var h = $('ec-body-html');
    if (!h) return;
    var cur = window.AisuRTE ? AisuRTE.getValue(h) : h.value;
    var next = (cur || '') + ' ' + token;
    if (window.AisuRTE) AisuRTE.setValue(h, next); else h.value = next;
    h.focus();
  }

  window.EmailCenter = {
    init: init,
    insertPlaceholder: insertPlaceholder,
    refreshAll: refreshAll,
    onAudienceChange: onAudienceChange,
    onFormatChange: onFormatChange,
    onEventChange: onEventChange,
    checkAudience: checkAudience,
    sendTestCopy: sendTestCopy,
    submitCampaign: submitCampaign,
    loadCampaigns: loadCampaigns,
    campaignsPrev: campaignsPrev,
    campaignsNext: campaignsNext,
    openDetail: openDetail,
    closeDetail: closeDetail,
    loadDetail: loadDetail,
    approveCampaign: approveCampaign,
    rejectCampaign: rejectCampaign,
    cancelCampaign: cancelCampaign,
    loadSettings: loadSettings,
    saveLimits: saveLimits,
    loadSenders: loadSenders,
    resetSenderForm: resetSenderForm,
    editSender: editSender,
    saveSender: saveSender,
    setDefaultSender: setDefaultSender,
    testSender: testSender,
    deleteSender: deleteSender,
    loadLogs: loadLogs,
    logsPrev: logsPrev,
    logsNext: logsNext,
    processQueue: processQueue
  };
})();
