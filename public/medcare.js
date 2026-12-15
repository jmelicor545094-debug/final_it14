function formatMoney(value) {
    if (value === null || value === undefined || value === '') return '₱0.00';
    const text = String(value).replace(/,/g, '').trim();
    if (!/^\-?\d+(?:\.\d+)?$/.test(text)) return '₱0.00';
    const negative = text.startsWith('-');
    const absolute = negative ? text.slice(1) : text;
    const amount = new Intl.NumberFormat('en-PH', {style: 'currency', currency: 'PHP', minimumFractionDigits: 2, maximumFractionDigits: 2}).format(Number(absolute));
    return negative ? '-' + amount : amount;
}

function formatQty(value, allowFractions = false) {
    if (value === null || value === undefined || value === '') return '—';
    const text = String(value).replace(/,/g, '').trim();
    if (!/^\-?\d+(?:\.\d+)?$/.test(text)) return '—';
    const number = Number(text);
    return new Intl.NumberFormat('en-PH', {
        minimumFractionDigits: 0,
        maximumFractionDigits: allowFractions ? 6 : 0
    }).format(number);
}

if (typeof window !== 'undefined') {
    window.formatMoney = formatMoney;
    window.formatQty = formatQty;
}

document.querySelectorAll('[data-confirmation-dialog]').forEach((dialog) => {
    const message = dialog.querySelector('[data-confirmation-message]');
    const cancelButton = dialog.querySelector('[data-confirmation-cancel]');
    const proceedButton = dialog.querySelector('[data-confirmation-proceed]');
    let pending = null;
    let confirmedForm = null;

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (event.defaultPrevented || form === confirmedForm) return;

        const submitter = event.submitter;
        const confirmation = submitter?.dataset.confirm ?? form.dataset.confirm;
        if (!confirmation) return;

        event.preventDefault();
        if (dialog.open) return;

        pending = {form, submitter, trigger: submitter ?? document.activeElement};
        message.textContent = confirmation;
        proceedButton.textContent = submitter?.textContent.trim() || 'Confirm';
        const destructive = submitter?.classList.contains('danger') ?? false;
        proceedButton.classList.toggle('danger', destructive);
        proceedButton.classList.toggle('primary', !destructive);
        dialog.showModal();
        cancelButton.focus();
    });

    function dismiss() {
        const trigger = pending?.trigger;
        pending = null;
        dialog.close();
        trigger?.focus();
    }

    cancelButton.addEventListener('click', dismiss);
    dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        dismiss();
    });
    proceedButton.addEventListener('click', () => {
        if (!pending) return;

        const {form, submitter} = pending;
        dismiss();
        confirmedForm = form;
        try {
            // Keep the clicked button's name/value and run native validation again.
            form.requestSubmit(submitter ?? undefined);
        } finally {
            confirmedForm = null;
        }
    });
});

document.querySelectorAll('[data-print]').forEach((button) => {
    button.addEventListener('click', () => window.print());
});

document.querySelectorAll('[data-stock-adjustment]').forEach((form) => {
    const batch = form.querySelector('[name="batch_id"]');
    const direction = form.querySelector('[name="direction"]');
    const quantity = form.querySelector('[name="quantity"]');
    const reason = form.querySelector('[name="reason"]');
    const notes = form.querySelector('[name="notes"]');
    const noteLabel = form.querySelector('[data-adjustment-note-label]');
    const noteHelp = form.querySelector('#adjustment-note-help');
    const details = form.querySelector('[data-adjustment-details]');
    const batchFields = details.querySelectorAll('[data-batch-detail]');

    function updateQuantityLimit() {
        const selected = batch.selectedOptions[0];
        const balance = selected?.dataset.balance;
        const decreasing = direction.value === 'decrease' && balance !== undefined;
        quantity.max = decreasing ? String(Math.min(Number(balance), 1000000)) : '1000000';
        quantity.setCustomValidity(decreasing && Number(quantity.value) > Number(balance)
            ? 'Decrease quantity cannot exceed the batch balance of ' + balance + '.'
            : '');
    }

    function updateBatchDetails() {
        const selected = batch.selectedOptions[0];
        details.hidden = !batch.value;
        batchFields.forEach((field) => {
            field.textContent = selected?.dataset[field.dataset.batchDetail] ?? '';
        });
        updateQuantityLimit();
    }

    function updateNoteRequirement() {
        const explanationRequired = reason.value === 'other';
        noteLabel.textContent = explanationRequired ? 'Explanation (required)' : 'Note (optional)';
        noteHelp.hidden = !explanationRequired;
        notes.required = explanationRequired;
        notes.setCustomValidity(explanationRequired && !notes.value.trim()
            ? 'Enter an explanation when you select Other.'
            : '');
    }

    batch.addEventListener('change', updateBatchDetails);
    direction.addEventListener('change', updateQuantityLimit);
    quantity.addEventListener('input', updateQuantityLimit);
    reason.addEventListener('change', updateNoteRequirement);
    notes.addEventListener('input', updateNoteRequirement);
    updateBatchDetails();
    updateNoteRequirement();
});

