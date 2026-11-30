from pathlib import Path
from PIL import Image, ImageOps

ROOT = Path("v2/assets/catalogue")
MAX_EDGE = 1600
QUALITY = 82

count = 0
saved_before = 0
saved_after = 0
for source in sorted(ROOT.iterdir()):
    if source.suffix.lower() not in {".png", ".jpg", ".jpeg"}:
        continue
    target = source.with_suffix(".webp")
    with Image.open(source) as raw:
        image = ImageOps.exif_transpose(raw)
        image.thumbnail((MAX_EDGE, MAX_EDGE), Image.Resampling.LANCZOS)
        if image.mode not in ("RGB", "RGBA"):
            image = image.convert("RGBA" if "transparency" in image.info else "RGB")
        image.save(target, "WEBP", quality=QUALITY, method=6)
    saved_before += source.stat().st_size
    saved_after += target.stat().st_size
    count += 1
print(f"Optimised {count} catalogue images")
print(f"Original total: {saved_before / 1024 / 1024:.2f} MB")
print(f"WebP total: {saved_after / 1024 / 1024:.2f} MB")
print(f"Reduction: {(1 - saved_after / saved_before) * 100:.1f}%")
