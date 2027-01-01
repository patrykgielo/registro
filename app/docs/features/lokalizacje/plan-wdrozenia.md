# Wielooddziałowość (Lokalizacje) — plan implementacji

---

## Kontekst

Audyt konkurencji (5 wypożyczalni sprzętu budowlanego, sierpień 2026) wskazał **brak pojęcia
oddziału** jako jedyną lukę krytyczną, która zmienia model danych — pozostałe 21 pozycji to
warstwa treści i marketingu. Duże firmy działają wielooddziałowo; bez tego wymiaru Registro nie
jest dla nich kandydatem, niezależnie od tego, jak dobra jest reszta produktu.

Cel: sprzęt stoi w konkretnych oddziałach, klient wybiera oddział jak sklep w Castoramie, stan
zdejmuje się automatycznie z **tego** oddziału i wraca do niego po zwrocie, pracownik jest
przypisany do oddziału, a statystyki i lokalizacje na stronach znają ten wymiar.

Podstawa planu: pomiar kodu przez 7 równoległych sond + 3 niezależne warianty projektowe +
3 sędziów w soczewkach poprawności, produktu i wdrażalności (13 agentów, 2026-08-26).

---

## Decyzje właściciela produktu (2026-08-26)

| Pytanie | Decyzja |
|---|---|
| Kiedy klient wybiera oddział | **Przełącznik w headerze**, zapamiętany, oddział główny domyślnie — bez twardej bramki |
| Zakres zamówienia | **Jedno zamówienie = jeden oddział odbioru** |
| Zwrot | **Zawsze do oddziału wydania** — nigdy do innego |
| Egzemplarze | **Numery seryjne od razu** |

### Tryb jednooddziałowy (klient z jedną, dużą siedzibą)

Nie jest wariantem ani opcją do włączenia — jest **stanem domyślnym**, w którym system po prostu
nie pokazuje niczego zbędnego:

- **Pierwsza dodana lokalizacja automatycznie staje się główną** (`primary_slot = 1`, gwarantowane
  przez UNIQUE w DB, nie przez konwencję). Zmiana głównej później — ręcznie, jednym kliknięciem.
- **Tenant z jedną aktywną lokalizacją nigdy nie widzi przełącznika w headerze.** Kontekst ustawia
  się sam, `LocationContext::selectionRequired()` zwraca `false`, front wygląda jak dziś.
- **W panelu zostaje pole „Ilość w magazynie"** (`ServiceResource.php:270`), w które właściciel
  wpisuje liczbę tak jak dziś — wartość jest po cichu routowana do wiersza stanu siedziby głównej.
  Nie zmuszamy go do przechodzenia na zakładkę „Stany magazynowe".
- Migracja tworzy oddział główny **z danych, które tenant już ma** (`SettingsManager::contactDetailsFor()`),
  więc dzień po wdrożeniu ma poprawny adres bez wpisywania czegokolwiek.

Klient z jedną dużą siedzibą dostaje więc realną wartość (adres, zdjęcie, galeria, godziny otwarcia,
lokalizacja na stronie) **i zero nowych kroków w codziennej pracy**.

---

## Kluczowe rozstrzygnięcie architektoniczne

Decyzja o egzemplarzach zderzyła się z wadą, którą znalazł sędzia poprawności: gdyby pojemność
oddziału liczyć jako `COUNT(egzemplarze WHERE status='available')`, a rezerwacje **nadal**
odejmować z `order_items`, **sprzęt będący u klienta zostałby odjęty dwa razy**. Do tego blokada
przy zapisie przestałaby obejmować jeden wiersz `services`, a zaczęła N wierszy egzemplarzy.

Rozwiązanie — rozdzielenie dwóch pytań, które naiwny model egzemplarzy skleja:

```
GDZIE SPRZĘT MIESZKA i CZY JEST SPRAWNY   →  service_units       (egzemplarz, nr seryjny)
ILE SZTUK STOI W ODDZIALE                 →  service_location_stocks  (kotwica: liczba + blokada)
CZY JEST ZAJĘTY W DANYM OKNIE DAT         →  order_items / rentals    (bez zmian)
```

- Egzemplarz **nie zmienia statusu** na czas wypożyczenia — pozostaje „sprawny, przypisany do
  oddziału X". Zajętość w oknie dat pozostaje wyłącznie w rezerwacjach.
- Dostępność czyta **kotwicę**, nie liczy egzemplarzy w locie. Egzemplarze **utrzymują** kotwicę
  (obserwator, w tej samej transakcji), a nie zastępują jej w ścieżce gorącej.
- Dzięki temu blokada nadal obejmuje **jeden wiersz**, kafelek katalogu nie robi `COUNT` per
  pozycja, a właściciel dostaje numery seryjne, serwis pojedynczej sztuki i przesunięcia.

**Niezmiennik zerowej regresji:** gdy `$locationId === null`, `getAvailableQuantity()` czyta
`services.quantity_total` **dosłownie** — nigdy nowej tabeli. To czyni zdanie „tenant bez
oddziałów zachowuje się identycznie" twierdzeniem o kodzie, a nie o dyscyplinie danych, i chroni
~77 miejsc w testach oraz publiczny kontrakt API `total_quantity`.

**Jedna flaga** (`Organization::hasModule()`, mechanizm już istnieje):

| Flaga | Co włącza | Domyślnie |
|---|---|---|
| `multi_location_stock` | Rozbicie stanu magazynowego i wybór oddziału przez klienta | **OFF** |

Sama **encja lokalizacji flagi nie potrzebuje** — każda wypożyczalnia ma fizyczny adres, a tenant
bez dodanych lokalizacji po prostu nie ma czego wybrać w bloku CMS. Magazyn wielooddziałowy
natomiast włącza się **decyzją operatora, nigdy danymi**: `count() > 1` jest odrzucone, bo admin
dodający drugi adres do wyświetlenia na stronie nie może przypadkiem uruchomić rozbicia magazynu.

---

## Zmierzony stan kodu

### Cztery kopie matematyki dostępności — dwie są martwe

| # | Miejsce | Status |
|---|---|---|
| 1 | `RentalAvailabilityService::getAvailableQuantity()` (`app/Services/RentalAvailabilityService.php:55-97`) | **jedyna prawdziwa**, 9 wywołujących |
| 2 | `getMonthlyAvailability()` (`:105-161`) | kalendarz, nigdy nie blokuje |
| 3 | `Service::availableQuantity()` / `isAvailable()` (`app/Models/Service.php:296-326`) | **0 wywołań produkcyjnych**; pomija status `Held` |
| 4 | `Service::scopeAvailableBetween()` (`Service.php:217-238`) | **0 wywołań produkcyjnych**; raw SQL liczący wyłącznie `rentals`, **ignoruje `order_items`** → zawyża dostępność |

Kopie 3 i 4 są martwe i już dziś rozjechane z prawdą. Usunięcie ich przed czymkolwiek innym
zdejmuje z projektu obowiązek dodawania wymiaru lokalizacji cztery razy.

### Dziewięć wywołań `getAvailableQuantity()`

`RentalBookingController:31` (read-only, publiczne API) · `createHold` (`@deprecated`) ·
`CartService:98`, `:192`, `:464` · **`RentalExtensionService:71`** · `CreateRental:43` ·
`EditRental:43` · `getMonthlyAvailability` (osobna ścieżka).

`RentalExtensionService::checkAvailabilityForExtension()` to dziewiąte miejsce — **łatwe do
przeoczenia i najczęściej pomijane**. Bez przepuszczenia przez nie `$locationId` przedłużenie
wypożyczenia sprzedaje sprzęt z cudzego oddziału.

### Współbieżność — czego dziś nie ma

`RentalAvailabilityService.php:22-53` opisuje **empirycznie zweryfikowany** bug: pod MySQL
REPEATABLE READ lock na wierszu `services` nie odświeża snapshotu dla odczytów z innych tabel.
Stąd kontrakt: na ścieżkach zapisu `forUpdate: true` **oraz** wcześniejszy `Service::lockForUpdate()`.

**Ale:** w repo **nie istnieje ani jeden test dwupołączeniowy**. Wszystkie testy oversellu są
sekwencyjne i przeszłyby także przy skutecznie usuniętym locku (dodatkowo `.env.testing` to
SQLite, który nie ma prawdziwych blokad wierszy). Weryfikacja była ręczna — komentarz
`OrderItem.php:93-95`. **To jest największe ryzyko całego projektu i pierwsza rzecz do naprawy.**

### Rezerwacja — który tor żyje

- **`Order` + `OrderItem` to tor produkcyjny.** `Rental` jest legacy: jedyne `Rental::create()`
  leży w `@deprecated createHold()`. Ale legacy **nadal liczy się do dostępności** (`:69-79`).
- `order_items` **nie ma kolumny `status`** → zwrot jest atomowy na poziomie zamówienia.
- **`CartItem`y nie rezerwują** — `getAvailableQuantity()` ich nie widzi (`CartService.php:140`).
  Koszyk to preferencja aż do checkoutu.
- Koszyk wymaga **zalogowanego** użytkownika; unique `(organization_id, user_id, active_slot)`
  wymusza jeden aktywny koszyk → spójne z „jedno zamówienie = jeden oddział".

### Wielotenantowość

`App\Traits\BelongsToOrganization` — global scope + auto `organization_id` + **fail-closed**.
Nowy model dostaje izolację za darmo: trait + kolumna + `Resource extends BaseResource`.

Pułapki: `BaseResource::canViewAny()` to **deny-by-default** (zasób bez override'a znika nawet
super-adminowi) · unique **musi** zawierać `organization_id` (precedens: migracja
`2026_06_29_120000` naprawiała ten błąd na `service_areas`) · `order_items`/`cart_items` nie mają
`organization_id`, izolacja idzie przez JOIN na rodzicu.

### Uprawnienia

User ↔ Organization **wyłącznie przez pivot** `organization_user`. `users` nie ma
`organization_id` i **nie może dostać `branch_id`** bez złamania modelu „user w wielu
organizacjach". Role Spatie są **globalne** (`config/permission.php:134` → `'teams' => false`).
„Pracownik" nie jest modelem — `EmployeeResource` to filtr na `User` po roli `staff`.

### Front klienta

Brak Livewire (czysty Blade + Alpine) · **brak jakiegokolwiek kontekstu klienta w sesji** ·
**dwie rozbieżne implementacje kafelka** (`services/index.blade.php:37-71` własny markup vs
`x-ios.service-card` w wypożyczalni) · w `service-card.blade.php:40` jest **martwa zmienna**
`$quantityAvailable` gotowa do ożywienia · filtrowanie na listingach nie istnieje (kategorie to
ścieżki URL) · `RentalController::showCategory()` robi `->get()` **bez paginacji**.

