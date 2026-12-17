'use strict';

(() => {
    const page = document.getElementById('vendor-details-page');
    if (!page) return;

    const loading = document.getElementById('vendor-details-loading');
    const error = document.getElementById('vendor-details-error');
    const tabList = document.getElementById('vendor-details-tabs');
    const panelList = document.getElementById('vendor-details-panels');

    function element(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function scalar(value) {
        if (typeof value === 'boolean') return value ? 'Yes' : 'No';
        if (typeof value === 'number') return String(value);
        if (typeof value === 'string') return value.trim() || undefined;
        return undefined;
    }

    function readable(value) {
        return scalar(value)
            ?.replace(/^(ACTIVE|INACTIVE|ACTIVE_NON_POSTING)$/, status => status.toLowerCase())
            .replace(/([a-z])([A-Z])/g, '$1 $2')
            .replace(/([A-Z])([A-Z][a-z])/g, '$1 $2')
            .replace(/_/g, ' ')
            .replace(/^[a-z]/, letter => letter.toUpperCase());
    }

    function address(record) {
        const locality = [record?.state, record?.postCode].map(scalar).filter(Boolean).join(' ');
        const city = [record?.city, locality].map(scalar).filter(Boolean).join(', ');
        return [record?.addressLine1, record?.addressLine2, record?.addressLine3, city,
            record?.country ?? record?.countryCode].map(scalar).filter(Boolean).join('\n');
    }

    function contactName(contact) {
        return scalar(contact?.name) ?? scalar(contact?.printAs)
            ?? ([contact?.firstName, contact?.lastName].map(scalar).filter(Boolean).join(' ') || undefined);
    }

    function rows(records, map) {
        if (!Array.isArray(records)) return [];
        return records.filter(record => record && typeof record === 'object')
            .map(map).filter(row => row.some(value => scalar(value) !== undefined));
    }

    function section(title, content) {
        const card = element('section', 'vendor-details-card');
        card.append(element('h2', null, title), content);
        return card;
    }

    function empty(message) {
        return element('p', 'vendor-details-empty', message);
    }

    function fields(entries) {
        const list = element('dl', 'vendor-details-fields');
        for (const [label, value] of entries) {
            const field = element('div');
            field.append(element('dt', null, label), element('dd', null, scalar(value) ?? '--'));
            list.append(field);
        }
        return list;
    }

    function availableFields(entries) {
        const available = entries.filter(([, value]) => scalar(value) !== undefined);
        return available.length ? fields(available) : empty('No details available.');
    }

    function table(title, columns, entries, emptyMessage) {
        if (!entries.length) return empty(emptyMessage);

        const wrapper = element('div', 'vendor-details-table-wrap');
        wrapper.tabIndex = 0;
        wrapper.setAttribute('role', 'region');
        wrapper.setAttribute('aria-label', title);
        const dataTable = element('table', 'vendor-details-table');
        const header = dataTable.createTHead().insertRow();
        for (const label of columns) {
            const column = element('th', null, label);
            column.scope = 'col';
            header.append(column);
        }
        const body = dataTable.createTBody();
        for (const values of entries) {
            const row = body.insertRow();
            for (const value of values) row.insertCell().textContent = scalar(value) ?? '--';
        }
        wrapper.append(dataTable);
        return wrapper;
    }

    function comments(value) {
        const content = element('div', 'vendor-comments-content');
        if (/^\s*success\b/i.test(value)) {
            const [summary, ...details] = value.split(/\s+(?=(?:key|id|href)[ \t]*:)/i);
            const reason = summary.replace(/^\s*success\b[ \t]*:?/i, '').trim();
            const vendorId = details.find(field => /^id[ \t]*:/i.test(field))
                ?.replace(/^id[ \t]*:/i, '').trim();
            content.append(element('span', 'status-badge status-badge--active', 'Success'));
            if (reason) content.append(element('div', null, 'Reason: ' + reason));
            if (vendorId) content.append(element('div', null, 'ID: ' + vendorId));
        } else {
            if (/^\s*error\b/i.test(value)) {
                content.append(element('span', 'status-badge status-badge--error', 'Error'));
            }
            content.append(element('div', null, value));
        }
        return content;
    }

    function renderTabs(sections) {
        const tabs = [];
        const panels = [];
        for (const [index, [label, cards]] of sections.entries()) {
            const button = element('button', 'vendor-details-tab', label);
            const panel = element('div', 'vendor-details-panel');
            button.type = 'button';
            button.id = 'vendor-details-tab-' + index;
            panel.id = 'vendor-details-panel-' + index;
            button.setAttribute('role', 'tab');
            button.setAttribute('aria-controls', panel.id);
            panel.setAttribute('role', 'tabpanel');
            panel.setAttribute('aria-labelledby', button.id);
            panel.tabIndex = 0;

            button.addEventListener('click', () => selectTab(index));
            button.addEventListener('keydown', event => {
                const last = tabs.length - 1;
                const nextIndex = {
                    ArrowLeft: index === 0 ? last : index - 1,
                    ArrowRight: index === last ? 0 : index + 1,
                    Home: 0,
                    End: last,
                }[event.key];
                if (nextIndex === undefined) return;
                event.preventDefault();
                selectTab(nextIndex);
                tabs[nextIndex].focus();
            });

            panel.append(...cards);
            tabs.push(button);
            panels.push(panel);
            tabList.append(button);
            panelList.append(panel);
        }

        function selectTab(selectedIndex) {
            for (const [index, button] of tabs.entries()) {
                const selected = index === selectedIndex;
                button.setAttribute('aria-selected', String(selected));
                button.tabIndex = selected ? 0 : -1;
                panels[index].hidden = !selected;
            }
        }

        selectTab(0);
    }

    function renderVendor(vendor) {
        // The response's top-level id is the lookup key. The native id and mapped code are business IDs.
        const details = vendor.details ?? {};
        const id = scalar(details.id) ?? scalar(vendor.code);
        const name = scalar(details.name) ?? scalar(vendor.name);
        const title = [id, name].filter(Boolean).join(' -- ');
        if (title) document.getElementById('vendor-details-title').textContent = title;

        const defaultContact = details.contacts?.default;
        const primaryContact = details.contacts?.primary;
        const mailingAddress = primaryContact?.mailingAddress ?? defaultContact?.mailingAddress;
        const firstName = scalar(primaryContact?.firstName) ?? scalar(defaultContact?.firstName);
        const lastName = scalar(primaryContact?.lastName) ?? scalar(defaultContact?.lastName);
        const companyName = scalar(primaryContact?.companyName) ?? scalar(defaultContact?.companyName);
        const email = scalar(primaryContact?.email1) ?? scalar(defaultContact?.email1)
            ?? scalar(details['contacts.default.email1']) ?? scalar(vendor.email_address);
        const phone = scalar(primaryContact?.phone1) ?? scalar(defaultContact?.phone1)
            ?? scalar(details['contacts.default.phone1']) ?? scalar(vendor.phone_number);
        const contactFields = [
            ['First Name', firstName],
            ['Last Name', lastName],
            ['Company Name', companyName],
            ['Email', email],
            ['Phone', phone],
        ];
        const currency = scalar(details.currency) ?? scalar(vendor.currency_code);
        const terms = scalar(details.term?.id) ?? scalar(details['term.id']) ?? scalar(vendor.payment_term_code);
        const syncComments = scalar(vendor.comments);
        const contactRows = rows(details.contactList, record => [
            record.categoryName, contactName(record.contact), record.contact?.email1, record.contact?.phone1,
        ]);
        const providerRows = rows(details.vendorPaymentProviders, record => [
            record.paymentProvider?.name, readable(record.state ?? record.status),
            readable(record.preferredPaymentMethod?.name),
        ]);
        const bankRows = rows(details.vendorBankFileSetup, record => [
            readable(record.bankAccountType), record.printPaymentProof,
        ]);
        const bankService = scalar(details.filePaymentService);
        const bankFields = [
            ['Payment Service', bankService?.toLowerCase() === 'none' ? undefined : readable(bankService)],
            ['Payment Country', scalar(details.bankFiles?.paymentCountryCode)?.toUpperCase()],
            ['Payment Currency', details.bankFiles?.paymentCurrency],
        ].filter(([, value]) => scalar(value) !== undefined);

        const accountRows = rows(details.vendorAccountNumberList, record => [
            scalar(record.location?.name) ?? scalar(record.location?.id), record.vendorAccountNumber,
        ]);
        const supplierAccount = section('Supplier Account', fields([
            ['Vendor Account Number', details.vendorAccountNumber],
        ]));
        if (accountRows.length) {
            supplierAccount.append(table('Supplier Accounts by Location', ['Location', 'Vendor Account Number'], accountRows));
        }

        const locationRows = rows(details.restrictedLocations, record => [
            scalar(record.location?.name) ?? scalar(record.location?.id),
            scalar(record.locationGroup?.name) ?? scalar(record.locationGroup?.id),
        ]);
        const departmentRows = rows(details.restrictedDepartments, record => [
            scalar(record.department?.name) ?? scalar(record.department?.id),
            scalar(record.departmentGroup?.name) ?? scalar(record.departmentGroup?.id),
        ]);
        const crossReferenceRows = rows(details.itemCrossReferences, record => [
            scalar(record.item?.id) ?? scalar(record.itemId),
            record.crossReferenceItemId, record.description,
            scalar(record.unit?.id) ?? scalar(record.unit),
        ]);
        const bankContent = element('div', 'vendor-details-bank');
        if (bankFields.length) bankContent.append(fields(bankFields));
        if (bankRows.length) {
            bankContent.append(table('Bank File Setup', ['Account Type', 'Print Payment Proof'], bankRows));
        } else if (Array.isArray(details.vendorBankFileSetup) && details.vendorBankFileSetup.length) {
            bankContent.append(empty('Bank file setup is configured.'));
        } else if (!bankFields.length) {
            bankContent.append(empty('No bank file configuration available.'));
        }

        const invoicing = [
            ['Credit Limit', details.creditLimit],
            ['On Hold', details.isOnHold],
            ['Do Not Pay', details.doNotPay],
            ['Default Currency', currency],
            ['Default Expense GL Account', scalar(details.defaultExpenseGLAccount?.name)
                ?? scalar(details.defaultExpenseGLAccount?.id)],
            ['Retainage Percentage', details.retainagePercentage],
        ];
        const additional = [
            section('Supplier Details', fields([
                ['Vendor Type', details.vendorType?.id],
                ['Parent Vendor', scalar(details.parent?.name) ?? scalar(details.parent?.id)],
                ['GL Group', details.accountGroup?.id],
                ['Attachment', details.attachment?.id],
            ])),
            section('Invoicing Details', fields(invoicing)),
            section('Tax Information', fields([
                ['Taxable', defaultContact?.tax?.isTaxable],
                ['Tax ID', details.taxId],
                ['1099 Eligible', details.form1099?.is1099Eligible],
                ['1099 Name', details.form1099?.nameOn1099],
                ['1099 Form', details.form1099?.type],
                ['1099 Box', details.form1099?.box],
            ])),
        ];
        if (syncComments) additional.push(section('Synchronization Comments', comments(syncComments)));

        renderTabs([
            ['Supplier', [
                section('Supplier Summary', availableFields([
                    ['Vendor ID', id],
                    ['Vendor Name', name],
                    ['Status', readable(vendor.status ?? details.status)],
                    ['One-time Use', details.isOneTimeUse],
                    ['Individual Person', details.isIndividualPerson],
                ])),
                section('General Information', availableFields([
                    ['Country', mailingAddress?.country ?? mailingAddress?.countryCode],
                    ['Primary Contact', contactName(primaryContact) ?? contactName(defaultContact)],
                    ...contactFields,
                    ['Mailing Address', address(mailingAddress)],
                ])),
            ]],
            ['Additional Information', additional],
            ['Contact List', [
                section('Primary Contact', fields([
                    ...contactFields,
                    ['Mobile', scalar(primaryContact?.mobile) ?? scalar(defaultContact?.mobile)],
                    ['Mailing Address', address(mailingAddress)],
                ])),
                section('Contact List', table('Contact List', ['Category', 'Contact', 'Email', 'Phone'],
                    contactRows, 'No additional contacts available.')),
            ]],
            ['Payment Information', [
                section('Payment Details', fields([
                    ['Payment Terms', terms],
                    ['Currency', currency],
                    ['Payment Priority', readable(details.paymentPriority)],
                    ['Preferred Payment Method', readable(details.preferredPaymentMethod)],
                    ['Billing Type', readable(details.billingType)],
                    ['Merge Payment Requests', details.mergePaymentRequests],
                    ['Send Payment Notification', details.sendPaymentNotification],
                ])),
                supplierAccount,
            ]],
            ['Bank File', [section('Bank File Setup', bankContent)]],
            ['Payment Providers', [
                section('Payment Providers', table('Payment Providers', ['Provider', 'Status', 'Preferred Payment Method'],
                    providerRows, 'No payment providers configured.')),
            ]],
            ['Restrictions', [
                section('Visibility', fields([['Vendor Restriction', readable(details.vendorRestriction)]])),
                section('Restricted Locations', table('Restricted Locations', ['Location', 'Location Group'],
                    locationRows, 'No restricted locations available.')),
                section('Restricted Departments', table('Restricted Departments', ['Department', 'Department Group'],
                    departmentRows, 'No restricted departments available.')),
            ]],
            ['Item Cross References', [
                section('Cross-reference Entries', table('Item Cross References',
                    ['Item ID', 'Cross-reference Item ID', 'Description', 'Unit'],
                    crossReferenceRows, 'No item cross references available.')),
            ]],
        ]);
    }

    async function loadVendor() {
        try {
            const response = await fetch(page.dataset.api, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const result = await response.json().catch(() => null);
            if (!response.ok) throw new Error(result?.error || 'Unable to load vendor details.');
            const vendor = result?.data;
            if (!vendor || typeof vendor !== 'object' || Array.isArray(vendor)) {
                throw new Error('The server returned invalid vendor details.');
            }

            renderVendor(vendor);
            document.getElementById('vendor-details-content').hidden = false;
        } catch (failure) {
            error.textContent = failure.message || 'Unable to load vendor details.';
            error.hidden = false;
        } finally {
            loading.hidden = true;
        }
    }

    loadVendor();
})();
