const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {runInNewContext} = require('node:vm');

test('unit helper uses the selected server hint and handles the placeholder without changing form values', () => {
    const source = readFileSync('public/medcare.js','utf8');
    const script = source.slice(source.indexOf('// Unit dropdown progressive enhancement.'));
    const handlers = {};
    const helper = {textContent:''};
    const select = {
        value:'box',dataset:{unitHelpTarget:'reorder-unit-help'},
        selectedOptions:[{dataset:{unitHint:'Counted in boxes'}}],
        addEventListener:(name,handler) => { handlers[name] = handler; },
    };
    runInNewContext(script, {document:{
        querySelectorAll: selector => { assert.equal(selector,'select[data-item-unit]'); return [select]; },
        getElementById: id => { assert.equal(id,'reorder-unit-help'); return helper; },
    }});
    assert.equal(helper.textContent,'Counted in boxes');
    assert.equal(select.value,'box');
    select.selectedOptions = [{dataset:{unitHint:'Counted in pairs'}}];
    handlers.change();
    assert.equal(helper.textContent,'Counted in pairs');
    select.selectedOptions = [];
    handlers.change();
    assert.equal(helper.textContent,'Select a unit to describe the reorder level.');
});
