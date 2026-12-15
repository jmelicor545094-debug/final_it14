// Progressive enhancement: without dialog support the link downloads the default range.
function bindReportExport(document) {
    const trigger = document.querySelector('[data-all-reports-open]');
    const dialog = document.getElementById('all-reports-dialog');
    if (!trigger || !dialog || typeof dialog.showModal !== 'function') return;
    const form = dialog.querySelector('[data-all-reports-form]');
    const {from,to} = form.elements;
    const validate = () => {
        from.setCustomValidity('');
        const first = Date.parse(from.value + 'T00:00:00Z');
        const last = Date.parse(to.value + 'T00:00:00Z');
        if (Number.isFinite(first) && Number.isFinite(last) && (first > last || (last-first)/86400000 + 1 > 366)) {
            from.setCustomValidity('Choose a From date on or before To, with a range of at most 366 days.');
        }
    };
    from.addEventListener('input',validate);
    to.addEventListener('input',validate);
    form.addEventListener('submit',event => {
        validate();
        if (!form.checkValidity()) { event.preventDefault(); form.reportValidity(); }
    });
    trigger.addEventListener('click',event => {
        event.preventDefault();
        validate();
        dialog.showModal();
        from.focus();
    });
    dialog.querySelector('[data-all-reports-close]').addEventListener('click',() => dialog.close());
    dialog.addEventListener('close',() => trigger.focus({preventScroll:true}));
    // Native dialog handles Escape and the keyboard focus boundary.
}
bindReportExport(document);
