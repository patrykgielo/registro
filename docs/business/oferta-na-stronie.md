# Oferta na stronie — prezentacja produktów, treści i promocji

> **Status: fazy 0–5 DOSTĘPNE na środowisku testowym (UAT) od 2026-12-27, fazy 6–8 PLANOWANE.** Ten dokument opisuje, jak właściciel firmy będzie budował
> stronę sprzedającą ofertę: sekcje produktów składane z reguł, linki wybierane z listy, kafle
> kategorii, zaufanie, rekomendacje i promocje z ceną. Każda sekcja ma własny status.
> Plan techniczny i kolejność wdrożenia: [`app/docs/features/oferta-na-stronie/`](../../app/docs/features/oferta-na-stronie/README.md).

**Dla właścicieli:** strona główna ma sprzedawać sama. Zamiast co tydzień ręcznie wybierać,
które produkty pokazać, ustawiasz regułę — „nowości z ostatniego miesiąca", „sprzęt ogrodowy
do 150 zł za dobę", „wszystko w promocji wiosennej" — a sekcja odświeża się sama, gdy dodajesz
produkty, kończysz promocję albo klienci zaczynają coś częściej wynajmować.

## Jak dziś budujesz stronę główną

Stronę główną składasz w panelu: **Strony → strona główna → sekcje** ([jak dodać sekcję](page-sections.md)). Do dyspozycji są m.in.
Baner główny, Atuty firmy (przewagi, „Jak to działa"), listy produktów, oddziałów i wpisów oraz
Baner z przyciskami. W sekcji „Wybrane produkty” wskazujesz konkretne produkty z listy.
Wygląd kafelków wybierasz w polach **„Styl kafelków”** i **„Kolorystyka kafelków”** (niżej, punkt 5).

W trybie „Ręcznie" po dodaniu nowego produktu dopisz go do siatki, jeśli ma się pojawić na stronie
głównej. Tryb „Automatycznie" (niżej) zdejmuje z Ciebie ten krok.

W przyciskach (Baner główny, Ramka z przyciskiem, Baner z przyciskami) wpisujesz ścieżkę w obrębie strony, np. `/wypozyczalnia`,
albo pełny adres zewnętrzny. Ścieżka działa tak samo na stronie testowej i produkcyjnej.
Na kartach produktów wyróżniasz wybrane pozycje przełącznikiem **„Polecane"** w produkcie
(SEO i konwersja → Wyróżnienie na liście).

## 1. Sekcje algorytmiczne — produkty dobierane regułą

> **Status: WDROŻONE (Faza 1)** — dostępne na środowisku testowym (UAT).

W sekcji z produktami (typ treści: Produkty) wybierasz **Sposób wyboru → „Automatycznie — według kryteriów"** i ustawiasz:

| Reguła | Przykład | Skąd system bierze dane |
|---|---|---|
| Kategorie | Ogród, Zagęszczarki | kategoria przypisana w produkcie |
| Przedział ceny | 50–150 zł / doba | cena dobowa (wypożyczalnia) lub cena „od" (usługa) |
| Tylko nowości | dodane w ostatnich 30 dniach | data dodania produktu |
| Tylko w promocji | produkty przypisane do trwającej promocji | lista produktów w promocji |
| Tylko polecane | Twój wybór „Polecane" w produkcie | przełącznik w produkcie |
| Tylko dostępne | ze stanem większym od zera | stan magazynowy oddziałów |
| Kolejność | najnowsze, najtańsze, najdroższe, najczęściej wynajmowane, Twoja kolejność | jak wyżej + zamówienia z ostatnich 90 dni |
| Liczba produktów | 4, 8, 12 | — |

**Podpowiedzi o danych.** Zaraz pod „Sposób wyboru” panel pokazuje, ile produktów pasuje do reguły
i ile z nich trafi na stronę — ten wynik zostaje widoczny u góry, gdy przewijasz ustawienia bloku,
więc po każdym przełączeniu filtru od razu widzisz skutek. Wskazówka stoi pod polem, którego dotyczy
(np. pod „Tylko polecane”), i mówi wprost, czego brakuje, żeby sekcja się zapełniła — np. „Żaden produkt nie został dodany w ostatnich
30 dniach", „Brak trwających promocji z przypisanymi produktami — przypisz produkty w Promocje",
„Brak zamówień z ostatnich 90 dni — kolejność »najczęściej wynajmowane« użyje Twojej kolejności".
Sekcja, do której nic nie pasuje, nie pojawia się na stronie — klient nie zobaczy pustej ramki.

**Promocja zyskuje listę produktów.** W **Promocje** przypisujesz produkty objęte promocją.
Od tego momentu reguła „Tylko w promocji" pokazuje je, dopóki promocja trwa — po dacie końca
same znikają z sekcji. Rabat i cena przekreślona to Faza 8.

## 2. Linki wybierane z listy i menu jako drzewo

> **Status: WDROŻONE (Faza 2)** — dostępne na środowisku testowym (UAT).

**Link w przycisku.** W przyciskach (Baner główny, Ramka z przyciskiem, Baner z przyciskami) i w linku „Zobacz wszystkie” pole
**„Dokąd prowadzi przycisk”** działa jak wyszukiwarka: zaczynasz pisać nazwę — „Wyp…”, „Zagęsz…” —
a lista podpowiada strony, katalog, kategorie, produkty i promocje, z krótkim opisem (np.
„5 produktów”, „80 zł / doba”). Po wyborze pole pokazuje, dokąd prowadzi przycisk, np.
„Kategoria: Nagrzewnice olejowe”, z przyciskami **„Zmień”** i **„Otwórz na stronie”**. Gdy zmienisz
nazwę lub adres tej kategorii albo produktu, przycisk sam za nią podąży. Do strony spoza serwisu,
numeru telefonu albo adresu e-mail wybierz ostatnią opcję listy: **„Użyj własnego adresu”**.

Jeśli wskazana strona, produkt albo promocja zostanie wyłączona lub usunięta, przycisk znika ze
strony, a pole pokazuje pomarańczowy komunikat z powodem i przyciskiem „Wybierz inny cel” — klient
nigdy nie trafi na pustą stronę.

**Menu strony.** W **Treść → Menu** układasz menu tak, jak zobaczą je klienci:

- Na górze podgląd **„Tak zobaczy to klient”** — wygląda jak nagłówek albo stopka Twojej strony
  i odświeża się przy każdej zmianie, zanim zapiszesz.
- Dwie zakładki: **Nagłówek** i **Stopka** — każda ma własne drzewo pozycji.
- Pozycję dodajesz w panelu **„Dodaj do menu”**: wyszukujesz w polu „Znajdź w serwisie” i klikasz
  „Dodaj”, albo używasz skrótów (katalog, strona, **„Własny link”**, **„Nagłówek bez linku”**).
  Nazwa wpisuje się sama; możesz ją zmienić w „Edytuj”, tam też przeniesiesz pozycję między
  nagłówkiem a stopką.
- Kolejność zmieniasz przeciągając pozycję albo strzałkami **w górę / w dół**. Przycisk
  **„Zrób podmenu poprzedniej pozycji”** wsuwa pozycję pod poprzednią (najwyżej dwa poziomy):
  w nagłówku powstaje rozwijana lista, w stopce — kolumna z tytułem.
- Zmiany trafiają na stronę dopiero po **„Zapisz menu”**; do tego czasu widzisz komunikat
  „Masz niezapisane zmiany”, a „Odrzuć” przywraca zapisany stan.
- Pozycja, której cel jest wyłączony lub usunięty, jest wyróżniona z powodem (np. „promocja
  zakończona”) i nie pokazuje się klientom, dopóki go nie poprawisz.
- Katalog wypożyczalni podpowiadamy firmom z wypożyczeniami, katalog usług — firmom z rezerwacją
  terminów.

Przełącznik **„Pokaż w menu”** na stronie działa razem z drzewem: włączony dodaje stronę na koniec
menu, wyłączony ją usuwa; usunięcie pozycji w edytorze menu wyłącza ten przełącznik.

**Polityka prywatności i regulamin w stopce.** Te dwa linki stoją na samym dole każdej strony sklepu i ustawiasz je
osobno, poza menu:

1. Dodaj stronę z treścią dokumentu (**Treść → Strony**) i ją opublikuj.
2. Wejdź w **Ustawienia systemowe → CMS → „Dokumenty prawne w stopce”** i wskaż stronę z polityką prywatności oraz
   stronę z regulaminem.
3. Zapisz ustawienia.

Link widzą klienci, gdy strona jest wskazana i opublikowana. Wyczyszczenie pola usuwa link ze stopki.

## 3. Nazewnictwo dopasowane do branży

> **Status: WDROŻONE (Faza 3)** — dostępne na środowisku testowym (UAT).

W wypożyczalni wszędzie, gdzie mowa o ofercie, widzisz **„Produkty"**, w firmie usługowej —
**„Usługi"**, w firmie łączącej oba modele — nazwę obejmującą oba. Dotyczy panelu, wyboru typu
treści w blokach i tego, co widzi klient: okruszków nawigacji i adresów stron produktów.

Strona produktu wypożyczalni ma adres zgodny z katalogiem: `/wypozyczalnia/nazwa-kategorii/nazwa-produktu`
(produkt bez kategorii: `/wypozyczalnia/produkt/nazwa-produktu`). Usługi z rezerwacją terminu
zostają pod `/uslugi/nazwa-uslugi`. Po zmianie kategorii produktu zmienia się jego adres —
menu i przyciski wskazujące produkt z listy aktualizują się same; link wpisany ręcznie trzeba
poprawić albo zamienić na wybór z listy.

## 4. Kategorie jako wizytówka oferty

> **Status: strona kategorii (Faza 4A) i strona wypożyczalni z kaflami kategorii (Faza 4B) WDROŻONE** —
> dostępne na środowisku testowym (UAT), razem z sekcjami kategorii dla innych stron.

**Strona kategorii.** Klient, który wchodzi w kategorię, może:

- **wyszukać** produkt po nazwie w tej kategorii,
- **posortować** listę: Twoja kolejność, najczęściej wynajmowane, cena rosnąco lub malejąco, najnowsze,
- zaznaczyć **„Dostępne dziś"** i zobaczyć tylko sprzęt, który jest teraz wolny w wybranym oddziale.

Pasek z tymi opcjami pojawia się, gdy kategoria ma co najmniej 9 produktów. Lista dzieli się na strony po
24 produkty. Produkty z „ceną do potwierdzenia" przy sortowaniu po cenie są zawsze na końcu.

**Treść i Google.** W panelu wybierz **Kategorie wypożyczeń → kategoria** i uzupełnij:

| Pole | Gdzie je widać | Podpowiedź |
|---|---|---|
| **Opis** | nad listą produktów | jedno lub dwa zdania: co tu jest i do czego służy |
| **Treść strony kategorii** | pod produktami | poradnik doboru: na co zwrócić uwagę, co przygotować do odbioru |
| **Meta tytuł** i **Meta opis** | w wynikach Google | wpisz tak, jak szuka klient, np. „Wynajem agregatów prądotwórczych Warszawa" |

Gdy nie wpiszesz pól dla Google, strona użyje nazwy kategorii z nazwą firmy i opisu kategorii.

**Strona wypożyczalni (`/wypozyczalnia`).** Klient widzi:

- **wyszukiwarkę po całym katalogu**,
- **kafle kategorii**: zdjęcie, nazwę, liczbę produktów i cenę „od X zł brutto / doba” z najtańszego
  produktu z ceną w tej kategorii (gdy żaden produkt nie ma ceny — „Cena na zapytanie”),
- pod kaflami **„Pozostałe produkty”**: do 24 produktów bez kategorii (resztę znajdzie wyszukiwarką),
- pod kaflami link **„Zobacz wszystkie produkty (N)”**: cała oferta jako lista, z sortowaniem i filtrem
  „dostępne dziś”,
- jeżeli nie masz ani jednego kafla — od razu listę produktów.

**Co ustawiasz:**

1. **Przypisz produkty do kategorii** — kafel pojawia się, gdy kategoria ma co najmniej jeden widoczny produkt.
2. **Zdjęcie kategorii:** **Kategorie wypożyczeń → kategoria → Zdjęcie** (JPG, PNG lub WEBP, do 6 MB).
   Bez niego kafel bierze zdjęcie pierwszego produktu z tej kategorii, a gdy i tego nie ma — ikonę kategorii.
3. **Kolejność:** w tabeli kategorii włącz zmianę kolejności i przeciągnij wiersze.
4. **Układ kafli:** **Ustawienia systemowe → Wygląd → Układ kafli kategorii**: „Zdjęcie nad nazwą”
   (domyślny), „Nazwa na zdjęciu” albo „Ikona”. Styl ramek i przycisków jest taki sam jak kafelków
   produktów (punkt 5).

**Kategorie na innych stronach.** Kafle kategorii i produkty w zakładkach dodasz także na stronie głównej
i innych stronach, z biblioteki sekcji ([jak to ustawić](page-sections.md)).

## 5. Kafelki produktów w czterech stylach

> **Status: WDROŻONE (Faza 5)** — dostępne na środowisku testowym (UAT).

Kafelek pokazuje to, co pozwala ocenić produkt w sekundę: zdjęcie, rodzaj sprzętu i model, dwa lub
trzy parametry oraz cenę brutto za dobę, a pod nią stawkę przy dłuższym wynajmie. Długie nazwy nie są
ucinane. Cały kafelek prowadzi do strony produktu.

| Styl | Wygląd | Po najechaniu | Dobry, gdy |
|---|---|---|---|
| **Miękki** (domyślny) | mocno zaokrąglony, parametry na jasnym panelu, przycisk na całą szerokość | unosi się, przycisk wypełnia się kolorem marki | chcesz przyjaznego, uniwersalnego wyglądu |
| **Techniczny** | proste rogi, wspólne linie, trzy parametry i kaucja, strzałka | ramka w kolorze marki | klienci porównują parametry |
| **Katalogowy** | bez ramki, duże kwadratowe zdjęcie, dwa kafelki obok siebie na telefonie | podkreśla się model | masz dobre, spójne zdjęcia |
| **Budowlany** | ciemny panel, największa cena, pas z przyciskiem | pas wypełnia się kolorem marki | chcesz mocnego charakteru |

**Gdzie to ustawić**

1. **Ustawienia systemowe → Wygląd → „Styl kafelków produktów”**: jeden styl dla całej strony, czyli sekcji
   produktów, katalogu, kategorii i listy usług.
2. **Sekcja z produktami → „Styl kafelków”**: zostaw „Jak na całej stronie” albo wybierz inny styl dla tej
   jednej sekcji.
3. **Sekcja z produktami → „Kolorystyka kafelków”**: jasna, ciemna albo dobrana do tła sekcji.

Kolor przycisków pochodzi z koloru Twojej marki. System sam dobiera odcień, na którym napis jest czytelny.

**Żeby kafelki wyglądały najlepiej**

- W produkcie oznacz gwiazdką parametry, o które klienci pytają najczęściej. Gdy nie oznaczysz
  żadnego i nie wpiszesz dodatkowych punktów, kafelek bierze pierwsze z listy.
- Wpisz markę: dzięki niej nazwa dzieli się na rodzaj („Agregat prądotwórczy”) i model („Honda EU 22i”).
- Dodaj zdjęcie tego samego modelu, który jest w nazwie. Zdjęcie na białym tle zapisz jako JPG lub PNG
  (do 12 megapikseli i 6 MB): system je rozpozna i pokaże w całości. Inne zdjęcia wypełniają kadr.
- Cenę za tydzień i cenę po przekroczeniu progu wpisz tylko wtedy, gdy je stosujesz. Gdy nie, zostaw pola
  puste: obowiązuje wtedy cena za dzień.
- Włącz „Polecane” przy kilku produktach, które chcesz wyróżnić.

Gdy firma ma kilka oddziałów i klient wybierze jeden z nich, kafelek pokazuje liczbę sztuk dostępnych w nim dziś. Produkt, którego dziś
nie ma, dostaje oznaczenie „Obecnie niedostępne”.

## 6. Zaufanie i zapytania

> **Status: CZĘŚCIOWO WDROŻONE W KODZIE (Faza 6).** Gotowe: [zapytania w panelu, zapytanie o produkt i blok „Zapytaj
> o sprzęt”](customer-journey-inquiry.md), pasek kontaktu i karty oddziałów. Pozostałe punkty listy są planowane.

- **Blok FAQ** — pytania ogólne oraz przypięte do kategorii lub produktu (kaucja, dokumenty,
  transport); Google widzi je jako FAQ.
- **[Karty oddziałów](customer-journey-locations.md#co-klient-widzi-na-stronie)** — czy jest otwarte, adres, godziny ze świętami, telefon
  i „Wyznacz trasę”. Dane uzupełnisz w **Lokalizacje → oddział**.
- **Opinie** — wyłącznie prawdziwe: z Google albo od klientów po zakończonym wynajmie. Ocena na
  karcie produktu pochodzi tylko z tych danych.

### Pasek kontaktu

Cienki pasek nad nagłówkiem, na każdej stronie. Klient widzi w nim od razu oddział, czy jest teraz otwarte, i telefon.
Kliknięcie oddziału rozwija godziny całego tygodnia.

| Co widać | Skąd pochodzi |
|---|---|
| Oddział | wybrany przez klienta; dopóki nie wybierze, oddział główny |
| „Otwarte do 17:00” albo „Zamknięte, otwieramy jutro o 7:00” | godziny oddziału |
| Telefon (klik dzwoni) | wybrany oddział; gdy nie ma numeru, oddział główny, a potem dane firmy z ustawień |

Po rozwinięciu klient widzi:

- cały tydzień z wyróżnionym dniem dzisiejszym ze świętami i innymi wyjątkami, a pod nim do trzech kolejnych wyjątków z najbliższych trzech tygodni,
- adres i przycisk „Wyznacz trasę”,
- przy kilku oddziałach ich listę. Kliknięcie oddziału pokazuje jego godziny, a „Wybierz ten oddział” zmienia oddział
  w całym sklepie i w koszyku.

Na telefonie pasek pokazuje, czy jest otwarte, i nazwę oddziału, a po przewinięciu znika. Godziny wysuwają się od dołu ekranu.
Na dole zostają przyciski **„Zadzwoń”** i **„Zapytaj”**. Są na stronach oferty i treści. W koszyku, przy zamawianiu,
rezerwacji i na koncie klienta ich nie ma, żeby nic nie zasłaniały.

**Jak ustawić**

1. Otwórz **Treść → Pasek kontaktu**.
2. Wybierz kolor: Ciemny (domyślny), Jasny, Kolor firmy albo Własny kolor. Kolor tekstu dobiera się sam, żeby był
   czytelny. Przy pośrednich odcieniach pasek może być odrobinę ciemniejszy lub jaśniejszy niż wybrany.
3. Włącz lub wyłącz pasek i, niezależnie od niego, przyciski na telefonie. Po wyłączeniu paska wybór oddziału wraca
   do nagłówka.
4. Sprawdź podgląd obok i kliknij „Zapisz”.

**Godziny otwarcia**

Telefon i godziny ustawiasz w **Lokalizacje → oddział**, w części „Godziny otwarcia”.

1. Przy każdym dniu włącz przełącznik i wpisz godziny. Wystarczy „7”: pole zmieni to na „7:00”. Przycisk
   „Poniedziałek na wt–pt” skopiuje godziny na pozostałe dni robocze.
2. Kliknij **„Dodaj święta”**: dni ustawowo wolne z najbliższych 12 miesięcy dopiszą się jako zamknięte. Każdy możesz zmienić
   lub usunąć. Powtórz to raz w roku. Dopóki święto nie ma wpisu, pasek nie napisze w ten dzień, że jest otwarte.
3. Urlop i skrócony dzień dodaj przyciskiem **„Dodaj dzień”**: data, powód i godziny albo „zamknięte”. Taki wpis jest
   ważniejszy niż zwykłe godziny.
4. W „Dopisku do godzin” zmieści się reszta, na przykład „Odbiór sprzętu do 30 minut przed zamknięciem”.

Godziny wpisane wcześniej zwykłym tekstem formularz sam rozłoży na dni. Tekst, którego nie odczyta, przeniesie do dopisku,
a dzień oznaczy „Brak informacji”. Ustaw go wtedy ręcznie i zapisz. Wpis typu „Niedziela i święta: Zamknięte” zamieni na daty
świąt z najbliższych 12 miesięcy. Pasek i karta oddziału pokazują te z najbliższych trzech tygodni, najwyżej trzy.

## 7. Rekomendacje — „to się przyda razem"

> **Status: PLANOWANE (Faza 7).** Dwa uzupełniające się źródła.

1. **Powiązane produkty ustawiane przez Ciebie.** W produkcie wskazujesz, co wynajmuje się razem
   (zagęszczarka → płyta wibracyjna, paliwo, rękawice). Klient widzi je na stronie produktu i w
   koszyku jako „Przyda się też".
2. **Podpowiedzi z historii zalogowanego klienta.** Jeśli klient wynajmował u Ciebie np. wiosną
   wertykulator, system podpowie mu sprzęt z kategorii, które inni klienci zamawiają razem z nim
   (walec ogrodowy, glebogryzarka) — i to, co sam zamawiał w podobnym okresie.

Gdy żadne źródło nie ma danych, strona produktu pokazuje podobne produkty z tej samej kategorii.

## 8. Promocje z ceną i kody rabatowe

> **Status: PLANOWANE (Faza 8)** — poprzedzone osobną analizą reguł cenowych, kolizji promocji, przeliczania koszyka i wymogów prawnych.

Promocja staje się mechanizmem cenowym: rabat procentowy lub kwotowy, okres, wybrane produkty
lub kategorie, cena przekreślona na karcie i w koszyku. Przy obniżce strona pokaże najniższą cenę
z 30 dni przed obniżką (wymóg dyrektywy Omnibus). Do tego kody rabatowe w koszyku, przykładowy
koszt wynajmu na stronie produktu („3 dni = X zł + kaucja Y zł"), strony zbiorcze promocji i
aktualności oraz newsletter.

## Kolejność wdrożenia

| Faza | Co dostajesz |
|---|---|
| 0 | Poprawki prezentacji: układ kolumn, podobne produkty z tej samej kategorii, linki względne w przyciskach, mapa strony z katalogiem, uczciwe oznaczenia na kartach |
| 1 | Sekcje algorytmiczne + produkty w promocjach + podpowiedzi o danych |
| 2 | Linki z autosugestią, menu jako drzewo z podmenu i nagłówkami |
| 3 | Nazewnictwo per branża |
| 4 | Kategorie ze zdjęciem i SEO, kafle i rzędy kategorii |
| 5 | Kafelki produktów w czterech stylach |
| 6 | FAQ, pasek kontaktu, zapytania w panelu, oddziały, opinie |
| 7 | Rekomendacje: ręczne powiązania i historia klienta |
| 8 | Promocje z ceną, kody rabatowe, przykładowy koszt |
