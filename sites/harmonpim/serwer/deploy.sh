#!/usr/bin/env bash
# Harmon PIM - wgranie strony na serwer produkcyjny.
#
# Użycie:  ./serwer/deploy.sh            (z katalogu głównego repo strony)
#          ./serwer/deploy.sh --config   (dodatkowo odświeża Caddyfile + compose)
#
# Przed zbudowaniem dist/ uzgadnia publikacje automatu ze źródłami.
# Zmiany w Caddyfile wymagają flagi --config.

set -euo pipefail

SERWER="root@167.233.246.116"
ZDALNY="/srv/harmon-www"
KATALOG="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WIDOCZNOSC="$KATALOG/../../visibility"

echo "→ uzgadniam opublikowane źródła …"
SKROT=$(
	cd "$WIDOCZNOSC"
	python3 -m pipeline.mirror pull >&2
	KOPIA=$(python3 -c 'from pathlib import Path; import json; p=Path("local-mirror"); print(p / json.loads((p/"latest.json").read_text())["snapshot"])')
	python3 -m pipeline.sources reconcile "$KOPIA" "$KATALOG" --conflicts local-mirror/conflicts >&2
	python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["publicationFingerprint"])' "$KOPIA/MANIFEST.json"
)
[[ "$SKROT" =~ ^[a-f0-9]{64}$ ]]
npm --prefix "$KATALOG" run build

echo "→ wysyłam dist/ …"
rsync -az --delete --exclude '.DS_Store' \
	--filter='protect /assets/visibility/***' \
	--rsync-path="cd /srv/harmon-visibility && python3 -m pipeline.sources deploy-guard $SKROT rsync" \
	"$KATALOG/dist/" "$SERWER:$ZDALNY/site/"

if [[ "${1:-}" == "--config" ]]; then
    echo "→ waliduję i aktywuję konfigurację WWW …"
    etap=$(ssh "$SERWER" 'mktemp -d /tmp/harmon-www-deploy.XXXXXXXX')
    trap 'ssh "$SERWER" rm -rf -- "$etap"' EXIT
    rsync -az "$KATALOG/serwer/"{Caddyfile,docker-compose.yml,Dockerfile,test-seo.py} "$SERWER:$etap/"
    ssh "$SERWER" bash -s -- "$etap" < "$KATALOG/serwer/deploy-config.sh"
fi

echo "→ sprawdzam canonical, mapę, przekierowania i robots.txt …"
python3 "$KATALOG/serwer/test-seo.py" --marketing-only
