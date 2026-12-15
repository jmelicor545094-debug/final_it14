const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');

test('text controls exclude native checkboxes and radios from full-width styling', () => {
    const css = readFileSync('public/medcare.css','utf8');
    assert.doesNotMatch(css, /(?:^|\n)input, select, textarea\s*\{/);
    assert.match(css, /input:where\(:not\(\[type\]\)/);
    for (const type of ['text','search','number','date','email','password','tel','url']) {
        assert.ok(css.includes('[type='+type+']'), type);
    }
    assert.match(css, /input\[type=checkbox\], input\[type=radio\]\s*\{[^}]*width:18px;[^}]*height:18px;[^}]*min-width:18px;[^}]*min-height:18px;[^}]*flex:0 0 18px;[^}]*accent-color:var\(--check-accent\)/s);
    assert.match(css, /--check-accent: #0F6E56/);
    assert.match(css, /--check-accent:var\(--mint\)/);
    assert.match(css, /\.inline-check, \.low-stock-filter\s*\{[^}]*display:inline-flex;[^}]*align-items:center;[^}]*gap:8px;[^}]*min-height:36px/s);
    assert.match(css, /input\[type=checkbox\]:focus-visible, input\[type=radio\]:focus-visible/);
});

test('inventory keeps one aligned action row and stacks it at phone width', () => {
    const css = readFileSync('public/items.css','utf8');
    const blade = readFileSync('resources/views/items.blade.php','utf8');
    assert.match(blade, /class="filter no-print item-filters"/);
    assert.match(blade, /class="item-filter-actions"/);
    assert.match(css, /\.item-filter-actions\s*\{[^}]*grid-column:1 \/ -1;[^}]*display:flex;[^}]*align-items:center;[^}]*gap:12px;[^}]*flex-wrap:wrap/s);
    assert.match(css, /\.low-stock-filter\s*\{[^}]*white-space:nowrap/s);
    assert.match(css, /@media \(max-width:639px\)[\s\S]*\.item-filter-actions\s*\{[^}]*flex-direction:column/s);
    assert.match(css, /@media print[\s\S]*\.no-print/);
});
