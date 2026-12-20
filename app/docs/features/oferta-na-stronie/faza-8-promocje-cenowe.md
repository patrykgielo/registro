# Faza 8 — Promocje z ceną, kody rabatowe, przykładowy koszt, strony zbiorcze

**Status:** 🔵 zaplanowana. Zależy od Fazy 1 (pivot promocja ↔ produkty).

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

## Testy (minimum)
Jedna cena wynikowa identyczna na karcie, w koszyku i w zamówieniu; rabat poza okresem nie działa;
kod po limicie odrzucony; równoległe użycie kodu o limicie 1 — tylko jedno zamówienie (test
współbieżności); najniższa cena z 30 dni poprawna przy kilku zmianach.

## Poza zakresem
Programy lojalnościowe, ceny dynamiczne.
