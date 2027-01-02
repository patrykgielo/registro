# Obszar 17: Infrastruktura i wdrożenia

**Poziom ryzyka:** krytyczny ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 2.01.2027.

Wszystko między zmergowanym commitem a działającą stroną: obrazy, stosy Docker Compose, nginx,
skrypty serwerowe, kopie, certyfikaty i GitHub Actions. Dzięki temu wypożyczalnia ma swój panel
i stronę pod własnym adresem, a klient może z nich korzystać także po wydaniu nowej wersji.

## Granice

**Należy:** `Dockerfile`, `Dockerfile.base`, `docker/**`, `docker-compose*.yml`, `scripts/**`
(oprócz `clickup.py`, `generate-theme.js` i `metrics/`), `tests/shell/**`, `.github/workflows/**`, `.githooks/**`,
haki Claude Code w `.claude/settings.json` i `.claude/hooks/`, pliki `.env*.example`.

Są dwa układy produkcyjne z jednego `docker-compose.prod.yml`: stos wspólny (wiele firm, pusty
`TENANT_SLUG`) i stos jednej firmy za wspólnym brzegiem (`docker-compose.edge.yml`, własna baza
i wolumeny).

| Sąsiad | Gdzie się stykają |
|---|---|
| 15. Wielofirmowość | zmienne `TENANT_SLUG`, `TENANT_HOSTS`, `APP_DOMAIN`; nagłówek `X-Tenant` z nginx; polecenia `tenants:hostnames`, `registro:tenant-provision`, `registro:tenant-provisioned` |
| 11. Maile i powiadomienia | usługi `horizon` i `scheduler`, `config/horizon.php`, zmienne `MAIL_*` |
| 14. Wygląd | etap `npm run build` w `Dockerfile` |
| 13. Ustawienia | `AppServiceProvider` (poczta z bazy), seedery ustawień i ról przy instalacji |

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `Dockerfile`, `Dockerfile.base` | obraz aplikacji (assety z Node, PHP-FPM, użytkownik `laravel`) na przypiętym obrazie bazowym |
| `docker/entrypoint.sh` | czeka na bazę, synchronizuje `public/` do wolumenu, buduje cache; migracji nie uruchamia |
| `docker-compose.prod.yml` | `app`, `mysql`, `redis`, `nginx`, `horizon`, `scheduler`; wolumeny i zmienne |
| `docker-compose.yml` | stos lokalny: dodatkowo `node` i `mailpit` |
| `docker-compose.edge.yml`, `docker-compose.legacy-public-ports.override.yml` | brzeg (porty publiczne) i porty stosu wspólnego bez brzegu |
| `docker-compose.staging.yml`, `.dev.yml`, `.docs.yml`, `.worktree.yml` | staging, wariant dev, portal dokumentacji, testy w katalogu roboczym |
| `docker/nginx/**` **(gorący)** | konfiguracje lokalne, produkcyjne (szablony HTTP, TLS, jednej firmy) i brzegu; nagłówki bezpieczeństwa |
| `scripts/server/apply.sh` | instalacja i każde kolejne wydanie stosu jednej firmy |
| `scripts/release/build-server-package.sh`, `scripts/server/package.manifest` | paczka wydania na serwer i jedyny spis jej plików |
| `scripts/server/install-release.sh`, `place-release-files.sh` | instalacja paczki; kopiowanie plików i przejście z klona |
| `scripts/server/deploy.sh` | `deploy`, `rollback`, `status` stosu wspólnego (wymuszone polecenie SSH) |
| `scripts/setup-production-server.sh`, `scripts/deploy-init.sh` | przygotowanie maszyny; pierwsza instalacja stosu wspólnego |
| `scripts/server/tenant-backup.sh`, `tenant-restore.sh` | kopia bazy i plików (restic); odtworzenie próbne albo na żywo |
| `scripts/server/sync-certificate.sh`, `check-certificate-expiry.sh`, `tenant-check.sh` | certyfikat, alarm wygasania, audyt stosów |
| `scripts/local/start-wsl.ps1`, `up.sh`, `worktree-stack.sh` | start lokalny i kontenery testowe katalogów roboczych |
| `scripts/ci/pr-docs-only.sh`, `test-shards.sh` | decyzja o pominięciu testów i podział na shardy |
| `.github/workflows/test.yml`, `deploy-production.yml` | bramka PR; ręczne budowanie i wdrożenie |
| `.github/workflows/RELEASE_PROCESS.md` | gałęzie `develop` → `staging` → `main`, tagi |
| `.claude/hooks/pre-tool-use.sh` | blokady poleceń Claude Code |
| `app/Providers/AppServiceProvider.php` **(gorący)** | rejestracje usług, limity, poczta z bazy, izolacja firm w Livewire |
| `composer.lock`, `package-lock.json` **(gorące)** | wersje zależności w obrazie |

