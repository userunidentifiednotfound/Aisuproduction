// ============================================================
//  AISU Forms Utility — Primary & Student Membership
// ============================================================

// ─── MULTI-STEP FORM ────────────────────────────────────────
let currentStep = 1;
const totalSteps = 6;

function goToStep(step) {
    if (step < 1 || step > totalSteps) return;
    document.querySelectorAll('.form-step-panel').forEach(p => p.style.display = 'none');
    const panel = document.getElementById('step-' + step);
    if (panel) panel.style.display = 'block';
    document.querySelectorAll('.step-indicator-item').forEach((el, i) => {
        el.classList.toggle('active', i + 1 === step);
        el.classList.toggle('completed', i + 1 < step);
    });
    currentStep = step;
    window.scrollTo({ top: document.getElementById('form-top').offsetTop - 80, behavior: 'smooth' });
}

function nextStep() {
    if (validateStep(currentStep)) goToStep(currentStep + 1);
}

function prevStep() {
    goToStep(currentStep - 1);
}

function validateStep(step) {
    const panel = document.getElementById('step-' + step);
    if (!panel) return true;
    const required = panel.querySelectorAll('[required]');
    let valid = true;
    required.forEach(el => {
        el.classList.remove('is-invalid');
        if (!el.value && el.type !== 'checkbox' && el.type !== 'file') { el.classList.add('is-invalid'); valid = false; }
        if (el.type === 'checkbox' && !el.checked) { el.classList.add('is-invalid'); valid = false; }
    });
    if (!valid) { alert('Please fill all required fields in this section before proceeding.'); }
    return valid;
}

// ─── SUBMIT PRIMARY MEMBERSHIP ──────────────────────────────
async function submitPrimaryMembership() {
    let allChecked = true;
    document.querySelectorAll('#step-6 input[type="checkbox"]').forEach(cb => {
        if (!cb.checked) { cb.classList.add('is-invalid'); allChecked = false; }
        else cb.classList.remove('is-invalid');
    });
    if (!allChecked) { showToast('Please check all declaration checkboxes to proceed.', 'error'); return; }
    if (!(document.getElementById('pm-email-verify-token')?.value || '').trim()) {
        showToast('Please verify your email address with OTP before submitting.', 'error');
        return;
    }
    {
        const ageRaw = (document.getElementById('pm-age')?.value || '').trim();
        const ageNum = Number(ageRaw);
        if (!/^\d+$/.test(ageRaw) || ageNum < 16 || ageNum > 80) {
            document.getElementById('pm-age')?.classList.add('is-invalid');
            showToast('Age must be between 16 and 80. Please check your Date of Birth and Age.', 'error');
            return;
        }
    }

    const submitBtn = document.getElementById('pm-submit-btn');
    if (submitBtn) { submitBtn.disabled = true; submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Submitting...'; }

    // Build FormData for multipart upload
    const form = document.getElementById('primary-membership-form') || document.querySelector('form');
    const fd = new FormData();
    const gv = id => { const el = document.getElementById(id); return el ? el.value.trim() : ''; };
    const fields = {
        fullname: gv('pm-fullname'), parent_name: gv('pm-parent'),
        dob: gv('pm-dob'), age: gv('pm-age'), gender: gv('pm-gender'),
        address: gv('pm-address'), pin: gv('pm-pin'), institution: gv('pm-institution'),
        state: gv('pm-state'), district: gv('pm-district'), city: gv('pm-city'),
        mobile: gv('pm-mobile'), email: gv('pm-email'),
        email_verify_token: gv('pm-email-verify-token'),
        govtid_type: gv('pm-govtid-type'), govtid_number: gv('pm-govtid-number'),
        heard_about: gv('pm-heard'), contribution: gv('pm-contribution'),
        mode_of_submission: gv('pm-mode'),
    };
    for (const [k, v] of Object.entries(fields)) fd.append(k, v);

    // Collect ALL 36 Step 5 justification answers (textarea, input, select) in DOM order
    const justify = {};
    document.querySelectorAll('#step-5 textarea, #step-5 input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]):not([type="file"]), #step-5 select').forEach((el, idx) => {
        justify[`question_${idx + 1}`] = (el.value || '').trim();
    });
    fd.append('justify_answers', JSON.stringify(justify));

    if (!appendAndValidatePayment(fd, 'pm', '.pm-fee-val')) {
        if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = '<i class="bi bi-send-fill me-2"></i>Submit and generate application'; }
        return;
    }

    // File uploads
    const fileFields = { govtid_file: 'pm-govtid-file', photo: 'pm-photo', sign: 'pm-sign' };
    for (const [key, id] of Object.entries(fileFields)) {
        const el = document.getElementById(id);
        if (el && el.files[0]) fd.append(key, el.files[0]);
    }

    try {
        const fallbackBase = '/backend-php/api';
        const base = (typeof API_BASE !== 'undefined') ? API_BASE : fallbackBase;
        const res = await fetch(base + '/members/apply', {
            method: 'POST', body: fd
        });
        const json = await res.json();
        if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = '<i class="bi bi-send-check-fill me-2"></i>Submit Application'; }
        if (json.success) {
            // Generate PDF locally using official AISU/FIYA letterhead
            const data = collectPrimaryFormData();
            await generatePrimaryMembershipPDF(data);
            document.getElementById('primary-membership-form-container').style.display = 'none';
            const successEl = document.getElementById('primary-success');
            if (successEl) { successEl.style.display = 'block'; successEl.querySelector('.ref-id') && (successEl.querySelector('.ref-id').textContent = json.data?.application_ref?.slice(0,8).toUpperCase() || ''); }
            showToast('Application submitted successfully! Check your email for confirmation.', 'success');
        } else {
            showToast(json.message || 'Submission failed. Please try again.', 'error');
        }
    } catch(e) {
        if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = '<i class="bi bi-send-check-fill me-2"></i>Submit Application'; }
        // Backend not reachable – do NOT show success (server receipt is mandatory)
        showToast('Unable to reach the server. Please check your internet connection and try again. Your data has not been submitted.', 'error');
        console.error('Submission network error:', e);
    }
}

