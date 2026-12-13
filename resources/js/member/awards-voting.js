// ANAA Voting: one category at a time, auto-advance on selection, review, submit, then a vote card (preview, download
// and share, drawn by awards-card.js). The server is the source of truth: it decides who may vote, when, and the one vote per
// category per UTC day (each category is judged on its own). This script presents the ballot it is given and
// sends the votes; it never decides a rule. Runoff voting for tied categories is handled at the bottom.

import { mountAwardCard } from './awards-card';
import { api } from '../modules/api';
import { escapeHtml, whenText, failureOf, nomineeArt } from './awards-common';

const ANIM_MS = 220; // matches $transition-base in _tokens.scss
const EXIT_MS = 120;
const FALLBACK_ERROR = 'Something went wrong. Please try again.';
const SETTLED = ['accepted', 'duplicate', 'locked']; // a vote exists in this category today

function nomineeText(nominee) {
    return `
        <span class="akd-vote-nominee__text">
            <span class="akd-vote-nominee__name">${escapeHtml(nominee.title)}</span>
            ${nominee.subtitle ? `<span class="akd-vote-nominee__sub">${escapeHtml(nominee.subtitle)}</span>` : ''}
        </span>
    `;
}

function initVoting() {
    const app = document.querySelector('[data-vote-app]');
    if (!app) return;
    const dataScript = app.querySelector('[data-vote-data]');
    if (!dataScript) return;
    let payload;

    try {
        payload = JSON.parse(dataScript.textContent);
    } catch (err) {
        return;
    }

    const categories = payload.categories || [];
    if (!categories.length) return;
    const schedule = payload.window || {};
    const stepEl = app.querySelector('[data-vote-step]');
    const titleEl = app.querySelector('[data-vote-title]');
    const infoBtn = app.querySelector('[data-vote-info]');
    const tooltipAnchor = app.querySelector('[data-vote-tooltip-anchor]');
    const tooltipEl = app.querySelector('[data-vote-tooltip]');
    const prevBtn = app.querySelector('[data-vote-prev]');
    const nextBtn = app.querySelector('[data-vote-next]');
    const progressFill = app.querySelector('[data-vote-progress-fill]');
    const progressLabel = app.querySelector('[data-vote-progress-label]');
    const hintEl = app.querySelector('[data-vote-hint]');
    const nomineesEl = app.querySelector('[data-vote-nominees]');
    const reviewEl = app.querySelector('[data-vote-review]');
    const reviewGridEl = app.querySelector('[data-vote-review-grid]');
    const reviewErrorEl = app.querySelector('[data-vote-review-error]');
    const successEl = app.querySelector('[data-vote-success]');
    const successIconEl = app.querySelector('[data-vote-success-icon]');
    const successTitleEl = app.querySelector('[data-vote-success-title]');
    const successDescEl = app.querySelector('[data-vote-success-desc]');
    const submitBtn = app.querySelector('[data-vote-submit]');
    const cardRoot = app.querySelector('[data-award-card]');
    const card = cardRoot ? mountAwardCard(cardRoot) : null;
    const latestVotes = payload.latestVotes || {}; // the member's latest saved vote per category, from any day
    const canHover = window.matchMedia('(hover: hover) and (pointer: fine)').matches;
    const processingEl = document.createElement('div');
    processingEl.className = 'akd-vote-processing';
    processingEl.hidden = true;
    processingEl.setAttribute('aria-live', 'polite');
    processingEl.setAttribute('aria-busy', 'true');

    processingEl.innerHTML = `
        <div class="akd-vote-processing__spinner" aria-hidden="true">
            <span class="akd-vote-processing__spinner-track"></span>
            <span class="akd-vote-processing__spinner-progress"></span>
        </div>

        <p class="akd-vote-processing__label"></p>
    `;

    reviewEl.parentNode.insertBefore(processingEl, reviewEl);

    const state = {
        view: 'vote',               // vote | processing | review | notice
        index: 0,
        open: [],                   // categories this member has not voted in today
        picks: {},                  // slug -> nominee id, chosen but not yet submitted
        voted: { ...(payload.votedToday || {}) }, // slug -> nominee id, already voted today (from the server)
        animating: false,
        submitting: false,
        error: '',
        keptNote: '',
        noticeKind: 'submitted',    // submitted | already | paused
        nextOpensAt: schedule.nextOpensAt || null,
        processingLabel: '',
    };

    let spinFrame = 0;

    function categoryBySlug(slug) {
        return categories.find((c) => c.slug === slug);
    }

    function nomineeFor(category, id) {
        return category.nominees.find((n) => n.id === String(id)) || null;
    }

    function refreshOpen() {
        state.open = categories.filter((c) => !state.voted[c.slug]);
        if (state.index >= state.open.length) state.index = Math.max(0, state.open.length - 1);
    }

    function isComplete() {
        return state.open.every((category) => Boolean(state.picks[category.slug]));
    }

    function firstIncompleteIndex() {
        return state.open.findIndex((category) => !state.picks[category.slug]);
    }

    // What the vote card shows: the member's own saved votes only. Today's (as the server confirmed them) win;
    // otherwise their latest earlier vote. A pick that has not been submitted is never included.
    function cardItems() {
        return categories.map((category) => {
            const id = state.voted[category.slug] || latestVotes[category.slug];
            const nominee = id ? nomineeFor(category, id) : null;
            if (!nominee) return null;

            return { category: category.name, title: nominee.title, subtitle: nominee.subtitle || '', image: nominee.image || null };
        }).filter(Boolean);
    }

    function closeTooltip() {
        tooltipEl.hidden = true;
        tooltipEl.classList.remove('akd-vote-tooltip--visible', 'akd-vote-tooltip--left');
        infoBtn.setAttribute('aria-expanded', 'false');
    }

    function openTooltip() {
        const category = state.open[state.index];
        if (!category || !category.description) return;
        tooltipEl.textContent = category.description;
        tooltipEl.hidden = false;
        infoBtn.setAttribute('aria-expanded', 'true');

        // Flip to the left if the tooltip would overflow the right edge.
        tooltipEl.classList.remove('akd-vote-tooltip--left');
        const rect = tooltipEl.getBoundingClientRect();
        if (rect.right > window.innerWidth - 12) {
            tooltipEl.classList.add('akd-vote-tooltip--left');
        }

        // Double rAF so the initial (hidden) state paints before the transition-triggering class is added.
        requestAnimationFrame(() => {
            requestAnimationFrame(() => {
                tooltipEl.classList.add('akd-vote-tooltip--visible');
            });
        });
    }

    function renderNomineesMarkup(category, selectedId) {
        return category.nominees.map((nominee) => {
            const selected = nominee.id === selectedId;
            return `
                <li>
                    <button type="button"
                        class="akd-vote-nominee${selected ? ' akd-vote-nominee--selected' : ''}"
                        data-nominee-id="${escapeHtml(nominee.id)}"
                        aria-pressed="${selected ? 'true' : 'false'}"
                    >
                        ${nomineeArt(nominee.image)}
                        ${nomineeText(nominee)}
                        ${selected ? '<i class="fa-solid fa-circle-check akd-vote-nominee__check" aria-hidden="true"></i>' : ''}
                    </button>
                </li>
            `;
        }).join('');
    }

    // Updates the static header chrome (title, progress) instantly. The nominee list itself is what animates.
    function renderHeader() {
        const category = state.open[state.index];
        titleEl.textContent = category.name;
        tooltipAnchor.hidden = !category.description;
        prevBtn.disabled = state.index === 0;
        const progressPct = Math.round(((state.index + 1) / state.open.length) * 100);
        progressFill.style.width = `${progressPct}%`;
        progressLabel.textContent = `${state.index + 1} of ${state.open.length}`;
        closeTooltip();
        hintEl.hidden = true;
    }

    function renderNomineesInstant() {
        const category = state.open[state.index];
        nomineesEl.innerHTML = renderNomineesMarkup(category, state.picks[category.slug] || null);
    }

    // Animates the nominee list from the current category to state.open[nextIndex]. 'forward' exits left and
    // enters from the right; 'back' is the reverse.
    function transitionStep(nextIndex, direction) {
        if (state.animating) return;
        state.animating = true;
        const titleExitClass = direction === 'forward' ? 'akd-vote-step__title--exit-fwd' : 'akd-vote-step__title--exit-back';
        const titleEnterClass = direction === 'forward' ? 'akd-vote-step__title--enter-fwd' : 'akd-vote-step__title--enter-back';
        const exitClass = direction === 'forward' ? 'akd-vote-nominees--exit-fwd' : 'akd-vote-nominees--exit-back';
        const enterClass = direction === 'forward' ? 'akd-vote-nominees--enter-fwd' : 'akd-vote-nominees--enter-back';
        titleEl.classList.add(titleExitClass);
        nomineesEl.classList.add(exitClass);

        // Replace the content before the exit animation has completely finished, so there is no visible pause.
        window.setTimeout(() => {
            state.index = nextIndex;
            titleEl.classList.remove(titleExitClass);
            renderHeader();
            renderNomineesInstant();
            void titleEl.offsetWidth;
            titleEl.classList.add(titleEnterClass);
            nomineesEl.classList.remove(exitClass);

            // Force a layout pass so the new starting position registers before the enter animation begins.
            void nomineesEl.offsetWidth;
            nomineesEl.classList.add(enterClass);

            window.setTimeout(() => {
                nomineesEl.classList.remove(enterClass);
                titleEl.classList.remove(titleEnterClass);
                state.animating = false;
            }, ANIM_MS);
        }, EXIT_MS);
    }

    function renderReview() {
        const pending = state.open.map((category, index) => {
            const nominee = nomineeFor(category, state.picks[category.slug]);
            if (!nominee) return '';

            return `
                <li class="akd-vote-review__item">
                    <button type="button" class="akd-vote-review__card" data-review-index="${index}">
                        ${nomineeArt(nominee.image)}
                        <span class="akd-vote-review__body">
                            <span class="akd-vote-review__category">${escapeHtml(category.name)}</span>
                            <span class="akd-vote-review__nominee">${escapeHtml(nominee.title)}</span>
                        </span>
                        <span class="akd-vote-review__change">Change</span>
                    </button>
                </li>
            `;
        });

        const settled = categories.filter((category) => state.voted[category.slug]).map((category) => {
            const nominee = nomineeFor(category, state.voted[category.slug]);
            if (!nominee) return '';

            return `
                <li class="akd-vote-review__item">
                    <div class="akd-vote-review__card akd-vote-review__card--locked">
                        ${nomineeArt(nominee.image)}
                        <span class="akd-vote-review__body">
                            <span class="akd-vote-review__category">${escapeHtml(category.name)}</span>
                            <span class="akd-vote-review__nominee">${escapeHtml(nominee.title)}</span>
                        </span>
                        <span class="akd-vote-review__change">Voted today</span>
                    </div>
                </li>
            `;
        });

        reviewGridEl.innerHTML = pending.concat(settled).join('');
        reviewErrorEl.textContent = state.error;
        reviewErrorEl.hidden = state.error === '';
    }

    function renderNotice() {
        const when = whenText(state.nextOpensAt);

        const kinds = {
            submitted: {
                icon: 'fa-circle-check',
                title: 'Your vote has been submitted.',
                desc: when
                    ? `You can vote again each day while voting remains open. Your next votes open ${when}.`
                    : 'You have no more voting windows left. Thank you for voting.',
            },
            already: {
                icon: 'fa-circle-check',
                title: "You've voted in every category today.",
                desc: when ? `Come back from ${when} to vote again.` : 'You have no more voting windows left.',
            },
            paused: {
                icon: 'fa-clock',
                title: 'Voting is closed for now.',
                desc: when ? `Voting reopens ${when}.` : 'Voting is closed.',
            },
        };

        const kind = kinds[state.noticeKind] || kinds.submitted;
        successIconEl.className = `fa-solid ${kind.icon}`;
        successTitleEl.textContent = kind.title;
        successDescEl.textContent = state.keptNote ? `${kind.desc} ${state.keptNote}` : kind.desc;
        const items = cardItems();

        if (cardRoot && card) {
            cardRoot.hidden = items.length === 0;
            if (items.length > 0) card.update({ mode: 'vote', year: payload.year, logo: payload.logo, items });
        }
    }

    // A real request has no fixed duration, so the spinner simply turns until the answer arrives.
    function startSpinner(label) {
        const progress = processingEl.querySelector('.akd-vote-processing__spinner-progress');
        processingEl.querySelector('.akd-vote-processing__label').textContent = label;
        processingEl.classList.remove('akd-vote-processing--visible');

        requestAnimationFrame(() => {
            processingEl.classList.add('akd-vote-processing--visible');
        });

        const start = performance.now();

        function tick(now) {
            progress.style.setProperty('--processing-progress', `${((now - start) * 0.36) % 360}deg`);
            spinFrame = requestAnimationFrame(tick);
        }

        cancelAnimationFrame(spinFrame);
        spinFrame = requestAnimationFrame(tick);
    }

    function render() {
        stepEl.hidden = state.view !== 'vote';
        processingEl.hidden = state.view !== 'processing';
        reviewEl.hidden = state.view !== 'review';
        successEl.hidden = state.view !== 'notice';
        if (state.view !== 'processing') cancelAnimationFrame(spinFrame);

        if (state.view === 'vote') {
            renderHeader();
            renderNomineesInstant();
        } else if (state.view === 'processing') {
            startSpinner(state.processingLabel);
        } else if (state.view === 'review') {
            renderReview();
            reviewEl.classList.remove('akd-vote-review--enter');

            requestAnimationFrame(() => {
                requestAnimationFrame(() => {
                    reviewEl.classList.add('akd-vote-review--enter');
                });
            });
        } else if (state.view === 'notice') {
            renderNotice();
        }
    }

    function goToCategory(index) {
        state.index = index;
        state.view = 'vote';
        render();
    }

    function advanceAfterSelection() {
        if (state.index < state.open.length - 1) {
            transitionStep(state.index + 1, 'forward');
            return;
        }

        if (isComplete()) {
            state.error = '';
            state.view = 'review';
            render();
            return;
        }

        goToCategory(firstIncompleteIndex());
    }

    function showHint() {
        hintEl.hidden = false;
        hintEl.classList.remove('akd-vote-step__hint--shake');
        void hintEl.offsetWidth;
        hintEl.classList.add('akd-vote-step__hint--shake');
    }

    // Applies the server's per-category results. A category the server says has a vote today is settled for good.
    function applyResults(body) {
        const results = body && typeof body.results === 'object' && body.results ? body.results : {};
        const problems = [];
        let accepted = 0;
        let kept = 0;

        Object.entries(results).forEach(([slug, result]) => {
            if (SETTLED.includes(result.status) && result.nominee) {
                state.voted[slug] = String(result.nominee);
                delete state.picks[slug];
                if (result.status === 'locked') kept += 1; else accepted += 1;
                return;
            }

            const category = categoryBySlug(slug);
            problems.push(`${category ? category.name : slug}: ${result.message || FALLBACK_ERROR}`);
        });

        if (body && body.next_opens_at !== undefined) state.nextOpensAt = body.next_opens_at;
        state.keptNote = kept > 0 ? 'Some categories already had a vote today, so your earlier choice there was kept.' : '';
        return { problems, accepted };
    }

    async function submitVotes() {
        if (state.submitting || !isComplete()) return;
        const votes = {};
        state.open.forEach((category) => { votes[category.slug] = Number(state.picks[category.slug]); });
        state.submitting = true;
        state.error = '';
        state.processingLabel = 'Casting your votes...';
        state.view = 'processing';
        render();
        let body = null;
        let failure = '';

        try {
            body = await api(payload.endpoint, { method: 'POST', body: { votes } });
            if (body.success === false) failure = body.message || FALLBACK_ERROR;
        } catch (err) {
            body = err.data || null;
            failure = failureOf(err, FALLBACK_ERROR);
        }

        const { problems, accepted } = applyResults(body);
        state.submitting = false;
        refreshOpen();

        if (state.open.length === 0) {
            state.noticeKind = accepted > 0 ? 'submitted' : 'already';
            state.view = 'notice';
        } else {
            state.error = problems.length ? problems.join(' ') : (failure || FALLBACK_ERROR);
            state.index = 0;
            state.view = 'review';
        }

        render();
    }

    nomineesEl.addEventListener('click', (event) => {
        if (state.animating) return;
        const button = event.target.closest('[data-nominee-id]');
        if (!button) return;
        const category = state.open[state.index];
        state.picks[category.slug] = button.dataset.nomineeId;

        // Brief selection pop before advancing, so the choice registers visually.
        button.classList.add('akd-vote-nominee--pop');
        window.setTimeout(() => advanceAfterSelection(), 160);
    });

    prevBtn.addEventListener('click', () => {
        if (state.index === 0 || state.animating) return;
        transitionStep(state.index - 1, 'back');
    });

    nextBtn.addEventListener('click', () => {
        if (state.animating) return;

        if (state.index < state.open.length - 1) {
            transitionStep(state.index + 1, 'forward');
            return;
        }

        if (isComplete()) {
            state.error = '';
            state.view = 'review';
            render();
        } else {
            showHint();
        }
    });

    if (canHover) {
        tooltipAnchor.addEventListener('mouseenter', openTooltip);
        tooltipAnchor.addEventListener('mouseleave', closeTooltip);
        infoBtn.addEventListener('focus', openTooltip);
        infoBtn.addEventListener('blur', closeTooltip);
        // Prevent a stray click (trackpad taps register as click too) from fighting the hover state.
        infoBtn.addEventListener('click', (event) => event.preventDefault());
    } else {
        infoBtn.addEventListener('click', (event) => {
            event.stopPropagation();
            if (!tooltipEl.hidden) {
                closeTooltip();
            } else {
                openTooltip();
            }
        });

        document.addEventListener('click', (event) => {
            if (!tooltipEl.hidden && !tooltipAnchor.contains(event.target)) {
                closeTooltip();
            }
        });

        document.addEventListener('scroll', closeTooltip, { passive: true });
    }

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') closeTooltip();
    });

    reviewGridEl.addEventListener('click', (event) => {
        const button = event.target.closest('[data-review-index]');
        if (!button) return;
        goToCategory(Number(button.dataset.reviewIndex));
    });

    submitBtn.addEventListener('click', () => submitVotes());
    refreshOpen();

    if (!schedule.accepting) {
        state.view = 'notice';
        state.noticeKind = 'paused';
    } else if (state.open.length === 0) {
        state.view = 'notice';
        state.noticeKind = 'already';
    }

    render();
}

