# Faza 4 — Kategorie: strona kategorii, SEO, kafle, zakładki, biblioteka sekcji

**Status:** ✅ zmergowana 2026-12-27 (PR #341–#345), na UAT od `v0.13.0-rc43`.

- **4A — strona kategorii i jej treść:** scalona (PR #341).
- **4B — zdjęcie, kafle, zakładki, katalog, biblioteka sekcji:** wygląd wybrany 2026-12-26, trzy PR-y (podział niżej).

## Cel biznesowy

Kafle kategorii ze zdjęciem i ceną „od" to stała pozycja stron głównych wypożyczalni (pozycja 4
we wszystkich wariantach branżowych benchmarku). Kategoria ma też być stroną, która rankuje
w Google i pozwala klientowi szybko zawęzić wybór.

## Stan przed fazą (zmierzony)
`rental_categories`: name, slug, description, icon, sort_order, is_active (flat, bez `parent_id`,
bez zdjęcia i pól SEO). `RentalController::showCategory` listuje całą kategorię bez filtrów,
sortowania i paginacji; `index` bierze 6 pierwszych produktów jako „polecane".

## 4A — kontrakt

### Dane (4.1)
Migracja addytywna, wszystkie kolumny `nullable`: `body` (longText), `meta_title`, `meta_description`.

- **Nie powstaje pole `intro`** z pierwotnego planu: istniejące `description` już jest krótkim opisem
  nad listą. Dwa pola na to samo miejsce zmuszałyby właściciela do zgadywania.
- **Zdjęcie przechodzi do 4B**: pole, którego nic nie pokazuje, wygląda jak błąd.
- `body` to HTML z edytora, na stronie zawsze przez `clean()` (jak opis produktu; czyszczony raz,
  w kontrolerze). Treść bez niczego do przeczytania (`<p></p>`) zapisuje się jako NULL
  (`NormalizesEmptyJsonToNull`) i nie renderuje sekcji.
- Formularz kategorii: sekcje „Podstawowe", „Treść strony kategorii", „SEO". Etykiety i limity SEO jak
  w innych zasobach (60 / 160 znaków).
- `MetaTagBuilder` obsługuje `RentalCategory`: `meta_title` albo „nazwa — marka"; `meta_description`
  albo `description` (pusty tekst = brak, przycięty do 160 znaków).
- Import katalogu nie nadpisuje tych pól w istniejącej kategorii.

### Strona kategorii (4.4)
Parametry adresu: `q` (nazwa produktu), `sort`, `available=1`, `page`. Formularz GET, działa bez JavaScriptu.

| Parametr | Wartości | Zła wartość |
|---|---|---|
| `q` | do 80 znaków, przycięte; `%` i `_` dosłownie; każde słowo musi wystąpić w nazwie | tablica / pusty = brak |
| `sort` | `manual` (domyślne), `popular`, `price_asc`, `price_desc`, `newest` | domyślne |
| `available` | `1` | brak filtra |
| `page` | 1…ostatnia | za ostatnią: bez filtra 404, z `q` lub `available` przekierowanie 302 bez `page`; nie-liczba = 404 |

Żadna wartość z adresu nie może dać błędu 500.

Przefiltrowana lista może się skurczyć między kliknięciami (stan magazynowy, inny oddział wybrany
w nagłówku, który wraca na ten sam adres z `page=`), dlatego strona za ostatnią przekierowuje na ten
sam adres bez `page`, z pozostałymi parametrami. Linki paginacji niosą tylko `q`, `sort` i `available`
o wartościach innych niż domyślne.

- **Jedno źródło reguł:** widoczność, cena efektywna i sortowanie pochodzą z `ServiceGridQuery` /
  `ServiceGridCriteria` (Faza 1). Warunek kategorii jest dodatkowo jawny w kontrolerze: krok `categories`
  jest pomijany dla firmy bez wypożyczalni, więc sam nie może decydować o tym, co widać.
- **Produkty bez ceny i „na zapytanie"** są na końcu przy obu sortowaniach po cenie, między sobą w kolejności
  z panelu (`sort_order`, `id`).
- **„Dostępne dziś"** — liczba wolnych sztuk na dziś w wybranym oddziale, a bez wyboru łącznie; ta sama
  liczba, którą pokazuje kafelek (`TileAvailability`, jedno zapytanie zbiorcze). Nazwa mówi „dziś", bo
  klient nie podał jeszcze terminu. Bez filtra dostępność liczy się tylko dla produktów z bieżącej strony.
- **24 produkty na stronę**, liczba wyników nad listą, polska odmiana.
- **Pasek wyszukiwania i sortowania** pojawia się od 9 produktów w kategorii (benchmark: poniżej tylko
  przeszkadza) oraz zawsze, gdy filtr jest aktywny — inaczej nie dałoby się go wyłączyć.
- Brak wyników: komunikat, „Wyczyść filtry" i link do katalogu; pusta kategoria: dotychczasowy komunikat.
- Lista kategorii obok nie przenosi filtrów między kategoriami.
- `body` pod listą, tylko na pierwszej stronie, bez filtrów i przy domyślnym sortowaniu (ta sama treść
  na stronie 2 albo pod inną kolejnością to duplikat).

### SEO
- `rel=canonical`: strona bez filtrów wskazuje siebie (strona 2 → `?page=2`), `sort` / `q` / `available`
  → czysty adres kategorii.
- `noindex, follow` dla `q` i `available`; samo `sort` zostaje przy canonical.
- Pusta kategoria: `noindex, follow` (nie ma jej też w mapie strony).
- JSON-LD: `BreadcrumbList` oraz `CollectionPage` z `ItemList` (adresy produktów z bieżącej strony,
  pozycje ciągłe między stronami). Tylko bez `q` i `available`. Kodowanie z `JSON_HEX_TAG`.
- `<title>` strony 2 i dalszych ma dopisek „strona N".
- Mapa strony: `lastmod` = późniejsza z dat: zmiana kategorii, dodanie najnowszego widocznego produktu.
  Nie `updated_at` produktów: zmienia je każdy ruch na stanie, a data bez zmiany treści uczy Google ją ignorować.

### Testy
Migracja w obie strony; formularz (zapis, limity); `clean()` na `body`; każdy parametr z tablicą i śmieciami;
`%` i `_`; sortowania z ceną 0 / NULL / na zapytanie; filtr „dostępne dziś" z oddziałem i bez, zgodny z plakietką
na kafelku; paginacja zachowuje parametry; 404 poza zakresem i 302 przy filtrze; stała liczba zapytań; izolacja firm (w tym
wyszukiwanie); canonical, robots i JSON-LD; `</script>` w nazwie; `lastmod`. SQLite i MySQL.

## 4B — kafle, zakładki, katalog i biblioteka sekcji

### Decyzje właściciela (2026-12-26)
| Element | Decyzja |
|---|---|
| Kafel „Zdjęcie nad nazwą" | tak, domyślny; wygląda jak kafelek produktu, więc przejmuje cztery style strony |
| Kafel „Nazwa na zdjęciu" | tak |
| Kafel „Ikona" | tak: sam, gdy kategoria nie ma żadnego zdjęcia, i jako świadomy wybór firmy |
| Zakładki z produktami | tak; na telefonie kafelki produktów przewija się w bok, następny wystaje poza ekran |
| `/wypozyczalnia` | kafle kategorii i wyszukiwarka całego katalogu; na telefonie pole i przycisk z lupą w jednym rzędzie |
| Kafel poziomy, rzędy jeden pod drugim | nie |

### Zasada: jeden komponent, wiele wariantów
| Część wspólna | Używają jej |
|---|---|
| `x-category-card` (układ `photo` / `overlay` / `icon`) na klasach `product-card` | blok „Kategorie", `/wypozyczalnia` |
| `x-category-grid` → `x-product-grid` | jw. |
| `CategoryTiles` (dane kafli, stała liczba zapytań) | jw. i diagnostyka w panelu |
| `x-product-grid mobile="slider"` | zakładki; później siatka produktów i podobne produkty |
| `x-storefront.search-field` | `/wypozyczalnia`, strona kategorii |
| `RentalListingPage` (liczenie, dostępność, strony, przekierowanie) | `/wypozyczalnia`, strona kategorii |
| nagłówek sekcji i link „zobacz wszystkie" | siatka treści, lista cech, kategorie, zakładki |
| jeden rozdzielacz bloków | wszystkie układy stron (dziś są dwa żywe i jeden martwy) |
| `BlockShell`, `CategoryPickFields`, `VisualChoice` | formularze nowych bloków |

Nowy układ kafla to wariant w istniejących plikach (ok. 50 linii CSS i kilka linii Blade), nie nowy komponent.

### Kafel kategorii
- **Dane:** nazwa, liczba widocznych produktów, „od X zł / dobę". Cena = najniższa stawka z nagłówka kafelka
  produktu; pomija ukryte, „na zapytanie", zero i NULL. Bez ceny: „Cena na zapytanie". Pusta kategoria się nie pokazuje.
- **Zdjęcie:** własne kategorii → pierwszy widoczny produkt ze zdjęciem (`sort_order`, `id`) → ikona.
  Kategoria dostaje `image` i `image_is_cutout` (wykrywanie białego tła jak przy produktach).
- **Nazwa na zdjęciu:** tekst leży na przyciemnieniu o kryciu co najmniej 0,84, więc kontrast ma ≥ 4,5:1 przy każdym
  zdjęciu. Maszyna wycięta na białym tle jest widoczna w całości, a nazwa stoi na pasku pod nią.
- **Ikona:** nieznana nazwa ikony daje `archive-box`, nigdy błąd strony.
- Telefon: dwa kafle w rzędzie. Komputer: 2–4 kolumny (kafle z ceną są nieczytelne przy 5–6).

### Blok „Kategorie" (`category_tiles`)
Działa bez żadnych ustawień: wszystkie aktywne kategorie, zdjęcie nad nazwą, 4 kolumny.

| Pole | Wartości |
|---|---|
| Nagłówek, Podtytuł | „Kategorie" / pusty |
| Wygląd kafli (wybór z obrazkami) | Zdjęcie nad nazwą · Nazwa na zdjęciu · Ikona |
| Które kategorie | Wszystkie aktywne · Wybrane (kolejność wybierania) |
| Kolumny na komputerze | 2 · 3 · 4 |
| Więcej opcji (zwinięte) | liczba produktów, cena „od", link do katalogu, styl i kolorystyka kafelków |

### Blok „Produkty w zakładkach" (`product_tabs`)
| Pole | Wartości |
|---|---|
| Nagłówek, Podtytuł | |
| Które kategorie | jak wyżej, najwyżej 8 zakładek |
| Produktów w zakładce | 4 · 8 |
| Kolejność produktów | Twoja kolejność, najczęściej wynajmowane, cena, najnowsze |
| Więcej opcji (zwinięte) | styl i kolorystyka kafelków |

- Wszystkie zakładki są w HTML-u (najwyżej 64 kafelki, zdjęcia ukrytych zakładek się nie pobierają), dostępność
  jednym zapytaniem. Bez JavaScriptu każda kategoria pokazuje się pod własnym nagłówkiem.
- Role `tablist` / `tab` / `tabpanel`, strzałki, Home / End. Adres strony się nie zmienia.
- Telefon: pasek zakładek i kafelki przewijane w bok (`scroll-snap`), szerokość kafelka ok. 78%, bez przewijania całej strony.
- Każda zakładka kończy się linkiem „Zobacz wszystkie" do strony kategorii.

### Katalog `/wypozyczalnia`
- Tytuł, „N produktów w M kategoriach", wyszukiwarka, kafle kategorii. Znika sekcja sześciu najnowszych.
- Szukanie: `q` w całym katalogu, 24 na stronę, te same reguły co strona kategorii (4A). `noindex, follow` dla `q`.
- Pod kaflami link „Zobacz wszystkie produkty (N)" do pełnej listy `?all=1`: sortowanie, „dostępne dziś", 24 na stronę,
  `noindex, follow`, adres kanoniczny bez parametrów. Strona kategorii ignoruje `all`.
- Produkty bez kategorii pokazują się pod kaflami jako „Pozostałe produkty"; firma bez kategorii widzi listę produktów.
- Układ kafli: ustawienie całej strony obok stylu kafelków, domyślnie zdjęcie nad nazwą.

### Biblioteka sekcji w panelu
**Problem (zmierzony na kopii strony głównej):** lista „Dodaj blok" to 12 nazw bez obrazka i opisu, część po angielsku;
„Call to Action" i „CTA Banner" są nie do odróżnienia; formularz ma 10 676 px, bo bloki są rozwinięte.

**Rozwiązanie:** „Dodaj sekcję" otwiera panel boczny z kartami: schematyczny obrazek, nazwa biznesowa, jedno zdanie
„kiedy użyć", grupy i wyszukiwarka. Karta to **gotowy wariant**: typ bloku i wypełnione pola. Układ można potem zmienić w bloku
bez utraty treści.

| Grupa | Karty |
|---|---|
| Początek strony | Baner główny |
| Kategorie | Kafle ze zdjęciem · Kafle z nazwą na zdjęciu · Kafle z ikoną · Produkty w zakładkach |
| Produkty | Wybrane produkty · Nowości · Produkty w promocji · Najczęściej wypożyczane |
| Zachęta do kontaktu | Baner z przyciskami · Ramka z przyciskiem |
| O firmie | Atuty firmy · Realizacje · Oddziały · Aktualności · Promocje · Cytat |
| Tekst i zdjęcia | Tekst · Zdjęcie · Galeria · Wideo · Dwie kolumny · Trzy kolumny |
| Zaawansowane | Własny HTML (tylko super-admin) |

- Dodawanie na końcu i „Dodaj sekcję poniżej" przy każdej sekcji; duplikowanie; sekcje domyślnie zwinięte,
  w nagłówku typ i tytuł, np. „Nowości — Świeżo w ofercie".
- Zapisane strony działają bez migracji: typ bloku się nie zmienia, zmienia się nazwa i sposób dodawania.
- Ukrywa się **karty** (np. bez modułu wypożyczalni), nigdy typ bloku: Filament usunąłby z edytora zapisane sekcje.
- Klucz karty i miejsce wstawienia przychodzą z przeglądarki, więc sprawdza je rejestr dozwolonych kart.
- Pułapka: `fill()` z danymi nie ustawia wartości domyślnych; kolejność to `fill()`, a potem nadpisanie polami karty.
- Diagnostyka przy nowych blokach: „Pokażemy 9 kategorii", „2 bez zdjęcia, pokażemy zdjęcie produktu", z linkiem do poprawy.

Odrzucone: wtyczki (inny model danych albo słabe utrzymanie), `blockPreviews()` (każda edycja w osobnym oknie, drugi
szablon do utrzymania), dowolne układanie elementów jak w kreatorach stron (za dużo decyzji dla właściciela).

### Odstępstwa w 4B-3 od powyższego opisu
- Zakładki nie używają funkcji okna: jedno zapytanie zwraca identyfikatory w kolejności `ServiceGridQuery`
  (także „najczęściej wynajmowane”), drugie same modele. Liczba zapytań jest stała.
- W trybie „Wszystkie aktywne” blok zakładek pokazuje osiem pierwszych niepustych kategorii.
- Kategoria z pustym adresem (nazwa z samych znaków specjalnych) nie ma kafla ani zakładki, a jej produkty mają
  adres jak produkty bez kategorii.
- Wybór kategorii nie jest polem wymaganym: po usunięciu wybranych kategorii stronę nadal da się zapisać, a
  sekcja nie pokazuje się, dopóki ktoś nie wybierze nowych.
- Plakietka na liście sekcji mówi o wybranych kategoriach tylko w trybie „Wybrane”; liczbę dla „Wszystkich”
  pokazuje diagnoza w formularzu bloku, bo nagłówek nie pyta bazy.
- Strona realizacji też korzysta ze wspólnego rozdzielacza i zachowuje swoje kolory cytatu i przycisku.
- Na układzie „Strona główna” pokazują się teraz wszystkie zapisane sekcje, także te, które wcześniej pomijał.

### Podział na PR-y
| PR | Zakres | Zależy od |
|---|---|---|
| 4B-1 | dane i zdjęcie kategorii, `x-category-card`, katalog `/wypozyczalnia`, poprawka nazw ikon | — |
| 4B-2 | biblioteka sekcji, porządek w nazwach, zwinięte sekcje | akceptacja makiety panelu |
| 4B-3 | bloki „Kategorie" i „Produkty w zakładkach", jeden rozdzielacz bloków, przewijanie w bok | 4B-1, 4B-2 |

Każdy PR: testy SQLite i MySQL, code review, security review, runda poprawek, ponowny code review, Chrome.

### Testy
Cena „od" bez ukrytych, zapytań i zera; łańcuch zdjęć, także z produktem ukrytym i innej firmy; stała liczba zapytań; nieznana
ikona; SVG odrzucone przy wgrywaniu; firma bez kategorii; złe parametry bez błędu 500; każda karta biblioteki
dodaje blok z wartościami domyślnymi; podrobiony klucz karty jest ignorowany; stare strony zapisują się bez
zmian; nowe bloki widać we wszystkich układach stron; pary `aria-controls`; dwa bloki zakładek na jednej stronie.

## Poza zakresem
Hierarchia kategorii (podkategorie) — osobna decyzja, wymaga `parent_id` i zmian w imporcie.
Filtry po parametrach technicznych, pamięć podręczna wyników (Faza 9).
