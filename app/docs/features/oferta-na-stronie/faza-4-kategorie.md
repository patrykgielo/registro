# Faza 4 — Kategorie: strona kategorii, SEO, kafle, rzędy

**Status:** 🟡 w toku od 2026-12-26. Podzielona na dwa PR-y:

- **4A — strona kategorii i jej treść** (4.1 bez zdjęcia, 4.4): nie zależy od wyglądu kafli.
- **4B — zdjęcie, kafle, rzędy, katalog** (4.1 zdjęcie, 4.2, 4.3, 4.5): po wyborze wyglądu przez właściciela.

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
- **Produkty bez ceny i „na zapytanie"** są na końcu przy obu sortowaniach po cenie.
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

## 4B — zakres (po wyborze wyglądu)
- **Zdjęcie kategorii**; gdy go nie ma, kafel bierze zdjęcie pierwszego produktu, dalej ikonę.
- **4.2 Blok „Kategorie":** kafle (zdjęcie, nazwa, liczba produktów, „od X zł / dobę" = MIN po
  produktach `visibleOnSite`, bez `price_on_request` i ceny 0); wybór: wszystkie aktywne / wybrane /
  kolejność ręczna; kolumny 2–6. Sygnał danych: „N kategorii bez zdjęcia".
- **4.3 Blok „Rzędy kategorii":** wybrane kategorie, każda z rzędem N produktów (reużycie
  resolvera z Fazy 1 z kryterium kategorii) i linkiem „Zobacz wszystkie"; wariant z zakładkami.
- **4.5 Katalog `/wypozyczalnia`:** kafle kategorii zamiast 6 „polecanych"; wyszukiwarka w całym katalogu.

Testy: cena „od" pomija ukryte, „na zapytanie" i zero; izolacja firm; blok bez kategorii nie renderuje się.

## Poza zakresem
Hierarchia kategorii (podkategorie) — osobna decyzja, wymaga `parent_id` i zmian w imporcie.
Filtry po parametrach technicznych, FAQ kategorii (Faza 6), pamięć podręczna wyników (Faza 9).
