// resources/js/admin/anaa-voting.js
// Review & results, Voting tab: the voting period and its totals, closing voting early, calculating the
// results, and the runoffs (start, close early, close all). Keeping or voiding a runoff, the fallback selection,
// confirming and publishing belong to the Results tab. The server owns every rule; this presents state and sends
// actions. Nothing here is optimistic: each action is irreversible or has side effects.
import { callApi, protectedCall, failureMessage } from './anaa-request';
import { fmtDay, fmtInstant } from './anaa-ui';
import { setLoading, clearLoading } from '../modules/loading-state';
import { success as toastSuccess } from '../modules/toast';
import {
    h, plural, button, badge, emptyCard, bannerNode, setBanner, reasonPanel, reasonIsValid, BTN_PRIMARY, BTN_SECONDARY,
} from './anaa-dom';

const STAGES = {
    not_started: ['Voting hasn’t started', 'Voting opens after the official nominees are confirmed and voting is started from the Nominations tab.'],
    finished: ['Voting is finished', 'The winners have been published. The record is in the Results tab.'],
    no_window: ['There is no voting period', 'Save a voting period in Setup, under Periods.'],
    scheduled: ['Voting opens soon', 'Members can vote once the period opens.'],
    open: ['Voting is open', 'Vote totals update as members vote. Each nominee’s count stays hidden until voting closes.'],
    calculate: ['Voting has closed', 'Calculate the results to see the outcome of every category.'],
    ties: ['Some categories are tied', 'Start a runoff for the tied categories below, or review them in the Results tab.'],
    runoffs_open: ['Runoffs are running', 'The results can be recalculated once every runoff has closed.'],
    recalculate: ['Runoffs have closed', 'Calculate the results again so they include the runoff votes.'],
    review: ['Results are ready for review', 'Check the revisions, handle any flags and confirm the results in the Results tab.'],
    unknown: ['Voting is in a state this page can’t describe', 'Reload the page. If this stays, check the voting period in Setup.'],
};

const RUNOFF_LABEL = { scheduled: 'Opens soon', active: 'Open', closed: 'Closed', voided: 'Voided' };
const SCOPE_LABEL = { all_members: 'All members can vote', original_voters: 'Only members who voted in the category' };
const goToTab = (key) => document.getElementById(`awTab-${key}`)?.click();