function collectPrimaryFormData() {
    const gv = id => { const el = document.getElementById(id); return el ? el.value : ''; };
    return {
        fullName: gv('pm-fullname'),
        parentName: gv('pm-parent'),
        dob: gv('pm-dob'),
        age: gv('pm-age'),
        gender: gv('pm-gender'),
        address: gv('pm-address'),
        pin: gv('pm-pin'),
        institution: gv('pm-institution'),
        state: gv('pm-state'),
        district: gv('pm-district'),
        city: gv('pm-city'),
        mobile: gv('pm-mobile'),
        email: gv('pm-email'),
        govtIdType: gv('pm-govtid-type'),
        govtIdNumber: gv('pm-govtid-number'),
        heardAbout: gv('pm-heard'),
        modeOfSubmission: gv('pm-mode'),
        photoFile: document.getElementById('pm-photo') ? document.getElementById('pm-photo').files[0] : null,
        signFile: document.getElementById('pm-sign') ? document.getElementById('pm-sign').files[0] : null,
        submissionDate: new Date().toLocaleString('en-IN', { timeZone: 'Asia/Kolkata' })
    };
}

// ─── Helper: Preload image as PNG data URL for jsPDF ──────────
function loadLogoDataUrl(url) {
    return new Promise((resolve) => {
        const img = new Image();
        img.crossOrigin = 'anonymous';
        img.onload = () => {
            try {
                const c = document.createElement('canvas');
                c.width = img.naturalWidth || 256;
                c.height = img.naturalHeight || 256;
                const ctx = c.getContext('2d');
                ctx.drawImage(img, 0, 0);
                resolve(c.toDataURL('image/png'));
            } catch (e) { resolve(null); }
        };
        img.onerror = () => resolve(null);
        img.src = url;
    });
}

