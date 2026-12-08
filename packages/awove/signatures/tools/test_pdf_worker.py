"""Synthetic byte-level and rendered-page tests. No CRM data or network access."""
import base64
import importlib.util
import io
import json
import pathlib
import subprocess
import sys
import tempfile
import unittest

from pypdf import PdfReader, PdfWriter
from pypdf.generic import ArrayObject, DecodedStreamObject, DictionaryObject, FloatObject, NameObject, NumberObject, RectangleObject, TextStringObject
from PIL import Image

ROOT = pathlib.Path(__file__).parent
spec = importlib.util.spec_from_file_location("worker", ROOT / "pdf_worker.py")
worker = importlib.util.module_from_spec(spec)
spec.loader.exec_module(worker)


def synthetic(rotations=(0, 90, 180, 270), unit=1):
    writer = PdfWriter()
    for rotation in rotations:
        page = writer.add_blank_page(660, 480)
        page.cropbox = RectangleObject((30, 40, 630, 440))
        page[NameObject("/Rotate")] = NumberObject(rotation)
        page[NameObject("/UserUnit")] = FloatObject(unit)
        content = DecodedStreamObject()
        # A vector frame in the visible crop, retained rather than a raster replacement.
        content.set_data(b"q 0 0 1 RG 2 w 40 50 580 380 re S Q")
        page[NameObject("/Contents")] = writer._add_object(content)
    output = io.BytesIO()
    writer.write(output)
    return output.getvalue()


def field(key="name", kind="text", page=1, **overrides):
    return dict(key=key, type=kind, page=page, x=.1, y=.1, width=.8, height=.15, font_size=16, **overrides)


