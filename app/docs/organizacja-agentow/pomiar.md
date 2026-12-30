# Pomiar pracy agentów

Cztery skrypty w `scripts/metrics/` liczą, jak pracują agenci: ilu działa naraz, ile czasu
schodzi na czekanie, ile zmian trafia do projektu i które obszary zmieniają się razem.
Każdy pomiar to jedno polecenie, a dane podaje się w argumentach.

## Wyników nigdy nie commitujemy

Repozytorium jest publiczne, a raporty i pliki z danymi są prywatne. Zawierają:

- tytuły sesji,
- opisy zleceń dla agentów,
- polecenia i opisy długich albo zawieszonych wywołań,
- koszty,
- w danych pobranych z GitHuba: nazwy gałęzi i ścieżki plików z PR-ów.

Treści wiadomości właściciela nie są zapisywane, tylko ich godziny.

Skrypty same pilnują miejsca zapisu (`--out`, `--json-out`, `--save-data`):

- **odmawiają zapisu do katalogu objętego gitem**, także przez dowiązanie,
- nie nadpisują istniejącego pliku bez `--force`,
- nie zapisują do pliku, który właśnie czytają (tu `--force` nie pomaga).

Nie obejmuje to przekierowania powłoki (`>`), więc używaj `--out`.

## Co jest potrzebne

- Python 3, bez dodatkowych pakietów.
- `git` i świeżo pobrany klon repozytorium (`git fetch`). Na nieaktualnym klonie brakuje scaleń.
- `gh`, zalogowany. Skrypt tylko czyta: listę PR-ów i listę przebiegów CI.
- Katalog z zapisami sesji Claude Code dla tego projektu (pliki `*.jsonl`, a w podkatalogach
  sesji zapisy podagentów).

## Skrypty

| Skrypt | Co mierzy | Skąd bierze dane |
|---|---|---|
| `sessions.py` | po jednym wierszu na sesję: czas pracy sesji głównej i podagentów, liczba uruchomień, koszt | zapisy sesji |
| `agent_time.py` | czas według rodzaju pracy i agenta, długie polecenia (testy, czekanie), ilu agentów działa naraz, przerwy i pytania do właściciela | zapisy sesji albo plik z `sessions.py --json-out` |
| `pull_requests.py` | PR-y na dzień, czas od otwarcia do scalenia, przebiegi CI, czekanie po zielonym CI, warstwy kodu w PR-ach | `gh` i historia gałęzi |
| `cochange.py` | które obszary produktu zmieniają się razem i które pliki zmienia się najczęściej | tylko historia gałęzi |

`common.py` to wspólna część skryptów, nie uruchamia się go osobno.

## Jak uruchomić

Najpierw ustaw dwie zmienne. `ZAPISY` to katalog z zapisami sesji tego projektu, `WYNIKI`
to katalog **poza repozytorium**.

```bash
export ZAPISY="/sciezka/do/zapisow/sesji"
export WYNIKI="$HOME/pomiar-agentow"
mkdir -p "$WYNIKI"
```

Potem, z katalogu repozytorium:

```bash
python3 scripts/metrics/sessions.py --transcripts "$ZAPISY" --json-out "$WYNIKI/sesje.json"
python3 scripts/metrics/agent_time.py --data "$WYNIKI/sesje.json" --out "$WYNIKI/agenci.txt"

python3 scripts/metrics/pull_requests.py --since 2026-11-06 \
    --save-data "$WYNIKI/github" --out "$WYNIKI/pr.txt"

python3 scripts/metrics/cochange.py --since 2026-09-01 --out "$WYNIKI/obszary.txt"
```

Przy drugim uruchomieniu do tych samych plików dodaj `--force` albo wskaż nowy katalog.
`agent_time.py` przyjmuje też od razu `--transcripts`. Pełną listę opcji pokazuje `--help`.
Bez `--out` raport trafia na ekran.

Gdy skrypt nie może czegoś ustalić, kończy się błędem i nie zapisuje raportu. Dotyczy to
braku katalogu, błędu `gh` lub `git` oraz **zakresu dat, w którym nic nie ma**. Plik
z `--json-out` przeczyta tylko `agent_time.py` z tą samą wersją formatu danych; po zmianie
skryptów zapisz go od nowa.

## Zakres dat

`--since` i `--until` są włącznie.

| Skrypt | Co odcina `--since` i `--until` |
|---|---|
| `sessions.py`, `agent_time.py` | pojedyncze zdarzenia w zapisach; wywołanie zaczęte lub zakończone poza zakresem nie jest liczone |
| `pull_requests.py` | PR-y według **chwili scalenia**: PR otwarty przed `--since`, a scalony w zakresie, liczy się we wszystkich tabelach |
| `cochange.py` | commity scalające według ich daty; liczba plików w drzewie jest z chwili `--until` |

W `pull_requests.py` blok CI obejmuje przebiegi rozpoczęte w zakresie, ale liczba przebiegów
jednego PR-a obejmuje całe jego życie. Kolumna miesiąca to miesiąc otwarcia PR-a.