// ─── PDF GENERATION — Matches Official AISU/FIYA Letterhead ──
async function generatePrimaryMembershipPDF(data) {
    if (typeof window.jspdf === 'undefined' && typeof jsPDF === 'undefined') {
        alert('PDF library not loaded. Please refresh and try again.');
        return;
    }
    const { jsPDF } = window.jspdf || window;
    const doc = new jsPDF({ orientation: 'portrait', unit: 'mm', format: 'a4' });
    const W = 210, H = 297, margin = 15;

    // Preload real official AISU & FIYA logos asynchronously
    const origin = window.location.origin;
    const [aisuLogoData, fiyaLogoData] = await Promise.all([
        loadLogoDataUrl(origin + '/imgnew/aisulogo.jpg'),
        loadLogoDataUrl(origin + '/imgnew/fiya-logo.webp'),
    ]);

    function addLetterheadFooter(pageNum, totalPages) {
        // Decorative geometric navy border segments on left and right
        doc.setFillColor(13, 27, 62);
        doc.rect(0, H - 20, 48, 0.9, 'F');
        doc.rect(W - 48, H - 20, 48, 0.9, 'F');
        doc.setDrawColor(255, 111, 15);
        doc.setLineWidth(0.5);
        doc.line(48, H - 20, W - 48, H - 20);

        // Social / Web contact line
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(7.5);
        doc.setTextColor(13, 27, 62);
        doc.text('www.aisu4india.in', 18, H - 14);
        doc.text('Official_AISU', W / 2, H - 14, { align: 'center' });
        doc.text('aisu4india', W - 26, H - 14, { align: 'right' });

        // Orange HQ correspondence address
        doc.setFont('helvetica', 'normal');
        doc.setFontSize(6.8);
        doc.setTextColor(224, 92, 0);
        doc.text('Correspondence Contact: Dubwaliya Yadavchapra, Chanpatia, West Champaran, Bihar, India – 845450.', W / 2, H - 9, { align: 'center' });

        doc.setFont('helvetica', 'bold');
        doc.setFontSize(7.8);
        doc.setTextColor(255, 111, 15);
        doc.text("All India Student's Union (HQ's).", W / 2, H - 4.5, { align: 'center' });

        doc.setFont('helvetica', 'normal');
        doc.setFontSize(6.5);
        doc.setTextColor(120, 120, 120);
        doc.text(`Page ${pageNum} of ${totalPages}`, W - margin, H - 4.5, { align: 'right' });
    }

    function addLetterhead() {
        // Subtle centered watermark behind page body (exact letterhead styling)
        if (aisuLogoData && doc.setGState && doc.GState) {
            try {
                doc.saveGraphicsState();
                doc.setGState(new doc.GState({ opacity: 0.06 }));
                doc.addImage(aisuLogoData, 'PNG', (W - 110) / 2, (H - 110) / 2 + 8, 110, 110);
                doc.restoreGraphicsState();
            } catch (e) {}
        }

        // Clean white official letterhead header
        doc.setFillColor(255, 255, 255);
        doc.rect(0, 0, W, 36, 'F');

        // Large orange "AISU" wordmark on the far left
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(26);
        doc.setTextColor(255, 111, 15);
        doc.text('AISU', 10, 16);

        // "National / Executive Committee" under AISU
        doc.setFontSize(8.5);
        doc.setTextColor(13, 27, 62);
        doc.text('National', 22, 23, { align: 'center' });
        doc.setFontSize(6.8);
        doc.text('Executive Committee', 22, 26.5, { align: 'center' });

        // Thin vertical orange divider
        doc.setDrawColor(255, 111, 15);
        doc.setLineWidth(0.7);
        doc.line(37, 4, 37, 26);

        // Real circular AISU logo
        if (aisuLogoData) {
            doc.addImage(aisuLogoData, 'PNG', 40, 4, 21, 21);
        } else {
            doc.setDrawColor(255, 111, 15);
            doc.circle(50.5, 14.5, 10);
            doc.setFontSize(8); doc.setTextColor(255, 111, 15);
            doc.text('AISU', 50.5, 15.5, { align: 'center' });
        }

        // Real circular FIYA logo right beside AISU logo
        if (fiyaLogoData) {
            doc.addImage(fiyaLogoData, 'PNG', 63, 4, 21, 21);
        } else {
            doc.setDrawColor(13, 27, 62);
            doc.circle(73.5, 14.5, 10);
            doc.setFontSize(8); doc.setTextColor(13, 27, 62);
            doc.text('FIYA', 73.5, 15.5, { align: 'center' });
        }

        // Title block matching uploaded letterhead
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(14.5);
        doc.setTextColor(255, 111, 15);
        doc.text("ALL INDIA STUDENT'S UNION", 145, 11.5, { align: 'center' });

        doc.setFont('helvetica', 'normal');
        doc.setFontSize(7.8);
        doc.setTextColor(13, 27, 62);
        doc.text('United We Stand; Divided we Fall: Union is Strength...', 145, 16, { align: 'center' });
        doc.text('A Div. of Federation of Indian Youth Association', 145, 19.8, { align: 'center' });
        doc.text('(Registered under Indian Trust Act, 1882).', 145, 23.4, { align: 'center' });

        // Contact row
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(7.2);
        doc.setTextColor(13, 27, 62);
        doc.text('president.aisu4india@gmail.com', 120, 29.8);
        doc.text('+91 8074853717', 173, 29.8);

        // Dual signature rules (orange + navy)
        doc.setDrawColor(255, 111, 15);
        doc.setLineWidth(0.75);
        doc.line(0, 32, W, 32);
        doc.setDrawColor(13, 27, 62);
        doc.setLineWidth(0.5);
        doc.line(0, 34.2, W, 34.2);
    }

    // ── PAGE 1: Title + Photo + Opening Para ──
    const totalPages = 5;
    addLetterhead();
    addLetterheadFooter(1, totalPages);

    let y = 40;
    // Title
    doc.setFont('helvetica', 'bold');
    doc.setFontSize(13);
    doc.setTextColor(20, 20, 20);
    doc.text('PRIMARY MEMBERSHIP & UNDERTAKING', W / 2, y, { align: 'center' });
    y += 6;
    doc.text('BY OFFICE BEARER', W / 2, y, { align: 'center' });
    // Underline
    y += 2;
    doc.setDrawColor(20, 20, 20);
    doc.setLineWidth(0.5);
    doc.line(margin + 20, y, W - margin - 20, y);
    y += 5;
    doc.setFont('helvetica', 'normal');
    doc.setFontSize(9);
    doc.setTextColor(60, 60, 60);
    doc.text('(To be submitted by individuals joining newly within the AllIndiaStudents\'Union – AISU)', W / 2, y, { align: 'center' });
    y += 10;

    // Passport Photo box
    const photoBoxW = 32, photoBoxH = 38;
    const photoX = (W - photoBoxW) / 2;
    doc.setDrawColor(100, 100, 100);
    doc.setLineWidth(0.5);
    doc.rect(photoX, y, photoBoxW, photoBoxH);

    function drawPhotoAndContinue(photoDataUrl) {
        if (photoDataUrl) {
            try { doc.addImage(photoDataUrl, 'JPEG', photoX + 1, y + 1, photoBoxW - 2, photoBoxH - 2); } catch(e) {}
        }
        y += photoBoxH + 8;

        // Opening declaration paragraph
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(10);
        doc.setTextColor(20, 20, 20);
        const openPara = `I, ${data.fullName || '_________________'} , son/daughter of ${data.parentName || '_________________'} , aged ${data.age || '__'} , currently residing at ${data.address || '_________________'} – PIN${data.pin || '______'} , do hereby solemnly affirm, declare, and undertake the following:`;
        const paraLines = doc.splitTextToSize(openPara, W - margin * 2);
        doc.text(paraLines, margin, y);
        y += paraLines.length * 5 + 6;

        // ── PAGES 2-4: Undertaking Clauses A–X ──
        const clauses = [
            ['A', 'That I am joining newly within the All India Students\' Union (AISU), a non-political and non-governmental student organization operating as a division of the Federation of Indian Youth Association, registered under the Indian Trust Act, 1882 (Registration No. 200/2022-23, dated 03-12-2022) and also registered under NITI Aayog, Government of India (Registration No. BR/2023/0335557). Having its registered office at: Dubwaliya Yadavchapra, Chanpatia, West Champaran, Bihar, India – 845450.'],
            ['B', 'That my engagement with AISU is entirely voluntary, honorary, and without any financial or employment claim, unless specifically stated and approved in writing by the competent authority.'],
            ['C', 'That I have never been convicted by any court of law and no criminal case, inquiry, or investigation is pending against me before any court, police station, or law enforcement authority in India or abroad. I undertake to immediately inform AISU in the event of any legal matter arising against me during my tenure.'],
            ['D', 'That I fully understand and accept that AISU shall not, under any circumstances, be held liable or responsible for any unauthorized act, illegal activity, criminal conduct, or civil wrong committed by me in my personal or professional capacity. If I am found involved in any act which is contrary to law, including but not limited to violence, corruption, impersonation, fraud, defamation, or any other offence punishable under law, I shall be personally liable for all legal consequences, including action initiated by any police, judicial, or governmental authority. AISU shall not bear any legal, financial, or reputational responsibility for such acts.'],
            ['E', 'That I shall not represent AISU in any public forum, government institution, media platform, or official matter without prior written approval from the competent authority. Unauthorized statements, representations, or public appearances made in the name of AISU shall be considered a violation of this undertaking.'],
            ['F', 'I affirm that I am not using AISU\'s platform for the promotion of any political party, leader, or ideology. I understand that AISU is a non-political organization, and any misuse of the platform for political purposes shall result in immediate removal and legal action if warranted.'],
            ['G', 'In the event of my resignation, removal, or end of tenure, I undertake to return all AISU-related property, documents, and digital access credentials and ensure a proper handover to the assigned successor or authority.'],
            ['H', 'I agree not to post, share, or publish any content on social media or digital platforms using AISU\'s name, logo, or representation without official approval. Any content posted in violation of this shall be solely my responsibility.'],
            ['I', 'I understand that AISU maintains a strict zero-tolerance policy toward any form of harassment, discrimination, bullying, or abuse based on gender, religion, caste, ethnicity, disability, or any other ground. Violation may lead to termination and possible legal action.'],
            ['J', 'That I shall maintain strict confidentiality regarding internal communications, decisions, records, and policies of AISU. I shall not leak, publish, or share sensitive or strategic information without written permission. I shall at all times maintain integrity, objectivity, and professionalism in my conduct.'],
            ['K', 'That I shall cooperate fully with any inquiry or investigation initiated by AISU or any competent authority into matters relating to my conduct. I shall also report any misconduct, policy violations, or fraudulent activity within AISU that comes to my knowledge.'],
            ['L', 'I commit to handling any student data, documents, or personal information accessed during my association with AISU in strict accordance with applicable data protection laws and AISU\'s internal data policies. I shall not store, share, leak, or misuse any such data for personal, financial, political, or non-official purposes.'],
            ['M', 'I shall not create, operate, manage, or administer any AISU-related social media pages, WhatsApp groups, websites, email accounts, or other digital communication platforms without prior written permission from the competent authority of AISU.'],
            ['N', 'I will use any AISU ID card, official documents, and other resources strictly for official and authorized organizational purposes. Misuse of such identity or resources for personal, financial, political, or unauthorized activities is strictly prohibited and may attract disciplinary and/or legal consequences.'],
            ['O', 'I hereby undertake that I shall not file any petition, complaint, representation, or legal document using the AISU letterhead, name, logo, or designation, without prior written permission from the National President or National Vice President of AISU.'],
            ['P', 'I hereby declare that I have read, understood, and agreed to abide by the Constitution and Rules & Regulations of the All India Student Union (AISU), as framed and amended from time to time by the competent authority.'],
            ['Q', 'I declare that I do not hold any position, financial interest, or affiliation with any individual, group, or organization that is in conflict with the aims and activities of AISU. If any such conflict arises during my tenure, I shall promptly disclose it in writing to the National Executive Body.'],
            ['R', 'I understand that my membership or designation in AISU is non-transferable. I shall not assign, delegate, or allow any other individual to act on my behalf or in my name as a representative of AISU without prior written approval from the competent authority.'],
            ['S', 'I acknowledge that all content, materials, designs, documents, or media created by me in my capacity as an AISU member, including but not limited to reports, posts, presentations, and logos, shall be the intellectual property of AISU.'],
            ['T', 'In case I wish to resign from my position or membership, I shall submit a formal written request to the AISU. I shall not claim any right to use AISU\'s name, title, or resources post-resignation.'],
            ['U', 'That I acknowledge this undertaking shall remain in force throughout the tenure of my association with AISU. Violation of any provision herein shall result in disciplinary action including suspension, expulsion, termination of post, and/or legal proceedings.'],
            ['V', 'That I understand my position within AISU is voluntary and honorary. It does not constitute an offer of employment nor entitle me to any salary, honorarium, or financial benefit unless explicitly provided in writing by AISU.'],
            ['W', 'I hereby declare and affirm that the government-issued identity proof submitted by me to the AISU is genuine, valid, and duly issued by a competent authority of the Government of India or a State Government. I undertake that the said document has not been forged, altered, or tampered with in any manner.'],
            ['X', 'That any dispute, conflict, or legal proceeding arising out of this undertaking or my association with AISU shall be subject to the exclusive jurisdiction of the competent courts located at West Champaran, Bihar.']
        ];

        doc.setFont('helvetica', 'italic');
        doc.setFontSize(9.5);

        clauses.forEach(([letter, text]) => {
            if (y > H - 35) {
                addLetterheadFooter(doc.internal.getCurrentPageInfo().pageNumber, totalPages);
                doc.addPage();
                addLetterhead();
                y = 38;
            }
            const fullText = `${letter}. ${text}`;
            const lines = doc.splitTextToSize(fullText, W - margin * 2 - 4);
            doc.setTextColor(30, 30, 30);
            doc.text(lines, margin + 4, y);
            y += lines.length * 4.8 + 3;
        });

        // ── LAST PAGE: Solemn Declaration + Signature ──
        if (y > H - 80) {
            addLetterheadFooter(doc.internal.getCurrentPageInfo().pageNumber, totalPages);
            doc.addPage();
            addLetterhead();
            y = 38;
        }

        y += 4;
        doc.setFont('helvetica', 'italic');
        doc.setFontSize(9.5);
        doc.setTextColor(20, 20, 20);
        const solemnText = 'I solemnly declare that the above statements are true and correct to the best of my knowledge and belief. I am executing this undertaking voluntarily, in sound mind, and with full awareness of its legal implications, without any coercion, pressure, or undue influence.';
        const solemnLines = doc.splitTextToSize(solemnText, W - margin * 2);
        doc.text(solemnLines, margin, y);
        y += solemnLines.length * 5 + 8;

        doc.setFont('helvetica', 'normal');
        doc.setFontSize(10);
        doc.text(`Declared and Signed on:`, margin, y);
        doc.setFont('helvetica', 'bold');
        doc.setTextColor(255, 111, 15);
        doc.text(data.submissionDate || new Date().toLocaleString(), margin + 45, y);
        y += 5;
        doc.setFont('helvetica', 'normal');
        doc.setTextColor(20, 20, 20);
        doc.text(`Mode of Submission:`, margin, y);
        doc.setFont('helvetica', 'bold');
        doc.text(data.modeOfSubmission || 'Electronic', margin + 38, y);
        y += 12;

        // Signature box
        const sigBoxX = W - margin - 50;
        doc.setDrawColor(80, 80, 80);
        doc.setLineWidth(0.4);
        doc.rect(sigBoxX, y - 2, 48, 22);

        function drawSignAndFinalize(signDataUrl) {
            if (signDataUrl) {
                try { doc.addImage(signDataUrl, 'JPEG', sigBoxX + 2, y, 44, 18); } catch(e) {}
            }
            y += 24;
            doc.setFont('helvetica', 'normal');
            doc.setFontSize(8.5);
            doc.setTextColor(60, 60, 60);
            doc.text('Signature of the Declarant:', sigBoxX, y);

            y += 10;
            // Summary table
            doc.setFillColor(255, 111, 15);
            doc.rect(margin, y, W - margin * 2, 6, 'F');
            doc.setFont('helvetica', 'bold');
            doc.setFontSize(8);
            doc.setTextColor(255, 255, 255);
            doc.text('MEMBER SUMMARY', W / 2, y + 4.2, { align: 'center' });
            y += 12;

            const summaryRows = [
                ['Full Name (in BLOCK letters):', String(data.fullName || '').toUpperCase()],
                ['State & District:', `${data.state || ''} , ${data.district || ''}`],
                ['Mobile Number:', data.mobile || ''],
                ['Email ID:', data.email || ''],
                [`Government-issued ID Proof (Type & Number):`, `${data.govtIdType || ''} – ${data.govtIdNumber || ''}`]
            ];
            doc.setFont('helvetica', 'normal');
            doc.setFontSize(9);
            summaryRows.forEach(([label, val]) => {
                doc.setTextColor(20, 20, 20);
                doc.setFont('helvetica', 'bold');
                doc.text(label, margin, y);
                doc.setFont('helvetica', 'normal');
                doc.setTextColor(60, 60, 60);
                doc.text(val, margin + 75, y);
                y += 6;
            });

            y += 5;
            doc.setFont('helvetica', 'bold');
            doc.setFontSize(10);
            doc.setTextColor(20, 20, 20);
            doc.text('-------The End-------', W / 2, y, { align: 'center' });

            addLetterheadFooter(doc.internal.getCurrentPageInfo().pageNumber, totalPages);

            const fname = 'AISU_Primary_Membership_Undertaking_' + (data.fullName || 'Member').replace(/\s+/g, '_') + '.pdf';
            doc.save(fname);

            const area = document.getElementById('pdf-download-area');
            if (area) {
                area.innerHTML = `<div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:10px;padding:14px 18px;font-size:0.88rem;color:#166534;display:inline-flex;align-items:center;gap:10px;">
                    <i class="bi bi-file-earmark-pdf-fill fs-5"></i>
                    <div>Application form <strong>${fname}</strong> has been downloaded!<br>
                    <small style="color:#6b7280;">Your unique AISU Member ID and login credentials will be emailed after approval by National Officers.</small></div>
                </div>`;
            }
        }

        // Load signature image if present
        if (data.signFile) {
            const reader = new FileReader();
            reader.onload = e => drawSignAndFinalize(e.target.result);
            reader.readAsDataURL(data.signFile);
        } else {
            drawSignAndFinalize(null);
        }
    }

    // Load photo if present
    if (data.photoFile) {
        const reader = new FileReader();
        reader.onload = e => drawPhotoAndContinue(e.target.result);
        reader.readAsDataURL(data.photoFile);
    } else {
        drawPhotoAndContinue(null);
    }
}

