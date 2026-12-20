# Faza 7 — Rekomendacje (powiązane produkty + historia klienta)

**Status:** 🔵 zaplanowana (dalsza lista). Zależy od Fazy 0.2 (podobne z kategorii jako fallback)
i Fazy 1 (wspólny resolver zapytań produktowych).

## Cel biznesowy

Zwiększyć koszyk: klient wynajmujący zagęszczarkę dostaje propozycję płyty i paliwa, a stały
klient — sprzęt, którego zwykle potrzebuje w tym sezonie. Dwa podejścia działają jednocześnie,
z jasną kolejnością pierwszeństwa.

## Stan dziś (zmierzony na `develop` @ 1554ca4)

- Brak relacji powiązań/akcesoriów/zestawów na `Service`.
- „Podobne" w `ServiceController.php:89-99` (po typie; Faza 0.2 przestawia na kategorię).
- Historia: `orders.user_id` → `order_items.service_id` (indeks) → `services.rental_category_id`;
  statusy `OrderStatusStateMachine.php:32-60`. Starsze ścieżki: `rentals.customer_id`,
  `appointments.customer_id`. `order_items` nie ma `organization_id` — zakres przez `orders`.
- Koszyk: `CartController::show` :26, `resources/views/cart/show.blade.php` (sidebar od :219).

## 7a. Powiązane produkty ustawiane ręcznie

- Pivot `service_related` (organization_id, service_id, related_service_id, kind:
  `accessory`|`alternative`, sort). Unikalność pary; brak relacji do samego siebie; walidacja,
  że oba produkty należą do tej samej organizacji.
- Formularz produktu: zakładka/sekcja „Powiązane" — wybór z miniaturą i ceną, kolejność.
  Opcja „pokaż też odwrotnie" (symetria) jako decyzja projektowa.
- Wyświetlanie: strona produktu („Przyda się też"), koszyk (dla pozycji w koszyku, bez
  duplikatów i bez produktów już w koszyku), opcjonalnie blok CMS „Powiązane".
- Dodanie do koszyka jednym kliknięciem z tymi samymi datami co produkt główny
  (przez istniejący `CartService::addItem` — **lock dostępności bez zmian**, patrz
  `.claude/rules/rental-availability.md`).

## 7b. Podpowiedzi z historii zalogowanego klienta

- Źródło 1 — **współwystępowanie kategorii** (item-to-item, na poziomie kategorii, nie
  produktów — przy małych katalogach dane produktowe są za rzadkie): dla kategorii C zlicz
  kategorie zamawiane w tych samych zamówieniach lub przez tych samych klientów w oknie
  ±30 dni; tabela pomocnicza `category_affinities` przeliczana komendą w harmonogramie
  (per organizacja), nie w żądaniu.
- Źródło 2 — **sezonowość klienta**: kategorie, które klient zamawiał w tym samym miesiącu
  w poprzednich latach.
- Wynik: produkty z kategorii o najwyższym wyniku, `visibleOnSite`, dostępne, z wykluczeniem
  już posiadanych w koszyku i wynajętych w ostatnich N dniach.
- Miejsca: koszyk, strona produktu (pod 7a), sekcja na koncie klienta, opcjonalnie tryb
  „Dla Ciebie" w bloku produktów (Faza 1) — tylko dla zalogowanych, bez cache stron.
- Prywatność: dane wyłącznie wewnątrz organizacji; brak profilowania między tenantami;
  wpis w polityce prywatności tenanta o rekomendacjach na podstawie historii zamówień
  (do potwierdzenia z prawnikiem — profilowanie RODO art. 22 nie zachodzi, bo brak skutków
  prawnych, ale obowiązek informacyjny tak).

## Kolejność pierwszeństwa
1. Ręczne powiązania (7a) → 2. historia klienta (7b, zalogowany) → 3. współwystępowanie
kategorii (7b, anonimowo) → 4. podobne z tej samej kategorii (Faza 0.2).

## Sygnały danych w panelu
Na liście produktów: liczba produktów bez powiązań; w raporcie rekomendacji: liczba zamówień
w oknie (poniżej progu np. 20 zamówień 7b jest wyłączone i panel to mówi).

## Testy (minimum)
Izolacja tenanta pivotu i tabeli afinicji; brak powiązania z samym sobą; kolejność
pierwszeństwa; wykluczenie produktów z koszyka; anonimowy użytkownik nie dostaje 7b-źródła 2.

## Poza zakresem
Zestawy z ceną pakietową (Faza 8), uczenie maszynowe.
