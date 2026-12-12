"""Run the actual fixture and URL queries on a synthetic, in-memory site."""
import contextlib
import io
import json
from pathlib import Path
import runpy
import shutil
import sqlite3
import subprocess
import sys
import tempfile
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]


class Database:
    """Adapt only the driver API and placeholders. SQLite executes the real filters."""

    def __init__(self):
        self.db = sqlite3.connect(":memory:")
        self.db.executescript("""
            CREATE TABLE wp_posts(ID, post_type, post_title, post_status, post_name, post_password, post_excerpt, post_content);
            CREATE TABLE wp_postmeta(post_id, meta_key, meta_value);
            CREATE TABLE wp_terms(term_id, slug, name);
            CREATE TABLE wp_term_taxonomy(term_taxonomy_id, term_id, taxonomy);
            CREATE TABLE wp_term_relationships(object_id, term_taxonomy_id);
            CREATE TABLE wp_options(option_name, option_value);
            INSERT INTO wp_options VALUES ('siteurl','https://example.invalid'),('lichtbild_schema_version','1');
            INSERT INTO wp_posts VALUES
                (1,'envira','Gallery','publish','gallery','','',''),
                (2,'envira_album','Album','publish','album','','',''),
                (3,'attachment','Image','inherit','image','','',''),
                (4,'post','','publish','short','','','[envira-gallery id="1"]'),
                (5,'page','','publish','block','','','<!-- wp:lichtbild/gallery {"id":1} /-->'),
                (6,'post','','publish','both','','','[lichtbild-album id="2"] <!-- wp:lichtbild/album {"id":2} /-->'),
                (7,'page','','publish','album-block','','','<!-- wp:lichtbild/album {"id":2} /-->');
            INSERT INTO wp_postmeta VALUES (1,'_eg_gallery_data','fixture'),(2,'_eg_album_data','fixture');
            INSERT INTO wp_terms VALUES (1,'example','Example');
            INSERT INTO wp_term_taxonomy VALUES (1,1,'envira-tag');
            INSERT INTO wp_term_relationships VALUES (3,1);
        """)

    def connect(self, **kwargs):
        assert kwargs["host"] == "example.invalid"
        return self

    def cursor(self):
        return self

    def execute(self, query, params=()):
        self.rows = self.db.execute(query.replace("%s", "?"), params)

    def fetchone(self):
        return self.rows.fetchone()

    def fetchall(self):
        return self.rows.fetchall()

    def close(self):
        pass

    @staticmethod
    def loads(value, **kwargs):
        assert value == b"fixture"
        return {"gallery": {3: {}}}


with tempfile.TemporaryDirectory() as folder:
    root = Path(folder)
    (root / "tests").mkdir()
    (root / "tools").mkdir()
    config = dict(host="example.invalid", DB_USER="", DB_PASSWORD="", DB_NAME="", PREFIX="wp_")
    (root / "tests/.db.json").write_text(json.dumps(config))
    fixture = root / "tests/fixture.json"
    db = Database()

    def execute(path):
        dest = root / path
        shutil.copyfile(ROOT / path, dest)
        with patch.dict(sys.modules, pymysql=db, phpserialize=db), contextlib.redirect_stdout(io.StringIO()) as output:
            runpy.run_path(str(dest), run_name="__main__")
        return output.getvalue().splitlines()

    execute("tests/export-fixture.py")
    baseline = fixture.read_bytes()
    data = json.loads(baseline)
    assert len(data["galleries"]) == len(data["albums"]) == 1
    assert data["attachments"]["3"]["tags"][0]["slug"] == "example"
    db.db.executescript("""
        UPDATE wp_posts SET post_type='lichtbild_gallery' WHERE ID=1;
        UPDATE wp_posts SET post_type='lichtbild_album' WHERE ID=2;
        UPDATE wp_term_taxonomy SET taxonomy='lichtbild_tag';
        UPDATE wp_options SET option_value='2' WHERE option_name='lichtbild_schema_version';
    """)
    execute("tests/export-fixture.py")
    assert fixture.read_bytes() == baseline
    print("[OK] legacy and migrated exports match including tags")
    urls = execute("tools/live-urls.py")
    for slug in ("short", "block", "both", "album-block"):
        assert urls.count(f"https://example.invalid/{slug}/") == 1
    print("[OK] shortcode, gallery block, album block and mixed posts counted once")
    db.db.execute("DELETE FROM wp_postmeta")
    try:
        execute("tests/export-fixture.py")
    except SystemExit as error:
        assert "no legacy gallery images" in str(error)
    else:
        raise AssertionError("empty export succeeded")
    assert fixture.read_bytes() == baseline
    print("[OK] empty export preserves previous fixture")

with tempfile.TemporaryDirectory() as work:
    shutil.copy(ROOT / ".gitignore", work)
    subprocess.run(["git", "init", "-q", "-b", "main"], cwd=work, check=True)
    protected = ["tests/.db.json", "tools/deploy.env", "tests/fixture.json"]
    protected += [p + ".bak" for p in protected]
    protected.append("tests/fixture.json.staged")
    result = subprocess.run(
        ["git", "-c", "core.excludesFile=/dev/null", "check-ignore", "--", *protected, "tests/export-fixture.py"],
        cwd=work, capture_output=True, text=True, check=True,
    )
    assert result.stdout.splitlines() == protected
    print("[OK] private inputs, backups and staged fixtures ignored, exporter trackable")