// ─── SHARED PAYMENT VALIDATION & SERIALIZATION ──────────────
function appendAndValidatePayment(fd, prefix, feeSelector) {
    const gv = id => { const el = document.getElementById(id); return el ? el.value.trim() : ''; };
    const feeEl = document.querySelector(feeSelector);
    const feeAmt = feeEl ? Number(feeEl.textContent || 0) : 0;

    const rzpRadio = document.getElementById(prefix + '-pay-rzp');
    const qrRadio  = document.getElementById(prefix + '-pay-qr');
    const payMethod = (qrRadio && qrRadio.checked) ? 'phonepe_qr'
                    : (rzpRadio && rzpRadio.checked) ? 'razorpay' : 'free';

    const rzpId  = gv(prefix + '-razorpay-payment-id');
    const rzpOrd = gv(prefix + '-razorpay-order-id');
    const rzpSig = gv(prefix + '-razorpay-signature');
    const utr    = gv(prefix + '-utr-number');
    const payEl  = document.getElementById(prefix + '-payment-proof');

    if (feeAmt > 0) {
        if (payMethod === 'razorpay' && (!rzpId || !rzpOrd || !rzpSig)) {
            showToast('Please complete the online Razorpay payment or switch to Manual Payment.', 'error');
            return false;
        }
        if (payMethod === 'phonepe_qr' && !utr && !(payEl && payEl.files[0])) {
            showToast('Please enter the UTR / Transaction Reference No. and upload the payment screenshot.', 'error');
            return false;
        }
        if (payMethod === 'phonepe_qr' && !(payEl && payEl.files[0])) {
            showToast('Please upload your manual payment screenshot.', 'error');
            return false;
        }
    }

    fd.append('payment_method', feeAmt <= 0 ? 'free' : payMethod);
    if (rzpId)  fd.append('razorpay_payment_id', rzpId);
    if (rzpOrd) fd.append('razorpay_order_id', rzpOrd);
    if (rzpSig) fd.append('razorpay_signature', rzpSig);
    if (utr)    fd.append('utr_number', utr);
    if (payEl && payEl.files[0]) fd.append('payment_proof', payEl.files[0]);
    return true;
}

