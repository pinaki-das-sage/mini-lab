/**
 * Purpose: Connects the user-management form to the authenticated JSON API.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
'use strict';

(() => {
    const app = document.getElementById('user-app');
    const form = document.getElementById('user-form');
    const editor = document.getElementById('user-editor');
    const rows = document.getElementById('user-rows');
    const message = document.getElementById('user-message');
    const role = form.elements.role;
    let users = [];

    function showMessage(text, isError = false) {
        message.textContent = text;
        message.className = 'notice' + (isError ? ' notice--error' : ' notice--success');
        message.hidden = !text;
    }

    async function request(path, options = {}) {
        const headers = { Accept: 'application/json', ...(options.headers || {}) };
        if (options.method && options.method !== 'GET') {
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-Token'] = app.dataset.csrf;
        }
        const response = await fetch(app.dataset.api + path, { ...options, headers, credentials: 'same-origin' });
        const data = await response.json();
        if (!response.ok) throw new Error(data.error || 'The request failed.');
        return data;
    }

    function updatePermissionVisibility() {
        const isAdmin = role.value === 'admin';
        const presetButtons = document.getElementById('preset-buttons');
        if (presetButtons) presetButtons.hidden = isAdmin;
        document.querySelectorAll('#permission-editor tbody tr').forEach((row) => {
            row.hidden = isAdmin && !row.hasAttribute('data-admin-grantable');
        });
    }

    // Mirrors the user-type table in the approvals design doc.
    const PRESETS = {
        normal: { invoices: ['create', 'read', 'update'], approvals: ['read'] },
        approver1: { invoices: ['read'], approvals: ['read'], approval_level_1: ['update'] },
        approver2: { invoices: ['read'], approvals: ['read'], approval_level_2: ['update'] },
    };

    function applyPreset(name) {
        const preset = PRESETS[name];
        form.querySelectorAll('[data-object]').forEach((checkbox) => {
            checkbox.checked = !checkbox.disabled && (preset[checkbox.dataset.object] || []).includes(checkbox.dataset.action);
        });
    }

    function editUser(user = null) {
        form.reset();
        form.elements.id.value = user ? String(user.id) : '';
        form.elements.username.value = user ? user.username : '';
        form.elements.display_name.value = user ? user.display_name : '';
        form.elements.role.value = user ? user.role : 'non-admin';
        form.elements.active.checked = user ? user.active : true;
        form.elements.password.required = !user;
        form.querySelectorAll('[data-object]').forEach((checkbox) => {
            checkbox.checked = !checkbox.disabled && user?.permissions?.[checkbox.dataset.object]?.[checkbox.dataset.action] === true;
        });
        document.getElementById('editor-title').textContent = user ? 'Edit user' : 'New user';
        updatePermissionVisibility();
        editor.hidden = false;
        form.elements.username.focus();
    }

    function appendCell(row, value) {
        const cell = document.createElement('td');
        cell.textContent = value;
        row.appendChild(cell);
    }

    async function loadUsers() {
        const data = await request('/users');
        users = data.users;
        rows.replaceChildren();
        if (users.length === 0) {
            const row = document.createElement('tr');
            const cell = document.createElement('td');
            cell.colSpan = 5;
            cell.textContent = 'No users found.';
            row.appendChild(cell);
            rows.appendChild(row);
            return;
        }
        users.forEach((user) => {
            const row = document.createElement('tr');
            appendCell(row, user.username);
            appendCell(row, user.display_name);
            appendCell(row, user.role);
            appendCell(row, user.active ? 'Active' : 'Inactive');
            const actions = document.createElement('td');
            const edit = document.createElement('button');
            edit.type = 'button'; edit.className = 'button button--small button--secondary'; edit.textContent = 'Edit';
            edit.addEventListener('click', () => editUser(user));
            const remove = document.createElement('button');
            remove.type = 'button'; remove.className = 'button button--small button--danger'; remove.textContent = 'Delete';
            remove.addEventListener('click', async () => {
                if (!window.confirm(`Delete user ${user.username}?`)) return;
                try {
                    await request('/users/' + user.id + '/delete', { method: 'POST' });
                    editor.hidden = true;
                    await loadUsers();
                    showMessage('User deleted.');
                } catch (error) { showMessage(error.message, true); }
            });
            actions.append(edit, remove); row.appendChild(actions); rows.appendChild(row);
        });
    }

    document.getElementById('new-user').addEventListener('click', () => editUser());
    document.getElementById('cancel-user').addEventListener('click', () => { editor.hidden = true; });
    role.addEventListener('change', updatePermissionVisibility);
    form.querySelectorAll('[data-preset]').forEach((button) => {
        button.addEventListener('click', () => applyPreset(button.dataset.preset));
    });
    // A user may approve at only one level; the server enforces the same rule.
    const levelBoxes = form.querySelectorAll('tr[data-admin-grantable] [data-object]');
    levelBoxes.forEach((checkbox) => {
        checkbox.addEventListener('change', () => {
            if (checkbox.checked && Array.from(levelBoxes).some((other) => other !== checkbox && other.checked)) {
                checkbox.checked = false;
                window.alert('A user can be an approver for only one approval level.');
            }
        });
    });
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const approvalsRead = form.querySelector('[data-object="approvals"][data-action="read"]');
        if (role.value !== 'admin' && Array.from(levelBoxes).some((box) => box.checked) && approvalsRead && !approvalsRead.checked) {
            window.alert('Approval level users also need Approvals: Read.');
            return;
        }
        const permissions = {};
        form.querySelectorAll('[data-object]').forEach((checkbox) => {
            if (!permissions[checkbox.dataset.object]) permissions[checkbox.dataset.object] = {};
            permissions[checkbox.dataset.object][checkbox.dataset.action] = !checkbox.disabled && checkbox.checked;
        });
        const id = form.elements.id.value;
        const payload = {
            username: form.elements.username.value,
            display_name: form.elements.display_name.value,
            role: form.elements.role.value,
            active: form.elements.active.checked,
            permissions,
        };
        if (form.elements.password.value) payload.password = form.elements.password.value;
        try {
            await request(id ? '/users/' + id + '/update' : '/users', { method: 'POST', body: JSON.stringify(payload) });
            editor.hidden = true;
            await loadUsers();
            showMessage(id ? 'User updated.' : 'User created.');
        } catch (error) { showMessage(error.message, true); }
    });
    loadUsers().catch((error) => showMessage(error.message, true));
})();
