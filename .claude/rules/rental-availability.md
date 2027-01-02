---
paths:
  - "app/Services/RentalAvailabilityService.php"
  - "app/Services/RentalExtensionService.php"
  - "app/Services/Cart/**"
  - "app/Models/Service.php"
  - "app/Models/OrderItem.php"
  - "app/Models/Location.php"
  - "app/Models/ServiceUnit.php"
  - "app/Models/ServiceLocationStock.php"
---

# Dostępność sprzętu — reguły, których złamanie = oversell

Pełny kontrakt: `app/docs/features/lokalizacje/kontrakt-dostepnosci.md`.

## 1. Jedno wejście

Dostępność liczy **wyłącznie** `RentalAvailabilityService`. Nigdy własnym zapytaniem obok.

Projekt miał **cztery** kopie tej matematyki; dwie rozjechały się z prawdą, zanim ktokolwiek
zauważył (`Service::scopeAvailableBetween()` liczył tylko `rentals`, ignorując `order_items` —
zawyżał dostępność; `Service::availableQuantity()` pomijał status `Held`). Obie miały **zero**
wywołań produkcyjnych, więc nic nie krzyczało. Usunięte.

Zostają dwie i zmienia się je **razem**: `getAvailableQuantity()` (punkt) i
`getMonthlyAvailability()` (kalendarz). Od kroku 4.7 dochodzi **trzecia**, wyłącznie do odczytu
zbiorczego: `availabilityForServices()` — musi liczyć DOKŁADNIE to co `getAvailableQuantity()`
dla tych samych danych (dowód: `RentalAvailabilityServiceBulkTest`'s testy porównujące zbiorczy
wynik z N wywołaniami pojedynczej metody), nigdy własna kopia matematyki.

## 2. Dziesięć wywołań, dziewięć żywych

`RentalBookingController::checkAvailability()` · `monthlyAvailability()` (kalendarz,
`getMonthlyAvailability()`) · `createHold()` (`@deprecated`, nic go nie woła) · `CartService::addItem()`
· `convertToOrder()` (w `judgeLines()`; ta sama metoda dla strony koszyka czyta zbiorczo, `availabilityForServices()`) · `updateQuantity()` · `evaluateLocationChange()` (zmiana oddziału koszyka)
· **`RentalExtensionService`** · `CreateRental` · `EditRental`.
Numerów linii tu nie ma: starzeją się przy pierwszej zmianie. Szukaj po `getAvailableQuantity(` i `getMonthlyAvailability(`.

**Stan 2026-09-09 (Faza 4, kroki 4.4-4.6):** wszystkie żywe (`createHold` celowo pominięte,
martwy kod) przekazują `$locationId`; `evaluateLocationChange()` podaje oddział, na który koszyk
ma przejść. Pozostałe trzy wołania `CartService` biorą oddział z zablokowanego wiersza:
`addItem()` z `carts.location_id` (parametr `$locationId` to tylko zapas, gdy koszyk nie ma oddziału),
`updateQuantity()`/`convertToOrder()` z `$item->location_id`; `CreateRental`/`EditRental` mają pole
`location_id` w `RentalResource::form()` (opcjonalne — kolumna zostaje nullable na stałe, patrz
Zasada 6); `checkAvailabilityForExtension()` ma `?int $locationId = null` w sygnaturze.
`RentalBookingController` dostał opcjonalny query param `location_id`, fail-closed
zwalidowany przeciwko `$service->organization_id` ORAZ `is_active = true`
(`Rule::exists('locations','id')->where(...)->where('is_active', true)`, code review 2026-09-09 —
nieaktywny oddział niczego nie sprzedaje, degradacja do puli globalnej pokazałaby cudzy sprzęt)
— NIE przez `LocationContext` (Faza 5.1, wciąż nie istnieje) — param jest bezstanowy i domyślnie
`null` (zero regresji). Oba endpointy przepięte w JEDNYM kroku (dowód zgodności:
`RentalBookingControllerTest::test_point_check_and_calendar_agree_for_the_same_location_and_day`).

