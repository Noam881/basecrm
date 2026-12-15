"""Generate the tracked, wholly fictional two-page A4 signing fixture. No external files."""
import io
import pathlib
from pypdf import PdfWriter
from pypdf.generic import DecodedStreamObject, DictionaryObject, NameObject, NumberObject

writer = PdfWriter()
for index, rotation in enumerate((0, 90), 1):
    page = writer.add_blank_page(595.276, 841.89)
    page[NameObject("/Rotate")] = NumberObject(rotation)
    font = DictionaryObject({NameObject("/Type"): NameObject("/Font"), NameObject("/Subtype"): NameObject("/Type1"), NameObject("/BaseFont"): NameObject("/Helvetica")})
    page[NameObject("/Resources")] = DictionaryObject({NameObject("/Font"): DictionaryObject({NameObject("/F1"): writer._add_object(font)})})
    stream = DecodedStreamObject()
    stream.set_data(("q 0.6 G 1 w 24 24 547.276 793.89 re S Q\nBT /F1 14 Tf 40 780 Td (FICTIONAL BASE CRM SIGNING FIXTURE - PAGE "+str(index)+") Tj ET\n").encode())
    page[NameObject("/Contents")] = writer._add_object(stream)
writer.add_metadata({"/Title": "Fictional Base CRM signing fixture", "/Producer": "Base CRM synthetic fixture generator"})
destination = pathlib.Path(__file__).parents[4] / "tests/Fixtures/signatures/demo.pdf"
destination.parent.mkdir(parents=True, exist_ok=True)
with destination.open("wb") as file:
    writer.write(file)
print(destination)