**`services/show.blade.php:292` to `<input type="hidden" name="quantity" value="1">`** — klient
nie może dziś zamówić 2 sztuk. „Dostępne 2 szt." bez selektora ilości jest informacją bez akcji.

### Bloki CMS — najlepszy punkt zaczepienia w projekcie

`App\Support\ContentGridResolver` to rejestr typów treści; blok `content_grid` („Siatka treści")
go czyta. Wszystkie **pięć** rendererów bloków delegują do jednego komponentu
`x-content-blocks.content-grid`, który dispatchuje po `$contentType` (`:104`).

Zasilenie lokalizacji = wpis w rejestrze + gałąź `match` + gałąź w komponencie + karta.
**Uwaga:** wszystko poza `services` trafia dziś do `x-cms.card`, który czyta tylko
tytuł/excerpt/obraz — adres i galeria wymagają własnej karty.

### Statystyki

UNIQUE `(organization_id, date, source)`, `source` to **ENUM**, 3 wiersze/dzień/tenant.
`RecalculateDailyStatisticsJob::upsertForOrg()` buduje 3 sztywne wiersze z conflict targetem
zaszytym na tych kolumnach. Dołożenie wymiaru **wymaga** zmiany UNIQUE + przepisania agregacji
na `GROUP BY` — i to jest **nierozbrajalny blok atomowy** w każdym wariancie. Stąd: ostatnia faza.

`location_id` **musi być `NOT NULL DEFAULT 0`** (sentinel), nie nullable — w MySQL `NULL != NULL`
w UNIQUE, więc wiersze „bez oddziału" duplikowałyby się co godzinę, a przychód rósłby liniowo.

---

## Legacy do ponownego użycia

| Co | Gdzie | Jak |
|---|---|---|
| Izolacja tenanta | `app/Traits/BelongsToOrganization.php` | `use BelongsToOrganization` na `Location` — i to wszystko |
| Szkielet zasobu geograficznego | `app/Filament/Resources/ServiceAreas/**` (6 plików) | skopiować 1:1 do `Locations/**` |
| Picker map | `ServiceAreaForm` + `google-maps-picker.blade.php` | **wymaga wariantu** — widok czyta `radius_km`/`color_hex` i rysuje koło zasięgu; oddział to punkt |
| Współrzędne | `service_areas`: `decimal(10,8)`/`decimal(11,8)` + indeks złożony | ten sam kształt |
| Zdjęcie / galeria | `PostResource.php:102` / `PortfolioItemResource` | zdjęcie siedziby / galeria oddziału |
| Rejestr typów treści | `App\Support\ContentGridResolver` | dopisać `locations` |
| Feature flag per tenant | `Organization::hasModule()` | flaga `multi_location_stock`, patrz wyżej |
| Shadow column + UNIQUE | `carts.active_slot` (`2026_07_05_000001:73`) | `locations.primary_slot` → gwarancja DB „dokładnie jedna siedziba główna" |
| Audyt zmian | trait `Auditable` + `$auditInclude` na `Order` | dopisać kolumnę oddziału, inaczej zmiana punktu odbioru nie jest audytowana |
| Ślad „kto wykonał" | `state_histories.responsible_*` (automat z `auth()->user()`) | oddział wynika z przypisania pracownika |

---

## Plan wdrożenia

Każdy krok = jeden temat, jedna weryfikacja, aplikacja działa po każdym. Kryterium akceptacji
podane tam, gdzie nie jest oczywiste.

### Faza 0 — Higiena i dowód (bez nowych funkcji, warunek wstępny)

| # | Krok | Kryterium akceptacji |
|---|---|---|
| 0.1 | Usuń `Service::availableQuantity()`, `isAvailable()`, `scopeAvailableBetween()`; przenieś ich testy na `RentalAvailabilityService` | suite zielony; `grep` potwierdza 0 wywołań poza testami |
| 0.2 | Testy charakteryzujące na **konkretne liczby** dla dzisiejszej dostępności (wszystkie 9 wywołań) | pinują wartości, nie kształt |
| 0.3 | **Harness dwupołączeniowy na MySQL** — dwie równoległe transakcje na tym samym sprzęcie | **test MUSI PAŚĆ po ręcznym usunięciu `forUpdate: true` z `CartService.php:192`. Jeśli nie pada — krok nie jest zrobiony.** |
| 0.4 | **Napraw żywy oversell w `convertToOrder()`** — pętla walidacji nie sumuje ilości już zaakceptowanych w tej samej pętli | test czerwony przed poprawką: koszyk z 3 pozycjami po 1 szt. tej samej usługi przy `quantity_total = 1` **musi zostać odrzucony** |

> Krok 0.3 jest jedynym falsyfikowalnym kryterium w całym planie i jedyną rzeczą, która pozwoli
> udowodnić, że blokada nadal działa po przeniesieniu stanu do kotwicy. Bez niego reszta planu
> jest deklaracją, nie dowodem. Wymaga MySQL — SQLite z `.env.testing` tu nie wystarczy.

> **Krok 0.4 to nie profilaktyka — to naprawa błędu, który dzieje się dziś.** Zgłoszenie
> ClickUp `86cb93tfw` („Zamówienie tego samego produktu mimo dostępnej 1 sztuki"). Przyczyna
> zmierzona: `convertToOrder()` waliduje pozycje w pętli (`CartService.php:183-211`), ale
> `OrderItem::create()` wykonuje się dopiero w `:303` — **po** pętli. Każda iteracja pyta o tę
> samą, niezmienioną pulę i nie dolicza ilości zaakceptowanych wcześniej w tym samym przebiegu.
> `addItem()` nie scala pozycji (`CartService.php:107`), więc ten sam sprzęt tworzy N osobnych
> wierszy `CartItem`. Jeden użytkownik, jedna transakcja, **zero współbieżności** — dlatego
> żaden test sekwencyjny tego nie złapał, a pokrycia dla wielu pozycji tej samej usługi nie ma
> w repo wcale.
>
> Naprawa: agregacja popytu per usługa i nakładające się okno dat **wewnątrz** pętli walidacji,
> zanim zapadnie decyzja. Musi wejść **przed** Fazą 4 — dołożenie wymiaru lokalizacji do wadliwej
> pętli powieli wadę per oddział.

### Faza 1 — Lokalizacja jako encja (wartość natychmiast, zero wpływu na magazyn)

| # | Krok |
|---|---|
| 1.1 | Migracja `locations`: `organization_id`, `name`, `slug`, `code`, adres (`street`, `building`, `postal_code`, `city`), `latitude`/`longitude` nullable, `phone`, `email`, `opening_hours` json, `photo`, `gallery` json, `description`, `is_active`, `sort_order`, **`primary_slot`** + UNIQUE `(organization_id, primary_slot)`, UNIQUE `(organization_id, slug)` |
| 1.2 | Model `Location` + `BelongsToOrganization` + `Auditable`; casty `gallery`/`opening_hours` → array |
| 1.3 | `LocationResource` — 6 plików wg wzorca `ServiceAreas/**`. **Własny `canViewAny()`** (`hasAnyRole(['admin','super-admin'])`), bez `$module` |
| 1.4 | Zdjęcie siedziby + galeria (`FileUpload` wg `PostResource:102` / `PortfolioItemResource`), `directory('locations/{tenantId}/...')` |
| 1.5 | Geolokalizacja: **nowy** `location-map-picker.blade.php` (kopia bez `radius_km`/`color_hex`) |
| 1.6 | Migracja: dla każdego tenanta utwórz oddział główny z `SettingsManager::contactDetailsFor()`, `primary_slot = 1`. Obserwator: **pierwsza lokalizacja tenanta zawsze staje się główna** |
| 1.7 | Wyświetlanie lokalizacji na stronach: wpis `'locations'` w `ContentGridResolver::CONTENT_TYPES` + gałąź `optionsForType()` + gałąź w `content-grid.blade.php:108` + **karta `x-ios.location-card`** |

**Pełny kontrakt karty (stan po 2026-08-29):** symbol oddziału jako badge, nazwa, adres,
opis (`Str::limit` 120), godziny otwarcia, zdjęcie nagłówkowe, pasek do 4 miniatur galerii
z licznikiem `+N`, telefon (`tel:`), e-mail (`mailto:`), link do Google Maps ze współrzędnych
z fallbackiem na adres. Wąski zakres zapisany tu pierwotnie („adres, zdjęcie, godziny,
telefon") jest dokładnie powodem, dla którego `code`, `email`, `description` i `gallery`
były zbierane od kroku 1.1 i **nigdy nie docierały do klienta**. Przy dokładaniu kolumny
do `LocationResource` dopisz ją także tutaj albo świadomie zapisz, że nie ma jej pokazywać. |

Krok 1.7 nie tworzy nowego bloku — istniejący blok „Siatka treści" czyta rejestr typów treści,
więc lokalizacje po prostu dochodzą do listy obok usług, postów i promocji. Jedyna nieoczywistość:
wszystko poza `services` trafia dziś do `x-cms.card`, który czyta tylko tytuł, excerpt i obraz —
adres i godziny wymagają własnej karty.

Po tej fazie właściciel ma adres, zdjęcie, galerię i lokalizacje na stronie **bez najmniejszego
dotknięcia magazynu**. `multi_location_stock` nadal OFF.

### Faza 2 — Stan magazynowy per oddział (kotwica)

| # | Krok |
|---|---|
| 2.1 | Migracja `service_location_stocks`: `organization_id`, `service_id`, `location_id`, `quantity`, `is_active`; UNIQUE `(service_id, location_id)`, indeks `(location_id, service_id)` |
| 2.2 | `SyncServiceLocationStock` — materializacja brakujących wierszy (qty 0), `insertOrIgnore` **poza** ścieżką blokady |
| 2.3 | Backfill: cały `quantity_total` → wiersz stanu oddziału domyślnego |
| 2.4 | `Service::recalculateQuantityTotal()` — `quantity_total` staje się **mirrorem** `SUM(stocks.quantity)`, wołanym wyłącznie w istniejącej transakcji na zablokowanym wierszu |
| 2.5 | Panel: RelationManager „Stany magazynowe" na `ServiceResource`. **Dla tenanta jednooddziałowego `TextInput` „Ilość w magazynie" (`ServiceResource.php:270`) zostaje** — `afterSave` routuje wartość do wiersza siedziby głównej |

> Krok 2.5 wprost odrzuca rozwiązanie z dwóch wariantów, które zamieniały to pole na `disabled`
> dla wszystkich. Dzisiejszy tenant `budowlana` nie może stracić pola, w które wpisuje liczbę.

### Faza 3 — Egzemplarze

**Cel biznesowy (doprecyzowany 2026-09-07):** nie sama ewidencja, tylko **kontrola, który
konkretny sprzęt został wydany i czy wrócił ten sam**. Numer seryjny bez powiązania z wydaniem
służy inwentaryzacji, a wypożyczalnia potrzebuje kontroli.

| # | Krok |
|---|---|
| 3.1 | Migracja `service_units`: `organization_id`, `service_id`, **`location_id`**, `identifier` (**nullable, wolny tekst**), `inventory_number`, `status` (`available`/`maintenance`/`in_transit`/`retired`), `acquired_at`, `notes`; UNIQUE `(organization_id, identifier)` — MySQL dopuszcza wiele `NULL`, więc egzemplarze bez numeru nie kolidują |
| 3.2 | Obserwator utrzymujący kotwicę: `stocks.quantity = COUNT(units WHERE location_id = L AND status = 'available')`, **w tej samej transakcji** |
| 3.3 | Generator: z istniejącej `quantity_total` twórz N egzemplarzy **bez numeru** w oddziale domyślnym |
| 3.4 | Panel: RelationManager „Egzemplarze" na produkcie — numer, oddział, status, historia |
| 3.5 | Serwis pojedynczej sztuki: `status = maintenance` zdejmuje 1 z kotwicy (dziś jedyny wyłącznik to `is_active` na **całej** usłudze — all-or-nothing) |
| 3.6 | **Wydanie: pracownik wskazuje egzemplarz.** Powiązanie egzemplarza z pozycją zamówienia w momencie wydania. Jeśli wybrana sztuka nie ma jeszcze numeru — pracownik wpisuje go **na miejscu** |
| 3.7 | **Zwrot: walidacja zgodności.** Numer inny niż wydany → **wyraźne ostrzeżenie i wymagane potwierdzenie**, nigdy twarda blokada — wymiana sprzętu w trakcie wypożyczenia bywa uzasadniona |
| 3.8 | Numery egzemplarzy w **protokole wydania i zwrotu** (PDF) |

#### Decyzje właściciela produktu (2026-09-07)

**Numer to własne oznaczenie firmy**, nie numer producenta — pole tekstowe **bez wymuszonego
formatu**. Wypożyczalnie mają swoje systemy oznaczeń („KOP-04" na naklejce) i wymuszenie
formatu wykluczyłoby dokładnie tych odbiorców.

**Egzemplarze powstają dla każdego produktu, numer jest opcjonalny.** Świadomy kompromis:
spójność kosztem tego, że część sztuk zostanie nienumerowana. Rozbrojone krokiem 3.6 — numer
uzupełnia się przy pierwszym wydaniu, więc ewidencja wypełnia się przez używanie, a nie
jednorazowym spisem magazynu.

**Egzemplarz jest widoczny w zamówieniu dla administratora i pracownika.** Klient go nie widzi
i nie potrzebuje — front się nie zmienia.

**Przypisanie następuje przy wydaniu, nie przy rezerwacji.** Klient rezerwuje „młot wiertarski",
pracownik przy odbiorze wskazuje konkretną sztukę. Przypisywanie przy składaniu zamówienia
komplikowałoby dostępność i wymagało zwalniania przypisań przy anulowaniu.

#### Ilość > 1 — rozstrzygnięcie (2026-09-08)

**Problem:** `order_items.quantity` może być większe od 1 — strona sprzętu wysyła zaszyte `1`
(`services/show.blade.php:296`), ale **koszyk pozwala wpisać dowolną liczbę**
(`cart/show.blade.php:117-123`, `min="1"`, bez górnego limitu) i `CartService::updateQuantity()`
waliduje wtedy dostępność. Egzemplarz ma tożsamość, ilość jest liczbą — „pięć sztuk" nie wiąże
się z jednym numerem.

Utrzymywaliśmy więc **dwa sprzeczne modele**: „pozycja = N wymiennych sztuk" (koszyk,
matematyka dostępności, `× quantity` w mailach i protokołach) oraz „jedna rezerwacja = jedna
sztuka w oknie czasowym" (strona sprzętu, wcześniejsza decyzja o braku selektora ilości).

**Decyzja:** koszyk zostaje bez zmian — klient może zmienić ilość i tam przechodzi walidacja
dostępności. Przy **składaniu zamówienia** jedna pozycja koszyka o ilości N rozwija się
w **N pozycji zamówienia po jednej sztuce**.

Dzięki temu **jedna pozycja zamówienia = jeden egzemplarz**, zawsze i wszędzie — bez tabeli
pośredniej i bez zamiany `quantity` na „listę egzemplarzy" w wydaniu, zwrocie, protokole
i panelu.

**Ryzyko sprawdzone przed decyzją:** pętla walidacyjna z Fazy 0 (agregacja popytu rodzeństwa,
blokady, `CartService.php:213-260`) iteruje po pozycjach **koszyka** i kończy się przed
tworzeniem `OrderItem` (`:348`). Rozwinięcie dotyka **wyłącznie** bloku tworzącego —
najbardziej wrażliwy kod, naprawiony po realnym oversellu, zostaje nietknięty.

Skutek widoczny: zamówienie i protokół pokażą N wierszy zamiast jednego z „× N". To zysk —
protokół, który klient podpisuje, wymienia każdą sztukę z jej numerem osobno.

**Nadużycia nie ogranicza system.** Klient może zamówić trzy identyczne sztuki na ten sam
termin; jeśli obsłudze coś wyda się podejrzane, dzwoni pod wskazany numer. Świadoma decyzja
właściciela produktu.

#### Skutek uboczny na plus: kaucja przestaje się rozjeżdżać

Do tej zmiany `orders.deposit_amount` liczyło `kaucja × ilość` (`CartService.php:270`),
a pojedynczy `order_items.deposit_amount` zapisywał kaucję **bez** mnożenia. Przy ilości 3
zamówienie mówiło 900 zł, a jego własna pozycja 300 zł — niezmiennik „suma kaucji pozycji =
kaucja zamówienia" z `models.md` był złamany, choć nikt tego nie zauważył, bo pole pozycji
nie jest dziś nigdzie czytane. Po rozwinięciu na N wierszy po jednej sztuce obie liczby są
tą samą liczbą. Naprawione mimochodem, bez osobnej zmiany w kodzie.

#### Nazewnictwo kolumny — rozstrzygnięcie

`model-danych.md:214` mówi `serial_number`, ten plan mówi `identifier`. **Obowiązuje
`identifier`** — nowsze i zgodne z decyzją, że numer jest **własnym oznaczeniem firmy**,
nie numerem seryjnym producenta. `model-danych.md` poprawione (Faza 3 krok 1).

> **Egzemplarz wypożyczony pozostaje `available`** i przypisany do oddziału wydania. Zajętość
> mieszka wyłącznie w rezerwacjach. Złamanie tej zasady = podwójne odejmowanie sprzętu.
>
> To **nie** stoi w sprzeczności z krokiem 3.6: status odpowiada na pytanie „gdzie mieszka
> i czy sprawny", a powiązanie z zamówieniem — „u kogo fizycznie jest". Dwa różne pytania,
> dwa różne pola.

### Faza 4 — Rdzeń dostępności

| # | Krok |
|---|---|
| 4.1 | `getAvailableQuantity(..., ?int $locationId = null)` — parametr **na końcu**. Gałąź `null`: kod bit w bit dzisiejszy, czyta `services.quantity_total`. Gałąź z oddziałem: pojemność z kotwicy + filtr |
| 4.2 | Filtr lokalizacji **w outer WHERE** na `order_items` — nigdy w `whereHas`, nigdy w JOIN na `orders`, nigdy w `Order::scopeExpired()` ani w gałęzi `pending_payment` (`OrderItem.php:93-113` wymaga lustrzaności) |
| 4.3 | `lockStock()` — blokada na wierszu kotwicy, hierarchia: `services` po `service_id` rosnąco (istniejąca kolejność z `CartService.php:167`), potem kotwica. `Service::lockForUpdate()` **zostaje** przez całą fazę |
| 4.4 | Przepięcie 6 ścieżek zapisu: `CartService:98`, `:192`, `:464`; `CreateRental:43`; `EditRental:43` |
| 4.5 | **`RentalExtensionService::checkAvailabilityForExtension()` — zmiana sygnatury o `$locationId`** (9. wywołanie) |
| 4.6 | `getMonthlyAvailability(..., ?int $locationId = null)` — **w jednym kroku z endpointem API**, inaczej kalendarz kłamie |
| 4.7 | `availabilityForServices(Collection $services, ...)` — **zbiorcze**, `GROUP BY service_id, location_id`. Bez tego kafelek na `/wypozyczalnia/{kategoria}` to N+1 na nieograniczonej liście |
| 4.8 | Migracje: `location_id` nullable + indeks `(service_id, location_id, start_date, end_date)` na `rentals`, `order_items`, `cart_items`; backfill otwartych rezerwacji do oddziału domyślnego |

> Kolumny zostają **nullable na stałe**. Wymuszanie `NOT NULL` w środku planu było w jednym
> z wariantów jedynym krokiem nieodwracalnym, niepodzielnym i umieszczonym w środku — odrzucone.

> **Stan 2026-09-09 (kroki 4.6/4.7, ten sam dzień co etap C):** oba zaimplementowane.
> `getMonthlyAvailability(..., ?int $locationId = null)` mirroruje `getAvailableQuantity()`'s
> null-branch/lock-hierarchia (`RentalAvailabilityService.php`) — nigdy nie blokuje, gałąź
> `null` bit w bit dzisiejsza. `availabilityForServices(Collection $services, Carbon $start,
> Carbon $end): array` (ten sam plik) — 3 zapytania zbiorcze zawsze, niezależnie od liczby
> usług (zmierzone: 3 dla 3 usług, 3 dla 50 — `RentalAvailabilityServiceBulkTest`), zwraca
> `[serviceId => ['total' => int, 'locations' => [locationId => int]]]`. **Nie wpięte do
> żadnego widoku** — `RentalController::showCategory()` nietknięty, to zadanie Fazy 5.
>
> **Rozstrzygnięcie pytania o źródło `$locationId` dla publicznego API** (nie zgadywane —
> zbadane): oba endpointy `RentalBookingController` (`:31` `checkAvailability`, `:48`
> `monthlyAvailability`) dostały **opcjonalny query param `location_id`**, fail-closed
> zwalidowany przez `Rule::exists('locations','id')->where('organization_id',
> $service->organization_id)` — obcy/nieistniejący `location_id` to `422`, nigdy ciche
> „wpuszczamy wszystkich" (`ServiceAreaValidator`'s antywzorzec, wprost odrzucony w
> `agent-usage.md`). Scope po `$service->organization_id`, nie po ponownym rozwiązywaniu
> tenanta z requestu — `{service:slug}` jest już związane przez `Service::BelongsToOrganization`
> fail-closed (VULN-003 Layer 2) zanim ten kod się wykona, więc wartość jest już zaufana.
> Brak parametru = `null` = dzisiejsze zachowanie globalne, zero regresji. `LocationContext`
> (Faza 5.1) nie musi istnieć — parametr jest bezstanowy; kiedy przełącznik z kroku 5.2
> powstanie, zacznie go po prostu wysyłać. Oba endpointy zostały przepięte **w tym samym
> kroku**, zgodnie z kryterium akceptacji: gdyby tylko kalendarz albo tylko punktowe
> sprawdzenie akceptowały lokalizację, dwa zapytania o ten sam dzień i oddział mogłyby się
> nie zgodzić — dowód zgodności: `RentalBookingControllerTest::
> test_point_check_and_calendar_agree_for_the_same_location_and_day`.
>
> Weryfikacja: SQLite 1875 passed / 5 skipped (0 failed) — baseline 1854 + 21 nowych testów,
> dokładna zgodność. MySQL 8.0: `tests/Feature/Database` 183/183, oraz cały nowy/zmieniony
> zestaw (`RentalAvailabilityServiceLocationTest`, `RentalAvailabilityServiceBulkTest`,
> `RentalBookingControllerTest`, `RentalAvailabilityServiceTest`) 59/59 — `GROUP BY
> service_id, location_id` w `availabilityForServices()` sprawdzony pod `ONLY_FULL_GROUP_BY`.
> `bash scripts/test-concurrency.sh` — 4/4, bez zmian (te kroki nie dotykają ścieżki zapisu).
> Dowód zgodności zbiorczego z pojedynczym: `RentalAvailabilityServiceBulkTest`'s parity testy
> porównują `availabilityForServices()` z N wywołaniami `getAvailableQuantity()` na tych samych
> danych, nie z ręcznie wyliczonymi liczbami. **Faza 4 zamknięta w całości.**

### Faza 5 — Front klienta

| # | Krok |
|---|---|
| 5.1 | `LocationContext` — sesja + middleware `ShareSelectedLocation` walidujący przynależność do **bieżącego** tenanta (stale session po zmianie subdomeny). **Jedno źródło prawdy** `selectionRequired()` czytane przez header, stronę sprzętu, koszyk i checkout |
| 5.2 | Przełącznik w headerze — desktop + drawer mobilny. Ukryty, gdy tenant ma jeden aktywny oddział (auto-wybór) |
| 5.3 | Kafelki: ożyw `$quantityAvailable` (`service-card.blade.php:40`) → dostępność **w wybranym oddziale**. **Oba** listingi (`services/index.blade.php:37-71` i `x-ios.service-card`) |
| 5.4 | Strona sprzętu: `services/show.blade.php:71-72` i `:323-326` przestają pokazywać `quantity_total`, zaczynają pokazywać dostępność wybranego oddziału |
| 5.5 | „Dostępne też w: Gdańsk (2 szt.)" — z `availabilityForServices`. **Bez dystansu** (patrz Poza zakresem) |

> **Stan 2026-09-09 (krok 5.1, gałąź `feature/lokalizacje-faza5-kontekst`, niezmergowana):**
> `App\Support\LocationContext` + `App\Http\Middleware\ShareSelectedLocation`, dopisany do
> globalnej grupy `web` (`bootstrap/app.php`, zaraz po `CheckMaintenanceMode`). `selectionRequired()`
> zaimplementowane dokładnie jak w opisie kroku: `false` dla 0 lub 1 aktywnej lokalizacji tenanta,
> `true` dla 2+, niezależnie od tego, czy coś jest już wybrane w sesji — to jest WŁAŚCIWOŚĆ
> TENANTA, nie stanu sesji. `selected()` samodzielnie rewaliduje wybór przy każdym odczycie
> (bezpieczne nawet bez middleware — konsola, testy, przyszły komponent Livewire poza grupą
> `web`); middleware istnieje wyłącznie po to, żeby surowa wartość w sesji nie została „duchem"
> dla kodu, który kiedyś odczyta ją bezpośrednio. Tenant zawsze z `TenantFeature::currentTenant()`
> (request attribute) — nigdy z sesji (VULN-003 Layer 8). Kryterium akceptacji („obcy tenant w
> sesji → kontekst czyszczony, nie 500") zweryfikowane przez prawdziwy request HTTP
> (`ShareSelectedLocationTest`), nie przez wywołanie klasy w izolacji. Ustalenie o zasięgu
> ciasteczka: `SESSION_DOMAIN` jest falsy w KAŻDYM środowisku tego repo (dev: literalne `null` w
> `.env.example`, `env()` konwertuje na prawdziwe `null`; prod: pusty string w
> `docker-compose.prod.yml`) → ciasteczko sesji jest host-only (RFC 6265) wszędzie, więc
> carry-over między subdomenami przez samo ciasteczko jest dziś niemożliwy — middleware i tak
> waliduje defensywnie, bo usunięta/dezaktywowana lokalizacja na TYM SAMYM hoście wystarczy do
> tego samego problemu. Nic jeszcze nie czyta `LocationContext` poza middleware i testami —
> żaden widok nie dotknięty. Weryfikacja: `pint --test` 966/966 (962+4 nowe pliki); `php artisan
> test` (SQLite) 1899 passed/5 skipped/0 failed (1878+21 nowych testów, dokładna zgodność).
> Pełny opis: `README.md` tego katalogu.

> **Stan 2026-09-09 (krok 5.2, gałąź `feature/lokalizacje-faza5-przelacznik`, niezmergowana):**
> przełącznik w `components/nav/header.blade.php` — desktop `x-interactive.dropdown` w pasku akcji
> i lista w mobilnym drawerze, oba czytające `LocationContext::selectionRequired()` jako
> **jedyny** warunek renderu (nic doklejonego koniunkcją). Tenant z 0 lub 1 aktywną lokalizacją
> dostaje ZERO śladu bloku w wyjściowym HTML — zweryfikowane asercją na nieobecność, nie na
> `hidden`/`display:none`, i falsyfikowalnie (patrz niżej). Nowa trasa `POST /lokalizacja/wybierz`
> (`location.select`) → `App\Http\Controllers\LocationSelectionController::store()`, middleware
> `[ResolveTenant, RequireTenant, throttle:30,1]`, **bez `auth`** — kontekst jest sesyjny, nie
> przywiązany do zalogowanego użytkownika. Walidacja `Rule::exists('locations','id')
> ->where('organization_id', $tenant->id)->where('is_active', true)` (ten sam kształt co
> `RentalBookingController::locationIdRules()`) odrzuca obcego/nieaktywnego kandydata **przed**
> wywołaniem `LocationContext::set()` — `set()` dokumentuje niezgodność jako błąd wołającego
> (rzuca), więc walidacja w kontrolerze jest tym, co zamienia hand-crafted `location_id` w zwykłą
> odmowę zamiast 500. Powrót po wyborze: ukryte pole `redirect_to` renderowane przez nas z
> `url()->full()` (nigdy z `Referer`), zwalidowane w kontrolerze przez
> `IntendedDestination::isSameOrigin()` — wartość poza originem spada na `route('home')`.
>
> **Odstępstwo od enumeracji API zgłoszenia, świadome:** `LocationContext::activeLocations()`
> zmieniona z `private` na `public` — przełącznik potrzebuje samych wierszy do wyrenderowania
> opcji, a jedyna alternatywa (osobne zapytanie `Location::active()->...` w widoku) jest
> dokładnie duplikacją, przed którą ostrzega docblock tej klasy na górze pliku. Cache
> per-instancję i skan po `organization_id` (nie po ambientnym scope) zostają nietknięte —
> zmieniła się wyłącznie widoczność.
>
> Falsyfikowalność (trzy niezależne sprawdzenia, każde cofnięte po potwierdzeniu czerwonego
> wyniku): `$__locationSwitcherVisible = true` na sztywno →
> `test_single_location_tenant_gets_no_trace_of_the_switcher` pada; usunięcie
> `->where('organization_id', ...)` z `Rule::exists(...)` →
> `test_selecting_another_tenants_location_is_denied_...` pada; usunięcie `isSameOrigin()` z
> gałęzi przekierowania → `test_an_off_origin_redirect_to_is_not_followed` pada (asercja łapie
> realny otwarty redirect na `https://evil.example/steal`).
>
> **Poprawki z code review (2026-09-09, ten sam dzień):** (1) powrót po wyborze walidowany teraz
> `IntendedDestination::isSafeUrl()` (origin ORAZ `DENYLISTED_PATH_PREFIXES` — `/admin`,
> `/platform`, `/livewire`, `/api`, `/webhooks`), nie samym `isSameOrigin()` — trasa jest publiczna
> i bez uwierzytelnienia, więc `redirect_to=/admin/...` przechodziłoby walidację origin-only mimo
> realnego celu w panelu. Metoda upubliczniona w `IntendedDestination` (ta sama zasada co
> `activeLocations()` niżej — reużycie zamiast kopiowania listy prefiksów do kontrolera).
> (2) `redirect_to` przestało być regułą `$request->validate()` (przekroczenie `max:2048` odrzucało
> **całe** żądanie, w tym wybór oddziału) — teraz sprawdzane osobno w
> `resolveRedirectTarget()`, nieprawidłowa/zbyt długa wartość po prostu spada na `route('home')`,
> a sam wybór oddziału przechodzi. (3) obie listy oddziałów (desktop dropdown, mobilny drawer)
> dostały `max-h-72 overflow-y-auto` — brak limitu liczby oddziałów na tenanta, a lista bez tego
> wychodziłaby poza ekran bez możliwości przewinięcia; dostępność z klawiatury zachowana natywnie
> (Tab przewija najbliższego przewijalnego przodka do widocznego obszaru, bez dodatkowego JS).
> Trzy nowe testy, wszystkie sfalsyfikowane i cofnięte: przywrócenie `isSameOrigin()` zamiast
> `isSafeUrl()` czerwieni `test_a_same_origin_but_denylisted_path_redirect_to_is_not_followed`;
> przywrócenie `redirect_to` do `$request->validate()` czerwieni
> `test_an_overlong_redirect_to_does_not_block_the_location_selection`; usunięcie `max-h-72` z
> jednej z klas czerwieni `test_both_switcher_render_sites_have_a_bounded_scrollable_list`.
>
> Weryfikacja: `pint --test` 969/969 (bez zmiany liczby plików — `IntendedDestination.php` już
> istniał); `php artisan test` (SQLite) 1913 passed/5 skipped/0 failed (1910+3 nowe testy,
> dokładna zgodność); `npm run build` wykonany. MySQL 8.0 nie uruchamiany osobno — brak nowych
> migracji, walidacja jest zwykłym `Rule::exists`.

> Krok 5.4 jest obowiązkowy w tej samej fazie co 4.1. „Zero zmian w Blade" było reklamowane
> jako zaleta jednego z wariantów — jest odwrotnie: klient w oddziale Gdańsk zobaczyłby
> „5 szt. w magazynie" i kalendarz mówiący „niedostępny". To regresja zaufania, nie oszczędność.

> **Ilość zostaje jedna sztuka na rezerwację — świadomie.** Kalendarz istnieje po to, żeby klient
> za każdym razem wyklikał daty; potrzebując dwóch sztuk, powtarza przejście. Liczba na kafelku
> jest informacją „czy w ogóle jest sens", a rozstrzygnięcie zapada przy składaniu zamówienia.
> **Ta rewalidacja już działa:** `CartService::convertToOrder()` (`CartService.php:184-192`)
> blokuje wiersz i sprawdza dostępność ponownie dla każdej pozycji w transakcji, a `CartItem`y
> nie rezerwują niczego (`CartService.php:140`) — kto pierwszy zapłaci, ten ma sprzęt. Nic tu
> nie trzeba dobudowywać, wystarczy przepuścić przez to `$locationId` (krok 4.4).

> **Krok 5.5 — zmergowany na `develop`** (PR #270, „pokaż, w którym oddziale sprzęt stoi
> wolny"). Poniższy opis (pierwotnie datowany 2026-09-09, gałąź
> `feature/lokalizacje-faza5-dostepne-gdzie-indziej`) poprawiony 2026-09-19 przy code
> review kroku 6.5 — status „niezmergowana" był nieaktualny.
>
> „Dostępne też w" w `services/show.blade.php`, tuż pod istniejącym badge'em
> dostępności, przed kalendarzem. `ServiceController::availableElsewhere()` czyta WYŁĄCZNIE
> `$entry['locations']` z tego samego `availabilityForServices()` wywołania, które
> `rentalAvailabilityFor()` już robi dla badge'a (krok 5.4) — zero nowego zapytania o
> dostępność. Nazwy oddziałów z `LocationContext::activeLocations()`.
>
> **Rozstrzygnięcia (zgłoszenie `86cbahqgn`), z uzasadnieniem:**
> 1. Sekcja pojawia się WYŁĄCZNIE gdy `selectedLocationId !== null` — brak wyboru pokazuje
>    sumę globalną (`availableQuantityFor()`'s own docblock), więc nie ma „tu", z którym
>    kontrastować „gdzie indziej"; ten sam numer już obejmuje wszystkie oddziały. Gdy wybór
>    istnieje: sekcja renderuje się dla KAŻDEGO innego aktywnego oddziału z zapasem > 0,
>    **niezależnie od stanu wybranego oddziału** — kryterium zgłoszenia to „wolny gdzie
>    indziej", nie „wolny gdzie indziej I pusto tutaj". Klient widzący 1 sztukę tu może wciąż
>    chcieć wiedzieć, że 4 czekają w innym oddziale; ukryty próg pogrzebałby informację, o którą
>    prosi kryterium akceptacji.
> 2. Bez limitu liczby pozycji i bez przesortowania po ilości — kolejność to
>    `activeLocations()->ordered()` (ten sam wybór co przełącznik w headerze dla identycznych
>    danych, Faza 5.2).
> 3. Tenant z jednym oddziałem: `selected()` auto-wybiera go za darmo, więc `$locationId` NIE
>    jest `null`, ale `activeLocations()->reject()` zostawia pustą listę — sekcja i tak nigdy
>    się nie renderuje. Zweryfikowane testem, nie tylko wywnioskowane.
>
> **`LocationContext` związany `scoped()` (`AppServiceProvider::register()`), pierwszy taki
> przypadek w projekcie.** Przed tym krokiem `header.blade.php`'s `app(LocationContext::class)`
> i instancja wstrzyknięta do kontrolera były DWIEMA oddzielnymi instancjami (domyślna
> rozdzielczość kontenera — świeża instancja per wywołanie) z dwoma oddzielnymi
> `$activeLocationsCache` — dodanie tej sekcji zapłaciłoby więc DRUGIE zapytanie o `locations`,
> które przełącznik w headerze już opłacił chwilę wcześniej w TYM SAMYM żądaniu. `scoped()` (nie
> `singleton()` — `architecture-models.md` wprost zakazuje singletona dla tej klasy) sprawia, że
> oba miejsca dzielą jedną instancję/cache przez czas życia żądania; pod kolejką `scoped()` jest
> czyszczone między jobami (`Illuminate\Queue\QueueServiceProvider`), więc nie odtwarza ryzyka
> wycieku tenanta, przed którym ostrzega ten sam plik.
>
> Dowód (nie deklaracja): zapytanie o kształt `activeLocations()` (`from "locations" ... order
> by "sort_order", "name"`, bez `id = ?`/`LIMIT`, odróżnione od `find()`'s pojedynczego
> odczytu) policzone w logu zapytań JEDNEGO żądania — dokładnie 1. Ręczne cofnięcie `scoped()`
> do zwykłego bindowania (przywrócone zaraz po pomiarze) reprodukuje dokładnie 2. Test
> `test_the_active_locations_query_the_header_switcher_needs_is_shared_with_the_new_section_not_duplicated`
> asertuje `assertCount(1, ...)` na tym samym filtrze. **Metoda z diffu policzonej przed/po
> liczby zapytań (`->get()` × 2 w jednym teście) okazała się fałszywie zielona w obie strony**
> — harness testowy Laravela nie niszczy kontenera między symulowanymi żądaniami w jednym
> teście, więc `scoped()`'s cache przeżywa „rozgrzewkowe" wywołanie i maskuje realny koszt;
> zmierzone: wariant porównawczy przechodził identycznie z `scoped()` i bez niego.
>
> Weryfikacja: `pint --test` 970/970; `php artisan test` (SQLite) 1932 passed/5 skipped/0
> failed (1922+10 nowych testów, dokładna zgodność); `npm run build` wykonany. 10 nowych testów
> w `RentalCatalogueLocationAvailabilityTest`, każdy sfalsyfikowany ręcznie (kod złamany →
> czerwony wynik → cofnięty), w tym dwa przez tymczasowe wyłączenie `availableElsewhere()` i
> jeden przez tymczasowe usunięcie `scoped()` z `AppServiceProvider`.

### Faza 6 — Koszyk i checkout

| # | Krok |
|---|---|
| 6.1 | `carts.location_id` (**na koszyku, nie na pozycji**) — czyni „jedno zamówienie = jeden punkt odbioru" niemożliwym do złamania |
| 6.2 | `CartService::setLocation()` z rewalidacją dostępności; zmiana oddziału z niepustym koszykiem to **jawna decyzja klienta**, nie błąd przy checkoucie |
| 6.3 | `orders.pickup_location_id` + snapshoty `pickup_location_name`/`_address`; dopisanie do `$auditInclude` i do guardu immutability `Order::updating()` |
| 6.4 | Walidacja `SubmitCheckoutRequest`: `Rule::exists('locations','id')->where('organization_id', $tenantId)`. **Fail-closed** — nie kopiować failsafe'u z `ServiceAreaValidator:25-33` („brak obszarów = wpuszczamy wszystkich") |
| 6.5 | Protokół wydania (PDF) i maile zawierają adres oddziału odbioru |

> **Bramka koszyka/checkoutu (code review kroku 5.1, 2026-09-09):** warunek „trzeba wybrać
> oddział, a nic nie jest wybrane" to `LocationContext::selectionRequired() && $this->selected()
> === null`. Ma to być **JEDNA metoda tej klasy** (np. `LocationContext::mustPrompt(): bool`),
> nie warunek składany osobno w 6.2/6.4 i w kroku 5.2 (header). Zgłoszenie 5.1 wprost ostrzega
> przed rozproszeniem reguły `selectionRequired()` po `->options()` formularzy — ten sam błąd
> popełniony inaczej to cztery miejsca liczące tę samą koniunkcję samodzielnie.

> **Etap A — kroki 6.1/6.3/6.4 dostarczone (2026-09-10, branch `feature/lokalizacje-faza6-odbior`).**
> Krok 6.2 (`CartService::setLocation()` z rewalidacją) i 6.5 (protokół/maile) świadomie
> POZA zakresem tej dostawy.
>
> **`LocationContext::mustPrompt(): bool`** dodana dokładnie jak zapowiada notatka wyżej —
> `selectionRequired() && selected() === null`. Jedyne miejsce liczące tę koniunkcję; 6.4 jej
> używa, 6.2/5.2 mają jej użyć zamiast własnej kopii.
>
> **Relacja koszyk↔pozycja (rozstrzygnięcie):** `carts.location_id` (6.1) i `cart_items.location_id`
> (Faza 4.8) są NIEZALEŻNE — pierwsza to wymiar ODBIORU, druga to wymiar DOSTĘPNOŚCI
> (kontrakt-dostepnosci.md Zasada 7). Pozycja NIE dziedziczy z koszyka w tej dostawie:
> `CartController::add()` nigdy nie przekazywał `$locationId` do `CartService::addItem()` (zweryfikowane
> grepem), więc `cart_items.location_id` jest dziś martwe w produkcji niezależnie od tej zmiany.
> Źródłem prawdy dla punktu odbioru przy checkoucie jest WYŁĄCZNIE `carts.location_id`.
>
> **Kto zapisuje `carts.location_id`:** `CartService::getOrCreateCart()` — TYLKO przy tworzeniu
> NOWEGO (więc zawsze pustego) koszyka, z `LocationContext::selectedId()`. Gałąź „koszyk już
> istnieje" nigdy go nie nadpisuje — to świadomie zostawione krokowi 6.2, bo zmiana lokalizacji na
> NIEPUSTYM koszyku wymaga rewalidacji pozycji, której ta dostawa nie buduje.
>
> **Niezmienność punktu odbioru (rozstrzygnięcie):** MUTOWALNY, nie w `$immutable` w
> `Order::updating()` — ale w `$auditInclude`, więc każda zmiana jest audytowana. Uzasadnienie:
> sprzęt fizycznie stoi w oddziale, klient legalnie dzwoni z prośbą o zmianę przed odbiorem; to ten
> sam „ostrzegaj, nie blokuj" co Faza 3 dla niezgodnego zwrotu, zastosowany krok wcześniej w tym
> samym cyklu życia. Finansowe/prawne pola (kwoty, zgody RODO) są immutable, bo nie mają
> odpowiednika tej reguły — audytowalność, nie niezmienność, jest właściwym mechanizmem tutaj.
>
> **Istniejące zamówienia/koszyki (rozstrzygnięcie):** backfill TYLKO otwartych — dokładnie ta sama
> definicja „blokuje dostępność" co Faza 4.8 (`paid`/`confirmed`/`in_progress` lub `pending_payment`
> w oknie TTL/grace). Zamknięte zamówienia (`completed`/`cancelled`/faktycznie wygasłe) i
> nieaktywne koszyki (`converted`/`abandoned`) NIE są dotykane — to rekord historyczny sprzed
> istnienia tej koncepcji, retroaktywne przypisanie obecnego oddziału głównego byłoby fikcją, nie
> faktem. Bez backfillu aktywnych koszyków fail-closed walidacja checkoutu zablokowałaby KAŻDEGO
> klienta w trakcie sesji w dniu wdrożenia — zmierzone, nie założone (patrz niżej).
>
> **Oddziały nieaktywne:** `SubmitCheckoutRequest`'s `Rule::exists` filtruje `is_active = true` —
> ta sama postawa co `RentalBookingController`/`LocationSelectionController`. Oddział wyłączony
> między dodaniem do koszyka a checkoutem odrzuca zamówienie (422), nie cicho podstawia inny
> oddział. Od 1.01.2027 klient dowiaduje się o tym już w koszyku i tam wybiera inny oddział
> (`cart-order-system.md`, „Branch switched off").
>
> **Zero-regresji (odkrycie, nie założenie):** ŻADNA ścieżka provisioningu nowego tenanta
> (`registro:tenant-provision`) nie tworzy `Location` automatycznie — tylko jednorazowy backfill
> Fazy 1 dotknął tenantów ISTNIEJĄCYCH w tamtym momencie. Tenant z ZERO lokalizacji (dziś: każdy
> świeżo dostarczony, dopóki admin ręcznie nie doda oddziału w panelu) MUSI checkoutować identycznie
> jak przed całym tym planem — pierwsza wersja `pickup_location_id` jako gołe `required` złamałaby
> to (odkryte przez 45 czerwonych testów istniejącej suity, nie przez recenzję). Naprawa:
> `Rule::requiredIf(fn () => LocationContext::mustPrompt())` — wymaga wyboru WYŁĄCZNIE dla
> faktycznie niejednoznacznego tenanta (2+ aktywne, nic nie rozwiązane), nigdy dla zero- ani
> jedno-lokalizacyjnego.
>
> **Weryfikacja:** `pint --test` 982/982 (SQLite); `php artisan test` 1985 passed/5 skipped/0
> failed (SQLite, baseline 1935 + 50 nowych); pełna suita **na prawdziwym jednorazowym `mysql:8.0`**
> 1982 passed/5 skipped/**3 failed** — te 3 istniały już przed tą zmianą i są niezwiązane
> (`ServiceTest`/`NormalizesEmptyJsonToNullTest`, kolejność kluczy JSON MySQL vs SQLite, znany wzorzec
> z `tests.md`). `tests/Feature/Database` osobno: 211/211 na MySQL, w tym naprawiony
> `CreateLocationsTableMigrationTest` (patrz `ci-cd-troubleshooting.md`, incydent 2026-09-10 — trzeci
> wystąpienie tej samej klasy błędu co rc26/rc31, tym razem złapane lokalnie przed PR-em).
> `bash scripts/test-concurrency.sh` 4/4 zielone, bez zmian (żadna ze zmian nie dotyka blokad
> `RentalAvailabilityService`). Każdy kluczowy test (fail-closed guard, audyt, cross-tenant reject)
> sfalsyfikowany ręcznie: zepsuty → czerwony → cofnięty, `git diff` czysty po każdym.
>
> **Czego NIE zweryfikowano:** UI (brak zmian w Blade — punkt odbioru NIE ma dziś żadnego pola
> formularza; rozwiązywany wyłącznie przez `LocationContext`/`carts.location_id`, zero nowego kroku
> dla klienta); Faza 6.5 (protokół/maile z adresem oddziału) — poza zakresem, `pickup_location_name`/
> `_address` istnieją i są gotowe do odczytu, ale nic jeszcze ich nie czyta.

> **Runda code review (2026-09-10) — trzy domknięcia:**
>
> 1. **Ślepy zaułek: dezaktywacja ostatniego aktywnego oddziału.** `LocationObserver::deleting()`
>    chronił od zawsze przed HARD usunięciem ostatniej lokalizacji — nic nie chroniło przed
>    DEZAKTYWACJĄ. Klient z istniejącym koszykiem tracił możliwość checkoutu, a przełącznik w
>    headerze się nie renderował (`selectionRequired()` fałsz przy zerze aktywnych), więc nie było
>    z czego się wycofać. Rozstrzygnięcie: **guard** w `LocationObserver::updating()` (lustro
>    `deleting()`'a), nie „wyczyść wybór i przepuść" — pełne zamknięcie działalności ma iść przez
>    status organizacji (`lifecycle_state`), nie przez dezaktywację jedynej lokalizacji. Guard
>    **wyłącznie na `updating()`** — wersja lustrzana na `creating()` została wypróbowana i
>    COFNIĘTA: nowo tworzony wiersz nie może osierocić ISTNIEJĄCEGO koszyka (nic nie mogło się do
>    niego odwoływać, zanim powstał), a zablokowanie złamałoby legalny przepływ „utwórz oddział
>    jako szkic, aktywuj później" — odkryte przez 8 nietrafionych czerwonych testów
>    (`LocationContextTest` i inne, celowo budujące fixture z jedną nieaktywną lokalizacją).
>    Test odtwarzający pełny ciąg (koszyk → próba dezaktywacji → checkout) w
>    `LocationDeactivationCheckoutGuardTest`.
> 2. **Docblock w `CartService::convertToOrder()` poprawiony** — twierdził, że warunek „mirrors
>    `mustPrompt()` gate exactly"; faktycznie sprawdza `$pickupLocation === null &&
>    selectionRequired()`, funkcjonalnie równoważne dziś, ale NIE tę samą implementację. Opis
>    teraz mówi wprost o tej różnicy i o tym, kiedy mogłyby się rozjechać.
> 3. **Ostrzeżenie o mass-assignment dopisane** przy trzech polach `pickup_location_*` w
>    `Order::$fillable` — konkretne: skąd wartości mają pochodzić (zawsze świeży odczyt `Location`
>    z bazy, scoped po `organization_id`), czego nigdy nie wolno (surowego `$request`/
>    `$checkoutData` bezpośrednio w te trzy klucze).
>
> Weryfikacja: `pint --test` 986/986; `php artisan test` 1996 passed/5 skipped/0 failed (SQLite,
> +11 nowych testów tej rundy); `bash scripts/test-concurrency.sh` 4/4 bez zmian. Guard
> sfalsyfikowany ręcznie dwukrotnie (przed i po uproszczeniu do samego `updating()`). Jeden
> pre-istniejący test (`UnitsRelationManagerTest::test_editing_a_unit_on_a_deactivated_location_
> still_succeeds`) wymagał drugiej aktywnej lokalizacji w fixture — jego własny przedmiot (edycja
> UI egzemplarza) jest niezwiązany z tym guardem, poprawiono fixture, nie guard.

> **Runda code review (2026-09-10), druga tura — trzy dalsze domknięcia:**
>
> 4. **Odczyt punktu odbioru w `CartService::convertToOrder()` nie filtrował aktywności.**
>    `Location::find($cart->location_id)` (bez `->active()`) łapał wyścig z USUNIĘCIEM (FK zeruje
>    kolumnę), ale nie z DEZAKTYWACJĄ (kolumna zostaje nietknięta). W wąskim oknie między
>    walidacją a zablokowanym odczytem `find()` zwracał istniejący, ale zamknięty oddział — guard
>    się nie odpalał, zamówienie powstawało z punktem odbioru wskazującym zamknięty oddział.
>    Naprawa: `->active()` dopisane do zapytania. Oba docblocki (guard w `convertToOrder()` i
>    `PickupLocationRequiredException`) teraz opisują OBA wyścigi — usunięcie i dezaktywację —
>    zamiast tylko pierwszego. Skutek uboczny nazwany wprost w komentarzu: dla tenanta, którego
>    aktywna liczba spadła do jednego przez dezaktywację INNEGO oddziału niż ten na koszyku,
>    `selectionRequired()` też spada do fałszu i zamówienie przechodzi z pustym punktem odbioru —
>    spójne z obsługą tenanta 0-/1-lokalizacyjnego, nie luka (**nieaktualne od 1.01.2027**: takie
>    zamówienie jest odrzucane, klient wybiera oddział w koszyku). Dwa nowe testy w
>    `CartServicePickupLocationTest` (wyścig z dezaktywacją → odrzucenie przy nadal niejednoznacznym
>    tenancie; spadek do jednej aktywnej → przejście z `pickup_location_id = null`), oba
>    sfalsyfikowane ręcznie.
> 5. **Usunięcie oddziału omija dziennik audytu — udokumentowane, NIE naprawione (decyzja
>    team-lead).** Zerowanie `pickup_location_id` przy usunięciu Lokalizacji dzieje się na
>    poziomie bazy (`nullOnDelete`) — MySQL zeruje FK bez ładowania modelu `Order`, więc
>    `Auditable` nigdy się nie odpala. Snapshot (`pickup_location_name`/`_address`) zostaje
>    poprawny — dokument nie kłamie — ale `audit_logs` nie ma wpisu o tej zmianie. Ścieżka jest
>    realnie osiągalna: usunięcie oddziału, który nie jest ani główny, ani jedyny, jest dziś
>    dozwolone nawet gdy wskazują na niego otwarte zamówienia. Udokumentowane przy polu w
>    `Order::$auditInclude` i w migracji `2026_09_10_090002_add_pickup_location_to_orders_table.php`.
> 6. **Docblock `Location::formattedAddress()` poprawiony** — sugerował konsolidację istniejących
>    duplikatów (karta lokalizacji, `AppointmentResource`). Nie konsolidował — oba pliki
>    nietknięte, mają własne kopie tego samego kształtu. Opis mówi teraz wprost, że to
>    odniesienie do istniejącego kształtu, nie przeniesienie logiki.
>
> **Do planu, nie do kodu — mutowalność punktu odbioru PRZED vs PO wydaniu.** Recenzent zgadza
> się z decyzją „mutowalny, nie immutable" (patrz pierwsza runda wyżej), ale z zastrzeżeniem:
> analogia z Fazy 3 („ostrzegaj, nie blokuj" dla niezgodnego oddziału zwrotu) dotyczy fizycznej
> rozbieżności w PRZYSZŁOŚCI, nie dokumentu kłamiącego o PRZESZŁOŚCI. Zmiana punktu odbioru
> zamówienia, które jeszcze nie zostało wydane (status `pending_payment`/`paid`/`confirmed`) jest
> zwykłą korektą — nic się jeszcze nie wydarzyło. Zmiana punktu odbioru zamówienia JUŻ wydanego
> (status `in_progress`/`completed`, przejście `confirmed → in_progress` = zdarzenie
> `OrderHandedOver`, `OrderStatusStateMachine.php:110-113`) to dokument twierdzący, że klient
> odebrał sprzęt gdzie indziej, niż faktycznie odebrał. Przyszła akcja „zmień punkt odbioru" (poza
> zakresem tej dostawy) MUSI rozróżniać te dwa przypadki inaczej niż samą mutowalność/audytem —
> predykat już istnieje w kodzie: `$order->status` względem granicy `confirmed`/`in_progress`,
> ten sam punkt, który dziś decyduje o wysłaniu `OrderHandedOver`. Nie implementowane w tej
> dostawie — dziś nie ma żadnej ścieżki mutacji tych pól poza jednorazowym zapisem w
> `CartService::convertToOrder()`, więc to nie jest żywy błąd.

> **Krok 6.2 — zmergowany na `develop`** (PR #277, „zmiana oddziału z pełnym koszykiem
> i zakup z oddziału odbioru"): `CartService::setLocation()`/`previewLocationChange()`
> z rewalidacją dostępności, dokładnie jak zapowiada wiersz 6.2 w tabeli wyżej. Ten wpis
> dopisany 2026-09-19 przy okazji kroku 6.5 — poprzednie sesje dostarczyły 6.2 bez
> odpowiedniego wpisu w tym pliku planu (sam PR i pełny opis: pamięć agenta
> `project_lokalizacje_faza6_krok62_zmiana_oddzialu.md`, nieskopiowana tutaj).

> **Krok 6.5 — gałąź `feature/lokalizacje-faza6-adres-odbioru`, jeszcze nie zmergowana.**
> Protokół wydania/zwrotu i maile pokazują adres oddziału odbioru zamiast adresu firmy
> (ClickUp `86cbahqhb`), zamykając powiązane zgłoszenie `123k99ct3j0` (adres w dwóch
> miejscach — zakładka Kontakt w Ustawieniach vs `locations`) dla wszystkich trzech
> ścieżek, które do tej pory czytały wyłącznie Ustawienia.
>
> **Jeden resolver, trzy konsumenci:** `SettingsManager::pickupDetailsFor(Order $order)`
> — czyta snapshot zamówienia (`pickup_location_name`/`pickup_location_address`, krok
> 6.3), NIGDY żywy wiersz `Location` (adres mógł się zmienić po checkoucie — dokument już
> pokazany/wysłany klientowi ma mówić prawdę sprzed zmiany, ten sam argument co w
> docblocku migracji 6.3). Brak snapshotu (zamówienie sprzed tej funkcji, tenant bez
> lokalizacji) → dokładnie dzisiejsze zachowanie, `contactDetailsFor()`. Ten sam kontrakt
> 5-kluczowy co `contactDetailsFor()` (`address_line`/`postal_code`/`city`/`phone`/
> `email`) plus `location_name` — gdy snapshot istnieje, cały sformatowany adres trafia
> do `address_line`, a `postal_code`/`city` wracają puste, więc strona klienta (jeden blok
> adresu, bez zmiany kształtu) nie duplikuje linii.
>
> **Tożsamość firmy zostaje firmowa.** Blok „Wynajmujący" na obu PDF-ach (nazwa firmy,
> telefon, e-mail) czyta jak dotąd `contactDetailsFor()` — resolver go NIE dotyka. Snapshot
> nigdy nie objął telefonu/e-maila (tylko nazwa + adres, patrz migracja 6.3), więc telefon
> i e-mail w `pickupDetailsFor()` też zawsze pochodzą z Ustawień, nawet gdy branch istnieje.
> Oba szablony PDF dostały NOWY, osobno podpisany blok „Punkt odbioru sprzętu" (wydanie) /
> „Punkt zwrotu sprzętu" (zwrot) — zwrot pokazuje TEN SAM oddział co wydanie (decyzja
> produktowa: sprzęt zawsze wraca do oddziału wydania), renderowany wyłącznie gdy snapshot
> istnieje; bez niego PDF wygląda bit w bit jak przed tą zmianą.
>
> **DECYZJA WŁAŚCICIELA PRODUKTU (2026-09-19): zostaje kontakt firmowy.** Klient
> wielooddziałowego tenanta dzwoniąc/pisząc pod telefon/e-mail wydrukowany obok adresu SWOJEGO
> oddziału trafia dziś na kontakt OGÓLNOFIRMOWY, nie na ten konkretny oddział — `Location` ma
> własne kolumny `phone`/`email` (`Location::$fillable`), po prostu nieujawniane w tym miejscu.
> Świadomie NIE naprawione w tej dostawie — snapshot zamówienia nigdy nie objął telefonu/
> e-maila (tylko nazwa + adres, migracja 6.3), więc dociągnięcie ich wymagałoby albo
> rozszerzenia snapshotu (kolejna migracja danych), albo odczytu ŻYWEGO wiersza `Location`
> (sprzeczne z zasadą „snapshot, nigdy żywy wiersz" tego kroku). Rozszerzenie migawki o
> telefon/e-mail oddziału: osobne zgłoszenie ClickUp `123k99cvcvw`.
>
> **Maile: zero zmian w treści szablonów.** `{{pickup_address}}`/`{{pickup_phone}}` już
> istniały w ciałach `ORDER_ACCEPTED_OFFLINE` i `ORDER_PAID` (jedyne dwa klucze, które ich
> używają — `ORDER_CONFIRMED`/`ORDER_CANCELLED`/`ORDER_HANDED_OVER`/`ORDER_RETURNED` nie
> niosą adresu wcale) i teraz po prostu rozwiązują się przez ten sam resolver w
> `BuildsOrderRentalEmailVariables::buildRentalVariables()` — żadna migracja szablonu nie
> była potrzebna. Dwie nowe zmienne, `pickup_location_name`/`pickup_location_address`
> (pusty string bez snapshotu), zbudowane i przekazane do `sendFromTemplate()`, ale
> nieużywane przez żaden dziś zasiany szablon — gotowe pod przyszłą edycję treści.
>
> **Falsyfikacja (trzy niezależne przebiegi, każdy cofnięty po potwierdzeniu czerwonego
> wyniku):** `pickupDetailsFor()` zredukowane do samego `contactDetailsFor()` →
> `SettingsManagerPickupDetailsTest` 2/4 czerwone; `branchDetails()` w
> `OrderProtocolPdfService` zwracające na sztywno `null` → 3
> testy PDF czerwone (etykieta „Punkt odbioru/zwrotu sprzętu" znika); ta sama redukcja w
> `BuildsOrderRentalEmailVariables` → 4/6 testów maili czerwone. Przypadek `qatest`
> (adres pusty w Ustawieniach, snapshot na zamówieniu) pokryty osobnym testem na
> wszystkich trzech powierzchniach.
>
> **Weryfikacja:** `pint --test` 993/993 (990 + 3 nowe pliki testów); `php artisan test`
> (SQLite) 2047 passed/5 skipped/0 failed (baseline 2027 + 20 nowych testów, dokładna
> zgodność). `npm run build` wykonany (dotknięte Blade to widoki PDF/e-mail/strony
> zamówienia, bez zmian w CSS/JS, ale zbudowane zgodnie z zasadą). MySQL 8.0 nie
> uruchamiany osobno — brak nowych migracji, zero zapytań wrażliwych na silnik.

### Faza 7 — Przesunięcia między oddziałami

**Zwrot nie wymaga ani jednej linii kodu.** Sprzęt wraca zawsze do oddziału wydania, a dostępność
jest **liczona, nie przechowywana** — zwrot zwalnia zasób przez to, że status wypada ze zbioru
blokującego. Egzemplarz przez cały czas wypożyczenia pozostaje przypisany do swojego oddziału, więc
kotwica pojemności też się nie zmienia. Nic nie trzeba dekrementować ani inkrementować.

Zostaje jedno: **świadome przeniesienie sprzętu przez admina** — bo w realnej wypożyczalni maszyna
czasem jedzie z Gdańska do Warszawy na stałe.

| # | Krok |
|---|---|
| 7.1 | `stock_movements` — księga ruchu (`from_location_id`, `to_location_id`, `service_unit_id`, `quantity`, `reason`, `user_id`, `notes`). Przeniesienie to **wpis**, nie destrukcyjny UPDATE |
| 7.2 | Akcja w panelu „Przenieś do innego oddziału" na egzemplarzu i na stanie zbiorczym |
| 7.3 | **Guard pokrycia:** przeniesienie musi udowodnić, że oddział źródłowy po zabraniu sztuki nadal pokrywa **już przyjęte przyszłe rezerwacje**. Inaczej odmawia i pokazuje kolidujące zamówienia |
| 7.4 | Status `in_transit` — sprzęt zdjęty z A i niedopisany jeszcze do B nie jest dostępny w żadnym |

> Krok 7.3 broni przed najcichszym błędem, jaki ten model dopuszcza: `stock[Gdańsk] = 1`,
> zamówienie na dni 10-15 opłacone, admin przenosi jedyną sztukę do Warszawy → opłacona
> rezerwacja traci pokrycie **bez jednego komunikatu**. Kryterium akceptacji: test odtwarzający
> ten scenariusz i dowodzący, że przeniesienie zostało odrzucone.

### Faza 8 — Uprawnienia

| # | Krok |
|---|---|
| 8.1 | Pivot `location_user` (`is_primary`) — **nie `users.branch_id`**, bo `users` nie ma `organization_id` i użytkownik może należeć do wielu organizacji |
| 8.2 | `EmployeeResource`: przypisanie oddziałów przy tworzeniu/edycji pracownika |
| 8.3 | Zawężenie widoku `staff` do swoich oddziałów — **scope warunkowy**, nigdy globalny (globalny obciąłby widok adminowi całej firmy) |
| 8.4 | Pracownik widzi do obsługi (wydanie/zwrot) wyłącznie zamówienia swojego oddziału. **Kto przyjął zwrot, zapisuje się już dziś** — `state_histories.responsible_*`, automatycznie z `auth()->user()` |

> Role Spatie są globalne (`teams => false`). „Kierownik oddziału" nie powstanie przez Spatie —
> to przypisanie w pivocie, nie rola. Włączanie `teams` jest poza zakresem.

### Faza 9 — Statystyki (ostatnia, blok atomowy)

| # | Krok |
|---|---|
| 9.1 | Pełny `statistics:backfill` przed czymkolwiek (musi umieć odtworzyć każdy stan z tabel surowych) |
| 9.2 | **Jedna migracja:** `location_id NOT NULL DEFAULT 0` + DROP starego UNIQUE + CREATE `(organization_id, date, source, location_id)` + zmiana conflict targetu w `RecalculateDailyStatisticsJob:127-131` + przepisanie `upsertForOrg()` z 6 zapytań skalarnych na `GROUP BY` |
| 9.3 | `StatisticsService` live fallback (>2h) musi zwracać dane **z wymiarem** — inaczej po jego włączeniu dane per oddział znikają |
| 9.4 | Widgety: wypożyczenia per oddział, ranking sprzętu per oddział |

> Ten blok jest nierozbrajalny — rozdzielenie go zostawia upsert nadpisujący wiersze różnych
> oddziałów po starym kluczu. Stąd: na końcu, po pełnym backfillu, jako jeden release.

---

## Wycofywalność — wymóg przekrojowy

Pytanie właściciela produktu (2026-08-27): czy da się wycofać zmiany **łącznie z bazą i migracjami**.
Odpowiedź zmierzona, nie deklarowana.

### Co repo ma dziś

| Mechanizm | Co realnie robi |
|---|---|
| `.githooks/pre-commit` | odrzuca migrację z **pustym** `down()` |
| `MigrationRollbackTest` + `migrations:check-rollback` | **statyczny regex** na treści `down()` — sprawdza, że ciało nie jest puste |
| `scripts/backup-database.sh`, `scripts/server/tenant-backup.sh` / `tenant-restore.sh` | kopia i odtworzenie bazy — działa, odtworzone realnie w PR #173 |

**Czego NIE ma:** nic w repo nigdy **nie wykonuje** `down()`. Migracja, której `down()` rzuca wyjątek,
kasuje niewłaściwą kolumnę albo wywala się na realnych danych, przechodzi obie bramki bez słowa.

### Wzorzec, który to naprawia — już w repo

`tests/Feature/Database/OrderPaidPickupHtmlSeparatorMigrationTest.php` **faktycznie uruchamia**
`migrate:rollback` i sprawdza stan po nim. Ten wzorzec istnieje, tylko nie jest obowiązkowy.

### Wymóg dla Faz 1-9

1. **Każda migracja tej implementacji ma wykonywany test rollbacku** wzorowany na powyższym:
   `up` → asercja stanu → `migrate:rollback` → asercja, że stan sprzed wrócił → `up` ponownie.
   **Na MySQL**, nie na SQLite — SQLite nie egzekwuje ENUM-ów, FK ani NOT NULL tak jak InnoDB, więc
   zielony rollback na SQLite nic nie dowodzi (patrz `.claude/rules/tests.md`, bramka 27 porażek).
2. **Backfille wyłącznie addytywne.** Zapisują nowe kolumny, nie nadpisują istniejących. Tam, gdzie
   nadpisanie jest nieuniknione, backfill najpierw robi snapshot nadpisywanych wartości.
3. **Kroki jednokierunkowe nazwane z góry.** W całym planie jest **jeden**: krok **9.2** (zmiana
   UNIQUE na `statistics_daily_snapshots`). Formalnie ma `down()`, ale powrót wymaga wcześniejszego
   usunięcia wierszy z `location_id != 0`, inaczej stary UNIQUE nie założy się na duplikatach.
   Dlatego jest ostatni w planie i poprzedza go pełny `statistics:backfill`, który potrafi odtworzyć
   każdy stan z tabel surowych.
4. **Punkt przywracania przed wdrożeniem każdej fazy** na środowisku z danymi — `backup-database.sh`
   przed migracją, zweryfikowany odczytem, nie samym kodem wyjścia.

### Ta konkretna dostawa (Faza 0, PR #227)

**Zero migracji, zero zmian schematu, zero transformacji danych** — zweryfikowane:
`git diff develop -- database/` jest pusty. Cofa się samym `git revert`, baza nie jest w to
w ogóle zaangażowana.

---

## Poza zakresem (świadomie)

- **Dystans „34 km"** — żaden model nie zna pozycji odwiedzającego. `UserAddress` ma współrzędne,
  ale tylko dla zalogowanych z adresem; anonim na `/wypozyczalnia` nie ma ich wcale. Wymaga
  osobnej decyzji (geolokalizacja przeglądarki / pole kodu pocztowego). Do Fazy 5 wchodzi
  „Dostępne też w: Gdańsk (2 szt.)" **bez kilometrów**.
- **Selektor ilości** — świadomie zostaje jedna sztuka na rezerwację; kalendarz istnieje po to,
  żeby daty klikać za każdym razem. Rewalidacja przy składaniu zamówienia już działa.
- **Zwrot części pozycji zamówienia** — `order_items` nie ma `status`, zwrot jest atomowy.
  Osobny temat.
- **`handed_over_at`** — dziś świadomie nie ma daty wydania (`OrderStatusStateMachine.php:110-113`),
  jest tylko wpis w `state_histories`. Realna luka, ale niezwiązana z oddziałami — osobny temat.
- **Ustawienia per oddział** (szablony maili, ceny, regulaminy) — `SettingsManager` nie zna
  dziedziczenia organizacja→oddział. Godziny otwarcia mieszczą się w json na `locations`.
- **Izolacja uploadów per tenant** — `directory()` jest dziś stałe dla wszystkich zasobów, pliki
  różnych organizacji lądują w jednym katalogu publicznym. Wada zastana; nowe lokalizacje
  dostają `locations/{tenantId}/`, ale naprawa całości to osobne zadanie.
- **Spatie `teams`** — zmienia schemat pakietu.

---

## Weryfikacja

**Po każdym kroku (obowiązkowo):**
```bash
docker compose exec -T app ./vendor/bin/pint --test
docker compose exec -T app php artisan test
docker compose exec -T app npm run build      # po każdej zmianie Blade/CSS/JS
```

**Bramka Fazy 0 (falsyfikowalna):** usuń ręcznie `forUpdate: true` z `CartService.php:192` →
harness dwupołączeniowy **musi paść**. Przywróć → musi przejść. Jeśli nie pada, harness nie
testuje tego, co deklaruje.

**Ręcznie, po każdej fazie — panel admina i front klienta osobno:**

| Faza | Panel | Front |
|---|---|---|
| 1 | dodaj 2 oddziały ze zdjęciem i galerią | siatka lokalizacji na stronie CMS |
| 2 | rozdziel 5 szt. na 3+2; tenant jednooddziałowy nadal ma pole „Ilość" | katalog bez zmian (flaga OFF) |
| 3 | dodaj nr seryjne, wyślij 1 szt. na serwis | dostępność spada o 1 |
| 4 | — | kalendarz i API zgodne z oddziałem |
| 5 | — | przełącznik, badge na obu listingach, dostępność oddziału na stronie sprzętu |
| 6 | zamówienie ma oddział odbioru | zmiana oddziału z pełnym koszykiem to jawna decyzja |
| 7 | przeniesienie sztuki → wpis ruchu; przeniesienie łamiące pokrycie → odrzucone | zwrot: stan oddziału wraca sam, bez akcji |
| 8 | pracownik widzi tylko swój oddział | — |
| 9 | statystyki per oddział | — |

**Scenariusze wyścigów (MySQL, dwa połączenia):** dwóch klientów, ostatnia sztuka, ten sam
oddział → jeden przechodzi · ten sam sprzęt, **różne** oddziały → **oba** przechodzą (dowód, że
oddziały nie serializują się fałszywie) · przedłużenie kontra nowa rezerwacja w tym samym oknie.

**Środowiska:** `feature/*` → `develop` → `staging` → tag `rc*` → dispatch. UAT (`budowlana`,
tenant jednooddziałowy) jest kanarkiem niezmiennika zerowej regresji — po każdej fazie musi
zachowywać się identycznie jak przed nią, dopóki `multi_location_stock` jest OFF.

---

## Po zatwierdzeniu zakresu

### ClickUp — struktura

Jedno zadanie główne na fazę (10 zadań), w każdym subtaski odpowiadające krokom z tabel powyżej.
Numeracja zadań = numeracja z tego dokumentu, żeby dało się przejść z ticketu do planu i z powrotem.

| Zadanie główne | Subtaski | Bramka wyjścia |
|---|---|---|
| `0.x` Higiena i dowód | 0.1–0.3 | harness pada po usunięciu `forUpdate: true` |
| `1.x` Lokalizacja jako encja | 1.1–1.7 | 2 oddziały widoczne na stronie CMS |
| `2.x` Stan per oddział | 2.1–2.5 | tenant jednooddziałowy bez zmian w pracy |
| `3.x` Egzemplarze | 3.1–3.5 | serwis 1 szt. zdejmuje 1 z dostępności |
| `4.x` Rdzeń dostępności | 4.1–4.8 | 9/9 wywołań przepuszcza `$locationId`; brak N+1 |
| `5.x` Front klienta | 5.1–5.5 | oba listingi pokazują dostępność oddziału |
| `6.x` Koszyk i checkout | 6.1–6.5 | zamówienie niesie oddział odbioru |
| `7.x` Przesunięcia | 7.1–7.4 | przeniesienie łamiące pokrycie odrzucone |
| `8.x` Uprawnienia | 8.1–8.4 | `staff` widzi tylko swój oddział |
| `9.x` Statystyki | 9.1–9.4 | raport per oddział zgodny z backfillem |

Każdy subtask nosi: opis, **kryterium akceptacji** (kolumna z tabel wyżej), pliki do dotknięcia
i sposób ręcznej weryfikacji (panel / front). Zakładanie masowe przez `scripts/clickup.py`,
nie przez konektor MCP (dobowy limit: `app/docs/guides/clickup.md`).

### Dokumentacja (obowiązkowa, nie „jeśli starczy czasu")

`app/docs/features/lokalizacje/`:

| Plik | Zawartość |
|---|---|
| `README.md` | mapa dokumentów + status faz |
| `model-danych.md` | tabele, relacje, dlaczego kotwica a nie `COUNT` egzemplarzy |
| `kontrakt-dostepnosci.md` | niezmiennik zerowej regresji, 9 wywołań, dyscyplina blokad, filtr w outer WHERE |
| `tryb-jednooddzialowy.md` | co widzi i czego nie widzi tenant z jedną siedzibą |

Dokumentacja **biznesowa** trafia zgodnie z konwencją repo do `docs/business/` (jedyne miejsce,
gdzie żyją ścieżki użytkownika), jako para `.md` + `.en.md`:
`customer-journey-locations` (wybór oddziału, dostępność, „dostępne też w") oraz
`staff-journey-locations` (wydanie, zwrot, przeniesienie sprzętu).

**Uwaga o dwóch drzewach dokumentacji:** repo ma `app/docs/` (żywy indeks, dokumentacja
techniczna i wdrożeniowa — tak mówi `CLAUDE.md`) oraz `docs/` (starszy hub z `business/`,
którego README nosi datę grudnia 2025 i ma 31 zwisających linków). Techniczne idzie do
`app/docs/`, biznesowe do `docs/business/`.

`.claude/rules/` — reguła pinująca dwie zasady, na których ten projekt stoi: wymiar lokalizacji
wchodzi **wyłącznie** przez `getAvailableQuantity()` (nigdy własnym zapytaniem obok), a egzemplarz
wypożyczony **nie zmienia statusu** (zajętość mieszka w rezerwacjach).

### Wykonanie

Agent przed kodem · gałąź `feature/*` · `code-reviewer` **oraz** audyt
`agent-security-audit-specialist` przed każdym commitem dotykającym izolacji tenanta ·
`pint --test && php artisan test` · `npm run build` po każdej zmianie Blade/CSS/JS.
