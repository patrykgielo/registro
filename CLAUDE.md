# CLAUDE.md - Registro Project

## PROCESS

For implementation tasks (the hooks enforce 2 and 4; 1 and 3 are on you):

1. **Delegate when it pays** — `laravel-senior-architect` (PHP) or `frontend-ui-architect` (UI) for large or independent work; do small changes yourself (`agent-usage.md`)
2. **feature/* branch ONLY** — PreToolUse hook blocks commits to develop/staging/main
3. **Pint + tests** — before commit, in Docker: the commands under Quick Commands
4. **Docs/rules AFTER** — Stop hook blocks completion if 5+ source files changed with 0 docs/rules updates

**Use `/implement <task>` for guided workflow with mandatory gates.**

---

## Rules System

`.claude/rules/_INDEX.md` (loaded every session) maps each rule file to its `paths` triggers.
Hooks that enforce this: `.claude/settings.json` (committed; on Windows they forward into WSL — see `claude-code-config.md`).

**Self-Learning Rules:**
- DOCUMENT every resolved error immediately (rules/docs)
- RESEARCH with web-research-specialist when unsure

---

## Project Stack

Stack is in `composer.json` / `package.json`; services in `docker compose config --services`.
**Filament v4 has namespace breaking changes** — see `filament.md`.

**Local:** https://registro.local:8444

**Note:** `test.yml` runs on every PR into `develop`; every other workflow is `workflow_dispatch` only (nothing deploys by itself). **UAT is live** — `srv1342834.hstgr.cloud`, app domain `registrolabs.com`. PreProd (`registroapps.com`) is a machine not yet bought. See `app/docs/deployment/instalacja-tenanta-od-zera.md`.

---

## Critical Rules (Universal)

### FILESYSTEM_DISK
```
ALWAYS: FILESYSTEM_DISK=public
NEVER:  FILESYSTEM_DISK=local (breaks uploads!)
```

### User Model
```php
$user->first_name  // OK
$user->last_name   // OK
$user->name        // OK (accessor)
$user->name = "x"  // FORBIDDEN (column doesn't exist!)
```

### Documentation Location

**Dwa żywe drzewa. Wybierz po RODZAJU treści, nie po pierwszym pasującym katalogu.**

| Rodzaj | Katalog |
|---|---|
| Techniczna, wdrożeniowa, architektura, ADR | `app/docs/` — żywy indeks w `app/docs/README.md` |
| **Biznesowa** — ścieżki klienta / pracownika / właściciela | `docs/business/` |
| Opisy funkcji utrzymywane obok biznesowych | `docs/features/` |
| Archiwum, nie dopisywać | `docs/archive/` |

`app/docs/business/` **nie istnieje** — nie twórz go. Dokument biznesowy to zawsze
para `.md` + `.en.md`, wpis w `docs/business/README.md` (i `README.en.md`) oraz wpis
w `nav` w `docs-site/mkdocs.yml`. Bez tego ostatniego plik nie jest publikowany przez
portal i dla czytelnika po prostu nie istnieje — build nie ostrzega.

**`docs/business/` NIE jest rejestrem usterek.** Te dokumenty opisują, jak produkt działa dla
klienta, właściciela i pracownika — i bywają materiałem, z którego prowadzi się prezentację.
Wpis „znany błąd, nienaprawiony" zabija taką rozmowę, zanim się zacznie.

| Rodzaj informacji | Gdzie |
|---|---|
| Jak z tego korzystać, co użytkownik zobaczy, jaki krok wykonać | `docs/business/` |
| Co jest zepsute, czego brakuje, co trzeba naprawić | **ClickUp** — backlog może tam być nieskończony |
| Dlaczego kod wygląda tak, a nie inaczej; pułapki dla programisty | `app/docs/`, `.claude/rules/` |

Ograniczenie produktu opisuj **jako krok do wykonania**, nie jako defekt: nie „dodanie oddziału
NIE umieszcza go na stronie", tylko „po dodaniu oddziału dopisz go do strony". Ta sama wiedza,
bez sugerowania, że produkt jest wadliwy.

Nie wstawiaj tam **identyfikatorów ani linków do ClickUpa** — to tracker wewnętrzny.

> Poprzednie brzmienie („ALL docs are in: app/docs/, NOT in: /docs/") było wykonywane
> dosłownie i 2026-08-27 wysłało całą dokumentację wielooddziałowości w złe drzewo.

---

## Kiedy Workflow / Agent Team / `/ship` / `/implement`

- **Mały fix, jeden-kilka plików** (typo, drobna poprawka, jeden bug) → `/ship` — builder → bounded retry (max 3 cykle) → code-reviewer, bez pełnego 7-gate procesu.
- **Nowy feature / zmiana architektury / 5+ plików** → `/implement` — pełny gated proces, dokumentacja obowiązkowa (Stop hook i tak to wymusi).
- **Duże, wieloobszarowe zadanie** (audyt bezpieczeństwa całego API, redesign wielu ekranów) → Agent Team, max 3 teammates — patrz `docs/guides/agent-teams.md`.
- **Dziesiątki niezależnych, równoległych sprawdzeń** (audyt N endpointów, deep research, przegląd wielu plików tym samym wzorcem) → Workflow tool.
- Nie odpalaj Workflow ani Agent Team na drobną poprawkę — to overkill i marnowanie tokenów na coś, co `/ship` załatwia w minutę.

## Quick Commands

```bash
# Start lokalnego stosu po restarcie Windows (PowerShell; szczegóły: app/docs/guides/lokalny-start-wsl.md):
#   powershell.exe -NoProfile -ExecutionPolicy Bypass -File "\\wsl.localhost\Ubuntu-24.04\var\www\projects\registro\app\scripts\local\start-wsl.ps1"
# Z terminala WSL: bash scripts/local/up.sh   (--status = tylko raport). Nigdy nie startuje `node`.

# OBOWIĄZKOWE po każdej zmianie Blade/CSS/JS — bez wyjątków!
docker compose exec -T app npm run build
# Jeśli po build nadal są stare style → plik public/hot blokuje → usuń go:
docker compose exec -T app rm -f public/hot

# Tests (in Docker — .env.testing forces SQLite)
docker compose exec -T app ./vendor/bin/pint --test && docker compose exec -T app php artisan test

# Szybko — bez grupy `slow` (formularz produktu, panel, import katalogu); domyślny zakres bramki SubagentStop:
docker compose exec -T app php artisan test --parallel --exclude-group=slow
# Pełny zestaw równolegle (~5 min) — gdy zmieniasz formularz produktu / zasoby Filament / import katalogu:
docker compose exec -T app php artisan test --parallel
```

---

## Key Documentation

| Topic | Location |
|-------|----------|
| Rules Index | `.claude/rules/_INDEX.md` |
| Full Docs | `app/docs/README.md` |
| Features | `app/docs/features/` |
| Filament v4 | `app/docs/guides/filament-v4-*.md` |
| Archived (legacy) | `docs/archive/` |

---

## REMINDER (bottom anchor — do not remove)

- **Delegate** large or independent work; do small changes yourself
- **DOCS/RULES AFTER** every implementation (Stop hook blocks you otherwise)
- **FILESYSTEM_DISK=public** always (never local)
- **User model:** first_name/last_name (no `name` column)
