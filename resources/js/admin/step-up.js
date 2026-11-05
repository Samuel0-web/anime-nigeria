// resources/js/admin/step-up.js
// Reusable step-up verification modal.
//
//   const grant = await requestStepUp({ scope, title, summary, confirmLabel });
//   // grant is a one-time token, or null if the person cancelled. Send it with the protected request.
//
// The server decides the method (password, or an emailed 6-digit code for accounts with no password).
// While a request runs, every input and button in the modal is disabled (setLoading), and a busy
// flag blocks duplicate submissions, including auto-submit of a completed code.
import { api } from '../modules/api';
import { useModal } from '../modules/modal';
import { setLoading, clearLoading } from '../modules/loading-state';

const ENDPOINT = '/admin/api/step-up';
const OTP_LENGTH = 6;

const escapeHtml = (value) => String(value).replace(/[&<>"']/g, (ch) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[ch]));

const clock = (seconds) => {
    const s = Math.max(0, Math.ceil(seconds));
    return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
};

const el = (tag, className) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    return node;
};

export function requestStepUp({ scope, title, summary = [], confirmLabel = 'Verify and continue' }) {
    const modal = useModal();

    return new Promise((resolve) => {
        let settled = false;
        let busy = false;
        let info = null;
        let stops = [];

        const stopAll = () => { stops.forEach((stop) => stop()); stops = []; };

        const settle = (value) => {
            if (settled) return;
            settled = true;
            stopAll();
            resolve(value);
        };

        // Calls onTick every 250ms with the seconds left; onDone fires once at zero.
        const countdown = (seconds, onTick, onDone) => {
            const end = Date.now() + seconds * 1000;
            let id = 0;
            const stop = () => window.clearInterval(id);
            const tick = () => {
                const left = (end - Date.now()) / 1000;
                if (left <= 0) { stop(); onTick(0); onDone?.(); return; }
                onTick(left);
            };
            id = window.setInterval(tick, 250);
            stops.push(stop);
            tick();
            return stop;
        };

        const q = (selector) => modal.getModal()?.querySelector(selector) ?? null;
        const announce = (message) => { const n = q('[data-stepup-sr]'); if (n) n.textContent = message || ''; };
        const showError = (message) => {
            const n = q('[data-stepup-error]');
            if (n) { n.textContent = message || ''; n.hidden = !message; }
            if (message) announce(message);
        };

        const makeButton = (label, className, onClick) => {
            const b = el('button', className);
            b.type = 'button';
            b.textContent = label;
            b.addEventListener('click', onClick);
            return b;
        };
        const cancelButton = () => makeButton('Cancel', 'akd-btn akd-btn--secondary', () => modal.close());

        const setView = (content, buttons) => {
            stopAll();
            modal.getBody().replaceChildren(content);
            const footer = modal.getFooter();
            footer.replaceChildren(...buttons);
            footer.hidden = false;
            content.querySelector('input, button')?.focus();
        };

        const summaryHtml = () => {
            const items = summary.map((item) => `<li>${escapeHtml(item)}</li>`).join('');
            return `<div class="akd-stepup__summary">
                <p class="akd-stepup__lead">You’re about to:</p>
                ${items ? `<ul class="akd-stepup__list">${items}</ul>` : ''}
            </div>`;
        };

        const showFatal = (message) => {
            const wrap = el('div', 'akd-stepup');
            wrap.innerHTML = `<p class="akd-delete-confirm__error" role="alert">${escapeHtml(message)}</p>`;
            setView(wrap, [makeButton('Close', 'akd-btn akd-btn--secondary', () => modal.close())]);
        };

        // ------------------------------------------------------------------ load
        async function load() {
            try {
                const res = await api(`${ENDPOINT}?scope=${encodeURIComponent(scope)}`, { method: 'GET' });
                if (res.success === false) throw new Error('rejected');
                info = res.data;
            } catch (err) {
                showFatal(err.data?.message || 'Unable to start verification. Please try again.');
                return;
            }

            if (info.method === 'password') showPassword();
            else if (info.method === 'email_code') showCodeIntro();
            else showFatal(info.message || 'Verification isn’t available for this account.');
        }

        // ------------------------------------------------------------------ password
        function showPassword() {
            const wrap = el('div', 'akd-stepup');
            wrap.innerHTML = `${summaryHtml()}
                <label class="akd-2fa__label" for="akdStepUpPassword">Confirm with your current password</label>
                <div class="akd-password-field">
                    <input type="password" id="akdStepUpPassword" class="akd-password-field__input"
                        autocomplete="current-password" data-stepup-password>
                    <button type="button" class="akd-password-field__toggle" data-stepup-toggle
                        aria-label="Show password" aria-pressed="false">
                        <i class="fa-solid fa-eye" aria-hidden="true"></i>
                    </button>
                </div>
                <p class="akd-delete-confirm__error" role="alert" data-stepup-error hidden></p>
                <p class="akd-stepup__cooldown" data-stepup-cooldown hidden></p>
                <p class="visually-hidden" role="status" aria-live="polite" data-stepup-sr></p>`;

            let locked = false;
            const primary = makeButton(confirmLabel, 'akd-btn akd-btn--primary', () => submit());
            setView(wrap, [cancelButton(), primary]);

            const input = wrap.querySelector('[data-stepup-password]');
            const toggle = wrap.querySelector('[data-stepup-toggle]');
            const cooldownEl = wrap.querySelector('[data-stepup-cooldown]');
            primary.disabled = true;

            const refresh = () => {
                input.disabled = locked;
                primary.disabled = locked || input.value === '';
            };

            toggle.addEventListener('click', () => {
                const shown = input.type === 'text';
                input.type = shown ? 'password' : 'text';
                toggle.setAttribute('aria-pressed', String(!shown));
                toggle.setAttribute('aria-label', shown ? 'Show password' : 'Hide password');
                toggle.firstElementChild.className = shown ? 'fa-solid fa-eye' : 'fa-solid fa-eye-slash';
            });
            input.addEventListener('input', () => { showError(''); refresh(); });
            input.addEventListener('keydown', (event) => {
                if (event.key === 'Enter') { event.preventDefault(); submit(); }
            });

            async function submit() {
                if (busy || locked || input.value === '') return;
                const password = input.value;
                busy = true;
                showError('');
                announce('Verifying password');
                setLoading(primary, 'Verifying…');
                let grant = null;

                try {
                    const res = await api(`${ENDPOINT}/verify`, {
                        method: 'POST',
                        body: { scope, method: 'password', password },
                    });

                    if (res.success === false) showError(res.errors?.general || 'Incorrect password.');
                    else grant = res.data.grant;
                } catch (err) {
                    if (err.status === 429 && Number(err.data?.retry_after) > 0) {
                        locked = true;
                        cooldownEl.hidden = false;
                        countdown(Number(err.data.retry_after),
                            (left) => { cooldownEl.textContent = `Too many attempts. Try again in ${clock(left)}.`; },
                            () => { locked = false; cooldownEl.hidden = true; refresh(); input.focus(); });
                    } else {
                        showError(err.data?.message || 'Something went wrong. Please try again.');
                    }
                } finally {
                    input.value = ''; // the password never outlives the request
                    clearLoading(primary);
                    busy = false;
                    refresh();
                }

                if (grant) { settle(grant); modal.close(); } else if (!locked) input.focus();
            }
        }

        // ------------------------------------------------------------------ email code
        async function fetchCode() {
            try {
                const res = await api(`${ENDPOINT}/challenge`, { method: 'POST', body: { scope } });

                if (res.success === false) return { error: res.errors?.general || 'Unable to send the code.' };

                return { next: { resendAfter: res.data.resend_after, expiresIn: res.data.expires_in } };
            } catch (err) {
                if (err.status === 429) {
                    const wait = Number(err.data?.retry_after) || 0;

                    // A code that is still valid can be entered even though a new one can't be requested yet.
                    if (err.data?.has_active) {
                        return { next: { resendAfter: wait, expiresIn: Number(err.data.expires_in) || 0, existing: true } };
                    }

                    return { error: err.data?.message || 'Please wait before requesting another code.', wait };
                }

                return { error: err.data?.message || 'Unable to send the code. Please try again.' };
            }
        }

        function showCodeIntro(note = '') {
            const wrap = el('div', 'akd-stepup');
            wrap.innerHTML = `${summaryHtml()}
                <p class="akd-stepup__text">We’ll email a 6-digit code to <strong>${escapeHtml(info.email_masked)}</strong>.
                It expires in ${Math.round(info.code_ttl / 60)} minutes. Never share it with anyone.</p>
                <p class="akd-delete-confirm__error" role="alert" data-stepup-error hidden></p>
                <p class="visually-hidden" role="status" aria-live="polite" data-stepup-sr></p>`;

            const send = makeButton('Send code', 'akd-btn akd-btn--primary', async () => {
                if (busy) return;
                busy = true;
                showError('');
                announce('Sending code');
                setLoading(send, 'Sending…');
                const { next, error } = await fetchCode();
                clearLoading(send);
                busy = false;

                if (next) { announce('Code sent'); showCodeEntry(next); return; }

                showError(error);
                if (info) send.focus();
            });

            setView(wrap, [cancelButton(), send]);
            if (note) showError(note);
        }

        function showCodeEntry({ resendAfter, expiresIn, existing = false }) {
            const wrap = el('div', 'akd-stepup');
            const boxesHtml = Array.from({ length: OTP_LENGTH }, (_, i) => `
                <input type="text" inputmode="numeric" pattern="[0-9]*" class="akd-otp__box" data-otp-box
                    autocomplete="${i === 0 ? 'one-time-code' : 'off'}" aria-label="Digit ${i + 1} of ${OTP_LENGTH}">`).join('');

            wrap.innerHTML = `
                <p class="akd-stepup__text" id="akdStepUpCodeLabel">${existing ? 'Enter the 6-digit code we emailed to' : 'Enter the 6-digit code we sent to'}
                    <strong>${escapeHtml(info.email_masked)}</strong>.</p>
                <div class="akd-otp" role="group" aria-labelledby="akdStepUpCodeLabel">${boxesHtml}</div>
                <p class="akd-stepup__timer" data-stepup-expiry></p>
                <p class="akd-delete-confirm__error" role="alert" data-stepup-error hidden></p>
                <p class="akd-stepup__cooldown" data-stepup-lock hidden></p>
                <p class="visually-hidden" role="status" aria-live="polite" data-stepup-sr></p>
                <div class="akd-stepup__resend">
                    <button type="button" class="akd-btn akd-btn--secondary" data-stepup-resend disabled>Resend code</button>
                    <span class="akd-stepup__resend-note" data-stepup-resend-note></span>
                </div>`;

            let expired = false;
            let exhausted = false;
            let locked = false;
            let resendWait = Math.max(0, Number(resendAfter) || 0);

            const verifyBtn = makeButton(confirmLabel, 'akd-btn akd-btn--primary', () => verify());
            setView(wrap, [cancelButton(), verifyBtn]);

            const boxes = Array.from(wrap.querySelectorAll('[data-otp-box]'));
            const expiryEl = wrap.querySelector('[data-stepup-expiry]');
            const lockEl = wrap.querySelector('[data-stepup-lock]');
            const resendBtn = wrap.querySelector('[data-stepup-resend]');
            const resendNote = wrap.querySelector('[data-stepup-resend-note]');
            const value = () => boxes.map((b) => b.value).join('');
            const blocked = () => expired || exhausted || locked;

            const refresh = () => {
                boxes.forEach((b) => { b.disabled = blocked(); });
                verifyBtn.disabled = blocked() || value().length !== OTP_LENGTH;
                resendBtn.disabled = resendWait > 0 || busy;
                resendNote.textContent = resendWait > 0 ? `You can request another code in ${clock(resendWait)}.` : '';
            };

            const setCode = (digits, from = 0) => {
                digits.split('').slice(0, OTP_LENGTH - from).forEach((digit, offset) => { boxes[from + offset].value = digit; });
                const next = boxes[Math.min(from + digits.length, OTP_LENGTH - 1)];
                next?.focus();
                refresh();
                if (value().length === OTP_LENGTH) verify(); // auto-submit once, guarded by `busy`
            };

            boxes.forEach((box, i) => {
                box.addEventListener('input', () => {
                    showError('');
                    const digits = box.value.replace(/\D/g, '');
                    box.value = '';
                    if (digits === '') { refresh(); return; }
                    setCode(digits.length > 1 ? digits : digits, i); // autofill and typing share one path
                });
                box.addEventListener('keydown', (event) => {
                    if (event.key === 'Backspace' && box.value === '' && boxes[i - 1]) {
                        event.preventDefault();
                        boxes[i - 1].value = '';
                        boxes[i - 1].focus();
                        refresh();
                    } else if (event.key === 'ArrowLeft' && boxes[i - 1]) {
                        event.preventDefault();
                        boxes[i - 1].focus();
                    } else if (event.key === 'ArrowRight' && boxes[i + 1]) {
                        event.preventDefault();
                        boxes[i + 1].focus();
                    } else if (event.key === 'Enter') {
                        event.preventDefault();
                        verify();
                    }
                });
                box.addEventListener('paste', (event) => {
                    event.preventDefault();
                    const digits = (event.clipboardData || window.clipboardData).getData('text').replace(/\D/g, '');
                    if (digits) setCode(digits.slice(0, OTP_LENGTH), digits.length >= OTP_LENGTH ? 0 : i);
                });
                box.addEventListener('focus', () => box.select());
            });

            // Expiry and resend timers
            if (Number(expiresIn) > 0) {
                countdown(Number(expiresIn), (left) => { expiryEl.textContent = `Code expires in ${clock(left)}`; }, () => {
                    expired = true;
                    expiryEl.textContent = 'This code has expired.';
                    showError('This code has expired. Request a new one.');
                    refresh();
                });
            } else {
                expired = true;
                expiryEl.textContent = 'This code has expired.';
            }

            if (resendWait > 0) {
                countdown(resendWait, (left) => { resendWait = Math.ceil(left); refresh(); }, () => { resendWait = 0; refresh(); });
            }

            resendBtn.addEventListener('click', async () => {
                if (busy || resendWait > 0) return;
                busy = true;
                showError('');
                announce('Sending a new code');
                setLoading(resendBtn, 'Sending…');
                const { next, error } = await fetchCode();
                clearLoading(resendBtn);
                busy = false;

                if (next) { showCodeEntry({ ...next, existing: false }); announce('A new code was sent'); return; }

                showError(error);
                refresh();
            });

            async function verify() {
                if (busy || blocked()) return;

                if (value().length !== OTP_LENGTH) {
                    showError('Enter all 6 digits.');
                    return;
                }

                const code = value();
                busy = true;
                showError('');
                announce('Verifying code');
                setLoading(verifyBtn, 'Verifying…');
                let grant = null;

                try {
                    const res = await api(`${ENDPOINT}/verify`, {
                        method: 'POST',
                        body: { scope, method: 'email_code', code },
                    });

                    if (res.success === false) {
                        const left = res.attempts_left;
                        boxes.forEach((b) => { b.value = ''; });

                        if (left === 0) {
                            exhausted = true;
                            showError('Too many incorrect attempts. Request a new code.');
                        } else {
                            showError('That code is incorrect or has expired.' + (typeof left === 'number' ? ` ${left} attempt${left === 1 ? '' : 's'} left.` : ''));
                        }
                    } else {
                        grant = res.data.grant;
                    }
                } catch (err) {
                    boxes.forEach((b) => { b.value = ''; });

                    if (err.status === 429 && Number(err.data?.retry_after) > 0) {
                        locked = true;
                        lockEl.hidden = false;
                        countdown(Number(err.data.retry_after),
                            (left) => { lockEl.textContent = `Too many attempts. Try again in ${clock(left)}.`; },
                            () => { locked = false; lockEl.hidden = true; refresh(); boxes[0].focus(); });
                    } else {
                        showError(err.data?.message || 'Something went wrong. Please try again.');
                    }
                } finally {
                    clearLoading(verifyBtn);
                    busy = false;
                    refresh();
                }

                if (grant) { settle(grant); modal.close(); } else if (!blocked()) boxes[0].focus();
            }

            refresh();
        }

        // ------------------------------------------------------------------ open
        const loading = el('div', 'akd-stepup');
        loading.innerHTML = '<p class="akd-sessions__loading" role="status">Checking verification options…</p>';

        modal.open({
            title: 'Confirm it’s you',
            subtitle: title,
            content: loading,
            footer: null,
            className: 'akd-modal--stepup',
            beforeClose: () => {
                if (busy) return false; // never abandon a request in flight
                settle(null);
                return true;
            },
        }).then(load);
    });
}