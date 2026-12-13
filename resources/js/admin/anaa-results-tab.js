// resources/js/admin/anaa-results-tab.js
// Review & results, Results tab: the calculated revisions, what blocks each category, keeping or voiding a
// runoff, the admin_selection fallback, confirming the results and publishing the winners. The server owns
// every rule; this presents state and sends actions. Nothing here is optimistic: each action is irreversible
// or has side effects. Vote counts are private to administrators and appear only on this admin page.
import { callApi, protectedCall, failureMessage } from './anaa-request';
import { fmtInstant } from './anaa-ui';
import { setLoading, clearLoading } from '../modules/loading-state';
import { success as toastSuccess } from '../modules/toast';
import {
    h, icon, plural, button, badge, emptyCard, bannerNode, setBanner, reasonField, reasonIsValid, reasonPanel,
    checkRow, radioRow, BTN_PRIMARY, BTN_SECONDARY,
} from './anaa-dom';

const STAGES = {
    voting_open: ['Voting is still running', 'Results can be calculated once voting closes. This tab then shows every revision and what stands between the results and publishing.'],
    calculate: ['The results haven’t been calculated', 'Calculate them from the Voting tab. They then appear here for review.'],
    review: ['The results need attention', 'Resolve the categories marked below, then confirm the results.'],
    confirm: ['Ready to confirm the results', 'Confirming marks this revision as the one you reviewed. Tick every flagged category first. This can’t be undone.'],
    publish: ['The results are confirmed', 'Publishing writes one winner per category and moves the edition to Winners. This can’t be undone.'],
    confirmed_blocked: ['Confirmed, but publishing is blocked', 'Something stands in the way of publishing. See the categories marked below.'],
    published: ['The winners are published', 'The edition is in Winners. The record of the results is below.'],
    archived: ['This edition is archived', 'The edition is closed and its record is final. The check of its frozen snapshot is below.'],
};

const OUTCOME = {
    winner: ['Winner', 'live'], runoff_winner: ['Runoff winner', 'live'], tie: ['Tied for first', 'attention'],
    runoff_tie: ['Tied after the runoff', 'attention'], missing: ['Missing', 'attention'],
};

const METHOD = { votes: 'by votes', runoff: 'by runoff', admin_selection: 'by staff selection' };

const REVISION_REASON = {
    initial: 'First calculation', runoff_closed: 'After the runoffs', runoff_voided: 'After a voided runoff',
    ban_invalidation: 'After a banned member’s votes were removed',
};

const goToTab = (key) => document.getElementById(`awTab-${key}`)?.click();

