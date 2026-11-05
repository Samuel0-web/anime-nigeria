// resources/js/admin/maintenance-config.js
// Admin-only maintenance mode control. Every change needs step-up verification (server enforced).
import { api, handleApiError } from '../modules/api';
import { success } from '../modules/toast';
import { setLoading, clearLoading } from '../modules/loading-state';
import { useConfirmDialog } from '../modules/confirm-dialog';
import { requestStepUp, securityNoticeText } from '../modules/step-up';
import { formatDate } from '../modules/user-time';

const ENDPOINT = '/admin/api/system-config/maintenance';

export function initMaintenanceConfig() {
    const root = document.querySelector('[data-maintenance-config]');
    const form = root?.querySelector('#adminMaintenanceForm');
    if (!root || !form) return;

    const confirmDialog = useConfirmDialog();
    let view = JSON.parse(root.dataset.maintenanceConfig);
    let enabled = view.enabled;
    let busy = false;

    const toggle = form.querySelector('[data-maintenance-switch]');
    const textarea = form.querySelector('[data-maintenance-message]');
    const counter = form.querySelector('[data-maintenance-count]');
    const messageField = form.querySelector('[data-field="message"]');
    const messageError = messageField.querySelector('[data-field-error]');
    const alertEl = form.querySelector('[data-maintenance-error]');
    const saveBtn = form.querySelector('[data-maintenance-save]');
    const discardBtn = form.querySelector('[data-maintenance-discard]');
    const dirtyText = form.querySelector('[data-maintenance-dirty]');
    const statusEl = root.querySelector('[data-maintenance-status]');
    const statusText = root.querySelector('[data-maintenance-status-text]');
    const metaEl = root.querySelector('[data-maintenance-meta]');

    const message = () => textarea.value.replace(/\r\n/g, '\n').trim();
    const isDirty = () => enabled !== view.enabled || message() !== view.message;

    function setErrors(general, messageText) {
        alertEl.textContent = general || '';
        alertEl.hidden = !general;
        messageError.textContent = messageText || '';
        messageField.classList.toggle('akd-admin-field--error', Boolean(messageText));
        textarea.setAttribute('aria-invalid', messageText ? 'true' : 'false');
    }

    function render() {
        statusEl.dataset.state = view.enabled ? 'warn' : 'ok';
        statusText.textContent = view.enabled ? 'Maintenance mode is ON' : 'Maintenance mode is off';

        const parts = [];
        if (view.updated_by) parts.push(`Last changed by ${view.updated_by}${view.updated_at ? ' on ' + formatDate(view.updated_at, { hour: 'numeric', minute: '2-digit' }) : ''}.`);
        if (view.enabled) parts.push('Members see the maintenance page. Admins and moderators are not affected.');
        if (!view.readable) parts.push('The saved maintenance settings could not be read, so maintenance is treated as off.');
        metaEl.textContent = parts.join(' ');
    }

    function sync() {
        const dirty = isDirty();
        toggle.setAttribute('aria-checked', String(enabled));
        toggle.disabled = busy;
        textarea.disabled = busy;
        counter.textContent = `${message().length} / ${view.max_length}`;
        saveBtn.disabled = busy || !dirty;
        discardBtn.hidden = !dirty;
        discardBtn.disabled = busy;
        dirtyText.textContent = dirty ? 'Unsaved changes' : '';
    }

    function fill() {
        enabled = view.enabled;
        textarea.value = view.message;
        setErrors('', '');
        render();
        sync();
    }

    toggle.addEventListener('click', () => {
        if (busy) return;
        enabled = !enabled;
        setErrors('', '');
        sync();
    });

    textarea.addEventListener('input', () => {
        setErrors('', '');
        sync();
    });

    discardBtn.addEventListener('click', () => { if (!busy) fill(); });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (busy || !isDirty()) return;

        if (message().length > view.max_length) {
            setErrors('', `The message is too long (${view.max_length} characters at most).`);
            textarea.focus();
            return;
        }

        busy = true;
        sync();

        // Turning maintenance ON locks members out, so it gets an explicit confirmation first.
        if (enabled && !view.enabled) {
            const confirmed = await confirmDialog.ask({
                title: 'Turn on maintenance mode?',
                message: 'Members will see the maintenance page and won’t be able to use the member area. Admins and moderators are not affected. The public site stays online.',
                confirmLabel: 'Continue',
                cancelLabel: 'Cancel',
                destructive: true,
            });

            if (!confirmed) { busy = false; sync(); return; }
        }

        const summary = enabled === view.enabled
            ? 'Verify it’s you to update the maintenance message.'
            : enabled ? 'Verify it’s you to turn maintenance mode on.' : 'Verify it’s you to turn maintenance mode off.';

        const token = await requestStepUp({ scope: 'maintenance.update', title: 'Confirm maintenance change', summary });

        if (!token) { busy = false; sync(); return; }

        setLoading(saveBtn, 'Saving…');

        try {
            const result = await api(ENDPOINT, {
                method: 'PUT',
                body: { enabled, message: textarea.value },
                headers: { 'X-Step-Up-Token': token },
            });

            if (result.success === false) {
                setErrors(result.errors?.general || result.errors?.enabled || result.message || '', result.errors?.message || '');
                return;
            }

            view = result.data.maintenance;
            fill();
            success('Maintenance settings saved.' + securityNoticeText(result));
        } catch (err) {
            handleApiError(err, 'Unable to save the maintenance settings.');
        } finally {
            clearLoading(saveBtn);
            busy = false;
            sync();
        }
    });

    fill();
}