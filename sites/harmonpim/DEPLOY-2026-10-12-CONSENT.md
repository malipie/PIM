# Zaawansowany Consent Mode - 12.10.2026

Na prośbę użytkownika wspólny tag Google ładuje się teraz bez oczekiwania na kliknięcie w baner. Domyślne zgody są przekazywane przed konfiguracją pomiaru. Bez ważnego zapamiętanego wyboru `analytics_storage`, `ad_storage`, `ad_user_data` i `ad_personalization` mają wartość `denied`. Istniejące ważne decyzje są respektowane. Akceptacja udziela pierwszych trzech zgód, odmowa je odrzuca; personalizacja pozostaje wyłączona.

Pozostał jeden loader Google i zabezpieczenie strony podziękowania: brak ważnego potwierdzenia wysyłki oznacza brak inicjalizacji tagu na tej stronie. Konwersja po udanej wysyłce jest możliwa także przed wyborem lub po odmowie, jako sygnał bez cookies.

W testach sprawdzono oba formularze, brak cookies pomiarowych przed wyborem i po odmowie, parametry zgód wysyłane przez rzeczywistą bibliotekę Google, akceptację, odmowę, brak wyboru, odświeżenia i bezpośrednie wejścia na podziękowanie. Wszystkie wiadomości formularzy i żądania pomiarowe przechwycono. Test nie jest potwierdzeniem odbioru w panelu Google Ads.

Po usunięciu starej konwersji przez użytkownika aktualna konfiguracja Google uruchamia jedną etykietę Ads: `Vgp3CPDEt5kdEPnmxPZE`. Działanie w panelu: „Harmon - wysłanie formularza”, ID `7837966960`.

Wgrano 19 plików: 17 istniejących HTML ze zmienionym wyłącznie adresem JS, alias JS i `assets/js/site.5c3e2bea70b9.js`. Paczkę przygotowano na podstawie aktualnych plików produkcji, dzięki czemu zachowano treści oraz pliki online. Zweryfikowano sumy publicznych plików i nienaruszone konfiguracje serwera. Bez kasowania plików i bez restartowania kontenera.

Backup: `/srv/backups/harmon-www/before-advanced-consent-20261012T064756Z.tar.gz`.
SHA-256: `425e21469f13e99c90ad5d32cc635478fd03df09f65d8ebff966dbbe5617a4b1`.
Manifesty i wyniki: `/tmp/harmon-advanced-consent-20261012`.

Zniknięcie ostrzeżenia o instalacji tagu wymaga osobnego sprawdzenia w panelu Google Ads; wdrożenie nie jest dowodem, że panel zaktualizował diagnostykę.
