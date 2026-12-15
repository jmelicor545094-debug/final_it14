const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');

test('expiry threshold overrides the generic filter grid and stacks at phone width', () => {
    const css = readFileSync('public/expiry-settings.css','utf8');
    assert.match(css, /\.expiry-threshold-form\s*\{[^}]*display:grid;[^}]*grid-template-columns:minmax\(0,1fr\) max-content;[^}]*align-items:end/s);
    assert.match(css, /\.expiry-threshold-actions\s*\{[^}]*grid-column:2;[^}]*grid-row:1;[^}]*justify-self:end;[^}]*align-self:end/s);
    assert.match(css, /\.expiry-threshold-form \.field\s*\{[^}]*max-width:70ch/s);
    assert.match(css, /\.expiry-admin-note\s*\{[^}]*grid-column:2;[^}]*grid-row:2/s);
    assert.match(css, /@media \(max-width:639px\)[\s\S]*grid-template-columns:minmax\(0,1fr\)/);
    assert.match(css, /@media \(max-width:639px\)[\s\S]*grid-row:auto/);
    assert.match(css, /\.expiry-threshold-form button\s*\{\s*width:100%/);
});
