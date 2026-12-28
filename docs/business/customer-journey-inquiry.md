# Ścieżka klienta — Zapytanie ofertowe

**Dla klientów:** niektóre produkty nie mają publicznej ceny. Zamiast rezerwacji klient widzi przycisk
„Zapytaj o cenę” i wysyła krótki formularz.

**Dla właściciela:** każde zapytanie zapisuje się w panelu, w pozycji „Zapytania”, a na e-mail przychodzi
o nim wiadomość. Odpisujesz klientowi ze swojej poczty. Na tej ścieżce nie ma automatycznej wyceny ani płatności.

Przycisk pojawia się przy sprzęcie z włączoną opcją „Cena do potwierdzenia”.

## Przebieg

```mermaid
flowchart TD
    A["Strona produktu"] --> B{Cena do potwierdzenia?}
    B -- Nie --> C["Zwykła rezerwacja — patrz\nŚcieżka klienta: Wypożyczenie"]
    B -- Tak --> D["Cena i kalendarz ukryte,\nwidać przycisk „Zapytaj o cenę”"]
    D --> E["Klient wypełnia formularz"]
    E --> F["Zapytanie zapisuje się w panelu"]
    F --> G["Wiadomość e-mail do firmy"]
    E --> H["Klient widzi potwierdzenie"]
```

## Co klient podaje

Imię i nazwisko oraz e-mail (wymagane), telefon, termin od–do i wiadomość (nieobowiązkowe). Przy formularzu jest
krótka informacja o danych z linkiem do polityki prywatności. Link pojawia się, gdy wskażesz stronę z polityką
w ustawieniach stron.

Gdy klient jest zalogowany albo ma wybrany oddział, zapytanie to pamięta.

## Jak obsłużyć zapytanie

1. Otwórz „Zapytania”. Liczba przy pozycji w menu to nowe zapytania. Zakładki „Nowe”, „W toku” i „Zamknięte”
   porządkują listę, a kolumna „Czeka” pokazuje, jak długo otwarte zapytanie już czeka. Po dobie się wyróżnia.
2. Wejdź w zapytanie i użyj „Odpowiedz e-mailem” — otworzy się Twoja poczta z adresem i tematem.
3. Ustaw status „W toku” albo „Zamknięte”.
4. W „Notatce wewnętrznej” zapisz ustalenia. Widzi ją tylko Twój zespół.

„Czas do pierwszej zmiany statusu” mówi, po jakim czasie ktoś zajął się zapytaniem.

Zapytania widzą osoby z uprawnieniem do ich obsługi: domyślnie właściciel i administratorzy.

## Co ustawić

W ustawieniach, w zakładce „Checkout”, sekcja „Zapytania klientów”:

- **E-mail dla zapytań** — tu przychodzą wiadomości. Gdy pole jest puste, używany jest adres nadawcy z ustawień
  e-mail. Adres typu „noreply” się nie liczy: lista zapytań przypomni wtedy, żeby ustawić właściwy. W odpowiedzi
  na wiadomość od razu piszesz do klienta. Przy bardzo dużej liczbie zapytań (ponad 20 na godzinę) kolejne
  wiadomości nie są wysyłane, więc wtedy zajrzyj do listy: są na niej wszystkie zapytania.
- **Usuwaj zamknięte zapytania po** — domyślnie 12 miesięcy od zamknięcia, od 1 do 36. Zapytania otwarte zostają.

## Dane klientów

Zapytania trafiają do pliku z danymi, który klient pobiera ze swojego konta, i znikają razem z usunięciem konta.
Pojedyncze zapytanie możesz też usunąć ręcznie z jego widoku.
