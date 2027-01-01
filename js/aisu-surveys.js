// =========================================================================
//  aisu-surveys.js — Shared Dynamic Survey & Form Builder Module
//  Reused identically in BOTH Super Admin (admin.html) and Org Member (org_members.html)
//  Backend enforces all RBAC, approval workflows, versioning & permissions.
// =========================================================================
(function () {
  const Q_TYPES = [
    ['short_text', 'Short Answer'], ['paragraph', 'Paragraph'], ['single_choice', 'Single Choice (Radio)'],
    ['multi_choice', 'Multiple Choice (Checkboxes)'], ['dropdown', 'Dropdown'], ['yes_no', 'Yes / No'],
    ['date_time', 'Date & Time'], ['time', 'Time'], ['number', 'Number'], ['email', 'Email'], ['phone', 'Phone Number'],
    ['url', 'Website URL'], ['rating', 'Rating Scale (1–5★)'], ['linear_scale', 'Linear Scale (1–10)'],
    ['choice_grid', 'Multiple Choice Grid'], ['checkbox_grid', 'Checkbox Grid'],
    ['file_upload', 'File Upload'], ['section_heading', 'Section Heading / Text']
  ];
  const esc = s => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
  const badge = st => {
    const m = { published:'bg-success', approved:'bg-info text-dark', pending_approval:'bg-warning text-dark', changes_requested:'bg-warning-subtle text-dark border', rejected:'bg-danger', closed:'bg-secondary', archived:'bg-dark', draft:'bg-light text-dark border' };
    return `<span class="badge ${m[st]||'bg-secondary'}">${esc((st||'draft').replace(/_/g,' '))}</span>`;
  };

  let _ctx = { containerId: 'surveys-module-root', isSuperAdmin: false, apiFetch: null, users: [] };
  let _surveys = [];
  let _editing = null;
  let _questions = [];

  window.initSurveyModule = async function (opts) {
    _ctx = Object.assign(_ctx, opts || {});
    const root = document.getElementById(_ctx.containerId);
    if (!root) return;
    ensureSurveyModalShell();
    root.innerHTML = `
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
          <h5 class="fw-700 mb-0"><i class="bi bi-clipboard2-data-fill me-2" style="color:var(--primary);"></i>Surveys &amp; Dynamic Form Builder</h5>
          <div class="small text-muted">${_ctx.isSuperAdmin ? 'Create, review, approve, publish, analyze, assign permissions & export all surveys.' : 'Create dynamic surveys, submit for Super Admin approval, share public links & view authorized responses.'}</div>
        </div>
        <div class="d-flex gap-2">
          <button class="btn btn-sm btn-outline-secondary" onclick="window._svReload()"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>
          <a href="surveys" target="_blank" class="btn btn-sm btn-outline-primary"><i class="bi bi-box-arrow-up-right me-1"></i>Public Page</a>
          <button class="btn btn-sm fw-600" style="background:var(--primary);color:#fff;" onclick="window._svOpenBuilder()"><i class="bi bi-plus-circle me-1"></i>Create Survey</button>
        </div>
      </div>
      <div id="sv-admin-kpis" class="row g-2 mb-3"></div>
      <div class="d-flex flex-wrap gap-2 mb-3">
        <input id="sv-adm-search" class="form-control form-control-sm" style="max-width:240px;" placeholder="Search surveys..." oninput="window._svRenderTable()">
        <select id="sv-adm-status" class="form-select form-select-sm" style="max-width:190px;" onchange="window._svRenderTable()">
          <option value="">All Statuses</option>
          <option value="published">Published</option><option value="pending_approval">Pending Approval</option>
          <option value="draft">Draft</option><option value="changes_requested">Changes Requested</option>
          <option value="approved">Approved</option><option value="closed">Closed</option>
          <option value="rejected">Rejected</option><option value="archived">Archived</option>
        </select>
      </div>
      <div class="table-responsive bg-white rounded-3 border">
        <table class="table table-sm table-hover align-middle mb-0">
          <thead class="table-light"><tr><th>Survey</th><th>Creator</th><th>Status</th><th>Responses</th><th>Views</th><th>Link</th><th>Actions</th></tr></thead>
          <tbody id="sv-adm-tbody"><tr><td colspan="7" class="text-center py-4 text-muted">Loading surveys...</td></tr></tbody>
        </table>
      </div>`;
    await window._svReload();
  };

  function ensureSurveyModalShell() {
    if (document.getElementById('svBuilderModal')) return;
    const div = document.createElement('div');
    div.innerHTML = `
      <div class="modal fade" id="svBuilderModal" tabindex="-1"><div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header bg-dark text-white"><h6 class="modal-title fw-700" id="sv-bm-title">Create Survey</h6><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
        <div class="modal-body" id="sv-bm-body"></div>
        <div class="modal-footer justify-content-between" id="sv-bm-footer"></div>
      </div></div></div>
      <div class="modal fade" id="svDetailModal" tabindex="-1"><div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header bg-dark text-white"><h6 class="modal-title fw-700" id="sv-dm-title">Survey Details</h6><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
        <div class="modal-body" id="sv-dm-body"></div>
      </div></div></div>`;
    document.body.appendChild(div);
  }

  window._svReload = async function () {
    const [r, vr] = await Promise.all([
      _ctx.apiFetch('/surveys'),
      _ctx.apiFetch('/track/views?type=survey').catch(() => ({ data: {} }))
    ]);
    _surveys = r?.data || [];
    window._surveyViewsMap = (vr && vr.data && typeof vr.data === 'object') ? vr.data : {};
    const kpi = document.getElementById('sv-admin-kpis');
    if (kpi) {
      const pub = _surveys.filter(s => s.status === 'published').length;
      const pend = _surveys.filter(s => s.status === 'pending_approval').length;
      const totalResp = _surveys.reduce((a, s) => a + Number(s.response_count || 0), 0);
      kpi.innerHTML = [
        ['Total Surveys', _surveys.length, 'text-primary'],
        ['Published Live', pub, 'text-success'],
        ['Pending Approval', pend, 'text-warning'],
        ['Total Responses', totalResp, 'text-info'],
      ].map(([l,v,c]) => `<div class="col-6 col-md-3"><div class="bg-white border rounded-3 p-2 text-center"><div class="fs-4 fw-800 ${c}">${v}</div><div class="small text-muted">${l}</div></div></div>`).join('');
    }
    window._svRenderTable();
  };

  window._svRenderTable = function () {
    const tb = document.getElementById('sv-adm-tbody');
    if (!tb) return;
    const q = (document.getElementById('sv-adm-search')?.value || '').toLowerCase();
    const st = (document.getElementById('sv-adm-status')?.value || '');
    const list = _surveys.filter(s => (!st || s.status === st) && (!q || `${s.title} ${s.survey_id} ${s.created_by_name}`.toLowerCase().includes(q)));
    if (!list.length) { tb.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted">No surveys found. Click "Create Survey" to build your first form!</td></tr>'; return; }
    const viewMap = window._surveyViewsMap || {};
    tb.innerHTML = list.map(s => {
      const p = s.permissions || {};
      const pubUrl = `${window.location.origin}/surveys?s=${encodeURIComponent(s.public_token)}`;
      const isPub = s.status === 'published';
      const views = Number(viewMap[s.survey_id] || viewMap[String(s._id || '')] || 0);
      return `<tr>
        <td><div class="fw-600">${esc(s.title)}</div><div class="small text-muted"><code>${esc(s.survey_id)}</code> · v${s.version||1} · ${(s.questions||[]).length} items</div>${s.sa_remarks?`<div class="small text-danger">Remarks: ${esc(s.sa_remarks)}</div>`:''}</td>
        <td class="small">${esc(s.created_by_name || '—')}<div class="text-muted">${esc(s.creator_designation || '')}</div></td>
        <td>${badge(s.status)}</td>
        <td class="fw-700">${s.response_count || 0}</td>
        <td class="fw-700"><i class="bi bi-eye me-1 text-muted"></i>${views}</td>
        <td class="small">${isPub ? `<button class="btn btn-xs btn-outline-primary py-0 px-2" onclick="navigator.clipboard?.writeText('${esc(pubUrl)}');alert('Survey link copied!')"><i class="bi bi-clipboard"></i> Copy</button> <a href="surveys?s=${encodeURIComponent(s.public_token)}" target="_blank" class="btn btn-xs btn-outline-secondary py-0 px-2">Open</a>` : '<span class="text-muted">Not live</span>'}</td>
        <td><div class="d-flex flex-wrap gap-1">
          ${p.can_edit ? `<button class="btn btn-xs btn-outline-dark py-0 px-2" onclick="window._svOpenBuilder('${esc(s.survey_id)}')">Edit</button>` : ''}
          ${p.can_view_responses ? `<button class="btn btn-xs btn-outline-primary py-0 px-2" onclick="window._svOpenResponses('${esc(s.survey_id)}')">Responses</button>` : ''}
          ${p.can_view_analytics ? `<button class="btn btn-xs btn-outline-info py-0 px-2" onclick="window._svOpenAnalytics('${esc(s.survey_id)}')">Analytics</button>` : ''}
          ${_ctx.isSuperAdmin && s.status === 'pending_approval' ? `<button class="btn btn-xs btn-success py-0 px-2" onclick="window._svReview('${esc(s.survey_id)}')">Review</button>` : ''}
          ${!_ctx.isSuperAdmin && p.owner && ['draft','changes_requested','rejected'].includes(s.status) ? `<button class="btn btn-xs btn-warning py-0 px-2" onclick="window._svSubmitApproval('${esc(s.survey_id)}')">Submit</button>` : ''}
          ${((_ctx.isSuperAdmin && s.status !== 'published') || (!(_ctx.isSuperAdmin) && p.owner && s.status === 'approved')) ? `<button class="btn btn-xs btn-success py-0 px-2" onclick="window._svAction('${esc(s.survey_id)}','publish')">Publish</button>` : ''}
          ${(p.super_admin || p.owner) && s.status === 'published' ? `<button class="btn btn-xs btn-secondary py-0 px-2" onclick="window._svAction('${esc(s.survey_id)}','close')">Close</button>` : ''}
          ${(p.owner || _ctx.isSuperAdmin) ? `<button class="btn btn-xs btn-outline-secondary py-0 px-2" onclick="window._svOpenPerms('${esc(s.survey_id)}')">Share / Access</button>` : ''}
        </div></td>
      </tr>`;
    }).join('');
  };

  window._svOpenBuilder = async function (surveyId) {
    _editing = null;
    _questions = [{ id: 'q1', type: 'short_text', label: 'Your Name', required: true, options: [] }];
    if (surveyId) {
      const r = await _ctx.apiFetch('/surveys/' + encodeURIComponent(surveyId));
      if (!r.success) { alert(r.message || 'Could not load survey.'); return; }
      _editing = r.data;
      _questions = JSON.parse(JSON.stringify(_editing.questions || []));
    }
    const s = _editing || {};
    document.getElementById('sv-bm-title').textContent = _editing ? `Edit Survey: ${s.title} (v${s.version})` : 'Create New Dynamic Survey';
    document.getElementById('sv-bm-body').innerHTML = `
      <div class="row g-3 mb-3">
        <div class="col-md-6"><label class="form-label small fw-600">Survey Title *</label><input id="svf-title" class="form-control form-control-sm" value="${esc(s.title||'')}"></div>
        <div class="col-md-3"><label class="form-label small fw-600">Organization Label</label><input id="svf-org" class="form-control form-control-sm" value="${esc(s.org_label||'AISU4India')}"></div>
        <div class="col-md-3"><label class="form-label small fw-600">Header Image (optional)</label><input type="file" id="svf-img" class="form-control form-control-sm" accept="image/*"></div>
        <div class="col-12"><label class="form-label small fw-600">Description &amp; Instructions</label><textarea id="svf-desc" class="form-control form-control-sm" rows="2">${esc(s.description||'')}</textarea></div>
        <div class="col-md-3"><label class="form-label small fw-600">Start Date (UTC)</label><input type="datetime-local" id="svf-start" class="form-control form-control-sm" value="${esc((s.start_at||'').slice(0,16))}"></div>
        <div class="col-md-3"><label class="form-label small fw-600">Closing Date (UTC)</label><input type="datetime-local" id="svf-end" class="form-control form-control-sm" value="${esc((s.end_at||'').slice(0,16))}"></div>
        <div class="col-md-6"><label class="form-label small fw-600">Confirmation Message</label><input id="svf-conf" class="form-control form-control-sm" value="${esc(s.confirmation_msg||'Thank you! Your response has been recorded.')}"></div>
        <div class="col-md-6"><label class="form-label small fw-600">Privacy Notice</label><input id="svf-priv" class="form-control form-control-sm" value="${esc(s.privacy_notice||'Your response is stored securely by AISU4India and accessible only to authorized administrators.')}"></div>
        <div class="col-md-3 d-flex align-items-end"><div class="form-check"><input type="checkbox" class="form-check-input" id="svf-dup" ${s.allow_duplicates===0?'':'checked'}><label class="form-check-label small" for="svf-dup">Allow duplicate responses</label></div></div>
        <div class="col-md-3 d-flex align-items-end"><div class="form-check"><input type="checkbox" class="form-check-input" id="svf-cap" ${s.require_captcha===0?'':'checked'}><label class="form-check-label small" for="svf-cap">Enable spam CAPTCHA</label></div></div>
      </div>
      <div class="d-flex justify-content-between align-items-center mb-2">
        <h6 class="fw-700 mb-0">Form Questions (${_questions.length})</h6>
        <div class="d-flex gap-2">
          <button type="button" class="btn btn-sm btn-outline-info" onclick="window._svPreview()"><i class="bi bi-eye me-1"></i>Preview Form</button>
          <button type="button" class="btn btn-sm btn-primary" onclick="window._svAddQ()"><i class="bi bi-plus-lg me-1"></i>Add Question</button>
        </div>
      </div>
      <div id="svf-qlist"></div>`;
    document.getElementById('sv-bm-footer').innerHTML = `
      <button class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
      <div class="d-flex gap-2">
        <button class="btn btn-sm btn-dark" onclick="window._svSave(false,false)">Save Draft</button>
        ${_ctx.isSuperAdmin
          ? `<button class="btn btn-sm btn-success fw-600" onclick="window._svSave(true,false)"><i class="bi bi-check2-circle me-1"></i>Save &amp; Publish Live</button>`
          : `<button class="btn btn-sm btn-warning fw-600" onclick="window._svSave(false,true)"><i class="bi bi-send me-1"></i>Save &amp; Submit for Approval</button>`}
      </div>`;
    window._svRenderQuestions();
    bootstrap.Modal.getOrCreateInstance(document.getElementById('svBuilderModal')).show();
  };

  window._svRenderQuestions = function () {
    const box = document.getElementById('svf-qlist');
    if (!box) return;
    box.innerHTML = _questions.map((q, i) => {
      const needsOpts = ['single_choice','multi_choice','dropdown','choice_grid','checkbox_grid'].includes(q.type);
      const isGrid = ['choice_grid','checkbox_grid'].includes(q.type);
      const isScale = ['rating','linear_scale'].includes(q.type);
      const isChoice = ['single_choice','multi_choice','dropdown','choice_grid','checkbox_grid'].includes(q.type);
      return `<div class="border rounded-3 p-3 mb-2 bg-light">
        <div class="row g-2 align-items-center mb-2">
          <div class="col-md-5"><input class="form-control form-control-sm fw-600" placeholder="Question label *" value="${esc(q.label)}" oninput="_svSetQ(${i},'label',this.value)"></div>
          <div class="col-md-3"><select class="form-select form-select-sm" onchange="_svSetQ(${i},'type',this.value,true)">${Q_TYPES.map(([k,l])=>`<option value="${k}" ${q.type===k?'selected':''}>${l}</option>`).join('')}</select></div>
          <div class="col-md-2">${q.type!=='section_heading'?`<div class="form-check"><input type="checkbox" class="form-check-input" ${q.required?'checked':''} onchange="_svSetQ(${i},'required',this.checked)"><label class="form-check-label small">Required</label></div>`:'<span class="small text-muted">Section</span>'}</div>
          <div class="col-md-2 text-end">
            <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-1" title="Move Up" onclick="_svMoveQ(${i},-1)">↑</button>
            <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-1" title="Move Down" onclick="_svMoveQ(${i},1)">↓</button>
            <button type="button" class="btn btn-xs btn-outline-primary py-0 px-1" title="Duplicate" onclick="_svDupQ(${i})"><i class="bi bi-copy"></i></button>
            <button type="button" class="btn btn-xs btn-outline-danger py-0 px-1" title="Delete" onclick="_svDelQ(${i})"><i class="bi bi-trash"></i></button>
          </div>
        </div>
        <div class="row g-2">
          <div class="col-md-6"><input class="form-control form-control-sm" placeholder="Helper description / instructions (optional)" value="${esc(q.description||'')}" oninput="_svSetQ(${i},'description',this.value)"></div>
          <div class="col-md-3"><input class="form-control form-control-sm" placeholder="Show only if Q-ID = ..." value="${esc(q.show_if?.question_id||'')}" oninput="_svSetCond(${i},'question_id',this.value)"></div>
          <div class="col-md-3"><input class="form-control form-control-sm" placeholder="...equals value" value="${esc(q.show_if?.equals||'')}" oninput="_svSetCond(${i},'equals',this.value)"></div>
        </div>
        ${needsOpts ? `<div class="mt-2"><label class="small text-muted">Options (one per line):</label><textarea class="form-control form-control-sm" rows="2" oninput="_svSetQ(${i},'options',this.value.split('\\n').map(s=>s.trim()).filter(Boolean))">${esc((q.options||[]).join('\n'))}</textarea></div>` : ''}
        ${isScale ? `<div class="row g-2 mt-1"><div class="col-3"><input type="number" class="form-control form-control-sm" placeholder="Min" value="${q.scale_min??1}" oninput="_svSetQ(${i},'scale_min',Number(this.value))"></div><div class="col-3"><input type="number" class="form-control form-control-sm" placeholder="Max" value="${q.scale_max??(q.type==='rating'?5:10)}" oninput="_svSetQ(${i},'scale_max',Number(this.value))"></div><div class="col-3"><input class="form-control form-control-sm" placeholder="Low label" value="${esc(q.scale_low||'')}" oninput="_svSetQ(${i},'scale_low',this.value)"></div><div class="col-3"><input class="form-control form-control-sm" placeholder="High label" value="${esc(q.scale_high||'')}" oninput="_svSetQ(${i},'scale_high',this.value)"></div></div>` : ''}
        ${isGrid ? `<div class="mt-2"><label class="small text-muted">Rows (one per line):</label><textarea class="form-control form-control-sm" rows="2" oninput="_svSetQ(${i},'rows',this.value.split(String.fromCharCode(10)).map(s=>s.trim()).filter(Boolean))">${esc((q.rows||[]).join(String.fromCharCode(10)))}</textarea><div class="form-text">Options above are the columns. Rows are the questions.</div></div>` : ''}
        ${isChoice ? `<div class="form-check mt-2"><input type="checkbox" class="form-check-input" ${q.shuffle?'checked':''} onchange="_svSetQ(${i},'shuffle',this.checked)"><label class="form-check-label small">Shuffle option order for respondents</label></div>` : ''}
        ${['number','short_text'].includes(q.type) ? `<div class="row g-2 mt-1"><div class="col-3"><input class="form-control form-control-sm" placeholder="Min (optional)" value="${esc(q.min??'')}" oninput="_svSetQ(${i},'min',this.value)"></div><div class="col-3"><input class="form-control form-control-sm" placeholder="Max (optional)" value="${esc(q.max??'')}" oninput="_svSetQ(${i},'max',this.value)"></div><div class="col-6"><input class="form-control form-control-sm" placeholder="Format pattern (optional, e.g. [A-Za-z ]+)" value="${esc(q.pattern||'')}" oninput="_svSetQ(${i},'pattern',this.value)"></div></div>` : ''}
        <div class="small text-muted mt-1">Question ID (for branching): <code>${esc(q.id)}</code></div>
      </div>`;
    }).join('') || '<div class="text-center py-3 text-muted">No questions added yet.</div>';
  };
  window._svSetQ = (i, k, v, rerender) => { _questions[i][k] = v; if (rerender) window._svRenderQuestions(); };
  window._svSetCond = (i, k, v) => {
    if (!_questions[i].show_if) _questions[i].show_if = { question_id: '', equals: '' };
    _questions[i].show_if[k] = v.trim();
    if (!_questions[i].show_if.question_id) _questions[i].show_if = null;
  };
  window._svAddQ = () => { _questions.push({ id: 'q' + Date.now().toString(36).slice(-4), type: 'short_text', label: '', required: false, options: ['Option 1','Option 2'] }); window._svRenderQuestions(); };
  window._svDelQ = i => { _questions.splice(i, 1); window._svRenderQuestions(); };
  window._svDupQ = i => { const c = JSON.parse(JSON.stringify(_questions[i])); c.id = 'q' + Date.now().toString(36).slice(-4); _questions.splice(i+1, 0, c); window._svRenderQuestions(); };
  window._svMoveQ = (i, d) => { const j = i + d; if (j < 0 || j >= _questions.length) return; [_questions[i], _questions[j]] = [_questions[j], _questions[i]]; window._svRenderQuestions(); };
  window._svPreview = () => {
    const title = document.getElementById('svf-title')?.value || 'Untitled Survey';
    const html = _questions.map(q => `<div class="border rounded p-2 mb-2 bg-white"><strong>${esc(q.label||'Untitled')}</strong> ${q.required?'<span class="text-danger">*</span>':''} <span class="badge bg-light text-dark border ms-1">${esc(q.type)}</span>${q.description?`<div class="small text-muted">${esc(q.description)}</div>`:''}${(q.options||[]).length?`<div class="small text-muted mt-1">Options: ${esc(q.options.join(' · '))}</div>`:''}</div>`).join('');
    document.getElementById('sv-dm-title').textContent = 'Preview: ' + title;
    document.getElementById('sv-dm-body').innerHTML = `<p class="text-muted">${esc(document.getElementById('svf-desc')?.value||'')}</p>${html || '<div class="text-muted">No questions yet.</div>'}`;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('svDetailModal')).show();
  };

  window._svSave = async function (publishNow, submitNow) {
    const title = (document.getElementById('svf-title')?.value || '').trim();
    if (!title) { alert('Survey title is required.'); return; }
    const payload = {
      title,
      description: document.getElementById('svf-desc')?.value || '',
      org_label: document.getElementById('svf-org')?.value || 'AISU4India',
      start_at: document.getElementById('svf-start')?.value || '',
      end_at: document.getElementById('svf-end')?.value || '',
      confirmation_msg: document.getElementById('svf-conf')?.value || '',
      privacy_notice: document.getElementById('svf-priv')?.value || '',
      allow_duplicates: document.getElementById('svf-dup')?.checked ? 1 : 0,
      require_captcha: document.getElementById('svf-cap')?.checked ? 1 : 0,
      questions: _questions.filter(q => (q.label||'').trim() !== ''),
      publish_now: publishNow ? 1 : 0,
      submit_for_approval: submitNow ? 1 : 0,
    };
    const fd = new FormData();
    Object.entries(payload).forEach(([k, v]) => {
      if (k === 'questions') fd.append(k, JSON.stringify(v));
      else fd.append(k, v);
    });
    const imgInp = document.getElementById('svf-img');
    if (imgInp && imgInp.files && imgInp.files[0]) fd.append('header_image', imgInp.files[0]);
    const apiBase = (typeof API !== 'undefined' && API) ? API : '/backend-php/api';
    const authTok = localStorage.getItem('aisu_token') || '';
    const req = async (url, method) => {
      const res = await fetch(apiBase + url, { method, headers: { 'Authorization': 'Bearer ' + authTok }, body: fd });
      return res.json();
    };
    let r;
    if (_editing) {
      const sid = encodeURIComponent(_editing.survey_id);
      r = await req('/surveys/' + sid, 'POST');
      if (r.success && publishNow && _ctx.isSuperAdmin) r = await _ctx.apiFetch('/surveys/' + sid + '/publish', { method: 'POST' });
      if (r.success && submitNow && !_ctx.isSuperAdmin) await _ctx.apiFetch('/surveys/' + sid + '/submit-approval', { method: 'POST' });
    } else {
      r = await req('/surveys', 'POST');
    }
    alert(r.message || (r.success ? 'Saved!' : 'Failed.'));
    if (r.success) {
      bootstrap.Modal.getInstance(document.getElementById('svBuilderModal'))?.hide();
      window._svReload();
    }
  };

  window._svAction = async function (sid, act) {
    const r = await _ctx.apiFetch('/surveys/' + encodeURIComponent(sid) + '/' + act, { method: 'POST' });
    alert(r.message || (r.success ? 'Done.' : 'Failed.'));
    window._svReload();
  };
  window._svSubmitApproval = async sid => window._svAction(sid, 'submit-approval');

  window._svReview = async function (sid) {
    const s = _surveys.find(x => x.survey_id === sid);
    document.getElementById('sv-dm-title').textContent = 'Review Survey: ' + (s?.title || sid);
    document.getElementById('sv-dm-body').innerHTML = `
      <div class="mb-3">${(s?.questions||[]).map((q,i)=>`<div class="border rounded p-2 mb-1 small"><strong>${i+1}. ${esc(q.label)}</strong> (${esc(q.type)})${q.required?' <span class="text-danger">*</span>':''}${(q.options||[]).length?` — <em>${esc(q.options.join(', '))}</em>`:''}</div>`).join('')}</div>
      <label class="form-label small fw-600">Super Admin Remarks (shown to creator)</label>
      <textarea id="sv-rev-rem" class="form-control form-control-sm mb-3" rows="2"></textarea>
      <div class="d-flex gap-2 flex-wrap">
        <button class="btn btn-sm btn-success" onclick="_svDoReview('${esc(sid)}','publish')">Approve &amp; Publish Live</button>
        <button class="btn btn-sm btn-info text-dark" onclick="_svDoReview('${esc(sid)}','approve')">Approve Only</button>
        <button class="btn btn-sm btn-warning" onclick="_svDoReview('${esc(sid)}','request_changes')">Request Changes</button>
        <button class="btn btn-sm btn-danger" onclick="_svDoReview('${esc(sid)}','reject')">Reject</button>
      </div>`;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('svDetailModal')).show();
  };
  window._svDoReview = async (sid, decision) => {
    const remarks = document.getElementById('sv-rev-rem')?.value || '';
    const r = await _ctx.apiFetch('/surveys/' + encodeURIComponent(sid) + '/review', { method: 'POST', body: JSON.stringify({ decision, remarks }) });
    alert(r.message || (r.success ? 'Updated!' : 'Failed.'));
    if (r.success) { bootstrap.Modal.getInstance(document.getElementById('svDetailModal'))?.hide(); window._svReload(); }
  };

  window._svOpenResponses = async function (sid) {
    const r = await _ctx.apiFetch('/surveys/' + encodeURIComponent(sid) + '/responses');
    if (!r.success) { alert(r.message || 'Access denied.'); return; }
    const d = r.data;
    const qs = (d.questions || []).filter(q => q.type !== 'section_heading');
    document.getElementById('sv-dm-title').textContent = `Responses (${d.total}): ${d.title}`;
    document.getElementById('sv-dm-body').innerHTML = `
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div class="d-flex gap-2">
          <button class="btn btn-sm btn-success" onclick="window._svExport('${esc(sid)}','xlsx')"><i class="bi bi-file-earmark-excel me-1"></i>Excel (.xlsx)</button>
          <button class="btn btn-sm btn-outline-primary" onclick="window._svExport('${esc(sid)}','csv')"><i class="bi bi-filetype-csv me-1"></i>CSV</button>
          <button class="btn btn-sm btn-outline-dark" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print / PDF</button>
        </div>
        ${_ctx.isSuperAdmin && d.total > 0 ? `<button class="btn btn-sm btn-outline-danger" onclick="window._svDelAllResp('${esc(sid)}')"><i class="bi bi-trash me-1"></i>Delete All</button>` : ''}
      </div>
      <div class="table-responsive"><table class="table table-sm table-bordered small">
        <thead class="table-light"><tr><th>Ref ID</th><th>Ver</th><th>Submitted (UTC)</th>${qs.map(q=>`<th>${esc(q.label)}</th>`).join('')}${_ctx.isSuperAdmin?'<th>Del</th>':''}</tr></thead>
        <tbody>${d.responses.length ? d.responses.map(resp => `<tr>
          <td><code>${esc(resp.response_id)}</code></td><td>v${resp.version_num}</td><td>${esc(resp.submitted_at)}</td>
          ${qs.map(q => {
            const v = resp.answers?.[q.id];
            if (q.type === 'file_upload' && v) return `<td><a href="/backend-php/uploads/surveys/${encodeURIComponent(v)}" target="_blank">View File</a></td>`;
            return `<td>${esc(Array.isArray(v) ? v.join(', ') : (v ?? '—'))}</td>`;
          }).join('')}
          ${_ctx.isSuperAdmin ? `<td><button class="btn btn-xs btn-outline-danger py-0 px-1" onclick="window._svDelResp('${esc(sid)}','${esc(resp.response_id)}')">×</button></td>` : ''}
        </tr>`).join('') : `<tr><td colspan="${qs.length+4}" class="text-center py-4 text-muted">No responses submitted yet.</td></tr>`}</tbody>
      </table></div>`;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('svDetailModal')).show();
  };

  window._svDelResp = async (sid, rid) => {
    if (!confirm('Permanently delete response ' + rid + '? This action is audit-logged.')) return;
    await _ctx.apiFetch('/surveys/' + encodeURIComponent(sid) + '/responses/' + encodeURIComponent(rid), { method: 'DELETE' });
    window._svOpenResponses(sid); window._svReload();
  };
  window._svDelAllResp = async sid => {
    if (!confirm('Delete ALL responses for ' + sid + '? This action cannot be undone and is audit-logged.')) return;
    await _ctx.apiFetch('/surveys/' + encodeURIComponent(sid) + '/responses', { method: 'DELETE' });
    window._svOpenResponses(sid); window._svReload();
  };

  window._svExport = async (sid, fmt) => {
    const r = await _ctx.apiFetch('/surveys/' + encodeURIComponent(sid) + '/export?format=json');
    if (!r.success) { alert(r.message || 'Export denied.'); return; }
    const { filename, headers, rows } = r.data;
    if (fmt === 'xlsx' && window.XLSX) {
      const ws = window.XLSX.utils.aoa_to_sheet([headers, ...rows]);
      const wb = window.XLSX.utils.book_new();
      window.XLSX.utils.book_append_sheet(wb, ws, 'Responses');
      window.XLSX.writeFile(wb, filename + '.xlsx');
      return;
    }
    const csv = [headers, ...rows].map(row => row.map(c => `"${String(c??'').replace(/"/g,'""')}"`).join(',')).join('\n');
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob(['\uFEFF' + csv], { type: 'text/csv;charset=utf-8;' }));
    a.download = filename + '.csv'; a.click();
  };

  window._svOpenAnalytics = async function (sid) {
    const r = await _ctx.apiFetch('/surveys/' + encodeURIComponent(sid) + '/analytics');
    if (!r.success) { alert(r.message || 'Access denied.'); return; }
    const d = r.data;
    document.getElementById('sv-dm-title').textContent = `Analytics: ${d.title} (${d.total} responses)`;
    document.getElementById('sv-dm-body').innerHTML = `
      <div class="alert alert-light border small d-flex justify-content-between align-items-center">
        <span><strong>Total Responses:</strong> ${d.total} · <strong>Status:</strong> ${esc(d.status)}</span>
        <button class="btn btn-sm btn-outline-dark" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print Report</button>
      </div>
      ${(d.questions || []).map(q => `<div class="border rounded-3 p-3 mb-3 bg-white">
        <div class="d-flex justify-content-between"><strong>${esc(q.label)}</strong><span class="small text-muted">${q.answered} answered · ${q.unanswered} skipped${q.average!==null?` · Avg: <strong>${q.average}</strong>`:''}</span></div>
        ${(q.distribution||[]).length ? `<div class="mt-2">${q.distribution.map(x=>`<div class="mb-1"><div class="d-flex justify-content-between small"><span>${esc(x.label)}</span><span>${x.count} (${x.pct}%)</span></div><div class="progress" style="height:8px;"><div class="progress-bar" style="width:${x.pct}%;background:var(--primary);"></div></div></div>`).join('')}</div>` : ''}
        ${(q.samples||[]).length ? `<div class="mt-2 small">${q.samples.map(t=>`<div class="border-bottom py-1">${esc(t)}</div>`).join('')}</div>` : ''}
        ${Object.keys(q.top_keywords||{}).length ? `<div class="mt-2 d-flex flex-wrap gap-1">${Object.entries(q.top_keywords).map(([w,c])=>`<span class="badge bg-light text-dark border">${esc(w)} (${c})</span>`).join('')}</div>` : ''}
      </div>`).join('') || '<div class="text-muted text-center py-4">No analyzable questions yet.</div>'}`;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('svDetailModal')).show();
  };

  window._svOpenPerms = async function (sid) {
    const r = await _ctx.apiFetch('/surveys/' + encodeURIComponent(sid));
    if (!r.success) return;
    const assigned = r.data.assigned_users || [];
    const logs = r.data.audit_logs || [];
    let shareUsers = [];
    try { const u = await _ctx.apiFetch('/surveys/share-users'); shareUsers = u.data || []; } catch (e) {}
    const memberOpts = shareUsers.map(u => `<option value="${esc(u._id)}">${esc(u.name || u.email)} — ${esc(u.email)}${u.designation ? ' (' + esc(u.designation) + ')' : ''}</option>`).join('');
    document.getElementById('sv-dm-title').textContent = 'Share & Access: ' + r.data.title;
    document.getElementById('sv-dm-body').innerHTML = `
      <div class="alert alert-light border small"><strong>Share this form like Google Forms.</strong> Pick an organization member and choose what they can do. Members with Edit permission can change the survey questions.</div>
      <div class="row g-2 mb-3 align-items-end">
        <div class="col-md-4"><label class="form-label small fw-600">Select Member</label><select id="sv-pm-uid" class="form-select form-select-sm"><option value="">Choose a member...</option>${memberOpts}</select><input id="sv-pm-uid-manual" class="form-control form-control-sm mt-1" placeholder="Or paste user ID"></div>
        <div class="col-md-5 d-flex gap-3 small flex-wrap">
          <label><input type="checkbox" id="sv-pm-resp" checked> Responses</label>
          <label><input type="checkbox" id="sv-pm-ana" checked> Analytics</label>
          <label><input type="checkbox" id="sv-pm-exp"> Export</label>
          <label><input type="checkbox" id="sv-pm-ed"> Edit</label>
        </div>
        <div class="col-md-3"><button class="btn btn-sm btn-primary w-100" onclick="window._svGrantPerm('${esc(sid)}')">Grant / Update</button></div>
      </div>
      <div class="mb-3"><h6 class="fw-700 small">Assigned Members</h6>
      ${assigned.length ? assigned.map(a=>`<div class="d-flex justify-content-between align-items-center border rounded p-2 mb-1 small"><span><strong>${esc(a.user_name)}</strong> (${esc(a.user_email)}) · ${[a.can_view_responses?'Responses':'',a.can_view_analytics?'Analytics':'',a.can_export?'Export':'',a.can_edit?'Edit':''].filter(Boolean).join(', ')}</span><button class="btn btn-xs btn-outline-danger py-0 px-2" onclick="window._svRevokePerm('${esc(sid)}','${esc(a.user_id)}')">Revoke</button></div>`).join('') : '<div class="small text-muted">Only Super Admin and creator currently have access.</div>'}</div>
      <div><h6 class="fw-700 small">Survey Activity &amp; Audit History</h6>
      <div style="max-height:220px;overflow:auto;">${logs.map(l=>`<div class="border-bottom py-1 small"><code>${esc(l.created_at)}</code> · <strong>${esc(l.action)}</strong> by ${esc(l.actor_name)} — ${esc(l.details)}</div>`).join('') || '<div class="small text-muted">No history entries.</div>'}</div></div>`;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('svDetailModal')).show();
  };
  window._svGrantPerm = async sid => {
    const user_id = (document.getElementById('sv-pm-uid')?.value || document.getElementById('sv-pm-uid-manual')?.value || '').trim();
    if (!user_id) { alert('Select a member or enter a User ID.'); return; }
    const r = await _ctx.apiFetch('/surveys/' + encodeURIComponent(sid) + '/permissions', {
      method: 'POST',
      body: JSON.stringify({
        user_id,
        can_view_responses: document.getElementById('sv-pm-resp')?.checked ? 1 : 0,
        can_view_analytics: document.getElementById('sv-pm-ana')?.checked ? 1 : 0,
        can_export: document.getElementById('sv-pm-exp')?.checked ? 1 : 0,
        can_edit: document.getElementById('sv-pm-ed')?.checked ? 1 : 0,
      })
    });
    alert(r.message || (r.success ? 'Updated!' : 'Failed.'));
    if (r.success) window._svOpenPerms(sid);
  };
  window._svRevokePerm = async (sid, uid) => {
    await _ctx.apiFetch('/surveys/' + encodeURIComponent(sid) + '/permissions/' + encodeURIComponent(uid), { method: 'DELETE' });
    window._svOpenPerms(sid);
  };
})();
