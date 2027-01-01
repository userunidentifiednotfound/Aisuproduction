// ============================================================
//  js/email-otp.js — Email OTP verification for public forms
// ============================================================
(function () {
    function apiBase() {
        if (typeof API_BASE !== 'undefined' && API_BASE) return API_BASE;
        if (typeof getAuthApiBase === 'function') {
            try { return getAuthApiBase(); } catch (e) {}
        }
        return '/backend-php/api';
    }
    function setStatus(prefix, text, type) {
        const el = document.getElementById(prefix + '-email-otp-status');
        if (!el) return;
        el.textContent = text || '';
        el.className = 'small mt-1 ' + (type === 'success' ? 'text-success' : type === 'error' ? 'text-danger' : 'text-muted');
    }
    function getEmail(prefix) {
        const el = document.getElementById(prefix + '-email');
        return el ? el.value.trim().toLowerCase() : '';
    }

    window.emailOtpSend = async function (prefix, purpose) {
        const email = getEmail(prefix);
        if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            setStatus(prefix, 'Enter a valid email address first.', 'error');
            return;
        }
        const tokenEl = document.getElementById(prefix + '-email-verify-token');
        if (tokenEl) tokenEl.value = '';
        const btn = document.getElementById(prefix + '-email-otp-btn');
        const oldText = btn ? btn.textContent : '';
        if (btn) { btn.disabled = true; btn.textContent = 'Sending...'; }
        setStatus(prefix, 'Sending OTP to ' + email + '...', 'muted');
        try {
            const res = await fetch(apiBase() + '/auth/email-otp/send', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ email, purpose })
            }).then(r => r.json());
            if (res.success) {
                setStatus(prefix, 'OTP sent to ' + email + '. Please check your inbox (and spam).', 'success');
                if (btn) btn.textContent = 'Resend OTP';
            } else {
                setStatus(prefix, res.message || 'Could not send OTP.', 'error');
                if (btn) btn.textContent = oldText;
            }
        } catch (e) {
            setStatus(prefix, 'Could not connect to server. Please try again.', 'error');
            if (btn) btn.textContent = oldText;
        } finally {
            if (btn) btn.disabled = false;
        }
    };

    window.emailOtpVerify = async function (prefix, purpose) {
        const email = getEmail(prefix);
        const otpInput = document.getElementById(prefix + '-email-otp-input');
        const otp = otpInput ? otpInput.value.trim() : '';
        if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            setStatus(prefix, 'Enter a valid email address first.', 'error');
            return;
        }
        if (!/^\d{6}$/.test(otp)) {
            setStatus(prefix, 'Enter the 6-digit OTP sent to your email.', 'error');
            return;
        }
        const btn = document.getElementById(prefix + '-email-otp-verify');
        if (btn) { btn.disabled = true; btn.textContent = 'Verifying...'; }
        try {
            const res = await fetch(apiBase() + '/auth/email-otp/verify', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ email, otp, purpose })
            }).then(r => r.json());
            if (res.success && res.data?.verify_token) {
                const tokenEl = document.getElementById(prefix + '-email-verify-token');
                if (tokenEl) tokenEl.value = res.data.verify_token;
                setStatus(prefix, 'Email verified successfully.', 'success');
                if (btn) btn.textContent = 'Verified ✓';
                if (otpInput) otpInput.readOnly = true;
            } else {
                setStatus(prefix, res.message || 'Invalid or expired OTP.', 'error');
                if (btn) { btn.disabled = false; btn.textContent = 'Verify'; }
            }
        } catch (e) {
            setStatus(prefix, 'Could not connect to server. Please try again.', 'error');
            if (btn) { btn.disabled = false; btn.textContent = 'Verify'; }
        }
    };
})();
