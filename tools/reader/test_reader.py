"""
Purpose: Tests for the server-side reader without the real OCR engine: line joining, tilt, sideways detection,
rotation choice, PDF text layer and rendering (pypdfium2), input errors and text limits.

A fake engine stands in for RapidOCR. It looks at the picture it receives: a page whose "ink" runs in horizontal bands
reads well; a page whose bands run vertically comes back as tall boxes, as RapidOCR does on sideways pages.

Run: tools/python/bin/python3 -m unittest tools/reader/test_reader.py   (needs numpy, Pillow and pypdfium2)
@author    Team 2 (Ingestion)
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
"""
import io
import json
import sys
import tempfile
import unittest
from pathlib import Path

import numpy as np
from PIL import Image, ImageDraw

sys.path.insert(0, str(Path(__file__).resolve().parent))
import reader  # noqa: E402

UPRIGHT_TEXT = ["ACME OFFICE SUPPLIES LTD", "Invoice No: FAKE-77", "Total", "108.00"]


def text_pdf(pages):
    """A PDF with a real text layer: one list of lines per page."""
    font = 3 + 2 * len(pages)
    objects = ['<< /Type /Catalog /Pages 2 0 R >>',
               '<< /Type /Pages /Kids [' + ' '.join(f'{3 + 2 * i} 0 R' for i in range(len(pages))) + f'] /Count {len(pages)} >>']
    for index, lines in enumerate(pages):
        stream = 'BT /F1 11 Tf 50 780 Td 15 TL ' + ' '.join(f"({line}) '" for line in lines) + ' ET'
        objects.append(f'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 {font} 0 R >> >> /Contents {4 + 2 * index} 0 R >>')
        objects.append(f'<< /Length {len(stream)} >>\nstream\n{stream}\nendstream')
    objects.append('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>')
    out = bytearray(b'%PDF-1.4\n')
    offsets = []
    for number, body in enumerate(objects, 1):
        offsets.append(len(out))
        out += f'{number} 0 obj\n{body}\nendobj\n'.encode('latin-1')
    xref = len(out)
    out += f'xref\n0 {len(objects) + 1}\n0000000000 65535 f \n'.encode()
    out += b''.join(f'{offset:010d} 00000 n \n'.encode() for offset in offsets)
    out += f'trailer\n<< /Size {len(objects) + 1} /Root 1 0 R >>\nstartxref\n{xref}\n%%EOF\n'.encode()
    return bytes(out)


def banded_page(width=400, height=300, vertical=False):
    """White page with three black bands of 'text': horizontal rows, or vertical columns when sideways."""
    page = Image.new("RGB", (width, height), "white")
    draw = ImageDraw.Draw(page)
    for index in range(3):
        if vertical:
            draw.rectangle([60 + index * 80, 20, 80 + index * 80, height - 20], fill="black")
        else:
            draw.rectangle([20, 40 + index * 80, width - 20, 60 + index * 80], fill="black")
    return page


class FakeEngine:
    """Mimics RapidOCR's call signature: engine(bgr_array) -> (result, elapsed)."""

    def __init__(self):
        self.calls = []

    def __call__(self, bgr, **options):
        height, width = bgr.shape[:2]
        self.calls.append((width, height))
        self.options = options
        dark = bgr[:, :, 0] < 100
        if not dark.any():
            return None, 0.0
        rows_with_ink = dark.mean(axis=1).max()
        columns_with_ink = dark.mean(axis=0).max()
        if rows_with_ink >= columns_with_ink:  # horizontal text: well-formed boxes, "Total" and "108.00" separate
            boxes = [
                [[10, 10], [300, 10], [300, 30], [10, 30]],
                [[10, 50], [200, 50], [200, 70], [10, 70]],
                [[10, 90], [60, 90], [60, 110], [10, 110]],
                [[250, 92], [300, 92], [300, 112], [250, 112]],
            ]
            return [[box, text, 0.93] for box, text in zip(boxes, UPRIGHT_TEXT)], 0.1
        # Sideways: RapidOCR reads each printed line as a tall column, confidently but in scrambled order.
        tall = [[[x, 10], [x + 20, 10], [x + 20, 280], [x, 280]] for x in (60, 140, 220)]
        return [[box, text, 0.97] for box, text in zip(tall, ["Amount 108.00", "Total Invoice", "ACME LTD FAKE-77"])], 0.1


