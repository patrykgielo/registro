# Usuwanie konta klienta

**Status:** 🟡 U1 gotowe (PR #355, na UAT od v0.13.0-rc46), U2 i U3 przed kodem. Okresy przechowywania potwierdza właściciel z księgową lub prawnikiem.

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
| Zapisane adresy, pojazdy, porzucone koszyki, lista oczekujących, zapytania ze strony | od razu | — |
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
| **U2** | czyszczenie zamówień, wypożyczeń i wizyt po okresie (5) razem z ich wpisami w `audit_logs`, codzienne zadanie, wspólna klasa z zamykaniem firmy (`OrganizationAnonymizationService`); kaucja `collected` w zamkniętej firmie nie może wstrzymywać usunięcia na zawsze (serwer wspólny) | decyzje 1–3 |
| **U3** | „Usuń” w panelu klientów używa tej samej drogi (10) | U1 |

U1 nie obiecuje więcej, niż robi: strona powie, że dane w zamówieniach zostają na czas wymagany prawem.

## U1: ustalenia przed kodem (2026-12-28)

Odczyt kodu dołożył cztery rzeczy, których tabela na górze nie miała:

- Na serwerze sesje są w Redis (`docker-compose.prod.yml`), więc kasowanie z tabeli `sessions` nikogo nie wylogowuje.
  Sesje kończy porównanie hasła przy każdym żądaniu (`App\Http\Middleware\AuthenticateSession` w grupie `web`, zaraz po
  `ResolveTenant`; panele Filament mają odpowiednik z tym samym kluczem sesji).
- `addresses()->delete()` i `vehicles()->delete()` działają tylko w bieżącej firmie, bo modele mają `BelongsToOrganization`.
- Znacznik „żądanie złożone” nie wygasa, więc klient ze starą wiadomością nie poprosi o nową.
- Zmiana danych konta zapisuje starą i nową wartość w `audit_logs`; po usunięciu konta te wpisy też trzeba wyczyścić.

### Kiedy usunięcie jest wstrzymane

Sprawdzane przy żądaniu i drugi raz przy potwierdzeniu, we wszystkich firmach klienta.

| Sprawa | Warunek |
|---|---|
| Zamówienie | status inny niż `completed`, `cancelled`, `refunded` |
| Kaucja | `deposit_status = collected`, niezależnie od statusu zamówienia |
| Prośba o przedłużenie | `pending` przy niezakończonym zamówieniu |
| Wypożyczenie wpisane przez obsługę | status blokujący dostępność (`held`, `pending`, `confirmed`, `active`) |
| Wizyta | `pending` lub `confirmed`, z datą dzisiejszą albo późniejszą |
| Konto firmowe | rola `super-admin`, `admin`, `staff` albo właściciel firmy. `organization_user.role` nie decyduje: to kolumna opisowa i byli pracownicy zostają w niej na zawsze |

Kaucja `pending` przy zakończonym lub anulowanym zamówieniu nie wstrzymuje: nie została pobrana. Klient widzi, co trzeba
zamknąć, i dane kontaktowe wypożyczalni. Sprawa w innej firmie jest opisana ogólnie, bez numeru zamówienia.

### Co znika przy potwierdzeniu

Jedna transakcja z blokadą wiersza użytkownika: konto (wszystkie kolumny z danymi osobowymi i tokenami, nowe losowe hasło),
adresy i pojazdy, koszyki niezamienione w zamówienie, zgłoszenia do listy oczekujących na ten e-mail, zapytania ze strony (wysłane z konta oraz jako gość z tego adresu),
adres i treść wysłanych
wiadomości, adres IP i przeglądarka przy historii zgód, wartości w dzienniku audytu dotyczące konta, token resetu hasła, sesje.
Zostaje jeden wpis `account_anonymized` bez wartości.

Zostają do U2: dane w zamówieniach, wypożyczeniach i wizytach oraz lista wypisanych. Strona i wiadomości mówią o tym wprost.

### Granice

- Link jest ważny 24 godziny, działa raz i tylko dla zalogowanego właściciela konta. W `users` jest skrót tokenu. Treść
  wysłanej wiadomości w historii wysyłek zawiera link, ale bez sesji właściciela nic on nie daje.
- `GET` z wiadomości przenosi token do sesji i przekierowuje na adres bez niego, żeby nie trafił do statystyk, GTM ani
  historii przeglądarki. Strona z przyciskiem nic nie zmienia, usuwa dopiero `POST`.
- Adres zastępczy konta ma losową końcówkę (`deleted_{id}_{losowe}@deleted.local`). Sam numer dałoby się zająć
  rejestracją i na stałe zablokować cudze usunięcie.
- Numer telefonu nie jest weryfikowany, więc SMS-y po numerze czyścimy tylko wtedy, gdy żadne inne konto go nie ma,
  a wpis nie wskazuje na zamówienie, wypożyczenie ani wizytę.
- Zmiana hasła i dokończona zmiana e-maila anulują oczekującą prośbę.
- Na adres z listy wypisanych nie da się wysłać linku. Klient widzi wtedy kontakt do wypożyczalni.
- Link anulowania z wiadomości prowadzi do sekcji usuwania konta w profilu; tam jest przycisk.
- Wiadomość końcowa idzie po zatwierdzeniu transakcji. Jej błąd nie cofa usunięcia.
- Wpis tej ostatniej wiadomości w historii wysyłek trzyma adres do 90 dni, jak każdy inny.
- Zmiana e-maila nie kończy innych sesji: wymaga hasła, więc intruz z samą sesją jej nie zrobi. Sesje kończy zmiana hasła.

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
