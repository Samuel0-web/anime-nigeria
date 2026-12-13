// resources/js/admin/anaa-history.js
// Anime Awards > Overview > Phases and Winners & history. Both are read-only. The vote totals of past editions
// are only ever in the payload for an administrator (HistoryService); this just draws what it is given.

import { api } from '../modules/api';
import { esc, fmtInstant, note } from './anaa-ui';

const API = '/admin/api/anaa';
const PHASES = { coming_soon: 'Coming soon', nominations: 'Nominations', voting: 'Voting', winners: 'Winners', archived: 'Archived' };
const OUTCOMES = { winner: 'Single leader', tie: 'Tied for first', runoff_pending: 'Runoff pending', runoff_winner: 'Runoff winner', runoff_tie: 'Runoff tie' };
const plural = (count, one, many = `${one}s`) => `${count} ${count === 1 ? one : many}`;

const thumb = (url) => (url
    ? `<img src="${esc(url)}" alt="" loading="lazy" decoding="async">`
    : '<i class="fa-regular fa-image" aria-hidden="true"></i>');

const loadingCard = (what) => `<section class="akd-aw-card akd-aw-empty"><p class="akd-aw-empty__text">Loading ${what}...</p></section>`;

const errorCard = (what) => `
    <section class="akd-aw-card akd-aw-empty" role="alert">
        <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-circle-exclamation"></i></span>
        <h2 class="akd-aw-empty__title">Couldn't load ${what}</h2>
        <p class="akd-aw-empty__text">Check your connection and try again.</p>
        <button type="button" class="akd-admin-btn" data-view-retry>Try again</button>
    </section>`;

// One panel: fetches on show (so it is never stale), draws with build(data), retries on request.
export function createView(panel, path, what, build) {
    const state = { data: null, error: false, seq: 0 };

    function render() {
        if (state.error) panel.innerHTML = errorCard(what);
        else if (!state.data) panel.innerHTML = loadingCard(what);
        else panel.innerHTML = build(state.data);
    }

    async function load() {
        const token = ++state.seq;
        state.error = false;
        if (!state.data) render();

        try {
            const result = await api(`${API}/${path}`);
            if (token !== state.seq) return;
            if (result.success === false) throw new Error(result.message || 'Request failed');
            state.data = result;
        } catch (err) {
            if (token !== state.seq) return;
            state.error = true;
        }

        render();
    }

    panel.addEventListener('click', (event) => {
        if (!event.target.closest('[data-view-retry]')) return;
        state.error = false;
        load();
    });

    return { show: load };
}

// -----------------------------------------------------------------------------
// Phases
// -----------------------------------------------------------------------------
function phasesHtml(data) {
    const groups = data.editions.map((edition) => `
        <section class="akd-aw-card">
            <div class="akd-aw-card__head">
                <h2 class="akd-aw-card__title">${esc(edition.year)} edition</h2>
                <div class="akd-aw-head__badges">
                    <span class="akd-aw-badge">${esc(PHASES[edition.phase] || edition.phase)}</span>
                    ${edition.active ? '<span class="akd-aw-pill">Active</span>' : ''}
                </div>
            </div>
            ${edition.transitions.length ? `
                <ul class="akd-aw-history">
                    ${edition.transitions.map((t) => `
                        <li class="akd-aw-history__row">
                            <span class="akd-aw-history__phase">
                                ${esc(PHASES[t.from] || t.from)} <i class="fa-solid fa-arrow-right" aria-hidden="true"></i> ${esc(PHASES[t.to] || t.to)}
                            </span>
                            <span class="akd-aw-history__phase">${t.actor ? `by ${esc(t.actor)}` : 'by the system'}</span>
                            <span class="akd-aw-history__when">${esc(fmtInstant(t.at))}</span>
                        </li>`).join('')}
                </ul>` : '<p class="akd-aw-section__text">No phase changes have been recorded for this edition.</p>'}
        </section>`).join('');

    return `
        <div class="akd-aw-head">
            <div>
                <h2 class="akd-aw-head__title">Phases</h2>
                <p class="akd-aw-head__meta">A record of every phase change. Phases only move through the actions in Setup and Review &amp; results. Times are UTC.</p>
            </div>
            ${data.audit_url ? `
                <a class="akd-admin-btn" href="${esc(data.audit_url)}">
                    <i class="fa-solid fa-clipboard-list" aria-hidden="true"></i> Open the audit log
                </a>` : ''}
        </div>
        ${groups || '<section class="akd-aw-card akd-aw-empty"><h2 class="akd-aw-empty__title">No editions yet</h2></section>'}`;
}

// -----------------------------------------------------------------------------
// Winners & history
// -----------------------------------------------------------------------------
function nomineeList(list, leader) {
    return `
        <ul class="akd-aw-cands">
            ${list.map((n) => `
                <li class="akd-aw-cand">
                    <span class="akd-aw-rvrow__rank">${esc(n.rank)}</span>
                    <div class="akd-aw-cand__main">
                        <span class="akd-aw-cand__title">${esc(n.title)}</span>
                        <p class="akd-aw-cand__sub">${esc(plural(n.votes, 'vote'))} · ${esc(n.percent)}% · ${esc(plural(n.distinct_voters, 'voter'))}</p>
                    </div>
                    ${n.id === leader ? '<span class="akd-aw-badge akd-aw-badge--done">Leader</span>' : ''}
                </li>`).join('')}
        </ul>`;
}

