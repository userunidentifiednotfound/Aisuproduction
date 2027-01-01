/* =============================================================
   AISU Jurisdiction Cascade Helper
   State -> District -> Mandal -> Village -> Institute
   - Data comes only from Jurisdiction Mapping & State Codes.
   - Every field is a searchable dropdown (search inside the field).
   - "Other (not listed)" asks for the name for State/District/
     Mandal/Village. For Institute it opens the college details form.
   ============================================================= */
(function (global) {
    'use strict';

    const API = '/backend-php/api';
    const _jsonCache = new Map();

    async function fetchJson(path, opts) {
        const method = ((opts && opts.method) || 'GET').toUpperCase();
        if (method === 'GET' && opts === undefined) {
            const hit = _jsonCache.get(path);
            if (hit && Date.now() - hit.t < 60000) return hit.d;
        }
        try {
            const res = await fetch(API + path, opts);
            if (!res.ok) return [];
            const j = await res.json();
            const d = Array.isArray(j && j.data) ? j.data : [];
            if (method === 'GET' && opts === undefined) _jsonCache.set(path, { t: Date.now(), d: d });
            return d;
        } catch (e) {
            return [];
        }
    }

    function esc(s) {
        return String(s || '').replace(/[&<>"']/g, c => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[c]));
    }

    function ensureBaseStyles() {
        if (document.getElementById('aisu-juri-base-style')) return;
        const st = document.createElement('style');
        st.id = 'aisu-juri-base-style';
        st.textContent = `
          .aisu-combo-wrap{position:relative;width:100%;}
          .aisu-combo-input{width:100%;}
          .aisu-combo-list{display:none;position:absolute;left:0;right:0;top:100%;margin-top:2px;background:#fff;border:1px solid #cbd5e1;border-radius:8px;box-shadow:0 10px 28px rgba(15,23,42,.16);max-height:240px;overflow-y:auto;z-index:1600;padding:4px;}
          .aisu-combo-list.show{display:block;}
          .aisu-combo-item{padding:7px 9px;border-radius:6px;font-size:.84rem;cursor:pointer;color:#0f172a;}
          .aisu-combo-item:hover,.aisu-combo-item.active{background:#fff7ed;color:#c2410c;}
          .aisu-combo-item.other{color:#64748b;font-style:italic;border-top:1px solid #f1f5f9;margin-top:2px;}
          .aisu-combo-empty{padding:7px 9px;font-size:.8rem;color:#94a3b8;}
          .aisu-juri-search{width:100%;}
        `;
        document.head.appendChild(st);
    }

    // Searchable dropdown inside the field for SELECT and INPUT controls.
    function enhanceSearch(el) {
        if (!el) return;
        ensureBaseStyles();
        const isSelect = el.tagName === 'SELECT';
        if (el.dataset.aisuSearch === '1') { refreshCombo(el); return; }
        el.dataset.aisuSearch = '1';

        if (isSelect) {
            const wrap = document.createElement('div');
            wrap.className = 'aisu-combo-wrap';
            el.parentNode.insertBefore(wrap, el);
            wrap.appendChild(el);

            const inp = document.createElement('input');
            inp.type = 'search';
            inp.className = 'form-control aisu-combo-input';
            inp.autocomplete = 'off';
            inp.setAttribute('role', 'combobox');
            inp.setAttribute('aria-autocomplete', 'list');
            if (el.id) inp.setAttribute('data-combo-for', el.id);
            const firstOpt = el.options[0];
            inp.placeholder = (firstOpt && firstOpt.textContent.trim()) || 'Search and select...';
            if (el.required) {
                el.dataset.aisuRequired = '1';
                el.required = false;
                inp.required = true;
            }
            const list = document.createElement('div');
            list.className = 'aisu-combo-list';
            wrap.insertBefore(list, el);
            wrap.insertBefore(inp, list);
            el.style.display = 'none';

            const sync = () => {
                const v = el.value || '';
                if (!v) { inp.value = ''; return; }
                const opt = Array.from(el.options).find(o => o.value === v);
                inp.value = opt ? opt.textContent.trim() : v;
            };
            const renderList = (q) => {
                const query = (q || '').trim().toLowerCase();
                const opts = Array.from(el.options).filter(o => o.textContent.trim() !== '' || o.value === '');
                const filtered = opts.filter(o => !query || o.textContent.toLowerCase().includes(query) || String(o.value).toLowerCase().includes(query));
                list.innerHTML = filtered.length
                    ? filtered.map(o => `<div class="aisu-combo-item${o.value === '__other__' ? ' other' : ''}" data-val="${esc(o.value)}">${esc(o.textContent.trim())}</div>`).join('')
                    : '<div class="aisu-combo-empty">No match. Choose Other (not listed).</div>';
                list.classList.add('show');
            };
            const choose = (val) => {
                el.value = val;
                el._aisuApplying = true;
                el.dispatchEvent(new Event('change', { bubbles: true }));
                el._aisuApplying = false;
                sync();
                list.classList.remove('show');
                if (inp.setCustomValidity) inp.setCustomValidity('');
            };
            inp.addEventListener('focus', () => renderList(inp.value === syncText(el) ? '' : inp.value));
            inp.addEventListener('input', () => renderList(inp.value));
            inp.addEventListener('keydown', (e) => {
                if (e.key === 'Escape') { list.classList.remove('show'); sync(); }
                if (e.key === 'Enter') {
                    const first = list.querySelector('.aisu-combo-item');
                    if (first && list.classList.contains('show')) { e.preventDefault(); choose(first.dataset.val); }
                }
            });
            inp.addEventListener('blur', () => {
                setTimeout(() => {
                    list.classList.remove('show');
                    const typed = inp.value.trim().toLowerCase();
                    if (typed) {
                        const exact = Array.from(el.options).find(o => o.textContent.trim().toLowerCase() === typed);
                        if (exact && exact.value !== el.value) { choose(exact.value); return; }
                    }
                    sync();
                }, 160);
            });
            list.addEventListener('mousedown', (e) => {
                const item = e.target.closest('.aisu-combo-item');
                if (!item) return;
                e.preventDefault();
                choose(item.dataset.val);
            });
            const form = el.closest('form');
            if (form && !form.dataset.aisuComboBound) {
                form.dataset.aisuComboBound = '1';
                form.addEventListener('submit', () => {
                    form.querySelectorAll('select[data-aisu-search="1"][data-aisu-required="1"]').forEach(sel => {
                        const combo = sel.parentNode && sel.parentNode.querySelector('.aisu-combo-input');
                        if (combo && !sel.value) combo.setCustomValidity('Please select an option from the list.');
                        else if (combo) combo.setCustomValidity('');
                    });
                }, true);
            }
            el._aisuSync = sync;
            sync();
        } else {
            // INPUT: searchable dropdown attached to the same field.
            const parent = el.parentNode;
            if (!parent) return;
            const wrap = document.createElement('div');
            wrap.className = 'aisu-combo-wrap';
            parent.insertBefore(wrap, el);
            wrap.appendChild(el);
            const list = document.createElement('div');
            list.className = 'aisu-combo-list';
            wrap.appendChild(list);
            el.classList.add('aisu-combo-input');
            el.setAttribute('role', 'combobox');
            el.setAttribute('aria-autocomplete', 'list');
            el.setAttribute('autocomplete', 'off');

            const getItems = () => Array.isArray(el._aisuItems) ? el._aisuItems : [];
            const renderList = (q) => {
                const query = (q || '').trim().toLowerCase();
                const items = getItems();
                const filtered = items.filter(x => !query || x.toLowerCase().includes(query));
                let html = filtered.slice(0, 300).map(x => `<div class="aisu-combo-item" data-val="${esc(x)}">${esc(x)}</div>`).join('');
                if (!query || 'other (not listed)'.includes(query) || 'other'.includes(query)) {
                    html += '<div class="aisu-combo-item other" data-val="Other (not listed)">Other (not listed)</div>';
                }
                if (!html) html = '<div class="aisu-combo-empty">No match. Choose Other (not listed) or type the name.</div>';
                list.innerHTML = html;
                list.classList.add('show');
            };
            const choose = (val) => {
                el.value = val;
                el._aisuApplying = true;
                el.dispatchEvent(new Event('input', { bubbles: true }));
                el.dispatchEvent(new Event('change', { bubbles: true }));
                el._aisuApplying = false;
                list.classList.remove('show');
            };
            el.addEventListener('focus', () => renderList(''));
            el.addEventListener('input', () => { if (!el._aisuApplying) renderList(el.value); });
            el.addEventListener('keydown', (e) => {
                if (e.key === 'Escape') list.classList.remove('show');
                if (e.key === 'Enter') {
                    const first = list.querySelector('.aisu-combo-item');
                    if (first && list.classList.contains('show') && getItems().some(x => x.toLowerCase() === el.value.trim().toLowerCase())) {
                        e.preventDefault(); list.classList.remove('show');
                    }
                }
            });
            el.addEventListener('blur', () => setTimeout(() => list.classList.remove('show'), 160));
            list.addEventListener('mousedown', (e) => {
                const item = e.target.closest('.aisu-combo-item');
                if (!item) return;
                e.preventDefault();
                choose(item.dataset.val);
            });
            el._aisuSync = () => {};
        }
    }

    function syncText(el) {
        const opt = Array.from(el.options).find(o => o.value === (el.value || ''));
        return opt ? opt.textContent.trim() : '';
    }

    function refreshCombo(el) {
        if (!el) return;
        const wrap = el.parentNode && el.parentNode.classList.contains('aisu-combo-wrap') ? el.parentNode : null;
        if (el.tagName === 'SELECT') {
            const inp = wrap ? wrap.querySelector('.aisu-combo-input') : null;
            const firstOpt = el.options[0];
            if (inp) {
                inp.placeholder = (firstOpt && firstOpt.textContent.trim()) || 'Search and select...';
                if (typeof el._aisuSync === 'function') el._aisuSync();
            }
        }
    }

    function populateControl(el, items, placeholder, valueKey, labelKey, keepVal) {
        if (!el) return;
        const vals = items.map(it => {
            if (typeof it === 'string') return { v: it, l: it, id: '' };
            return { v: it[valueKey] || it.name || '', l: it[labelKey] || it.name || '', id: it._id || '' };
        });
        if (el.tagName === 'SELECT') {
            const prev = keepVal !== undefined ? keepVal : el.value;
            el.innerHTML = `<option value="">${esc(placeholder)}</option>` +
                vals.map(x => `<option value="${esc(x.v)}"${x.id ? ` data-id="${esc(x.id)}"` : ''}>${esc(x.l)}</option>`).join('') +
                `<option value="__other__">Other (not listed)</option>`;
            if (prev && prev !== '__other__') {
                const has = Array.from(el.options).some(o => o.value === prev);
                if (has) el.value = prev;
                else if (prev !== placeholder) {
                    const opt = document.createElement('option');
                    opt.value = prev; opt.textContent = prev;
                    el.appendChild(opt);
                    el.value = prev;
                }
            }
            enhanceSearch(el);
            refreshCombo(el);
        } else if (el.tagName === 'INPUT') {
            el._aisuItems = vals.map(x => String(x.v)).filter(Boolean);
            enhanceSearch(el);
            // Keep the visible value; placeholder comes from the original HTML field.
        }
    }

    // ── Other Name Prompt (for State/District/Mandal/Village) ──
    let otherState = { el: null, role: '' };
    function ensureOtherNameUi() {
        ensureBaseStyles();
        if (document.getElementById('aisuOtherNameOverlay')) return;
        const wrap = document.createElement('div');
        wrap.id = 'aisuOtherNameOverlay';
        wrap.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:2147483500;display:none;align-items:flex-start;justify-content:center;padding:40px 12px;';
        wrap.innerHTML = `
          <div style="background:#fff;border-radius:14px;width:100%;max-width:460px;box-shadow:0 20px 60px rgba(0,0,0,.35);overflow:hidden;font-family:system-ui,-apple-system,sans-serif;">
            <div style="background:#0f172a;color:#fff;padding:12px 18px;display:flex;justify-content:space-between;align-items:center;">
              <strong id="aisuOtherNameTitle">Enter name</strong>
              <button type="button" onclick="AISUJurisdiction.closeOtherName()" style="background:none;border:0;color:#fff;font-size:1.3rem;cursor:pointer;">&times;</button>
            </div>
            <div style="padding:16px 18px;">
              <label id="aisuOtherNameLabel" style="font-size:.78rem;font-weight:700;color:#334155;display:block;margin-bottom:5px;">Name *</label>
              <input type="text" id="aisuOtherNameInput" style="width:100%;border:1px solid #cbd5e1;border-radius:8px;padding:9px 11px;font-size:.9rem;" placeholder="Type the name">
              <div id="aisuOtherNameMsg" style="font-size:.8rem;font-weight:600;margin-top:8px;min-height:16px;"></div>
              <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
                <button type="button" onclick="AISUJurisdiction.closeOtherName()" style="border:0;border-radius:7px;padding:8px 14px;font-weight:700;font-size:.84rem;background:#e2e8f0;color:#0f172a;cursor:pointer;">Cancel</button>
                <button type="button" onclick="AISUJurisdiction.saveOtherName()" style="border:0;border-radius:7px;padding:8px 14px;font-weight:700;font-size:.84rem;background:#ff6f0f;color:#fff;cursor:pointer;">Save</button>
              </div>
            </div>
          </div>`;
        document.body.appendChild(wrap);
        const inp = document.getElementById('aisuOtherNameInput');
        inp.addEventListener('keydown', e => {
            if (e.key === 'Enter') { e.preventDefault(); saveOtherName(); }
            if (e.key === 'Escape') closeOtherName();
        });
    }
    function openOtherName(el, role) {
        ensureOtherNameUi();
        otherState = { el, role };
        const titles = { state: 'Enter State / UT name', district: 'Enter District name', mandal: 'Enter Mandal name', village: 'Enter Village name' };
        const labels = { state: 'State / UT name *', district: 'District name *', mandal: 'Mandal name *', village: 'Village name *' };
        const placeholders = { state: 'e.g. Bihar', district: 'e.g. West Champaran', mandal: 'e.g. Chanpatia', village: 'e.g. Dubwaliya' };
        document.getElementById('aisuOtherNameTitle').textContent = titles[role] || 'Enter name';
        document.getElementById('aisuOtherNameLabel').textContent = labels[role] || 'Name *';
        const inp = document.getElementById('aisuOtherNameInput');
        inp.placeholder = placeholders[role] || 'Type the name';
        inp.value = '';
        document.getElementById('aisuOtherNameMsg').textContent = '';
        document.getElementById('aisuOtherNameOverlay').style.display = 'flex';
        setTimeout(() => inp.focus(), 50);
    }
    function closeOtherName() {
        const ov = document.getElementById('aisuOtherNameOverlay');
        if (ov) ov.style.display = 'none';
        const el = otherState.el;
        if (el && (el.value === '__other__' || el.value === 'Other (not listed)')) {
            applySelectedValue(el, '', true);
        }
        otherState = { el: null, role: '' };
    }
    function saveOtherName() {
        const inp = document.getElementById('aisuOtherNameInput');
        const msg = document.getElementById('aisuOtherNameMsg');
        const name = (inp.value || '').trim();
        if (!name) { msg.style.color = '#dc2626'; msg.textContent = 'Please enter the name.'; inp.focus(); return; }
        const el = otherState.el;
        const role = otherState.role;
        if (el) {
            applySelectedValue(el, name);
            if (el._aisuSync) el._aisuSync();
        }
        const ov = document.getElementById('aisuOtherNameOverlay');
        if (ov) ov.style.display = 'none';
        otherState = { el: null, role: '' };
    }

    // ── College Request Modal (Institute only) ────────────────
    let modalState = { onDone: null, fieldEl: null, fieldRole: 'institute', instituteEl: null, context: {} };

    function ensureCollegeRequestUi() {
        if (document.getElementById('aisuCollegeReqOverlay')) return;
        ensureBaseStyles();
        const style = document.createElement('style');
        style.textContent = `
          #aisuCollegeReqOverlay{position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:2147483000;display:none;align-items:flex-start;justify-content:center;overflow-y:auto;padding:24px 12px;}
          #aisuCollegeReqOverlay.show{display:flex;}
          #aisuCollegeReqBox{background:#fff;border-radius:14px;width:100%;max-width:760px;box-shadow:0 20px 60px rgba(0,0,0,.35);font-family:system-ui,-apple-system,sans-serif;}
          #aisuCollegeReqBox .acr-head{background:#0f172a;color:#fff;padding:12px 18px;border-radius:14px 14px 0 0;display:flex;justify-content:space-between;align-items:center;}
          #aisuCollegeReqBox .acr-body{padding:16px 18px;max-height:72vh;overflow-y:auto;}
          #aisuCollegeReqBox .acr-foot{padding:12px 18px;border-top:1px solid #e2e8f0;display:flex;justify-content:flex-end;gap:8px;flex-wrap:wrap;}
          #aisuCollegeReqBox label{font-size:.76rem;font-weight:700;color:#334155;display:block;margin-bottom:3px;}
          #aisuCollegeReqBox input,#aisuCollegeReqBox select,#aisuCollegeReqBox textarea{width:100%;border:1px solid #cbd5e1;border-radius:7px;padding:7px 9px;font-size:.86rem;margin-bottom:8px;background:#fff;}
          #aisuCollegeReqBox .acr-row{display:grid;grid-template-columns:1fr 1fr;gap:10px;}
          #aisuCollegeReqBox .acr-row3{display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px;}
          @media(max-width:600px){#aisuCollegeReqBox .acr-row,#aisuCollegeReqBox .acr-row3{grid-template-columns:1fr;}}
          .acr-match{border:1px solid #fde68a;background:#fffbeb;border-radius:8px;padding:8px 10px;margin-bottom:6px;font-size:.8rem;}
          .acr-btn{border:0;border-radius:7px;padding:8px 14px;font-weight:700;font-size:.84rem;cursor:pointer;}
          .acr-btn.primary{background:#ff6f0f;color:#fff;}
          .acr-btn.light{background:#e2e8f0;color:#0f172a;}
          .acr-btn.mini{padding:3px 8px;font-size:.72rem;background:#0f172a;color:#fff;}
        `;
        document.head.appendChild(style);
        const wrap = document.createElement('div');
        wrap.id = 'aisuCollegeReqOverlay';
        wrap.innerHTML = `
        <div id="aisuCollegeReqBox" role="dialog" aria-modal="true" aria-label="Add new institute details">
          <div class="acr-head">
            <div><strong>Add New Institute / College Details</strong><div style="font-size:.72rem;color:#94a3b8;">Sent to Super Admin for approval. Official code is created as AISUSCU9[year][serial].</div></div>
            <button type="button" onclick="AISUJurisdiction.closeCollegeRequest()" style="background:none;border:0;color:#fff;font-size:1.3rem;cursor:pointer;">&times;</button>
          </div>
          <div class="acr-body">
            <div style="font-size:.76rem;color:#475569;margin-bottom:10px;">Fields marked * are mandatory. If a matching institute is found, it is shown below and attached to the request.</div>
            <div class="acr-row">
              <div><label>Institute Name * (full name of College or School)</label><input type="text" id="acr-name" placeholder="e.g. Government Degree College, Hyderabad"></div>
              <div><label>Type of Institute *</label><select id="acr-type"><option value="">Select type</option><option>School</option><option selected>College</option><option>Institute</option><option>University</option><option>Polytechnic</option><option>Other</option></select></div>
            </div>
            <div id="acr-matches" style="margin-bottom:8px;"></div>
            <div class="acr-row">
              <div><label>Head of Institute * (Principal / Director / VC name)</label><input type="text" id="acr-head" placeholder="Full name"></div>
              <div><label>Head Contact Number * (10-digit mobile)</label><input type="tel" id="acr-head-phone" maxlength="14" placeholder="10-digit mobile"></div>
            </div>
            <div class="acr-row">
              <div><label>Official Mail ID * (principal@college.edu)</label><input type="email" id="acr-email" placeholder="principal@college.edu"></div>
              <div><label>Office Contact Number (landline / office mobile)</label><input type="text" id="acr-office" placeholder="Optional"></div>
            </div>
            <div class="acr-row">
              <div><label>State</label><input type="text" id="acr-state" placeholder="State"></div>
              <div><label>District</label><input type="text" id="acr-district" placeholder="District"></div>
            </div>
            <div class="acr-row">
              <div><label>Mandal</label><input type="text" id="acr-mandal" placeholder="Mandal"></div>
              <div><label>Village</label><input type="text" id="acr-village" placeholder="Village"></div>
            </div>
            <div><label>Full Address *</label><textarea id="acr-address" rows="2" placeholder="Street, area, PIN code"></textarea></div>
            <div id="acr-msg" style="font-size:.82rem;font-weight:600;margin-top:4px;"></div>
          </div>
          <div class="acr-foot">
            <button type="button" class="acr-btn light" onclick="AISUJurisdiction.closeCollegeRequest()">Close</button>
            <button type="button" class="acr-btn primary" id="acr-submit" onclick="AISUJurisdiction.submitCollegeRequest()">Send Details to Super Admin</button>
          </div>
        </div>`;
        document.body.appendChild(wrap);
        const nameInp = document.getElementById('acr-name');
        let t = null;
        nameInp.addEventListener('input', () => {
            clearTimeout(t);
            t = setTimeout(loadMatches, 350);
        });
        ['acr-state', 'acr-district'].forEach(id => document.getElementById(id).addEventListener('change', loadMatches));
    }

    async function loadMatches() {
        const box = document.getElementById('acr-matches');
        if (!box) return;
        const name = (document.getElementById('acr-name')?.value || '').trim();
        const st = (document.getElementById('acr-state')?.value || '').trim();
        const di = (document.getElementById('acr-district')?.value || '').trim();
        if (!name && !st && !di) { box.innerHTML = ''; return; }
        const qp = new URLSearchParams();
        if (name) qp.set('name', name);
        if (st) qp.set('state', st);
        if (di) qp.set('district', di);
        const rows = await fetchJson('/colleges/match?' + qp.toString());
        if (!rows.length) { box.innerHTML = ''; return; }
        box.innerHTML = `<div style="font-size:.74rem;font-weight:700;color:#92400e;margin-bottom:4px;">Similar institutes already in database:</div>` +
            rows.slice(0, 5).map(m => `<div class="acr-match">
                <strong>${esc(m.institute_name)}</strong> <code>${esc(m.institute_code)}</code> <span>${esc(m.institute_type || '')}</span>
                <div style="color:#64748b;">${esc([m.village, m.mandal, m.district, m.state].filter(Boolean).join(', '))}</div>
                <button type="button" class="acr-btn mini" onclick="AISUJurisdiction.useExistingInstitute(${JSON.stringify(m.institute_name).replace(/"/g, '&quot;')})">Use this existing institute</button>
            </div>`).join('');
    }

    function useExistingInstitute(name) {
        const target = modalState.instituteEl || modalState.fieldEl;
        applySelectedValue(target, name);
        closeCollegeRequest();
    }

    function applySelectedValue(el, name, allowEmpty) {
        if (!el) return;
        if (name === '' && allowEmpty) {
            if (el.tagName === 'SELECT') {
                el.value = '';
                el._aisuApplying = true;
                el.dispatchEvent(new Event('change', { bubbles: true }));
                el._aisuApplying = false;
                if (el._aisuSync) el._aisuSync();
            } else {
                el.value = '';
            }
            return;
        }
        if (!name) return;
        if (el.tagName === 'SELECT') {
            let opt = Array.from(el.options).find(o => o.value === name || o.textContent.trim() === name);
            if (!opt) {
                opt = document.createElement('option');
                opt.value = name;
                opt.textContent = name;
                el.appendChild(opt);
            }
            el.value = opt.value;
            el._aisuApplying = true;
            el.dispatchEvent(new Event('change', { bubbles: true }));
            el._aisuApplying = false;
            if (el._aisuSync) el._aisuSync();
        } else {
            el.value = name;
            el._aisuApplying = true;
            el.dispatchEvent(new Event('input', { bubbles: true }));
            el.dispatchEvent(new Event('change', { bubbles: true }));
            el._aisuApplying = false;
            if (el._aisuSync) el._aisuSync();
        }
    }

    function openCollegeRequest(prefill) {
        ensureCollegeRequestUi();
        prefill = prefill || {};
        const ctx = prefill.context || {};
        const set = (id, v) => { const el = document.getElementById(id); if (el && v) el.value = v; };
        ['acr-name', 'acr-type', 'acr-head', 'acr-head-phone', 'acr-email', 'acr-office', 'acr-state', 'acr-district', 'acr-mandal', 'acr-village', 'acr-address'].forEach(id => { const el = document.getElementById(id); if (el) el.value = ''; });
        modalState.fieldEl = prefill.fieldEl || null;
        modalState.fieldRole = prefill.fieldRole || 'institute';
        modalState.instituteEl = prefill.instituteEl || null;
        modalState.context = ctx;
        set('acr-state', prefill.state || ctx.state || '');
        set('acr-district', prefill.district || ctx.district || '');
        set('acr-mandal', prefill.mandal || ctx.mandal || '');
        set('acr-village', prefill.village || ctx.village || '');
        set('acr-name', prefill.name || '');
        if (prefill.type) set('acr-type', prefill.type);
        document.getElementById('acr-msg').innerHTML = '';
        document.getElementById('acr-matches').innerHTML = '';
        document.getElementById('acr-submit').disabled = false;
        document.getElementById('aisuCollegeReqOverlay').classList.add('show');
        setTimeout(() => { if (!document.getElementById('acr-name').value) document.getElementById('acr-name').focus(); else loadMatches(); }, 60);
    }

    function closeCollegeRequest() {
        const ov = document.getElementById('aisuCollegeReqOverlay');
        if (ov) ov.classList.remove('show');
        const el = modalState.fieldEl;
        if (el && (el.value === '__other__' || el.value === 'Other (not listed)')) {
            applySelectedValue(el, '', true);
        }
    }

    async function submitCollegeRequest() {
        const msg = document.getElementById('acr-msg');
        const payload = {
            institute_name: document.getElementById('acr-name').value.trim(),
            institute_type: document.getElementById('acr-type').value,
            head_name: document.getElementById('acr-head').value.trim(),
            head_contact: document.getElementById('acr-head-phone').value.trim(),
            email: document.getElementById('acr-email').value.trim(),
            office_contact: document.getElementById('acr-office').value.trim(),
            state: document.getElementById('acr-state').value.trim(),
            district: document.getElementById('acr-district').value.trim(),
            mandal: document.getElementById('acr-mandal').value.trim(),
            village: document.getElementById('acr-village').value.trim(),
            address: document.getElementById('acr-address').value.trim(),
        };
        const missing = [];
        if (!payload.institute_name) missing.push('Institute Name');
        if (!payload.institute_type) missing.push('Type of Institute');
        if (!payload.head_name) missing.push('Head of Institute');
        if (!payload.head_contact) missing.push('Head Contact Number');
        if (!payload.email) missing.push('Official Mail ID');
        if (!payload.address) missing.push('Full Address');
        if (missing.length) { msg.innerHTML = `<span style="color:#dc2626;">Required: ${esc(missing.join(', '))}.</span>`; return; }
        if (!/^\d{10}$/.test(payload.head_contact.replace(/\D/g, '').replace(/^91(?=\d{10}$)/, ''))) {
            msg.innerHTML = '<span style="color:#dc2626;">Head Contact Number must be a 10-digit mobile number.</span>'; return;
        }
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(payload.email)) {
            msg.innerHTML = '<span style="color:#dc2626;">Official Mail ID is not valid.</span>'; return;
        }
        const btn = document.getElementById('acr-submit');
        btn.disabled = true;
        msg.innerHTML = '<span style="color:#475569;">Sending request...</span>';
        const headers = { 'Content-Type': 'application/json' };
        const tok = localStorage.getItem('aisu_token') || '';
        if (tok) headers['Authorization'] = 'Bearer ' + tok;
        try {
            const r = await fetch(API + '/colleges/requests', { method: 'POST', headers, body: JSON.stringify(payload) }).then(x => x.json());
            if (!r.success) {
                btn.disabled = false;
                msg.innerHTML = `<span style="color:#dc2626;">${esc(r.message || 'Could not send request.')}</span>`;
                return;
            }
            const matches = r.data?.matches || [];
            if (matches.length) {
                document.getElementById('acr-matches').innerHTML = `<div style="font-size:.74rem;font-weight:700;color:#92400e;margin-bottom:4px;">Matches found and attached to this request:</div>` +
                    matches.map(m => `<div class="acr-match"><strong>${esc(m.institute_name)}</strong> <code>${esc(m.institute_code)}</code> <span>${esc(m.institute_type || '')}</span><div style="color:#64748b;">${esc([m.village, m.mandal, m.district, m.state].filter(Boolean).join(', '))}</div><button type="button" class="acr-btn mini" onclick="AISUJurisdiction.useExistingInstitute(${JSON.stringify(m.institute_name).replace(/"/g, '&quot;')})">Use this existing institute</button></div>`).join('');
            }
            msg.innerHTML = `<span style="color:#16a34a;">${esc(r.message || 'Request sent to Super Admin for approval.')}</span>`;
            if (modalState.instituteEl) applySelectedValue(modalState.instituteEl, payload.institute_name);
            if (modalState.fieldEl && modalState.fieldEl !== modalState.instituteEl) {
                const val = modalState.fieldRole === 'institute' ? payload.institute_name : payload[modalState.fieldRole];
                if (val) applySelectedValue(modalState.fieldEl, val);
            }
            btn.disabled = false;
        } catch (e) {
            btn.disabled = false;
            msg.innerHTML = '<span style="color:#dc2626;">Network error. Please try again.</span>';
        }
    }

    async function initJurisdictionSelects(opts) {
        opts = opts || {};
        const pick = sel => typeof sel === 'string' ? document.querySelector(sel) : sel;
        const stateEl  = pick(opts.state);
        const distEl   = pick(opts.district);
        const mandalEl = pick(opts.mandal);
        const villEl   = pick(opts.village);
        const instEl   = pick(opts.institute);

        if (!stateEl) return;

        // Upgrade every jurisdiction field to a searchable dropdown now.
        [stateEl, distEl, mandalEl, villEl, instEl].forEach(el => { if (el) enhanceSearch(el); });

        const states = await fetchJson('/jurisdictions/states');
        if (states.length) {
            populateControl(stateEl, states, 'Select State / UT', 'name', 'name');
        }

        function attachOther(el, role) {
            if (!el || el.dataset.aisuOtherBound === '1') return;
            el.dataset.aisuOtherBound = '1';
            const handler = () => {
                const v = (el.value || '').trim();
                if (v === '__other__' || v === 'Other (not listed)') {
                    if (role === 'institute') {
                        const ctx = {
                            state: stateEl ? (stateEl.value === '__other__' ? '' : stateEl.value) : '',
                            district: distEl ? (distEl.value === '__other__' ? '' : distEl.value) : '',
                            mandal: mandalEl ? (mandalEl.value === '__other__' ? '' : mandalEl.value) : '',
                            village: villEl ? (villEl.value === '__other__' ? '' : villEl.value) : '',
                        };
                        openCollegeRequest({ fieldEl: el, fieldRole: role, instituteEl: instEl || null, context: ctx });
                    } else {
                        openOtherName(el, role);
                    }
                }
            };
            el.addEventListener('change', handler);
            if (el.tagName === 'INPUT') el.addEventListener('input', handler);
        }
        attachOther(stateEl, 'state');
        attachOther(distEl, 'district');
        attachOther(mandalEl, 'mandal');
        attachOther(villEl, 'village');
        attachOther(instEl, 'institute');

        async function loadDistricts() {
            if (!distEl) return;
            const st = (stateEl.value || '').trim();
            if (!st || st === '__other__') { populateControl(distEl, [], 'Select District', 'name', 'name', ''); return; }
            const dists = await fetchJson('/jurisdictions/districts?state=' + encodeURIComponent(st));
            populateControl(distEl, dists, dists.length ? 'Select District' : 'No districts mapped. Choose Other if not listed', 'name', 'name');
            if (mandalEl) populateControl(mandalEl, [], 'Select Mandal', 'name', 'name', '');
            if (villEl) populateControl(villEl, [], 'Select Village', 'name', 'name', '');
        }

        async function loadMandals() {
            if (!mandalEl) return;
            const st = (stateEl.value || '').trim();
            const di = distEl ? (distEl.value || '').trim() : '';
            if (!di || di === '__other__') { populateControl(mandalEl, [], 'Select Mandal', 'name', 'name', ''); return; }
            const rows = await fetchJson('/jurisdictions/mandals?state=' + encodeURIComponent(st) + '&district=' + encodeURIComponent(di));
            populateControl(mandalEl, rows, rows.length ? 'Select Mandal' : 'No mandals mapped. Choose Other if not listed', 'name', 'name');
            if (villEl) populateControl(villEl, [], 'Select Village', 'name', 'name', '');
        }

        async function loadVillages() {
            if (!villEl) return;
            const di = distEl ? (distEl.value || '').trim() : '';
            const ma = mandalEl ? (mandalEl.value || '').trim() : '';
            if (!ma || ma === '__other__') { populateControl(villEl, [], 'Select Village', 'name', 'name', ''); return; }
            const rows = await fetchJson('/jurisdictions/villages?district=' + encodeURIComponent(di) + '&mandal=' + encodeURIComponent(ma));
            populateControl(villEl, rows, rows.length ? 'Select Village' : 'No villages mapped. Choose Other if not listed', 'name', 'name');
        }

        async function loadInstitutes() {
            if (!instEl) return;
            const params = new URLSearchParams();
            if (stateEl && stateEl.value.trim() && stateEl.value !== '__other__') params.set('state', stateEl.value.trim());
            if (distEl && distEl.value.trim() && distEl.value !== '__other__') params.set('district', distEl.value.trim());
            if (mandalEl && mandalEl.value.trim() && mandalEl.value !== '__other__') params.set('mandal', mandalEl.value.trim());
            if (villEl && villEl.value.trim() && villEl.value !== '__other__') params.set('village', villEl.value.trim());
            const rows = await fetchJson('/jurisdictions/institutes?' + params.toString());
            populateControl(instEl, rows, rows.length ? 'Select Institute / College' : 'No institutes mapped. Choose Other to add', 'institute_name', 'institute_name');
        }

        const alreadyBound = stateEl.dataset.aisuJuriBound === '1';
        if (!alreadyBound) {
            stateEl.dataset.aisuJuriBound = '1';
            const bind = (el, fn) => {
                if (!el) return;
                el.addEventListener('change', fn);
            };
            bind(stateEl, () => { const v = stateEl.value; if (v === '__other__') return; loadDistricts(); loadInstitutes(); });
            bind(distEl, () => { const v = distEl.value; if (v === '__other__') return; loadMandals(); loadInstitutes(); });
            bind(mandalEl, () => { const v = mandalEl.value; if (v === '__other__') return; loadVillages(); loadInstitutes(); });
            bind(villEl, () => { if (villEl.value !== '__other__') loadInstitutes(); });
        }

        if (stateEl.value && stateEl.value.trim() && stateEl.value !== '__other__') {
            loadDistricts();
            loadInstitutes();
        } else if (instEl) {
            loadInstitutes();
        }
    }

    global.AISUJurisdiction = {
        initJurisdictionSelects,
        fetchJson,
        openCollegeRequest,
        closeCollegeRequest,
        submitCollegeRequest,
        useExistingInstitute,
        closeOtherName,
        saveOtherName
    };
})(window);