## 3. Blokady — jedno I drugie

Na ścieżce zapisu: `Service::lockForUpdate()` **przed** wywołaniem **oraz** `forUpdate: true`
w wywołaniu.

Pod MySQL REPEATABLE READ `SELECT ... FOR UPDATE` na wierszu usługi **nie resetuje snapshotu**
dla zwykłych odczytów z `rentals`/`order_items`. Transakcja, która zaczekała na locku, policzyłaby
dostępność ze stanu sprzed commitu zwycięzcy. Dopiero blokujące zapytania zliczające zamykają
wyścig. Mechanizm opisany w docblocku `RentalAvailabilityService.php:22-53` — **przeczytaj go,
zanim cokolwiek tam zmienisz.**

## 4. Filtr lokalizacji tylko w outer WHERE

Na `order_items` — nigdy w `whereHas` (FOR UPDATE nie zejdzie do podzapytania), nigdy w JOIN
na `orders`, nigdy w `Order::scopeExpired()`.

`OrderItem::scopeBlockingAvailability()` i `Order::scopeExpired()` **muszą pozostać lustrzane** —
komentarze-kontrakty w obu miejscach wprost tego wymagają. Ich rozjazd to overbooking.

## 5. Egzemplarz wypożyczony NIE zmienia statusu

Pozostaje `available` i przypisany do swojego oddziału. Zajętość w oknie dat mieszka **wyłącznie**
w rezerwacjach.

Zmiana statusu na czas wypożyczenia odjęłaby sprzęt **dwa razy**: raz jako niedostępny egzemplarz,
raz jako rezerwacja.

## 6. Gałąź `$locationId === null` czyta `quantity_total` dosłownie

Nigdy nowej tabeli. To czyni „tenant bez oddziałów zachowuje się identycznie" twierdzeniem
o kodzie, a nie o dyscyplinie danych — chroni ~77 miejsc w testach i publiczny kontrakt API
`total_quantity`.

`?int $locationId = null` jest już w sygnaturze. Gałąź z oddziałem czyta pojemność z
`service_location_stocks` przez prywatną `locationCapacity()` (nigdy poza
`getAvailableQuantity()`/`getMonthlyAvailability()` — Zasada 1 dotyczy też tej pomocniczej
metody), z tą samą dyscypliną locków (2/3 powyżej — `getMonthlyAvailability()` zawsze woła ją z
`forUpdate: false`, nigdy nie blokuje). Reszta jest osobno, bo łatwo przeoczyć: **rezerwacja
z `location_id = NULL` blokuje KAŻDY oddział, nie żaden** — pełne uzasadnienie i dowód
falsyfikowalności w `kontrakt-dostepnosci.md`. `availabilityForServices()` (krok 4.7) rozwiązuje
to samo bez `WHERE ... OR location_id IS NULL` per wywołanie: sumuje osobno „grupę NULL" per
usługa i dokłada ją do KAŻDEGO realnego oddziału tej usługi w PHP — jedyny sposób wyrazić tę
regułę w stałej liczbie zapytań zbiorczych (mechanizm i uzasadnienie w docblocku metody).
**Kontrakt interfejsu (code review 2026-09-09):** ta metoda buduje `locations` WYŁĄCZNIE z wierszy
kotwicy — oddział z rezerwacją, ale bez wiersza kotwicy dla tej usługi, jest w wyniku **NIEOBECNY**,
co znaczy pojemność ZERO, nie „brak ograniczenia". Wywołujący MUSI czytać `?? 0`, nigdy traktować
brak klucza jako „nielimitowane". Pełne uzasadnienie: `kontrakt-dostepnosci.md` pod Zasadą 5.

## 7. Sumuj popyt w obrębie jednej transakcji

`getAvailableQuantity()` mówi „ile jest wolne według **zapisanych** rezerwacji". Nie wie, co
wywołujący zaakceptował chwilę wcześniej w tej samej pętli.

