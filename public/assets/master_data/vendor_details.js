'use strict';

(() => {
    const page = document.getElementById('vendor-details-page');
    if (!page) return;

    const fromIntacct = page.dataset.source === 'intacct';
    const loading = document.getElementById('vendor-details-loading');
    const error = document.getElementById('vendor-details-error');
    const labels = new Map([
        ['id', 'ID'], ['code', 'Vendor Code'], ['key', 'REST Key'], ['href', 'API Reference'],
        ['email1', 'Email'], ['emailaddress', 'Email'], ['phone1', 'Phone'], ['phonenumber', 'Phone'],
        ['postcode', 'Postal Code'], ['isocountrycode', 'ISO Country Code'],
        ['istaxable', 'Taxable'], ['taxid', 'Tax ID'], ['paymenttermcode', 'Payment Terms'],
        ['currencycode', 'Currency Code'], ['intacctvendorid', 'Sage Intacct REST Key'],
        ['cansync', 'Eligible for Synchronization'], ['source', 'Source Code'],
    ]);
    const sectionRules = [
        ['General Information', /^(id|key|href|code|name|legalname|status|description|source|createdat|updatedat|audit)$/],
        ['Contact Information', /^(contacts?|contactinfo|displaycontact|primarycontact|paytocontact|returntocontact|email|phone|fax|mobile|website|url)/],
        ['Mailing Address', /^(mailingaddress|address|billingaddress|shippingaddress|city$|state$|country$|postcode$|postalcode$|isocountrycode$)/],
        ['Payment and Financial Information', /^(terms?$|payment|currency|bank|account|apaccount|ach|credit|discount|glaccount|financial|remittance)/],
        ['Tax Information', /^(tax|istaxable$|vat|federal|withholding|form1099|is1099|1099)/],
        ['Company Information', /^(company|entity|organization|business|location|subsidiary)/],
        ['Parent and Related Records', /^(parent|related|child|linked|vendorclass|vendortype|vendorgroup)/],
        ['Additional Properties', null],
        ['Synchronization Information', /^(intacctvendorid|comments|cansync|synchronizationstatus)$/],
    ];

    function isRecord(value) {
        return value !== null && typeof value === 'object' && !Array.isArray(value);
    }

    function isNested(value) {
        return Array.isArray(value) ? value.length > 0 : isRecord(value) && Object.keys(value).length > 0;
    }

    function display(value) {
        return value === null || value === undefined
            || (typeof value === 'string' && value.trim() === '')
            || (typeof value === 'object' && !isNested(value))
            ? 'Not provided' : String(value);
    }

    function normalKey(key) {
        return key.replace(/[^a-z0-9]/gi, '').toLowerCase();
    }

    function labelFor(key) {
        if (labels.has(normalKey(key))) return labels.get(normalKey(key));
        return key.replace(/([A-Z]+)([A-Z][a-z])/g, '$1 $2')
            .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
            .replace(/([A-Za-z])([0-9])/g, '$1 $2')
            .split(/[._\s-]+/)
            .filter(Boolean)
            .map(word => /^(id|iso|url|vat|ach|gl|ap)$/i.test(word) ? word.toUpperCase() : word[0].toUpperCase() + word.slice(1))
            .join(' ') || key || 'Unnamed field';
    }

    function fieldGrid(entries) {
        const grid = document.createElement('dl');
        grid.className = 'vendor-details-fields';
        for (const [label, value] of entries) {
            const field = document.createElement('div');
            const term = document.createElement('dt');
            const description = document.createElement('dd');
            term.textContent = label;
            description.textContent = display(value);
            field.append(term, description);
            grid.appendChild(field);
        }
        return grid;
    }

    function expandable(label, value) {
        const details = document.createElement('details');
        details.className = 'vendor-details-object';
        const title = document.createElement('summary');
        title.textContent = Array.isArray(value) ? label + ' (' + value.length + ')' : label;
        details.appendChild(title);
        details.addEventListener('toggle', function populate() {
            if (!details.open) return;
            details.removeEventListener('toggle', populate);
            details.appendChild(Array.isArray(value) ? renderArray(value) : renderFields(Object.entries(value)));
        });
        return details;
    }

    function renderArray(values) {
        const list = document.createElement('ol');
        list.className = 'vendor-details-items';
        values.forEach(value => {
            const item = document.createElement('li');
            if (isNested(value) && Array.isArray(value)) {
                item.appendChild(expandable('Items', value));
            } else if (isNested(value)) {
                item.classList.add('vendor-details-item-card');
                item.appendChild(renderFields(Object.entries(value)));
            } else {
                item.textContent = display(value);
            }
            list.appendChild(item);
        });
        return list;
    }

    function renderFields(entries) {
        const container = document.createElement('div');
        container.className = 'vendor-details-field-stack';
        const simple = [];
        const nested = [];
        for (const [key, value, label = labelFor(key)] of entries) {
            if (isNested(value)) nested.push(expandable(label, value));
            else simple.push([label, value]);
        }
        if (simple.length) container.appendChild(fieldGrid(simple));
        container.append(...nested);
        return container;
    }

    function renderSections(vendor) {
        const sections = new Map(sectionRules.map(([name]) => [name, []]));
        const hasNativeDetails = fromIntacct && isRecord(vendor.details) && isNested(vendor.details);
        for (const [key, value] of Object.entries(hasNativeDetails ? vendor.details : vendor)) {
            const field = normalKey(key);
            const section = sectionRules.find(([, pattern]) => pattern?.test(field))?.[0] ?? 'Additional Properties';
            let label;
            if (field === 'id') label = hasNativeDetails ? 'Sage Intacct Vendor ID' : (fromIntacct ? 'Sage Intacct REST Key' : 'Oracle Vendor ID');
            if (hasNativeDetails && field === 'key') label = 'Sage Intacct REST Key';
            sections.get(section).push([key, value, label]);
        }
        if (hasNativeDetails) {
            const hasComments = vendor.comments !== null && vendor.comments !== undefined && vendor.comments !== '';
            const mapped = Object.entries(vendor).filter(([key]) => key !== 'details' && !(hasComments && key === 'comments'));
            if (hasComments) {
                sections.get('Synchronization Information').push(['comments', vendor.comments]);
            }
            sections.get('Additional Properties').push(['masterDataRecord', Object.fromEntries(mapped)]);
        }

        const container = document.getElementById('vendor-details-sections');
        for (const [title, entries] of sections) {
            if (!entries.length) continue;
            const section = document.createElement('section');
            section.className = 'card vendor-details-card';
            const heading = document.createElement('h2');
            heading.textContent = title;
            section.append(heading, renderFields(entries));
            container.appendChild(section);
        }
    }

    async function loadVendor() {
        try {
            const response = await fetch(page.dataset.api, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const result = await response.json().catch(() => null);
            if (!response.ok) throw new Error(result?.error || 'Unable to load vendor details.');
            const vendor = result?.data;
            if (!isRecord(vendor)) throw new Error('The server returned invalid vendor details.');

            const id = fromIntacct ? vendor.code : vendor.id;
            const subtitle = document.getElementById('vendor-details-subtitle');
            subtitle.textContent = display(vendor.name) + ' | ' + display(id);
            subtitle.hidden = false;
            document.getElementById('vendor-details-summary').appendChild(fieldGrid([
                ['Vendor ID', id],
                ['Vendor Name', vendor.name],
                ['Status', vendor.status],
                ['Currency', vendor.currency_code],
                ['Payment Terms', vendor.payment_term_code],
                ['Email', vendor.email_address],
                ['Phone', vendor.phone_number],
                ['Source', fromIntacct ? 'Sage Intacct' : 'Oracle'],
            ]));
            renderSections(vendor);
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
