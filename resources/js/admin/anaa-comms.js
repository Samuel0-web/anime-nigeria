// resources/js/admin/anaa-comms.js
// Anime Awards > Overview > Communications. Read-only: what the dispatcher has done for the active edition,
// the email budget, and what is scheduled next. Nothing here sends a message.

import { createView } from './anaa-history';
import { esc, field, fmtInstant, note } from './anaa-ui';
import { api } from '../modules/api';
import { requestStepUp, securityNoticeText } from '../modules/step-up';
import { clearFieldError, setFieldError, focusFirstError } from './form-utils';
import { success, error as notifyError } from '../modules/toast';

const AUDIENCE = { members: 'Everyone taking part', staff: 'Admins and moderators (in-app)' };
const STATUS = { queued: ['In progress', 'live'], completed: ['Done', 'done'], skipped: ['Skipped', 'attention'] };
const CHANNELS = [['email', 'Email'], ['in_app', 'In-app']];

const REASONS = {
    window_closed: 'The period had already closed',
    phase_passed: 'The edition had already moved on',
    short_period: 'The period is shorter than the reminder lead',
    closing_soon: 'Inside the closing-soon window',
    recent_message: 'Another message went out in the last 24 hours',
    stale: 'Too late to be useful',
    no_recipients: 'Nobody to send it to',
    expired: 'No longer true when it was due to go out',
    opted_out: 'opted out',
    ineligible: 'no longer eligible',
    no_verified_email: 'no verified email',
    not_member: 'not a member (no in-app message)',
    not_eligible: 'cannot vote in that runoff',
    send_failed: 'the email could not be sent',
    notify_failed: 'the notification could not be created',
    preference_unreadable: 'the preference could not be read',
};

const plural = (count, one, many = `${one}s`) => `${count} ${count === 1 ? one : many}`;
const reasonText = (reason) => REASONS[reason] ?? reason.replaceAll('_', ' ');

const stat = (value, label) => `
    <div class="akd-aw-stat">
        <div class="akd-aw-stat__value">${esc(value)}</div>
        <div class="akd-aw-stat__label">${esc(label)}</div>
    </div>`;

function channelPill(label, counts) {
    const parts = [['sent', 'sent'], ['skipped', 'skipped'], ['failed', 'failed'], ['pending', 'waiting']]
        .filter(([key]) => counts?.[key]).map(([key, word]) => `${counts[key]} ${word}`);

    return parts.length ? `<span class="akd-aw-pill">${esc(label)}: ${esc(parts.join(', '))}</span>` : '';
}

