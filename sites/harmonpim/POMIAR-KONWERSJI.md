# Pomiar formularzy Harmon PIM

## Aktualna konfiguracja - 12.10.2026

Jeden tag Google ma połączone miejsca docelowe GA4 `G-ZP9WLBSRGT` i Google Ads `AW-18502202233`. Kod strony ładuje bibliotekę Google raz. Połączenie miejsc docelowych sprawdzono w panelu Google.

Do 12.10.2026 w Ads skonfigurowana była konwersja „Przesłanie formularza kontaktowego”, ID `7830869677`, z warunkiem: URL zaczyna się od `harmonpim.pl/dziekujemy`. Historyczna etykieta konwersji: `DSd7CK2thpYdEPnmxPZE`. Zdarzenie `generate_lead` jest nadal wysyłane do GA4, ale nie jest obecnie źródłem tej konwersji Ads.

Nie importuj `generate_lead` jako drugiej głównej konwersji tej samej wysyłki. Wcześniejsza instrukcja importu GA4 została zastąpiona tym opisem, ponieważ w panelu skonfigurowano już bezpośredni pomiar Ads przez URL.

12.10.2026 użytkownik zastąpił stare działanie nowym „Harmon - wysłanie formularza”, ID `7837966960`. Aktualny tag uruchamia etykietę `Vgp3CPDEt5kdEPnmxPZE`; po usunięciu starego działania test wykrywa jedną konwersję Ads na wysyłkę.

## Zabezpieczenie przed fałszywą konwersją

- Oba formularze przechodzą na `/dziekujemy/` dopiero po odpowiedzi HTTP sukces i JSON `{"ok":true}` z `mail.php`.
- Potwierdzenie w sessionStorage zawiera wyłącznie typ formularza i czas. Jest ważne 10 minut i zużywane jednorazowo.
- Bez ważnego potwierdzenia biblioteka Google w ogóle nie jest ładowana na stronie podziękowania. Dotyczy to samodzielnego wejścia, odświeżenia po naliczeniu oraz uszkodzonych i wygasłych potwierdzeń. Wyłączenie samej odsłony GA4 nie wystarcza do ochrony automatycznej reguły URL Google Ads.
- Błąd wysyłki i podwójne kliknięcie nie tworzą dodatkowej konwersji.
- Podziękowanie ma `noindex, follow` i nie występuje w sitemapie.

Jeśli sessionStorage jest niedostępne, pozostaje potwierdzenie w formularzu i zdarzenie GA4 na stronie formularza. Konwersja Ads przez URL nie powstanie w tym trybie. Nie tworzymy automatycznie drugiego mechanizmu pomiaru tego samego zgłoszenia.

## Zgody i dane

Baner ma dwa przyciski: „Tylko niezbędne” odmawia zgody na analitykę i pomiar reklam, a „Akceptuję wszystkie” udziela obu zgód. Zapis `harmon-zgody-v2` obowiązuje przez 180 dni. Dawne `harmon-zgoda-analityka` nie jest interpretowane jako zgoda reklamowa. Odwiedzający wybiera ponownie; ustawienia można zmienić w stopce. Wcześniej zapisane zgody z wersji z osobnymi kategoriami pozostają ważne do zmiany decyzji lub wygaśnięcia.

- Analityka steruje `analytics_storage`.
- Pomiar reklam steruje `ad_storage` i `ad_user_data`.
- `ad_personalization` pozostaje `denied`, a sygnały personalizacji są wyłączone.
- Od 12.10.2026 biblioteka Google ładuje się od razu w zaawansowanym Consent Mode. Przed wyborem wszystkie cztery zgody pomiarowe mają wartość `denied`, chyba że istnieje ważna zapamiętana decyzja. Przed wyborem i po odmowie Google może otrzymywać sygnały bez cookies. Zapis zgód następuje przed inicjalizacją pomiaru. To nie oznacza pełnej atrybucji pojedynczego zgłoszenia.

Zdarzenie `generate_lead` ma parametry `form_name=contact` albo `conversation` i `method=website_form`. Kod nie przekazuje do niego danych wpisanych w formularz. Nie dodaje też wartości pieniężnej zgłoszenia. Panel Ads miał ustawioną domyślną wartość 1 zł i zliczanie wszystkich konwersji; te ustawienia nie były zmieniane podczas poprawki strony. Dla pozyskania kontaktu zalecane jest zliczanie „Jedna”.

Nagłówek CSP dopuszcza konkretne adresy pomiarowe Google Ads oraz ramkę Google Tag Manager. Nie wprowadzono `unsafe-inline` ani `unsafe-eval` dla skryptów.

## Sprawdzenie przed włączeniem kampanii

09.10.2026 użytkownik potwierdził odbiór danych zrzutem diagnostyki Tag Assistant: „To działanie powodujące konwersję przesyła dane do Google Ads”, dla działania `7830869677`. Poniższe kroki służą również do ponownej weryfikacji po przyszłych zmianach.

1. W Google Ads otwórz Cele > Konwersje > Podsumowanie > „Harmon - wysłanie formularza” (źródło: Witryna), następnie „Rozwiąż problemy”.
2. W Tag Assistant połącz się z `https://harmonpim.pl/kontakt/`. Testuj w przeglądarce bez blokowania skryptów reklamowych.
3. Kliknij „Akceptuję wszystkie”, wypełnij i wyślij jedno zgłoszenie oznaczone jako test. Ta czynność wyśle prawdziwą wiadomość przez formularz.
4. Potwierdź w Tag Assistant uruchomienie konwersji `AW-18502202233/Vgp3CPDEt5kdEPnmxPZE` na podziękowaniu. Odświeżenie nie może uruchomić jej ponownie.
5. Zakończ diagnostykę i sprawdź stan konwersji w Ads. Google podaje, że aktualizacja po diagnostyce może potrwać około 30 minut. „Brak konwersji w ostatnim czasie” może oznaczać poprawnie zweryfikowany pomiar przed pierwszym pozyskanym kontaktem z reklam. Test bez kliknięcia reklamy nie musi zwiększyć licznika konwersji przypisanych kampanii.
6. Sprawdź, że kampania wykorzystuje właściwe główne działanie z witryny. Drugie działanie „Formularz kontaktowy - prześlij” dotyczy formularzy hostowanych przez Google i nie jest potwierdzeniem działania formularza na harmonpim.pl.

## Testy techniczne

- `npm run test:conversions`: oba formularze, błędy, powtórzenia, ważność potwierdzeń, oba przyciski zgód, ponowny wybór po starym banerze i wycofanie zgody.
- `npm run test:google-ads`: aktualna biblioteka i konfiguracja Google, produkcyjny nagłówek CSP, oba formularze, właściwa etykieta Ads, jeden identyfikator konwersji mimo wielu żądań transportowych, GA4, bezpośrednie wizyty i odświeżenia. Wszystkie żądania pomiarowe i pocztowe są przechwytywane. Ten test nie wysyła sztucznych konwersji do Google i nie zastępuje potwierdzenia odbioru w panelu.

Źródła: [konwersje przez URL](https://support.google.com/google-ads/answer/12676738?hl=pl), [weryfikacja w Tag Assistant](https://support.google.com/google-ads/answer/10989978?hl=pl), [CSP Google](https://developers.google.com/tag-platform/security/guides/csp), [Consent Mode](https://support.google.com/analytics/answer/13802165).
