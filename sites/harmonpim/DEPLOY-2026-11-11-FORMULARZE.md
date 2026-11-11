# Naprawa formularzy harmonpim.pl — 11.11.2026

## Przyczyna

Wspólny backend formularza kontaktowego i prezentacji (`mail.php`) używa PHP
`mail()` i msmtp. Dysk hosta był pełny (`/dev/sda1`, 75 GiB, 100%), a msmtp
zwracał `cannot create temporary file: No space left on device`. Skrypt PHP
zwracał wtedy błąd wysyłki. Kod strony i konfiguracja SMTP były poprawne.
PHP 8.4.27 oraz rozszerzenie mbstring działały.

## Wykonane na produkcji

- Usunięto cache budowania Dockera nieużywany przez co najmniej 7 dni oraz
  stare obrazy bez tagów, nieużywane przez kontenery. Nie usuwano wolumenów.
- Zarchiwizowano i skompresowano 8 logów kontenerów większych niż 200 MiB.
  Każde archiwum odczytano do końca i zweryfikowano przed wyzerowaniem
  odpowiadającego mu logu. Kopie są w katalogu opisanym poniżej.
- W kontenerze strony dodano `/tmp` jako tmpfs 16 MiB z prawami 1777,
  aby pliki tymczasowe PHP i msmtp nie zależały od miejsca na dysku hosta.
- Ustawiono rotację logów strony: maksymalnie 3 pliki po 5 MiB.
- Zweryfikowano Docker Compose i odtworzono tylko usługę `www`, z tym samym
  obrazem, bez przebudowy i publikowania nowych treści witryny.
- Uruchomiono 7 istniejących baz oraz 12 procesów worker/agent-worker,
  zatrzymanych przez brak miejsca. Wszystkie wróciły do stanu healthy,
  podobnie jak API tych instancji i kontener strony.

Nie zmieniono `mail.php`, danych SMTP, konfiguracji Caddy ani treści strony.
Zgodność tych plików potwierdzono sumami SHA-256.

## Weryfikacja

- Strona główna i kontakt: HTTP 200. Endpoint dla GET: 405; honeypot: 400.
- msmtp: przetwarzanie pełnej wiadomości w trybie `--pretend` bez błędu
  zapisu pliku tymczasowego.
- SMTP: poprawna negocjacja TLS i odpowiedź AUTH 235. Bez wysyłania wiadomości.
- Oba prawdziwe formularze w Chrome: dane i token z żądania przekazano
  do produkcyjnego `mail.php` przez PHP CLI, z rzeczywistym msmtp w trybie
  `--pretend`. Oba zwróciły `{"ok":true}` i interfejs przekierował na
  `/dziekujemy/`. Żądania pocztowe HTTP i zewnętrzny pomiar przechwycono.
- Faktycznego dostarczenia wiadomości do skrzynki nie testowano.
- Potwierdzono aktywny tmpfs, limity logów i stan healthy kontenerów.

## Kopie i dalsze ograniczenia

Backup konfiguracji sprzed zmiany i skompresowane logi:
`/srv/backups/harmon-www/form-incident-20261111/`.

Odtworzenie konfiguracji strony: przywrócić `docker-compose.yml.before`
do `/srv/harmon-www/docker-compose.yml`, następnie w tym katalogu wykonać
`docker compose up -d --no-build --no-deps www`.

Po naprawie dysk nadal ma 94% zajętości i około 4,5 GiB dostępnego miejsca.
Potrzebna jest dalsza praca nad pojemnością i retencją danych/logów całego
hosta. Limit logów wdrożony tutaj obejmuje kontener strony marketingowej.
