# Progi ryzyka

Poziom ryzyka zlecenia wynika z obszaru, którego dotyka zmiana. Koordynator wpisuje go w punkcie 7
[karty zlecenia](karta-zlecenia.md). Zmiana dotykająca kilku obszarów dostaje poziom najwyższego
z nich.

## Obszary i ich poziom

| # | Obszar | Poziom |
|---|---|---|
| 1 | Koszyk, zamówienie, płatności | krytyczny |
| 2 | Dostępność i stany magazynowe | krytyczny |
| 3 | Zamówienia i cykl wypożyczenia | wysoki |
| 4 | Katalog i strona produktu | średni |
| 5 | Formularz produktu i import katalogu | wysoki |
| 6 | CMS: strony, bloki, sekcje, menu | wysoki |
| 7 | Strona główna, szkielet witryny, SEO | średni |
| 8 | Oddziały i godziny | średni |
| 9 | Konto klienta, logowanie, dane osobowe | wysoki |
| 10 | Zapytania i formularze | średni |
| 11 | Powiadomienia e-mail i SMS | wysoki |
| 12 | Wizyty i grafik pracowników | średni |
| 13 | Ustawienia panelu, użytkownicy, role, audyt | wysoki |
| 14 | Wygląd i system projektowy | średni |
| 15 | Firmy, platforma, cykl życia firmy | krytyczny |
| 16 | Analityka | niski |
| 17 | Infrastruktura i wdrożenia | krytyczny |

Tłumaczenia i bezpieczeństwo przecinają wszystkie obszary.

## Co obowiązuje dziś

**Każda zmiana kodu przechodzi pełny proces,** niezależnie od poziomu: testy na SQLite i MySQL,
przegląd kodu, przegląd bezpieczeństwa, jedna runda poprawek, drugi przegląd kodu, sprawdzenie
w przeglądarce, zrzuty dla właściciela przed PR-em.

`CLAUDE.md` opisuje jeszcze krótszą ścieżkę `/ship`. Ona wybiera sposób prowadzenia pracy, a nie
listę bramek: po niej koordynator dokłada te, których ścieżka nie uruchomiła.

Poziom **dokłada** wymagania:

| Poziom | Dodatkowo |
|---|---|
| wysoki | pełny zestaw testów (nie tylko szybki); niezależne powtórzenie dowodów z raportu przed PR-em |
| krytyczny | to, co wyżej, oraz: test odtwarzający problem **przed** zmianą; test współbieżności na MySQL, gdy zmiana dotyka rezerwacji, koszyka albo stanów; lista nadużyć w zleceniu (kto i jak mógłby to wykorzystać) |

## Propozycja, która nie obowiązuje

Projekt organizacji przewiduje lżejszy proces dla zmian niskiego i średniego ryzyka:

| Poziom | Bramki w propozycji |
|---|---|
| niski | formatowanie, testy szybkie, CI |
| średni | to, co wyżej, oraz przegląd kodu; dla wyglądu: jakość UI i przeglądarka na telefonie |

To zmieniłoby ustalenie „pełny proces dla każdej zmiany", więc wymaga osobnej decyzji właściciela.
Do tego czasu tabela służy tylko do nazywania poziomu w zleceniu.

## Jak ustalić poziom w praktyce

1. Wypisz pliki, które zmiana dotknie.
2. Przypisz je do obszarów. Plik z [listy gorących](pliki-gorace.md) często należy do dwóch.
3. Weź najwyższy poziom.
4. Podnieś o jeden, jeśli zmiana dotyka tożsamości firmy, ról, adresów w wiadomościach albo
   kolejki. Te miejsca zachowują się inaczej na wspólnym serwerze i na osobnym serwerze firmy
   (`.claude/rules/architecture-models.md`).
