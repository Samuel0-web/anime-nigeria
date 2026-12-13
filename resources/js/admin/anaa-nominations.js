// resources/js/admin/anaa-nominations.js
// Review & results, Nominations tab: live ranking, close early, generate the frozen ranking, confirm the
// official nominees (with the exception flow) and open voting. The server owns every rule; this presents
// state and sends the actions. Nothing here is optimistic: each action is irreversible or has side effects.
import { callApi, protectedCall, failureMessage } from './anaa-request';
import { textarea, fmtInstant } from './anaa-ui';
import { setFieldError, clearFieldError } from './form-utils';
import { watchCounters, countCharacters } from './char-counter';
import { useConfirmDialog } from '../modules/confirm-dialog';
import { setLoading, clearLoading } from '../modules/loading-state';
import { success as toastSuccess } from '../modules/toast';

const REASON_MIN = 10;
const REASON_MAX = 500;
const SETUP_URL = '/admin/awards/anaa/setup#shortlists';

// Variants in use on the Overview page: the base class, and --primary.
const BTN_PRIMARY = 'akd-admin-btn akd-admin-btn--primary';
const BTN_SECONDARY = 'akd-admin-btn';

const PHASE_LABEL = {
    coming_soon: 'Coming soon', nominations: 'Nominations', voting: 'Voting', winners: 'Winners', archived: 'Archived',
};

const STAGES = {
    coming_soon: ['Nominations haven’t started', 'The edition is in Coming soon. Publish the shortlist and start nominations from Setup first.'],
    no_window: ['There is no nominations period', 'Save a nominations period in Setup, under Periods.'],
    scheduled: ['Nominations open soon', 'The period hasn’t opened yet. The ranking below fills in as members nominate.'],
    open: ['Nominations are open', 'This is the live ranking. Counts can still change until the period closes.'],
    generate: ['Nominations have closed', 'Generate the rankings to freeze every count and rank. After that they can’t change.'],
    review: ['Review the final ranking', 'Check each category. Where fewer than 2 candidates qualify, add exactly the missing number from the shortlist with a reason, then confirm the official nominees.'],
    confirmed: ['Official nominees confirmed', 'The ballot is set. Check the voting checklist, then start voting.'],
    voting: ['Voting has started', 'The ranking below is the frozen record of the nominations. Voting is managed in the next step.'],
    winners: ['Winners are published', 'The ranking below is the frozen record of the nominations.'],
    archived: ['This edition is archived', 'The ranking below is the frozen record of the nominations.'],
    unknown: ['Nominations are in a state this page can’t describe', 'Reload the page. If this stays, check the nominations period in Setup.'],
};

const h = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
};

const icon = (name, className = '') => {
    const node = h('i', `fa-solid fa-${name}${className ? ` ${className}` : ''}`);
    node.setAttribute('aria-hidden', 'true');
    return node;
};

const plural = (count, one, many = `${one}s`) => `${count} ${count === 1 ? one : many}`;

const button = (label, className, onClick) => {
    const node = h('button', className, label);
    node.type = 'button';
    node.addEventListener('click', onClick);
    return node;
};

const badge = (label, tone = '') => h('span', `akd-aw-badge${tone ? ` akd-aw-badge--${tone}` : ''}`, label);

function emptyCard(iconName, title, text, ...extra) {
    const card = h('section', 'akd-aw-card akd-aw-empty');
    const wrap = h('span', 'akd-aw-empty__icon');
    wrap.setAttribute('aria-hidden', 'true');
    wrap.append(icon(iconName));
    card.append(wrap, h('h2', 'akd-aw-empty__title', title), h('p', 'akd-aw-empty__text', text), ...extra);

    return card;
}

function bannerNode() {
    const node = h('div', 'akd-aw-banner');
    node.setAttribute('role', 'alert');
    node.hidden = true;
    node.append(icon('triangle-exclamation', 'akd-aw-banner__icon'), h('p', 'akd-aw-banner__text'));

    return node;
}

const setBanner = (node, message) => {
    node.querySelector('.akd-aw-banner__text').textContent = message;
    node.hidden = message === '';
};

// A reason field built from the shared textarea() helper, with its live character counter.
function reasonField(prefix, label, hint) {
    const holder = h('div');
    holder.innerHTML = textarea({ prefix, name: 'reason', label, max: REASON_MAX, rows: 3, hint });
    watchCounters(holder);
    const wrap = holder.querySelector('[data-field]');

    return { node: holder, wrap, area: wrap.querySelector('textarea') };
}

