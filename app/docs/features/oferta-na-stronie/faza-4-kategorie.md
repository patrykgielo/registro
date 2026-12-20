# Faza 4 — Kategorie: zdjęcie, SEO, kafle, rzędy, strona kategorii

**Status:** 🔵 zaplanowana. Zależy od Fazy 1 (resolver zapytań produktowych).

## Cel biznesowy

Kafle kategorii ze zdjęciem i ceną „od" to stała pozycja stron głównych wypożyczalni (pozycja 4
we wszystkich wariantach branżowych benchmarku). Kategoria ma też być stroną, która rankuje
w Google i pozwala klientowi szybko zawęzić wybór.

## Stan dziś (zmierzony)
`rental_categories`: name, slug, description, icon, sort_order, is_active (flat, bez `parent_id`,
bez zdjęcia i pól SEO). `RentalController::showCategory` (:38) listuje jedną kategorię bez filtrów,
sortowania i paginacji; `index` (:20) bierze 6 pierwszych produktów jako „polecane".

## Zakres
- **4.1 Dane kategorii:** `image`, `meta_title`, `meta_description`, `intro` (krótki opis nad
  listą), `body` (treść pod listą — poradnik doboru). Migracja addytywna; formularz kategorii.
- **4.2 Blok „Kategorie":** kafle (zdjęcie, nazwa, liczba produktów, „od X zł / dobę" = MIN po
  produktach `visibleOnSite`, bez `price_on_request`); wybór: wszystkie aktywne / wybrane /
  kolejność ręczna; kolumny 2–6. Sygnał danych: „N kategorii bez zdjęcia".
- **4.3 Blok „Rzędy kategorii":** wybrane kategorie, każda z rzędem N produktów (reużycie
  resolvera z Fazy 1 z kryterium kategorii) i linkiem „Zobacz wszystkie"; wariant z zakładkami.
- **4.4 Strona kategorii:** wyszukiwarka po nazwie, sortowanie (cena, nowość, popularność),
  filtr „dostępne w oddziale", paginacja; meta i JSON-LD `CollectionPage`/`ItemList`;
  wpisy w mapie strony (dodane już w Fazie 0 — tu tylko `lastmod`).
- **4.5 Katalog `/wypozyczalnia`:** kafle kategorii zamiast 6 „polecanych"; wyszukiwarka.

## Testy (minimum)
Cena „od" pomija ukryte i „na zapytanie"; izolacja tenanta; sortowanie i paginacja;
JSON-LD poprawny; blok bez kategorii nie renderuje się.

## Poza zakresem
Hierarchia kategorii (podkategorie) — osobna decyzja, wymaga `parent_id` i zmian w imporcie.
