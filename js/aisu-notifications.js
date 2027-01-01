// Shared AISU dashboard notification bell with unread badge and mark-as-read.
(function () {
  if (window.__aisuNotificationsLoaded) return;
  window.__aisuNotificationsLoaded = true;

  function apiBase() {
    return window.AISU_API_BASE || '/backend-php/api';
  }
  function getToken() {
    try { return localStorage.getItem('aisu_token') || ''; } catch (e) { return ''; }
  }
  function esc(v) {
    return String(v == null ? '' : v)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }
  function fmtTime(v) {
    if (!v) return '';
    var d = new Date(v);
    if (isNaN(d.getTime())) return String(v);
    return d.toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
  }
  function injectStyles() {
    if (document.getElementById('aisu-notif-styles')) return;
    var css = document.createElement('style');
    css.id = 'aisu-notif-styles';
    css.textContent = `
.aisu-notif-root{position:relative;display:inline-flex;align-items:center;}
.aisu-notif-btn{position:relative;width:38px;height:38px;border-radius:10px;border:1px solid #e2e8f0;background:#fff;color:#0f172a;display:inline-flex;align-items:center;justify-content:center;font-size:1.08rem;cursor:pointer;transition:background .2s,border-color .2s;}
.aisu-notif-btn:hover{background:#fff7ed;border-color:#fdba74;color:#ea580c;}
.aisu-notif-badge{position:absolute;top:-6px;right:-6px;min-width:18px;height:18px;padding:0 5px;border-radius:999px;background:#dc2626;color:#fff;font-size:.64rem;font-weight:800;line-height:18px;text-align:center;border:2px solid #fff;display:none;}
.aisu-notif-badge.show{display:inline-block;}
.aisu-notif-panel{position:absolute;right:0;top:calc(100% + 10px);width:370px;max-width:calc(100vw - 24px);max-height:460px;background:#fff;border:1px solid #e2e8f0;border-radius:14px;box-shadow:0 18px 50px rgba(15,23,42,.22);z-index:10050;display:none;overflow:hidden;}
.aisu-notif-panel.open{display:block;}
.aisu-notif-head{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:12px 14px;border-bottom:1px solid #eef2f7;background:#f8fafc;}
.aisu-notif-head strong{font-size:.86rem;color:#0f172a;}
.aisu-notif-markall{border:0;background:transparent;color:#ff6f0f;font-size:.75rem;font-weight:700;cursor:pointer;padding:2px 4px;}
.aisu-notif-markall:disabled{color:#94a3b8;cursor:default;}
.aisu-notif-list{max-height:400px;overflow-y:auto;}
.aisu-notif-item{position:relative;padding:11px 14px 11px 30px;border-bottom:1px solid #f1f5f9;cursor:pointer;background:#fff;}
.aisu-notif-item:last-child{border-bottom:0;}
.aisu-notif-item:hover{background:#fffaf5;}
.aisu-notif-item.unread{background:#fff7ed;}
.aisu-notif-dot{position:absolute;left:13px;top:17px;width:8px;height:8px;border-radius:50%;background:#ff6f0f;display:none;}
.aisu-notif-item.unread .aisu-notif-dot{display:block;}
.aisu-notif-title{font-size:.82rem;font-weight:600;color:#0f172a;line-height:1.35;}
.aisu-notif-item.unread .aisu-notif-title{font-weight:800;}
.aisu-notif-body{font-size:.76rem;color:#475569;line-height:1.45;margin-top:2px;}
.aisu-notif-meta{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:5px;}
.aisu-notif-time{font-size:.68rem;color:#64748b;}
.aisu-notif-readbtn{border:1px solid #fdba74;background:#fff;color:#c2410c;font-size:.67rem;font-weight:700;border-radius:6px;padding:2px 7px;cursor:pointer;}
.aisu-notif-readbtn:hover{background:#ffedd5;}
.aisu-notif-empty{padding:26px 16px;text-align:center;color:#64748b;font-size:.8rem;}
.aisu-notif-foot{padding:9px 14px;border-top:1px solid #eef2f7;text-align:center;background:#f8fafc;}
.aisu-notif-foot a{font-size:.75rem;font-weight:700;color:#c2410c;text-decoration:none;}
@media (max-width:576px){.aisu-notif-panel{position:fixed;left:12px;right:12px;top:68px;width:auto;}}
`;
    document.head.appendChild(css);
  }

  var bells = [];

  function NotifBell(root) {
    this.root = root;
    this.items = [];
    this.unread = 0;
    this.open = false;
    this.loading = false;
    injectStyles();
    root.classList.add('aisu-notif-root');
    root.innerHTML = '<button type="button" class="aisu-notif-btn" aria-label="Notifications" title="Notifications"><i class="bi bi-bell"></i><span class="aisu-notif-badge">0</span></button>' +
      '<div class="aisu-notif-panel" role="dialog" aria-label="Notifications">' +
      '<div class="aisu-notif-head"><strong>Notifications</strong><button type="button" class="aisu-notif-markall">Mark all as read</button></div>' +
      '<div class="aisu-notif-list"><div class="aisu-notif-empty">Loading…</div></div>' +
      '<div class="aisu-notif-foot"><a href="my-account#notifications">Open Notifications &amp; Security</a></div>' +
      '</div>';
    this.btn = root.querySelector('.aisu-notif-btn');
    this.badge = root.querySelector('.aisu-notif-badge');
    this.panel = root.querySelector('.aisu-notif-panel');
    this.list = root.querySelector('.aisu-notif-list');
    this.markAllBtn = root.querySelector('.aisu-notif-markall');
    var self = this;
    this.btn.addEventListener('click', function (e) {
      e.stopPropagation();
      self.toggle();
    });
    this.panel.addEventListener('click', function (e) { e.stopPropagation(); });
    this.markAllBtn.addEventListener('click', function () { self.markRead([]); });
    document.addEventListener('click', function () { if (self.open) self.toggle(false); });
    this.load();
  }

  NotifBell.prototype.toggle = function (force) {
    this.open = typeof force === 'boolean' ? force : !this.open;
    this.panel.classList.toggle('open', this.open);
    if (this.open) this.load();
  };

  NotifBell.prototype.load = function () {
    var token = getToken();
    if (!token) {
      this.list.innerHTML = '<div class="aisu-notif-empty">Sign in to see notifications.</div>';
      return Promise.resolve();
    }
    var self = this;
    this.loading = true;
    return fetch(apiBase() + '/account/notifications', {
      headers: { 'Authorization': 'Bearer ' + token, 'Content-Type': 'application/json' }
    }).then(function (r) { return r.json(); }).then(function (j) {
      self.loading = false;
      var d = (j && j.data) || {};
      self.items = d.items || [];
      self.unread = Number(d.unread || 0);
      self.render();
      window.dispatchEvent(new CustomEvent('aisu-notifications-updated', { detail: { unread: self.unread, items: self.items } }));
    }).catch(function () {
      self.loading = false;
      self.list.innerHTML = '<div class="aisu-notif-empty">Could not load notifications.</div>';
    });
  };

  NotifBell.prototype.render = function () {
    if (this.unread > 0) {
      this.badge.textContent = this.unread > 99 ? '99+' : String(this.unread);
      this.badge.classList.add('show');
    } else {
      this.badge.classList.remove('show');
    }
    this.markAllBtn.disabled = this.unread <= 0;
    if (!this.items.length) {
      this.list.innerHTML = '<div class="aisu-notif-empty">No notifications yet.</div>';
      return;
    }
    var self = this;
    this.list.innerHTML = this.items.map(function (n) {
      return '<div class="aisu-notif-item' + (n.read ? '' : ' unread') + '" data-id="' + esc(n.id) + '" data-link="' + esc(n.link || '') + '">' +
        '<span class="aisu-notif-dot"></span>' +
        '<div class="aisu-notif-title">' + esc(n.title || 'Notification') + '</div>' +
        (n.body ? '<div class="aisu-notif-body">' + esc(n.body) + '</div>' : '') +
        '<div class="aisu-notif-meta"><span class="aisu-notif-time">' + esc(fmtTime(n.created_at)) + '</span>' +
        (n.read ? '' : '<button type="button" class="aisu-notif-readbtn" data-read="' + esc(n.id) + '">Mark as read</button>') +
        '</div></div>';
    }).join('');
    Array.prototype.forEach.call(this.list.querySelectorAll('.aisu-notif-item'), function (el) {
      el.addEventListener('click', function (e) {
        var readBtn = e.target && e.target.closest ? e.target.closest('[data-read]') : null;
        var id = el.getAttribute('data-id');
        if (readBtn) {
          e.stopPropagation();
          self.markRead([id]);
          return;
        }
        var link = el.getAttribute('data-link') || '';
        var item = self.items.find(function (x) { return String(x.id) === String(id); });
        if (item && !item.read) {
          self.markRead([id]).then(function () { if (link) self.go(link); });
        } else if (link) {
          self.go(link);
        }
      });
    });
  };

  NotifBell.prototype.go = function (link) {
    if (!link) return;
    if (/^https?:\/\//i.test(link)) window.location.href = link;
    else window.location.href = '/' + String(link).replace(/^\/+/, '');
  };

  NotifBell.prototype.markRead = function (ids) {
    var token = getToken();
    if (!token) return Promise.resolve();
    var self = this;
    var body = ids && ids.length ? { ids: ids } : {};
    return fetch(apiBase() + '/account/notifications/read', {
      method: 'POST',
      headers: { 'Authorization': 'Bearer ' + token, 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (r) { return r.json(); }).then(function () {
      var now = new Date().toISOString();
      self.items.forEach(function (n) {
        if (!ids || !ids.length || ids.map(String).indexOf(String(n.id)) !== -1) {
          n.read = true;
          n.read_at = n.read_at || now;
        }
      });
      self.unread = self.items.filter(function (n) { return !n.read; }).length;
      self.render();
      window.dispatchEvent(new CustomEvent('aisu-notifications-updated', { detail: { unread: self.unread, items: self.items } }));
    }).catch(function () {});
  };

  function init() {
    var roots = document.querySelectorAll('[data-aisu-notifications]');
    Array.prototype.forEach.call(roots, function (root) {
      if (root.__aisuBell) return;
      root.__aisuBell = new NotifBell(root);
      bells.push(root.__aisuBell);
    });
    if (bells.length) {
      setInterval(function () {
        if (document.visibilityState === 'visible') bells.forEach(function (b) { b.load(); });
      }, 60000);
    }
  }

  window.AISUNotifications = {
    refresh: function () { bells.forEach(function (b) { b.load(); }); },
    init: init
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
