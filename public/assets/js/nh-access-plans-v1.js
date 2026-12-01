(() => {
    'use strict';
    const root = document.querySelector('#nh-plans.nh-access-v1');
    if (!root || root.dataset.accessReady === '1') return;
    const tablist = root.querySelector('[role="tablist"]');
    const tabs = Array.from(root.querySelectorAll('[data-nh-access-tab]'));
    const panels = Array.from(root.querySelectorAll('[data-nh-access-panel]'));
    if (!tablist || tabs.length !== 2 || panels.length !== 2) return;
    root.dataset.accessReady = '1';
    const activate = (tab, focus = false) => {
        tabs.forEach(item => {
            const selected = item === tab;
            item.setAttribute('aria-selected', String(selected));
            item.tabIndex = selected ? 0 : -1;
        });
        panels.forEach(panel => { panel.hidden = panel.dataset.nhAccessPanel !== tab.dataset.nhAccessTab; });
        if (focus) tab.focus();
    };
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => activate(tab));
        tab.addEventListener('keydown', event => {
            let next;
            if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') next = (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
            else if (event.key === 'Home') next = 0;
            else if (event.key === 'End') next = tabs.length - 1;
            else return;
            event.preventDefault();
            activate(tabs[next], true);
        });
    });
    activate(tabs[0]);
    root.classList.add('nh-access-v1--ready');
    tablist.hidden = false;

    // Reuse the existing registration modal. Do not select or persist a paid plan.
    root.addEventListener('click', event => {
        const link = event.target.closest('a[data-nh-register]');
        if (!link || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
        const role = link.dataset.nhRegister;
        if (!['patient', 'private_doctor', 'clinic'].includes(role)) return;
        const modal = document.getElementById('authorization-block');
        const bootstrap = window.bootstrap;
        if (!modal || !bootstrap?.Modal) return; // Real feedback URL remains available.
        const switcher = modal.querySelector('[data-auth-switch="register"]');
        const field = Array.from(modal.querySelectorAll('input[name="request_type"]')).find(input => input.value === role);
        if (!switcher || !field || field.disabled) return;
        event.preventDefault();
        switcher.click();
        field.checked = true;
        field.dispatchEvent(new Event('change', { bubbles: true }));
        bootstrap.Modal.getOrCreateInstance(modal).show(link);
    });
})();
