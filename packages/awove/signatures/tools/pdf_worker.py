#!/usr/bin/env python3
"""One bounded stdio request per process; deploy inside the documented no-network sandbox.

No document filenames, HTML, shell fragments or external resources are accepted.
The original PDF is never rasterized or rewritten as an image.
"""
import base64
import ctypes as C
import ctypes.util
import hashlib
import importlib.metadata
import io
import json
import math
import pathlib
import resource
import sys
import unicodedata

from pypdf import PdfReader, PdfWriter, Transformation
from pypdf.generic import ArrayObject, DictionaryObject, IndirectObject
import pypdfium2 as pdfium

MAX_BYTES = 20 * 1024 * 1024
MAX_PAGES = 100
VERSIONS = {"pypdf": "6.21.4", "pypdfium2": "5.15.2", "Pillow": "13.0.0"}
FONTS = {"NotoSansHebrew.ttf": "7ef36a2c3593758cdb622e1bdef4f84523e92fbc3ccc667438dd80ff54c2de88", "NotoSans.ttf": "bfb7bb691513f12e734dc346c03a03f784912432d7e3fa8e56efcf906fe86b3d"}


class Rejected(Exception):
    def __init__(self, code, message):
        self.code, self.message = code, message


def fail(code, message):
    raise Rejected(code, message)


def load(name):
    suffix = ".dylib" if sys.platform == "darwin" else ".so.0"
    candidates = [ctypes.util.find_library(name), "/opt/homebrew/lib/lib" + name + suffix]
    for candidate in candidates:
        if candidate:
            try:
                return C.CDLL(candidate)
            except OSError:
                pass
    fail("DEPENDENCY", "The Pango/Cairo PDF runtime is not installed.")


def bind(lib, name, result, *args):
    fn = getattr(lib, name)
    fn.restype, fn.argtypes = result, list(args)
    return fn


class Rect(C.Structure):
    _fields_ = [(k, C.c_int) for k in ("x", "y", "width", "height")]