function totalsHtml(totals) {
    return `
        <section class="akd-aw-section akd-aw-section--inset">
            <h3 class="akd-aw-section__title">Vote totals</h3>
            <p class="akd-aw-section__text">From results revision ${esc(totals.revision ?? '')}, the one the winners were published from. Administrators only.</p>
            ${totals.categories.map((c) => `
                <details class="akd-aw-slcat">
                    <summary>
                        <i class="fa-solid fa-chevron-right akd-aw-slcat__chevron" aria-hidden="true"></i>
                        <span class="akd-aw-slcat__name">${esc(c.category.name)}</span>
                        <span class="akd-aw-slcat__type">${esc(OUTCOMES[c.outcome] || c.outcome)}</span>
                        <span class="akd-aw-badge">${esc(plural(c.total_votes, 'vote'))} · ${esc(plural(c.distinct_voters, 'voter'))}</span>
                    </summary>
                    <div class="akd-aw-slcat__body">
                        ${nomineeList(c.nominees, c.leader)}
                        ${c.runoff ? `<p class="akd-aw-section__text"><strong>Runoff</strong></p>${nomineeList(c.runoff, c.leader)}` : ''}
                    </div>
                </details>`).join('')}
        </section>`;
}

// The frozen snapshot of an archived edition. Only an administrator's payload carries `snapshot`.
const archiveIsSound = (snapshot) => snapshot.state === 'ok' && snapshot.missing_images.length === 0;

function archiveBadge(snapshot) {
    if (!snapshot) return '';

    return archiveIsSound(snapshot)
        ? '<span class="akd-aw-badge akd-aw-badge--done">Archive verified</span>'
        : '<span class="akd-aw-badge akd-aw-badge--attention">Archive problem</span>';
}

function archiveWarning(snapshot) {
    if (!snapshot || archiveIsSound(snapshot)) return '';
    const [title, text] = {
        ok: ['Archived images are missing or changed', 'The snapshot itself is intact. Restore these files from a backup.'],
        damaged: ['This edition is hidden from members', 'Its snapshot failed verification and is never rebuilt from the live records. Check the error log and your database backups.'],
        missing: ['This edition has no snapshot', 'Members can’t see it. Check your database backups.'],
    }[snapshot.state];
    const files = snapshot.missing_images.length ? `
        <ul class="akd-aw-checklist akd-aw-checklist--wrap">
            ${snapshot.missing_images.map((path) => `
                <li class="is-fail"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><span>${esc(path)}</span></li>`).join('')}
        </ul>` : '';

    return `
        <div class="akd-aw-archivewarn">
            <div class="akd-aw-banner" role="alert">
                <i class="fa-solid fa-triangle-exclamation akd-aw-banner__icon" aria-hidden="true"></i>
                <div>
                    <p class="akd-aw-banner__title">${title}</p>
                    <p class="akd-aw-banner__text">${text}</p>
                </div>
            </div>
            ${files}
        </div>`;
}

function winnersHtml(data) {
    const cards = data.items.map((item) => `
        <section class="akd-aw-card">
            <div class="akd-aw-card__head">
                <h2 class="akd-aw-card__title">${esc(item.year)} winners</h2>
                <div class="akd-aw-head__badges">
                    <span class="akd-aw-pill">Published ${esc(fmtInstant(item.published_at))}</span>
                    ${item.active ? '<span class="akd-aw-pill">Current edition</span>' : ''}
                    ${archiveBadge(item.snapshot)}
                </div>
            </div>
            ${archiveWarning(item.snapshot)}
            <ul class="akd-aw-cands">
                ${item.winners.map((w) => `
                    <li class="akd-aw-cand">
                        <span class="akd-aw-cand__thumb">${thumb(w.image_url)}</span>
                        <div class="akd-aw-cand__main">
                            <span class="akd-aw-cand__title">${esc(w.title)}</span>
                            <p class="akd-aw-cand__sub">${esc([w.category, w.parent_title].filter(Boolean).join(' · '))}</p>
                        </div>
                    </li>`).join('')}
            </ul>
            ${item.totals ? totalsHtml(item.totals) : ''}
        </section>`).join('');

    return `
        <div class="akd-aw-head">
            <div>
                <h2 class="akd-aw-head__title">Winners &amp; history</h2>
                <p class="akd-aw-head__meta">The published winners of every edition.</p>
            </div>
        </div>
        ${data.can_view_totals ? '' : note('Vote totals for past editions are visible to administrators only.')}
        ${cards || `
            <section class="akd-aw-card akd-aw-empty">
                <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-trophy"></i></span>
                <h2 class="akd-aw-empty__title">No winners published yet</h2>
                <p class="akd-aw-empty__text">Published winners appear here, and past editions stay here as history.</p>
            </section>`}`;
}

export function initAnaaHistory({ phases, winners }) {
    const phasesView = createView(phases, 'phases', 'the phase history', phasesHtml);
    const winnersView = createView(winners, 'history', 'the winners', winnersHtml);
    return { showPhases: phasesView.show, showWinners: winnersView.show };
}