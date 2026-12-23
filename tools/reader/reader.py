"""
Purpose: Team 2 server-side document reader. Reads one stored invoice file and prints one JSON object:
the text layer of a digital PDF (pypdfium2), or OCR text (RapidOCR) for photos and scanned PDF pages.

It is a separate application: it knows nothing about the web app or the database. The web app runs it with the
portable Python in tools/python for bills whose browser reading was unclear.

Usage:
    tools/python/bin/python3 tools/reader/reader.py FILE [--force-ocr] [--max-pages N]
    tools/python/bin/python3 tools/reader/reader.py --self-check

Output (stdout, one line):
    {"ok": true, "text": "...", "source": "ocr"|"pdf_text", "confidence": 0-100 or null, "pages": 1,
     "rotations": [0], "tilt": [1.8], "seconds": 0.9, "engine": "rapidocr_onnxruntime 1.4.4", "warnings": []}
    {"ok": false, "error": "..."}   with exit code 2 (bad input) or 3 (unexpected failure)

@author    Team 2 (Ingestion)
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
"""
import argparse
import json
import math
import sys
import time
from pathlib import Path

MAX_SIDE = 4000            # cap image size: large enough for small print, bounded memory
OCR_DPI = 300              # render scanned PDF pages at about 300 DPI
DEFAULT_MAX_PAGES = 5
MAX_TEXT_PAGES = 20      # A PDF text layer is read quickly, so up to 20 pages; OCR stays at max_pages (seconds per page).
PAGE_BREAK = "\f"       # Between pages, so the web app can tell where each page (and each bill) starts.
MIN_LETTERS = 20           # fewer readable characters than this means "no real text"
RETRY_BELOW = 0.60         # first-pass confidence that triggers rotation trials
TRIAL_SIDE = 1200          # rotation trials run on a small copy to stay quick
TALL_SHARE = 0.5           # share of tall, narrow text boxes that means the page is sideways
MAX_TEXT_BYTES = 30000     # the web app stores at most this much text


class InputError(Exception):
    """The file cannot be read as a supported document (exit code 2)."""


def load_engine():
    """Creates the RapidOCR engine with quiet logging (imported here so tests can run without it)."""
    import onnxruntime
    onnxruntime.set_default_logger_severity(3)  # errors only; the sandbox hides /proc/cpuinfo and causes noisy warnings
    from rapidocr_onnxruntime import RapidOCR
    return RapidOCR()


def engine_name():
    try:
        from importlib.metadata import version
        return "rapidocr_onnxruntime " + version("rapidocr_onnxruntime")
    except Exception:
        return "rapidocr_onnxruntime"


def to_bgr(picture, max_side=MAX_SIDE):
    """PIL image -> OpenCV-style BGR array, shrunk so the longest side is at most max_side."""
    import numpy as np
    from PIL import Image
    picture = picture.convert("RGB")
    scale = min(1.0, max_side / max(picture.size))
    if scale < 1.0:
        picture = picture.resize((max(1, round(picture.width * scale)), max(1, round(picture.height * scale))), Image.LANCZOS)
    return np.asarray(picture)[:, :, ::-1].copy()


