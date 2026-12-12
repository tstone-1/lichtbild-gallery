"""Browser phase of wordpress-test.py. Only the temporary site is reachable."""
import json
from pathlib import Path
import socket
import subprocess
import time

from playwright.sync_api import expect, sync_playwright


def exercise(web, wp, password):
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        address = "127.0.0.1:" + str(sock.getsockname()[1])
    url = "http://" + address
    for option in ("home", "siteurl"):
        wp("option", "update", option, url)
    wp("eval-file", str(Path(__file__).with_name("wordpress-browser.php")), "--user=editor")
    fixture = json.loads((web / "fixture.json").read_text())
    server = subprocess.Popen(["php", "-S", address], cwd=web, stderr=subprocess.DEVNULL)
    try:
        for _ in range(50):
            if server.poll() is not None:
                raise RuntimeError("Server exited")
            with socket.socket() as client:
                if client.connect_ex(("127.0.0.1", int(address.split(":")[1]))) == 0:
                    break
            time.sleep(0.1)
        else:
            raise TimeoutError("PHP startup")
        with sync_playwright() as p:
            browser = p.chromium.launch(chromium_sandbox=True)
            page = browser.new_page(reduced_motion="reduce")
            page.set_default_timeout(10000)
            page.route("**/*", lambda route: route.continue_() if route.request.url.startswith(url + "/") else route.abort())
            check_grids(page, url, fixture)
            check_converter(page, url, password, fixture["id"])
            browser.close()
    finally:
        server.terminate()
        server.wait(timeout=10)


def check_grids(page, url, fixture):
    requests = []
    page.on("request", lambda r: requests.append(r.url) if "admin-ajax.php" in r.url else None)
    page.goto(f"{url}/?p={fixture['post']}")
    links = page.locator("a.lichtbild-link")
    expect(links).to_have_count(2)
    viewer = page.locator(".pswp")
    fragment = f"#lichtbild-{fixture['id']}-i{fixture['image']}"

    def check_slide():
        expect(viewer).to_have_count(1)
        expect(viewer.locator(".pswp__lichtbild-title")).to_have_text("It\u2019s a test")
        expect(viewer.locator(".pswp__lichtbild-caption")).to_have_text("<em> and real")
        expect(viewer.locator(".pswp__lichtbild-caption em")).to_have_text("real")
        expect(viewer.locator('img[alt="Black & white"]').first).to_be_visible()
        assert page.url.endswith(fragment)

    for index in (0, 1):
        links.nth(index).click()
        check_slide()
        page.keyboard.press("Escape")
        expect(viewer).to_have_count(0)
        assert not page.url.endswith(fragment)
    assert not requests, requests
    links.first.click()
    check_slide()
    with page.expect_response("**/admin-ajax.php?action=lichtbild_items*") as response:
        page.reload()
    payload = response.value.json()
    assert payload["success"] and payload["data"]["items"][0]["id"] == fixture["image"]
    check_slide()
    assert len(requests) == 1, requests
    print("[OK] two grids, one viewer, one deep-link request and consistent slide content")


def check_converter(page, url, password, gallery):
    page.goto(url + "/wp-login.php")
    page.locator("#user_login").fill("editor")
    page.locator("#user_pass").fill(password)
    page.locator("#wp-submit").click()
    page.wait_for_url("**/wp-admin/")
    page.goto(url + "/wp-admin/post-new.php")
    page.wait_for_function("() => window.wp?.blocks?.getBlockType('lichtbild/gallery')")
    for kind in ("gallery", "album"):
        tag = "lichtbild-" + kind
        for attrs in (f'id="{gallery}"', 'slug="2024"', f'id="{gallery}" page="2"'):
            source = f"[{tag} {attrs}]"
            result = page.evaluate("""source => {
                // WordPress 7.1 requires paragraph or line boundaries on both sides.
                const blocks = wp.blocks.rawHandler({HTML: '<p>' + source + '</p>'});
                return {names: blocks.map(b => b.name), id: blocks[0]?.attributes.id,
                        saved: wp.blocks.serialize(blocks)};
            }""", source)
            if attrs == f'id="{gallery}"':
                assert result["names"] == ["lichtbild/" + kind] and result["id"] == gallery, result
            else:
                assert "lichtbild/" + kind not in result["names"] and source in result["saved"], result
    print("[OK] WordPress converts IDs and preserves slugs and pages for both block types")
