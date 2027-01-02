# Podróż klienta — Wybór oddziału

> **Status: WDROŻONE** (stan 2026-12-29).
> Oddział ma adres, godziny, zdjęcie i galerię, jest widoczny na stronie, a klient wybiera go w pasku kontaktu lub nagłówku.
> Dostępność, koszyk i odbiór dotyczą wybranego oddziału.
> Szczegóły techniczne: [`app/docs/features/lokalizacje/`](../../app/docs/features/lokalizacje/README.md).

**Dla klientów:** jeśli Twoja firma ma kilka oddziałów, klient wybiera oddział raz — jak sklep
w Castoramie — a katalog, dostępność i odbiór dotyczą już tylko tego punktu. Jeśli masz jedną
siedzibę, klient nie zobaczy żadnego wyboru i wszystko wygląda tak jak dziś.

Wybór pojawia się sam, gdy firma ma co najmniej dwa aktywne oddziały. Rozszerza
[podróż wypożyczenia](customer-journey-rental.md) — nie zastępuje jej.

## Zasada nadrzędna

**Jedno zamówienie = jeden oddział odbioru.** Klient potrzebujący sprzętu z dwóch punktów składa
dwa zamówienia. Koszyk zapamiętuje jeden oddział (`carts.location_id`),
więc tej reguły nie da się obejść przypadkiem.

## Pełna ścieżka

```mermaid
flowchart TD
    START(["Klient wchodzi na stronę"])
    START --> CTX{Firma ma > 1 aktywny oddział?}

    CTX -- Nie --> AUTO["Oddział główny ustawiony automatycznie\nPrzełącznik się NIE renderuje"]
    AUTO --> CAT

    CTX -- Tak --> DEFAULT["Pasek pokazuje oddział główny,\nklient wybiera swój\nPrzełącznik widoczny w pasku nad nagłówkiem"]
    DEFAULT --> CAT["/wypozyczalnia\nKatalog"]

    CAT --> CARD["Kafelek sprzętu\nDostępne w Twoim oddziale: N szt."]
    CARD --> AVAIL{Dostępne tutaj?}

    AVAIL -- Nie --> ELSEWHERE["Dostępne też w: Gdańsk (2 szt.)\nlink przełącza oddział"]
    ELSEWHERE --> SWITCH

    AVAIL -- Tak --> PRODUCT["/wypozyczalnia/{kategoria}/{produkt}\nKalendarz dostępności TEGO oddziału"]
    PRODUCT --> DATES["Wybór zakresu dat"]
    DATES --> CART["Dodanie do koszyka"]

    SWITCH["Zmiana oddziału"] --> CARTFULL{Koszyk niepusty?}
    CARTFULL -- Nie --> CAT
    CARTFULL -- Tak --> CONFIRM["Pytanie: pozycje dotyczą innego oddziału.\nPrzeliczyć koszyk?"]
    CONFIRM --> CAT

    CART --> CHECKOUT["Checkout\nAdres odbioru = wybrany oddział"]
    CHECKOUT --> REVALIDATE{Sprzęt nadal wolny\nw tym oddziale?}
    REVALIDATE -- Nie --> TAKEN["Ktoś był szybszy —\nkomunikat i powrót do koszyka"]
    REVALIDATE -- Tak --> ORDER["Zamówienie złożone\nProtokół wydania z adresem oddziału"]
```

## Co klient widzi na stronie

Oddziały pojawiają się na stronie jako **karty w sekcji „Oddziały"** na dowolnej stronie CMS.
Karta pokazuje:

| Element | Skąd |
|---|---|
| Nazwa oddziału | pole „Nazwa" |
| Symbol jako plakietka przy nazwie | pole „Symbol" (np. `MMZ`) |
| Adres | ulica, budynek, kod, miasto |
| Krótki opis | pole „Opis", skracany do 120 znaków |
| „Otwarte do 17:00” albo „Zamknięte · jutro od 7:00” | godziny oddziału |
| Godziny otwarcia oraz święta i inne wyjątki z najbliższych trzech tygodni (najwyżej trzy) | „Godziny otwarcia” |
| Zdjęcie siedziby | pole „Zdjęcie siedziby" |
| Pasek do 4 miniatur galerii, z licznikiem „+N" | pole „Galeria" |
| Telefon (klikalny) i e-mail (klikalny) | pola „Telefon", „E-mail" |
| „Wyznacz trasę” (otwiera nawigację Google) | punkt na mapie, a gdy go nie ma, adres. Po zmianie adresu przesuń też punkt na mapie |
| Znaczek „Twój oddział” | oddział wybrany przez klienta, gdy firma ma ich kilka |

Firma z jednym oddziałem dostaje jedną szeroką kartę, a z dwoma dwie obok siebie. Oddział nie ma własnej podstrony: cały opis
mieści się na karcie.

### Godziny otwarcia trafiają do Google

Godziny wpisane przy oddziale są publikowane nie tylko jako tekst na karcie, ale też
w formacie, który rozumie wyszukiwarka (`LocalBusiness` wg schema.org) — razem z adresem,
telefonem i współrzędnymi. To materiał, z którego Google buduje panel firmy przy wynikach
wyszukiwania i w mapach.

