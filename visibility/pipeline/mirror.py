"""Versioned read-only export of the visibility service."""
import argparse
import hashlib
import json
import os
import re
import shutil
import sqlite3
import subprocess
import sys
import tarfile
import tempfile
import time
from contextlib import closing
from datetime import datetime, timezone
from pathlib import Path, PurePosixPath

from pipeline.files import read, write
from pipeline.registry import Registry, lock

ROOT = Path(__file__).resolve().parents[1]
SERVER = "root@167.233.246.116"
REMOTE = "cd /srv/harmon-visibility && python3 -m pipeline.mirror export"
SSH = ("ssh", "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=yes", "-o", "ConnectTimeout=12")
IDENTIFIER = re.compile(r"[0-9]{8}T[0-9]{6}\.[0-9]{6}Z")
RELEASE = re.compile(r"[0-9a-f]{24}")
PUBLIC_ASSET = re.compile(r"assets/visibility/[a-z0-9-]+-[a-f0-9]{12}\.(xml|csv|txt|webp|jpg)")
SECRET = re.compile(rb"-----BEGIN (?:[A-Z]+ )?PRIVATE KEY-----|\"(?:private_key|access_token|refresh_token|client_secret)\"\s*:\s*\"[^\"]+\"")
MAX_EXPORT = 192 * 1024 * 1024


def sha(path):
    checksum = hashlib.sha256()
    with path.open("rb") as stream:
        for block in iter(lambda: stream.read(1024 * 1024), b""):
            checksum.update(block)
    return checksum.hexdigest()


def utcnow():
    return datetime.now(timezone.utc)


def integrity(path, *, replay_wal=False):
    if not path.is_file():
        raise ValueError(f"Brak bazy {path.name}")
    mode = "rw" if replay_wal else "ro"
    with closing(sqlite3.connect(path.resolve().as_uri() + f"?mode={mode}", uri=True)) as db:
        if db.execute("PRAGMA integrity_check").fetchall() != [("ok",)]:
            raise ValueError(f"Niespójna baza {path.name}")


def copy_checked(source, target):
    if source.is_symlink() or not source.is_file():
        raise ValueError(f"Nieoczekiwany plik eksportu {source.name}")
    if source.suffix in (".json", ".md", ".html", ".txt") and SECRET.search(source.read_bytes()):
        raise ValueError(f"Wstrzymano eksport pliku {source.name} z poświadczeniem")
    target.parent.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(source, target)


def copy_group(source, target, suffixes):
    if not source.is_dir():
        return
    for path in sorted(source.rglob("*")):
        subpath = path.relative_to(source)
        if path.suffix in suffixes and not any(part.startswith(".") for part in subpath.parts) and path.is_file():
            copy_checked(path, target / subpath)


def receipts(publisher):
    result = []
    for path in publisher.glob("*/receipt.json"):
        if not RELEASE.fullmatch(path.parent.name):
            continue
        receipt = read(path)
        if receipt["status"] in ("applying", "pending_verification", "rolling_back"):
            raise ValueError("Publikator ma nierozliczone wydanie")
        if receipt["status"] == "published":
            result.append((path.stat().st_mtime_ns, path.parent.name, sha(path), receipt))
    return sorted(result)


def release_fingerprint(items):
    return hashlib.sha256(json.dumps([(item[1], item[2]) for item in items]).encode()).hexdigest()


