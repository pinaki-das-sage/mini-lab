import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

const source = await readFile(new URL('../public/assets/master_data/master_data.js', import.meta.url), 'utf8');

class MockElement {
    constructor(id = '') {
        this.id = id;
        this.dataset = {};
        this.children = [];
        this.listeners = new Map();
        this.attributes = new Map();
        this.style = {};
        this.classList = {
            add: name => { this.className = `${this.className || ''} ${name}`.trim(); },
            toggle: (name, enabled) => {
                const classes = new Set((this.className || '').split(/\s+/).filter(Boolean));
                if (enabled) classes.add(name);
                else classes.delete(name);
                this.className = [...classes].join(' ');
            },
        };
        this.hidden = false;
        this.disabled = false;
        this.value = '';
        this.textContent = '';
        this.className = '';
    }

    addEventListener(type, handler) {
        const handlers = this.listeners.get(type) || [];
        handlers.push(handler);
        this.listeners.set(type, handlers);
    }

    async emit(type, event = {}) {
        event.target ||= this;
        for (const handler of this.listeners.get(type) || []) await handler(event);
    }

    append(...nodes) {
        for (const node of nodes) {
            if (node?.isFragment) this.children.push(...node.children);
            else this.children.push(node);
        }
    }

    appendChild(node) {
        this.append(node);
        return node;
    }

    add(node) {
        this.appendChild(node);
    }

    replaceChildren(...nodes) {
        this.children = [];
        this.append(...nodes);
    }

    setAttribute(name, value) {
        this.attributes.set(name, String(value));
    }

    getAttribute(name) {
        return this.attributes.get(name) ?? null;
    }

    removeAttribute(name) {
        this.attributes.delete(name);
    }

    closest(selector) {
        return selector === 'th' ? this.header : null;
    }

    querySelector(selector) {
        if (selector === 'span') return this.arrow;
        if (selector === '.pagination-summary') return this.summary;
        if (selector === '.pagination-buttons') return this.buttons;
        return null;
    }

    querySelectorAll(selector) {
        if (selector === 'select[data-filter]') return this.filters?.filter(control => control.tagName === 'SELECT') || [];
        if (selector === '[data-filter]') return this.filters || [];
        return [];
    }

    focus() {
        this.focused = true;
    }

    showModal() {
        this.open = true;
    }

    close() {
        this.open = false;
    }
}

class MockOption extends MockElement {
    constructor(text, value) {
        super('option');
        this.textContent = text;
        this.value = value;
    }
}

function createHarness(fetchHandler, records = []) {
    const ids = new Map();
    const make = id => {
        const element = new MockElement(id);
        ids.set(id, element);
        return element;
    };
    const app = make('master-data-app');
    app.dataset.api = '/api/index.php';
    app.dataset.csrf = 'csrf-master-test';
    app.dataset.canSync = 'false';
    const vendorsTab = make('vendors-tab');
    vendorsTab.setAttribute('aria-controls', 'vendors-panel');
    const glTab = make('gl-tab');
    glTab.setAttribute('aria-controls', 'gl-panel');
    const vendorsPanel = make('vendors-panel');
    const glPanel = make('gl-panel');
    app.querySelectorAll = selector => selector === '.master-tabs [role="tab"]' ? [vendorsTab, glTab] : [];
    const filters = make('vendor-filters');
    const search = new MockElement('vendor-search');
    search.dataset.filter = 'search';
    search.tagName = 'INPUT';
    const status = new MockElement('vendor-status');
    status.dataset.filter = 'status';
    status.tagName = 'SELECT';
    filters.filters = [search, status];
    filters.addEventListener = MockElement.prototype.addEventListener;
    filters.querySelectorAll = MockElement.prototype.querySelectorAll;
    const body = make('vendor-rows');
    const error = make('vendor-error');
    const warning = make('vendor-warning');
    const refresh = make('vendor-refresh');
    const message = make('master-data-message');
    const clear = make('vendor-clear');
    const group = make('vendor-group');
    const nav = make('vendor-pagination');
    nav.summary = new MockElement('pagination-summary');
    nav.buttons = new MockElement('pagination-buttons');
    nav.querySelector = MockElement.prototype.querySelector;
    const table = make('vendor-table');
    const sortButtons = ['code', 'name'].map(field => {
        const button = new MockElement();
        button.dataset.sort = field;
        button.arrow = new MockElement('span');
        button.header = new MockElement('th');
        button.header.setAttribute('aria-sort', 'ascending');
        button.querySelector = MockElement.prototype.querySelector;
        button.closest = MockElement.prototype.closest;
        return button;
    });

    const vendorForm = make('vendor-form');
    vendorForm.elements = { vendor_code: new MockElement(), vendor_name: new MockElement() };
    vendorForm.reset = () => {};
    const editor = make('vendor-editor');
    make('vendor-form-error');
    make('vendor-create');
    make('vendor-cancel');
    make('vendor-close');
    make('record-dialog-close');
    make('record-dialog');
    make('record-dialog-title');
    make('record-details');
    const additional = make('record-additional');
    additional.parentElement = new MockElement();

    const document = {
        getElementById: id => ids.get(id) || null,
        createElement: tag => {
            const element = new MockElement(tag);
            element.tagName = tag.toUpperCase();
            return element;
        },
        createDocumentFragment: () => {
            const fragment = new MockElement('fragment');
            fragment.isFragment = true;
            return fragment;
        },
        createTextNode: text => ({ textContent: text }),
        querySelectorAll: selector => {
            if (selector === '#vendor-table button[data-sort]') return sortButtons;
            return [];
        },
    };
    const requests = [];
    const fetch = async (url, options) => {
        requests.push({ url, options });
        return fetchHandler(url, options, requests.length, records);
    };
    const context = {
        document,
        fetch,
        Option: MockOption,
        URL,
        URLSearchParams,
        Intl,
        Set,
        Map,
        Array,
        String,
        JSON,
        window: { location: { href: 'http://localhost/master_data/' } },
        console,
    };
    vm.runInNewContext(source, context, { filename: 'master_data.js' });

    return {
        ids, app, body, error, warning, refresh, message, filters, search, status,
        nav, sortButtons, editor, requests, vendorsTab, glTab, vendorsPanel, glPanel,
        ready: new Promise(resolve => setImmediate(resolve)),
    };
}

