#!/usr/bin/env bash
# Print the local, reproducible MinIO client image; build it when missing.
# Operational callers may run before the shared stack has been rebuilt.
set -euo pipefail

cd "$(dirname "$0")/.."
image="pim-minio-mc:RELEASE.2025-08-13T08-35-41Z"
if ! docker image inspect "$image" >/dev/null 2>&1; then
    docker build --target client --tag "$image" docker/minio >&2
fi
printf '%s\n' "$image"
