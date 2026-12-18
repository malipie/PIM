#!/usr/bin/env bash
# Run on pim-01 with a candidate copied to an independent staging path.
set -euo pipefail
candidate=$(realpath "${1:?Ścieżka do kandydata Caddyfile}")
smoke=$(realpath "${2:?Ścieżka do sites/harmonpim/serwer/test-seo.py}")
edge=/opt/pim/docker/caddy/Caddyfile.site
container=pim-caddy-1
test "$candidate" != "$edge"
test -s /opt/pim/apps/admin/dist/robots.txt
exec 9>/run/lock/pim-edge-config.lock
flock -x 9
backup=$(mktemp -d /root/pim-edge-config.XXXXXXXX)
chmod 0700 "$backup"
cp -p "$edge" "$backup/Caddyfile.site"
docker exec "$container" wget -qO- http://127.0.0.1:2019/config/ > "$backup/active.json"
test -s "$backup/active.json"
printf 'Kopia konfiguracji edge: %s\n' "$backup"
docker exec -i "$container" sh -c 'cat >/tmp/pim-candidate.Caddyfile' < "$candidate"
docker exec "$container" caddy validate --config /tmp/pim-candidate.Caddyfile --adapter caddyfile
if ! cat "$candidate" > "$edge" ||
   ! docker exec "$container" caddy reload --config /etc/caddy/Caddyfile --adapter caddyfile ||
   ! python3 "$smoke"; then
    cat "$backup/Caddyfile.site" > "$edge"
    docker exec -i "$container" sh -c 'cat >/tmp/pim-rollback.json' < "$backup/active.json"
    docker exec "$container" caddy reload --config /tmp/pim-rollback.json
    exit 1
fi
