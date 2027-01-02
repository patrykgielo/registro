# Przegląd biznesowy panelu administracyjnego

**Dla właścicieli firm/personelu:** ta strona to praktyczny przewodnik
operacyjny na co dzień — nie dokument architektury Filament. Opisuje
czynności, które faktycznie klika administrator lub członek personelu:
potwierdzenie zamówienia, oznaczenie odbioru przedmiotu, zatwierdzenie/
anulowanie wizyty, obsługę kaucji zabezpieczającej oraz zarządzanie zwrotami
dla klientów. Szczegóły techniczne maszyny stanów każdego modelu znajdują się
w [Development → Status Machines](../architecture/status-machines.md).

## Panele

Istnieją dwa panele Filament. `/platform` jest dostępny wyłącznie dla
super-admina i zarządza sprawami przekrojowymi (organizacje, ewidencja
opłat za dostęp, statystyki całej platformy). Otwiera się pod głównym
adresem platformy, hasłem i kodem z telefonu. `/admin` to panel per-tenant, w którym
odbywają się codzienne operacje biznesowe — dostęp ograniczony do
uwierzytelnionej organizacji.

To, które zasoby widzi administrator/personel w `/admin`, zależy od
**modułów** danego tenanta (`Organization::hasModule($key)` — niewidoczne w
nawigacji + 403 na trasach, jeśli moduł jest wyłączony dla danego tenanta):

| Moduł | Zasoby objęte kontrolą | Domyślnie włączony dla |
|--------|-----------------|-----------------|
| `rentals` | Orders, Rentals | Branża wypożyczalni sprzętu; `booking_type: item_rental` lub `both` |
| `bookings` | Appointments | Auto-detailing, usługi ogólne; `booking_type: time_slot` lub `both` |
| `customers` | Customers | Jawne nadpisanie lub domyślne ustawienie branży |
| `services` | Services | Wszystkie branże |
| *(brak — rdzeń)* | Dashboard, System Settings, Maintenance Settings | Zawsze widoczne |

`Statistics` i `AnalyticsOverview` całkowicie omijają kontrolę modułową i
opierają się wyłącznie na sprawdzaniu ról (admin + super-admin).

## Przetwarzanie zamówień (moduł `rentals`)

To główny przepływ "zatwierdź i zrealizuj wypożyczenie". `OrderResource` w
`/admin`: zamówień **nie można** tworzyć ręcznie (`canCreate: false` — powstają
wyłącznie z publicznego checkoutu) ani usuwać, i nie można ich edytować po
osiągnięciu stanu końcowego (`completed`, `cancelled`, `refunded`).

| Akcja biznesowa | Dostępna, gdy status zamówienia to | Rezultat | Klient powiadomiony? |
|---|---|---|---|
| Potwierdź zamówienie | `paid` albo `pending_payment` z płatnością przy odbiorze, przed terminem potwierdzenia | → `confirmed` | Tak — `OrderConfirmedNotification` |
| Odnotuj wpłatę (płatność przy odbiorze) | `pending_payment` (przed terminem potwierdzenia) lub `confirmed`, bez odnotowanej wpłaty | → `paid`, a zamówienie już potwierdzone zostaje w `confirmed` | Tak — `OrderPaidNotification` |
| Oznacz jako w toku | `confirmed` | → `in_progress` | Nie |
| Oznacz jako zakończone (przedmiot zwrócony) | `in_progress` | → `completed` | Nie |
| Anuluj zamówienie | `pending_payment`, `paid` lub `confirmed` | → `cancelled` (wymaga podania powodu; osobno można napisać wiadomość dla klienta) | Tak — `OrderCancelledNotification` |
| Przetwórz zwrot | `completed` | → `refunded` (stan końcowy) | Brak automatycznego powiadomienia; ręczny proces administracyjny, brak wywołania API zwrotu P24 |

Przycisk anulowania w Filament celowo **nie pojawia się** dla `in_progress`
— ścieżka anulowania tego stanu jest zarezerwowana dla wyjątkowych scenariuszy
wymuszonego offboardingu (np. zamykania konta tenanta) i jest wywoływana
programowo przez `OrderService::cancel()`, a nie przez standardową akcję
wiersza. Zobacz [Cancellation](customer-journey-cancellation.md) po pełny
opis tego, kto może anulować i skąd.

