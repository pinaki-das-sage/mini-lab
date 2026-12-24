/**
 * Purpose: Review form of the Team 2 page (mockup screens 10-18): loads the review draft of an upload, lets the
 * reviewer correct the values, choose the vendor and a GL account per line, save a draft and confirm the invoice.
 * The server decides what blocks confirmation; this page shows each problem next to its field.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
'use strict';

window.IngestionReview = (() => {
    const section = document.getElementById('review');
    if (!section) return { show() {} };
    const formElement = document.getElementById('review-form');
    const linesBody = document.getElementById('review-lines');
    const problemsBox = document.getElementById('review-problems');
    const stateBadge = document.getElementById('review-state');
    const savedNote = document.getElementById('review-saved');
    const saveButton = document.getElementById('review-save');
    const confirmButton = document.getElementById('review-confirm');
    const submitButton = document.getElementById('review-submit');
    const submitMessage = document.getElementById('review-submit-message');
    const addLineButton = document.getElementById('review-add-line');
    const HEADER = ['vendor_id', 'location', 'invoice_number', 'invoice_date', 'due_date', 'currency', 'base_currency', 'subtotal', 'tax', 'total'];
    const REVIEWABLE = ['UPLOADED', 'EXTRACTED', 'CONFIRMED'];

    let context = null;      // { api, csrf, canEdit, onChange }
    let current = null;      // the upload being reviewed
    let review = null;       // the last review response
    let lookups = null;      // { vendors, gl_accounts }
    let loading = 0;
    let dirty = false;
    let reviseMode = false;  // a confirmed invoice that is still EXTRACTED or REJECTED: changes go to /uploads/{id}/invoice

    async function request(path, options = {}) {
        const headers = { Accept: 'application/json', ...(options.headers || {}) };
        if (options.method && options.method !== 'GET') headers['X-CSRF-Token'] = context.csrf;
        const response = await fetch(context.api + path, { ...options, headers, credentials: 'same-origin' });
        const data = await response.json().catch(() => null);
        if (!response.ok) {
            const error = new Error((data && data.error) || `Request failed with HTTP ${response.status}.`);
            error.problems = (data && data.problems) || [];
            throw error;
        }
        return data;
    }

    function option(value, label) {
        const element = document.createElement('option');
        element.value = value;
        element.textContent = label;
        return element;
    }

    function vendorOptions(select) {
        select.replaceChildren(option('', 'Choose a vendor…'), ...lookups.vendors.map((vendor) =>
            option(String(vendor.id), `${vendor.name} (${vendor.code})${vendor.tax_id ? ' · ' + vendor.tax_id : ''}`)));
    }

    function glSelect(value) {
        const select = document.createElement('select');
        select.dataset.lineField = 'gl_account_id';
        select.append(option('', 'Choose…'), ...lookups.gl_accounts.map((account) => option(String(account.id), `${account.number} — ${account.name}`)));
        if (value != null && !lookups.gl_accounts.some((account) => account.id === value)) {
            select.append(option(String(value), `#${value} (not active)`));
        }
        select.value = value == null ? '' : String(value);
        return select;
    }

    function textInput(field, value, attributes = {}) {
        const element = document.createElement('input');
        element.dataset.lineField = field;
        element.value = value == null ? '' : String(value);
        Object.entries(attributes).forEach(([name, attribute]) => element.setAttribute(name, attribute));
        return element;
    }

    function lineRow(line, index) {
        const row = document.createElement('tr');
        const number = document.createElement('td');
        number.textContent = String(index + 1);
        row.appendChild(number);
        [
            textInput('description', line.description, { maxlength: '1000', 'aria-label': `Line ${index + 1} description` }),
            textInput('quantity', line.quantity, { inputmode: 'decimal', class: 'number-input', 'aria-label': `Line ${index + 1} quantity` }),
            textInput('unit_price', line.unit_price, { inputmode: 'decimal', class: 'number-input', 'aria-label': `Line ${index + 1} unit price` }),
            textInput('amount', line.amount, { inputmode: 'decimal', class: 'number-input', 'aria-label': `Line ${index + 1} amount` }),
            glSelect(line.gl_account_id),
            textInput('project_code', line.project_code, { maxlength: '50', placeholder: 'e.g. PRJ-104', 'aria-label': `Line ${index + 1} project` }),
        ].forEach((control) => {
            const td = document.createElement('td');
            if (control.dataset.lineField === 'gl_account_id') control.setAttribute('aria-label', `Line ${index + 1} GL account`);
            td.appendChild(control);
            row.appendChild(td);
        });
        const remove = document.createElement('td');
        const removeButton = document.createElement('button');
        removeButton.type = 'button';
        removeButton.className = 'button button--secondary button--small';
        removeButton.textContent = 'Remove';
        removeButton.setAttribute('aria-label', `Remove line ${index + 1}`);
        removeButton.addEventListener('click', () => {
            const lines = readDraft().lines;
            lines.splice(index, 1);
            renderLines(lines);
            changed();
        });
        remove.appendChild(removeButton);
        row.appendChild(remove);
        return row;
    }

    function renderLines(lines) {
        linesBody.replaceChildren(...lines.map(lineRow));
        if (!lines.length) {
            const row = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = 8;
            td.textContent = 'No lines yet. Add at least one.';
            row.appendChild(td);
            linesBody.appendChild(row);
        }
        updateLineSum();
    }

    /** The form as a draft for the API: empty fields are null, amounts stay text. */
    function readDraft() {
        const value = (name) => {
            const text = formElement.elements[name].value.trim();
            return text === '' ? null : text;
        };
        const draft = Object.fromEntries(HEADER.map((name) => [name, value(name)]));
        draft.vendor_id = draft.vendor_id === null ? null : Number(draft.vendor_id);
        draft.vendor_name = review && review.review ? review.review.vendor_name : null;
        draft.lines = [...linesBody.querySelectorAll('tr')].filter((row) => row.querySelector('[data-line-field]')).map((row) => {
            const line = {};
            row.querySelectorAll('[data-line-field]').forEach((control) => {
                const text = control.value.trim();
                line[control.dataset.lineField] = text === '' ? null : text;
            });
            line.gl_account_id = line.gl_account_id === null ? null : Number(line.gl_account_id);
            return line;
        });
        return draft;
    }

    function cents(text) {
        if (text == null || !/^\d+(\.\d{1,2})?$/.test(String(text).trim())) return null;
        const [whole, fraction = ''] = String(text).trim().split('.');
        return Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
    }

    function updateLineSum() {
        const lines = [...linesBody.querySelectorAll('[data-line-field="amount"]')].map((input) => cents(input.value));
        const subtotal = cents(formElement.elements.subtotal.value);
        const note = document.getElementById('review-line-sum');
        if (!lines.length || lines.some((value) => value === null)) {
            note.textContent = '';
            return;
        }
        const sum = lines.reduce((total, value) => total + value, 0);
        const text = `${Math.floor(sum / 100)}.${String(sum % 100).padStart(2, '0')}`;
        note.textContent = subtotal === null ? `Lines add up to ${text}`
            : (sum === subtotal ? `Lines add up to ${text}, matching the subtotal` : `Lines add up to ${text}; the subtotal is ${formElement.elements.subtotal.value.trim()}`);
        note.classList.toggle('is-mismatch', subtotal !== null && sum !== subtotal);
    }

    function formattedMoney(value) {
        const match = /^(\d{1,14})(?:\.(\d{1,2}))?$/.exec(String(value == null ? '' : value).trim());
        if (!match) return null;
        const whole = match[1].replace(/^0+(?=\d)/, '');
        return `${whole}.${(match[2] || '').padEnd(2, '0')}`;
    }

    function updateCurrencyConversion() {
        const transactionCurrency = formElement.elements.currency.value.trim().toUpperCase();
        const baseCurrency = formElement.elements.base_currency.value;
        document.getElementById('review-conversion-direction').textContent =
            `${transactionCurrency || '—'} → ${baseCurrency || '—'}`;

        const exchangeRate = document.getElementById('review-exchange-rate');
        const convertedTotal = document.getElementById('review-converted-total');
        if (!transactionCurrency || !baseCurrency) {
            exchangeRate.textContent = '—';
            convertedTotal.textContent = 'Choose both currencies to view a conversion.';
        } else if (transactionCurrency === baseCurrency) {
            exchangeRate.textContent = '1';
            const amount = formattedMoney(formElement.elements.total.value);
            convertedTotal.textContent = amount === null ? '—' : `${baseCurrency} ${amount}`;
        } else {
            exchangeRate.textContent = 'Rate unavailable';
            convertedTotal.textContent = 'Rate unavailable';
        }
    }

    function fill(response) {
        review = response;
        const draft = response.review;
        vendorOptions(formElement.elements.vendor_id);
        if (draft.vendor_id != null && !lookups.vendors.some((vendor) => vendor.id === draft.vendor_id)) {
            formElement.elements.vendor_id.append(option(String(draft.vendor_id), `#${draft.vendor_id} (not active)`));
        }
        HEADER.forEach((name) => {
            formElement.elements[name].value = draft[name] == null ? '' : String(draft[name]);
        });
        updateCurrencyConversion();
        const hint = document.getElementById('review-vendor-hint');
        const suggestion = response.vendor_suggestion;
        hint.textContent = draft.vendor_name
            ? `Read as "${draft.vendor_name}"${suggestion ? ` · matched by ${suggestion.matched_by === 'tax_id' ? 'tax ID' : 'name'}` : ' · no matching vendor; choose one (new vendors are added in Master Data)'} · Intacct: vendor.id`
            : 'Intacct: vendor.id';
        renderLines(draft.lines);
        showProblems(response.problems);
        const confirmed = response.invoice_id != null;
        reviseMode = context.canEdit && response.can_revise === true;
        const editable = reviseMode || (context.canEdit && !confirmed && ['UPLOADED', 'EXTRACTED'].includes(response.upload.status));
        const canSubmit = context.canSubmit && response.can_submit === true;
        const canResubmit = context.canSubmit && response.can_resubmit === true;
        formElement.querySelectorAll('input, select, textarea').forEach((control) => { control.disabled = !editable; });
        [saveButton, addLineButton].forEach((element) => { element.hidden = !editable; });
        confirmButton.hidden = !editable || reviseMode;
        submitButton.hidden = !(canSubmit || canResubmit);
        submitButton.textContent = canResubmit ? 'Resubmit for approval' : 'Submit for approval';
        submitButton.disabled = false;
        submitMessage.hidden = true;
        submitMessage.textContent = '';
        linesBody.querySelectorAll('button').forEach((element) => { element.hidden = !editable; });
        stateBadge.className = 'status status--' + (confirmed ? (response.invoice_status || 'CONFIRMED') : (response.can_confirm ? 'EXTRACTED' : 'UPLOADED'));
        stateBadge.textContent = confirmed
            ? (response.invoice_status_label || `Invoice #${response.invoice_id}`)
            : (response.can_confirm ? 'Ready to confirm' : 'Needs attention');
        document.getElementById('review-title').textContent = confirmed ? `Confirmed as invoice #${response.invoice_id}` : 'Check the extracted bill';
        document.getElementById('review-intro').textContent = confirmed
            ? (response.invoice_status === 'PENDING_APPROVAL'
                ? `Invoice #${response.invoice_id} has been submitted for approval and is read-only.`
                : (reviseMode
                    ? `Invoice #${response.invoice_id} can be corrected here. Save the changes, then ${canResubmit ? 'resubmit' : 'submit'} it for approval.`
                    : (canSubmit || canResubmit
                        ? `Invoice #${response.invoice_id} is confirmed and ready to ${canResubmit ? 'resubmit' : 'submit'} for approval.`
                        : `Invoice #${response.invoice_id} is read-only.`)))
            : (editable ? 'Compare with the document, correct any value, choose the vendor and a GL account for every line, then confirm. Saving keeps a draft.'
                : 'You can view this review; changing it needs the invoices update permission.');
        savedNote.textContent = response.source === 'saved' && response.saved_at ? `Draft saved ${response.saved_at}` : (confirmed ? '' : 'Not saved yet: values from the extraction');
        confirmButton.disabled = false;
        dirty = false;
    }

    function showProblems(problems) {
        formElement.querySelectorAll('[aria-invalid]').forEach((control) => control.removeAttribute('aria-invalid'));
        formElement.querySelectorAll('.field-problem').forEach((element) => element.remove());
        const list = problemsBox.querySelector('ul');
        list.replaceChildren(...problems.map((problem) => {
            const item = document.createElement('li');
            item.textContent = problem.message;
            return item;
        }));
        problemsBox.hidden = !problems.length;
        problems.forEach((problem) => {
            const control = controlFor(problem.field);
            if (!control) return;
            control.setAttribute('aria-invalid', 'true');
            const note = document.createElement('span');
            note.className = 'field-problem';
            note.textContent = problem.message;
            control.insertAdjacentElement('afterend', note);
        });
    }

    /** "invoice_date" or "lines[2].amount" to its form control. */
    function controlFor(field) {
        const line = /^lines\[(\d+)]\.(\w+)$/.exec(field);
        if (line) {
            const row = linesBody.querySelectorAll('tr')[Number(line[1]) - 1];
            return row ? row.querySelector(`[data-line-field="${line[2]}"]`) : null;
        }
        return HEADER.includes(field) ? formElement.elements[field] : null;
    }

    function changed() {
        dirty = true;
        savedNote.textContent = 'Unsaved changes';
        updateLineSum();
        updateCurrencyConversion();
    }

    async function save() {
        saveButton.disabled = true;
        try {
            fill(await request(`/uploads/${current.id}/${reviseMode ? 'invoice' : 'review'}`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(readDraft()),
            }));
        } catch (error) {
            showProblems(error.problems.length ? error.problems : [{ field: 'review', message: error.message }]);
            savedNote.textContent = 'Not saved';
        } finally {
            saveButton.disabled = false;
        }
    }

    async function submitInvoice() {
        const resubmit = review.can_resubmit === true;
        if (!context.canSubmit || !(review.can_submit === true || resubmit) || review.invoice_id == null) return;
        if (dirty) {
            submitMessage.textContent = 'Save your changes before submitting.';
            submitMessage.className = 'notice notice--error';
            submitMessage.hidden = false;
            return;
        }
        if (!window.confirm(resubmit ? 'Resubmit this invoice for approval?' : 'Submit this confirmed invoice for approval?')) return;

        submitButton.disabled = true;
        submitMessage.hidden = true;
        try {
            await request(`/invoices/${review.invoice_id}/${resubmit ? 'resubmit' : 'submit'}`, { method: 'POST' });
            await load(current);
            if (context.onSubmit) context.onSubmit();
            submitMessage.textContent = 'Invoice submitted for approval.';
            submitMessage.className = 'notice notice--success';
            submitMessage.hidden = false;
        } catch (error) {
            submitMessage.textContent = error.message;
            submitMessage.className = 'notice notice--error';
            submitMessage.hidden = false;
        } finally {
            submitButton.disabled = false;
        }
    }

    async function confirmInvoice() {
        confirmButton.disabled = true;
        try {
            const data = await request(`/uploads/${current.id}/confirm`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(readDraft()),
            });
            context.onChange(data.upload);
        } catch (error) {
            showProblems(error.problems.length ? error.problems : [{ field: 'review', message: error.message }]);
            problemsBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            confirmButton.disabled = false;
        }
    }

    async function load(upload) {
        const ticket = ++loading;
        try {
            if (!lookups) lookups = await request('/lookups');
            const response = await request(`/uploads/${upload.id}/review`);
            if (ticket !== loading) return; // another upload was opened meanwhile
            section.hidden = false;
            fill(response);
        } catch (error) {
            if (ticket !== loading) return;
            section.hidden = false;
            showProblems([{ field: 'review', message: `The review could not be loaded: ${error.message}` }]);
        }
    }

    formElement.addEventListener('input', changed);
    formElement.addEventListener('change', (event) => {
        if (event.target.name === 'base_currency') changed();
    });
    formElement.addEventListener('submit', (event) => event.preventDefault());
    addLineButton.addEventListener('click', () => {
        const lines = readDraft().lines;
        lines.push({ description: null, quantity: '1', unit_price: null, amount: null, gl_account_id: null, project_code: null });
        renderLines(lines);
        changed();
        linesBody.querySelector('tr:last-child [data-line-field="description"]').focus();
    });
    saveButton.addEventListener('click', save);
    confirmButton.addEventListener('click', confirmInvoice);
    submitButton.addEventListener('click', submitInvoice);
    window.addEventListener('beforeunload', (event) => {
        if (dirty) event.preventDefault();
    });

    return {
        /** Shows the review of an upload, or hides the form when it cannot be reviewed (not read yet, or split). */
        show(upload, options) {
            context = options;
            const reviewable = REVIEWABLE.includes(upload.status) && (upload.extraction || upload.status === 'CONFIRMED' || upload.raw_text);
            if (!reviewable) {
                loading += 1;
                section.hidden = true;
                current = null;
                return;
            }
            const sameUpload = current && current.id === upload.id && current.status === upload.status;
            current = upload;
            if (sameUpload && dirty) return; // keep the reviewer's unsaved edits
            load(upload);
        },
    };
})();
