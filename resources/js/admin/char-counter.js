// resources/js/admin/char-counter.js
// A visual character counter for text inputs and textareas. A control opts in with data-count-max="N"
// (the form helpers add it when you pass `max`); its field must be an element with [data-field] that
// contains a [data-counter]. The server remains the judge of length: this only shows where you are.

const NEAR = 0.9;

// Code points, not UTF-16 units, to match the server's mb_strlen(); trimmed, because the server trims.
export const countCharacters = (value) => Array.from(String(value ?? '').trim()).length;

export function counterMarkup(id, max) {
    return `
        <span class="akd-aw-counter" data-counter aria-hidden="true">0 / ${max}</span>
        <span class="visually-hidden" id="${id}-limit">Maximum ${max} characters.</span>`;
}

export function updateCounter(control) {
    const counter = control.closest('[data-field]')?.querySelector('[data-counter]');
    const max = Number(control.dataset.countMax);
    if (!counter || !max) return;
    const length = countCharacters(control.value);
    counter.textContent = `${length} / ${max}`;
    counter.classList.toggle('is-near', length >= max * NEAR && length <= max);
    counter.classList.toggle('is-over', length > max);
}

// Sets every counter under `root` to its control's current length (call after rendering).
export function refreshCounters(root) {
    root.querySelectorAll('[data-count-max]').forEach(updateCounter);
}

// Keeps counters live as the user types. Call once per root (a page, or a modal's form).
export function watchCounters(root) {
    root.addEventListener('input', (event) => {
        if (event.target.matches?.('[data-count-max]')) updateCounter(event.target);
    });

    refreshCounters(root);
}