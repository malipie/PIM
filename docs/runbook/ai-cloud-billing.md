# Harmon Cloud AI — rozliczenia operatora

## Uruchomienie współdzielonego rejestru

Limity lokalne są liczone w PostgreSQL każdego tenanta. Globalna rezerwacja i centralna ewidencja wykorzystania działają na jednym trwałym rejestrze Redis platformy. Wszystkie instancje finansowane przez Harmon muszą wskazywać ten sam rejestr.

1. Wygeneruj losowe hasło rejestru (`openssl rand -hex 32`). Zapisz je jako `AI_BILLING_REDIS_PASSWORD` w chronionym pliku środowiska platformy.
2. Uruchom usługę `ai-billing` z `docker-compose.platform.yml`. Wolumen `ai_billing_data` i AOF muszą pozostać trwałe podczas aktualizacji. Usługa jest dostępna na prywatnej sieci Docker pod aliasem `pim-platform-ai-billing`, bez portu publicznego.
3. Ustaw `AGENT_CLOUD_BUDGET_DSN` w środowisku API platformy oraz tenantów, np. `redis://:HASLO@pim-platform-ai-billing:6379/0`. Ten sam DSN w pliku wspólnym służy przy generowaniu nowych plików środowiska tenantów. Istniejące instancje wymagają uzupełnienia własnego pliku środowiska.
4. Zaloguj się jako `platform_operator`, otwórz **Instancje → Rozliczenia AI platformy**, skonfiguruj globalny miesięczny limit tokenów i włącz finansowanie.
5. W tej samej zakładce nadaj uprawnienie wybranemu tenantowi i sprawdź jego plan. Cloud i Cloud Pro dziedziczą limity abonamentu, Enterprise wymaga indywidualnej puli. Opcjonalne limity indywidualne mają pierwszeństwo. Zmiany planu i statusu w rejestrze platformy aktualizują uprawnienie AI.
6. Ustaw w chronionym środowisku tego tenanta `AGENT_CLOUD_TENANT_CODE` na jego kod, `AGENT_CLOUD_API_KEY` na zarządzany sekret Anthropic i `AGENT_CLOUD_ENABLED=1`. Klucz przekazywany jest do API i workerów ze środowiska runtime. Pozostałe instancje stosują BYOK, jeśli tak zostały skonfigurowane.

Puste lub niedostępne centralne ustawienia skutkują odmową finansowanego wywołania. Rozliczenia BYOK nie obciążają globalnego limitu Harmon. Zamknięcie finansowania w panelu operatora zatrzymuje nowe płatne żądania, a wcześniej zajęte rezerwacje pozostają rozliczalne.

## Raport i taryfy

Panel platformy prezentuje wykorzystanie względem tenanta, planu, modelu i źródła finansowania. Wewnętrzny koszt jest liczony według rzeczywistego usage dostawcy i obowiązującej taryfy. Taryfy podaje się w USD za milion tokenów wejścia, wyjścia, cache read i cache write. Każda nowa taryfa potrzebuje unikalnej wersji, bieżące rezerwacje przechowują własny snapshot.

Przychód za dany miesiąc jest opcjonalną konfiguracją operatora w USD. Wynik finansowany przez Harmon = przychód minus koszt wywołań Cloud. Rozliczenia BYOK są wykazane osobno. Dopasuj taryfy do warunków rozliczeniowych dostawcy.

## Odzyskiwanie i korekty

`pim:agent:reconcile KOD` ponawia oczekujące rozliczenia rezerwacji centralnych. Potwierdzony brak opłaty może zostać uwzględniony przez `--release=UUID --reason=...`. Potwierdzone usage dostawcy można rozliczyć przez `--charged=UUID --provider-message=ID --input=N --output=N --cache-read=N --cache-write=N --reason=...`.

Każda odpowiedź jest zapisywana lokalnie. Worker `scheduler_ai_billing` co pięć minut ponawia oczekujące raporty i rozliczenia. W razie niepewnego wyniku żądania rezerwacja pozostaje zachowana do potwierdzenia usage dostawcy.

Dane finansowe są dostępne wyłącznie w panelu platformy. API tenantów używa tokenów AI.

## Dodatkowe pakiety

Klient może zgłosić zakup 1, 5 lub 10 mln tokenów w ustawieniach AI. Operator sprawdza płatność w używanym systemie fakturowania, wybiera oczekujące zgłoszenie w panelu rozliczeń platformy, wpisuje unikalny identyfikator potwierdzonej płatności, datę ważności (początek dnia UTC), uzasadnienie i potwierdza weryfikację. Dopiero ta operacja przydziela tokeny. Ponowienie z tym samym identyfikatorem i tymi samymi danymi jest idempotentne. Zgłoszenie można anulować przed potwierdzeniem. Promocje i dodatnie korekty przydziela się ręcznie z własnym identyfikatorem i uzasadnieniem. Historia przydziałów jest zachowana w centralnym rejestrze i audycie.

Dodatkowa pula zwiększa dostępne tokeny w miesiącu, a limity ruchome i wspólny globalny limit pozostają obowiązujące. Dane płatności, uzasadnienia i identyfikatory operacji operatora pozostają w panelu platformy.
