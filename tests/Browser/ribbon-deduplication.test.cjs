const {test} = require('node:test');
const assert = require('node:assert/strict');
const {execute} = require('../Fixtures/ribbon-dom.cjs');
const a = (text,href) => ({tag:'a',text,attributes:{href}});
const panel = (name,groups,current=false) => ({name,groups,current});

// Exercises the actual office-shell.js builder, rather than a copy of its logic.
test('module links win over matching page actions and no empty action divider appears', () => {
    const {current} = execute({panels:[panel('Operations',[[a('Purchase orders','/orders'),a('Create purchase order','/orders/create')]],true)],
        output:[],actions:[a('Create purchase order','http://localhost/orders/create/'),a('All orders','/orders')]});
    assert.deepEqual(current.querySelectorAll('a[href]').map(l=>l.textContent),['Purchase orders','Create purchase order']);
    assert.equal(current.children.length,1);
});

test('output commands retain their order and distinct filtered URLs remain distinct', () => {
    const {current} = execute({panels:[panel('Reports',[[a('Stock summary','/reports/stock')]],true)],
        output:[{tag:'button',text:'Print current page',attributes:{'data-print':''}},
            a('Export Excel','/reports/stock?q=tray&export=xlsx'),a('Export Excel','http://localhost/reports/stock?export=xlsx&q=tray')],
        actions:[a('Low stock','/reports/stock?status=low')]});
    assert.deepEqual(current.querySelectorAll('a,button,form').map(l=>l.textContent),['Stock summary','Print current page','Export Excel','Low stock']);
    assert.ok(current.children.every(g=>g.querySelectorAll('a,button,form').length));
});

test('duplicate module definitions drop empty groups without touching other sections', () => {
    const {panels} = execute({panels:[panel('Operations',[[a('Transactions','/transactions/history')],[a('History shortcut','http://localhost/transactions/history/')]],true),
        panel('Reports',[[a('Stock summary','/reports/stock')]])],output:[],actions:[]});
    assert.equal(panels[0].children.length,1);
    assert.equal(panels[1].querySelectorAll('a[href]').length,1);
});

test('matching labels with different destinations are never silently dropped', () => {
    const {current} = execute({panels:[panel('Operations',[[a('Stock','/stock/in')]],true)],output:[],actions:[a('Stock','/stock/out')]});
    assert.equal(current.querySelectorAll('a[href]').length,2);
});
