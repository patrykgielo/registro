# Agent Usage Rules - CRITICAL (TIER 1)

## Kiedy delegować

Deleguj pracę dużą albo niezależną (nowy feature, kilka warstw, równoległe wątki). Małą zmianę,
diagnozę i odczyt zrób sam. Najpierw przeczytaj regułę obszaru: 2026-03-14 pominięto Spatie roles → crash.

## Który agent do czego

| Zadanie | Agent |
|---------|-------|
| Laravel/PHP, Filament | `laravel-senior-architect` |
| Frontend, Blade, Tailwind, UI | `frontend-ui-architect` |
| Testy, PHPUnit, TDD | `test-engineer` |
| Skrypty, Docker, nginx, certy, CI, serwer | `registro-devops-engineer` |
| Review infrastruktury | `devops-engineer` |
| Web research, docs | `web-research-specialist` |
| Przegląd kodu i bezpieczeństwa (oba OBOWIĄZKOWE); pytania o security | `code-reviewer`, `agent-security-audit-specialist` |
| ClickUp | `clickup-task-manager` |
| Przegląd UI | `ui-quality-reviewer` |
| Dowody z raportu (ryzyko wysokie+) | `verifier` |
| Karta obszaru a kod | `area-steward` |

**Research:** `WebSearch`/`WebFetch`. Loginy, SPA: przeglądarka sesji głównej (Claude in Chrome).

**Modele:** wszyscy agenci na aliasach (`sonnet`/`opus`/`haiku`), nigdy przypięta wersja — szczegóły i tabela w `claude-code-config.md`.

**Claude sam NIE uruchamia `/code-review` ani `/verify`** — wywołuj jawnie (szczegóły: `claude-code-config.md`).

## Typowy podział, gdy delegujesz

| Akcja | Zwykle |
|-------|---------|
| Nowy feature | `Explore` → `laravel-senior-architect` |
| Bug fix | `Explore` (root cause) → fix |
| Frontend nowy | `web-research-specialist` → `frontend-ui-architect` |
| Frontend modyfikacja | `Explore` → `frontend-ui-architect` |

## Weryfikacja NIE dotyka dev-bazy

Tinker **tylko do odczytu**. Zapis do dev-MySQL zabroniony — także „na chwilę, zaraz cofnę".

**Gdy musisz zobaczyć realną wartość:** tymczasowy `fwrite(STDERR, ...)` w teście i
`docker compose exec -T app php artisan test` (SQLite). Nigdy `tinker --execute` z `factory()->create()`
— zagnieżdżone fabryki tworzą więcej wierszy, niż widzisz.

**Sprzątanie agenta weryfikuj LICZNIKIEM, nie jego raportem.** Dwa razy raport brzmiał „usunąłem
wszystko" i dwa razy zostawała sierota: 2026-08-07 (audytor dopisał rolę realnemu super-adminowi),
2026-08-12 (fabryka zrobiła DWÓCH userów w tej samej sekundzie, agent skasował jednego). Policz
wiersze przed i po oraz `WHERE created_at >= NOW() - INTERVAL 3 HOUR` po wszystkich tabelach.

## Bounded Retry — Auto-Fix Loops

Ten SAM błąd/test 3 razy bez postępu (identyczny błąd, brak zmiany w diffie) → STOP, zgłoś
człowiekowi. Licz per konkretny błąd, nie per plik. Inny próg niż `feedback_stop_and_research`
(2 próby na NIEZDIAGNOZOWANYM problemie → research): tu błąd jest ZNANY, więc eskalacja, nie research.

## ClickUp

Tylko praca nad produktem. Zero ticketów o Claude, promptach, regułach.
