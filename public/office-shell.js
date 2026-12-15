/* Module links navigate to page-owned ribbons; commands keep their original form owners. */
document.querySelectorAll('[data-office-shell]').forEach(shell => {
    const main = shell.querySelector('main');
    const tabs = [...shell.querySelectorAll('[data-tab]')];
    const panels = [...shell.querySelectorAll('[data-panel]')];
    const current = panels.find(panel => !panel.hidden);
    const toggles = [...shell.querySelectorAll('[data-disclose]')];
    const toggleFor = id => toggles.find(button => button.dataset.disclose === id);
    const setDisclosure = (button, open) => {
        button.setAttribute('aria-expanded', String(open));
        document.getElementById(button.dataset.disclose).classList.toggle('open', open);
        if (open && button.dataset.disclose === 'office-actions') {
            current.querySelector('[aria-current="page"]')?.scrollIntoView({block:'nearest',inline:'nearest',behavior:'auto'});
        }
    };
    const choose = tab => {
        tabs.forEach(link => {
            const active = link === tab;
            link.classList.toggle('selected', active);
            link.setAttribute('aria-selected', String(active));
            link.tabIndex = active ? 0 : -1;
        });
        panels.forEach(panel => { panel.hidden = panel.dataset.panel !== tab.dataset.tab; });
        shell.querySelector('[data-section-name]').textContent = tab.textContent;
        const active = shell.querySelector('[data-panel="'+tab.dataset.tab+'"] [aria-current="page"]');
        active?.scrollIntoView({block:'nearest',inline:'nearest',behavior:'auto'});
    };
    shell.classList.add('interactive');
    shell.querySelector('.office-tabs').setAttribute('role', 'tablist');
    panels.forEach(panel => panel.setAttribute('role', 'tabpanel'));
    tabs.forEach(tab => {
        tab.setAttribute('role', 'tab');
        // Module pills follow their existing href; only the loaded page sets its home.
    });
    choose(tabs.find(tab => tab.classList.contains('selected')));
    toggles.forEach(button => button.addEventListener('click', () => {
        const open = button.getAttribute('aria-expanded') !== 'true';
        toggles.forEach(other => setDisclosure(other, open && other === button));
    }));
    shell.querySelector('.office-tools').addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            const open = toggles.find(button => button.getAttribute('aria-expanded') === 'true');
            if (open) { setDisclosure(open, false); open.focus(); }
            return;
        }
        if (event.target.matches('input,select,textarea')) return;
        const tab = event.target.closest('[data-tab]');
        const panel = event.target.closest('[data-panel]');
        if (tab && event.key === ' ') { event.preventDefault(); tab.click(); return; }
        if (!tab && !panel) return;
        const controls = tab ? tabs : [...panel.querySelectorAll('a,button')];
        const i = controls.indexOf(event.target.closest('a,button'));
        const positions = { ArrowRight: (i + 1) % controls.length, ArrowLeft: (i + controls.length - 1) % controls.length, Home: 0, End: controls.length - 1 };
        if (!(event.key in positions)) return;
        event.preventDefault();
        const next = controls[positions[event.key]];
        next.focus();
    });

    // Ribbon destination identity is local to each module, including page actions.
    const linkKey = control => {
        if (!control.matches('a[href]')) return null;
        const target = new URL(control.getAttribute('href'), document.baseURI);
        target.pathname = target.pathname.replace(/\/+$/, '') || '/';
        target.searchParams.sort();
        return target.href;
    };
    panels.forEach(panel => {
        const seen = new Set();
        panel.querySelectorAll('a[href]').forEach(link => {
            const key = linkKey(link);
            if (seen.has(key)) link.remove();
            else seen.add(key);
        });
        panel.querySelectorAll('.ribbon-group').forEach(group => {
            if (!group.querySelectorAll('a,button,form').length) group.remove();
        });
    });
    function addCommands(caption, commands) {
        const seen = new Set([...current.querySelectorAll('a[href]')].map(linkKey));
        commands = commands.filter(([control]) => {
            const key = linkKey(control);
            if (key !== null && seen.has(key)) {
                control.remove();
                return false;
            }
            if (key !== null) seen.add(key);
            return true;
        });
        if (!commands.length) return;
        const group = document.createElement('div');
        group.className = 'ribbon-group';
        const row = document.createElement('div');
        row.className = 'commands';
        for (const [source, icon] of commands) {
            const control = source;
            const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            const use = document.createElementNS(svg.namespaceURI, 'use');
            use.setAttribute('href', '#office-' + icon);
            svg.append(use);
            svg.setAttribute('aria-hidden', 'true');
            control.prepend(svg);
            row.append(control);
        }
        const label = document.createElement('small');
        label.textContent = caption;
        group.append(row, label);
        current.append(group);
    }
    const output = [...main.querySelectorAll('[data-print],a[href*="export=xlsx"]')];
    const combined = main.querySelector('[data-all-reports-open]');
    if (combined) output.push(combined);
    addCommands('Output', output.map(control => [control, control.matches('[data-print]') ? 'print' : 'out']));
    addCommands('Page actions', [...main.querySelectorAll('.page-header a.button:not([href*="export=xlsx"]):not([data-keep-in-header])')].map(link => [link, 'list']));

    const filter = main.querySelector('form.filter');
    if (filter) filter.id ||= 'office-page-filter-form';
    if (main.querySelector('[data-dashboard], .chart-table')) {
        const buttons = ['Table', 'Charts'].map(label => {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = label;
            button.dataset.chartView = label.toLowerCase();
            return [button, label === 'Table' ? 'grid' : 'list'];
        });
        addCommands('View', buttons);
        window.medcareView(buttons.map(([button]) => button), main);
    }
});

// Keep native date constraints in step with edits before Apply is pressed.
document.querySelectorAll('.activity-filter').forEach(form => {
    const { from, to } = form.elements;
    from.addEventListener('input', () => { to.min = from.value; });
    to.addEventListener('input', () => { from.max = to.value || '9999-12-31'; });
});

// Print complete audit notes, then restore the user's expansion choices.
let activityPrintDetails = [];
window.addEventListener('beforeprint', () => {
    activityPrintDetails = [...document.querySelectorAll('.activity-details details:not([open]), .adjustment-reason details:not([open])')];
    activityPrintDetails.forEach(details => { details.open = true; });
});
window.addEventListener('afterprint', () => {
    activityPrintDetails.forEach(details => { details.open = false; });
    activityPrintDetails = [];
});
