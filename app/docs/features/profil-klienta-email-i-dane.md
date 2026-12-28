# Profil klienta: zmiana e-maila i pobieranie danych

**Status:** ✅ na UAT od `v0.13.0-rc45` (2026-12-28), PR [#352](https://github.com/patrykgielo/registro/pull/352).

Dotyczy `/moje-konto/dane-osobowe` i `/moje-konto/bezpieczenstwo`. Jedna paczka, jeden PR.

## Co było nie tak

| # | Objaw | Przyczyna |
|---|---|---|
| 1 | „Zmień email” w danych osobowych nic nie robi | przycisk ustawia `#security`, relikt zakładek; zakładki są osobnymi stronami |
| 2 | „Pobierz moje dane (JSON)” nic nie robi | wywołuje `openDataExportModal()`, której nie ma w kodzie |
| 3 | Pobranie zwykle kończyłoby się błędem 429 | `throttle:1,1440` bez prefiksu: dla zalogowanego klucz to sam identyfikator użytkownika, wspólny z każdą trasą `throttle:N,M` bez prefiksu. Jedna obejrzana strona katalogu zużywa limit |
| 4 | Po udanym pobraniu sklep mógłby przestać działać na dobę | ten sam wspólny licznik dostaje wtedy okno 24 h, a katalog ma limit 60 |
| 5 | Plik byłby niepełny | `DataExportService` czyta pola, których nie ma (`street`, `brand`, `license_plate`, `total_price`, `consented_at`), relację `appointments`, której nie ma, i pomija zamówienia oraz dane firmy |
| 6 | Trzy różne limity w trzech miejscach | strona: 3 na godzinę, okno: raz na dobę, trasa: 1 na dobę |
| 7 | E-mail po pobraniu mówi o linku ważnym 24 h | takiego linku nie ma; plik pobiera się od razu |
| 8 | Złe hasło w oknie zmiany e-maila lub usunięcia konta: strona wraca bez wyjaśnienia | błędy trafiają do wspólnego worka; komunikat o haśle ląduje pod „Nowe hasło”, komunikat o adresie nigdzie |
| 9 | Zgłoszonej zmiany e-maila nie da się anulować | `cancelEmailChange()` nie ma trasy, a link „anuluj” z wiadomości prowadzi do strony bez takiego przycisku |
| 10 | Potwierdzenie zmiany na adres zajęty w międzyczasie daje błąd 500 | brak ponownego sprawdzenia przy potwierdzeniu |
| 11 | Samo wysłanie formularza zmiany e-maila kończyło się błędem 500 | `ProfileService` wołał `EmailService::send()`, której nie ma; oczekujący adres zostawał w bazie bez wiadomości |
| 12 | Strona zaczyna się od HTML okien, przed `<!DOCTYPE html>` | `@include` poza `@section` w widoku z `@extends` |

## Decyzje

1. **„Zmień email” to zwykły link** do strony Bezpieczeństwo, do sekcji zmiany adresu. Działa bez JavaScriptu.
2. **Pobranie to zwykły link do pliku, bez okna.** Okno powtarzało treść sekcji, w której stoi przycisk, i było źródłem
   sprzecznych informacji. Widok okna znika razem z jego kluczami tłumaczeń.
3. **Limit: 3 pobrania na godzinę**, tak jak strona już obiecuje, z własnym licznikiem (nazwany limiter). Po przekroczeniu
   klient wraca na stronę Bezpieczeństwo z komunikatem, nie na goły błąd 429.
4. **Zakres pliku** to dane klienta w wypożyczalni, w której je pobiera: dane konta i firmy, adres do faktury, adresy, pojazdy,
   rezerwacje, wypożyczenia wpisane przez obsługę, zamówienia z pozycjami i płatnościami, zgody z datą i adresem IP. Bez tokenów,
   haseł, identyfikatorów technicznych bramki płatności i map, nazwisk pracowników i notatek wewnętrznych wypożyczalni. Pełna
   lista wyłączeń stoi w opisie klasy `DataExportService`. Test działa z `preventAccessingMissingAttributes()`, więc odczyt
   nieistniejącej kolumny go wywróci.
5. **Lista „Eksport zawiera” mówi to, co jest w pliku.** Pozycja „Historia aktywności konta” znika, bo takich danych tam nie ma;
   dochodzą zamówienia.
6. **Każdy formularz strony ma własny worek błędów.** Po błędzie okno otwiera się samo i pokazuje komunikat przy polu. Wpisany
   nowy adres zostaje, hasło nie.
7. **Zmianę e-maila można anulować** przyciskiem obok informacji o oczekującej zmianie. Link z wiadomości do starego adresu
   prowadzi do tego miejsca.
8. **Adres zajęty w międzyczasie** daje zwykły komunikat o nieważnym linku, bez zdradzania, że adres należy do kogoś innego.

9. **Limity, skoro zmiana e-maila naprawdę wysyła wiadomości.** `profile-email-change`: 3 wiadomości na godzinę na konto i tyle
   samo na adres docelowy, 20 na adres IP. `profile-password-check`: 10 nieudanych sprawdzeń obecnego hasła na 15 minut, wspólnie
   dla zmiany e-maila, hasła i usunięcia konta. Liczą się tylko wysłane wiadomości, nieudane hasła i udane pobrania.
10. **Imię w wiadomości na nowy adres jest czyszczone** do liter, spacji, apostrofu i łącznika. Adres wybiera nadawca, więc imię
    z linkiem zamieniałoby naszą pocztę w narzędzie do phishingu.
11. **Zmiana lub reset hasła anuluje oczekującą zmianę e-maila** i unieważnia „zapamiętaj mnie”. Inaczej ktoś, kto znał stare hasło,
    dokończyłby przejęcie konta linkiem z własnej skrzynki. Dotyczy zmiany w profilu, resetu i pierwszego ustawienia hasła; hasło
    ustawione w panelu jeszcze tego nie robi (zadanie o innych sesjach).
12. **Pobranie nie wymaga ponownego hasła.** Te same dane klient widzi w profilu po zalogowaniu. Zabezpieczeniem są limit, wpis
    w dzienniku audytu i e-mail do klienta.
13. **Wniosek z art. 15 RODO** (cele, odbiorcy, okresy przechowywania, historia wiadomości) wypożyczalnia nadal obsługuje ręcznie.
    Plik realizuje art. 20.

## Pułapki dla programisty

- `EmailService` pomija wiadomość o tym samym szablonie, odbiorcy i metadanych. Wiadomość, którą klient może wywołać ponownie,
  musi mieć w metadanych coś, co ją odróżnia.
- Zgody i dane konta są na użytkownika, nie na firmę. Na stacku współdzielonym pojawią się w pliku każdej wypożyczalni, w której
  klient ma konto. Zamówienia, adresy i rezerwacje są tylko z bieżącej.

## Poza zakresem

Osobne zadania: usuwanie konta (błąd 500 przy wysłaniu, które dane znikają, link anulowania z wiadomości), wspólny licznik
`throttle` na pozostałych trasach publicznych i kończenie innych sesji po zmianie hasła.

## Gotowe, gdy

- oba przyciski działają kliknięte w przeglądarce, a plik się pobiera i zawiera zamówienia,
- pobranie działa po obejrzeniu wielu stron katalogu, a katalog działa po pobraniu,
- złe hasło daje widoczny komunikat w tym samym oknie,
- strona Bezpieczeństwo zaczyna się od `<!DOCTYPE html>`.
