#!/usr/bin/env python3
"""Recreate running PIM containers with bounded logs, preserving their exact images.

Run on the Docker host. The default is a read-only plan. --apply requires a
root-only backup directory; inspect snapshots contain environment secrets.
No images are pulled/built and no named or anonymous volumes are deleted.
"""

import argparse
import copy
import gzip
import http.client
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import tarfile
import time
from urllib.parse import quote


class Docker(http.client.HTTPConnection):
    def __init__(self):
        super().__init__("localhost", timeout=90)

    def connect(self):
        self.sock = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        self.sock.connect("/var/run/docker.sock")


def api(method, path, body=None):
    conn = Docker()
    conn.request(method, "/v1.47" + path,
                 body=json.dumps(body) if body is not None else None,
                 headers={"Content-Type": "application/json"})
    response = conn.getresponse()
    data = response.read()
    conn.close()
    if response.status >= 300:
        raise RuntimeError(f"Docker {method} {path}: HTTP {response.status}")
    return json.loads(data) if data else None


def save_private(path, value):
    # Snapshots include credentials. Set permissions before writing content.
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as output:
        json.dump(value, output)


def bounded(config):
    if config.get("Type") != "json-file":
        return False
    options = config.get("Config", {})
    match = re.fullmatch(r"(\d+)([kmg]?)", options.get("max-size", ""), re.I)
    if not match:
        return False
    size = int(match[1]) * 1024 ** ("kmg".find(match[2].lower()) + 1 if match[2] else 0)
    return 0 < size <= 10 * 1024**2 and 0 < int(options.get("max-file", "0")) <= 3


def wait_healthy(container_id, had_healthcheck):
    deadline = time.monotonic() + 120
    while time.monotonic() < deadline:
        state = api("GET", f"/containers/{container_id}/json")["State"]
        if state["Running"]:
            if not had_healthcheck or state.get("Health", {}).get("Status") == "healthy":
                return
        elif not state.get("Restarting"):
            raise RuntimeError("Replacement container exited")
        time.sleep(2)
    raise RuntimeError("Replacement container did not become healthy")


def recover_image(original, backup_dir):
    """Some legacy running containers have lost their image catalog entry.

    Docker export excludes mounted volume contents. Preserve the current
    root filesystem instead of replacing it with a newer/different image.
    The create payload below restores the complete original runtime config.
    """
    name = original["Name"].lstrip("/")
    print("RECOVER IMAGE", name, "from current root filesystem; volumes excluded", flush=True)
    exporter = subprocess.Popen(["docker", "export", original["Id"]], stdout=subprocess.PIPE)
    importer = subprocess.Popen(["docker", "import", "-", "pim-logfix/" + name + ":preserved"],
                                stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=False)
    try:
        with tarfile.open(fileobj=exporter.stdout, mode="r|") as src, \
                tarfile.open(fileobj=importer.stdin, mode="w|") as dst:
            for member in src:
                path = member.name.removeprefix("./").lstrip("/")
                if path.startswith("var/log/pgbackrest/") and not member.isdir():
                    continue
                dst.addfile(member, src.extractfile(member) if member.isfile() else None)
        importer.stdin.close()
        image_id = importer.stdout.read().decode().strip()
        if exporter.wait() or importer.wait() or not re.fullmatch(r"sha256:[0-9a-f]{64}", image_id):
            raise RuntimeError("Root filesystem image recovery failed")
    except Exception:
        exporter.kill()
        importer.kill()
        raise
    save_private(backup_dir / (name + ".recovered-image.json"),
                 {"original": original["Image"], "preserved": image_id})
    return image_id