function deliveryCard(data) {
    const m = data.mail;
    const e = data.totals.email;
    const a = data.totals.in_app;

    return `
        <section class="akd-aw-card">
            <div class="akd-aw-card__head"><h2 class="akd-aw-card__title">Delivery</h2></div>
            <div class="akd-aw-stats">
                ${stat(`${m.sent_24h} of ${m.campaign}`, 'Campaign emails in the last 24 hours')}
                ${stat(m.waiting, 'Emails waiting to go out')}
                ${stat(e.sent, 'Emails sent')}
                ${stat(e.skipped, 'Emails skipped')}
                ${stat(e.failed, 'Emails failed')}
                ${stat(a.sent, 'In-app messages sent')}
                ${stat(a.skipped, 'In-app skipped')}
                ${stat(a.failed, 'In-app failed')}
            </div>
            <p class="akd-aw-note">
                Email is capped at ${esc(m.daily)} in any rolling 24 hours, with ${esc(m.reserved)} kept free for security emails,
                and ${esc(m.per_run)} per run. Emails over the budget wait and go out as it frees up.
                Nothing is discarded because of the limit.
            </p>
            ${data.admin ? `
            <form class="akd-aw-form" data-mail-limits-form data-mail-baseline="${esc(JSON.stringify({ daily: m.daily, reserved: m.reserved, per_run: m.per_run }))}" novalidate>
                <p class="akd-admin-form__alert" role="alert" data-mail-limits-error hidden></p>
                <div class="akd-aw-fields">
                    ${field({ prefix: 'awMail', name: 'daily', label: 'Daily email limit', type: 'number', value: m.daily,
                        hint: 'The SMTP provider’s total allowance in any rolling 24 hours.', attrs: 'min="1" max="100000" inputmode="numeric"' })}
                    ${field({ prefix: 'awMail', name: 'reserved', label: 'Reserved for security email', type: 'number', value: m.reserved,
                        hint: 'Held back for sign-in codes, password resets and security notices.', attrs: 'min="0" max="99999" inputmode="numeric"' })}
                    ${field({ prefix: 'awMail', name: 'per_run', label: 'Emails per dispatcher run', type: 'number', value: m.per_run,
                        hint: 'The most campaign emails one minute run may send.', attrs: 'min="1" max="1000" inputmode="numeric"' })}
                </div>
                <div class="akd-admin-form__actions">
                    <button type="submit" class="akd-admin-btn akd-admin-btn--primary" data-mail-save disabled>Save limits</button>
                    <button type="button" class="akd-admin-btn akd-admin-btn--ghost" data-mail-discard hidden>Discard</button>
                    ${m.source === 'database' ? '<button type="button" class="akd-admin-btn akd-admin-btn--ghost akd-admin-btn--danger" data-mail-reset>Reset to defaults</button>' : ''}
                    <p class="akd-admin-form__status" data-mail-status aria-live="polite">${m.source === 'database' ? 'Saved in the admin console.' : 'Using server environment defaults.'}</p>
                </div>
            </form>` : ''}
        </section>`;
}

function upcomingCard(items) {
    return `
        <section class="akd-aw-card">
            <div class="akd-aw-card__head"><h2 class="akd-aw-card__title">Coming up</h2></div>
            ${items.length ? `
                <ul class="akd-aw-history">
                    ${items.map((i) => `
                        <li class="akd-aw-history__row">
                            <span class="akd-aw-history__phase">${esc(i.label)}</span>
                            <span class="akd-aw-pill">${esc(AUDIENCE[i.audience] ?? i.audience)}</span>
                            <span class="akd-aw-history__when">${i.due_now ? 'On the next run' : esc(fmtInstant(i.at))}</span>
                        </li>`).join('')}
                </ul>` : '<p class="akd-aw-section__text">Nothing is scheduled. Messages are planned as each period opens and once the edition reaches its next phase.</p>'}
            <p class="akd-aw-note">This follows the same rules the dispatcher uses. It cannot foresee a phase change or an early close, which a person decides. Times are UTC.</p>
        </section>`;
}

function historyRow(d) {
    const [statusLabel, tone] = STATUS[d.status] ?? [d.status, ''];
    const sub = [`Due ${fmtInstant(d.due_at)}`, AUDIENCE[d.audience] ?? d.audience];
    if (d.status === 'skipped' && d.reason) sub.push(reasonText(d.reason));
    if (d.runoffs) sub.push(plural(d.runoffs, 'runoff'));
    const pills = [];

    if (d.audience === 'staff') {
        pills.push(`<span class="akd-aw-pill">Notified ${esc(plural(d.recipients, 'person', 'people'))}</span>`);
    } else if (d.status !== 'skipped') {
        pills.push(`<span class="akd-aw-pill">${esc(plural(d.recipients, 'recipient'))}</span>`);
        CHANNELS.forEach(([key, label]) => { pills.push(channelPill(label, d.channels?.[key])); });
        (d.issues ?? []).forEach((issue) => {
            pills.push(`<span class="akd-aw-pill">${esc(plural(issue.count, issue.status === 'failed' ? 'failed' : 'skipped', issue.status === 'failed' ? 'failed' : 'skipped'))}: ${esc(reasonText(issue.reason || 'unknown'))}</span>`);
        });
    }

    return `
        <li class="akd-aw-cand akd-aw-rvrow">
            <div class="akd-aw-cand__main">
                <span class="akd-aw-cand__title">${esc(d.label)}</span>
                <p class="akd-aw-cand__sub">${esc(sub.join(' · '))}</p>
            </div>
            <div class="akd-aw-rvrow__stats">
                <span class="akd-aw-badge${tone ? ` akd-aw-badge--${tone}` : ''}">${esc(statusLabel)}</span>
                ${pills.join('')}
            </div>
        </li>`;
}