Skrypty `deploy.sh`, `deploy-update.sh` i `release.sh` w korzeniu `scripts/` to starsza rodzina;
bieżące ścieżki serwerowe są w `scripts/server/`. W korzeniu leżą też bieżące narzędzia, m.in.
`cc-doctor.sh`, `test-concurrency.sh`, `architecture-facts.sh`.

## Niezmienniki

| # | Co musi pozostać prawdą | Skąd | Test |
|---|---|---|---|
| 1 | Wdrożenie na działającą bazę nie uruchamia `db:seed` bez `--class=` (`DatabaseSeeder` niesie dane deweloperskie) | `deployment.md` | brak testu |
| 2 | Testy nie dotykają bazy roboczej: SQLite ustawiają `.env.testing` i `phpunit.xml`, a zmienne `DB_*` kontenera są od nich silniejsze, więc kontener testowy nie może nimi wskazywać na MySQL | `deployment.md` | dla kontenerów katalogów roboczych `tests/shell/cases/64_gate_and_git_hooks_use_the_worktree_container.sh`; dla stosu głównego brak testu |
| 3 | Claude Code nie uruchomi `migrate:fresh`, `reset`, `refresh` ani `db:wipe` | `pre-tool-use.sh` | `38_hooks_parse_json_without_jq.sh`, `39_pretooluse_resolves_command_target_tree.sh`, `46_pretooluse_guards_the_powershell_tool.sh` (`fresh`, `refresh`, `db:wipe`); `reset`: brak testu |
| 4 | `FILESYSTEM_DISK` to `public` (albo `s3`); bez zmiennej `config/filesystems.php` bierze `local` | `deployment.md` | wpisanie `local` przez Claude: przypadki `39`, `46`; wartość w plikach compose i `.env`: brak testu |
| 5 | `APP_KEY` stosu nie zmienia się po instalacji (szyfruje dziennik audytu) | `tenant-apply.md`, `apply.sh` (`.env.secrets`) | brak testu |
| 6 | Funkcja `force_clear_flag` w `apply.sh` i `deploy.sh` zdejmuje flagę konserwacji bez `docker compose`; `deploy.sh` dochodzi do niej dopiero po wczytaniu `.env` z `REDIS_PASSWORD` i `APP_URL` | `ci-cd-troubleshooting.md` | `03_apply_force_clear_flag_no_compose.sh`, `04_deploy_force_clear_flag_no_compose.sh` (sama funkcja, nie cała ścieżka skryptu) |
| 7 | Stos jednej firmy z niezgodnym `TENANT_SLUG` albo cudzą bazą nie wraca z konserwacji | `apply.sh` | wykrycie: `TenantProvisioningGuardsTest` (`test_assert_fails_when_the_database_was_provisioned_but_the_container_lost_its_tenant_slug`, `test_assert_fails_when_the_container_is_pointed_at_another_tenants_database`); przerwanie `apply`: `10_apply_provision_assert_not_fatal.sh`; pozostanie w konserwacji: brak testu |
| 8 | Ponowne wydanie nie nadpisuje szablonów maili zmienionych przez firmę | `ProvisionTenantCommand` | `TenantProvisionCommandTest::test_rerunning_the_command_does_not_overwrite_a_customized_email_template` |
| 9 | Nieodczytane źródło nazw nie kurczy certyfikatu; zatrzymany stos jednej firmy zachowuje swoje nazwy (z `.env`), a zatrzymany stos wspólny nie wnosi żadnych | `sync-certificate.sh` | `05_sync_cert_legacy_probe_failure_aborts.sh`, `06_sync_cert_stopped_tenant_contributes_hosts.sh`, `07_sync_cert_no_empty_domain_arg.sh`; nieczytelny `.env` firmy i pusta lista nazw: brak testu |
| 10 | Odtworzenie na żywo wymaga potwierdzenia slugiem, dzieje się w jednym oknie konserwacji, a błąd bazy zatrzymuje fazę plików | `tenant-restore.sh` | `13_…requires_confirm_slug`, `16_…maintenance_wraps_both_phases`, `17_…skip_db_still_enters_maintenance`, `18_…db_failure_aborts_before_files` |
| 11 | Kopia wolumenów plików uruchamia obraz aplikacji z `--entrypoint` (entrypoint odmawia roota) | `ci-cd-troubleshooting.md` | `01_tenant_backup_stage_volume_entrypoint.sh`, `02_apply_stage_volume_entrypoint.sh` |
| 12 | Kolejki konsumuje Horizon (bez usługi `queue`); w `docker-compose.prod.yml` czyta on publiczne pliki tylko do odczytu | `ci-cd-troubleshooting.md` | montowanie: `37_horizon_storage_public_mount.sh`; brak usługi `queue`: brak testu |
| 13 | nginx startuje, gdy kontener za nim nie odpowiada na nazwę (upstream przez zmienną) | `docker/nginx/**` | `19_nginx_no_hardcoded_proxy_upstream.sh` (tylko `default.conf` i `app.staging.conf`); konfiguracje produkcyjne i brzegu: brak testu |
| 14 | PR do `develop` uruchamia cały zestaw Unit i Feature (poza PR z samą dokumentacją), a bramka wdrożenia używa silników bazy i Redisa z produkcji | `test.yml`, `deploy-production.yml` | `30_deploy_production_db_engine_matches_prod.sh`, `53_ci_pr_docs_only_classifier.sh`, `54_ci_phpunit_shards_partition.sh`, `55_ci_test_workflow_gate_wiring.sh` |
| 15 | Edycja pliku compose nie zmienia działających kontenerów: po zmianie trzeba je odtworzyć i porównać z `config --services` | `deployment.md` | brak testu |
| 16 | Serwer dostaje pliki jednego wydania z paczki, nigdy klon; plik spoza `package.manifest` na serwer nie trafi, a niekompletna paczka niczego nie zmienia | `server-package.md` | `77_…`, `78_…`, `80_…`, `81_…` |
| 17 | Przejście z klona na paczkę nie rusza plików, których git nie śledzi, i nie dotyka klona stosu wspólnego | `server-package.md` | `79_clone_becomes_package_without_data_loss.sh` |
| 18 | Obraz i paczka nie zawierają dokumentacji, konfiguracji agentów ani nazw naszych maszyn i domen | `server-package.md` | `77_…`, `82_image_context_carries_no_docs_or_tooling.sh` |

