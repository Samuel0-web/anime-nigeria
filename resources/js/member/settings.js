import { useModal } from '../modules/modal.js';
import { useConfirmDialog } from '../modules/confirm-dialog.js';
import { api, handleApiError } from '../modules/api.js';
import { success as successToast, error as errorToast } from '../modules/toast.js';
import { formatDate, setUserTimezone } from '../modules/user-time.js';
import { optimistic, createSerialQueue } from '../modules/optimistic.js';
import { startCooldown } from '../modules/cooldown.js';
import { setLoading, clearLoading } from '../modules/loading-state.js';
import { initAccentPreference } from '../modules/accent-color.js';

let SETTINGS_ENDPOINT = '/member/api/settings';
let TWO_FACTOR_ENDPOINT = `${SETTINGS_ENDPOINT}/2fa`;
let TWO_FACTOR_SETUP_ENDPOINT = `${TWO_FACTOR_ENDPOINT}/setup`;
let SESSIONS_ENDPOINT = `${SETTINGS_ENDPOINT}/sessions`;
let PREFERENCES_ENDPOINT = `${SETTINGS_ENDPOINT}/preferences`;
let TIMEZONES_ENDPOINT = `${SETTINGS_ENDPOINT}/timezones`;

// The member and admin Settings pages share this module. Each page declares its own API.
function setEndpoints(base) {
    SETTINGS_ENDPOINT = base;
    TWO_FACTOR_ENDPOINT = `${base}/2fa`;
    TWO_FACTOR_SETUP_ENDPOINT = `${TWO_FACTOR_ENDPOINT}/setup`;
    SESSIONS_ENDPOINT = `${base}/sessions`;
    PREFERENCES_ENDPOINT = `${base}/preferences`;
    TIMEZONES_ENDPOINT = `${base}/timezones`;
}

export function initSettingsPage() {
    const root = document.querySelector('.akd-settings, [data-settings-root]');
    if (!root) return;
    setEndpoints(root.dataset.settingsEndpoint || '/member/api/settings');
    const modal = useModal();
    const confirmDialog = useConfirmDialog();
    initAccentPreference(root, modal);
    initToggleSwitches(root);
    init2fa(root, modal, confirmDialog);
    initSessions(root, modal, confirmDialog);
    initPreferenceSwitches(root);
    initTimezone(root, modal);
    initDownloadData(root);
    initDeleteAccount(root, modal, confirmDialog);
}

// ------------------------------------------------------------
// Standalone preference switches (achievement motif, quiz reminders)
// ------------------------------------------------------------
function initToggleSwitches(root) {
    root.querySelectorAll('[data-switch]').forEach(bindSwitch);
}

function bindSwitch(el) {
    el.addEventListener('click', () => {
        const checked = el.getAttribute('aria-checked') === 'true';
        el.setAttribute('aria-checked', String(!checked));
    });
}

function focusFirst(container) {
    const target = container.querySelector('input, button, [tabindex]');
    if (target) target.focus();
}

function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, (ch) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[ch]));
}

// ------------------------------------------------------------
// Shared: password confirmation modal.
// Used by both "delete account" and "disable 2FA": both are
// security-sensitive actions that require re-entering the password,
// so they share one implementation inside the existing modal singleton.
// ------------------------------------------------------------
function openPasswordConfirmModal(modal, {
    className = 'akd-modal--delete',
    modalTitle = 'Confirm your password',
    modalSubtitle = 'For your security, re-enter your password to continue.',
    description,
    confirmLabel = 'Confirm',
    successTitle = 'Done',
    successText,
    onConfirmed,
}) {
    modal.open({
        title: modalTitle,
        subtitle: modalSubtitle,
        content: buildPasswordView(),
        footer: buildPasswordFooter(),
        className,
    }).then(wirePasswordView);

    function buildPasswordView() {
        const wrap = document.createElement('div');
        wrap.className = 'akd-delete-confirm';

        wrap.innerHTML = `
            <p class="akd-delete-confirm__text">${description}</p>

            <div class="akd-delete-confirm__field">
                <label class="akd-2fa__label" for="akdPasswordConfirmInput">
                    Current password
                </label>

                <div class="akd-password-field">
                    <input type="password" id="akdPasswordConfirmInput"
                        class="akd-password-field__input" autocomplete="current-password"
                        data-password-input
                    >

                    <button type="button" class="akd-password-field__toggle" data-password-toggle
                        aria-label="Show password" aria-pressed="false"
                    >
                        <i class="fa-solid fa-eye" aria-hidden="true"></i>
                    </button>
                </div>

                <p class="akd-delete-confirm__error" role="alert" data-password-error hidden>
                    Enter your password to continue.
                </p>

                <div class="akd-delete-confirm__cooldown" data-password-cooldown role="status"
                    aria-live="polite" hidden
                >
                    <i class="fa-solid fa-clock" aria-hidden="true"></i>

                    <span>
                        Too many attempts. Try again in
                        <strong data-password-cooldown-time>00:00</strong>
                    </span>
                </div>
            </div>
        `;

        return wrap;
    }

    function buildPasswordFooter() {
        const fragment = document.createDocumentFragment();
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'akd-btn akd-btn--secondary';
        cancel.textContent = 'Cancel';
        cancel.addEventListener('click', () => modal.close());
        const confirmBtn = document.createElement('button');
        confirmBtn.type = 'button';
        confirmBtn.className = 'akd-btn akd-btn--danger';
        confirmBtn.textContent = confirmLabel;
        confirmBtn.disabled = true; // stays disabled until the field has a value
        confirmBtn.addEventListener('click', handleConfirm);
        fragment.append(cancel, confirmBtn);
        return fragment;
    }

    function wirePasswordView() {
        const body = modal.getBody();
        const toggle = body.querySelector('[data-password-toggle]');
        const input = body.querySelector('[data-password-input]');
        const confirmBtn = modal.getFooter().querySelector('.akd-btn--danger');

        toggle.addEventListener('click', () => {
            const shown = input.type === 'text';
            input.type = shown ? 'password' : 'text';
            toggle.setAttribute('aria-pressed', String(!shown));
            toggle.setAttribute('aria-label', shown ? 'Show password' : 'Hide password');
            toggle.innerHTML = shown
                ? '<i class="fa-solid fa-eye" aria-hidden="true"></i>'
                : '<i class="fa-solid fa-eye-slash" aria-hidden="true"></i>';
        });

        input.addEventListener('input', () => {
            input.setAttribute('aria-invalid', 'false');
            body.querySelector('[data-password-error]').hidden = true;

            if (input.dataset.cooldown === 'true') {
                return;
            }

            confirmBtn.disabled = !input.value.trim();
        });
    }

    async function handleConfirm() {
        const body = modal.getBody();
        const input = body.querySelector('[data-password-input]');
        const error = body.querySelector('[data-password-error]');
        const cooldown = body.querySelector('[data-password-cooldown]');
        const cooldownTime = body.querySelector('[data-password-cooldown-time]');
        const confirmBtn = modal.getFooter().querySelector('.akd-btn--danger');

        if (!input.value.trim()) {
            input.setAttribute('aria-invalid', 'true');
            error.textContent = 'Enter your password to continue.';
            error.hidden = false;
            input.focus();
            return;
        }

        // Delete-account doesn't pass onConfirmed.
        if (!onConfirmed) {
            showSuccessView();
            return;
        }

        setLoading(confirmBtn, 'Verifying…');

        try {
            await onConfirmed(input.value);
            showSuccessView();
        } catch (err) {

            // --------------------------------------------------------
            // Rate limited
            // --------------------------------------------------------
            if (err.rateLimited && err.retryAfter > 0) {
                error.hidden = true;
                input.setAttribute('aria-invalid', 'false');

                startCooldown(body, err.retryAfter,
                    (time) => {
                        cooldown.hidden = false;
                        cooldownTime.textContent = time;
                    },
                    () => {
                        cooldown.hidden = true;
                        cooldownTime.textContent = '00:00';
                        input.value = '';
                        input.setAttribute('aria-invalid', 'false');
                        error.hidden = true;

                        // Input is enabled again by startCooldown().
                        // Confirm must remain disabled because the input is empty.
                        confirmBtn.disabled = true;
                        input.focus();
                    },
                    [confirmBtn]
                );

                return;
            }

            error.textContent = err.message || 'Something went wrong. Please try again.';
            error.hidden = false;
            input.setAttribute('aria-invalid', 'true');
            input.focus();
        } finally {
            clearLoading(confirmBtn);
        }
    }

    function showSuccessView() {
        const body = modal.getBody();
        const footer = modal.getFooter();
        const modalEl = modal.getModal();
        const titleEl = modalEl.querySelector('.akd-modal__title');
        const subtitleEl = modalEl.querySelector('.akd-modal__subtitle');

        body.classList.add('is-leaving');

        window.setTimeout(() => {
            if (titleEl) titleEl.textContent = successTitle;

            if (subtitleEl) {
                subtitleEl.hidden = true;
                subtitleEl.textContent = '';
                modalEl.removeAttribute('aria-describedby');
            }

            body.replaceChildren(buildSuccessView());
            footer.replaceChildren(buildSuccessFooter());
            body.classList.remove('is-leaving');
            body.classList.add('is-entering');
            requestAnimationFrame(() => body.classList.remove('is-entering'));
            focusFirst(footer);
        }, 160);
    }

    function buildSuccessView() {
        const wrap = document.createElement('div');
        wrap.className = 'akd-delete-confirm akd-delete-confirm--success';

        wrap.innerHTML = `
            <div class="akd-delete-confirm__icon" aria-hidden="true"><i class="fa-solid fa-circle-check"></i></div>
            <p class="akd-delete-confirm__text">${successText}</p>
        `;

        return wrap;
    }

    function buildSuccessFooter() {
        const done = document.createElement('button');
        done.type = 'button';
        done.className = 'akd-btn akd-btn--primary';
        done.textContent = 'Done';
        done.addEventListener('click', () => modal.close());
        return done;
    }
}

