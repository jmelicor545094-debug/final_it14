const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');

test('screen and print rules expose the monthly ledger in the intended views', () => {
    const css = readFileSync('public/medcare.css','utf8');
    assert.match(css,/\.plot-table[^}]*display:\s*none/);
    assert.match(css,/\[data-chart-view=table\] \.plot-table\s*\{\s*display:block/);
    const print = readFileSync('public/dashboard.css','utf8');
    assert.match(print,/#monthly-movements-table\s*\{\s*display:block !important/);
});
