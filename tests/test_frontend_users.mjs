import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

const source = await readFile(new URL('../public/assets/js/users.js', import.meta.url), 'utf8');

class MockElement {
    constructor(id = '') {
        this.id = id;
        this.dataset = {};
        this.children = [];
        this.listeners = new Map();
        this.attributes = new Map();
        this.hidden = false;
        this.disabled = false;
        this.checked = false;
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
        for (const handler of this.listeners.get(type) || []) {
            await handler(event);
        }
    }

    append(...nodes) {
        this.children.push(...nodes);
    }

    appendChild(node) {
        this.children.push(node);
        return node;
    }

    replaceChildren(...nodes) {
        this.children = [...nodes];
    }

    setAttribute(name, value) {
        this.attributes.set(name, String(value));
    }

    hasAttribute(name) {
        return this.attributes.has(name);
    }

    focus() {
        this.focused = true;
    }
}

function createHarness(fetchHandler) {
    const ids = new Map();
    const make = id => {
        const element = new MockElement(id);
        ids.set(id, element);
        return element;
    };

    const app = make('user-app');
    app.dataset.api = '/api/index.php';
    app.dataset.csrf = 'csrf-test-token';
    const form = make('user-form');
    const editor = make('user-editor');
    const rows = make('user-rows');
    const message = make('user-message');
    const role = new MockElement('role');
    role.value = 'non-admin';
    const id = new MockElement('id');
    const username = new MockElement('username');
    const displayName = new MockElement('display_name');
    const active = new MockElement('active');
    active.checked = true;
    const password = new MockElement('password');
    form.elements = { id, username, display_name: displayName, role, active, password };

    const permissionRows = [];
    for (const [object, actions] of Object.entries({
        vendors: ['create', 'read', 'update', 'delete'],
        gl_accounts: ['create', 'read', 'update', 'delete'],
        invoices: ['create', 'read', 'update', 'delete'],
        approvals: ['read'],
        approval_level_1: ['update'],
        approval_level_2: ['update'],
    })) {
        const row = new MockElement();
        row.setAttribute('data-admin-grantable', '');
        permissionRows.push(row);
        for (const action of actions) {
            const checkbox = new MockElement();
            checkbox.dataset.object = object;
            checkbox.dataset.action = action;
            checkbox.disabled = (object === 'vendors' && ['update', 'delete'].includes(action))
                || (object === 'gl_accounts' && action !== 'read');
            checkbox.defaultChecked = false;
            row.children.push(checkbox);
        }
    }
    const checkboxes = permissionRows.flatMap(row => row.children);
    const presetButtons = ['normal', 'approver1', 'approver2'].map(preset => {
        const button = new MockElement();
        button.dataset.preset = preset;
        return button;
    });

    form.querySelectorAll = selector => {
        if (selector === '[data-object]') return checkboxes;
        if (selector === '[data-preset]') return presetButtons;
        if (selector === 'tr[data-admin-grantable] [data-object]') {
            return checkboxes.filter(box => box.dataset.object.startsWith('approval_level_'));
        }
        return [];
    };
    form.querySelector = selector => {
        if (selector === '[data-object="approvals"][data-action="read"]') {
            return checkboxes.find(box => box.dataset.object === 'approvals' && box.dataset.action === 'read');
        }
        return null;
    };
    form.reset = () => {
        for (const control of Object.values(form.elements)) {
            control.value = control.defaultValue || '';
            control.checked = control.defaultChecked || false;
        }
        checkboxes.forEach(box => { box.checked = box.defaultChecked; });
    };

    const permissionTableRows = permissionRows.map((row, index) => {
        row.hasAttribute = name => name === 'data-admin-grantable' && index >= 4;
        return row;
    });
    const presetContainer = make('preset-buttons');
    const title = make('editor-title');
    const newUser = make('new-user');
    const cancelUser = make('cancel-user');
    const document = {
        getElementById: key => ids.get(key) || null,
        createElement: tag => {
            const element = new MockElement(tag);
            element.tagName = tag.toUpperCase();
            return element;
        },
        querySelectorAll: selector => selector === '#permission-editor tbody tr' ? permissionTableRows : [],
    };
    const requests = [];
    const fetch = async (url, options) => {
        requests.push({ url, options });
        return fetchHandler(url, options, requests.length);
    };
    const context = {
        document,
        fetch,
        window: { confirm: () => true, alert: messageText => { context.alerts.push(messageText); } },
        alerts: [],
        console,
    };
    vm.runInNewContext(source, context, { filename: 'users.js' });

    return {
        ids, app, form, editor, rows, message, role, checkboxes, presetButtons, permissionTableRows,
        title, newUser, cancelUser, requests, context,
        ready: new Promise(resolve => setImmediate(resolve)),
    };
}