## Powtórzenie wcześniejszego pomiaru

- Sama data w `--until` oznacza **koniec tego dnia**. Jeśli pierwotny pomiar zrobiono w ciągu
  dnia, późniejsze zdarzenia z tego dnia zmienią wynik. Podaj wtedy godzinę, na przykład
  `--until 2026-01-15T18:30:00`.
- Godziny są w strefie lokalnej, a ustawia ją zmienna `TZ`. Do porównań między komputerami
  podawaj ją jawnie, na przykład `TZ=Europe/Warsaw` (strefa produktu).
- `--exclude-session` pomija sesję, w której robi się sam pomiar.
- `pull_requests.py --data` liczy ponownie z zapisanych danych, bez pytania GitHuba.
- Powtórka wymaga tych samych danych. Jeśli zapisy sesji zostaną usunięte (Claude Code może
  czyścić stare sesje), czasu agentów z tamtego okresu nie da się już policzyć.
- Ponownie uruchomiony przebieg CI zmienia na GitHubie swój stan i godzinę zakończenia.
- Koszt jest sumą narastającą, więc przy `--since` nie da się go wyliczyć i raport pokazuje `n/a`.
- Definicje niektórych wskaźników zmieniały się po pierwszej analizie. Liczb starych i nowych
  nie porównuj wprost.

## Wskaźniki pilotażu

| Wskaźnik | Skąd | Jak jest liczony |
|---|---|---|
| Scalone PR-y na dzień pracy | `pull_requests.py`, wiersz `merge days` | mediana z dni, w które coś scalono do `develop`; dzień według czasu UTC |
| Agenci pracujący naraz | `agent_time.py`, `agents working at once` | średnia z czasu, w którym działał co najmniej jeden podagent, **ze wszystkich sesji razem** |
| Udział czasu czekania na testy | `agent_time.py`, `waiting for tests` | polecenia od 20 sekund, rozpoznane po całych słowach jako testy, bramki albo odpytywanie; równoległe wywołania jednego agenta liczą się raz |
| Czekanie na decyzję | `agent_time.py`, `waiting for a decision` | przerwy zakończone wiadomością człowieka oraz pytania do właściciela, w czasie których żaden agent nie pracował; tylko krótsze niż godzina, na godzinę pracy. Raport pokazuje oba rodzaje osobno |
| Od zielonego CI do scalenia | `pull_requests.py`, `CI green -> merged` | od końca **ostatniego** przebiegu testów PR-a do scalenia; wyniku przebiegu skrypt nie sprawdza |
| Powtórzone przebiegi CI | `pull_requests.py`, `more than one CI run` | udział PR-ów z więcej niż jednym przebiegiem |
| Tokeny na PR | **jeszcze nie mierzone** | `agent_time.py` pokazuje tokeny wyjściowe według rodzaju pracy, bez przypisania do PR-a |
| Utracona praca | **jeszcze nie mierzone** | nie ma źródła danych |
| Błędy po scaleniu | **jeszcze nie mierzone** | nikt ich nie zapisuje |

Raport pokazuje też drugą liczbę agentów pracujących naraz: liczoną osobno w każdej sesji
i potem zsumowaną. Tak liczyła pierwsza analiza i tylko do niej ta liczba służy. Dwie sesje
pracujące równolegle z jednym agentem każda dają w niej „jeden agent”.

## Ograniczenia, o których trzeba pamiętać

- Czas pracy to przedziały między kolejnymi zdarzeniami nie dłuższe niż 3 minuty oraz czas
  trwania poleceń. Jest przybliżeniem.
- Pojedyncze polecenie dłuższe niż 30 minut jest traktowane jako zawieszenie: trafia na listę
  `anomalies` i nie jest liczone. Wyjątki: pytanie do właściciela (to zawsze czekanie, nigdy
  praca) oraz wywołanie innego agenta (nie ma limitu, więc zawieszony agent wywołany na
  pierwszym planie zawyży czas sesji głównej).
- Czekanie na decyzję i przerwy są liczone **osobno w każdej sesji**. Praca w innej sesji ich
  nie skraca.
- Jedno uruchomienie czyta jeden katalog z zapisami. Sesje uruchomione z innego katalogu
  roboczego mogą leżeć gdzie indziej.
- Rundy poprawek i rodzaje długich poleceń są rozpoznawane po słowach kluczowych.
- Nowy rodzaj agenta trafia do kategorii `other`, dopóki nie zostanie dopisany w `sessions.py`.
- Nowy katalog w kodzie trafia w `cochange.py` do `?? other`, dopóki nie dostanie wzorca.
- `cochange.py` i czasy commitów w `pull_requests.py` widzą tylko PR-y scalone commitem scalającym.

## Test

`bash tests/shell/run.sh` zawiera przypadek, który uruchamia wszystkie skrypty na sztucznych
danych i sprawdza wyliczone liczby.