### Zamówienie z płatnością przy odbiorze

1. Po złożeniu zamówienia sprzęt jest zablokowany dla klienta, a firma dostaje e-mail z terminem potwierdzenia.
   Masz 48 godzin (czas ustawia się w Ustawieniach systemu, zakładka Checkout), ale najpóźniej do 20:00 w dniu przed
   odbiorem. Wyjątek: zamówienie na dziś albo złożone po 18:00 na jutro potwierdź do zamknięcia oddziału w dniu odbioru.
   Wpisz przy oddziale godziny otwarcia; bez nich, albo gdy oddział jest wtedy zamknięty, ten termin to 18:00. Masz zawsze
   co najmniej 2 godziny.
2. Kliknij „Potwierdź”. Zamówienie przestaje wygasać, sprzęt czeka na klienta, a klient dostaje e-mail. Termin jest też na
   liście zamówień, pod statusem. Bez potwierdzenia zamówienie anuluje się samo, a sprzęt wraca do oferty.
   Jeśli oddział jest zamknięty w dniu odbioru, okno potwierdzenia o tym uprzedzi: ustal wtedy z klientem, jak odbierze sprzęt.
3. Gdy klient przyjdzie, kliknij „Odnotuj wpłatę”.
4. Przycisk „Wydano klientowi” pojawia się po odnotowaniu wpłaty.

Jeśli klient zapłacił, zanim zamówienie potwierdzono, odnotuj wpłatę od razu: to także zatrzymuje wygasanie.

### Jak znaleźć zamówienia na liście

Nad listą zamówień kliknij ikonę filtrów, wybierz wartości i zatwierdź.

| Filtr | Co pokazuje |
|---|---|
| Oddział | zamówienia z odbiorem albo pozycją w wybranym oddziale, także wyłączonym |
| Status | zamówienia w jednym albo kilku zaznaczonych statusach, np. „Opłacone” i „Sprzęt u klienta” |
| Od, Do | zamówienia złożone w podanym okresie |
| Status kaucji | zamówienia z wybranym stanem kaucji |

Filtr i kolumna „Oddział” pojawiają się, gdy firma ma co najmniej dwa oddziały. Kolumna dodaje do nazwy „(zamknięty)”,
„(wyłączony)” albo „(usunięty)”, a przy zamówieniu bez oddziału pokazuje kreskę. Tak samo opisany „Oddział odbioru” jest na górze strony
zamówienia; przy jednym oddziale widać go tylko wtedy, gdy oddział tego zamówienia usunięto. Ustawione filtry są w adresie strony, więc taki widok można zapisać w zakładkach.

### Poprawiony diagram stanów zamówienia (widok biznesowy)

```mermaid
flowchart TD
    START([Public checkout]) --> PP[pending_payment]

    PP -->|P24 webhook| PAID[paid]
    PP -->|Admin: Anuluj / brak potwierdzenia w terminie| CANCELLED[cancelled]
    PP -->|Admin: Potwierdź\n(płatność przy odbiorze)| CONF[confirmed]

    PAID -->|Admin: Potwierdź| CONF
    PAID -->|Admin: Anuluj| CANCELLED

    CONF -->|Admin: Oznacz w toku| IP[in_progress]
    CONF -->|Admin: Anuluj| CANCELLED

    IP -->|Admin: Zakończ| COMP[completed]
    IP -.->|Wymuszony offboarding — wyjątkowy,\nniedostępny w standardowym UI| CANCELLED
    COMP -.->|ręcznie| REF[refunded]

    CANCELLED -.->|TYLKO rekoncyliacja — wymaga istniejącego\nwiersza Payment(status=success)| PAID

    subgraph DEPOSIT ["Ścieżka kaucji — aktywna od stanu 'paid'"]
        direction LR
        DP[pending] -->|collect_deposit| DC[collected]
        DC -->|return_deposit| DR[returned]
        DC -->|"forfeit_deposit (wymaga powodu)"| DF[forfeited]
    end

    PAID -.->|start cyklu życia kaucji| DP

    PAID -.->|emituje event OrderPaid| NP["OrderPaidNotification\nKlient + Właściciel organizacji"]
    CONF -.->|emituje event OrderConfirmed| NC["OrderConfirmedNotification\nKlient"]
    CANCELLED -.->|emituje event OrderCancelled| NK["OrderCancelledNotification\nKlient"]

    style PP fill:#64748b,color:#fff
    style PAID fill:#2563eb,color:#fff
    style CONF fill:#7c3aed,color:#fff
    style IP fill:#d97706,color:#fff
    style COMP fill:#16a34a,color:#fff
    style CANCELLED fill:#dc2626,color:#fff
    style REF fill:#ea580c,color:#fff
```

