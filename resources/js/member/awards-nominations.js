// ANAA Nomination workspace: category select -> search -> select entry -> review -> submit.
// The server is the source of truth: it decides who may nominate, when, and the one nomination per category
// per UTC day. This script presents the shortlist it is given and sends the nomination; it never decides a rule.

import { api } from '../modules/api';
import { formatDate } from '../modules/user-time';

const FALLBACK_ERROR = 'Something went wrong. Please try again.';

function initNominationWorkspace() {
    const root = document.querySelector('[data-nomination-workspace]');
    if (!root) return;
    const dataScript = root.querySelector('[data-nomination-data]');
    if (!dataScript) return;
    let data;

    try {
        data = JSON.parse(dataScript.textContent);
    } catch (err) {
        return;
    }

    const categories = data.categories || [];
    const categoryEntries = data.categoryEntries || {};
    if (!categories.length) return;
    const schedule = data.window || {};
    const categoryListEl = root.querySelector('[data-nomination-category-list]');
    const searchWrap = root.querySelector('.akd-nomination-panel__search');
    const searchInput = root.querySelector('[data-nomination-search]');
    const resultsEl = root.querySelector('[data-nomination-results]');
    const reviewEl = root.querySelector('[data-nomination-review]');
    const submittedWrap = root.querySelector('[data-nomination-submitted]');
    const submittedListEl = root.querySelector('[data-nomination-submitted-list]');

    const state = {
        activeCategory: categories[0].slug,
        search: '',
        selected: null,                              // entry pending submission
        submitting: false,
        error: '',
        nominated: { ...(data.nominatedToday || {}) }, // slug -> entry id, this member's nominations today
        nextOpensAt: schedule.nextOpensAt || null,
    };

    function categoryBySlug(slug) {
        return categories.find((c) => c.slug === slug);
    }

    function entryFor(slug, id) {
        return (categoryEntries[slug] || []).find((entry) => entry.id === String(id)) || null;
    }

    // One nomination per category per UTC day: once made, the category is locked until the server's next window.
    function isLocked(slug) {
        return Boolean(state.nominated[slug]);
    }

    function escapeHtml(value) {
        const div = document.createElement('div');
        div.textContent = String(value ?? '');
        return div.innerHTML;
    }

    const utcFormat = new Intl.DateTimeFormat('en-GB', {
        day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: 'UTC',
    });

    // The member's own time zone when the shared helper can format it, otherwise UTC.
    function whenText(iso) {
        if (!iso) return '';

        try {
            const text = formatDate(iso, { hour: 'numeric', minute: '2-digit' });
            if (text) return text;
        } catch (err) {
            // fall through to UTC
        }

        const date = new Date(iso);

        return Number.isNaN(date.getTime()) ? '' : `${utcFormat.format(date)} UTC`;
    }

    function entryMarkup(entry) {
        return `
            <div class="akd-nomination-review__entry">
                <span class="akd-nomination-review__entry-title">${escapeHtml(entry.title)}</span>
                ${entry.subtitle ? `<span class="akd-nomination-review__entry-subtitle">${escapeHtml(entry.subtitle)}</span>` : ''}
            </div>
        `;
    }

    function renderCategoryList() {
        categoryListEl.innerHTML = categories.map((category) => {
            const active = category.slug === state.activeCategory;
            const nominated = isLocked(category.slug);
            const classes = [
                'akd-nomination-categories__item',
                active ? 'akd-nomination-categories__item--active' : '',
                nominated ? 'akd-nomination-categories__item--done' : '',
            ].filter(Boolean).join(' ');

            return `
                <li>
                    <button type="button" class="${classes}" data-category="${escapeHtml(category.slug)}">
                        <span class="akd-nomination-categories__name">${escapeHtml(category.name)}</span>
                        ${nominated ? '<i class="fa-solid fa-check" aria-hidden="true"></i>' : ''}
                    </button>
                </li>
            `;
        }).join('');
    }

    function renderPanel() {
        const slug = state.activeCategory;
        const category = categoryBySlug(slug);
        if (!category) return;
        searchInput.value = state.search;
        resultsEl.innerHTML = ''; // only the final branch fills it again, so it can never linger under a card

        if (isLocked(slug)) {
            const entry = entryFor(slug, state.nominated[slug]) || { title: 'Your pick', subtitle: '' };
            const when = whenText(state.nextOpensAt);
            searchWrap.hidden = true;
            resultsEl.hidden = true;
            reviewEl.hidden = false;
            reviewEl.innerHTML = `
                <div class="akd-nomination-review__card akd-nomination-review__card--locked">
                    <p class="akd-nomination-review__note">You've made your nomination in this category today.${when ? ` You can nominate again from ${escapeHtml(when)}.` : ''}</p>
                    ${entryMarkup(entry)}
                </div>
            `;
            return;
        }

        if (!schedule.accepting) {
            const when = whenText(state.nextOpensAt);
            searchWrap.hidden = true;
            resultsEl.hidden = true;
            reviewEl.hidden = false;
            reviewEl.innerHTML = `
                <div class="akd-nomination-review__card">
                    <p class="akd-nomination-review__note">${when ? `Nominations are closed for now. They reopen ${escapeHtml(when)}.` : 'Nominations are closed.'}</p>
                </div>
            `;
            return;
        }

        searchWrap.hidden = false;

        if (state.selected) {
            resultsEl.hidden = true;
            reviewEl.hidden = false;
            reviewEl.innerHTML = `
                <div class="akd-nomination-review__card">
                    <p class="akd-nomination-review__label">Your nomination</p>
                    <p class="akd-nomination-review__category">${escapeHtml(category.name)}</p>
                    ${entryMarkup(state.selected)}
                    ${state.error ? `<p class="akd-nomination-review__note" role="alert">${escapeHtml(state.error)}</p>` : ''}
                    <div class="akd-nomination-review__actions">
                        <button type="button" class="akd-award-btn akd-award-btn--ghost" data-action="change">Change</button>
                        <button type="button" class="akd-award-btn akd-award-btn--primary" data-action="submit">Submit nomination</button>
                    </div>
                </div>
            `;
            return;
        }

        reviewEl.hidden = true;
        resultsEl.hidden = false;
        const pool = categoryEntries[slug] || [];
        const query = state.search.trim().toLowerCase();
        const matches = query ? pool.filter((entry) => (
                entry.title.toLowerCase().includes(query)
                || (entry.subtitle || '').toLowerCase().includes(query)
            ))
            : pool;

        if (!matches.length) {
            resultsEl.innerHTML = `
                <li class="akd-nomination-results__empty">
                    <p>No eligible entries found.</p>
                    <p class="akd-nomination-results__empty-hint">Check the spelling or review the eligibility requirements above.</p>
                </li>
            `;
            return;
        }

        resultsEl.innerHTML = matches.map((entry) => `
            <li>
                <button type="button" class="akd-nomination-result" data-entry-id="${escapeHtml(entry.id)}">
                    <span class="akd-nomination-result__title">${escapeHtml(entry.title)}</span>
                    ${entry.subtitle ? `<span class="akd-nomination-result__subtitle">${escapeHtml(entry.subtitle)}</span>` : ''}
                </button>
            </li>
        `).join('');
    }

    function renderSubmitted() {
        const slugs = categories.map((c) => c.slug).filter(isLocked);
        submittedWrap.hidden = slugs.length === 0;

        submittedListEl.innerHTML = slugs.map((slug) => {
            const category = categoryBySlug(slug);
            const entry = entryFor(slug, state.nominated[slug]);
            if (!category || !entry) return '';

            return `
                <li class="akd-nomination-submitted__item">
                    <div>
                        <span class="akd-nomination-submitted__category">${escapeHtml(category.name)}</span>
                        <span class="akd-nomination-submitted__title">${escapeHtml(entry.title)}</span>
                    </div>
                    <span class="akd-nomination-submitted__status">
                        <i class="fa-solid fa-circle-check" aria-hidden="true"></i> Submitted today
                    </span>
                </li>
            `;
        }).join('');
    }

    function render() {
        renderCategoryList();
        renderPanel();
        renderSubmitted();
    }

    async function submitNomination(button) {
        if (state.submitting || !state.selected) return;
        const slug = state.activeCategory;
        const entry = state.selected; // read before the button changes
        state.submitting = true;
        state.error = '';
        button.disabled = true;
        button.textContent = 'Submitting...';

        try {
            const res = await api(data.endpoint, { method: 'POST', body: { category: slug, nominee: Number(entry.id) } });

            if (res.success === false) {
                state.error = res.message || FALLBACK_ERROR;
            } else {
                state.nominated[slug] = String(res.nominee ?? entry.id);
                state.nextOpensAt = res.next_opens_at ?? state.nextOpensAt;
                state.selected = null;
                state.search = '';
            }
        } catch (err) {
            const body = err.data || {};

            if (err.status === 409 && body.nominated) {
                // Already nominated here today (another tab or device): show it as locked.
                state.nominated[slug] = String(body.nominated);
                state.nextOpensAt = body.next_opens_at ?? state.nextOpensAt;
                state.selected = null;
            } else {
                state.error = err.status === 0
                    ? "You're offline. Please check your connection and try again."
                    : (body.message || FALLBACK_ERROR);
            }
        } finally {
            state.submitting = false;
        }

        render();
    }

    categoryListEl.addEventListener('click', (event) => {
        const button = event.target.closest('[data-category]');
        if (!button || state.submitting) return;
        state.activeCategory = button.dataset.category;
        state.search = '';
        state.selected = null;
        state.error = '';
        render();
    });

    searchInput.addEventListener('input', (event) => {
        state.search = event.target.value;
        renderPanel();
    });

    resultsEl.addEventListener('click', (event) => {
        const button = event.target.closest('[data-entry-id]');
        if (!button) return;
        const entry = entryFor(state.activeCategory, button.dataset.entryId);
        if (!entry) return;
        state.selected = entry;
        state.error = '';
        renderPanel();
    });

    reviewEl.addEventListener('click', (event) => {
        const button = event.target.closest('[data-action]');
        if (!button) return;

        if (button.dataset.action === 'change' && !state.submitting) {
            state.selected = null;
            state.error = '';
            renderPanel();
            return;
        }

        if (button.dataset.action === 'submit') {
            submitNomination(button);
        }
    });

    render();
}

document.addEventListener('DOMContentLoaded', initNominationWorkspace);
export default initNominationWorkspace;