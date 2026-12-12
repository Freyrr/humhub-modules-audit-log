"""Draws resources/module_image.png (256 x 256), in the style of the other
modules of the author: white flat icon on blue, one red accent.

A shield (privacy) holding a document with a download arrow (the export);
the red accent is the record dot of the audit log.

Usage, from the module root (Pillow needed):
    python tests/bin/make-module-image.py
"""
from pathlib import Path

from PIL import Image, ImageDraw

SIZE = 256
SCALE = 4  # drawn larger and reduced, for smooth edges
BLUE = (32, 94, 166)
WHITE = (255, 255, 255)
RED = (232, 93, 93)
OUT = Path(__file__).resolve().parents[2] / 'resources' / 'module_image.png'


def s(*values):
    return [v * SCALE for v in values]


img = Image.new('RGB', (SIZE * SCALE, SIZE * SCALE), BLUE)
d = ImageDraw.Draw(img)

# Shield: flat top with rounded shoulders, pointed bottom.
shield = [(128, 36), (204, 62), (204, 124), (196, 160), (172, 192), (128, 222),
          (84, 192), (60, 160), (52, 124), (52, 62)]
d.polygon([tuple(s(x, y)) for x, y in shield], fill=WHITE)

# Document inside, in blue, with the folded corner.
d.polygon([tuple(s(x, y)) for x, y in [(98, 74), (144, 74), (160, 90), (160, 168), (98, 168)]], fill=BLUE)
d.polygon([tuple(s(x, y)) for x, y in [(144, 74), (144, 90), (160, 90)]], fill=WHITE)

# Download arrow on the document.
d.rounded_rectangle(s(123, 96, 135, 136), radius=3 * SCALE, fill=WHITE)
d.polygon([tuple(s(x, y)) for x, y in [(110, 128), (148, 128), (129, 150)]], fill=WHITE)
d.rounded_rectangle(s(110, 154, 148, 160), radius=3 * SCALE, fill=WHITE)

# The record dot of the audit log.
d.ellipse(s(182 - 20, 66 - 20, 182 + 20, 66 + 20), fill=BLUE)
d.ellipse(s(182 - 14, 66 - 14, 182 + 14, 66 + 14), fill=RED)

img.resize((SIZE, SIZE), Image.LANCZOS).save(OUT, optimize=True)
print('Written', OUT)