class Typography:
    """Small bindings to the stable maintained C APIs, rather than abandoned Pango bindings."""
    def __init__(self):
        self.c, self.p, self.pc, self.g, self.fc = [load(n) for n in ("cairo", "pango-1.0", "pangocairo-1.0", "gobject-2.0", "fontconfig")]
        self.write_type = C.CFUNCTYPE(C.c_int, C.c_void_p, C.POINTER(C.c_ubyte), C.c_uint)
        self.surface = bind(self.c, "cairo_pdf_surface_create_for_stream", C.c_void_p, self.write_type, C.c_void_p, C.c_double, C.c_double)
        self.size = bind(self.c, "cairo_pdf_surface_set_size", None, C.c_void_p, C.c_double, C.c_double)
        self.metadata = bind(self.c, "cairo_pdf_surface_set_metadata", None, C.c_void_p, C.c_int, C.c_char_p)
        self.finish = bind(self.c, "cairo_surface_finish", None, C.c_void_p)
        self.destroy_surface = bind(self.c, "cairo_surface_destroy", None, C.c_void_p)
        self.status = bind(self.c, "cairo_surface_status", C.c_int, C.c_void_p)
        self.create = bind(self.c, "cairo_create", C.c_void_p, C.c_void_p)
        self.destroy = bind(self.c, "cairo_destroy", None, C.c_void_p)
        self.move = bind(self.c, "cairo_move_to", None, C.c_void_p, C.c_double, C.c_double)
        self.line = bind(self.c, "cairo_line_to", None, C.c_void_p, C.c_double, C.c_double)
        self.stroke = bind(self.c, "cairo_stroke", None, C.c_void_p)
        self.width = bind(self.c, "cairo_set_line_width", None, C.c_void_p, C.c_double)
        self.cap = bind(self.c, "cairo_set_line_cap", None, C.c_void_p, C.c_int)
        self.color = bind(self.c, "cairo_set_source_rgb", None, C.c_void_p, C.c_double, C.c_double, C.c_double)
        self.show_page = bind(self.c, "cairo_show_page", None, C.c_void_p)
        self.layout = bind(self.pc, "pango_cairo_create_layout", C.c_void_p, C.c_void_p)
        self.resolution = bind(self.pc, "pango_cairo_context_set_resolution", None, C.c_void_p, C.c_double)
        self.show = bind(self.pc, "pango_cairo_show_layout", None, C.c_void_p, C.c_void_p)
        self.context = bind(self.p, "pango_layout_get_context", C.c_void_p, C.c_void_p)
        self.text = bind(self.p, "pango_layout_set_text", None, C.c_void_p, C.c_char_p, C.c_int)
        self.layout_width = bind(self.p, "pango_layout_set_width", None, C.c_void_p, C.c_int)
        self.wrap = bind(self.p, "pango_layout_set_wrap", None, C.c_void_p, C.c_int)
        self.align = bind(self.p, "pango_layout_set_alignment", None, C.c_void_p, C.c_int)
        self.auto = bind(self.p, "pango_layout_set_auto_dir", None, C.c_void_p, C.c_int)
        self.base_dir = bind(self.p, "pango_context_set_base_dir", None, C.c_void_p, C.c_int)
        self.extents = bind(self.p, "pango_layout_get_extents", None, C.c_void_p, C.POINTER(Rect), C.POINTER(Rect))
        self.unknown = bind(self.p, "pango_layout_get_unknown_glyphs_count", C.c_int, C.c_void_p)
        self.font = bind(self.p, "pango_font_description_from_string", C.c_void_p, C.c_char_p)
        self.font_size = bind(self.p, "pango_font_description_set_absolute_size", None, C.c_void_p, C.c_double)
        self.set_font = bind(self.p, "pango_layout_set_font_description", None, C.c_void_p, C.c_void_p)
        self.free_font = bind(self.p, "pango_font_description_free", None, C.c_void_p)
        self.unref = bind(self.g, "g_object_unref", None, C.c_void_p)
        # A fresh Fontconfig set prevents platform/system-font fallback changing final bytes or glyphs.
        config = bind(self.fc, "FcConfigCreate", C.c_void_p)()
        add_font = bind(self.fc, "FcConfigAppFontAddFile", C.c_int, C.c_void_p, C.c_char_p)
        for name, digest in FONTS.items():
            path = pathlib.Path(__file__).parent / "fonts" / name
            if not path.is_file() or hashlib.sha256(path.read_bytes()).hexdigest() != digest or not add_font(config, str(path).encode()):
                fail("FONT", "The pinned PDF fonts are missing or changed.")
        bind(self.fc, "FcConfigBuildFonts", C.c_int, C.c_void_p)(config)
        if not bind(self.fc, "FcConfigSetCurrent", C.c_int, C.c_void_p)(config):
            fail("FONT", "The pinned PDF font configuration could not be activated.")

    def draw_text(self, cr, value, field, box):
        x, y, w, h = box
        layout, font = self.layout(cr), self.font(b"Noto Sans Hebrew,Noto Sans")
        try:
            context = self.context(layout)
            self.resolution(context, 72.0)
            self.font_size(font, field.get("font_size", 12) * 1024)
            self.set_font(layout, font)
            rtl = next((unicodedata.bidirectional(c) in ("R", "AL") for c in value if unicodedata.bidirectional(c) in ("L", "R", "AL")), False)
            self.base_dir(context, 1 if rtl else 0)
            self.auto(layout, 1)
            self.align(layout, 2 if rtl else 0)
            if field["type"] == "multiline":
                self.layout_width(layout, int(w * 1024))
                self.wrap(layout, 2)  # WORD_CHAR: a long word must never disappear beyond the box.
            encoded = value.encode("utf-8")
            self.text(layout, encoded, len(encoded))
            ink, logical = Rect(), Rect()
            self.extents(layout, C.byref(ink), C.byref(logical))
            if self.unknown(layout):
                fail("GLYPH", "A field contains characters missing from the installed fonts.")
            # Include actual ink and logical line boxes; never truncate, silently shrink or ellipsize.
            left = min(0, ink.x / 1024)
            top = min(0, ink.y / 1024)
            needed_w = max(logical.width, ink.x + ink.width) / 1024 - left
            needed_h = max(logical.height, ink.y + ink.height) / 1024 - top
            if needed_w > w + 0.1 or needed_h > h + 0.1:
                fail("OVERFLOW", "Text does not fit its field. Enlarge the field or edit the value.")
            offset = w - needed_w if rtl and field["type"] != "multiline" else 0
            self.move(cr, x + offset - left, y - top)
            self.show(cr, layout)
        finally:
            self.free_font(font)
            self.unref(layout)

    def overlay(self, pages, fields, values):
        out = bytearray()
        @self.write_type
        def write(_, data, length):
            out.extend(C.string_at(data, length))
            return 0
        surf = self.surface(write, None, pages[0]["width"], pages[0]["height"])
        cr = self.create(surf)
        try:
            self.metadata(surf, 4, b"Base CRM Signatures vector overlay v1")
            for page in pages:
                self.size(surf, page["width"], page["height"])
                self.color(cr, 0, 0, 0)
                for f in fields:
                    key = f.get("key", f.get("id"))
                    if f["page"] != page["page"] or key not in values or values[key] is None or values[key] == "":
                        continue
                    value = values[key]
                    box = (f["x"] * page["width"], f["y"] * page["height"], f["width"] * page["width"], f["height"] * page["height"])
                    x, y, w, h = box
                    if f["type"] == "checkbox":
                        if value is True:
                            s = min(w, h, 16)
                            self.width(cr, 1.5)
                            self.move(cr, x + 1, y + s / 2)
                            self.line(cr, x + s / 3, y + s - 1)
                            self.line(cr, x + s - 1, y + 1)
                            self.stroke(cr)
                        elif value is not False:
                            fail("FIELD", "Checkbox values must be boolean.")
                    elif isinstance(value, (list, dict)) and f["type"] in ("signature", "initials"):
                        if isinstance(value, dict) and set(value) != {"strokes"}:
                            fail("FIELD", "Invalid drawn signature.")
                        strokes = value["strokes"] if isinstance(value, dict) else [value]
                        if (not isinstance(strokes, list) or not 1 <= len(strokes) <= 30
                                or any(not isinstance(stroke, list) or len(stroke) < 2 for stroke in strokes)
                                or sum(len(stroke) for stroke in strokes) > 2000):
                            fail("FIELD", "Invalid drawn signature strokes.")
                        self.width(cr, 1.2)
                        self.cap(cr, 1)  # Round caps also retain a deliberate tap encoded as two equal points.
                        for stroke in strokes:
                            for i, point in enumerate(stroke):
                                if not isinstance(point, list) or len(point) != 2 or any(isinstance(n, bool) or not isinstance(n, (int, float)) or not math.isfinite(n) or not 0 <= n <= 1 for n in point):
                                    fail("FIELD", "Invalid drawn signature points.")
                                (self.move if i == 0 else self.line)(cr, x + 1 + point[0] * max(0, w - 2), y + 1 + point[1] * max(0, h - 2))
                            # Each pen lift ends its own path; never bridge or discard previous strokes.
                            self.stroke(cr)
                    elif isinstance(value, str) and len(value) <= 2000 and "\0" not in value:
                        if f["type"] != "multiline" and any(c in value for c in "\r\n"):
                            fail("FIELD", "This field accepts a single line.")
                        self.draw_text(cr, value, f, box)
                    else:
                        fail("FIELD", "Unsupported field value.")
                self.show_page(cr)
            self.finish(surf)
            if self.status(surf):
                fail("RENDER", "The PDF overlay could not be completed.")
            return bytes(out)
        finally:
            self.destroy(cr)
            self.destroy_surface(surf)