document.querySelectorAll('form[data-item-expiry-default]').forEach((form) => {
    const category = form.querySelector('[name="category_id"]');
    const tracking = form.querySelector('[name="expiry_tracked"]');
    let chosen = tracking.value !== '';

    function applyCategoryDefault() {
        if (!chosen) tracking.value = category.selectedOptions[0]?.dataset.expiryDefault ?? '';
    }

    tracking.addEventListener('change', () => {
        chosen = tracking.value !== '';
        applyCategoryDefault();
    });
    category.addEventListener('change', applyCategoryDefault);
    applyCategoryDefault();
});

document.querySelectorAll('form[data-sku-preview-url]').forEach((form) => {
    const category = form.querySelector('[name="category_id"]');
    const mode = form.querySelector('[name="sku_mode"]');
    const sku = form.querySelector('[name="code"]');
    const reservation = form.querySelector('[name="sku_reservation"]');
    const status = form.querySelector('#item-code-help');
    const retry = form.querySelector('[data-sku-retry]');
    const save = form.querySelector('.form-actions button');
    const csrf = form.querySelector('[name="_token"]').value;
    let requestVersion = 0;
    let customSku = mode.value === 'custom' ? sku.value : '';

    async function refreshSku(keepPreview = false) {
        const version = ++requestVersion;
        const isCustom = mode.value === 'custom';
        sku.readOnly = !isCustom;
        sku.required = isCustom;
        retry.hidden = true;
        if (isCustom) {
            reservation.value = '';
            sku.value = customSku;
            status.textContent = 'Enter your custom SKU.';
            save.disabled = false;
            return;
        }
        if (keepPreview && category.value && reservation.value && sku.value) return;

        save.disabled = true;
        sku.value = '';
        reservation.value = '';
        if (!category.value) {
            status.textContent = 'Select a category to preview the SKU.';
            return;
        }

        status.textContent = 'Generating an SKU preview…';
        try {
            const response = await fetch(form.dataset.skuPreviewUrl, {
                method: 'POST',
                headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf},
                body: JSON.stringify({category_id: category.value}),
            });
            if (!response.ok) throw new Error('SKU preview request failed');
            const preview = await response.json();
            if (version !== requestVersion) return;

            sku.value = preview.code;
            reservation.value = preview.reservation;
            status.textContent = 'Auto-generated. This SKU will be saved with the item.';
            save.disabled = false;
        } catch {
            if (version !== requestVersion) return;
            status.textContent = 'Could not generate an SKU preview. Retry or choose Custom SKU.';
            retry.hidden = false;
        }
    }

    sku.addEventListener('input', () => {
        if (mode.value === 'custom') customSku = sku.value;
    });
    category.addEventListener('change', () => {
        if (mode.value === 'auto') refreshSku();
    });
    mode.addEventListener('change', () => refreshSku());
    retry.addEventListener('click', () => refreshSku());
    form.addEventListener('submit', (event) => {
        if (mode.value === 'auto' && !reservation.value) event.preventDefault();
    });
    refreshSku(true);
});