class WorkerTests(unittest.TestCase):
    def test_locked_runtime_and_pinned_fonts(self):
        self.assertTrue(worker.preflight()["ready"])

    def test_crop_rotation_and_units_are_displayed_dimensions(self):
        _, meta = worker.inspect(synthetic(unit=2))
        self.assertEqual([(p["width"], p["height"]) for p in meta["pages"]], [(1200, 800), (800, 1200), (1200, 800), (800, 1200)])

    def test_hebrew_mixed_text_vector_signatures_determinism(self):
        data = synthetic()
        fields = [field(page=n, key="text"+str(n)) for n in range(1, 5)]
        values = {"text"+str(n): "שלום נוֹעָה לוי — Agreement 123 / ₪4,500" for n in range(1, 5)}
        fields += [dict(key="drawn", type="signature", page=1, x=.1, y=.6, width=.5, height=.2, font_size=16)]
        values["drawn"] = [[.1, .9], [.3, .1], [.4, .7], [.8, .2], [.9, .4]]
        result = worker.render(data, fields, values)
        self.assertEqual(result, worker.render(data, fields, values))
        original, output = PdfReader(io.BytesIO(data)), PdfReader(io.BytesIO(result))
        for a, b in zip(original.pages, output.pages):
            self.assertEqual(a.cropbox, b.cropbox)
            self.assertEqual(a.rotation, b.rotation)
            self.assertIn(b"40 50 580 380 re", b.get_contents().get_data())
            self.assertNotIn("/Image", str(b["/Resources"]))
        destination = pathlib.Path(tempfile.gettempdir()) / "basecrm-signatures-pdf-proof"
        destination.mkdir(exist_ok=True)
        (destination / "hebrew-rotation.pdf").write_bytes(result)
        for number in range(1, 5):
            request = {"operation": "preview", "pdf": base64.b64encode(result).decode(), "page": number}
            response = json.loads(subprocess.run([sys.executable, str(ROOT / "pdf_worker.py")], input=json.dumps(request), text=True, capture_output=True, check=True).stdout)
            png = base64.b64decode(response["result"]["bytes"])
            (destination / ("page-"+str(number)+".png")).write_bytes(png)
            image = Image.open(io.BytesIO(png)).convert("RGB")
            # Black text must appear in the normalized top field, regardless of rotation or CropBox offset.
            top_field = image.crop((int(image.width*.08), int(image.height*.08), int(image.width*.92), int(image.height*.25)))
            self.assertGreater(sum(1 for r,g,b in top_field.get_flattened_data() if r < 100 and g < 100 and b < 100), 200)
            # Unmodified vector source frame is blue in every orientation.
            self.assertGreater(sum(1 for r,g,b in image.get_flattened_data() if r < 100 and g < 100 and b > 150), 500)

    def test_overflow_is_refused_not_clipped_or_shrunk(self):
        with self.assertRaises(worker.Rejected) as error:
            worker.render(synthetic((0,)), [dict(key="small", type="text", page=1, x=.1, y=.1, width=.03, height=.02, font_size=16)], {"small": "טקסט ארוך שלא מתאים"})
        self.assertEqual(error.exception.code, "OVERFLOW")

    def test_multiple_strokes_keep_both_ink_paths_without_connecting_pen_lifts(self):
        fields = [dict(key="drawn", type="signature", page=1, x=.1, y=.6, width=.5, height=.2, font_size=16)]
        strokes = [[[.1, .1], [.3, .1]], [[.7, .9], [.9, .9]], [[.5, .4], [.5, .4]]]
        rendered = worker.render(synthetic((0,)), fields, {"drawn": {"strokes": strokes}})
        preview = worker.main({"operation": "preview", "pdf": base64.b64encode(rendered).decode()})
        png = base64.b64decode(preview["bytes"])
        image = Image.open(io.BytesIO(png)).convert("RGB")
        scale = image.width / 600
        def black(x, y):
            region = image.crop((int(x*scale)-3, int(y*scale)-3, int(x*scale)+4, int(y*scale)+4))
            return sum(1 for r,g,b in region.get_flattened_data() if r < 100 and g < 100 and b < 100)
        self.assertGreater(black(120, 249), 4)
        self.assertGreater(black(300, 311), 4)
        self.assertGreater(black(210, 272), 0)
        self.assertEqual(black(210, 280), 0)
        destination = pathlib.Path(tempfile.gettempdir()) / "basecrm-signatures-pdf-proof"
        destination.mkdir(exist_ok=True)
        (destination / "multiple-strokes.png").write_bytes(png)
        for value in [{"strokes": strokes*16}, {"strokes": [[[-.1, .1], [.2, .2]]]}, {"strokes": [[[.1, .1]]]}, {"strokes": [[[.1, .1]]*2001]}]:
            with self.assertRaises(worker.Rejected):
                worker.render(synthetic((0,)), fields, {"drawn": value})

    def test_multiline_bounds_and_missing_glyph(self):
        data = worker.render(synthetic((0,)), [field(kind="multiline")], {"name": "שלום נועה לוי\nEnglish line 123"})
        self.assertTrue(data.startswith(b"%PDF-"))
        with self.assertRaises(worker.Rejected):
            worker.render(synthetic((0,)), [field()], {"name": "unsupported \U00013000"})

    def test_active_forms_encryption_and_existing_signatures_rejected(self):
        source = synthetic((0,))
        writer = PdfWriter(clone_from=PdfReader(io.BytesIO(source)))
        writer._root_object[NameObject("/OpenAction")] = DictionaryObject({NameObject("/S"): NameObject("/JavaScript"), NameObject("/JS"): TextStringObject("app.alert('not executed')")})
        output = io.BytesIO(); writer.write(output)
        with self.assertRaises(worker.Rejected) as error: worker.inspect(output.getvalue())
        self.assertEqual(error.exception.code, "ACTIVE")
        writer = PdfWriter(clone_from=PdfReader(io.BytesIO(source)))
        writer.encrypt("fictional-pass")
        output = io.BytesIO(); writer.write(output)
        with self.assertRaises(worker.Rejected) as error: worker.inspect(output.getvalue())
        self.assertEqual(error.exception.code, "ENCRYPTED")
        writer = PdfWriter(clone_from=PdfReader(io.BytesIO(source)))
        widget = DictionaryObject({NameObject("/Subtype"): NameObject("/Widget"), NameObject("/FT"): NameObject("/Tx"), NameObject("/Rect"): RectangleObject((50, 50, 200, 80))})
        writer.pages[0][NameObject("/Annots")] = ArrayObject([writer._add_object(widget)])
        output = io.BytesIO(); writer.write(output)
        with self.assertRaises(worker.Rejected) as error: worker.inspect(output.getvalue())
        self.assertEqual(error.exception.code, "FORM")
        writer = PdfWriter(clone_from=PdfReader(io.BytesIO(source)))
        writer._root_object[NameObject("/FakeSig")] = DictionaryObject({NameObject("/ByteRange"): ArrayObject([NumberObject(0), NumberObject(20)])})
        output = io.BytesIO(); writer.write(output)
        with self.assertRaises(worker.Rejected) as error: worker.inspect(output.getvalue())
        self.assertEqual(error.exception.code, "ACTIVE")

    def test_outside_bounds_unknown_values_and_unsupported_input(self):
        for fields, values in [([dict(field(), x=.9)], {}), ([field()], {"other": "no"}), ([field()], {"name": "line\nbreak"})]:
            with self.assertRaises(worker.Rejected): worker.render(synthetic((0,)), fields, values)
        with self.assertRaises(worker.Rejected): worker.inspect(b"not a PDF")


if __name__ == "__main__":
    unittest.main()