def inspect(data):
    if not 8 <= len(data) <= MAX_BYTES or not data.startswith(b"%PDF-"):
        fail("PDF", "Upload a PDF of no more than 20 MiB.")
    reader = PdfReader(io.BytesIO(data), strict=True)
    if reader.is_encrypted:
        fail("ENCRYPTED", "Password-protected or encrypted PDFs are not supported.")
    visited, nodes = set(), 0
    prohibited = {"/JS", "/JavaScript", "/OpenAction", "/AA", "/XFA", "/EmbeddedFiles", "/EF", "/Collection", "/RichMediaContent", "/RichMediaSettings", "/ByteRange"}
    actions = {"/JavaScript", "/Launch", "/SubmitForm", "/ImportData", "/GoToR", "/GoToE", "/Rendition", "/Movie", "/Sound"}
    def walk(obj, depth=0):
        nonlocal nodes
        nodes += 1
        if depth > 64 or nodes > 200000:
            fail("COMPLEXITY", "This PDF exceeds the supported complexity limit.")
        if isinstance(obj, IndirectObject):
            identity = (obj.idnum, obj.generation)
            if identity in visited:
                return
            visited.add(identity)
            obj = obj.get_object()
        if isinstance(obj, DictionaryObject):
            if prohibited.intersection(obj.keys()) or obj.get("/S") in actions:
                fail("ACTIVE", "Active content, attachments and existing digital signatures are not supported.")
            if obj.get("/FT") == "/Sig":
                fail("SIGNED", "Previously digitally signed PDFs cannot be altered.")
            if obj.get("/Subtype") == "/Widget" or ("/AcroForm" in obj and obj["/AcroForm"].get("/Fields")):
                fail("FORM", "Interactive PDF forms are not supported. Export a static PDF first.")
            for value in obj.values():
                walk(value, depth + 1)
        elif isinstance(obj, ArrayObject):
            for value in obj:
                walk(value, depth + 1)
    walk(reader.trailer)
    count = len(reader.pages)
    if not 1 <= count <= MAX_PAGES:
        fail("PAGES", "PDFs must contain between 1 and 100 pages.")
    pages = []
    for i, page in enumerate(reader.pages):
        crop, rotation = page.cropbox, page.rotation % 360
        unit = float(page.get("/UserUnit", 1))
        w, h = float(crop.width) * unit, float(crop.height) * unit
        if rotation not in (0, 90, 180, 270) or not all(math.isfinite(v) and 36 <= v <= 14400 for v in (w, h)) or not 0 < unit <= 75:
            fail("GEOMETRY", "Unsupported page dimensions, unit or rotation.")
        if rotation in (90, 270):
            w, h = h, w
        pages.append({"page": i + 1, "width": w, "height": h, "rotation": rotation})
    return reader, {"pages": pages, "page_count": count, "sha256": hashlib.sha256(data).hexdigest(), "version": data[:8].decode("ascii", errors="replace")}


