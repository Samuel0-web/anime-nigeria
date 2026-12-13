// resources/js/admin/anaa-results.js
// The Review & results page: tabs, then one module per tab. A tab announces itself with an `aw:show` event
// on its panel, so a tab can load its data when it is shown.
import { initNominations } from './anaa-nominations';
import { initVoting } from './anaa-voting';
import { initResultsTab } from './anaa-results-tab';

function initTabs(root) {
    const tabs = Array.from(root.querySelectorAll('[data-aw-tab]'));
    const panels = new Map(Array.from(root.querySelectorAll('[data-aw-panel]')).map((p) => [p.dataset.awPanel, p]));

    const show = (key, focus = false) => {
        tabs.forEach((tab) => {
            const on = tab.dataset.awTab === key;
            tab.setAttribute('aria-selected', String(on));
            tab.tabIndex = on ? 0 : -1;
            if (on && focus) tab.focus();
        });
        panels.forEach((panel, name) => { panel.hidden = name !== key; });
        panels.get(key)?.dispatchEvent(new CustomEvent('aw:show'));
    };

    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => show(tab.dataset.awTab));
        tab.addEventListener('keydown', (event) => {
            const step = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;
            if (step === 0) return;
            event.preventDefault();
            show(tabs[(index + step + tabs.length) % tabs.length].dataset.awTab, true);
        });
    });

    const fromHash = window.location.hash.slice(1);
    if (panels.has(fromHash)) show(fromHash);
}

export function initAnaaResults() {
    const root = document.getElementById('akdAnaaResults');
    const dataNode = document.getElementById('akdAnaaResultsData');
    if (!root || !dataNode) return;
    let bootstrap;

    try {
        bootstrap = JSON.parse(dataNode.textContent);
    } catch {
        bootstrap = { loadError: true, edition: null };
    }

    const panel = (key) => root.querySelector(`[data-aw-panel="${key}"]`);
    initNominations(panel('nominations'), bootstrap);
    initVoting(panel('voting'), bootstrap);
    initResultsTab(panel('results'), bootstrap);
    initTabs(root);
}