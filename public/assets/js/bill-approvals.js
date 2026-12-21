/**
 * Purpose: Reloads a Bill approvals list when its status or page-size dropdown changes; search and paging run on the server.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
'use strict';

document.querySelectorAll('select[data-autosubmit]').forEach((select) => {
    select.addEventListener('change', () => select.form.submit());
});

const viewToggle = document.querySelector('[data-bill-view-toggle]');
if (viewToggle) {
    const defaultView = viewToggle.dataset.billViewDefault === 'list' ? 'list' : 'cards';

    const readView = () => {
        try {
            const stored = localStorage.getItem('billApprovals.view');
            return stored === 'list' || stored === 'cards' ? stored : defaultView;
        } catch {
            return defaultView;
        }
    };

    const writeView = (view) => {
        try {
            localStorage.setItem('billApprovals.view', view);
        } catch {
            // Storage is blocked; the choice still applies for this page view.
        }
    };

    const applyView = (view) => {
        document.querySelectorAll('[data-bill-view-panel]').forEach((panel) => {
            panel.hidden = panel.dataset.billViewPanel !== view;
        });
        document.querySelectorAll('[data-bill-view]').forEach((button) => {
            const active = button.dataset.billView === view;
            button.classList.toggle('view-toggle__button--active', active);
            button.setAttribute('aria-pressed', String(active));
        });
    };

    applyView(readView());

    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-bill-view]');
        if (!button || !button.closest('[data-bill-view-toggle]')) {
            return;
        }
        const view = button.dataset.billView === 'list' ? 'list' : 'cards';
        writeView(view);
        applyView(view);
    });
}