Poprawia to dwa przejścia, których brakowało w oryginalnym diagramie panelu
administracyjnego (zweryfikowane względem
`app/StateMachines/OrderStatusStateMachine.php`): przerywaną ścieżkę
wymuszonego offboardingu `in_progress → cancelled` oraz przerywaną ścieżkę
rekoncyliacji `cancelled → paid` (zabezpieczoną — dozwoloną tylko wtedy, gdy
zweryfikowany rekord `Payment` już istnieje).

## Zarządzanie kaucją (deposit)

Celowo pominięta w sumie faktury — to zwrotna kaucja zabezpieczająca, nigdy
nie pobierana przez Przelewy24, odbierana fizycznie przy odbiorze.

| Akcja biznesowa | Wymaga | Rezultat |
|---|---|---|
| "Pobrano kaucję" | `deposit_status = pending` | → `collected`, zapisywany znacznik czasu |
| "Zwrócono kaucję" | `deposit_status = collected` | → `returned`, zapisywany znacznik czasu |
| "Kaucja przepadła" | `deposit_status = collected` | → `forfeited` (nieodwracalne) |
| Częściowy zwrot | `deposit_status = collected` | → `partial_return` |

## Przetwarzanie wizyt (moduł `bookings`)

`AppointmentResource`: administrator/personel może przeglądać; tylko admin
może edytować status. Formularz wizyty wspiera bezpośrednio tworzenie
klienta w locie (inline).

| Akcja biznesowa | Efekt | Klient powiadomiony? |
|---|---|---|
| Potwierdź wizytę | `pending → confirmed` | Tylko SMS (`APPOINTMENT_CONFIRMED`) — **dla tego przejścia nie istnieje żaden e-mail** |
| Anuluj wizytę | dowolny status aktywny → `cancelled`, brak ograniczeń polityki dla admina | E-mail + SMS (`AppointmentCancelledNotification`) |
| Oznacz jako zakończoną | dowolny status aktywny → `completed`, ustawia `completed_at` | Nie |
| Zmiana terminu (zmiana pola daty/godziny) | emituje `AppointmentRescheduled` | E-mail + SMS |

`mutateFormDataBeforeSave` waliduje przy każdym zapisie: jeśli członek
personelu nie posiada roli `staff`, lub jeśli nowa data/godzina/personel
koliduje z istniejącą rezerwacją, zapis zostaje zablokowany trwałym
powiadomieniem typu danger (`$this->halt()`) — formularz pozostaje otwarty z
widocznymi nieprawidłowymi danymi, tak aby administrator mógł je poprawić.

## Przetwarzanie wypożyczeń (moduł `rentals`, cykl życia przedmiotu fizycznego)

`RentalResource`: tylko admin/super-admin.

| Akcja biznesowa | Dostępna, gdy | Rezultat |
|---|---|---|
| Potwierdź | `Held` lub `Pending` | → `Confirmed` |
| Oznacz jako odebrane | `Confirmed` | → `Active` |
| Oznacz jako zwrócone | `Active` | → `Returned` |
| Anuluj | jeszcze nie `Returned`/`Cancelled`/`Expired` | Wymaga podania powodu → `Cancelled` |

Listę wypożyczeń zawęzisz filtrami „Oddział” (od dwóch oddziałów), „Status” (kilka naraz) i „Przedmiot”. Kolumna
„Oddział” pokazuje kreskę, gdy wypożyczenie nie ma oddziału albo oddział usunięto.

Wszystkie zmiany stanu wypożyczenia to zwykłe wywołania `$record->update()`
— **żadne eventy nie są emitowane i żadne powiadomienia dla klienta nie są
wysyłane przy żadnej administracyjnej akcji na wypożyczeniu.** Obsługa
kaucji dla tych wierszy odbywa się przez powiązane `Order` (patrz wyżej), a
nie przez sam rekord `Rental`.

