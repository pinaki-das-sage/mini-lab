'use strict';

(() => {
    const app = document.getElementById('master-data-app');
    if (!app) return;
    const hasVendors = !!document.getElementById('vendor-filters');
    const hasGL = !!document.getElementById('gl-filters');
    const pageSize = 20;
    const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
    const vendorPage = createPage('vendor', 'code', 10, 'vendors');
    const glPage = createPage('gl', 'number', 7, 'GL accounts');
    const syncingVendors = new Set();
    const vendorStatuses = new Map([
        ['ACTIVE', { label: 'Active', badge: 'active' }],
        ['ACTIVE_NON_POSTING', { label: 'Active Non Posting', badge: 'hold' }],
        ['INACTIVE', { label: 'Inactive', badge: 'inactive' }],
    ]);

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
        return td;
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
        if (record.source) button.dataset.source = record.source;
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

    function createPage(prefix, idField, columns, label) {
        return {
            prefix, idField, columns, label, records: [], filters: [], page: 1,
            sortField: idField, direction: 1, groupBy: '', collapsed: new Set(),
            loaded: false, loading: false, requestId: 0,
        };
    }

    function fieldValue(record, field) {
        if (field === 'sync') {
            if (syncCommentState(record.comments) === 'failure') return 'Failed';
            if (record.source === 'intacct') return 'In Sage Intacct';
            return record.can_sync ? 'Unsynchronized' : 'Unverified';
        }
        return String(record[field] ?? '');
    }

    function displayValue(field, value) {
        if (field === 'source') return value === 'intacct' ? 'Sage Intacct' : 'Oracle (Unsynced)';
        if (field === 'status') return vendorStatuses.get(value)?.label ?? (value || 'Unspecified');
        return value || 'Unspecified';
    }

    function updateFilterOptions(state) {
        const form = document.getElementById(state.prefix + '-filters');
        for (const select of form.querySelectorAll('select[data-filter]')) {
            if (select.dataset.filterOptions === 'static') continue;
            const field = select.dataset.filter;
            const selected = select.value;
            const values = [...new Set(state.records.map(record => fieldValue(record, field)))].filter(Boolean);
            values.sort((a, b) => collator.compare(displayValue(field, a), displayValue(field, b)));
            select.replaceChildren(new Option('All', ''));
            for (const value of values) select.add(new Option(displayValue(field, value), value));
            select.value = values.includes(selected) ? selected : '';
            state.filters = state.filters.filter(filter => filter.field !== field || values.includes(filter.value));
        }
    }

    function applyFilters(state) {
        const form = document.getElementById(state.prefix + '-filters');
        state.filters = Array.from(form.querySelectorAll('[data-filter]'), control => ({
            field: control.dataset.filter,
            exact: control.tagName === 'SELECT',
            value: control.tagName === 'SELECT' ? control.value : control.value.trim().toLocaleLowerCase(),
        })).filter(filter => filter.value);
        state.page = 1;
        if (state.prefix === 'gl') {
            loadPage(state, false, true);
            return;
        }
        renderPage(state);
    }

    function clearFilters(state) {
        const form = document.getElementById(state.prefix + '-filters');
        for (const control of form.querySelectorAll('[data-filter]')) control.value = '';
    }

    function getGroups(state) {
        const records = state.records.filter(record => state.filters.every(({ field, exact, value }) => {
            if (field === 'search') {
                return [record[state.idField], record.name].some(candidate =>
                    String(candidate ?? '').toLocaleLowerCase().includes(value));
            }
            const candidate = fieldValue(record, field);
            return exact ? candidate === value : candidate.toLocaleLowerCase().includes(value);
        }));
        const sortValue = record => displayValue(state.sortField, fieldValue(record, state.sortField));
        records.sort((a, b) => state.direction * collator.compare(sortValue(a), sortValue(b)));

        const groups = new Map();
        for (const record of records) {
            const key = state.groupBy ? fieldValue(record, state.groupBy) : '';
            if (!groups.has(key)) groups.set(key, []);
            groups.get(key).push(record);
        }
        return groups;
    }

    function renderPagination(state, total) {
        const nav = document.getElementById(state.prefix + '-pagination');
        nav.hidden = total === 0;
        if (!total) return 0;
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
                renderPage(state);
                const newButton = buttons.querySelector('[aria-current="page"]');
                if (newButton) newButton.focus();
            });
            buttons.appendChild(button);
        }
        addButton('Previous', state.page - 1, state.page === 1);
        for (let page = 1; page <= pages; page++) {
            if (page === 1 || page === pages || Math.abs(page - state.page) <= 2) {
                addButton(page, page, false, page === state.page);
            } else if (page === state.page - 3 || page === state.page + 3) {
                const gap = document.createElement('span');
                gap.textContent = '…';
                gap.setAttribute('aria-hidden', 'true');
                buttons.appendChild(gap);
            }
        }
        addButton('Next', state.page + 1, state.page === pages);
        return start;
    }

    function groupHeader(state, key, total, rows) {
        const header = document.createElement('tr');
        header.className = 'master-group-row';
        const heading = document.createElement('td');
        heading.colSpan = state.columns;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'master-group-toggle';
        const marker = document.createElement('span');
        marker.setAttribute('aria-hidden', 'true');
        button.append(marker, document.createTextNode(displayValue(state.groupBy, key) + ' (' + total + ')'));
        const setExpanded = expanded => {
            button.setAttribute('aria-expanded', String(expanded));
            marker.textContent = expanded ? '▾' : '▸';
            rows.forEach(row => { row.hidden = !expanded; });
        };
        setExpanded(!state.collapsed.has(key));
        button.addEventListener('click', () => {
            if (state.collapsed.has(key)) state.collapsed.delete(key);
            else state.collapsed.add(key);
            setExpanded(!state.collapsed.has(key));
        });
        heading.appendChild(button);
        header.appendChild(heading);
        return header;
    }

    function renderPage(state) {
        if (!state.loaded) return;
        const body = document.getElementById(state.prefix + '-rows');
        const groups = getGroups(state);
        const total = [...groups.values()].reduce((count, rows) => count + rows.length, 0);
        const start = renderPagination(state, total);
        if (!total) return emptyRow(body, state.columns, 'No ' + state.label + ' found. Adjust or clear the filters.');

        const fragment = document.createDocumentFragment();
        const buildRow = state.prefix === 'vendor' ? vendorRow : glRow;
        let offset = 0;
        for (const [key, group] of groups) {
            const from = Math.max(0, start - offset);
            const to = Math.min(group.length, start + pageSize - offset);
            if (from < to) {
                const rows = group.slice(from, to).map(buildRow);
                if (state.groupBy) fragment.appendChild(groupHeader(state, key, group.length, rows));
                fragment.append(...rows);
            }
            offset += group.length;
            if (offset >= start + pageSize) break;
        }
        body.replaceChildren(fragment);
    }

    function statusCell(row, value) {
        const td = cell(row, value);
        const status = vendorStatuses.get(value);
        if (status) td.replaceChildren(badge(status.label, status.badge));
    }

    function syncCommentState(comments) {
        if (!comments?.trim()) return 'unattempted';
        if (/^\s*success(?:\s*$|: Vendor synchronized with Sage Intacct\.| Vendor (?:synchronization|processing) completed\.)/i.test(comments)) return 'success';
        if (comments === 'PENDING: Sage Intacct synchronization is awaiting confirmation.') return 'pending';
        return 'failure';
    }

    function vendorRow(vendor) {
        const row = document.createElement('tr');
        cell(row, vendor.code); cell(row, vendor.name); cell(row, vendor.email_address);
        cell(row, vendor.phone_number);
        cell(row, vendor.payment_term_code).style.whiteSpace = 'break-spaces';
        cell(row, vendor.currency_code);
        statusCell(row, vendor.status);
        const sourceCell = cell(row, displayValue('source', vendor.source));
        const outcome = syncCommentState(vendor.comments);
        if (outcome === 'pending') sourceCell.append(' — Awaiting confirmation');
        const commentsCell = cell(row);
        commentsCell.className = 'vendor-comments';
        commentsCell.textContent = outcome === 'unattempted' ? 'Not attempted' : '';
        if (outcome === 'success') {
            commentsCell.style.textAlign = 'center';
            commentsCell.appendChild(badge('Success', 'active'));
        }
        if (outcome === 'failure') renderComments(commentsCell, vendor.comments);
        const actions = document.createElement('td');
        actions.className = 'row-actions';
        actions.appendChild(actionButton('View', 'vendor-view', vendor));
        if (vendor.source === 'oracle' && vendor.can_sync && app.dataset.canSync === 'true') {
            const button = actionButton('Sync with Sage Intacct', 'vendor-sync', vendor);
            button.classList.add('vendor-sync');
            button.disabled = syncingVendors.has(String(vendor.id));
            actions.appendChild(button);
        }
        row.appendChild(actions);
        return row;
    }

    function renderComments(container, comments) {
        const content = document.createElement('div');
        content.className = 'vendor-comments-content';
        const message = document.createElement('div');
        message.textContent = comments;
        content.append(badge('Error', 'error'), message);
        container.replaceChildren(content);
    }

    function glRow(account) {
        const row = document.createElement('tr');
        cell(row, account.number); cell(row, account.name);
        cell(row, account.accountType); cell(row, account.normalBalance); cell(row, account.closingType);
        statusCell(row, account.status);
        const actions = document.createElement('td');
        actions.className = 'row-actions';
        actions.appendChild(actionButton('View', 'gl-view', account));
        row.appendChild(actions);
        return row;
    }

    async function loadPage(state, refresh = false, showLoading = false) {
        const { prefix, columns, label } = state;
        const body = document.getElementById(prefix + '-rows');
        const error = document.getElementById(prefix + '-error');
        const warning = document.getElementById(prefix + '-warning');
        const refreshButton = document.getElementById(prefix + '-refresh');
        const requestId = ++state.requestId;
        state.loading = true;
        refreshButton.disabled = true;
        error.hidden = true;
        if (warning) warning.hidden = true;
        if (refresh || showLoading || !state.loaded) {
            state.loaded = false;
            document.getElementById(prefix + '-pagination').hidden = true;
            emptyRow(body, columns, (refresh ? 'Refreshing ' : 'Loading ') + label + '…');
        }

        try {
            const path = prefix === 'vendor' ? '/master_data/vendors' : '/master_data/gl_accounts';
            const params = new URLSearchParams();
            if (prefix === 'gl') {
                const form = document.getElementById('gl-filters');
                const search = form.querySelector('[data-filter="search"]').value.trim();
                if (search) params.set('search', search);
                for (const field of ['accountType', 'normalBalance', 'closingType']) {
                    const value = form.querySelector('[data-filter="' + field + '"]').value;
                    if (value) params.set(field, value);
                }
            }
            if (refresh) params.set('refresh', '1');
            const query = params.toString();
            const result = await api(path + (query ? '?' + query : ''));
            if (requestId !== state.requestId) return;
            if (!Array.isArray(result.data)) throw new Error('The server returned an invalid list.');

            const seen = new Set();
            state.records = result.data.filter(record => {
                const key = JSON.stringify([record.source, String(record.id)]);
                if (seen.has(key)) return false;
                seen.add(key);
                return true;
            });
            state.loaded = true;
            updateFilterOptions(state);
            if (result.warning && warning) {
                const notice = refresh ? error : warning;
                notice.textContent = result.warning;
                notice.hidden = false;
            }
            renderPage(state);
        } catch (err) {
            if (requestId !== state.requestId) return;
            state.records = [];
            state.loaded = false;
            document.getElementById(prefix + '-pagination').hidden = true;
            emptyRow(body, columns, 'Unable to load ' + label + '.');
            error.textContent = err.message;
            error.hidden = false;
        } finally {
            if (requestId === state.requestId) {
                state.loading = false;
                refreshButton.disabled = false;
            }
        }
    }

    function wireTable(state) {
        const { prefix } = state;
        document.getElementById(prefix + '-filters').addEventListener('submit', event => {
            event.preventDefault();
            applyFilters(state);
        });
        document.getElementById(prefix + '-clear').addEventListener('click', () => {
            clearFilters(state);
            applyFilters(state);
        });
        document.getElementById(prefix + '-refresh').addEventListener('click', () => loadPage(state, true));
        document.getElementById(prefix + '-group').addEventListener('change', event => {
            state.groupBy = event.target.value;
            state.collapsed.clear();
            state.page = 1;
            renderPage(state);
        });
        const headers = document.querySelectorAll('#' + prefix + '-table button[data-sort]');
        for (const button of headers) {
            button.addEventListener('click', () => {
                const field = button.dataset.sort;
                state.direction = field === state.sortField ? -state.direction : 1;
                state.sortField = field;
                state.page = 1;
                headers.forEach(header => {
                    const column = header.closest('th');
                    const arrow = header.querySelector('span');
                    if (header === button) {
                        column.setAttribute('aria-sort', state.direction === 1 ? 'ascending' : 'descending');
                        arrow.textContent = state.direction === 1 ? '↑' : '↓';
                    } else {
                        column.removeAttribute('aria-sort');
                        arrow.textContent = '↕';
                    }
                });
                renderPage(state);
            });
        }
    }

    function showDetails(title, entries, vendorRef = null) {
        document.getElementById('record-dialog-title').textContent = title;
        const dl = document.getElementById('record-details');
        dl.replaceChildren();
        entries.forEach(([label, value, preserveWhitespace]) => {
            const dt = document.createElement('dt');
            dt.textContent = label;
            const dd = document.createElement('dd');
            if (vendorRef && label === 'Comments') {
                renderComments(dd, value);
            } else {
                dd.textContent = value === null || value === undefined || value === ''
                    ? (vendorRef ? 'Not provided' : '-') : String(value);
                if (preserveWhitespace) dd.style.whiteSpace = 'break-spaces';
            }
            dl.append(dt, dd);
        });
        const fullDetails = document.getElementById('record-additional');
        fullDetails.parentElement.hidden = !vendorRef;
        fullDetails.hidden = !vendorRef;
        if (vendorRef) {
            const url = new URL(fullDetails.dataset.page, window.location.href);
            url.search = new URLSearchParams({ view: 'vendor', ...vendorRef }).toString();
            fullDetails.href = url.href;
        } else {
            fullDetails.removeAttribute('href');
        }
        document.getElementById('record-dialog').showModal();
    }

    async function getVendor(id, source) {
        return (await api('/master_data/vendors/' + encodeURIComponent(id) + '?source=' + encodeURIComponent(source))).data;
    }
    async function getGL(id) { return (await api('/master_data/gl_accounts/' + encodeURIComponent(id))).data; }

    async function syncVendor(id, button) {
        if (syncingVendors.has(id)) return;
        syncingVendors.add(id);
        button.disabled = true;
        try {
            const { data: vendor } = await api('/master_data/vendors/' + encodeURIComponent(id) + '/sync', { method: 'POST' });
            if (vendorPage.records.some(record => record.source === 'oracle' && String(record.id) === id)) {
                vendorPage.records = vendorPage.records.flatMap(record => {
                    if (record.source === 'intacct' && String(record.id) === String(vendor.id)) return [];
                    return [record.source === 'oracle' && String(record.id) === id ? vendor : record];
                });
                updateFilterOptions(vendorPage);
                renderPage(vendorPage);
            }
            showMessage('Vendor is available in Sage Intacct.');
        } catch (err) {
            showMessage(err.message, true);
        } finally {
            await loadPage(vendorPage);
            syncingVendors.delete(id);
            const buttons = document.querySelectorAll('#vendor-rows button[data-action="vendor-sync"]');
            for (const syncButton of buttons) {
                if (syncButton.dataset.id === id) syncButton.disabled = false;
            }
        }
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
        wireTable(vendorPage);
        document.getElementById('vendor-rows').addEventListener('click', async event => {
            const button = event.target.closest('button[data-action]');
            if (!button) return;
            const id = button.dataset.id;
            if (button.dataset.action === 'vendor-sync') {
                await syncVendor(id, button);
                return;
            }
            if (button.dataset.action === 'vendor-view') {
                try {
                    const source = button.dataset.source;
                    const vendor = await getVendor(id, source);
                    const status = vendorStatuses.get(vendor.status)?.label ?? vendor.status;
                    const entries = [
                        ['Vendor ID', source === 'intacct' ? vendor.code : vendor.id],
                        ['Vendor Name', vendor.name],
                        ['Email', vendor.email_address],
                        ['Phone', vendor.phone_number],
                        ['Payment Terms', vendor.payment_term_code, true],
                        ['Currency', vendor.currency_code],
                        ['Status', status],
                    ];
                    const outcome = syncCommentState(vendor.comments);
                    if (outcome === 'failure') entries.push(['Comments', vendor.comments]);
                    if (outcome === 'success') entries.push(['Synchronization status', 'Success']);
                    if (outcome === 'pending') entries.push(['Synchronization status', 'Awaiting confirmation']);
                    showDetails('Vendor Details', entries, { key: id, source });
                } catch (err) { showMessage(err.message, true); }
            }
        });
        loadPage(vendorPage);
    }

    const vendorForm = document.getElementById('vendor-form');
    if (vendorForm) {
        const dialog = document.getElementById('vendor-editor');
        document.getElementById('vendor-create').addEventListener('click', () => {
            vendorForm.reset();
            document.getElementById('vendor-form-error').hidden = true;
            dialog.showModal();
            vendorForm.elements.vendor_code.focus();
        });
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
            if (vendorForm.dataset.submitting === 'true' || !vendorForm.reportValidity()) return;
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
            await submitForm(vendorForm, '/master_data/vendors', values, 'Vendor created.', async created => {
                if (!hasVendors) return;
                clearFilters(vendorPage);
                document.getElementById('vendor-search').value = created.code || values.vendor_code;
                applyFilters(vendorPage);
                await loadPage(vendorPage);
            }, document.getElementById('vendor-form-error'));
        });
    }

    if (hasGL) {
        wireTable(glPage);
        document.getElementById('gl-rows').addEventListener('click', async event => {
            const button = event.target.closest('button[data-action]');
            if (!button) return;
            const id = button.dataset.id;
            if (button.dataset.action === 'gl-view') {
                try {
                    const account = await getGL(id);
                    const status = vendorStatuses.get(account.status)?.label ?? account.status;
                    showDetails('GL Account Details', [
                        ['GL Account ID', account.id],
                        ['Account Number', account.number],
                        ['Account Name', account.name],
                        ['Account Type', account.accountType ?? account.account_type],
                        ['Normal Balance', account.normalBalance],
                        ['Closing Type', account.closingType],
                        ['Active Status', status],
                        ['Intacct GL Account ID', account.intacct_gl_account_id],
                    ]);
                } catch (err) { showMessage(err.message, true); }
            }
        });
    }

    const tabs = Array.from(app.querySelectorAll('.master-tabs [role="tab"]'));
    function setTab(activeTab) {
        for (const tab of tabs) {
            const selected = tab === activeTab;
            document.getElementById(tab.getAttribute('aria-controls')).hidden = !selected;
            tab.classList.toggle('is-selected', selected);
            tab.setAttribute('aria-selected', String(selected));
            tab.tabIndex = selected ? 0 : -1;
        }
        if (activeTab.id === 'gl-tab' && hasGL && !glPage.loaded && !glPage.loading) loadPage(glPage);
    }
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => setTab(tab));
        tab.addEventListener('keydown', event => {
            if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
            event.preventDefault();
            const direction = event.key === 'ArrowLeft' ? -1 : 1;
            const nextTab = tabs[(index + direction + tabs.length) % tabs.length];
            setTab(nextTab);
            nextTab.focus();
        });
    });
    if (tabs.length) setTab(tabs[0]);
    document.getElementById('record-dialog-close').addEventListener('click', () => document.getElementById('record-dialog').close());
})();