def validate_fields(fields, values, page_count):
    if not isinstance(fields, list) or len(fields) > 80 or not isinstance(values, dict):
        fail("FIELD", "Invalid signing fields.")
    keys = set()
    for f in fields:
        key = f.get("key", f.get("id"))
        if not isinstance(key, str) or key in keys or f.get("type") not in ("text", "multiline", "date", "checkbox", "signature", "initials"):
            fail("FIELD", "Invalid or repeated field.")
        keys.add(key)
        if not isinstance(f.get("page"), int) or not 1 <= f["page"] <= page_count:
            fail("FIELD", "Invalid field page.")
        for k in ("x", "y", "width", "height"):
            if not isinstance(f.get(k), (int, float)) or not math.isfinite(f[k]) or not 0 <= f[k] <= 1:
                fail("FIELD", "Invalid field bounds.")
        if f["width"] <= 0 or f["height"] <= 0 or f["x"] + f["width"] > 1.000001 or f["y"] + f["height"] > 1.000001 or not 8 <= f.get("font_size", 12) <= 32:
            fail("FIELD", "Invalid field bounds or font size.")
    if set(values) - keys:
        fail("FIELD", "Values refer to unknown fields.")


def render(data, fields, values):
    reader, meta = inspect(data)
    validate_fields(fields, values, meta["page_count"])
    overlay = PdfReader(io.BytesIO(Typography().overlay(meta["pages"], fields, values)))
    writer = PdfWriter(clone_from=reader)
    for page, added in zip(writer.pages, overlay.pages):
        crop, rotation, unit = page.cropbox, page.rotation % 360, float(page.get("/UserUnit", 1))
        l, b, w, h, s = float(crop.left), float(crop.bottom), float(crop.width), float(crop.height), 1 / unit
        matrix = {0: (s, 0, 0, s, l, b), 90: (0, s, -s, 0, l + w, b), 180: (-s, 0, 0, -s, l + w, b + h), 270: (0, -s, s, 0, l, b + h)}[rotation]
        page.merge_transformed_page(added, Transformation(matrix), over=True, expand=False)
    # Preserve source metadata; signing times live in sealed acceptance evidence, never invented PDF dates.
    writer.add_metadata({"/Producer": "Base CRM Signatures / pypdf + Pango/Cairo"})
    output = io.BytesIO()
    writer.write(output)
    result = output.getvalue()
    _, checked = inspect(result)
    if checked["pages"] != meta["pages"]:
        fail("GEOMETRY", "The PDF page geometry changed unexpectedly.")
    return result