class JoinLinesTest(unittest.TestCase):
    def test_boxes_on_one_printed_line_are_joined_left_to_right(self):
        result = [
            [[[250, 92], [300, 92], [300, 112], [250, 112]], "108.00", 0.9],
            [[[10, 90], [60, 90], [60, 110], [10, 110]], "Total", 0.9],
            [[[10, 10], [300, 10], [300, 30], [10, 30]], "ACME LTD", 0.9],
        ]
        text, confidence, tilt, letters, tall = reader.join_lines(result)
        self.assertEqual(text, "ACME LTD\nTotal 108.00")
        self.assertAlmostEqual(confidence, 0.9)
        self.assertEqual(letters, len("108.00Total") + len("ACME LTD"))
        self.assertEqual(tall, 0.0)

    def test_tilted_lines_still_group_correctly(self):
        # Page tilted by about 3 degrees: the right-hand box of a line sits 15 px lower than its left-hand box.
        result = [
            [[[10, 100], [100, 105], [100, 125], [10, 120]], "Total", 0.9],
            [[[290, 115], [350, 118], [350, 138], [290, 135]], "108.00", 0.9],
            [[[10, 160], [100, 165], [100, 185], [10, 180]], "Thanks", 0.9],
        ]
        text, _, tilt, _, _ = reader.join_lines(result)
        self.assertEqual(text, "Total 108.00\nThanks")
        self.assertGreater(tilt, 2)

    def test_confidence_is_weighted_by_text_length_and_blank_boxes_are_ignored(self):
        result = [
            [[[0, 0], [100, 0], [100, 20], [0, 20]], "AAAAAAAAAA", 1.0],
            [[[0, 40], [10, 40], [10, 60], [0, 60]], "B", 0.0],
            [[[0, 80], [10, 80], [10, 100], [0, 100]], "  ", 0.0],
        ]
        _, confidence, _, letters, _ = reader.join_lines(result)
        self.assertEqual(letters, 11)
        self.assertAlmostEqual(confidence, 10 / 11)

    def test_empty_result(self):
        self.assertEqual(reader.join_lines(None), ("", 0.0, 0.0, 0, 0.0))