Przypadki bez ścieżki leżą w `tests/shell/cases/`.

## Testy obszaru

```bash
bash tests/shell/run.sh          # wszystkie przypadki z tests/shell/cases/ (01–82)
docker compose exec -T app ./vendor/bin/pint --test
docker compose exec -T app php artisan test --parallel
bash scripts/test-concurrency.sh # osobny, jednorazowy mysql:8.0
```

- Testy powłoki uruchamia się ręcznie. Część przypadków
  (np. `19`, `30`, `31`, `37`) stawia prawdziwe kontenery.
- PHPUnit dla obszaru: `tests/Feature/Onboarding/`, `tests/Feature/Console/ListTenantHostnamesCommandTest.php`,
  `tests/Feature/Security/TrustedProxiesAndHostsTest.php`, `tests/Unit/MigrationRollbackTest.php`.
- Obszar krytyczny: pełny zestaw, niezależny weryfikator, test odtwarzający przed poprawką.

## Kto dostarcza treść

| Co | Skąd |
|---|---|
| Strona „usługa niedostępna" na brzegu | domyślna z repozytorium (`docker/nginx/edge/tenant-pages/_default/503.html`); `apply.sh` kopiuje ją do `docker/nginx/edge/tenant-pages/<slug>/` w katalogu stosu wspólnego i nie nadpisuje istniejącej |
| Widoki konserwacji aplikacji | `resources/views/errors/maintenance-*.blade.php` (platforma) |
| Adresy strony firmy, dane właściciela przy instalacji | operator: parametry `apply.sh` |
| Hasła stosu | generowane przez `apply.sh`; poświadczenia poczty i bramek wpisuje operator |

## Reguły do przeczytania

