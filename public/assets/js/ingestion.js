/**
 * Purpose: Team 2 upload page: uploads a document, reads PDF text with pdf.js in the browser,
 * sends only the raw text to the server, and shows the server's draft extraction.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
'use strict';

(() => {
    const app = document.getElementById('ingestion-app');
    if (!app) return;
    const api = app.dataset.api;
    const maxBytes = Number(app.dataset.maxBytes);
    const allowedTypes = ['application/pdf', 'image/png', 'image/jpeg'];
    const MAX_PDF_PAGES = 20;
    const MIN_TEXT_CHARACTERS = 20; // Fewer non-space characters than this means "no real text layer".
    const MAX_TEXT_BYTES = 30000;

    const form = document.getElementById('upload-form');
    const input = document.getElementById('file-input');
    const dropZone = document.getElementById('drop-zone');
    const progress = document.getElementById('upload-progress');
    const steps = document.getElementById('steps');
    const message = document.getElementById('ingestion-message');
    const result = document.getElementById('result');
    const readButton = document.getElementById('result-read');
    let pdfjsPromise = null;

    // ---- Small helpers -------------------------------------------------------

    function showMessage(text, kind = 'info') {
        message.textContent = text;
        message.className = 'notice' + (kind === 'error' ? ' notice--error' : kind === 'success' ? ' notice--success' : '');
        message.hidden = !text;
    }

    function setStep(name, state) {
        const item = steps.querySelector(`[data-step="${name}"]`);
        item.classList.remove('is-active', 'is-done', 'is-skipped');
        if (state) item.classList.add('is-' + state);
    }

    function resetSteps() {
        steps.hidden = false;
        steps.querySelectorAll('li').forEach((item) => item.classList.remove('is-active', 'is-done', 'is-skipped'));
    }

    function formatBytes(bytes) {
        return bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    function cell(row, text, className) {
        const td = document.createElement('td');
        td.textContent = text;
        if (className) td.className = className;
        row.appendChild(td);
        return td;
    }

    async function requestJson(path, options = {}) {
        const headers = { Accept: 'application/json', ...(options.headers || {}) };
        if (options.method && options.method !== 'GET') headers['X-CSRF-Token'] = app.dataset.csrf;
        const response = await fetch(api + path, { ...options, headers, credentials: 'same-origin' });
        const data = await response.json().catch(() => null);
        if (!response.ok) throw new Error((data && data.error) || `Request failed with HTTP ${response.status}.`);
        return data;
    }

    // ---- Upload with progress (fetch cannot report upload progress) ----------

    function uploadFile(file) {
        return new Promise((resolve, reject) => {
            const body = new FormData();
            body.append('file', file);
            const xhr = new XMLHttpRequest();
            xhr.open('POST', api + '/uploads');
            xhr.setRequestHeader('Accept', 'application/json');
            xhr.setRequestHeader('X-CSRF-Token', app.dataset.csrf);
            xhr.responseType = 'json';
            const bar = progress.querySelector('.progress__bar');
            progress.hidden = false;
            bar.style.width = '0';
            xhr.upload.addEventListener('progress', (event) => {
                if (event.lengthComputable) bar.style.width = Math.round((event.loaded / event.total) * 100) + '%';
            });
            xhr.addEventListener('load', () => {
                bar.style.width = '100%';
                if (xhr.status === 201 && xhr.response) resolve(xhr.response);
                else reject(new Error((xhr.response && xhr.response.error) || `Upload failed with HTTP ${xhr.status}.`));
            });
            xhr.addEventListener('error', () => reject(new Error('The upload failed. Check your connection and try again.')));
            xhr.send(body);
        });
    }

    // ---- PDF text layer with pdf.js -------------------------------------------

    function loadPdfjs() {
        if (!pdfjsPromise) {
            pdfjsPromise = import(app.dataset.pdfjs).then((pdfjs) => {
                pdfjs.GlobalWorkerOptions.workerSrc = app.dataset.pdfjsWorker;
                return pdfjs;
            }).catch((error) => {
                pdfjsPromise = null;
                throw new Error('The PDF reader could not be loaded (' + error.message + ').');
            });
        }
        return pdfjsPromise;
    }

    /** Rebuilds reading-order lines: group text pieces by their vertical position, then sort left to right. */
    function pageText(items) {
        const rows = [];
        items.filter((item) => typeof item.str === 'string' && item.str.trim() !== '').forEach((item) => {
            const x = item.transform[4];
            const y = item.transform[5];
            const tolerance = Math.max(2, (item.height || 10) * 0.4);
            let row = rows.find((candidate) => Math.abs(candidate.y - y) <= tolerance);
            if (!row) { row = { y, pieces: [] }; rows.push(row); }
            row.pieces.push({ x, text: item.str });
        });
        return rows
            .sort((a, b) => b.y - a.y)
            .map((row) => row.pieces.sort((a, b) => a.x - b.x).map((piece) => piece.text).join(' ').replace(/[ \t]+/g, ' ').trim())
            .join('\n');
    }

    /** Reads the text layer; `ms` covers parsing and reading pages only, not the one-time download of pdf.js. */
    async function readPdfText(file) {
        const pdfjs = await loadPdfjs();
        const started = performance.now();
        // In pdf.js 6 cleanup belongs to the loading task, not the document.
        const loadingTask = pdfjs.getDocument({ data: new Uint8Array(await file.arrayBuffer()), isEvalSupported: false });
        let pdf;
        try {
            pdf = await loadingTask.promise;
        } catch (error) {
            loadingTask.destroy();
            if (error && error.name === 'PasswordException') throw new Error('This PDF is password-protected. Upload an unprotected copy.');
            throw new Error('The PDF could not be read (' + (error && error.message ? error.message : 'unknown error') + ').');
        }
        try {
            const pages = [];
            const count = Math.min(pdf.numPages, MAX_PDF_PAGES);
            for (let number = 1; number <= count; number += 1) {
                const page = await pdf.getPage(number);
                pages.push(pageText((await page.getTextContent()).items));
                page.cleanup();
            }
            return {
                text: pages.join('\n\n').trim(),
                truncatedPages: pdf.numPages > MAX_PDF_PAGES,
                ms: Math.round(performance.now() - started),
            };
        } finally {
            loadingTask.destroy();
        }
    }

    function limitBytes(text) {
        const encoder = new TextEncoder();
        if (encoder.encode(text).length <= MAX_TEXT_BYTES) return { text, truncated: false };
        let end = text.length;
        while (end > 0 && encoder.encode(text.slice(0, end)).length > MAX_TEXT_BYTES) end = Math.floor(end * 0.9);
        return { text: text.slice(0, end), truncated: true };
    }

    // ---- Rendering --------------------------------------------------------------

    function renderUpload(upload) {
        result.hidden = false;
        document.getElementById('result-title').textContent = `#${upload.id} · ${upload.original_filename}`;
        const link = document.getElementById('result-document');
        link.href = `${api}/uploads/${upload.id}/document`;
        // Only the uploader's page has the steps panel; non-uploaders cannot submit text anyway.
        readButton.hidden = !(form && upload.status === 'UPLOADED' && upload.mime_type === 'application/pdf');
        readButton.onclick = () => retryRead(upload);

        const extraction = upload.extraction;
        document.getElementById('result-extractor').textContent = extraction
            ? `Extractor: ${extraction.extractor} · contract v${extraction.contract_version}`
            : (upload.error || 'No values extracted yet.');

        const fields = document.getElementById('result-fields');
        fields.replaceChildren();
        const value = (path) => path.split('.').reduce((object, key) => (object == null ? null : object[key]), extraction);
        [
            ['Vendor', 'vendor.name'], ['Vendor tax ID', 'vendor.tax_id'], ['Invoice number', 'invoice_number'],
            ['Invoice date', 'invoice_date'], ['Due date', 'due_date'], ['Currency', 'currency'],
            ['Subtotal', 'subtotal'], ['Tax', 'tax'], ['Total', 'total'], ['Confidence', 'confidence'],
        ].forEach(([label, path]) => {
            const row = document.createElement('tr');
            const th = document.createElement('th');
            th.scope = 'row';
            th.textContent = label;
            row.appendChild(th);
            const v = extraction ? value(path) : null;
            cell(row, v == null ? 'not found' : String(v), v == null ? 'value-missing' : '');
            fields.appendChild(row);
        });

        const lines = document.getElementById('result-lines');
        lines.replaceChildren();
        ((extraction && extraction.lines) || []).forEach((line) => {
            const row = document.createElement('tr');
            [line.line_number, line.description, line.quantity, line.unit_price, line.amount]
                .forEach((v) => cell(row, v == null ? '—' : String(v)));
            lines.appendChild(row);
        });
        if (!lines.children.length) {
            const row = document.createElement('tr');
            cell(row, 'No line items.').colSpan = 5;
            lines.appendChild(row);
        }

        const issues = document.getElementById('result-issues');
        issues.replaceChildren();
        ((extraction && extraction.issues) || []).forEach((issue) => {
            const item = document.createElement('li');
            item.className = 'is-' + issue.severity;
            item.textContent = `${issue.severity === 'error' ? 'Error' : 'Warning'} · ${issue.field}: ${issue.message}`;
            issues.appendChild(item);
        });
        if (upload.error) {
            const item = document.createElement('li');
            item.className = 'is-error';
            item.textContent = upload.error;
            issues.appendChild(item);
        }
        if (!issues.children.length) {
            const item = document.createElement('li');
            item.textContent = 'No issues.';
            issues.appendChild(item);
        }

        document.getElementById('result-text').textContent = upload.raw_text || 'No text has been read from this document yet.';
        document.getElementById('result-read-info').textContent = readInfo(upload);
    }

    function formatDuration(ms) {
        return ms < 1000 ? `${ms} ms` : `${(ms / 1000).toFixed(2)} s`;
    }

    /** e.g. "Read by pdf.js in 0.42 s · 1,234 characters". */
    function readInfo(upload) {
        if (!upload.raw_text) return '';
        const tool = upload.text_source === 'ocr' ? 'OCR (Tesseract.js)' : 'pdf.js';
        const time = upload.read_ms == null ? 'reading time not recorded' : `in ${formatDuration(upload.read_ms)}`;
        return `Read by ${tool} ${time} · ${upload.raw_text.length.toLocaleString()} characters`;
    }

    async function loadUploads() {
        const rows = document.getElementById('upload-rows');
        try {
            const data = await requestJson('/uploads');
            rows.replaceChildren();
            data.uploads.forEach((upload) => {
                const row = document.createElement('tr');
                cell(row, String(upload.id));
                cell(row, upload.original_filename);
                cell(row, upload.mime_type === 'application/pdf' ? 'PDF' : 'Image');
                cell(row, formatBytes(upload.size_bytes));
                const status = cell(row, '');
                const badge = document.createElement('span');
                badge.className = 'status status--' + upload.status;
                badge.textContent = upload.status;
                status.appendChild(badge);
                cell(row, upload.created_at || '');
                const actions = cell(row, '');
                const view = document.createElement('button');
                view.type = 'button';
                view.className = 'button button--secondary button--small';
                view.textContent = 'View';
                view.addEventListener('click', async () => {
                    try { renderUpload((await requestJson(`/uploads/${upload.id}`)).upload); result.scrollIntoView({ behavior: 'smooth' }); }
                    catch (error) { showMessage(error.message, 'error'); }
                });
                actions.appendChild(view);
                rows.appendChild(row);
            });
            if (!data.uploads.length) {
                const row = document.createElement('tr');
                cell(row, 'No uploads yet.').colSpan = 7;
                rows.appendChild(row);
            }
        } catch (error) {
            rows.replaceChildren();
            const row = document.createElement('tr');
            cell(row, error.message).colSpan = 7;
            rows.appendChild(row);
        }
    }

    // ---- Main flow --------------------------------------------------------------

    /** Reads a PDF's text layer in the browser and sends only the text to the server for extraction. */
    async function readAndExtract(upload, pdfFile, notes) {
        setStep('read', 'active');
        const read = await readPdfText(pdfFile);
        if (read.text.replace(/\s/g, '').length < MIN_TEXT_CHARACTERS) {
            setStep('read', 'skipped');
            setStep('extract', 'skipped');
            notes.push('This PDF has no text layer (probably a scan). OCR for scans is added in week 2.');
            return upload;
        }
        setStep('read', 'done');
        if (read.truncatedPages) notes.push(`Only the first ${MAX_PDF_PAGES} pages were read.`);
        const limited = limitBytes(read.text);
        if (limited.truncated) notes.push('The text was very long and was shortened before extraction.');
        setStep('extract', 'active');
        const extracted = (await requestJson(`/uploads/${upload.id}/text`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ text: limited.text, source: 'pdf_text', confidence: null, read_ms: read.ms }),
        })).upload;
        setStep('extract', extracted.status === 'EXTRACTED' ? 'done' : 'skipped');
        return extracted;
    }

    /** Retries reading for a stored PDF (e.g. after the PDF reader failed to load), using the stored original. */
    async function retryRead(upload) {
        showMessage('');
        resetSteps();
        setStep('upload', 'done');
        readButton.disabled = true;
        try {
            const response = await fetch(`${api}/uploads/${upload.id}/document`, { credentials: 'same-origin' });
            if (!response.ok) throw new Error(`Could not download the stored document (HTTP ${response.status}).`);
            const notes = [];
            const updated = await readAndExtract(upload, await response.blob(), notes);
            renderUpload(updated);
            showMessage([`Read #${updated.id} again.`, ...notes].join(' '), updated.error ? 'error' : 'success');
        } catch (error) {
            steps.querySelectorAll('.is-active').forEach((item) => item.classList.remove('is-active'));
            showMessage(error.message, 'error');
        } finally {
            readButton.disabled = false;
            loadUploads();
        }
    }

    async function handleFile(file) {
        if (!file) return;
        showMessage('');
        result.hidden = true;
        progress.hidden = true;
        // Quick checks for a friendly message; the server repeats them and decides.
        if (!allowedTypes.includes(file.type)) { showMessage('Only PDF, PNG and JPEG files are accepted.', 'error'); return; }
        if (file.size === 0) { showMessage('The file is empty.', 'error'); return; }
        if (file.size > maxBytes) { showMessage(`The file is larger than ${formatBytes(maxBytes)}.`, 'error'); return; }

        resetSteps();
        dropZone.classList.add('is-busy');
        try {
            setStep('upload', 'active');
            const stored = await uploadFile(file);
            let upload = stored.upload;
            setStep('upload', 'done');
            const notes = [];
            if (stored.duplicate_of) notes.push(`This file was already uploaded as #${stored.duplicate_of}.`);

            if (upload.mime_type !== 'application/pdf') {
                setStep('read', 'skipped');
                setStep('extract', 'skipped');
                notes.push('Photos need OCR, which is added in week 2. The file is stored and listed below.');
            } else {
                upload = await readAndExtract(upload, file, notes);
            }
            renderUpload(upload);
            showMessage([`Uploaded #${upload.id}.`, ...notes].join(' '), upload.error ? 'error' : 'success');
        } catch (error) {
            steps.querySelectorAll('.is-active').forEach((item) => item.classList.remove('is-active'));
            showMessage(error.message, 'error');
        } finally {
            dropZone.classList.remove('is-busy');
            input.value = '';
            loadUploads();
        }
    }

    if (form) {
        form.addEventListener('submit', (event) => event.preventDefault());
        input.addEventListener('change', () => handleFile(input.files[0]));
        ['dragenter', 'dragover'].forEach((type) => dropZone.addEventListener(type, (event) => {
            event.preventDefault();
            dropZone.classList.add('is-dragging');
        }));
        ['dragleave', 'drop'].forEach((type) => dropZone.addEventListener(type, (event) => {
            event.preventDefault();
            dropZone.classList.remove('is-dragging');
        }));
        dropZone.addEventListener('drop', (event) => {
            const files = event.dataTransfer.files;
            if (files.length > 1) { showMessage('Drop one file at a time.', 'error'); return; }
            handleFile(files[0]);
        });
    }
    document.getElementById('refresh-uploads').addEventListener('click', loadUploads);
    loadUploads();
})();