function historyCard(items) {
    return `
        <section class="akd-aw-card">
            <div class="akd-aw-card__head"><h2 class="akd-aw-card__title">What was sent</h2></div>
            ${items.length ? `<ul class="akd-aw-cands">${items.map(historyRow).join('')}</ul>`
                : '<p class="akd-aw-section__text">Nothing yet. The first message goes out when a period opens.</p>'}
            <p class="akd-aw-note">The latest ${esc(items.length)} messages for the active edition, newest first. A skipped message is recorded with its reason and is never sent.</p>
        </section>`;
}

function build(data) {
    const head = `
        <div class="akd-aw-head">
            <div>
                <h2 class="akd-aw-head__title">Communications</h2>
                <p class="akd-aw-head__meta">${data.edition ? `The messages for the ${esc(data.edition.year)} edition.` : 'The messages sent to members and staff.'}
                    The dispatcher runs every minute and never discards mail queued over the limit.</p>
            </div>
        </div>`;

    if (!data.edition) {
        return `${head}${deliveryCard(data)}
            <section class="akd-aw-card akd-aw-empty">
                <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-envelope"></i></span>
                <h2 class="akd-aw-empty__title">No active edition</h2>
                <p class="akd-aw-empty__text">Messages are planned for the active edition once it is set up.</p>
            </section>`;
    }

    return `${head}${note('Members get each message by email and in-app. Admins and moderators who can vote get the emails too. Staff heads-ups are in-app only.')}
        ${deliveryCard(data)}${upcomingCard(data.upcoming)}${historyCard(data.history)}`;
}

