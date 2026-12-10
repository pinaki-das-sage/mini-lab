'use strict';

(() => {
    const app = document.getElementById('master-data-app');
    if (!app) return;
    const perms = {
        vendors: {
            create: app.dataset.vendorsCreate === 'true',
            update: app.dataset.vendorsUpdate === 'true',
            remove: app.dataset.vendorsDelete === 'true',
        },
        gl: {
            create: app.dataset.glCreate === 'true',
            update: app.dataset.glUpdate === 'true',
            remove: app.dataset.glDelete === 'true',
        },
    };
    const hasVendors = !!document.getElementById('vendor-filters');
    const hasGL = !!document.getElementById('gl-filters');
    let vendorsLoaded = false;
    let glLoaded = false;
    const pageSize = 20;
    const vendorPage = { records: [], page: 1, query: null, requestId: 0 };
    const glPage = { records: [], page: 1, query: null, requestId: 0 };

    function showMessage(text, error = false) {
        const node = document.getElementById('master-data-message');
        node.textContent = text;
        node.className = 'notice ' + (error ? 'notice--error' : 'notice--success');
        node.hidden = !text;
    }

    async function api(path, options = {}) {
        const headers = { Accept: 'application/json', ...(options.headers || {}) };
        if (options.method && options.method !== 'GET') {
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-Token'] = app.dataset.csrf;
        }
        let response;
        try {
            response = await fetch(app.dataset.api + path, { ...options, headers, credentials: 'same-origin' });
        } catch (_) {
            throw new Error('Unable to reach the server. Check your connection and try again.');
        }
        let data;
        try { data = await response.json(); }
        catch (_) { throw new Error(response.ok ? 'The server returned an invalid response.' : 'The request failed.'); }
        if (!response.ok) {
            if (response.status === 401) throw new Error('Your session has expired. Sign in again.');
            if (response.status === 403) throw new Error(data.error || 'You do not have permission to perform this action.');
            if (response.status === 404) throw new Error(data.error || 'The requested record was not found.');
            if (response.status === 409) throw new Error(data.error || 'A conflicting record already exists.');
            if (response.status === 400) throw new Error(data.error || 'The request was malformed.');
            if (response.status === 422) throw new Error(data.error || 'Check the form values and try again.');
            throw new Error(data.error || 'The request failed. Try again.');
        }
        return data;
    }

    function cell(row, value) {
        const td = document.createElement('td');
        td.textContent = value === null || value === undefined || value === '' ? '-' : String(value);
        row.appendChild(td);
    }

    function badge(text, kind) {
        const span = document.createElement('span');
        span.className = 'status-badge status-badge--' + kind;
        span.textContent = text;
        return span;
    }

    function actionButton(label, action, record) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'button button--small button--secondary';
        button.textContent = label;
        button.dataset.action = action;
        button.dataset.id = String(record.id);
        return button;
    }

    function emptyRow(body, columns, text) {
        body.replaceChildren();
        const row = document.createElement('tr');
        const td = document.createElement('td');
        td.colSpan = columns;
        td.textContent = text;
        row.appendChild(td);
        body.appendChild(row);
    }

    function renderPagination(prefix, state, render) {
        const nav = document.getElementById(prefix + '-pagination');
        const total = state.records.length;
        nav.hidden = total === 0;
        if (!total) return [];
        const pages = Math.ceil(total / pageSize);
        state.page = Math.min(Math.max(state.page, 1), pages);
        const start = (state.page - 1) * pageSize;
        nav.querySelector('.pagination-summary').textContent =
            'Showing ' + (start + 1) + '\u2013' + Math.min(start + pageSize, total) + ' of ' + total + ' records';
        const buttons = nav.querySelector('.pagination-buttons');
        buttons.replaceChildren();
        function addButton(label, page, disabled, current = false) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'button button--small button--secondary pagination-button';
            button.textContent = label;
            button.disabled = disabled;
            if (current) button.setAttribute('aria-current', 'page');
            if (typeof label === 'number') button.setAttribute('aria-label', 'Page ' + label);
            button.addEventListener('click', () => {
                state.page = page;
                render();
                const newButton = buttons.querySelector('[aria-current="page"]');
                if (newButton) newButton.focus();
            });
            buttons.appendChild(button);
        }
        addButton('Previous', state.page - 1, state.page === 1);
        for (let page = 1; page <= pages; page++) {
            addButton(page, page, false, page === state.page);
        }
        addButton('Next', state.page + 1, state.page === pages);
        return state.records.slice(start, start + pageSize);
    }

    function renderVendors() {
        const body = document.getElementById('vendor-rows');
        const records = renderPagination('vendor', vendorPage, renderVendors);
        if (!records.length) return emptyRow(body, 8, 'No vendors found. Adjust or clear the filters.');
        body.replaceChildren();
        records.forEach(vendor => {
            const row = document.createElement('tr');
            cell(row, vendor.code); cell(row, vendor.name); cell(row, vendor.email_address);
            cell(row, vendor.phone_number); cell(row, vendor.payment_term_code); cell(row, vendor.currency_code);
            const statusCell = document.createElement('td');
            statusCell.appendChild(badge(vendor.status, vendor.status === 'ACTIVE' ? 'active' : vendor.status === 'ON_HOLD' ? 'hold' : 'inactive'));
            row.appendChild(statusCell);
            const actions = document.createElement('td');
            actions.className = 'row-actions';
            actions.appendChild(actionButton('View', 'vendor-view', vendor));
            if (perms.vendors.update) actions.appendChild(actionButton('Edit', 'vendor-edit', vendor));
            if (perms.vendors.remove && vendor.status !== 'INACTIVE') {
                const remove = actionButton('Deactivate', 'vendor-deactivate', vendor);
                remove.className = 'button button--small button--danger';
                actions.appendChild(remove);
            }
            row.appendChild(actions);
            body.appendChild(row);
        });
    }

    async function loadVendors() {
        if (!hasVendors) return;
        const body = document.getElementById('vendor-rows');
        const error = document.getElementById('vendor-error');
        const search = document.getElementById('vendor-search').value.trim();
        const status = document.getElementById('vendor-status').value;
        document.getElementById('vendor-clear').hidden = !(search || status);
        error.hidden = true;
        emptyRow(body, 8, 'Loading vendors...');
        const params = new URLSearchParams();
        if (search) params.set('search', search);
        if (status) params.set('status', status);
        const query = params.toString();
        if (vendorPage.query !== query) vendorPage.page = 1;
        vendorPage.query = query;
        const requestId = ++vendorPage.requestId;
        document.getElementById('vendor-pagination').hidden = true;
        try {
            const result = await api('/master_data/vendors' + (query ? '?' + query : ''));
            if (requestId !== vendorPage.requestId) return;
            if (!Array.isArray(result.data)) throw new Error('The server returned an invalid vendor list.');
            vendorsLoaded = true;
            vendorPage.records = result.data;
            renderVendors();
        } catch (err) {
            if (requestId !== vendorPage.requestId) return;
            emptyRow(body, 8, 'Vendor records could not be loaded.');
            error.textContent = err.message;
            error.hidden = false;
        }
    }

    function renderGL() {
        const body = document.getElementById('gl-rows');
        const records = renderPagination('gl', glPage, renderGL);
        if (!records.length) return emptyRow(body, 5, 'No GL accounts found. Adjust or clear the filters.');
        body.replaceChildren();
        records.forEach(account => {
            const row = document.createElement('tr');
            cell(row, account.number); cell(row, account.name); cell(row, account.account_type);
            const activeCell = document.createElement('td');
            activeCell.appendChild(badge(account.active ? 'Active' : 'Inactive', account.active ? 'active' : 'inactive'));
            row.appendChild(activeCell);
            const actions = document.createElement('td');
            actions.className = 'row-actions';
            actions.appendChild(actionButton('View', 'gl-view', account));
            if (perms.gl.update) actions.appendChild(actionButton('Edit', 'gl-edit', account));
            if (perms.gl.remove && account.active) {
                const remove = actionButton('Deactivate', 'gl-deactivate', account);
                remove.className = 'button button--small button--danger';
                actions.appendChild(remove);
            }
            row.appendChild(actions);
            body.appendChild(row);
        });
    }

    async function loadGL() {
        if (!hasGL) return;
        const body = document.getElementById('gl-rows');
        const error = document.getElementById('gl-error');
        const search = document.getElementById('gl-search').value.trim();
        const active = document.getElementById('gl-active').value;
        document.getElementById('gl-clear').hidden = !(search || active);
        error.hidden = true;
        emptyRow(body, 5, 'Loading GL accounts...');
        const params = new URLSearchParams();
        if (search) params.set('search', search);
        if (active) params.set('active', active);
        const query = params.toString();
        if (glPage.query !== query) glPage.page = 1;
        glPage.query = query;
        const requestId = ++glPage.requestId;
        document.getElementById('gl-pagination').hidden = true;
        try {
            const result = await api('/master_data/gl_accounts' + (query ? '?' + query : ''));
            if (requestId !== glPage.requestId) return;
            if (!Array.isArray(result.data)) throw new Error('The server returned an invalid GL-account list.');
            glLoaded = true;
            glPage.records = result.data;
            renderGL();
        } catch (err) {
            if (requestId !== glPage.requestId) return;
            emptyRow(body, 5, 'GL-account records could not be loaded.');
            error.textContent = err.message;
            error.hidden = false;
        }
    }

    function showDetails(title, entries) {
        document.getElementById('record-dialog-title').textContent = title;
        const dl = document.getElementById('record-details');
        dl.replaceChildren();
        entries.forEach(([label, value]) => {
            const dt = document.createElement('dt');
            dt.textContent = label;
            const dd = document.createElement('dd');
            dd.textContent = value === null || value === undefined || value === '' ? '-' : String(value);
            dl.append(dt, dd);
        });
        document.getElementById('record-dialog').showModal();
    }

    async function getVendor(id) { return (await api('/master_data/vendors/' + encodeURIComponent(id))).data; }
    async function getGL(id) { return (await api('/master_data/gl_accounts/' + encodeURIComponent(id))).data; }

    function openVendor(record = null) {
        const form = document.getElementById('vendor-form');
        form.reset();
        document.getElementById('vendor-form-error').hidden = true;
        form.dataset.id = record ? String(record.id) : '';
        form.dataset.original = record ? JSON.stringify(record) : '';
        document.getElementById('vendor-editor-title').textContent = record ? 'Edit Vendor' : 'Create Vendor';
        form.elements.vendor_code.value = record ? record.code : '';
        form.elements.vendor_name.value = record ? record.name : '';
        form.elements.legal_name.value = record?.legal_name || '';
        form.elements.email_address.value = record?.email_address || '';
        form.elements.phone_number.value = record?.phone_number || '';
        form.elements.payment_term_code.value = record?.payment_term_code || 'NET30';
        form.elements.currency_code.value = record?.currency_code || 'USD';
        form.elements.status.value = record?.status || 'ACTIVE';
        form.elements.tax_id.value = '';
        document.getElementById('vendor-tax-label').textContent = record ? 'Replace Tax ID (optional)' : 'Tax ID';
        document.getElementById('vendor-tax-hint').textContent = record ? 'Leave blank to keep the current value. The existing tax ID is never shown.' : 'Tax IDs are not shown after saving.';
        document.getElementById('vendor-editor').showModal();
        form.elements.vendor_code.focus();
    }

    function openGL(record = null) {
        const form = document.getElementById('gl-form');
        form.reset();
        document.getElementById('gl-form-error').hidden = true;
        form.dataset.id = record ? String(record.id) : '';
        form.dataset.original = record ? JSON.stringify(record) : '';
        document.getElementById('gl-editor-title').textContent = record ? 'Edit GL Account' : 'Create GL Account';
        form.elements.account_number.value = record?.number || '';
        form.elements.account_name.value = record?.name || '';
        form.elements.account_type.value = record?.account_type || 'ASSET';
        form.elements.is_active.value = record ? (record.active ? 'Y' : 'N') : 'Y';
        document.getElementById('gl-editor').showModal();
        form.elements.account_number.focus();
    }

    async function submitForm(form, path, payload, success, refresh, errorNode) {
        const submit = form.querySelector('[type="submit"]');
        if (form.dataset.submitting === 'true') return;
        form.dataset.submitting = 'true';
        submit.disabled = true;
        errorNode.hidden = true;
        try {
            const result = await api(path, { method: 'POST', body: JSON.stringify(payload) });
            form.closest('dialog').close();
            showMessage(success);
            await refresh(result.data || {});
        } catch (err) {
            errorNode.textContent = err.message;
            errorNode.hidden = false;
        } finally {
            form.dataset.submitting = 'false';
            submit.disabled = false;
        }
    }

    if (hasVendors) {
        document.getElementById('vendor-filters').addEventListener('submit', event => { event.preventEvent?.(); event.preventDefault(); loadVendors(); });
        document.getElementById('vendor-status').addEventListener('change', loadVendors);
        document.getElementById('vendor-refresh').addEventListener('click', loadVendors);
        document.getElementById('vendor-clear').addEventListener('click', () => {
            document.getElementById('vendor-search').value = '';
            document.getElementById('vendor-status').value = '';
            loadVendors();
        });
        document.getElementById('vendor-rows').addEventListener('click', async event => {
            const button = event.target.closest('button[data-action]');
            if (!button) return;
            const id = button.dataset.id;
            if (button.dataset.action === 'vendor-view') {
                try {
                    const vendor = await getVendor(id);
                    showDetails('Vendor Details', [['Vendor ID', vendor.id], ['Vendor Code', vendor.code], ['Vendor Name', vendor.name], ['Legal Name', vendor.legal_name], ['Email', vendor.email_address], ['Phone', vendor.phone_number], ['Payment Terms', vendor.payment_term_code], ['Currency', vendor.currency_code], ['Status', vendor.status], ['Intacct Vendor ID', vendor.intacct_vendor_id]]);
                } catch (err) { showMessage(err.message, true); }
            }
            if (button.dataset.action === 'vendor-edit') {
                try { openVendor(await getVendor(id)); } catch (err) { showMessage(err.message, true); }
            }
            if (button.dataset.action === 'vendor-deactivate') {
                const cells = button.closest('tr').querySelectorAll('td');
                if (!window.confirm('Are you sure you want to deactivate this vendor?\n\n' + cells[1].textContent + ' (' + cells[0].textContent + ')')) return;
                button.disabled = true;
                try {
                    await api('/master_data/vendors/' + encodeURIComponent(id) + '/deactivate', { method: 'POST', body: '{}' });
                    showMessage('Vendor deactivated.');
                    await loadVendors();
                } catch (err) { button.disabled = false; showMessage(err.message, true); }
            }
        });
        loadVendors();
    }

    const vendorForm = document.getElementById('vendor-form');
    if (vendorForm) {
        const dialog = document.getElementById('vendor-editor');
        if (perms.vendors.create) document.getElementById('vendor-create').addEventListener('click', () => openVendor());
        ['vendor-cancel', 'vendor-close'].forEach(id => document.getElementById(id).addEventListener('click', () => {
            if (vendorForm.dataset.submitting !== 'true') dialog.close();
        }));
        dialog.addEventListener('cancel', event => { if (vendorForm.dataset.submitting === 'true') event.preventDefault(); });
        dialog.addEventListener('keydown', event => {
            if (event.key === 'Escape' && vendorForm.dataset.submitting !== 'true') {
                event.preventDefault();
                dialog.close();
            }
        });
        vendorForm.addEventListener('submit', async event => {
            event.preventDefault();
            if (!vendorForm.reportValidity()) return;
            const values = {
                vendor_code: vendorForm.elements.vendor_code.value.trim(),
                vendor_name: vendorForm.elements.vendor_name.value.trim(),
                legal_name: vendorForm.elements.legal_name.value.trim() || null,
                email_address: vendorForm.elements.email_address.value.trim() || null,
                phone_number: vendorForm.elements.phone_number.value.trim() || null,
                payment_term_code: vendorForm.elements.payment_term_code.value,
                currency_code: vendorForm.elements.currency_code.value.trim(),
                status: vendorForm.elements.status.value,
            };
            const id = vendorForm.dataset.id;
            if (id) {
                const original = JSON.parse(vendorForm.dataset.original);
                const previous = { vendor_code: original.code, vendor_name: original.name, legal_name: original.legal_name, email_address: original.email_address, phone_number: original.phone_number, payment_term_code: original.payment_term_code, currency_code: original.currency_code, status: original.status };
                const payload = {};
                const normalizeNullable = value => value === '' || value === undefined ? null : value;
                Object.keys(values).forEach(key => {
                    const oldValue = key === 'legal_name' || key === 'email_address' || key === 'phone_number'
                        ? normalizeNullable(previous[key])
                        : previous[key];
                    if (values[key] !== oldValue) payload[key] = values[key];
                });
                const tax = vendorForm.elements.tax_id.value.trim();
                if (tax) payload.tax_id = tax;
                if (!Object.keys(payload).length) {
                    dialog.close();
                    showMessage('No vendor changes to save.');
                    return;
                }
                await submitForm(vendorForm, '/master_data/vendors/' + encodeURIComponent(id) + '/update', payload, 'Vendor updated.', loadVendors, document.getElementById('vendor-form-error'));
            } else {
                if (vendorForm.elements.tax_id.value.trim()) values.tax_id = vendorForm.elements.tax_id.value.trim();
                await submitForm(vendorForm, '/master_data/vendors', values, 'Vendor created.', async created => {
                    if (!hasVendors) return;
                    document.getElementById('vendor-search').value = created.code || values.vendor_code;
                    document.getElementById('vendor-status').value = '';
                    await loadVendors();
                }, document.getElementById('vendor-form-error'));
            }
        });
    }

    if (hasGL) {
        document.getElementById('gl-filters').addEventListener('submit', event => { event.preventDefault(); loadGL(); });
        document.getElementById('gl-active').addEventListener('change', loadGL);
        document.getElementById('gl-refresh').addEventListener('click', loadGL);
        document.getElementById('gl-clear').addEventListener('click', () => {
            document.getElementById('gl-search').value = '';
            document.getElementById('gl-active').value = '';
            loadGL();
        });
        document.getElementById('gl-rows').addEventListener('click', async event => {
            const button = event.target.closest('button[data-action]');
            if (!button) return;
            const id = button.dataset.id;
            if (button.dataset.action === 'gl-view') {
                try {
                    const account = await getGL(id);
                    showDetails('GL Account Details', [['GL Account ID', account.id], ['Account Number', account.number], ['Account Name', account.name], ['Account Type', account.account_type], ['Active Status', account.active ? 'Active' : 'Inactive'], ['Intacct GL Account ID', account.intacct_gl_account_id]]);
                } catch (err) { showMessage(err.message, true); }
            }
            if (button.dataset.action === 'gl-edit') {
                try { openGL(await getGL(id)); } catch (err) { showMessage(err.message, true); }
            }
            if (button.dataset.action === 'gl-deactivate') {
                const cells = button.closest('tr').querySelectorAll('td');
                if (!window.confirm('Are you sure you want to deactivate this GL account?\n\n' + cells[1].textContent + ' (' + cells[0].textContent + ')')) return;
                button.disabled = true;
                try {
                    await api('/master_data/gl_accounts/' + encodeURIComponent(id) + '/deactivate', { method: 'POST', body: '{}' });
                    showMessage('GL account deactivated.');
                    await loadGL();
                } catch (err) { button.disabled = false; showMessage(err.message, true); }
            }
        });
    }

    const glForm = document.getElementById('gl-form');
    if (glForm) {
        const dialog = document.getElementById('gl-editor');
        if (perms.gl.create) document.getElementById('gl-create').addEventListener('click', () => openGL());
        ['gl-cancel', 'gl-close'].forEach(id => document.getElementById(id).addEventListener('click', () => {
            if (glForm.dataset.submitting !== 'true') dialog.close();
        }));
        dialog.addEventListener('cancel', event => { if (glForm.dataset.submitting === 'true') event.preventDefault(); });
        dialog.addEventListener('keydown', event => {
            if (event.key === 'Escape' && glForm.dataset.submitting !== 'true') {
                event.preventDefault();
                dialog.close();
            }
        });
        glForm.addEventListener('submit', async event => {
            event.preventDefault();
            if (!glForm.reportValidity()) return;
            const values = {
                account_number: glForm.elements.account_number.value.trim(),
                account_name: glForm.elements.account_name.value.trim(),
                account_type: glForm.elements.account_type.value,
                is_active: glForm.elements.is_active.value,
            };
            const id = glForm.dataset.id;
            if (id) {
                const original = JSON.parse(glForm.dataset.original);
                const previous = { account_number: original.number, account_name: original.name, account_type: original.account_type, is_active: original.active ? 'Y' : 'N' };
                const payload = {};
                Object.keys(values).forEach(key => { if (values[key] !== previous[key]) payload[key] = values[key]; });
                if (!Object.keys(payload).length) {
                    dialog.close();
                    showMessage('No GL-account changes to save.');
                    return;
                }
                await submitForm(glForm, '/master_data/gl_accounts/' + encodeURIComponent(id) + '/update', payload, 'GL account updated.', loadGL, document.getElementById('gl-form-error'));
            } else {
                await submitForm(glForm, '/master_data/gl_accounts', values, 'GL account created.', async created => {
                    if (!hasGL) return;
                    document.getElementById('gl-search').value = created.number || values.account_number;
                    document.getElementById('gl-active').value = '';
                    await loadGL();
                }, document.getElementById('gl-form-error'));
            }
        });
    }

    document.getElementById('vendors-tab').addEventListener('click', () => setTab(true));
    document.getElementById('gl-tab').addEventListener('click', () => setTab(false));
    function setTab(vendors) {
        document.getElementById('vendors-panel').hidden = !vendors;
        document.getElementById('gl-panel').hidden = vendors;
        document.getElementById('vendors-tab').className = 'master-tab' + (vendors ? ' is-selected' : '');
        document.getElementById('gl-tab').className = 'master-tab' + (!vendors ? ' is-selected' : '');
        document.getElementById('vendors-tab').setAttribute('aria-selected', String(vendors));
        document.getElementById('gl-tab').setAttribute('aria-selected', String(!vendors));
        document.getElementById('vendors-tab').tabIndex = vendors ? 0 : -1;
        document.getElementById('gl-tab').tabIndex = vendors ? -1 : 0;
        if (!vendors && hasGL && !glLoaded) loadGL();
    }
    [document.getElementById('vendors-tab'), document.getElementById('gl-tab')].forEach(tab => tab.addEventListener('keydown', event => {
        if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();
            const vendors = tab.id !== 'vendors-tab';
            setTab(vendors);
            (vendors ? document.getElementById('vendors-tab') : document.getElementById('gl-tab')).focus();
        }
    }));
    document.getElementById('record-dialog-close').addEventListener('click', () => document.getElementById('record-dialog').close());
})();
