const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { runInNewContext } = require('node:vm');

test('printing expands long audit and adjustment notes and restores only those it opened', () => {
    const events = {};
    const collapsed = [{ open: false }, { open: false }];
    const alreadyOpen = { open: true };
    const source = readFileSync('public/office-shell.js', 'utf8');
    const script = source.slice(source.indexOf('// Print complete audit notes'));
    runInNewContext(script, {
        window: { addEventListener: (name, callback) => { events[name] = callback; } },
        document: {
            querySelectorAll: selector => {
                assert.equal(selector, '.activity-details details:not([open]), .adjustment-reason details:not([open])');
                return collapsed;
            },
        },
    });
    events.beforeprint();
    assert.ok(collapsed.every(note => note.open));
    events.afterprint();
    assert.ok(collapsed.every(note => !note.open));
    assert.equal(alreadyOpen.open, true);
});
