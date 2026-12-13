// resources/js/admin/anaa-comms.js
// Anime Awards > Overview > Communications. Read-only: what the dispatcher has done for the active edition,
// the email budget, and what is scheduled next. Nothing here sends a message.

import { createView } from './anaa-history';
import { esc, fmtInstant, note } from './anaa-ui';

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
                and ${esc(m.per_run)} per run (set in the server's .env). Emails over the budget wait and go out as it frees up.
                Nothing is discarded because of the limit.
            </p>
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
                    Read-only: nothing here sends a message. The dispatcher runs every minute.</p>
            </div>
        </div>`;

    if (!data.edition) {
        return `${head}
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
    return { show: view.show };
}