document.querySelectorAll('[data-line-form]').forEach((form) => {
    const list = form.querySelector('[data-lines]');
    const template = form.querySelector('template');
    const add = form.querySelector('[data-add-line]');
    const orderMode = form.querySelector('[data-order-mode]');
    const orderSearch = form.querySelector('[data-order-search]');
    const orderResults = form.querySelector('[data-order-results]');
    const orderOptions = Array.from(form.querySelector('[data-order-options]')?.content.children ?? []);
    const optionsById = new Map(orderOptions.map((option) => [option.value, option]));
    let nextIndex = Math.max(-1, ...Array.from(list.children, (row) => Number(row.dataset.line))) + 1;

    function filterOrderItems() {
        const term = orderSearch.value.trim().toLowerCase();
        const matches = orderOptions.filter((option) =>
            (orderMode.value === 'all' || option.dataset.lowStock === '1')
            && option.dataset.search.toLowerCase().includes(term)
        );
        const matchedIds = new Set(matches.map((option) => option.value));

        list.querySelectorAll('[data-order-item]').forEach((select) => {
            const selected = optionsById.get(select.value);
            const choices = selected && !matchedIds.has(selected.value) ? [selected, ...matches] : matches;
            select.replaceChildren(select.options[0], ...choices.map((option) => option.cloneNode(true)));
            select.value = selected?.value ?? '';
        });

        if (matches.length) {
            orderResults.textContent = matches.length === 1 ? '1 matching item.' : matches.length + ' matching items.';
        } else {
            orderResults.textContent = orderMode.value === 'low'
                ? 'No matching low-stock items. Try All active items.'
                : 'No active items match this search.';
        }
    }

    function syncRows() {
        const rows = list.querySelectorAll('[data-line]');
        rows.forEach((row) => {
            row.querySelector('[data-remove-line]').disabled = rows.length === 1;
            const date = row.querySelector('input[data-expiry]');
            if (!date) return;
            const item = row.querySelector('select').selectedOptions[0];
            const expires = item?.dataset.expiry === '1';
            row.querySelector('input[data-lot]').required = item?.dataset.batchTracked === '1';
            date.required = expires;
            date.disabled = !expires;
            if (!expires) date.value = '';
        });
        add.disabled = rows.length >= 30;
    }

    add.addEventListener('click', () => {
        if (list.children.length >= 30) return;
        const row = template.content.querySelector('[data-line]').cloneNode(true);
        row.dataset.line = nextIndex;
        row.querySelectorAll('[name]').forEach((field) => {
            field.name = field.name.replace('INDEX', nextIndex);
        });
        const lot = row.querySelector('input[data-lot]');
        if (lot) {
            lot.id = 'lot-' + nextIndex;
            row.querySelector('label[for="lot-INDEX"]').htmlFor = lot.id;
        }
        nextIndex++;
        list.append(row);
        syncRows();
        if (orderMode) filterOrderItems();
        row.querySelector('select').focus();
    });

    list.addEventListener('click', (event) => {
        const button = event.target.closest('[data-remove-line]');
        if (!button || list.children.length < 2) return;
        button.closest('[data-line]').remove();
        syncRows();
        add.focus();
    });

    list.addEventListener('change', (event) => {
        syncRows();
        if (orderMode && event.target.matches('[data-order-item]')) filterOrderItems();
    });
    syncRows();
    if (orderMode) {
        orderMode.addEventListener('change', filterOrderItems);
        orderSearch.addEventListener('input', filterOrderItems);
        filterOrderItems();
    }
});

// Unit dropdown progressive enhancement. Hints are generated from the server configuration.
document.querySelectorAll('select[data-item-unit]').forEach(select => {
    const helper = document.getElementById(select.dataset.unitHelpTarget);
    if (!helper) return;
    const updateUnitHint = () => {
        helper.textContent = select.selectedOptions[0]?.dataset.unitHint || 'Select a unit to describe the reorder level.';
    };
    select.addEventListener('change', updateUnitHint);
    updateUnitHint();
});
