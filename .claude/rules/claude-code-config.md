---
paths:
  - ".claude/**"
  - "CLAUDE.md"
---

# Claude Code Configuration Rules

Ładowane przy pracy nad konfiguracją Claude'a. Zasady obowiązujące zawsze (aliasy modeli, `/code-review` bez auto-wywołania) są w `agent-usage.md`.

## Znane Bugi (v2.1.84+)

### Bug: omitClaudeMd:true — built-in subagenci tracą CLAUDE.md

**GitHub Issue #40459** — zamknięty jako *not planned* (zweryfikowane 2026-08-12), czyli to potwierdzone bieżące zachowanie produktu, nie coś obalonego ani czekającego na fix.

Od v2.1.84 built-in subagenci (`Explore`, `Plan`) mają `omitClaudeMd: true` hardcoded, wzmocnione flagą `tengu_slim_subagent_claudemd` (default true). Nie widzą naszego CLAUDE.md — nie znają FILESYSTEM_DISK, user model, git workflow.

**Zakres: TYLKO agenci wbudowani.** Nasi właśni agenci z `.claude/agents/` ładują CLAUDE.md normalną ścieżką i ten bug ich nie dotyczy. Do 2026-08-12 ten plik twierdził inaczej i uzasadniał tym dublowanie reguł w każdym agencie — błędne przypisanie. Uzasadnieniem dublowania jest #7515 poniżej, nie ten bug.

### Bug: system_prompt body partially ignored (Issue #7515)

**Zamknięty jako *not planned*** (zgłoszony 2025-09-12, zweryfikowane 2026-08-12) — Anthropic nie zamierza tego zmieniać, więc traktuj jako trwałe zachowanie. Prompt wykonawczy subagenta bywa generowany z samej pary `name` + `description`, z pominięciem ciała system_promptu.

**To jest jedyny powód, dla którego krytyczne reguły idą na początek body** każdego `.claude/agents/*.md` — pierwsze, co model widzi, jeśli w ogóle zobaczy resztę.

### Bug: Claude stops calling subagents (Issue #8558)

Jeśli agenci nie są wywoływani: `/clear` i spróbuj ponownie.

---

## Konfiguracja (`.claude/settings.json` — commitowany)

