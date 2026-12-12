"""Real CSS check: uv run --with playwright python tests/layout-test.py.

Install Chromium with `uv run --with playwright python -m playwright install chromium`.
On Windows this uses the installed Edge channel instead. The icon checks use local artwork only.
"""
import base64
from pathlib import Path
import os
import subprocess
import tempfile
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parent.parent


def check_icons(page, artwork):
    """Compare the checked-in PNGs with the SVG at each directory size."""
    def source(path, mime):
        return "data:image/" + mime + ";base64," + base64.b64encode(path.read_bytes()).decode()

    svg = source(artwork / "icon.svg", "svg+xml")
    for size in (128, 256):
        png = source(artwork / f"icon-{size}x{size}.png", "png")
        difference = page.evaluate("""async ([svg, png, size]) => {
            const canvas = document.createElement('canvas');
            canvas.width = canvas.height = size;
            const ctx = canvas.getContext('2d');
            async function pixels(src) {
                const image = new Image();
                image.src = src;
                await image.decode();
                if (src === png && (image.naturalWidth !== size || image.naturalHeight !== size))
                    throw Error('Wrong icon dimensions');
                ctx.fillStyle = 'white';
                ctx.fillRect(0, 0, size, size);
                ctx.drawImage(image, 0, 0, size, size);
                return ctx.getImageData(0, 0, size, size).data;
            }
            const expected = await pixels(svg), actual = await pixels(png);
            return actual.reduce((sum, value, i) => sum + Math.abs(value - expected[i]), 0)
                / (size * size * 3);
        }""", [svg, png, size])
        # Permit small differences in edge antialiasing between rendering engines.
        assert difference < 2, f"{size}px icon mean channel error {difference:.3f}"
        print(f"[OK] {size}px icon matches SVG, mean channel error {difference:.3f}")


with tempfile.TemporaryDirectory(prefix="lichtbild-layout-") as folder:
    page_path = Path(folder) / "gallery.html"
    subprocess.run(["php", str(ROOT / "tests/review-regressions-test.php"), "--html", str(page_path)], check=True)
    markup = page_path.read_text(encoding="utf-8")
    css = (ROOT / "assets/css/lichtbild.css").read_text(encoding="utf-8")
    page_path.write_text('<!doctype html><meta charset="utf-8"><style>' + css + '</style>' + markup, encoding="utf-8")
    with sync_playwright() as p:
        # Playwright adds --no-sandbox unless told otherwise; the test needs no exemption from it.
        browser = p.chromium.launch(channel="msedge" if os.name == "nt" else None, chromium_sandbox=True)
        page = browser.new_page(viewport={"width": 1000, "height": 800})
        page.route("https://**/*", lambda route: route.abort())
        page.goto(page_path.as_uri(), wait_until="domcontentloaded")
        def geometry():
            return page.locator('.lichtbild-item').first.evaluate("el => ({basis: parseFloat(getComputedStyle(el).flexBasis), height: el.getBoundingClientRect().height})")
        desktop = geometry()
        page.set_viewport_size({"width": 600, "height": 800})
        mobile = geometry()
        assert desktop["basis"] == 700, desktop
        assert mobile["basis"] == 220, mobile
        assert 0 < mobile["height"] < desktop["height"], (desktop, mobile)
        print("[OK] actual gallery CSS: desktop basis 700, mobile basis 220; mobile height decreases")
        # A row already below the mobile height must not be raised to it. The renderer writes the
        # row as an inline custom property on the wrap, so the test changes it there.
        page.locator('[style*="--lichtbild-row"]').first.evaluate(
            "el => el.style.setProperty('--lichtbild-row', '60')"
        )
        small_mobile = geometry()
        page.set_viewport_size({"width": 1000, "height": 800})
        small_desktop = geometry()
        assert small_desktop["basis"] == 120, small_desktop
        assert small_mobile["basis"] == 120, small_mobile
        print("[OK] a 60px row stays 60px on a narrow screen: basis 120 on both")
        # The lightbox info panel lets pointers through to PhotoSwipe; a caption link must not.
        # Built the way lichtbild.js builds it, since this page never opens the lightbox.
        events = page.evaluate("""() => {
            const panel = document.createElement('div');
            panel.className = 'pswp__lichtbild-info';
            panel.innerHTML = '<span class="pswp__lichtbild-title">T</span>'
                + '<span class="pswp__lichtbild-caption">See <a href="#x">this</a> <em>here</em></span>';
            document.body.appendChild(panel);
            const style = (selector) => getComputedStyle(panel.querySelector(selector)).pointerEvents;
            return {panel: getComputedStyle(panel).pointerEvents, title: style('.pswp__lichtbild-title'),
                    text: style('em'), link: style('a')};
        }""")
        assert events == {"panel": "none", "title": "none", "text": "none", "link": "auto"}, events
        print("[OK] lightbox caption: links take pointer events, the rest of the panel passes them on")
        check_icons(page, ROOT / ".wordpress-org")
        browser.close()
