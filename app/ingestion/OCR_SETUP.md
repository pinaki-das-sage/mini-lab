<!--
Purpose: Explains how to put the Tesseract.js OCR files in place for the Ingestion page (no server installation).
@author    Team 2 (Ingestion)
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# OCR setup (Tesseract.js 7)

OCR runs in the user's browser, so nothing is installed on the server: the files below are just static files served from `public/assets/vendor/tesseract/`, like pdf.js. Nothing is loaded from the internet at run time.

## Folder layout

```text
public/assets/vendor/tesseract/
├── tesseract.min.js              from npm package tesseract.js@7.0.0, folder dist/
├── worker.min.js                 from npm package tesseract.js@7.0.0, folder dist/
├── core/                         all tesseract-core*.wasm.js files from npm package tesseract.js-core@7.0.0
│   ├── tesseract-core.wasm.js
│   ├── tesseract-core-lstm.wasm.js
│   ├── tesseract-core-simd.wasm.js
│   ├── tesseract-core-simd-lstm.wasm.js
│   ├── tesseract-core-relaxedsimd.wasm.js
│   └── tesseract-core-relaxedsimd-lstm.wasm.js
└── lang/
    └── eng.traineddata           English model (already included, 4.1 MB, Apache-2.0)
```

Tesseract.js picks the right core file for each browser, so copy **all** `tesseract-core*.wasm.js` files that the package contains, even if the list differs slightly from the one above. Keep the major versions of `tesseract.js` and `tesseract.js-core` the same (both 7).

## Getting the files (on any machine with internet access)

```bash
mkdir tess && cd tess
npm pack tesseract.js@7.0.0 tesseract.js-core@7.0.0
tar -xzf tesseract.js-7.0.0.tgz && mv package tesseract.js
tar -xzf tesseract.js-core-7.0.0.tgz && mv package tesseract.js-core

TARGET=<path to mini-lab>/public/assets/vendor/tesseract
cp tesseract.js/dist/tesseract.min.js tesseract.js/dist/worker.min.js "$TARGET/"
cp tesseract.js-core/tesseract-core*.wasm.js "$TARGET/core/"
cp tesseract.js/LICENSE.md "$TARGET/LICENSE-tesseract.js.md"
```

`npm pack` only downloads the package archives; it does not install anything. If npm is not available, download the same two packages as `.tgz` files from the npm website and extract them.

## Checking it works

1. Hard-refresh the Ingestion page (Ctrl+F5).
2. Upload a clear photo of an invoice (PNG or JPEG). The step "Read text (OCR 45%)" shows progress, then the text appears with, for example, "Read by OCR (Tesseract.js) in 3.20 s · 91% confidence".
3. The first OCR on a computer is slower: the browser downloads the engine and the 4 MB model once and caches the model.

If the files are missing, the page says "The OCR engine could not be loaded … See app/ingestion/OCR_SETUP.md". The upload is still stored; once the files are in place, open it with **View** and press **Read text now**.

## Notes

- The included `eng.traineddata` is Tesseract's fast English model (from the tessdata_fast set). For slightly better accuracy at some speed cost, replace it with `eng.traineddata` from the npm package `@tesseract.js-data/eng`, folder `4.0.0_best_int` (gunzip it first; the page loads the file uncompressed).
- Only English is set up. Another language (for example Hindi, `hin`) needs its `.traineddata` file in `lang/` and a code change in `ingestion.js` (`createWorker('eng+hin', …)`).
- Reading time shown on the page covers page rendering and recognition only, not the one-time download of the engine.
- Sideways and upside-down pages (common with landscape photos) are handled in `ingestion.js`: Tesseract's LSTM engine cannot detect page rotation, so when the first pass is below 60% confidence, small copies are tried at 90°, 270° and 180° and the most confident one is read again at full size. Upright pages cost nothing extra; a rotated page takes roughly two to three times as long. The page tells the user when it rotated a page.

## Server reading (second try for unclear documents)

Unclear readings get a second try on the server with a small Python app, `tools/reader/reader.py` (RapidOCR on ONNX Runtime for OCR, pypdfium2 for PDFs; all open source, Apache/BSD/MIT). The web server cannot use the system Python, so the app runs on a **portable Python** kept inside the project at `tools/python/` (about 600 MB, ignored by git). Nothing is installed on the server itself and no service is started: PHP runs the reader for each document and waits for its answer.

Set up once from an SSH session on the server (needs internet through the proxy):

```bash
cd ~/public_html/mini-lab
export https_proxy=http://proxy-p308.nlb.intacct.com:3128
bash tools/setup_reader.sh          # downloads Python 3.12 if missing, installs the libraries, runs the self-check
php scripts/migrate.php --without-seed   # adds the SERVER_* columns (database/011-ingestion-server-reading)
```

`bash tools/setup_reader.sh --fresh` rebuilds `tools/python` from scratch. The admin's Ingestion page shows "Server reading: available" when PHP can find the reader. Optional settings in `.env`: `INTELLIFLOW_READER_PYTHON`, `INTELLIFLOW_READER_SCRIPT`, `INTELLIFLOW_READER_TIMEOUT` (seconds, default 90), `INTELLIFLOW_READER_LOCK`.

Check it by hand: `tools/python/bin/python3 tools/reader/reader.py --self-check`, or `tools/python/bin/python3 tools/reader/reader.py some-invoice.png`, which prints one line of JSON. Without `tools/python` everything else still works; unclear readings are simply not re-read.
