# Faza 9 — Wydajność sekcji ofertowych i pamięć podręczna

**Status:** 🔵 zaplanowana (decyzja właściciela 2026-12-21: pomiar i naprawa w Fazie 9 albo później,
nie teraz). Zależy od Faz 1–2.

## Cel biznesowy

Strona główna firmy z dużym ruchem i historią zamówień ma działać tak samo szybko jak dziś na
pustym tenancie. Sekcje ofertowe nie mogą obciążać wspólnego serwera baz danych przy każdym
wyświetleniu strony.

## Stan dziś (zmierzony w kodzie 2026-12-21)

- Sortowanie „najczęściej zamawiane” (`app/Support/ContentGrid/ServiceGridQuery.php`,
  `joinPopularity`) przy **każdym** wyświetleniu bloku liczy od zera wszystkie zamówienia firmy
  z 90 dni (złączenie `order_items` × `orders`, grupowanie po produkcie) oraz rezerwacje
  terminów. Limit „pokaż 6” nic nie oszczędza — agregat liczy się w całości przed sortowaniem.
- Brak pamięci podręcznej na żadnym poziomie: ani tego agregatu, ani wyników bloku, ani całej
  strony (brak pakietu response cache).
- Ten sam wzorzec (bez cache) mają: zbiorcza dostępność kafelków (`TileAvailability`), wyniki
  bloków siatki w trybie automatycznym, rozwiązywanie wskazań linków przy renderze.
- Bazy firm leżą na wspólnym serwerze MySQL — jedna popularna firma spowalnia pozostałe.
- Na tenancie `firma` koszt jest zerowy (0 zamówień), dlatego testy i przeglądy tego nie złapały.

## Zakres

- **9.1 Pomiar przed zmianą.** Tymczasowy MySQL 8.0 z danymi o realnym kształcie (np. 20 000
  zamówień w 90 dniach, kilkaset produktów, kilka bloków na stronie głównej); czas zapytań
  i liczba zapytań na wyświetlenie strony głównej, kategorii i produktu. Wynik: tabela
  „przed”, cele „po”.
- **9.2 Popularność liczona z góry.** Tabela z gotowym wynikiem per produkt (zamówienia
  i rezerwacje z 90 dni), przeliczana zadaniem w harmonogramie per firma (np. co 15 min)
  i odświeżana w tle po zmianie statusu zamówienia (z opóźnieniem, bez burzy przeliczeń).
  Strona tylko czyta gotowe liczby; widoczność produktów sprawdzana na żywo.
- **9.3 Pamięć podręczna wyników bloków** (identyfikatory produktów, krótki czas życia,
  klucz: firma + kryteria), z ochroną przed jednoczesnym przeliczaniem po wygaśnięciu
  i z niezmiennikiem: wyłączony produkt znika od razu.
- **9.4 Przegląd pozostałych ścieżek bez cache** (dostępność kafelków, menu, wskazania linków)
  według wyników pomiaru — tylko tam, gdzie liczby to uzasadniają.
- **9.5 Pomiar po zmianie** i próg w testach (liczba zapytań na stronę główną).

Zastępuje zadania ClickUp 1.9 (cache popularności) i 1.10 (diagnostyka tylko dla edytowanego
bloku) jako część tej fazy.

## Proces

Jak w każdej fazie: agent przed kodem, testy, code review → security review → ponowne code
review, pomiar w przeglądarce i na tymczasowym MySQL, nigdy na bazie deweloperskiej.
