"""Reconcile confirmed automatic content with editable website sources."""
import argparse
import json
import re
import subprocess
import tempfile
from pathlib import Path

from pipeline.files import digest, read, write, write_bytes
from pipeline.mirror import PUBLIC_ASSET, RELEASE, receipts, release_fingerprint, sha


def merge_text(local, base, remote):
    def comparable(text):
        return text.rstrip("\n") if isinstance(text, str) else text

    left, ancestor, right = map(comparable, (local, base, remote))
    if left == right or right == ancestor:
        return local
    if left == ancestor:
        return remote
    if not all(isinstance(item, str) for item in (local, base, remote)):
        raise ValueError("Brak wspólnej wersji źródłowej")
    with tempfile.TemporaryDirectory() as directory:
        paths = [Path(directory) / name for name in ("local", "base", "automatic")]
        for path, text in zip(paths, (local, base, remote)):
            path.write_text(text, encoding="utf-8")
        merged = subprocess.run(["git", "merge-file", "-p", *map(str, paths)],
                                capture_output=True, timeout=15, check=False)
        if merged.returncode:
            raise ValueError("Nachodzące na siebie zmiany treści")
        return merged.stdout.decode("utf-8")


def merge_row(local, base, remote):
    if local == remote or remote == base:
        return local
    if local == base:
        return remote
    if local is None or base is None:
        raise ValueError("Brak wspólnej wersji metadanych")
    output = dict(local)
    for key in base.keys() | remote.keys():
        old, new, current = base.get(key), remote.get(key), local.get(key)
        if new == old or current == new:
            continue
        if current != old:
            raise ValueError("Konflikt metadanych w polu " + key)
        if key in remote:
            output[key] = new
        else:
            output.pop(key, None)
    return output


def reconcile(site, bundles, releases, *, conflicts=None):
    catalog = site / "content/poradnik.json"
    initial = read(catalog)
    rows = {row["slug"]: row for row in initial}
    pending = {}
    seen = set()
    errors = []
    for release in reversed(releases):
        if not RELEASE.fullmatch(release):
            raise ValueError("Nieprawidłowy identyfikator wydania")
        bundle = bundles / release
        source = read(bundle / "source.json")
        manifest = read(bundle / "manifest.json")
        slug = manifest["slug"]
        if not re.fullmatch(r"[a-z0-9]+(?:-[a-z0-9]+)*", slug) or source["catalog"]["slug"] != slug:
            raise ValueError("Niezgodny slug źródeł")
        # Older revisions still supply immutable assets. Use the oldest base that
        # reaches the latest content when several published revisions share a URL.
        if slug not in seen:
            seen.add(slug)
            path = site / f"content/poradnik/{slug}.html"
            local = path.read_text(encoding="utf-8") if path.is_file() else None
            base = source.get("base", {})
            try:
                try:
                    article = merge_text(local, base.get("article"), source["article"])
                    row = merge_row(rows.get(slug), base.get("catalog"), source["catalog"])
                except ValueError:
                    prior = []
                    for earlier in releases[:releases.index(release)]:
                        candidate = read(bundles / earlier / "source.json")
                        if candidate["catalog"]["slug"] == slug:
                            prior.append(candidate)
                    if not prior:
                        raise
                    # A published new article is a valid starting point if it has
                    # never reached the local checkout. Otherwise merge from the
                    # first revision with a recorded base in this sequence.
                    first = prior[0]
                    older_base = first.get("base", {})
                    article = merge_text(local, older_base.get("article"), source["article"])
                    row = merge_row(rows.get(slug), older_base.get("catalog"), source["catalog"])
                if article != local:
                    pending[path] = article.encode("utf-8")
                rows[slug] = row
            except ValueError as error:
                errors.append({"slug": slug, "release": release, "reason": str(error)})
                if conflicts:
                    write(conflicts / release / "automatic.json", source)
                    write(conflicts / release / "local.json", {"article": local, "catalog": rows.get(slug)})
        for relative, hashes in manifest["files"].items():
            if not PUBLIC_ASSET.fullmatch(relative):
                continue
            target = site / "static" / relative
            candidate = bundle / relative
            if sha(candidate) != hashes["after"]:
                raise ValueError("Suma zasobu automatu jest niezgodna")
            if target.is_file() and sha(target) != hashes["after"]:
                errors.append({"release": release, "path": relative, "reason": "Konflikt pliku graficznego"})
                if conflicts:
                    write_bytes(conflicts / release / "automatic" / relative, candidate.read_bytes())
                    write_bytes(conflicts / release / "local" / relative, target.read_bytes())
            elif not target.exists():
                pending[target] = candidate.read_bytes()
    for path, body in pending.items():
        write_bytes(path, body, 0o644)
    result = list(rows.values())
    if initial != result:
        write_bytes(catalog, (json.dumps(result, indent=2, ensure_ascii=False) + "\n").encode(), 0o644)
    return {"updatedFiles": len(pending) + (initial != result), "conflicts": errors}


def deploy_guard(runtime, fingerprint, argv):
    from pipeline.registry import lock
    journal = runtime / "publisher/production"
    with lock(journal / "writer.lock", wait=True):
        if release_fingerprint(receipts(journal)) != fingerprint:
            raise ValueError("Nowa publikacja po synchronizacji. Ponów przygotowanie wdrożenia.")
        return subprocess.run(argv, check=False).returncode


def main():
    parser = argparse.ArgumentParser()
    subcommands = parser.add_subparsers(dest="command", required=True)
    merge = subcommands.add_parser("reconcile")
    merge.add_argument("snapshot", type=Path)
    merge.add_argument("site", type=Path)
    merge.add_argument("--conflicts", type=Path, required=True)
    guard = subcommands.add_parser("deploy-guard")
    guard.add_argument("fingerprint")
    guard.add_argument("rsync", nargs=argparse.REMAINDER)
    options = parser.parse_args()
    if options.command == "reconcile":
        manifest = read(options.snapshot / "MANIFEST.json")
        result = reconcile(options.site, options.snapshot / "releases", manifest["publishedReleases"],
                           conflicts=options.conflicts)
        print(json.dumps(result, ensure_ascii=False))
        return int(bool(result["conflicts"]))
    if len(options.rsync) < 2 or options.rsync[0] != "rsync" or options.rsync[-1] != "/srv/harmon-www/site/":
        raise ValueError("Weryfikacja dotyczy wgrania strony Harmona")
    return deploy_guard(Path("/srv/harmon-visibility/runtime"), options.fingerprint, options.rsync)


if __name__ == "__main__":
    raise SystemExit(main())