export function initVoting(panel, bootstrap) {
    if (!panel) return;
    const edition = bootstrap?.edition ?? null;
    const state = { voting: null, results: null, runoffs: [], error: '', busy: false };
    let bannerEl = null;

    const showBanner = (message) => {
        state.error = message;
        if (bannerEl) setBanner(bannerEl, message);
    };

    // ---------------- Derived ----------------
    const runoffState = (r) => (r.decision === 'voided' ? 'voided' : r.window.period);
    const openRunoffs = () => state.runoffs.filter((r) => runoffState(r) === 'active');

    // Tied for first with no runoff yet (a category that had its runoff voided is not offered another).
    function tiedWithoutRunoff() {
        if (!state.results || state.results.confirmed) return [];
        const have = new Set(state.runoffs.map((r) => r.category.id));
        return state.results.categories.filter((c) => c.outcome === 'tie' && !have.has(c.category.id));
    }

    // Mirrors the server: the latest revision is stale once a live runoff has closed but is not yet in it.
    function needsRecalculation() {
        const live = state.runoffs.filter((r) => r.decision !== 'voided');
        if (!state.results || live.length === 0 || live.some((r) => r.window.period !== 'closed')) return false;

        return live.some((r) => {
            const outcome = state.results.categories.find((c) => c.category.id === r.category.id)?.outcome;
            return !['runoff_winner', 'runoff_tie'].includes(outcome ?? '');
        });
    }

    function stageOf() {
        const v = state.voting;
        if (v.phase !== 'voting') return ['coming_soon', 'nominations'].includes(v.phase) ? 'not_started' : 'finished';
        if (!v.window) return 'no_window';
        const period = v.window.state?.period;
        if (period === 'scheduled') return 'scheduled';
        if (period === 'active') return 'open';
        if (period !== 'closed') return 'unknown';
        if (!state.results) return 'calculate';
        if (tiedWithoutRunoff().length > 0) return 'ties';
        if (openRunoffs().length > 0) return 'runoffs_open';
        if (needsRecalculation()) return 'recalculate';
        return 'review';
    }

    // ---------------- Loading ----------------
    function fail(result) {
        state.voting = null;
        state.error = failureMessage(result);
        render();
    }

    async function load() {
        state.error = '';
        panel.replaceChildren(h('p', 'akd-aw-note', 'Loading voting…'));
        const base = `/editions/${edition.id}`;
        const voting = await callApi(`${base}/voting`);
        if (!voting.ok) return fail(voting);
        state.voting = voting.body;
        state.results = null;
        state.runoffs = [];

        if (voting.body.phase === 'voting') {
            const [results, runoffs] = await Promise.all([callApi(`${base}/results`), callApi(`${base}/runoffs`)]);
            if (!results.ok) return fail(results);
            if (!runoffs.ok) return fail(runoffs);
            state.results = results.body.current ?? null;
            state.runoffs = runoffs.body.runoffs ?? [];
        }

        render();
        return undefined;
    }

    // ---------------- Actions ----------------
    async function calculate(trigger, path, done) {
        if (state.busy) return;
        state.busy = true;
        setLoading(trigger, 'Calculating…');

        try {
            const out = await callApi(`/editions/${edition.id}${path}`, { method: 'POST' });

            if (!out.ok) {
                showBanner(failureMessage(out));
                return;
            }

            toastSuccess(done);
            await load();
        } finally {
            clearLoading(trigger);
            state.busy = false;
        }
    }

    // One protected action with a reason: check the reason, ask for step-up, send, reload.
    async function runProtected({ field, banner, submit, scope, title, summary, path, body = {}, done }) {
        if (state.busy) return;
        setBanner(banner, '');
        if (!reasonIsValid(field)) { field.area.focus(); return; }
        const reason = field.area.value.trim(); // read before any loading state touches the form
        state.busy = true;

        try {
            const out = await protectedCall({
                scope,
                title,
                summary,
                path: `/editions/${edition.id}${path}`,
                body: { ...body, reason },
                onSending: () => setLoading(submit, 'Working…'),
            });

            if (out.cancelled) return;

            if (!out.ok) {
                setBanner(banner, failureMessage(out));
                return;
            }

            toastSuccess(`${done}${out.notice}`);
            await load();
        } finally {
            clearLoading(submit);
            state.busy = false;
        }
    }

    // ---------------- Rendering ----------------
    function windowFacts(w) {
        const facts = [];
        if (!w) return facts;
        if (fmtDay(w.first_day)) facts.push(`Voting runs ${fmtDay(w.first_day)} to ${fmtDay(w.last_day)}`);
        const s = w.state ?? {};
        const next = fmtInstant(s.accepting ? s.window_closes_at : s.next_opens_at);
        if (s.period === 'active' && next) facts.push(`${s.accepting ? 'Today’s window closes' : 'Next votes open'} ${next}`);
        if (s.period === 'scheduled' && next) facts.push(`Opens ${next}`);
        if (s.period === 'active' && fmtInstant(w.closes_at)) facts.push(`Period ends ${fmtInstant(w.closes_at)}`);
        if (w.closed_early_at && fmtInstant(w.closed_early_at)) facts.push(`Closed early ${fmtInstant(w.closed_early_at)}`);
        return facts;
    }

    function statusCard() {
        const stage = stageOf();
        const [title, text] = STAGES[stage] ?? STAGES.unknown;
        const attention = ['calculate', 'ties', 'recalculate', 'review'].includes(stage);
        const card = h('section', `akd-aw-card akd-aw-next akd-aw-rvstatus${attention ? ' akd-aw-next--attention' : ''}${stage === 'finished' ? ' akd-aw-next--done' : ''}`);

        card.append(
            h('p', 'akd-aw-eyebrow', `Voting · ${edition.award_year}`),
            h('h2', 'akd-aw-card__title', title),
            h('p', 'akd-aw-card__text', text),
        );

        const facts = windowFacts(state.voting.window);
        if (facts.length > 0) card.append(h('p', 'akd-aw-note', facts.join(' · ')));
        bannerEl = bannerNode();
        setBanner(bannerEl, state.error);
        card.append(bannerEl);
        const actions = h('div', 'akd-aw-actions');
        if (stage === 'not_started') actions.append(button('Go to Nominations', BTN_SECONDARY, () => goToTab('nominations')));
        if (['scheduled', 'open', 'runoffs_open'].includes(stage)) actions.append(button('Refresh', BTN_SECONDARY, () => load()));

        if ((stage === 'calculate' || stage === 'recalculate') && !state.voting.can_calculate) {
            card.append(h('p', 'akd-aw-note', 'Only administrators can calculate the results. Ask an administrator to do it.'));
        } else if (stage === 'calculate') {
            const trigger = button('Calculate results', BTN_PRIMARY, () => calculate(trigger, '/results/calculate', 'Results calculated.'));
            actions.append(trigger);
        } else if (stage === 'recalculate') {
            const trigger = button('Calculate results after the runoffs', BTN_PRIMARY,
                () => calculate(trigger, '/results/calculate-after-runoffs', 'Results calculated.'));
            actions.append(trigger);
        }

        if (stage === 'review') actions.append(button('Open Results', BTN_PRIMARY, () => goToTab('results')));
        let closePanel = null;

        if (stage === 'open' && state.voting.can_close_early) {
            closePanel = reasonPanel({
                id: 'awvclose',
                toggleLabel: 'Close voting early',
                heading: 'Close voting early',
                text: 'You will be asked for your password or an emailed code.',
                hint: 'This ends the voting period now. It never calculates or confirms results.',
                submitLabel: 'Close voting now',
                onSubmit: (field, banner, submit) => runProtected({
                    field, banner, submit, scope: 'anaa.voting.close', title: 'Close voting early',
                    summary: 'Verify it’s you to end the voting period now. Results are not calculated or confirmed.',
                    path: '/voting/close', done: 'Voting closed early.',
                }),
            });

            actions.append(closePanel.toggle);
        }

        if (actions.childElementCount > 0) card.append(actions);
        if (closePanel) card.append(closePanel.section);
        return card;
    }

    function stat(value, label) {
        const tile = h('div', 'akd-aw-stat');
        tile.append(h('div', 'akd-aw-stat__value', value), h('div', 'akd-aw-stat__label', label));
        return tile;
    }

    function totalsCard() {
        const categories = state.voting.categories;
        const card = h('section', 'akd-aw-card');
        const head = h('div', 'akd-aw-card__head');
        head.append(h('h2', 'akd-aw-card__title', 'Votes'));
        const grid = h('div', 'akd-aw-stats');
        grid.append(stat(String(categories.reduce((sum, c) => sum + c.votes, 0)), 'Votes in total'));
        categories.forEach((c) => grid.append(stat(String(c.votes), `${c.category.name} · ${plural(c.voters, 'member')}`)));
        card.append(head, grid, h('p', 'akd-aw-note', 'Every day’s votes count. Each member can vote once per category per UTC day.'));
        return card;
    }

    function ballotList(r) {
        const showRunoff = r.window.period === 'closed' || r.decision === 'voided';
        const list = h('ul', 'akd-aw-cands');

        r.ballot.forEach((n) => {
            const row = h('li', 'akd-aw-cand akd-aw-rvrow');
            const main = h('div', 'akd-aw-cand__main');
            main.append(h('span', 'akd-aw-cand__title', n.title));
            const stats = h('div', 'akd-aw-rvrow__stats');
            stats.append(h('span', 'akd-aw-pill', plural(n.original_votes, 'original vote')));
            if (showRunoff) stats.append(h('span', 'akd-aw-pill', plural(n.runoff_votes, 'runoff vote')));
            row.append(main, stats);
            list.append(row);
        });

        return list;
    }

    function runoffBlock(r, index) {
        const st = runoffState(r);
        const block = h('div', 'akd-aw-section akd-aw-section--inset');
        const head = h('div', 'akd-aw-card__head akd-aw-rvhead');
        head.append(h('h3', 'akd-aw-section__title', r.category.name));
        const badges = h('div', 'akd-aw-rvbadges');
        badges.append(badge(RUNOFF_LABEL[st] ?? st, st === 'active' ? 'live' : st === 'voided' ? 'attention' : ''));
        if (r.needs_review && st !== 'voided') badges.append(badge('Needs review', 'attention'));
        if (r.decision === 'kept') badges.append(badge('Kept after review', 'done'));
        head.append(badges);

        block.append(head,
            h('p', 'akd-aw-section__text', `Runs ${fmtDay(r.first_day)} to ${fmtDay(r.last_day)} · ${SCOPE_LABEL[r.voter_scope] ?? r.voter_scope}`),
            h('p', 'akd-aw-section__text', `Started because: ${r.start_reason}`));

        if (r.review_note) block.append(h('p', 'akd-aw-section__text', r.review_note));
        block.append(ballotList(r));
        if (r.needs_review && st !== 'voided') block.append(button('Review it in the Results tab', BTN_SECONDARY, () => goToTab('results')));

        if (st === 'active') {
            const panelFor = reasonPanel({
                id: `awvrc${index}`,
                toggleLabel: 'Close this runoff early',
                heading: 'Close this runoff early',
                text: 'You will be asked for your password or an emailed code.',
                hint: 'This ends this runoff now. It never calculates or confirms results.',
                submitLabel: 'Close runoff now',
                onSubmit: (field, banner, submit) => runProtected({
                    field, banner, submit, scope: 'anaa.runoffs.close', title: 'Close a runoff early',
                    summary: 'Verify it’s you to end this runoff now. Results are not calculated or confirmed.',
                    path: '/runoffs/close', body: { category: r.category.slug }, done: 'Runoff closed early.',
                }),
            });
            const actions = h('div', 'akd-aw-actions');
            actions.append(panelFor.toggle);
            block.append(actions, panelFor.section);
        }

        return block;
    }

    function runoffsCard() {
        const card = h('section', 'akd-aw-card');
        const head = h('div', 'akd-aw-card__head');
        head.append(h('h2', 'akd-aw-card__title', 'Runoffs'));
        const stack = h('div', 'akd-aw-rvstack');
        card.append(head, stack);
        const tied = tiedWithoutRunoff();

        if (tied.length > 0) {
            const block = h('div', 'akd-aw-section akd-aw-section--inset');

            block.append(
                h('h3', 'akd-aw-section__title', `Tied for first place: ${plural(tied.length, 'category', 'categories')}`),
                h('p', 'akd-aw-section__text', 'Each tied category gets one runoff with only its tied nominees, using the runoff rules saved in Setup. A runoff opens at 06:00 UTC the next day.'),
            );

            const names = h('div', 'akd-aw-rvbadges');
            tied.forEach((c) => names.append(badge(c.category.name, 'attention')));
            block.append(names);

            if (state.voting.closed && state.results) {
                const start = reasonPanel({
                    id: 'awvstart',
                    toggleLabel: 'Start the runoffs',
                    heading: 'Start the runoffs',
                    text: 'You will be asked for your password or an emailed code.',
                    hint: 'This starts a runoff in every tied category above.',
                    submitLabel: 'Start runoffs',
                    onSubmit: (field, banner, submit) => runProtected({
                        field, banner, submit, scope: 'anaa.runoffs.start', title: 'Start the runoffs',
                        summary: `Verify it’s you to start runoffs in ${plural(tied.length, 'category', 'categories')}. They open at 06:00 UTC tomorrow.`,
                        path: '/runoffs/start', body: { revision: state.results.revision }, done: 'Runoffs started.',
                    }),
                });

                const actions = h('div', 'akd-aw-actions');
                actions.append(start.toggle);
                block.append(actions, start.section);
            }

            stack.append(block);
        }

        if (openRunoffs().length > 1) {
            const all = reasonPanel({
                id: 'awvcloseall',
                toggleLabel: 'Close all open runoffs early',
                heading: 'Close all open runoffs early',
                text: 'You will be asked for your password or an emailed code.',
                hint: 'This ends every open runoff now, with one reason recorded for each. It never calculates or confirms results.',
                submitLabel: 'Close all runoffs now',
                onSubmit: (field, banner, submit) => runProtected({
                    field, banner, submit, scope: 'anaa.runoffs.close', title: 'Close all open runoffs early',
                    summary: `Verify it’s you to end ${openRunoffs().length} open runoffs now. Results are not calculated or confirmed.`,
                    path: '/runoffs/close-all', done: 'Open runoffs closed early.',
                }),
            });

            const actions = h('div', 'akd-aw-actions');
            actions.append(all.toggle);
            stack.append(actions, all.section);
        }

        state.runoffs.forEach((r, index) => stack.append(runoffBlock(r, index)));
        return card;
    }

    function render() {
        bannerEl = null;

        if (bootstrap?.loadError) {
            panel.replaceChildren(emptyCard('triangle-exclamation', 'Voting couldn’t be loaded', 'Reload the page to try again.'));
            return;
        }

        if (!edition) {
            const link = h('a', BTN_SECONDARY, 'Open Setup');
            link.href = '/admin/awards/anaa/setup';
            panel.replaceChildren(emptyCard('calendar-xmark', 'There is no active edition',
                'Create and activate an edition in Setup first.', link));
            return;
        }

        if (!state.voting) {
            const retry = button('Try again', BTN_SECONDARY, () => load());
            panel.replaceChildren(emptyCard('triangle-exclamation', 'Voting couldn’t be loaded', state.error || 'Please try again.', retry));
            return;
        }

        const nodes = [statusCard()];
        const voting = state.voting.phase === 'voting';
        if (voting && state.voting.categories.length > 0) nodes.push(totalsCard());
        if (voting && (tiedWithoutRunoff().length > 0 || state.runoffs.length > 0)) nodes.push(runoffsCard());
        panel.replaceChildren(...nodes);
    }

    // Loads when the tab is shown (and again on every later visit), so it is never stale after an action elsewhere.
    panel.addEventListener('aw:show', () => { if (edition && !bootstrap?.loadError && !state.busy) load(); });
    if (!edition || bootstrap?.loadError) render();
}