# Faza 8 — Promocje z ceną, kody rabatowe, przykładowy koszt, strony zbiorcze

**Status:** 🔵 zaplanowana — **przed specyfikacją obowiązkowa osobna analiza** (rozdział „Zakres analizy przed implementacją”). Zależy od Fazy 1 (pivot promocja ↔ produkty).

## Cel biznesowy

Promocja ma obniżać cenę, a nie tylko być artykułem. Kody rabatowe pozwalają prowadzić kampanie
(mailing, social, ulotki) i mierzyć ich skuteczność.

## Stan dziś (zmierzony)
`promotions`: title, slug, body, content, valid_from, valid_until, active (CMS); po Fazie 1 —
lista produktów. `orders.discount_amount` istnieje, ale `CartService.php:524` zawsze zapisuje 0.
Brak kuponów, ceny promocyjnej, historii cen.

## Zakres
- **8.1 Rabat w promocji:** typ (procent/kwota), wartość, zakres (produkty z pivotu Fazy 1
  i/lub kategorie), okres; jedna cena wynikowa liczona w jednym miejscu (serwis cenowy),
  używana przez kartę, stronę produktu, koszyk, zamówienie i `RentalAvailabilityService::calculatePricing`.
- **8.2 Omnibus:** tabela historii cen (`service_price_history`: produkt, pole ceny, wartość,
  od kiedy); przy obniżce pokazanie najniższej ceny z 30 dni przed obniżką. **Do potwierdzenia
  z prawnikiem**, czy i jak dyrektywa dotyczy stawek najmu.
- **8.3 Kody rabatowe:** model `Coupon` (kod, typ, wartość, min. wartość, limit użyć, per klient,
  okres, zakres); pole w koszyku; zapis w `orders.discount_amount` + powiązanie kodu; blokada
  podwójnego użycia w transakcji (ten sam wzorzec locka co dostępność).