function reasonIsValid(field) {
    clearFieldError(field.wrap);
    const used = countCharacters(field.area.value);

    if (used >= REASON_MIN && used <= REASON_MAX) return true;
    setFieldError(field.wrap, `Give a reason of ${REASON_MIN} to ${REASON_MAX} characters.`);

    return false;
}

function stageOf(review) {
    if (review.phase === 'coming_soon') return 'coming_soon';
    if (review.phase !== 'nominations') return review.phase;
    if (review.confirmed) return 'confirmed';
    if (review.can_confirm) return 'review';
    if (review.can_generate) return 'generate';
    if (review.window === null || review.window === undefined) return 'no_window';
    if (review.window.period === 'scheduled') return 'scheduled';
    if (review.window.period === 'active') return 'open';

    return 'unknown';
}

export function initNominations(panel, bootstrap) {
    if (!panel) return;
    const confirmDialog = useConfirmDialog();
    const edition = bootstrap?.edition ?? null;
    const state = { review: null, checklist: null, error: '', busy: false };
    const exceptionForms = new Map(); // category slug -> { need, boxes, reason, banner }
    let bannerEl = null;

    const showBanner = (message) => {
        state.error = message;
        if (bannerEl) setBanner(bannerEl, message);
    };

    // ---------------- Loading ----------------
    async function loadChecklist() {
        state.checklist = null;
        const review = state.review;
        if (!review || review.phase !== 'nominations' || !review.confirmed) return;
        const result = await callApi(`/editions/${edition.id}/voting-checklist`);
        if (result.ok) state.checklist = { items: result.body.items ?? [], ready: Boolean(result.body.ready) };
    }

    async function applyReview(review) {
        state.review = review;
        state.error = '';
        await loadChecklist();
        render();
    }

    async function load() {
        state.error = '';
        panel.replaceChildren(h('p', 'akd-aw-note', 'Loading the nominations review…'));
        const result = await callApi(`/editions/${edition.id}/review`);

        if (!result.ok) {
            state.review = null;
            state.error = failureMessage(result);
            render();
            return;
        }

        await applyReview(result.body);
    }

    // ---------------- Actions ----------------
    async function closeEarly(field, banner, submit) {
        if (state.busy) return;
        setBanner(banner, '');
        if (!reasonIsValid(field)) { field.area.focus(); return; }
        const reason = field.area.value.trim(); // read before any loading state touches the form
        state.busy = true;
        let isLoading = false;

        try {
            const out = await protectedCall({
                scope: 'anaa.nominations.close',
                title: 'Close nominations early',
                summary: 'Verify it’s you to end the nominations period now. Voting is not started.',
                path: `/editions/${edition.id}/nominations/close`,
                body: { reason },
                onSending: () => {
                    isLoading = true;
                    setLoading(submit, 'Closing…');
                },
            });

            if (out.cancelled) return;

            if (!out.ok) {
                setBanner(banner, failureMessage(out));
                return;
            }

            toastSuccess(`Nominations closed early.${out.notice}`);
            out.body.data?.categories ? await applyReview(out.body.data) : await load();
        } finally {
            if (isLoading) clearLoading(submit);
            state.busy = false;
        }
    }

    async function generate(trigger) {
        const confirmed = await confirmDialog.ask({
            title: 'Generate the rankings?',
            message: 'This freezes every candidate’s nomination count and rank. It can’t be regenerated or edited afterwards.',
            confirmLabel: 'Generate rankings',
            cancelLabel: 'Cancel',
            destructive: false,
        });

        if (!confirmed || state.busy) return;
        state.busy = true;
        setLoading(trigger, 'Generating…');

        try {
            const out = await callApi(`/editions/${edition.id}/rankings`, { method: 'POST' });

            if (!out.ok) {
                showBanner(failureMessage(out));
                return;
            }

            toastSuccess('Rankings generated.');
            await load();
        } finally {
            clearLoading(trigger);
            state.busy = false;
        }
    }

    async function confirmNominees(trigger) {
        if (state.busy) return;
        showBanner('');
        const exceptions = {};
        let firstInvalid = null;

        // Read and check every form first.
        exceptionForms.forEach((form, slug) => {
            setBanner(form.banner, '');
            const chosen = form.boxes.filter((box) => box.input.checked).map((box) => box.id);

            if (chosen.length !== form.need) {
                setBanner(form.banner, `Choose exactly ${plural(form.need, 'candidate')}.`);
                firstInvalid ??= form.boxes[0]?.input ?? form.reason.area;
                reasonIsValid(form.reason);
            } else if (!reasonIsValid(form.reason)) {
                firstInvalid ??= form.reason.area;
            } else {
                exceptions[slug] = { candidates: chosen, reason: form.reason.area.value.trim() };
            }
        });

        if (firstInvalid) {
            firstInvalid.focus();
            return;
        }

        const added = Object.keys(exceptions).length;
        state.busy = true;

        try {
            const out = await protectedCall({
                scope: 'anaa.nominees.confirm',
                title: 'Confirm the official nominees',
                summary: `Verify it’s you to lock the official nominees${added > 0 ? ` (${plural(added, 'category', 'categories')} with an exception)` : ''}. This can’t be undone.`,
                path: `/editions/${edition.id}/nominees/confirm`,
                body: { exceptions },
                onSending: () => setLoading(trigger, 'Confirming…'),
            });

            if (out.cancelled) return;

            if (!out.ok) {
                const keyed = out.body?.errors && typeof out.body.errors === 'object' ? Object.entries(out.body.errors) : [];
                let general = '';

                keyed.forEach(([key, message]) => {
                    const form = exceptionForms.get(key);
                    if (form) setBanner(form.banner, String(message));
                    else general = String(message);
                });

                showBanner(general || (keyed.length > 0 ? 'Fix the highlighted categories and try again.' : failureMessage(out)));
                return;
            }

            toastSuccess(`Official nominees confirmed.${out.notice}`);
            out.body.data?.categories ? await applyReview(out.body.data) : await load();
        } finally {
            clearLoading(trigger);
            state.busy = false;
        }
    }

    async function startVoting(trigger) {
        const confirmed = await confirmDialog.ask({
            title: 'Start voting?',
            message: 'The edition moves to Voting. This can’t be undone, and the official nominees and ballot order are locked.',
            confirmLabel: 'Start voting',
            cancelLabel: 'Cancel',
            destructive: false,
        });

        if (!confirmed || state.busy) return;
        state.busy = true;
        setLoading(trigger, 'Starting…');

        try {
            const out = await callApi(`/editions/${edition.id}/start-voting`, { method: 'POST' });

            if (!out.ok) {
                state.error = failureMessage(out);

                if (Array.isArray(out.body.checklist)) {
                    state.checklist = { items: out.body.checklist, ready: false };
                    render();
                } else {
                    showBanner(state.error);
                }

                return;
            }

            toastSuccess('Voting has started.');
            await load();
        } finally {
            clearLoading(trigger);
            state.busy = false;
        }
    }

    // ---------------- Rendering ----------------
    function closeEarlyPanel() {
        const wrap = h('div');
        const section = h('div', 'akd-aw-section akd-aw-section--inset');
        section.hidden = true;
        const field = reasonField('awclose', 'Reason for closing early',
            'Closing early ends the nominations period now. It never starts voting.');
        const banner = bannerNode();
        const submit = button('Close nominations now', BTN_PRIMARY, () => closeEarly(field, banner, submit));
        const actions = h('div', 'akd-aw-actions');
        actions.append(submit);
        section.append(h('h3', 'akd-aw-section__title', 'Close nominations early'),
            h('p', 'akd-aw-section__text', 'You will be asked for your password or an emailed code.'), field.node, banner, actions);

        const toggle = button('Close nominations early', BTN_SECONDARY, () => {
            section.hidden = !section.hidden;
            toggle.setAttribute('aria-expanded', String(!section.hidden));
            if (!section.hidden) field.area.focus();
        });
        toggle.setAttribute('aria-expanded', 'false');
        wrap.append(toggle);

        return [wrap, section];
    }

    function checklistNode() {
        const list = h('ul', 'akd-aw-checklist');

        state.checklist.items.forEach((item) => {
            const row = h('li', item.passed ? 'is-pass' : 'is-fail');
            const text = h('span');
            text.append(h('span', 'visually-hidden', item.passed ? 'Passed: ' : 'Not passed: '), item.label);

            if (item.detail) text.append(h('span', 'akd-aw-checklist__detail', item.detail));
            row.append(icon(item.passed ? 'circle-check' : 'circle-xmark'), text);
            list.append(row);
        });

        return list;
    }

    function statusCard(review) {
        const stage = stageOf(review);
        const [title, text] = STAGES[stage] ?? STAGES.unknown;
        const attention = ['generate', 'review', 'confirmed'].includes(stage);
        const done = ['voting', 'winners', 'archived'].includes(stage);
        const card = h('section', `akd-aw-card akd-aw-next akd-aw-rvstatus${attention ? ' akd-aw-next--attention' : ''}${done ? ' akd-aw-next--done' : ''}`);
        card.append(
            h('p', 'akd-aw-eyebrow', `${PHASE_LABEL[review.phase] ?? review.phase} · ${edition.award_year}`),
            h('h2', 'akd-aw-card__title', title),
            h('p', 'akd-aw-card__text', text),
        );

        const facts = [];
        const w = review.window;

        if (stage === 'open' || stage === 'scheduled') {
            const when = fmtInstant(w?.accepting ? w.window_closes_at : w?.next_opens_at);
            if (when) facts.push(`${w.accepting ? 'Today’s window closes' : 'Next submissions open'} ${when}`);
            const ends = fmtInstant(w?.closes_at);
            if (ends) facts.push(`Period closes ${ends}`);
        }

        if (fmtInstant(review.generated_at)) facts.push(`Rankings generated ${fmtInstant(review.generated_at)}`);
        if (fmtInstant(review.confirmed_at)) facts.push(`Nominees confirmed ${fmtInstant(review.confirmed_at)}`);
        if (facts.length > 0) card.append(h('p', 'akd-aw-note', facts.join(' · ')));
        bannerEl = bannerNode();
        setBanner(bannerEl, state.error);
        card.append(bannerEl);
        if (stage === 'confirmed' && state.checklist) card.append(checklistNode());
        const actions = h('div', 'akd-aw-actions');

        if (stage === 'coming_soon') {
            const link = h('a', BTN_SECONDARY, 'Open Setup');
            link.href = SETUP_URL;
            actions.append(link);
        }

        if (stage === 'open' || stage === 'scheduled') actions.append(button('Refresh', BTN_SECONDARY, () => load()));

        if (stage === 'generate') {
            const trigger = button('Generate rankings', BTN_PRIMARY, () => generate(trigger));
            actions.append(trigger);
        }

        if (stage === 'review') {
            const trigger = button('Confirm official nominees', BTN_PRIMARY, () => confirmNominees(trigger));
            actions.append(trigger);
        }

        if (stage === 'confirmed' && state.checklist) {
            const trigger = button('Start voting', BTN_PRIMARY, () => startVoting(trigger));
            trigger.disabled = !state.checklist.ready;
            actions.append(trigger);
        }

        if (actions.childElementCount > 0) card.append(actions);
        if (stage === 'open') card.append(...closeEarlyPanel());
        return card;
    }

    function candidateRow(c) {
        const row = h('li', 'akd-aw-cand akd-aw-rvrow');
        const thumb = h('span', 'akd-aw-cand__thumb');

        if (c.image_url) {
            const img = h('img');
            img.src = c.image_url;
            img.alt = '';
            img.loading = 'lazy';
            thumb.append(img);
        } else {
            thumb.append(icon('image'));
        }

        const main = h('div', 'akd-aw-cand__main');
        main.append(h('span', 'akd-aw-cand__title', c.title));
        if (c.parent_title) main.append(h('p', 'akd-aw-cand__sub', c.parent_title));

        const stats = h('div', 'akd-aw-rvrow__stats');
        stats.append(h('span', 'akd-aw-pill', plural(c.nominations, 'nomination')),
            h('span', 'akd-aw-pill', plural(c.distinct_members, 'member')));
        if (c.share !== null) stats.append(h('span', 'akd-aw-pill', `${c.share}%`));

        const flags = h('div', 'akd-aw-rvrow__flags');
        if (c.official) flags.append(badge('Official nominee', 'live'));
        else if (c.qualifies) flags.append(badge('Qualifies', 'live'));
        else flags.append(badge('Not qualifying'));
        if (c.cutoff_tie) flags.append(badge('Tie at cutoff', 'attention'));

        row.append(h('span', 'akd-aw-rvrow__rank', `#${c.rank}`), thumb, main, stats, flags);

        return row;
    }

    function exceptionForm(entry) {
        const need = entry.minimum - entry.qualified;
        const slug = entry.category.slug;
        const section = h('div', 'akd-aw-section akd-aw-section--inset');
        section.append(
            h('h4', 'akd-aw-section__title', `Add ${plural(need, 'candidate')} from the shortlist`),
            h('p', 'akd-aw-section__text', `Only ${entry.qualified} qualified and at least ${entry.minimum} are needed. The real counts and ranks are kept, and the added candidates are recorded as exceptions.`),
        );

        const set = h('fieldset', 'akd-aw-fieldset');
        set.append(h('legend', 'akd-admin-field__label', 'Candidates'));
        const choices = h('div', 'akd-aw-rvchoices');
        const boxes = [];

        entry.candidates.filter((c) => !c.qualifies).forEach((c) => {
            const label = h('label', 'akd-aw-rvchoice');
            const check = h('span', 'akd-aw-check');
            const input = h('input');
            input.type = 'checkbox';
            input.name = `exception-${slug}`;
            const box = h('span', 'akd-aw-check__box');
            box.setAttribute('aria-hidden', 'true');
            box.append(icon('check'), icon('minus'));
            check.append(input, box);
            label.append(check, h('span', '', c.parent_title ? `${c.title} (${c.parent_title})` : c.title));
            choices.append(label);
            boxes.push({ id: c.id, input });
        });

        // Once enough are chosen the rest are disabled, so it is impossible to pick too many.
        const sync = () => {
            const full = boxes.filter((box) => box.input.checked).length >= need;
            boxes.forEach((box) => { box.input.disabled = full && !box.input.checked; });
        };
        boxes.forEach((box) => box.input.addEventListener('change', sync));

        const field = reasonField(`awexc-${slug}`, 'Reason for the exception');
        const banner = bannerNode();
        if (boxes.length < need) setBanner(banner, 'The shortlist has too few other candidates to fill this category.');
        set.append(choices);
        section.append(set, field.node, banner);
        exceptionForms.set(slug, { need, boxes, reason: field, banner });

        return section;
    }

    function categoryCard(review, entry) {
        const card = h('section', 'akd-aw-card');
        const head = h('div', 'akd-aw-card__head akd-aw-rvhead');
        head.append(h('h3', 'akd-aw-card__title', entry.category.name));
        const badges = h('div', 'akd-aw-rvbadges');
        if (entry.cutoff_tie) badges.append(badge('Tie at the cutoff', 'attention'));
        if (entry.needs_exception) badges.append(badge(`Fewer than ${entry.minimum} qualify`, 'attention'));
        if (badges.childElementCount > 0) head.append(badges);
        card.append(head, h('p', 'akd-aw-note',
            `${plural(entry.total_submissions, 'nomination')} · ${entry.qualified} qualifying · up to ${entry.limit} advance`));

        if (entry.candidates.length > 0) {
            const list = h('ul', 'akd-aw-cands');
            entry.candidates.forEach((c) => list.append(candidateRow(c)));
            card.append(list);
        } else {
            card.append(h('p', 'akd-aw-note', 'There are no candidates on this category’s shortlist.'));
        }

        if (review.can_confirm && entry.needs_exception) card.append(exceptionForm(entry));

        return card;
    }

    function render() {
        exceptionForms.clear();
        bannerEl = null;

        if (bootstrap?.loadError) {
            panel.replaceChildren(emptyCard('triangle-exclamation', 'The review couldn’t be loaded', 'Reload the page to try again.'));
            return;
        }

        if (!edition) {
            const link = h('a', BTN_SECONDARY, 'Open Setup');
            link.href = '/admin/awards/anaa/setup';
            panel.replaceChildren(emptyCard('calendar-xmark', 'There is no active edition',
                'Create and activate an edition in Setup before reviewing nominations.', link));
            return;
        }

        const review = state.review;

        if (!review) {
            const retry = button('Try again', BTN_SECONDARY, () => load());
            panel.replaceChildren(emptyCard('triangle-exclamation', 'The review couldn’t be loaded',
                state.error || 'Please try again.', retry));
            return;
        }

        const nodes = [statusCard(review)];

        if (review.phase !== 'coming_soon') {
            if (review.categories.length === 0) {
                nodes.push(emptyCard('list', 'No active categories', 'Add categories in Setup.'));
            } else {
                review.categories.forEach((entry) => nodes.push(categoryCard(review, entry)));
            }
        }

        panel.replaceChildren(...nodes);
    }

    if (!edition || bootstrap?.loadError) render();
    else load();
}