// ─── SUBMIT STUDENT MEMBERSHIP ──────────────────────────────
async function submitStudentMembership() {
    let allOk = true;
    document.querySelectorAll('#student-form-container [required]').forEach(el => {
        el.classList.remove('is-invalid');
        if (el.type === 'checkbox' && !el.checked) { el.classList.add('is-invalid'); allOk = false; }
        else if (!el.value && el.type !== 'checkbox' && el.type !== 'file') { el.classList.add('is-invalid'); allOk = false; }
    });
    if (!allOk) { showToast('Please fill all required fields and check all declarations.', 'error'); return; }
    if (!(document.getElementById('sm-email-verify-token')?.value || '').trim()) {
        showToast('Please verify your email address with OTP before submitting.', 'error');
        return;
    }
    {
        const ageRaw = (document.getElementById('sm-age')?.value || '').trim();
        const ageNum = Number(ageRaw);
        if (!/^\d+$/.test(ageRaw) || ageNum < 10 || ageNum > 35) {
            document.getElementById('sm-age')?.classList.add('is-invalid');
            showToast('Age must be between 10 and 35. Please check your Date of Birth and Age.', 'error');
            return;
        }
    }

    const submitBtn = document.getElementById('sm-submit-btn');
    const fd = new FormData();
    const gv = id => { const el = document.getElementById(id); return el ? el.value.trim() : ''; };
    const fields = {
        fullname: gv('sm-fullname'), parent_name: gv('sm-parent'),
        dob: gv('sm-dob'), age: gv('sm-age'), gender: gv('sm-gender'),
        address: gv('sm-address'), pin: gv('sm-pin'), institution: gv('sm-institution'),
        state: gv('sm-state'), district: gv('sm-district'), city: gv('sm-city'),
        mobile: gv('sm-mobile'), email: gv('sm-email'),
        heard_about: gv('sm-heard'), mode_of_submission: gv('sm-mode'),
    };
    for (const [k, v] of Object.entries(fields)) fd.append(k, v);
    fd.append('email_verify_token', gv('sm-email-verify-token'));
    try {
        const manualRc = (document.getElementById('sm-referral-code')?.value || '').trim().toUpperCase();
        const storedRc = (localStorage.getItem('aisu_ref_code') || '').trim().toUpperCase();
        const rt = parseInt(localStorage.getItem('aisu_ref_ts') || '0', 10);
        const rc = manualRc || ((storedRc && (!rt || (Date.now() - rt) <= 30 * 86400000)) ? storedRc : '');
        if (rc) fd.append('referral_code', rc);
    } catch (e) {}

    if (!appendAndValidatePayment(fd, 'sm', '.sm-fee-val')) return;

    if (submitBtn) { submitBtn.disabled = true; submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Submitting...'; }

    try {
        const fallbackBase = '/backend-php/api';
        const base = (typeof API_BASE !== 'undefined') ? API_BASE : fallbackBase;
        const res = await fetch(base + '/students/apply', { method: 'POST', body: fd });
        const json = await res.json();
        if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = 'Submit Application'; }
        if (json.success) {
            document.getElementById('student-form-container').style.display = 'none';
            const s = document.getElementById('student-success');
            if (s) s.style.display = 'block';
            showToast('Student membership application submitted!', 'success');
        } else {
            showToast(json.message || 'Submission failed.', 'error');
        }
    } catch(e) {
        if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = '<i class="bi bi-send-fill me-2"></i>Submit Student Membership Application'; }
        showToast('Failed to submit application. Please ensure the backend server is running and try again.', 'error');
    }
}

