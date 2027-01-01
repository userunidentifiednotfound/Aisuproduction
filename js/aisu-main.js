/* =============================================
   AISU - All India Students Union
   Main JavaScript (Premium Enhanced)
   ============================================= */

document.addEventListener('DOMContentLoaded', function () {

    /* ─── SHARE & EARN REFERRAL ATTRIBUTION CAPTURE (30-day window) ─── */
    try {
        const refParam = (new URLSearchParams(window.location.search).get('ref') || '').trim().toUpperCase();
        if (refParam && /^AISU[A-Z0-9]{4,24}$/i.test(refParam)) {
            localStorage.setItem('aisu_ref_code', refParam);
            localStorage.setItem('aisu_ref_ts', String(Date.now()));
        }
    } catch (e) {}

    /* ─── SITE-WIDE DYNAMIC RESPONSIVE ANIMATED BACKGROUND ─── */
    if (!document.getElementById('aisu-dynamic-bg')) {
        const bgLayer = document.createElement('div');
        bgLayer.id = 'aisu-dynamic-bg';
        bgLayer.setAttribute('aria-hidden', 'true');
        bgLayer.innerHTML = `
            <div class="aisu-bg-blob aisu-bg-blob-1"></div>
            <div class="aisu-bg-blob aisu-bg-blob-2"></div>
            <div class="aisu-bg-blob aisu-bg-blob-3"></div>
            <div class="aisu-bg-grid"></div>
        `;
        document.body.prepend(bgLayer);
    }

    /* ─── PREMIUM MAGIC RING CURSOR (native cursor + CSS div overlay) ─── */
    const isTouchDevice = () => window.matchMedia('(pointer: coarse)').matches;
    if (!isTouchDevice()) {

        // Inject cursor styles
        const cursorStyle = document.createElement('style');
        cursorStyle.textContent = `
            #aisu-dot {
                position: fixed;
                top: 0; left: 0;
                width: 8px; height: 8px;
                background: #FF6F0F;
                border-radius: 50%;
                pointer-events: none;
                z-index: 2147483647;
                transform: translate(-50%, -50%);
                will-change: transform;
                box-shadow: 0 0 10px 2px rgba(255,111,15,0.65);
                transition: width 0.15s, height 0.15s;
            }
            #aisu-ring {
                position: fixed;
                top: 0; left: 0;
                width: 44px; height: 44px;
                border: 2px solid rgba(255,111,15,0.55);
                border-radius: 50%;
                pointer-events: none;
                z-index: 2147483646;
                transform: translate(-50%, -50%);
                will-change: transform;
                transition:
                    left 0.14s cubic-bezier(.17,.67,.35,1.2),
                    top  0.14s cubic-bezier(.17,.67,.35,1.2),
                    width 0.2s, height 0.2s,
                    border-color 0.2s, border-width 0.15s;
            }
            #aisu-ring.hovering {
                width: 64px; height: 64px;
                border-color: rgba(255,111,15,0.85);
                border-width: 2.5px;
                box-shadow: 0 0 14px rgba(255,111,15,0.3);
            }
            /* Pearl particles that shoot outward on click */
            .aisu-pearl {
                position: fixed;
                border-radius: 50%;
                pointer-events: none;
                z-index: 2147483645;
                background: #FF6F0F;
                box-shadow: 0 0 6px 1px rgba(255,111,15,0.7);
                animation: aisu-pearl-anim var(--dur, 0.5s) ease-out forwards;
            }
            @keyframes aisu-pearl-anim {
                0%   { transform: translate(-50%,-50%) translate(0px,0px); opacity: 1; }
                100% { transform: translate(-50%,-50%) translate(var(--tx),var(--ty)); opacity: 0; }
            }
            /* Thin expanding ring on click */
            .aisu-click-ring {
                position: fixed;
                border-radius: 50%;
                pointer-events: none;
                z-index: 2147483644;
                border: 2px solid rgba(255,111,15,0.7);
                background: transparent;
                width: 8px; height: 8px;
                animation: aisu-ring-anim 0.5s ease-out forwards;
            }
            @keyframes aisu-ring-anim {
                0%   { transform: translate(-50%,-50%) scale(1); opacity: 0.8; width:  8px; height:  8px; }
                100% { transform: translate(-50%,-50%) scale(1); opacity: 0;   width: 70px; height: 70px; }
            }
        `;
        document.head.appendChild(cursorStyle);

        // Create dot (exact cursor tip — zero lag)
        const dot = document.createElement('div');
        dot.id = 'aisu-dot';

        // Create ring (lags via CSS transition)
        const ring = document.createElement('div');
        ring.id = 'aisu-ring';

        // Append to documentElement to escape any body transforms
        document.documentElement.appendChild(dot);
        document.documentElement.appendChild(ring);

        let mx = -999, my = -999;

        // Move dot instantly to exact cursor position
        document.addEventListener('mousemove', e => {
            mx = e.clientX;
            my = e.clientY;
            // Dot: instant (no transition)
            dot.style.left = mx + 'px';
            dot.style.top  = my + 'px';
            // Ring: CSS transition provides the spring lag
            ring.style.left = mx + 'px';
            ring.style.top  = my + 'px';
        });

        // Hover expand — event delegation
        document.addEventListener('mouseover', e => {
            if (e.target.closest('a, button, [role="button"], .btn-hero-primary, .nav-link-custom, .feature-card, .initiative-card, .option-btn, .login-role-tab, .sidebar-link, .stat-card, .filter-btn, .nav-link, .dropdown-item')) {
                ring.classList.add('hovering');
                dot.style.width  = '12px';
                dot.style.height = '12px';
            }
        });
        document.addEventListener('mouseout', e => {
            if (e.target.closest('a, button, [role="button"], .btn-hero-primary, .nav-link-custom, .feature-card, .initiative-card, .option-btn, .login-role-tab, .sidebar-link, .stat-card, .filter-btn, .nav-link, .dropdown-item')) {
                ring.classList.remove('hovering');
                dot.style.width  = '8px';
                dot.style.height = '8px';
            }
        });

        // Click → 8 pearl sparks shoot outward + thin expanding ring
        document.addEventListener('click', e => {
            // 8 pearl dots flying outward in all directions
            for (let i = 0; i < 8; i++) {
                const angle    = (i / 8) * Math.PI * 2;
                const distance = 38 + Math.random() * 28;
                const tx = Math.cos(angle) * distance;
                const ty = Math.sin(angle) * distance;
                const size = 4 + Math.random() * 4;
                const dur  = (0.45 + Math.random() * 0.25).toFixed(2);

                const pearl = document.createElement('div');
                pearl.className = 'aisu-pearl';
                pearl.style.cssText = `
                    left: ${e.clientX}px;
                    top:  ${e.clientY}px;
                    width:  ${size}px;
                    height: ${size}px;
                    --tx: ${tx}px;
                    --ty: ${ty}px;
                    --dur: ${dur}s;
                `;
                document.documentElement.appendChild(pearl);
                pearl.addEventListener('animationend', () => pearl.remove());
            }
            // Thin expanding ring at click point
            const cRing = document.createElement('div');
            cRing.className = 'aisu-click-ring';
            cRing.style.cssText = `left:${e.clientX}px; top:${e.clientY}px;`;
            document.documentElement.appendChild(cRing);
            cRing.addEventListener('animationend', () => cRing.remove());
        });
    }

    /* ─── NAVBAR SCROLL CLASS ─── */
    // FIX: Only one declaration for navbar (was duplicated causing SyntaxError)
    const navbar = document.querySelector('.aisu-navbar');
    if (navbar) {
        window.addEventListener('scroll', () => {
            if (window.scrollY > 60) {
                navbar.classList.add('scrolled');
                navbar.style.boxShadow = '0 4px 40px rgba(0,0,0,0.4)';
            } else {
                navbar.classList.remove('scrolled');
                navbar.style.boxShadow = '0 2px 20px rgba(0,0,0,0.3)';
            }
        }, { passive: true });
    }

    /* ─── SCROLL TOP BUTTON ─── */
    // FIX: Only one declaration for scrollTopBtn (was duplicated causing SyntaxError)
    const scrollTopBtn = document.getElementById('scrollTop') || document.querySelector('.scroll-top');
    if (scrollTopBtn) {
        window.addEventListener('scroll', () => {
            const show = window.scrollY > 400;
            scrollTopBtn.style.opacity       = show ? '1' : '0';
            scrollTopBtn.style.pointerEvents = show ? 'auto' : 'none';
            scrollTopBtn.classList.toggle('visible', show);
        }, { passive: true });
        scrollTopBtn.addEventListener('click', e => {
            e.preventDefault();
            window.scrollTo({ top: 0, behavior: 'smooth' });
        });
    }

    /* ─── REVEAL ON SCROLL (Staggered) ─── */
    const revealItems = document.querySelectorAll('.reveal');
    if (revealItems.length) {
        const obs = new IntersectionObserver((entries) => {
            entries.forEach(el => {
                if (el.isIntersecting) el.target.classList.add('visible');
            });
        }, { threshold: 0.08, rootMargin: '0px 0px -40px 0px' });
        revealItems.forEach(item => obs.observe(item));
    }

    /* ─── COUNTER ANIMATION ─── */
    function animateCounter(el) {
        const target   = parseInt(el.getAttribute('data-target'));
        const duration = 2000;
        const step     = target / (duration / 16);
        let current    = 0;
        const timer = setInterval(() => {
            current += step;
            if (current >= target) { current = target; clearInterval(timer); }
            el.textContent = Math.floor(current).toLocaleString('en-IN');
        }, 16);
    }
    const counters = document.querySelectorAll('[data-target]');
    if (counters.length) {
        const cObs = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (entry.isIntersecting && !entry.target.classList.contains('counted')) {
                    entry.target.classList.add('counted');
                    animateCounter(entry.target);
                }
            });
        }, { threshold: 0.5 });
        counters.forEach(c => cObs.observe(c));
    }

    /* ─── HERO PARTICLES ─── */
    const hero = document.querySelector('.hero-section');
    if (hero) {
        for (let i = 0; i < 14; i++) {
            const p = document.createElement('div');
            p.className = 'hero-particle';
            p.style.cssText = `
                left:${Math.random() * 100}%;
                bottom:${Math.random() * 30}%;
                --dur:${5 + Math.random() * 6}s;
                --delay:${Math.random() * 5}s;
                --dx:${(Math.random() - 0.5) * 80}px;
                width:${2 + Math.random() * 4}px;
                height:${2 + Math.random() * 4}px;
                opacity:0;
            `;
            hero.appendChild(p);
        }
    }

    /* ─── MAGNETIC BUTTONS ─── */
    if (!isTouchDevice()) {
        document.querySelectorAll('.btn-hero-primary, .btn-primary-custom, .btn-nav-login').forEach(btn => {
            btn.addEventListener('mousemove', e => {
                const rect = btn.getBoundingClientRect();
                const x = e.clientX - rect.left - rect.width  / 2;
                const y = e.clientY - rect.top  - rect.height / 2;
                btn.style.transform = `translate(${x * 0.18}px, ${y * 0.18}px) translateY(-2px)`;
            });
            btn.addEventListener('mouseleave', () => { btn.style.transform = ''; });
        });
    }

    /* ─── CARD TILT EFFECT ─── */
    if (!isTouchDevice()) {
        document.querySelectorAll('.feature-card, .initiative-card, .team-card, .reg-detail-card').forEach(card => {
            card.addEventListener('mousemove', e => {
                const rect = card.getBoundingClientRect();
                const x = (e.clientX - rect.left) / rect.width  - 0.5;
                const y = (e.clientY - rect.top)  / rect.height - 0.5;
                card.style.transform = `perspective(800px) rotateX(${-y * 6}deg) rotateY(${x * 6}deg) translateY(-8px)`;
            });
            card.addEventListener('mouseleave', () => { card.style.transform = ''; });
        });
    }

    /* ─── TEAM FILTER ─── */
    const filterBtns = document.querySelectorAll('.filter-btn');
    if (filterBtns.length) {
        filterBtns.forEach(btn => {
            btn.addEventListener('click', () => {
                filterBtns.forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                const level = btn.getAttribute('data-filter');
                document.querySelectorAll('.team-card-wrapper').forEach(card => {
                    const show = level === 'all' || card.getAttribute('data-level') === level;
                    card.style.transition = 'opacity 0.4s, transform 0.4s';
                    if (show) {
                        card.style.opacity   = '1';
                        card.style.transform = '';
                        card.style.display   = '';
                    } else {
                        card.style.opacity   = '0';
                        card.style.transform = 'scale(0.95)';
                        setTimeout(() => { card.style.display = 'none'; }, 400);
                    }
                });
            });
        });
    }



    /* ─── Petitions are integrated into Complaints (no separate nav link) ─── */

    /* ─── AUTHENTICATION NAVBAR UPDATE ─── */
    try {
        if (!document.getElementById('aisu-nav-zfix')) {
            const st = document.createElement('style');
            st.id = 'aisu-nav-zfix';
            st.textContent = '.aisu-navbar{z-index:9990!important;overflow:visible!important;}.aisu-navbar .navbar-collapse,.aisu-navbar .container-fluid,.aisu-navbar .nav-item.dropdown{overflow:visible!important;}.aisu-navbar .dropdown-menu{z-index:9995!important;}';
            document.head.appendChild(st);
        }
        const ALL_STATES_UTS = ["Andhra Pradesh","Arunachal Pradesh","Assam","Bihar","Chhattisgarh","Goa","Gujarat","Haryana","Himachal Pradesh","Jharkhand","Karnataka","Kerala","Madhya Pradesh","Maharashtra","Manipur","Meghalaya","Mizoram","Nagaland","Odisha","Punjab","Rajasthan","Sikkim","Tamil Nadu","Telangana","Tripura","Uttar Pradesh","Uttarakhand","West Bengal","Andaman and Nicobar Islands","Chandigarh","Dadra and Nagar Haveli and Daman and Diu","Delhi","Jammu and Kashmir","Ladakh","Lakshadweep","Puducherry"];
        document.querySelectorAll('select[name="state"]').forEach(sel => {
            if (sel.options.length < 36) {
                const cur = sel.value;
                sel.innerHTML = '<option value="">Select State / UT</option>' + ALL_STATES_UTS.map(s => `<option value="${s}">${s}</option>`).join('');
                if (cur) sel.value = cur;
            }
        });
        const storedUser = JSON.parse(localStorage.getItem('aisu_user') || 'null');
        const token = localStorage.getItem('aisu_token');
        
        if (storedUser && token) {
            const loginBtnContainer = document.querySelector('.btn-nav-login')?.parentElement;
            if (loginBtnContainer) {
                const role = String(storedUser.role || 'user').toLowerCase();
                const firstName = storedUser.name ? storedUser.name.split(' ')[0] : 'My Account';
                // Role-specific primary dashboard entry — never show two competing dashboards.
                let dashLink;
                if (role === 'super_admin') {
                    dashLink = '<a href="admin" class="dropdown-item py-2 fw-600" style="color:var(--primary);"><i class="bi bi-speedometer2 me-2"></i>Super Admin Dashboard</a>';
                } else if (role === 'org_member') {
                    dashLink = '<a href="org_members" class="dropdown-item py-2 fw-600" style="color:var(--primary);"><i class="bi bi-speedometer2 me-2"></i>Organization Dashboard</a>';
                } else {
                    dashLink = '<a href="my-account" class="dropdown-item py-2 fw-600" style="color:var(--primary);"><i class="bi bi-speedometer2 me-2"></i>My Dashboard</a>';
                }
                const evalLink = (role === 'evaluator' || storedUser.is_evaluator)
                    ? '<a href="admin?panel=my-evaluations" class="dropdown-item py-2 fw-600"><i class="bi bi-clipboard-check me-2"></i>My Evaluations</a>' : '';

                loginBtnContainer.innerHTML = `
                    <div class="nav-item dropdown">
                        <a href="#" class="btn-nav-login nav-link-custom dropdown-toggle" data-bs-toggle="dropdown" style="display:flex;align-items:center;gap:6px;background:var(--primary);color:#fff;padding:8px 16px;border-radius:20px;text-decoration:none;">
                            <i class="bi bi-person-circle"></i> ${firstName}
                        </a>
                        <div class="dropdown-menu dropdown-menu-end shadow-sm" style="border:none; border-radius:12px; min-width: 205px; margin-top: 10px; z-index: 9995;">
                            ${dashLink}
                            ${evalLink}
                            <div class="dropdown-divider"></div>
                            <a href="#" id="global-logout-btn" class="dropdown-item py-2 fw-600 text-danger"><i class="bi bi-box-arrow-right me-2"></i>Logout</a>
                        </div>
                    </div>
                `;
                
                document.getElementById('global-logout-btn')?.addEventListener('click', function(e) {
                    e.preventDefault();
                    localStorage.removeItem('aisu_token');
                    localStorage.removeItem('aisu_refresh');
                    localStorage.removeItem('aisu_user');
                    window.location.href = 'login';
                });

                // Auto-fill logged-in user details on portal forms
                const fillMap = {
                    name: storedUser.name, fullname: storedUser.name, applicant_name: storedUser.name, contact_name: storedUser.name,
                    email: storedUser.email, mobile: storedUser.mobile, state: storedUser.state, district: storedUser.district
                };
                Object.entries(fillMap).forEach(([k, v]) => {
                    if (!v) return;
                    document.querySelectorAll(`form [name="${k}"]`).forEach(el => {
                        if (!el.value) el.value = v;
                    });
                });
            }
        } else {
            // Require login BEFORE displaying restricted portal forms (innovations.html has its own built-in prompt)
            const curPage = (window.location.pathname.split('/').pop() || '').toLowerCase().replace(/\.html$/, '');
            if (['complaint', 'internship', 'affiliation'].includes(curPage)) {
                const nextUrl = '/' + curPage + (window.location.search || '');
                document.querySelectorAll('form').forEach(f => {
                    if (f.id === 'track-form' || f.classList.contains('newsletter-form')) return;
                    if (f.dataset.authGated === '1') return;
                    f.dataset.authGated = '1';
                    f.style.display = 'none';
                    const gate = document.createElement('div');
                    gate.className = 'p-4 p-lg-5 text-center rounded-4 my-2';
                    gate.style.cssText = 'background:linear-gradient(135deg,var(--dark,#0d1b2a),var(--dark2,#1b263b));border:1px solid rgba(255,255,255,0.12);';
                    gate.innerHTML = `
                        <i class="bi bi-person-lock" style="font-size:3rem;color:var(--primary);"></i>
                        <h5 class="text-white fw-700 mt-3 mb-2" style="font-family:'Saira',sans-serif;">Login Required to Access This Form</h5>
                        <p class="small mb-4" style="color:rgba(255,255,255,0.72);max-width:460px;margin:0 auto;">
                            Please log in to your AISU account to view and submit this form. Your profile details will be associated and prefilled automatically.
                        </p>
                        <div class="d-flex flex-wrap justify-content-center gap-2">
                            <a href="login?next=${encodeURIComponent(nextUrl)}" class="btn-primary-custom text-decoration-none px-4 py-2"><i class="bi bi-box-arrow-in-right me-1"></i> Login</a>
                            <a href="login?next=${encodeURIComponent(nextUrl)}&amp;tab=register" class="btn btn-outline-light px-4 py-2" style="border-radius:10px;font-weight:600;"><i class="bi bi-person-plus me-1"></i> Register</a>
                        </div>`;
                    f.insertAdjacentElement('beforebegin', gate);
                });
            }
        }
    } catch (e) {
        console.warn('Navbar auth update error:', e);
    }

    /* ─── COMPLAINT FORM ─── */
    const complaintForm = document.getElementById('complaint-form');
    if (complaintForm) {
        complaintForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            const submitBtn = complaintForm.querySelector('button[type="submit"]');
            if (submitBtn) { submitBtn.disabled = true; submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Submitting...'; }

            const fd = new FormData(complaintForm);
            try {
                if (typeof Complaints !== 'undefined') {
                    const result = await Complaints.submit(fd);
                    if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = 'Submit Complaint'; }
                    if (result && result.success) {
                        const cmpId = result.data?.complaint_id || '';
                        const dispEl = document.getElementById('complaint-id-display');
                        if (dispEl) dispEl.textContent = cmpId;
                        document.getElementById('complaint-success').style.display = 'block';
                        complaintForm.style.display = 'none';
                    } else {
                        const msg = result?.message || 'Submission failed. Please ensure you are logged in.';
                        if (typeof showToast === 'function') showToast(msg, 'error');
                        else alert(msg);
                    }
                } else {
                    // API client not loaded — fallback
                    if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = 'Submit Complaint'; }
                    alert('Please ensure you are logged in to submit a complaint.');
                }
            } catch (err) {
                if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = 'Submit Complaint'; }
                if (typeof showToast === 'function') showToast('Network error. Is the backend running?', 'error');
                else alert('Network error. Is the backend running?');
            }
        });
    }

    /* ─── PRIMARY MEMBERSHIP FORM ─── */
    const primaryForm = document.getElementById('primary-membership-form');
    if (primaryForm) {
        primaryForm.addEventListener('submit', function (e) {
            e.preventDefault();
            const successEl = document.getElementById('primary-success');
            if (successEl) {
                successEl.style.display = 'block';
                const container = document.getElementById('primary-membership-form-container');
                if (container) container.style.display = 'none';
                window.scrollTo({ top: successEl.offsetTop - 100, behavior: 'smooth' });
            }
        });
    }

    /* ─── STUDENT MEMBERSHIP FORM ─── */
    const studentForm = document.getElementById('student-membership-form');
    if (studentForm) {
        studentForm.addEventListener('submit', function (e) {
            e.preventDefault();
            const successEl = document.getElementById('student-success');
            if (successEl) {
                successEl.style.display = 'block';
                studentForm.style.display = 'none';
                window.scrollTo({ top: successEl.offsetTop - 100, behavior: 'smooth' });
            }
        });
    }

    /* ─── INTERNSHIP FORM ─── */
    const internshipForm = document.getElementById('internship-form');
    if (internshipForm) {
        internshipForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            const btn = internshipForm.querySelector('button[type="submit"]');
            const origHTML = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Submitting...';

            const fd = new FormData(internshipForm);
            try {
                const fallbackBase = '/backend-php/api';
                const API_BASE = localStorage.getItem('aisu_api') || fallbackBase;
                const tok = localStorage.getItem('aisu_token') || '';
                const headers = tok ? { 'Authorization': 'Bearer ' + tok } : {};
                const resp = await fetch(API_BASE + '/internship/apply', { method: 'POST', headers, body: fd });
                const result = await resp.json();
                btn.disabled = false; btn.innerHTML = origHTML;
                if (result.success) {
                    const successEl = document.getElementById('internship-success');
                    if (successEl) { successEl.style.display = 'block'; internshipForm.closest('.form-section').style.display = 'none'; }
                } else {
                    alert(result.message || 'Submission failed. Please check all fields.');
                }
            } catch (err) {
                btn.disabled = false; btn.innerHTML = origHTML;
                alert('Network error. Is the backend running?');
            }
        });
    }

    /* ─── AFFILIATION FORM ─── */
    const affiliationForm = document.getElementById('affiliation-form');
    if (affiliationForm) {
        affiliationForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            const btn = affiliationForm.querySelector('button[type="submit"]');
            const origHTML = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Submitting...';

            const fd = new FormData(affiliationForm);
            try {
                const fallbackBase = '/backend-php/api';
                const API_BASE = localStorage.getItem('aisu_api') || fallbackBase;
                const tok = localStorage.getItem('aisu_token') || '';
                const headers = tok ? { 'Authorization': 'Bearer ' + tok } : {};
                const resp = await fetch(API_BASE + '/affiliation/apply', { method: 'POST', headers, body: fd });
                const result = await resp.json();
                btn.disabled = false; btn.innerHTML = origHTML;
                if (result.success) {
                    const successEl = document.getElementById('affiliation-success');
                    if (successEl) { successEl.style.display = 'block'; affiliationForm.closest('.form-section').style.display = 'none'; }
                } else {
                    alert(result.message || 'Submission failed. Please check all fields.');
                }
            } catch (err) {
                btn.disabled = false; btn.innerHTML = origHTML;
                alert('Network error. Is the backend running?');
            }
        });
    }

    /* ─── NEWSLETTER FORM ─── */
    document.querySelectorAll('.newsletter-form').forEach(form => {
        form.addEventListener('submit', async function (e) {
            e.preventDefault();
            const emailInput = form.querySelector('input[type="email"]');
            const email = emailInput?.value.trim() || '';
            const btn = form.querySelector('button[type="submit"]');
            if (!email || !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) {
                if (typeof showToast === 'function') showToast('Please enter a valid email address.', 'error');
                else alert('Please enter a valid email address.');
                return;
            }

            const origHTML = btn ? btn.innerHTML : 'Subscribe';
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Subscribing...';
            }

            const fallbackBase = '/backend-php/api';
            const apiBase = (typeof API_BASE !== 'undefined') ? API_BASE : fallbackBase;

            try {
                const resp = await fetch(apiBase + '/newsletter/subscribe', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ email, source: window.location.pathname })
                });
                const result = await resp.json();
                if (result.success) {
                    if (btn) {
                        btn.innerHTML = '✓ Subscribed!';
                        btn.style.background = 'linear-gradient(135deg,#22c55e,#16a34a)';
                    }
                    if (typeof showToast === 'function') showToast(result.message || 'Subscribed successfully!', 'success');
                    form.reset();
                    setTimeout(() => {
                        if (btn) {
                            btn.innerHTML = origHTML;
                            btn.style.background = '';
                            btn.disabled = false;
                        }
                    }, 3000);
                } else {
                    if (typeof showToast === 'function') showToast(result.message || 'Subscription failed.', 'error');
                    else alert(result.message || 'Subscription failed.');
                    if (btn) { btn.disabled = false; btn.innerHTML = origHTML; }
                }
            } catch (err) {
                if (typeof showToast === 'function') showToast('Unable to save subscription. Is the backend running?', 'error');
                else alert('Unable to save subscription. Is the backend running?');
                if (btn) { btn.disabled = false; btn.innerHTML = origHTML; }
            }
        });
    });

    /* ─── QUIZ TIMER ─── */
    const quizTimer = document.getElementById('quiz-timer');
    if (quizTimer) {
        let time = parseInt(quizTimer.getAttribute('data-time') || '30') * 60;
        const interval = setInterval(() => {
            time--;
            const m = String(Math.floor(time / 60)).padStart(2, '0');
            const s = String(time % 60).padStart(2, '0');
            quizTimer.textContent = m + ':' + s;
            if (time <= 0) {
                clearInterval(interval);
                quizTimer.textContent = '00:00';
                alert('Time is up! Your quiz has been auto-submitted.');
            }
        }, 1000);
    }

    /* ─── SMOOTH SCROLL ─── */
    document.querySelectorAll('a[href^="#"]').forEach(anchor => {
        anchor.addEventListener('click', function (e) {
            const href = this.getAttribute('href');
            if (href && href !== '#') {
                const target = document.querySelector(href);
                if (target) {
                    e.preventDefault();
                    target.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            }
        });
    });

    /* ─── TYPEWRITER EFFECT (hero title) ─── */
    const twEl = document.querySelector('.hero-title .typewriter');
    if (twEl) {
        const words = twEl.getAttribute('data-words') ? JSON.parse(twEl.getAttribute('data-words')) : null;
        if (words) {
            let wi = 0, ci = 0, deleting = false;
            function type() {
                const word = words[wi];
                twEl.textContent = deleting ? word.slice(0, ci--) : word.slice(0, ci++);
                if (!deleting && ci > word.length) { deleting = true; setTimeout(type, 1200); return; }
                if (deleting && ci < 0) { deleting = false; wi = (wi + 1) % words.length; }
                setTimeout(type, deleting ? 50 : 90);
            }
            type();
        }
    }

    /* ─── SAME ADDRESS CHECKBOX ─── */
    const sameAddrChk = document.getElementById('same-address-check');
    if (sameAddrChk) {
        sameAddrChk.addEventListener('change', function () {
            const curAddrBlock = document.getElementById('current-address-block');
            if (curAddrBlock) {
                curAddrBlock.style.display = this.checked ? 'none' : 'block';
            }
        });
    }

    /* ─── PREV MEMBER ORG CHECKBOX ─── */
    const prevOrgRadios = document.querySelectorAll('[name="prev-org"]');
    if (prevOrgRadios.length) {
        prevOrgRadios.forEach(r => {
            r.addEventListener('change', function () {
                const extra = document.getElementById('prev-org-name-block');
                if (extra) extra.style.display = this.value === 'yes' ? 'block' : 'none';
            });
        });
    }

    /* ─── LOAD REACH DATA FROM LIVE API ─── */
    async function loadReachData() {
        try {
            const API = '/backend-php/api';
            const response = await fetch(API + '/health');
            if (!response.ok) return;
            const json = await response.json();
            const col = json && json.collections ? json.collections : {};
            const num = v => parseInt(v || 0, 10) || 0;
            const floor = (v, min) => Math.max(min, num(v));
            applyReachData({
                'States Covered': floor(col.states_covered, 15),
                'Organization Members': floor(col.organization_members ?? col.primary_members, 250),
                'Districts Active': floor(col.districts_active, 500),
                'Competitions Held': floor(col.competitions_completed, 15),
                'Student Members': floor(col.active_student_members, 10000),
                'Complaints Solved': floor(col.complaints_solved, 1000),
                'Internships Conducted': floor(col.internships_conducted, 10),
                'Internship Participants': floor(col.internship_participants, 500),
                'Surveys Completed': floor(col.surveys, 10),
                'Organization Affiliations': floor(col.organization_affiliations, 4),
                'iCell Proposals Completed': floor(col.icell_proposals, 10),
                'Certificates Issued': num(col.certificates)
            });
        } catch (error) {
            console.warn('Unable to load live reach stats:', error);
        }
    }

    function applyReachData(data) {
        document.querySelectorAll('[data-target]').forEach(el => {
            const labelEl = el.parentElement.querySelector('.stat-label') || el.nextElementSibling;
            if (labelEl && labelEl.textContent) {
                const label = labelEl.textContent.replace(/\s+/g, ' ').trim();
                if (data[label] !== undefined) {
                    const newTarget = data[label];
                    const currentTarget = parseInt(el.getAttribute('data-target'), 10);
                    if (newTarget !== currentTarget) {
                        el.setAttribute('data-target', newTarget);
                        // Animate from current displayed value to new value
                        const currentValue = parseInt(el.textContent.replace(/[^\d]/g, ''), 10) || 0;                            animateCounterSmooth(el, currentValue, newTarget);
                    }
                }
            }
        });
    }

    // Separate animation function for smooth updates
    function animateCounterSmooth(el, from, to) {
        const suffix = el.dataset.suffix || '';
        const steps = 30;
        const duration = 1500;
        const increment = (to - from) / steps;
        let current = from;
        let step = 0;
        
        function fmt(n) {
            return Math.floor(n).toLocaleString('en-IN') + suffix;
        }
        
        const timer = setInterval(() => {
            step++;
            current = Math.min(from + increment * step, to);
            el.textContent = fmt(current);
            if (step >= steps) {
                clearInterval(timer);
                el.textContent = fmt(to);
            }
        }, Math.floor(duration / steps));
    }

    /* ─── ANIMATED STAT COUNTER ─── */
    var statEls = document.querySelectorAll('[data-target]');

    function runCounter(el) {
        var target    = parseInt(el.getAttribute('data-target'), 10);
        var suffix    = el.dataset.suffix || '';
        var steps     = 60;
        var duration  = 1800;
        var increment = target / steps;
        var current   = 0;
        var step      = 0;
        function fmt(n) {
            return Math.floor(n).toLocaleString('en-IN') + suffix;
        }
        el.textContent = fmt(0);
        var timer = setInterval(function () {
            step++;
            current = Math.min(increment * step, target);
            el.textContent = fmt(current);
            if (step >= steps) {
                clearInterval(timer);
                el.textContent = fmt(target);
            }
        }, Math.floor(duration / steps));
    }

    if (statEls.length) {
        // Load data from CSV first, then set up periodic updates
        loadReachData().then(() => {
            // Set up periodic data reloading (every 5 minutes)
            setInterval(loadReachData, 5 * 60 * 1000);
            
            if ('IntersectionObserver' in window) {
                var statObs = new IntersectionObserver(function (entries) {
                    entries.forEach(function (entry) {
                        if (entry.isIntersecting) {
                            runCounter(entry.target);
                            statObs.unobserve(entry.target);
                        }
                    });
                }, { threshold: 0.4 });
                statEls.forEach(function (el) { statObs.observe(el); });
            } else {
                statEls.forEach(function (el) { runCounter(el); });
            }
        });
    }

}); // end DOMContentLoaded