def make_export(project, target, created):
    runtime = project / "runtime"
    work = runtime / "work"
    published = receipts(runtime / "publisher/production")
    registry = Registry(work / "jobs.sqlite")
    try:
        registry.backup(target / "jobs.sqlite")
        integrity(target / "jobs.sqlite")
        for table in ("jobs", "events", "costs"):
            write(target / (table + ".json"), [dict(row) for row in registry.db.execute(f"SELECT * FROM {table}")])
    finally:
        registry.db.close()
    for group in ("knowledge", "strategy", "content/briefs", "content/drafts"):
        copy_group(project / group, target / group, {".json", ".md", ".html", ".xml"})
    for group in ("daily", "weekly", "pilot", "history", "runs", "operations", "owner", "health", "delivery", "indexnow", "monday", "profiles", "seo"):
        copy_group(work / "reports" / group, target / "reports" / group, {".md", ".json"})
    summary = work / "workspace/harmon-visibility-status.json"
    if summary.is_file():
        copy_checked(summary, target / "reports/recent.json")
    copy_group(runtime / "site-source/content", target / "site-source/content", {".html", ".json", ".md"})
    copy_group(work / "images", target / "images", {".json", ".png", ".webp", ".jpg"})
    manifest_releases = []
    for _, release, _, receipt in published:
        bundle = work / "bundles" / release
        exported = target / "releases" / release
        for name in ("source.json", "manifest.json", "quality.json"):
            copy_checked(bundle / name, exported / name)
        write(exported / "receipt.json", receipt)
        for asset, details in receipt["manifest"]["files"].items():
            if PUBLIC_ASSET.fullmatch(asset):
                copy_checked(bundle / asset, exported / asset)
                if sha(exported / asset) != details["after"]:
                    raise ValueError("Suma zasobu publikacji jest niezgodna")
        manifest_releases.append(release)
    files = {}
    for item in sorted(target.rglob("*")):
        if item.is_file():
            if item.suffix == ".json" and SECRET.search(item.read_bytes()):
                raise ValueError(f"Wstrzymano eksport zapisu {item.name} z poświadczeniem")
            files[item.relative_to(target).as_posix()] = sha(item)
    if not files or sum((target / name).stat().st_size for name in files) > MAX_EXPORT:
        raise ValueError("Brak danych albo eksport przekroczył limit")
    write(target / "MANIFEST.json", {
        "version": 1, "id": created.strftime("%Y%m%dT%H%M%S.%fZ"), "createdAt": created.isoformat(),
        "source": "harmon-visibility", "publishedReleases": manifest_releases,
        "publicationFingerprint": release_fingerprint(published), "files": files,
    })


def export(project):
    runtime = project / "runtime"
    exports = runtime / "exports"
    exports.mkdir(mode=0o700, exist_ok=True)
    with lock(exports / "export.lock", wait=True), tempfile.TemporaryDirectory(dir=exports) as directory:
        snapshot = Path(directory) / "snapshot"
        snapshot.mkdir()
        with lock(runtime / "work/worker.lock") as active:
            if not active:
                raise ValueError("Trwa praca wykonawcy. Eksport można ponowić.")
            with lock(runtime / "publisher/production/writer.lock") as writer:
                if not writer:
                    raise ValueError("Trwa zapis publikatora. Eksport można ponowić.")
                make_export(project, snapshot, utcnow())
        name = read(snapshot / "MANIFEST.json")["id"]
        archive = Path(directory) / "snapshot.tar.gz"
        with tarfile.open(archive, "w:gz", compresslevel=3) as tar:
            for path in sorted(snapshot.rglob("*")):
                if path.is_file():
                    tar.add(path, arcname=path.relative_to(snapshot).as_posix(), recursive=False)
        complete = exports / f"{name}.tar.gz"
        archive.replace(complete)
        for stale in sorted(exports.glob("*.tar.gz"))[:-3]:
            if IDENTIFIER.fullmatch(stale.name.removesuffix(".tar.gz")):
                stale.unlink()
        health = runtime / "work/reports/health/mirror.json"
        now = utcnow()
        from pipeline.registry import WARSAW
        write(health, {"at": now.isoformat(), "summary": f"serwer przygotował eksport {now.astimezone(WARSAW):%d.%m %H:%M}. Odbiór potwierdza lokalny latest.json"})
        if os.geteuid() == 0:
            owner = (runtime / "work/jobs.sqlite").stat()
            os.chown(health, owner.st_uid, owner.st_gid)
        with complete.open("rb") as stream:
            shutil.copyfileobj(stream, sys.stdout.buffer)