Realny oversell (ClickUp `86cb93tfw`, **naprawione** krok 0.4 Fazy 0): `convertToOrder()`
walidowała w pętli, `OrderItem::create()` szedł dopiero **po** pętli. Trzy pozycje po 1 szt. przy
`quantity_total = 1` przechodziły wszystkie. `addItem()` nie scalał pozycji, więc ten sam sprzęt to
było N wierszy `CartItem`. Jeden użytkownik, jedna transakcja, **zero współbieżności** — lock i
`forUpdate` były tu bez znaczenia.

**Naprawa:** cztery ścieżki (`CartService::addItem()`/`convertToOrder()`/`updateQuantity()`/
`evaluateLocationChange()`) uwzględniają ilości rodzeństwa `CartItem`ów tej samej usługi w tym samym
koszyku, których okno dat nakłada się z badaną pozycją; `evaluateLocationChange()` zamiast odrzucać
przycina ilość. `updateQuantity()` wyklucza edytowaną pozycję z tej sumy (jak `$excludeRentalId`).
`convertToOrder()` idzie zachłannie w kolejności `orderBy('service_id')->orderBy('id')` i liczy
tylko WCZEŚNIEJSZE, już zaakceptowane w tej pętli pozycje — odrzucona pozycja nie zatruwa popytu
kolejnej, nienakładającej się z nią pozycji. Naiwne „zsumuj wszystkie pozycje tej usługi"
nadmiarowo odrzuciłoby nienakładające się pozycje — pełny opis i przykład:
`kontrakt-dostepnosci.md` Zasada 7.

**Faza 4 krok 4.4 — agregacja per (usługa, oddział), nie per usługa.** Dokładnie ta zapowiedź z
poprzedniej wersji tego akapitu — teraz zaimplementowana. `addItem()`/`updateQuantity()` filtrują
zapytanie o rodzeństwo dodatkowym `where('location_id', $locationId)` (przez `where(kolumna,
null)` Eloquent tłumaczy się na `whereNull()`, więc `$locationId === null` zachowuje się identycznie
jak przed tą zmianą). `convertToOrder()`'s klucz agregujący w PHP to `"{$serviceId}|{$locationId}"`
zamiast gołego `$serviceId`. Pomyłka w OBIE strony jest realna i sfalsyfikowana testem
(`CartServiceLocationTest`, zmutowano kod ręcznie i cofnięto): brak filtra lokalizacji w
zapytaniu o rodzeństwo → fałszywe odrzucenie dwóch nienakładających się kompetencyjnie pozycji
w różnych oddziałach; klucz bez `$locationId` w `convertToOrder()` → to samo, w drugą stronę
(przez zbytnią agregację) ORAZ odwrotnie — brak jakiegokolwiek klucza per-oddział pozwoliłby
oversell w obrębie jednego oddziału, gdyby ktoś przez pomyłkę usunął go całkiem.

**Ogólna zasada, dalej obowiązująca dla nowych wywołujących:** każdy, kto podejmuje więcej niż
jedną decyzję w jednej transakcji, MUSI odejmować od puli to, co sam już zaakceptował — agregując
per usługa i nakładające się okno dat, i (od kroku 4.4) per oddział.

## 8. Testy sekwencyjne niczego tu nie dowodzą

Wszystkie testy oversellu w repo są sekwencyjne i przechodzą **także przy usuniętym locku**;
`.env.testing` to SQLite bez prawdziwych blokad wierszy.

Zmiana w tym obszarze wymaga harnessu dwupołączeniowego **na MySQL**, z kryterium:
**test musi paść po usunięciu `forUpdate: true` z `CartService::convertToOrder()`.**

Od Fazy 4 kroku 4.4 harness (`tests/Concurrency/CartCheckoutRaceTest.php`) ma też dwa scenariusze
per-oddział, lustro istniejących dwóch dla dat: ten sam oddział/ostatnia sztuka → dokładnie jeden
wygrywa; różne oddziały/po jednej sztuce każdy → oba przechodzą. Uruchom przez
`bash scripts/test-concurrency.sh`.

