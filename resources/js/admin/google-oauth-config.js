// resources/js/admin/google-oauth-config.js
// Admin-only Google sign-in credentials. The server owns every rule. The client secret field is
// a replacement field: the saved secret never reaches the browser, and blank means "keep it".
import { api, handleApiError } from '../modules/api';
import { success, warning } from '../modules/toast';
import { setLoading, clearLoading } from '../modules/loading-state';
import { useConfirmDialog } from '../modules/confirm-dialog';
import { requestStepUp } from '../modules/step-up';
import { formatDate } from '../modules/user-time';

const ENDPOINT = '/admin/api/system-config/google-oauth';
const CLIENT_ID_PATTERN = /^[A-Za-z0-9._-]{10,200}\.apps\.googleusercontent\.com$/;
const REDIRECT_HINT = 'Add this exact URL under “Authorised redirect URIs” for the client in Google Cloud Console. It comes from the server configuration and can’t be changed here.';

const STATUS = {
    configured: { state: 'ok', text: 'Custom credentials active' },
    environment: { state: 'ok', text: 'Using deployment defaults' },
    not_configured: { state: 'warn', text: 'Not configured' },
    unreadable: { state: 'error', text: 'Saved credentials can’t be read' },
};

const stepUpHeaders = (token) => ({ 'X-Step-Up-Token': token });

function reportSaved(notification, message) {
    if (notification === 'sent') {
        success(`${message} A security notice was emailed to you.`);
    } else {
        success(message);
        warning('The security notice email could not be sent.');
    }
}

