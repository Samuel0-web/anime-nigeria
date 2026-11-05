// resources/js/admin/system-config.js
// Admin-only System Configuration (SMTP). The server owns every rule; this presents state and
// reports back. The password field is a replacement field: the saved password is never sent to
// the browser, and a blank field means "keep the one in use".
import { api, handleApiError } from '../modules/api';
import { success, warning } from '../modules/toast';
import { setLoading, clearLoading } from '../modules/loading-state';
import { useConfirmDialog } from '../modules/confirm-dialog';
import { initSelect } from '../modules/select-menu';
import { formatDate } from '../modules/user-time';
import { requestStepUp } from '../modules/step-up';

const ENDPOINT = '/admin/api/system-config/smtp';

// One scope per operation: a grant for one can never authorise the other.
const SCOPE_UPDATE = 'smtp.update';
const SCOPE_RESET = 'smtp.reset';
const stepUpHeaders = (token) => ({ 'X-Step-Up-Token': token });

function reportSaved(notification, message) {
    if (notification === 'sent') {
        success(`${message} A security notice was emailed to you.`);
    } else {
        success(message);
        warning('The security notice email could not be sent.');
    }
}

const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
const TEXT_FIELDS = ['host', 'port', 'username', 'from_name', 'from_address'];

const ENCRYPTION_OPTIONS = [
    { value: 'tls', label: 'TLS (STARTTLS)', description: 'Usually port 587' },
    { value: 'ssl', label: 'SSL (SMTPS)', description: 'Usually port 465' },
    { value: 'none', label: 'None', description: 'Not recommended' },
];

const STATUS = {
    configured: { state: 'ok', text: 'Custom settings active' },
    environment: { state: 'ok', text: 'Using deployment defaults' },
    not_configured: { state: 'warn', text: 'Not configured' },
    unreadable: { state: 'error', text: 'Saved settings can’t be read' },
};

