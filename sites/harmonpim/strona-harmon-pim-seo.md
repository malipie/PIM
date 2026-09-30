# Harmon PIM - projekt stron i poradnika


Aktualizacja SEO z 30.09.2026: obowiązującą mapę fraz i intencji, dokonane korekty oraz stan artykułu PIM a ERP opisuje [mapa SEO](content/seo-map.md). W copy i metadanych używamy zwykłego znaku `-`.

## 1. Metryczka

Stan: 30.09.2026, zmiany wdrożone na https://harmonpim.pl/ na polecenie użytkownika. Podgląd: http://localhost:8642/.
Źródło zakresu: załączona rozmowa i `HARMON-SEO-PLAN-30-DNI-2026-09-29.md`.
Cel: pomóc dystrybutorowi zrozumieć zastosowanie, koszt i przygotowanie PIM oraz umówić pierwszą 15-minutową rozmowę. Demo na danych jest kolejnym krokiem.
Odbiorca: osoba odpowiedzialna za katalog, e-commerce lub sprzedaż B2B. Ton: rzeczowy, bez obietnic liczbowych niepopartych demonstracją.

## 2. Strategia

Harmon to system PIM dla zespołów porządkujących dane produktowe od wielu dostawców i przekazujących je do wielu odbiorców. Problemem wyjściowym jest ręczne łączenie plików i utrzymywanie kilku wersji katalogu.

| Komunikat | Unikalność / ból / dowodliwość (1-5) | Rola |
|---|---|---|
| Wspólna struktura danych dostawców | 2 / 5 / 4 | Hero i strona B2B |
| Import, uzupełnienie, eksport, aktualizacja | 3 / 5 / 4 | Schemat zastosowania |
| Agent AI z podglądem zmian | 4 / 3 / 4 | Zachowana sekcja produktu na głównej |
| Jasny zakres kosztów i odpowiedzialności | 2 / 4 / 5 | Cennik i wdrożenie |

Wybrany kierunek: „od plików dostawców do wspólnego katalogu” - łączy stronę główną, zastosowanie B2B i poradnik. Alternatywa: narracja o agencie AI jako pierwszym komunikacie; pozostaje ważną sekcją produktu. Alternatywa: narracja o cenie i self-host; pozostaje na cenniku, gdzie czytelnik porównuje modele.

Obiekcje: „mamy ERP” → sekcja zakresu na B2B i artykuł PIM a ERP; „nie mamy idealnych danych” → lista na wdrożeniu; „ile to kosztuje” → pięć składników na cenniku; „kto to zrobi” → podział odpowiedzialności; „co dalej” → CTA i formularz rozmowy.

## 3. Mapa stron

| Adres | Zmiana |
|---|---|
| `/` | H1 o systemie PIM i katalogach B2B, konkretny lead, sekcja dla dystrybutorów, odnośnik do poradnika |
| `/pim-dla-dystrybutorow/` | Nowa strona ofertowa: proces, widok katalogu, dopasowanie, ograniczenia i dalsze kroki |
| `/poradnik/` | Indeks blogowy: powtarzalna lista artykułów, obecnie artykuł PIM a ERP, oraz krótki blok kontaktowy |
| `/cennik/#koszt-wdrozenia` | Abonament, konfiguracja, integracje, przygotowanie danych, praca klienta; utrzymanie self-host |
| `/wdrozenie/#przygotowanie-danych` | Lista sześciu grup informacji, zakres i odpowiedzialności |
| `/produkt/`, `/integracje/` | Odnośniki do zastosowania B2B; doprecyzowanie zakresu konfiguracji integracji |
| Wszystkie strony | Nawigacja, stopka, 15-minutowa rozmowa, aktywne pozycje menu |

Menu: Produkt → Dla dystrybutorów B2B; Zasoby → Poradnik PIM. Artykuły nie otrzymują osobnych pozycji w menu głównym.

## 4. Projekt i copy

Ostateczne copy sekcji jest w plikach `.dc.html`. 30.09.2026 dodano dostarczony przez Marcina artykuł PIM a ERP w `content/poradnik/pim-a-erp.html`.
Poradnik po korekcie 30.09: klasyczny blog z nagłówkiem i listą wpisów. Każdy wpis ma miniaturę, temat, tytuł, zajawkę, a po publikacji również datę, opcjonalnego autora i odnośnik do artykułu. Na komputerze miniatura jest po lewej, a na telefonie nad tekstem. Wpisy opublikowane są sortowane od najnowszych, a zapowiedzi znajdują się za nimi. Usunięto stałe kafle pytań i blok B2B. Na dole jest krótki blok kontaktowy z zachowanym CTA.
Ilustracja artykułu i miniatura: zdjęcie dostarczone przez użytkownika, zoptymalizowane pliki `static/assets/img/pim-a-erp.webp` oraz `pim-a-erp-600.webp`. Open Graph artykułu używa `pim-a-erp.jpg`. Grafika całego indeksu pozostaje w `static/assets/og/poradnik.png`.
Istniejący zrzut katalogu na B2B jest opisany jako interfejs produktu. Schemat jest przykładem zastosowania, nie wynikiem przeprowadzonego wdrożenia.
CTA na przyciskach przywrócono na polecenie użytkownika: „Umów prezentację” w nagłówku i „Umów darmową prezentację” w sekcjach; pozostałe pierwotne etykiety zachowano. Opisy procesu nadal mówią o pierwszej 15-minutowej rozmowie.