def recreate(original, backup_dir, tune_backups):
    name = original["Name"].lstrip("/")
    old_id = original["Id"]
    # Verify the original image is available before interrupting the service.
    image_id = original["Image"]
    try:
        api("GET", f"/images/{image_id}/json")
    except RuntimeError as error:
        if "HTTP 404" not in str(error):
            raise
        image_id = recover_image(original, backup_dir)
    if original["State"].get("Health", {}).get("Status") == "unhealthy":
        raise RuntimeError(f"{name} is already unhealthy; diagnose it before recreation")
    cfg = copy.deepcopy(original["Config"])
    cfg["Image"] = image_id  # immutable digest; tags may have moved
    cfg.pop("Hostname", None)
    host = copy.deepcopy(original["HostConfig"])
    host.pop("ContainerIDFile", None)
    host["LogConfig"] = {"Type": "json-file", "Config": {"max-size": "10m", "max-file": "3"}}
    endpoints = {}
    for network, endpoint in original["NetworkSettings"]["Networks"].items():
        if endpoint.get("IPAMConfig"):
            raise RuntimeError(f"{name} has static IPAM; requires a separate migration")
        endpoints[network] = {"Aliases": [alias for alias in endpoint.get("Aliases") or []
                                          if alias not in (old_id, old_id[:12])]}
    cfg["HostConfig"] = host
    cfg["NetworkingConfig"] = {"EndpointsConfig": endpoints}

    pg_config = None
    if tune_backups and original["Config"].get("Labels", {}).get("com.docker.compose.service") == "database":
        pg_config = backup_dir / (name + ".pgbackrest.conf")
        subprocess.run(["docker", "cp", name + ":/etc/pgbackrest/pgbackrest.conf", str(pg_config)], check=True)
        before = pg_config.read_text()
        tuned = re.sub(r"(?m)^log-level-file=.*$", "log-level-file=warn", before)
        if re.search(r"(?m)^repo1-bundle=", tuned):
            tuned = re.sub(r"(?m)^repo1-bundle=.*$", "repo1-bundle=y", tuned)
        else:
            tuned = tuned.replace("repo1-retention-full=4", "repo1-retention-full=4\nrepo1-bundle=y", 1)
        if tuned == before or "repo1-bundle=y" not in tuned:
            raise RuntimeError("Unexpected pgBackRest configuration")
        pg_config = backup_dir / (name + ".pgbackrest.conf.tuned")
        pg_config.write_text(re.sub(r"\n{3,}", "\n\n", tuned))
        os.chmod(pg_config, 0o644)

    save_private(backup_dir / (name + ".before.json"), original)
    new_id = None
    renamed = False
    stopped = False
    print("RECREATE", name, flush=True)
    try:
        api("POST", f"/containers/{old_id}/stop?t=60")
        stopped = True
        api("POST", f"/containers/{old_id}/update", {"RestartPolicy": {"Name": "no"}})
        api("POST", f"/containers/{old_id}/rename?name={quote(name + '-logfix-old')}")
        renamed = True
        new_id = api("POST", f"/containers/create?name={quote(name)}", cfg)["Id"]
        if pg_config:
            subprocess.run(["docker", "cp", str(pg_config), name + ":/etc/pgbackrest/pgbackrest.conf"], check=True)
        api("POST", f"/containers/{new_id}/start")
        wait_healthy(new_id, "Health" in original["State"])
        actual = api("GET", f"/containers/{new_id}/json")
        assert actual["Image"] == image_id, "Image changed"
        for key in ("Env", "Cmd", "Entrypoint", "Healthcheck", "User", "WorkingDir", "Labels"):
            assert actual["Config"].get(key) == original["Config"].get(key), f"Config changed: {key}"
        mounts = lambda c: sorted((m["Type"], m.get("Name", m["Source"]), m["Destination"], m["RW"]) for m in c["Mounts"])
        assert mounts(actual) == mounts(original), "Persistent mounts changed"
        for key in ("Memory", "NanoCpus", "RestartPolicy", "Binds", "PortBindings"):
            assert actual["HostConfig"].get(key) == original["HostConfig"].get(key), f"Host config changed: {key}"
        assert bounded(actual["HostConfig"]["LogConfig"]), "Log rotation missing"
        # Keep diagnostics before removing the old writable layer and log file.
        log = Path(original.get("LogPath") or "/nonexistent")
        if log.is_file() and log.stat().st_size:
            archive = backup_dir / (name + ".before.log.gz")
            with log.open("rb") as src, gzip.open(archive, "wb", compresslevel=1) as dst:
                shutil.copyfileobj(src, dst)
            with gzip.open(archive, "rb") as src:
                while src.read(1024 * 1024):
                    pass
        save_private(backup_dir / (name + ".after.json"), actual)
        api("DELETE", f"/containers/{old_id}")  # deliberately no v=true
        print("HEALTHY", name, "preserved runtime, environment, volumes and limits; logs capped", flush=True)
    except Exception:
        if new_id:
            api("DELETE", f"/containers/{new_id}?force=true")
        if renamed:
            api("POST", f"/containers/{old_id}/rename?name={quote(name)}")
        if stopped:
            api("POST", f"/containers/{old_id}/update", {"RestartPolicy": original["HostConfig"]["RestartPolicy"]})
            api("POST", f"/containers/{old_id}/start")
            wait_healthy(old_id, "Health" in original["State"])
        raise


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--apply", action="store_true")
    parser.add_argument("--backup-dir", type=Path)
    parser.add_argument("--tune-backups", action="store_true", help="Bundle small backup files and reduce pgBackRest file log verbosity")
    parser.add_argument("containers", nargs="*")
    args = parser.parse_args()
    if args.apply and not args.backup_dir:
        parser.error("--apply requires --backup-dir")
    if args.apply:
        args.backup_dir.mkdir(parents=True, exist_ok=True, mode=0o700)
        os.chmod(args.backup_dir, 0o700)
    running = api("GET", "/containers/json")
    containers = []
    for row in running:
        c = api("GET", f"/containers/{row['Id']}/json")
        name = c["Name"].lstrip("/")
        project = c["Config"].get("Labels", {}).get("com.docker.compose.project", "")
        if args.containers and name not in args.containers:
            continue
        if not args.containers and not (project.startswith("pim") or project == "harmon-www"):
            continue
        if not bounded(c["HostConfig"].get("LogConfig", {})):
            containers.append(c)
    if args.containers:
        running_names = {name.lstrip("/") for row in running for name in row["Names"]}
        missing = set(args.containers) - running_names
        if missing:
            parser.error("Requested containers are not running: " + ", ".join(sorted(missing)))
    # Data services first, then workers/APIs, edge last. Work one container at a time.
    services = {"database": 0, "redis": 1, "minio": 2, "minio-tls": 3, "worker": 4,
                "agent-worker": 4, "api": 5, "caddy": 9}
    containers.sort(key=lambda c: (services.get(c["Config"].get("Labels", {}).get("com.docker.compose.service"), 6), c["Name"]))
    for c in containers:
        print("PLAN", c["Name"].lstrip("/"), c["State"].get("Health", {}).get("Status", "running"), flush=True)
    if args.apply:
        for c in containers:
            recreate(c, args.backup_dir, args.tune_backups)


if __name__ == "__main__":
    main()
