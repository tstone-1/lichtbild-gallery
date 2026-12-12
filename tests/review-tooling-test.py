"""Offline packaging and pre-push checks: uv run python tests/review-tooling-test.py.

All Git commits are disposable fixtures outside the checkout. No push or network is used.
Requires Git, Bash, PHP, zip and unzip, as does the release builder.
"""
from pathlib import Path
import os
import re
import shutil
import subprocess
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parent.parent
BASH = shutil.which("bash")
assert BASH, "Bash is required"
if os.name == "nt":
    # Native Windows sort/find have different arguments; use Bash's own utilities.
    bash_bin = Path(BASH).parent
    os.environ["PATH"] = str(bash_bin) + os.pathsep + os.environ["PATH"]


def run(args, cwd, *, env=None, input=None, success=True):
    result = subprocess.run(args, cwd=cwd, env=env,
                            input=input.encode() if input is not None else None, capture_output=True)
    result.stdout = result.stdout.decode("utf-8", errors="replace")
    result.stderr = result.stderr.decode("utf-8", errors="replace")
    if success and result.returncode:
        raise AssertionError(f"{args}: {result.stdout}\n{result.stderr}")
    return result


def git(folder, *args):
    return run(["git", *args], folder).stdout.strip()


def init(folder):
    folder.mkdir()
    git(folder, "init", "--initial-branch=main")
    git(folder, "config", "core.autocrlf", "false")
    git(folder, "config", "core.hooksPath", str(folder / "no-hooks"))
    git(folder, "config", "commit.gpgsign", "false")
    git(folder, "config", "user.name", "Fixture")
    git(folder, "config", "user.email", "fixture@example.test")


def commit(folder, message="Fixture"):
    git(folder, "add", ".")
    git(folder, "commit", "--quiet", "--allow-empty", "-m", message)
    return git(folder, "rev-parse", "HEAD")