## 9. Punkt odbioru = lokalizacja magazynowa, aż do Fazy 7

Do czasu transferów międzyoddziałowych (Faza 7) `carts.location_id` (punkt odbioru) i lokalizacja,
z której schodzi zapas, MUSZĄ być tą samą wartością — jedno źródło prawdy, nigdy dwa niezależne.

**Incydent (Faza 6 krok 6.2, naprawiony):** `CartController::add()` nigdy nie przekazywał
`$locationId` do `CartService::addItem()` — każdy realny dodaj-do-koszyka walidował się względem
puli CAŁEJ firmy, nie wybranego oddziału. Kafelek mówił „niedostępne w tym oddziale", koszyk mówił
„jasne". Naprawa: `addItem()` sam wyprowadza `$locationId` z `$cart->location_id` (gdy ustawione,
zawsze wygrywa nad tym, co przekazał wywołujący) — pojedyncza linia czyni koszyk jedynym źródłem
prawdy, zamiast ufać każdemu call site z osobna.

**Gojenie starych wierszy:** `CartService::syncItemLocationsToCart(Cart $cart, ?int $locationId)`
uruchamiana na początku `addItem()`/`updateQuantity()`/`convertToOrder()` — nadpisuje `location_id`
każdego `CartItem`, którego wartość nie zgadza się z celem (w tym `NULL` z koszyków sprzed tej
poprawki). `convertToOrder()` celuje w ROZWIĄZANY, aktywny `$pickupLocation?->id`.
**Koszyk w wyłączonym oddziale nie staje się zamówieniem** (2027-01-01): nigdy bez oddziału i nigdy
w innym wybranym za klienta; klient wybiera w koszyku (`CartService::closedBranch()`).
`convertToOrder()` czyta oddział pod `sharedLock()`, więc wyłączenie i zamówienie się nie mijają
(`BranchSwitchedOffRaceTest`). Porządek blokad: koszyk → usługi → oddział → wiersze stanu. Oddział
po usługach, bo każdy zapis pozycji, wypożyczenia i stanu i tak bierze go wtedy blokadą dzieloną
(klucz obcy), czego nie widać w kodzie. Kto blokuje oddział do zapisu, nie sięga potem po usługi.
Pusty koszyk bez nowego wyboru ZACHOWUJE wyłączony oddział: `NULL` przestałby prosić o wybór.
`setLocation()` (zmiana oddziału) stempluje NOWĄ lokalizację na KAŻDYM ocalałym wierszu, nie tylko
tych ze zmienioną ilością — inaczej stary wiersz zostaje przypięty do poprzedniego oddziału.

**Testy ścieżek zapisu przez prawdziwy punkt wejścia, nigdy ręczne `cart_items.location_id`.**
Właśnie tak ten bug się ukrył: `CartServiceLocationTest` woła `addItem()` bezpośrednio z jawnym
`$locationId`, więc nie zauważył, że jedyny produkcyjny wywołujący (`CartController::add()`) nigdy
tego argumentu nie przekazywał. Dowód wymaga POST przez prawdziwą trasę (`cart.add`,
`checkout.submit`) na tenancie z 2+ aktywnymi oddziałami i sprzętem zaopatrzonym tylko w jednym.

**Drugi incydent (naprawiony 2026-09-19): koszyk blokowany jest na WSZYSTKICH czterech ścieżkach
zapisu, nie tylko dwóch.** `setLocation()`/`convertToOrder()` od zawsze blokowały wiersz koszyka
(`Cart::where('id', $cart->id)->lockForUpdate()->firstOrFail()`) przed odczytem `location_id` —
`addItem()`/`updateQuantity()` czytały je z instancji `$cart` przekazanej przez wywołującego,
załadowanej w OSOBNEJ, już zacommitowanej transakcji (`CartController::add()` →
`getOrCreateCart()`), więc mogła być dowolnie nieaktualna. Naprawa: `addItem()`/`updateQuantity()`
też blokują i re-czytają wiersz koszyka JAKO PIERWSZE w swojej transakcji, ten sam globalny
porządek co pozostałe dwie ścieżki (koszyk → usługi rosnąco po id → wiersze kotwicy stanu). **Sam
odczyt bez blokady NIE wystarczy** — pod REPEATABLE READ zwykłe `SELECT` może nadal zwrócić stan
sprzed commitu, podczas gdy `setLocation()` trzyma blokadę w trakcie swojej transakcji; tylko
blokujący odczyt gwarantuje zaczekanie na commit i zwrócenie świeżej wartości.

