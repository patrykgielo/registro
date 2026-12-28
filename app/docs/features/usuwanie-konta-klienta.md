# Usuwanie konta klienta

**Status:** 🔵 specyfikacja 2026-12-28, przed kodem. Okresy przechowywania potwierdza właściciel z księgową lub prawnikiem.

Dotyczy `/moje-konto/bezpieczenstwo` → „Usuń moje konto” i usuwania klienta w panelu.

## Stan dziś (odczyt kodu)

| # | Problem | Skutek |
|---|---|---|
| 1 | Żądanie woła `EmailService::send()`, której nie ma | błąd 500; żądanie zapisuje się bez wiadomości, więc klient nie może go dokończyć |
| 2 | Potwierdzenie najpierw zmienia dane, potem woła tę samą metodę, bez transakcji | dane zmienione, błąd 500, przeglądarka dalej zalogowana |
| 3 | Link anulowania w wiadomości to GET, trasa przyjmuje POST | błąd 405 |
| 4 | Zostają PESEL, NIP, REGON, KRS, firma i adres do faktury na koncie | tekst na stronie obiecuje anonimizację wszystkich danych |
| 5 | Zamówienia, wypożyczenia i wizyty zachowują imię, adres, telefon, PESEL i numer dokumentu | j.w. |
| 6 | Nic nie sprawdza otwartych zamówień, kaucji ani nieopłaconych kwot | klient może zniknąć z niezwróconym sprzętem |
| 7 | Pracownik i właściciel mogą tak usunąć swoje konto | firma traci konto administracyjne |
| 8 | Token nie wygasa, `remember_token` zostaje, inne sesje działają | konto usunięte, dostęp nie |
| 9 | Anonimizacja zapisuje stare dane do `audit_logs` | kopia danych powstaje w chwili usuwania |
| 10 | „Usuń” w panelu klientów to trwałe skasowanie: przy zamówieniach błąd bazy, bez zamówień kaskada przez wszystkie firmy klienta | trzeci, sprzeczny sposób usuwania |

## Zasada

Usunięcie konta to **anonimizacja warstwami**: od razu znika wszystko, co nie ma podstawy, a reszta zostaje na czas określony
prawem i jest odcięta od konta. Klient dostaje wiadomość, co zostało i dlaczego. Administratorem danych jest wypożyczalnia,
Registro wykonuje jej decyzję, więc okresy są ustawieniem z rozsądną wartością domyślną.

## Co dzieje się z danymi (propozycja)

| Dane | Kiedy znikają | Podstawa zachowania |
|---|---|---|
| Konto: imię, e-mail, telefon, adresy, dane firmy, PESEL, tokeny, zgody marketingowe na koncie | od razu | — |
| Zapisane adresy, pojazdy, porzucone koszyki, lista oczekujących | od razu | — |
| Historia wysłanych e-maili i SMS-ów | od razu treść i adres; reszta po 90 dniach jak dziś | — |
| PESEL i numer dokumentu w zamówieniu | po rozliczeniu zamówienia (zwrot sprzętu i kaucji, brak sporu) | roszczenia o zwrot lub szkodę |
| Imię, adres, telefon w zamówieniu, wypożyczeniu i wizycie | po okresie roszczeń; propozycja 3 lata od końca roku | przedawnienie roszczeń |
| Dane na dokumentach księgowych: nabywca, kwoty, daty | po okresie podatkowym; dziś w konfiguracji 6 lat | przepisy podatkowe i o rachunkowości |
| Dowód zgód (regulamin, RODO) | razem z zamówieniem, którego dotyczą | obrona przed roszczeniami |
| Dziennik audytu | dane osobowe klienta czyszczone, sam fakt zdarzenia zostaje | rozliczalność |
| Lista wypisanych (e-mail, telefon) | zostaje jako skrót, nie adres | dowód sprzeciwu wobec marketingu |

Kod ma dziś 6 lat dla konsumentów i 3 dla firm (`config/retention.php`), a domyślna treść zgody w kasie mówi o 5 latach.
Po decyzji wszystkie trzy miejsca muszą mówić to samo.

## Przebieg

1. Klient podaje hasło i potwierdza. Gdy ma otwarte zamówienie, wypożyczenie, kaucję lub dopłatę, dostaje listę tego, co trzeba
   najpierw zamknąć. Konta z rolą pracownika lub właściciela są odsyłane do administratora.
2. Wiadomość z linkiem ważnym 24 godziny. Link otwiera stronę z przyciskiem; samo wejście (np. skanera poczty) niczego nie usuwa.
3. Po potwierdzeniu: transakcja, wylogowanie wszystkich sesji, wiadomość na dotychczasowy adres z listą zachowanych danych, wpis
   `account_anonymized` w dzienniku audytu bez starych wartości.
4. Dane zachowane do czasu usuwa codzienne zadanie, z trybem próbnym i raportem.
5. Anulowanie działa z profilu i z wiadomości, do chwili potwierdzenia.

Klient z kontem w kilku wypożyczalniach na jednym serwerze: konto jest wspólne, więc strona mówi o tym wprost przed
potwierdzeniem, a czyszczenie obejmuje każdą firmę osobno.

## Podział na paczki

| Paczka | Zakres | Zależy od |
|---|---|---|
| **U1** | naprawa przebiegu (1–3, 6–9), usunięcie danych z konta (4), blokada otwartych spraw i kont pracowników, prawdziwe teksty na stronie i w wiadomościach, koniec innych sesji także po zmianie hasła | — |
| **U2** | czyszczenie zamówień, wypożyczeń i wizyt po okresie (5), codzienne zadanie, wspólna klasa z zamykaniem firmy (`OrganizationAnonymizationService`) | decyzje 1–3 |
| **U3** | „Usuń” w panelu klientów używa tej samej drogi (10) | U1 |

U1 nie obiecuje więcej, niż robi: strona powie, że dane w zamówieniach zostają na czas wymagany prawem.

## Decyzje właściciela

| # | Pytanie | Propozycja |
|---|---|---|
| 1 | Jak długo trzymać dane w zamówieniach pod roszczenia? | 3 lata od końca roku; 6 lat to obecna, ostrożniejsza wartość |
| 2 | Kiedy kasować PESEL i numer dokumentu? | po rozliczeniu zamówienia, także bez usuwania konta |
| 3 | Dokumenty księgowe: jaki okres i które pola? | 5 lat od końca roku, w którym upłynął termin podatku (w kodzie 6 z zapasem) — **potwierdza księgowa** |
| 4 | Czy usunięcie ma się dziać od razu po potwierdzeniu, czy po kilku dniach na zmianę zdania? | od razu; link jest już drugim potwierdzeniem |

Termin na odpowiedź na żądanie usunięcia: miesiąc, z możliwością przedłużenia o dwa po zawiadomieniu klienta (art. 12 RODO).

## Testy (minimum)

Cały przebieg z wiadomościami; blokada przy otwartym zamówieniu; konto pracownika; wygasły i cudzy token; dwa żądania po sobie;
sesje i „zapamiętaj mnie”; brak starych danych w `audit_logs`; klient dwóch firm; każde pole z tabeli danych osobowych ma decyzję
(test porównuje listę kolumn, więc nowe pole z danymi osobowymi go wywróci).
