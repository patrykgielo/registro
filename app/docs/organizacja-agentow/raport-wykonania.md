# Raport wykonania

Agent kończy pracę raportem o tych samych siedmiu punktach, w tej kolejności. Docelowo każdy;
dziś mają to w definicji agenci backendu, interfejsu, testów i infrastruktury (piszący i przeglądający) oraz role przeglądu kodu, interfejsu i bezpieczeństwa, weryfikator i opiekun obszaru; pozostałym (ClickUp, research, wyceny) trzeba to wpisać w zleceniu. Raport czyta
koordynator, który nie widział pracy agenta. Nagłówki są po angielsku, bo takie są w definicjach
agentów (`.claude/agents/`); treść może być po polsku.

| # | Nagłówek | Co zawiera |
|---|---|---|
| 1 | **Result** | Jedno zdanie: zrobione, zrobione częściowo albo przerwane. Przy przerwaniu: na czym. |
| 2 | **Changes** | Pliki zmienione i nowe, jedna linia na plik: co i po co. Commit, jeśli zlecenie kazało zatwierdzić. |
| 3 | **Evidence** | Każde twierdzenie „działa" z poleceniem i liczbą: `Tests: 5323 passed`, nie „testy przeszły". Dla błędu: wynik testu na starym kodzie (czerwony) i na nowym (zielony); czerwony z polecenia `scripts/local/red-run.sh`, które da się powtórzyć. Liczba z jednorazowego skryptu jest dowodem tylko razem z tym skryptem albo ścieżką do niego. |
| 4 | **Not done / not verified** | Czego agent nie zrobił i czego nie sprawdził. **Nigdy puste.** Agent UI wpisuje tu, co trzeba obejrzeć w przeglądarce, bo sam jej nie ma. |
| 5 | **Findings outside scope** | Usterki i długi zauważone obok. Tylko opis i miejsce w kodzie. Agent ich nie naprawia. |
| 6 | **Decisions needed** | Pytania do koordynatora albo właściciela. Agent nie może zapytać w trakcie, więc zatrzymuje tę część pracy i pyta tutaj. |
| 7 | **Cleanup** | Co agent utworzył poza repozytorium (kontenery, pliki tymczasowe, wiersze w bazie testowej) i potwierdzenie usunięcia **licznikiem**: ile było przed, ile jest po. |

## Jak czyta to koordynator

- **Raport to twierdzenie, nie dowód.** Zanim wynik trafi do właściciela, koordynator ogląda
  różnicę w plikach i powtarza przynajmniej jedno polecenie z punktu 3.
- **Sprzątanie sprawdza się licznikiem, nie zdaniem.** Dwa razy raport brzmiał „usunąłem
  wszystko" i dwa razy coś zostało.
- **Pusty punkt 4 to sygnał ostrzegawczy.** Żadna praca nie sprawdza wszystkiego. Raport bez
  luk oznacza, że agent ich nie szukał.
- **Punkt 5 trafia do zgłoszeń w tej samej turze,** po sprawdzeniu w kodzie. Inaczej znalezisko
  zostaje w rozmowie, której nikt więcej nie przeczyta.
- **Punkt 6 nie czeka do końca dnia,** jeśli blokuje dalszą pracę.

## Przegląd zamiast wykonania

Agenci, którzy tylko czytają (przegląd kodu, interfejsu, bezpieczeństwa, infrastruktury), używają
tych samych punktów. W punkcie 2 wpisują, co przejrzeli. W punkcie 3 każde znalezisko ma plik,
linię, wagę i scenariusz: jakie wejście daje jaki zły wynik.