**Dwa niezależne dowody, dwa różne obserwowane skutki — żaden nie jest domysłem, oba zmierzone.**

1. **Cichy rozjazd danych** (scenariusz motywujący naprawę, teoretycznie najgorszy): karta 1
   potwierdza zmianę oddziału A→B (`setLocation()` commituje), karta 2 w tym samym momencie jest
   w środku `addItem()`/`updateQuantity()` z nieaktualnym `$cart` (A) — sprawdza dostępność i
   zapisuje `location_id=A`, mimo że `carts.location_id=B` już zacommitowane. Dowód
   **sekwencyjny, deterministyczny, SQLite wystarcza** (bez procesów/MySQL — cała staleness
   odtwarzana jednym, już-załadowanym obiektem `Cart` w jednym procesie PHP, bez żadnego
   timingu): `CartServicePickupLocationTest::test_add_item_with_a_stale_in_memory_cart_...`
   i `::test_update_quantity_with_a_stale_in_memory_cart_...` — oba wołają `setLocation()`
   naprawdę (commit A→B), potem `addItem()`/`updateQuantity()` na OSOBNYM, wcześniej
   załadowanym obiekcie `$stale` wskazującym A, ze stanem magazynowym ustawionym TAK, żeby
   sprawdzenie dostępności dało RÓŻNY wynik zależnie od tego, które miejsce (A czy B) faktycznie
   zostanie użyte. Sfalsyfikowane niezależnie dla obu metod: usunięcie `Cart::where(...)
   ->lockForUpdate()->firstOrFail()` z `addItem()` → operacja, która MUSI zostać odrzucona
   (magazyn B pusty), przechodzi bez wyjątku; to samo dla `updateQuantity()`. Przywrócenie →
   oba czerwone testy znów zielone.

2. **Realny deadlock InnoDB** — to, co faktycznie zaobserwowano przy falsyfikacji
   `tests/Concurrency/CartLocationChangeRaceTest.php`'s `--action=addItem` (usunięcie blokady z
   `addItem()`, dwa prawdziwe procesy, prawdziwy MySQL): NIE cichy rozjazd, tylko
   `SQLSTATE[40001]: 1213 Deadlock found`. Mechanizm (zweryfikowany względem dokumentacji
   InnoDB o blokadach FK, nie zgadnięty): `addItem()` bez naprawy trzyma X-lock na wierszu
   `services` (`Service::lockForUpdate()`), po czym jego `INSERT` do `cart_items` — przez FK
   `cart_items.cart_id → carts.id` — wymaga S-locka na macierzystym wierszu `carts`, żeby
   sprawdzić więz integralności. Ten wiersz `carts` trzyma już WYŁĄCZNIE `setLocation()` (jego
   własny `lockForUpdate()` na koszyku, od samego początku transakcji). Jednocześnie
   `setLocation()`, po swoim opóźnieniu, próbuje wejść w `Service::lockForUpdate()` na TYM SAMYM
   wierszu `services`, który trzyma `addItem()`. Klasyczny cykl AB-BA: `setLocation()` czeka na
   `addItem()` (usługa), `addItem()` czeka na `setLocation()` (koszyk, przez FK) — InnoDB wybiera
   ofiarę i zwraca 1213 zamiast po cichu wpuścić złe dane. **Wniosek:** brak dyscypliny blokad na
   jednej z czterech ścieżek nie ryzykuje wyłącznie cichej korupcji — może też naprawdę wysypać
   żądanie klienta błędem bazy danych. Nie licz na to, że produkcyjny objaw ZAWSZE będzie ciche
   rozjechanie; zależy od dokładnego przeplotu, który wiersz FK blokuje pierwszy.

