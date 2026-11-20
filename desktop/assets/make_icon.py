"""Generate the Office Time Tracker window/taskbar icon.

Requires Pillow. Run from anywhere:

    python desktop/assets/make_icon.py

Outputs:
    desktop/assets/app-icon.png
    desktop/assets/app.ico
    web/public/favicon.ico
    web/public/favicon-16x16.png
    web/public/favicon-32x32.png
    web/public/apple-touch-icon.png
"""
from __future__ import annotations

from pathlib import Path

from PIL import Image, ImageDraw

SIZE = 1024
ASSETS = Path(__file__).resolve().parent
WEB_PUBLIC = ASSETS.parent.parent / "web" / "public"

GREEN_TOP = (23, 122, 85)
GREEN_BOTTOM = (12, 39, 31)
DARK = (13, 43, 33)
WHITE = (255, 255, 255)
PURPLE = (124, 77, 255)


def gradient_background(size: int) -> Image.Image:
    strip = Image.new("RGB", (1, size))
    pixels = strip.load()
    for y in range(size):
        ratio = y / (size - 1)
        pixels[0, y] = tuple(
            int(GREEN_TOP[i] + (GREEN_BOTTOM[i] - GREEN_TOP[i]) * ratio)
            for i in range(3)
        )
    return strip.resize((size, size), Image.Resampling.BICUBIC).convert("RGBA")


def rounded_mask(size: int, radius: int) -> Image.Image:
    mask = Image.new("L", (size, size), 0)
    ImageDraw.Draw(mask).rounded_rectangle((0, 0, size - 1, size - 1), radius=radius, fill=255)
    return mask


def layer(base: Image.Image, painter) -> Image.Image:
    overlay = Image.new("RGBA", base.size, (0, 0, 0, 0))
    painter(ImageDraw.Draw(overlay, "RGBA"))
    return Image.alpha_composite(base, overlay)


def build() -> Image.Image:
    base = Image.new("RGBA", (SIZE, SIZE), (0, 0, 0, 0))
    base.paste(gradient_background(SIZE), (0, 0), rounded_mask(SIZE, 224))

    def border(draw: ImageDraw.ImageDraw) -> None:
        draw.rounded_rectangle(
            (8, 8, SIZE - 9, SIZE - 9),
            radius=218,
            outline=(255, 255, 255, 70),
            width=8,
        )

    base = layer(base, border)

    # Briefcase body behind the clock: the office/work part of the mark.
    def briefcase(draw: ImageDraw.ImageDraw) -> None:
        draw.rounded_rectangle((186, 526, 838, 814), radius=76, fill=(*WHITE, 238))
        draw.rounded_rectangle((404, 454, 620, 574), radius=46, outline=(*WHITE, 238), width=30)
        draw.rounded_rectangle((474, 620, 550, 710), radius=18, fill=(*DARK, 255))

    base = layer(base, briefcase)

    # Small purple accent for the away-from-PC tracking mode.
    def away_dot(draw: ImageDraw.ImageDraw) -> None:
        draw.ellipse((744, 656, 872, 784), fill=(*PURPLE, 255), outline=(*WHITE, 255), width=12)
        draw.line((780, 720, 802, 742, 836, 698), fill=(*WHITE, 255), width=18, joint="curve")

    base = layer(base, away_dot)

    # Clock shadow and face.
    def clock(draw: ImageDraw.ImageDraw) -> None:
        draw.ellipse((282, 190, 758, 666), fill=(0, 0, 0, 45))
        draw.ellipse((262, 156, 762, 656), fill=(*WHITE, 255), outline=(*DARK, 255), width=26)
        draw.ellipse((300, 194, 724, 618), fill=(248, 250, 249, 255))

        # Hour marks at 12, 3, 6 and 9.
        for angle in (0, 90, 180, 270):
            import math

            radians = math.radians(angle)
            x1 = 512 + math.sin(radians) * 176
            y1 = 406 - math.cos(radians) * 176
            x2 = 512 + math.sin(radians) * 202
            y2 = 406 - math.cos(radians) * 202
            draw.line((x1, y1, x2, y2), fill=(*DARK, 255), width=18)

        # Hands at 10:10.
        draw.line((512, 406, 386, 336), fill=(*DARK, 255), width=30, joint="curve")
        draw.line((512, 406, 686, 305), fill=(*DARK, 255), width=24, joint="curve")
        draw.ellipse((482, 376, 542, 436), fill=(*DARK, 255))
        draw.ellipse((500, 394, 524, 418), fill=(*WHITE, 255))

    base = layer(base, clock)
    return base


def main() -> None:
    icon = build()
    ico_sizes = [(16, 16), (24, 24), (32, 32), (48, 48), (64, 64), (128, 128), (256, 256)]
    preview = icon.resize((512, 512), Image.Resampling.LANCZOS)

    preview.save(ASSETS / "app-icon.png", format="PNG", optimize=True)
    icon.save(ASSETS / "app.ico", format="ICO", sizes=ico_sizes)
    print(f"Wrote {ASSETS / 'app-icon.png'} and {ASSETS / 'app.ico'}")

    if WEB_PUBLIC.is_dir():
        icon.save(WEB_PUBLIC / "favicon.ico", format="ICO", sizes=ico_sizes)
        icon.resize((16, 16), Image.Resampling.LANCZOS).save(
            WEB_PUBLIC / "favicon-16x16.png", format="PNG", optimize=True
        )
        icon.resize((32, 32), Image.Resampling.LANCZOS).save(
            WEB_PUBLIC / "favicon-32x32.png", format="PNG", optimize=True
        )
        icon.resize((180, 180), Image.Resampling.LANCZOS).save(
            WEB_PUBLIC / "apple-touch-icon.png", format="PNG", optimize=True
        )
        print(f"Wrote favicon files in {WEB_PUBLIC}")


if __name__ == "__main__":
    main()