Godziny ustawione przełącznikami dni trafiają tam zawsze, a razem z nimi święta i inne dni z listy wyjątków. Dopisek do godzin zobaczy klient, ale nie wyszukiwarka.

### Godziny otwarcia i dni wyjątkowe

Z tych samych godzin powstaje „Otwarte do 17:00” i cały tydzień w [pasku kontaktu](oferta-na-stronie.md#pasek-kontaktu).
Każdy dzień tygodnia ma przy oddziale swój przełącznik i godziny. Święta dodasz jednym przyciskiem, a urlop i skrócone dni
wpiszesz na liście „Inne godziny w wybrane dni”.

Od tych godzin zależy też, do kiedy potwierdzasz zamówienie [z płatnością przy odbiorze](purchase-process.md#patnosc-przy-odbiorze)
na dziś albo złożone po 18:00 na jutro: do zamknięcia oddziału, a gdy nie ma wpisanych godzin albo oddział jest wtedy zamknięty, do 18:00. Zmiana godzin działa na nowe zamówienia, a terminy
już złożonych zostają.

### Które oddziały widać na stronie

W ustawieniach sekcji „Oddziały” wybierz jedną z opcji:

- **Wszystkie aktywne** (domyślnie w nowej sekcji): nowy oddział pojawia się na stronie sam, w kolejności z listy lokalizacji.
- **Wybrane ręcznie**: widać tylko oddziały z listy. Nowy oddział dopisz do niej samodzielnie. Tak działają też sekcje dodane
  wcześniej, dopóki nie przełączysz ich na „Wszystkie aktywne”.

Oddział z odznaczonym polem „Aktywna” znika ze strony w obu przypadkach i wraca po ponownym zaznaczeniu. Klienci, którzy mają
koszyk z odbiorem w tym oddziale, wybierają inny w koszyku. Złożone wcześniej zamówienia zostają bez zmian.

Dodaj zdjęcia wszystkim oddziałom albo żadnemu: karty mają wtedy równą wysokość.

---

## Co klient widzi przy wynajmie

| Etap | Co widzi klient |
|---|---|
| Wejście na stronę | Pasek pokazuje oddział główny. Dopóki klient nie wybierze swojego, katalog liczy sprzęt ze wszystkich oddziałów, a zamówienie poprosi o wybór. Przełącznik w [pasku kontaktu](oferta-na-stronie.md#pasek-kontaktu) nad nagłówkiem (tylko gdy oddziałów > 1); po wyłączeniu paska w nagłówku |
| Katalog | Kafelek pokazuje dostępność **w wybranym oddziale**, nie sumę ze wszystkich |
| Strona sprzętu | Kalendarz i licznik dotyczą wybranego oddziału. Dodatkowo: „Dostępne też w: Gdańsk (2 szt.)" |
| Koszyk | Niesie jeden oddział odbioru; zmiana oddziału z niepustym koszykiem to **jawne pytanie**, nie błąd |
| Koszyk, gdy firma wyłączy jego oddział | Informację, że ten oddział nie przyjmuje teraz zamówień, i listę pozostałych do wyboru. Po wybraniu widzi, co jest tam dostępne, potwierdza i przechodzi do kasy |
| Checkout | Adres odbioru = adres oddziału; walidacja odrzuca oddział spoza firmy |
| Po zakupie | Protokół wydania i e-maile zawierają adres oddziału |

## Ilość: jedna sztuka na rezerwację

To **świadoma decyzja, nie ograniczenie techniczne**. Kalendarz istnieje po to, żeby klient za
każdym razem wybrał zakres dat; potrzebując dwóch sztuk, powtarza przejście.

Liczba „dostępne 2 szt." jest informacją **czy w ogóle jest sens**, a nie obietnicą. Rozstrzygnięcie
zapada dopiero przy składaniu zamówienia — dodanie do koszyka niczego nie rezerwuje, więc w czasie,
gdy klient się zastanawia, ktoś może go wyprzedzić. **Kto pierwszy zapłaci, ten ma sprzęt.**

## Zwrot

Sprzęt wraca **zawsze do oddziału, z którego został wydany**. Klient nie ma wyboru punktu zwrotu —
adres zwrotu jest ten sam co adres odbioru i widnieje na protokole.

## Czego świadomie nie ma

| Element | Dlaczego |
|---|---|
| Odległość w kilometrach („Gdańsk — 34 km") | System nie zna położenia anonimowego odwiedzającego. Wymaga osobnej decyzji (geolokalizacja przeglądarki albo pole kodu pocztowego) |
| Zwrot w innym oddziale | Decyzja właściciela produktu — utrzymuje prostotę rozliczeń i protokołów |
| Zamówienie z dwóch oddziałów naraz | Jedno zamówienie = jeden protokół wydania, jedna kaucja, jeden odbiór |
| Selektor ilości | Patrz wyżej — kalendarz jest mechanizmem powtarzalnego wyboru |