## 10. Kotwica zawsze istnieje — brak wiersza to teraz anomalia, nie normalny stan

Od ClickUp 123k99cvc53/cvcc3 (2026-09-19) **każda usługa `item_rental` ma wiersz
`service_location_stocks` dla każdego aktywnego oddziału swojej organizacji** — provisioning
zakłada pierwszy oddział, vertical seedery i `CreateService::afterCreate()` materializują wiersze
od razu, `SyncServiceLocationStock::forLocation()` zachowuje `quantity_total` (nie zeruje) gdy
nowy oddział jest genuine pierwszym dla organizacji. Zasada 6's „brak wiersza kotwicy = pojemność
zero" zostaje bit w bit ta sama — to nadal poprawny odczyt dla nowego kodu — ale dziś brak wiersza
u usługi `item_rental` z aktywnym oddziałem sygnalizuje raczej lukę w powyższych ścieżkach niż
normalny, oczekiwany stan.

Osobno: od pierwszego egzemplarza (`ServiceUnit`) danej pary (usługa, oddział),
`ServiceUnitObserver` jest JEDYNYM pisarzem tej kotwicy — pole „Ilość w magazynie" i inline-edycja
w „Stany magazynowe" wyłączają się per (usługa, oddział)
(`RouteQuantityFieldToPrimaryLocationStock::eligibleForDirectRouting()`). Pierwszy egzemplarz przy
już istniejącej ręcznej ilości materializuje różnicę jako bezimienne placeholdery zamiast
zerować kotwicę do 1 — `ServiceUnitObserver::materializePlaceholdersForFirstUnit()`, pełny opis w
`app/docs/features/lokalizacje/model-danych.md`. **Przeniesienie egzemplarza** (`updating()`) robi to
samo, ale dolicza sztukę do wpisanej ilości (5 + 1 = 6). **„Liczba bez egzemplarzy" znaczy „wpisana
ręcznie"**, więc ten stan nie może być widoczny z innego powodu: akcje panelu nie mają transakcji,
dlatego `ServiceUnit::save()`/`delete()` łączą zapis z przeliczeniem. Jedna transakcja = jedno
przeniesienie albo usunięcie, egzemplarz wczytany PRZED nią (zwykły `COUNT` w przeliczeniu czyta stary snapshot).
Każda nowa ścieżka, która zmienia `location_id` albo usuwa egzemplarz z pominięciem zdarzeń modelu
(`DB::table()`, masowy `update()`/`delete()`, `deleteQuietly()`), nie przelicza stanów: zostawia liczbę
bez egzemplarzy, którą następne przeniesienie zamieni na nieistniejące sztuki.

**Ten mechanizm ma własną blokadę (code review 2026-09-19) — `lockForUpdate()` na wierszu
kotwicy PRZED liczeniem egzemplarzy, samo liczenie też blokujące** (ta sama zasada co Zasada 3
wyżej: czekanie na cudzy lock nie odświeża zwykłego SELECT-a). Dowód dwuprocesowy na prawdziwym
MySQL: `tests/Concurrency/ServiceUnitFirstUnitRaceTest.php`, `ServiceUnitMoveRaceTest.php`. **Kolejność blokad: `services`, potem
kotwica**, jak w koszyku. Przeniesienie i usunięcie egzemplarza blokują `services` na początku;
kolejność odwrotna przerywała zamówienie klienta błędem 1213 (odtworzone
2027-01-01). Wydłużasz transakcję? Sprawdź, które blokady zaczynasz trzymać dłużej i w jakiej
kolejności bierze je koszyk. Dodanie, przeniesienie i każdą zmianę
statusu, także wycofanie, blokuje ją jako pierwszą `ServiceUnit::save()` (Zasada 12), a usunięcie `ServiceUnit::delete()`.
**Po każdym czekaniu na blokadę odczytaj oddział z bazy** (`rereadBranch()`): egzemplarz wczytany
wcześniej mógł zostać przeniesiony. `save()` to robił, `delete()` nie, i nowy oddział zostawał z liczbą
o jeden za dużą (ClickUp 123k99d4wzj, odtworzone na MySQL 2027-01-02). Gdy egzemplarza już nie ma,
`delete()` zwraca `false` i niczego nie przelicza: w oddziale mogła stać już wpisana ilość.