export function initResultsTab(panel, bootstrap) {
    if (!panel) return;
    const edition = bootstrap?.edition ?? null;
    const state = { readiness: null, results: null, revisions: [], runoffs: [], winners: null, archive: null, error: '', busy: false };
    let bannerEl = null;
    const base = () => `/editions/${edition.id}`;

    const showBanner = (message) => {
        state.error = message;
        if (bannerEl) setBanner(bannerEl, message);
    };

    // Joins the server's specific messages, naming the category a keyed message belongs to.
    function errorText(out) {
        const errors = out.body?.errors && typeof out.body.errors === 'object' ? Object.entries(out.body.errors) : [];
        const names = new Map((state.readiness?.categories ?? []).map((c) => [c.slug, c.category.name]));
        const lines = errors.filter(([, m]) => typeof m === 'string').map(([key, m]) => (names.has(key) ? `${names.get(key)}: ${m}` : m));

        return lines.length > 0 ? [...new Set(lines)].join(' ') : failureMessage(out);
    }

    // ---------------- Loading ----------------
    function fail(result) {
        state.readiness = null;
        state.error = failureMessage(result);
        render();
    }

    async function load() {
        state.error = '';
        panel.replaceChildren(h('p', 'akd-aw-note', 'Loading the results…'));
        const readiness = await callApi(`${base()}/readiness`);

        if (!readiness.ok) return fail(readiness);
        state.readiness = readiness.body;
        state.results = null;
        state.revisions = [];
        state.runoffs = [];
        state.winners = null;
        state.archive = null;
        const phase = readiness.body.phase;

        if (['voting', 'winners', 'archived'].includes(phase)) {
            const calls = [callApi(`${base()}/results`), callApi(`${base()}/runoffs`)];
            if (phase !== 'voting') calls.push(callApi(`${base()}/winners`));
            const [results, runoffs, winners] = await Promise.all(calls);

            for (const out of [results, runoffs, winners]) {
                if (out && !out.ok) return fail(out);
            }

            state.results = results.body.current ?? null;
            state.revisions = results.body.revisions ?? [];
            state.runoffs = runoffs.body.runoffs ?? [];
            state.winners = winners ? winners.body : null;
        }

        if (['winners', 'archived'].includes(phase)) state.archive = await callApi(`${base()}/archive`);
        render();
        return undefined;
    }

    // ---------------- Stage ----------------
    function stageOf() {
        const r = state.readiness;
        if (['coming_soon', 'nominations'].includes(r.phase)) return 'not_started';
        if (r.phase === 'archived') return 'archived';
        if (r.phase === 'winners') return 'published';
        if (!r.voting_closed) return 'voting_open';
        if (r.revision === null) return 'calculate';
        if (r.can_publish) return 'publish';
        if (r.confirmed) return 'confirmed_blocked';
        return r.can_confirm ? 'confirm' : 'review';
    }

    // ---------------- Actions ----------------
    // A protected action with a reason: check it, ask for step-up, send, reload.
    async function runProtected({ field, banner, submit, scope, title, summary, path, body = {}, done }) {
        if (state.busy) return;
        setBanner(banner, '');
        if (!reasonIsValid(field)) { field.area.focus(); return; }
        const reason = field.area.value.trim(); // read before any loading state touches the form
        state.busy = true;

        try {
            const out = await protectedCall({
                scope, title, summary, path: `${base()}${path}`, body: { ...body, reason },
                onSending: () => setLoading(submit, 'Working…'),
            });

            if (out.cancelled) return;

            if (!out.ok) {
                setBanner(banner, errorText(out));
                return;
            }

            toastSuccess(`${done}${out.notice}`);
            await load();
        } finally {
            clearLoading(submit);
            state.busy = false;
        }
    }

    // A protected action without a reason (confirm a selection, confirm the results, publish).
    async function runPlainProtected({ trigger, target, scope, title, summary, path, body, done, busyLabel }) {
        if (state.busy) return;
        target('');
        state.busy = true;

        try {
            const out = await protectedCall({
                scope, title, summary, path: `${base()}${path}`, body, onSending: () => setLoading(trigger, busyLabel),
            });

            if (out.cancelled) return;

            if (!out.ok) {
                target(errorText(out));
                return;
            }

            toastSuccess(`${done}${out.notice}`);
            await load();
        } finally {
            clearLoading(trigger);
            state.busy = false;
        }
    }

    async function recordFallback(slug, form, banner, submit) {
        if (state.busy) return;
        setBanner(banner, '');
        const chosen = form.radios.find((r) => r.input.checked);

        if (!chosen) { setBanner(banner, 'Choose one of the tied nominees.'); return; }
        if (!reasonIsValid(form.reason)) { form.reason.area.focus(); return; }
        const body = {
            category: slug, nominee: Number(chosen.input.value), reason: form.reason.area.value.trim(),
            revision: state.readiness.revision,
        };
        state.busy = true;
        setLoading(submit, 'Recording…');

        try {
            const out = await callApi(`${base()}/fallback`, { method: 'POST', body });

            if (!out.ok) {
                setBanner(banner, errorText(out));
                return;
            }

            toastSuccess('Selection recorded. Confirm it to finish.');
            await load();
        } finally {
            clearLoading(submit);
            state.busy = false;
        }
    }

    // ---------------- Rendering: blocks ----------------
    function statusCard(stage) {
        const r = state.readiness;
        const [title, text] = STAGES[stage];
        const attention = ['review', 'confirm', 'publish', 'confirmed_blocked'].includes(stage);
        const card = h('section', `akd-aw-card akd-aw-next akd-aw-rvstatus${attention ? ' akd-aw-next--attention' : ''}${['published', 'archived'].includes(stage) ? ' akd-aw-next--done' : ''}`);
        card.append(
            h('p', 'akd-aw-eyebrow', `Results · ${edition.award_year}${r.revision ? ` · revision ${r.revision}` : ''}`),
            h('h2', 'akd-aw-card__title', title),
            h('p', 'akd-aw-card__text', text),
        );

        const facts = [];
        const blocked = r.categories.filter((c) => c.blocker).length;
        if (stage === 'review' || stage === 'confirmed_blocked') facts.push(`${blocked} of ${plural(r.categories.length, 'category', 'categories')} need attention`);
        if (r.confirmed && fmtInstant(state.results?.confirmed_at)) facts.push(`Revision ${r.revision} confirmed ${fmtInstant(state.results.confirmed_at)}`);
        if (facts.length > 0) card.append(h('p', 'akd-aw-note', facts.join(' · ')));
        bannerEl = bannerNode();
        setBanner(bannerEl, state.error);
        card.append(bannerEl);
        const actions = h('div', 'akd-aw-actions');

        if (stage === 'calculate') actions.append(button('Go to Voting', BTN_PRIMARY, () => goToTab('voting')));
        if (stage === 'voting_open') actions.append(button('Refresh', BTN_SECONDARY, () => load()));

        if (stage === 'confirm') {
            const checks = [];

            if (r.flagged.length > 0) {
                card.append(h('p', 'akd-aw-note', 'These categories are flagged. Tick each one once you have reviewed it.'));
                const list = h('div', 'akd-aw-rvchoices');

                r.flagged.forEach((slug) => {
                    const cat = r.categories.find((c) => c.slug === slug);
                    const row = checkRow(`${cat?.category.name ?? slug}${cat?.review_note ? `: ${cat.review_note}` : ''}`, `ack-${slug}`);
                    checks.push(row);
                    list.append(row.label);
                });
                card.append(list);
            }

            const trigger = button(`Confirm revision ${r.revision}`, BTN_PRIMARY, () => runPlainProtected({
                trigger, target: showBanner, scope: 'anaa.results.confirm', title: 'Confirm the results',
                summary: `Verify it’s you to confirm revision ${r.revision}. This can’t be undone.`,
                path: '/results/confirm', body: { revision: r.revision, acknowledge: [...r.flagged] },
                done: 'Results confirmed.', busyLabel: 'Confirming…',
            }));
            trigger.disabled = checks.length > 0;
            checks.forEach((row) => row.input.addEventListener('change', () => {
                trigger.disabled = !checks.every((c) => c.input.checked);
            }));
            actions.append(trigger);
        }

        if (stage === 'publish') {
            const list = h('ul', 'akd-aw-cands');

            r.categories.forEach((c) => {
                if (!c.winner) return;
                const row = h('li', 'akd-aw-cand akd-aw-rvrow');
                const main = h('div', 'akd-aw-cand__main');
                main.append(h('span', 'akd-aw-cand__title', c.winner.title ?? ''), h('p', 'akd-aw-cand__sub', c.category.name));
                const flags = h('div', 'akd-aw-rvrow__flags');
                flags.append(badge(METHOD[c.winner.method] ?? c.winner.method ?? '', c.winner.method === 'admin_selection' ? 'attention' : ''));
                row.append(main, flags);
                list.append(row);
            });
            card.append(list);
            const trigger = button('Publish the winners', BTN_PRIMARY, () => runPlainProtected({
                trigger, target: showBanner, scope: 'anaa.winners.publish', title: 'Publish the winners',
                summary: `Verify it’s you to publish ${plural(r.categories.length, 'winner')}. The edition moves to Winners and this can’t be undone.`,
                path: '/winners/publish', body: { revision: r.revision }, done: 'Winners published.', busyLabel: 'Publishing…',
            }));
            actions.append(trigger);
        }

        if (actions.childElementCount > 0) card.append(actions);

        return card;
    }

    function revisionsCard() {
        const card = h('section', 'akd-aw-card');
        const head = h('div', 'akd-aw-card__head');
        head.append(h('h2', 'akd-aw-card__title', 'Revisions'));
        const list = h('ul', 'akd-aw-history');

        [...state.revisions].sort((a, b) => b.revision - a.revision).forEach((rev) => {
            const row = h('li', 'akd-aw-history__row');
            row.append(
                h('span', 'akd-aw-history__year', `#${rev.revision}`),
                h('span', 'akd-aw-history__phase', `${REVISION_REASON[rev.reason] ?? rev.reason} · ${fmtInstant(rev.created_at)}`),
            );
            if (rev.confirmed_at) row.append(badge('Confirmed', 'done'));
            list.append(row);
        });
        card.append(head, list, h('p', 'akd-aw-note', 'Every recalculation adds a new revision. Earlier ones are never changed. Vote counts here are private to administrators.'));

        return card;
    }

    function nomineeRows(nominees) {
        const list = h('ul', 'akd-aw-cands');

        nominees.forEach((n) => {
            const row = h('li', 'akd-aw-cand akd-aw-rvrow');
            const main = h('div', 'akd-aw-cand__main');
            main.append(h('span', 'akd-aw-cand__title', n.title));
            const stats = h('div', 'akd-aw-rvrow__stats');
            stats.append(h('span', 'akd-aw-pill', plural(n.votes, 'vote')), h('span', 'akd-aw-pill', `${n.percent}%`),
                h('span', 'akd-aw-pill', plural(n.distinct_voters, 'member')));
            if (n.rank === 1 && n.margin !== null) stats.append(h('span', 'akd-aw-pill', `margin ${n.margin}`));
            row.append(h('span', 'akd-aw-rvrow__rank', `#${n.rank}`), main, stats);
            list.append(row);
        });

        return list;
    }

    function reviewBlock(c, runoff) {
        const slug = c.category.slug;
        const block = h('div', 'akd-aw-section akd-aw-section--inset');
        block.append(
            h('h4', 'akd-aw-section__title', 'This runoff needs a decision'),
            h('p', 'akd-aw-section__text', 'Keeping it leaves its votes in the result. Voiding it recalculates this category from the original votes alone. Runoff votes are always preserved as a record.'),
        );
        if (runoff.review_note) block.append(h('p', 'akd-aw-section__text', runoff.review_note));
        const revision = state.readiness.revision;
        const decide = (decision, label, verb) => reasonPanel({
            id: `aw${decision}-${slug}`,
            toggleLabel: label,
            heading: label,
            text: 'You will be asked for your password or an emailed code.',
            hint: 'Give the reason for this decision.',
            submitLabel: label,
            onSubmit: (field, banner, submit) => runProtected({
                field, banner, submit, scope: 'anaa.runoffs.review', title: label,
                summary: `Verify it’s you to ${verb}. ${decision === 'void' ? 'New results are calculated from the original votes.' : 'The runoff stays in the results.'}`,
                path: '/runoffs/review', body: { category: slug, decision, revision },
                done: decision === 'void' ? 'Runoff voided.' : 'Runoff kept.',
            }),
        });
        const keep = decide('keep', 'Keep the runoff', 'keep this runoff after review');
        const actions = h('div', 'akd-aw-actions');
        actions.append(keep.toggle);
        const sections = [keep.section];

        if (!state.readiness.can_void) {
            block.append(h('p', 'akd-aw-note', 'Only administrators can void a runoff.'));
        } else if (c.nominees.filter((n) => n.rank === 1).length === 1) {
            const voidIt = decide('void', 'Void the runoff', 'void this runoff');
            actions.append(voidIt.toggle);
            sections.push(voidIt.section);
        } else {
            block.append(h('p', 'akd-aw-note', 'A runoff can only be voided when the original results show a single leader.'));
        }

        block.append(actions, ...sections);

        return block;
    }

    function fallbackBlock(c, ready) {
        const slug = c.category.slug;
        const block = h('div', 'akd-aw-section akd-aw-section--inset');
        block.append(
            h('h4', 'akd-aw-section__title', 'Winner selection'),
            h('p', 'akd-aw-section__text', 'This category is still tied after its runoff. A staff member chooses the winner from the tied nominees and gives a reason. Recording the choice is audited. Confirming it needs your password or an emailed code.'),
        );

        const banner = bannerNode();
        const form = { radios: [], reason: reasonField(`awfb-${slug}`, 'Reason for the selection', 'Explain why this nominee was chosen.') };
        const set = h('fieldset', 'akd-aw-fieldset');
        set.append(h('legend', 'akd-admin-field__label', 'Tied nominees'));
        const group = h('div', 'akd-aw-radios');

        ready.tied.forEach((n) => {
            const row = radioRow(n.title ?? '', `fallback-${slug}`, n.id);
            form.radios.push(row);
            group.append(row.label);
        });

        set.append(group);
        const submit = button('Record selection', BTN_PRIMARY, () => recordFallback(slug, form, banner, submit));
        const entry = h('div', 'akd-aw-rvstack');
        entry.append(set, form.reason.node, banner, submit);

        if (ready.fallback === 'recorded' && ready.selection) {
            block.append(h('p', 'akd-aw-section__text', `Selection recorded: ${ready.selection.title ?? ''}. Reason: ${ready.selection.reason}`));
            const confirmBanner = bannerNode();
            const confirmBtn = button('Confirm this selection', BTN_PRIMARY, () => runPlainProtected({
                trigger: confirmBtn, target: (m) => setBanner(confirmBanner, m), scope: 'anaa.fallback.confirm',
                title: 'Confirm a winner selection', summary: 'Verify it’s you to confirm this winner selection. This can’t be undone.',
                path: '/fallback/confirm', body: { category: slug, revision: state.readiness.revision },
                done: 'Selection confirmed.', busyLabel: 'Confirming…',
            }));
            const change = button('Choose a different nominee', BTN_SECONDARY, () => { entry.hidden = !entry.hidden; });
            entry.hidden = true;
            const actions = h('div', 'akd-aw-actions');
            actions.append(confirmBtn, change);
            block.append(confirmBanner, actions, entry);
        } else {
            block.append(entry);
        }

        return block;
    }

    function categoryCard(c, ready, runoff) {
        const confirmed = state.readiness.confirmed;
        const voting = state.readiness.phase === 'voting';
        const card = h('section', 'akd-aw-card');
        const head = h('div', 'akd-aw-card__head akd-aw-rvhead');
        head.append(h('h3', 'akd-aw-card__title', c.category.name));
        const badges = h('div', 'akd-aw-rvbadges');
        const [label, tone] = OUTCOME[c.outcome] ?? [c.outcome, ''];
        badges.append(badge(label, tone));
        if (c.needs_review) badges.append(badge('Flagged', 'attention'));
        head.append(badges);
        card.append(head);
        const body = h('div', 'akd-aw-rvstack');
        body.append(h('p', 'akd-aw-note', `${plural(c.total_votes, 'vote')} from ${plural(c.distinct_voters, 'member')}`));
        if (c.needs_review && c.review_note) body.append(h('p', 'akd-aw-note', `Flag: ${c.review_note}`));
        body.append(nomineeRows(c.nominees));

        if (Array.isArray(c.runoff) && c.runoff.length > 0) {
            body.append(h('p', 'akd-aw-note', 'Runoff'), nomineeRows(c.runoff));
        }

        if (ready?.winner) body.append(h('p', 'akd-aw-note', `Winner: ${ready.winner.title ?? ''} (${METHOD[ready.winner.method] ?? ready.winner.method})`));

        if (ready?.blocker) {
            const note = h('p', 'akd-aw-note');
            note.append(icon('triangle-exclamation'), ` Needs attention: ${ready.blocker}`);
            body.append(note);
        }

        if (voting && !confirmed && runoff && runoff.decision !== 'voided'
            && (runoff.needs_review || (c.needs_review && runoff.decision !== 'kept'))) {
            body.append(reviewBlock(c, runoff));
        }

        if (voting && !confirmed && ready && ['none', 'recorded'].includes(ready.fallback)) body.append(fallbackBlock(c, ready));
        card.append(body);

        return card;
    }

    // ---------------- Rendering: archive ----------------
    function problemList(lines) {
        const list = h('ul', 'akd-aw-checklist akd-aw-checklist--wrap');

        lines.forEach((line) => {
            const row = h('li', 'is-fail');
            row.append(icon('triangle-exclamation'), h('span', '', line));
            list.append(row);
        });

        return list;
    }

    // What the frozen snapshot of an archived edition looks like right now.
    function snapshotNodes(snapshot) {
        if (snapshot?.state === 'ok' && snapshot.missing_images.length === 0) {
            return [badge('Verified', 'done'), h('p', 'akd-aw-card__text', 'The snapshot matches its checksum and every archived image is in place.')];
        }

        if (snapshot?.state === 'ok') {
            return [
                badge('Images missing', 'attention'),
                h('p', 'akd-aw-card__text', 'The snapshot is intact, but these archived images are missing or have changed. Restore them from a backup.'),
                problemList(snapshot.missing_images),
            ];
        }

        const warning = bannerNode();
        setBanner(warning, snapshot?.state === 'damaged'
            ? 'The snapshot failed verification, so this edition is hidden from members. It is never rebuilt from the live records. Check the error log and your database backups.'
            : 'This archived edition has no snapshot, so members can’t see it. Check your database backups.');

        return [warning];
    }

    function readinessNodes(info) {
        const nodes = [h('p', 'akd-aw-card__text', 'Archiving saves the permanent record of the winners and nominees, copies their images and ends this edition. It can’t be undone.')];
        const campaign = {
            missing: 'The winners email hasn’t been queued yet. Archiving queues it.',
            exists: 'The winners email is already queued or sent. Archiving leaves it as it is.',
            stale: 'The winners email was skipped because it was more than 24 hours late. Archiving queues it now.',
            skipped: 'The winners email was skipped for another reason, so archiving leaves it as it is.',
        }[info.campaign];
        if (campaign) nodes.push(h('p', 'akd-aw-note', campaign));

        if (info.problems.length > 0) {
            nodes.push(h('p', 'akd-aw-note', 'Fix these before archiving:'), problemList(info.problems));
        } else {
            nodes.push(h('p', 'akd-aw-note', `${plural(info.images, 'image')} will be saved to the archive.`));
        }

        if (!info.can_manage) {
            nodes.push(h('p', 'akd-aw-note', 'Only administrators can archive an edition.'));
            return nodes;
        }

        const banner = bannerNode();
        const trigger = button('Archive edition', BTN_PRIMARY, () => runPlainProtected({
            trigger, target: (message) => setBanner(banner, message), scope: 'anaa.edition.archive',
            title: 'Archive the edition',
            summary: `Verify it’s you to archive the ${edition.award_year} edition. This can’t be undone.`,
            path: '/archive', body: {}, done: 'Edition archived.', busyLabel: 'Archiving…',
        }));
        trigger.disabled = !info.can_archive;
        const actions = h('div', 'akd-aw-actions');
        actions.append(trigger, button('Check again', BTN_SECONDARY, () => { if (!state.busy) load(); }));
        nodes.push(banner, actions);

        return nodes;
    }

    function archiveCard() {
        const archived = state.readiness.phase === 'archived';
        const card = h('section', 'akd-aw-card');
        const head = h('div', 'akd-aw-card__head');
        head.append(h('h2', 'akd-aw-card__title', archived ? 'Archive record' : 'Archive this edition'));
        const body = h('div', 'akd-aw-rvstack');
        const result = state.archive;

        if (!result?.ok) {
            const actions = h('div', 'akd-aw-actions');
            actions.append(button('Try again', BTN_SECONDARY, () => { if (!state.busy) load(); }));
            body.append(h('p', 'akd-aw-note', result ? failureMessage(result) : 'The archive check couldn’t be loaded.'), actions);
        } else if (archived) {
            const wrap = h('div');
            const [first, ...rest] = snapshotNodes(result.body.snapshot);
            wrap.append(first);
            body.append(wrap, ...rest);
        } else {
            body.append(...readinessNodes(result.body));
        }

        card.append(head, body);

        return card;
    }

    function winnersCard() {
        const card = h('section', 'akd-aw-card');
        const head = h('div', 'akd-aw-card__head');
        head.append(h('h2', 'akd-aw-card__title', 'Published winners'));
        const list = h('ul', 'akd-aw-cands');

        (state.winners?.winners ?? []).forEach((w) => {
            const row = h('li', 'akd-aw-cand akd-aw-rvrow');
            const thumb = h('span', 'akd-aw-cand__thumb');

            if (w.nominee.image_url) {
                const img = h('img');
                img.src = w.nominee.image_url;
                img.alt = '';
                img.loading = 'lazy';
                thumb.append(img);
            } else {
                thumb.append(icon('image'));
            }

            const main = h('div', 'akd-aw-cand__main');
            main.append(h('span', 'akd-aw-cand__title', w.nominee.title));
            main.append(h('p', 'akd-aw-cand__sub', w.nominee.parent_title ? `${w.category.name} · ${w.nominee.parent_title}` : w.category.name));
            const flags = h('div', 'akd-aw-rvrow__flags');
            flags.append(badge(METHOD[w.method] ?? w.method));
            row.append(thumb, main, flags);
            list.append(row);
        });
        card.append(head, list);

        return card;
    }

    function render() {
        bannerEl = null;

        if (bootstrap?.loadError) {
            panel.replaceChildren(emptyCard('triangle-exclamation', 'The results couldn’t be loaded', 'Reload the page to try again.'));
            return;
        }

        if (!edition) {
            const link = h('a', BTN_SECONDARY, 'Open Setup');
            link.href = '/admin/awards/anaa/setup';
            panel.replaceChildren(emptyCard('calendar-xmark', 'There is no active edition', 'Create and activate an edition in Setup first.', link));
            return;
        }

        if (!state.readiness) {
            const retry = button('Try again', BTN_SECONDARY, () => load());
            panel.replaceChildren(emptyCard('triangle-exclamation', 'The results couldn’t be loaded', state.error || 'Please try again.', retry));
            return;
        }

        const stage = stageOf();

        if (stage === 'not_started') {
            panel.replaceChildren(emptyCard('chart-simple', 'Results come after voting',
                'Once voting has closed and the results are calculated, they appear here for review.'));
            return;
        }

        const nodes = [statusCard(stage)];
        if (['published', 'archived'].includes(stage)) {
            nodes.push(archiveCard());
            if (state.winners?.winners?.length > 0) nodes.push(winnersCard());
        }

        if (state.results) {
            nodes.push(revisionsCard());
            const ready = new Map(state.readiness.categories.map((c) => [c.slug, c]));
            const runoffs = new Map(state.runoffs.map((r) => [r.category.slug, r]));
            state.results.categories.forEach((c) => nodes.push(categoryCard(c, ready.get(c.category.slug), runoffs.get(c.category.slug))));
        }

        panel.replaceChildren(...nodes);
    }

    // Loads when the tab is shown (and again on every later visit), so it is never stale after an action elsewhere.
    panel.addEventListener('aw:show', () => { if (edition && !bootstrap?.loadError && !state.busy) load(); });
    if (!edition || bootstrap?.loadError) render();
}