// resources/js/admin/anaa-overview.js
// Anime Awards > Overview. Four tabs: Overview (rendered by PHP), Phases and Winners & history (read-only),
// and Community Picks. Every rule is enforced by the server; this only shows what it returns.

import { useModal } from '../modules/modal';
import { initAnaaHistory } from './anaa-history';
import { initAnaaPicks } from './anaa-picks';
import { initAnaaComms } from './anaa-comms';

export function initAnaaOverview() {
    const root = document.getElementById('akdAnaaOverview');
    const dataEl = document.getElementById('akdAnaaOverviewData');
    if (!root || !dataEl) return;
    const boot = JSON.parse(dataEl.textContent || '{}') || {};
    const modal = useModal();
    const panels = {};
    root.querySelectorAll('[data-aw-panel]').forEach((panel) => { panels[panel.dataset.awPanel] = panel; });
    const tabs = Array.from(root.querySelectorAll('[data-aw-tab]'));
    const history = initAnaaHistory({ phases: panels.phases, winners: panels.winners });
    const picks = initAnaaPicks({ panel: panels.picks, boot, modal });
    const comms = initAnaaComms({ panel: panels.communications });

    function setTab(name, { focus = false } = {}) {
        if (!panels[name]) return;

        tabs.forEach((button) => {
            const active = button.dataset.awTab === name;
            button.setAttribute('aria-selected', String(active));
            button.tabIndex = active ? 0 : -1;
            if (active && focus) button.focus();
        });

        Object.entries(panels).forEach(([key, panel]) => { panel.hidden = key !== name; });
        if (name === 'phases') history.showPhases();
        if (name === 'winners') history.showWinners();
        if (name === 'picks') picks.show();
        if (name === 'communications') comms.show();
        window.history.replaceState(null, '', name === 'overview' ? window.location.pathname : `#${name}`);
    }

    tabs.forEach((button) => {
        button.addEventListener('click', () => setTab(button.dataset.awTab));

        button.addEventListener('keydown', (event) => {
            const order = tabs.map((item) => item.dataset.awTab);
            const current = order.indexOf(tabs.find((item) => item.getAttribute('aria-selected') === 'true')?.dataset.awTab);
            let next = null;
            if (event.key === 'ArrowRight') next = order[(current + 1) % order.length];
            else if (event.key === 'ArrowLeft') next = order[(current - 1 + order.length) % order.length];
            else if (event.key === 'Home') next = order[0];
            else if (event.key === 'End') next = order[order.length - 1];

            if (next) {
                event.preventDefault();
                setTab(next, { focus: true });
            }
        });
    });

    const hash = window.location.hash.slice(1);
    setTab(panels[hash] ? hash : 'overview');
}