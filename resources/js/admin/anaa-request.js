// resources/js/admin/anaa-request.js
// Shared by the Review & results tabs. Turns api() into one plain result shape and runs a protected
// (step-up) request, so no tab repeats that logic.
import { api } from '../modules/api';
import { requestStepUp, securityNoticeText } from '../modules/step-up';

const BASE = '/admin/api/anaa';
const GENERIC = 'Something went wrong. Please try again.';

/** @returns {Promise<{ok: boolean, status: number, body: object}>} never throws */
export async function callApi(path, { method = 'GET', body, headers } = {}) {
    const options = { method };
    if (body !== undefined) options.body = body;
    if (headers) options.headers = headers;

    try {
        const res = await api(`${BASE}${path}`, options);
        return { ok: res?.success !== false, status: 200, body: res ?? {} };
    } catch (err) {
        return { ok: false, status: Number(err?.status) || 0, body: err?.data ?? {} };
    }
}

export function failureMessage(result) {
    const body = result.body || {};

    if (result.status === 403 && body.code === 'step_up_required') {
        return 'Verification expired or was rejected. Please try again.';
    }

    // A specific field or precondition error beats a generic message such as "Please fix the highlighted fields."
    const first = body.errors && typeof body.errors === 'object' ? Object.values(body.errors)[0] : null;
    if (typeof first === 'string' && first !== '') return first;
    return typeof body.message === 'string' && body.message !== '' ? body.message : GENERIC;
}

/**
 * Asks for step-up, then sends the request with the grant. `cancelled` is true when the person closed the
 * dialog (nothing was sent). `notice` is the text to append to the success toast.
 */
export async function protectedCall({ scope, title, summary, path, method = 'POST', body, onSending }) {
    const token = await requestStepUp({ scope, title, summary });
    if (token === null) return { cancelled: true };
    onSending?.();
    const result = await callApi(path, { method, body, headers: { 'X-Step-Up-Token': token } });
    return { cancelled: false, ...result, notice: result.ok ? securityNoticeText(result.body) : '' };
}