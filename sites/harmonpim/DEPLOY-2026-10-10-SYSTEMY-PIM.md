# Artykuł porównujący osiem systemów PIM

Na polecenie użytkownika dodano artykuł „Systemy PIM: porównanie 8 rozwiązań dla e-commerce i B2B” pod adresem `https://harmonpim.pl/poradnik/systemy-pim-porownanie/`, z dostarczoną grafiką `8pim-porownanie.jpeg`.

Użytkownik poprosił o datę poniedziałkową. Ustawiono najbliższy poniedziałek, 12.10.2026, w widocznym polu publikacji, metadanych Article, Open Graph, liście poradników i sitemapie. Artykuł udostępniono od razu podczas wdrożenia 10.10.2026; nie skonfigurowano opóźnionej publikacji. Datę sprawdzenia ofert 10.10.2026 podaną w treści pozostawiono bez zmian.

Zachowano cały tekst, dwie tabele, osiem opisów systemów i wszystkie 24 odnośniki. Nie przeprowadzano ponownej weryfikacji merytorycznej ofert. Dodano metadane SEO, spis treści z pięcioma sekcjami, opisy alternatywne i responsywne obrazy WebP. Oryginalny JPEG jest używany do podglądu udostępniania. Artykuł jest pierwszy w poradniku.

Wdrożono sześć plików: trzy obrazy, HTML artykułu, listę poradnika i sitemapę. Pozostałe pliki witryny i konfiguracja serwera zachowały identyczne sumy kontrolne. Nie usuwano starszych plików i nie restartowano kontenera.

Backup: `/srv/backups/harmon-www/before-pim-comparison-20261010T211037Z.tar.gz`.
SHA-256: `44c8cc8e76347aa78c796a8d3a953c3c38becbed0045ca88a3ad09970b8c3a3e`.

Weryfikacja:

- Build oraz `npm run test:site` przeszły dla 16 indeksowalnych stron. Sprawdzono linki wewnętrzne, kotwice, metadane, nawigację, cztery szerokości ekranu i formularze z przechwytywaniem wysyłki.
- Porównano tekst i odnośniki z materiałem użytkownika. Sprawdzono osiem wierszy tabeli systemów, obie tabele, grafikę, CTA, kolejność wpisów i poniedziałkową datę.
- Układ nowego artykułu sprawdzono przy 1440, 390 i 320 px, bez przewijania całej strony w poziomie i bez błędów JavaScript. Tabele przewijają się we własnych kontenerach.
- Wszystkie sześć publicznych plików zwraca HTTP 200 i ma sumy SHA-256 zgodne z paczką.
- W przeglądarce potwierdzono publiczny wpis przy 1440 i 390 px, wczytaną grafikę, dwie tabele, datę 12.10.2026 i pierwsze miejsce w poradniku. Kontener healthy.

Manifesty, wyniki i zrzuty: `/var/folders/66/j_sdxdmd6_z3d7d_rcrrtrch0000gn/T/harmon-pim-comparison-20261012-mec41iiw/`.