// =============================================================================
// Runoffs: one card per tied category, only the tied nominees on the ballot.
// =============================================================================
const SCOPE_NOTE = 'Only members who voted in this category can vote in its runoff.';

function initRunoffs() {
    const app = document.querySelector('[data-runoff-app]');
    if (!app) return;
    const dataScript = app.querySelector('[data-runoff-data]');
    const listEl = app.querySelector('[data-runoff-list]');
    if (!dataScript || !listEl) return;
    let data;

    try {
        data = JSON.parse(dataScript.textContent);
    } catch (err) {
        return;
    }

    const runoffs = (data.runoffs || []).map((runoff) => ({ ...runoff, pick: null, error: '', submitting: false }));
    if (!runoffs.length) return;

    function stateLabel(r) {
        if (r.votedToday) return 'Voted today';
        if (!r.eligible) return 'Not eligible';
        if (r.period === 'scheduled') return 'Opens soon';
        if (r.period === 'active') return r.accepting ? 'Open' : 'Closed for today';
        return 'Closed';
    }

    function noteFor(r) {
        const when = whenText(r.nextOpensAt);
        const closes = whenText(r.windowClosesAt);
        if (r.votedToday) return `You've voted in this runoff today.${when ? ` You can vote again from ${when}.` : ''}`;
        if (!r.eligible) return SCOPE_NOTE;
        if (r.period === 'scheduled') return when ? `This runoff opens ${when}.` : 'This runoff has not opened yet.';
        if (!r.accepting) return `Runoff voting is closed for now.${when ? ` It reopens ${when}.` : ''}`;
        return `Pick the nominee you want to win. You can vote once a day while this runoff is open.${closes ? ` Today's window closes ${closes}.` : ''}`;
    }

    function cardMarkup(r, index) {
        if (r.period === 'closed' && !r.votedToday) return '';
        const interactive = r.eligible && r.accepting && !r.votedToday && !r.submitting;
        const selectedId = r.votedToday || r.pick;

        const nominees = r.ballot.map((nominee) => {
            const selected = nominee.id === selectedId;
            return `
                <li>
                    <button type="button"
                        class="akd-vote-nominee${selected ? ' akd-vote-nominee--selected' : ''}"
                        data-runoff="${index}" data-nominee-id="${escapeHtml(nominee.id)}"
                        aria-pressed="${selected ? 'true' : 'false'}" ${interactive ? '' : 'disabled'}
                    >
                        ${nomineeArt(nominee.image)}
                        ${nomineeText(nominee)}
                        ${selected ? '<i class="fa-solid fa-circle-check akd-vote-nominee__check" aria-hidden="true"></i>' : ''}
                    </button>
                </li>
            `;
        }).join('');

        const canVote = r.eligible && r.accepting && !r.votedToday;

        return `
            <article class="akd-runoff__card">
                <header class="akd-runoff__head">
                    <h3 class="akd-runoff__title">${escapeHtml(r.name)}</h3>
                    <span class="akd-runoff__state">${escapeHtml(stateLabel(r))}</span>
                </header>
                <p class="akd-runoff__note">${escapeHtml(noteFor(r))}</p>
                <ul class="akd-vote-nominees" role="list">${nominees}</ul>
                ${r.error ? `<p class="akd-runoff__error" role="alert">${escapeHtml(r.error)}</p>` : ''}
                ${canVote ? `
                    <div class="akd-runoff__actions">
                        <button type="button" class="akd-award-btn akd-award-btn--primary" data-runoff-submit="${index}"
                            ${r.pick && !r.submitting ? '' : 'disabled'}>
                            ${r.submitting ? 'Casting...' : 'Cast runoff vote'}
                        </button>
                    </div>
                ` : ''}
            </article>
        `;
    }

    function render() {
        listEl.innerHTML = runoffs.map(cardMarkup).join('');
    }

    function applyResult(r, body) {
        const result = body && body.results ? body.results[r.slug] : null;

        if (!result) {
            r.error = (body && body.message) || FALLBACK_ERROR;
            return;
        }

        if (body.next_opens_at !== undefined) r.nextOpensAt = body.next_opens_at;

        if (SETTLED.includes(result.status) && result.nominee) {
            r.votedToday = String(result.nominee);
            r.pick = null;
            return;
        }

        r.error = result.message || FALLBACK_ERROR;
    }

    async function submitRunoff(index) {
        const r = runoffs[index];
        if (!r || r.submitting || !r.pick) return;
        const body = { votes: { [r.slug]: Number(r.pick) } }; // read before the card re-renders
        r.submitting = true;
        r.error = '';
        render();

        try {
            applyResult(r, await api(data.endpoint, { method: 'POST', body }));
        } catch (err) {
            if (err.data && err.data.results) {
                applyResult(r, err.data);
            } else {
                r.error = failureOf(err, FALLBACK_ERROR);
            }
        } finally {
            r.submitting = false;
        }

        render();
    }

    listEl.addEventListener('click', (event) => {
        const nominee = event.target.closest('[data-runoff][data-nominee-id]');

        if (nominee) {
            const r = runoffs[Number(nominee.dataset.runoff)];
            if (!r || r.submitting) return;
            r.pick = nominee.dataset.nomineeId;
            r.error = '';
            render();
            return;
        }

        const submit = event.target.closest('[data-runoff-submit]');
        if (submit) submitRunoff(Number(submit.dataset.runoffSubmit));
    });

    render();
}

document.addEventListener('DOMContentLoaded', () => {
    initVoting();
    initRunoffs();
});

export default initVoting;