# Ścieżka klienta — Zapytanie ofertowe

**Dla klientów:** klient może napisać do firmy bez zakładania konta: przy konkretnym produkcie albo z bloku
„Zapytaj o sprzęt” na dowolnej stronie.

**Dla właściciela:** każde zapytanie zapisuje się w panelu, w pozycji „Zapytania”, a na e-mail przychodzi
o nim wiadomość. Odpisujesz klientowi ze swojej poczty. Na tej ścieżce nie ma automatycznej wyceny ani płatności.

## Skąd klient wysyła zapytanie

| Miejsce | Co widzi klient | Wiadomość |
|---|---|---|
| Produkt z opcją „Cena do potwierdzenia” | przycisk „Zapytaj o cenę” zamiast ceny i rezerwacji | nieobowiązkowa |
| Produkt z ceną | mały link „Masz pytanie? Zapytaj” pod rezerwacją | wymagana |
| Blok „Zapytaj o sprzęt” na stronie | formularz z wyborem sprzętu, obok karta kontaktu | wymagana |

## Przebieg

```mermaid
flowchart TD
    A["Strona produktu"] --> B{Cena do potwierdzenia?}
    B -- Nie --> C["Zwykła rezerwacja — patrz\nŚcieżka klienta: Wypożyczenie"]
    C --> P["Link „Masz pytanie? Zapytaj”"]
    P --> E
    S["Strona z blokiem\n„Zapytaj o sprzęt”"] --> E
    B -- Tak --> D["Cena i kalendarz ukryte,\nwidać przycisk „Zapytaj o cenę”"]
    D --> E["Klient wypełnia formularz"]
    E --> F["Zapytanie zapisuje się w panelu"]
    F --> G["Wiadomość e-mail do firmy"]
    E --> H["Klient widzi potwierdzenie"]
```

## Co klient podaje

Imię i nazwisko oraz e-mail (wymagane), telefon i termin od–do (nieobowiązkowe) oraz wiadomość. Przy formularzu jest
krótka informacja o danych z linkiem do polityki prywatności. Link pojawia się, gdy wskażesz stronę z polityką
w ustawieniach stron.

Gdy klient jest zalogowany albo ma wybrany oddział, zapytanie to pamięta.

## Blok „Zapytaj o sprzęt”

1. Otwórz stronę w panelu, kliknij „Dodaj sekcję” i wybierz „Zapytaj o sprzęt” w grupie „Zachęta do kontaktu”.
2. Wpisz nagłówek i podtytuł, na przykład „Napisz, czego potrzebujesz. Odpowiemy e-mailem.”
3. Zdecyduj, czy obok formularza ma być karta kontaktu (przełącznik „Pokaż kartę kontaktu”).

**Karta kontaktu** bierze dane z oddziału wybranego przez klienta, a gdy klient nie wybrał, z oddziału głównego.
Uzupełnij więc w oddziałach telefon, e-mail, adres i godziny otwarcia. Gdy wybrany oddział nie ma telefonu ani
e-maila, karta pokazuje oddział główny, a gdy i on ich nie ma, dane kontaktowe firmy z ustawień.

**Lista „Sprzęt”** zawiera produkty widoczne na stronie, ułożone według kategorii. Klient nie musi nic wybierać:
pierwsza pozycja to „Nie wiem, doradźcie”. Przy ofercie powyżej 200 produktów listy nie ma, a klient pisze
o sprzęcie w wiadomości.

## Jak obsłużyć zapytanie

1. Otwórz „Zapytania”. Gdy klient nie wskazał sprzętu, w kolumnie „Sprzęt” jest „Nie wskazano”. Liczba przy pozycji w menu to nowe zapytania. Zakładki „Nowe”, „W toku” i „Zamknięte”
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
