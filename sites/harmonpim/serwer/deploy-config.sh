#!/usr/bin/env bash
# Runs on the production host with a staged, validated release.
set -euo pipefail

stage=$1
live=/srv/harmon-www
container=harmon-www-www-1
exec 9>/run/lock/harmon-www-config.lock
flock -x 9
backup=$(mktemp -d /root/harmon-www-config.XXXXXXXX)
files=(Caddyfile docker-compose.yml Dockerfile)
for file in "${files[@]}"; do
    cp -p "$live/$file" "$backup/$file"
done
printf 'Kopia konfiguracji WWW: %s\n' "$backup"
old_image=$(docker inspect -f '{{.Image}}' "$container")
docker exec -i "$container" sh -c 'cat >/tmp/harmon-candidate.Caddyfile' <"$stage/Caddyfile"
docker exec "$container" frankenphp validate --config /tmp/harmon-candidate.Caddyfile --adapter caddyfile
docker compose --project-directory "$live" -f "$stage/docker-compose.yml" config --quiet

rebuild=false
if ! cmp -s "$backup/Dockerfile" "$stage/Dockerfile" ||
   ! diff -q <(sed '/^[[:space:]]*#/d; /^[[:space:]]*$/d' "$backup/docker-compose.yml") \
            <(sed '/^[[:space:]]*#/d; /^[[:space:]]*$/d' "$stage/docker-compose.yml"); then
    rebuild=true
fi
cd "$live"

restore() {
    for file in "${files[@]}"; do
        cat "$backup/$file" > "$live/$file"
    done
    if "$rebuild"; then
        docker tag "$old_image" harmon-www:local
        docker compose up -d --no-deps --force-recreate --wait www
    else
        docker kill --signal=USR1 "$container" >/dev/null
    fi
}
apply() {
    for file in "${files[@]}"; do
        cat "$stage/$file" > "$live/$file" || return 1
    done
    if "$rebuild"; then
        docker compose up -d --build --no-deps --wait www || return 1
    else
        docker kill --signal=USR1 "$container" >/dev/null || return 1
    fi
    for attempt in 1 2 3; do
        if python3 "$stage/test-seo.py" --marketing-only; then
            return 0
        fi
        sleep 1
    done
    return 1
}
if ! apply; then
    restore
    exit 1
fi