// ------------------------------------------------------------
// 6-digit OTP boxes (2FA verification step)
// ------------------------------------------------------------
function wireOtpBoxes(boxList) {
    const boxes = Array.from(boxList);

    boxes.forEach((box, i) => {
        box.addEventListener('input', () => {
            box.value = box.value.replace(/[^0-9]/g, '').slice(-1);
            box.setAttribute('aria-invalid', 'false');

            if (box.value && boxes[i + 1]) {
                boxes[i + 1].focus();
            }
        });

        box.addEventListener('keydown', (e) => {
            if (e.key === 'Backspace' && !box.value && boxes[i - 1]) {
                boxes[i - 1].focus();
            }
        });

        box.addEventListener('paste', (e) => {
            const text = (e.clipboardData || window.clipboardData).getData('text').replace(/[^0-9]/g, '');
            if (!text) return;
            e.preventDefault();

            text.slice(0, boxes.length).split('').forEach((digit, idx) => {
                if (boxes[idx]) boxes[idx].value = digit;
            });

            const next = boxes[Math.min(text.length, boxes.length - 1)];
            next?.focus();
        });
    });
}

function getOtpValue(boxList) {
    return Array.from(boxList).map((box) => box.value).join('');
}

function downloadBackupCodesFile(codes) {
    const content = [
        'Anime Nigeria — two-factor authentication recovery codes',
        'Generated ' + new Date().toLocaleString(), '',
        ...codes,
    ].join('\n');

    const blob = new Blob([content], { type: 'text/plain' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = 'anime-nigeria-backup-codes.txt';
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
}

async function copyToClipboard(text) {
    if (navigator.clipboard?.writeText) {
        await navigator.clipboard.writeText(text);
        return;
    }

    // Fallback for insecure contexts (e.g. plain http, not localhost) or
    // browsers without the Clipboard API.
    const helper = document.createElement('textarea');
    helper.value = text;
    helper.setAttribute('readonly', '');
    helper.style.position = 'fixed';
    helper.style.opacity = '0';
    document.body.appendChild(helper);
    helper.select();
    const ok = document.execCommand('copy');
    helper.remove();

    if (!ok) {
        throw new Error('Copy command was unsuccessful.');
    }
}

// ------------------------------------------------------------
// Two-factor authentication
// ------------------------------------------------------------
function init2fa(root, modal, confirmDialog) {
    const row = root.querySelector('[data-settings-row="2fa"]');
    if (!row) return;
    const trigger = row.querySelector('[data-2fa-trigger]');
    const statusEl = row.querySelector('[data-2fa-status]');
    const statusText = row.querySelector('[data-2fa-status-text]');
    const actionLabel = row.querySelector('[data-2fa-action-label]');
    const descEl = row.querySelector('[data-2fa-desc]');

    // Server-authoritative state. Never set independently of a response.
    let twoFactorState = { enabled: false, managed_externally: false };

    // Purely transient, current-interaction-only state:
    let setupData = null;     // { secret, provisioning_uri, qr_code, expires_at }
    let recoveryCodes = null; // plaintext codes — only ever held during the active setup modal
    trigger.disabled = true;
    statusText.textContent = 'Loading…';
    loadSettings();

    trigger.addEventListener('click', () => {
        if (twoFactorState.managed_externally) return;
        twoFactorState.enabled ? openManageView() : openSetupFlow();
    });

    // ---------------- Server sync ----------------
    async function loadSettings() {
        try {
            const response = await api(SETTINGS_ENDPOINT, {
                method: 'GET',
            });

            if (!response.success) {
                statusText.textContent = 'Unable to load';
                errorToast(response.message || 'Unable to load your security settings.');
                return;
            }

            applyTwoFactorState(response.data['2fa']);
        } catch (err) {
            statusText.textContent = 'Unable to load';
            handleApiError(err, 'Unable to load your security settings.');
        }
    }

    // Renders whatever PHP says. Makes no security decisions of its own.
    function applyTwoFactorState(state) {
        twoFactorState = state;

        if (state.managed_externally) {
            statusEl.dataset.state = 'managed';
            statusEl.innerHTML = '<i class="fa-brands fa-google" aria-hidden="true"></i> <span>Managed by Google</span>';
            descEl.textContent = 'Two-factor authentication for Google-linked accounts is managed in your Google Account settings.';
            trigger.textContent = 'Managed by Google';
            trigger.disabled = true;
            trigger.setAttribute('aria-disabled', 'true');
            return;
        }

        statusEl.dataset.state = state.enabled ? 'on' : 'off';
        statusText.textContent = state.enabled ? 'Enabled' : 'Not enabled';
        actionLabel.textContent = state.enabled ? 'Manage' : 'Set up';

        descEl.textContent = state.enabled
            ? 'Two-factor authentication is enabled for your account.'
            : 'Add an extra layer of security when signing in.';

        trigger.disabled = false;
        trigger.removeAttribute('aria-disabled');
    }

    function formatSecret(secret) {
        return secret.replace(/(.{4})/g, '$1 ').trim().toUpperCase();
    }

    // ---------------- Setup flow (3 steps, unchanged shape) ----------------
    function openSetupFlow() {
        const totalSteps = 3;
        setupData = null;
        recoveryCodes = null;

        // Tracks which security state we're in — this is what beforeClose
        // branches on. Step 2 = unfinished, cancellable setup. Step 3 =
        // already-enabled 2FA; only the one-time code display is at stake.
        let currentStep = 1;

        // Blocks every close path while a request that changes step or
        // server state is in flight (prevents the "Escape mid-request"
        // race, and duplicate cancel-setup submissions).
        let isBusy = false;

        // Lets the deliberate "Finish setup" action skip the Step 3
        // leave-warning — it's not an abandonment, it's completion.
        let isFinishing = false;

        modal.open({
            title: 'Two-factor authentication',
            subtitle: 'Step 1 of 3',
            content: renderPanel(1),
            footer: renderFooter(1),
            className: 'akd-modal--2fa',
            beforeClose: handleBeforeClose,
        }).then(() => wireStepEvents(1));

        // ---------------- Close interception (single choke point) ----------------
        async function handleBeforeClose() {
            if (isBusy) return false;
            if (isFinishing) return true;
            if (currentStep === 2) return requestCancelPendingSetup();
            if (currentStep === 3) return requestLeaveWithoutSavingCodes();
            return true; // Step 1: nothing exists server-side yet.
        }

        async function requestCancelPendingSetup() {
            const confirmed = await confirmDialog.ask({
                title: 'Cancel 2FA setup?',
                message: "Your current 2FA setup hasn't been completed. If you leave now, this setup will be discarded and you'll need to start again.",
                confirmLabel: 'Cancel setup',
                cancelLabel: 'Keep setting up',
                destructive: true,
            });

            if (!confirmed) return false; // stay on Step 2, do nothing
            isBusy = true;
            setStepInteractive(false);

            try {
                const response = await api(TWO_FACTOR_SETUP_ENDPOINT, {
                    method: 'DELETE',
                });

                if (!response.success) {
                    errorToast(response.message || 'Unable to cancel setup. Please try again.');
                    return false; // keep the modal open so they can retry
                }

                setupData = null;
                recoveryCodes = null;
                applyTwoFactorState(response.data);
                return true;
            } catch (err) {
                handleApiError(err, 'Unable to cancel setup. Please try again.');
                return false;
            } finally {
                isBusy = false;
                setStepInteractive(true);
            }
        }

        async function requestLeaveWithoutSavingCodes() {
            const confirmed = await confirmDialog.ask({
                title: 'Leave without saving your recovery codes?',
                message: 'These recovery codes are shown only once. If you leave now, you may not be able to access these codes again.',
                confirmLabel: 'Leave',
                cancelLabel: 'Stay',
                destructive: true,
            });

            if (!confirmed) return false; // stay on Step 3

            // Nothing to send to the server — 2FA is already enabled and
            // stays that way. Only the plaintext codes are discarded.
            recoveryCodes = null;
            setupData = null;
            return true;
        }

        function setStepInteractive(enabled) {
            const body = modal.getBody();
            const footer = modal.getFooter();
            const closeBtn = modal.getModal().querySelector('.akd-modal__close');
            body.querySelectorAll('input, button').forEach((el) => { el.disabled = !enabled; });
            footer.querySelectorAll('button').forEach((el) => { el.disabled = !enabled; });
            if (closeBtn) closeBtn.disabled = !enabled;
        }

        function renderPanel(n) {
            const wrap = document.createElement('div');
            wrap.className = 'akd-2fa';
            const meta = document.createElement('div');
            meta.className = 'akd-2fa__meta';

            meta.innerHTML = `
                <div class="akd-2fa__progress" aria-hidden="true">
                    <span class="akd-2fa__progress-bar" data-style="width:${(n / totalSteps) * 100}%"></span>
                </div>
            `;

            wrap.appendChild(meta);
            const panel = document.createElement('div');

            if (n === 1) {
                panel.innerHTML = `
                    <div class="akd-2fa__intro-icon" aria-hidden="true"><i class="fa-solid fa-shield-halved"></i></div>
                    <h3 class="akd-2fa__heading">Protect your account</h3>
                    <p class="akd-2fa__text">Two-factor authentication adds a second step at sign-in, so your account stays protected even if your password is ever compromised.</p>
                    <ul class="akd-2fa__checklist">
                        <li><i class="fa-solid fa-check" aria-hidden="true"></i> An authenticator app on your phone (Google Authenticator, Authy, etc.)</li>
                        <li><i class="fa-solid fa-check" aria-hidden="true"></i> About two minutes to finish setup</li>
                    </ul>
                `;
            }

            if (n === 2) {
                panel.innerHTML = `
                    <h3 class="akd-2fa__heading">Link your authenticator</h3>

                    <p class="akd-2fa__text" data-2fa-qr-instruction>Scan the QR code with your authenticator app.</p>
                    <div class="akd-2fa__qr" aria-hidden="true" data-2fa-qr>${setupData?.qr_code ?? ''}</div>

                    <p class="akd-2fa__text" data-2fa-key-instruction hidden>Enter this setup key manually in your authenticator app.</p>
                    <div class="akd-2fa__key" data-2fa-key hidden>
                        <code class="akd-2fa__key-value">${formatSecret(setupData?.secret ?? '')}</code>
                        <button type="button" class="akd-2fa__key-copy" data-2fa-copy-key aria-label="Copy setup key">
                            <i class="fa-solid fa-copy" aria-hidden="true"></i>
                        </button>
                    </div>

                    <button type="button" class="akd-2fa__link-toggle" data-2fa-key-toggle>Trouble scanning?</button>

                    <h3 class="akd-2fa__heading akd-2fa__heading--verify" id="akd2faVerifyHeading">Verify your authenticator</h3>
                    <p class="akd-2fa__text">Enter the 6-digit verification code generated by your authenticator app.</p>

                    <div class="akd-2fa__field">
                        <div class="akd-otp" role="group" aria-labelledby="akd2faVerifyHeading" data-otp>
                            ${Array.from({ length: 6 }, (_, i) => `
                                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1"
                                    class="akd-otp__box" data-otp-box aria-label="Digit ${i + 1} of 6">
                            `).join('')}
                        </div>
                        <p class="akd-2fa__error" role="alert" data-2fa-code-error hidden></p>
                    </div>
                `;
            }

            if (n === 3) {
                panel.innerHTML = `
                    <h3 class="akd-2fa__heading">Save your backup codes</h3>
                    <p class="akd-2fa__text">Keep these somewhere safe. Each code can be used once if you ever lose access to your authenticator app.</p>
                    <div class="akd-2fa__codes">
                        ${(recoveryCodes ?? []).map((c) => `<code class="akd-2fa__code">${c}</code>`).join('')}
                    </div>
                    <div class="akd-2fa__download">
                        <button type="button" class="akd-btn akd-btn--secondary" data-2fa-download-codes>
                            <i class="fa-solid fa-download" aria-hidden="true"></i> Download backup codes
                        </button>
                    </div>
                    <label class="akd-2fa__ack">
                        <input type="checkbox" data-2fa-ack>
                        <span>I've saved my backup codes in a safe place</span>
                    </label>
                `;
            }

            wrap.appendChild(panel);
            return wrap;
        }

        // Secondary button no longer navigates backward at any step —
        // per the lifecycle rules, there's no path back to a prior step,
        // only "cancel the whole thing" (Step 2) or "leave" (Step 3).
        // Both route through modal.close() so beforeClose is the one
        // and only place that logic lives.
        function renderFooter(n) {
            const fragment = document.createDocumentFragment();
            const secondary = document.createElement('button');
            secondary.type = 'button';
            secondary.className = 'akd-btn akd-btn--secondary';
            secondary.textContent = n === 3 ? 'Leave' : 'Cancel';
            secondary.addEventListener('click', () => modal.close());
            const primary = document.createElement('button');
            primary.type = 'button';
            primary.className = 'akd-btn akd-btn--primary';
            primary.textContent = n === 3 ? 'Finish setup' : n === 2 ? 'Verify and continue' : 'Continue';
            if (n === 3) primary.disabled = true;
            primary.addEventListener('click', () => handleNext(n));
            fragment.append(secondary, primary);
            return fragment;
        }

        function goToStep(n) {
            currentStep = n;
            const body = modal.getBody();
            const footer = modal.getFooter();
            const subtitleEl = modal.getModal().querySelector('.akd-modal__subtitle');
            body.classList.add('is-leaving');

            window.setTimeout(() => {
                body.replaceChildren(renderPanel(n));
                footer.replaceChildren(renderFooter(n));
                if (subtitleEl) subtitleEl.textContent = `Step ${n} of ${totalSteps}`;
                body.classList.remove('is-leaving');
                body.classList.add('is-entering');
                requestAnimationFrame(() => body.classList.remove('is-entering'));
                wireStepEvents(n);
                focusFirst(body);
            }, 160);
        }

        function wireStepEvents(n) {
            const body = modal.getBody();

            if (n === 2) {
                wireOtpBoxes(body.querySelectorAll('[data-otp-box]'));

                // ---- QR ↔ setup-key toggle: pure visibility swap, no re-render ----
                const qrToggle = body.querySelector('[data-2fa-key-toggle]');
                const qrBlock = body.querySelector('[data-2fa-qr]');
                const qrInstruction = body.querySelector('[data-2fa-qr-instruction]');
                const keyBlock = body.querySelector('[data-2fa-key]');
                const keyInstruction = body.querySelector('[data-2fa-key-instruction]');

                qrToggle?.addEventListener('click', () => {
                    const showingKey = !keyBlock.hidden;

                    qrBlock.hidden = !showingKey;
                    qrInstruction.hidden = !showingKey;
                    keyBlock.hidden = showingKey;
                    keyInstruction.hidden = showingKey;

                    qrToggle.textContent = showingKey ? 'Trouble scanning?' : 'Use QR code instead';
                });

                // ---- Copy button: always copies the raw, unformatted secret ----
                const copyBtn = body.querySelector('[data-2fa-copy-key]');
                const keyValueEl = body.querySelector('.akd-2fa__key-value');
                let copyResetTimer = null;

                copyBtn?.addEventListener('click', async () => {
                    try {
                        await copyToClipboard(setupData?.secret ?? '');
                        copyBtn.classList.add('is-copied');
                        copyBtn.setAttribute('aria-label', 'Copied');
                        copyBtn.innerHTML = '<i class="fa-solid fa-check" aria-hidden="true"></i>';

                        clearTimeout(copyResetTimer);
                        copyResetTimer = window.setTimeout(() => {
                            copyBtn.classList.remove('is-copied');
                            copyBtn.setAttribute('aria-label', 'Copy setup key');
                            copyBtn.innerHTML = '<i class="fa-solid fa-copy" aria-hidden="true"></i>';
                        }, 1500);
                    } catch {
                        errorToast('Unable to copy the setup key. Please select and copy it manually.');
                    }
                });

                // ---- Manual select + native Copy on the key element also grabs the raw secret ----
                keyValueEl?.addEventListener('copy', (e) => {
                    e.preventDefault();
                    e.clipboardData.setData('text/plain', setupData?.secret ?? '');
                });
            }

            if (n === 3) {
                const ack = body.querySelector('[data-2fa-ack]');
                const finishBtn = modal.getFooter().querySelector('.akd-btn--primary');
                if (finishBtn) finishBtn.disabled = true;

                ack?.addEventListener('change', () => {
                    if (finishBtn) finishBtn.disabled = !ack.checked;
                });

                body.querySelector('[data-2fa-download-codes]')?.addEventListener('click', () => {
                    downloadBackupCodesFile(recoveryCodes ?? []);
                });
            }
        }

        async function handleNext(n) {
            const footer = modal.getFooter();
            const primary = footer.querySelector('.akd-btn--primary');

            // Step 1 -> 2: actually start the server-side setup.
            if (n === 1) {
                isBusy = true;
                setLoading(primary, 'Preparing…');

                try {
                    const response = await api(TWO_FACTOR_SETUP_ENDPOINT, {
                        method: 'POST',
                    });

                    if (!response.success) {
                        isBusy = false;
                        clearLoading(primary);
                        modal.close();
                        errorToast(response.message || 'Unable to start setup.');
                        return;
                    }

                    setupData = response.data;
                    isBusy = false;
                    clearLoading(primary);
                    goToStep(2);
                } catch (err) {
                    isBusy = false;
                    clearLoading(primary);
                    modal.close();
                    handleApiError(err, 'Unable to start two-factor authentication setup.');
                }

                return;
            }

            // Step 2 -> 3: verify the OTP through PHP. Client only checks format.
            if (n === 2) {
                const body = modal.getBody();
                const boxes = body.querySelectorAll('[data-otp-box]');
                const errorEl = body.querySelector('[data-2fa-code-error]');
                const code = getOtpValue(boxes);
                const validFormat = /^\d{6}$/.test(code);
                boxes.forEach((box) => box.setAttribute('aria-invalid', String(!validFormat)));

                if (!validFormat) {
                    errorEl.textContent = 'Enter the 6-digit code from your app.';
                    errorEl.hidden = false;
                    boxes[0]?.focus();
                    return;
                }

                errorEl.hidden = true;
                isBusy = true;
                setLoading(primary, 'Verifying…');

                try {
                    const response = await api(TWO_FACTOR_SETUP_ENDPOINT, {
                        method: 'PUT',
                        body: { code },
                    });

                    if (!response.success) {
                        boxes.forEach((box) => box.setAttribute('aria-invalid', 'true'));
                        errorEl.textContent = response.errors?.code || response.message || 'Invalid code. Please try again.';
                        errorEl.hidden = false;
                        boxes[0]?.focus();
                        return;
                    }

                    // The server already enabled 2FA inside completeSetup() —
                    // reflect that now, not only if the user clicks Finish.
                    // If they Leave from here instead, the badge must still
                    // be correct behind the modal.
                    recoveryCodes = response.data.recovery_codes;
                    applyTwoFactorState(response.data['2fa']);
                    goToStep(3);
                } catch (err) {
                    handleApiError(err, 'Unable to verify your code.');
                } finally {
                    isBusy = false;
                    clearLoading(primary);
                }

                return;
            }

            // Step 3: deliberate completion. State is already applied (see
            // above) — this just clears the plaintext codes and closes,
            // bypassing the "leave without saving" warning since the user
            // explicitly confirmed they saved them (ack checkbox).
            if (n === 3) {
                isFinishing = true;
                recoveryCodes = null;
                setupData = null;
                modal.close();
            }
        }
    }

    function openDisable2faPasswordStep() {
        openPasswordConfirmModal(modal, {
            className: 'akd-modal--2fa',
            modalTitle: 'Confirm your password',
            modalSubtitle: 'For your security, re-enter your password to continue.',
            description: 'Enter your current password to confirm you want to disable two-factor authentication.',
            confirmLabel: 'Disable 2FA',
            successTitle: 'Two-factor authentication disabled',
            successText: 'Two-factor authentication has been turned off for your account.',

            onConfirmed: async (password) => {
                let response;

                try {
                    response = await api(TWO_FACTOR_ENDPOINT, {
                    method: 'DELETE',
                    body: { password },
                });
                } catch (err) {
                    if (err.data?.retry_after > 0) {
                        const rateLimitError = new Error(err.data.message ||
                            'Too many incorrect attempts.'
                        );

                        rateLimitError.rateLimited = true;
                        rateLimitError.retryAfter = Number(err.data.retry_after);
                        throw rateLimitError;
                    }

                    throw new Error(err.data?.message || 
                        'Something went wrong. Please try again.'
                    );
                }

                if (!response.success) {
                    throw new Error(response.errors?.password || response.message ||
                        'Incorrect password.'
                    );
                }

                applyTwoFactorState(response.data);
            },
        });
    }

    // ---------------- Manage view (shown once enabled) ----------------
    function openManageView() {
        modal.open({
            title: 'Two-factor authentication',
            subtitle: 'Manage your two-factor authentication settings.',
            content: buildManageContent(),
            footer: buildManageFooter(),
            className: 'akd-modal--2fa',
        });
    }

    function buildManageContent() {
        const wrap = document.createElement('div');
        wrap.className = 'akd-2fa-manage';

        wrap.innerHTML = `
            <div class="akd-2fa-manage__row">
                <div class="akd-2fa-manage__icon" aria-hidden="true"><i class="fa-solid fa-circle-check"></i></div>
                <div class="akd-2fa-manage__content">
                    <span class="akd-2fa-manage__label">Security status</span>
                    <p class="akd-2fa-manage__desc">Two-factor authentication is protecting your account.</p>
                </div>
            </div>

            <div class="akd-2fa-manage__row">
                <div class="akd-2fa-manage__icon" aria-hidden="true"><i class="fa-solid fa-key"></i></div>
                <div class="akd-2fa-manage__content">
                    <span class="akd-2fa-manage__label">Backup codes</span>
                    <p class="akd-2fa-manage__desc">Your backup codes were shown once, right after setup.</p>
                </div>
                <button type="button" class="akd-btn akd-btn--secondary akd-2fa-manage__action" data-manage-view-codes>About</button>
            </div>

            <div class="akd-2fa-manage__row akd-2fa-manage__row--danger">
                <div class="akd-2fa-manage__icon akd-2fa-manage__icon--danger" aria-hidden="true"><i class="fa-solid fa-shield-halved"></i></div>
                <div class="akd-2fa-manage__content">
                    <span class="akd-2fa-manage__label">Disable two-factor authentication</span>
                    <p class="akd-2fa-manage__desc">Turn off the extra verification step at sign-in.</p>
                </div>
                <button type="button" class="akd-btn akd-btn--danger akd-2fa-manage__action" data-manage-disable>Disable</button>
            </div>
        `;

        wrap.querySelector('[data-manage-view-codes]')?.addEventListener('click', () => {
            openBackupCodesInfo();
        });

        wrap.querySelector('[data-manage-disable]')?.addEventListener('click', () => {
            confirmDialog.ask({
                title: 'Disable two-factor authentication?',
                message: 'This will remove the extra verification step from your sign-ins. You can set up two-factor authentication again later.',
                confirmLabel: 'Continue',
                cancelLabel: 'Cancel',
                destructive: true,
            }).then((confirmed) => {
                if (confirmed) {
                    openDisable2faPasswordStep();
                }
            });
        });

        return wrap;
    }

    function buildManageFooter() {
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'akd-btn akd-btn--secondary';
        close.textContent = 'Close';
        close.addEventListener('click', () => modal.close());
        return close;
    }

    // Informational only — the server cannot retrieve hashed codes,
    // so this must never imply the original codes can be shown again.
    function openBackupCodesInfo() {
        const body = modal.getBody();
        const footer = modal.getFooter();
        const modalEl = modal.getModal();
        const subtitleEl = modalEl.querySelector('.akd-modal__subtitle');
        body.classList.add('is-leaving');

        window.setTimeout(() => {
            if (subtitleEl) subtitleEl.textContent = 'About your backup codes.';
            const wrap = document.createElement('div');
            wrap.className = 'akd-2fa';

            wrap.innerHTML = `
                <h3 class="akd-2fa__heading">Backup codes</h3>

                <p class="akd-2fa__text">
                    Your backup codes were generated and shown once, right after you
                    finished setting up two-factor authentication. For your security,
                    we don't store the codes themselves, so they can't be displayed again.
                </p>

                <p class="akd-2fa__text">
                    If you've lost your backup codes and no longer have access to your
                    authenticator app, disable two-factor authentication and set it up
                    again to generate a new set of backup codes.
                </p>
            `;

            body.replaceChildren(wrap);
            const back = document.createElement('button');
            back.type = 'button';
            back.className = 'akd-btn akd-btn--secondary';
            back.textContent = 'Back';
            back.addEventListener('click', () => openManageView());
            footer.replaceChildren(back);
            body.classList.remove('is-leaving');
            body.classList.add('is-entering');
            requestAnimationFrame(() => body.classList.remove('is-entering'));
            focusFirst(footer);
        }, 160);
    }
}

// ------------------------------------------------------------
// Active sessions
// ------------------------------------------------------------
const SESSION_BROWSER_ICONS = {
    chrome: 'fa-brands fa-chrome',
    firefox: 'fa-brands fa-firefox-browser',
    safari: 'fa-brands fa-safari',
    edge: 'fa-brands fa-edge',
    opera: 'fa-brands fa-opera',
};

const SESSION_DEVICE_ICONS = {
    desktop: 'fa-solid fa-desktop',
    laptop: 'fa-solid fa-laptop',
    tablet: 'fa-solid fa-tablet-screen-button',
    smartphone: 'fa-solid fa-mobile-screen',
    mobile: 'fa-solid fa-mobile-screen',
    tv: 'fa-solid fa-tv',
    wearable: 'fa-solid fa-clock',
    console: 'fa-solid fa-gamepad',
};

function getSessionIcon(session) {
    const browserKey = (session.browser?.name || '').toLowerCase();
    if (SESSION_BROWSER_ICONS[browserKey]) return SESSION_BROWSER_ICONS[browserKey];
    const deviceKey = (session.device?.type || '').toLowerCase();
    if (SESSION_DEVICE_ICONS[deviceKey]) return SESSION_DEVICE_ICONS[deviceKey];
    return 'fa-solid fa-globe';
}

// Assumes stored timestamps are UTC (matches CURRENT_TIMESTAMP in the
// migrations). Adjust here if your DB session timezone differs.
function formatRelativeTime(isoString) {
    if (!isoString) return 'Unknown';
    const iso = isoString.includes('T') ? isoString : isoString.replace(' ', 'T');
    const then = new Date(iso.endsWith('Z') ? iso : `${iso}Z`);
    if (Number.isNaN(then.getTime())) return 'Unknown';
    const diffSeconds = Math.round((Date.now() - then.getTime()) / 1000);

    if (diffSeconds < 30) return 'Just now';
    if (diffSeconds < 60) return `${diffSeconds} seconds ago`;
    const diffMinutes = Math.round(diffSeconds / 60);
    if (diffMinutes < 60) return `${diffMinutes} minute${diffMinutes === 1 ? '' : 's'} ago`;
    const diffHours = Math.round(diffMinutes / 60);
    if (diffHours < 24) return `${diffHours} hour${diffHours === 1 ? '' : 's'} ago`;
    const diffDays = Math.round(diffHours / 24);
    if (diffDays === 1) return 'Yesterday';
    if (diffDays < 7) return `${diffDays} days ago`;
    return formatDate(then);
}

// ------------------------------------------------------------
// Human-friendly device labels.
//
// The server keeps detailed detection data (exact browser_version,
// os_version, brand, model) for diagnostics/security. This layer is
// purely presentational: it turns that data into a compact
// "Browser · Platform" label instead of exposing raw version numbers
// as the primary label on a session card.
// ------------------------------------------------------------
function getPlatformLabel(session) {
    const deviceType = (session.device?.type || '').toLowerCase();
    const osName = session.os?.name || '';
    const osLower = osName.toLowerCase();

    // iOS/iPadOS read far better as the device name than as the OS name.
    if (osLower === 'ios' || osLower === 'ipados') {
        return deviceType === 'tablet' ? 'iPad' : 'iPhone';
    }

    if (osName) return osName;

    // No OS detected at all — fall back to whatever device type is known.
    if (deviceType === 'smartphone' || deviceType === 'mobile') return 'Mobile';
    if (deviceType === 'tablet') return 'Tablet';
    return null;
}

function getCompactDeviceLabel(session) {
    const browserName = session.browser?.name;
    const platformLabel = getPlatformLabel(session);

    if (browserName && platformLabel) return `${browserName} · ${platformLabel}`;
    if (browserName) return browserName;
    if (platformLabel) return platformLabel;
    return 'Unknown device';
}

function getDeviceMetaLabel(session) {
    return session.device?.brand
        ? `${session.device.brand}${session.device.model ? ' ' + session.device.model : ''}`
        : null;
}

// ------------------------------------------------------------
// Approximate location formatting. City/region/country all come back
// nullable — old sessions created before this feature shipped, or
// sessions where the lookup failed, will have none of them set.
// ------------------------------------------------------------
function formatLocation(location) {
    if (!location) return null;
    const { city, region, country } = location;

    if (city && country) return `${city}, ${country}`;
    if (region && country) return `${region}, ${country}`;
    if (country) return country;
    if (city) return city;
    if (region) return region;
    return null;
}

function initSessions(root, modal, confirmDialog) {
    const row = root.querySelector('[data-settings-row="sessions"]');
    if (!row) return;
    const trigger = row.querySelector('[data-sessions-trigger]');
    const descEl = row.querySelector('[data-sessions-desc]');

    // Server-authoritative. Every mutation re-fetches and replaces this
    // wholesale rather than patching the DOM in place.
    let sessions = [];

    trigger.addEventListener('click', () => {
        modal.open({
            title: 'Active sessions',
            subtitle: 'Manage the devices and browsers currently signed in to your account.',
            content: buildLoadingView(),
            footer: null,
            className: 'akd-modal--sessions',
            size: 'lg',
        }).then(loadSessions);
    });

    // ---------------- Server sync ----------------
    async function loadSessions() {
        try {
            const response = await api(SESSIONS_ENDPOINT, { method: 'GET' });

            if (!response.success) {
                renderError(response.message || 'Unable to load your active sessions.');
                return;
            }

            sessions = response.data.sessions;
            renderList();
            updateRowSummary();
        } catch (err) {
            renderError(err.data?.message || 'Unable to load your active sessions.');
        }
    }

    async function revokeSession(sessionId) {
        const confirmed = await confirmDialog.ask({
            title: 'Sign out this session?',
            message: 'This will sign out your account on this device or browser.',
            confirmLabel: 'Sign out',
            cancelLabel: 'Cancel',
            destructive: true,
        });

        if (!confirmed) return;
        const rowEl = modal.getBody().querySelector(`[data-session-row="${sessionId}"]`);
        const btn = rowEl?.querySelector('[data-session-signout]');
        if (btn) setLoading(btn, 'Signing out…');

        try {
            const response = await api(`${SESSIONS_ENDPOINT}/${sessionId}`, { method: 'DELETE' });

            if (!response.success) {
                if (btn) clearLoading(btn);
                errorToast(response.message || 'Unable to sign out that session.');
                return;
            }

            sessions = response.data.sessions;
            renderList();
            updateRowSummary();
        } catch (err) {
            if (btn) clearLoading(btn);
            handleApiError(err, 'Unable to sign out that session.');
        }
    }

    async function revokeAllOthers() {
        const confirmed = await confirmDialog.ask({
            title: 'Sign out all other sessions?',
            message: 'This will sign out your account on every other device and browser. Your current session will remain active.',
            confirmLabel: 'Sign out all',
            cancelLabel: 'Cancel',
            destructive: true,
        });

        if (!confirmed) return;
        const signOutAllBtn = modal.getFooter().querySelector('[data-sessions-signout-all]');
        if (signOutAllBtn) setLoading(signOutAllBtn, 'Signing out…');

        try {
            const response = await api(`${SESSIONS_ENDPOINT}/revoke-others`, { method: 'POST' });

            if (!response.success) {
                if (signOutAllBtn) clearLoading(signOutAllBtn);
                errorToast(response.message || 'Unable to sign out your other sessions.');
                return;
            }

            sessions = response.data.sessions;
            renderList();
            updateRowSummary();
        } catch (err) {
            if (signOutAllBtn) clearLoading(signOutAllBtn);
            handleApiError(err, 'Unable to sign out your other sessions.');
        }
    }

    // ---------------- Rendering ----------------
    function buildLoadingView() {
        const wrap = document.createElement('div');
        wrap.className = 'akd-sessions';

        wrap.innerHTML = `
            <p class="akd-sessions__loading" role="status" aria-live="polite">
                <i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Loading active sessions…
            </p>
        `;

        return wrap;
    }

    function renderError(message) {
        const body = modal.getBody();
        const wrap = document.createElement('div');
        wrap.className = 'akd-sessions';

        wrap.innerHTML = `
            <p class="akd-sessions__error" role="alert">
                <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                ${escapeHtml(message)}
            </p>
        `;

        const retry = document.createElement('button');
        retry.type = 'button';
        retry.className = 'akd-btn akd-btn--secondary';
        retry.textContent = 'Try again';
        retry.addEventListener('click', () => {
            body.replaceChildren(buildLoadingView());
            loadSessions();
        });

        wrap.appendChild(retry);
        body.replaceChildren(wrap);
        modal.getFooter().replaceChildren();
        modal.getFooter().hidden = true;
    }

    function renderList() {
        const body = modal.getBody();
        const wrap = document.createElement('div');
        wrap.className = 'akd-sessions';
        const otherCount = sessions.filter((s) => !s.is_current).length;

        if (otherCount === 0) {
            const empty = document.createElement('p');
            empty.className = 'akd-sessions__empty';
            empty.textContent = "You're only signed in on this device.";
            wrap.appendChild(empty);
        }

        const list = document.createElement('div');
        list.className = 'akd-sessions__list';
        sessions.forEach((session) => list.appendChild(buildSessionRow(session)));
        wrap.appendChild(list);
        body.replaceChildren(wrap);

        const footer = modal.getFooter();

        if (otherCount > 0) {
            const signOutAll = document.createElement('button');
            signOutAll.type = 'button';
            signOutAll.className = 'akd-btn akd-btn--secondary';
            signOutAll.setAttribute('data-sessions-signout-all', '');
            signOutAll.textContent = 'Sign out all other sessions';
            signOutAll.addEventListener('click', revokeAllOthers);
            footer.replaceChildren(signOutAll);
            footer.hidden = false;
        } else {
            footer.replaceChildren();
            footer.hidden = true;
        }
    }

    // Hierarchy, top to bottom: device/browser label -> approximate
    // location -> activity/status -> IP (technical, lowest priority).
    function buildSessionRow(session) {
        const label = getCompactDeviceLabel(session);
        const deviceMeta = getDeviceMetaLabel(session);
        const locationLabel = formatLocation(session.location);

        const el = document.createElement('div');
        el.className = 'akd-settings-row akd-settings-row--session';
        el.setAttribute('data-session-row', String(session.id));

        const icon = document.createElement('div');
        icon.className = 'akd-settings-row__icon akd-settings-row__icon--security';
        icon.setAttribute('aria-hidden', 'true');
        icon.innerHTML = `<i class="${getSessionIcon(session)}"></i>`;

        const content = document.createElement('div');
        content.className = 'akd-settings-row__content';

        const top = document.createElement('div');
        top.className = 'akd-settings-row__top';
        const labelEl = document.createElement('span');
        labelEl.className = 'akd-settings-row__label';
        labelEl.textContent = label;
        top.appendChild(labelEl);

        if (session.is_current) {
            const badge = document.createElement('span');
            badge.className = 'akd-settings-row__session-current';
            badge.innerHTML = '<i class="fa-solid fa-circle-check" aria-hidden="true"></i> Current session';
            top.appendChild(badge);
        }

        content.appendChild(top);

        // Brand/model — only meaningful for devices that actually have one
        // (mostly mobile). Desktop sessions typically have no brand.
        if (deviceMeta) {
            const meta = document.createElement('p');
            meta.className = 'akd-settings-row__desc akd-settings-row__session-meta';
            meta.textContent = deviceMeta;
            content.appendChild(meta);
        }

        const location = document.createElement('p');
        location.className = 'akd-settings-row__desc akd-settings-row__session-location';

        if (locationLabel) {
            location.innerHTML = `${escapeHtml(locationLabel)} <span class="akd-settings-row__location-approx">· Approximate location</span>`;
        } else {
            location.textContent = 'Location unavailable';
        }

        content.appendChild(location);

        const activity = document.createElement('p');
        activity.className = 'akd-settings-row__desc akd-settings-row__session-activity';
        activity.textContent = session.is_current
            ? 'Active now'
            : `Last active ${formatRelativeTime(session.last_active_at)}`;
        content.appendChild(activity);

        if (session.ip_address) {
            const ip = document.createElement('p');
            ip.className = 'akd-settings-row__desc akd-settings-row__session-ip';
            ip.textContent = session.ip_address;
            content.appendChild(ip);
        }

        el.append(icon, content);

        if (!session.is_current) {
            const action = document.createElement('button');
            action.type = 'button';
            action.className = 'akd-btn akd-btn--secondary akd-settings-row__action';
            action.setAttribute('data-session-signout', '');
            action.textContent = 'Sign out';
            action.addEventListener('click', () => revokeSession(session.id));
            el.appendChild(action);
        }

        return el;
    }

    function updateRowSummary() {
        if (!descEl) return;

        descEl.textContent = sessions.length <= 1
            ? "You're only signed in on this device."
            : `Signed in on ${sessions.length} devices.`;
    }
}

function initPreferenceSwitches(root) {
    root.querySelectorAll('[data-pref-switch]').forEach((control) => {
        const key = control.dataset.prefSwitch;
        const desc = control.closest('[data-settings-row]')?.querySelector('[data-pref-desc]');
        const queue = createSerialQueue(); // rapid taps reach the server in order

        const render = (enabled) => {
            control.setAttribute('aria-checked', String(enabled));
            if (desc) desc.textContent = enabled ? desc.dataset.on : desc.dataset.off;
        };

        control.addEventListener('click', () => {
            const next = control.getAttribute('aria-checked') !== 'true';

            optimistic({
                apply: () => {
                    render(next);
                    return !next; // what rollback restores
                },
                request: () => api(PREFERENCES_ENDPOINT, { method: 'PUT', body: { [key]: next } }),
                commit: (result) => {
                    // Reconcile only if the server stored something different from what was sent.
                    const stored = Boolean(result.data.preferences[key]);
                    if (stored !== next) render(stored);
                },
                rollback: render,
                errorMessage: 'Unable to save your preference.',
                queue,
            });
        });
    });
}

// ------------------------------------------------------------
// Time zone. The list comes from PHP's own tz database, and the server
// validates the choice, so what you can pick is what the server accepts.
// ------------------------------------------------------------
function formatZoneLabel(zone) {
    return zone.replace(/_/g, ' ');
}

function initTimezone(root, modal) {
    const row = root.querySelector('[data-settings-row="timezone"]');
    if (!row) return;
    const trigger = row.querySelector('[data-timezone-trigger]');
    const statusText = row.querySelector('[data-timezone-status-text]');

    let currentTimezone = row.dataset.timezone || '';
    let currentOffset = row.dataset.timezoneOffset || '';
    let pendingTimezone = currentTimezone;
    let zones = null; // [{ id, offset }], fetched once
    let saving = false;

    trigger.addEventListener('click', () => {
        pendingTimezone = currentTimezone;

        modal.open({
            title: 'Time zone',
            subtitle: 'Used for event times, reminders, and other scheduled activities.',
            content: buildStatus('Loading time zones…'),
            footer: buildFooter(),
            className: 'akd-modal--timezone',
        }).then(showPicker);
    });

    function buildStatus(message, isError = false) {
        const wrap = document.createElement('div');
        wrap.className = 'akd-sessions';
        const text = document.createElement('p');
        text.className = isError ? 'akd-sessions__error' : 'akd-sessions__loading';
        text.setAttribute('role', isError ? 'alert' : 'status');
        text.textContent = message;
        wrap.appendChild(text);
        return wrap;
    }

    function buildFooter() {
        const fragment = document.createDocumentFragment();
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'akd-btn akd-btn--secondary';
        cancel.textContent = 'Cancel';
        cancel.addEventListener('click', () => modal.close());
        const saveBtn = document.createElement('button');
        saveBtn.type = 'button';
        saveBtn.className = 'akd-btn akd-btn--primary';
        saveBtn.textContent = 'Save';
        saveBtn.disabled = true; // enabled once the list has loaded
        saveBtn.setAttribute('data-timezone-save', '');
        saveBtn.addEventListener('click', saveTimezone);
        fragment.append(cancel, saveBtn);
        return fragment;
    }

    async function showPicker() {
        if (!modal.isOpen()) return;

        try {
            if (zones === null) {
                const response = await api(TIMEZONES_ENDPOINT, { method: 'GET' });
                if (response.success === false) throw new Error(response.message || 'Failed');
                zones = response.data.timezones;
            }
        } catch {
            if (modal.isOpen()) {
                modal.getBody().replaceChildren(
                    buildStatus('Unable to load time zones. Close this and try again.', true)
                );
            }
            return;
        }

        if (!modal.isOpen()) return;
        modal.getBody().replaceChildren(buildPicker());
        wirePicker();
        const saveBtn = modal.getFooter()?.querySelector('[data-timezone-save]');
        if (saveBtn) saveBtn.disabled = false;
    }

    function orderedZones() {
        const selected = zones.find((zone) => zone.id === pendingTimezone);
        return selected ? [selected, ...zones.filter((zone) => zone.id !== pendingTimezone)] : zones;
    }

    function buildOption(zone) {
        const selected = zone.id === pendingTimezone;

        return `
            <button type="button" class="akd-timezone-picker__option" role="option"
                data-timezone-option="${escapeHtml(zone.id)}" aria-selected="${selected}">
                <span class="akd-timezone-picker__option-name">${escapeHtml(formatZoneLabel(zone.id))}</span>
                <span class="akd-timezone-picker__option-offset">${escapeHtml(zone.offset)}</span>
                <i class="fa-solid fa-check akd-timezone-picker__option-check" aria-hidden="true"></i>
            </button>
        `;
    }

    function buildPicker() {
        const wrap = document.createElement('div');
        wrap.className = 'akd-timezone-picker';

        wrap.innerHTML = `
            <div class="akd-timezone-picker__search">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="text" class="akd-timezone-picker__search-input" placeholder="Search timezones…"
                    data-timezone-search aria-label="Search timezones">
            </div>
            <div class="akd-timezone-picker__list" role="listbox" aria-label="Timezones" data-timezone-list>
                ${orderedZones().map(buildOption).join('')}
            </div>
            <p class="akd-timezone-picker__empty" data-timezone-empty hidden>No timezones match your search.</p>
            <p class="akd-2fa__error" role="alert" data-timezone-error hidden></p>
        `;

        return wrap;
    }

    function wirePicker() {
        const body = modal.getBody();
        const list = body.querySelector('[data-timezone-list]');
        const search = body.querySelector('[data-timezone-search]');
        const empty = body.querySelector('[data-timezone-empty]');
        const error = body.querySelector('[data-timezone-error]');

        list.addEventListener('click', (event) => {
            const option = event.target.closest('[data-timezone-option]');
            if (!option) return;
            pendingTimezone = option.dataset.timezoneOption;
            error.hidden = true;

            list.querySelectorAll('[data-timezone-option]').forEach((el) => {
                el.setAttribute('aria-selected', String(el.dataset.timezoneOption === pendingTimezone));
            });
        });

        search.addEventListener('input', () => {
            const query = search.value.trim().toLowerCase();
            let visibleCount = 0;

            list.querySelectorAll('[data-timezone-option]').forEach((el) => {
                const matches = el.dataset.timezoneOption.toLowerCase().replace(/_/g, ' ').includes(query);
                el.hidden = !matches;
                if (matches) visibleCount += 1;
            });

            empty.hidden = visibleCount !== 0;
        });
    }

    async function saveTimezone() {
        if (saving) return;

        if (pendingTimezone === currentTimezone) {
            modal.close();
            return;
        }

        const saveBtn = modal.getFooter().querySelector('[data-timezone-save]');
        const error = modal.getBody().querySelector('[data-timezone-error]');
        saving = true;
        setLoading(saveBtn, 'Saving…');

        try {
            const response = await api(PREFERENCES_ENDPOINT, {
                method: 'PUT',
                body: { timezone: pendingTimezone },
            });

            if (response.success === false) {
                // The selection is kept so the person can retry or choose another zone.
                if (error) {
                    error.textContent = response.errors?.timezone || response.message || 'Unable to save your time zone.';
                    error.hidden = false;
                }
                return;
            }

            const saved = response.data.preferences;
            currentTimezone = saved.timezone;
            currentOffset = saved.timezone_offset;
            row.dataset.timezone = currentTimezone;
            row.dataset.timezoneOffset = currentOffset;
            setUserTimezone(currentTimezone);
            updateStatus();
            modal.close();
            successToast('Time zone saved.');
        } catch (err) {
            handleApiError(err, 'Unable to save your time zone.');
        } finally {
            clearLoading(saveBtn);
            saving = false;
        }
    }

    function updateStatus() {
        statusText.textContent = `${formatZoneLabel(currentTimezone)} (${currentOffset})`;
    }
}

// ------------------------------------------------------------
// Download my data
// ------------------------------------------------------------
function initDownloadData(root) {
    const row = root.querySelector('[data-settings-row="download"]');
    if (!row) return;
    const trigger = row.querySelector('[data-download-trigger]');
    const label = row.querySelector('[data-download-label]');
    const desc = row.querySelector('[data-download-desc]');
    let busy = false;

    trigger.addEventListener('click', () => {
        if (busy) return;
        busy = true;
        trigger.disabled = true;
        label.textContent = 'Preparing your data...';

        window.setTimeout(() => {
            downloadMockDataFile();
            label.textContent = 'Download again';
            desc.textContent = 'Your data file was downloaded to this device. (Preview data, for demonstration only.)';
            trigger.disabled = false;
            busy = false;
        }, 900);
    });

    function downloadMockDataFile() {
        const payload = {
            note: 'Preview export. Real account data will be included once this is connected.',
            generatedAt: new Date().toISOString(),
            profile: { username: 'preview_user' },
            achievements: [],
            quizHistory: [],
        };

        const blob = new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = 'anime-nigeria-data-preview.json';
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
    }
}

// ------------------------------------------------------------
// Delete account: confirm dialog, then password re-entry modal,
// then mock success. Password step now uses the shared helper above.
// ------------------------------------------------------------
function initDeleteAccount(root, modal, confirmDialog) {
    const trigger = root.querySelector('[data-delete-trigger]');
    if (!trigger) return;

    trigger.addEventListener('click', () => {
        confirmDialog.ask({
            title: 'Delete your account?',
            message: "This will permanently remove your account, achievements, and activity. This can't be undone.",
            confirmLabel: 'Continue',
            cancelLabel: 'Cancel',
            destructive: true,
        }).then((confirmed) => {
            if (confirmed) openPasswordStep();
        });
    });

    function openPasswordStep() {
        openPasswordConfirmModal(modal, {
            className: 'akd-modal--delete',
            modalTitle: 'Confirm your password',
            modalSubtitle: 'For your security, re-enter your password to continue.',
            description: "Enter your current password to confirm you'd like to permanently delete your account.",
            confirmLabel: 'Confirm deletion',
            successTitle: 'Account deleted',
            successText: 'Your account has been deleted and you have been signed out.',
            onConfirmed: async (password) => {
                const response = await api(SETTINGS_ENDPOINT, {
                    method: 'DELETE',
                    body: { password },
                });

                if (!response.success) {
                    throw new Error(response.message || 'Unable to delete your account.');
                }
            },
        });
    }
}