## Oddziały (Lokalizacje)

Zakładka **Ustawienia → Lokalizacje**. Służy do opisania fizycznych punktów firmy —
adresu, godzin, kontaktu i zdjęć — i pokazania ich klientowi na stronie.

Sprzęt ma stan osobno w każdym oddziale, a klient wybiera oddział w [pasku kontaktu](oferta-na-stronie.md#pasek-kontaktu).

### Co wypełniasz i co z tego widzi klient

| Pole w panelu | Gdzie trafia |
|---|---|
| Nazwa | nagłówek karty na stronie |
| Symbol (np. `MMZ`) | plakietka przy nazwie |
| Ulica, budynek, kod, miasto | linia adresu na karcie |
| Opis | akapit na karcie, skracany do 120 znaków |
| Godziny otwarcia, inne godziny w wybrane dni | lista na karcie oraz „Otwarte do…” i cały tydzień w [pasku kontaktu](oferta-na-stronie.md#pasek-kontaktu) |
| Telefon, e-mail | klikalne odnośniki na karcie |
| Zdjęcie siedziby | zdjęcie nagłówkowe karty |
| Galeria | pasek do 4 miniatur z licznikiem „+N" |
| Lokalizacja na mapie | przycisk „Wyznacz trasę” |

Oddział **nie ma własnej podstrony** — istnieje wyłącznie jako karta w siatce na stronie CMS.

### Trzy rzeczy, o których trzeba pamiętać

**1. Wybierz, które oddziały widać.** W sekcji „Oddziały” na stronie ustaw „Wszystkie aktywne”, a nowy oddział pojawi się sam. Przy
„Wybrane ręcznie” dopisz go do listy. Sekcje dodane wcześniej mają ustawione „Wybrane ręcznie”.

**2. Żeby ukryć oddział, odznacz „Aktywna”.** Znika ze strony i z wyboru oddziału, a jego dane zostają w panelu.

**3. Pierwszy oddział zostaje główny automatycznie**, a ostatniego aktywnego nie zamkniesz — firma zawsze ma
co najmniej jedną siedzibę.

### Jak zamknąć oddział

Oddział, w którym firma przestaje pracować, zamykasz. Jego nazwa zostaje przy dawnych zamówieniach
i wypożyczeniach, a sprzęt przenosisz do innych oddziałów albo wycofujesz.

1. W **Ustawienia → Lokalizacje** kliknij **Zamknij oddział** w wierszu oddziału. Ten sam przycisk jest
   na samym dole strony edycji oddziału.
2. Kliknij **Wstrzymaj nowe zamówienia**. Klienci nie mogą już wybrać tego oddziału, a przyjęte zamówienia
   działają dalej. Dla oddziału głównego najpierw wskaż inny główny („Ustaw jako główną” na liście).
3. Dokończ niezakończone zamówienia i wypożyczenia. Strona pokazuje, ile ich jest, i otwiera gotowe listy.
4. Przy każdym produkcie wybierz oddział, do którego ma trafić, albo **Wycofaj z firmy**, i kliknij
   **Zatwierdź**. Cały sprzęt w jedno miejsce przenosi przycisk **Przenieś wszystko** (po potwierdzeniu). Przeniesienie działa
   od razu. Egzemplarze w serwisie i w transporcie zachowują swój status i numery. Sprzęt wycofany znika ze
   stanu, a egzemplarze zostają w historii.
5. Kliknij **Zamknij oddział** i potwierdź. Wrócisz na listę lokalizacji.

Zamknięty oddział znika ze strony, z wyboru oddziału w sprzęcie i wypożyczeniach oraz z listy lokalizacji
(pokazuje go filtr „Zamknięte”). Przy starych zamówieniach i wypożyczeniach ma dopisek „(zamknięty)”.

Zamknięcie cofasz przyciskiem **Otwórz ponownie**. Oddział wraca wyłączony i pusty: włącz go w edycji
(„Aktywna”) i przenieś sprzęt z powrotem w zakładce „Egzemplarze” albo „Stany magazynowe” produktu.

### Adres firmy jest dziś w dwóch miejscach

Adres pokazywany w checkoucie, na protokołach i w e-mailach pochodzi z **Ustawień**
(dane kontaktowe firmy), a nie z encji oddziału — mimo że oddział ma własny adres.
Zmiana adresu w Lokalizacjach **nie zmieni** adresu na dokumentach.

## Zarządzanie klientami (moduł `customers`)

`CustomerResource`: użytkownik pojawia się na tej liście tylko wtedy, gdy ma
przynajmniej jedną wizytę, wypożyczenie lub zamówienie w ramach bieżącego
tenanta. Administrator może edytować imię/nazwisko/dane kontaktowe/limity
(`max_vehicles`, `max_addresses`, 1–10 każdy), ale sama rola `customer` jest
zablokowana — z tego ekranu nie ma ścieżki UI do awansowania klienta do
personelu/administratora.

## Podsumowanie powiadomień (kto otrzymuje e-mail przy jakiej akcji administratora)

| Akcja administratora | Odbiorca | Powiadomienie |
|---|---|---|
| Zamówienie → confirmed | Klient | `OrderConfirmedNotification` |
| Zamówienie → cancelled | Klient | `OrderCancelledNotification` |
| Zamówienie → cancelled przez klienta albo automat | Właściciel firmy | `AdminOrderCancelledNotification` |
| Zamówienie → in_progress / completed / dowolna akcja na kaucji | Nikt | — |
| Wizyta → confirmed | Klient | Tylko SMS |
| Wizyta → cancelled | Klient | E-mail + SMS |
| Zmiana terminu wizyty | Klient | E-mail + SMS |
| Dowolna zmiana statusu wypożyczenia | Nikt | — |

## Statystyki i analityka (tylko do odczytu, widok administratora)

`Statistics` (`/admin/statystyki`) — zestawienie przychodów/liczby zamówień,
wizyt i wypożyczeń, top usług według przychodu, eksport CSV/PDF.
`AnalyticsOverview` (`/admin/analityka`) — konwersja lejka, porzucone
koszyki, źródła ruchu, jakość sesji. Oba omijają kontrolę modułową i są
tylko do odczytu, poza dwiema akcjami eksportu w `Statistics`.

## Konto firmy: tryb konserwacji, wniosek o zamknięcie, grafik pracownika

**Tryb konserwacji** (Ustawienia systemowe → Tryb konserwacji). Administrator firmy włącza go i wyłącza sam.
W czasie konserwacji klienci widzą stronę konserwacji, a administrator **nadal wchodzi do panelu** i może ją
wyłączyć w dowolnej chwili; pracownicy zamiast panelu widzą komunikat o konserwacji. Żeby samemu obejrzeć stronę
klienta w trakcie konserwacji (poza trybem „Pre-launch”), użyj tokenu dostępu pokazanego po jej włączeniu.

**Wniosek o zamknięcie konta** (Ustawienia → zakładka „Konto”). Wniosek trafia e-mailem do operatora platformy
Registro i niczego nie zamyka automatycznie — operator skontaktuje się z Tobą. Jeśli adres, na który trafiają
wnioski, nie jest ustawiony, system powie wprost, że wniosek **nie został złożony** (nic się wtedy nie zapisuje) —
skontaktuj się z obsługą platformy. Dopóki zamykanie konta się nie rozpoczęło, możesz wniosek wycofać przyciskiem
„Wycofaj wniosek” (operator dostaje o tym wiadomość); potem w każdej chwili złożysz nowy. Jeśli wniosku nie da się przekazać operatorowi, system mówi to wprost i go nie zapisuje.

**Grafik pracownika** (Kadra → Harmonogramy, Wyjątki od harmonogramu, Urlopy). Pracownik widzi i edytuje
wyłącznie własne wpisy: swoje godziny pracy, wyjątki i urlopy. Wpisów kolegów nie widzi i nie może ich zmienić.
Administrator widzi i zarządza grafikami wszystkich pracowników.

## Kluczowe pliki

`app/Filament/Resources/OrderResource.php`, `app/Filament/Resources/AppointmentResource.php`,
`app/Filament/Resources/RentalResource.php`, `app/Filament/Resources/CustomerResource.php`,
`app/Services/Order/OrderService.php`, `app/Support/BaseResource.php` (kontrola modułowa).
