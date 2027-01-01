/* =========================================================================
 *  AISU4India Own AI Browser Widget (aisu-ai-widget.js)
 *  100% Free | Zero External Paid APIs | Self-Owned Helpdesk
 *  Provides:
 *    - Floating Helpdesk Chat Widget (Module 1, calls /api/ai/chat)
 *    - Browser Web Speech Voice-to-Text & Read-Aloud (Module 9)
 *    - Lazy Tesseract.js Receipt OCR Helper (Module 8)
 *    - Browser FaceDetector Presence Monitor (Module 6)
 * ========================================================================= */
(function () {
  'use strict';
  const API = '/backend-php/api';

  function esc(s) {
    return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  }

  // ── Public API: window.AISU_AI ──────────────────────────────
  const AISU_AI = {
    config: { chatbot: true, voice_tools: true, ocr_receipt: true },

    speak(text, lang = 'en-IN') {
      if (!('speechSynthesis' in window)) { alert('Read-aloud is not supported in this browser.'); return false; }
      window.speechSynthesis.cancel();
      const u = new SpeechSynthesisUtterance(String(text || '').slice(0, 1500));
      u.lang = lang;
      u.rate = 1;
      window.speechSynthesis.speak(u);
      return true;
    },

    stopSpeak() {
      if ('speechSynthesis' in window) window.speechSynthesis.cancel();
    },

    listen(targetElOrId, lang = 'en-IN', btnEl = null) {
      const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
      if (!SR) { alert('Voice typing is supported in Chrome / Edge browsers.'); return false; }
      const target = typeof targetElOrId === 'string' ? document.getElementById(targetElOrId) : targetElOrId;
      if (!target) return false;
      const rec = new SR();
      rec.lang = lang;
      rec.interimResults = false;
      rec.maxAlternatives = 1;
      const oldHtml = btnEl ? btnEl.innerHTML : '';
      if (btnEl) { btnEl.disabled = true; btnEl.innerHTML = 'Listening…'; }
      rec.onresult = (ev) => {
        const txt = ev.results?.[0]?.[0]?.transcript || '';
        if (txt) target.value = (target.value ? target.value + ' ' : '') + txt;
        target.dispatchEvent(new Event('input', { bubbles: true }));
      };
      rec.onerror = () => {};
      rec.onend = () => { if (btnEl) { btnEl.disabled = false; btnEl.innerHTML = oldHtml; } };
      rec.start();
      return true;
    },

    async scanReceipt(fileInput, callback) {
      const file = fileInput?.files?.[0];
      if (!file) { callback?.({ ok: false, message: 'Select a payment screenshot first.' }); return; }
      const loadTess = () => new Promise((res, rej) => {
        if (window.Tesseract) return res(window.Tesseract);
        const s = document.createElement('script');
        s.src = 'https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js';
        s.onload = () => res(window.Tesseract);
        s.onerror = () => rej(new Error('Could not load Tesseract OCR library.'));
        document.head.appendChild(s);
      });
      try {
        const T = await loadTess();
        const result = await T.recognize(file, 'eng');
        const rawText = result?.data?.text || '';
        const r = await fetch(API + '/ai/ocr-parse', {
          method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ text: rawText })
        }).then(x => x.json());
        callback?.({ ok: true, raw_text: rawText, parsed: r?.data || {} });
      } catch (e) {
        callback?.({ ok: false, message: e.message || 'OCR scan failed.' });
      }
    },

    startFaceMonitor(videoEl, onFlag, intervalMs = 5000) {
      if (!('FaceDetector' in window) || !videoEl) return null;
      const detector = new window.FaceDetector({ fastMode: true, maxDetectedFaces: 4 });
      const timer = setInterval(async () => {
        try {
          if (videoEl.readyState < 2) return;
          const faces = await detector.detect(videoEl);
          if (faces.length === 0) onFlag?.({ type: 'no_face', count: 0 });
          else if (faces.length > 1) onFlag?.({ type: 'multi_face', count: faces.length });
        } catch {}
      }, intervalMs);
      return () => clearInterval(timer);
    },

    openChat() {
      const box = document.getElementById('aisu-ai-box');
      if (box) box.style.display = 'flex';
    }
  };
  window.AISU_AI = AISU_AI;

  // ── Floating Chatbot Widget UI ──────────────────────────────
  function mountChatWidget() {
    if (document.getElementById('aisu-ai-launcher')) return;
    if (/\/(admin|org_members|quiz-room)(\.html)?$/i.test(location.pathname)) return;

    const style = document.createElement('style');
    style.textContent = `
      #aisu-ai-launcher{position:fixed;bottom:22px;left:22px;z-index:1040;background:linear-gradient(135deg,#FF6F0F,#e05a00);color:#fff;border:0;border-radius:999px;padding:10px 16px;font-weight:700;font-size:.86rem;box-shadow:0 8px 24px rgba(255,111,15,.35);cursor:pointer;display:flex;align-items:center;gap:8px;}
      #aisu-ai-box{position:fixed;bottom:76px;left:22px;z-index:1045;width:330px;max-width:calc(100vw - 32px);height:420px;max-height:70vh;background:#fff;border:1px solid #e2e8f0;border-radius:16px;box-shadow:0 16px 48px rgba(15,23,42,.22);display:none;flex-direction:column;overflow:hidden;font-family:system-ui,-apple-system,sans-serif;}
      #aisu-ai-hdr{background:#0f172a;color:#fff;padding:12px 14px;display:flex;justify-content:space-between;align-items:center;}
      #aisu-ai-msgs{flex:1;overflow-y:auto;padding:12px;background:#f8fafc;display:flex;flex-direction:column;gap:8px;font-size:.84rem;}
      .ai-msg{max-width:88%;padding:8px 11px;border-radius:12px;white-space:pre-wrap;line-height:1.4;}
      .ai-bot{background:#fff;border:1px solid #e2e8f0;color:#0f172a;align-self:flex-start;}
      .ai-usr{background:#FF6F0F;color:#fff;align-self:flex-end;}
      #aisu-ai-foot{padding:8px;border-top:1px solid #e2e8f0;display:flex;gap:6px;background:#fff;}
      #aisu-ai-input{flex:1;border:1px solid #cbd5e1;border-radius:8px;padding:7px 10px;font-size:.84rem;outline:none;}
    `;
    document.head.appendChild(style);

    const btn = document.createElement('button');
    btn.id = 'aisu-ai-launcher';
    btn.type = 'button';
    btn.innerHTML = '<span>🤖</span><span>AISU Help AI</span>';
    btn.onclick = () => {
      const box = document.getElementById('aisu-ai-box');
      box.style.display = box.style.display === 'flex' ? 'none' : 'flex';
    };

    const box = document.createElement('div');
    box.id = 'aisu-ai-box';
    box.innerHTML = `
      <div id="aisu-ai-hdr">
        <div><div style="font-weight:700;font-size:.9rem;">AISU Own AI Assistant</div><div style="font-size:.68rem;color:#94a3b8;">Free self-hosted helpdesk &bull; English / Hindi</div></div>
        <button type="button" id="aisu-ai-close" style="background:none;border:0;color:#fff;font-size:1.2rem;cursor:pointer;">&times;</button>
      </div>
      <div id="aisu-ai-msgs">
        <div class="ai-msg ai-bot">Namaste! Ask me about Membership, Fees, Events, Certificate Verification, Complaints, Share &amp; Earn, Internships, or Founder hierarchy.</div>
      </div>
      <div id="aisu-ai-foot">
        <button type="button" id="aisu-ai-mic" title="Voice input" style="border:1px solid #cbd5e1;background:#f8fafc;border-radius:8px;padding:0 9px;cursor:pointer;">🎤</button>
        <input type="text" id="aisu-ai-input" placeholder="Type your question…">
        <button type="button" id="aisu-ai-send" style="background:#FF6F0F;color:#fff;border:0;border-radius:8px;padding:0 12px;font-weight:700;cursor:pointer;">Send</button>
      </div>
    `;
    document.body.appendChild(btn);
    document.body.appendChild(box);

    document.getElementById('aisu-ai-close').onclick = () => { box.style.display = 'none'; AISU_AI.stopSpeak(); };
    document.getElementById('aisu-ai-mic').onclick = function () { AISU_AI.listen('aisu-ai-input', 'en-IN', this); };

    const sendMsg = async () => {
      const inp = document.getElementById('aisu-ai-input');
      const msgs = document.getElementById('aisu-ai-msgs');
      const q = inp.value.trim();
      if (!q) return;
      inp.value = '';
      msgs.insertAdjacentHTML('beforeend', `<div class="ai-msg ai-usr">${esc(q)}</div>`);
      msgs.scrollTop = msgs.scrollHeight;
      try {
        const res = await fetch(API + '/ai/chat', {
          method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ message: q })
        }).then(r => r.json());
        const ans = res?.data?.answer || res?.message || 'Sorry, could not respond right now.';
        const id = 'ai-b-' + Date.now();
        msgs.insertAdjacentHTML('beforeend', `<div class="ai-msg ai-bot" id="${id}">${esc(ans)} <button type="button" data-spk="${id}" title="Listen aloud" style="border:0;background:none;cursor:pointer;font-size:.8rem;">🔊</button></div>`);
        const sb = msgs.querySelector(`[data-spk="${id}"]`);
        if (sb) sb.onclick = () => AISU_AI.speak(ans);
      } catch {
        msgs.insertAdjacentHTML('beforeend', `<div class="ai-msg ai-bot">Unable to connect right now. Please try again.</div>`);
      }
      msgs.scrollTop = msgs.scrollHeight;
    };
    document.getElementById('aisu-ai-send').onclick = sendMsg;
    document.getElementById('aisu-ai-input').addEventListener('keydown', (e) => { if (e.key === 'Enter') sendMsg(); });
  }

  document.addEventListener('DOMContentLoaded', async () => {
    try {
      const r = await fetch(API + '/ai/public/config').then(x => x.json());
      if (r?.success && r.data) AISU_AI.config = r.data;
    } catch {}
    if (AISU_AI.config.chatbot !== false) mountChatWidget();
  });
})();