function response(data, status = 200) {
    return { ok: status >= 200 && status < 300, status, json: async () => ({ data }) };
}

function vendor(id, overrides = {}) {
    return {
        id,
        code: `V-${id}`,
        name: `Vendor ${id}`,
        email_address: 'ap@example.test',
        phone_number: null,
        payment_term_code: 'NET30',
        currency_code: 'USD',
        status: 'ACTIVE',
        source: 'oracle',
        can_sync: false,
        comments: '',
        ...overrides,
    };
}

test('vendor list sorts, paginates, searches and renders comments as text', async () => {
    const records = Array.from({ length: 21 }, (_, index) => vendor(index + 1));
    records[0].comments = 'ERROR <script>alert(1)</script>';
    const harness = createHarness(async () => response(records), records);
    await harness.ready;

    assert.equal(harness.body.children.length, 20);
    assert.equal(harness.body.children[0].children[0].textContent, 'V-1');
    assert.equal(harness.nav.summary.textContent, 'Showing 1–20 of 21 records');
    const next = harness.nav.buttons.children.find(button => button.textContent === 'Next');
    await next.emit('click');
    assert.equal(harness.body.children.length, 1);
    assert.equal(harness.body.children[0].children[0].textContent, 'V-21');

    await harness.sortButtons[1].emit('click');
    assert.equal(harness.body.children[0].children[1].textContent, 'Vendor 1');
    harness.search.value = 'vendor 3';
    await harness.filters.emit('submit', { preventDefault() {} });
    assert.equal(harness.body.children.length, 1);
    assert.ok(harness.body.children.every(row => row.children[1].textContent.toLowerCase().includes('vendor 3')));
    harness.search.value = '';
    harness.status.value = 'INACTIVE';
    await harness.filters.emit('submit', { preventDefault() {} });
    assert.match(harness.body.children[0].children[0].textContent, /No vendors found/);

    const commentHarness = createHarness(async () => response([vendor(1, { comments: 'ERROR <script>alert(1)</script>' })]));
    await commentHarness.ready;
    const commentsCell = commentHarness.body.children[0].children[8];
    assert.equal(commentsCell.children[0].children[1].textContent, 'ERROR <script>alert(1)</script>');
    assert.equal('innerHTML' in commentsCell.children[0].children[1], false);
});

test('vendor create control opens its modal and empty lists render a clear empty state', async () => {
    const harness = createHarness(async () => response([]));
    await harness.ready;
    await harness.ids.get('vendor-create').emit('click');
    assert.equal(harness.editor.open, true);
    assert.equal(harness.error.hidden, true);
    assert.match(harness.body.children[0].children[0].textContent, /No vendors found/);
    assert.equal(harness.nav.hidden, true);
});

test('master-data tabs update selected state and panel visibility', async () => {
    const harness = createHarness(async () => response([]));
    await harness.ready;
    assert.equal(harness.vendorsTab.getAttribute('aria-selected'), 'true');
    assert.equal(harness.vendorsPanel.hidden, false);
    assert.equal(harness.glTab.getAttribute('aria-selected'), 'false');
    assert.equal(harness.glPanel.hidden, true);

    await harness.glTab.emit('click');
    assert.equal(harness.vendorsTab.getAttribute('aria-selected'), 'false');
    assert.equal(harness.vendorsPanel.hidden, true);
    assert.equal(harness.glTab.getAttribute('aria-selected'), 'true');
    assert.equal(harness.glPanel.hidden, false);
});

test('API network failures are surfaced and loading state is cleared', async () => {
    const harness = createHarness(async () => { throw new Error('offline'); });
    await harness.ready;
    assert.equal(harness.error.hidden, false);
    assert.match(harness.error.textContent, /Unable to reach the server/);
    assert.equal(harness.refresh.disabled, false);
    assert.match(harness.body.children[0].children[0].textContent, /Unable to load vendors/);
});
