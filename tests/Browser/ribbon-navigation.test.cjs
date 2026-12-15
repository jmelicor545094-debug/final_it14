const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {runInNewContext} = require('node:vm');

test('initial ribbon reflects the page home and module links navigate normally', () => {
    const source = readFileSync('public/office-shell.js','utf8');
    const start = source.indexOf('    const choose = tab => {');
    const end = source.indexOf('\n    };',start) + '\n    };'.length;
    const tabs = ['Inventory','Reports'].map(name => ({
        dataset:{tab:name},textContent:name,classList:{toggle(){}},setAttribute(){},
    }));
    const panels = tabs.map(tab => ({dataset:{panel:tab.dataset.tab},hidden:false}));
    const calls = [];
    const shell = {querySelector: selector => selector === '[data-section-name]'
        ? {} : {scrollIntoView: options => calls.push(options)}};
    runInNewContext(source.slice(start,end)+'\nchoose(tabs[1]);', {tabs,panels,shell});
    assert.equal(panels[0].hidden,true);
    assert.equal(panels[1].hidden,false);
    assert.equal(calls.length,1);
    assert.equal(calls[0].inline,'nearest');
    assert.equal(calls[0].behavior,'auto');
    assert.doesNotMatch(source,/tab\.addEventListener\('click'/);
    assert.doesNotMatch(source,/if \(tab\) choose\(next\)/);
});

test('ribbon leaves search in the original filter form and avoids duplicate filter commands', () => {
    const source = readFileSync('public/office-shell.js','utf8');
    assert.doesNotMatch(source,/bar\.append|addCommands\('Filter'|jump\('Filters'/);
    assert.match(source,/not\(\[data-keep-in-header\]\)/);
});
