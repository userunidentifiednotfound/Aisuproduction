/* =============================================================
   aisu-consent.js — DPDP Act consent banner + footer visitor count
   Shows cookies / privacy / refund disclaimer on first visit until
   the visitor chooses Accept All, Necessary Only or Reject All.
   ============================================================= */
(function () {
  'use strict';
  var KEY = 'aisu_consent_v1';
  var API = '/backend-php/api';
  var STYLE_ID = 'aisu-consent-style';

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (m) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m];
    });
  }
  function readConsent() {
    try { return JSON.parse(localStorage.getItem(KEY) || 'null'); } catch (e) { return null; }
  }
  function saveConsent(choice) {
    var data = { choice: choice, at: new Date().toISOString() };
    try { localStorage.setItem(KEY, JSON.stringify(data)); } catch (e) {}
    try { document.cookie = KEY + '=' + encodeURIComponent(choice) + '; max-age=31536000; path=/; SameSite=Lax'; } catch (e) {}
    return data;
  }
  function injectStyle() {
    if (document.getElementById(STYLE_ID)) return;
    var st = document.createElement('style');
    st.id = STYLE_ID;
    st.textContent =
      '#aisu-consent-overlay{position:fixed;inset:0;z-index:2147483647;background:rgba(15,23,42,.62);display:flex;align-items:flex-end;justify-content:center;padding:16px;font-family:Inter,system-ui,-apple-system,"Segoe UI",sans-serif}' +
      '#aisu-consent-box{background:#fff;color:#0f172a;width:min(760px,100%);border-radius:16px;box-shadow:0 24px 70px rgba(0,0,0,.42);overflow:hidden;animation:aisuConsentUp .28s ease-out}' +
      '@keyframes aisuConsentUp{from{transform:translateY(24px);opacity:0}to{transform:translateY(0);opacity:1}}' +
      '#aisu-consent-box .ac-head{display:flex;align-items:center;gap:10px;padding:16px 20px 10px;border-bottom:1px solid #f1f5f9}' +
      '#aisu-consent-box .ac-head h4{margin:0;font-size:1.02rem;font-weight:800;color:#0f172a}' +
      '#aisu-consent-box .ac-body{padding:14px 20px;font-size:.84rem;line-height:1.6;color:#334155;max-height:46vh;overflow:auto}' +
      '#aisu-consent-box .ac-body p{margin:0 0 8px}' +
      '#aisu-consent-box .ac-body a{color:#ea580c;font-weight:600;text-decoration:underline}' +
      '#aisu-consent-box .ac-actions{display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-end;padding:12px 20px 16px;border-top:1px solid #f1f5f9;background:#f8fafc}' +
      '#aisu-consent-box .ac-btn{border:0;border-radius:8px;padding:9px 16px;font-size:.8rem;font-weight:700;cursor:pointer}' +
      '#aisu-consent-box .ac-btn-necessary{background:#fff;color:#0f172a;border:1px solid #cbd5e1}' +
      '#aisu-consent-box .ac-btn-reject{background:#fff;color:#b91c1c;border:1px solid #fecaca}' +
      '#aisu-consent-box .ac-btn-accept{background:#ff6f0f;color:#fff}' +
      '.aisu-visitors-block{position:absolute;top:0;left:50%;transform:translateX(-50%);z-index:5;display:inline-flex;flex-direction:column;align-items:center;gap:5px;padding:7px 12px 9px;border-radius:0 0 12px 12px;background:linear-gradient(180deg,#0a1424 0%,#0f1c33 100%);border:1px solid rgba(255,111,15,.42);border-top:0;box-shadow:0 10px 26px rgba(0,0,0,.45),inset 0 0 0 1px rgba(255,255,255,.04);pointer-events:none}' +
      '.aisu-visitors-block .aisu-visitors-label{font-size:.6rem;font-weight:800;letter-spacing:.16em;text-transform:uppercase;color:#ff9a4d;line-height:1;font-family:Inter,system-ui,-apple-system,"Segoe UI",sans-serif}' +
      '.aisu-visitors-block .aisu-visitors-digits{display:inline-flex;gap:4px;perspective:600px}' +
      '.aisu-visitors-block .aisu-digit{position:relative;display:inline-flex;align-items:center;justify-content:center;width:26px;height:36px;border-radius:5px;background:linear-gradient(180deg,#1c2a44 0%,#131f36 49%,#0b1424 50%,#101c31 100%);color:#fff;font-family:"Saira","Segoe UI",sans-serif;font-weight:800;font-size:1.25rem;line-height:1;border:1px solid rgba(255,255,255,.14);text-shadow:0 1px 2px rgba(0,0,0,.65);box-shadow:0 4px 10px rgba(0,0,0,.5),inset 0 1px 0 rgba(255,255,255,.14),inset 0 -1px 0 rgba(0,0,0,.45);transform-origin:50% 50%;backface-visibility:hidden;transition:transform .19s ease-in}' +
      '.aisu-visitors-block .aisu-digit::after{content:"";position:absolute;left:0;right:0;top:50%;height:1px;background:rgba(0,0,0,.65);box-shadow:0 1px 0 rgba(255,255,255,.06);pointer-events:none}' +
      '.aisu-visitors-block .aisu-digit.is-flipping{transform:rotateX(90deg)}' +
      '.aisu-visitors-block .aisu-digit.is-flipping-in{transition:none;transform:rotateX(-90deg)}' +
      'footer.aisu-has-visitors{position:relative}' +
      'footer.aisu-footer.aisu-has-visitors{padding-top:92px}' +
      'footer.aisu-has-visitors:not(.aisu-footer){padding-top:88px !important}' +
      '@media (max-width:560px){#aisu-consent-box .ac-actions{justify-content:stretch}#aisu-consent-box .ac-btn{flex:1 1 100%}.aisu-visitors-block{padding:6px 9px 8px;gap:4px}.aisu-visitors-block .aisu-visitors-digits{gap:3px}.aisu-visitors-block .aisu-digit{width:22px;height:31px;font-size:1.05rem}}';
    document.head.appendChild(st);
  }

  function buildBanner() {
    if (document.getElementById('aisu-consent-overlay')) return;
    injectStyle();
    var overlay = document.createElement('div');
    overlay.id = 'aisu-consent-overlay';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-label', 'Cookies, privacy policy and disclaimer');
    overlay.innerHTML =
      '<div id="aisu-consent-box">' +
        '<div class="ac-head"><span style="font-size:1.3rem;">🍪</span><h4>Cookies, Privacy Policy &amp; Disclaimer</h4></div>' +
        '<div class="ac-body">' +
          '<p>Welcome to <strong>AISU4India</strong>. Before you continue, please read our <a href="/privacy-policy" target="_blank" rel="noopener">Privacy Policy</a>, <a href="/refund-policy" target="_blank" rel="noopener">Refund Policy</a> and this disclaimer under the <strong>Digital Personal Data Protection (DPDP) Act, 2023</strong>.</p>' +
          '<p>We use <strong>necessary cookies</strong> to keep the website, login, forms and security working. With your consent, we may also use cookies and similar technologies to understand website usage and improve our services. We do not sell your personal data. You can withdraw your consent at any time.</p>' +
          '<p><strong>Disclaimer:</strong> Information on this website is provided for AISU membership, events, competitions, certificates and student welfare purposes. AISU is a student organisation and does not promise any government benefit, job or admission. Content, rules and events may change without prior notice.</p>' +
          '<p>Choose an option below to continue. We will remember your choice on this device and will not show this notice again until you change your preferences. You may reopen it anytime from the footer link <strong>Cookie Settings</strong>.</p>' +
        '</div>' +
        '<div class="ac-actions">' +
          '<button type="button" class="ac-btn ac-btn-necessary" data-consent="necessary">Necessary Cookies Only</button>' +
          '<button type="button" class="ac-btn ac-btn-reject" data-consent="reject">Reject All</button>' +
          '<button type="button" class="ac-btn ac-btn-accept" data-consent="all">Accept All</button>' +
        '</div>' +
      '</div>';
    document.body.appendChild(overlay);
    overlay.querySelectorAll('[data-consent]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        saveConsent(btn.getAttribute('data-consent'));
        overlay.remove();
        document.dispatchEvent(new CustomEvent('aisu-consent-chosen', { detail: { choice: btn.getAttribute('data-consent') } }));
        loadVisitorCount();
      });
    });
  }

  function isPublicFooterPage() {
    var p = (location.pathname || '').toLowerCase();
    var f = p.split('/').pop() || 'index.html';
    var skip = ['login.html','login','admin.html','admin','org_members.html','org_members','org-dashboard.html','org-dashboard','my-account.html','my-account','quiz-room.html','quiz-room'];
    return skip.indexOf(f) === -1;
  }

  function makeTile(ch) {
    var t = document.createElement('span');
    t.className = 'aisu-digit';
    t.textContent = ch;
    return t;
  }

  function flipTile(tile, ch) {
    if (tile._flipping) { tile._pending = ch; return; }
    if (tile.textContent === ch) return;
    tile._flipping = true;
    tile.classList.add('is-flipping');
    setTimeout(function () {
      var next = tile._pending != null ? tile._pending : ch;
      tile._pending = null;
      tile.textContent = next;
      tile.classList.remove('is-flipping');
      tile.classList.add('is-flipping-in');
      void tile.offsetWidth;
      tile.classList.remove('is-flipping-in');
      tile._flipping = false;
      if (tile._pending != null) flipTile(tile, tile._pending);
    }, 190);
  }

  function renderDigits(n) {
    var wrap = document.getElementById('aisu-visitors-digits');
    if (!wrap) return;
    var num = Number(n || 0);
    if (!isFinite(num) || num < 0) num = 0;
    var str = String(Math.floor(num));
    if (str.length < 6) str = ('000000' + str).slice(-6);
    var prev = wrap.getAttribute('data-value') || '';
    if (wrap.children.length !== str.length) {
      wrap.innerHTML = '';
      for (var i = 0; i < str.length; i++) wrap.appendChild(makeTile(str[i]));
    } else {
      for (var j = 0; j < str.length; j++) {
        if (str[j] !== prev[j]) flipTile(wrap.children[j], str[j]);
      }
    }
    wrap.setAttribute('data-value', str);
  }

  function ensureFooterExtras() {
    if (!isPublicFooterPage()) return;
    if (document.getElementById('aisu-footer-extra')) return;
    injectStyle();

    // Cookie Settings link placed with Privacy / Refund footer links.
    if (!document.getElementById('aisu-cookie-settings-link')) {
      var priv = document.querySelector('footer a[href*="privacy-policy"]') || document.querySelector('a[href*="privacy-policy"]');
      if (priv && priv.parentNode) {
        var cs = document.createElement('a');
        cs.href = '#';
        cs.id = 'aisu-cookie-settings-link';
        cs.className = priv.className || 'footer-link';
        cs.textContent = 'Cookie Settings';
        cs.addEventListener('click', function (e) { e.preventDefault(); buildBanner(); });
        priv.parentNode.insertBefore(cs, priv.nextSibling);
      }
    }

    // Flip-tile visitors counter at the top-centre of the footer, on the animated border.
    var footer = document.querySelector('footer.aisu-footer');
    if (!footer) {
      var fs = document.querySelectorAll('footer');
      footer = fs.length ? fs[fs.length - 1] : null;
    }
    if (footer) {
      footer.classList.add('aisu-has-visitors');
      var block = document.createElement('div');
      block.id = 'aisu-footer-extra';
      block.className = 'aisu-visitors-block';
      block.setAttribute('role', 'group');
      block.setAttribute('aria-label', 'Visitors counter');
      block.innerHTML = '<span class="aisu-visitors-label">Visitors</span><div class="aisu-visitors-digits" id="aisu-visitors-digits"></div>';
      footer.insertBefore(block, footer.firstChild);
      renderDigits(0);
    }
  }

  function getVisitorId() {
    var k = 'aisu_visitor_id';
    try {
      var v = localStorage.getItem(k);
      if (!v) { v = 'v' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10); localStorage.setItem(k, v); }
      return v;
    } catch (e) { return ''; }
  }

  var _visitorPosted = false;
  function postVisit() {
    if (_visitorPosted) return;
    _visitorPosted = true;
    var c = readConsent();
    var vid = getVisitorId();
    try {
      fetch(API + '/track/visit', {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, keepalive: true,
        body: JSON.stringify({ visitor_id: vid, path: location.pathname, consent: c ? c.choice : '' })
      }).then(function (r) { return r.json(); }).then(function (j) {
        if (j && j.success && j.data) renderVisitorCount(j.data);
      }).catch(function () {});
    } catch (e) {}
  }
  function renderVisitorCount(d) {
    renderDigits(Number(d && d.visitors ? d.visitors : 0));
  }
  function loadVisitorCount() {
    fetch(API + '/track/visitors', { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (j) {
      if (j && j.success && j.data) renderVisitorCount(j.data);
    }).catch(function () {});
  }

  function init() {
    ensureFooterExtras();
    var existing = readConsent();
    if (!existing) buildBanner();
    if (!existing || existing.choice === 'all') postVisit();
    else loadVisitorCount();
  }

  window.aisuTrackView = function (type, id) {
    if (!type || !id) return Promise.resolve(0);
    try {
      return fetch(API + '/track/view', {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, keepalive: true,
        body: JSON.stringify({ type: String(type), id: String(id) })
      }).then(function (r) { return r.json(); }).then(function (j) {
        return (j && j.success && j.data && Number(j.data.views)) || 0;
      }).catch(function () { return 0; });
    } catch (e) { return Promise.resolve(0); }
  };
  window.aisuGetViews = function (type, id) {
    return fetch(API + '/track/views?type=' + encodeURIComponent(type) + '&id=' + encodeURIComponent(id), { cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) { return (j && j.success && j.data && Number(j.data.views)) || 0; })
      .catch(function () { return 0; });
  };

  window.AISUConsent = {
    open: buildBanner,
    get: readConsent,
    set: function (choice) { var d = saveConsent(choice); var o = document.getElementById('aisu-consent-overlay'); if (o) o.remove(); loadVisitorCount(); return d; }
  };

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
