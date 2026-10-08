# Pomiar wysłania formularzy Harmon PIM

Adres po poprawnej wysyłce: `https://harmonpim.pl/dziekujemy/`.
Zdarzenie GA4: `generate_lead`, wysyłane do istniejącego strumienia `G-ZP9WLBSRGT`.

## Zalecana konfiguracja GA4 i Google Ads

1. W usłudze GA4 dla harmonpim.pl oznacz `generate_lead` jako kluczowe zdarzenie. Zdarzenie jest już wysyłane przez kod strony, więc nie twórz drugiej reguły generującej je z `form_submit` ani z kliknięcia przycisku. Google opisuje konfigurację w [instrukcji kluczowych zdarzeń](https://support.google.com/analytics/answer/13128484).
2. Połącz właściwe konto Google Ads z tą usługą GA4, jeśli połączenie jeszcze nie istnieje. Utwórz konwersję Google Ads na podstawie `generate_lead`, zgodnie z [instrukcją importu zdarzeń GA4](https://support.google.com/analytics/answer/10632359).
3. Dla pozyskania kontaktu wybierz w Google Ads zliczanie „Jedna”. Jeżeli to cel optymalizacji kampanii, ustaw go jako podstawowy. Sprawdź, czy istniejąca konwersja formularza lub adresu podziękowania nie jest już drugim podstawowym celem tej samej czynności.

Zmiana strony nie oznacza wykonania tych ustawień w panelach Google. Zdarzenie można oznaczyć jako kluczowe przed pojawieniem się go w standardowych raportach. Raporty mogą aktualizować się z opóźnieniem.

Nie dodano kwoty ani waluty konwersji: biznesowa wartość zgłoszenia nie została określona. Do analityki nie przekazujemy imienia, telefonu, adresu e-mail, firmy ani wiadomości.

## Parametry i alternatywa oparta na URL

- `form_name=conversation`: formularz prezentacji w oknie modalnym, dostępny na podstronach.
- `form_name=contact`: formularz kontaktowy.
- `method=website_form`: źródłem zdarzenia jest formularz strony.

Alternatywnie w GA4 można utworzyć osobne zdarzenie na podstawie `page_view`, gdy `page_location` jest równe `https://harmonpim.pl/dziekujemy/`, i zaimportować je do Google Ads. Wybierz jeden główny sposób zliczania. Nie traktuj równocześnie odsłony tego adresu i `generate_lead` jako dwóch kontaktów. Zalecane jest `generate_lead`, ponieważ działa także w trybie awaryjnym bez sessionStorage.

## Kiedy powstaje konwersja

Formularz musi otrzymać poprawną odpowiedź HTTP i JSON `{"ok":true}` z `mail.php`. Dopiero wtedy przeglądarka przechodzi na `/dziekujemy/`. Błąd sieci, walidacji lub wysyłki nie zapisuje konwersji i nie przekierowuje.

Jednorazowe potwierdzenie w sessionStorage zawiera wyłącznie typ formularza i czas. Strona podziękowania akceptuje je przez 10 minut od wysyłki. Po zainicjowaniu GA potwierdzenie jest usuwane i kolejkowane jest jedno `generate_lead`. Nie zmieniono dotychczasowego mechanizmu zgody: jeśli odwiedzający nie wybrał jeszcze opcji cookies, inicjalizacja analityki czeka na jego decyzję. Jeśli wybór nastąpi na podziękowaniu, zdarzenie zostanie wysłane wtedy. Parametry zgód reklamowych nie zostały rozszerzone.

Samodzielne otwarcie lub odświeżenie `/dziekujemy/` po zużyciu potwierdzenia nie wysyła `generate_lead` i ma wyłączoną domyślną odsłonę GA (`send_page_view:false`). Strona ma `noindex, follow` i nie znajduje się w sitemapie. Nie należy dopisywać do niej drugiego tagu automatycznie liczącego każdą odsłonę jako konwersję.

Gdy sessionStorage jest zablokowane, użytkownik pozostaje przy dotychczasowym potwierdzeniu w formularzu, a `generate_lead` powstaje na bieżącej stronie. Jeśli decyzja cookies nastąpi później, zdarzenie czeka w pamięci tej strony. Blokada tagów Google lub opuszczenie strony przed decyzją cookies mogą uniemożliwić pomiar.

Serwerowa odpowiedź potwierdza przyjęcie wiadomości przez mechanizm wysyłki, a nie jej dostarczenie do skrzynki odbiorczej.

## Weryfikacja

`npm run build` i `npm run test:conversions` sprawdzają oba formularze, błędy i ponowienie wysyłki, podwójne kliknięcie, bezpośrednią wizytę, odświeżenie, uszkodzone i wygasłe potwierdzenie, późny wybór cookies oraz blokadę sessionStorage. Test używa produkcyjnego adresu w izolowanej przeglądarce, ale przechwytuje wszystkie żądania i nie wysyła wiadomości ani zdarzeń do Google.

Po konfiguracji kont sprawdź realne zgłoszenie w GA4 oraz dostępność konwersji w Google Ads. Sam test kodu nie potwierdza ustawień ani importu na koncie Google.