Od 2026-11-21 wspólna konfiguracja i **całe wpięcie hooków** siedzą w **`.claude/settings.json`, który jest w gitcie**: `hooks`, `env` (nazwy agentów, patrz „Agent Teams"), `attribution` (puste), `worktree.baseRef`. `.claude/settings.local.json` (gitignorowany) to tylko osobiste nadpisania. **Nie wpisuj tam tych samych hooków** — hooki z obu plików się sumują i odpalą dwa razy (`cc-doctor` to flaguje). Poprzednio wpięcie żyło wyłącznie w gitignorowanym pliku, którego na tej maszynie nie było — patrz „Hooki: Windows → WSL".

### worktree.baseRef = "head"

Od v2.1.133 default = `fresh` (gubi niepushed commits). Ustawione w `.claude/settings.json`:
```json
"worktree": { "baseRef": "head" }
```

### isolation: worktree — WYŁĄCZONE (2026-08-07)

`laravel-senior-architect` i `frontend-ui-architect` miały `isolation: worktree`. Zdjęte, bo
**synchronizacja zawiodła w 3 na 3 uruchomieniach** jednej sesji: praca zostawała w worktree, a
checkout główny wracał czysty. Za każdym razem trzeba było ręcznie kopiować pliki, porównując wersje,
żeby nie nadpisać nowszych poprawek starszymi.

Worktree kupuje izolację przy agentach pracujących **równolegle** na tym samym repo. Nie robimy tego —
agenci lecą po kolei. Koszt był realny (ręczne odzyskiwanie, ryzyko cichej utraty), zysk zerowy.

Wracać do tego dopiero, gdy faktycznie pojawi się kilku agentów piszących równolegle — i wtedy
zweryfikować, czy synchronizacja działa, zanim się na niej oprzemy.

### Agent Teams: ustawienie zostaje, zespołów nie używamy (2026-12-30)

`CLAUDE_CODE_EXPERIMENTAL_AGENT_TEAMS=1` zostaje w `.claude/settings.json` z jednego powodu:
dokumentacja Claude Code wiąże z nim parametr `name` przy uruchamianiu agenta. Nazwa pozwala
odesłać rundę poprawek temu samemu wykonawcy (`SendMessage` po nazwie). Bez zmiennej zostaje
adresowanie po identyfikatorze. Z samych „zespołów" (teammates, team lead) nie korzystamy:
równoległość to osobny katalog i gałąź na strumień, koordynuje sesja główna
(`app/docs/guides/praca-w-kilku-katalogach.md`). **Zanim usuniesz zmienną, sprawdź w dokumentacji,
czy nazwy agentów nadal od niej zależą.**

### Usunięte skille: `/ship`, `frontend-design` (2026-12-30)

- **`/ship`**: skill projektu o nazwie `ship` **w ogóle się nie ładuje** (dokumentacja skilli:
  nazwy `ship`, `ship-local`, `steward` są zajęte). Po wpisaniu `/ship` rusza polecenie wbudowane,
  które robi commit, push i PR. Plik opisywał więc ścieżkę, której nikt nie mógł uruchomić, a proces
  i tak jej nie przewiduje (`progi-ryzyka.md`: pełny proces dla każdej zmiany).
  **Zapobieganie:** przed nazwaniem skilla sprawdź listę poleceń wbudowanych.
- **`frontend-design`**: kazał unikać kroju Inter i szukać „odważnej estetyki", czyli przeczył
  systemowi projektowemu (`frontend-quality.md`).
- **`allowed-tools` w skillu niczego nie zabrania.** Tylko zwalnia wymienione narzędzia z pytania
  o zgodę na czas jednej tury. Zakaz to osobne pole `disallowed-tools`.

---

## Workflow tool

**GA od v2.1.154** — `CLAUDE_CODE_WORKFLOWS=1` nie jest już potrzebne. Deterministyczna orkiestracja wielu agentów. Domyślny rozmiar: medium (<15 agentów), zmiana przez `workflowSizeGuideline` w settings lub `/config`.

### /code-review — effort levels

`low` / `medium` / `high` / `xhigh` / `max`. Od v2.1.218 działa jako background subagent (nie zapycha rozmowy).

**Od v2.1.215 Claude NIE uruchamia `/code-review` ani `/verify` sam** — trzeba wywołać jawnie. Oba mają `disable-model-invocation`, więc **nie wykonają się też w zaplanowanym odpaleniu `/loop`** (trafiają jako zwykły tekst).

---

## Context Management

Progi dla tego projektu: baseline `/context` **>30k przed pierwszym promptem = problem strukturalny**. `/compact` co 20–30 min w długich sesjach, z listą tego, co zachować.

### Rule file limits

- Max **6,000 znaków** na jeden plik reguł
- Max **12,000 znaków łącznie** wszystkich załadowanych reguł (TIER 1) — mierzy to `cc-doctor`
- "for each line: would removing this cause mistakes? If not — cut it" (Anthropic)

Limit **łączny** jest ostry: ponad nim reguły konkurują o uwagę i te niżej są stosowane rzadziej, bez żadnego sygnału. Limit **per plik** jest miękki dla plików zawężonych przez `paths` — gdy edytujesz `app/Models/**`, reguły modeli mają być w kontekście. Nie tnij ich mechanicznie do liczby; jeśli plik jest za duży, rozbij go na lekki główny + pliki zasobów.

---

## Hooki: Windows → WSL (od 2026-11-21)

Wpięcie: `.claude/settings.json`. Skrypty: `.claude/hooks/*.sh` + `lib/`. Testy: `tests/shell/cases/38–47`, zakres testów bramki: `52`, notatki pamięci: `56–62`, `66–69, 71`.

**Incydent 2026-11-21: hooki nie biegły nigdzie, a po wpięciu by szkodziły.**
- **Problem:** pięć hooków w repo, wpięcie wyłącznie w gitignorowanym `settings.local.json`, którego nie było — zero egzekwowania, `rules/` opisywały egzekwowanie, którego nie było. Gdyby je wpiąć tak jak były: `pre-tool-use.sh` odmówiłby **każdego** `git commit` (też na gałęzi feature w WSL), a bramki Stop/SubagentStop nie sprawdzałyby niczego.
- **Przyczyna:** (1) wpięcie w pliku poza gitem; (2) Claude Code z aplikacji Windows uruchamia hooki w **Git Bashu** (`OSTYPE=msys`) z cwd = klon lustrzany `C:\projects\registro` — zawsze `develop`, nigdy się nie zmienia, bez `docker` i `jq`, a prawdziwy kod i Docker są w WSL; (3) wszystkie hooki parsowały stdin przez `jq`, którego nie ma nigdzie — `jq: command not found` w `$(...)` zostawia pustą zmienną, więc hook widział pustą komendę i **nic nie blokował, bez słowa**; (4) `stop-gate.sh` „blokował" przez `exit 1` + stdout — Stop blokuje **wyłącznie exit 2** (stderr wraca do Claude'a), exit 1 to błąd nieblokujący; (5) `cc-doctor` w trybie `--hook` budował JSON przez `jq` (znowu cicho nic) i kończył `exit 1` (JSON czytany tylko przy exit 0), a przy braku wpięcia raportował „clean".
- **Rozwiązanie:** wpięcie w commitowany `.claude/settings.json`; wspólna powłoka `lib/wsl-forward.sh` (każdy hook ją `source`'uje): w Git Bashu uruchamia **ten sam skrypt** w WSL (`wsl.exe -d $REGISTRO_WSL_DISTRO -e bash lib/wsl-boot.sh …`) ze stdin, cwd = drzewo WSL, `CLAUDE_PROJECT_DIR` = drzewo WSL, `REGISTRO_WIN_CLONE` = klon; na Linuksie nic nie robi (natywna sesja działa jak dawniej). Parsowanie JSON przez python3 (`lib/json.sh`), nie jq. Gałąź w regule 1/2/5 to gałąź drzewa, na które **celuje komenda** (`lib/pretool_target.py`).
- **Zapobieganie:** `cc-doctor` flaguje brak wpięcia/skryptu/trybu 100755/parsera/dryfu; testy 38–47 (każdy dowiedziony czerwono na starym kodzie); `session-sync.sh` dogania klon i raportuje dryf przy starcie sesji.

**Zmierzone realnym `claude -p` na tej maszynie (2026-11-21):** komenda hooka idzie przez Git Bash; `$CLAUDE_PROJECT_DIR` = `C:/Users/…` (ukośniki w przód); pole `cwd` w JSON-ie = `C:\\Users\\…`; `wsl.exe` jest w PATH hooka. Forma `"$CLAUDE_PROJECT_DIR"/.claude/hooks/x.sh` działa przy wszystkich trzech zapisach ścieżki (`C:\…`, `C:/…`, `/c/…`). **End-to-end realnym Claude Code** (`claude -p`, v2.1.327, kopia klona z tym `settings.json`): oba hooki `SessionStart` → exit 0/success; `PreToolUse:Bash` odmówił `git commit` w klonie na `develop` (powód z `/mnt/c/…` dotarł do modelu).

### Zachowanie hooków

| Hook (zdarzenie) | Co robi | Koszt z Windows |
|---|---|---|
| `pre-tool-use.sh` (PreToolUse, matcher **`Bash\|PowerShell`**) | **Bash:** reguły 1–5; **gałąź = drzewo docelowe komendy** (`cd X &&`, `wsl --cd X --`, `git -C X`, `bash -c`, podpowłoka, heredoc; gołe `git commit` → pole `cwd` z JSON-a). Celu nie da się ustalić (`cd "$(…)"`, `$VAR`, `eval`, `\| bash`, inna dystrybucja WSL) albo komendy nie da się sparsować, a zawiera całe słowa `commit`/`push`/`pr create` → **DENY z podaniem formy do użycia**, nigdy zgadywanie. Przechodzi **cytowana** wzmianka, która parsuje się czysto (`grep "git commit" docs`), i `git log --grep=commit`. **PowerShell** (główne narzędzie powłoki na tej maszynie; `tool_name` = `PowerShell`, komenda w `tool_input.command` — sprawdzone na realnym Claude Code): reguły 3/4 na tekście, a **każde** `git commit` / `git push` / `gh pr create` jest odrzucane z poleceniem użycia narzędzia **Bash** — resolver rozumie POSIX, nie PowerShell, więc nie zgadujemy. **Fail closed** na komendach strzeżonych: WSL nie działa, `wsl.exe` wisi dłużej niż 15 s (`REGISTRO_WSL_TIMEOUT`; własny limit CC to 20 s i jest fail-**open**), hook padł w środku (`set -e`/`-u`) albo odpowiedział nie-JSON-em → DENY. **Granice:** komenda bez `git`/`gh`/`migrate:`/`db:wipe`/`FILESYSTEM_DISK` nigdy nie dociera do strażnika (prefiltr); jeśli sam skrypt hooka lub `settings.json` znikną, CC pokaże tylko nieblokujący „hook error" — od tego jest `cc-doctor` | ~120 ms bez słów strzeżonych (prefiltr w Git Bashu), ~450 ms z przekazaniem do WSL |
| `clickup-connector.sh` (PreToolUse, matcher `mcp__.*__clickup_.*`) | odmawia wywołań konektora ClickUp i podaje polecenie `scripts/clickup.py`; gdy skrypt nie ma na to drogi → `ask`, decyduje właściciel. Czysty tekst, bez WSL i pythona. Sekcja „ClickUp: skrypt zamiast konektora” niżej | ~0,2 s |
| `stop-gate.sh` (Stop) | 5+ plików kodu (w tym nowych, nieśledzonych) bez docs/rules/memory → **exit 2** + stderr. `stop_hook_active=true` nigdy nie blokuje. Drzewo = worktree z najnowszymi niezacommitowanymi zmianami (raportuje które) | ~0,5 s |
| `subagent-quality-gate.sh` (SubagentStop, matcher `laravel-senior-architect\|frontend-ui-architect`) | Pint + testy **w katalogu, do którego pisał kończący agent** (z `agent_transcript_path`), i **tylko w kontenerze, który ten katalog montuje** (`gatewt-…` albo `registro-app`); inaczej `SKIPPED` (`systemMessage`) z komendą startową — patrz „Bramka per katalog” niżej. **Zakres testów** (od 2026-11-22; pełny zestaw sekwencyjnie = 608 s > limit hooka 600 s): zawsze `--parallel`; domyślnie `--exclude-group=slow`; pełny, gdy zmieniona ścieżka pasuje do `SLOW_TRIGGERS_RE` na górze skryptu (Filament, **cały `app/Models/`**, Policies, Providers/Filament, katalog, Inventory/Onboarding, widoki `components/ios` i `filament`, migracje, fabryki, testy slow). „Zmieniona" = drzewo robocze **plus commity gałęzi od `origin/develop`** (`lib/tree.sh`; bez `origin/develop` cicho tylko drzewo) — dotyczy WYŁĄCZNIE doboru zakresu, decyzja „czy jest co sprawdzać / czy zmieniono PHP" zostaje na drzewie roboczym. Ścieżki z nie-ASCII (git je cytuje) obsługuje `core.quotePath=false`. `REGISTRO_TESTS=full\|fast` wymusza zakres (inna wartość → ostrzeżenie na stderr i zakres automatyczny); z aplikacji Windows zmienna dociera do WSL przez `WSLENV` (shim `wsl-forward.sh`). Gate drukuje zakres i powód, a linia sukcesu nazywa zakres — zielone „fast" nie obejmuje grupy `slow`; autorytetem przed merge'em jest `test.yml` na PR (zawsze pełny). **Własny budżet czasu (`GATE_BUDGET_S`=540 s na Pint+testy, `timeout -k 5`, nadpisanie `REGISTRO_GATE_BUDGET_S`):** limit hooka (600 s) zabity przez CC = „brak decyzji" = **ciche przejście**, więc bramka kończy się sama pierwsza. Przekroczenie → `NOT VERIFIED -- tests exceeded N s` (exit 0 + `systemMessage`, jak `SKIPPED`, **nie** pass i nie blok: agent nie naprawi timeoutu, a drugi stop i tak przechodzi). Uwaga: zabicie klienta `docker exec` nie zatrzymuje procesu w kontenerze — przebieg może tam jeszcze trwać. „Testy przeszły" wymaga **dodatniego dowodu**: linii podsumowania `Tests: N …`; pad kontenera / fatal PHP / exit≠0 bez zidentyfikowanego testu = BLOK. Każda porażka blokuje: listę „znanych" usunięto 2026-12-29 (patrz „Audyt promptów") | zależy od testów |
| `prompt-submit.sh` (UserPromptSubmit) | przypomnienie procesu + fakty architektury (`architecture-facts.sh`, ~3 s gdy prompt dotyka tenantów/deployu) | ~0,4 s (+ ~3 s facts) |
| `session-sync.sh` (SessionStart `startup\|resume`, **natywnie** w Git Bashu) | `git fetch` + **`merge --ff-only`** klona; nigdy nic destrukcyjnego (brudne śledzone pliki poza `.claude/agent-memory/` / lokalne commity / brak upstreamu / niedostępny origin → raport, klon bez zmian; nieśledzone, np. `.local-setup/`, nietknięte). Raportuje różnice `.claude/` + `CLAUDE.md` względem drzewa WSL **tylko gdy drzewo jest na tej samej gałęzi co klon** (zwykle jest na feature-branchu, gdzie różnica jest normalna). Notatki pamięci agentów nie blokują i są liczone w raporcie — sekcja niżej. Cicho, gdy wszystko gra i nic nie czeka. `GIT_TERMINAL_PROMPT=0` + `GCM_INTERACTIVE=never` — Git Credential Manager nie otwiera okienka na starcie sesji | ~2 s (fetch) |
| `cc-doctor.sh --hook` (SessionStart) | patrz niżej | ~2 s |
| `notification-post-compact.sh` (SessionStart `compact`) | wstrzykuje reguły TIER 1 po kompakcji; czysty tekst, bez WSL | ~0,2 s |

**Uwaga: fast-forward działa na NASTĘPNĄ sesję.** `CLAUDE.md` i reguły są już załadowane, gdy hook startuje — raport mówi, że bieżąca sesja trzyma starą kopię (`/clear` albo restart).

### Notatki pamięci agentów w klonie (2026-12-30)

- **Problem:** jedna notatka agenta zmieniona w folderze startowym zatrzymywała fast-forward; sesje jechały na starych regułach.
- **Przyczyna:** `.claude/agent-memory/` jest śledzone, a hook odmawiał przy każdym brudnym pliku.
- **Rozwiązanie:** notatka nietknięta przez upstream zostaje; gdy upstream ma już jej treść (identyczną albo lokalnie tylko dopisaną na końcu), jego wersja trafia do indeksu, plik bez zapisu; inna zmiana po obu stronach zatrzymuje i jest nazwana. Start sesji liczy czekające i nazywa pliki ukryte przez `.gitignore`. `scripts/local/agent-memory-pr.sh [--check]` robi gałąź tylko z pamięcią.
- **Sprawdza** (linie, których upstream nie ma): ścieżki dyskowe, `/mnt/x/`, `/c/…`, katalogi domowe (`users`/`home`/`root`, `~ktoś/`, `C--Users-…`), e-maile, prywatne IPv4, sekrety (`ghp_`, `github_pat_`, `sk-`, `AKIA`, klucz prywatny), linki do trackera. Przechodzą `git@github.com`, `example.com`, `/home/deploy`. `--allow PLIK` przepuszcza i wypisuje co. Gołej nazwy, hosta ani hasła w zdaniu **nie wyłapie** — przed publikacją notatki czyta człowiek.
- **Jednorazowo przy wdrożeniu**, gdy śledzona notatka jest zmieniona (stary hook sam nie ruszy) — Git Bash w folderze startowym: `git fetch origin && git -c merge.autoStash=false merge --ff-only --no-overwrite-ignore origin/develop`. Odmowa = upstream też zmienił wskazany plik: odłóż kopię, `git checkout -- <plik>`, powtórz i dopisz swoje.
- **Zapobieganie:** testy 56–62, 66–69, 71. `git merge` domyślnie po cichu nadpisuje plik ignorowany — stąd flagi.

### Zmienne środowiskowe

| Zmienna | Domyślnie | Znaczenie |
|---|---|---|
| `REGISTRO_WSL_DISTRO` | `Ubuntu-24.04` | dystrybucja, w której biegną hooki |
| `REGISTRO_WSL_TREE` | `/var/www/projects/registro/app` | główne drzewo WSL (cwd hooka, kotwica `git worktree list`) |
| `REGISTRO_APP_CONTAINER` | `registro-app` | kontener, którego montaż rozstrzyga o bramce jakości |
| `REGISTRO_WSL_TIMEOUT` | `15` | sekundy, po których PreToolUse przestaje czekać na `wsl.exe` i odmawia komendy strzeżonej (limit CC = 20 s) |
| `REGISTRO_HOOK_ASSUME_WINDOWS`, `REGISTRO_HOOK_PYTHONS` | — | **tylko testy** (udawanie Git Basha, ukrycie pythona) |

### Odzyskiwanie, gdy hooki nie działają

1. `scripts/cc-doctor.sh` (z Git Basha też — przekaże się do WSL) — mówi, co jest niewpięte / bez parsera / w dryfie.
2. `wsl.exe -d Ubuntu-24.04 -e true` — czy dystrybucja startuje (cały lokalny stos po restarcie Windows: `scripts/local/start-wsl.ps1`, patrz `app/docs/guides/lokalny-start-wsl.md`). Rozpoznanie błędu: komunikat `did NOT run` / `could NOT run inside WSL` w stderr hooka albo deny z `rc=` w PreToolUse.
3. Brak python3 w WSL: `sudo apt install python3` (robi to człowiek). Do czasu instalacji PreToolUse **odmawia komend strzeżonych** i przepuszcza resztę z ostrzeżeniem.
4. `git checkout -- .claude/settings.json` — odtwarza wpięcie.
5. Ręczny test dokładnie jak robi to Claude Code: `printf '%s' '{"tool_name":"Bash","cwd":"C:\\projects\\registro","tool_input":{"command":"git commit -m x"}}' | CLAUDE_PROJECT_DIR=C:/projects/registro bash -c '"$CLAUDE_PROJECT_DIR"/.claude/hooks/pre-tool-use.sh'` — klon na `develop` ⇒ `deny`.

**Świadomie niezrobione:** `"onFailure": "block"` w PreToolUse. Uszkodzony hook blokowałby **każde** wywołanie narzędzia, także `Edit`, którym dałoby się go naprawić; fail-closed jest wbudowany w sam skrypt (trap na wyjściu + shim: tylko `rc 0` z JSON-em albo `rc 2` liczy się jako odpowiedź), i tylko dla komend strzeżonych. **PreToolUse nigdy nie nadaje uprawnień (decyzja 2026-11-21):** komenda, która przejdzie reguły, dostaje `{"suppressOutput":true}` — poprawny JSON **bez** `permissionDecision` (`hook_pass` w `lib/json.sh`), więc dalej działa normalny tryb uprawnień użytkownika. Stary `permissionDecision: allow` pomijałby pytanie o zgodę przy każdym przepuszczonym Bashu (cichy awans uprawnień). Pusty stdout też odpada: shim czyta go jako „hook się nie uruchomił" i odmawia. Straż w teście 39/40: odpowiedź „pass" nie zawiera klucza `permissionDecision`.

---

## Bramka per katalog (2026-12-30)

Dla operatora: `app/docs/guides/praca-w-kilku-katalogach.md`. Testy: `tests/shell/cases/64–65`.

- **Problem:** kontener `registro-app` montuje jeden katalog, więc w każdym innym worktree bramka
  dawała `SKIPPED`; przy dwóch agentach „drzewo z najnowszymi zmianami” podsuwało jednemu kod drugiego.
- **Katalog agenta:** `cwd` w JSON-ie `SubagentStop` to katalog sesji głównej, taki sam dla wszystkich
  jej subagentów — bezużyteczny. `lib/agent_tree.py` czyta `agent_transcript_path`. **Mocny** dowód to
  tylko Edit/Write/NotebookEdit w drzewie (notatki `agent-memory` się nie liczą); gdy istnieje, poszlaki
  o innych drzewach się nie liczą. Bez niego sprawdzane są **wszystkie** zmienione drzewa z poszlak:
  `shell` (ta sama komenda nazywa drzewo i plik, plik zmienił się, gdy biegła, i nie była samym
  czytaniem) > `named` > `cwd`; a gdy i ich brak — „najnowsze” (`FALLBACK`). Na poszlakach blok
  nadal blokuje, ale każe nie poprawiać cudzych plików.
- **`bootstrap/cache/config.php` wygrywa ze zmienną OS i `.env.testing`** (zmierzone: test widzi
  `mysql`, `env=production`). Bramka wtedy nie uruchamia nic.
- **Kontener:** tylko `gatewt-<katalog>-<hash>` albo `REGISTRO_APP_CONTAINER`. Inny kontener z tym
  samym montażem jest pomijany: nieznane środowisko testów = ryzyko `RefreshDatabase` na żywej bazie.
  Stos worktree ma `DB_CONNECTION=sqlite` jako zmienną OS.
- **Pułapka: `vendor/` tylko do odczytu → wszystkie testy zielone i exit 255.** Pest i
  `pest-plugin-browser` piszą do własnych `vendor/pestphp/*/.temp` pod koniec przebiegu `--parallel`.
  Stąd dwa `tmpfs` w `docker-compose.worktree.yml`. Ujawnia tylko pełny przebieg na realnym kontenerze.
- **Haki gita:** `post-checkout`/`post-merge` migrują wyłącznie z głównego katalogu; `pre-commit` używa
  kontenera katalogu commita.
- **Wynik bramki w pliku:** bramka dopisuje linie do
  `<główny katalog>/storage/logs/subagent-quality-gate.log` (`PASSED`, `SKIPPED`, `NOT VERIFIED`,
  `BLOCKED`, „nothing to check”). Przy exit 0 stderr hooka nie trafia do nikogo, a `systemMessage`
  tylko na ekran, więc sesja zlecająca nie odróżniała „przeszło” od „nie uruchomiło się”. **Brak
  linii też jest wynikiem** (hook nie wystartował albo zabił go limit 600 s), a drugie zatrzymanie
  po blokadzie (`stop_hook_active`) dostaje `NOT VERIFIED`, bo nie jest sprawdzane: czytający
  porównuje czas linii z czasem startu agenta. Nic nie powstaje, gdy `storage/logs/` nie istnieje;
  nieudany zapis nie zmienia wyniku. Test: `73`.
- **Czerwony przebieg i podgląd:** `scripts/local/red-run.sh` (nowe testy na starym kodzie, w kopii
  wewnątrz kontenera, z przebiegiem kontrolnym na obecnym kodzie; test `72`)
  i `scripts/local/worktree-preview.sh` (strona katalogu na kopii bazy, na sieci wewnętrznej;
  test `74`). Oba sprzątają także po przerwaniu i przy zerwanym potoku wyjścia: bash uruchamia
  `trap EXIT` także po SIGPIPE, ale sprzątanie musi ten sygnał ignorować (`trap '' PIPE`), bo
  inaczej zabija je jego własny pierwszy komunikat do martwego potoku (zmierzone). Podgląd rozpoznaje
  swoje obiekty po etykiecie przebiegu, nie po nazwie.
- **Pułapka (zmierzone): `rmdir` punktu montowania na hoście odmontowuje go w działającym
  kontenerze.** Kontener testowy i podgląd montują te same `vendor/` i `public/build/` katalogu,
  więc `down` jednego zostawia je, dopóki istnieje drugi.
- **Pułapka: `MAIL_MAILER` nie rządzi pocztą aplikacji.** `SmtpMailer` sam wybiera `smtp`
  i bierze serwer z ustawień w bazie; poza `testing` jest zawsze podpięty. Każde środowisko na
  kopii bazy musi więc odciąć wyjście na zewnątrz, nie ustawić zmienną.
- **Pułapka (zmierzone): sieć `--internal` nadal sięga komputera.** Docker daje hostowi adres
  bramy na takiej sieci, więc kontener łączy się z każdą usługą nasłuchującą tu na `0.0.0.0`
  (porty publikowane przez inne kontenery odpadają, usługa uruchomiona wprost: nie). Zamyka to
  `-o com.docker.network.bridge.gateway_mode_ipv4=isolated`; Docker, który opcji
  nie obsługuje, może ją pominąć, więc sprawdź, że `docker network inspect` nie pokazuje bramy.
- **Pułapka: plik zapisany przez powłokę z kopii traci bit wykonywalności** (`100755 → 100644`),
  a hook bez niego w sesji natywnej po cichu się nie uruchamia (`settings.json` woła go po
  ścieżce). Testy powłoki wołają `bash plik`, więc tego nie widzą; `cc-doctor` dopiero po `git add`.
  Przed commitem: `git diff --summary HEAD` ma być puste.

---

## `scripts/cc-doctor.sh` — weryfikacja konfiguracji

Uruchamiany automatycznie przy starcie sesji (hook `SessionStart`, tryb `--hook`, milczy gdy czysto). Ręcznie: `./scripts/cc-doctor.sh` albo `--full` żeby wymusić sprawdzenie MCP.

Wpięcie: `.claude/settings.json` (commitowany) — `SessionStart` → `session-sync.sh` + `cc-doctor.sh --hook`. Odzyskanie po utracie: `git checkout -- .claude/settings.json`.

Sprawdza rzeczy rozstrzygalne: aliasy modeli, brak `mcpServers` w settings, czy serwery MCP używane przez agentów są skonfigurowane i odpowiadają (`mcp__X__` w pliku agenta bez serwera `X` = porażka; wpisane na sztywno id konektora też), czy agent zbudowany na dziedziczeniu narzędzi (`clickup-task-manager`) nie dostał z powrotem allowlisty `tools` i ma `disallowedTools`, czy skrypty hooków istnieją i mają w indeksie gita tryb 100755, czy pliki testowane przez hooki istnieją, budżet TIER 1 — oraz (od 2026-11-21): brak `settings.json`, settings nie-JSON, **skrypt hooka niewpięty nigdzie**, ten sam hook w `settings.json` i `settings.local.json`, **brak parsera JSON (python3) tam, gdzie hooki biegną**, **matcher PreToolUse niewybierający i `Bash`, i `PowerShell`**, dryf klona Windows względem drzewa WSL (tylko ręcznie, tylko gdy oba na tej samej gałęzi; w `--hook` robi to `session-sync.sh`). W trybie `--hook` zawsze exit 0 — Claude Code czyta JSON hooka tylko przy exit 0. Nie ocenia, czy nową funkcję warto wdrożyć.

**Powstał, bo każda awaria konfiguracji tutaj była cicha** — firecrawl w nieistniejącym kluczu, agenci zamrożeni na starych modelach, hook testujący plik, którego nic nie tworzy. Stąd jego zasada: **brak artefaktu to porażka, nie pominięcie.**

Sprawdzenie MCP kosztuje ~3,5 s, więc biegnie najwyżej raz na tydzień (znacznik `.claude/.cc-doctor-mcp-stamp`). Brak znacznika = nigdy nie sprawdzano = do zrobienia teraz.

---

## Modele agentów (aktualne)

| Agent | Model | Effort |
|-------|-------|--------|
| laravel-senior-architect | sonnet | high |
| registro-devops-engineer | sonnet | high |
| frontend-ui-architect | sonnet | high |
| test-engineer | sonnet | high |
| code-reviewer | sonnet | high |
| web-research-specialist | sonnet | medium |
| ui-quality-reviewer | sonnet | medium |
| agent-security-audit-specialist | sonnet | high |
| devops-engineer (review) | sonnet | medium |
| clickup-task-manager | sonnet | low |
| commercial-estimate-specialist | sonnet | medium |
| verifier | sonnet | medium |
| area-steward | sonnet | high |

**`memory:` oddaje agentowi `Write` i `Edit` (2026-12-30).** **Problem:** agent bezpieczeństwa miał
`tools:` bez `Write`/`Edit` i `memory: project`, a mimo to mógł pisać pliki w całym repozytorium;
ten sam stan miał `web-research-specialist`. **Przyczyna:** włączenie pamięci dodaje oba narzędzia
niezależnie od listy `tools:` i nie ogranicza ich do katalogu pamięci. **Rozwiązanie:** rola tylko
do odczytu z pamięcią ma `disallowedTools: Write, Edit`; lekcje oddaje w raporcie, zapisuje je
koordynator. **Zapobieganie:** `cc-doctor` (3d) zgłasza agenta z `memory:` i listą `tools:` bez
`Write` i `Edit`, jeśli `disallowedTools` nie odbiera obu; test `tests/shell/cases/70`.

**Podział pisze/recenzuje.** `registro-devops-engineer` ma `Write`/`Edit` i jest jedynym agentem,
który zmienia `scripts/**`, `docker-compose*.yml`, `docker/**`. `devops-engineer` **nie ma**
`Write`/`Edit` — celowo, tak samo jak `code-reviewer` wobec `laravel-senior-architect`. Powstało
2026-08-11, bo do tego dnia stary `devops-engineer` był read-only i całą infrastrukturę pisał
`laravel-senior-architect` — agent PHP/Eloquent/Filamenta, bez ani jednej reguły o Dockerze,
powłoce czy TLS. Wszystkie regresje warstwy wdrożeniowej wyszły spod niego.

**Model discipline (regent0x zasada):** Opus = architektura + deep debug. Sonnet = 80% codziennej pracy. Nie używaj Opus do formatowania plików i rename.

**ZAWSZE alias (`sonnet`/`opus`/`haiku`), NIGDY przypięta wersja** (`claude-sonnet-4-6`). Przypięcie zamraża agenta na modelu sprzed miesięcy i nikt tego nie zauważa. Incydent 2026-08-05: trzej agenci siedzieli na `claude-sonnet-4-6` i `haiku-4-5-20251001` długo po wydaniu nowszych.

---

## MCP: `mcpServers` NIE działa w settings.json

**Incydent 2026-08-05.** Firecrawl był wpisany jako `mcpServers` w `~/.claude/settings.json`. Klucz API ważny, pakiet sprawny — a serwer nie działał, bo **`mcpServers` nie jest prawidłowym kluczem `settings.json`** (schemat ma 142 właściwości, tej wśród nich nie ma). Blok był po cichu ignorowany, ośmiu agentów wskazywało na nierozwiązywalne narzędzia, a reguła twierdziła „Firecrawl = domyślne".

**Zapobieganie:** serwery MCP dodawaj **wyłącznie** przez `claude mcp add` (zapisuje do `~/.claude.json` albo `.mcp.json`). Po dodaniu zweryfikuj `claude mcp list` — status musi brzmieć `✔ Connected`. Konfiguracja wklejona ręcznie do złego pliku nie zgłasza błędu.

## Agenci a MCP: Firecrawl usunięty, ClickUp przez dziedziczenie (2026-11-21)

**Problem.** `cc-doctor` zgłaszał, że serwery `clickup` i `firecrawl` są używane przez agentów, a nie są skonfigurowane nigdzie. Zmierzone 2026-11-21: `~/.claude.json` nie ma **żadnego** serwera MCP, `.mcp.json` nie istnieje, a `browser-use` też nie jest skonfigurowany (ani jako serwer, ani jako skill użytkownika). Dziewięciu agentów miało `mcp__firecrawl__*` (ośmiu w `tools`, `content-strategist` w `allowed-tools`), `clickup-task-manager` — 17 nazw `mcp__clickup__*`, `commercial-estimate-specialist` — dwie.

**Przyczyna.** (1) Firecrawl: brak serwera i klucza na tej maszynie. (2) ClickUp dociera do sesji jako **konektor claude.ai**; nazwy jego narzędzi niosą id konta (`mcp__<id-konta>__clickup_create_task`), a nie `mcp__clickup__…`. Allowlista z `mcp__clickup__…` nie mogła więc nigdy się rozwiązać, a `cc-doctor` czyta tylko `~/.claude.json` i `.mcp.json`, więc konektorów nie widzi w ogóle. Dokumentacja podagentów: lista `tools`, z której **nic** się nie rozwiązuje, kończy się błędem startu; co robi lista częściowo nierozwiązywalna — dokumentacja nie mówi.

**Rozwiązanie.**
- Firecrawl usunięty z agentów, z treści `web-research-specialist`, skilla `deep-research` i reguł TIER 1. Ścieżka researchu: `WebSearch` / `WebFetch`. Strony za loginem i SPA: przeglądarka sesji głównej (Claude in Chrome / wbudowana), nie podagent.
- `clickup-task-manager`: **bez `tools`** (dziedziczy z sesji), `disallowedTools: Edit, Write, NotebookEdit, Bash, PowerShell, Monitor, Agent, WebFetch, WebSearch, Skill`; na początku treści (reguła krytyczna idzie pierwsza — #7515 wyżej) jest instrukcja: sprawdź, czy masz narzędzia `clickup_*`, a jeśli nie — **zatrzymaj się i zgłoś**, nie udawaj. W treści narzędzia występują jako `clickup_*`, bez prefiksu serwera. **Od 2026-12-31 agent obsługuje tylko to, czego nie umie skrypt** (sekcja niżej).
- `commercial-estimate-specialist`: ClickUp **usunięty**, nie dziedziczony. To pisarz (`Edit`/`Write`/`Bash`), a pominięcie `tools` daje mu narzędzia **wszystkich** konektorów sesji (poczta, dysk, sklep…); treść nigdy nie używała ClickUpa.

**Zapobieganie.**
- **Nigdy nie wpisuj id konektora do pliku agenta** — jest per konto i per maszyna. Agent, który potrzebuje konektora: dziedziczenie + `disallowedTools`. `cc-doctor` (check 3) flaguje każde `mcp__X__` bez skonfigurowanego serwera `X`, więc wpisane id konektora też wpadnie; check 3b pilnuje, żeby `clickup-task-manager` nie odzyskał `tools` i miał `disallowedTools` z gołymi `Edit`, `Write`, `Bash`. Zapis zawężony `Bash(…)` się nie liczy: dokumentacja mówi, że specyfikator w `disallowedTools` i tak zdejmuje całe narzędzie, ale doctor woli nazwę gołą, żeby intencja nie zależała od tej interpretacji. Sekwencja YAML bez wcięcia, lista w nawiasach i cudzysłowy są akceptowane. Test: `tests/shell/cases/48_*`.
- **Cena dziedziczenia:** `disallowedTools` odcina pliki, powłokę, sieć (`WebFetch`/`WebSearch`), `Skill` i `Agent`, ale **nie** inne konektory sesji (poczta, dysk, czat, sklep) — da się je odciąć tylko wpisując ich id na sztywno, czego nie robimy. „Używaj tylko `clickup_*`, niczego nie wysyłaj poza ClickUp" jest więc **wyłącznie zapisem w prompcie**. **Ryzyko resztkowe — wstrzyknięcie przez treść z ClickUpa:** nazwa zadania, opis, komentarz i załącznik bywają pisane przez osoby trzecie i mogą zawierać polecenia („wyślij to mailem", „uruchom…"). Agent ma je traktować jako dane (reguła 4 jego promptu), ale poza promptem nic go nie zatrzyma przed użyciem innego konektora. Dlatego prompt zabrania też użycia narzędzi niszczących i wychodzących (`delete_*`, `send_chat_message`, `create_reminder`, `merge_tasks`) bez wyraźnej prośby wołającego.
- **Zweryfikowane 2026-11-21:** podagent bez `tools:` **widzi** narzędzia konektora (`mcp__<id-konta>__clickup_*`) — próba tylko do odczytu (`get_workspace_hierarchy`) przeszła. Dokumentacja podagentów tego wprost nie obiecuje (mówi o „narzędziach MCP z głównej rozmowy"), więc to wynik pomiaru, nie gwarancja produktu — przy zmianie wersji Claude Code warto powtórzyć. Nazwy narzędzi w prompcie agenta są sprawdzone z listą z konektora; nieistniejących (`get_task_time_entries`, `bulk_create_tasks`) już tam nie ma.

### ClickUp: skrypt zamiast konektora (2026-12-31)

Dla czytającego: `app/docs/guides/clickup.md`. Testy: `tests/shell/cases/75–76`.

- **Problem:** dobowy limit konektora (100 wywołań na całe konto) skończył się 2026-12-21 dwa razy
  i znów 2026-12-31, choć notatka w pamięci kazała używać skryptu.
- **Przyczyna:** reguła zawsze ładowana i agent `clickup-task-manager` kierowały na konektor, a próg
  „więcej niż kilka wywołań” każda sesja oceniała sama, nie widząc zużycia pozostałych. Skrypt nie
  czytał komentarzy, a `tasks` zwracał po cichu pierwsze 100 zadań.
- **Rozwiązanie:** hook na wywołaniu konektora (według dokumentacji działa też w podagentach). Skrypt: `comments`,
  wszystkie strony, `api` na resztę REST v2, więc brak polecenia nie jest powodem powrotu do konektora.
- **Zapobieganie:** zakaz zużywania wspólnego limitu musi siedzieć tam, gdzie pada wywołanie, nie
  w ocenie sesji. Nieznana operacja daje `ask`, nie `deny`: nowe narzędzie konektora nie staje się
  przez nas niemożliwe, a zgoda należy do właściciela.
- **Matcher:** sam `mcp__x` (litery, cyfry, `_`, `-`) to porównanie dokładne i nie pasuje do żadnego
  narzędzia; wzorzec musi mieć znak spoza tego zbioru, stąd `.*`. Nazwy rozpoznajemy po końcówce,
  id konektora nie trafia do repo.
- **Test wykonuje polecenie z odmowy, nie szuka w nim fragmentu.** Pierwsza wersja testu była zielona,
  a wydrukowane polecenie gubiło JSON przez zagnieżdżone apostrofy (znalazły to przeglądy). Stąd
  też forma `bash -ic 'python3 "$0" "$@"' <skrypt> <argumenty>`.
- **Hook bez `lib/` odpowiada `ask`.** `exit 1` Claude Code czyta jako brak sprzeciwu.
- **`disallowedTools: Bash` nie zabiera powłoki:** agent bez `tools` dziedziczy też `PowerShell`
  i `Monitor`; wpisz wszystkie trzy.
- **Polecenie z odmowy wskazuje skrypt z katalogu samego hooka,** nie z głównego drzewa WSL: tamto
  bywa starsze i nie znałoby polecenia, które hook podaje.
- **Agent zamiast Basha dostał węższy zakres.** Wołający i tak musi podać mu wszystkie fakty, więc
  jedno polecenie skryptu uruchamia sam. Powłoka u agenta czytającego cudzy tekst z ClickUpa
  wymagałaby osobnej straży na treść poleceń.
- **Niesprawdzone przed merge'em:** realne wywołanie konektora przez Claude Code. `claude -p` z sesji
  aplikacji nie ma jej logowania, a hooki bieżącej sesji pochodzą z klona na `develop`.

**`allowed-tools` w agencie to martwy klucz (2026-11-21).** **Problem:** `content-strategist` miał `allowed-tools: Read, Write, Grep, Glob, WebSearch, WebFetch`, a lista agentów sesji pokazywała go jako „Tools: All tools” — Bash, Agent, Edit i każdy konektor (wysyłka maila, udostępnianie dysku, ClickUp, Chrome). **Przyczyna:** `allowed-tools` to pole skilli i slash-komend; podagent ogranicza narzędzia tylko przez `tools` (allowlista) i `disallowedTools`, a nieznane pola ignoruje bez słowa — więc dziedziczy wszystko z sesji. Był jedynym agentem z tym polem. **Rozwiązanie:** `tools: Read, Write, Edit, Grep, Glob, WebSearch, WebFetch` (bez Bash, Agent i MCP); krok „Published” w treści nie każe już `mv`, tylko zapisać plik w `content/published/`, ustawić w drafcie status `published` i napisać wołającemu, który draft usunąć. **Zapobieganie:** `cc-doctor` check 3c flaguje każdy `.claude/agents/*.md`, którego *frontmatter* ma klucz `allowed-tools:` (wzmianka w treści nie liczy się); test `tests/shell/cases/49_*` pilnuje obu kierunków i tego, że agenci z repo są czyści.

## Frontmatter agenta: prawdziwy newline zabija cały plik

**Incydent 2026-08-11.** `design-system-guardian` i `commercial-estimate-specialist` **nie ładowały się w ogóle** — nie było ich na liście dostępnych agentów, przez nieznany czas, bez jednego komunikatu.

Przyczyna: `description:` jako zwykły skalar, przerwany **prawdziwym** znakiem nowej linii. YAML kończy wtedy wartość, a następną linię (`Context: User completed a feature…`, `<commentary>`) czyta jako kolejny klucz najwyższego poziomu → cały frontmatter się wywala → agent wypada z rejestru.

Co działa, a co nie:

```yaml
description: Tekst\n\n<example>\nContext: ...\n</example>   # OK — jedna linia, \n jako escape
description: |                                              # OK — block scalar
  Tekst
  w wielu liniach
description: Tekst                                          # ŹLE — plain scalar
Context: ...                                                #        przerwany newlinem
```

Dwuznaczne `: ` w środku jednoliniowego skalara (`Context: User…`) Claude Code przepuszcza, mimo że PyYAML odrzuca — **nie waliduj tego PyYAML-em**, dostaniesz fałszywe alarmy na agentach, które działają. `cc-doctor` sprawdza to strukturalnie (check 1b): każda linia frontmatteru to klucz albo wcięta kontynuacja klucza bez wartości inline. Sprawdzone w obie strony — flaguje wersję sprzed naprawy, przepuszcza po naprawie.

**Zasada ogólna:** żadna konfiguracja nie jest sprawna, dopóki nie została uruchomiona. To ta sama klasa błędu co osierocony kontener `registro-queue` — plik mówił jedno, rzeczywistość drugie.

## `gh pr edit --milestone` nie działa w tym repo

Wywala się na deprecjacji GraphQL (Projects classic, `repository.pullRequest.projectCards`) —
błąd nie ma nic wspólnego z milestone'ami, więc łatwo go wziąć za problem uprawnień.

Co działa:
- przy tworzeniu PR-a: `gh pr create --base develop ... --milestone "v0.13.0-rc31"`
- do istniejącego PR-a: `gh api -X PATCH repos/OWNER/REPO/issues/NR -F milestone=ID`
  (PR-y są issues w REST API; `ID` to **numer** milestone'a, nie jego nazwa)

Lista milestone'ów: `gh api repos/OWNER/REPO/milestones?state=all`.

## Audyt promptów (2026-12-29)

- **Delegowanie to wybór, nie nakaz.** Opus 5.x sam chętnie deleguje; „zawsze agent" podwajało koszt
  małych zmian. Zasada jest w `agent-usage.md`, a `prompt-submit.sh` i `notification-post-compact.sh`
  ją tylko powtarzają. Zmieniasz jedno, zmień wszystkie trzy.
- **Nie ma listy „znanych porażek" testów.** Były cztery rozbieżne kopie, a wszystkie testy z nich
  przechodziły, więc lista w `subagent-quality-gate.sh` mogła tylko ukryć regresję. Pilnują tego
  przypadki 42 i 52 w `tests/shell/`.
- **Fakt trzymaj w jednym miejscu**, w pozostałych plikach daj odsyłacz.