with tempfile.TemporaryDirectory(prefix="lichtbild-tooling-") as scratch:
    base = Path(scratch)
    repo = base / "hook"
    init(repo)
    home = base / "home"
    policy = home / "agent-memory/bin/audit-agent-memory.ps1"
    policy.parent.mkdir(parents=True)
    # Shaped like the shared policy: .NET regexes, a word-boundary entry among them, and a
    # second list for commit messages anchored to the start of a trailer line.
    policy.write_text(
        "$ForbiddenPatterns = @(\n    'PRIVATE_FIXTURE_MARKER',\n    '\\bBOUNDED\\s?TOKEN\\b',\n"
        "    'corp-fixture\\.test'\n)\n"
        "$ForbiddenCommitMessagePatterns = @(\n    '^[ \\t]*Fixture-Agent:.*\\b(robot)\\b'\n)\n"
        "$AllowedFiles = @(\n    'allowed.txt'\n)\n", encoding="utf-8")
    env = dict(os.environ, HOME=str(home), USERPROFILE=str(home), SKIP_AGENT_MEMORY_AUDIT="0")
    (repo / "safe.txt").write_text("safe\n", encoding="utf-8")
    clean = commit(repo)
    zeros = "0" * 40

    def hook(oid, remote, expected, label, ref="refs/heads/test"):
        result = run([BASH, str(ROOT / ".githooks/pre-push")], repo, env=env,
                     input=f"{ref} {oid} {ref} {remote}\n", success=False)
        assert (result.returncode == 0) == expected, (label, result.stdout, result.stderr)
        for value in ("PRIVATE_FIXTURE_MARKER", "BOUNDED TOKEN", "robot", "corp-fixture"):
            assert value not in result.stdout + result.stderr, ("hook leaked a value", label)
        print("[OK] " + label, flush=True)
        return result

    hook(clean, zeros, True, "new clean ref passes")
    (repo / "secret.txt").write_text("PRIVATE_FIXTURE_MARKER\n", encoding="utf-8")
    forbidden = commit(repo)
    (repo / "secret.txt").write_text("safe now\n", encoding="utf-8")
    hook(forbidden, clean, False, "worktree cleanup cannot hide an outgoing secret")
    repaired = commit(repo)
    hook(repaired, clean, False, "a later repair cannot hide an earlier outgoing commit")
    git(repo, "switch", "--detach", clean)
    hook(forbidden, clean, False, "pushing another ref scans that ref")
    hook(zeros, forbidden, True, "ref deletion publishes no objects")
    hook(clean, "f" * 40, False, "unavailable remote object fails closed")
    (repo / "allowed.txt").write_text("PRIVATE_FIXTURE_MARKER\n", encoding="utf-8")
    allowed = commit(repo)
    hook(allowed, clean, True, "shared policy file exception is honored")
    # `\b` and `\s` mean nothing to POSIX ERE, so under `git grep -E` this entry never matched.
    (repo / "bounded.txt").write_text("a BOUNDED TOKEN here\n", encoding="utf-8")
    bounded = commit(repo)
    hook(bounded, allowed, False, "a word-boundary pattern blocks its token")
    git(repo, "switch", "--detach", allowed)
    (repo / "bounded.txt").write_text("UNBOUNDED TOKENS here\n", encoding="utf-8")
    near_miss = commit(repo)
    hook(near_miss, allowed, True, "the word boundary still lets a longer word through")
    trailer = commit(repo, "Fixture\n\nFixture-Agent: a robot <robot@example.test>\n")
    hook(trailer, near_miss, False, "a forbidden trailer in a commit message blocks the push")
    hook(trailer, zeros, False, "a new ref carrying a trailer commit is blocked")
    prose = commit(repo, "Fixture\n\nThe Fixture-Agent: robot line belongs in prose only here.\n")
    hook(prose, trailer, True, "the trailer pattern is anchored to the start of a line")
    # A policy whose message list this hook cannot read must not pass as a tree-only scan.
    saved = policy.read_text(encoding="utf-8")
    policy.write_text(saved.replace("$ForbiddenCommitMessagePatterns", "$Renamed"), encoding="utf-8")
    hook(prose, trailer, False, "an unreadable message policy fails closed")
    policy.write_text(saved, encoding="utf-8")

    # Identities are headers, not tree content: a commit from a clone with no repo-local
    # identity carries the machine's default address in an otherwise clean commit.
    def commit_as(name, email, *, committer=None, message="Fixture"):
        who = {"GIT_AUTHOR_NAME": name, "GIT_AUTHOR_EMAIL": email,
               "GIT_COMMITTER_NAME": (committer or (name, email))[0],
               "GIT_COMMITTER_EMAIL": (committer or (name, email))[1]}
        run(["git", "commit", "--quiet", "--allow-empty", "-m", message], repo, env=dict(os.environ, **who))
        return git(repo, "rev-parse", "HEAD")

    authored = commit_as("Dev", "dev@corp-fixture.test")
    result = hook(authored, prose, False, "a commit authored with a forbidden address is blocked")
    assert authored in result.stdout, ("the refused commit is named", result.stdout)
    git(repo, "switch", "--detach", prose)
    committed = commit_as("Dev", "dev@example.test", committer=("Dev", "dev@corp-fixture.test"))
    result = hook(committed, prose, False, "a forbidden committer address is blocked")
    assert committed in result.stdout, ("the refused commit is named", result.stdout)
    git(repo, "switch", "--detach", prose)
    named = commit_as("PRIVATE_FIXTURE_MARKER", "dev@example.test")
    hook(named, prose, False, "a forbidden author name is blocked")
    git(repo, "switch", "--detach", prose)
    hook(commit_as("Dev", "dev@example.test"), prose, True, "a clean author and committer pass")
    # A history of its own, so a new ref's full scan meets no earlier fixture.
    git(repo, "switch", "--quiet", "--orphan", "fresh")
    commit_as("Dev", "dev@example.test")
    tip = commit_as("Dev", "dev@example.test")
    hook(tip, zeros, True, "a clean full history passes as a new ref")

    # An annotated tag is its own object: its tagger and message are published with it.
    def tag(name, message, tagger=("Fixture", "fixture@example.test")):
        run(["git", "tag", "-a", name, "-m", message, tip], repo,
            env=dict(os.environ, GIT_COMMITTER_NAME=tagger[0], GIT_COMMITTER_EMAIL=tagger[1]))
        return git(repo, "rev-parse", f"refs/tags/{name}")

    clean_tag = tag("v-clean", "Release")
    hook(clean_tag, zeros, True, "a clean annotated tag passes", ref="refs/tags/v-clean")
    tagged_by = tag("v-tagger", "Release", tagger=("Dev", "dev@corp-fixture.test"))
    result = hook(tagged_by, zeros, False, "a forbidden tagger is blocked", ref="refs/tags/v-tagger")
    assert tagged_by in result.stdout, ("the refused tag is named", result.stdout)
    worded = tag("v-message", "Release\n\nBuilt for PRIVATE_FIXTURE_MARKER.\n")
    result = hook(worded, zeros, False, "forbidden content in a tag message is blocked",
                  ref="refs/tags/v-message")
    assert worded in result.stdout, ("the refused tag is named", result.stdout)
    trailered = tag("v-trailer", "Release\n\nFixture-Agent: a robot\n")
    hook(trailered, zeros, False, "a forbidden trailer in a tag message is blocked", ref="refs/tags/v-trailer")
    run(["git", "tag", "-a", "v-nested", "-m", "Wrapper", tagged_by], repo)
    nested = git(repo, "rev-parse", "refs/tags/v-nested")
    result = hook(nested, zeros, False, "a tag of a forbidden tag is blocked", ref="refs/tags/v-nested")
    assert tagged_by in result.stdout, ("the inner tag is named", result.stdout)

    package = base / "package"
    init(package)
    paths = git(ROOT, "ls-files", "-z").split("\0")
    for name in filter(None, paths):
        source = ROOT / name
        if source.is_file():
            target = package / name
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(source.read_bytes())
    commit(package)

    def build(expected, label):
        result = run([BASH, "tools/build-zip.sh"], package, success=False)
        assert (result.returncode == 0) == expected, (label, result.stdout, result.stderr)
        print("[OK] " + label, flush=True)
        return result

    build(True, "current candidate builds from its committed fixture")
    archive, = (package / "build").glob("*.zip")
    with zipfile.ZipFile(archive) as bundle:
        names = bundle.namelist()
        assert not any("/.githooks/" in name for name in names), names
        packaged = bundle.read("lichtbild-gallery/lichtbild-gallery.php")
    print("[OK] archive excludes development hooks", flush=True)
    # A fresh tracked asset must ship automatically, even with spaces. A matching
    # development file must stay out. Compare the entire ZIP to the independent rule.
    (package / "assets/new tile.css").write_text("/* fixture */")
    (package / "assets/omit.tsv").write_text("excluded")
    commit(package)
    build(True, "new assets and wildcard exclusions")
    paths = git(package, "ls-files", "-z").split("\0")
    expected = {"lichtbild-gallery/" + p for p in paths if (
        p in {"LICENSE", "readme.txt", "lichtbild-gallery.php", "uninstall.php", "languages/lichtbild-gallery.pot"}
        or p.startswith(("assets/", "includes/", "blocks/")) and not p.endswith(".tsv")
    )}
    with zipfile.ZipFile(archive) as bundle:
        assert sorted(n for n in bundle.namelist() if not n.endswith("/")) == sorted(expected)
    manifest = run([BASH, "tools/package-files.sh", "worktree"], package)
    assert sorted("lichtbild-gallery/" + p for p in manifest.stdout.splitlines()) == sorted(expected)
    print("[OK] worktree and ZIP match the independent expected set")
    bootstrap = package / "lichtbild-gallery.php"
    original = bootstrap.read_bytes()
    bootstrap.write_bytes(original + b"\n// assets/js/missing-worktree.js\n")
    (package / ".distignore").write_text("includes\n", encoding="utf-8")
    build(True, "worktree references and exclusions cannot change HEAD validation")
    with zipfile.ZipFile(archive) as bundle:
        assert bundle.read("lichtbild-gallery/lichtbild-gallery.php") == packaged
    bootstrap.write_bytes(original + b"\n// assets/js/missing-committed.js\n")
    (package / ".distignore").write_bytes((ROOT / ".distignore").read_bytes())
    commit(package)
    bootstrap.write_bytes(original)
    result = build(False, "a working-tree repair cannot conceal a missing committed asset")
    assert "enqueued but absent: assets/js/missing-committed.js" in result.stdout
    inconsistent, count = re.subn(rb"(define\( 'LICHTBILD_VERSION', ')[^']+", rb"\g<1>0.0.1", original)
    assert count == 1
    bootstrap.write_bytes(inconsistent)
    commit(package)
    bootstrap.write_bytes(original)
    result = build(False, "a working-tree repair cannot conceal inconsistent committed versions")
    assert "version disagreement" in result.stdout
    print("[OK] all packaging and outgoing-history checks passed", flush=True)