export function initGoogleOAuthConfig() {
    const root = document.querySelector('[data-google-config]');
    const form = root?.querySelector('#adminGoogleForm');
    if (!root || !form) return;

    const confirmDialog = useConfirmDialog();
    let view = JSON.parse(root.dataset.googleConfig);
    let busy = false;

    const field = (name) => form.querySelector(`[data-field="${name}"]`);
    const input = (name) => field(name).querySelector('input');
    const saveBtn = form.querySelector('[data-google-save]');
    const testBtn = form.querySelector('[data-google-test]');
    const discardBtn = form.querySelector('[data-google-discard]');
    const resetBtn = form.querySelector('[data-google-reset]');
    const dirtyText = form.querySelector('[data-google-dirty]');
    const alertEl = form.querySelector('[data-google-error]');
    const statusEl = root.querySelector('[data-google-status]');
    const statusText = root.querySelector('[data-google-status-text]');
    const metaEl = root.querySelector('[data-google-meta]');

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
        client_id: input('client_id').value.trim(),
        client_secret: input('client_secret').value,
    });

    const isDirty = () => values().client_id !== view.client_id || values().client_secret !== '';

    function describe() {
        const parts = [];

        if (view.status === 'configured') {
            if (view.verified_at) parts.push(`Checked with Google ${formatDate(view.verified_at, { hour: 'numeric', minute: '2-digit' })}.`);
            if (view.updated_by) parts.push(`Last changed by ${view.updated_by}.`);
        } else if (view.status === 'environment') {
            parts.push('These values come from the server environment. Saving stores credentials here instead.');
        } else if (view.status === 'unreadable') {
            parts.push('The saved client secret can’t be decrypted. Check that APP_KEY is unchanged, or reset to the deployment defaults.');
        } else {
            parts.push('Google sign-in isn’t set up, so members can’t sign in with Google.');
        }

        if (!view.can_store_secrets) parts.push('APP_KEY is missing or invalid, so a client secret can’t be saved yet.');

        return parts.join(' ');
    }

    function render() {
        const status = STATUS[view.status] ?? STATUS.not_configured;
        statusEl.dataset.state = status.state;
        statusText.textContent = status.text;
        statusEl.hidden = false;
        metaEl.textContent = describe();

        const secretHint = form.querySelector('#adminGoogleSecret-hint');
        if (secretHint) secretHint.textContent = view.secret_set ? 'A client secret is in use. Leave blank to keep it.' : 'No client secret is set.';

        input('redirect_uri').value = view.redirect_uri;
        const redirectHint = form.querySelector('#adminGoogleRedirect-hint');

        if (redirectHint) {
            redirectHint.textContent = view.redirect_warning
                ? `${REDIRECT_HINT} Note: it differs from the standard callback address, so check GOOGLE_REDIRECT_URI.`
                : REDIRECT_HINT;
        }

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
        input('client_id').value = view.client_id;
        input('client_secret').value = '';
        clearAllErrors();
        render();
        sync();
    }

    function validate() {
        clearAllErrors();
        const v = values();
        let ok = true;
        const fail = (name, message) => { setFieldError(field(name), message); ok = false; };

        if (!v.client_id) fail('client_id', 'Enter the Google client ID.');
        else if (!CLIENT_ID_PATTERN.test(v.client_id)) fail('client_id', 'This doesn’t look like a Google client ID. It ends in .apps.googleusercontent.com.');

        // A blank secret only means "keep it" while the client ID is unchanged.
        const keepsSecret = view.secret_set && v.client_id.toLowerCase() === view.client_id.toLowerCase();
        if (v.client_secret.trim() === '' && !keepsSecret) fail('client_secret', 'Enter the client secret for this client ID.');

        if (!ok) form.querySelector('.akd-admin-field--error input')?.focus();
        return ok;
    }

    const stepUpExpired = (err) => err.status === 403 && err.data?.code === 'step_up_required';

    // ---------------- Events ----------------
    ['client_id', 'client_secret'].forEach((name) => {
        input(name).addEventListener('input', () => {
            clearFieldError(field(name));
            setGeneralError('');
            sync();
        });
    });

    form.querySelector('[data-password-toggle]').addEventListener('click', (event) => {
        const button = event.currentTarget;
        const secret = input('client_secret');
        const showing = secret.type === 'text';
        secret.type = showing ? 'password' : 'text';
        button.querySelector('i').className = showing ? 'fa-solid fa-eye' : 'fa-solid fa-eye-slash';
        button.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
    });

    discardBtn.addEventListener('click', () => { if (!busy) fill(); });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (busy || !isDirty() || !validate()) return;
        busy = true;
        sync();

        try {
            const token = await requestStepUp({
                scope: 'google_oauth.update',
                title: 'Confirm Google sign-in change',
                summary: 'Verify it’s you to change the Google sign-in credentials. Google checks them before anything is saved.',
            });

            if (!token) return; // cancelled: nothing was sent
            setLoading(saveBtn, 'Checking with Google and saving…');
            let result;

            try {
                result = await api(ENDPOINT, { method: 'PUT', body: values(), headers: stepUpHeaders(token) });
            } finally {
                clearLoading(saveBtn);
            }

            if (result.success === false) {
                routeFailure(result); // the typed values stay in the form
                return;
            }

            view = result.data.google_oauth;
            fill();
            reportSaved(result.notification, 'Google sign-in settings saved. Google accepted the credentials.');
        } catch (err) {
            if (stepUpExpired(err)) setGeneralError('Verification expired or was rejected. Please try again.');
            else handleApiError(err, 'Unable to save the Google sign-in settings.');
        } finally {
            busy = false;
            sync();
        }
    });

    testBtn.addEventListener('click', async () => {
        if (busy || !validate()) return;
        busy = true;
        setLoading(testBtn, 'Checking…');

        try {
            const result = await api(`${ENDPOINT}/test`, { method: 'POST', body: values() });

            if (result.success === false) {
                routeFailure(result);
                return;
            }

            if (result.warning) warning(result.warning, 9000);
            else success(result.message);
        } catch (err) {
            handleApiError(err, 'Unable to check the credentials.');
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
            message: 'The saved Google client ID and secret will be removed. Google sign-in will use the values from the server environment again.',
            confirmLabel: 'Continue',
            cancelLabel: 'Cancel',
            destructive: true,
        });

        if (!confirmed || busy) return;
        busy = true;
        sync();

        try {
            const token = await requestStepUp({
                scope: 'google_oauth.reset',
                title: 'Confirm reset',
                summary: 'Verify it’s you to remove the saved Google sign-in settings.',
            });

            if (!token) return;
            setLoading(resetBtn, 'Resetting…');
            let result;

            try {
                result = await api(ENDPOINT, { method: 'DELETE', headers: stepUpHeaders(token) });
            } finally {
                clearLoading(resetBtn);
            }

            if (result.success === false) {
                routeFailure(result);
                return;
            }

            view = result.data.google_oauth;
            fill();
            reportSaved(result.notification, 'Google sign-in settings reset to the deployment defaults.');
        } catch (err) {
            if (stepUpExpired(err)) setGeneralError('Verification expired or was rejected. Please try again.');
            else handleApiError(err, 'Unable to reset the Google sign-in settings.');
        } finally {
            busy = false;
            sync();
        }
    });

    fill();
}