export function initSystemConfig() {
    const root = document.querySelector('[data-smtp-config]');
    const form = root?.querySelector('#adminSmtpForm');
    if (!root || !form) return;
    const confirmDialog = useConfirmDialog();
    let view = JSON.parse(root.dataset.smtpConfig);
    let encryption = view.encryption;
    let busy = false;
    const field = (name) => form.querySelector(`[data-field="${name}"]`);
    const input = (name) => field(name).querySelector('input');
    const saveBtn = form.querySelector('[data-smtp-save]');
    const testBtn = form.querySelector('[data-smtp-test]');
    const discardBtn = form.querySelector('[data-smtp-discard]');
    const resetBtn = form.querySelector('[data-smtp-reset]');
    const dirtyText = form.querySelector('[data-smtp-dirty]');
    const alertEl = form.querySelector('[data-smtp-error]');
    const statusEl = root.querySelector('[data-smtp-status]');
    const statusText = root.querySelector('[data-smtp-status-text]');
    const metaEl = root.querySelector('[data-smtp-meta]');

    const select = initSelect(field('encryption').querySelector('[data-select]'), {
        options: ENCRYPTION_OPTIONS,
        value: encryption,
        title: 'Encryption',
        onChange: (value) => {
            encryption = value;
            clearFieldError(field('encryption'));
            sync();
        },
    });

    // ---------------- Errors ----------------
    function setFieldError(wrap, message) {
        wrap.classList.add('akd-admin-field--error');
        wrap.querySelector('input')?.setAttribute('aria-invalid', 'true');
        wrap.querySelector('[data-field-error]').textContent = message;
    }

    function clearFieldError(wrap) {
        wrap.classList.remove('akd-admin-field--error');
        wrap.querySelector('input')?.removeAttribute('aria-invalid');
        wrap.querySelector('[data-field-error]').textContent = '';
    }

    function setGeneralError(message) {
        alertEl.textContent = message || '';
        alertEl.hidden = !message;
    }

    function clearAllErrors() {
        form.querySelectorAll('[data-field]').forEach(clearFieldError);
        setGeneralError('');
    }

    // Keyed errors go to their field, everything else to the alert, so a failure is never silent.
    function routeFailure(result) {
        let general = result.message || null;

        Object.entries(result.errors || {}).forEach(([key, message]) => {
            if (key !== 'general' && field(key)) {
                setFieldError(field(key), message);
            } else {
                general = message;
            }
        });

        setGeneralError(general);
        form.querySelector('.akd-admin-field--error input')?.focus();
    }

    // ---------------- State ----------------
    const values = () => ({
        host: input('host').value.trim(),
        port: input('port').value.trim(),
        encryption,
        username: input('username').value.trim(),
        password: input('password').value,
        from_name: input('from_name').value.trim(),
        from_address: input('from_address').value.trim(),
    });

    function isDirty() {
        const v = values();

        return v.host !== view.host || v.port !== String(view.port) || v.encryption !== view.encryption
            || v.username !== view.username || v.from_name !== view.from_name
            || v.from_address !== view.from_address || v.password !== '';
    }

    function describe() {
        const parts = [];

        if (view.status === 'configured') {
            if (view.verified_at) {
                parts.push(`Connection verified ${formatDate(view.verified_at, { hour: 'numeric', minute: '2-digit' })}.`);
            }

            if (view.updated_by) parts.push(`Last changed by ${view.updated_by}.`);
        } else if (view.status === 'environment') {
            parts.push('These values come from the server environment. Saving stores settings here instead.');
        } else if (view.status === 'unreadable') {
            parts.push('The saved password can’t be decrypted. Check that APP_KEY is unchanged, or reset to the deployment defaults.');
        } else {
            parts.push('No SMTP server is set up, so the app can’t send emails.');
        }

        if (!view.can_store_secrets) {
            parts.push('APP_KEY is missing or invalid, so passwords can’t be saved yet.');
        }

        return parts.join(' ');
    }

    function render() {
        const status = STATUS[view.status] ?? STATUS.not_configured;
        statusEl.dataset.state = status.state;
        statusText.textContent = status.text;
        statusEl.hidden = false;
        metaEl.textContent = describe();
        const hint = form.querySelector('#adminSmtpPassword-hint');
        if (hint) hint.textContent = view.password_set ? 'A password is in use. Leave blank to keep it.' : 'No password is set.';
        resetBtn.hidden = view.source !== 'database';
    }

    function sync() {
        const dirty = isDirty();
        saveBtn.disabled = !dirty || busy;
        testBtn.disabled = busy;
        discardBtn.hidden = !dirty;
        discardBtn.disabled = busy;
        resetBtn.disabled = busy;
        dirtyText.textContent = dirty ? 'Unsaved changes' : '';
    }

    function fill() {
        TEXT_FIELDS.forEach((name) => { input(name).value = String(view[name] ?? ''); });
        input('password').value = '';
        encryption = view.encryption;
        select.setValue(encryption);
        clearAllErrors();
        render();
        sync();
    }

    function validate() {
        clearAllErrors();
        const v = values();
        let ok = true;
        const fail = (name, message) => { setFieldError(field(name), message); ok = false; };
        if (!v.host) fail('host', 'Enter the SMTP host.');

        if (!/^\d+$/.test(v.port) || Number(v.port) < 1 || Number(v.port) > 65535) {
            fail('port', 'Enter a port between 1 and 65535.');
        }

        if (!v.from_name) fail('from_name', 'Enter the sender name.');
        if (!EMAIL_PATTERN.test(v.from_address)) fail('from_address', 'Enter a valid sender email address.');
        if (!ok) form.querySelector('.akd-admin-field--error input')?.focus();
        return ok;
    }

    // ---------------- Events ----------------
    TEXT_FIELDS.concat('password').forEach((name) => {
        input(name).addEventListener('input', () => {
            clearFieldError(field(name));
            setGeneralError('');
            sync();
        });
    });

    form.querySelector('[data-password-toggle]').addEventListener('click', (event) => {
        const button = event.currentTarget;
        const passwordInput = input('password');
        const showing = passwordInput.type === 'text';
        passwordInput.type = showing ? 'password' : 'text';
        button.querySelector('i').className = showing ? 'fa-solid fa-eye' : 'fa-solid fa-eye-slash';
        button.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
    });

    discardBtn.addEventListener('click', () => {
        if (!busy) fill();
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (busy || !isDirty() || !validate()) return;
        busy = true;
        sync();

        try {
            const grant = await requestStepUp({
                scope: SCOPE_UPDATE,
                title: 'Confirm email settings change',
                summary: 'Verify it’s you to apply the new email delivery settings. The connection is checked before anything is saved.',
            });

            if (grant === null) return; // cancelled: nothing was sent
            setLoading(saveBtn, 'Verifying and saving…');
            let result;

            try {
                result = await api(ENDPOINT, { method: 'PUT', body: values(), headers: stepUpHeaders(grant) });
            } finally {
                clearLoading(saveBtn);
            }

            if (result.success === false) {
                routeFailure(result); // the typed values stay in the form
                return;
            }

            view = result.data.smtp;
            fill();
            reportSaved(result.notification, 'Email settings saved. The connection was verified.');
        } catch (err) {
            if (err.status === 403 && err.data?.code === 'step_up_required') {
                setGeneralError('Verification expired or was rejected. Please try again.');
            } else {
                handleApiError(err, 'Unable to save the email settings.');
            }
        } finally {
            busy = false;
            sync();
        }
    });

    testBtn.addEventListener('click', async () => {
        if (busy || !validate()) return;
        busy = true;
        setLoading(testBtn, 'Sending…');

        try {
            const result = await api(`${ENDPOINT}/test`, { method: 'POST', body: values() });

            if (result.success === false) {
                routeFailure(result);
                return;
            }

            success(result.message || 'Test email sent.');
        } catch (err) {
            handleApiError(err, 'Unable to send the test email.');
        } finally {
            clearLoading(testBtn);
            busy = false;
            sync();
        }
    });

        resetBtn.addEventListener('click', async () => {
        if (busy) return;

        const confirmed = await confirmDialog.ask({
            title: 'Reset to deployment defaults?',
            message: 'The saved SMTP settings and stored password will be removed. Emails will use the values from the server environment again.',
            confirmLabel: 'Continue',
            cancelLabel: 'Cancel',
            destructive: true,
        });

        if (!confirmed || busy) return;
        busy = true;
        sync();

        try {
            const grant = await requestStepUp({
                scope: SCOPE_RESET,
                title: 'Confirm reset',
                summary: 'Verify it’s you to remove the saved email settings. Emails will use the server’s default settings.',
            });

            if (grant === null) return;
            setLoading(resetBtn, 'Resetting…');
            let result;

            try {
                result = await api(ENDPOINT, { method: 'DELETE', headers: stepUpHeaders(grant) });
            } finally {
                clearLoading(resetBtn);
            }

            if (result.success === false) {
                routeFailure(result);
                return;
            }

            view = result.data.smtp;
            fill();
            reportSaved(result.notification, 'Email settings reset to the deployment defaults.');
        } catch (err) {
            if (err.status === 403 && err.data?.code === 'step_up_required') {
                setGeneralError('Verification expired or was rejected. Please try again.');
            } else {
                handleApiError(err, 'Unable to reset the email settings.');
            }
        } finally {
            busy = false;
            sync();
        }
    });

    fill();
}