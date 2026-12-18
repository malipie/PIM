# Aktualizacja bezpieczeństwa PHP — 2026-10-21

Zakończono: 2026-10-21 20:00 CEST. Host: `pim-01` (`167.233.246.116`).
Cel: usunięcie CVE-2026-109618 i CVE-2026-109619 przez aktualizację runtime.
Komunikat: https://www.php.net/archive/2026.php#2026-10-21-5

## Wynik

Wszystkie 20 kontenerów PHP: PHP **8.4.27**, status `healthy`.
FrankenPHP **1.13.1**, Caddy **2.11.7** w kontenerach aplikacji.

| Instancja | PHP przed | PHP po | Kontenery |
|---|---|---|---|
| harmon-www | 8.4.24 | 8.4.27 | www |
| pim-platform | 8.4.25 | 8.4.27 | api |
| pim-demo | 8.4.25 | 8.4.27 | api, worker, agent-worker |
| pim-harmon | 8.4.25 | 8.4.27 | api, worker, agent-worker |
| pim-trzeci-tenant | 8.4.25 | 8.4.27 | api, worker, agent-worker |
| pim-visla | 8.4.25 | 8.4.27 | api, worker, agent-worker |
| pim-piotr | 8.4.25 | 8.4.27 | api, worker, agent-worker |
| pim-estetino | 8.4.26 | 8.4.27 | api, worker, agent-worker |

## Sposób wdrożenia

To aktualizacja runtime, bez wdrażania nowego SHA aplikacji. Zachowano kod każdej
instancji z jej działającego kontenera. Nie uruchamiano migracji ani czyszczenia
cache aplikacji: nie zmieniano kodu, konfiguracji aplikacji ani schematu bazy.

Bazę przypięto do pobranego obrazu:
`dunglas/frankenphp@sha256:643e1a844480b699446a624913b95066c6993f07f52c2de0071024b4170790b7`.
Zbudowano wspólny runtime z dotychczasowym zestawem rozszerzeń (w tym
imagick 3.8.1, redis 6.3.0), następnie osobne obrazy z zachowanym `/app`,
konfiguracją FrankenPHP, `app.ini`, entrypointem i Composerem każdej instancji.

Część starych obrazów miała brakujące wpisy/warstwy (`No such image`,
`content digest ... not found`). `docker commit` nie był wystarczający.
Zabezpieczono systemy plików przez `docker export` / `docker import`.
Przełączanie wykonano pojedynczo, zatrzymując stare procesy i odtwarzając
kontenery przez Docker API z ich zapisanej konfiguracji. Zachowano zmienne
środowiska, wolumeny, sieci, polecenia, healthchecki, limity zasobów i restart policy.
Po weryfikacji usunięto wyłącznie zatrzymane kontenery rollback, bez `-v`.

Każda `.env.tenant.<kod>` na serwerze wskazuje teraz własny obraz
`pim-<kod>:php8427-20261021`. Tag `pim-platform-api:latest` wskazuje poprawiony
obraz platformy. `pim-api:latest` wskazuje poprawiony obraz Estetino (odpowiednik
poprzedniego latest), aby kolejne instancje nie startowały na starym PHP.
WWW przebudowano przez Compose z `--pull` i odtworzono wyłącznie usługę `www`.

## Weryfikacja

- `php` we wszystkich 20 kontenerach: 8.4.27.
- `frankenphp version` w API i WWW: PHP 8.4.27.
- Wszystkie kontenery aplikacyjne: `healthy`.
- `/login` i `/api` wszystkich siedmiu instancji: HTTP 200; WWW `/`: HTTP 200.
- `composer check-platform-reqs --no-dev`: sukces dla wszystkich obrazów PIM.
- Zestaw modułów PHP zachowany.
- Kolejka `failed`: 0 przed i po wdrożeniu w każdej instancji.
- Brak linii critical/emergency/fatal/uncaught (po wykluczeniu AccessDenied)
  w logach nowych API i workerów od startu do sprawdzenia danej instancji.
