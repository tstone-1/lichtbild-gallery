"""Run with uv run python tests/wordpress-test.py. Requires WP-CLI, PHP and MariaDB."""
from contextlib import contextmanager
import argparse
import os
import shutil
from pathlib import Path
import secrets
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]


@contextmanager
def site(work):
    """Use a private socket, fresh core and synthetic content. Never reuse an installed site."""
    data = work / "db"
    socket = work / "mysql.sock"
    web = work / "wordpress"
    web.mkdir()
    env = dict(os.environ, LICHTBILD_TEST_SITE=str(web))

    def run(*cmd, **kwargs):
        return subprocess.run(cmd, cwd=web, env=env, check=True, timeout=120, **kwargs)

    run("mariadb-install-db", "--no-defaults", f"--datadir={data}",
        "--auth-root-authentication-method=normal", stdout=subprocess.DEVNULL)
    db = subprocess.Popen(["mariadbd", "--no-defaults", f"--datadir={data}", "--skip-networking",
                           f"--socket={socket}", f"--pid-file={work}/db.pid", f"--log-error={work}/db.log"], cwd=work)
    try:
        for _ in range(150):
            if db.poll() is not None:
                raise RuntimeError((work / "db.log").read_text())
            if socket.exists() and not subprocess.call(
                ["mariadb-admin", "--no-defaults", f"--socket={socket}", "-uroot", "ping"],
                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
            ):
                break
            time.sleep(0.1)
        else:
            raise TimeoutError("MariaDB startup")
        run("mariadb", "--no-defaults", f"--socket={socket}", "-uroot", "-e", "CREATE DATABASE gallery")

        def wp(*args, **kwargs):
            run("php", "-d", "memory_limit=512M", shutil.which("wp"), f"--path={web}", "--quiet", *args, **kwargs)

        wp("core", "download", "--version=7.1.5")
        wp("config", "create", "--dbname=gallery", "--dbuser=root", f"--dbhost=localhost:{socket}",
           "--skip-check", "--skip-salts", "--extra-php",
           input=b"define('WP_ENVIRONMENT_TYPE','local'); define('DISABLE_WP_CRON',true); define('WP_HTTP_BLOCK_EXTERNAL',true);")
        password = secrets.token_urlsafe(24)
        wp("core", "install", "--url=http://127.0.0.1", "--title=Gallery", "--admin_user=editor",
           "--admin_email=editor@example.test", "--skip-email", "--prompt=admin_password",
           input=password.encode() + b"\n")
        plugin = web / "wp-content/plugins/lichtbild-gallery"
        plugin.mkdir()
        shutil.copy(ROOT / "lichtbild-gallery.php", plugin)
        for name in ("includes", "assets", "languages", "blocks"):
            (plugin / name).symlink_to(ROOT / name)
        yield web, wp, password
    finally:
        db.terminate()
        try:
            db.wait(timeout=10)
        except subprocess.TimeoutExpired:
            db.kill()
            db.wait()


def recovery(web, wp):
    mu = web / "wp-content/mu-plugins"
    mu.mkdir(exist_ok=True)
    fault = mu / "reject-schema.php"
    fault.write_text("<?php add_filter('pre_update_option_lichtbild_schema_version', '__return_false');")
    wp("plugin", "activate", "lichtbild-gallery")
    for phase in ("failed", "retry", "interrupt", "recover", "save", "rollback", "repeat", "verify"):
        if phase == "retry":
            fault.unlink()
        wp("eval-file", str(ROOT / "tests/wordpress-recovery.php"), phase, "--user=editor")
        # A premature exit(0) must fail too. Only the last statement acknowledges this request.
        if (web / "completed").read_text() != phase:
            raise RuntimeError(f"Incomplete request: {phase}")
        print(f"[OK] {phase}", flush=True)


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--browser", action="store_true")
    args = parser.parse_args()
    with tempfile.TemporaryDirectory(prefix="gallery-", dir="/tmp") as tmp, site(Path(tmp).resolve()) as (web, wp, password):
        recovery(web, wp)

        if args.browser:
            from wordpress_browser import exercise
            exercise(web, wp, password)
