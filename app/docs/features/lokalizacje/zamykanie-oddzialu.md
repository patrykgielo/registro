# Zamykanie oddziału

Panel nie usuwa oddziału. Administrator (`admin`, `super-admin`) zamyka go na stronie
`/admin/locations/{slug}/close`; `locations.closed_at` przechowuje datę. Historia zamówień
i wypożyczeń nadal wskazuje oddział, a pomyłkę cofa „Otwórz ponownie”.

Na stronę prowadzi akcja wiersza na liście lokalizacji i sekcja na samym dole edycji oddziału.
„Otwórz ponownie” (`ReopenBranchAction`) ma w trzech miejscach to samo okno i powiadomienie.
Po zamknięciu strona wraca na listę.

## Kolejność na stronie

1. **Wstrzymanie:** `is_active = false`. Ostatni aktywny i główny oddział nie przechodzą dalej.
2. **Niezakończone sprawy:** zamówienia w statusach `TenantObligationService::IN_FLIGHT_ORDER_STATUSES`
   (po `orders.pickup_location_id` albo `order_items.location_id`) i wypożyczenia w
   `openRentalStatuses()`. Dopóki są, sprzętu nie można ruszyć. Zamówienia bez oddziału są liczone
   osobno i nie blokują.
3. **Sprzęt:** każdy produkt w całości do jednego oddziału albo „Wycofaj z firmy” (egzemplarze dostają
   status „Wycofany”, wpisana liczba 0, nic nie jest kasowane). Egzemplarze wycofane wcześniej nie
   wymagają decyzji.
4. **Zamknięcie:** warunki z punktów 1-3 sprawdzane ponownie pod blokadą.

Reguły są w `app/Actions/Inventory/` (`CloseBranch`, `MoveBranchEquipment`, `BranchOpenMatters`,
`BranchEquipment`), nie tylko na ekranie.

## Po zamknięciu

| Miejsce | Zachowanie |
|---|---|
| Lista lokalizacji | ukryty; filtr „Zamknięte” |
| Wybór oddziału w egzemplarzach i wypożyczeniach, „Stany magazynowe”, import, witryna | niewidoczny |
| Filtry i kolumny zamówień i wypożyczeń | dopisek „(zamknięty)” |
| Edycja egzemplarza, który został w tym oddziale (wycofany) | oddział z dopiskiem „(zamknięty)”; wycofanie i notatki działają, przywrócenie nie |
| Włączenie, „Ustaw jako główną” | odmowa do czasu „Otwórz ponownie” |
| Egzemplarz, ilość > 0, wypożyczenie do tego oddziału | odmowa (`ClosedBranchGuard`) |

## Transakcje i blokady

- Przeniesienie produktu to jedna transakcja: blokada usługi, potem odczyt obu oddziałów pod blokadą
  współdzieloną i ponowne sprawdzenie, potem wiersze stanów i egzemplarze. Powtórzone kliknięcie nie ma
  już czego przenieść.
- „Przenieś wszystko” to pętla takich transakcji; przerwaną można dokończyć.
- Zamknięcie blokuje tylko wiersz oddziału, jako pierwszą instrukcję, i dopiero potem liczy.
- Egzemplarze przenoszone są przez model, więc zostaje historia zmian. Przy setkach sztuk jednego
  produktu trwa to odpowiednio dłużej.
- Każdy zapis egzemplarza zmieniający stan, także wycofanie w formularzu, blokuje najpierw usługę.

Szczegóły i pułapki: `.claude/rules/rental-availability.md`, Zasady 11 i 12.

## Testy

`tests/Feature/Organizations/CloseBranchTest.php`, `MoveBranchEquipmentTest.php`,
`tests/Feature/Filament/CloseLocationPageTest.php`, `tests/Feature/Security/CloseBranchLivewireReplayTest.php`,
`tests/Concurrency/CloseBranchRaceTest.php` (MySQL, poza CI).
