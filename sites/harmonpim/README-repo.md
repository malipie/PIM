# Strona harmonpim.pl w repozytorium PIM

Do 2026-08-19 strona żyła w osobnym katalogu **poza jakąkolwiek kontrolą wersji** - razem ze swoim
produkcyjnym `Caddyfile`, `Dockerfile` i `docker-compose.yml`. Nie miała historii zmian ani kopii
innej niż dysk operatora. Trafiła tutaj przy okazji #2952, które ujawniło ten sam problem po stronie
konfiguracji edge PIM-a.

## Co gdzie leży

| Ścieżka | Rola |
|---|---|
| `*.dc.html`, `assets/`, `static/`, `screens/` | źródła strony |
| `package.json` → `npm run build` | budowanie do `dist/` |
| `dist/` | to, co faktycznie ląduje na serwerze |
| `serwer/` | `Caddyfile`, `Dockerfile`, `docker-compose.yml`, `deploy.sh` stacku `harmon-www` |

## Jak publikować

**Szybka ścieżka - sama treść** (bez czekania na CI, tak jak dotąd):

```bash
cd sites/harmonpim
./serwer/deploy.sh            # uzgodnienie treści, build, rsync i test SEO
./serwer/deploy.sh --config   # dodatkowo Caddyfile / compose / Dockerfile stacku strony
```

Skrypt korzysta z Pythona 3 oraz modułów `visibility/pipeline/` do pobrania
i uzgodnienia opublikowanych materiałów automatu na serwerze. Wymaga dostępu SSH
operatora do serwera. Po udanym uzgodnieniu i wdrożeniu zapisz zmiany źródłowe w Git.

## Czego CI z tym NIE robi

Strona nie jest aplikacją PIM: nie przechodzi PHPStana, Deptraca, Playwrighta ani bramek RBAC.
Wykluczenia są wpisane w `.github/workflows/*` po ścieżce `sites/**`. Jeśli kiedyś strona dostanie
własne testy, dołóż im osobny job zamiast wpinać ją w istniejące.

## Uwaga o TLS

Ten stack **nie publikuje portów 80/443** - od cutoveru 2026-08-07 trzyma je `pim-caddy`, a ruch
przychodzi przez `reverse_proxy harmon-www-www-1:80` po sieci `pim_default`. Dodanie `ports:`
do `serwer/docker-compose.yml` zdejmie `harmonpim.pl` z sieci błędem „port is already allocated".

## Podgląd SEO i poradnika (29.09.2026)

`npm run build`, następnie `npm run serve` → http://localhost:8642/. Nowe strony: `/poradnik/` i `/pim-dla-dystrybutorow/`.

Katalog publikacji: `content/poradnik.json`; status `planned` tworzy wyłącznie zapowiedź. Treści opublikowanych artykułów: `content/poradnik/<slug>.html`. Wspólny szablon: `tools/templates/article.html`. Sitemap powstaje automatycznie z listy generowanych stron.

Przy działającym podglądzie: `npm test` i `npm run test:site`. Zakres zmian, zasady publikacji i brakujące materiały opisuje [projekt SEO](strona-harmon-pim-seo.md). Zmiany początkowo powstały lokalnie; 30.09.2026 użytkownik zlecił ich publikację online. Zobacz [raport wdrożenia](DEPLOY-2026-09-30.md).

## Cache plików po wdrożeniu

Build tworzy nazwy `main.<hash>.css` i `site.<hash>.js` oraz aktualizuje odnośniki w HTML. Produkcyjny cache `immutable` może dzięki temu pozostać bez zmian. Starsze pliki należy zachować, aby otwarte strony mogły nadal z nich korzystać. Przed kolejnym deployem porównaj pliki z serwerem i zrób backup. Wdrożenie 30.09 użyło rsync bez `--delete`, najpierw dla assetów, potem HTML i PHP; nie używało `--config`.

## Konwersje formularzy

Poprawna wysyłka prowadzi na `/dziekujemy/`, generuje zdarzenie GA4 `generate_lead` i uruchamia skonfigurowaną w Ads konwersję przez URL. Wspólny tag ma oba miejsca docelowe połączone w panelu Google. Na podziękowaniu bez ważnego potwierdzenia wysyłki nie ładuje się biblioteka Google, co chroni także regułę URL Ads przed naliczeniem odświeżenia. Strona ma `noindex` i jest wykluczona z sitemapy. Kategorie zgód są wybierane oddzielnie, ze świeżym wyborem po dawnym banerze analitycznym. Konfigurację i końcowy test w panelu opisuje [pomiar konwersji](POMIAR-KONWERSJI.md). Testy: `npm run test:conversions` i `npm run test:google-ads` (ten drugi pobiera aktualną bibliotekę Google, ale przechwytuje wszystkie żądania pomiarowe i pocztowe).
