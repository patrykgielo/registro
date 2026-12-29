# Faza 6 — Zaufanie i zapytania

**Status:** 🟡 w trakcie: 6A scalone 2026-12-28 (PR #357), 6B scalone 2026-12-29 (PR #358), 6C scalone 2026-12-29 (PR #359), 6D gotowe, czeka na scalenie (`feature/branch-cards`), 6E–6F przed kodem. Właściciel wybrał wygląd z makiet (A1, B2, D2, E1); decyzje 1–4 przyjęte
według propozycji i każdą można później zmienić. Decyzja 5 czeka do 6F.

## Cel biznesowy

Benchmark 207 stron wypożyczalni: telefon i godziny w nagłówku są w Polsce standardem, pytania i odpowiedzi oraz opinie
należą do 12 elementów konwersji, a formularz zapytania z obietnicą czasu odpowiedzi to norma u liderów. Registro wygrywa
dostępnością online, a przegrywa na zaufaniu.

## Stan dziś (sprawdzony w kodzie 2026-12-28, przed 6A)

| Część | Co jest | Czego brakuje |
|---|---|---|
| FAQ | nic | model, blok, sekcje na stronach |
| Kontakt | telefon w stopce i na stronie produktu; nagłówek dostaje `contact-phone`, ale go nie pokazuje | pasek, godziny „dziś”, przycisk na telefonie |
| Godziny | wolny tekst w oddziale (`{label, hours}`); `OpeningHoursParser` rozumie jednoznaczne wiersze, resztę pomija | święta i wyjątki, „czynne teraz” |
| Zapytania | formularz tylko przy produktach „cena na zapytanie” (`ServiceInquiryController`, 422 dla pozostałych), sam e-mail | zapis w bazie, lista w panelu, formularz ogólny, ochrona przed spamem |
| Oddziały | karta z adresem, godzinami, telefonem, zdjęciami, linkiem do mapy i JSON-LD (`location-card`) | „Wyznacz trasę”, tryb „wszystkie oddziały” |
| Opinie | nic; pola ocen w `services` są ukryte celowo (`ProductCardHonestyTest`) | wszystko |

Usterki istniejącego formularza zapytania, do naprawy w 6A:

- Skrypt nie wysyła `Accept: application/json`, więc błędy walidacji i 429 wracają jako HTML i klient widzi tylko ogólny komunikat.
- Gdy firma nie ustawi `checkout.inquiry_email` ani `email.from_address`, wiadomość idzie na adres `noreply@…` z ustawień
  domyślnych, a klient widzi potwierdzenie wysłania.
- Trasa ma `throttle:5,1` bez prefiksu, więc przeglądanie katalogu zużywa jej limit.
- E-mail ma polski tekst na sztywno, nie ma `Reply-To` ani wyglądu firmy.

## Podział na paczki

Jedna paczka to jeden PR. Rozmiary są szacunkiem na podstawie PR-ów fazy 4.

| Paczka | Zakres | Rozmiar | Zależy od |
|---|---|---|---|
| **6A Rejestr zapytań** (6.3) | tabela i model `Inquiry`, zasób w panelu, naprawa powyższych usterek, ochrona przed spamem, retencja i eksport danych | 30–40 plików, 2–3 migracje | decyzje 1–3 |
| **6B Blok „Zapytaj o sprzęt”** (6.3) | wspólny formularz (okno przy produkcie i blok na stronie), trasa bez produktu, karta w bibliotece sekcji | 20–25 plików | 6A |
| **6C Kontakt oddziału i pasek kontaktu** (6.2) | jedno miejsce ustalania kontaktu, „czynne dziś do…”, pasek, przyklejony przycisk na telefonie, ustawienia | 20–30 plików | decyzja 4; „Zapytaj” wymaga 6B |
| **6D Oddziały** (6.4) | „Wyznacz trasę”, tryb „wszystkie oddziały” | 8–12 plików | — |
| **6E Pytania i odpowiedzi** (6.1) | model `Faq`, zasób, blok, sekcje na stronie kategorii i produktu | 30–40 plików, 1–2 migracje | — |
| **6F Własne opinie** (6.5) | zaproszenie po zakończonym wynajmie, formularz, moderacja, odpowiedź firmy, ocena na karcie | 40–55 plików, 3–4 migracje | decyzja 5; osobna specyfikacja |

Kolejność: **6A → 6B → 6C → 6D → 6E → 6F**. 6B i 6E zmieniają te same pliki rejestru bloków, więc nie idą równolegle.

## 6A. Rejestr zapytań

- **`Inquiry`** (`BelongsToOrganization`): produkt (opcjonalnie), oddział (opcjonalnie), klient (gdy zalogowany), imię, e-mail,
  telefon, daty od–do (opcjonalnie), treść, status `new` / `in_progress` / `closed`, notatka wewnętrzna, kto i kiedy zmienił
  status po raz pierwszy, data zamknięcia. **Bez** cechy `Auditable`: skopiowałaby dane osobowe do dziennika audytu.
- **Panel „Zapytania”:** lista z licznikiem nowych, filtr statusu i produktu, widok z treścią, „Odpowiedz e-mailem”
  (`mailto:` z tematem), zmiana statusu, notatka. Panel nie wysyła odpowiedzi sam, więc „czas odpowiedzi” to czas do pierwszej
  zmiany statusu i tak jest podpisany.
- **Uprawnienie** `inquiries.manage`: nowa migracja, bo seedery nie działają przy wdrożeniu.
- **Powiadomienie:** przez `EmailService::sendFromTemplate()` z wyglądem firmy, `Reply-To` klienta, identyfikatorem zapytania
  w metadanych. Gdy brak prawdziwego adresu odbiorcy: zapytanie i tak zapisuje się w panelu, a panel pokazuje ostrzeżenie.
- **Ochrona:** nazwany limiter na adres IP i adres e-mail, ukryte pole-pułapka, minimalny czas wypełniania. Zadanie w kolejce
  dostaje identyfikator, nie treść.
- **RODO:** krótka informacja przy formularzu z linkiem do polityki prywatności, bez pola zgody (odpowiedź na zapytanie nie
  wymaga zgody; marketing wymagałby osobnej). Zapytania usuwa zadanie w harmonogramie po okresie z ustawień. Trzeba je dopisać do:
  eksportu danych klienta, eksportu i czyszczenia firmy, usuwania konta oraz tabeli w `compliance/data-retention-policy.md`.

### 6A: rozstrzygnięte przy wdrożeniu

- **Uprawnienie** `inquiries.manage` dostają `super-admin` i `admin` (te role obsługują dziś zamówienia).
- **Klucze obce:** produkt, oddział, klient i pracownik — `nullOnDelete`; nazwa produktu jest kopią w `service_name`.
  Firma — `cascadeOnDelete`, bo zapytanie nie jest dokumentem księgowym.
- **Adres odbiorcy:** `checkout.inquiry_email` tylko z wiersza firmy, potem `email.from_address`: na wspólnym serwerze też
  tylko z wiersza firmy, globalny wiersz liczy się wyłącznie na osobnym serwerze. Lokalna część `noreply`
  / `no-reply` / `donotreply` i `hello@example.com` liczą się jak brak (`InquiryRecipient`).
- **Czas wypełniania:** czas wyrenderowania strony jedzie zaszyfrowany i nie ma górnej granicy. Pułapka i wysłanie
  w mniej niż 3 s dają zwykłe „wysłano”. Brak lub zły token to błąd „odśwież stronę” (422), żeby człowiek z kartą
  otwartą sprzed wdrożenia albo po zmianie `APP_KEY` nie stracił zapytania po cichu.
- **Limity formularza:** 5 na minutę i 30 na godzinę na adres IP (IPv6 po /64, liczy się każda próba); 5 na godzinę na
  adres e-mail w danej firmie (liczą się tylko zapisane zapytania).
- **Limity powiadomień** (`config/inquiries.php`): firma 20 na godzinę i 100 na dobę, cały serwer 200 i 1000. Zapytanie
  zapisuje się zawsze; pominięta wiadomość nie jest wysyłana później.
- **Link do panelu** w wiadomości powstaje w żądaniu klienta, bo w kolejce nie da się go poprawnie zbudować dla obu
  modeli serwera. W temacie nie ma nazwiska klienta, bo temat trafia do logów.
- **Widoczność w panelu:** moduł `rentals` albo `services`, bo produkt z ceną na zapytanie może mieć każda firma.
- **Eksport konta:** zapytania wysłane po zalogowaniu; wysłane jako gość tylko przy potwierdzonym adresie, bo rejestracja
  nie sprawdza, czy adres należy do klienta. **Usunięcie konta:** także po e-mailu, bo link potwierdzający otwarto
  z tej skrzynki; zapytania wysłane z innego konta zostają.
- **Retencja:** `inquiries:prune` codziennie, okres z `checkout.inquiry_retention_months` (1–36, domyślnie 12). Zamknięcie
  firmy usuwa zapytania w `OrganizationAnonymizationService`.
- **Kopie w historii wysyłek** (`email_sends`) znikają razem z zapytaniem: przy usunięciu w panelu, retencji, usunięciu
  konta i zamknięciu firmy (`InquiryEmailCopies`). Pozostałe po 90 dniach.

## 6B. Blok „Zapytaj o sprzęt”

Decyzje spisane 2026-12-28, przed kodem (gałąź `feature/inquiry-block`). Wygląd: wariant B2, formularz obok karty kontaktu.

**Jeden formularz, trzy miejsca.** `<x-inquiry.form>` zastępuje kod wpisany w okno w `services/show.blade.php`. Identyfikatory
pól mają losowy przedrostek, bo okno i blok (albo dwa bloki) mogą być na jednej stronie.

| Miejsce | Trasa | Produkt | Wiadomość |
|---|---|---|---|
| Produkt „cena na zapytanie” (okno) | `service.inquiry` | z adresu | opcjonalna, jak dotąd |
| Produkt z ceną: „Masz pytanie? Zapytaj” pod rezerwacją (to samo okno) | `service.inquiry` | z adresu | wymagana |
| Blok na stronie | `inquiry.store`, `POST /zapytanie` | wybór z listy, opcjonalny | wymagana |

- **Trasa bez produktu** ma ten sam limiter co produkt, więc drugi formularz nie podwaja limitu. Reguły pól, ochrona przed
  botami i zapis są wspólne. Pytać można tylko o produkt widoczny na stronie; ukryty, cudzy i nieistniejący dają tę samą
  odpowiedź, żeby formularz nie zdradzał szkiców oferty.
- **Limit zapisanych zapytań** na adres IP i firmę: 10 na godzinę i 30 na dobę, poniżej limitu powiadomień firmy (20 i 100).
  Bez tego jedna osoba wyczerpałaby powiadomienia na cały dzień.
- **Lista „Sprzęt”:** aktywne produkty według kategorii, pierwsza pozycja „Nie wiem, doradźcie”. Powyżej 200 produktów pole
  znika, a klient pisze o sprzęcie w wiadomości: dłuższa lista nie pomaga na telefonie i powiększa każdą stronę.
- **Karta kontaktu:** wybrany oddział → aktywny oddział główny → dane firmy z ustawień, zawsze jeden komplet, bez mieszania
  telefonu firmy z adresem oddziału. Puste wiersze znikają. Bez telefonu i e-maila karty nie ma, a formularz zajmuje całą
  szerokość. Klasa ustalająca kontakt jest osobna, bo użyje jej pasek z 6C.
- **Kto może wstawić blok:** firma z modułem `rentals` lub `services`, czyli ta, która widzi „Zapytania” w panelu. Bez modułu
  blok i przyciski przy produkcie się nie drukują, a obie trasy zwracają 404: zapytania nikt by nie zobaczył.
- **Bez JavaScriptu** formularz nie działa: przycisk jest nieaktywny, a strona podaje telefon, jeśli go zna.
- **Gdzie:** strony, wpisy, promocje i realizacje. Nie na stronie produktu, która ma własny przycisk.
- **Poza 6B:** wybór oddziału w formularzu, stała kotwica do bloku i przycisk na telefonie (6C).

## 6C. Kontakt oddziału i pasek kontaktu

Decyzje spisane 2026-12-29, przed kodem (gałąź `feature/contact-bar`). Wygląd: cienki pasek nad nagłówkiem (A1), układ A i edytor 1 z drugiej makiety.

**Skąd kontakt.** Karta przy formularzu zostaje przy `ContactDetails` z 6B: zawsze jeden komplet. Pasek, przyciski na telefonie
i „Zadzwoń” na stronie produktu biorą dane z `ContactChrome`, osobno dla każdej rzeczy, bo komplet gubiłby telefon albo godziny:

- **telefon:** pierwszy numer, pod który da się zadzwonić: wybrany oddział → oddział główny → dane firmy,
- **godziny i adres:** wybrany oddział, a gdy żaden nie jest wybrany, główny. Także wtedy, gdy oddział nie ma własnego telefonu.
  Godzin innego oddziału nie pokazujemy nigdy, gdy klient swój wybrał.

Przyciski na stronie produktu dotąd wstawiały numer firmy wprost, więc dwa numery w polu dawały zły link. Stopka zostaje przy danych firmy, ale jej link też wybiera pierwszy numer.
Decyzja z 2026-09-19 (dokumenty zamówień używają danych firmy) bez zmian.

**Pasek: układ A, jeden przycisk** (wybór właściciela z 2026-12-29 po odrzuceniu pierwszej wersji: pokazywała tylko dzisiejsze
godziny, bez reszty tygodnia).

| Element | Komputer | Telefon |
|---|---|---|
| Przycisk: oddział i stan („Siedziba główna · Otwarte do 17:00”) | tak, po lewej | cała szerokość: stan po lewej, nazwa oddziału po prawej |
| Numer telefonu | tak, po prawej | w okienku i pod przyciskiem „Zadzwoń” na dole |

- Przycisk otwiera jedno okienko: po lewej lista oddziałów ze stanem każdego, adres i „Wyznacz trasę”, po prawej stan i cały
  tydzień z wyróżnionym dniem dzisiejszym, pod nim „Wkrótce inaczej” (wyjątki z następnych tygodni). Na telefonie to samo wysuwa
  się od dołu ekranu, razem z „Zadzwoń”. Przy jednym oddziale zamiast listy jest jego nazwa i adres.
- Kliknięcie oddziału na liście pokazuje jego tydzień, ale niczego nie zmienia. Oddział zmienia dopiero „Wybierz ten oddział”:
  przeładowuje stronę i dotyczy koszyka, więc nie może stać się przy samym porównywaniu godzin.
- Gdy klient nie wybrał oddziału, przycisk pokazuje oddział główny i jego godziny pod nazwą, więc wiadomo, czyje są.
- Dostępność: przycisk z `aria-expanded`, tydzień jako tabela, „(dziś)” w treści, Escape i kliknięcie obok zamykają, fokus wraca
  do przycisku. Na telefonie okno modalne z pułapką fokusu.
- Na komputerze pasek stoi razem z nagłówkiem. Na telefonie odjeżdża przy przewijaniu, a nagłówek zostaje: 108 px na stałe
  to za dużo na małym ekranie. Pusty pasek nie drukuje się wcale, osobno dla telefonu i komputera.
- Gdy firma wyłączy pasek albo nie ma w nim czego pokazać, wybór oddziału wraca do nagłówka.
- Wysokość nagłówka jest w jednym miejscu (zmienne CSS). Z niej korzystają kotwice i wszystkie przyklejone kolumny, także te
  w koszyku, kasie i na koncie, które dotąd chowały się pod nagłówkiem.

**Stan** liczy się w strefie czasowej aplikacji:

| Sytuacja | Pełny tekst | Skrót (telefon, lista) |
|---|---|---|
| w godzinach | „Otwarte do 17:00” | tak samo |
| przed otwarciem | „Zamknięte, otwieramy dziś o 7:00” | „Zamknięte · dziś od 7:00” |
| po zamknięciu, dzień wolny | „Zamknięte, otwieramy jutro o 7:00” / „w poniedziałek o 7:00” / „4 stycznia o 7:00” | „Zamknięte · jutro od 7:00” / „pon. od 7:00” |
| po drodze jest dzień bez informacji albo nic w ciągu 14 dni | „Zamknięte” | tak samo |
| dzisiejszy dzień bez informacji albo tydzień z wierszem o niezrozumiałym dniu | nic | nic |

Tydzień, którego nie da się w całości odczytać, pokazuje w okienku wiersze tak, jak je wpisano, bez stanu i bez wyróżnienia.
Wyjątek na dziś i tak wygrywa: skoro ktoś wpisał godziny na ten dzień, stan pochodzi z niego.

**Dni ustawowo wolne bez wyjątku.** Zwykły tydzień nie mówi, czy w Nowy Rok jest otwarte, więc sklep nie może napisać „Otwarte”.
Stary wiersz o świętach („Niedziela i święta: Zamknięte”) obowiązuje w każdy taki dzień. Bez wiersza i bez wyjątku dzień jest
„Brak informacji” z nazwą święta. Dzień zamknięty w zwykłym tygodniu zostaje zamknięty. Dzięki temu nic złego się nie dzieje także
wtedy, gdy po roku nikt nie dopisze kolejnych świąt.

**Zapis godzin.** Kolumna `opening_hours` zostaje listą `{label, hours}`. Edytor zapisuje po jednym wierszu na każdy ustawiony dzień, zawsze w jednej postaci
(„Poniedziałek” / „7:00–17:00” albo „Zamknięte”), więc karta oddziału, karta przy formularzu i dane dla Google czytają je bez zmian,
a wycofanie wersji niczego nie psuje. Starych wpisów nie zmienia żadna migracja: rozkłada je na dni dopiero otwarcie formularza,
a zapisuje dopiero „Zapisz”. Wiersz, którego nie da się odczytać, trafia do nowego pola `opening_note` („Dopisek do godzin”),
razem z dniem. **Dzień, którego nie było w starym zapisie albo nie dało się go odczytać, zostaje nieznany:** edytor pokazuje
„Brak informacji” i przycisk „Zamknięte”, a zapis innych danych oddziału niczego za firmę nie rozstrzyga (dzień nie dostaje wiersza).
Oddział bez godzin i bez dopisku zaczyna od samych dni zamkniętych i dopóki nic nie włączono, nie zapisuje nic.
Sam dopisek bez godzin oznacza dni nieznane, bo to może być nieodczytany stary wpis.
Stary wiersz o świętach edytor zamienia na propozycję wyjątków na najbliższe 12 miesięcy. Karty oddziałów pokazują te wyjątki od 6D.

**Edytor w panelu: siedem stałych wierszy.** Przełącznik, dzień, od, do. Bez przesuwania, dodawania i kosza. „7”, „7.30” i „730”
zmieniają się na „7:00” i „7:30”. „Poniedziałek na wt–pt” kopiuje jednym kliknięciem. Obok lista „Inne godziny w wybrane dni”:
data, powód, godziny albo zamknięte, usuń. „Dodaj święta” dopisuje dni ustawowo wolne z najbliższych 12 miesięcy jako zamknięte,
bez powtórzeń i bez dni, w które oddział i tak jest zamknięty. Minione dni znikają przy zapisie. Wyjątek zawsze wygrywa z tygodniem.
Cel: cała sekcja poniżej 380 px na ekranie 1400 px (było 733 px na trzy wiersze).

**Karty** (oddział, formularz) łączą kolejne dni z tymi samymi godzinami w jeden wiersz („Poniedziałek – piątek”), żeby siedem
wierszy ich nie wydłużyło.

**Przyciski na telefonie** („Zadzwoń”, „Zapytaj”), przyklejone na dole poniżej szerokości `md`:

- Tylko na stronach treści i oferty (lista dozwolonych tras). Nie ma ich w koszyku, kasie, rezerwacji, na koncie i przy logowaniu.
- „Zadzwoń” wymaga telefonu, „Zapytaj” modułu `rentals` lub `services`. Jeden przycisk zajmuje całą szerokość, zero to brak paska.
- „Zapytaj” prowadzi do formularza, który już jest na stronie: na produkcie do jego okna, na stronie z blokiem do bloku.
  Wszędzie indziej otwiera okno z ogólnym formularzem, bez listy sprzętu, żeby nie powiększać każdej strony.
- Strona dostaje na dole wolne miejsce na ich wysokość, a komunikaty (`toast`) pokazują się nad nimi.

**Ustawienia: osobna strona „Pasek kontaktu”** w panelu, obok edytora menu (decyzja właściciela z 2026-12-29: pasek jest
elementem całej strony, więc ma własne ustawienia i wybór koloru, bo to, co pasuje, zależy od firmy).

| Pole | Wartości | Domyślnie |
|---|---|---|
| Pasek nad nagłówkiem | tak / nie | tak |
| Kolor paska | Ciemny, Jasny, Kolor firmy, Własny kolor | Ciemny |
| Własny kolor | próbnik, tylko przy „Własny kolor” | |
| Przyciski na telefonie | tak / nie | tak |

- Kolor tekstu dobiera się sam do tła (kontrast co najmniej 4,5:1), więc żaden wybór nie robi paska nieczytelnym.
  „Kolor firmy” idzie za kolorem z „Wyglądu marki”, także po jego zmianie.
- Na stronie jest podgląd z danymi firmy, zmienia się przed zapisaniem. Telefon i godziny edytuje się w oddziale; strona do niego prowadzi.
- Nie w zakładce „Kontakt”: jej zapis wymaga wypełnienia adresu firmy, a kolor nie jest danymi kontaktowymi.
- Kropka przy godzinach: zielona, gdy otwarte, bursztynowa poza tym. Na „Kolorze firmy” i „Własnym” w kolorze tekstu (pełna albo sam
  obrys), bo zielony na dowolnym tle bywa niewidoczny.

**Czytelność na telefonie:** skraca się nazwa oddziału, nigdy stan.

**Poza 6C:** wyjątki w danych strukturalnych i w kartach oddziałów (6D), dwa zakresy jednego dnia, godziny po północy.

## 6D. Oddziały

Blok „Oddziały” (Siatka treści, typ Lokalizacje) z kartami z makiety E1. Godziny widać od razu, bez klikania
(wariant A, wybór właściciela z 2026-12-29).

**Które oddziały.** Pole „Które oddziały” w bloku: „Wszystkie aktywne” albo „Wybrane ręcznie”. Klucz `locations_scope` (`all` / `manual`).

- Blok zapisany wcześniej nie ma klucza i działa jak ręczny. Nowy blok z biblioteki sekcji startuje od „Wszystkie aktywne”.
- „Wszystkie” bierze `LocationContext::activeLocations()` w kolejności z panelu, najwyżej `ContentGridResolver::MAX_ITEMS`.
- Zmiana typu treści czyści wybór. Nieznana wartość klucza znaczy „ręcznie”, nigdy „wszystkie”.

**Karta.** Nazwa, stan („Otwarte do 17:00”), adres, godziny, wyjątki, dopisek, telefon i „Wyznacz trasę”.

- Jeden oddział w bloku: karta na całą szerokość, zdjęcie z lewej, godziny z prawej. Dwa: po dwie w rzędzie. Trzy i więcej: tyle
  kolumn, ile ustawiono w bloku.
- Bez zdjęcia nie ma szarego pola zastępczego.
- „Twój oddział”: tylko gdy klient wybrał oddział i firma ma więcej niż jeden aktywny. Sam blok niczego nie wybiera, od tego jest pasek.
- „Wyznacz trasę”: link do nawigacji Google, bez API i bez kosztu. Jedno miejsce budowania adresu dla karty i paska: współrzędne,
  gdy są, w przeciwnym razie adres tekstem. Bez obu nie ma przycisku.
- Wyjątki: do trzech najbliższych od dziś, w ciągu trzech tygodni. Pasek liczy je dopiero po bieżącym tygodniu, bo sam tydzień już
  je pokazuje; karta tygodnia z datami nie ma, więc potrzebuje własnej listy. Ta sama lista na karcie przy formularzu zapytania.

**Wąskie miejsce** (rozstrzygnięte po przeglądzie). Ten sam blok stoi na zwykłej stronie i w wąskiej kolumnie strony produktu,
więc o układzie decyduje szerokość miejsca, nie ekranu (zapytania kontenerowe w `resources/css/branch-card.css`):

- Liczba kolumn z bloku to górna granica. Siatka zmniejsza ją sama, gdy karta byłaby węższa niż 13rem.
- Godziny nigdy nie są ucinane ani łamane w środku. Gdy nie mieszczą się obok dnia, schodzą pod niego.
- `display: flex` na wierszach tabeli odbiera jej znaczenie w części przeglądarek, dlatego tabela ma jawne role ARIA.
- Rzędy sąsiednich kart są wyrównane (`subgrid`) tylko wtedy, gdy zdjęcie mają wszystkie oddziały albo żaden.
- Szeroka karta bez godzin, wyjątków i dopisku nie drukuje pustej kolumny: pusty element tworzył pasek obok zdjęcia.

**Dane dla Google.** Wyjątki trafiają do `openingHoursSpecification` jako wpisy z `validFrom` i `validThrough` (ten sam dzień).
Zamknięte przez cały dzień: `opens` i `closes` równe `00:00`. Tak opisuje to dokumentacja Google dla firm lokalnych;
`specialOpeningHoursSpecification` jest w schema.org, ale Google go tam nie wymienia, więc go nie używamy. Wyjątek z nieczytelnymi
godzinami pomijamy.

**Poza 6D:** osadzona mapa (wymaga zgody na pliki cookie Google i nie daje nic ponad link), osobna strona oddziału, wybór oddziału z karty.

## 6E. Pytania i odpowiedzi

- `Faq`: pytanie, odpowiedź (tekst z podstawowym formatowaniem), zakres ogólne / kategoria wypożyczalni / produkt, kolejność, aktywne.
- Blok „Pytania i odpowiedzi” oraz sekcje na stronie kategorii i produktu; `<details>`, działa bez JavaScriptu.
- **Bez `FAQPage` w JSON-LD.** Google przestał pokazywać te wyniki 2026-05-07, więc znacznik nic nie daje, a dwa źródła na jednej
  stronie by się dublowały. To zmiana względem pierwotnego planu.

## 6F. Własne opinie (kierunek)

- Opinię wystawia tylko klient z zakończonym wynajmem, jednorazowym linkiem z wiadomości. Zaproszenie dostaje **każdy** klient.
- Negatywne opinie są publikowane; moderacja odrzuca tylko treści bezprawne i spam, z powodem w rejestrze.
- Przy opiniach stoi informacja, jak są zbierane i sprawdzane. To obowiązek z ustawy o przeciwdziałaniu nieuczciwym praktykom
  rynkowym (art. 6 ust. 4 pkt 7, art. 7 pkt 25–26).
- `aggregateRating` wyłącznie dla produktu i tylko z tych opinii. Oceny samej firmy Google nie dopuszcza.
- Opinie z Google: na początek sam link „Zobacz nasze opinie w Google”. Treści opinii nie wolno zapisywać, API zwraca najwyżej 5,
  kosztuje powyżej 1000 wywołań miesięcznie, a warunki dla EOG trzeba sprawdzić z prawnikiem.

## Decyzje właściciela

| # | Pytanie | Propozycja |
|---|---|---|
| 1 | Jak długo trzymać zamknięte zapytania? | 12 miesięcy od zamknięcia, do zmiany w ustawieniach firmy |
| 2 | Kto widzi zapytania? | właściciel i pracownicy z nowym uprawnieniem; domyślnie role, które dziś obsługują zamówienia |
| 3 | Czy „Zapytaj” ma być też przy produktach z ceną? | tak, jako mniejszy link pod rezerwacją |
| 4 | Godziny: wystarczy obecny tekst czy osobne pola z wyjątkami i świętami? | na start obecny tekst i pole „Dziś zamknięte / inne godziny”; osobne pola później |
| 5 | Opinie: własne czy z Google? | własne po wynajmie, plus link do Google |
| 6 | Wygląd | wybrane 2026-12-28: A1 cienki pasek nad nagłówkiem, B2 formularz obok karty kontaktu, D2 nagłówek i „Zapytaj” z lewej, E1 karty oddziałów |

## Testy (minimum)

Zapytanie tworzy rekord i wysyła wiadomość z `Reply-To`; brak adresu odbiorcy nie gubi zapytania; błędy walidacji i limit wracają
jako JSON; pole-pułapka i limiter; izolacja firm; zapytanie w eksporcie danych klienta i usunięte po okresie retencji; „czynne dziś”
dla godzin rozumianych i nierozumianych; pasek nie zasłania nagłówka ani kotwic; FAQ pokazuje tylko aktywne wpisy; opinia bez
zakończonego wynajmu odrzucona.

## Poza zakresem

Czat na żywo, integracja z CRM, wysyłanie odpowiedzi z panelu, osadzona mapa.
