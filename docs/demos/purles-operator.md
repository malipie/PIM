# Demo Harmon PIM dla Purlés

Instancja odbiorowa działa pod adresem [purles.app.harmonpim.pl](https://purles.app.harmonpim.pl/login?lng=pl). To dostępna z Internetu, uwierzytelniana instancja `purles`, którą wskazał operator. Polecenia lokalnego odtworzenia poniżej tworzą odrębną instancję `purles-demo` dostępną przez `https://purles-demo.localhost:8443`. Odbiór przeprowadzono na wskazanym adresie zewnętrznym.

Konto próbne to `demo@purles.example`. Ma dostęp do katalogu, edycji kart i relacji, multimediów, własnych filtrów i eksportu. Oddzielny operator to `operator@purles.example`. Na urządzeniu operatora hasła znajdują się w katalogu `~/.local/share/harmon-purles-demo` w plikach `demo.password` i `operator.password` z trybem `0600`. Na macOS można skopiować hasło próbne bez wyświetlania go w terminalu przez `pbcopy < ~/.local/share/harmon-purles-demo/demo.password`.

Instancja ma własne bazę, Redis, wolumeny, klucze JWT i Meilisearch na prywatnej sieci. Trzy buckety mediów należą do Purlés. Aplikacja używa osobnego użytkownika w działającym na hoście MinIO. `pl_PL` jest jedyną aktywną lokalizacją. API i panel używają skrótu `pl`. Poczta jest skierowana do transportu `null://null`. Worker obsługuje kolejki `async` i `import`. Baza ma zero połączeń integracyjnych, powiązań synchronizacji i harmonogramów importu.

## Odtworzenie importu

Polecenia startują z katalogu repozytorium i przyjmują katalog wejściowy z `model.json`, `katalog.json` i `media/`. W przypadku archiwum użyj `unzip -d /ścieżka/docelowa Purles-demo.zip` i wskaż rozpakowany katalog zawierający te trzy elementy. Excel służy do przeglądu. Można sprawdzić sumy paczki przez `shasum -a 256 -c SHA256SUMS` w jej katalogu.

`model` zakłada definicje, opcje, drzewo, przypisania i reguły kompletności. `pilot` zakłada zestaw 96139 i trzy kosmetyki. `load` porównuje istniejące wartości, ładuje zdjęcia przez DAM oraz zapisuje kategorie i kolejność relacji. `verify` porównuje wartości, galerie, przynależność do kategorii i relacje w obu kierunkach. `--dry-run` waliduje całą paczkę i raportuje plan bez zapisu. Pakiet zostaje zamontowany tylko do odczytu. Skrypt ładuje klasy importera w jednorazowym kontenerze, w osobnej pamięci podręcznej Symfony.

Model czyta deklaracje, jednostki i słowniki z paczki. Skład INCI i treści marki są tekstem. Pola wielokrotnego wyboru zachowują kolejność i pełne listy. Ślad importu przechowuje URL-e źródeł i surowe deklaracje `properties`. Klasyfikacje linii, skóry, działania, SPF i kategorii pochodzą z przekazanych plików. Powtórzenie zachowuje identyfikatory, raportuje konflikty ręcznych edycji i wykorzystuje istniejące zdjęcia po sumie SHA-256.

### Czysty host self-hosted z adresem lokalnym

Polecenia zakładają działający Docker Compose, Node z Corepack, OpenSSL, Python 3 i Chrome do testów UI. Na czystym hoście poniższy stack MinIO ma własne wolumeny i sieć. Uruchom z katalogu repozytorium.

```bash
umask 077
export PURLES_SECRET_DIR="$HOME/.local/share/harmon-purles-local"
mkdir -p "$PURLES_SECRET_DIR"
chmod 700 "$PURLES_SECRET_DIR"
for account in operator demo; do
  test -s "$PURLES_SECRET_DIR/$account.password" ||
    openssl rand -hex 24 > "$PURLES_SECRET_DIR/$account.password"
done
test -s "$PURLES_SECRET_DIR/search.env" || {
  printf 'PIM_PURLES_MEILI_KEY='
  openssl rand -hex 32
} > "$PURLES_SECRET_DIR/search.env"
export PIM_PURLES_SEARCH_ENV="$PURLES_SECRET_DIR/search.env"
test -s "$PURLES_SECRET_DIR/storage.env" || {
  printf 'MINIO_ROOT_USER=purles-storage\nMINIO_ROOT_PASSWORD='
  openssl rand -hex 32
  printf 'MEILI_MASTER_KEY='
  openssl rand -hex 32
  printf 'MAILER_DSN=null://null\nMAILER_FROM=operator@purles.example\nPIM_API_IMAGE=pim-purles-local-api:latest\n'
} > "$PURLES_SECRET_DIR/storage.env"

docker build --target prod --tag pim-purles-local-api:latest apps/api
docker build --tag pim-database:local docker/postgres
docker compose -p pim-purles-storage --env-file "$PURLES_SECRET_DIR/storage.env" \
  -f docker-compose.yml up -d --wait minio minio-tls

bash scripts/pim-tenant-env.sh --code purles-demo --domain-base localhost \
  --shared-env "$PURLES_SECRET_DIR/storage.env" --out .env.tenant.purles-demo
python3 - <<'PY'
from pathlib import Path
p = Path(".env.tenant.purles-demo")
text = p.read_text()
text = text.replace("APP_BASE_URL=https://purles-demo.localhost\n",
                    "APP_BASE_URL=https://purles-demo.localhost:8443\n")
p.write_text(text + "\nEDGE_NETWORK=pim-purles-storage_default\n")
PY

(
  export PIM_PURLES_BOOTSTRAP_PASSWORD="$(cat "$PURLES_SECRET_DIR/operator.password")"
  bash scripts/pim-tenant-new.sh --code purles-demo --name 'Purlés' \
    --domain-base localhost --owner-email operator@purles.example \
    --owner-password-env PIM_PURLES_BOOTSTRAP_PASSWORD --locale-default pl_PL --skip-smoke
)

purles_local() {
  docker compose -p pim-purles-demo --env-file .env.tenant.purles-demo \
    --env-file "$PIM_PURLES_SEARCH_ENV" \
    -f docker-compose.tenant.yml -f docker/compose.purles-demo.yml "$@"
}
purles_local up -d --wait

export PURLES_INPUT='/pełna/ścieżka/do/purles-demo-20261215'
cat "$PURLES_SECRET_DIR/operator.password" "$PURLES_SECRET_DIR/demo.password" |
  bash scripts/pim-purles-demo.sh purles-demo accounts "$PURLES_INPUT"
bash scripts/pim-purles-demo.sh purles-demo model "$PURLES_INPUT" --dry-run
bash scripts/pim-purles-demo.sh purles-demo model "$PURLES_INPUT"
bash scripts/pim-purles-demo.sh purles-demo pilot "$PURLES_INPUT"
bash scripts/pim-purles-demo.sh purles-demo load "$PURLES_INPUT"
purles_local exec -T api php bin/console pim:catalog:recalculate-completeness --tenant=purles-demo
purles_local exec -T api php bin/console pim:search:reindex --tenant=purles-demo
purles_local exec -T api php bin/console messenger:stats
bash scripts/pim-purles-demo.sh purles-demo load "$PURLES_INPUT"
bash scripts/pim-purles-demo.sh purles-demo verify "$PURLES_INPUT"
```

Wystaw panel wyłącznie na lokalnym interfejsie. Caddy utworzy certyfikat w lokalnym wolumenie. W przeglądarce operatora zaufaj lokalnemu CA albo użyj istniejącego zaufanego certyfikatu dla tego hosta.

```bash
corepack enable
pnpm install --frozen-lockfile
pnpm --filter @pim/admin build
cat > "$PURLES_SECRET_DIR/Caddyfile" <<'CADDY'
https://purles-demo.localhost {
    tls internal
    header X-Robots-Tag noindex
    @api path /api /api/*
    handle @api {
        reverse_proxy pim-purles-demo-api:80
    }
    handle /.well-known/mercure {
        reverse_proxy pim-purles-demo-mercure:80
    }
    handle {
        root * /srv/admin
        try_files {path} /index.html
        file_server
    }
}
CADDY
docker run -d --name pim-purles-local-edge --network pim-purles-storage_default \
  -p 127.0.0.1:8443:443 \
  -v "$PURLES_SECRET_DIR/Caddyfile:/etc/caddy/Caddyfile:ro" \
  -v "$PWD/apps/admin/dist:/srv/admin:ro" \
  -v pim-purles-local-edge-data:/data caddy:2-alpine
docker cp pim-purles-local-edge:/data/caddy/pki/authorities/local/root.crt "$PURLES_SECRET_DIR/local-ca.crt"
SSL_CERT_FILE="$PURLES_SECRET_DIR/local-ca.crt" python3 tools/verify-purles-demo.py \
  --url https://purles-demo.localhost:8443 --tenant purles-demo \
  --password-file "$PURLES_SECRET_DIR/demo.password" --configure-views \
  --input "$PURLES_INPUT" --output "$PURLES_SECRET_DIR/odbior" --export
```

Zatrzymanie lokalnej kopii to `docker stop pim-purles-local-edge` i `purles_local stop`. Ponowny start to `purles_local up -d --wait` i `docker start pim-purles-local-edge`. Dane pozostają w wolumenach. Powyższa konfiguracja lokalna jest instrukcją reprodukcji. Próby odbiorowe i dwukrotny import wykonano na działającej instancji `purles`.

### Wskazany host odbiorowy

Na hoście Harmon PIM w `/opt/pim` znajduje się osobny katalog `purles-demo/` z paczką, kopiami klas do jednorazowego CLI, plikiem Compose i kluczem indeksu. Do zarządzania instancją używaj obu plików Compose.

```bash
cd /opt/pim
export PIM_PURLES_SEARCH_ENV=/opt/pim/purles-demo/search.env
export PIM_PURLES_CODE_DIR=/opt/pim/purles-demo/code
export PIM_PURLES_COMPOSE_PATH=/opt/pim/purles-demo/compose.yml
purles_hosted() {
  docker compose -p pim-purles --env-file .env.tenant.purles \
    --env-file "$PIM_PURLES_SEARCH_ENV" \
    -f docker-compose.tenant.yml -f "$PIM_PURLES_COMPOSE_PATH" "$@"
}
bash scripts/pim-purles-demo.sh purles load purles-demo/input --dry-run
bash scripts/pim-purles-demo.sh purles verify purles-demo/input
purles_hosted ps
```

Zatrzymanie instancji to `purles_hosted stop`. Ponowny start to `purles_hosted up -d --wait`. Zachowaj pliki środowiska, wolumeny oraz buckety. Po pilotażowej edycji nazwy serum, gdy w panelu przywrócono jej dokładną treść, etap `restore-pilot-trace` przywraca ślad tylko tego pola. Zwykłe `load` respektuje pochodzenie równych wartości.

## Pliki wdrożenia

- `apps/api/src/DataFixtures/Demo/PurlesPackage.php`, `PurlesModelSeeder.php` i `PurlesCategorySeeder.php` czytają i odtwarzają model.
- `apps/api/src/DataFixtures/Demo/PurlesCatalogSeeder.php`, `PurlesDemoCommand.php` i `PurlesAccounts.php` obsługują import, kontrolę zakresu i konta.
- `docker/compose.purles-demo.yml` i `scripts/pim-purles-demo.sh` uruchamiają dedykowane usługi i CLI.
- `tools/verify-purles-demo.py` zapisuje widoki, porównuje API i generuje CSV. `tools/verify-purles-ui.cjs` sprawdza panel na wskazanej instancji.
- `apps/api/tests/Unit/DataFixtures/PurlesPackageTest.php` i `PurlesDemoCommandTest.php` zawierają testy walidacji i ochrony zakresu.
- W `outputs/purles-demo-20261215/odbior/` są oba przebiegi, porównanie bazy i API, wyniki UI i eksport.
