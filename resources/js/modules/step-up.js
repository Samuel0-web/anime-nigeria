// resources/js/modules/step-up.js
// Reusable step-up dialog. The server decides the method (password, or an emailed code for
// accounts without one); the browser only presents it.
//
//   const token = await requestStepUp({ scope: 'smtp.update', title: '...', summary: '...' });
//   if (!token) return;   // cancelled
//   api(url, { ..., headers: { 'X-Step-Up-Token': token } });
//
// The token authorises ONE change for that scope and expires after a few minutes.
import { useModal } from './modal.js';
import { api } from './api.js';
import { setLoading, clearLoading } from './loading-state.js';
import { createOtpInput } from './otp-input.js';

const ENDPOINT = '/admin/api/step-up';
const CODE_LENGTH = 6;

const UNAVAILABLE = {
    no_verified_email: 'Your account has no verified email address, so verification is not possible. Ask someone with server access to use the recovery tool.',
    not_configured: 'Verification codes can’t be sent because the server is missing a valid APP_KEY.',
};

export function securityNoticeText(result) {
    return result?.notification === 'sent'
        ? ' A security notice was sent to your email.'
        : ' We couldn’t send the security notice email.';
}

const clock = (seconds) => {
    const s = Math.max(0, Math.floor(seconds));
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
};

function make(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
}

function button(label, className, onClick) {
    const node = make('button', `akd-btn ${className}`, label);
    node.type = 'button';
    node.addEventListener('click', onClick);
    return node;
}

// Turns a thrown api() error into a plain object.
function fromError(err) {
    const retry = Number(err.data?.retry_after) || 0;
    return { rateLimited: err.status === 429, retryAfter: retry, message: err.data?.message || '', status: err.status };
}