- `.claude/rules/deployment.md` — zakazy i zmienne, które psują po cichu.
- `.claude/rules/ci-cd-troubleshooting.md` — przed zmianą w compose, skryptach lub workflow: pułapki z dowodami.
- `.claude/rules/git-workflow.md` — gałęzie i blokady.
- `.claude/rules/migrations.md` — migracje uruchamiane przy wdrożeniu, w tym dane referencyjne.
- `.claude/rules/tests.md` — poziomy testów i testy powłoki.
- `.claude/rules/architecture-models.md` — stos wspólny i dedykowany.
- `.claude/rules/claude-code-config.md` — przy zmianie haków.

## Dokumentacja do aktualizacji przy zmianie

- `app/docs/deployment/instalacja-tenanta-od-zera.md` — ścieżka operatora.
- `app/docs/deployment/server-package.md`, `tenant-apply.md`, `tenant-compose-stack.md`, `edge-stack.md`, `base-image-split.md`.
- `app/docs/deployment/environment-variables.md` — nowa lub zmieniona zmienna.
- `.github/workflows/RELEASE_PROCESS.md` — zmiana przepływu wydania.
- `app/docs/guides/lokalny-start-wsl.md` — start lokalny.

## Jak to działa: rzeczy nieoczywiste

- **Workflowy.** Sam uruchamia się `test.yml` (PR do `develop`); pozostałe startują ręcznie. Push
  tagu niczego nie wdraża. Wdrożenie z `deploy-production.yml` przyjmuje istniejący tag i trafia na
  jeden skonfigurowany cel.
- **Dwie ścieżki wydania.** `deploy.sh` obsługuje stos wspólny (z klona repozytorium), `apply.sh` stos
  jednej firmy (z paczki w `/opt/registro/releases/<tag>/`, którą wcześniej kładzie `install-release.sh`).
  `apply.sh` robi zrzut bazy przed migracją (gdy MySQL stosu już działa) i kopię restic po wydaniu
  (`DEGRADED`, kod 5: wydanie działa, kopia się nie udała). Kopia wymaga zainstalowanego `restic`:
  bez niego krok jest pomijany z ostrzeżeniem w dzienniku. `rollback` w `deploy.sh` nie cofa schematu.
- **`.env` stosu firmy** jest przy każdym `apply` pisany od nowa. Wartości operatora trzyma się
  w `.env.bak-manual`, hasła w `.env.secrets`. Argument `[hosts]` podaje się przy każdym wydaniu: bez niego
  stos dostaje domyślną nazwę ze sluga.
- **Zmienne w compose wygrywają z `.env`.** Prefiksy Redisa, cache, sesji i Horizona wynikają z
  `TENANT_PREFIX` (pusty daje `registro-database-`, `registro-cache-`, `registro-session`, `registro_horizon:`); `SESSION_DOMAIN` jest przypięte jako puste.
- **`TRUSTED_PROXIES_CIDR`** ustawia się na podsieć brzegu; bez brzegu zostaje puste, `*` jest zakazane.
- **Pliki publiczne.** `app_public` to wolumen: entrypoint nadpisuje go zawartością obrazu, gdy
  `SYNC_PUBLIC_FROM_IMAGE=true`. Skrypty wydania sprawdzają zgodność manifestu przed zdjęciem konserwacji.
- **Pliki `*.local.conf`** nginx powstają z szablonów na serwerze i nie są śledzone przez git.
  Nagłówki bezpieczeństwa i CSP są powtórzone w konfiguracjach produkcyjnych aplikacji i w staging
  (lokalna nie ma CSP); zmianę wprowadza się w każdej.
- **Obraz bazowy** jest przypięty tagiem z odciskiem `Dockerfile.base`; `build-base-image.yml`
  buduje nowy, a linię `FROM` w `Dockerfile` zmienia się ręcznie.
- **Kolejki i harmonogram.** `Schedule::job` wykonuje się w `horizon`, `Schedule::command`
  w `scheduler`. Nową nazwę kolejki dopisuje się w `config/horizon.php`.
- **Haki repozytorium.** `pre-commit` sprawdza `down()` migracji w kontenerze; po merge i checkout
  zmiany migracji uruchamiają `migrate` w głównym katalogu. Blokady `.claude/hooks` wiążą
  sesje Claude Code, nie człowieka w terminalu.
- **Starter lokalny** nie uruchamia `node`, migracji, seederów ani builda.
