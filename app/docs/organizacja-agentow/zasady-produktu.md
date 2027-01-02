# Zasady produktu

Decyzje właściciela, które obowiązują w każdym zadaniu. Agent nie ma jak o nie zapytać, a nie
wynikają z kodu, dlatego są tutaj. Każdy agent, który zmienia to, co widzi klient wypożyczalni
albo jej pracownik, czyta ten plik przed pracą.

Dla kogo jest produkt: dla wypożyczalni sprzętu. To małe firmy, które chcą obsłużyć
klienta, a nie konfigurować system. Ich klient chce szybko sprawdzić, czy sprzęt jest dostępny, ile kosztuje i gdzie
go odebrać. Pracownik wypożyczalni nie ma czasu na konfigurowanie ani pisanie tekstów.

## Zasady

| # | Zasada | Co z niej wynika | Skąd |
|---|---|---|---|
| 1 | **Cennik należy do firmy.** | System liczy dokładnie to, co firma wpisała. Żadnych reguł, przełączników ani ostrzeżeń, które poprawiają albo ograniczają stawki, także gdy krótszy wynajem wychodzi drożej niż dłuższy. Błędem jest tylko suma inna niż wynika ze stawek, zła etykieta albo brak ceny policzony jako 0 zł. | 29.12.2026 |
| 2 | **Najpierw: kto dostarczy treść.** | Funkcja, która jest pusta, dopóki firma nie napisze tekstów, nie powstaje. Pierwszeństwo mają dane, które system już ma (katalog, zamówienia, stany), i treści tworzone przez klientów. Pytanie o źródło treści pada przed makietą. | 29.12.2026, po rezygnacji z pytań i odpowiedzi na stronie produktu |
| 3 | **Nic nie może zginąć.** | Zmiana formularza albo sposobu zapisu nie gubi żadnego pola, wartości ani klucza. Zapis bez zmian nie zmienia danych. Dowodem jest test, nie zapewnienie. | 20.11.2026, przebudowa formularza produktu |
| 4 | **Decyzja należy do firmy, nie do nas.** | To, co zależy od gustu albo sposobu pracy firmy (np. kolor paska kontaktu), jest ustawieniem w jej panelu z rozsądną wartością domyślną, a nie stałą w kodzie. | 28.12.2026 |
| 5 | **Panel jest zwarty.** | Widoki w panelu: małe odstępy, jedna linia na wiersz danych, bez elementów, które nic nie robią (np. przeciąganie dni tygodnia). Czytelność ma pierwszeństwo przed ozdobą. | 21.11.2026 i 29.12.2026 |
| 6 | **Nowy wygląd najpierw na makiecie.** | Nowy element interfejsu powstaje dopiero po akceptacji makiety albo wskazaniu wzoru. Przed PR-em właściciel ogląda zrzuty. Ruch jest płynny i nie blokuje przewijania. | 22.12.2026 i 29.12.2026 |
| 7 | **Panel po polsku, witryna po polsku i angielsku.** | Teksty dla klienta zawsze w obu językach. Panel administracyjny zostaje po polsku. | wymaganie właściciela, `.claude/rules/localisation.md` |
| 8 | **Cena 0 oznacza brak ceny.** | Produkt bez ceny nie jest darmowy: nie trafia z ceną do danych dla wyszukiwarek i nie da się go zamówić za 0 zł. | 22.11.2026 |
| 9 | **Każda firma ma własną bazę.** | Także na wspólnym serwerze. Wspólna baza istnieje tylko w środowisku testowym. Kod nie może zakładać, że dane dwóch firm leżą obok siebie, ani że nie leżą. | ustalenie architektury |
| 10 | **Ograniczenie opisujemy jako krok.** | W dokumentacji dla użytkownika (`docs/business/`) nie ma usterek ani braków. Jest to, co użytkownik ma zrobić. | `CLAUDE.md` |
| 11 | **Pełny proces dla każdej zmiany.** | Nie ma „szybkich poprawek". Każda zmiana kodu ma zgłoszenie, testy, przeglądy i dokumentację. | 7.11.2026, [progi ryzyka](progi-ryzyka.md) |
| 12 | **Statystyka tylko zbiera i informuje.** | Zliczanie zachowań klientów nie zmienia działania koszyka, zamówienia ani niczego innego, co widzi klient. | 31.12.2026, koszyk znikał, bo liczyła go statystyka |
| 13 | **Nic nie znika klientowi bez słowa.** | Gdy wybranego sprzętu nie można już zamówić, pozycja zostaje z jasną informacją, a klient sam ją usuwa przed następnym krokiem. Zmianę ceny też pokazujemy. | 31.12.2026, nowy koszyk |
| 14 | **Mail do klienta jest grzecznościowy.** | Po polsku piszemy bezosobowo („prosimy o…”, „zapraszamy”): nigdy na „Ty”, nigdy „Państwo” do jednej osoby (wolno do firmy i w powitaniu, gdy nie znamy nazwiska) i nigdy o kliencie w trzeciej osobie. Mail do wypożyczalni mówi o kliencie w trzeciej osobie. | 2.01.2027, po lekturze maili o zamówieniu |

## Jak ta lista rośnie

- **Koordynator** dopisuje zasadę w tej samej turze, w której właściciel podjął decyzję
  o ogólnym znaczeniu. Decyzja dotycząca jednej funkcji idzie do dokumentacji tej funkcji.
- **Agent**, który w trakcie pracy trafił na pytanie produktowe bez odpowiedzi (np. „czy klient
  może przedłużyć wynajem, który już się skończył?"), wpisuje je w punkcie 6
  [raportu](raport-wykonania.md). Nie rozstrzyga go sam.
- **Agent**, który dowiedział się czegoś o tym, jak pracują wypożyczalnie (z treści zgłoszenia,
  z danych, z zachowania funkcji), zapisuje to w swojej pamięci jako fakt biznesowy. Koordynator
  przenosi tutaj to, co dotyczy więcej niż jednego obszaru.
- Zasada, która przestała obowiązywać, znika stąd razem z datą i powodem w opisie zmiany.

Czego tu nie ma: strategii sprzedaży, cen produktu, planów marketingowych. Repozytorium jest
publiczne.