- **8.4 Przykładowy koszt** na stronie produktu („3 dni = X zł + kaucja Y zł") z istniejących
  stawek (doba, tydzień, stawka od N dni).
- **8.5 Strony zbiorcze** promocji i aktualności; strony miejskie oddział × kategoria dla sieci.
- **8.6 Newsletter** (zgoda, double opt-in, eksport/integracja) — na końcu.

## Zakres analizy przed implementacją (obowiązkowy)

> Decyzja właściciela 2026-12-21: mechanizm cenowy promocji **zostaje w Fazie 8** i nie startuje
> bez osobnego researchu, analizy architektury oraz potrzeb biznesowych i marketingowych.
> To największe zadanie planu: dotyka wyceny, koszyka, zamówień, przedłużeń, faktur i prawa.
> Ten rozdział jest listą pytań, na które analiza MUSI odpowiedzieć, zanim powstanie specyfikacja.
> Wynik analizy: dokument decyzji (ADR) + specyfikacja podfaz 8a…8n z bramkami akceptacji.

### A. Cele biznesowe i marketingowe

1. Jakie kampanie realnie prowadzą wypożyczalnie i firmy usługowe? Sezonowe (zima: nagrzewnice,
   wiosna: ogród), wyprzedaż przestojów, „pierwsze wypożyczenie”, długi najem, B2B/firmy,
   stały klient, polecenia, zestawy. Które z nich wchodzą w pierwszą wersję?
2. Jak właściciel mierzy skuteczność kampanii (przychód, liczba zamówień, wykorzystanie sprzętu,
   nowi klienci)? Jakie raporty są potrzebne od pierwszego dnia?
3. Kto steruje promocjami: właściciel, pracownik oddziału, sieć centralnie? Uprawnienia per rola.
4. Czy promocja ma służyć zapełnianiu przestojów (sterowanie popytem), a nie tylko obniżce?

### B. Model reguł cenowych

1. Typy rabatu: procent, kwota, cena stała, darmowa doba (np. 3+1), rabat progowy za długość najmu,
   rabat od wartości koszyka, cena pakietowa zestawu.
2. Zakres: produkt, kategoria, oddział, kanał (strona / panel), segment klienta (firma, osoba,
   stały klient), pierwszy zakup.
3. Warunki: daty i godziny, dni tygodnia, minimalna i maksymalna długość najmu, minimalna wartość
   lub liczba sztuk, termin realizacji (np. odbiór w weekend).
4. Relacja do obecnych stawek: doba, tydzień, stawka „od N dni”, kaucja (rabat NIE dotyczy kaucji?),
   netto/brutto i VAT, „cena na zapytanie” (wykluczona?).
5. Czy rabat na usługę terminową działa tak samo jak na wynajem przedmiotu?

### C. Zastosowanie ceny — wszystkie miejsca, w których cena jest widoczna lub liczona

Kafelek (cena „od”), strona produktu, kalkulator w kalendarzu, koszyk, checkout, zamówienie
(snapshot), panel zamówień, protokół wydania, faktura, maile, przedłużenie wynajmu, zwrot i korekta,
eksport, API, JSON-LD (Offer, priceValidUntil). Dla każdego: skąd bierze cenę dziś i skąd po zmianie.
Dziś cena liczy się m.in. w `RentalAvailabilityService::calculatePricing` i `CartService` —
inwentaryzacja wszystkich miejsc to pierwszy krok analizy architektury.

### D. Przeliczanie koszyka i zamówienia

1. Kiedy cena się „zamraża”: przy dodaniu do koszyka, przy checkout, przy płatności?
2. Co, gdy promocja kończy się albo zmienia, gdy produkt leży w koszyku (komunikat, przeliczenie)?
3. Przedłużenie wynajmu po końcu promocji: stara czy nowa cena za dodatkowe dni?
4. Anulowanie, zwrot środków, częściowy zwrot sprzętu: jak rozliczyć rabat (rozkład rabatu
   koszykowego na pozycje, zaokrąglenia groszowe)?
5. Wpływ na płatności (P24), rozliczenie przy odbiorze, kaucję.

### E. Kolizje reguł

1. Kilka promocji na jeden produkt: priorytet sprzedawcy, „najlepsza dla klienta”, łączenie
   (stackable) czy wykluczanie.
2. Promocja + stawka długoterminowa + kod rabatowy: kolejność naliczania i limity.
3. Maksymalny łączny rabat, cena minimalna (nigdy poniżej X), ochrona przed ceną 0 zł.
4. Jak panel pokazuje kolizję właścicielowi PRZED zapisem (symulacja).

### F. Wykluczenia

Produkty i kategorie wyłączone z promocji, kaucja, transport i usługi dodatkowe, produkty
„cena na zapytanie”, zamówienia B2B z indywidualną umową, pozycje już przecenione, oddziały.

### G. Kody rabatowe

Generowanie (pojedyncze, masowe, unikalne), limity (globalny, per klient, per zamówienie),
ważność, kanały, współbieżność (wyścig o ostatnie użycie — ten sam wzorzec locka co dostępność,
reguła `rental-availability.md`), ochrona przed zgadywaniem kodów (rate limit), raporty użycia.

### H. Prawo i zgodność

1. Dyrektywa Omnibus / ustawa o informowaniu o cenach: czy obowiązek „najniższej ceny z 30 dni”
   dotyczy stawek najmu i usług? Jak liczyć przy stawkach dobowych i tygodniowych? (prawnik)
2. UOKiK: fałszywe przeceny, presja czasu (liczniki), regulamin promocji, informacja o warunkach.
3. VAT i faktury z rabatem, korekty.
4. RODO przy segmentacji klientów i promocjach „dla Ciebie”.

### I. Architektura

1. Jedno źródło prawdy o cenie (silnik wyceny) zamiast liczenia w wielu miejscach.
2. Wersjonowanie reguł i historia cen (`service_price_history`) — także pod Omnibus i audyt.
3. Snapshot ceny i zastosowanych reguł w `order_items` (dziś `orders.discount_amount` istnieje,
   ale `CartService` zapisuje 0).
4. Wydajność: cena na kafelkach liczona dla wielu produktów naraz, cache z unieważnianiem
   (lekcja z sortowania „najczęściej zamawiane”: nic per wyświetlenie bez pomiaru).
5. Wielotenantowość (osobne bazy), oddziały (cena per oddział?), analityka zdarzeń.
6. Przełącznik funkcji (feature flag) i wdrażanie stopniowe na UAT.

### J. UX panelu

Kreator promocji krok po kroku, podgląd efektu („klient zapłaci…”), symulacja koszyka, kalendarz
kampanii, ostrzeżenia o kolizjach, raport skuteczności, kopiowanie kampanii, wzorce z researchu.

### K. UX klienta

Cena przekreślona i procent, znaczek „Promocja”, informacja o najniższej cenie z 30 dni, czas
trwania promocji bez sztucznej presji, pole kodu w koszyku i komunikaty błędów, przeliczenie
przy zmianie dat najmu.

### L. Research zewnętrzny

Shopify (automatic discounts, discount combinations), WooCommerce, PrestaShop (reguły katalogu
i koszyka), Magento/Adobe Commerce (catalog vs cart price rules), systemy wypożyczalni (Booqable,
Rentle, Rentman, Twice) — zwłaszcza rabaty za długość najmu i promocje sezonowe; benchmark
konkurencji z `astro-figma-prototype` (jak polskie wypożyczalnie komunikują promocje).

### M. Istniejące dane

Obecne promocje to strony CMS z datami, a od Fazy 1 także z listą produktów
(`promotion_service`). Analiza decyduje, czy promocja-strona i reguła cenowa to jeden byt,
czy dwa powiązane (kampania marketingowa ↔ reguła cenowa), i jak zmigrować dane.

### N. Plan dostarczenia

Podział na podfazy z bramkami akceptacji właściciela (np. 8a silnik wyceny bez zmian zachowania,
8b rabat w promocji, 8c Omnibus, 8d kody, 8e raporty), testy charakteryzujące obecnych cen przed
zmianą, testy współbieżności dla kodów, osobna seria sesji — zadanie liczone w milionach tokenów,
nie do zrobienia „przy okazji”.

## Testy (minimum)
Jedna cena wynikowa identyczna na karcie, w koszyku i w zamówieniu; rabat poza okresem nie działa;
kod po limicie odrzucony; równoległe użycie kodu o limicie 1 — tylko jedno zamówienie (test
współbieżności); najniższa cena z 30 dni poprawna przy kilku zmianach.

## Poza zakresem
Programy lojalnościowe, ceny dynamiczne.
