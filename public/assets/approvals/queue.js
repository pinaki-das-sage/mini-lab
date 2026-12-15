/**
 * Purpose: Loads the approval queue and sends approve and reject decisions to the approvals API.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
'use strict';

(() => {
    const app = document.getElementById('approval-app');
    const rows = document.getElementById('approval-rows');
    const message = document.getElementById('approval-message');
    const dialog = document.getElementById('reject-dialog');
    const rejectForm = document.getElementById('reject-form');
    const reason = rejectForm.elements.reason;
    const level = Number(app.dataset.level);
    const canDecide = app.dataset.canDecide === '1';
    const columns = 8;
    let rejecting = null;

    function showMessage(text, isError = false, details = []) {
        message.replaceChildren(document.createTextNode(text));
        if (details.length > 1 || (details.length === 1 && details[0] !== text)) {
            const list = document.createElement('ul');
            details.forEach((detail) => {
                const item = document.createElement('li');
                item.textContent = detail;
                list.appendChild(item);
            });
            message.appendChild(list);
        }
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
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            const error = new Error(data.error || 'The request failed.');
            error.details = Array.isArray(data.errors) ? data.errors : [];
            throw error;
        }
        return data;
    }

    function money(amount, currency) {
        try {
            return new Intl.NumberFormat(undefined, { style: 'currency', currency }).format(amount);
        } catch (ignored) {
            return amount.toFixed(2) + ' ' + currency;
        }
    }

    function appendCell(row, value) {
        const cell = document.createElement('td');
        cell.textContent = value;
        row.appendChild(cell);
        return cell;
    }

    function button(label, className, onClick) {
        const element = document.createElement('button');
        element.type = 'button';
        element.className = 'button button--small ' + className;
        element.textContent = label;
        element.addEventListener('click', onClick);
        return element;
    }

    function approvalLabel(invoice) {
        if (level === 1 && invoice.requiredLevels === 2) return 'Then level 2';
        return 'Final approval';
    }

    function showEmpty(text) {
        const row = document.createElement('tr');
        const cell = appendCell(row, text);
        cell.colSpan = columns;
        rows.replaceChildren(row);
    }

    async function loadQueue() {
        const data = await request('/approvals/queue?level=' + level);
        if (data.invoices.length === 0) {
            showEmpty(`No invoices are waiting for level ${level} approval.`);
            return;
        }
        rows.replaceChildren();
        data.invoices.forEach((invoice) => {
            const row = document.createElement('tr');
            const link = document.createElement('a');
            link.href = app.dataset.detail + encodeURIComponent(invoice.invoiceId);
            link.textContent = invoice.invoiceNumber;
            appendCell(row, '').appendChild(link);
            appendCell(row, invoice.vendorName);
            appendCell(row, invoice.invoiceDate);
            appendCell(row, invoice.dueDate || '—');
            appendCell(row, money(invoice.totalAmount, invoice.currencyCode));
            appendCell(row, approvalLabel(invoice));
            appendCell(row, invoice.submittedBy || 'Unknown');
            const actions = document.createElement('td');
            const blockedReason = invoice.blockedReason || (canDecide ? null : 'You need Approvals: Update to decide.');
            if (blockedReason) {
                const note = document.createElement('span');
                note.className = 'approval-blocked';
                note.textContent = blockedReason;
                actions.appendChild(note);
            } else {
                actions.append(
                    button('Approve', '', () => approve(invoice, row)),
                    button('Reject', 'button--danger', () => openReject(invoice, row)),
                );
            }
            row.appendChild(actions);
            rows.appendChild(row);
        });
    }

    function describe(result, invoice) {
        if (result.status === 'REJECTED') return `Invoice ${invoice.invoiceNumber} rejected.`;
        if (result.status === 'PARTIALLY_APPROVED') return `Invoice ${invoice.invoiceNumber} partially approved and sent to level 2.`;
        return `Invoice ${invoice.invoiceNumber} approved.`;
    }

    async function decide(invoice, row, decision, comment = '') {
        row.querySelectorAll('button').forEach((element) => { element.disabled = true; });
        try {
            const action = decision === 'APPROVE' ? 'approve' : 'reject';
            const result = await request(`/approvals/level${level}/${action}/${invoice.invoiceId}`, {
                method: 'POST',
                body: JSON.stringify({ comment }),
            });
            showMessage(describe(result, invoice));
        } catch (error) {
            showMessage(error.message, true, error.details);
        }
        // Reload after every decision so a stale or refused row reflects the current state.
        await loadQueue().catch((error) => showMessage(error.message, true));
    }

    function approve(invoice, row) {
        if (!window.confirm(`Approve invoice ${invoice.invoiceNumber}?`)) return;
        decide(invoice, row, 'APPROVE');
    }

    function openReject(invoice, row) {
        rejecting = { invoice, row };
        rejectForm.reset();
        reason.setCustomValidity('');
        document.getElementById('reject-invoice').textContent = invoice.invoiceNumber;
        dialog.showModal();
        reason.focus();
    }

    reason.addEventListener('input', () => reason.setCustomValidity(''));
    rejectForm.addEventListener('submit', (event) => {
        event.preventDefault();
        const text = reason.value.trim();
        if (text === '') {
            reason.setCustomValidity('Enter a reason for the rejection.');
            reason.reportValidity();
            return;
        }
        dialog.close();
        decide(rejecting.invoice, rejecting.row, 'REJECT', text);
    });
    document.getElementById('cancel-reject').addEventListener('click', () => dialog.close());
    document.getElementById('refresh-queue').addEventListener('click', () => {
        showMessage('');
        loadQueue().catch((error) => showMessage(error.message, true));
    });
    loadQueue().catch((error) => {
        showEmpty('The approval queue could not be loaded.');
        showMessage(error.message, true);
    });
})();