function response(body, status = 200) {
    return {
        ok: status >= 200 && status < 300,
        status,
        json: async () => body,
    };
}

test('permission editor enforces disabled actions and role-based visibility', async () => {
    const harness = createHarness(async () => response({ users: [] }));
    await harness.ready;
    await harness.presetButtons[0].emit('click');
    const vendorCreate = harness.checkboxes.find(box => box.dataset.object === 'vendors' && box.dataset.action === 'create');
    const vendorUpdate = harness.checkboxes.find(box => box.dataset.object === 'vendors' && box.dataset.action === 'update');
    assert.equal(vendorCreate.checked, false);
    assert.equal(vendorUpdate.checked, false);

    harness.role.value = 'admin';
    await harness.role.emit('change');
    assert.equal(harness.ids.get('preset-buttons').hidden, true);
    assert.equal(harness.permissionTableRows[0].hidden, true);
    harness.role.value = 'non-admin';
    await harness.role.emit('change');
    assert.equal(harness.permissionTableRows[0].hidden, false);
});

test('permission presets set supported grants without enabling disabled checkboxes', async () => {
    const harness = createHarness(async () => response({ users: [] }));
    await harness.ready;
    await harness.presetButtons[0].emit('click');
    const isChecked = (object, action) => harness.checkboxes.find(box =>
        box.dataset.object === object && box.dataset.action === action).checked;
    assert.equal(isChecked('invoices', 'create'), true);
    assert.equal(isChecked('approvals', 'read'), true);
    assert.equal(isChecked('vendors', 'update'), false);
    assert.equal(isChecked('gl_accounts', 'create'), false);
});

test('user table renders untrusted values as text and displays empty state', async () => {
    const hostileUsername = '<img src=x onerror=alert(1)>';
    const harness = createHarness(async () => response({
        users: [{ username: hostileUsername, display_name: 'User', role: 'non-admin', active: true }],
    }));
    await harness.ready;
    assert.equal(harness.rows.children[0].children[0].textContent, hostileUsername);
    assert.equal('innerHTML' in harness.rows.children[0].children[0], false);

    const emptyHarness = createHarness(async () => response({ users: [] }));
    await emptyHarness.ready;
    assert.equal(emptyHarness.rows.children[0].children[0].textContent, 'No users found.');
});

test('user creation constructs same-origin CSRF headers and reports API failures', async () => {
    const harness = createHarness(async (url, options) => {
        if (options.method === 'POST') return response({ error: 'Invalid user data.' }, 422);
        return response({ users: [] });
    });
    await harness.ready;
    await harness.newUser.emit('click');
    assert.equal(harness.editor.hidden, false);
    harness.form.elements.username.value = 'new-user';
    harness.form.elements.display_name.value = 'New User';
    harness.form.elements.password.value = 'local-password';
    await harness.form.emit('submit', { preventDefault() {} });

    const request = harness.requests.find(item => item.options.method === 'POST');
    assert.equal(request.url, '/api/index.php/users');
    assert.equal(request.options.credentials, 'same-origin');
    assert.equal(request.options.headers['X-CSRF-Token'], 'csrf-test-token');
    assert.equal(request.options.headers['Content-Type'], 'application/json');
    assert.equal(JSON.parse(request.options.body).password, 'local-password');
    assert.equal(harness.message.textContent, 'Invalid user data.');
    assert.equal(harness.message.hidden, false);
});