class ReaderTest(unittest.TestCase):
    def setUp(self):
        self.engine = FakeEngine()
        self.reader = reader.Reader(self.engine)
        self.folder = tempfile.TemporaryDirectory()
        self.dir = Path(self.folder.name)

    def tearDown(self):
        self.folder.cleanup()

    def save(self, name, picture, **options):
        path = self.dir / name
        picture.save(path, **options)
        return path

    def test_upright_photo_takes_one_pass(self):
        result = self.reader.read(self.save("photo.png", banded_page()))
        self.assertEqual(result["source"], "ocr")
        self.assertEqual(result["rotations"], [0])
        self.assertEqual(result["text"], "ACME OFFICE SUPPLIES LTD\nInvoice No: FAKE-77\nTotal 108.00")
        self.assertEqual(len(self.engine.calls), 1)

    def test_sideways_photo_is_turned_upright_even_though_the_first_pass_was_confident(self):
        result = self.reader.read(self.save("sideways.jpg", banded_page(300, 400, vertical=True), quality=95))
        self.assertIn(result["rotations"][0], (90, 270))
        self.assertIn("Total 108.00", result["text"])
        last_width, last_height = self.engine.calls[-1]
        self.assertEqual((last_width, last_height), (400, 300), "final read is on the rotated, full-size page")

    def test_angle_classifier_is_off_so_upside_down_pages_read_badly_and_get_turned(self):
        self.reader.read(self.save("photo.png", banded_page()))
        self.assertEqual(self.engine.options, {"use_cls": False})

    def test_engine_without_the_classifier_option_still_works(self):
        plain = reader.Reader(lambda bgr: FakeEngine()(bgr))
        result = plain.read(self.save("photo.png", banded_page()))
        self.assertIn("Total 108.00", result["text"])

    def test_blank_photo_returns_no_text(self):
        result = self.reader.read(self.save("blank.png", Image.new("RGB", (200, 200), "white")))
        self.assertEqual(result["text"], "")
        self.assertEqual(result["rotations"], [0])

    def test_exif_rotation_is_applied_before_reading(self):
        # Stored landscape with an EXIF "rotate 90" flag: after applying it the bands are horizontal.
        sideways = banded_page(300, 400, vertical=True)
        exif = Image.Exif()
        exif[0x0112] = 6  # orientation: rotate 90 degrees clockwise to display
        path = self.dir / "exif.jpg"
        sideways.save(path, exif=exif, quality=95)
        result = self.reader.read(path)
        self.assertEqual(result["rotations"], [0], "EXIF turned it upright, so no rotation trials were needed")
        self.assertIn("Total 108.00", result["text"])

    def test_pdf_with_text_layer_is_read_without_ocr(self):
        # Build a text PDF by hand (one line of real text), independent of pypdfium2's writing features.
        stream = b"BT /F1 12 Tf 50 780 Td (Invoice Number: PDF-9001 Total 250.00 USD) Tj ET"
        objects = [b"<< /Type /Catalog /Pages 2 0 R >>", b"<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
                   b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>",
                   b"<< /Length %d >>\nstream\n" % len(stream) + stream + b"\nendstream",
                   b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>"]
        out = bytearray(b"%PDF-1.4\n")
        offsets = []
        for number, body in enumerate(objects, 1):
            offsets.append(len(out))
            out += b"%d 0 obj\n" % number + body + b"\nendobj\n"
        xref = len(out)
        out += b"xref\n0 6\n0000000000 65535 f \n" + b"".join(b"%010d 00000 n \n" % offset for offset in offsets)
        out += b"trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n" % xref
        path = self.dir / "digital.pdf"
        path.write_bytes(bytes(out))
        result = self.reader.read(path)
        self.assertEqual(result["source"], "pdf_text")
        self.assertIn("PDF-9001", result["text"])
        self.assertIsNone(result["confidence"])
        self.assertEqual(self.engine.calls, [], "no OCR for a PDF with real text")
        forced = self.reader.read(path, force_ocr=True)
        self.assertEqual(forced["source"], "ocr", "--force-ocr renders and OCRs the page instead")

    def test_scanned_pdf_pages_are_rendered_at_about_300_dpi_and_read(self):
        pages = [banded_page(827, 1169), banded_page(1169, 827, vertical=True)]  # A4 at 100 DPI; second page sideways
        buffer = io.BytesIO()
        pages[0].save(buffer, format="PDF", save_all=True, append_images=pages[1:], resolution=100)
        path = self.dir / "scan.pdf"
        path.write_bytes(buffer.getvalue())
        result = self.reader.read(path, max_pages=5)
        self.assertEqual(result["source"], "ocr")
        self.assertEqual(result["pages"], 2)
        self.assertEqual(result["rotations"][0], 0)
        self.assertIn(result["rotations"][1], (90, 270))
        width, height = self.engine.calls[0]
        self.assertLessEqual(abs(width - 2481) + abs(height - 3508), 2, "A4 rendered at about 300 DPI")
        self.assertEqual(result["text"].count("Total 108.00"), 2)

    def test_page_limit_is_reported(self):
        pages = [banded_page(200, 280) for _ in range(3)]
        buffer = io.BytesIO()
        pages[0].save(buffer, format="PDF", save_all=True, append_images=pages[1:])
        path = self.dir / "three.pdf"
        path.write_bytes(buffer.getvalue())
        result = self.reader.read(path, max_pages=2)
        self.assertEqual(result["pages"], 2)
        self.assertIn("pages 1-2 of 3", result["warnings"][0])
        self.assertEqual(result["text"].count(reader.PAGE_BREAK), 1, "pages are separated by a form feed")

    def test_text_layer_pages_are_separated_and_a_page_range_can_be_read(self):
        path = self.dir / "bills.pdf"
        path.write_bytes(text_pdf([["Invoice No: A-1", "Total 10.00 and some more words"],
                                   ["Invoice No: B-2", "Total 20.00 and some more words"],
                                   ["Invoice No: C-3", "Total 30.00 and some more words"]]))
        whole = self.reader.read(path)
        self.assertEqual(whole["source"], "pdf_text")
        self.assertEqual(whole["text"].split(reader.PAGE_BREAK)[1].splitlines()[0], "Invoice No: B-2")
        self.assertEqual(whole["pages"], 3)
        part = self.reader.read(path, first_page=2, last_page=2)
        self.assertNotIn(reader.PAGE_BREAK, part["text"])
        self.assertIn("B-2", part["text"])
        self.assertNotIn("A-1", part["text"])
        self.assertNotIn("C-3", part["text"])
        self.assertEqual(part["warnings"], [], "reading exactly the asked pages is not a cut")
        tail = self.reader.read(path, max_pages=1, first_page=2)
        self.assertIn("C-3", tail["text"], "the text layer reads up to 20 pages, whatever max_pages (OCR) is")
        with self.assertRaises(reader.InputError):
            self.reader.read(path, first_page=4)

    def test_unsupported_missing_and_damaged_files_are_input_errors(self):
        text_file = self.dir / "notes.pdf"
        text_file.write_text("not really a pdf")
        with self.assertRaises(reader.InputError):
            self.reader.read(text_file)
        with self.assertRaises(reader.InputError):
            self.reader.read(self.dir / "missing.png")
        broken = self.dir / "broken.png"
        broken.write_bytes(b"\x89PNG\r\n\x1a\n" + b"garbage")
        with self.assertRaises(reader.InputError):
            self.reader.read(broken)
        damaged = self.dir / "damaged.pdf"
        damaged.write_bytes(b"%PDF-1.4\n garbage without objects")
        with self.assertRaises(reader.InputError):
            self.reader.read(damaged)


class OutputTest(unittest.TestCase):
    def test_text_is_limited_without_splitting_characters(self):
        text, cut = reader.limit_text("₹" * 20000)  # 3 bytes each
        self.assertTrue(cut)
        self.assertLessEqual(len(text.encode("utf-8")), reader.MAX_TEXT_BYTES)
        self.assertEqual(set(text), {"₹"})
        self.assertEqual(reader.limit_text("short"), ("short", False))

    def test_finish_adds_ok_engine_seconds_and_percent_confidence(self):
        result = reader.finish({"text": "x", "confidence": 0.91234, "source": "ocr"}, started=0)
        self.assertTrue(result["ok"])
        self.assertEqual(result["confidence"], 91.23)
        self.assertEqual(result["warnings"], [])
        self.assertIn("rapidocr", result["engine"])

    def test_command_line_reports_input_errors_as_json_with_exit_code_2(self):
        original = reader.load_engine
        reader.load_engine = FakeEngine
        try:
            stdout = io.StringIO()
            real_stdout, sys.stdout = sys.stdout, stdout
            try:
                code = reader.main(["/nonexistent/file.png"])
            finally:
                sys.stdout = real_stdout
        finally:
            reader.load_engine = original
        self.assertEqual(code, 2)
        self.assertEqual(json.loads(stdout.getvalue()), {"ok": False, "error": "File not found: file.png"})


if __name__ == "__main__":
    unittest.main()