- Sumy kontrolne `src`, `config` bez JWT, `migrations`, `composer.json`
  i `composer.lock` przed/po identyczne dla każdej instancji.
- Zmienne środowiska, bindy wolumenów, limity pamięci/CPU i restart policy
  porównane ze stanem sprzed aktualizacji: identyczne.
- Nie wykonywano pełnego E2E po zalogowaniu ani wysyłki formularza kontaktowego.
  Nie jest to audyt ewentualnego wcześniejszego naruszenia bezpieczeństwa.

## Kontrola po komunikacie Hetznera — 2026-10-23

Po wdrożeniu wykonano dodatkową kontrolę wskaźników naruszenia zgodnie z
zaleceniem Hetznera, aby monitorować system pod kątem podejrzanej aktywności:

- wszystkie 20 kontenerów PHP nadal działa na 8.4.27 i ma status `healthy`;
- od 2026-10-20 w logach hosta i kontenerów nie ma OOM, `segfault`, SIGSEGV,
  błędów pamięci ani fatalnych błędów PHP związanych z opublikowanymi lukami;
- nie znaleziono nowych usług systemd, cronów, kluczy SSH ani plików
  wykonywalnych/skryptów w zapisywalnych wolumenach aplikacji;
- zmiany w warstwach zapisywalnych API ograniczają się do standardowych plików
  roboczych Caddy; warstwy workerów są bez zmian;
- jedyne udane logowania SSH używały istniejącego klucza ED25519
  `SHA256:meZgcnY38Ae7G/OkioDUzgVRNfpTbPv6HjCjDQL7N3E`; logowanie hasłem jest
  wyłączone, a `fail2ban` jest aktywny dla SSH;
- publicznie nasłuchują wyłącznie SSH (22) oraz HTTP/HTTPS (80/443); podczas
  kontroli nie było nieoczekiwanych połączeń wychodzących;
- Prometheus nie raportował aktywnych alertów, a Alertmanager miał 0 alertów;
- licznik 37 restartów workerów jest oczekiwany: procesy mają
  `--time-limit=3600`, kończą się co godzinę z kodem 0 i są ponownie uruchamiane
  przez politykę `unless-stopped`; nie były ubijane przez OOM.

Nie znaleziono oznak wykorzystania podatności. Nie jest to dowód absolutny:
edge Caddy nie przechowuje access logu HTTP, więc nie można odtworzyć wszystkich
żądań z okna pomiędzy publikacją poprawek a aktualizacją. Logi systemowe,
aplikacyjne i stan systemu plików z tego okresu były dostępne i nie zawierały
wskaźników ataku.

## Backup i rollback

Chroniony katalog na serwerze: `/opt/php-security-20261021/` (dostęp root).
Zawiera konfiguracje z sekretami — nie kopiować go do repozytorium ani raportów.

- `backups/pim-<kod>-database-1.dump`: siedem kopii `pg_dump -Fc`, łącznie ok. 207 MB.
  Każde archiwum sprawdzone przez `pg_restore --list`; nie wykonywano restore drill.
- `containers-before.json`: konfiguracje kontenerów sprzed wdrożenia.
- `manifest.json`, `Dockerfile.*`, skrypty przygotowania/wdrożenia/weryfikacji i logi.
- `env-tenant-<kod>.before`: wcześniejsze pliki środowiska.
- `final-status.txt`, `code-verification.log`, `*.verified`: dowody weryfikacji.
- Obrazy `pim-<kod>:rollback-php-20261021` i `harmon-www:rollback-php-20261021`.

Obrazy rollback PIM po `docker import` zawierają system plików, lecz nie oryginalną
konfigurację obrazu. Ewentualne odtworzenie wymaga konfiguracji kontenera z
`containers-before.json` oraz zachowanych wolumenów; samo `docker run <rollback>`
nie wystarczy. Rollback przywraca podatne PHP i wymaga świadomej decyzji.

Po porządkach: ok. 12 GB wolnego miejsca na hoście, zajętość 84%.
