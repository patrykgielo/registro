# Karta zlecenia

Każde zlecenie dla agenta ma te same jedenaście punktów. Agent zaczyna z pustą pamięcią rozmowy:
wie tylko to, co jest w karcie, w `CLAUDE.md`, w regułach i w jego własnej pamięci. Czego nie ma
w karcie, tego będzie się domyślał.

Kartę wypełnia koordynator (sesja, która zleca pracę). Wykonawca odpowiada
[raportem wykonania](raport-wykonania.md).

## Jedenaście punktów

| # | Punkt | Co wpisać |
|---|---|---|
| 1 | **Cel** | Jedno zdanie: co ma być prawdą po zakończeniu, z punktu widzenia użytkownika. Nie lista plików. |
| 2 | **Źródło treści** | Kto dostarcza teksty, dane albo zdjęcia, których funkcja potrzebuje, i jak często. „System już je ma" jest dobrą odpowiedzią. Brak odpowiedzi zatrzymuje zlecenie ([zasady produktu](zasady-produktu.md)). |
| 3 | **Obszar** | Obszar wiodący (ten, w którym użytkownik zobaczy efekt) i obszary dotknięte. Numery według [progów ryzyka](progi-ryzyka.md). Jeśli obszar ma [kartę](../obszary/README.md), podaj jej ścieżkę: wykonawca i przeglądający czytają ją przed pracą. |
| 4 | **Pliki gorące** | Które pliki z [listy](pliki-gorace.md) wolno zmienić w tym zleceniu. Pozostałych gorących nie wolno. |
| 5 | **Poza zakresem** | Czego nie ruszać, choć leży obok. Znaleziska spoza zakresu idą do punktu 5 raportu, nie do kodu. |
| 6 | **Kryteria akceptacji** | Sprawdzalne zdania. „Dwie firmy, ta sama wiadomość, dwie różne nazwy", nie „nazwa działa poprawnie". Dla błędu: jak go odtworzyć. Dla nowego wyglądu: makieta albo wskazany wzór. |
| 7 | **Ryzyko** | Poziom według [progów](progi-ryzyka.md) i co z niego wynika dla tego zlecenia (np. test współbieżności na MySQL). |
| 8 | **Środowisko** | Katalog roboczy, gałąź, kontener, dokładne polecenia testów i budowania dla tego katalogu, polecenie testów na MySQL (bez niego wykonawca ich nie uruchomi), podgląd (jeśli jest). Gdy wykonawca pracuje z Windows na kodzie w WSL: [blok o powłoce](#blok-o-powłoce-do-punktu-8), wklejony w całości. |
| 9 | **Zakazy** | To, co w tym zleceniu szczególnie grozi. Zakazy stałe są w definicji agenta i nie trzeba ich powtarzać. |
| 10 | **Kiedy przerwać** | Warunki, przy których wykonawca zatrzymuje się i raportuje zamiast szukać obejścia. |
| 11 | **Raport** | „Siedem punktów" wystarczy. Dopisać, jeśli potrzebny jest dodatkowy dowód (np. liczba wierszy przed i po). Przy poprawce błędu: wynik `scripts/local/red-run.sh` (nowe testy na starym kodzie) z dokładnym poleceniem, żeby dało się go powtórzyć. |

## Zasady dla zlecającego

- **Jedno zlecenie, jeden piszący, jeden katalog.** Dwóch agentów piszących w tym samym katalogu
  po kolei też się nadpisuje: drugi odtwarza plik z własnej, starszej kopii.
- **Pisz, co już wiadomo.** Wykluczone przyczyny, miejsce w kodzie, decyzje właściciela. Inaczej
  agent zapłaci za ustalenie tego drugi raz albo ustali co innego.
- **Każda linia „już wiadomo" ma źródło:** polecenie, które uruchomiłeś, albo plik i linię, którą
  przeczytałeś. To, co tylko wywnioskowałeś (z komentarza w kodzie, z nazwy metody), wpisz osobno
  jako „do sprawdzenia". Wykonawca nie sprawdza tego, co karta podaje jako fakt: 2026-12-30 zdanie
  wzięte z komentarza okazało się nieprawdą, a oparta na nim decyzja kosztowała dodatkową rundę.
- **„Żaden inny obszar" wymaga przeszukania.** Zanim wpiszesz to w punkcie 3, wyszukaj w całym
  kodzie (bez rozróżniania wielkości liter) inne miejsca, które używają tych samych wartości, słów
  albo wzorca. Polecenie i trafienia wpisz do „już wiadomo". Tego samego dnia przegląd znalazł ten
  sam wzorzec w dwóch innych obszarach, o których karta milczała.
- **Nie podawaj wniosku do potwierdzenia.** Agent, który dostaje hipotezę, zwykle ją potwierdza.
  Przy przeglądzie daj kod i kryteria, nie własną ocenę.
- **Zmiana wyglądu:** makieta albo wskazany wzór jest częścią zlecenia. Bez niej wykonawca UI
  ma się zatrzymać.
- **Decyzje właściciela** cytuj z datą. Wykonawca nie ma jak zapytać.
- **Zakaz nie może odbierać dowodu.** Jeśli zabraniasz wykonawcy jakiegoś narzędzia, daj mu inny
  sposób policzenia tego, co ma posprzątać, albo policz to sam.
- **Polecenia w WSL tylko z pliku skryptu.** W punkcie 8 podaj ścieżki dosłownie i każ
  uruchamiać polecenia z pliku (`set -u` na początku). Zmienna `$` wpisana w polecenie
  przekazane przez `wsl.exe -- bash -c` dociera pusta i polecenie wykonuje się w innym katalogu,
  niż miało. Zdarzyło się to dwóm recenzentom tego samego dnia. Całość jest w
  [bloku o powłoce](#blok-o-powłoce-do-punktu-8): wklejaj go, zamiast pisać z pamięci.
- **Zakres dla przeglądającego to polecenie, nie opis.** Przed commitem: `git diff HEAD` i lista
  plików nieśledzonych. Po commicie: `git diff --merge-base origin/develop`. Nigdy „względem
  `origin/develop`": gdy `develop` pójdzie naprzód, taka różnica pokazuje cudze commity wstecz.
- **Raport agenta zapisz do pliku, gdy przyjdzie.** Weryfikator dostaje kartę i raport; po
  długiej sesji treści raportu nie ma już w rozmowie.
- **Zlecenie bez punktu 6 nie jest gotowe.** Jeśli nie umiesz napisać kryteriów, zadanie wymaga
  jeszcze rozpoznania, a nie wykonawcy.

## Blok o powłoce do punktu 8

Dla wykonawcy, którego powłoką jest Git Bash w Windows, a kod leży w WSL. Wklej w całości
i uzupełnij trzy nazwy. Każde zdanie tego bloku pochodzi z błędu, który ktoś już popełnił.

```
Powłoka: Git Bash w Windows. Kod jest w WSL (dystrybucja Ubuntu-24.04), w katalogu <katalog>.
Kontener testowy tego katalogu: <kontener>.

- Każde polecenie ma postać:
    MSYS_NO_PATHCONV=1 wsl.exe -d Ubuntu-24.04 -- <polecenie z pełnymi ścieżkami>
  Bez MSYS_NO_PATHCONV=1 Git Bash przepisuje ścieżki Linuksa na ścieżki Windows.
- Argumenty czyta drugi raz powłoka w WSL. W poleceniu nie ma: | $ ( ) ; && ani cudzysłowów
  wokół takich znaków (także `--filter='A|B'`). Jedno proste polecenie na wywołanie.
- Wszystko bardziej złożone: plik skryptu z `set -u` na początku i dosłownymi ścieżkami,
  uruchomiony jako  ... -- bash <ścieżka skryptu>.
- Pliki w WSL: Read, Grep i Glob działają przez \\wsl.localhost\Ubuntu-24.04\<ścieżka>.
  Edit i Write bywają tam odrzucane przez aplikację (odmowa mówi o „WSL share path”); wtedy
  zapisuj przez powłokę: dokładna podmiana z policzeniem
  trafień, nigdy cały plik z własnej kopii. Po zapisie:  ... -- git -C <katalog> diff --summary HEAD
  ma nie pokazać nic: plik odtworzony przez powłokę traci bit wykonywalności, a skrypt i hook
  bez niego przestają się uruchamiać.
- `vendor/` katalogu roboczego nie da się czytać przez ten udział. Kod pakietów czytaj
  w kontenerze: ... -- docker exec <kontener> cat /var/www/vendor/<ścieżka>.
- Testy i Pint:  ... -- docker exec -w /var/www <kontener> php artisan test <ścieżka>
                 ... -- docker exec -w /var/www <kontener> ./vendor/bin/pint --test
- Nowe testy na starym kodzie (poprawka błędu), bez cofania czegokolwiek w katalogu:
                 ... -- bash <katalog>/scripts/local/red-run.sh <katalog> <pliki testów>
- Stan plików:   ... -- git -C <katalog> status --short -uall
                 ... -- git -C <katalog> diff HEAD
```

## Przykład

```
1. Cel: klient widzi na stronie zamówienia adres i godziny oddziału, w którym odbiera sprzęt.
2. Źródło treści: system już je ma (oddział zamówienia, godziny z ustawień firmy). Jedną etykietę
   pisze wykonawca po polsku i angielsku.
3. Obszar: 3 (zamówienia). Dotknięty: 8 (oddziały i godziny).
4. Pliki gorące: resources/views/orders/show.blade.php.
5. Poza zakresem: plakietki statusów na tej samej stronie; wiadomości e-mail.
6. Kryteria: zamówienie z oddziałem pokazuje jego adres i dzisiejsze godziny; zamówienie bez
   oddziału nie pokazuje pustej ramki; oba języki. Wzór: <wskazany komponent>.
7. Ryzyko: wysokie. Pełny zestaw testów.
8. Środowisko: katalog <ścieżka>, gałąź feature/<nazwa>, testy i budowanie: <polecenia dla tego
   katalogu>.
9. Zakazy: żadnych zapytań w widoku; dane przekazuje kontroler.
10. Przerwać, gdy: potrzebna migracja; ten sam błąd trzy razy; kryterium przeczy kodowi.
11. Raport: siedem punktów; w punkcie 4 lista ekranów i szerokości do obejrzenia.
```