export function initAnaaComms({ panel }) {
    const view = createView(panel, 'communications', 'the communications', build);

    const fieldWrap = (form, name) => form.querySelector(`[data-field="${name}"]`);

    const values = (form) => ({
        daily: form.elements.daily?.value?.trim() ?? '',
        reserved: form.elements.reserved?.value?.trim() ?? '',
        per_run: form.elements.per_run?.value?.trim() ?? '',
    });

    const isDirty = (form) => {
        let baseline = {};
        try { baseline = JSON.parse(form.dataset.mailBaseline || '{}'); } catch (_) {}
        const current = values(form);
        return ['daily', 'reserved', 'per_run'].some((key) => String(current[key]) !== String(baseline[key]));
    };

    const sync = (form) => {
        const dirty = isDirty(form);
        const save = form.querySelector('[data-mail-save]');
        const discard = form.querySelector('[data-mail-discard]');
        if (save) save.disabled = !dirty;
        if (discard) discard.hidden = !dirty;
    };

    const validate = (form) => {
        ['daily', 'reserved', 'per_run'].forEach((name) => clearFieldError(fieldWrap(form, name)));

        const current = values(form);
        const daily = Number(current.daily);
        const reserved = Number(current.reserved);
        const perRun = Number(current.per_run);
        let valid = true;

        if (!/^\d+$/.test(current.daily) || daily < 1 || daily > 100000) {
            setFieldError(fieldWrap(form, 'daily'), 'Enter a daily limit from 1 to 100,000.'); valid = false;
        }
        if (!/^\d+$/.test(current.reserved) || reserved < 0 || reserved >= daily) {
            setFieldError(fieldWrap(form, 'reserved'), 'Enter a reserved amount below the daily limit.'); valid = false;
        }
        if (!/^\d+$/.test(current.per_run) || perRun < 1 || perRun > 1000) {
            setFieldError(fieldWrap(form, 'per_run'), 'Enter a per-run limit from 1 to 1,000.'); valid = false;
        }

        if (!valid) focusFirstError(form);
        return valid;
    };

    panel.addEventListener('input', (event) => {
        const form = event.target.closest('[data-mail-limits-form]');
        if (!form) return;
        const wrap = event.target.closest('[data-field]');
        if (wrap) clearFieldError(wrap);
        sync(form);
    });

    panel.addEventListener('click', (event) => {
        const discard = event.target.closest('[data-mail-discard]');
        if (discard) {
            const form = discard.closest('[data-mail-limits-form]');
            let baseline = {};
            try { baseline = JSON.parse(form.dataset.mailBaseline || '{}'); } catch (_) {}
            Object.entries(baseline).forEach(([key, value]) => {
                if (form.elements[key]) form.elements[key].value = value;
            });
            ['daily', 'reserved', 'per_run'].forEach((name) => clearFieldError(fieldWrap(form, name)));
            sync(form);
            return;
        }

        const reset = event.target.closest('[data-mail-reset]');
        if (!reset) return;

        (async () => {
            reset.disabled = true;
            try {
                const grant = await requestStepUp({
                    scope: 'anaa.mail_limits.reset',
                    title: 'Reset ANAA email limits',
                    summary: 'Verify it’s you to remove the saved limits and restore the server .env defaults.',
                });
                if (grant === null) return;

                const result = await api('/admin/api/anaa/communications/limits', {
                    method: 'DELETE', headers: { 'X-Step-Up-Token': grant },
                });

                if (result.success === false) {
                    notifyError(result.errors?.general || result.message || 'The limits could not be reset.');
                    return;
                }

                await view.show();
                success(`ANAA email limits reset.${securityNoticeText(result)}`);
            } catch (err) {
                notifyError(err?.data?.message || 'The limits could not be reset.');
            } finally {
                reset.disabled = false;
            }
        })();
    });

    panel.addEventListener('submit', async (event) => {
        const form = event.target.closest('[data-mail-limits-form]');
        if (!form) return;
        event.preventDefault();
        if (!isDirty(form) || !validate(form)) return;

        const save = form.querySelector('[data-mail-save]');
        const general = form.querySelector('[data-mail-limits-error]');
        general.hidden = true;
        save.disabled = true;

        try {
            const grant = await requestStepUp({
                scope: 'anaa.mail_limits.update',
                title: 'Change ANAA email limits',
                summary: 'Verify it’s you to change the rolling email allowance and dispatcher batch size.',
            });
            if (grant === null) { sync(form); return; }

            const current = values(form);
            const result = await api('/admin/api/anaa/communications/limits', {
                method: 'PUT',
                body: {
                    daily: Number(current.daily),
                    reserved: Number(current.reserved),
                    per_run: Number(current.per_run),
                },
                headers: { 'X-Step-Up-Token': grant },
            });

            if (result.success === false) {
                if (result.errors) {
                    Object.entries(result.errors).forEach(([name, message]) => {
                        if (name === 'general') {
                            general.textContent = message;
                            general.hidden = false;
                        } else {
                            setFieldError(fieldWrap(form, name), message);
                        }
                    });
                    focusFirstError(form);
                } else {
                    general.textContent = result.message || 'The limits could not be saved.';
                    general.hidden = false;
                }
                sync(form);
                return;
            }

            await view.show();
            success(`ANAA email limits saved.${securityNoticeText(result)}`);
        } catch (err) {
            notifyError(err?.data?.message || 'The limits could not be saved.');
            sync(form);
        } finally {
            save.disabled = false;
            sync(form);
        }
    });

    return { show: view.show };
}