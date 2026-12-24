/**
 * Purpose: Team 2 upload page: uploads one or many documents, reads their text in the browser (pdf.js for PDFs with a
 * text layer, Tesseract.js OCR for photos and scanned PDFs) or on the server (Word and text files, and on request),
 * sends only the raw text to the server, and shows the server's draft extraction. When the browser's reading is
 * unclear (or fails), it asks the server for a second reading with its Python reader (RapidOCR); the server keeps
 * whichever reading is better. A PDF holding several bills can be split into one upload per bill. The review form
 * (ingestion-review.js) takes over from there.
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
    const batchMaxFiles = Number(app.dataset.batchMaxFiles) || 20;
    const batchMaxBytes = Number(app.dataset.batchMaxBytes) || 26214400;
    const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    /** Accepted types; Word and text files are read exactly on the server when they are uploaded. */
    const TYPES = { pdf: 'application/pdf', png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg', docx: DOCX, txt: 'text/plain' };
    const SERVER_TEXT_TYPES = [DOCX, 'text/plain'];
    const PAGE_BREAK = '\f';              // Between pages in a reading's text, so a PDF holding several bills can be split.
    const LARGE_BATCH_FILES = 5;          // Above this (or LARGE_BATCH_BYTES), browser OCR gets slow: offer server reading.
    const LARGE_BATCH_BYTES = 10485760;
    const MAX_PDF_PAGES = 20;
    const MIN_TEXT_CHARACTERS = 20; // Fewer non-space characters than this means "no real text layer".
    const MAX_TEXT_BYTES = 30000;
    const MAX_OCR_PAGES = 5;          // OCR takes seconds per page; invoices rarely need more.
    const OCR_DPI = 300;              // Tesseract works best around 300 DPI.
    const MAX_OCR_SIDE = 4000;        // Cap canvas size so phones and old laptops do not run out of memory.
    const LOW_OCR_CONFIDENCE = 60;
    const ORIENTATION_RETRY_BELOW = 60;  // First-pass confidence below this triggers the rotation check.
    const ORIENTATION_TRIAL_SIDE = 1200; // Rotation trials run on a small copy to keep them quick.
    const ORIENTATION_GOOD = 80;         // A trial this confident ends the rotation check early.
    const MAX_PREVIEW_PAGES = 10;

    const form = document.getElementById('upload-form');
    const input = document.getElementById('file-input');
    const dropZone = document.getElementById('drop-zone');
    const progress = document.getElementById('upload-progress');
    const steps = document.getElementById('steps');
    const message = document.getElementById('ingestion-message');
    const detailMessage = document.getElementById('detail-message');
    const uploadModal = document.getElementById('upload-modal');
    const workspaceScreen = document.getElementById('workspace-screen');
    const detailScreen = document.getElementById('invoice-detail-screen');
    const result = document.getElementById('result');
    const readButton = document.getElementById('result-read');
    const serverButton = document.getElementById('result-server-read');
    const batch = document.getElementById('batch');
    const batchRows = document.getElementById('batch-rows');
    const batchChoice = document.getElementById('batch-choice');
    const selectedFilesList = document.getElementById('selected-files');
    const selectedFilesPanel = document.getElementById('selected-files-panel');
    const uploadStart = document.getElementById('upload-start');
    const serverReadAvailable = app.dataset.serverRead === '1';
    const workspaceRows = document.getElementById('invoice-rows');
    const workspaceSelectPage = document.getElementById('select-page');
    const workspaceSubmitSelected = document.getElementById('workspace-submit-selected');
    const workspaceSelectionCount = document.getElementById('workspace-selection-count');
    const workspaceSelectionLimit = document.getElementById('workspace-selection-limit');
    const MAX_SELECTED_INVOICES = 5;
    const SERVER_BUSY_RETRIES = 3;
    const SERVER_BUSY_WAIT_MS = 5000;
    let pdfjsPromise = null;
    let ocrWorkerPromise = null;
    let ocrProgress = () => {};
    let busy = false;
    let queuedFiles = [];
    let workspacePage = 1;
    let workspacePageSize = 10;
    let workspaceSearchTimer = null;
    let currentDetailMode = 'view';
    let bulkSubmitting = false;

    // ---- Small helpers -------------------------------------------------------

    function showMessage(text, kind = 'info') {
        const target = detailScreen.hidden ? message : detailMessage;
        if (!target) return;
        target.textContent = text;
        target.className = 'notice' + (kind === 'error' ? ' notice--error' : kind === 'success' ? ' notice--success' : '');
        target.hidden = !text;
    }

    function setStep(name, state, label) {
        const item = steps.querySelector(`[data-step="${name}"]`);
        item.classList.remove('is-active', 'is-done', 'is-skipped');
        if (state) item.classList.add('is-' + state);
        if (!item.dataset.label) item.dataset.label = item.textContent;
        item.textContent = label || item.dataset.label;
    }

    function resetSteps() {
        steps.hidden = false;
        steps.querySelectorAll('li').forEach((item) => {
            item.classList.remove('is-active', 'is-done', 'is-skipped');
            if (item.dataset.label) item.textContent = item.dataset.label;
        });
        steps.querySelector('[data-step="server"]').hidden = true;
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

    function button(label, onClick, secondary = true) {
        const element = document.createElement('button');
        element.type = 'button';
        element.className = 'button button--small' + (secondary ? ' button--secondary' : '');
        element.textContent = label;
        element.addEventListener('click', onClick);
        return element;
    }

    /** The accepted MIME type of a chosen file (browsers often leave .docx untyped), or null. */
    function fileType(file) {
        const extension = (file.name.split('.').pop() || '').toLowerCase();
        if (TYPES[extension]) return TYPES[extension];
        return Object.values(TYPES).includes(file.type) ? file.type : null; // the server checks the content either way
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

    function uploadFile(file, onProgress) {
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
                if (!event.lengthComputable) return;
                const percent = Math.round((event.loaded / event.total) * 100);
                bar.style.width = percent + '%';
                onProgress(percent);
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
                text: pages.join(PAGE_BREAK).trim(),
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

    // ---- OCR with Tesseract.js -------------------------------------------------------

    function loadScript(src) {
        return new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = src;
            script.onload = resolve;
            script.onerror = () => reject(new Error('could not download ' + src));
            document.head.appendChild(script);
        });
    }

    /** One OCR worker per page visit; creating it loads the engine and the 4 MB English model (cached after the first time). */
    function getOcrWorker() {
        if (!ocrWorkerPromise) {
            ocrWorkerPromise = (async () => {
                if (!window.Tesseract) await loadScript(app.dataset.tesseract);
                if (!window.Tesseract || typeof window.Tesseract.createWorker !== 'function') throw new Error('Tesseract.js did not start');
                const absolute = (path) => new URL(path, window.location.href).href;
                return window.Tesseract.createWorker('eng', 1, {
                    workerPath: absolute(app.dataset.tesseractWorker),
                    corePath: absolute(app.dataset.tesseractCore),
                    langPath: absolute(app.dataset.tesseractLang),
                    gzip: false,
                    logger: (event) => {
                        if (event && event.status === 'recognizing text' && typeof event.progress === 'number') ocrProgress(event.progress);
                    },
                });
            })().catch((error) => {
                ocrWorkerPromise = null;
                throw new Error(`The OCR engine could not be loaded (${error.message}). See app/ingestion/OCR_SETUP.md.`);
            });
        }
        return ocrWorkerPromise;
    }
    window.addEventListener('pagehide', () => {
        if (ocrWorkerPromise) ocrWorkerPromise.then((worker) => worker.terminate()).catch(() => {});
    });

    /** Average word confidence weighted by word length, or the page confidence if that is all we get. */
    function ocrConfidence(data) {
        const words = (data.blocks || [])
            .flatMap((block) => block.paragraphs || [])
            .flatMap((paragraph) => paragraph.lines || [])
            .flatMap((line) => line.words || [])
            .filter((word) => typeof word.confidence === 'number' && word.text && word.text.trim());
        if (words.length) {
            const weight = words.reduce((sum, word) => sum + word.text.length, 0);
            return words.reduce((sum, word) => sum + word.confidence * word.text.length, 0) / weight;
        }
        return typeof data.confidence === 'number' ? data.confidence : null;
    }

    async function recognize(worker, canvas, label) {
        ocrProgress = (fraction) => setStep('read', 'active', `Read text (${label} ${Math.round(fraction * 100)}%)`);
        ocrProgress(0);
        const { data } = await worker.recognize(canvas, {}, { text: true, blocks: true });
        return { text: (data.text || '').trim(), confidence: ocrConfidence(data) };
    }

    /** Returns a copy of the canvas turned clockwise by 90, 180 or 270 degrees. */
    function rotatedCanvas(source, degrees, maxSide = MAX_OCR_SIDE) {
        const scale = Math.min(1, maxSide / Math.max(source.width, source.height));
        const width = Math.round(source.width * scale);
        const height = Math.round(source.height * scale);
        const sideways = degrees % 180 !== 0;
        const canvas = document.createElement('canvas');
        canvas.width = sideways ? height : width;
        canvas.height = sideways ? width : height;
        const context = canvas.getContext('2d');
        context.fillStyle = '#fff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.translate(canvas.width / 2, canvas.height / 2);
        context.rotate((degrees * Math.PI) / 180);
        context.drawImage(source, -width / 2, -height / 2, width, height);
        return canvas;
    }

    /**
     * Runs OCR on one page. Tesseract's LSTM engine cannot detect page rotation, so a sideways or upside-down page
     * (common with landscape photos) reads as noise. When the first pass is not confident, small copies are tried
     * at 90°, 180° and 270°, and the most confident rotation is read again at full size.
     */
    async function ocrCanvas(worker, canvas, number, count) {
        const page = count > 1 ? ` page ${number} of ${count}` : '';
        const first = await recognize(worker, canvas, `OCR${page}`);
        if (first.confidence !== null && first.confidence >= ORIENTATION_RETRY_BELOW && first.text.replace(/\s/g, '').length >= MIN_TEXT_CHARACTERS) {
            return { ...first, rotation: 0 };
        }
        let best = { rotation: 0, confidence: first.confidence ?? 0 };
        for (const degrees of [90, 270, 180]) {
            const trial = await recognize(worker, rotatedCanvas(canvas, degrees, ORIENTATION_TRIAL_SIDE), `OCR${page}, checking rotation ${degrees}°`);
            const letters = trial.text.replace(/\s/g, '').length;
            if (trial.confidence !== null && letters >= MIN_TEXT_CHARACTERS && trial.confidence > best.confidence + 5) {
                best = { rotation: degrees, confidence: trial.confidence };
                if (trial.confidence >= ORIENTATION_GOOD) break; // Clearly the right way up: skip the remaining trials.
            }
        }
        if (best.rotation === 0) return { ...first, rotation: 0 };
        const turned = await recognize(worker, rotatedCanvas(canvas, best.rotation), `OCR${page}, rotated ${best.rotation}°`);
        return { ...turned, rotation: best.rotation };
    }

    function scaledCanvas(width, height) {
        const scale = Math.min(1, MAX_OCR_SIDE / Math.max(width, height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(width * scale));
        canvas.height = Math.max(1, Math.round(height * scale));
        return canvas;
    }

    /** Photos: draw with EXIF rotation applied, on white (for transparent PNGs), then OCR. */
    async function ocrImage(blob) {
        const worker = await getOcrWorker();
        const started = performance.now();
        const bitmap = await createImageBitmap(blob, { imageOrientation: 'from-image' });
        const canvas = scaledCanvas(bitmap.width, bitmap.height);
        const context = canvas.getContext('2d');
        context.fillStyle = '#fff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        bitmap.close();
        const page = await ocrCanvas(worker, canvas, 1, 1);
        return { text: page.text, confidence: page.confidence, ms: Math.round(performance.now() - started), truncatedPages: false, rotations: [page.rotation] };
    }

    /** Scanned PDFs: render each page at about 300 DPI with pdf.js, then OCR it. */
    async function ocrPdf(blob) {
        const [pdfjs, worker] = await Promise.all([loadPdfjs(), getOcrWorker()]);
        const started = performance.now();
        const loadingTask = pdfjs.getDocument({ data: new Uint8Array(await blob.arrayBuffer()), isEvalSupported: false });
        try {
            const pdf = await loadingTask.promise;
            const count = Math.min(pdf.numPages, MAX_OCR_PAGES);
            const pages = [];
            for (let number = 1; number <= count; number += 1) {
                const page = await pdf.getPage(number);
                const base = page.getViewport({ scale: 1 });
                const scale = Math.min(OCR_DPI / 72, MAX_OCR_SIDE / Math.max(base.width, base.height));
                const viewport = page.getViewport({ scale });
                const canvas = scaledCanvas(viewport.width, viewport.height);
                const context = canvas.getContext('2d');
                context.fillStyle = '#fff';
                context.fillRect(0, 0, canvas.width, canvas.height);
                await page.render({ canvasContext: context, viewport }).promise;
                page.cleanup();
                pages.push(await ocrCanvas(worker, canvas, number, count));
                canvas.width = 0; // Release the page bitmap memory early.
            }
            const text = pages.map((page) => page.text.trim()).join(PAGE_BREAK).trim();
            const scored = pages.filter((page) => page.confidence !== null && page.text);
            const letters = scored.reduce((sum, page) => sum + page.text.length, 0);
            return {
                text,
                confidence: letters ? scored.reduce((sum, page) => sum + page.confidence * page.text.length, 0) / letters : null,
                ms: Math.round(performance.now() - started),
                truncatedPages: pdf.numPages > MAX_OCR_PAGES,
                rotations: pages.map((page) => page.rotation),
            };
        } finally {
            loadingTask.destroy();
        }
    }

    // ---- Rendering --------------------------------------------------------------

    const PREVIEW_ZOOM_MIN = 0.5;
    const PREVIEW_ZOOM_MAX = 2;
    const PREVIEW_ZOOM_LEVELS = [50, 75, 100, 125, 150, 175, 200];
    let previewKey = null;
    let previewDocumentKey = null;
    let previewZoom = 1;
    let activePreview = null;

    function updatePreviewZoom() {
        document.getElementById('preview-zoom-level').value = String(Math.round(previewZoom * 100));
        document.getElementById('preview-zoom-out').disabled = previewZoom <= PREVIEW_ZOOM_MIN;
        document.getElementById('preview-zoom-in').disabled = previewZoom >= PREVIEW_ZOOM_MAX;
    }

    function applyPreviewZoom() {
        const preview = document.getElementById('result-preview');
        preview.querySelectorAll('img, canvas, .preview__text').forEach((element) => {
            element.style.width = `${previewZoom * 100}%`;
            element.style.maxWidth = 'none';
        });
        preview.querySelectorAll('.preview__text').forEach((element) => {
            element.style.fontSize = `${0.8 * previewZoom}rem`;
        });
    }

    function setPreviewZoom(nextZoom) {
        previewZoom = Math.max(PREVIEW_ZOOM_MIN, Math.min(PREVIEW_ZOOM_MAX, nextZoom));
        updatePreviewZoom();
        if (!activePreview) return;
        if (activePreview.upload.mime_type === 'application/pdf') {
            previewKey = null;
            showPreview(activePreview.upload, activePreview.documentUrl);
        } else {
            applyPreviewZoom();
        }
    }

    function stepPreviewZoom(direction) {
        const current = Math.round(previewZoom * 100);
        const index = PREVIEW_ZOOM_LEVELS.indexOf(current);
        const nextIndex = Math.max(0, Math.min(PREVIEW_ZOOM_LEVELS.length - 1, index + direction));
        setPreviewZoom(PREVIEW_ZOOM_LEVELS[nextIndex] / 100);
    }

    /**
     * Shows the stored original inside the page: PDF pages drawn by pdf.js (only a split bill's own pages), the image,
     * or, for Word and text files that a browser cannot show, the text read from them.
     */
    function showPreview(upload, documentUrl) {
        const documentKey = `${upload.id}:${upload.page_from}:${upload.page_to}`;
        if (previewDocumentKey !== documentKey) {
            previewDocumentKey = documentKey;
            previewZoom = 1;
            updatePreviewZoom();
        }
        activePreview = { upload, documentUrl };
        const key = `${documentKey}:${previewZoom}`;
        if (previewKey === key) return; // Re-rendering the same upload must not redraw the preview.
        previewKey = key;
        const preview = document.getElementById('result-preview');
        preview.replaceChildren();
        selectTab('original');
        if (upload.mime_type === 'application/pdf') {
            renderPdfPreview(preview, documentUrl, key, upload.page_from || 1, upload.page_to || null);
            return;
        }
        if (SERVER_TEXT_TYPES.includes(upload.mime_type)) {
            const note = document.createElement('p');
            note.className = 'hint preview__status';
            note.textContent = upload.mime_type === DOCX
                ? 'A Word file cannot be shown here; this is its text as read by the server. "Open in new tab" downloads the original.'
                : 'Text file, as uploaded:';
            const text = document.createElement('pre');
            text.className = 'raw-text preview__text';
            text.textContent = upload.raw_text || '';
            preview.append(note, text);
            applyPreviewZoom();
            return;
        }
        const image = document.createElement('img');
        image.src = documentUrl;
        image.alt = `Original document: ${upload.original_filename}`;
        preview.appendChild(image);
        applyPreviewZoom();
    }

    async function renderPdfPreview(container, documentUrl, key, firstPage, lastPage) {
        const status = document.createElement('p');
        status.className = 'hint preview__status';
        status.textContent = 'Loading preview…';
        container.appendChild(status);
        try {
            const [pdfjs, response] = await Promise.all([loadPdfjs(), fetch(documentUrl, { credentials: 'same-origin' })]);
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const loadingTask = pdfjs.getDocument({ data: new Uint8Array(await response.arrayBuffer()), isEvalSupported: false });
            try {
                const pdf = await loadingTask.promise;
                const last = Math.min(pdf.numPages, lastPage || pdf.numPages, firstPage + MAX_PREVIEW_PAGES - 1);
                const cssWidth = Math.max(300, container.clientWidth - 24);
                for (let number = firstPage; number <= last; number += 1) {
                    if (previewKey !== key) return; // The user opened another upload meanwhile.
                    const page = await pdf.getPage(number);
                    const scale = (cssWidth / page.getViewport({ scale: 1 }).width) * previewZoom * (window.devicePixelRatio || 1);
                    const viewport = page.getViewport({ scale });
                    const canvas = document.createElement('canvas');
                    canvas.width = Math.round(viewport.width);
                    canvas.height = Math.round(viewport.height);
                    canvas.style.width = `${previewZoom * 100}%`;
                    canvas.setAttribute('role', 'img');
                    canvas.setAttribute('aria-label', `Page ${number} of the original document`);
                    canvas.dataset.page = String(number);
                    const context = canvas.getContext('2d');
                    context.fillStyle = '#fff';
                    context.fillRect(0, 0, canvas.width, canvas.height);
                    await page.render({ canvasContext: context, viewport }).promise;
                    page.cleanup();
                    container.insertBefore(canvas, status);
                }
                const wanted = (lastPage || pdf.numPages) - firstPage + 1;
                if (lastPage || firstPage > 1) {
                    status.textContent = `Pages ${firstPage}–${Math.min(lastPage || pdf.numPages, pdf.numPages)} of the original PDF (${pdf.numPages} pages).`;
                } else if (wanted > MAX_PREVIEW_PAGES) {
                    status.textContent = `Showing the first ${MAX_PREVIEW_PAGES} of ${pdf.numPages} pages. Use "Open in new tab" for all of them.`;
                } else {
                    status.remove();
                }
            } finally {
                loadingTask.destroy();
            }
        } catch (error) {
            status.textContent = `The preview could not be shown (${error.message}). Use "Open in new tab".`;
        }
    }

    const TABS = ['original', 'json'];
    function selectTab(name) {
        TABS.forEach((tab) => {
            const selected = tab === name;
            document.getElementById(`tab-${tab}`).setAttribute('aria-selected', String(selected));
            document.getElementById(`panel-${tab}`).hidden = !selected;
        });
    }
    TABS.forEach((tab) => document.getElementById(`tab-${tab}`).addEventListener('click', () => selectTab(tab)));
    document.getElementById('preview-zoom-out').addEventListener('click', () => stepPreviewZoom(-1));
    document.getElementById('preview-zoom-in').addEventListener('click', () => stepPreviewZoom(1));
    document.getElementById('preview-zoom-level').addEventListener('change', (event) => {
        setPreviewZoom(Number(event.currentTarget.value) / 100);
    });
    updatePreviewZoom();

    function updateRoute(parameter, value, replace = false) {
        const url = new URL(window.location.href);
        url.search = '';
        url.searchParams.set(parameter, String(value));
        if (parameter === 'upload_id') url.searchParams.set('mode', currentDetailMode);
        if (replace) history.replaceState({}, '', url);
        else history.pushState({}, '', url);
    }

    function showDetailScreen() {
        workspaceScreen.hidden = true;
        detailScreen.hidden = false;
        if (uploadModal && uploadModal.open) uploadModal.close();
    }

    async function openUpload(id, mode = 'view', updateHistory = true) {
        currentDetailMode = mode === 'edit' && app.dataset.canEdit === '1' ? 'edit' : 'view';
        showDetailScreen();
        document.getElementById('edit-invoice-detail').hidden = true;
        document.getElementById('invoice-only-detail').hidden = true;
        result.hidden = true;
        document.getElementById('review').hidden = true;
        document.getElementById('detail-page-title').textContent = `Invoice / Upload #${id}`;
        if (updateHistory) updateRoute('upload_id', id);
        try {
            renderUpload((await requestJson(`/uploads/${id}`)).upload, currentDetailMode);
        } catch (error) {
            showMessage(error.message, 'error');
        }
    }

    async function openInvoiceRecord(id, updateHistory = true) {
        showDetailScreen();
        currentDetailMode = 'view';
        document.getElementById('edit-invoice-detail').hidden = true;
        result.hidden = true;
        document.getElementById('review').hidden = true;
        const invoiceOnly = document.getElementById('invoice-only-detail');
        invoiceOnly.hidden = false;
        document.getElementById('detail-page-title').textContent = `Invoice #${id}`;
        if (updateHistory) updateRoute('invoice_id', id);
        try {
            const data = await requestJson(`/workspace/invoices/${id}`);
            renderInvoiceRecord(data.invoice);
        } catch (error) {
            showMessage(error.message, 'error');
        }
    }

    function renderInvoiceRecord(invoice) {
        const fields = document.getElementById('invoice-only-fields');
        const lines = document.getElementById('invoice-only-lines');
        document.getElementById('invoice-only-title').textContent = `Invoice #${invoice.INVOICE_ID} · ${invoice.INVOICE_NUMBER || 'No invoice number'}`;
        const status = document.getElementById('invoice-only-status');
        status.className = 'status status--' + invoice.STATUS;
        status.textContent = invoice.STATUS;
        fields.replaceChildren();
        [
            ['Vendor', invoice.VENDOR_NAME],
            ['File name', invoice.SOURCE_FILENAME || 'No uploaded document'],
            ['Invoice date', invoice.INVOICE_DATE],
            ['Due date', invoice.DUE_DATE],
            ['Currency', invoice.CURRENCY_CODE],
            ['Subtotal', invoice.SUBTOTAL_AMOUNT],
            ['Tax', invoice.TAX_AMOUNT],
            ['Total', invoice.TOTAL_AMOUNT],
        ].forEach(([label, value]) => {
            const term = document.createElement('dt');
            term.textContent = label;
            const description = document.createElement('dd');
            description.textContent = value == null ? '—' : String(value);
            fields.append(term, description);
        });
        lines.replaceChildren();
        (invoice.LINES || []).forEach((line) => {
            const row = document.createElement('tr');
            [
                line.LINE_NUMBER, line.DESCRIPTION, line.QUANTITY, line.UNIT_PRICE,
                line.LINE_AMOUNT, line.GL_ACCOUNT_ID, line.PROJECT_CODE,
            ].forEach((value) => cell(row, value == null ? '—' : String(value)));
            lines.appendChild(row);
        });
        if (!lines.children.length) {
            const row = document.createElement('tr');
            cell(row, 'No line items.').colSpan = 7;
            lines.appendChild(row);
        }
    }

    function renderUpload(upload, mode = currentDetailMode) {
        currentDetailMode = mode;
        document.getElementById('detail-page-title').textContent = `Invoice / Upload #${upload.invoice_id || upload.id}`;
        const editButton = document.getElementById('edit-invoice-detail');
        editButton.hidden = app.dataset.canEdit !== '1' || mode === 'edit' || !['UPLOADED', 'EXTRACTED'].includes(upload.status);
        editButton.onclick = () => openUpload(upload.id, 'edit');
        result.hidden = false;
        document.getElementById('result-title').textContent = `#${upload.id} · ${upload.original_filename}`;
        const documentUrl = `${api}/uploads/${upload.id}/document`;
        document.getElementById('result-document').href = documentUrl;
        showPreview(upload, documentUrl);
        const serverText = SERVER_TEXT_TYPES.includes(upload.mime_type);
        // Only the uploader's page has the steps panel; non-uploaders cannot submit text anyway.
        const canProcessUpload = app.dataset.isAdmin === '1' || Number(upload.uploaded_by) === Number(app.dataset.userId);
        readButton.hidden = !(form && canProcessUpload && upload.status === 'UPLOADED' && !serverText);
        readButton.onclick = () => retryRead(upload);
        const serverDone = upload.server_reading && !upload.server_reading.error;
        serverButton.hidden = !(form && canProcessUpload && serverReadAvailable && !serverText && ['UPLOADED', 'EXTRACTED'].includes(upload.status) && !serverDone);
        serverButton.onclick = () => manualServerRead(upload);

        const parent = document.getElementById('result-parent');
        parent.hidden = upload.parent_upload_id == null;
        parent.replaceChildren();
        if (upload.parent_upload_id != null) {
            parent.append(`One bill of upload #${upload.parent_upload_id}, pages ${upload.page_from}–${upload.page_to}. `,
                button('Open the original', () => openUpload(upload.parent_upload_id)));
        }
        renderSplit(upload);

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

        const serverReadError = upload.server_reading && upload.server_reading.error;
        // Both readings' full JSON, so they can be compared; the one in use is marked.
        const browserJson = upload.browser_extraction !== undefined ? upload.browser_extraction : (upload.reading_choice === 'browser' ? upload.extraction : null);
        const serverJson = upload.server_extraction !== undefined ? upload.server_extraction : (upload.reading_choice === 'server' ? upload.extraction : null);
        document.getElementById('json-browser-title').textContent = (serverText ? 'Server reading of the file' : 'Browser reading') + (upload.reading_choice === 'browser' ? ' · used' : '');
        document.getElementById('json-server-title').textContent = 'Server reading' + (upload.reading_choice === 'server' ? ' · used' : '');
        document.getElementById('json-server-title').hidden = serverText;
        document.getElementById('result-json-server').hidden = serverText;
        document.getElementById('result-json-browser').textContent = browserJson ? JSON.stringify(browserJson, null, 2) : 'No values from this reading yet.';
        document.getElementById('result-json-server').textContent = serverJson ? JSON.stringify(serverJson, null, 2)
            : (serverReadError ? `Server reading failed: ${serverReadError}` : 'No server reading yet.');
        document.getElementById('result-read-info').textContent = readInfo(upload);

        if (window.IngestionReview) {
            window.IngestionReview.show(upload, {
                api,
                csrf: app.dataset.csrf,
                canEdit: app.dataset.canEdit === '1' && mode === 'edit',
                canSubmit: app.dataset.canSubmit === '1',
                onChange: afterReviewChange,
                onSubmit: afterSubmission,
            });
        }
    }

    function afterReviewChange(upload) {
        renderUpload(upload, currentDetailMode);
        loadWorkspace();
        loadSummary();
    }

    function afterSubmission() {
        loadWorkspace();
        loadSummary();
    }

    /** The proposed split of a PDF holding several bills, or the bills it was split into. */
    function renderSplit(upload) {
        const panel = document.getElementById('split-panel');
        const done = document.getElementById('split-done');
        const proposal = upload.bill_split;
        panel.hidden = !(proposal && app.dataset.canEdit === '1');
        done.hidden = !(upload.split_into && upload.split_into.length);
        if (!done.hidden) {
            const list = document.getElementById('split-bills');
            list.replaceChildren(...upload.split_into.map((id, index) => {
                const item = document.createElement('li');
                item.append(`Bill ${index + 1}: upload #${id} `, button('Open', () => openUpload(id)));
                return item;
            }));
        }
        if (panel.hidden) return;
        document.getElementById('split-title').textContent = `${proposal.bills.length} bills found in this ${proposal.pages}-page PDF`;
        const rows = document.getElementById('split-rows');
        rows.replaceChildren(...proposal.bills.map((bill, index) => {
            const row = document.createElement('tr');
            cell(row, String(index + 1));
            ['page_from', 'page_to'].forEach((field) => {
                const td = document.createElement('td');
                const pageInput = document.createElement('input');
                pageInput.type = 'number';
                pageInput.min = '1';
                pageInput.max = String(proposal.pages);
                pageInput.value = String(bill[field]);
                pageInput.className = 'page-input';
                pageInput.dataset.field = field;
                pageInput.setAttribute('aria-label', `Bill ${index + 1} ${field === 'page_from' ? 'first' : 'last'} page`);
                td.appendChild(pageInput);
                row.appendChild(td);
            });
            cell(row, bill.invoice_number || '—');
            cell(row, bill.vendor || '—');
            cell(row, bill.total || '—');
            return row;
        }));
        const splitButton = document.getElementById('split-button');
        splitButton.textContent = `Split into ${proposal.bills.length} bills`;
        splitButton.onclick = () => splitUpload(upload, proposal, rows);
    }

    async function splitUpload(upload, proposal, rows) {
        const bills = [...rows.querySelectorAll('tr')].map((row) => ({
            page_from: Number(row.querySelector('[data-field="page_from"]').value),
            page_to: Number(row.querySelector('[data-field="page_to"]').value),
        }));
        const asProposed = bills.every((bill, index) => bill.page_from === proposal.bills[index].page_from && bill.page_to === proposal.bills[index].page_to);
        const splitButton = document.getElementById('split-button');
        splitButton.disabled = true;
        try {
            const data = await requestJson(`/uploads/${upload.id}/split`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(asProposed ? {} : { bills }),
            });
            await openUpload(data.bills[0].id, 'edit');
            showMessage(`Split #${upload.id} into ${data.bills.length} bills. Review each bill separately.`, 'success');
            loadSummary();
        } catch (error) {
            showMessage(error.message, 'error');
        } finally {
            splitButton.disabled = false;
        }
    }

    function formatDuration(ms) {
        return ms < 1000 ? `${ms} ms` : `${(ms / 1000).toFixed(2)} s`;
    }

    /** e.g. "Browser: OCR (Tesseract.js) in 3.20 s · 48% confidence" and "Server: OCR (RapidOCR) in 1.10 s · 93% · used". */
    function readInfo(upload) {
        const lines = [];
        if (upload.text_source === 'docx' || upload.text_source === 'text_file') {
            lines.push(`Read exactly on the server (${upload.text_source === 'docx' ? 'Word file' : 'text file'})${upload.read_ms == null ? '' : ` in ${formatDuration(upload.read_ms)}`}`);
        } else if (upload.text_source) {
            const tool = upload.text_source === 'ocr' ? 'OCR (Tesseract.js)' : 'pdf.js';
            const time = upload.read_ms == null ? 'reading time not recorded' : `in ${formatDuration(upload.read_ms)}`;
            const confidence = upload.ocr_confidence == null ? '' : ` · ${Math.round(upload.ocr_confidence)}% confidence`;
            lines.push(`Browser: ${tool} ${time}${confidence}${upload.reading_choice === 'browser' && upload.server_reading && !upload.server_reading.error ? ' · used' : ''}`);
        }
        const reading = upload.server_reading;
        if (reading) {
            if (reading.error) {
                lines.push(`Server: re-read failed (${reading.error})`);
            } else {
                const tool = reading.source === 'ocr' ? 'OCR (RapidOCR)' : 'PDF text';
                const time = reading.read_ms == null ? '' : ` in ${formatDuration(reading.read_ms)}`;
                const confidence = reading.confidence == null ? '' : ` · ${Math.round(reading.confidence)}% confidence`;
                const reused = reading.reused ? ` · reused from an earlier upload of this file${reading.reused_from ? ` (#${reading.reused_from})` : ''}` : '';
                lines.push(`Server: ${tool}${time}${confidence} · ${reading.used ? 'used' : 'not used (browser reading was better)'}${reused}`);
            }
        }
        if (upload.raw_text) lines.push(`${upload.raw_text.replace(/\f/g, '').length.toLocaleString()} characters shown`);
        return lines.join('\n');
    }

    async function loadSummary() {
        const total = document.getElementById('summary-total');
        const needsReview = document.getElementById('summary-needs-review');
        const submitted = document.getElementById('summary-submitted');
        const errorMessage = document.getElementById('summary-error');
        try {
            const data = await requestJson('/summary');
            total.textContent = Number(data.summary.total_invoices).toLocaleString();
            needsReview.textContent = Number(data.summary.needs_review).toLocaleString();
            submitted.textContent = Number(data.summary.submitted).toLocaleString();
            errorMessage.hidden = true;
            errorMessage.textContent = '';
        } catch (error) {
            total.textContent = '—';
            needsReview.textContent = '—';
            submitted.textContent = '—';
            errorMessage.textContent = `Invoice counts could not be loaded: ${error.message}`;
            errorMessage.hidden = false;
        }
    }

    function formatUploadedDate(value) {
        const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(value || '');
        if (!match) return value || '—';
        return new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]))
            .toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' });
    }

    function selectedWorkspaceInvoices() {
        const selected = new Map();
        workspaceRows.querySelectorAll('.workspace-row-select:checked').forEach((checkbox) => {
            const invoiceId = Number(checkbox.dataset.invoiceId);
            if (Number.isSafeInteger(invoiceId) && invoiceId > 0 && !selected.has(invoiceId)) {
                selected.set(invoiceId, {
                    invoice_id: invoiceId,
                    upload_id: Number(checkbox.dataset.uploadId),
                });
            }
        });
        return [...selected.values()];
    }

    function updateWorkspaceSelectionControls() {
        workspaceRows.querySelectorAll('.workspace-row-select').forEach((checkbox) => {
            checkbox.disabled = bulkSubmitting || !checkbox.dataset.invoiceId;
        });
        const selected = selectedWorkspaceInvoices();
        workspaceSelectionCount.textContent = `${selected.length} invoice${selected.length === 1 ? '' : 's'} selected`;
        workspaceSubmitSelected.textContent = `Submit Selected (${selected.length})`;
        workspaceSubmitSelected.disabled = bulkSubmitting || selected.length === 0;
        const eligible = [...workspaceRows.querySelectorAll('.workspace-row-select')].filter((checkbox) => !checkbox.disabled);
        const selectedEligible = eligible.filter((checkbox) => checkbox.checked).length;
        workspaceSelectPage.checked = eligible.length > 0 && selectedEligible === eligible.length;
        workspaceSelectPage.indeterminate = selectedEligible > 0 && selectedEligible < eligible.length;
        workspaceSelectPage.disabled = bulkSubmitting || eligible.length === 0;
    }

    function clearWorkspaceSelection() {
        workspaceRows.querySelectorAll('.workspace-row-select').forEach((checkbox) => { checkbox.checked = false; });
        workspaceSelectPage.checked = false;
        workspaceSelectPage.indeterminate = false;
        workspaceSelectionLimit.hidden = true;
        workspaceSelectionLimit.textContent = '';
        updateWorkspaceSelectionControls();
    }

    async function submitSelectedInvoices() {
        const selected = selectedWorkspaceInvoices();
        if (bulkSubmitting || selected.length === 0 || selected.length > MAX_SELECTED_INVOICES) return;
        if (!window.confirm(`Submit ${selected.length} selected invoice${selected.length === 1 ? '' : 's'} for approval?`)) return;

        showMessage('');
        bulkSubmitting = true;
        updateWorkspaceSelectionControls();
        workspaceRows.querySelectorAll('.workspace-row-select').forEach((checkbox) => { checkbox.disabled = true; });
        const failures = [];
        try {
            for (const invoice of selected) {
                try {
                    const response = await requestJson(`/invoices/${invoice.invoice_id}/submit`, { method: 'POST' });
                    if (Number(response.invoice_id) !== invoice.invoice_id || response.status !== 'PENDING_APPROVAL') {
                        throw new Error('The server did not confirm the submission status.');
                    }
                } catch (error) {
                    failures.push({ ...invoice, error: error.message });
                }
            }

            await loadWorkspace();
            await loadSummary();
        } finally {
            clearWorkspaceSelection();
            bulkSubmitting = false;
            updateWorkspaceSelectionControls();
        }
        if (failures.length) {
            const details = failures.map((item) => `Upload #${item.upload_id} (invoice #${item.invoice_id}): ${item.error}`).join(' ');
            showMessage(`${failures.length} of ${selected.length} selected invoices could not be submitted. ${details}`, 'error');
        }
    }

    function appendWorkspaceActions(row, item) {
        const actions = cell(row, '', 'workspace-actions');
        if (item.upload_id != null) {
            actions.appendChild(button('View', () => openUpload(item.upload_id, 'view')));
            if (app.dataset.canEdit === '1' && item.can_edit === true) {
                actions.appendChild(button('Edit', () => openUpload(item.upload_id, 'edit'), false));
            }
        } else if (item.invoice_id != null) {
            actions.appendChild(button('View', () => openInvoiceRecord(item.invoice_id)));
        }
    }

    function renderWorkspace(data) {
        const rows = workspaceRows;
        rows.replaceChildren();
        const seenInvoiceIds = new Set();
        if (!data.uploads.length) {
            const row = document.createElement('tr');
            cell(row, 'No invoices match these filters.', 'empty-workspace').colSpan = 9;
            rows.appendChild(row);
        }
        data.uploads.forEach((item) => {
            const row = document.createElement('tr');
            const selection = cell(row, '', 'select-column');
            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.className = 'workspace-row-select';
            checkbox.setAttribute('aria-label', `Select upload ${item.upload_id}`);
            const invoiceId = item.invoice_id == null ? null : Number(item.invoice_id);
            const eligible = app.dataset.canSubmit === '1'
                && item.upload_status === 'CONFIRMED'
                && item.can_submit === true
                && Number.isSafeInteger(invoiceId)
                && invoiceId > 0;
            const duplicateInvoice = eligible && seenInvoiceIds.has(invoiceId);
            checkbox.disabled = !eligible || duplicateInvoice || bulkSubmitting;
            if (eligible && !duplicateInvoice) {
                checkbox.dataset.invoiceId = String(invoiceId);
                checkbox.dataset.uploadId = String(item.upload_id);
                seenInvoiceIds.add(invoiceId);
            } else if (duplicateInvoice) {
                checkbox.title = 'This invoice is already listed for submission.';
            }
            checkbox.addEventListener('change', () => {
                if (selectedWorkspaceInvoices().length > MAX_SELECTED_INVOICES) {
                    checkbox.checked = false;
                    workspaceSelectionLimit.textContent = `You can select a maximum of ${MAX_SELECTED_INVOICES} invoices per submission.`;
                    workspaceSelectionLimit.hidden = false;
                } else if (selectedWorkspaceInvoices().length === MAX_SELECTED_INVOICES) {
                    workspaceSelectionLimit.textContent = `Maximum of ${MAX_SELECTED_INVOICES} invoices selected.`;
                    workspaceSelectionLimit.hidden = false;
                } else {
                    workspaceSelectionLimit.textContent = '';
                    workspaceSelectionLimit.hidden = true;
                }
                updateWorkspaceSelectionControls();
            });
            selection.appendChild(checkbox);
            cell(row, item.upload_id == null ? '—' : String(item.upload_id));
            cell(row, item.file_name || '—');
            cell(row, item.vendor || 'Pending Identification');
            cell(row, item.uploaded_by || '—');
            const statusCell = cell(row, '');
            const badge = document.createElement('span');
            const statusLabel = typeof item.status_label === 'string' && item.status_label
                ? item.status_label : 'Status unavailable';
            badge.className = 'status status--' + statusLabel.toUpperCase().replace(/[^A-Z0-9]+/g, '_');
            badge.textContent = statusLabel;
            statusCell.appendChild(badge);
            const reviewedCell = cell(row, '', 'reviewed-indicator');
            if (item.reviewed !== null) {
                const indicator = document.createElement('span');
                indicator.className = item.reviewed ? 'reviewed-dot is-reviewed' : 'reviewed-dot';
                indicator.setAttribute('aria-hidden', 'true');
                reviewedCell.append(indicator, item.reviewed ? 'Reviewed' : 'Not Reviewed');
            } else {
                reviewedCell.textContent = '—';
            }
            cell(row, formatUploadedDate(item.uploaded_at));
            appendWorkspaceActions(row, item);
            rows.appendChild(row);
        });
        updateWorkspaceSelectionControls();

        const pagination = data.pagination;
        const first = pagination.total === 0 ? 0 : (pagination.page - 1) * pagination.page_size + 1;
        const last = Math.min(pagination.total, pagination.page * pagination.page_size);
        document.getElementById('workspace-range').textContent = `Showing ${first}–${last} of ${pagination.total} invoices`;
        document.getElementById('workspace-page').textContent = `${pagination.page} / ${pagination.total_pages}`;
        document.getElementById('workspace-previous').disabled = pagination.page <= 1;
        document.getElementById('workspace-next').disabled = pagination.page >= pagination.total_pages;
    }

    async function loadWorkspace() {
        clearWorkspaceSelection();
        const params = new URLSearchParams({
            page: String(workspacePage),
            page_size: String(workspacePageSize),
            search: document.getElementById('workspace-search').value.trim(),
            status: document.getElementById('workspace-status').value,
            uploaded_date: document.getElementById('workspace-upload-date').value,
        });
        const rows = document.getElementById('invoice-rows');
        try {
            renderWorkspace(await requestJson(`/workspace?${params.toString()}`));
        } catch (error) {
            rows.replaceChildren();
            const row = document.createElement('tr');
            cell(row, error.message, 'empty-workspace').colSpan = 9;
            rows.appendChild(row);
            document.getElementById('workspace-range').textContent = 'Invoices could not be loaded.';
            updateWorkspaceSelectionControls();
        }
    }

    // ---- Main flow --------------------------------------------------------------

    /**
     * Gets the document's text and the server's values for one stored upload:
     * - Word and text files were already read on the server at upload: nothing to do.
     * - mode "server": the server reads it (large batches).
     * - otherwise in the browser: PDF text layer with pdf.js first; OCR for photos and PDFs without a text layer.
     *   If the browser cannot read it, or the result looks unclear, the server is asked for a second reading.
     */
    async function readAndExtract(upload, blob, notes, mode = 'browser') {
        if (SERVER_TEXT_TYPES.includes(upload.mime_type)) {
            setStep('read', 'done', 'Read text (on the server)');
            setStep('extract', upload.status === 'EXTRACTED' ? 'done' : 'skipped');
            return upload;
        }
        if (mode === 'server' && serverReadAvailable) {
            setStep('read', 'skipped');
            setStep('extract', 'skipped');
            return serverRead(upload, notes);
        }
        setStep('read', 'active');
        let read = null;
        let source = 'pdf_text';
        let browserFailure = null;
        try {
            if (upload.mime_type === 'application/pdf') {
                read = await readPdfText(blob);
                if (read.text.replace(/\s/g, '').length < MIN_TEXT_CHARACTERS) {
                    notes.push('This PDF has no text layer (probably a scan), so it was read with OCR.');
                    read = null;
                }
            }
            if (read === null) {
                source = 'ocr';
                read = upload.mime_type === 'application/pdf' ? await ocrPdf(blob) : await ocrImage(blob);
                if (read.text.replace(/\s/g, '').length < MIN_TEXT_CHARACTERS) {
                    browserFailure = 'OCR in the browser found almost no text.';
                }
            }
        } catch (error) {
            browserFailure = error.message;
        }
        if (browserFailure !== null) {
            setStep('read', 'skipped');
            setStep('extract', 'skipped');
            if (serverReadAvailable) {
                notes.push(`${browserFailure} Reading it on the server instead.`);
                return serverRead(upload, notes);
            }
            if (read === null) throw new Error(browserFailure);
            notes.push('OCR found almost no text. Try a sharper, well-lit, straight photo or scan.');
            return upload;
        }
        if (source === 'ocr') {
            const turned = (read.rotations || []).filter((degrees) => degrees);
            if (turned.length) {
                notes.push(`The ${read.rotations.length > 1 ? `${turned.length} page(s) were` : 'page was'} sideways or upside down, so ${turned.length > 1 ? 'they were' : 'it was'} rotated ${[...new Set(turned)].join('°/')}° before reading.`);
            }
            if (read.confidence !== null && read.confidence < LOW_OCR_CONFIDENCE && !serverReadAvailable) {
                notes.push(`OCR confidence is low (${Math.round(read.confidence)}%), so check every value carefully.`);
            }
        }
        setStep('read', 'done');
        if (read.truncatedPages) notes.push(`Only the first ${source === 'ocr' ? MAX_OCR_PAGES : MAX_PDF_PAGES} pages were read.`);
        const limited = limitBytes(read.text);
        if (limited.truncated) notes.push('The text was very long and was shortened before extraction.');
        setStep('extract', 'active');
        const confidence = source === 'ocr' && read.confidence !== null ? Math.round(read.confidence * 100) / 100 : null;
        const extracted = (await requestJson(`/uploads/${upload.id}/text`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ text: limited.text, source, confidence, read_ms: read.ms }),
        })).upload;
        setStep('extract', extracted.status === 'EXTRACTED' ? 'done' : 'skipped');
        if (extracted.needs_server_read && serverReadAvailable && !extracted.bill_split) {
            notes.push(`The browser reading looks unclear (${extracted.unclear_reasons.join(' ')}).`);
            return serverRead(extracted, notes);
        }
        if (extracted.bill_split) {
            notes.push(`This PDF seems to hold ${extracted.bill_split.bills.length} bills; check the pages and split it below.`);
        }
        return extracted;
    }

    /**
     * Asks the server to re-read the stored original with its Python reader. The server keeps whichever reading is
     * better. Waits and retries a few times if the server is busy with another document.
     */
    async function serverRead(upload, notes) {
        const step = steps.querySelector('[data-step="server"]');
        step.hidden = false;
        setStep('server', 'active', 'Server reading (can take a few seconds)');
        for (let attempt = 0; ; attempt += 1) {
            const response = await fetch(`${api}/uploads/${upload.id}/server-read`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-CSRF-Token': app.dataset.csrf },
            });
            const data = await response.json().catch(() => null);
            if (response.status === 503 && data && data.retry && attempt < SERVER_BUSY_RETRIES) {
                setStep('server', 'active', `Server reading (server busy, retrying ${attempt + 1}/${SERVER_BUSY_RETRIES})`);
                await new Promise((resolve) => setTimeout(resolve, SERVER_BUSY_WAIT_MS));
                continue;
            }
            if (!response.ok) {
                setStep('server', 'skipped');
                notes.push(`Server reading was not possible: ${(data && data.error) || `HTTP ${response.status}`}`);
                return upload;
            }
            const updated = data.upload;
            const reading = updated.server_reading;
            if (!reading || reading.error) {
                setStep('server', 'skipped');
                notes.push(`Server re-read failed: ${reading ? reading.error : 'no result'}`);
            } else {
                setStep('server', 'done');
                notes.push(reading.used
                    ? `The server ${upload.text_source ? 're-read' : 'read'} it and its result is used${reading.confidence == null ? '' : ` (${Math.round(reading.confidence)}% confidence)`}.`
                    : 'The server re-read it, but the browser reading was better, so it was kept.');
                if (updated.bill_split) notes.push(`This PDF seems to hold ${updated.bill_split.bills.length} bills; check the pages and split it below.`);
            }
            return updated;
        }
    }

    async function manualServerRead(upload) {
        showMessage('');
        resetSteps();
        ['upload', 'read', 'extract'].forEach((name) => setStep(name, 'done'));
        serverButton.disabled = true;
        try {
            const notes = [];
            const updated = await serverRead(upload, notes);
            renderUpload(updated);
            showMessage(notes.join(' '), updated.server_reading && !updated.server_reading.error ? 'success' : 'error');
        } catch (error) {
            showMessage(error.message, 'error');
        } finally {
            serverButton.disabled = false;
            loadWorkspace();
            loadSummary();
        }
    }

    /** Retries reading a stored upload (e.g. after the reader failed to load), using the stored original. */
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
            loadWorkspace();
            loadSummary();
        }
    }

    // ---- One or many files --------------------------------------------------------

    /** Checks a batch before anything is uploaded; returns the problems to show (the server checks again). */
    function batchProblems(files) {
        const problems = [];
        if (files.length > batchMaxFiles) problems.push(`Choose at most ${batchMaxFiles} files at a time (you chose ${files.length}).`);
        const total = files.reduce((sum, file) => sum + file.size, 0);
        if (total > batchMaxBytes) problems.push(`The files add up to ${formatBytes(total)}; at most ${formatBytes(batchMaxBytes)} at a time.`);
        files.forEach((file) => {
            if (!fileType(file)) problems.push(`${file.name}: only PDF, PNG, JPEG, Word (.docx) and TXT files are accepted.`);
            else if (file.size === 0) problems.push(`${file.name}: the file is empty.`);
            else if (file.size > maxBytes) problems.push(`${file.name}: larger than ${formatBytes(maxBytes)}.`);
        });
        return problems;
    }

    /** Large batches: OCR in the browser gets slow, so offer server reading (when it is set up). */
    function chooseMode(files) {
        const needsReading = files.filter((file) => !SERVER_TEXT_TYPES.includes(fileType(file)));
        const total = needsReading.reduce((sum, file) => sum + file.size, 0);
        if (!serverReadAvailable || (needsReading.length <= LARGE_BATCH_FILES && total <= LARGE_BATCH_BYTES)) {
            return Promise.resolve('browser');
        }
        document.getElementById('batch-choice-text').textContent = `${needsReading.length} files (${formatBytes(total)}) need reading. `
            + 'Reading them all in this browser can be slow and use a lot of memory; the server can read them instead, one at a time.';
        batchChoice.hidden = false;
        return new Promise((resolve) => {
            const finish = (mode) => {
                batchChoice.hidden = true;
                resolve(mode);
            };
            document.getElementById('batch-server').onclick = () => finish('server');
            document.getElementById('batch-browser').onclick = () => finish('browser');
            document.getElementById('batch-cancel').onclick = () => finish(null);
        });
    }

    function batchRow(file) {
        const row = document.createElement('tr');
        cell(row, file.name);
        cell(row, formatBytes(file.size));
        const state = cell(row, 'Waiting', 'batch__state');
        const actions = cell(row, '');
        batchRows.appendChild(row);
        return {
            set(text, kind = '') {
                state.textContent = text;
                state.className = 'batch__state' + (kind ? ' is-' + kind : '');
            },
            view(upload) {
                const label = app.dataset.canEdit === '1' && upload.status === 'EXTRACTED' ? 'Review' : 'View';
                actions.replaceChildren(button(label, () => openUpload(upload.id, 'edit'), false));
            },
        };
    }

    function renderQueuedFiles() {
        selectedFilesList.replaceChildren(...queuedFiles.map((file, index) => {
            const item = document.createElement('li');
            const details = document.createElement('span');
            details.textContent = `${file.name} · ${formatBytes(file.size)} · Ready`;
            const remove = button('Remove', () => {
                queuedFiles.splice(index, 1);
                renderQueuedFiles();
            });
            remove.setAttribute('aria-label', `Remove ${file.name}`);
            item.append(details, remove);
            return item;
        }));
        selectedFilesPanel.hidden = queuedFiles.length === 0;
        document.getElementById('selected-files-count').textContent =
            `${queuedFiles.length} of ${batchMaxFiles} files selected`;
        uploadStart.disabled = !queuedFiles.length || busy;
        uploadStart.textContent = queuedFiles.length
            ? `Upload ${queuedFiles.length} ${queuedFiles.length === 1 ? 'File' : 'Files'}`
            : 'Upload Files';
    }

    function stageFiles(fileList) {
        const files = [...fileList];
        if (!files.length || busy) return;
        const problems = batchProblems([...queuedFiles, ...files]);
        if (problems.length) {
            showMessage(problems.join(' '), 'error');
            input.value = '';
            return;
        }
        queuedFiles.push(...files);
        input.value = '';
        showMessage('');
        renderQueuedFiles();
    }

    function resetUploadModal() {
        queuedFiles = [];
        if (selectedFilesList) selectedFilesList.replaceChildren();
        if (selectedFilesPanel) selectedFilesPanel.hidden = true;
        if (batchRows) batchRows.replaceChildren();
        if (batch) batch.hidden = true;
        if (steps) steps.hidden = true;
        if (progress) progress.hidden = true;
        if (batchChoice) batchChoice.hidden = true;
        if (input) input.value = '';
        if (steps) {
            steps.querySelectorAll('li').forEach((item) => item.classList.remove('is-active', 'is-done', 'is-skipped'));
        }
        if (uploadStart) {
            uploadStart.disabled = true;
            uploadStart.textContent = 'Upload Files';
        }
        if (message) {
            message.textContent = '';
            message.hidden = true;
        }
        const currentFile = document.getElementById('upload-current-file');
        const currentReading = document.getElementById('upload-current-reading');
        if (currentFile) currentFile.textContent = '';
        if (currentReading) currentReading.textContent = '';
    }

    function showUploadProgress(upload) {
        document.getElementById('upload-current-file').textContent =
            `#${upload.id} · ${upload.original_filename} · ${upload.status}`;
        document.getElementById('upload-current-reading').textContent = readInfo(upload);
    }

    async function handleFiles() {
        const files = [...queuedFiles];
        if (!files.length || busy) return;
        showMessage('');
        const problems = batchProblems(files);
        if (problems.length) {
            showMessage(problems.join(' '), 'error');
            return;
        }
        busy = true;
        dropZone.classList.add('is-busy');
        uploadStart.disabled = true;
        document.getElementById('cancel-upload').disabled = true;
        document.getElementById('close-upload-modal').disabled = true;
        try {
            const mode = await chooseMode(files);
            if (!mode) return;
            queuedFiles = [];
            renderQueuedFiles();
            batchRows.replaceChildren();
            batch.hidden = false;
            const rows = files.map(batchRow);
            let last = null;
            let failed = 0;
            const allNotes = [];
            for (const [index, file] of files.entries()) {
                const row = rows[index];
                try {
                    const outcome = await processFile(file, row, mode);
                    last = outcome.upload;
                    showUploadProgress(last);
                    allNotes.push(...(files.length > 1 ? outcome.notes.map((note) => `${file.name}: ${note}`) : outcome.notes));
                } catch (error) {
                    failed += 1;
                    row.set(error.message, 'error');
                    allNotes.push(files.length > 1 ? `${file.name}: ${error.message}` : error.message);
                    steps.querySelectorAll('.is-active').forEach((item) => item.classList.remove('is-active'));
                }
            }
            const summary = `${files.length - failed} of ${files.length} files uploaded. Use Review or View on completed files.`;
            showMessage([summary, ...allNotes].filter(Boolean).join(' '), failed ? 'error' : (last && last.error ? 'error' : 'success'));
        } finally {
            busy = false;
            dropZone.classList.remove('is-busy');
            document.getElementById('cancel-upload').disabled = false;
            document.getElementById('close-upload-modal').disabled = false;
            input.value = '';
            renderQueuedFiles();
            loadWorkspace();
            loadSummary();
        }
    }

    async function processFile(file, row, mode) {
        resetSteps();
        setStep('upload', 'active');
        row.set('Uploading');
        document.getElementById('upload-current-file').textContent = `Uploading ${file.name}`;
        const stored = await uploadFile(file, (percent) => row.set(`Uploading ${percent}%`));
        let upload = stored.upload;
        setStep('upload', 'done');
        const notes = [];
        if (stored.duplicate_of) notes.push(`This file was already uploaded as #${stored.duplicate_of}.`);
        row.set(mode === 'server' && !SERVER_TEXT_TYPES.includes(upload.mime_type) ? 'Reading on the server' : 'Reading');
        document.getElementById('upload-current-file').textContent = `Reading ${file.name}`;
        upload = await readAndExtract(upload, file, notes, mode);
        row.set(upload.bill_split ? `#${upload.id} · ${upload.bill_split.bills.length} bills found` : `#${upload.id} · ${upload.status}`, upload.error ? 'error' : 'done');
        row.view(upload);
        return { upload, notes };
    }

    if (form) {
        form.addEventListener('submit', (event) => event.preventDefault());
        input.addEventListener('change', () => stageFiles(input.files));
        ['dragenter', 'dragover'].forEach((type) => dropZone.addEventListener(type, (event) => {
            event.preventDefault();
            dropZone.classList.add('is-dragging');
        }));
        ['dragleave', 'drop'].forEach((type) => dropZone.addEventListener(type, (event) => {
            event.preventDefault();
            dropZone.classList.remove('is-dragging');
        }));
        dropZone.addEventListener('drop', (event) => stageFiles(event.dataTransfer.files));
        uploadStart.addEventListener('click', handleFiles);
        document.getElementById('cancel-upload').addEventListener('click', () => {
            if (!busy) uploadModal.close();
        });
        document.getElementById('close-upload-modal').addEventListener('click', () => {
            if (!busy) uploadModal.close();
        });
        uploadModal.addEventListener('cancel', (event) => {
            if (busy) event.preventDefault();
        });
        uploadModal.addEventListener('close', resetUploadModal);
        uploadModal.addEventListener('click', (event) => {
            if (event.target === uploadModal && !busy) uploadModal.close();
        });
        document.getElementById('open-upload-modal').addEventListener('click', () => uploadModal.showModal());
    }

    function showWorkspace() {
        workspaceScreen.hidden = false;
        detailScreen.hidden = true;
        result.hidden = true;
        document.getElementById('review').hidden = true;
        document.getElementById('invoice-only-detail').hidden = true;
        currentDetailMode = 'view';
        loadWorkspace();
        loadSummary();
    }

    function routeFromLocation(updateHistory = false) {
        const query = new URLSearchParams(window.location.search);
        const uploadId = query.get('upload_id');
        const invoiceId = query.get('invoice_id');
        if (uploadId && /^[1-9]\d{0,11}$/.test(uploadId)) {
            openUpload(Number(uploadId), query.get('mode') === 'edit' ? 'edit' : 'view', updateHistory);
        } else if (invoiceId && /^[1-9]\d{0,11}$/.test(invoiceId)) {
            openInvoiceRecord(Number(invoiceId), updateHistory);
        } else {
            showWorkspace();
        }
    }

    document.getElementById('back-to-invoices').addEventListener('click', (event) => {
        event.preventDefault();
        history.pushState({}, '', event.currentTarget.href);
        showWorkspace();
    });
    workspaceSelectPage.addEventListener('change', (event) => {
        const eligible = [...workspaceRows.querySelectorAll('.workspace-row-select')].filter((checkbox) => !checkbox.disabled);
        let reachedLimit = false;
        if (event.currentTarget.checked) {
            for (const checkbox of eligible) {
                if (checkbox.checked) continue;
                if (selectedWorkspaceInvoices().length >= MAX_SELECTED_INVOICES) {
                    reachedLimit = true;
                    break;
                }
                checkbox.checked = true;
            }
            reachedLimit = reachedLimit || (selectedWorkspaceInvoices().length === MAX_SELECTED_INVOICES
                && eligible.some((checkbox) => !checkbox.checked));
        } else {
            eligible.forEach((checkbox) => { checkbox.checked = false; });
        }
        workspaceSelectionLimit.textContent = reachedLimit
            ? `You can select a maximum of ${MAX_SELECTED_INVOICES} invoices per submission.`
            : (selectedWorkspaceInvoices().length === MAX_SELECTED_INVOICES
                ? `Maximum of ${MAX_SELECTED_INVOICES} invoices selected.`
                : '');
        workspaceSelectionLimit.hidden = workspaceSelectionLimit.textContent === '';
        updateWorkspaceSelectionControls();
    });
    workspaceSubmitSelected.addEventListener('click', submitSelectedInvoices);
    document.getElementById('workspace-search').addEventListener('input', () => {
        clearTimeout(workspaceSearchTimer);
        workspacePage = 1;
        clearWorkspaceSelection();
        workspaceSearchTimer = setTimeout(loadWorkspace, 250);
    });
    document.getElementById('workspace-status').addEventListener('change', () => {
        workspacePage = 1;
        loadWorkspace();
    });
    document.getElementById('workspace-upload-date').addEventListener('change', () => {
        workspacePage = 1;
        loadWorkspace();
    });
    document.getElementById('clear-workspace-filters').addEventListener('click', () => {
        document.getElementById('workspace-search').value = '';
        document.getElementById('workspace-status').value = '';
        document.getElementById('workspace-upload-date').value = '';
        workspacePage = 1;
        loadWorkspace();
    });
    document.getElementById('workspace-page-size').addEventListener('change', (event) => {
        workspacePageSize = Number(event.currentTarget.value);
        workspacePage = 1;
        loadWorkspace();
    });
    document.getElementById('workspace-previous').addEventListener('click', () => {
        workspacePage = Math.max(1, workspacePage - 1);
        loadWorkspace();
    });
    document.getElementById('workspace-next').addEventListener('click', () => {
        workspacePage += 1;
        loadWorkspace();
    });
    window.addEventListener('popstate', () => routeFromLocation(false));
    routeFromLocation(false);
})();
