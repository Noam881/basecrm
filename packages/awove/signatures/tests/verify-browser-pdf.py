"""Verify actual browser-produced synthetic PDF with the reviewed PDFium/Pillow runtime."""
import json
import pathlib
import sys
import pypdfium2 as pdfium
from PIL import ImageChops

pdf_path = pathlib.Path(sys.argv[1]).resolve()
root = pathlib.Path(__file__).resolve().parents[4]
if not pdf_path.is_relative_to(root / 'test-results/signatures-acceptance'):
    raise SystemExit('Only the isolated browser test artifact may be inspected.')
doc = pdfium.PdfDocument(pdf_path)
if len(doc) != 2:
    raise SystemExit('The synthetic final agreement must retain both fixture pages.')
expected = [(0, 'Yael Levi', .15, .20, .3, .05), (0, '1600', .15, .35, .3, .05),
            (0, 'Yael Levi', .155, .70, .3, .08), (1, '2026-12-08', .15, .35, .22, .05)]
checks = []
images = []
for index in range(len(doc)):
    page = doc[index]
    bitmap = page.render(scale=1.2)
    image = bitmap.to_pil().convert('RGB')
    image.save(pdf_path.with_name(f'final-agreement-page-{index+1}.png'))
    images.append(image)
    textpage = page.get_textpage()
    position = bitmap.get_posconv(page)
    for number, text, x, y, width, height in expected:
        if number != index:
            continue
        search = textpage.search(text, match_case=True)
        found_inside = False
        while (match := search.get_next()) is not None:
            points = []
            for char in range(match[0], match[0] + match[1]):
                left, bottom, right, top = textpage.get_charbox(char)
                points.extend([position.to_bitmap(left, bottom), position.to_bitmap(right, top)])
            left, right = min(p[0] for p in points), max(p[0] for p in points)
            top, bottom = min(p[1] for p in points), max(p[1] for p in points)
            tolerance = 3
            if left >= x * image.width-tolerance and top >= y * image.height-tolerance and right <= (x+width)*image.width+tolerance and bottom <= (y+height)*image.height+tolerance:
                found_inside = True
                break
        if not found_inside:
            raise SystemExit(f'Synthetic field placement mismatch on page {index+1}: {text}')
        checks.append({'page':index+1,'value':text,'inside_designated_field':True})

# Provider signed with two disjoint browser-drawn strokes and a tap-dot. Compare only
# its designated visible field against the unchanged source fixture, including rotation.
source = pdfium.PdfDocument(root / 'tests/Fixtures/signatures/demo.pdf')
original = source[1].render(scale=1.2).to_pil().convert('RGB')
rendered = images[1]
if original.size != rendered.size:
    raise SystemExit('The rotated fixture display dimensions changed.')
area = (int(.15*rendered.width),int(.60*rendered.height),int(.45*rendered.width),int(.68*rendered.height))
difference = ImageChops.difference(original.crop(area),rendered.crop(area)).convert('L')
changed = sum(1 for value in difference.get_flattened_data() if value > 20)
if changed < 20:
    raise SystemExit('The browser-drawn signature did not render inside its assigned PDF field.')
checks.append({'page':2,'value':'[drawn signature]','inside_designated_field':True,'changed_pixels':changed})
print(json.dumps({'pages':len(doc),'field_checks':checks,'renders':2}))
