const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function loadFormatters() {
    const document = {querySelectorAll: () => [], addEventListener: () => {}};
    const window = {};
    vm.runInNewContext(fs.readFileSync('public/medcare.js', 'utf8'), {window, document, Intl, console, fetch: async () => ({ok: false})});
    return window;
}

test('formatMoney uses PHP pesos with commas and two decimals', () => {
    const {formatMoney} = loadFormatters();
    assert.equal(formatMoney('881192.86'), '₱881,192.86');
    assert.equal(formatMoney('9000'), '₱9,000.00');
    assert.equal(formatMoney('-1234.50'), '-₱1,234.50');
    assert.equal(formatMoney(null), '₱0.00');
});

test('formatQty groups quantities and supports fractional display', () => {
    const {formatQty} = loadFormatters();
    assert.equal(formatQty('9000'), '9,000');
    assert.equal(formatQty('9000.50', true), '9,000.5');
    assert.equal(formatQty(null), '—');
});
