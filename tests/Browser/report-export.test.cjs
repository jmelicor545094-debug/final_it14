const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {runInNewContext} = require('node:vm');
function fixture(fromValue='2026-11-14',toValue='2026-12-13',supported=true) {
    const calls=[];
    const node = () => ({handlers:{},addEventListener(event,fn){this.handlers[event]=fn;},focus(options){calls.push(this);this.focusOptions=options;}});
    const trigger=node(),close=node(),from=node(),to=node(),form=node(),dialog=node();
    from.value=fromValue;to.value=toValue;
    from.setCustomValidity=value=>{from.error=value;};
    form.elements={from,to};
    form.checkValidity=()=>!from.error;
    form.reportValidity=()=>{form.reported=true;};
    dialog.querySelector=selector=>selector==='[data-all-reports-form]'?form:close;
    if (supported) dialog.showModal=()=>{dialog.open=true;};
    dialog.close=()=>{dialog.open=false;dialog.handlers.close();};
    const document={querySelector:()=>trigger,getElementById:()=>dialog};
    runInNewContext(readFileSync('public/report-export.js','utf8'),{document});
    return {trigger,close,from,to,form,dialog,calls};
}
test('combined export opens a keyboard-friendly dialog, retains defaults, closes and restores focus',()=>{
    const f=fixture();let prevented=false;
    f.trigger.handlers.click({preventDefault(){prevented=true;}});
    assert.equal(prevented,true);assert.equal(f.dialog.open,true);
    assert.equal(f.calls.at(-1),f.from);
    assert.equal(f.from.value,'2026-11-14');assert.equal(f.to.value,'2026-12-13');
    f.close.handlers.click();assert.equal(f.dialog.open,false);assert.equal(f.calls.at(-1),f.trigger);assert.equal(f.trigger.focusOptions.preventScroll,true);
    assert.doesNotMatch(readFileSync('public/report-export.js','utf8'),/addEventListener\(['"]cancel/);
});
test('combined export blocks reversed or longer-than-366 ranges and clears errors after correction',()=>{
    for (const [from,to,invalid] of [
        ['2026-12-13','2026-12-12',true],['2025-01-01','2026-01-02',true],
        ['2025-01-01','2026-01-01',false],['2026-12-13','2026-12-13',false],
    ]) {
        const f=fixture(from,to);let prevented=false;
        f.form.handlers.submit({preventDefault(){prevented=true;}});
        assert.equal(prevented,invalid);
        if (invalid) assert.match(f.from.error,/at most 366 days/);
        f.from.value='2026-12-13';f.to.value='2026-12-13';f.from.handlers.input();
        assert.equal(f.from.error,'');
    }
});
test('without dialog support the existing GET link remains available for default export',()=>{
    const f=fixture(undefined,undefined,false);
    assert.equal(f.trigger.handlers.click,undefined);
});