def unpack(archive, destination):
    names = set()
    total = 0
    with tarfile.open(archive, "r:gz") as tar:
        for item in tar:
            rel = PurePosixPath(item.name)
            total += item.size
            if (not item.isfile() or not rel.parts or rel.is_absolute() or item.name in names
                    or any(part in ("..", ".") or part.startswith(".") for part in rel.parts)
                    or total > MAX_EXPORT):
                raise ValueError("Nieprawidłowa zawartość eksportu")
            target = destination.joinpath(*rel.parts)
            target.parent.mkdir(parents=True, exist_ok=True)
            with tar.extractfile(item) as source, target.open("xb") as file:
                shutil.copyfileobj(source, file)
            names.add(item.name)
    manifest = read(destination / "MANIFEST.json")
    expected = manifest["files"]
    if (manifest["version"] != 1 or manifest["source"] != "harmon-visibility"
            or not IDENTIFIER.fullmatch(manifest["id"]) or not expected or "jobs.sqlite" not in expected
            or names != {*expected, "MANIFEST.json"}
            or any(sha(destination / name) != checksum for name, checksum in expected.items())):
        raise ValueError("Eksport nie odpowiada manifestowi")
    integrity(destination / "jobs.sqlite")
    return manifest


def pull(local, ssh=SSH, server=SERVER):
    local.mkdir(mode=0o700, parents=True, exist_ok=True)
    with lock(local / "sync.lock") as active:
        if not active:
            return
        for attempt in range(3):
            try:
                with tempfile.TemporaryDirectory(dir=local) as directory:
                    temporary = Path(directory)
                    archive = temporary / "export.tar.gz"
                    with archive.open("wb") as stream:
                        subprocess.run([*ssh, server, REMOTE], stdout=stream, timeout=100, check=True)
                    ready = temporary / "snapshot"
                    ready.mkdir()
                    manifest = unpack(archive, ready)
                    snapshots = local / "snapshots"
                    snapshots.mkdir(exist_ok=True)
                    destination = snapshots / manifest["id"]
                    ready.replace(destination)
                    status = {"status": "ok", "syncedAt": utcnow().isoformat(),
                              "snapshot": str(destination.relative_to(local)), "createdAt": manifest["createdAt"]}
                    write(local / "latest.json", status)
                    write(local / "last-attempt.json", status)
                    for stale in sorted(snapshots.iterdir())[:-4]:
                        if IDENTIFIER.fullmatch(stale.name) and stale.is_dir() and not stale.is_symlink():
                            shutil.rmtree(stale)
                    return status
            except (OSError, ValueError, KeyError, sqlite3.Error, tarfile.TarError, subprocess.SubprocessError) as error:
                write(local / "last-attempt.json", {"status": "error", "at": utcnow().isoformat(),
                                                   "error": str(error), "attempt": attempt + 1})
                if attempt < 2:
                    time.sleep(2 ** attempt)
        raise ValueError("Nie udało się potwierdzić kompletnego eksportu")


def status(local):
    latest = local / "latest.json"
    last = local / "last-attempt.json"
    result = read(latest) if latest.is_file() else {"status": "no_snapshot"}
    if latest.is_file():
        result["ageMinutes"] = round((utcnow() - datetime.fromisoformat(result["createdAt"])).total_seconds() / 60)
    if last.is_file():
        result["lastAttempt"] = read(last)
    return result


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("command", choices=("export", "pull", "status"))
    parser.add_argument("--root", type=Path, default=ROOT)
    parser.add_argument("--local", type=Path)
    args = parser.parse_args()
    os.umask(0o077)
    local = args.local or args.root / "local-mirror"
    if args.command == "export":
        export(args.root)
    elif args.command == "pull":
        print(json.dumps(pull(local), ensure_ascii=False))
    else:
        print(json.dumps(status(local), ensure_ascii=False))


if __name__ == "__main__":
    main()