export function requestStepUp({ scope, title = 'Confirm it’s you', summary = '' }) {
    return new Promise((resolve) => {
        const modal = useModal();
        let busy = false;
        let settled = false;
        let ticker = null;
        let tick = () => {};

        const stopTicker = () => { if (ticker) { clearInterval(ticker); ticker = null; } };
        const settle = (token) => {
            if (settled) return;
            settled = true;
            stopTicker();
            resolve(token);
        };

        const setBody = (node) => modal.getBody()?.replaceChildren(node);
        const setFooter = (...nodes) => {
            const footer = modal.getFooter();
            if (!footer) return;
            footer.hidden = false;
            footer.replaceChildren(...nodes);
        };
        const cancelBtn = () => button('Cancel', 'akd-btn--secondary', () => modal.close());

        modal.open({
            title,
            subtitle: summary,
            content: make('p', 'akd-stepup__meta', 'Loading…'),
            footer: null,
            className: 'akd-modal--stepup',
            beforeClose: () => {
                if (busy) return false; // never close mid-request
                settle(null);
                return true;
            },
        }).then(() => {
            if (!modal.isOpen()) { settle(null); return; }
            load();
        });

        // ---------------- Start ----------------
        async function load() {
            try {
                const res = await api(`${ENDPOINT}?scope=${encodeURIComponent(scope)}`, { method: 'GET' });
                if (res.success === false) return showFatal(res.message || 'Unable to start verification.');

                const data = res.data;
                if (data.method === 'password') return showPassword();

                if (data.method === 'email_code') {
                    return data.challenge?.active ? showCode(data.masked_email, data.challenge) : showSend(data.masked_email);
                }

                return showFatal(UNAVAILABLE[data.reason] || 'Verification isn’t available for this account.');
            } catch (err) {
                return showFatal(err.data?.message || 'Unable to start verification. Please try again.');
            }
        }

        function showFatal(message) {
            setBody(make('p', 'akd-stepup__meta', message));
            setFooter(button('Close', 'akd-btn--secondary', () => modal.close()));
        }

        // ---------------- Password ----------------
        function showPassword() {
            const wrap = make('div', 'akd-delete-confirm');
            wrap.innerHTML = `
                <p class="akd-delete-confirm__text">Enter your account password to continue. You&rsquo;ll be asked again for each protected change.</p>
                <div class="akd-delete-confirm__field">
                    <label class="akd-2fa__label" for="stepUpPassword">Password</label>
                    <div class="akd-password-field">
                        <input type="password" id="stepUpPassword" class="akd-password-field__input"
                            autocomplete="current-password" aria-describedby="stepUpPasswordError">
                        <button type="button" class="akd-password-field__toggle" aria-label="Show password" aria-pressed="false">
                            <i class="fa-solid fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                    <p class="akd-delete-confirm__error" id="stepUpPasswordError" role="alert" hidden></p>
                </div>`;
            setBody(wrap);

            const input = wrap.querySelector('input');
            const toggle = wrap.querySelector('.akd-password-field__toggle');
            const error = wrap.querySelector('[role="alert"]');
            let blockedUntil = 0;

            const proceed = button('Continue', 'akd-btn--primary', submit);
            proceed.disabled = true;
            setFooter(cancelBtn(), proceed);
            input.focus();

            const syncProceed = () => { proceed.disabled = busy || !input.value || Date.now() < blockedUntil; };

            input.addEventListener('input', () => {
                input.setAttribute('aria-invalid', 'false');
                error.hidden = true;
                syncProceed();
            });

            input.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' && !proceed.disabled) { event.preventDefault(); submit(); }
            });

            toggle.addEventListener('click', () => {
                const showing = input.type === 'text';
                input.type = showing ? 'password' : 'text';
                toggle.setAttribute('aria-pressed', String(!showing));
                toggle.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
                toggle.firstElementChild.className = showing ? 'fa-solid fa-eye' : 'fa-solid fa-eye-slash';
            });

            tick = () => {
                if (blockedUntil && Date.now() >= blockedUntil) {
                    blockedUntil = 0;
                    error.hidden = true;
                    syncProceed();
                } else if (blockedUntil && !busy) {
                    error.textContent = `Too many attempts. Try again in ${clock((blockedUntil - Date.now()) / 1000)}.`;
                }
            };
            stopTicker();
            ticker = setInterval(tick, 1000);

            async function submit() {
                if (busy || !input.value) return;
                busy = true;
                error.hidden = true;
                setLoading(proceed, 'Verifying…');
                let token = null;
                let failure = null;

                try {
                    const res = await api(`${ENDPOINT}/verify`, { method: 'POST', body: { scope, password: input.value } });
                    if (res.success === false) failure = { message: res.errors?.password || res.errors?.general || 'Incorrect password.' };
                    else token = res.data.token;
                } catch (err) {
                    const info = fromError(err);
                    failure = info.rateLimited
                        ? { rateLimited: true, retryAfter: info.retryAfter, message: info.message }
                        : { message: info.message || 'Something went wrong. Please try again.' };
                }

                clearLoading(proceed);
                busy = false;

                if (token) {
                    settle(token);
                    modal.close();
                    return;
                }

                input.value = '';
                input.setAttribute('aria-invalid', 'true');

                if (failure.rateLimited) {
                    blockedUntil = Date.now() + Math.max(1, failure.retryAfter) * 1000;
                    error.textContent = `Too many attempts. Try again in ${clock(failure.retryAfter)}.`;
                } else {
                    error.textContent = failure.message;
                }

                error.hidden = false;
                syncProceed();
                input.focus();
            }
        }

        // ---------------- Email code: send ----------------
        function showSend(masked) {
            const wrap = make('div', 'akd-delete-confirm');
            wrap.append(
                make('p', 'akd-delete-confirm__text',
                    `We’ll email a 6-digit code to ${masked}. It expires in 5 minutes and works once.`),
                make('p', 'akd-delete-confirm__error'),
            );
            const error = wrap.lastElementChild;
            error.setAttribute('role', 'alert');
            error.hidden = true;
            setBody(wrap);

            const send = button('Send code', 'akd-btn--primary', async () => {
                if (busy) return;
                busy = true;
                error.hidden = true;
                setLoading(send, 'Sending…');
                const outcome = await requestCode();
                clearLoading(send);
                busy = false;

                if (outcome.state) { showCode(outcome.masked || masked, outcome.state, true); return; }
                error.textContent = outcome.message;
                error.hidden = false;
            });

            setFooter(cancelBtn(), send);
            send.focus();
        }

        // Returns { state, masked } on success or { message } on failure.
        async function requestCode() {
            try {
                const res = await api(`${ENDPOINT}/challenge`, { method: 'POST', body: { scope } });

                if (res.success === false) {
                    return { message: res.errors?.general || res.message || 'Unable to send the code.' };
                }

                const d = res.data;
                return { masked: d.masked_email, state: { active: true, expires_in: d.expires_in, resend_in: d.resend_in, attempts_left: d.attempts_left } };
            } catch (err) {
                const info = fromError(err);
                if (info.rateLimited) return { message: `Please wait ${clock(info.retryAfter)} before requesting another code.` };
                return { message: info.message || 'We couldn’t send the code. Please try again shortly.' };
            }
        }

        // ---------------- Email code: enter ----------------
        function showCode(masked, initial, justSent = false) {
            const state = {
                active: initial.active,
                expiresAt: Date.now() + initial.expires_in * 1000,
                resendAt: Date.now() + initial.resend_in * 1000,
                attemptsLeft: initial.attempts_left,
                blockedUntil: 0,
            };

            const wrap = make('div', 'akd-stepup');
            wrap.append(make('p', 'akd-delete-confirm__text',
                `Enter the 6-digit code we sent to ${masked}. Never share it with anyone.`));

            const meta = make('p', 'akd-stepup__meta');
            meta.id = 'stepUpMeta';
            const status = make('p', 'visually-hidden');
            status.setAttribute('role', 'status');
            status.setAttribute('aria-live', 'polite');
            const error = make('p', 'akd-delete-confirm__error');
            error.setAttribute('role', 'alert');
            error.hidden = true;

            const otp = createOtpInput({
                length: CODE_LENGTH,
                label: 'Six digit verification code',
                describedBy: 'stepUpMeta',
                onChange: () => sync(),
                onComplete: (value) => verify(value),
            });

            wrap.append(otp.element, meta, error, status);
            setBody(wrap);

            const verifyBtn = button('Verify', 'akd-btn--primary', () => verify(otp.getValue()));
            const resendBtn = button('Resend code', 'akd-btn--secondary', resend);
            setFooter(cancelBtn(), resendBtn, verifyBtn);

            const announce = (text) => { status.textContent = ''; requestAnimationFrame(() => { status.textContent = text; }); };
            const usable = () => state.active && Date.now() >= state.blockedUntil;

            function sync() {
                otp.setDisabled(busy || !usable());
                verifyBtn.disabled = busy || !usable() || otp.getValue().length !== CODE_LENGTH;
            }

            tick = () => {
                if (busy) return;
                const now = Date.now();
                const left = Math.max(0, Math.ceil((state.expiresAt - now) / 1000));

                if (state.active && left === 0) {
                    state.active = false;
                    error.textContent = 'This code has expired. Request a new one.';
                    error.hidden = false;
                    announce('This code has expired.');
                }

                if (state.blockedUntil && now >= state.blockedUntil) {
                    state.blockedUntil = 0;
                    error.hidden = true;
                }

                const wait = Math.ceil((state.resendAt - now) / 1000);
                resendBtn.textContent = wait > 0 ? `Resend in ${clock(wait)}` : 'Resend code';
                resendBtn.disabled = wait > 0;

                meta.textContent = state.active
                    ? `Expires in ${clock(left)} · ${state.attemptsLeft} attempt${state.attemptsLeft === 1 ? '' : 's'} left`
                    : 'Request a new code to continue.';
                sync();
            };

            stopTicker();
            ticker = setInterval(tick, 1000);
            tick();
            if (justSent) announce(`A code was sent to ${masked}.`);
            otp.focus();

            async function verify(value) {
                if (busy || !usable() || value.length !== CODE_LENGTH) return;
                busy = true;
                error.hidden = true;
                announce('Verifying code…');
                setLoading(verifyBtn, 'Verifying…');
                let token = null;
                let failure = null;

                try {
                    const res = await api(`${ENDPOINT}/verify`, { method: 'POST', body: { scope, code: value } });

                    if (res.success === false) {
                        failure = { challenge: res.challenge, message: res.errors?.code || res.errors?.general };
                    } else {
                        token = res.data.token;
                    }
                } catch (err) {
                    failure = fromError(err);
                }

                clearLoading(verifyBtn);
                busy = false;

                if (token) {
                    announce('Verification successful.');
                    settle(token);
                    modal.close();
                    return;
                }

                otp.clear();

                if (failure.rateLimited) {
                    state.blockedUntil = Date.now() + Math.max(1, failure.retryAfter) * 1000;
                    error.textContent = `Too many attempts. Try again in ${clock(failure.retryAfter)}.`;
                } else {
                    const challenge = failure.challenge;
                    state.active = challenge?.active ?? false;
                    state.attemptsLeft = challenge?.attempts_left ?? 0;
                    if (challenge?.active) state.expiresAt = Date.now() + challenge.expires_in * 1000;

                    // One generic message: wrong, expired and used-up codes look the same.
                    error.textContent = state.active
                        ? 'That code is incorrect or has expired. Check it and try again.'
                        : 'That code is incorrect or has expired. Request a new code.';
                }

                otp.setInvalid(true);
                error.hidden = false;
                announce(error.textContent);
                tick();
                if (usable()) otp.focus();
            }

            async function resend() {
                if (busy || resendBtn.disabled) return;
                busy = true;
                error.hidden = true;
                setLoading(resendBtn, 'Sending…');
                const outcome = await requestCode();
                clearLoading(resendBtn);
                busy = false;

                if (outcome.state) {
                    state.active = true;
                    state.expiresAt = Date.now() + outcome.state.expires_in * 1000;
                    state.resendAt = Date.now() + outcome.state.resend_in * 1000;
                    state.attemptsLeft = outcome.state.attempts_left;
                    state.blockedUntil = 0;
                    otp.clear();
                    otp.setInvalid(false);
                    announce('A new code was sent.');
                    tick();
                    otp.focus();
                    return;
                }

                error.textContent = outcome.message;
                error.hidden = false;
                tick();
            }
        }
    });
}