## 5. Alternatywy nagłówka

Wdrożony, rzeczowy: „System PIM do porządkowania danych i katalogów E-Commerce”.
Korzyściowy do przyszłego testu: „Dane dostawców w jednym katalogu. Gotowe dla Twoich odbiorców”.
Problemowy do przyszłego testu: „Ile razy poprawiasz ten sam produkt w różnych plikach?”.
Nie dodano testowania A/B ani równoległych wersji strony.

## 6. SEO i obsługa publikacji

Generator dodaje canonical, title, description, Open Graph, okruszki i mapę strony z faktycznie generowanych adresów. Poradnik otrzymuje CollectionPage, a gotowe artykuły Article i trójpoziomowe okruszki. Artykuły w przygotowaniu nie mają strony, daty publikacji, danych Article ani wpisu w sitemap.

Plik `content/poradnik.json` kontroluje karty. `status: "planned"` oznacza zapowiedź. Aby przygotować publikację:

1. Dodać samą treść artykułu w `content/poradnik/<slug>.html`, bez H1, nagłówka strony i stopki. Używać H2 z opcjonalnymi unikalnymi `id`; generator tworzy spis treści. Nadawać zdjęciom alt oraz wymiary.
2. Uzupełnić tytuł, opis, temat, opcjonalnego autora, rzeczywistą datę publikacji i aktualizacji (`YYYY-MM-DD`), ilustrację i jej opis w JSON.
3. Zmienić status na `published`. Generator wymaga dat i niepustej treści. Autor jest opcjonalny; bez niego podpis, meta author i pole author w Article są pomijane.
4. Uruchomić `npm run build`, obejrzeć lokalnie i uruchomić testy przy działającym serwerze.
5. Publikację online wykonać dopiero w ramach osobno zleconego wdrożenia.

Wspólny szablon: `tools/templates/article.html`; nie zawiera treści artykułu. Po publikacji karta otrzyma datę, opcjonalnego autora i link „Czytaj artykuł”. Daty i autorzy nie są wymyślani dla zapowiedzi.

Pomiar: `generate_lead` pojawia się po odpowiedzi HTTP sukces + `{ok:true}`. Błąd formularza nie tworzy leada; blokada równoczesnego wysłania zapobiega dubletom. Parametry zawierają wyłącznie typ formularza i metodę - bez danych kontaktowych i treści wiadomości. Zachowano istniejący mechanizm zgody. Loader GA działa wyłącznie na domenie produkcyjnej. Punkt odniesienia: [dokumentacja zdarzenia Google Analytics](https://developers.google.com/analytics/devguides/collection/ga4/reference/events#generate_lead).

## 7. Brakujące materiały i działania poza zakresem

- Faktyczna data pierwszej publikacji artykułu online: 30.09.2026. Lokalny podgląd i produkcja mają tę samą datę. Na polecenie użytkownika usunięto autora z widoku, listy i metadanych oraz akapit ze źródłem Akeneo.
- Udokumentowana demonstracja B2B na 10-20 fikcyjnych produktach: pliki wejściowe, screeny kolejnych kroków, eksport, ponowna aktualizacja. Nie zastąpiono jej sfabrykowanym wynikiem.
- Odczyt Search Console, potwierdzenie danych GA4 i oznaczenie zdarzenia jako kluczowego w panelu. Konta nie były zmieniane.
- Wysyłka i odbiór prawdziwego maila po ewentualnej publikacji. Lokalny `mail.php` jest atrapą serwera podglądu.

## 8. Weryfikacja i dalsza praca

`npm run build` tworzy dziesięć stron. `npm test` sprawdza dotychczasowe interakcje. `npm run test:site` sprawdza wszystkie adresy, linki i kotwice, SEO, zgodność stron artykułów z ich statusem, szerokości 320/390/1024/1440, nawigację mobilną oraz sukces, błąd i blokadę dubletów formularza. `npm run test:guides` w kopii tymczasowej sprawdza publikację, metadane, spis treści oraz usunięcie wycofanego artykułu. Zrzuty porównawcze powstają w `/tmp/harmon-site-preview/`.

Całość wdrożono online 30.09.2026 po zatwierdzeniu przez użytkownika. Porównano pliki produkcyjne, wykonano kopię strony i konfiguracji, zachowano wszystkie dotychczasowe pliki oraz konfigurację serwera i poczty. Szczegóły: [raport wdrożenia](DEPLOY-2026-09-30.md).
