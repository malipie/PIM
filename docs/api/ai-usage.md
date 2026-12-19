# Wykorzystanie AI

## Rozliczeniowe tokeny AI

Zużycie puli zależy od modelu, długości wejścia, odpowiedzi i wykorzystania bufora promptu. System rozlicza każdą odpowiedź modelu w tokenach AI. Liczniki są wspólne dla użytkowników danej firmy.

## Odczyt stanu puli

`GET /api/agent/cost` wymaga uwierzytelnienia i uprawnienia `settings.tenant.manage`.

- `funding` określa źródło finansowania (`cloud` lub `byok`).
- `windows.month`, `windows.day` i `windows.week` opisują miesiąc kalendarzowy UTC oraz ruchome okresy 24 godzin i 7 dni.
- `limit_tokens`, `consumed_tokens`, `reserved_tokens` i `remaining_tokens` podają stan limitu w tokenach AI. Własny klucz BYOK ma `limit_tokens: null` i `remaining_tokens: null` w widoku puli Cloud.
- `renews_at` zawiera datę odnowienia miesięcznego lub najbliższego zwolnienia zużycia z ruchomego okna. `alert_threshold` podaje osiągnięty próg (0, 50, 80 lub 95 procent).
- `per_user` i `per_operation` agregują bieżący miesiąc według użytkownika, typu operacji i źródła finansowania. `history` zawiera do 50 ostatnich wywołań.

Zaokrąglenie prezentacji następuje po agregacji. Dostępne tokeny są zaokrąglane w dół.

## Zadania masowe

`POST /api/agent/content/cost-preview` przyjmuje liczbę produktów, typ treści, identyfikator przepisu i opcjonalnie `locale`. Odpowiedź zawiera `est_billing_tokens` i `available_billing_tokens`.

`POST /api/agent/content/bulk-generate` zwraca `run_id`. Stan można odczytać z `GET /api/agent/runs/{id}`. Pole `bulk_progress` wskazuje liczbę produktów, przetworzone produkty, liczbę propozycji i przewidywane wznowienie. `paused_budget` oznacza oczekiwanie na dostępny limit, `bulk_running` trwające generowanie.

`POST /api/agent/runs/{id}/finish-bulk` zatrzymuje dalsze generowanie i przekazuje ukończone propozycje do akceptacji. `POST /api/agent/runs/{id}/cancel` anuluje wykonanie. Zmiany w katalogu nadal wymagają standardowej akceptacji.

## Dodatkowe pakiety

W planach finansowanych przez Harmon pole `packages` pokazuje przydziały dodatkowych tokenów, ich źródło (`paid`, `promotion`, `correction`), datę wygaśnięcia, zużycie, rezerwacje i pozostałe tokeny. `windows.month` przedstawia samą pulę abonamentu. Okna 24 h i 7 dni obejmują całe rozliczone wykorzystanie Cloud, w tym pakiety.

Najpierw rezerwowana jest pula abonamentu, następnie pakiety od najbliższego terminu ważności. Po wygaśnięciu pakiet nie finansuje nowych żądań. Rezerwacje rozpoczęte przed wygaśnięciem są rozliczane po otrzymaniu usage. Pakiety mają własne daty ważności niezależne od końca miesiąca.

`POST /api/agent/token-packages/request` przyjmuje `id` (UUID operacji) oraz `tokens` (1 000 000, 5 000 000 lub 10 000 000). Zgłoszenie ma status `requested`. Ponowienie tej samej operacji używa tego samego UUID. Po weryfikacji płatności operator potwierdza zgłoszenie i przyznaje pakiet. `package_requests` w raporcie pokazuje status `requested`, `confirmed` lub `cancelled`. Oczekujące zgłoszenie można anulować przez `POST /api/agent/token-packages/{id}/cancel`.
