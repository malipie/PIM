# Zapełnienie dysku PIM — diagnoza i naprawa 11–12.11.2026

Host: `167.233.246.116`. Awaria formularzy została doraźnie usunięta
11.11; dalsza diagnoza i trwałe zabezpieczenia wdrożone 12.11.

## Co zapełniało dysk

| Obszar | Pomiar przed porządkami | Przyczyna |
|---|---:|---|
| Repozytorium `pim-pgbackrest` w MinIO | ok. 32 GiB | Wersjonowanie bez lifecycle dla nieaktualnych wersji. pgBackRest poprawnie wygaszał kopie, ale S3 zostawiało ich dane pod delete markerami. |
| Logi kontenerów | ok. 7 GiB | `json-file` bez limitów. Rutynowe sondy oraz lawina błędów po zatrzymaniu baz przez pełny dysk. |
| Cache budowania Dockera | 4,2 GB wg `docker builder du` | Warstwy budowania wielu obrazów, m.in. z aktualizacji PHP z 21.10. To cache kompilacji/obrazów, nie cache danych aplikacji. |
| Cache Symfony wszystkich instancji, także starej wspólnej | poniżej 1 GiB | Rozmiar nie wskazywał na wyciek cache aplikacyjnego. |

Dowód błędu retencji: obiekt `backup.manifest` kopii Harmon z 23.08 miał
delete marker z 20.09, a jego poprzednia wersja nadal istniała na dysku.
`backup.info` poprawnie wskazywał wyłącznie aktualne zestawy kopii.
Próbny przebieg odnalazł 639 046 rekordów starych wersji; nie wykonywano
masowego kasowania aktualnych obiektów ani bezpośrednich zmian w plikach MinIO.

W archiwalnych logach każdego API było ok. 250–345 tys. wpisów `handled request`
oraz ponad 100 tys. powtórzeń błędów połączenia z niedziałającymi bazami.
Pojawiały się też wtórne błędy `ob_start(): Failed to create buffer` i HTML
stron błędu. Po przywróceniu baz i odtworzeniu procesów te błędy nie wracają
w nowym oknie obserwacji. Nie jest to dowód braku wszystkich błędów aplikacji.

## Wdrożone zabezpieczenia

- Bucket kopii: nieaktualne wersje wygasają po 7 dniach od zastąpienia/usunięcia;
  osierocone delete markery są sprzątane. Aktualne obiekty nie mają reguły
  wygaszania przez MinIO. Retencją bieżących kopii nadal zarządza pgBackRest:
  maksymalnie 4 pełne i 28 różnicowych. Wersjonowanie pozostało włączone.
- Wszystkie 50 działających kontenerów ma ograniczone logi: przeważnie
  3 × 10 MiB, strona i exporter 3 × 5 MiB. Kontenery odtwarzano pojedynczo,
  zachowując środowisko, polecenia, healthchecki, wolumeny i limity zasobów.
- Sześć historycznych obrazów baz nie miało już wpisu w katalogu Dockera.
  Zachowano ich działające systemy plików przez export/import, bez zawartości
  zamontowanych wolumenów. Odtworzono te same instalacje z zapisaną konfiguracją.
- Nowe kopie pgBackRest grupują drobne pliki (`repo1-bundle=y`). Log plikowy
  pgBackRest zapisuje ostrzeżenia i błędy zamiast szczegółów każdego wysłanego WAL.
- Aktywny timer `pim-docker-cache-gc.timer`: niedziela 04:00–04:30 Europe/Warsaw.
  Czyści nieużywany cache budowania starszy niż 7 dni, z celem zachowania 2 GB.
  Cache świeży/używany może przekraczać ten cel; usługi i wolumeny nie są czyszczone.
- Wewnętrzny stack `pim-host-monitoring` mierzy rzeczywisty dysk hosta.
  Prometheus alarmuje przy mniej niż 15% / 8% wolnego miejsca, mniej niż
  10% wolnych inode oraz braku pomiaru. Exporter nie publikuje portu na hoście.

Usunięto 10 nieużywanych obrazów rollback z sierpnia i października, po
sprawdzeniu, że żaden kontener ich nie używa. Skompresowano diagnostykę.
Nie usuwano wolumenów baz, plików klientów ani aktualnych zestawów kopii.