## 11. Kaskada w bazie nie budzi obserwatora — `quantity_total` przelicza ten, kto usuwa

**Problem:** po usunięciu oddziału baza kasowała jego wiersze stanu i egzemplarze
(`cascadeOnDelete`), a `services.quantity_total` zostawało stare: dostępność bez wskazanego oddziału
obiecywała sprzęt, którego nie ma.
**Przyczyna:** kaskada nie tworzy modeli, więc `ServiceUnitObserver` się nie uruchamia.
**Rozwiązanie:** `Location::delete()` w jednej transakcji blokuje koszyki oddziału, usługi (po id)
i **wszystkie** wiersze stanu tych usług, usuwa oddział i przelicza sumy. Obie nieoczywiste blokady są
zmierzone w `tests/Concurrency/LocationDeletionRaceTest`: bez wierszy innych oddziałów wpisanie zera
w trakcie usuwania przywraca starą sumę (ilość większą od zera porządkuje dziś także blokada usługi,
Zasada 12); bez koszyków klient przy kasie dostaje deadlock 1213.
**Zapobieganie:** nowa kaskada na `service_location_stocks` albo `service_units` = jawne przeliczenie
w miejscu, które usuwa rodzica. Przeliczaj tylko usługi z ilością > 0 w usuwanym oddziale:
`quantity_total` usługi z samymi zerami w wierszach bywa jedynym miejscem, gdzie jej stan w ogóle jest
zapisany.

## 12. Zamknięty oddział: klucz obcy nie chroni przed zapisem, który czekał

**Problem:** sprawdzenie „czy oddział jest otwarty” przed zapisem nie wystarcza. Zapis, który czeka,
aż zamknięcie się zatwierdzi, przechodzi potem przez klucz obcy bez błędu (wiersz oddziału istnieje).
**Rozwiązanie:** `ClosedBranchGuard::lockOpenBranch()` — blokada usługi, potem `closed_at` czytane
`sharedLock()`, w tej samej transakcji co zapis. Wołają je `save()` w `ServiceUnit`,
`ServiceLocationStock` i `Rental`. `ServiceUnit::save()` blokuje usługę przy każdym zapisie
zmieniającym stan (nowy, przeniesiony, inny status) i pod blokadą czyta obecny oddział egzemplarza,
bo formularz mógł go wczytać przed przeniesieniem. `closed_at` sprawdza tylko, gdy egzemplarz wchodzi
do oddziału (nowy, przeniesiony, przywrócony z wycofanych): wycofanie i edycja notatek w zamkniętym
oddziale działają. Bez blokady przy wycofaniu formularz obok przeniesienia tego samego produktu kończył
się błędem 1213 (`CloseBranchRaceTest`). Zamknięcie blokuje wiersz oddziału do zapisu jako **pierwszą**
instrukcję i niczego więcej nie blokuje. Kolejność: koszyk, usługa, oddział, wiersz stanu.

**Zapobieganie:**
- Nowy sposób zapisu sprzętu albo wypożyczenia do oddziału idzie przez model. `DB::table()`, masowe
  `update()`/`insert()` i `saveQuietly()` omijają kontrolę.
- Nowy ekran Filament zapisujący te modele dostaje `use RefusesClosedBranch;`, inaczej
  `BranchClosedException` daje stronę błędu zamiast komunikatu.
- Dowód wyścigu: sygnał `--lock-watch` w `probe.php` nie może zależeć od blokady, którą wyłączasz do
  próby — inaczej druga strona czeka na zapytaniu, które samo jest badane, i próba niczego nie mówi.
