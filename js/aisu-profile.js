/* =============================================================
   AISU Profile Panel (shared by admin, org members, my-account)
   - Loads /api/account/profile
   - Updates own details via POST /api/account/profile
   - Uploads / changes profile photo via POST /api/account/profile/photo
   ============================================================= */
(function (global) {
  'use strict';

  const API = '/backend-php/api';
  let stylesAdded = false;

  function addStyles() {
    if (stylesAdded || document.getElementById('aisu-profile-styles')) return;
    stylesAdded = true;
    const st = document.createElement('style');
    st.id = 'aisu-profile-styles';
    st.textContent = `
      .ap-wrap{font-family:system-ui,-apple-system,sans-serif;}
      .ap-grid{display:grid;grid-template-columns:260px 1fr;gap:20px;align-items:start;}
      @media(max-width:900px){.ap-grid{grid-template-columns:1fr;}}
      .ap-card{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:18px;box-shadow:0 2px 10px rgba(15,23,42,.04);}
      .ap-side{text-align:center;}
      .ap-avatar-wrap{position:relative;width:120px;height:120px;margin:0 auto 12px;}
      .ap-avatar{width:120px;height:120px;border-radius:50%;object-fit:cover;border:4px solid #ff6f0f;background:#f1f5f9;display:flex;align-items:center;justify-content:center;font-size:2.4rem;font-weight:800;color:#64748b;overflow:hidden;}
      .ap-avatar img{width:100%;height:100%;object-fit:cover;border-radius:50%;}
      .ap-photo-btn{display:inline-flex;align-items:center;gap:6px;background:#0f172a;color:#fff;border-radius:8px;padding:7px 13px;font-size:.8rem;font-weight:700;cursor:pointer;margin-top:4px;}
      .ap-photo-btn:hover{background:#1e293b;}
      .ap-name{font-weight:800;font-size:1.05rem;color:#0f172a;margin-top:6px;}
      .ap-sub{font-size:.82rem;color:#64748b;margin-top:2px;}
      .ap-meta{margin-top:12px;text-align:left;font-size:.8rem;color:#334155;}
      .ap-meta div{display:flex;justify-content:space-between;gap:8px;padding:5px 0;border-bottom:1px dashed #e2e8f0;}
      .ap-meta span:first-child{color:#64748b;}
      .ap-meta span:last-child{font-weight:600;text-align:right;word-break:break-word;}
      .ap-title{font-weight:800;font-size:1rem;margin:0 0 4px;color:#0f172a;}
      .ap-hint{font-size:.8rem;color:#64748b;margin:0 0 14px;}
      .ap-row{display:grid;grid-template-columns:1fr 1fr;gap:12px;}
      .ap-row3{display:grid;grid-template-columns:1fr 1fr 1fr;gap:12px;}
      @media(max-width:700px){.ap-row,.ap-row3{grid-template-columns:1fr;}}
      .ap-field{margin-bottom:10px;}
      .ap-field label{display:block;font-size:.76rem;font-weight:700;color:#334155;margin-bottom:4px;}
      .ap-field input,.ap-field select,.ap-field textarea{width:100%;border:1px solid #cbd5e1;border-radius:8px;padding:8px 10px;font-size:.87rem;background:#fff;}
      .ap-field input:focus,.ap-field select:focus,.ap-field textarea:focus{outline:2px solid rgba(255,111,15,.25);border-color:#ff6f0f;}
      .ap-field input[readonly]{background:#f8fafc;color:#64748b;}
      .ap-msg{font-size:.82rem;font-weight:600;margin-top:8px;min-height:18px;}
      .ap-msg.ok{color:#16a34a;}
      .ap-msg.err{color:#dc2626;}
      .ap-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:12px;}
      .ap-btn{border:0;border-radius:8px;padding:9px 18px;font-weight:700;font-size:.86rem;cursor:pointer;background:#ff6f0f;color:#fff;}
      .ap-btn:disabled{opacity:.6;cursor:not-allowed;}
      .ap-btn.light{background:#e2e8f0;color:#0f172a;}
    `;
    document.head.appendChild(st);
  }

  function esc(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  }

  function token() { return localStorage.getItem('aisu_token') || ''; }
  function initOf(name) { const n = String(name || 'U').trim(); return (n[0] || 'U').toUpperCase(); }

  function saveLocalUser(data) {
    try {
      const old = JSON.parse(localStorage.getItem('aisu_user') || '{}') || {};
      Object.assign(old, {
        name: data.name || old.name,
        mobile: data.mobile ?? old.mobile,
        state: data.state ?? old.state,
        district: data.district ?? old.district,
        mandal: data.mandal ?? old.mandal,
        village: data.village ?? old.village,
        institution: data.institution ?? old.institution,
        photo: data.photo ?? old.photo
      });
      localStorage.setItem('aisu_user', JSON.stringify(old));
    } catch (e) {}
    window.dispatchEvent(new CustomEvent('aisu:profile-updated', { detail: data }));
  }

  function render(container, data, opts) {
    const photoHtml = data.photo_url
      ? `<img src="${esc(data.photo_url)}?v=${Date.now()}" alt="Profile photo">`
      : esc(initOf(data.name));
    const idLabel = data.member_id || data.student_id || '—';
    container.innerHTML = `
      <div class="ap-wrap">
        <div class="ap-grid">
          <div class="ap-card ap-side">
            <div class="ap-avatar-wrap">
              <div class="ap-avatar" id="ap-avatar">${photoHtml}</div>
            </div>
            <label class="ap-photo-btn" for="ap-photo-input">
              <i class="bi bi-camera-fill"></i> <span id="ap-photo-label">${data.photo_url ? 'Change Photo' : 'Add Photo'}</span>
            </label>
            <input type="file" id="ap-photo-input" accept="image/jpeg,image/png,image/webp,image/gif" style="display:none;">
            <div class="ap-name" id="ap-display-name">${esc(data.name || '—')}</div>
            <div class="ap-sub" id="ap-display-sub">${esc(data.designation || data.role || 'Member')}</div>
            <div class="ap-meta">
              ${idLabel !== '—' ? `<div><span>ID</span><span>${esc(idLabel)}</span></div>` : ''}
              <div><span>Email</span><span>${esc(data.email || '—')}</span></div>
              <div><span>Role</span><span>${esc(String(data.role || 'user').replace('_', ' '))}</span></div>
            </div>
          </div>
          <div class="ap-card">
            <div class="ap-title"><i class="bi bi-person-vcard me-2" style="color:#ff6f0f;"></i>My Profile Details</div>
            <p class="ap-hint">You can edit your personal and contact details here. Member ID, designation and email are managed by the administration.</p>
            <form id="ap-form" autocomplete="off">
              <div class="ap-row">
                <div class="ap-field"><label>Full Name *</label><input type="text" id="ap-name" value="${esc(data.name || '')}" required maxlength="255"></div>
                <div class="ap-field"><label>Email (read-only)</label><input type="email" id="ap-email" value="${esc(data.email || '')}" readonly></div>
              </div>
              <div class="ap-row3">
                <div class="ap-field"><label>Mobile Number (10 digits)</label><input type="tel" id="ap-mobile" value="${esc(data.mobile || '')}" placeholder="10-digit mobile" maxlength="10"></div>
                <div class="ap-field"><label>Gender</label><select id="ap-gender">
                  <option value="">Select</option>
                  ${['Male', 'Female', 'Other', 'Prefer not to say'].map(g => `<option value="${g}" ${data.gender === g ? 'selected' : ''}>${g}</option>`).join('')}
                </select></div>
                <div class="ap-field"><label>Date of Birth</label><input type="date" id="ap-dob" value="${esc(data.dob || '')}"></div>
              </div>
              <div class="ap-row">
                <div class="ap-field"><label>State</label><input type="text" id="ap-state" value="${esc(data.state || '')}" placeholder="Select or search state"></div>
                <div class="ap-field"><label>District</label><input type="text" id="ap-district" value="${esc(data.district || '')}" placeholder="Select or search district"></div>
              </div>
              <div class="ap-row3">
                <div class="ap-field"><label>Mandal</label><input type="text" id="ap-mandal" value="${esc(data.mandal || '')}" placeholder="Mandal"></div>
                <div class="ap-field"><label>Village / Area</label><input type="text" id="ap-village" value="${esc(data.village || '')}" placeholder="Village"></div>
                <div class="ap-field"><label>City</label><input type="text" id="ap-city" value="${esc(data.city || '')}" placeholder="City"></div>
              </div>
              <div class="ap-row">
                <div class="ap-field"><label>Institution / College / School</label><input type="text" id="ap-institution" value="${esc(data.institution || '')}" placeholder="Search or type institution"></div>
                <div class="ap-field"><label>PIN Code</label><input type="text" id="ap-pin" value="${esc(data.pin || '')}" placeholder="e.g. 500001" maxlength="8"></div>
              </div>
              <div class="ap-field"><label>Full Address</label><textarea id="ap-address" rows="2" placeholder="House / Street / Locality">${esc(data.address || '')}</textarea></div>
              <div class="ap-field"><label>Short Bio (optional)</label><textarea id="ap-bio" rows="2" maxlength="1000" placeholder="Tell us about yourself">${esc(data.bio || '')}</textarea></div>
              <div class="ap-actions">
                <button type="submit" class="ap-btn" id="ap-save-btn"><i class="bi bi-check-circle me-1"></i>Save Changes</button>
                <button type="button" class="ap-btn light" id="ap-refresh-btn"><i class="bi bi-arrow-clockwise me-1"></i>Reload</button>
              </div>
              <div class="ap-msg" id="ap-msg"></div>
            </form>
          </div>
        </div>
      </div>`;

    const $ = id => container.querySelector('#' + id);
    const msg = (text, ok) => { const m = $('ap-msg'); m.textContent = text || ''; m.className = 'ap-msg ' + (ok ? 'ok' : 'err'); };

    if (global.AISUJurisdiction) {
      try {
        global.AISUJurisdiction.initJurisdictionSelects({
          state: '#ap-state', district: '#ap-district', mandal: '#ap-mandal', village: '#ap-village', institute: '#ap-institution'
        });
      } catch (e) {}
    }

    $('ap-photo-input').addEventListener('change', async (ev) => {
      const file = ev.target.files && ev.target.files[0];
      ev.target.value = '';
      if (!file) return;
      if (file.size > 5 * 1024 * 1024) { msg('Photo must be under 5 MB.', false); return; }
      const label = $('ap-photo-label');
      const oldLabel = label.textContent;
      label.textContent = 'Uploading…';
      try {
        const fd = new FormData();
        fd.append('photo', file);
        const res = await fetch(API + '/account/profile/photo', {
          method: 'POST',
          headers: { 'Authorization': 'Bearer ' + token() },
          body: fd
        });
        const j = await res.json();
        if (!j.success) throw new Error(j.message || 'Could not upload photo.');
        const url = (j.data && j.data.photo_url) || '';
        data.photo = (j.data && j.data.photo) || data.photo;
        data.photo_url = url;
        $('ap-avatar').innerHTML = `<img src="${esc(url)}?v=${Date.now()}" alt="Profile photo">`;
        label.textContent = 'Change Photo';
        saveLocalUser(data);
        if (opts && typeof opts.onUpdated === 'function') opts.onUpdated(data);
        msg('Profile photo updated.', true);
      } catch (err) {
        label.textContent = oldLabel;
        msg(err.message || 'Could not upload photo.', false);
      }
    });

    $('ap-form').addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const btn = $('ap-save-btn');
      const name = $('ap-name').value.trim();
      const mobile = $('ap-mobile').value.replace(/\D/g, '');
      if (!name) { msg('Full name is required.', false); return; }
      if (mobile && mobile.length !== 10) { msg('Mobile number must be 10 digits.', false); return; }
      const pin = $('ap-pin').value.trim();
      if (pin && !/^\d{4,8}$/.test(pin)) { msg('PIN code must be 4 to 8 digits.', false); return; }
      const payload = {
        name,
        mobile,
        gender: $('ap-gender').value,
        dob: $('ap-dob').value,
        state: $('ap-state').value.trim(),
        district: $('ap-district').value.trim(),
        mandal: $('ap-mandal').value.trim(),
        village: $('ap-village').value.trim(),
        city: $('ap-city').value.trim(),
        institution: $('ap-institution').value.trim(),
        pin,
        address: $('ap-address').value.trim(),
        bio: $('ap-bio').value.trim()
      };
      btn.disabled = true;
      btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';
      try {
        const res = await fetch(API + '/account/profile', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + token() },
          body: JSON.stringify(payload)
        });
        const j = await res.json();
        if (!j.success) throw new Error(j.message || 'Could not update profile.');
        const updated = j.data || data;
        saveLocalUser(updated);
        if (opts && typeof opts.onUpdated === 'function') opts.onUpdated(updated);
        if (opts && opts.reloadOnSave) { await mount(container, opts); return; }
        render(container, updated, opts);
        const m = container.querySelector('#ap-msg');
        m.textContent = 'Profile saved successfully.';
        m.className = 'ap-msg ok';
      } catch (err) {
        msg(err.message || 'Could not update profile.', false);
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-check-circle me-1"></i>Save Changes';
      }
    });

    $('ap-refresh-btn').addEventListener('click', () => mount(container, opts));
  }

  async function mount(containerOrId, opts) {
    addStyles();
    const container = typeof containerOrId === 'string' ? document.getElementById(containerOrId) : containerOrId;
    if (!container) return;
    opts = opts || {};
    container.innerHTML = '<div class="text-center py-4 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Loading profile…</div>';
    try {
      const res = await fetch(API + '/account/profile', {
        headers: { 'Authorization': 'Bearer ' + token() }
      });
      const j = await res.json();
      if (!j.success) throw new Error(j.message || 'Could not load profile.');
      render(container, j.data || {}, opts);
    } catch (err) {
      container.innerHTML = `<div class="alert alert-danger small mb-0">${esc(err.message || 'Could not load profile.')}</div>`;
    }
  }

  global.AISUProfile = { mount };
})(window);