def dependency_versions():
    versions = {k: importlib.metadata.version(k) for k in VERSIONS}
    if versions != VERSIONS:
        fail("DEPENDENCY", "The PDF Python dependencies do not match the reviewed lock file.")
    return versions


def preflight():
    versions = dependency_versions()
    engine = Typography()
    return {"ready": True, "versions": versions, "pango": bind(engine.p, "pango_version_string", C.c_char_p)().decode(), "cairo": bind(engine.c, "cairo_version_string", C.c_char_p)().decode(), "fonts": FONTS, "worker_sha256": hashlib.sha256(pathlib.Path(__file__).read_bytes()).hexdigest(), "protocol": 1}


def main(request):
    if request.get("operation") == "preflight":
        return preflight()
    dependency_versions()
    data = base64.b64decode(request.get("pdf", ""), validate=True)
    reader, meta = inspect(data)
    operation = request.get("operation")
    if operation == "inspect":
        return meta
    if operation == "render":
        return {"bytes": base64.b64encode(render(data, request.get("fields", []), request.get("values", {}))).decode()}
    if operation == "preview":
        number = request.get("page", 1)
        if not isinstance(number, int) or not 1 <= number <= meta["page_count"]:
            fail("PAGE", "Unknown PDF page.")
        page_meta = meta["pages"][number - 1]
        scale = min(1.5, 1800 / max(page_meta["width"], page_meta["height"]))
        with pdfium.PdfDocument(data) as document:
            page = document[number - 1]
            bitmap = page.render(scale=scale)
            image = bitmap.to_pil()
            stream = io.BytesIO()
            image.save(stream, format="PNG")
            image.close()
            bitmap.close()
            page.close()
            return {"bytes": base64.b64encode(stream.getvalue()).decode()}
    fail("OPERATION", "Unsupported PDF operation.")


if __name__ == "__main__":
    # Defence in depth, not a substitute for the required production process sandbox.
    resource.setrlimit(resource.RLIMIT_CPU, (25, 25))
    resource.setrlimit(resource.RLIMIT_NOFILE, (64, 64))
    resource.setrlimit(resource.RLIMIT_FSIZE, (64 * 1024 * 1024, 64 * 1024 * 1024))
    if sys.platform.startswith("linux"):
        resource.setrlimit(resource.RLIMIT_AS, (512 * 1024 * 1024, 512 * 1024 * 1024))
    try:
        raw = sys.stdin.buffer.read(30 * 1024 * 1024 + 1)
        if len(raw) > 30 * 1024 * 1024:
            fail("SIZE", "The PDF request exceeds the supported size.")
        result = main(json.loads(raw))
        print(json.dumps({"ok": True, "result": result}, ensure_ascii=False, separators=(",", ":")))
    except Rejected as error:
        print(json.dumps({"ok": False, "code": error.code, "message": error.message}))
        sys.exit(2)
    except Exception:
        # Native parser errors may contain private PDF strings; do not expose/log them.
        print(json.dumps({"ok": False, "code": "PDF", "message": "The PDF could not be safely processed. Export a static PDF and try again."}))
        sys.exit(2)
