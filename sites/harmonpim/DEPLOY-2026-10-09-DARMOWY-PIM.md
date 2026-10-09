# Publikacja artykułu o darmowym systemie PIM - 09.10.2026

Na polecenie użytkownika opublikowano artykuł „Darmowy system PIM: dostępne rozwiązania, limity i koszty utrzymania” pod adresem `https://harmonpim.pl/poradnik/darmowy-system-pim/`, z datą 09.10.2026 i dostarczoną grafiką.

Zachowano całą przekazaną treść, w tym datę sprawdzenia ofert 08.10.2026, dwie tabele, listy oraz wszystkie 20 odnośników. Nie przeprowadzano ponownej weryfikacji merytorycznej ofert dostawców. Dodano opis i tytuł SEO, dane Article, spis treści z sześcioma sekcjami, responsywne obrazy WebP oraz oryginalny JPEG do podglądu udostępnienia. Końcowy odnośnik prowadzi do formularza kontaktowego zgodnie z materiałem użytkownika.

Wgrano sześć plików: trzy obrazy, HTML artykułu, listę poradnika oraz sitemapę. Artykuł jest pierwszy na liście poradników. Wszystkie pozostałe pliki serwera i konfiguracja zachowały identyczne sumy kontrolne. Nie usuwano plików ani nie restartowano kontenera.

Backup: `/srv/backups/harmon-www/before-free-pim-20261009T172208Z.tar.gz`.
SHA-256: `c71a8d64a10963890adc241a6813033bd7d9980d1f942e9c3ab023886a4b99f9`.

Weryfikacja:

- `npm run build` oraz `npm run test:site` zakończyły się powodzeniem. Test witryny obejmował 14 indeksowalnych stron, linki, metadane, nawigację, cztery szerokości ekranu i formularze z przechwytywaniem wysyłki.
- Osobno porównano cały tekst artykułu i odnośniki z materiałem źródłowym oraz sprawdzono tabele, grafikę, CTA i układ przy 1440, 390 i 320 px.
- Wszystkie sześć publicznych plików zwraca HTTP 200 i ma sumy SHA-256 zgodne z paczką wdrożeniową.
- Przeglądarka potwierdziła publiczny artykuł przy 1440 i 390 px, poprawną datę, wczytaną grafikę i pierwsze miejsce w poradniku. Brak błędów JavaScript. Kontener strony pozostał healthy.

Manifesty, wyniki i zrzuty: `/var/folders/66/j_sdxdmd6_z3d7d_rcrrtrch0000gn/T/harmon-free-pim-20261009-jjtt4dpo/`.