// ─── TOAST NOTIFICATION SYSTEM ────────────────────────────────
function showToast(message, type = 'info') {
    const colors = { success: '#28a745', error: '#dc3545', info: '#0d6efd', warning: '#ffc107' };
    const icons  = { success: 'check-circle-fill', error: 'x-circle-fill', info: 'info-circle-fill', warning: 'exclamation-circle-fill' };
    let container = document.getElementById('aisu-toast-container');
    if (!container) {
        container = document.createElement('div');
        container.id = 'aisu-toast-container';
        container.style.cssText = 'position:fixed;top:80px;right:20px;z-index:9999;display:flex;flex-direction:column;gap:10px;';
        document.body.appendChild(container);
    }
    const toast = document.createElement('div');
    toast.style.cssText = `background:${colors[type]};color:#fff;padding:14px 20px;border-radius:10px;box-shadow:0 4px 20px rgba(0,0,0,0.2);display:flex;align-items:center;gap:12px;max-width:360px;font-size:0.9rem;animation:slideInRight 0.3s ease;`;
    toast.innerHTML = `<i class="bi bi-${icons[type]}" style="font-size:1.2rem;flex-shrink:0;"></i><span>${message}</span>`;
    container.appendChild(toast);
    setTimeout(() => { toast.style.animation = 'fadeOut 0.3s ease forwards'; setTimeout(() => toast.remove(), 300); }, 4000);
}