## Wykryty dodatkowy błąd testu odtwarzania

`pim-restore-test.sh` używał stałej bazy `pim`, mimo nazw `pim_demo`,
`pim_harmon` itd. Odczyt bazy produkcyjnej kierował też do katalogu danych
zamiast katalogu socketu, a niepowodzenie zastępował zerem. Poprawiono nazwę
bazy/użytkownika z konfiguracji instancji, socket i propagowanie błędów SQL.
Poprawiony skrypt działa w siedmiu kontenerach baz i jest zapisany w źródłach.

## Walidacja

- Świeże zrzuty siedmiu baz sprawdzone przez `pg_restore --list` przed zmianami.
- `pgbackrest info`: status 0 dla wszystkich siedmiu instancji; aktualne kopie
  z 12.11 są dostępne. Liczba pełnych kopii zależy od wieku instancji i retencji.
- Demo: nowa pełna kopia `20261112-083359F`, 2061 plików PostgreSQL zapisanych
  w 13 obiektach S3. Pełne odtworzenie w osobnym katalogu i porcie,
  uruchomienie klastra, odczyt tenantów/użytkowników i sprzątnięcie: PASS.
- Publiczne `/api` i `/login`: HTTP 200 dla wszystkich siedmiu instancji.
  Strona główna i kontakt: HTTP 200. Produkcyjny PHP + msmtp `--pretend`: sukces,
  bez wysłania wiadomości testowej.
- 50 kontenerów działa, brak `unhealthy`; w nowym oknie logów API brak
  błędów DNS bazy i `Failed to create buffer`.
- Prometheus: aktywny pomiar hosta, wartość dostępnego miejsca zgodna z `df`,
  brak aktywnych alarmów dysku. Konfiguracja i reguły przechodzą `promtool`.
- Sześć scenariuszy `host-disk.test.yml`: zdrowy dysk, ostrzeżenie, oczekiwanie
  na próg czasowy, stan krytyczny, brak inode i awaria sondy — PASS.
- Compose, składnia skryptów, `lint-backup-cron.sh`, jednostki systemd i
  pierwszy przebieg czyszczenia cache: poprawne.

Wynik końcowy pomiaru: **71% zajętości, około 22,7 GB (21,2 GiB) dostępnego miejsca**,
zamiast 94% / 4,5 GiB na początku dalszej diagnozy i 100% przy awarii formularzy.
Zajętość inode spadła z około 78% do 53%. Lifecycle nadal działa w tle.

## Gdzie jest konfiguracja i jak ją utrzymywać

- Źródło lifecycle: `docker/minio/pgbackrest-lifecycle.json`; `minio-init`
  importuje tę deklaratywną konfigurację przy uruchomieniu.
- Limity logów: wspólne sekcje Compose; `scripts/pim-limit-container-logs.py`
  przenosi istniejące kontenery na limity bez aktualizowania kodu aplikacji.
  Domyślnie pokazuje plan; zapis wymaga `--apply --backup-dir <katalog>`.
- Monitoring: `docker compose -f docker-compose.host-monitoring.yml up -d`.
- Timer: pliki z `docker/systemd/` instalowane w `/etc/systemd/system/`,
  następnie `systemctl daemon-reload` i `systemctl enable --now pim-docker-cache-gc.timer`.
- Test alarmów: `promtool test rules docker/prometheus/host-disk.test.yml`.

Chroniona diagnostyka, snapshoty konfiguracji zawierające sekrety, zrzuty baz
i archiwa logów znajdują się wyłącznie na serwerze:
`/srv/backups/disk-incident-20261111/` (root, 0700; snapshoty 0600).
Wcześniejsze logi i kopia konfiguracji strony:
`/srv/backups/harmon-www/form-incident-20261111/`.

Źródła semantyki konfiguracji: [MinIO — wygaszanie wersji](https://docs.min.io/aistor/administration/object-lifecycle-management/create-lifecycle-management-expiration-rule/),
[pgBackRest — bundle i retencja](https://pgbackrest.org/configuration.html),
[Docker — konfiguracja logowania](https://docs.docker.com/engine/logging/configure/).
