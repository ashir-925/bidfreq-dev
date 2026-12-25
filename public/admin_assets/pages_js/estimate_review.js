(() => {
    const dialog = document.getElementById('review-evidence-preview');
    const photos = new Map(Array.from(document.querySelectorAll('[data-file-number]'), (photo) => [photo.dataset.previewFile, photo]));
    let previewOpener;

    document.addEventListener('click', (event) => {
        const opener = event.target.closest('[data-preview-file]');
        const photo = photos.get(opener?.dataset.previewFile);
        if (!dialog || !photo || dialog.open) return;
        previewOpener = opener;
        const image = dialog.querySelector('img');
        const source = photo.querySelector('img')?.src;
        image.hidden = !source;
        if (source) image.src = source;
        else image.removeAttribute('src');
        dialog.querySelector('[data-preview-fallback]').hidden = Boolean(source);
        dialog.querySelector('h2').textContent = '#' + photo.dataset.fileNumber + ' · ' + photo.dataset.fileName;
        dialog.querySelector('[data-preview-download]').href = photo.dataset.fileDownload;
        dialog.showModal();
    });
    dialog?.querySelector('[data-close-preview]').addEventListener('click', () => dialog.close());
    dialog?.addEventListener('close', () => previewOpener?.focus());
    dialog?.querySelector('img').addEventListener('error', (event) => {
        event.currentTarget.hidden = true;
        dialog.querySelector('[data-preview-fallback]').hidden = false;
    });
    document.querySelectorAll('[data-evidence-links]').forEach((group) => {
        group.addEventListener('change', (event) => {
            if (!event.target.matches('[data-link-file]')) return;
            const chip = Array.from(group.querySelectorAll('[data-evidence-chip]'))
                .find((item) => item.dataset.evidenceChip === event.target.value);
            if (chip) chip.hidden = !event.target.checked;
        });
    });

    function openEditor(toggle, open) {
        const editor = document.getElementById(toggle.dataset.lineEditor);
        editor.hidden = !open;
        toggle.setAttribute('aria-expanded', String(open));
        return editor;
    }

    document.getElementById('review-lines')?.addEventListener('click', (event) => {
        const toggle = event.target.closest('[data-line-editor]');
        if (toggle) openEditor(toggle, toggle.getAttribute('aria-expanded') !== 'true');
    });

    const add = document.getElementById('add-review-line');
    if (!add) return;
    const container = document.getElementById('review-lines');
    const template = document.getElementById('review-line-template');
    const originalCount = Number(add.dataset.nextIndex);
    const addCustom = document.getElementById('add-custom-review-line');
    const library = document.getElementById('review-tasks');
    const catalog = Array.from(library.content.querySelectorAll('button'));
    const pickers = new WeakMap();
    let resultCount = 0;

    function mountPicker(field) {
        const wrapper = document.createElement('div');
        wrapper.className = 'review-picker';
        field.after(wrapper);
        const search = document.createElement('input');
        search.className = 'input';
        search.type = 'search';
        search.placeholder = library.dataset.searchPlaceholder;
        search.setAttribute('aria-label', field.getAttribute('aria-label'));
        if (field.id) {
            search.id = field.id;
            field.removeAttribute('id');
        }
        search.setAttribute('aria-expanded', 'false');
        const results = document.createElement('div');
        results.className = 'review-picker__results';
        results.id = 'review-task-results-' + ++resultCount;
        search.setAttribute('aria-controls', results.id);
        results.hidden = true;
        wrapper.append(search, results);
        let current = catalog.find((option) => option.dataset.taskId === field.value);
        const selectionLabel = () => current ? current.dataset.taskId + ' · ' + current.dataset.taskName : field.value;
        search.value = selectionLabel();
        pickers.set(field, search);

        function close() {
            search.value = selectionLabel();
            search.setAttribute('aria-expanded', 'false');
            results.hidden = true;
        }

        function render(query) {
            const terms = query.toLowerCase().trim().split(/\s+/);
            const matches = catalog.filter((option) => terms.every((term) =>
                (option.dataset.taskId + ' ' + option.dataset.taskName).toLowerCase().includes(term)));
            results.replaceChildren(...matches.slice(0, 40).map((option) => {
                const choice = option.cloneNode(true);
                choice.addEventListener('click', () => {
                    current = option;
                    field.value = option.dataset.taskId;
                    field.dispatchEvent(new Event('change', { bubbles: true }));
                    search.focus();
                    close();
                });
                return choice;
            }));
            if (!matches.length) results.textContent = 'No matching Library tasks.';
            search.setAttribute('aria-expanded', 'true');
            results.hidden = false;
        }

        search.addEventListener('focus', () => { search.select(); render(''); });
        search.addEventListener('click', () => { if (results.hidden) render(''); });
        search.addEventListener('input', () => render(search.value));
        wrapper.addEventListener('focusout', (event) => { if (!wrapper.contains(event.relatedTarget)) close(); });
        wrapper.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !results.hidden) {
                event.preventDefault();
                search.focus();
                close();
            }
            if (['ArrowDown', 'ArrowUp'].includes(event.key)) {
                event.preventDefault();
                if (results.hidden) render('');
                const options = [...results.querySelectorAll('button')];
                const currentIndex = options.indexOf(event.target);
                const step = event.key === 'ArrowDown' ? 1 : -1;
                const next = currentIndex === -1 && step === -1 ? options.length - 1 : currentIndex + step;
                if (next < 0) search.focus();
                else options[next]?.focus();
            }
            if (event.key === 'Enter' && event.target === search) {
                event.preventDefault();
                if (!results.hidden) results.querySelector('button')?.click();
            }
        });
        return search;
    }

    function parseDecimal(value, digits) {
        if (!new RegExp('^\\d{1,' + digits + '}(?:\\.\\d{1,6})?$').test(value)) return null;
        const [whole, fraction = ''] = value.split('.');
        return BigInt(whole + fraction.padEnd(6, '0'));
    }

    function updateLine(row, changed = false) {
        const source = row.querySelector('[data-review-field="pricing_kind"]');
        const custom = source.value === 'custom';
        row.querySelectorAll('[data-show-pricing]').forEach((group) => {
            group.hidden = group.dataset.showPricing !== source.value;
            group.querySelectorAll('input, select').forEach((input) => { input.disabled = group.hidden; });
        });
        row.querySelector('[data-rate-label]').textContent = custom ? 'Unit rate (USD)' : 'Admin rate (USD)';
        row.querySelector('[data-confirmation-label]').textContent = custom ? 'Confirm unit and quantity' : 'Confirm Library unit and quantity';
        const description = row.querySelector('[data-review-field="description"]');
        if (custom && changed && !description.value) description.value = row.dataset.defaultDescription || '';

        const quantity = parseDecimal(row.querySelector('[data-review-field="quantity"]').value, 8);
        const rate = parseDecimal(row.querySelector('[data-review-field="rate"]').value, 10);
        const output = row.querySelector('[data-line-total]');
        if (changed) output.dataset.flagged = 'false';
        if (row.querySelector('[data-review-field="exclude"]')?.checked) {
            output.textContent = 'Excluded';
        } else if (output.dataset.flagged === 'true' || quantity === null || quantity === 0n || rate === null) {
            output.textContent = '—';
        } else {
            const cents = (quantity * rate + 5000000000n) / 10000000000n;
            output.textContent = '$' + (cents / 100n).toLocaleString('en-US') + '.' + String(cents % 100n).padStart(2, '0');
        }
    }

    function updateExclusion(row) {
        const fields = row.querySelector('[data-exclusion-fields]');
        if (!fields) return;
        const excluded = row.querySelector('[data-review-field="exclude"]').checked;
        const reason = fields.querySelector('select');
        const note = fields.querySelector('textarea');
        fields.hidden = !excluded;
        reason.disabled = note.disabled = !excluded;
        reason.required = excluded;
        note.required = excluded && reason.value === 'other';
        fields.querySelector('[data-exclusion-note-label]').textContent = note.required ? 'Explanation (required)' : 'Explanation (optional)';
    }

    function mountRow(row) {
        const task = row.querySelector('[data-review-field="task_id"]');
        const search = mountPicker(task);
        updateLine(row);
        updateExclusion(row);
        return search;
    }

    const form = document.getElementById('estimate-review-form');
    const release = document.getElementById('verify-estimate');
    const releaseStatus = document.getElementById('verify-estimate-status');
    function markUnsaved() {
        release.disabled = true;
        releaseStatus.textContent = 'Unsaved changes. Save your review to enable Verify & Send.';
        document.querySelectorAll('[data-restore-line] button').forEach((button) => {
            button.disabled = true;
            button.title = 'Save the current review before restoring an item.';
        });
    }
    form.addEventListener('invalid', (event) => {
        const editor = event.target.closest('tr[hidden]');
        const toggle = editor && container.querySelector('[data-line-editor="' + editor.id + '"]');
        if (toggle) openEditor(toggle, true);
    }, true);
    form.addEventListener('input', (event) => {
        if (event.target.name) markUnsaved();
    });
    form.addEventListener('formdata', ({ formData }) => {
        const rows = Array.from(container.querySelectorAll('[data-review-line-fields]'), (row) =>
            Object.fromEntries(Array.from(row.querySelectorAll('[data-review-field]'))
                .filter((field) => !field.disabled && (field.type !== 'checkbox' || field.checked))
                .map((field) => [field.dataset.reviewField, field.value])));
        for (const name of new Set(formData.keys())) {
            if (name.startsWith('lines[')) formData.delete(name);
        }
        formData.set('review_lines_json', JSON.stringify(rows));
    });
    document.addEventListener('change', (event) => {
        if (event.target.form === form && event.target.name) markUnsaved();
    });
    container.querySelectorAll('[data-review-line-fields]').forEach(mountRow);
    container.addEventListener('input', (event) => {
        const row = event.target.closest('[data-review-line-fields]');
        if (row && event.target.matches('[data-review-field="quantity"], [data-review-field="rate"]')) updateLine(row, true);
    });
    container.addEventListener('change', (event) => {
        if (event.target.matches('[data-review-field="pricing_kind"]')) updateLine(event.target.closest('[data-review-line-fields]'), true);
        if (event.target.matches('[data-review-field="exclude"], [data-review-field="exclusion_reason"]')) {
            const row = event.target.closest('[data-review-line-fields]');
            updateExclusion(row);
            updateLine(row);
        }
    });
    container.addEventListener('click', (event) => {
        const button = event.target.closest('[data-resolve-line]');
        if (!button) return;
        const target = button.dataset.resolveLine;
        if (target === 'evidence') {
            location.hash = 'submitted-evidence';
            document.querySelector('#submitted-evidence button')?.focus({ preventScroll: true });
            return;
        }
        const rowToggle = button.closest('tr').querySelector('[data-line-editor]');
        const field = openEditor(rowToggle, true).querySelector('[data-review-field="' + target + '"]');
        const options = field?.closest('details');
        if (options) options.open = true;
        (pickers.get(field) ?? field)?.focus();
    });

    function nameRows() {
        Array.from(container.querySelectorAll('[data-added-line]')).forEach((row, index) => {
            row.querySelectorAll('[data-review-field]').forEach((input) => {
                input.name = 'lines[' + (originalCount + index) + '][' + input.dataset.reviewField + ']';
            });
        });
    }
    function addRow(kind) {
        const row = template.content.firstElementChild.cloneNode(true);
        row.dataset.addedLine = '';
        row.querySelector('[data-review-field="pricing_kind"]').value = kind;
        container.append(row);
        nameRows();
        const search = mountRow(row.querySelector('[data-review-line-fields]'));
        (kind === 'custom' ? row.querySelector('[data-review-field="description"]') : search).focus();
        markUnsaved();
    }

    container.addEventListener('click', (event) => {
        if (!event.target.closest('[data-remove-line]')) return;
        event.target.closest('[data-added-line]').remove();
        nameRows();
        markUnsaved();
    });
    add.addEventListener('click', () => addRow('library'));
    addCustom.addEventListener('click', () => addRow('custom'));
    if (container.querySelector('[data-added-line]')) markUnsaved();
})();