// ══════════════════════════════════════════════════════════════
//  RAZORPAY PAYMENT INTEGRATION
// ══════════════════════════════════════════════════════════════

/**
 * Initialize Razorpay checkout for a membership type.
 * @param {'primary'|'student'} type - Membership type
 * @param {'primary'|'student'} formType - For HTML element ID prefix
 */
async function initRazorpayPayment(type, formType) {
    const apiBase = (typeof API_BASE !== 'undefined')
        ? API_BASE
        : '/backend-php/api';

    try {
        showToast('Creating payment order...', 'info');

        // Step 1: Create order on backend
        const res = await fetch(apiBase + '/payment/create-order', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ type })
        });
        const orderData = await res.json();

        if (!orderData.success) {
            showToast(orderData.message || 'Failed to initiate payment. Please try again.', 'error');
            return;
        }

        const { order_id, amount, key_id } = orderData.data;
        const rupeeFee = Math.round((amount || 0) / 100);
        const feeDescMap = {
            primary: 'Primary Membership Fee',
            student: 'Student Membership Fee',
            affiliation: 'Organizational Affiliation Fee',
            internship: 'Internship Application Fee',
            icell: 'Innovation Cell Fee',
            complaint: 'Grievance / Complaint Fee'
        };

        // Step 2: Open Razorpay checkout
        const rzp = new Razorpay({
            key: key_id,
            amount: amount,
            currency: 'INR',
            name: 'All India Students Union',
            description: `${feeDescMap[type] || 'Registration Fee'} (₹${rupeeFee})`,
            order_id: order_id,
            prefill: {
                name: document.getElementById(formType + '-fullname')?.value || '',
                email: document.getElementById(formType + '-email')?.value || '',
                contact: document.getElementById(formType + '-mobile')?.value || '',
            },
            theme: {
                color: '#FF6F0F'
            },
            handler: async function (response) {
                try {
                    const vRes = await fetch(apiBase + '/payment/verify', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            razorpay_payment_id: response.razorpay_payment_id,
                            razorpay_order_id: response.razorpay_order_id || order_id,
                            razorpay_signature: response.razorpay_signature || '',
                        })
                    });
                    const vJson = await vRes.json();
                    if (!vJson.success) {
                        showToast(vJson.message || 'Payment verification failed.', 'error');
                        return;
                    }
                } catch (verErr) {
                    showToast('Could not verify payment with server.', 'error');
                    return;
                }

                const hiddenField = document.getElementById(formType + '-razorpay-payment-id');
                if (hiddenField) hiddenField.value = response.razorpay_payment_id;
                const ordField = document.getElementById(formType + '-razorpay-order-id');
                if (ordField) ordField.value = response.razorpay_order_id || order_id;
                const sigField = document.getElementById(formType + '-razorpay-signature');
                if (sigField) sigField.value = response.razorpay_signature || '';

                // Mark the payment as done
                const payBtn = document.getElementById(formType + '-pay-btn');
                if (payBtn) {
                    payBtn.innerHTML = '<i class="bi bi-check-circle-fill me-2"></i>Payment Verified';
                    payBtn.style.background = '#16a34a';
                    payBtn.style.borderColor = '#16a34a';
                    payBtn.disabled = true;
                }

                showToast('Payment verified! ID: ' + response.razorpay_payment_id, 'success');
            },
            modal: {
                ondismiss: function () {
                    showToast('Payment cancelled. You can try again.', 'warning');
                }
            }
        });

        rzp.on('payment.failed', function (response) {
            showToast('Payment failed: ' + (response.error?.description || 'Unknown error'), 'error');
        });

        // Debug: Log Razorpay instance
        console.log('Razorpay instance created, opening checkout...');
        rzp.open();

    } catch (e) {
        console.error('Razorpay error:', e);
        showToast('Could not connect to payment gateway. Please try again.', 'error');
    }
}

// Inject toast animation CSS
if (!document.getElementById('aisu-toast-css')) {
    const s = document.createElement('style');
    s.id = 'aisu-toast-css';
    s.textContent = '@keyframes slideInRight{from{opacity:0;transform:translateX(40px)}to{opacity:1;transform:translateX(0)}} @keyframes fadeOut{from{opacity:1}to{opacity:0;transform:translateX(40px)}}';
    document.head.appendChild(s);
}