def join_lines(result):
    """
    Turns OCR boxes into reading-order text. Returns (text, confidence 0-1, tilt in degrees, letters, tall share).

    Boxes on the same printed line are joined left to right, so "Total" and "108.00" end up on one line for the parser.
    The page tilt is estimated from the boxes and undone before grouping. "Tall share" is the letter-weighted share of
    boxes that are much taller than wide: high on sideways pages, where RapidOCR reads each line as a column.
    """
    items, angles = [], []
    for box, text, score in result or []:
        if not text or not str(text).strip():
            continue
        (x0, y0), (x1, y1), (x2, y2) = box[0], box[1], box[2]
        width = math.hypot(x1 - x0, y1 - y0)
        height = math.hypot(x2 - x1, y2 - y1)
        if x1 - x0 > 5:
            angles.append(math.atan2(y1 - y0, x1 - x0))
        ys = [point[1] for point in box]
        items.append({"box": box, "text": str(text), "score": float(score), "h": max(ys) - min(ys), "tall": height > 1.5 * width})
    if not items:
        return "", 0.0, 0.0, 0, 0.0
    angles.sort()
    tilt = angles[len(angles) // 2] if angles else 0.0
    cos, sin = math.cos(-tilt), math.sin(-tilt)
    for item in items:
        cx = sum(point[0] for point in item["box"]) / 4
        cy = sum(point[1] for point in item["box"]) / 4
        item["x"], item["y"] = cx * cos - cy * sin, cx * sin + cy * cos
    rows = []
    for item in sorted(items, key=lambda entry: entry["y"]):
        if rows and abs(rows[-1]["y"] - item["y"]) <= 0.5 * max(rows[-1]["h"], item["h"]):
            rows[-1]["items"].append(item)
        else:
            rows.append({"y": item["y"], "h": item["h"], "items": [item]})
    text = "\n".join(" ".join(entry["text"] for entry in sorted(row["items"], key=lambda entry: entry["x"])) for row in rows)
    letters = sum(len(item["text"]) for item in items)
    confidence = sum(item["score"] * len(item["text"]) for item in items) / letters
    tall = sum(len(item["text"]) for item in items if item["tall"]) / letters
    return text, confidence, math.degrees(tilt), letters, tall


class Reader:
    def __init__(self, engine):
        self.engine = engine

    def _ocr(self, picture, max_side=MAX_SIDE):
        # RapidOCR's angle classifier turns each upside-down text box the right way round. That hides an upside-down
        # page: every line reads well, but in reverse order ("706.82 Amount Paid", last line first). Without it an
        # upside-down page reads badly, so the rotation trials below pick the right way up.
        bgr = to_bgr(picture, max_side)
        try:
            result = self.engine(bgr, use_cls=False)[0]
        except TypeError:  # an engine without the option
            result = self.engine(bgr)[0]
        return join_lines(result)

    def ocr_picture(self, picture):
        """
        OCR with orientation handling. Returns (text, confidence 0-1, rotation degrees, tilt degrees).

        Upright, confident pages cost one pass. A sideways page (mostly tall text boxes) or a poor first pass is tried
        again on small copies turned 90/270/180 degrees; the best-scoring rotation is then read at full size.
        """
        text, confidence, tilt, letters, tall = self._ocr(picture)
        sideways = tall >= TALL_SHARE
        if not sideways and confidence >= RETRY_BELOW and letters >= MIN_LETTERS:
            return text, confidence, 0, tilt

        def score(trial_confidence, trial_letters, trial_tall):
            if trial_letters < MIN_LETTERS:
                return -1.0
            return trial_confidence - (0.5 if trial_tall >= TALL_SHARE else 0.0)

        best_rotation, best_score = 0, score(confidence, letters, tall)
        for degrees in ((90, 270) if sideways else (90, 270, 180)):
            _, trial_confidence, _, trial_letters, trial_tall = self._ocr(picture.rotate(-degrees, expand=True), TRIAL_SIDE)
            trial_score = score(trial_confidence, trial_letters, trial_tall)
            if trial_score > best_score + 0.02:
                best_rotation, best_score = degrees, trial_score
                if trial_confidence >= 0.8 and trial_tall < TALL_SHARE:
                    break  # clearly the right way up: skip the remaining trials
        if best_rotation == 0:
            return text, confidence, 0, tilt
        text, confidence, tilt, _, _ = self._ocr(picture.rotate(-best_rotation, expand=True))
        return text, confidence, best_rotation, tilt

    def read(self, path, force_ocr=False, max_pages=DEFAULT_MAX_PAGES, first_page=1, last_page=None):
        path = Path(path)
        if not path.is_file():
            raise InputError(f"File not found: {path.name}")
        with path.open("rb") as handle:
            head = handle.read(8)
        if head.startswith(b"%PDF-"):
            return self._read_pdf(path, force_ocr, max_pages, first_page, last_page)
        if head.startswith(b"\x89PNG") or head.startswith(b"\xff\xd8\xff"):
            return self._read_image(path)
        raise InputError("Only PDF, PNG and JPEG files are supported.")

    def _read_image(self, path):
        from PIL import Image, ImageOps, UnidentifiedImageError
        try:
            with Image.open(path) as opened:
                picture = ImageOps.exif_transpose(opened)
                picture.load()
        except (UnidentifiedImageError, OSError) as error:
            raise InputError(f"The image could not be opened: {error}") from error
        text, confidence, rotation, tilt = self.ocr_picture(picture)
        return {"source": "ocr", "pages": 1, "text": text, "confidence": confidence, "rotations": [rotation], "tilt": [round(tilt, 1)]}

    def _read_pdf(self, path, force_ocr, max_pages, first_page=1, last_page=None):
        import pypdfium2
        try:
            pdf = pypdfium2.PdfDocument(str(path))
        except Exception as error:  # damaged or password-protected
            raise InputError(f"The PDF could not be opened: {error}") from error
        try:
            start = first_page - 1
            if start >= len(pdf):
                raise InputError(f"The PDF has only {len(pdf)} pages.")
            end = len(pdf) if last_page is None else min(len(pdf), last_page)  # last page to read, 1-based
            if not force_ocr:
                last = min(end, start + max(max_pages, MAX_TEXT_PAGES))
                layer_pages = [pdf[index] for index in range(start, last)]
                layer = PAGE_BREAK.join(page.get_textpage().get_text_range().strip() for page in layer_pages).strip()
                if len("".join(layer.split())) >= MIN_LETTERS:
                    warnings = [f"Only pages {first_page}-{last} of {len(pdf)} were read."] if last < end else []
                    return {"source": "pdf_text", "pages": len(layer_pages), "text": layer, "confidence": None,
                            "rotations": [0] * len(layer_pages), "tilt": [0] * len(layer_pages), "warnings": warnings}
            last = min(end, start + max_pages)
            pages = [pdf[index] for index in range(start, last)]
            warnings = [f"Only pages {first_page}-{last} of {len(pdf)} were read."] if last < end else []
            texts, weights, rotations, tilts = [], [], [], []
            for page in pages:
                width, height = page.get_size()
                scale = min(OCR_DPI / 72, MAX_SIDE / max(width, height))
                text, confidence, rotation, tilt = self.ocr_picture(page.render(scale=scale).to_pil())
                texts.append(text)
                weights.append((confidence, len(text)))
                rotations.append(rotation)
                tilts.append(round(tilt, 1))
            letters = sum(length for _, length in weights)
            confidence = sum(score * length for score, length in weights) / letters if letters else 0.0
            return {"source": "ocr", "pages": len(pages), "text": PAGE_BREAK.join(text.strip() for text in texts).strip(), "confidence": confidence,
                    "rotations": rotations, "tilt": tilts, "warnings": warnings}
        finally:
            pdf.close()


def limit_text(text, max_bytes=MAX_TEXT_BYTES):
    """Cuts text to at most max_bytes of UTF-8 without splitting a character. Returns (text, was_cut)."""
    encoded = text.encode("utf-8")
    if len(encoded) <= max_bytes:
        return text, False
    return encoded[:max_bytes].decode("utf-8", errors="ignore"), True


def finish(result, started):
    result.setdefault("warnings", [])
    result["text"], cut = limit_text(result["text"])
    if cut:
        result["warnings"].append(f"The text was longer than {MAX_TEXT_BYTES} bytes and was shortened.")
    if result.get("confidence") is not None:
        result["confidence"] = round(result["confidence"] * 100, 2)
    result.update({"ok": True, "seconds": round(time.time() - started, 2), "engine": engine_name()})
    return result


def self_check(reader):
    """Draws a small invoice line, OCRs it directly and through a PDF, and reports whether it was read."""
    import io
    from PIL import Image, ImageDraw, ImageFont
    image = Image.new("RGB", (900, 300), "white")
    draw = ImageDraw.Draw(image)
    font = ImageFont.load_default(size=36)
    draw.text((30, 40), "Invoice No: TEST-123", fill="black", font=font)
    draw.text((30, 140), "Total: 1,250.00 INR", fill="black", font=font)
    import pypdfium2
    photo_text = reader.ocr_picture(image)[0]
    buffer = io.BytesIO()
    image.save(buffer, format="PDF")
    pdf = pypdfium2.PdfDocument(buffer.getvalue())  # in memory: nothing is written to disk
    try:
        pdf_text = reader.ocr_picture(pdf[0].render(scale=2).to_pil())[0]
    finally:
        pdf.close()
    found = (photo_text + "\n" + pdf_text).replace(" ", "")
    return {"ok": "TEST-123" in found and "1,250.00" in found, "photo_text": photo_text, "pdf_text": pdf_text}


def main(argv=None):
    parser = argparse.ArgumentParser(description="Read the text of one invoice file (PDF, PNG or JPEG).")
    parser.add_argument("file", nargs="?")
    parser.add_argument("--force-ocr", action="store_true", help="OCR rendered PDF pages even if the PDF has a text layer")
    parser.add_argument("--max-pages", type=int, default=DEFAULT_MAX_PAGES)
    parser.add_argument("--first-page", type=int, default=1, help="first PDF page to read (1 = first), e.g. one bill of a multi-bill PDF")
    parser.add_argument("--last-page", type=int, default=None, help="last PDF page to read (default: the end)")
    parser.add_argument("--self-check", action="store_true", help="check that PDF rendering and OCR work on this machine")
    args = parser.parse_args(argv)
    started = time.time()
    try:
        reader = Reader(load_engine())
        if args.self_check:
            report = self_check(reader)
            report.update({"seconds": round(time.time() - started, 2), "engine": engine_name(), "python": sys.version.split()[0]})
            print(json.dumps(report))
            return 0 if report["ok"] else 3
        if not args.file:
            raise InputError("Give a file to read, or --self-check.")
        if not 1 <= args.max_pages <= 20:
            raise InputError("--max-pages must be from 1 to 20.")
        if not 1 <= args.first_page <= 9999 or (args.last_page is not None and not args.first_page <= args.last_page <= 9999):
            raise InputError("Pages must be from 1 to 9999, with --last-page not before --first-page.")
        print(json.dumps(finish(reader.read(args.file, args.force_ocr, args.max_pages, args.first_page, args.last_page), started)))
        return 0
    except InputError as error:
        print(json.dumps({"ok": False, "error": str(error)}))
        return 2
    except Exception as error:  # report every failure as JSON so the web app can show and log it
        print(json.dumps({"ok": False, "error": f"{type(error).__name__}: {error}"}))
        return 3


if __name__ == "__main__":
    sys.exit(main())
