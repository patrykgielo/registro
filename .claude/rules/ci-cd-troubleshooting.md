---
paths:
  - "docker-compose*.yml"
  - ".github/workflows/**"
  - "config/horizon.php"
  - "scripts/**"
---

# CI/CD Troubleshooting

Kroniki incydentów. Zasady zawsze-obowiązujące: `deployment.md`.

## Incydent 2026-02-15: Docker API version incompatibility

### Problem
```
docker: Error response from daemon: client version 1.40 is too old.
Minimum supported API version is 1.44, please upgrade your client to a newer version.
```

### Przyczyna
- GitHub Actions zaktualizowało Docker Engine na runnerach do v29.1 (9 lutego 2026)
- Docker 29 wymaga minimum API v1.44
- `getong/mariadb-action@v1.1` używało Docker client API v1.40
- Action jest porzucone (ostatni release: czerwiec 2024)

### Rozwiazanie
Zamieniono `getong/mariadb-action` na natywny `services:` block we WSZYSTKICH workflow files:

```yaml
services:
  mariadb:
    image: mariadb:10.11
    ports:
      - 3306:3306
    env:
      MYSQL_ROOT_PASSWORD: secret
      MYSQL_DATABASE: registro_test
    options: >-
      --health-cmd="mysqladmin ping -h127.0.0.1 -psecret --silent"
      --health-interval=5s
      --health-timeout=3s
      --health-retries=10
```

### Zapobieganie
- **NIGDY** nie uzywaj `getong/mariadb-action` - jest porzucone i niekompatybilne
- Zawsze uzywaj natywnych `services:` block dla baz danych w GitHub Actions
- Monitoruj github.com/actions/runner-images/issues dla breaking changes

Naprawione we wszystkich workflow files. Źródła: `actions/runner-images` issue 13474, blog Dockera o wersji 29.

---

## Incydent 2026-06-29: Dual Queue Worker — jobs niewidoczne w Horizonie

### Problem
`docker-compose.yml` i `docker-compose.dev.yml` miały jednocześnie service `queue` (`queue:work`) ORAZ service `horizon`. Oba przetwarzały te same kolejki (emails, reminders, analytics, default). Jobs złapane przez surowy `queue:work` były niewidoczne w dashboardzie Horizona — failed list, autoscaling i metryki były dla nich martwe. 3-tygodniowy backlog przeszedł niezauważony.

### Przyczyna
Horizon v5 wymaga bycia JEDYNYM konsumentem kolejek. Równoległy `queue:work` przechwytuje jobs poza instrumentacją Horizona.

### Rozwiazanie
- Usunięto service `queue` z obydwu plików compose (`registro-queue` container)
- `config/horizon.php` supervisor-1 już pokrywał wszystkie 4 kolejki — nie wymagał zmian
- Dodano `horizon:snapshot` do schedulera (`routes/console.php`) — wymagany przez Horizon dla metryk
- Rozszerzono `config/horizon.php waits` na wszystkie kolejki (analytics:120, emails:120, reminders:180)
- Podniesiono `memory_limit` mastera Horizona z 64 → 128 MB
- `HorizonServiceProvider::gate()` — zmieniono z "każdy zalogowany w non-prod" na `hasRole('super-admin')` we wszystkich środowiskach

### Zapobieganie
- **NIGDY** nie dodawaj service `queue` (queue:work) gdy działa Horizon — Horizon zarządza workerami sam
- `horizon:snapshot` MUSI być w schedulerze — bez tego wykresy metryk są puste
- `config/horizon.php waits` — musi obejmować WSZYSTKIE kolejki zdefiniowane w supervisors
- Dashboard Horizona wymaga roli `super-admin` — nie "każdy zalogowany"

---

## Incydent 2026-07-07: Dual Queue Worker Recurrence — orphaned container survived fix z 2026-06-29

Kontynuacja incydentu powyżej ("Incydent 2026-06-29: Dual Queue Worker"). Ten sam symptom (dwa równoległe konsumenty kolejek Redis) wrócił mimo że fix był już zmergowany do develop.

### Problem
Kontener `registro-queue` (image `app-queue`, utworzony 2026-06-16, RestartCount 129) działał nieprzerwanie przez ~3 tygodnie, przetwarzając `php artisan queue:work redis --queue=emails,reminders,analytics,default` — te same kolejki co Horizon. Potwierdzono w logach na żywo (2026-07-07 ~21:15): oba kontenery (`registro-queue` i `registro-horizon`) przetwarzały te same klasy jobów (`MarkCartsAbandonedJob`, `RecalculateDailyStatisticsJob`) w tych samych oknach czasowych.

### Przyczyna
Fix z 2026-06-29 usunął service `queue` z `docker-compose.yml`/`docker-compose.dev.yml`, ale nikt nie wykonał `docker stop`/`docker rm` na już działającym kontenerze `registro-queue`. Docker restart policy kontenera utrzymywał go przy życiu niezależnie od zawartości pliku compose — edycja YAML nie ma żadnego wpływu na kontenery, które już działają i nie zostały zrekoncyliowane przez `docker compose up`/`down`.

### Rozwiazanie
```bash
docker stop registro-queue && docker rm registro-queue
```
Zweryfikowano:
- `docker compose config --services` nie zawiera `queue` (mysql, app, nginx, node, redis, scheduler, horizon, mailpit)
- `grep -rn "queue:work" docker-compose*.yml` — brak wyników we wszystkich wariantach (`.yml`, `.dev.yml`, `.prod.yml`, `.staging.yml`)
- `php artisan horizon:status` → "Horizon is running" po usunięciu kontenera
- Logi `registro-horizon` po usunięciu pokazują pojedyncze (nie zdublowane) przebiegi jobów

### Zapobieganie
- **Edycja `docker-compose.yml` NIE WYSTARCZY** żeby naprawić już działający system. Kontener z własnym restart policy przetrwa niezależnie od pliku compose w nieskończoność, dopóki nie zostanie jawnie zatrzymany.
- Po usunięciu service z pliku compose ZAWSZE wykonaj jedno z:
  - `docker stop <container> && docker rm <container>` (targeted removal), lub
  - `docker compose down && docker compose up -d` (pełna rekoncyliacja — usuwa wszystkie orphany na raz; Docker Compose też ostrzega o `orphan containers` przy `docker compose up` jeśli kontener nie odpowiada żadnemu service)
- Po każdej zmianie w `docker-compose*.yml` usuwającej service: sprawdź `docker ps -a` i porównaj z `docker compose config --services` — cokolwiek działa, a nie jest na liście, to orphan do usunięcia
- Zob. też: Incydent 2026-06-29 (ten sam plik, powyżej) — root cause dual-consumer był ten sam, ale tam problem był w pliku compose; tutaj problem był w LIVE środowisku które nigdy nie zostało zrekoncyliowane z poprawionym plikiem

---

## Incydent (znaleziony w review, nie shipped): `docker compose run` w forced-command recovery path

`scripts/server/deploy.sh`'s `force_clear_flag()` (task 4, stack-per-tenant epic) przeszedł przez
DWIE wersje. Pierwsza szukała wolumenu `storage-framework` ręcznie (`docker volume ls --filter
label=com.docker.compose.project=...`) i odmawiała działania przy 0 lub 2+ trafieniach — słusznie
(nie zgadywać przy czymś destrukcyjnym), ale zostawiało to zero ścieżki odzyskania przez forced
command, gdy dopasowanie zawiodło.

Druga wersja (poprawka na powyższe) zamieniła to na `docker compose -f "$COMPOSE_FILE" run --rm
--no-deps --entrypoint rm app -f <plik>` — i to była REGRESJA złapana w code review, nie shipped.
**KAŻDA subkomenda Compose (`run`, `config`, `ps`) interpoluje CAŁY plik przed wyborem serwisu** —
`docker-compose.prod.yml` ma `${APP_KEY:?}`/`${APP_DOMAIN:?}`/`${REDIS_PASSWORD:?}`, więc
zblankowany/zepsuty `.env` wywala `docker compose run` na etapie interpolacji, ZANIM `--entrypoint
rm` się wykona — dokładnie ten scenariusz ("hasło zblankowane złą edycją"), dla którego funkcja
istnieje, i dokładnie ten sam root cause, który już wywala primary path
(`docker compose exec -T app php artisan up`). Zweryfikowane: `docker compose run` z pustym
`REDIS_PASSWORD` → `error while interpolating x-app-env.REDIS_PASSWORD: required variable ... is
missing a value` — kod wyjścia 1, PRZED jakąkolwiek próbą `rm`.

**Finalny fix: nie pytaj Compose o nic.** Nazwa wolumenu jest OBLICZANA (nie wyszukiwana): Compose
nazywa wolumeny deterministycznie jako `${project}_${volume-key}`, a `project` to
`${TENANT_PREFIX:-registro}` — czytane samym `grep` z `.env` (ta sama technika co `status` action),
nie wymaga interpolacji CAŁEGO pliku. `docker volume inspect` (surowy docker, nie compose)
potwierdza istnienie PRZED dotknięciem — `docker run -v nazwa:/path` na nieistniejącej nazwie CICHO
TWORZY pusty wolumen, co dałoby fałszywy sukces bez realnego usunięcia flagi. Zweryfikowane
end-to-end pod zepsutym `.env` (puste `REDIS_PASSWORD`): flaga usunięta poprawnie.

**Zasada:** w forced-command recovery path (SSH restricted command, brak dostępu do surowego docker
poza zdefiniowaną gramatyką) — NIGDY `docker compose <cokolwiek>` jeśli plik ma choć jeden
`${VAR:?}`. Kompozycja subkomend Compose nie ma trybu "zignoruj resztę pliku, obchodzi mnie tylko
ten serwis" — interpolacja jest zawsze całościowa. Pełny opis + obie weryfikacje (bug i fix, oba pod
tym samym zepsutym `.env`): `app/docs/deployment/tenant-compose-stack.md`.

---

## Incydent (znaleziony przez faktyczne uruchomienie, nie shipped): `apply.sh` — 6 bugów w jednej sesji walidacji

Task 6 (`scripts/server/apply.sh`, `tenant-check.sh`, `tenant-backup.sh` — reconciler dla
stack-per-tenant). Każdy z poniższych złapany dopiero przez REALNE uruchomienie danej ścieżki
(`docker build` z bieżącego brancha, prawdziwy `git clone`, prawdziwy `systemd-run --user`), nie przez
inspekcję kodu. Pełny opis: `app/docs/deployment/tenant-apply.md`.

1. **`log()`/`die()` czytały `$LOG_FILE` zanim zmienna istniała.** `LOG_FILE` zależy od `SLUG`,
   znanego dopiero po parsowaniu argumentów — ale `die()` jest wywoływane już PRZY walidacji argumentów.
   Pod `set -u`: `unbound variable` zamiast realnego komunikatu błędu. Fix: `${LOG_FILE:-/dev/null}`.
2. **Plik locka leżał W ŚRODKU katalogu, do którego `git clone` miał dopiero sklonować repo.**
   `mkdir -p "$STACK_DIR"; exec 9>"${STACK_DIR}/.apply.lock"` — katalog przestawał być pusty PRZED
   `git clone`, a `git clone` odmawia klonowania do niepustego katalogu. Każdy pierwszy `apply` dla
   nowego tenanta padał. Fix: całe bookkeeping skryptu (lock/log/status/pre-dumpy) w osobnym
   `STACKS_ROOT/.state/<slug>/`, nigdy w git working tree.
3. **`registro:tenant-provisioned --assert` nie znaczy "spójny".** Nawet gdy `assertConsistent()`
   przechodzi, komenda i tak zwraca `FAILURE` (`not-provisioned`) dla świeżego, jeszcze
   nie-sprowizjonowanego stacka. Traktowanie każdego niezerowego exit code jako "niespójność, die"
   wywalałoby KAŻDY pierwszy `apply` dla KAŻDEGO nowego tenanta, zawsze. Rozróżnienie po TREŚCI
   wyjścia (dokładnie `not-provisioned` = OK, cokolwiek innego = realna niespójność), nie po exit code.
4. **`VAR="$(cmd)"` w osobnej linii NIE jest warunkiem pod `set -e`.** Linia `RC=$?` zaraz po takim
   przypisaniu nigdy się nie wykonywała — `set -e` zabijał skrypt w momencie gdy `cmd` (oczekiwanie
   zwracające czasem niezero, jak w punkcie 3) zwracało błąd. Fix: `VAR="$(cmd)" || RC=$?`.
5. **`find`, w przeciwieństwie do bash-owego globa, nie pomija plików/katalogów zaczynających się od
   kropki.** Skan sierot w `tenant-check.sh` raportował własny katalog `.state/` apply.sh jako
   "osierocony katalog tenanta". Fix: `-not -name '.*'`.

**Zasada:** żaden z tych pięciu nie był widoczny przy samej lekturze kodu — wszystkie wymagały
faktycznego uruchomienia ścieżki, którą łamały (pierwszy `apply` dla nowego tenanta, `--assert` na
świeżym stacku, skan `check` na drzewie z `.state/`). Przy skryptach powłoki obsługujących "pierwsze
uruchomienie czegoś nowego" — zawsze faktycznie wykonaj tę ścieżkę, nie tylko `bash -n`/shellcheck.

---

## Incydent (drugi przegląd infrastrukturalny, znaleziony i naprawiony): `apply.sh` — plik statusu mógł kłamać po sygnale

Kontynuacja incydentu powyżej. Pełny opis + reprodukcja SIGTERM krok po kroku:
`app/docs/deployment/tenant-apply.md` → "Infrastructure review — six more fixes".

1. **KRYTYCZNE — `on_exit`'s `$?` czyta 0 nawet gdy proces ginie od nieprzechwyconego sygnału**
   (bash raportuje status ostatniej komendy, nie sygnału, gdy sygnał trafia między komendami).
   Stary `OK` z poprzedniego udanego przebiegu przeżywał SIGTERM w trakcie kolejnego. Fix: `RUNNING`
   pisane BEZWARUNKOWO jako pierwsza rzecz po zajęciu locka — jedyny sposób, żeby plik znów pokazał
   `OK`, to żeby ten KONKRETNY przebieg faktycznie dobiegł końca. Traps (HUP/INT/TERM, wzorzec z
   `deploy.sh`) to tylko szybsza, bardziej informacyjna ścieżka (natychmiastowy `FAILED` z powodem
   zamiast czekania na próg wieku `RUNNING` w `check.sh`) — NIE gwarancja; SIGKILL i tak ich nie złapie.
   **Odkryte przy okazji:** bash ODKŁADA wykonanie trap handlera do zakończenia BIEŻĄCEJ komendy
   pierwszoplanowej (udokumentowane zachowanie bash) — SIGTERM wysłany w trakcie długiego `docker
   compose` nie przerywa go, handler odpala dopiero gdy ta komenda się skończy. Dotyczy też własnego
   `on_signal` w `deploy.sh`.
2. **WYSOKIE — maintenance mode zwalniał się przy dokładnie tych dwóch awariach, które oznaczają
   "ruch może trafić do złego tenanta"**: niespójność `registro:tenant-provisioned --assert` i
   niezgodność sondy X-Tenant. Naprawione (`KEEP_MAINTENANCE=true` w obu miejscach), zweryfikowane
   przez realne wywołanie tej samej `clear_maintenance()` na żywym stacku ze SPREPAROWANYM złym
   X-Tenant: `KEEP_MAINTENANCE=true` → strona zostaje na 503; `KEEP_MAINTENANCE=false` (stare
   zachowanie) → strona wraca na 200, serwując POTWIERDZONY zły slug.
3. **WYSOKIE — "ponowne uruchomienie to czysty retry" nieprawdziwe dla migracji** (DDL MySQL nie jest
   atomowe — kolumna A może zostać, migracja nierozliczona, retry pada na "column already exists").
   Doprecyzowano w dokumentacji. Osobno: `REGISTRO_VERSION` eksportowane jako zmienna powłoki DZIAŁA
   na nowym tagu już od `pull`/`migrate`/`up -d` — zapis do `.env` na końcu chroni REKORD, nie STAN
   DZIAŁAJĄCY; operator ufający samemu `.env` między `up -d` a końcem może zobaczyć starą wersję,
   podczas gdy działa już nowa.
4. **WYSOKIE — konflikt blokady restic bez udokumentowanego `restic unlock`.** Zweryfikowane
   bezpośrednio: `restic backup` bierze blokadę WSPÓLNĄ (nie blokuje kolejnych backupów), martwa
   blokada realnie blokuje dopiero przy konflikcie z operacją WYŁĄCZNĄ (`prune`/`check`) — węziej niż
   pierwotnie zakładano, ale realne. Dodano wykrywanie `already locked` w wyjściu restic + gotowa
   komenda `restic unlock` z wypełnionymi zmiennymi w komunikacie błędu.
5. **ŚREDNIE — nieudany backup po ZDROWYM, żywym release'ie raportował FAILED**, tak samo jak
   faktycznie zepsuty deploy — operator nie mógł odróżnić "strona padła" od "strona żyje, tylko backup
   nawalił". Nowy status `DEGRADED` (exit 5), `REGISTRO_VERSION` i tak przypinane (release faktycznie
   żyje). Zweryfikowane end-to-end dwa razy (awaria → `DEGRADED`, potem naprawa hasła restic → `OK`)
   na żywym, health-checked stacku.
6. **ŚREDNIE — alokacja portu: dwaj pierwsi tenanci provisionowani jednocześnie mogli wybrać ten sam
   port**, a przegrany trwale utykał (wybór zapisywany w `.env`, każdy kolejny apply odczytywał
   kolizję zamiast realokować) — w przeciwieństwie do alokacji subnetu, gdzie nic nie jest
   zapisywane wcześniej, więc retry naturalnie skanuje od nowa. Naprawione globalnym, krótkim
   `flock` wokół sekcji skan-potem-rezerwacja. Współbieżne provisionowanie RÓŻNYCH tenantów jest
   celowo wspierane (osobny lock niż per-tenantowy `STATE_DIR/apply.lock`), nie odrzucane.

**Zasada:** dokładnie jak wyżej — żaden z tych sześciu nie był widoczny przy samej lekturze kodu.
Reprodukcja SIGTERM wymagała wstrzykniętego `sleep` w kopii testowej (realne okno wyścigu przez
round-trip narzędzi było za wąskie) — deterministyczne opóźnienie w rzucanej kopii, zdiffowane
przeciwko oryginałowi, żeby dowieść że różni się dokładnie o jedną linię.

---

## Incydent (znaleziony przez analizę, przed shippingiem): `sync-certificate.sh` enumerował TYLKO
## starą bazę — dedykowane stacki znikały z certyfikatu na każdym przebiegu crona

Kontynuacja epiki stack-per-tenant (task 6+). `sync-certificate.sh` budował listę nazw SAN
wyłącznie z `php artisan tenants:hostnames` w kontenerze STAREGO, współdzielonego stacka. Tenant
provisionowany na własnym stacku (`/opt/stacks/<slug>/`, własna baza) nigdy tam nie trafiał — a
skrypt wystawia certyfikat na DOKŁADNIE tę listę (`certbot --expand`), więc każda nazwa dodana
ręcznie znikała przy najbliższym przebiegu (co 15 min). Pełny opis: `edge-stack.md` → "Known gap,
fixed", `instalacja-tenanta-od-zera.md` krok 2.5.

**Znaleziony, ale NIE naprawiony pułapką, przy projektowaniu naprawy:** oczywisty pierwszy pomysł —
odpalić `tenants:hostnames` też wewnątrz kontenera każdego dedykowanego stacka — jest SAM W SOBIE
błędny. Ta komenda liczy `baseDomain + "<org-slug>.<baseDomain>"`; na dedykowanym stacku
`APP_DOMAIN` to już `PRIMARY_HOST` tenanta (np. `acme.registrolabs.com`), a jedyna organizacja w
jego bazie ma TEN SAM slug (`acme`) — wynik: `acme.acme.registrolabs.com`, nazwa której nic nie
serwuje i której nie pokrywa jednopoziomowy wildcard. Let's Encrypt odrzuca CAŁE zamówienie przy
jednej niewalidującej się nazwie — czyli naiwna naprawa zepsułaby odnawianie certyfikatu dla
WSZYSTKICH tenantów naraz, w tym starego stacka. Znalezione przez analizę przepływu danych
(`apply.sh`'s `.env` generation → `config('app.domain')` → `ListTenantHostnamesCommand`), nie przez
uruchomienie — ale zweryfikowane logicznie krok po kroku przed napisaniem jakiegokolwiek kodu.

**Naprawa:** źródłem nazw dla dedykowanego stacka jest `TENANT_HOSTS`, odczytywane NA ŻYWO z
środowiska kontenera `app` (`docker compose exec app sh -c 'echo $TENANT_HOSTS'`) — to już jest
dokładna, ustalona przy `apply` allowlista, którą `ResolveTenant`/`TrustedTenantHosts` i tak
egzekwują. Zero przeliczania.

**Fail-safe, nie fail-shrink:** katalog bez pliku compose (śmieć albo `.state/` — `find` NIE pomija
kropkowanych wpisów, patrz incydent apply.sh wyżej) = cichy skip. Katalog z plikiem compose, który
NIE odpowiada (kontener padnięty, zepsuty `.env`, timeout) = **przerwanie CAŁEGO przebiegu przed
dotknięciem certbota** — nigdy cichego zawężenia listy. Zweryfikowane end-to-end w piaskownicy
(fake `su`/`docker`/`certbot`/`id` w PATH, cztery scenariusze: brak `/opt/stacks`, `.state` +
katalog-śmieć, zdrowy stack, niedostępny stack) — `certbot certonly` w scenariuszu niedostępnego
stacka NIE został wywołany ani razu.

**Zasada:** przy REUŻYWANIU istniejącej komendy/mechanizmu w NOWYM kontekście (inna architektura,
inny model danych) — prześledź co faktycznie policzy, zanim się do niej podłączysz. "Ta sama
komenda" nie znaczy "ten sam poprawny wynik", jeśli założenia kontekstu się zmieniły.

---

## Incydent (znaleziony przez analizę planu dwóch maszyn, przed shippingiem): `apply.sh` domyślnie
## doklejał OBIE domeny każdemu tenantowi — wywaliłoby certyfikat na całej maszynie

Faza 1 planu `dwie-maszyny-uat-preprod.md`. `apply.sh` miał `EDGE_DOMAINS=(registrolabs.com
registroapps.com)` na sztywno i domyślny `[hosts]` = `<slug>.registrolabs.com,<slug>.registroapps.com`
— **każdy** tenant dostawał obie domeny, także w `server_name` szablonu brzegu
(`tenants.d/_example.conf.disabled`, ta sama para wpisana na sztywno, „musi być zgodne z EDGE_DOMAINS
ręcznie" wprost w komentarzu). Nieszkodliwe przy jednej maszynie. W modelu docelowym
(`registrolabs.com` = UAT, `registroapps.com` = PreProd, osobne maszyny) w dniu, w którym
`*.registroapps.com` zacznie wskazywać na drugą maszynę, walidacja HTTP-01 tej nazwy dla tenanta
stojącego na UAT trafia w maszynę bez pliku wyzwania — Let's Encrypt odrzuca **całe** zamówienie przy
jednej niewalidującej się nazwie, więc odnowienie certyfikatu przestaje działać dla **wszystkich**
tenantów na UAT naraz, cicho, do wygaśnięcia.

**Naprawa:** domena to własność MASZYNY, nie wywołania. `apply.sh` już czyta `CERT_DIR` z `.env`
legacy checkoutu (`${LEGACY_APP_DIR}/.env`) — ten sam precedens zastosowany do domeny: gdy `[hosts]`
nie podano, czyta `APP_DOMAIN` z tego samego pliku (`deploy-init.sh` już o to pyta i już to zapisuje,
dla routingu poddomen legacy stacka — żadnego nowego klucza do skonfigurowania). Brak `APP_DOMAIN` =
odmowa natychmiast, przed jakimkolwiek dotknięciem dysku/Dockera, z komunikatem wprost nazywającym co
ustawić. Jawny argument `[hosts]` nadal nadpisuje w całości. Szablon brzegu: `server_name` zamieniony
z pary na sztywno na jeden placeholder (`TENANT_SERVER_NAMES`), podstawiany przez `apply.sh` z
`HOSTS` tego konkretnego stacka (przecinki → spacje) — koniec ręcznej synchronizacji stałej z
szablonem.

Zweryfikowane end-to-end w piaskownicy (throwaway git origin, realny lokalny `docker build`, realny
`docker compose` — bez dotykania serwera/dev-bazy/Let's Encrypt): domyślny tenant dostał dokładnie
jedną nazwę w `TENANT_HOSTS` i w wyrenderowanym `server_name`; jawny dwuelementowy `[hosts]` dał
dokładnie te dwie nazwy w obu miejscach; legacy `.env` bez `APP_DOMAIN` odmówił natychmiast z
poprawnym komunikatem; `tenant-check.sh` przeszedł cicho; wyrenderowany vhost przeszedł `nginx -t`
w kontenerze `nginx:1.25-alpine` z throwaway self-signed certyfikatem. Pełny opis:
`app/docs/deployment/tenant-apply.md` → „One tenant, one domain".

**Zasada:** wartość należąca do MASZYNY (domena, katalog certyfikatu) nie powinna być ani stałą
wpisaną na sztywno w skrypcie, ani argumentem powtarzanym przy każdym wywołaniu — czytaj ją z
`.env` instalacji, tym samym mechanizmem co już istniejące wartości tego typu (`CERT_DIR`), zamiast
wymyślać nowy.

---

## Incydent (Faza 2 planu dwóch maszyn, znaleziony w piaskownicy, przed shippingiem): cztery
## poprawki blokujące, jedna z nich odsłoniła świeżego buga we własnym fixie

Kontynuacja epiki stack-per-tenant. Cztery niezależne poprawki (dwie warunki konieczne dla istnienia
maszyny PreProd, dwie higieniczne), wszystkie zweryfikowane realnym uruchomieniem w piaskownicy
(fake `su`/`docker`/`certbot` na PATH dla `sync-certificate.sh`, realny Docker + realny restic przez
`restic/restic` obraz dla backupu wolumenów), nie samą lekturą kodu.

**1. `sync-certificate.sh` umierał bez stacka legacy.** Maszyna bez działającego stacka legacy
(świeży PreProd — checkout jest, kontenery nigdy nie wystartowały) to legalna konfiguracja wnosząca
zero nazw legacy, nie błąd. Rozróżnienie: `docker compose ps -q app` (bez `-a`, więc pokazuje TYLKO
żywe kontenery) mówi "czy w ogóle jest tu coś do zapytania" — puste = legalne zero nazw (kontynuuj),
niepuste ale sama `tenants:hostnames` pusta/błędna = "jest, ale zepsute" (przerwij, bez zmiany
certyfikatu). Dodano też twardy strażnik na końcu: jeśli WSZYSTKIE źródła (legacy + dedykowane
stacki + www) razem dały zero nazw — przerwij, nigdy nie proś certbota o certyfikat na zero nazw.

**2. `sync-certificate.sh` dla dedykowanych stacków czytał `TENANT_HOSTS` z żywego kontenera
(`docker compose exec`), nie z `.env`.** Poprawne dla "jeden zawsze-żywy stack per klient", błędne
odkąd UAT zaczął hostować projekty potencjalnych klientów, tworzone i zatrzymywane między sesjami —
"katalog jest, kontener stoi" stało się stanem NORMALNYM, a stary fail-safe (słusznie) traktował to
tak samo jak "zepsute", zamrażając odnowienie dla WSZYSTKICH innych tenantów przez jeden śpiący
stack. `apply.sh` i tak zapisuje `TENANT_HOSTS` do `.env` tego stacka — czytanie STAMTĄD to ta sama
wartość, dostępna niezależnie od tego, czy kontener akurat działa.

**Bug znaleziony PRZY OKAZJI naprawy #1, nie przewidziany z góry:** `DESIRED` mogło teraz legalnie
zaczynać się jako pusty string (brak legacy). Istniejąca linia scalająca
`DESIRED="$(printf '%s\n%s\n' "$DESIRED" "$STACK_NAMES" | sort -u)"` przy pustym `$DESIRED` zostawiała
JEDNĄ pustą linię w wyniku `sort -u` (bo pusta linia to też "unikalna wartość") — dawało to gołe
`-d ` (pusty argument domeny) przekazane do `certbot`. Znalezione przez FAKTYCZNE uruchomienie
scenariusza "brak legacy + jeden dedykowany stack" w piaskownicy, nie przez inspekcję. Fix:
`sed '/^$/d'` przed `sort -u` w OBU miejscach scalania (dedykowane stacki i `www`).

**3. `apply.sh` nigdy nie zapisywał `NGINX_RELOAD_CONTAINER`**, mimo że własny komentarz
`sync-certificate.sh` mówił, że "apply ma to zrobić przy cutoverze". Na maszynie z brzegiem
(`docker-compose.edge.yml`) reload po odnowieniu trafiał w zły kontener — certyfikat odnawiał się na
dysku, nginx dalej serwował stary, cicho, do wygaśnięcia. Naprawa NIE jest bezwarunkowym zapisem przy
każdym `edge-sync` (ten krok biegnie przy KAŻDYM apply, cutover czy nie — brzeg odpowiada czystym
HTTP, dopóki udokumentowany ręczny cutover się nie wydarzy) — zapis jest bramkowany sprawdzeniem
FAKTYCZNEGO bind mountu działającego kontenera edge-nginx (`docker inspect` na źródle mountu
`/etc/nginx/conf.d/default.conf`), nie zmienną `EDGE_NGINX_CONF`, bo udokumentowana procedura
cutover ustawia tę zmienną TYLKO dla jednej komendy, nigdy nie zapisuje jej do `.env`. Nazwa
kontenera czytana z `docker-compose.edge.yml`'s `container_name`, nie zgadywana drugi raz.

**4. `tenant-backup.sh`/`apply.sh` backupowały wyłącznie `mysqldump` — wolumeny
`storage-app-public`/`storage-app-private` nie były objęte niczym.** Naprawa: staging obu wolumenów
do katalogu na hoście (przez jednorazowy kontener `docker run -v <wolumen>:/src:ro`), potem JEDNO
wywołanie `restic backup` z plikiem `.sql` I oboma katalogami naraz — jeden snapshot, nie dwa
bliskie w czasie. Dwa realne bugi znalezione TYLKO przez faktyczne uruchomienie na prawdziwym
wolumenie Dockera:
- `docker run -v nieistniejący:/sciezka` CICHO TWORZY pusty wolumen zamiast błędu — strażnik
  `docker volume inspect` PRZED montowaniem, zweryfikowany że faktycznie odpala (wywołanie z nazwą,
  która nigdy nie istniała: funkcja zwróciła błąd I `docker volume ls` potwierdził brak nowego
  wolumenu).
- **GNU `cp -a /src/. /dest/` nie tylko kopiuje zawartość DO `/dest`, nadpisuje też WŁASNE
  uprawnienia/właściciela `/dest` metadanymi źródła** (root:root, bo katalog wolumenu sam jest
  root-owned). Kontener stagingowy musi być `--user 0:0` (root), bo pliki w wolumenie należą do
  stałego usera obrazu `laravel` (UID 1000, ADR-013), a katalog na hoście tego UID-a nie wpuszcza —
  ale bez `chown -R $(id -u):$(id -g) /dest` jako DRUGIEJ komendy w tym samym uprzywilejowanym
  `docker run`, katalog stagingowy cicho zmieniał właściciela na roota, a `rm -rf` zwykłego
  użytkownika (bez sudo na tej maszynie) kończyło się `Permission denied` od DRUGIEGO uruchomienia
  w górę. Zweryfikowane wprost oboma wariantami (bez `chown` — błąd sprzątania; z `chown` — sukces)
  zanim trafiło do kodu produkcyjnego.

Pełny opis wszystkich czterech + osiem wyników walidacji: `app/docs/deployment/tenant-apply.md`,
`app/docs/deployment/edge-stack.md`, `app/docs/deployment/instalacja-tenanta-od-zera.md` (Część
7.5/7.8/8.1/8.6/8.7).

**Zasada:** naprawa jednego założenia ("legacy zawsze istnieje") może cicho złamać kod NIŻEJ w tym
samym pliku, który zakładał to samo założenie w innej formie (scalanie list przez `sort -u` zakładało
niepusty start). Po KAŻDEJ zmianie założenia — przeszukaj resztę pliku pod kątem miejsc, które po
cichu na nim polegały, nie tylko napraw miejsce, które explicite о to poproszono. Osobno: przy
kopiowaniu z Docker volume na hosta z `cp -a` — GNU coreutils re-stempluje docelowy katalog
metadanymi źródła, nie tylko jego zawartość; jeśli docelowy katalog musi zostać własnością
nieuprzywilejowanego usera, `chown` z powrotem MUSI się odbyć w tym samym uprzywilejowanym
kontenerze, nie jako osobny, później uruchamiany krok.

---

## Incydent (drugi przegląd infrastrukturalny tej samej Fazy 2, dwa realne bugi potwierdzone
## reprodukcją, nie teorią): `apply.sh` cichcem cofał cutover TLS; `sync-certificate.sh` mylił
## "nic tu nie ma" z "nie potrafię sprawdzić"

Kontynuacja bezpośrednio powyżej. Niezależny przegląd odtworzył oba bugi na jednorazowych
projektach compose/wolumenach, nie tylko przeczytał kod.

**1. KRYTYCZNE — `apply.sh`'s krok `edge-sync` cofał zakończony cutover TLS przy KAŻDYM
kolejnym apply.** `docker-compose.edge.yml` montuje config nginxa przez
`${EDGE_NGINX_CONF:-edge.conf}`. Udokumentowany ręczny cutover (`edge-stack.md`) ustawia tę
zmienną TYLKO dla jednej komendy — nigdy nie zapisuje jej do `.env`. `edge-sync` uruchamia `docker
compose ... up -d edge-nginx` przy KAŻDYM apply, dla KAŻDEGO tenanta, w procesie, gdzie ta zmienna
jest pusta. Zreprodukowane na jednorazowym projekcie compose: cutover → `up -d` bez zmiennej →
`docker inspect` pokazał zarówno źródło mountu, JAK i `StartedAt` zmienione — kontener
zrekreowany z powrotem na bootstrap `edge.conf`, cicho, bez `die()`, tylko linia loga czytana jako
informacyjna. Pierwszy apply dla dowolnego tenanta PO cutoverze zdejmowałby terminację TLS dla
WSZYSTKICH tenantów za brzegiem naraz.

**Naprawa:** PRZED `up -d edge-nginx`, odczytaj FAKTYCZNY bind mount działającego kontenera
(`docker inspect` na `/etc/nginx/conf.d/default.conf`), wyciągnij z niego nazwę pliku i wyeksportuj
`EDGE_NGINX_CONF` na tę samą wartość dla TEGO wywołania — `up -d` rekreuje kontener z tym samym
configiem, który już miał. Kontener, który jeszcze nie istnieje (pierwsze uruchomienie brzegu) nie
ma nic do zachowania — `EDGE_NGINX_CONF` zostaje puste, co jest poprawnym domyślnym stanem
bootstrap. Zweryfikowane na jednorazowym projekcie compose (przepisane hosty absolutnych ścieżek
`/etc/letsencrypt` na katalogi w piaskownicy, żeby nie dotykać realnych ścieżek roota): cutover →
`apply` uruchomiony DWA RAZY z rzędu z `EDGE_NGINX_CONF` niepustym w środowisku procesu → mount
źródło NIEZMIENIONE (`edge-tls.local.conf`) przy obu przebiegach, `NGINX_RELOAD_CONTAINER` zapisane
raz, bez duplikatu przy trzecim przebiegu. Kontrola negatywna: ten sam `up -d` BEZ poprawki (gołe
`docker compose up -d edge-nginx`, dokładnie stare zachowanie) na tym samym stanie faktycznie cofnął
mount na `edge.conf` — dowód, że bug był realny, nie hipotetyczny.

**2. WYSOKIE — `sync-certificate.sh`'s sonda "czy legacy stack działa" nie odróżniała "nic tu nie
ma" od "nie potrafię sprawdzić".** Pierwsza wersja poprawki (patrz incydent wyżej) używała `docker
compose ps -q app 2>/dev/null || true` — ale `docker compose ps`, jak KAŻDA subkomenda Compose,
interpoluje CAŁY plik `.env` przed odpowiedzią (ten sam fakt co incydent "docker compose run w
forced-command recovery path" wyżej). Zblankowany/zepsuty `.env` legacy stacka (dokładnie incydent
REDIS_PASSWORD już w tej kronice) sprawiał, że `docker compose ps -q app` **zawodził** (exit
niezero, puste stdout) MIMO że kontener wciąż działał i serwował ruch na środowisku, z jakim
wystartował. Odczytane jako "legalnie nic tu nie ma" → zero nazw legacy wniesionych → `certbot
--expand` wystawiał certyfikat OKROJONY z każdej nazwy legacy, podczas gdy legacy stack wciąż stał i
serwował na starym certyfikacie. Dokładnie ten sam bug klasy "cichego skurczenia", który cały ten
plik ma zapobiegać, wpuszczony tylnymi drzwiami przez WŁASNĄ wcześniejszą poprawkę.

**Naprawa:** sonda przez `docker inspect --format '{{.State.Running}}' registro-app` — surowe
zapytanie o obiekt kontenera PO NAZWIE, nigdy nie dotyka interpolacji Compose. Nazwa kontenera
STAŁA (`docker-compose.prod.yml`'s `container_name: ${TENANT_PREFIX:-registro}-app`, a
`TENANT_PREFIX` zostaje puste na legacy stacku z założenia) — ten sam precedens co domyślne
`registro-nginx` już w tym pliku. Trzy stany rozróżnione: `docker inspect` zwraca `true` → działa,
odpytaj `tenants:hostnames` (istniejąca ścieżka bez zmian); zwraca `false` → istnieje, ale
zatrzymany, zero nazw; zawodzi z komunikatem "no such object" → kontenera nigdy nie było, zero
nazw; zawodzi z INNYM komunikatem (`daemon nieosiągalny`, brak uprawnień) → **fatalne**, `die()`,
nigdy nie czytane jako "nic tu nie ma".

**Bug znaleziony PRZY OKAZJI implementacji tej naprawy, nie przewidziany:** `VAR="$(cmd)"` w
osobnej linii, bez `|| ...`, pod `set -e` — DOKŁADNIE incydent "6 bugów w `apply.sh`", punkt 4, w
NOWYM miejscu. `docker inspect` na nieistniejącym kontenerze (dokładnie ten scenariusz "absent
checkout", który ta gałąź ma poprawnie obsłużyć) zabijał skrypt W TEJ LINII, zanim `LEGACY_INSPECT_RC=$?`
w ogóle się wykonało — zreprodukowane przez faktyczne uruchomienie (`bash -x`), nie przez inspekcję.
Fix: `LEGACY_INSPECT_RC=0; VAR="$(cmd)" || LEGACY_INSPECT_RC=$?`. Zweryfikowane po fixie: cztery
stany (absent, running zdrowy, running z zepsutym `.env`, `docker inspect` zawodzący z realnego
powodu) wszystkie dają poprawny wynik, wszystkie sześć wcześniejszych scenariuszy piaskownicy nadal
przechodzi.

Pełny opis: `app/docs/deployment/edge-stack.md`, `app/docs/deployment/tenant-apply.md`. Trzeci,
średni finding tego samego przeglądu (procedura przywracania plików nie dziedziczyła poprawki
własności z backupu — `chown -R $(id -u):$(id -g)` po stronie backupu nie ma odpowiednika po
stronie przywracania, więc przywrócone pliki mogą zostać niezapisywalne dla realnego UID aplikacji)
opisany w `instalacja-tenanta-od-zera.md` Część 8.6/8.7 — zweryfikowany z UMYŚLNIE innym
symulowanym UID `deploy` (1002, realny przykład z ADR-010) żeby zbieżność UID hosta z UID aplikacji
w piaskownicy nie zamaskowała buga po raz drugi.

**Zasada:** ten sam bug ("`cmd` w compose zawodzi z powodu `.env`, nie z powodu stanu, o który
pytasz") potrafi wrócić w ZUPEŁNIE innym miejscu tego samego repo, jeśli naprawa w jednym miejscu
(dedykowane stacki, incydent wyżej) nie zostanie systematycznie zastosowana do KAŻDEGO miejsca z tym
samym kształtem zapytania (legacy stack, ten incydent). Przy dowolnym `docker compose <cokolwiek>`
używanym WYŁĄCZNIE jako "czy to w ogóle działa" — pytaj `docker inspect` po nazwie kontenera
zamiast, nie warunkuj bramki na subkomendzie Compose, która i tak zawsze interpoluje cały plik.
Osobno: gdy walidujesz mechanizm ownership/permission w piaskownicy, sprawdź NAJPIERW czy UID hosta
testowego przypadkiem nie zgadza się z UID, którego bug dotyczy — zbieżność cicho unieważnia test
(złapane i naprawione dwa razy w tej samej sesji, patrz też incydent bezpośrednio powyżej).

---

## Incydent (Faza 3 planu dwóch maszyn, znaleziony przez realną migrację, nie inspekcję):
## `stage_volume()` cicho tworzyło PUSTY backup obu wolumenów storage na prawdziwym obrazie

`apply.sh`'s własny finalny krok backupu i cały `tenant-backup.sh` wołają `docker run --user 0:0
-v <wolumen>:/src:ro ... "ghcr.io/patrykgielo/registro:<tag>" sh -c "cp -a /src/. /dest/ && chown
..."` — **bez `--entrypoint`**. Ten obraz ma własny `docker/entrypoint.sh`, który odmawia startu
jako ktokolwiek inny niż `laravel` (`EXPECTED_USER` check, `❌ CRITICAL: Running as 'root' but
expected 'laravel'`) — `--user 0:0` nigdy nie docierał do `cp`/`chown`, entrypoint zabijał kontener
najpierw. `docker run` samo w sobie "kończyło się sukcesem" (kontener wystartował i wyszedł — tylko
z kodem 1, nic nie skopiowane), a otaczający `stage_volume()` tę porażkę łapał (`return 1`) —
skutek widoczny operatorowi to `DEGRADED` na KAŻDYM apply, dla KAŻDEGO tenanta, odkąd ten kod
istniał nietestowany przeciw prawdziwemu obrazowi — łatwe do przeczytania jako "restic jeszcze nie
zainstalowany", nie jako "wolumeny storage nigdy nie trafiły do snapshota".

**Naprawa:** `--entrypoint sh` + rozbicie komendy na `-c "..."` (teraz argument DLA `sh`, nie część
CMD, którego i tak nikt nie interpretował) — identyczny, jednowierszowy fix w obu plikach.
Zweryfikowane wprost przed i po: to samo `❌ CRITICAL` reprodukowane na oryginalnym kodzie; po
naprawie `cp -a`/`chown` faktycznie wykonane, `sha256sum` zgodna z oryginałem.

**Dlaczego wcześniejsza walidacja Fazy 2 (2026-08-09/10, ten sam plik, incydent "4 poprawki
blokujące... realny wolumen Dockera" wyżej) tego nie złapała:** ten test uruchomił
`stage_volume()` jako izolowaną funkcję przeciw JAKIEMUŚ wolumenowi Dockera, najwyraźniej nie
przeciw kontenerowi zbudowanemu z WŁASNEGO `Dockerfile`/`entrypoint.sh` tego projektu — generyczny
obraz nigdy nie trafiłby na ten guard. Walidacja Fazy 3 (pełna migracja tenanta między dwiema
symulowanymi maszynami) była pierwszym razem, gdy ta dokładna funkcja pobiegła z prawdziwym,
entrypoint-guarded obrazem `ghcr.io/patrykgielo/registro` jako kontenerem stagingowym — dokładnie
tym, którego używa każdy realny `apply`/cron backup na prawdziwym serwerze.

Pełny opis + cała walidacja migracji (6 punktów, `audit_logs`/`APP_KEY` przeżywa przeniesienie,
niezależna alokacja portów/podsieci na maszynie docelowej): `app/docs/deployment/
instalacja-tenanta-od-zera.md` → Część 9, `app/docs/deployment/tenant-apply.md` →
"`stage_volume()` bug found during Faza 3 validation".

**Zasada:** izolowany test funkcji, który podstawia inny obraz/kontener niż ten, którego produkcja
faktycznie używa, może przejść, mimo że funkcja jest złamana przeciw prawdziwemu artefaktowi. Gdy
kod robi `docker run` na WŁASNYM obrazie projektu (nie na `alpine`/`debian`/generycznym helperze) —
walidacja MUSI użyć tego samego, realnie zbudowanego obrazu, z jego prawdziwym entrypointem,
inaczej test dowodzi tylko, że powłoka wewnątrz działa, nie że cała ścieżka `docker run` działa.

---

## Incydent (znaleziony przez faktyczny drill, nie shipped): `tenant-restore.sh` — read side
## backupu nie istniał; drill nie znalazł bugów w nowym skrypcie, ale znalazł dwie pułapki metodyki

`scripts/server/tenant-restore.sh`, nowy. Do 2026-08-12 nic w repo nigdy nie CZYTAŁO snapshota
restica — jedyna procedura przywracania była prozą w `instalacja-tenanta-od-zera.md` Część 8 do
ręcznego przepisania. Pełny opis skryptu, tryby, i drill end-to-end (build lokalny obrazu, prawdziwy
6-kontenerowy stack, backup → zniszczenie CAŁEGO stacka → `--restore-live` → weryfikacja
`sha256sum`/odszyfrowania/własności): `app/docs/deployment/instalacja-tenanta-od-zera.md` → 8.0,
8.7a; `app/docs/deployment/tenant-apply.md` → sekcja `tenant-restore.sh`.

**Sam skrypt zadziałał poprawnie za pierwszym uruchomieniem na każdej testowanej ścieżce** (scratch
restore, `--restore-live`, cztery bramki bezpieczeństwa, override `RESTIC_PASSWORD_FILE`) — żaden
bug w `tenant-restore.sh` nie został znaleziony przez sam drill. Trzy testy (`tests/shell/cases/
13-15`) i tak dodane, bo pinują WŁASNOŚCI będące całą obietnicą bezpieczeństwa tego skryptu
(`--confirm-slug`, `--target-db` ≠ żywa baza, `chown -R 1000:1000`), nie regresje.

**Dwie pułapki znalezione w METODYCE walidacji, obie skorygowane przed dowiedzeniem czegokolwiek:**

1. **Model factory (`Organization::factory()`) nie działa na prawdziwym obrazie produkcyjnym.**
   `Call to undefined function Database\Factories\fake()` — `fakerphp/faker` to zależność
   `require-dev`, wycięta przez `composer install --no-dev` przy budowaniu obrazu. To POPRAWNE
   zachowanie obrazu produkcyjnego, nie bug — ale znaczy, że każdy przyszły drill na TYM obrazie
   musi zasadzać dane wprost przez `Model::create([...])` (z wszystkimi wymaganymi kolumnami,
   `owner_id`, `auditable_type`/`auditable_id` itd.), nie przez fabryki, inaczej wygląda na zepsuty
   model zamiast na oczekiwane ograniczenie środowiska.
2. **Fake `id -u`/`id -g` na `PATH` NIE symuluje innego hosta-operatora dla `tenant-backup.sh`'s
   `stage_volume()`.** Pierwsza próba dowiedzenia "backup pod innym UID operatora" podmieniła
   binarkę `id`, żeby `$(id -u):$(id -g)` w skrypcie zwracało `1002` — ale sam PROCES basha nadal
   biegł jako prawdziwy UID hosta (1000). Uprzywilejowany `docker run --user 0:0 ... chown -R
   1002:1002 /dest` faktycznie przestawił własność katalogu stagingowego na 1002, a NASTĘPNY krok
   skryptu (`rm -rf "$STAGE_DIR"` we własnym, nieuprzywilejowanym procesie, prawdziwy UID 1000) padł
   `Permission denied` na każdym pliku — wyglądające jak realny bug w `tenant-backup.sh`, ale będące
   artefaktem testu: w rzeczywistości `id -u` ZAWSZE prawdziwie zwraca UID wywołującego procesu,
   więc `chown` na tę wartość nigdy nie może rozjechać się z uprawnieniami tego samego procesu.
   Naprawa: nie fałszować `id`, tylko zbudować snapshot z zawartością OZNAKOWANĄ inną własnością
   wprost (`docker run --user 0:0 ... chown -R 1002:1002` na źródle), niezależnie od PATH-owych
   podmianek — to faktycznie testuje "co jeśli snapshot zawiera pliki z innym UID", bez fałszowania
   tożsamości procesu, która musi zostać spójna dla testu żeby cokolwiek dowodzić.

**Zasada:** brak znalezionych bugów w faktycznym uruchomieniu jest samo w sobie wynikiem wartym
zapisania (nie "nic się nie stało, pomiń") — odróżnia "przetestowane i działa" od "nieprzetestowane".
Przy próbie SYMULOWANIA innej tożsamości (UID, użytkownika) w teście powłoki: podmiana binarki
zwracanej przez `$(polecenie)` zmienia tylko STRING, którego skrypt użyje w kolejnej komendzie — nie
zmienia rzeczywistych uprawnień PROCESU, który tę komendę wykonuje. Jeśli oba muszą się zgadzać
(jak `chown` na wartość z `id -u`, potem operacja na tym samym pliku przez ten sam proces), fałszowanie
samego `id` tworzy rozjazd, którego produkcja nigdy nie zobaczy.

---

## Incydent (drugi przegląd tego samego dnia, cztery realne luki, wszystkie odtworzone w kodzie):
## `tenant-restore.sh` — zielony drill dowiódł happy path, nie ścieżek awaryjnych

Bezpośrednia kontynuacja incydentu powyżej. Pierwszy drill (ten sam dzień, 2026-08-12) przeszedł
end-to-end i doprowadził do 15/15 zielonych testów — ale drugi, niezależny przegląd odtworzył
CZTERY realne błędy w tej samej wersji skryptu, wszystkie w kodzie ścieżki `--restore-live`, żaden
z nich widoczny w happy-pathowym drillu, bo żaden test nie pinował SEKWENCJI wywołań, tylko same
bramki bezpieczeństwa (confirm-slug, target-db≠live, chown). Usunięcie CAŁEJ sekwencji trybu
konserwacji z kodu i tak dawało 15/15 — dowód wprost, że zielony end-to-end nie jest tym samym co
bezpieczne ścieżki awaryjne.

1. **SEVERE — tryb konserwacji zagnieżdżony wyłącznie w bloku bazy danych.** Dwie konsekwencje:
   `--restore-live --confirm-slug <slug> --skip-db` (zwykłe, udokumentowane wywołanie — guard
   odmawia tylko przy OBU flagach `--skip-*` naraz) wypakowywało pliki prosto do żywych wolumenów
   **bez żadnego trybu konserwacji w ogóle**; a na zwykłej ścieżce `artisan up` uruchamiał się
   PRZED wypakowaniem wolumenów — aplikacja wracała na ruch z bazą odwołującą się do
   zdjęć/logo/obrazów CMS wciąż w trakcie `tar -x`, dokładnie tej niespójności, przed którą ma
   chronić jeden snapshot restica (patrz `tenant-backup.sh`'s własny nagłówek).
2. **Nic nie bramkowało fazy plików awarią fazy bazy.** Nieudane wczytanie zrzutu logowało "app left
   in maintenance mode… fix manually", ustawiało flagę awarii, i i tak leciało dalej do wypakowania
   plików do żywych wolumenów.
3. **Brak pułapek na sygnał.** Jedyny trap to `rm -f "$DUMP"` na EXIT, rozbrajany w połowie skryptu —
   Ctrl-C, zerwane SSH albo timeout systemd w środku `artisan down`/wczytywania/`tar` zostawiały
   tenanta w trybie konserwacji albo z połowicznie nadpisanym wolumenem, bez żadnego zapisu
   tłumaczącego dlaczego. `apply.sh`'s `on_exit`/`on_signal` (patrz incydent wyżej w tym pliku,
   "drugi przegląd infrastrukturalny") istnieje dokładnie po to, a `tenant-restore.sh` go nie miało.
4. **`tenant-check.sh` mógł zgłosić fałszywie zdrowego tenanta.** `tenant-restore.sh` nigdy nie
   pisało do `STATE_DIR/apply-status`, a `tenant-check.sh` ufa temu plikowi jako źródłu prawdy —
   nieudany albo zabity live restore zostawiał tenanta zepsutego, podczas gdy status wciąż czytał
   się jako `OK` z ostatniego udanego `apply`.

**Naprawa:** JEDNO okno trybu konserwacji obejmuje OBIE fazy niezależnie od
`--skip-db`/`--skip-files`; faza plików NIGDY nie startuje po awarii fazy bazy; `on_exit`/
`on_signal` skopiowane z dokładnie tego samego wzorca co `apply.sh` (bezwarunkowy zapis `RUNNING`
w momencie wejścia w tryb konserwacji, `FAILED` z powodem przy każdej awarii/sygnale, `OK` dopiero
po pełnym sukcesie). **Jedna celowa różnica względem `apply.sh`:** `clear_maintenance()` w
`tenant-restore.sh` NIGDY nie próbuje sam wywołać `artisan up` (w przeciwieństwie do `apply.sh`'s
odpowiednika, który auto-leczy przerwaną migrację) — restore ma DWIE zależne fazy, a auto-leczenie
na przerwaniu, które wylądowało między nimi, ryzykowałoby dokładnie tę samą niespójność co błąd #1.
Człowiek potwierdzający ręcznie spójność bazy i plików przed wpisaniem `artisan up` jest tu
świadomie bezpieczniejszym domyślnym zachowaniem niż auto-czyszczenie — uzasadnione tym, że
`apply.sh`'s pojedynczy, niezależny krok migracji na auto-leczenie pozwala, a restore nie.

**Trzy nowe testy pinujące SEKWENCJĘ, nie same bramki** (`tests/shell/cases/16-18`) — każdy
dowiedziony czerwono-potem-zielono przez podstawienie DOKŁADNEJ starej (błędnej) wersji skryptu i
potwierdzenie, że test wywraca się dokładnie na opisanym problemie (test 16 złapał `artisan up`
przed plikami I brak zapisu `apply-status`; test 17 złapał brak `artisan down` przy `--skip-db`;
test 18 złapał wypakowanie plików po awarii bazy I brak zapisu `FAILED`).

**Druga, realna weryfikacja NAPRAWIONEJ wersji, nie tylko fejkami w `tests/shell/`** — dokładnie ta
sama lekcja co przy fejkowaniu `id` w incydencie wyżej: fejki dowodzą, że skrypt WYSYŁA właściwe
komendy we właściwej kolejności, nie że prawdziwy Docker/MySQL faktycznie tak się zachowa. Powtórzono
CAŁY drill (nowy build obrazu, świeży `git worktree`, sześć kontenerów) przeciw poprawionej wersji:
happy path pokazał w logu skryptu kolejność WPROST poprawną (baza → oba wolumeny → "Application is
now live"), `apply-status` → `OK`; prawdziwa awaria auth MySQL (podmienione `DB_ROOT_PASSWORD` w
`.env.secrets`, kontener wciąż z PRAWDZIWYM oryginalnym hasłem — realny `Access denied`, nie
symulowany) zatrzymała restore z kodem 3, zero linii o wypakowywaniu plików w logu, `horizon`/
`scheduler` nadal zatrzymane, `apply-status` → `FAILED`; przywrócenie poprawnego hasła i ponowienie
TEJ SAMEJ komendy w pełni odzyskało stan (kod 0, `apply-status` → `OK`).

**Zasada:** zielony end-to-end drill dowodzi, że happy path działa — nie dowodzi, że ścieżki
awaryjne (awaria w połowie, sygnał, plik statusu czytany przez inny skrypt) są bezpieczne. Test
pinujący SAMĄ BRAMKĘ (czy odmowa działa) i test pinujący SEKWENCJĘ (co się dzieje, gdy bramka
przepuści, a coś DALEJ zawiedzie) to dwie różne własności — pierwszy nie zastępuje drugiego. Po
naprawie znalezionej w REVIEW (nie w drillu) — powtórz przynajmniej skróconą wersję realnego drillu
na poprawionym kodzie, nie tylko testy jednostkowe z fejkami: fejki potwierdzają KOLEJNOŚĆ wywołań,
nie że prawdziwa infrastruktura tak zareaguje.

## Incydent 2026-08-12: lokalny nginx nie startował bez kontenera `node` — literalny `proxy_pass`/`fastcgi_pass` do nazwy kontenera

Obserwowane na żywo w tej sesji: `registro-node` (Vite dev server, `npm run dev`) wyszedł/nie
działał; `registro-nginx` był w pętli restartów, `curl` na `https://registro.local:8444` zwracał
exit 7 (connection refused). Log: `[emerg] host not found in upstream "registro-node"`.

**Przyczyna:** `docker/nginx/default.conf` miało `proxy_pass https://registro-node:5173;` zapisane
literalnie w dwóch lokacjach obsługujących Vite HMR (`/@vite/` i `~ ^/(resources|@id|node_modules)/`).
nginx rozwiązuje literalny upstream w `proxy_pass`/`fastcgi_pass` RAZ, przy starcie/reload configu —
brak kontenera w tym dokładnie momencie wywala start CAŁEGO pliku, nie tylko tych dwóch lokacji,
bo wszystkie dzielą jeden `server {}`. To zderzało się wprost ze standardową zasadą tego projektu
(`CLAUDE.md`): nigdy `npm run dev`, zawsze `docker compose exec -T app npm run build` — środowisko
było niemożliwe do uruchomienia we własnej sankcjonowanej konfiguracji.

Ten sam kształt błędu (osobny bug, nie ta sama linia) był w `docker/nginx/staging/app.staging.conf`:
`fastcgi_pass app:9000;` literalnie — brak kontenera `app` przy starcie/reload wywalał cały plik,
identyczny mechanizm jak wyżej, inny upstream.

**Naprawa:** wzorzec już istniejący w repo (`docker/nginx/production/app.prod.conf`,
`docker/nginx/edge/tenants.d/_example.conf.disabled`) — `resolver 127.0.0.11 valid=5s ipv6=off;`
(Docker's embedded DNS) + `set $upstream_x host:port;` + `proxy_pass $upstream_x;`/
`fastcgi_pass $upstream_x;`. Zmienna odracza rozwiązanie nazwy do czasu żądania: zatrzymany
kontener 502-uje TYLKO własne lokacje, reszta configu wstaje normalnie. Jedna pułapka do
sprawdzenia przy `proxy_pass`/`fastcgi_pass` z URI (nie tu, ale dla przyszłych podobnych fixów):
nginx nie potrafi w czasie parsowania rozstrzygnąć, czy zmienna zawiera część URI, więc zawsze
traktuje to jak "bez URI" — czyli oryginalny URI żądania leci bez zmian, dokładnie tak samo jak
literalny `proxy_pass host:port;` bez ścieżki (potwierdzone: [nginx docs, ngx_http_proxy_module,
sekcja proxy_pass](https://nginx.org/en/docs/http/ngx_http_proxy_module.html#proxy_pass) — "if the
address is specified without a URI, or it is not possible to determine the part of URI to be
replaced, the full request URI is passed").

`app.staging.conf` ma DODATKOWO `resolver 8.8.8.8 8.8.4.4 valid=300s;` na poziomie `server` — dla
OCSP stapling, publiczny DNS, nie zna nazw kontenerów Dockera. `resolver` per-`location` nadpisuje
`resolver` z `server` TYLKO w tej lokacji — więc drugi `resolver 127.0.0.11 ...;` poszedł do środka
`location ~ \.php$`, zostawiając OCSP na publicznym DNS nietkniętym. Dodanie drugiego `resolver` w
TYM SAMYM kontekście (co próbowałem najpierw w `default.conf`, gdzie już był jeden na poziomie
`server`) kończy się `nginx: [emerg] "resolver" directive is duplicate` — złapane od razu przez
`nginx -t`/rzeczywisty restart, nie zostawione w kodzie.

**Zweryfikowane uruchomieniem, nie czytaniem:** `node` zatrzymany → `docker compose restart nginx`
→ kontener wstał czysto (bez `[emerg]`, bez pętli restartów), `curl` na `/` → 200, HTML odwołuje się
do `build/assets/...`, nie `@vite` (bo `public/hot` nie istniał — assety poprawnie zbudowane);
pobranie realnego pliku CSS/JS z `build/assets/` → 200 z poprawnym `content-type`; `/@vite/client`
→ 502, nginx nadal `Up` po tym żądaniu. `app`/`mysql`/`redis` NIE przebudowane (te same ID kontenerów
przed i po). `app.staging.conf` zweryfikowany WYŁĄCZNIE przez `nginx -t` w jednorazowym kontenerze
(bez certów Let's Encrypt, syntetyczny self-signed) — nie uruchomiony przeciw prawdziwemu ruchowi
staging, bo taki serwer w tej sesji nie istniał do przetestowania.

**Test — pierwsza wersja (grep) obalona w review, druga wersja (prawdziwy `nginx -t`) zastąpiła ją
całkowicie:** pierwsza wersja `tests/shell/cases/19_nginx_no_hardcoded_proxy_upstream.sh` była
statyczną analizą regexem `(proxy_pass|fastcgi_pass)\s+host:port;` nad całym drzewem
`docker/nginx/**/*.conf*`. Review odtworzyło DWA obejścia, oba nadal wywalające nginx dokładnie jak
oryginalny bug:
1. Spacja przed średnikiem (`proxy_pass https://host:port ;`) — regex wymagał `:[0-9]+;` bez
   spacji, więc formatowanie edytora go omijało.
2. Blok `upstream nodeup { server host:port; }` + `proxy_pass http://nodeup;` — zero trafień
   regexa. GORSZE niż pierwsze obejście: `resolve=` na linii `server` wewnątrz `upstream {}` to
   funkcja WYŁĄCZNIE nginx-plus, więc sztuczka ze zmienną, którą ta reguła rekomenduje jako
   naprawę, w ogóle nie da się tu zastosować — regex rekomendujący niedziałającą naprawę jest
   gorszy niż brak checka.

**Zasada (transferowalna, nie tylko dla tego pliku):** regex statyczny pinuje PISOWNIĘ dzisiejszego
błędu, nie WŁASNOŚĆ. Obie luki były pisownią, której regex nie przewidział. Gdzie prawdziwa
własność jest tanio wykonywalna (tu: `docker run --rm --network none ... nginx -t` — nginx albo
startuje, albo nie), wykonaj ją naprawdę zamiast przybliżać tekstowym dopasowaniem.

**Druga wersja — prawdziwe `nginx -t`:** case uruchamia `nginx:1.25-alpine` z `--network none`
(deterministycznie nierozwiązywalny upstream, offline, niezależnie od tego, jakie kontenery akurat
żyją na jakiejkolwiek sieci mostkowej) przeciw (1) obu prawdziwym, naprawionym plikom z repo —
muszą wystartować czysto — oraz (2) trzem syntetycznym, znanym-złym kształtom (literał oryginalny,
literał ze spacją, blok `upstream {}`) — każdy MUSI wywalić `nginx -t`. Dowiedzione
czerwono-potem-zielono na PRAWDZIWYCH plikach z repo (nie tylko syntetykach): `git stash` obu
naprawionych plików → FAIL, złapane dokładnie `default.conf` (`registro-node`) i
`app.staging.conf` (`app`); `git stash pop` → PASS. Wszystkie trzy syntetyczne złe kształty →
exit 1; naprawiona forma zmiennej → exit 0.

**Koszt czasowy — świadomy kompromis, nie przeoczenie:** `tests.md` twierdzi, że cały pakiet
działa "w dobrze poniżej sekundy, offline, bez prawdziwego demona Dockera". Ten JEDEN case łamie
to twierdzenie: `--network none` i tak dziedziczy `/etc/resolv.conf` HOSTA (kopiowany przez Dockera
nawet bez sieci), więc synchroniczny resolver libc dla literalnego upstreamu próbuje go realnie
osiągnąć zanim podda — ~5,2 s na zły kształt z gołym `--network none`. Nadpisanie
`/etc/resolv.conf` na `nameserver 127.0.0.1` + `options timeout:1 attempts:1` (adres loopback bez
nasłuchującego procesu, szybka porażka zamiast pełnego cyklu timeoutu) tnie to do ~1,2 s na zły
kształt. Cały case: ~4,5 s. Cały pakiet (27 pozostałych testów + ten, stan 2026-08-14): ~6,3 s
zamiast <2 s -- rosło z każdym dodanym niezależnym od tego case'u testem, ten sam realny koszt.
Uznane za wart tego kosztu, bo alternatywa (regex) dowiedziona jako przepuszczająca realne błędy,
jeden z nich niemożliwy do naprawienia wzorcem, który regex by "wykrył jako nieobecny".

**Sprawdzone dokumenty:** README.md i `docker-init.sh` (jedyna udokumentowana ścieżka "quick
start") uruchamiają `docker compose up -d --build` bez wskazywania serwisów — `node` wstaje
automatycznie, więc żaden udokumentowany happy path nie trafiał na ten bug wprost. Trafiał na niego
deweloper, którego `node` już nie działał (crash `npm install`, ręczne `docker compose stop node`,
albo — jak w tej sesji — kontener po prostu wyszedł) i który potem zrestartował/przebudował `nginx`.
`composer run dev` to osobna, nie-Dockerowa ścieżka (`npx concurrently` + `php artisan serve` +
`npm run dev` na hoście) — nie dotyka tego pliku w ogóle.

---

## Incydent 2026-08-15: pierwszy realny przebieg `deploy-production.yml` — bramka testowa nigdy
## nie stała na silniku bazy, na którym cokolwiek wdrażamy

`deploy-production.yml` istniało od dawna jako 300-linijkowy `workflow_dispatch`, ale
`gh run list --workflow=deploy-production.yml` pokazywał dokładnie JEDEN przebieg w całej
historii: dzisiejszy, pierwszy w ogóle wykonany, i padł na kroku "Run migrations and seeders":

```
2026_06_16_100002_add_analytics_virtual_columns .......... FAIL
SQLSTATE[42000]: 1064 ... near '>>'$.service_slug') VIRTUAL
```

### Przyczyna

`services.mariadb: image: mariadb:10.11` w bramce testowej, podczas gdy `docker-compose.prod.yml`
(to, na czym faktycznie stoi UAT) używa `mysql:8.0` — zweryfikowane z nagłówka zrzutu produkcji
(`mysqldump 10.13 Distrib 8.0.46`). Migracja z 16 czerwca (nie należąca do wydania, które utknęło
na tym blokerze) generuje kolumnę wirtualną przez `properties->>'$.service_slug'` — operator JSON
MySQL 8, którego MariaDB nie zna. Migracja była poprawna dla silnika, na którym faktycznie
wdrażamy; błędny był wybór silnika w samej bramce.

Ten sam mismatch (`mariadb:10.11` + `redis:7.0` zamiast `redis:7.2-alpine`) siedzi też w
`ci-staging.yml` i `test.yml` — NIE naprawione w tym samym diffie (świadomie, żeby nie mieszać
niezwiązanych plików), zostaje jako otwarty dług tej samej klasy.

### Rozwiązanie

`deploy-production.yml`: `mariadb:10.11` → `mysql:8.0`, `redis:7.0` → `redis:7.2-alpine` (oba
dokładnie dopasowane do `docker-compose.prod.yml`). Health-cmd, brak `-u` w `mysqladmin ping`,
`DB_USERNAME: root` — wszystko zostało bez zmian, bo zweryfikowane wprost, że działa identycznie
na `mysql:8.0`.

**Zweryfikowane realnym uruchomieniem (nie inspekcją), obie strony:**
- `mariadb:10.11`: dokładna DDL z migracji → `ERROR 1064 (42000) ... near '>>'`.
- `mysql:8.0`: ta sama DDL → sukces, exit 0.
- `root@%` istnieje domyślnie na `mysql:8.0` z samym `MYSQL_ROOT_PASSWORD` (`SELECT user,host FROM
  mysql.user` → `root | % | caching_sha2_password`) — TCP login jako root z hosta działa bez
  dodatkowych flag, obalając obawę o `caching_sha2_password`/`--default-authentication-plugin`
  (dotyczy tylko PHP <7.1.16/7.2.4, nieistotne dla PHP 8.3 tego projektu).
- PHP 8.3 `pdo_mysql` (ten sam obraz `app`, który uruchamia testy) połączył się z `mysql:8.0.46`
  (dokładnie ta sama wersja patch co produkcja) jako `root@%` przez `caching_sha2_password` bez
  żadnej dodatkowej konfiguracji.

**Test regresyjny:** `tests/shell/cases/30_deploy_production_db_engine_matches_prod.sh` — czyta
REALNE tagi obrazów z `deploy-production.yml` i `docker-compose.prod.yml` (nigdy na sztywno),
odpala prawdziwy kontener zadeklarowanego przez workflow silnika i przepuszcza przez niego DDL
wyciągnięty wprost z realnej migracji; negatywna kontrola na hardcoded `mariadb:10.11` musi
odrzucić tę samą DDL, inaczej test nie jest dyskryminujący. Dowiedzione czerwono-potem-zielono:
podstawienie starej wersji pliku (`mariadb:10.11`) daje czytelny FAIL z realnym błędem SQL w
komunikacie; przywrócenie fixu → PASS.

**Pułapka znaleziona przy pisaniu testu, nie w produkcyjnym kodzie:** pierwsza wersja ekstrakcji
obrazu przez `awk` dopasowywała luźne `/redis:\s*$/` bez kotwiczenia wcięcia — złapała `redis:`
zagnieżdżone w `depends_on:` (głębiej wcięte niż definicja serwisu) w `docker-compose.prod.yml` i
w rezultacie zwróciła obraz `mysql:8.0` jako rzekomy obraz redisa. Naprawa: kotwiczenie na
DOKŁADNYM wcięciu klucza serwisu najwyższego poziomu (`^  redis:$` w compose, `^      redis:$` w
workflow), nie samo `\s*`. Osobno: `mawk` (awk tej maszyny) nie zna `\s` — tylko klasy POSIX
(`[ \t]`), pierwsza wersja skryptu cicho nie dopasowywała niczego zamiast błędu.

### Zapobieganie

Ten sam wzorzec co incydent "6 bugów w `apply.sh`" i incydent nginx-upstream wyżej w tym pliku:
plik, który nigdy nie został faktycznie uruchomiony, nie jest zweryfikowaną infrastrukturą, tylko
jej opisem. `gh run list` przed zaufaniem dowolnemu `.github/workflows/*.yml` — zero przebiegów w
historii znaczy dokładnie to samo, co "nieprzetestowany kod": spodziewaj się więcej niż jednego
błędu przy pierwszym realnym uruchomieniu, nie tylko tego, który akurat zgłosił CI.

---

## Incydent 2026-08-15 (kontynuacja powyższego): silnik naprawiony, bramka i tak padała — 27
## failures niewidocznych na SQLite, trzy niezależne przyczyny + jeden zaszły w CI od zawsze błąd

Bezpośrednia kontynuacja incydentu powyżej (PR #187 naprawił `mariadb:10.11` → `mysql:8.0`). Ten
sam commit (`v0.13.0-rc11`): `docker compose exec app php artisan test` → 833 passed na SQLite,
zero failures. Bramka na `mysql:8.0` → **27 failed, 5 skipped, 806 passed**, 440s. Pełna analiza
mechanizmów + fix: `.claude/rules/tests.md` → "MySQL 8.0 gate — what SQLite hides" (nie duplikowane
tutaj). Skrót czterech przyczyn:

1. Raw `PRAGMA foreign_keys = OFF` (SQLite-only) w jednym teście — 1064 syntax error na MySQL.
2. Fixture wstawiająca `payments.status = 'verified'`, wartość spoza realnego enuma
   (`pending|success|failed|refunded`) — SQLite nie egzekwuje ENUM-a, MySQL odrzuca (1265).
3. **Realny, poważny mechanizm:** cztery pliki testowe miały `tearDown() { Mockery::close();
   parent::tearDown(); }` — odwrócona kolejność względem WŁASNEGO bezpiecznego `tearDown()`
   Laravela (który wywołuje `Mockery::close()` DOPIERO po rollbacku `RefreshDatabase`). Gdy
   oczekiwanie mocka nie zostało spełnione, `Mockery::close()` rzucał PRZED rollbackiem — cała
   transakcja testu (~150 wierszy z `RolePermissionSeeder`) zostawała otwarta na porzuconym
   połączeniu, trzymając blokadę na `permissions.name = 'settings.manage'` aż PHP-owy GC w końcu
   posprząta zerwany kontener aplikacji — dłużej niż jeden `innodb_lock_wait_timeout` (50s).
   KAŻDY kolejny test RefreshDatabase w CAŁYM pozostałym przebiegu (dowolna klasa) blokował się na
   pełne 50s zanim sam rzucił `SQLSTATE[HY000]: 1205`, kaskadowo przez kilka testów z rzędu.
4. **Faktyczny wyzwalacz #3, obecny w workflow od PIERWSZEGO commita repo, nigdy niezweryfikowany:**
   krok "Run PHPUnit tests" ustawiał `QUEUE_CONNECTION=redis`/`CACHE_DRIVER=redis`/`CACHE_STORE=redis`,
   nadpisując celowe `sync`/`array` z `.env.testing`, na którym oparte są setki istniejących testów
   (dokumentowane wprost w docblockach, np. `ProcessRentalReturnRemindersJobTest`). Pod `redis`
   każdy `ShouldQueueAfterCommit` po prostu czekał nieprzetworzony w Redisie zamiast wykonać się
   synchronicznie w teście.

**Naprawa:** krok "Run PHPUnit tests" w `deploy-production.yml` — `QUEUE_CONNECTION`/`CACHE_DRIVER`/
`CACHE_STORE` z powrotem na `sync`/`array` (ten krok legalnie nadpisuje tylko `DB_*`, żeby wskazać
efemeryczny `mysql:8.0` zamiast SQLite). 4 pliki testowe: usunięty szkodliwy `tearDown()` override
(bazowa klasa Laravela już bezpiecznie wywołuje `Mockery::close()`). 2 pliki testowe: naprawione
fixture/asercje (enum, PRAGMA→`Schema::disableForeignKeyConstraints()`). 2 kolejne pliki testowe:
naprawione osobne, niezwiązane założenia "zawsze SQLite" (`OrganizationSingletonLockMigrationTest`,
`TenantProvisioningGuardsTest`). Zweryfikowane realnym `mysql:8.0` (tymczasowy kontener, nigdy
dev-baza): 27/27 uprzednio failing testów → PASS pojedynczo i w grupie; pełny `--testsuite=Feature`
raz na końcu → **0 failed, 5 skipped (zaszłe, niezwiązane), 833 passed**.

**Zasada:** ten sam bug klasy "plik nigdy faktycznie nie uruchomiony" (patrz zasada incydentu
powyżej) — `QUEUE_CONNECTION: redis` siedziało w tym kroku od `4d20ef4` (initial commit), zero
przebiegów przez całą historię repo aż do tego dnia. Migracja z projektu-szablonu bez lokalnej
walidacji = dług, który czeka cicho aż ktoś faktycznie uruchomi ścieżkę. Osobno: `Mockery::close()`
w customowym `tearDown()` PRZED `parent::tearDown()` to wzorzec do unikania zawsze, niezależnie od
silnika bazy — Laravel już robi to bezpiecznie sam; SQLite tylko maskował konsekwencję.

---

## Incydent 2026-08-15: `v0.13.0-rc12` (hardening every service) crashlooped redis na UAT —
## dwuminutowa awaria produkcji, cofnięte do rc9

### Problem

Deploy `v0.13.0-rc12` na UAT dodał `security_opt: no-new-privileges:true` + `cap_drop: ALL` (+
selektywny `cap_add`) do każdej z sześciu usług w `docker-compose.prod.yml`. Redis wpadł w pętlę
restartów, log dosłownie:

```
find: ./appendonlydir: Permission denied
```

`docker compose up` przerwał z `dependency failed to start: container registro-redis is unhealthy`
— `app`, `nginx`, `horizon`, `scheduler` zostały w stanie `Created` i nigdy nie wystartowały. MySQL
wstał zdrowy. Operator cofnął do `rc9` ręcznie; strona stała ~2 minuty.

### Przyczyna

`redis:7.2-alpine`'s oficjalny `docker-entrypoint.sh` startuje jako root i, zanim zrobi `setpriv
--reuid redis --regid redis` (drop do uid 999), wykonuje `find . \! -user redis -exec chown redis
{} +` nad całym `/data`. Ten projekt sam ustawia `umask 0077` dla plików tworzonych przez
`redis-server` (ten sam skrypt, dalej w pliku) — więc `appendonlydir/`, katalog realnie utworzony
przez wcześniejszy, nie-hardenowany boot, ma tryb `0700`, właściciel `redis:redis`. `find` jako root
BEZ `CAP_DAC_OVERRIDE` podlega zwykłym bitom uprawnień tak samo jak każdy inny proces — `opendir()`
na katalogu `0700` nienależącym do niego (a root bez tej capability nie "jest" właścicielem w
sensie jądra) zwraca `EACCES`, `find` kończy się niezerowo, `set -e` w entrypoincie zabija kontener
PRZED jakimkolwiek `exec redis-server`.

`cap_drop: ALL` + `cap_add: [SETUID, SETGID]` (stan `rc12` przed poprawką) przeszedł przegląd
wcześniej, bo **działa bezbłędnie na świeżym wolumenie**: `redis:7.2-alpine`'s własny obraz ma
`/data` już własnościowo `redis:redis` w warstwie obrazu, a Docker zasiewa NOWY nazwany wolumen
zawartością obrazu przy pierwszym użyciu (zweryfikowane: `stat` na wolumenie, którego żaden
kontener jeszcze nie dotknął, pokazał `redis:redis` od razu) — `find` na takim wolumenie nie ma nic
do zrobienia, żadnego restrykcyjnego katalogu do wejścia. Luka otwiera się dopiero na wolumenie z
prawdziwą historią, a produkcyjny wolumen UAT miał wtedy trzynaście dni realnych danych.

### Rozwiązanie

Dodano `DAC_OVERRIDE` do `cap_add` redisa (`SETUID`, `SETGID`, `DAC_OVERRIDE`). `CHOWN` świadomie
NIE dodane — `chown redis {} +` w tym samym `find` jest no-opem w każdym realnym scenariuszu:
jądro (`chown_common()`) wymaga `CAP_CHOWN` tylko gdy docelowy UID faktycznie się zmienia, a
KAŻDY plik, po którym `find` chodzi na tym wolumenie — łącznie z samym punktem montowania `/data`,
sprawdzonym wprost `stat`em przed jakąkolwiek zmianą — jest już własnością `redis:redis`, albo z
wcześniejszego realnego boota, albo odziedziczoną z obrazu przy tworzeniu wolumenu. Żadna ścieżka
backup/restore w tym repo (`tenant-backup.sh`/`tenant-restore.sh`) nigdy nie dotyka `redis_data`,
więc nie ma kodu, który mógłby zostawić plik należący do roota.

**Zweryfikowane realnym uruchomieniem, nie inspekcją, oba kierunki (bug i fix), na tym samym
wolumenie z REALNĄ historią** (nie syntetycznymi plikami — organiczny boot, `SET`, `BGREWRITEAOF`,
`appendonlydir` powstały pod prawdziwym umaskiem tego projektu):
- Stary spec (`SETUID`+`SETGID`) → `find: ./appendonlydir: Permission denied`, dosłownie jak w
  incydencie.
- Nowy spec (+ `DAC_OVERRIDE`) → realne klucze wczytane (`DB loaded from append only file`),
  uwierzytelnione `PING` → `PONG`, `SAVE` (zapis NOWEGO pliku wprost do `/data`, ścieżka
  nieprzetestowana samym odczytem) → sukces.
- Ten sam test na GENUINELE świeżym wolumenie (nigdy nie dotkniętym) → sukces bez `DAC_OVERRIDE`
  ani `CHOWN`, potwierdzając dlaczego pierwotna weryfikacja rc12 nie złapała błędu.

**Cały stack, na realnym obrazie `ghcr.io/patrykgielo/registro:v0.13.0-rc12` (pull, nie build
lokalny), pod `docker-compose.prod.yml` niezmodyfikowanym poza tą jedną poprawką** — wszystkie
sześć usług doszło do `healthy` (`scheduler` do `Up`, brak healthchecka), realna migracja
(`php artisan migrate --force`) przeszła, realny `curl` przez hardenowany `nginx` do hardenowanego
`app` zwrócił `200` na `/up` i na pełnym widoku Blade. Zweryfikowano też negatywnie na poziomie
CAŁEGO stacka (nie tylko pojedynczego `docker run` na redisie): cofnięcie `cap_add` redisa do
starego spec + `docker compose up -d` na tym samym stacku odtworzyło DOKŁADNIE `dependency failed
to start: container hxtest-redis is unhealthy`, z `app`/`horizon`/`nginx`/`scheduler` w `Created`
— ten sam obraz awarii co na UAT.

**`app`, `horizon`, `scheduler`** (ten sam obraz, ten sam non-root `laravel` user od
Dockerfile:228) potwierdzone bez potrzeby jakiegokolwiek `cap_add` — re-zweryfikowane niezależnie
od istniejącego komentarza w pliku (nie zaufane samo w sobie), bo klasa błędu, która złamała redisa
(runtime chown/permission sweep trafiający w stan wolumenu z historią), fizycznie nie istnieje w
tym entrypoincie: brak jakiegokolwiek `find`/`chown` w `docker/entrypoint.sh`, własność `laravel:
laravel` zapieczona w obrazie (Dockerfile:222-226) i przypięta na UID 1000 od ADR-013, sprzed
istnienia hardeningu.

**`nginx`** (`NET_BIND_SERVICE`, `CHOWN`, `SETUID`, `SETGID`) potwierdzone jako już minimalne, nie
nadmiarowe — usunięcie `CHOWN` reprodukuje `nginx: [emerg] chown("/var/cache/nginx/client_temp",
101) failed (1: Operation not permitted)` za każdym razem, bo nginx inicjalizuje swoje katalogi
tymczasowe bezwarunkowo przy starcie, niezależnie od tego czy `proxy_cache` jest gdziekolwiek
skonfigurowany (w tym vhoście — `app.prod.conf` — nie jest).

**`pids_limit`** sprawdzony pod kątem forków Horizona (`config/horizon.php`'s production
`maxProcesses: 10`): realny pomiar na żywym, hardenowanym kontenerze pokazał 8 procesów w spoczynku,
limit `256` zostawia szeroki margines do skalowania w górę. Nie zmieniony.

### Test regresyjny

`tests/shell/cases/31_redis_hardening_survives_existing_appendonlydir.sh` — buduje wolumen z
REALNĄ historią (organiczny boot + `SET` + `BGREWRITEAOF`, nie ręcznie pisane pliki: katalog
zrobiony `mkdir`+`echo` dziedziczy umask powłoki testowej, 0755, i NIGDY nie odtwarza buga),
ekstraktuje `cap_add` redisa wprost z `docker-compose.prod.yml` (nigdy na sztywno), z syntetycznym
starym spec (`SETUID`+`SETGID`) jako negatywną kontrolą. Dowiedzione czerwono-potem-zielono:
`git stash` tego pliku → dokładny `find: ./appendonlydir: Permission denied` z komunikatem testu;
`git stash pop` → PASS.

### Zapobieganie

**Ten sam wzorzec co incydent `stage_volume()` (Faza 3, wyżej w tym pliku) i incydent nginx-upstream
(2026-08-12, wyżej): weryfikacja na świeżym/syntetycznym stanie nie dowodzi niczego o zachowaniu na
stanie z historią**, gdy operacja (tu: `find`+`chown` jako root, tam: `docker run` na własnym
obrazie z jego prawdziwym entrypointem) jest wrażliwa na to, co konkretnie już leży na dysku. Przy
hardeningu KAŻDEJ usługi w compose naraz — zweryfikuj każdą osobno przeciw stanowi, jaki miałaby
NAPRAWDĘ na produkcji (wolumen z danymi, nie pusty), nie przeciw temu, co najwygodniej postawić w
piaskownicy. "Działa na fresh volume" i "działa" to dwa różne twierdzenia, i tylko drugie ma
znaczenie dla usługi, która nigdy nie startuje od zera na żywym serwerze.

---

## Incydent 2026-08-15: `deploy.sh` — instalacja NOWEJ wersji na UAT padała na `status`, jedynej
## bezpiecznej diagnostyce jaką daje forced command, dokładnie na konfiguracji legacy

### Problem

Nowa wersja `deploy.sh` (task 4, stack-per-tenant) zainstalowana na UAT. Najbezpieczniejsza możliwa
akcja, `status`, zwracała kod 1 i zero wyjścia. `bash -x` zatrzymał się dokładnie tu:

```
+ case "${ACTION:-}" in
++ grep -m1 '^TENANT_PREFIX=' /var/www/registro/.env
++ cut -d= -f2-
+ prefix=
```
i dalej nic, mimo że kolejna linia to `docker ps`.

### Przyczyna

`deploy.sh` ma `set -euo pipefail`. Linia
```bash
prefix="$(grep -m1 '^TENANT_PREFIX=' "${APP_DIR}/.env" 2>/dev/null | cut -d= -f2-)"
```
przy **braku** klucza `TENANT_PREFIX` w `.env` (nie pustej wartości — braku linii w ogóle): `grep`
zwraca 1 (brak dopasowania), `cut` zwraca 0, `pipefail` bierze WYŻSZY z obu — pipeline zgłasza 1,
`set -e` zabija skrypt w tym miejscu, przed jakimkolwiek `docker ps`. **Brak `TENANT_PREFIX` to
dokładnie stan legacy** (`deployment.md`: „`TENANT_PREFIX=` PUSTE na legacy") — skrypt padał w
jedynej konfiguracji, w jakiej dziś realnie działa. UAT miał ten klucz nieustawiony —
zweryfikowane. Wzorzec wystąpił DWA razy w tym samym pliku: akcja `status` (linia ~100) i
`force_clear_flag()` (linia ~201, recovery function dla utkniętej flagi `maintenance.php`).

Przeszukanie CAŁEGO `scripts/server/` (`grep -n '\$(' *.sh | grep '|'`) pokazało, że **wszystkie
pozostałe pliki** (`apply.sh`, `sync-certificate.sh`, `tenant-backup.sh`, `tenant-check.sh`,
`tenant-restore.sh`, `check-certificate-expiry.sh`) już mają `|| true` na dokładnie tym samym
kształcie `grep -m1 '^KEY=' .env | cut -d= -f2-` — bug był izolowany do `deploy.sh`, jedynego pliku
gdzie ten wzorzec pojawił się bez ochrony.

### Rozwiązanie

`|| true` na SAMYM PODSTAWIENIU (`cut -d= -f2- || true`), nie na całej linii przypisania — zgodne z
konwencją już istniejącą w pięciu innych plikach `scripts/server/`. Brak klucza staje się legalnym
`prefix=""`, konsumowanym przez istniejący `${prefix:-registro}` fallback w obu miejscach —
identyczne zachowanie do „dziś" (przed refaktorem na per-tenant stacki), tylko bez zabijania
skryptu po drodze.

**Zweryfikowane realnym uruchomieniem, oba kierunki, oba wystąpienia:** `.env` bez linii
`TENANT_PREFIX` pod gołym `bash -c 'set -euo pipefail; ...'` — stara linia: exit 1, zero wyjścia
(dokładna reprodukcja objawu z UAT); nowa linia: exit 0, `prefix=[]`. Cały skrypt `status` z
prawdziwym `case` z pliku (nie kopią) i fakenym `docker` na PATH: stara wersja zabija się PRZED
`docker ps`; naprawiona dochodzi do `docker ps -a --filter name=registro-` i `exit 0`.

### Pułapka metodyczna znaleziona przy pisaniu testu regresyjnego, nie w kodzie produkcyjnym

Pierwsza wersja testu dla `force_clear_flag()` łapała kod wyjścia przez
`RC=0; ( set -euo pipefail; eval "$FN_SRC"; force_clear_flag ) || RC=$?` — i **przechodziła nawet
przeciwko niepoprawionemu źródłu**, mimo identycznej logiki wewnątrz. Przyczyna udokumentowana
wprost w manualu bash (`set`, opis `-e`): *"If a compound command ... sets -e while executing in a
context where -e is ignored, that setting will not have any effect until the compound command ...
completes."* Prawa strona `||` jest DOKŁADNIE takim ignorowanym kontekstem — `set -e` WEWNĄTRZ
podpowłoki, która sama jest operandem `||`, jest więc kompletnym no-opem, niezależnie od tego, że
został ustawiony jawnie w pierwszej linii tej podpowłoki. Naprawa: podpowłoka jako samodzielna
instrukcja (`( set -euo pipefail; ...; force_clear_flag )` na własnej linii), kod wyjścia
odczytywany osobną instrukcją `RC=$?` zaraz po niej — nigdy jako operand `||`/`&&`.

### Zapobieganie

**Ten sam mechanizm co incydent nginx-upstream i incydent `stage_volume()` wyżej w tym pliku: linia
wygląda poprawnie przy czytaniu, wyłapało ją dopiero uruchomienie.** `grep -m1 '^KEY=' plik | cut
...` pod `pipefail`, bez `|| true`, zabija skrypt dokładnie wtedy, gdy KEY jest opcjonalny i legalnie
nieobecny — czyli dokładnie w przypadku, po który ten wzorzec sięga się najczęściej (odczyt
pojedynczego, opcjonalnego klucza z `.env` bez `source`). Przy dodawaniu NOWEGO takiego odczytu w
`scripts/server/**`: `|| true` na podstawieniu jest domyślną, już ustaloną konwencją tego katalogu —
sprawdź nowy `grep | cut` przeciw `.env` bez tego klucza, nie tylko z pustą wartością klucza (dwa
różne stany, tylko pierwszy odtwarza tę klasę błędu). Osobno, dla samych testów: przy łapaniu kodu
wyjścia podpowłoki z jawnym `set -e` w środku — NIGDY jako operand `||`/`&&`, zawsze jako
samodzielna instrukcja z `RC=$?` zaraz po niej.

---

## Incydent 2026-08-15 (kontynuacja incydentów z tego samego dnia wyżej): ten sam rozjazd silnika
## siedział w TRZECH workflowach naraz — dwa z nich mają zero przebiegów do dziś

`deploy-production.yml`'s `mariadb:10.11`→`mysql:8.0`/`redis:7.0`→`redis:7.2-alpine`/
`QUEUE_CONNECTION: redis`→`sync` (incydenty wyżej, PR #187/#188) okazał się skopiowany identycznie
do `ci-staging.yml` i `test.yml` — nie oddzielnymi błędami, tym samym z projektu-szablonu, wklejonym
trzy razy. `gh run list --workflow=ci-staging.yml` i `--workflow=test.yml` → oba puste, zero
przebiegów w całej historii repo. Odkryte tym samym mechanizmem co incydent `deploy-production.yml`
wyżej (pierwsze realne uruchomienie znalazło błąd), ale odwrotnie: dla tych dwóch plików nie było
żadnego uruchomienia — błąd znaleziono przez ANALOGIĘ do pliku, który dopiero co padł, nie przez
własny przebieg. To znaczy, że naprawa jest **niezweryfikowana na tych dwóch plikach w GitHub
Actions** — zweryfikowana lokalnie (patrz niżej), ale nie w środowisku runnera.

**Naprawa (identyczna w obu plikach, ten sam komentarz co `deploy-production.yml`):**
`mariadb:10.11` → `mysql:8.0`, `redis:7.0` → `redis:7.2-alpine` w `services:`; krok testów:
`QUEUE_CONNECTION`/`CACHE_DRIVER`/`CACHE_STORE` z `redis` na `sync`/`array` (dopasowane do
`.env.testing`), `REDIS_HOST`/`REDIS_PORT` usunięte jako martwe (nic ich już nie czyta z tym
sterownikiem). Rozróżnienie zachowane wprost w komentarzu: silnik **bazy** ma odpowiadać produkcji
(decyduje o poprawności testowanego kodu — MariaDB nie zna operatora `->>`), sterownik **kolejki**
ma odpowiadać `.env.testing` (decyduje o determinizmie testu — pod `redis`
`ShouldQueueAfterCommit` nie wykonuje się synchronicznie).

**Zweryfikowane realnym uruchomieniem `test.yml`'s dokładnych kroków lokalnie** (efemeryczne
`mysql:8.0`+`redis:7.2-alpine` w Dockerze, obraz `app-app:latest` z `--network host`, repo
skopiowane do piaskownicy z `vendor/` podpiętym bind-mountem read-only z realnego katalogu —
NIE dev-stack, osobne kontenery, posprzątane po teście): `php artisan migrate --force` przeszło
WSZYSTKIE migracje, łącznie z `2026_06_16_100002_add_analytics_virtual_columns` (dokładnie tą, która
odrzucała `->>` na MariaDB w incydencie `deploy-production.yml`) — `DONE` na `mysql:8.0`. Zamiast
pełnego apartamentu Feature (już zweryfikowanego dziś w prawdziwym CI na `deploy-production.yml`,
833 passed) — wąski `--filter=ProcessRentalReturnRemindersJobTest` (9 testów jawnie zależnych od
synchronicznego `ShouldQueueAfterCommit`) uruchomiony DWA RAZY na tym samym kontenerze: pod
`QUEUE_CONNECTION=redis` (stara, błędna wartość) → **5 z 9 failed** (powiadomienia odroczone do
Redisa, nigdy nie wykonane w teście); pod `QUEUE_CONNECTION=sync` (naprawiona wartość) →
**9/9 passed**. Czerwono-potem-zielono na PRAWDZIWEJ przyczynie, nie tylko na literalnej zmianie
YAML.

**Co POZOSTAJE niezweryfikowane, wprost:** `ci-staging.yml` **nie da się** sprawdzić end-to-end —
`deploy` job celuje w `docker-compose.staging.yml` i sekrety `STAGING_VPS_*` na maszynie PreProd,
która nie jest kupiona. Test/build/gate część tego pliku ma identyczny kształt do `test.yml`
(zweryfikowany lokalnie jak wyżej, te same kroki), ale sam plik jako całość nigdy nie przebiegł w
GitHub Actions i nadal nie przebiegnie, dopóki maszyna PreProd nie istnieje. Nie zaokrąglać tego do
"zweryfikowane" — zweryfikowany jest wzorzec silnika/sterownika, nie ten konkretny plik w tym
konkretnym środowisku.

### Zapobieganie

Ten sam wzorzec co "6 bugów w `apply.sh`" i oba incydenty `deploy-production.yml` wyżej: plik bez
przebiegów w historii nie jest zweryfikowaną infrastrukturą. **Dodatkowo tutaj:** gdy jeden plik z
tej klasy okazuje się zepsuty, przeszukaj CAŁY `.github/workflows/` pod kątem TEGO SAMEGO
skopiowanego bloku (`services:`, wersje obrazów, override'y env) — kopiowanie z projektu-szablonu
oznacza, że błąd prawie na pewno nie jest odosobniony. `gh run list --workflow=<plik>` przed
zaufaniem KAŻDEMU workflow, nie tylko temu, nad którym akurat się pracuje.

---

## 2026-08-16: koszt minut Actions — cache warstw Dockera, usunięcie `ci-staging.yml`, `skip_tests`

Kontynuacja optymalizacji zapoczątkowanej PR #192 (seedery raz na proces, test job 214s→80s).
Trzy zmiany w `deploy-production.yml` + usunięcie martwego pliku, wszystkie w jednej sesji.

### 1. `ci-staging.yml` usunięty jako potwierdzony martwy kod

Zero przebiegów w całej historii Actions (`gh run list --workflow=ci-staging.yml`), sekrety
`STAGING_VPS_*` nigdy nie istniały (`gh secret list` → tylko `HEALTH_CHECK_HOST` jako zmienna,
jedno środowisko `production`), a maszyna PreProd, w którą celuje jego `deploy` job, nie jest
kupiona. Dokładnie ten sam wniosek co incydent 2026-08-15 wyżej ("ten sam rozjazd silnika... dwa z
nich mają zero przebiegów do dziś") już sygnalizował, tylko wyciągnięty do końca. Referencje
zaktualizowane: `.claude/agents/devops-engineer.md` (lista workflow), `production-readiness-checklist.md`
(dopisek superseding, nie przepisanie historii), `.github/workflows/RELEASE_PROCESS.md` (przepisany
całościowo — opisywał model push-tag-triggeruje-deploy, nieprawdziwy od dawna, sprzed komentarza
"Disabled for Registro migration" w każdym pliku workflow).

### 2. Cache warstw Dockera w `build` — `type=gha`, nie `type=registry`

`docker build --no-cache --pull` zamieniony na `docker/build-push-action` z
`cache-from/cache-to: type=gha,scope=registro-image,mode=max,ignore-error=true` (wymaga
`docker/setup-buildx-action` — sterownik `docker` domyślny na runnerach nie eksportuje żadnego
cache backendu poza inline).

**Rozstrzygnięcie `gha` vs `registry`, i dlaczego NIE jest to policzone, tylko uzasadnione
logicznie:** ten pipeline buduje WYŁĄCZNIE z `workflow_dispatch` na git TAGU (`inputs.version`),
nigdy z pusha na branch. Reguła dostępu GitHuba do cache Actions to udokumentowane "bieżący ref,
ref bazowy, branch domyślny" (docs.docker.com/build/cache/backends/gha/) — **niezweryfikowane**,
czy tag ref liczy się jako własny, trwale odizolowany zakres (co zrobiłoby ten cache bezużytecznym
między wydaniami) czy trafia pod fallback brancha domyślnego. `type=registry` nie ma tej
niejednoznaczności (zwykły OCI pull po nazwie, bez ACL na ref) — ale requiruje własny cleanup w
GHCR. `cleanup-cache.yml` w repo już celuje w schemat `buildcache-*` (dokładnie tę architekturę) —
zweryfikowane, że nigdy nic go nie zasiliło (`gh api .../packages/container/registro/versions` →
zero tagów `buildcache-*`), więc nie jest to w konflikcie z wyborem `gha`, tylko pozostaje martwym,
niedotkniętym kodem sprzed tej decyzji. `type=gha` wybrany, bo tania pomyłka: brak trafienia cache
kosztuje dokładnie tyle, co dziś (3,3 min), zero wpływu na storage GHCR, zero nowego cleanupu do
utrzymania. Darmowy limit 10 GB/repo z automatyczną eksmisją LRU (bez ryzyka billingu na koncie bez
Pro/Team/Enterprise — zweryfikowane z changelogu GitHuba z 2025-11-20) pasuje do „użytkownik płaci z
własnej kieszeni" lepiej niż rosnący prywatny storage w GHCR.

**Diagnostyka do wykonania PRZY PIERWSZYCH DWÓCH realnych dispatchach** (nie da się tego
zweryfikować bez faktycznego uruchomienia na GitHubie, którego ta sesja nie wykonała — zakaz
dispatchowania workflowów): dwa różne tagi wersji pod rząd, log kroku "Build and push image" w
DRUGIM przebiegu. Warstwy `apt-get`/`docker-php-ext-install`/`composer install`/`npm ci` oznaczone
`CACHED` → działa międzytagowo zgodnie z projektem. Brak `CACHED` na żadnej → ACL GitHuba
skopował cache per-tag, zero zysku dla tego kształtu pipeline'u — fallback to `type=registry` z
JEDNYM reużywanym tagiem (np. `buildcache-latest`) + `provenance: false`, żeby ograniczyć
powierzchnię nietagowanych manifestów do wyczyszczenia.

**`provenance: false`/`sbom: false`** dodane celowo — `docker/build-push-action` domyślnie
generuje adnotacje supply-chain jako dodatkowe nietagowane obiekty w TYM SAMYM pakiecie GHCR co
obrazy wydań; bez potrzeby na wewnętrznym pipeline deployu, i upraszcza że jedyne nietagowane
śmieci, jakie ten job może wytworzyć, to wpisy w cache Actions (sprzątane automatycznie przez
GitHub), nie coś w GHCR wymagające ręcznego czyszczenia.

**Zysk build joba: NIE zmierzony, tylko oszacowany logiką warstw Dockerfile.** Warstwy
`apt-get install`+`docker-php-ext-configure/install`+`pecl install redis` (linie 37-71) leżą NAD
`COPY composer.json`/`COPY . .` i nie zależą od kodu aplikacji ani lockfile'ów — historycznie
najwolniejsza część obrazów PHP (kompilacja rozszerzeń) jest cache-eligible przy KAŻDYM buildzie,
niezależnie od tego co się zmieniło w release. Warstwy `composer install`/`npm ci` cache-eligible
tylko gdy `composer.lock`/`package-lock.json` niezmienione między wydaniami — częste, ale nie
gwarantowane. Bez pomiaru nie da się podać liczby; oczekiwanie to zauważalne, ale niepewne co do
wielkości skrócenie 3,3 min buildu przy niezmienionych lockfile'ach, bliskie zeru gdy się zmieniają
— nigdy gorsze niż dziś (`ignore-error=true` na cache-to, `cache-from` samo w sobie nie może
spowolnić buildu poniżej stanu bez cache).

### 3. `skip_tests` — bramkowany podwójnym potwierdzeniem, nie gołym boolean

Rozważone i odrzucone: (a) goły boolean z ostrzeżeniem w logu — zbyt łatwy do przypadkowego
zaznaczenia przy ponownym dispatchu z zapamiętanymi wartościami UI; (b) automatyczne sprawdzenie
"czy ten tag miał już udany przebieg testów" przez `gh run list`/API — odrzucone, bo dopasowanie po
NAZWIE taga jest kruche jeśli tag zostanie kiedykolwiek przestawiony na inny commit, a automatyczna
zielona lampka to dokładnie ten rodzaj "wygląda bezpiecznie samo z siebie" mechanizmu, przed którym
ta flaga ma chronić operatora, nie zastępować jego osąd.

Wybrane: `skip_tests: boolean` (default `false`) + `skip_tests_confirm: string` (default `''`),
musi DOKŁADNIE zgadzać się z `inputs.version` żeby pominięcie faktycznie zadziałało — wzorzec
identyczny do `tenant-restore.sh --confirm-slug` już w tym repo. Nowy job `preflight` (bez
`needs`, zawsze biegnie, ~5s) jest jedynym miejscem porównania — `test`/`build`/`deploy` czytają
`needs.preflight.outputs.skip_tests`, żadne z nich nie duplikuje logiki porównania.

**Fail-safe, nie fail-shrink, zastosowane wprost:** `skip_tests=true` z NIEPASUJĄCYM
`skip_tests_confirm` (literówka, pusty, zły tag) → `preflight` kończy się `::error::` i exit 1,
CAŁY przebieg pada w sekundach, PRZED jakimkolwiek checkoutem/buildem. Świadomie NIE spada cicho z
powrotem na "uruchom testy" — to byłoby bezpieczne dla kodu, ale operator, który poprosił o
pominięcie i dostał zamiast tego wolniejszy, ale w końcu zielony deploy, nie ma żadnego sygnału że
jego flaga nie zadziałała.

**Skipnięty `test` job wymagał jawnych `if:` w `build`/`deploy`.** Domyślna semantyka `needs:` bez
`if:` odpowiada `success()` — job, który zgłasza się jako `skipped` (bo jego własny `if:` był
`false`), NIE liczy się automatycznie jako spełniający zależność; bez jawnego
`needs.test.result == 'success' || needs.test.result == 'skipped'` przy KAŻDYM
`skip_tests=true` przebiegu `build`/`deploy` po prostu nigdy by się nie uruchomiły, cicho. Nie
zweryfikowane realnym uruchomieniem na GitHubie (zakaz dispatchowania) — zweryfikowane wyłącznie
przez dokumentację GitHuba o zachowaniu `needs`/`success()` przy jobach skipniętych; pierwszy realny
dispatch z `skip_tests=true` jest jedynym sposobem na dowiedzenie tego wprost.

### Zapobieganie

Przy DOWOLNYM nowym `if:` warunkującym job w łańcuchu `needs:` — sprawdź, czy downstream jobs mają
WŁASNY jawny `if:` obejmujący `.result == 'skipped'`, nie polegaj na domyślnym `success()`. Przy
cache Dockera w pipeline triggerowanym WYŁĄCZNIE tagami (nie branchami) — sprawdź dokumentację ACL
wybranego backendu cache pod kątem zakresu per-ref, zanim obiecasz przyspieszenie; jeśli nie da się
zweryfikować bez realnego dispatcha, wybierz backend, którego najgorszy przypadek to "brak zysku",
nie "cichy koszt" (tu: `type=gha` nad `type=registry`, z tego samego powodu co
`ignore-error=true` na `cache-to` — cache to optymalizacja, nigdy nie powinna umieć zablokować albo
spowolnić poniżej baseline realnego deployu).

### Poprawka tego samego dnia (przegląd koordynatora, przed shippingiem): `preflight` sam dokładał
### stały koszt do KAŻDEGO wdrożenia — dokładnie temu, co miało zadanie ciąć

Punkt 3 powyżej opisuje pierwszą wersję `skip_tests` — osobny job `preflight` jako jedyne miejsce
porównania boolean+confirm, z twardym `::error::`+`exit 1` przy niezgodności. Odesłane w code
review PRZED mergem, nie znalezione przez uruchomienie.

**Problem, którego nie uwzględniła pierwsza wersja:** GitHub Actions nalicza KAŻDY job z
zaokrągleniem w górę do pełnej minuty, niezależnie od realnego czasu trwania. `preflight` wykonywał
się w kilkanaście sekund, ale liczył się jako minuta — **przy każdym wdrożeniu, także tym z
`skip_tests=false`**, czyli w zdecydowanej większości dispatchy. W zadaniu, którego celem jest
obcięcie rachunku za minuty Actions, stały dodatkowy job dokładał minutę do KAŻDEGO przebiegu, żeby
obsłużyć przypadek używany rzadko — zjadając część zysku z cache'u warstw (punkt 2 powyżej).

**Naprawa:** `preflight` usunięty całkowicie. Warunek pominięcia wyrażony wprost w `if:` joba
`test` (`!(inputs.skip_tests == true && inputs.skip_tests_confirm == inputs.version)`), bez
pośrednictwa osobnego joba/outputów. **Fail-safe zamiast fail-loud jako świadoma zmiana, nie tylko
efekt uboczny usunięcia joba:** niezgodność potwierdzenia teraz oznacza "testy się wykonują"
(dokładnie domyślne zachowanie `skip_tests=false`), zamiast wywalać CAŁY przebieg przed
jakimkolwiek buildem. To strefa lepsza na dwóch osiach naraz, nie kompromis: operator z literówką w
`skip_tests_confirm` dostaje pełny, bezpieczny deploy zamiast zera — bezpieczniejsze zachowanie
(uruchom testy) było o krok, a stara wersja i tak do niego nie spadała, tylko przerywała wszystko.
Głośność zachowana, przeniesiona tam, gdzie nic nie kosztuje: krok "Report skip_tests outcome" w
istniejącym jobie `build` (uruchamia się zawsze, gdy `test` zakończył się sukcesem lub został
pominięty — czyli w każdym scenariuszu poza realną, niezwiązaną porażką testów), emitujący
`::warning::` w dwóch sytuacjach: testy faktycznie pominięto, LUB poproszono o pominięcie a
potwierdzenie się nie zgadzało i testy poszły mimo to. Krok wewnątrz już-uruchamianego, już-płatnego
joba nie dokłada osobnej zaokrąglonej minuty — to nie optymalizacja tej samej klasy co osobny job,
to zupełnie inna kategoria kosztu (sekundy wewnątrz ~3-minutowego joba, nie nowy wpis w billing).

**Co POZOSTAJE niezweryfikowane, tak jak w wersji z `preflight`:** czy `needs.test.result ==
'skipped'` faktycznie zachowuje się jak udokumentowano (build/deploy uruchamiają się mimo
pominiętego `test`) — nie do sprawdzenia bez realnego dispatcha (zakaz dispatchowania w tej
sesji). Zmiana architektury (jeden job mniej) nie zmienia tego, co dokumentacja GitHuba twierdzi o
`needs`/skipped jobs — tylko usuwa TRZECIE miejsce (`needs.preflight.result`), które musiałoby się
zgadzać.

**Zasada:** przy projektowaniu bramki, która uruchamia się RZADKO (tu: `skip_tests=true`) —
policz koszt WSPÓLNEJ ścieżki (częsty przypadek), nie tylko koszt samej bramki. Osobny job do
walidacji dwóch stringów wygląda tanio przy czytaniu kodu — jest tani per-job, ale w GitHub
Actions minimalna jednostka rozliczeniowa to cały job, nie krok, więc "tani" job i tak kosztuje
pełną zaokrągloną minutę, płaconą przez WSZYSTKIE wywołania, nie tylko te korzystające z bramki. Gdy
walidacja może zamiast tego żyć jako `if:` na już-istniejącym jobie (lub krok wewnątrz
już-istniejącego, już-płatnego joba) — to jest tańsze z definicji, niezależnie od tego, jak mało
faktycznej pracy wykonuje sam osobny job.

---

## 2026-08-16: `composer audit` + skan obrazu (Trivy) — dwa nowe kroki, zero nowych jobów, tryb
## raportujący

Dwa sprawdzenia bezpieczeństwa, których do tej pory nie było w ogóle (`grep -rn "composer audit"
` w `.github/`/`scripts/`/`composer.json` — zero trafień; jedyne dopasowanie do "scan" w
`deploy-production.yml` to `ssh-keyscan`). Zero Dependabota/Renovate. Oba dodane jako KROKI w
już istniejących jobach (`test`, `build`) — nie osobne joby — z tego samego powodu co punkt
bezpośrednio powyżej (`preflight`): GitHub Actions liczy każdy job z zaokrągleniem w górę do
pełnej minuty, więc osobny job dokładałby stały koszt do KAŻDEGO wydania, nie tylko do tego,
które faktycznie coś znajdzie.

### `composer audit --locked`, krok w jobie `test` (`test.yml` I `deploy-production.yml`)

> Od 2026-12-22 w `test.yml` ten krok jest w jobie `lint` (job `test` rozbity na shardy — wpis 2026-12-22 niżej).

**`--locked` czyta bezpośrednio `composer.lock`, nie zainstalowane pakiety** — zweryfikowane
źródłowo (`AuditCommand::getPackages()`: przy `--locked` woła `$composer->getLocker()
->getLockedRepository(...)`, nigdy `InstalledRepository`) I empirycznie (uruchomienie `composer
audit --locked` bez `vendor/` w ogóle dało IDENTYCZNY wynik co z pełnym `composer install`).
Domyślne zachowanie komendy (bez `--locked`) audytuje zainstalowane pakiety — więc gdyby krok
`Install Composer dependencies` kiedykolwiek dostał `--no-dev`, audyt bez `--locked` cicho
przestałby widzieć `require-dev`. `--locked` usuwa to sprzężenie zamiast polegać na tym, że nigdy
się nie pojawi. Dziś ten krok NIE ma `--no-dev`, więc obie ścieżki dają ten sam wynik — ale
`--locked` jest odporne na przyszłą zmianę tamtej linii, którą ten krok i tak nie kontroluje.

**Bez `--no-dev` na samym audycie** — `require-dev` biegnie w CI z tym samym dostępem co
`require`, więc jego podatności to realne ryzyko powierzchni CI, nie szum. Zmierzona różnica na
tym repo (2026-08-16): 3 podatności `symfony/yaml` (niskiego ryzyka), reszta identyczna —
tani koszt za pełny obraz.

**Zmierzony wynik na tym repo, 2026-08-16 (dryfuje codziennie — bazy podatności aktualizują się
non-stop, nie traktować jako trwały stan):** `composer audit --locked` → **35 podatności w 11
pakietach** (5 high, 24 medium, 6 low). Najwięcej w `guzzlehttp/guzzle` (9) i `league/commonmark`
(6, wszystkie DoS, brak CVE dla większości — publikowane przez GitHub Advisory bez przypisanego
CVE). Bez `require-dev` (`--no-dev`): 32/11→10 pakietów — różnica to dokładnie 3 wpisy
`symfony/yaml` (low). `laravel/framework` ma jedną podatność (temporary signed URL path
confusion, `<12.61.1`) — WARTE osobnego sprawdzenia przy najbliższej okazji, poza zakresem tej
zmiany.

**Fail-safe, nie fail-shrink:** `composer audit` zwraca TYLKO 0 (`STATUS_OK`) albo 1
(`STATUS_FAILED`) — ten sam kod dla "znaleziono podatności" i dla "audyt się nie wykonał"
(zweryfikowane: projekt bez ŻADNYCH pakietów do audytu, mimo `--locked`, drukuje pusty stdout i
zwraca 1 z komunikatem o błędzie na stderr, nie JSON). Krok NIE ufa samemu kodowi wyjścia —
sprawdza, czy stdout to poprawny JSON (`jq -e . plik.json`); jeśli nie, raportuje **"DID NOT
COMPLETE"** w summary i `::warning::`, nigdy "brak podatności". Zweryfikowane trzema realnymi
przebiegami (nie inspekcją): 35 znalezisk na tym repo, projekt bez podatności (`psr/log` samo w
sobie, exit 0), projekt bez żadnych zainstalowalnych pakietów (composer sam zwraca błąd, exit 1,
pusty stdout) — wszystkie trzy dają poprawną gałąź w skrypcie.

### Trivy, krok w jobie `build`, po `docker/build-push-action` (`deploy-production.yml` tylko —
### `test.yml` nie buduje obrazu, więc nie ma czego skanować)

**Trivy, nie Grype** — oba nie wymagają konta/tokenu, oba mają natywną akcję GitHuba. Trivy
wybrany, bo jeden binarny skaner pokrywa jednocześnie warstwę OS i zależności językowe (co
akurat tu jest planowo WYŁĄCZONE, patrz niżej), ma wbudowane cache'owanie bazy CVE w samej akcji
(`cache: true` domyślnie) i szerszą adopcję (natywne pluginy GitLaba/Jenkinsa też, gdyby kiedyś
było to istotne). Grype bywa ~30-40% szybszy na samym skanie obrazu, ale to różnica rzędu
sekund przy budżecie tego joba (~3 min) — nieistotna tutaj.

**Baza CVE: brak tokenu wymaganego, ale znany, udokumentowany rate-limit na anonimowe pobrania z
`ghcr.io/aquasecurity/trivy-db`** (aquasecurity/trivy-action#389, aquasecurity/trivy discussion
#8009 — realny, opisany szeroko incydent społeczności, nie hipoteza). Lokalny test (obraz
`aquasec/trivy:latest`, nie akcja) pobrał bazę z `mirror.gcr.io/aquasec/trivy-db:2`, NIE z
`ghcr.io` — więc źródło bazy najwyraźniej się zmieniło/zdywersyfikowało od czasu tamtych
zgłoszeń, ale **nie zweryfikowane, czy `aquasecurity/trivy-action`/`aquasecurity/setup-trivy`
(inny binarny installer niż obraz Dockera użyty do lokalnej weryfikacji) używa tego samego
mirrora domyślnie**. Cache akcji (`cache: true`, zostawiony domyślnie włączony) jest tańszym
zabezpieczeniem niż zakładanie, że problem zniknął — jeśli pierwszy realny dispatch złapie
`TOOMANYREQUESTS`, oba zgłoszenia wyżej to punkt startowy.

**Tylko warstwa OS (`vuln-type: os`, nie domyślne `os,library`) — zmierzone, nie zgadywane,
że `library` dubluje `composer audit`.** Lokalny skan TEGO SAMEGO zbudowanego obrazu
(`OPCACHE_MODE=production`, dokładnie build-arg używany w `deploy-production.yml`) pokazał, że
Trivy własnym skanerem `composer-vendor` widzi DOKŁADNIE te same 10 pakietów co `composer audit
--locked --no-dev` (`dompdf/dompdf`, `guzzlehttp/guzzle`, `guzzlehttp/psr7`,
`laravel/framework`, `league/commonmark`, `psy/psysh`, `symfony/html-sanitizer`,
`symfony/http-foundation`, `symfony/polyfill-intl-idn`, `symfony/routing`) — 32 znaleziska w obu
narzędziach. Włączenie `library` obok dedykowanego `composer audit` dawałoby DWA sprawdzenia tej
samej rzeczy, z ryzykiem że kiedyś zaczną się nie zgadzać (różne źródła danych o podatnościach —
Packagist/FriendsOfPHP dla `composer audit`, GitHub Advisory DB + NVD dla Trivy) bez żadnego
sposobu, żeby operator wiedział, które liczby są "prawdziwe". `npm`-owe devDependencies frontendu
NIE trafiają do finalnego obrazu (Dockerfile kopiuje tylko `public/build`, nie `node_modules`) —
potwierdzone tym samym lokalnym skanem: zero znalezisk językowych poza composerem.

**Zmierzony wynik na tym repo, 2026-08-16, TYLKO warstwa OS (obraz zbudowany lokalnie,
`OPCACHE_MODE=production`, Debian 13.6/"trixie" — baza `php:8.3-fpm`):** **2275 znalezisk.**
Rozkład: 730 low, 729 medium, 701 UNKNOWN (Debian nie przypisał CVSS — osobny kubełek w
podsumowaniu joba, celowo NIE złączony z "low", bo to inna kategoria: nieocenione, nie
nisko-ocenione), 122 high, **19 critical**. Z fixem dostępnym: 854/2275. **Wszystkie 19 critical
BEZ dostępnego fixa upstream** — sprowadzają się do 6 odrębnych CVE (4× `perl`/`libperl5.40`/
`perl-base`/`perl-modules-5.40` — jeden pakiet źródłowy, cztery binarne; 1× `libxml2`+
`libxml2-dev`; 1× `linux-libc-dev`), nie 19 niezależnych problemów. To bezpośrednio uzasadnia
domyślny `exit-code: '0'`: bramka blokująca na surowej wadze dziś zablokowałaby KAŻDE wydanie na
stałe (Debian jeszcze nie wydał poprawek), nie złapałaby żadnej realnej regresji. Ta sama liczba
jest też mocnym, zmierzonym argumentem za już zaplanowanym, osobnym zadaniem (PR #198, podział
obrazu bazowego) — mniejszy obraz runtime = mniejsza powierzchnia OS, ale ta zmiana świadomie NIE
dotyka `Dockerfile`, żeby regresję dało się przypisać jednej przyczynie.

**Podsumowanie w `$GITHUB_STEP_SUMMARY`, nie pełna lista.** 2275 wierszy byłoby nieczytelne i
ryzykowałoby limit rozmiaru step summary (1 MiB). Krok publikuje: liczby wg wagi (z podziałem
fixed/unfixed), pełną listę TYLKO dla `CRITICAL` (bo tych jest mało i są najważniejsze), i
przesyła pełny JSON jako artefakt (`actions/upload-artifact`, 30 dni retencji) dla kogokolwiek,
kto potrzebuje reszty. Ten sam wzorzec fail-safe co przy `composer audit`: brak pliku wyniku
(`trivy-results.json` puste/nieobecne) raportuje **"DID NOT COMPLETE"**, nigdy "0 znalezisk".

**Niezweryfikowane, nazwane wprost, nie zaokrąglone do "działa":**
1. Czy dane logowania GHCR z wcześniejszego `docker/login-action` w tym samym jobie faktycznie
   przenoszą się na klienta rejestru Trivy przy `image-ref: ghcr.io/...` (oczekiwane przez
   standardowy Docker credential store, którego Trivy używa domyślnie — ale nie sprawdzone
   realnym dispatchem, bo dispatchowanie zabronione w tej sesji).
2. Czy `aquasecurity/setup-trivy` (installer używany przez `trivy-action`) pobiera bazę z tego
   samego mirrora co obraz `aquasec/trivy:latest` użyty do lokalnej weryfikacji.
3. Czy cache akcji (`cache: true`) faktycznie trafia/chybia zgodnie z dokumentacją przy
   pierwszym i drugim realnym dispatchu — do sprawdzenia dopiero przy faktycznym użyciu.

**Jak przełączyć na tryb blokujący (oba sprawdzenia, jedna wartość każde):**
- `composer audit`: nie ma osobnej flagi — krok zawsze parsuje wynik do summary i kończy się
  `exit 0`. Zamiana na blokujący: dodać `exit "$AUDIT_EXIT"` na końcu bloku `run:` (po sekcji
  budującej summary), zamiast bezwarunkowego sukcesu. Rozważyć `--ignore-severity=low` najpierw,
  żeby nie blokować na kategorii, która i tak nie jest priorytetem.
- Trivy: `exit-code: '0'` → `'1'` w kroku "Scan image for OS vulnerabilities" (`deploy-
  production.yml`). PRZED przełączeniem: dodać `ignore-unfixed: true` i zawęzić `severity` do
  `CRITICAL,HIGH` — inaczej pierwsze włączenie zablokuje release na 19 critical bez fixa
  (patrz wyżej), czyli dokładnie ten sam błąd co pierwsza wersja `skip_tests`/`preflight`
  (bramka, która karze operatora za coś, na co nie ma wpływu).

**Zasada:** przy włączaniu PIERWSZEGO skanera bezpieczeństwa na repo, które nigdy żadnego nie
miało — zmierz realną skalę PRZED zaprojektowaniem progu blokującego, nie po. Tryb raportujący
nie jest tu kompromisem tymczasowym, tylko jedynym sposobem, żeby dowiedzieć się, czy próg
domyślny (surowa waga, bez `ignore-unfixed`) w ogóle nadaje się do włączenia — na tym repo,
dzisiaj, nie nadaje się (19/19 critical bez fixa). Osobno: gdy jeden skaner (Trivy) technicznie
POTRAFI pokryć to, co już pokrywa dedykowane narzędzie (`composer audit`) — zmierz nakładanie się
PRZED włączeniem obu na tej samej warstwie, nie zakładaj że "więcej skanerów" znaczy "więcej
pokrycia"; tu znaczyło dokładnie zero dodatkowego pokrycia i realne ryzyko dwóch sprzecznych
liczb dla tego samego findingu.

## 2026-08-16: remediacja 35 podatności composer — `composer update` celowany, bez zmian w `composer.json`

Follow-up do wpisu bezpośrednio powyżej (branch `feature/security-dependency-updates`).
`laravel/framework`'s "WARTE osobnego sprawdzenia" (linia ~1275) i pozostałych 10 pakietów —
zrobione tego samego dnia.

**Metoda:** `composer update <pakiet...> --with-dependencies`, dwoma turami (najpierw
`guzzlehttp/guzzle` + `guzzlehttp/psr7` + `dompdf/dompdf`, potem reszta) — nie pełny
`composer update` bez listy pakietów, żeby promień rażenia diffu w `composer.lock` był
ograniczony do pakietów faktycznie związanych z podatnościami. Żadna z 35 podatności wymagała
zmiany ograniczenia w `composer.json` — wszystkie mieściły się w istniejących `^`. Wynik:
**35 → 0** (`composer audit --locked`, oba stany zmierzone). `laravel/framework` wylądował na
`v12.66.0` (cel z listy był `≥12.61.1` — `composer update` bez górnego pinu w `composer.json`
naturalnie ciągnie najnowszy pasujący do `^12.60`, nie tylko najniższy naprawiający).

**Weryfikacja dompdf (najwyższe ryzyko — jedna z podatności dotyczyła osadzonych SVG,
`OrderProtocolPdfService` generuje realne dokumenty prawne):**
- Oba blade widoki protokołów (`resources/views/orders/protocols/{handover,return}.blade.php`)
  nie osadzają żadnego `<img>`/SVG — CVE nie dotyczy tej ścieżki w ogóle, potwierdzone grepem, nie
  założeniem.
- Realny PDF wygenerowany PRZED i PO (nie tylko "testy przeszły"): tymczasowy Feature test
  (`RefreshDatabase`, nie dotyka dev-MySQL) zapisał oba dokumenty na dysk przez
  `Barryvdh\DomPDF\Facade\Pdf` → `OrderProtocolPdfService::handoverProtocol()/returnProtocol()`,
  raz z vendor przywróconym do 3.1.5 (`git stash` na `composer.lock` + `composer install`), raz z
  3.1.6. `pdftotext` obu par → jedyne różnice to dane z fabryki (imię, data, kwota — losowe przy
  każdym uruchomieniu), identyczny layout/nagłówki/tabela/linia kaucji. Rozmiar pliku: różnica
  rzędu 14-15 bajtów.

**`guzzlehttp/guzzle`** — jedyny bezpośredni klient w apce to SDK `mnastalski/przelewy24-php`
(`Przelewy24Service::client()`), stały host P24, bez własnej logiki cookie/redirect/Referer —
podatności (kanonikalizacja hosta, zakres ciasteczek, nagłówek Referer przy przekierowaniach)
dotyczą klientów podążających za NIEZAUFANYMI przekierowaniami, czego tu nie ma. Zero
bezpośredniego użycia `Http::`/`GuzzleHttp\Client` w `app/` poza tym SDK (zweryfikowane grepem).

**`league/commonmark` / `symfony/html-sanitizer`** — `EmailTemplate::render()` (żywa, nierozwiązana
sprawa escapowania, patrz `project_email_template_escaping.md`) używa własnego
`preg_replace_callback` + `e()`/`strip_tags()`, ŻADNEGO z tych dwóch pakietów — aktualizacja nie
mogła dotknąć tego zachowania. `symfony/html-sanitizer` nie ma żadnego bezpośredniego użycia w
`app/` (tylko transitive, zweryfikowane grepem). `league/commonmark` używany wyłącznie przez
`Str::markdown()` w `OrganizationResource.php` (super-admin, panel `/platform`) i Filament
`->markdown()` form-preview w `SmsSendResource`/`EmailSendResource` — żadna z tych ścieżek nie jest
tenant-facing content pipeline.

**Pełny zestaw testów raz, na końcu (nie w pętli):** `./vendor/bin/pint --test` (832 pliki, czysto)
+ `php artisan test` (SQLite, `.env.testing`) → **1331 passed / 5 skipped / 0 failed** — identyczny
zestaw skipped co przed zmianą, brak nowych failures.

---

## 2026-08-16: model trzywarstwowy (`feature/* → develop → staging → main`) — gałąź domyślna
## zmieniona z `main` na `develop`, `staging` przywrócona jako realna gałąź promocyjna

Decyzja użytkownika, nie znaleziony bug — zapisane tu, bo to DOKŁADNIE ten rodzaj strukturalnej
zmiany, o której każda przyszła sesja dotykająca gałęzi/workflowów musi wiedzieć, żeby nie
zdiagnozować jej jako niespójność.

**Gałąź domyślna repo: `main` → `develop`.** Powód zmierzony, nie założony: GitHub rejestruje NOWY
plik workflow (potrzebny do `gh workflow run <plik>`) tylko wtedy, gdy ten plik istnieje na gałęzi
domyślnej — dodany gdziekolwiek indziej (np. na `feature/*` przed mergem) daje `HTTP 404` przy
próbie dispatchu, nawet jeśli plik jest syntaktycznie poprawny. Przy gałęzi domyślnej `main`
(chronionej, wymagającej pełnego łańcucha PR) każdy nowy/zmieniony workflow musiał przejść cały
`develop → staging → main` zanim dało się go w ogóle URUCHOMIĆ choćby raz do testu — `develop` jako
domyślna usuwa tę blokadę bez osłabiania samej ochrony `main` (PreToolUse hook, wymagany PR).

**`staging` przywrócona jako stała gałąź promocyjna, nie ephemeral `release/*`.** Istniała już w
repo (`origin/staging`), ale wskazywała na pierwszy commit projektu z marca — martwa referencja.
Przewinięta (`git reset`/fast-forward, nie `--force` na cudzą historię) do czubka `develop`. Rola:
`staging` tnie tagi `rc*`, promowane do `main` przez PR dopiero po weryfikacji na UAT. `release/*`
(dawne „z develop, do main" z poprzedniego, dwuwarstwowego modelu) superseded — gałąź promocyjna
jest teraz TRWAŁA, nie tworzona na nowo przy każdym wydaniu. `hotfix/*` zostaje jako świadomy
wyjątek: łatka awaryjna prosto z `main`, gdy nie ma czasu na przelot przez `staging`.

**Realny stan dziś, nie aspiracja:** `deploy-production.yml`'s `deploy` job ma DOKŁADNIE JEDEN cel
(`secrets.VPS_HOST` — UAT), bez logiki wybierającej maszynę po gałęzi/kształcie taga. Tabela
`staging → UAT` / `main → PreProd` w `git-workflow.md` opisuje stan DOCELOWY, prawdziwy dopiero gdy
PreProd zostanie kupiony i wpięty do tego (albo drugiego) workflow — dziś dispatch DOWOLNEGO taga,
`rc*` czy produkcyjnego, ląduje na tej samej, jedynej maszynie. Nierozróżnienie to NIE bug do
naprawienia w tej sesji — to właściwy opis obecnego stanu, dopóki druga maszyna nie istnieje.

**Hook (`.claude/hooks/pre-tool-use.sh`) miał dwie realne luki wobec tego modelu, obie znalezione
przez URUCHOMIENIE (JSON na stdin, prawdziwy `git branch --show-current` w tymczasowym repo), nie
przez czytanie:** REGUŁA 5 (`gh pr create`) traktowała `staging` jak każdą inną gałąź spoza
`release/*`/`hotfix/*`, więc PR `staging → main` — czyli DOKŁADNIE promocja produkcyjna, jedyny
sensowny cel PR-a z tej gałęzi — był blokowany, wymagając `--base develop`/`--base staging`. REGUŁA 1
(`git commit`) chroniła `develop` i `main` przed bezpośrednim commitem, ale nie `staging`, mimo że
`staging` ma być merge-only tak samo jak te dwie. Test regresyjny:
`tests/shell/cases/34_pretooluse_hook_three_tier_branch_model.sh` — uruchamia PRAWDZIWY plik hooka
(nie kopię, nie ekstrakcję) w tymczasowym gicie, jeden test z ośmioma asercjami, dowiedzione
czerwono-potem-zielono: podstawienie poprzedniej wersji hooka (via `git stash`) łapie WSZYSTKIE
TRZY luki naraz z czytelnym komunikatem dla każdej; przywrócenie fixu → PASS. Pełny pakiet:
`bash tests/shell/run.sh` → 34/34 (było 33/33 przed tym case'em).

### Zapobieganie

Ten sam wzorzec co reszta tego pliku: strukturalna zmiana w JEDNYM miejscu (gałąź domyślna, nowa
stała gałąź) rzadko zostaje wyłącznie tam — sprawdź hook (`.claude/hooks/pre-tool-use.sh`), reguły
(`git-workflow.md`, `self-improvement.md` ZASADA 0/1 — okazały się już fałszywe niezależnie od tej
zmiany, patrz commit tej sesji), i każdy dokument opisujący flow (`RELEASE_PROCESS.md`,
`release-documentation.md`) w JEDNEJ sesji, nie po kawałku między sesjami — inaczej któryś zostaje
w tyle i zaczyna kłamać cicho, dokładnie jak `ci-staging.yml` kłamało o istnieniu środowiska
staging przez miesiące zanim ktokolwiek to sprawdził.

---

## 2026-08-16: audyt poprawności TIER 1 — treść przeniesiona z `deployment.md`, jedna nieprawda
## naprawiona (stary `git merge main` false-positive nie istnieje w bieżącym hooku)

Audyt TIER 1 (`feature/tier1-rules-audit`) zweryfikował każde twierdzenie faktyczne w sześciu
zawsze-ładowanych plikach `.claude/rules/` wobec rzeczywistego stanu repo (nie wobec tego, co
napisane). Poniżej: co się przeniosło tutaj i dlaczego, plus jedna rzecz, która okazała się
nieprawdą i została po prostu usunięta (nie przeniesiona — nieprawda nigdzie nie należy).

### Docker: plik ≠ rzeczywistość — szczegóły

`deployment.md` zostawia tylko jednozdaniowy fakt (edycja `docker-compose*.yml` nie zmienia
działających kontenerów) — bo to jedyna część, która potrafi zaszkodzić przez goły `docker` w
Bashu, bez dotknięcia żadnego pliku ścieżkowego. Reszta:

- Po usunięciu service'u: `docker stop && docker rm` albo `down && up -d`. Potem porównaj
  `docker ps -a` z `docker compose config --services` — co działa, a nie jest na liście, to
  orphan. Realny incydent: `registro-queue` żył ~3 tygodnie obok Horizona po tym, jak service
  zniknął z YAML, bo nikt nie zrekoncyliował już działającego kontenera (pełny opis wyżej w tym
  pliku, sekcja "podwójna kolejka").
- **NIGDY service `queue` gdy działa Horizon** — musi być jedynym konsumentem kolejek. Zweryfikowane
  2026-08-16: żaden aktualny plik compose (`docker-compose.yml`, `docker-compose.prod.yml`) nie
  definiuje już service'u `queue` obok `horizon` — regresja byłaby dodaniem go z powrotem.
- **`docker run` na naszym obrazie ZAWSZE `--entrypoint sh`** — `docker/entrypoint.sh` odmawia
  startu jako root. Bez tego `stage_volume()` (`scripts/server/tenant-backup.sh`) cicho robił
  pusty backup obu wolumenów storage (2026-08-10). Potwierdzone w kodzie: `tenant-backup.sh` i
  `tenant-restore.sh` oba komentują ten dokładny fakt przy każdym `docker run`.
- **NIGDY `docker compose run`/`config` w forced-command recovery path**, gdy plik ma `${VAR:?}`
  (potwierdzone: `scripts/server/deploy.sh` i `deploy-init.sh` używają `${VAR:?}` dla `APP_DOMAIN`/
  `APP_KEY`/`REDIS_PASSWORD`, pinowane przez `tests/shell/cases/03_apply_force_clear_flag_no_compose.sh`)
  — Compose interpoluje CAŁY plik przed wyborem usługi, więc zepsuty `.env` (dokładnie ten
  scenariusz, dla którego recovery istnieje) wywala komendę przed jej wykonaniem.

### `TENANT_PREFIX` i dwie maszyny — szczegóły

Pełny mechanizm (parity table, dlaczego druga zmienna a nie derywacja z `TENANT_SLUG`, sześć
`container_name`, konflikt portów) już żyje w `tenant-compose-stack.md` i `tenant-apply.md` —
`deployment.md` powtarzał z tego tylko jeden fakt operacyjny (puste = `registro-*`, zweryfikowane
przez `.env.production.example:55` — `# TENANT_PREFIX=`, zakomentowane = default) i zostawia go
tam, bo to jedyna część, którą można złamać bezpośrednią edycją `.env` bez dotknięcia
`docker-compose*.yml`.

Przenoszenie tenanta między maszynami — procedura, nie skrypt (granica SSH do maszyny, której
możemy nie kontrolować). `.env.secrets` kopiuje się ZAWSZE bajt w bajt: `APP_KEY` szyfruje
`audit_logs.old_values`/`new_values` (`App\Casts\EncryptedJsonCast`, zweryfikowane w
`app/Models/AuditLog.php`) — regeneracja klucza czyni każdy istniejący wiersz trwale
nieodszyfrowywalnym (`apply.sh` sam odmawia regeneracji `.env.secrets`, patrz jego własny
komentarz przy walidacji `APP_KEY`). Hasła DB/Redis mogą być inne, bo migracja idzie przez
dump+restore. **Pułapka: `apply.sh` regeneruje `.env` W CAŁOŚCI przy KAŻDYM uruchomieniu**
(potwierdzone: `scripts/server/apply.sh` linia ~691, komentarz "Fully regenerated every run") —
pominięcie `[hosts]` przy kolejnym release cicho cofa zmianę domeny.

### Testy warstwy powłoki — liczba linii była martwa, usunięta zamiast poprawiona

`deployment.md` twierdził "3 935 linii skryptów wdrożeniowych". Policzone na nowo 2026-08-16:
`scripts/**/*.sh` samo to już 7 988 linii (bez `docker/entrypoint.sh`, +318 więcej) — ponad
dwukrotność cytowanej liczby, bo skrypty urosły od czasu, gdy ta liczba została zapisana (commit
`9d96783`, PR #170). Każda precyzyjna liczba w regule zawsze-ładowanej gnije w ten sam sposób —
`deployment.md` teraz mówi "tysiące linii" bez cyfry do podważenia. Reguła merytoryczna
(`bash tests/shell/run.sh` po każdym naprawionym błędzie, piaskownica wyrzucona po użyciu niczego
nie chroni) zostaje w TIER 1 — to jedyna część, która bije natychmiast.

### Nieprawda znaleziona i usunięta (nie przeniesiona): "`git merge main` blokowane (string match)"

`git-workflow.md` twierdził, że hook fałszywie łapie `git merge main` jako string match na `main`,
z workaroundem `git merge origin/main`. To było prawdą w hooku z commita początkowego
(`4d20ef4`), który dopasowywał gołe `*main*` — ale bieżący `.claude/hooks/pre-tool-use.sh` (od
dawna) dopasowuje `git push` + (`origin main`/`push main`) dla RULE 2, nie goły substring `main`.
Zweryfikowane EMPIRYCZNIE, nie przez czytanie: `echo '{"tool_name":"Bash","tool_input":{"command":
"git merge main -m x"}}' | .claude/hooks/pre-tool-use.sh` → `permissionDecision: allow`. Rada
"użyj `git merge origin/main`" jest wciąż nieszkodliwa (dobra higiena niezależnie od hooka), ale
premisa "hook to blokuje" jest fałszywa i została usunięta z `git-workflow.md` — trzymanie fałszywej
premisy w regule zawsze-ładowanej uczy niepotrzebnego obejścia nieistniejącego problemu.

---

## Incydent 2026-08-16: pusta konfiguracja P24 = 500 przy każdym checkoucie online na UAT

### Problem

```
[2026-08-16 22:31:32] production.ERROR:
Przelewy24\Przelewy24::__construct(): Argument #5 ($posId) must be of type ?string, int given,
called in /var/www/app/Services/Payment/Przelewy24Service.php on line 25
#0 Przelewy24->__construct(0, '', '', false, 0)
#1 Przelewy24Service.php(44): client()
#2 CheckoutController.php(134): registerTransaction(Order)
```

Klient dostawał 500. Zamówienie zostawało osierocone w `pending_payment` (blokuje sprzęt do TTL),
a koszyk `converted` — pusty i bezużyteczny. Ścieżka kompensacyjna (anuluj zamówienie + reaktywuj
koszyk) **istniała w kodzie i nigdy się nie wykonała**.

### Przyczyna — dwie niezależne wady

1. **Typ w `config/przelewy24.php`.** `.env.production.example` wysyła `P24_MERCHANT_ID=`,
   `P24_POS_ID=`, `P24_CRC=`, `P24_REPORTS_KEY=` — klucze **obecne, ale puste**. `env()` zwraca dla
   nich `''`, nie `null`, więc `env('P24_POS_ID') !== null ? (int) env('P24_POS_ID') : null` dawało
   `int(0)`. SDK deklaruje `?string $posId`, a `Przelewy24Service` ma `declare(strict_types=1)` —
   strict mode obowiązuje w miejscu WYWOŁANIA, więc `TypeError`, w konstruktorze, **przed
   jakimkolwiek połączeniem sieciowym**.
2. **`catch (\Exception)` nie łapie `\Error`.** `TypeError` to `\Error`. Blok kompensacyjny w
   `CheckoutController::submit()` łapał `\Exception`, więc błąd przez niego przeleciał do handlera
   500. Ta wada jest niezależna od pierwszej: dowolny przyszły `\Error` z tej biblioteki (zmiana
   sygnatury w SDK, `Error` z autoloadera) dawałby dokładnie ten sam skutek.

### Wada trzecia — sprawdzona i ROZSTRZYGNIĘTA JAKO NIEISTNIEJĄCA

Podejrzenie: rozgałęzienie po metodzie rozliczenia jest wadliwe i **zawsze** woła P24, mimo
`settlement_offline_enabled` u tenanta. **Nieprawda** — prześledzone przez cały łańcuch:
`SubmitCheckoutRequest` waliduje `settlement_method` przeciw `availableSettlementMethods()` →
`CartService::convertToOrder()` zapisuje `'offline'` tylko dla dosłownej wartości `'offline'`,
wszystko inne → `'online'` → `CheckoutController::submit()` sprawdza `$order->isOfflineSettlement()`
i **wychodzi przez `submitOffline()` zanim dotknie `$this->p24`**. Zapięte testem
`test_offline_settlement_never_calls_przelewy24` (`registerTransaction` z `->never()`).

Żądanie poszło ścieżką online, bo **klient legalnie wybrał online**: `settlement_online_enabled`
domyślnie `true` i było oferowane niezależnie od tego, czy bramka ma jakiekolwiek poświadczenia.
Poprawne zachowanie to łagodna odmowa, nie 500 — i to jest naprawione. Trzecia poprawka do kodu
rozgałęzienia **nie była potrzebna**; potrzebne było przestać oferować nieskonfigurowaną bramkę
(patrz warstwa 2 niżej).

### Rozwiązanie — trzy warstwy, od zewnątrz

| Warstwa | Gdzie | Skutek |
|---------|-------|--------|
| Typy w configu | `config/przelewy24.php` | każda wartość rzutowana na typ deklarowany przez SDK; pusty/brak `P24_POS_ID` → `null`, nigdy `0`/`''` |
| Nie oferuj | `SettingsManager::isOnlineSettlementEnabled()` → `Przelewy24Service::isConfigured()` | nieskonfigurowana bramka wypada z `availableSettlementMethods()` — formularz jej nie pokazuje, `Rule::in` ją odrzuca, **żadne zamówienie nie powstaje** |
| Łagodna odmowa | `Przelewy24Service::client()` → `PaymentGatewayNotConfiguredException` | typowany wyjątek przed siecią; kompensacja jak przy każdej innej awarii rejestracji, komunikat NIE obiecuje bezsensownego „spróbuj ponownie" |

`availableSettlementMethods()` celowo nigdy nie jest pusta — tenant z nieskonfigurowanym online
I wyłączonym odbiorem osobistym dostaje `['online']` jako ostatnią deskę ratunku (pusta lista =
checkout niemożliwy w ogóle). Ten tenant ląduje na warstwie trzeciej, dlatego jej komunikat kieruje
do kontaktu z wypożyczalnią, a nie do metody, której ten tenant nie ma.

`P24_POS_ID` świadomie NIE należy do `isConfigured()` — SDK podstawia merchant id, gdy jest `null`
(`Przelewy24\Config::posId()`). Wymagana trójka: `P24_MERCHANT_ID`, `P24_CRC`, `P24_REPORTS_KEY`.

`WebhookController::przelewy24` dostał tę samą zmianę `\Exception` → `\Throwable` — uciekający
`\Error` zamieniłby dostarczenie webhooka w 500, który P24 ponawia w kółko.

### Wykrywanie przy starcie / deployu

`scripts/validate-env.sh` sprawdza trójkę **all-or-nothing**: wszystkie trzy = `pass`, żadna =
`warn` (tenant tylko na odbiór osobisty to wspierana konfiguracja, nie błąd), dowolna kombinacja
częściowa = **`error`**. Stan częściowy jest tym groźnym: wygląda na skonfigurowany, a wywala się
dopiero przy realnym zamówieniu realnego klienta.

### Testy — wszystkie dowiedzione czerwono-potem-zielono

- `tests/Unit/Config/Przelewy24ConfigTest.php` — ładuje PRAWDZIWY plik configu przez podstawienie
  `$_ENV`, wynik podaje PRAWDZIWEMU konstruktorowi SDK z pliku `declare(strict_types=1)`, czyli pod
  dokładnie tą surowością, która uczyniła `int(0)` fatalnym. `git stash` na `config/przelewy24.php`
  → 4 z 6 testów pada z DOKŁADNYM komunikatem z produkcji.
- `tests/Feature/Cart/CheckoutGatewayUnconfiguredTest.php` — bez mocka na ścieżkach, które mają
  znaczenie: prawdziwy `Przelewy24Service` przeciw celowo pustemu configowi. Pinuje ZACHOWANIE
  (302 nie 500, zamówienie `cancelled`, koszyk `active` z pozycjami, treść komunikatu), nie
  `TypeError`. Osobny test rzuca `\TypeError` z mocka — pada przy `catch (\Exception)`, przechodzi
  przy `\Throwable`, niezależnie od configu.
- `tests/shell/cases/35_validate_env_p24_all_or_nothing.sh` — uruchamia PRAWDZIWY `validate-env.sh`
  end-to-end przez jego własny override `ENV_FILE`. Asercje na RÓŻNICY liczby błędów między
  przebiegami różniącymi się wyłącznie liniami P24, nie na bezwzględnym exit code — inaczej case
  padałby w dniu, w którym ktoś doda wymaganą zmienną niezwiązaną z P24.

### Zapobieganie

1. **`catch (\Exception)` wokół vendor SDK to luka**, gdy jedyną reakcją jest kompensacja — patrz
   `.claude/rules/controllers.md`. `\Error` z biblioteki przelatuje i cofa całą ochronę, którą
   wygląda na to, że masz.
2. **Klucz `.env` obecny, ale pusty, to inny stan niż nieobecny** — dokładnie ta sama klasa błędu co
   incydent `TENANT_PREFIX` w `deploy.sh` wyżej w tym pliku (tam: brak linii vs pusta wartość, tu:
   `''` vs `null`). Przy każdym nowym odczycie `env()` sprawdź OBA stany, nie tylko wygodniejszy —
   `.env*.example` w tym repo wysyła klucze puste, więc pusty jest stanem DOMYŚLNYM na świeżej
   maszynie, nie skrajnym przypadkiem.
3. **Nie oferuj użytkownikowi ścieżki, o której już wiesz, że padnie.** Bramka bez poświadczeń nie
   jest „dostępna" tylko dlatego, że tenant zaznaczył przełącznik — obie rzeczy muszą być prawdziwe,
   a wyłapanie tego w warstwie oferującej metody kosztuje jedno wywołanie i oszczędza cykl
   utwórz-zamówienie → anuluj → pokaż błąd.

## Incydent 2026-08-30: `v0.13.0-rc26` padł na bramce MySQL — dwa niezależne bugi, jeden był w testach, nie w produkcyjnym kodzie

`deploy-production.yml`'s "PHPUnit Tests" job (real ephemeral `mysql:8.0`, 0 failures on SQLite,
same commit) — dwa niezwiązane znaleziska w Fazie 2 wielooddziałowości (`feature/lokalizacje-*`).

**1. `service_location_stocks_location_id_foreign` (SQLSTATE 3730) na `DROP TABLE locations`.**
Dwa testy migracji (`CreateLocationsTableMigrationTest`, `BackfillPrimaryLocationForOrganizationsMigrationTest`)
rolly'ą back tylko `create_locations_table`/`backfill_primary_location` przez targetowany `--path`,
pomijając `service_location_stocks` (2026_08_28, FK → `locations`) — kolejność, jakiej ŻADEN
prawdziwy `migrate:rollback`/`--step=N` nie może wyprodukować. Dowód z `Migrator`/
`DatabaseMigrationRepository` (`orderBy('batch','desc')->orderBy('migration','desc')`): rollback
zawsze cofa migracje NAJPIERW-NAJNOWSZE, a `service_location_stocks` (nazwa pliku 08-28) nie może
nigdy trafić do WCZEŚNIEJSZEGO batcha niż `locations` (08-27) — batch rośnie monotonicznie z każdym
kolejnym `artisan migrate`. **Migracje same w sobie były poprawne** — naprawa poszła do testów:
oba dopisały rollback/re-migrate `service_location_stocks` (+ jego backfill 090001) w prawdziwej
kolejności zależności, PRZED `locations`. SQLite nie egzekwuje tego FK w ogóle (`CreateLocations
TableMigrationTest`'s własny docblock to już flagował), więc lokalny zielony wynik nie dowodzi
niczego o MySQL poza samą logiką kolejności — ta jest zweryfikowana czytaniem `Migrator.php`, nie
przebiegiem testu.

**2. `ServiceResource`'s `metadata.specs` Repeater zamieniał `unit: ""` na `unit: null` przy
zapisie bez zmian.** Nie bug tego repo — `Filament\Schemas\...\Concerns\HasState::getRawState()`
bezwarunkowo rzutuje KAŻDY pusty, nie-tablicowy stan pola na `null` przy każdym odczycie stanu
formularza (potwierdzone czytaniem vendor + testem `->get('data.metadata.specs')` zaraz po mount:
`unit` był tam już `""`, mutacja nastąpiła dopiero przy `getState()`/save). `''` nigdy nie było
wartością, którą Filament round-tripuje bez zmian — kanoniczny pusty `unit` to `null`, zawsze był,
niezależnie od tego repo. Fix: `SeedEquipmentRental` + `NormalizesSpecsShape` + świeża (jeszcze
niewdrożona) migracja `2026_08_30_140000_normalize_service_specs_metadata_shape` teraz emitują
`null`, nie `''` — `show.blade.php:114` już czytał `$spec['unit'] ?? ''`, więc oba renderują
identycznie. Ta klasa błędu (kształt komponentu Filament vs kształt w bazie) jest już opisana w
`filament-resources.md`, ten wpis dodaje: **pusty string w polu tekstowym zagnieżdżonym w
Repeaterze nigdy nie jest bezpiecznym „kanonicznym pustym" — Filament i tak zrobi z niego `null`
przy pierwszym zapisie.**

**Dlaczego niewidoczne lokalnie (oba):** #1 wymaga prawdziwego FK (SQLite go nie ma). #2 wymaga
`PanelWalkthroughTest` trafić akurat na usługę z parametrem bez jednostki — lokalnie SQLite i MySQL
zwracają inny pierwszy wiersz bez `ORDER BY`, więc lokalny przebieg akurat omijał tę usługę.

## Incydent 2026-09-08: `v0.13.0-rc31` padł na bramce MySQL — ta sama klasa błędu co rc26,
## jeden poziom głębiej, plus jeden zupełnie niezwiązany bug w kodzie produkcyjnym

`deploy-production.yml`'s "PHPUnit Tests" job (real ephemeral `mysql:8.0`, 0 failures on SQLite,
same commit) — 8 padających testów, zweryfikowane osobno przez uruchomienie **przed** i **po**
naprawie na jednorazowym `mysql:8.0` (nigdy `registro-mysql`), z pełnym `git diff` w `app/`
ograniczonym do plików wymienionych niżej.

**1-3. Ten sam wzorzec co rc26 (`service_location_stocks` → `locations`), jeden poziom głębiej,
wprowadzony przez Fazę 3 wielooddziałowości (`service_units`, `order_items.service_unit_id`).**
`CreateLocationsTableMigrationTest` (rc26'owa naprawa) nie znała `service_units.location_id`
(dodane dzień PO tamtej naprawie) — drugi, niezależny FK → `locations`, którego rollback
pomijał. `CreateServiceUnitsTableMigrationTest` i `GenerateServiceUnitsFromQuantityTotalMigration
Test` miały ten sam brak wobec `order_items.service_unit_id` (dodane TEGO SAMEGO dnia, godzinę
później niż `service_units` samo). **Migracje były poprawne** — naprawa poszła do testów: każdy
z trzech dopisał rollback/re-migrate swojego zależnego FK w prawdziwej kolejności (`--path` na
migracji dziecka PRZED migracją rodzica), analogicznie do rc26'owej `DEPENDENT_STOCK_MIGRATION_PATH`.
Zob. `tests/Feature/Database/CreateLocationsTableMigrationTest.php`,
`CreateServiceUnitsTableMigrationTest.php`, `GenerateServiceUnitsFromQuantityTotalMigrationTest.php`.

**4. Prawdziwy bug w kodzie produkcyjnym, znaleziony NAPRAWIAJĄC #1-3, nie tą samą przyczyną.**
`MarkCartsAbandonedJob` (`withSum('items','quantity')`) i `RecordAnalyticsOnOrderPaid`
(`->items()->sum('quantity')`) zapisywały `item_count` do `analytics_events.properties` (kolumna
`json`, `array` cast) bez rzutowania na `int`. `Illuminate\Database\Query\Builder::sum()` zwraca
surową wartość z PDO bez konwersji typu — MySQL deklaruje `SUM()` nad kolumną całkowitoliczbową
jako `DECIMAL`, a PDO_MySQL zwraca `DECIMAL` jako STRING; SQLite (`.env.testing`) zwraca int.
Skutek: `item_count` trafiał do `json_encode()` jako `"3"` (JSON string), nie `3` (JSON number) —
na KAŻDYM środowisku produkcyjnym/UAT (oba MySQL), nie tylko na bramce CI. Niewidoczne w SQLite,
bo tam ten sam kod produkuje `int`. Naprawa: `(int)` cast w obu miejscach, w kodzie aplikacji —
nie w teście, bo asercja `=== 3` w `FunnelTrackingTest` jest poprawna, kod produkcyjny był błędny.

**5-7. Skutek wtórny #1-3, nie osobna przyczyna — potwierdzone przez pomiar, nie założone.**
`MultiTenantUniqueConstraintsTest`, `OrganizationSingletonLockMigrationTest`,
`TenantProvisioningGuardsTest::test_assert_passes_when_slug_and_database_agree` padały z
liczbami rekordów WYŻSZYMI niż oczekiwane (`services`: 4 zamiast 2, `organizations`: 6 zamiast 2,
duplikat `singleton=1`). Mechanizm: DDL w MySQL wykonuje niejawny COMMIT PRZED każdą instrukcją —
`migrate:rollback`/`migrate` wewnątrz testu z #1-3 commitowały więc również dane wstawione
WCZEŚNIEJ w tym samym teście (fabryki Organization/Location/Service), zanim `down()` rzucił
wyjątkiem i przerwał test PRZED liniami odtwarzającymi stan. `RefreshDatabase`'s rollback
transakcji na to nie ma wpływu — nie ma już czego wycofać, DDL to już scommitował. Rekordy
zostawały w bazie na resztę przebiegu procesu i kolidowały z późniejszymi testami w tym samym
batchu. **Naprawienie #1-3 usunęło #5-7 bez dotykania ich plików** — potwierdzone: pełny
`tests/Feature/Database` + `tests/Feature/Onboarding` + `FunnelTrackingTest` zielony (227/227)
po naprawie samych #1-4, bez żadnej zmiany w testach Onboarding.

**8. Dodatkowy bug ODKRYTY dopiero przez naprawę #2 (nie był na oryginalnej liście 8 — naprawa
#2 go odsłoniła).** `add_service_unit_id_to_order_items_table`'s `down()` robił
`dropIndex('order_items_service_unit_dates_index')` PRZED `dropConstrainedForeignId('service_unit_id')`
— SQLSTATE 1553 „needed in a foreign key constraint" na MySQL. `up()` dodaje FK (`constrained()`)
PRZED indeksem złożonym `(service_unit_id, start_date, end_date)`; InnoDB w tym ALTERze wiąże
wymóg indeksu dla FK z TYM WŁAŚNIE indeksem złożonym (jego lewa kolumna pasuje), więc usunięcie go
jako pierwsze zostawia żywy FK bez indeksu. Naprawa: `dropForeign()` → `dropIndex()` →
`dropColumn()`, w tej kolejności — zamiast sugarowego `dropConstrainedForeignId()`, które łączy
drop FK i drop kolumny w jedno wywołanie i nie daje miejsca na drop indeksu pomiędzy nimi.

**Zapobieganie (uzupełnia rc26'owy wpis):** nowy FK do tabeli, która ma już własny test rollbacku
`--path` = sprawdź WSZYSTKIE tabele wskazujące na nią (`grep -rn "constrained('nazwa_tabeli')"
database/migrations/`), nie tylko tę dodaną najwcześniej. Dowolny nowy `dropConstrainedForeignId`/
ręczny `dropIndex`+`dropForeign` w `down()` = zweryfikuj kolejność na prawdziwym MySQL, nie ufaj
że SQLite (nie egzekwuje FK-wymaga-indeksu) coś tu potwierdza. Dowolny nowy `->sum(...)`/
`withSum(...)` zapisywany do kolumny `json`/wysyłany dalej jako liczba = rzutuj na `(int)`/`(float)`
jawnie w kodzie aplikacji, nie polegaj na typie zwracanym przez sterownik.

## Incydent 2026-09-10 (Faza 6 etap A, wielooddziałowość): trzeci wystąpienie tej samej klasy —
## tym razem złapane PRZED wdrożeniem, nie na bramce

`carts.location_id` (2026_09_10_090000) i `orders.pickup_location_id` (2026_09_10_090002) —
DWA kolejne, niezależne FK → `locations`, dodane dzień po rc31'owej naprawie. `CreateLocationsTable
MigrationTest` (rc26/rc31'owa naprawa) o nich nie wiedziała — dokładnie ten sam brak co za każdym
razem wcześniej. Różnica tym razem: znalezione lokalnie, uruchamiając `tests/Feature/Database` na
jednorazowym `mysql:8.0` PRZED PR-em (`SQLSTATE[HY000]: 3730 Cannot drop table 'locations'
referenced by a foreign key constraint 'carts_location_id_foreign'`), zamiast dopiero na bramce
`deploy-production.yml`. Naprawa identyczna jak rc26/rc31: dwie nowe stałe `DEPENDENT_*` +
rollback/re-migrate w prawdziwej kolejności zależności (`--path` na FK dziecka PRZED `locations`),
zob. `CreateLocationsTableMigrationTest.php`.

**Wniosek, nie tylko dla tego repo:** rc26'owa/rc31'owa rada „sprawdź WSZYSTKIE tabele wskazujące
na `locations`" wymaga aktywnego `grep` PRZED napisaniem migracji z nowym FK, nie tylko w
momencie naprawy bramki — trzy niezależne zespoły/sesje trafiły w ten sam brak, bo żadna nie
zrobiła tego kroku z wyprzedzeniem. Jednorazowy `mysql:8.0` + `bash tests/Feature/Database` jako
rutynowy krok PRZED PR-em na każdej migracji dodającej FK do `locations` (albo do dowolnej innej
tabeli z istniejącym testem `--path`-rollbacku) jest tańszy niż czekanie na bramkę.

---

## Incydent 2026-09-20 (ClickUp 123k99ct3za): `horizon` nie montował `storage-app-public` — logo
## tenanta nigdy nie mogło pojawić się w żadnym kolejkowanym mailu

`docker-compose.prod.yml` montował `storage-app-public` na `app` (rw) i `nginx` (ro), ale nie na
`horizon`/`scheduler` — asymetria wprost udokumentowana komentarzem od Faza-2 stack-per-tenant
epiki (#157, 2026-08-08): "not fixed here: doing so needs a grep of every queued Job class for a
storage:: write first ... to know it's actually safe to hand a hardened, cap-dropped worker
container write access". Komentarz nie stał się nieaktualny błędnie — po prostu nigdy nie
rozważył dostępu WYŁĄCZNIE do odczytu, bo w 2026-08-08 nic w kolejce nie czytało tego dysku
w ogóle.

To przestało być nieszkodliwe, gdy `feature/maile-wlasciciel-i-logo` dodał
`EmailBrandedLayout::wrap()` → `SettingsManager::emailBrandingFor()` →
`extractFilePath()`/`validateFilePath()`, który woła `Storage::disk('public')->exists($path)`
przy RENDEROWANIU każdego zamówienia — a `EmailService::sendFromTemplate()` działa CAŁKOWICIE
wewnątrz `horizon`, nigdy w `app`. Bez wolumenu `exists()` zawsze zwraca `false` (ścieżki po
prostu nie ma w systemie plików kontenera) — `validateFilePath()` zwraca `null`, `logo_url`
wychodzi `null`, mail renderuje się z czystym tekstowym nagłówkiem zamiast logo. Zero wyjątku,
zero linii w logu — dokładnie klasa cichej porażki, przed którą ostrzega nagłówek tego pliku.

**Naprawa:** `horizon` montuje `storage-app-public:/var/www/storage/app/public:ro` — READ-ONLY,
nie rw jak `app`. To osiedla pytanie z oryginalnego komentarza, nie je omija: zgrepowano każdą
klasę `ShouldQueue` pod `app/Jobs/**` pod kątem zapisu `Storage::disk('public')` (`put`/
`putFile`/`makeDirectory`/`delete`) — zero trafień. `OrganizationDataExportService` (jedyny
kandydat na "image processing/eksport" z komentarza) pisze na dysk `local`, nie `public`. Każdy
upload idzie przez panel Filament w `app`, jedynym udokumentowanym writerze
(`SYNC_PUBLIC_FROM_IMAGE`/"sole writer" komentarz przy `app`'s volumes). Read-only jest ściślej
bezpieczniejsze niż rw `app`-a i dowiedzione jako faktycznie wymuszone (nie no-op) w teście niżej.

**`scheduler` NIE dostał tego mountu — sprawdzone, nie założone.** Każdy `Schedule::job(...)` w
`routes/console.php` (`ProcessRemindersJob`, `ProcessRentalReturnRemindersJob`,
`SendAdminDigestJob`, `MarkCartsAbandonedJob`, `CleanupOldEmailLogsJob`, `CleanupOldSmsLogsJob`)
dispatchuje na kolejkę Redis — realnie wykonuje się w `horizon`, nigdy inline w `scheduler`.
Każdy `Schedule::command(...)` (rentals/orders/carts/analytics/organizations cleanup) uruchamia
się faktycznie W `scheduler`, więc zgrepowano wszystkie te klasy komend pod kątem
`EmailService`/`sendFromTemplate`/`->notify(` — zero trafień. Jedyna komenda, która woła
`EmailService` bezpośrednio (`email:test`) jest jawnie nie-brandowana (dokumentuje to we
własnym docblocku) i nie jest zaplanowana — operatorskie narzędzie ad-hoc uruchamiane w `app`.
Ta konkluzja jest własnością DZISIEJSZEGO `routes/console.php`, nie strukturalną gwarancją —
nowy `Schedule::command()` renderujący branded mail wymaga ponownego przebiegu tego samego grepu.

**`docker-compose.yml` (lokalny dev) nie miał tej luki** — `horizon` tam montuje `.:/var/www`
(cały bind mount repo), więc `storage/app/public` był zawsze widoczny lokalnie. Zero zmiany
potrzebnej w tym pliku.

**Zweryfikowane realnym, jednorazowym wolumenem/kontenerami, nie grepem na YAML** (ten sam wzorzec
co przypadki 19/30/31 w tym pliku): `tests/shell/cases/37_horizon_storage_public_mount.sh` seeduje
prawdziwy wolumen Dockera plikiem pod dokładnie tą samą podścieżką co realny upload loga
(`branding/logos/...`), potem (1) kontener BEZ żadnego mountu (stan `horizon` przed naprawą) —
plik `MISSING`, dokładny objaw z produkcji; (2) kontener z realnym, wyekstrahowanym z pliku
compose mountem `horizon` — plik czytelny, bajt w bajt; (3) próba zapisu przez ten sam mount —
`Read-only file system`, dowodząc że `:ro` faktycznie coś blokuje, nie jest kosmetyczne.
Dowiedzione czerwono-potem-zielono: `git stash` na `docker-compose.prod.yml` → test łapie
dokładnie "horizon has no storage-app-public mount at all"; `git stash pop` → PASS.

**Wymaga redeployu na UAT — sama edycja pliku nic nie zmienia w działającym `horizon`.**
Operator: `docker compose -f docker-compose.prod.yml up -d --force-recreate horizon` (albo pełny
`apply.sh` przy najbliższym wydaniu) po wypchnięciu nowego obrazu/configu — analogicznie do
KAŻDEGO innego wpisu w tym pliku o edycji compose nie zmieniającej żywych kontenerów.

**Nie zweryfikowane w tej sesji:** realny `docker compose up -d --force-recreate horizon` na
UAT (poza zakresem zadania — zero SSH). Zweryfikowany jest mechanizm mountu na jednorazowych
kontenerach z tym samym obrazem bazowym (`alpine`, nie `ghcr.io/patrykgielo/registro` — ten test
sprawdza WIDOCZNOŚĆ PLIKU przez mount, nie zachowanie entrypointu aplikacji, więc generyczny obraz
jest tu wystarczający, w przeciwieństwie do incydentu `stage_volume()` wyżej w tym pliku, gdzie
entrypoint APLIKACJI był właśnie tym, co się testowało).

**Zasada:** komentarz uzasadniający "nie naprawiam teraz" bywa poprawny w chwili napisania i
fałszywy później, gdy zmieni się KOD, którego komentarz dotyczył (tu: pierwszy kolejkowany odczyt
`Storage::disk('public')` powstał miesiąc po komentarzu) — nie sam fakt infrastruktury. Przy
naprawie: rozstrzygnij, czy PROBLEM wymaga dokładnie tego dostępu, którego komentarz się obawiał
(rw), czy węższego (ro) — węższy dostęp może rozwiązywać dokładnie to pytanie, przed którym
komentarz ostrzegał, zamiast je obchodzić.

---

## 2026-12-21: PR-y wyłącznie z dokumentacją nie uruchamiają PHPUnit (`test.yml`, job `changes`)

### Problem
#328 i #329 nie zmieniały ani linii kodu, a każdy kosztował pełny przebieg 8–10 min: MySQL 8,
composer + npm, build Vite, Pint, migracje, ~2800 testów. `test.yml` nie miał filtra ścieżek.

### Rozwiązanie
Mały job `changes` uruchamia `scripts/ci/pr-docs-only.sh` na merge-commicie PR-a i wystawia
`run_tests`. Job `test` (nazwa `PHPUnit Tests` bez zmian) ma `needs: changes` oraz
`if: ${{ !cancelled() && (needs.changes.result != 'success' || needs.changes.outputs.run_tests != 'false') }}`
— pomija się TYLKO gdy klasyfikator się powiódł I powiedział `false`. „Dokumentacja" to dokładnie:
pliki o rozszerzeniu `.md .png .jpg .jpeg .gif .svg .webp .mmd .d2 .txt .pdf` pod `docs/`,
`app/docs/` i `docs-site/` (dowolna głębokość), `docs-site/mkdocs.yml` i `*.md` w korzeniu. Cały inny markdown
(`resources/**`, `database/data/catalogs/`, `.claude/**`, `RELEASE_PROCESS.md`) oraz kod pod
`docs/` (`docs/archive/**/*.php`, `docs/assets/**/*.js`) i `docs-site/` (`build.sh`, `Dockerfile`)
uruchamiają testy. **Pominięcie gubi cały job `test`, nie tylko PHPUnit** — także Pint (skanuje
`docs/`, bo nie ma `pint.json`), build Vite, `composer audit` i smoke migracji; dlatego lista
jest po rozszerzeniu, nie po katalogu.
Sprawdzone grepem: żaden test w `tests/Unit` ani `tests/Feature` nie czyta tych ścieżek
(`TranslationKeyCoverageTest` chodzi po `app/`, ale bierze tylko `*.php` i pomija `app/docs/`).

### Pułapki (każda ma w case `53` osobny przypadek)
- **`git diff` BEZ `--no-renames`** wylicza przy rename `app/X.php` → `docs/X.md` tylko nową
  ścieżkę — usunięcie kodu wyglądałoby na dokumentację. Z flagą diff podaje obie.
- **Kierunek błędu.** Zła odpowiedź „true" kosztuje 10 min; zła „false" wpuszcza nieprzetestowany
  kod. Skrypt drukuje `false` tylko po przeczytaniu CAŁEGO diffa; HEAD bez dokładnie dwóch rodziców,
  pusty diff, błąd gita i każda nieoczekiwana śmierć skryptu (trap `EXIT`) → `true`.
- **`paths-ignore` na poziomie workflow zamiast `if:` na jobie** — workflow odfiltrowany nigdy nie
  raportuje, więc wymagany check wisiałby w „Expected" na zawsze. Pominięty JOB raportuje
  „skipped", a GitHub liczy to jako zaliczony. (Na 2026-12-21 `develop` nie ma ochrony
  gałęzi; to zabezpieczenie na dzień, gdy ją włączymy.)
- Nazwy plików wybiera autor PR-a (też z forka): do logu trafia tylko `%q` pierwszej nazwy spoza
  dokumentacji z prefiksem, więc nazwa nie zrobi `::workflow-command::` ani nie złamie wiersza.
- Pominięcie NIE jest granicą bezpieczeństwa: PR z forka uruchamia WŁASNĄ wersję klasyfikatora i
  `test.yml` (ten sam PR mógłby usunąć testy z workflow). Kontrolą jest review, np. CODEOWNERS
  dla `.github/workflows/**` i `scripts/ci/**` po włączeniu ochrony gałęzi.

### Zapobieganie
`tests/shell/cases/53_ci_pr_docs_only_classifier.sh` uruchamia PRAWDZIWY skrypt na tymczasowym
repo z merge-commitem (`--no-ff`, baza przesunięta po rozgałęzieniu). Dowiedzione czerwono-potem-
zielono mutacjami skryptu: bez `--no-renames`, prefiksy bez `/` (`docs*`), bez kontroli rodziców,
pusty diff = dokumentacja, bez trapa `EXIT`, surowa nazwa w powodzie, bez strażnika `*/*`,
bez listy rozszerzeń — każda wywala konkretny przypadek.

**Nie zweryfikowane:** prawdziwy przebieg na GitHubie (zdarzenie `pull_request`, ref
`refs/pull/N/merge`, `fetch-depth: 2`, ewaluacja wyrażenia `if:`) — to pokaże dopiero pierwszy PR
po merge'u. Lokalnie wykonano prawdziwy blok `run:` kroku z `test.yml` na prawdziwym skrypcie.

## 2026-12-22: PHPUnit w CI podzielony na shardy (`test.yml`) — 11,5 min → ~7 min teraz, ~3,5 min po rozbiciu jednego pliku

### Problem
Run `50927137145` (PR na `develop`, 4 vCPU `ubuntu-latest`): job `PHPUnit Tests` trwał **11,5 min**.
Kroki: kontenery MySQL+Redis 28 s, composer 8 s, `npm ci` + Vite 13 s, Pint 46 s, migracje+seed 14 s,
**`php artisan test --parallel` 568 s** (~3790 testów). Wszystko szło szeregowo na jednej maszynie.
(Ten konkretny run był czerwony z dwóch prawdziwych porażek — `ContentGridHintFieldsTest`,
`ContentGridDiagnosisPlacementTest` — niezwiązanych z czasem.)

### Pomiar (lokalnie 2026-12-22, SQLite, 8 procesów; 3762 testy w 373 plikach)
Suma czasu testów 754 s, ściana 193 s. **Rozkład jest skrajnie nierówny:** `ServiceFormPerTabSaveTest`
sam to 145 s (134 s samotnie w jednym procesie) = **19% całości**, potem `ServiceFormEditCharacterizationTest`
59 s, a trzeci plik już 20 s. Ten sam plik na MySQL 8.0 (Docker lokalnie, jeden proces): **294 s**.
ParaTest/Pest równolegli **na poziomie pliku** (`--functional` nie jest wystawione przez runner Pesta),
więc jeden plik jest jednostką niepodzielną i **podłogą czasu ściany, ile by nie było shardów ani procesów**.
Stary przebieg 568 s to — prawdopodobnie (wniosek, nie pomiar) — ten plik wystartowany w połowie kolejki alfabetycznej.

### Rozwiązanie
`test.yml` ma teraz: `changes` → `lint` (Pint + `composer audit` + dowód pokrycia), `migrate-smoke`
(sam `migrate` + `db:seed` na MySQL 8.0), `shards` (macierz, **N = długość listy `shard:`**, każdy
shard = osobny runner z własnym `mysql:8.0` + Redis i własnym `--parallel`), oraz bramka **`PHPUnit Tests`**
(`tests-gate`) — jedyna nazwa, którą ma wymagać ochrona gałęzi.
- **Podział:** `scripts/ci/test-shards.sh` — deterministyczny LPT (najcięższy plik na najlżejszy shard)
  po wagach z `scripts/ci/test-shard-weights.tsv`; plik bez wagi dostaje średnią. Każdy shard liczy
  CAŁY podział sam, więc nie ma stanu do współdzielenia.
- **Konfiguracja shardu:** `test-shards.sh config K N` generuje `phpunit.shard.xml` (gitignorowany) z
  `phpunit.xml` z jednym `<testsuite>` zawierającym `<file>` tylko tego shardu, **najcięższy pierwszy**
  (ParaTest rozdaje pliki workerom w kolejności zestawu — najwolniejszy startuje w t=0). Uruchomienie:
  `php artisan test --parallel --configuration=phpunit.shard.xml --log-junit …`. Laravel dokleja własne
  `--configuration=…/phpunit.xml`, ale wygrywa ostatnie — sprawdzone: probe z 6 plikami uruchomił 6 testów.
- **N = 4.** Po rozbiciu najcięższego pliku shard ma ~47 „sekund lokalnych" na 4 workery (SZACUNEK: ~2,5× na
  MySQL + runnerze GitHuba ≈ 2 min) + ~1 min setupu ≈ 3,5 min; N=3 daje ~4,2 min, N=5 zyskuje ~25 s kosztem
  runnera. **Dopóki jest ten jeden plik, każde N≥2 daje ten sam czas** (podłoga ≈ 5,5 min testów + setup).
- **Pełny zestaw, w tym `slow`, na prawdziwym MySQL 8.0, przy każdym PR** — nic nie zdjęto.
- **Vite jest potrzebny w testach** (zmierzone: bez `public/build/manifest.json` dziesiątki testów
  odpowiadają 500 `ViteManifestNotFoundException`), więc `npm ci` + `npm run build` zostały w shardach.
- `.env` i `config:cache` w shardach pominięte: `.env.testing` niesie `APP_KEY`, a `config:clear`
  i tak kasował cache. Migracje+seed (smoke) wyniesione do własnego joba: 14 s × N przestaje wydłużać shardy.

### Gwarancja „żaden test nie wypadł"
1. `test-shards.sh check N` (krok każdego shardu, przed testami): shardy rozłączne i suma == `find tests/Unit tests/Feature -name '*Test.php'`.
2. `vs-phpunit` (job `lint`): ta lista == klasy z `php artisan test --list-tests` (własne odkrywanie PHPUnit),
   w obie strony — nowy suite w `defaultTestSuite` albo plik, który reguła sufiksu pomija, zaczerwieni `lint`.
3. `verify K N junit.xml` (po testach): pliki, które FAKTYCZNIE się wykonały == przydzielone (zbiory, nie liczby).
4. Bramka: `needs.lint/migrate-smoke/shards.result == success` — pominięty lub anulowany shard to NIE zaliczenie.
Zamiast sumy liczników między jobami (wymagałaby artefaktów i drugiego checkoutu) każdy shard dowodzi całego
podziału sam; N nie może się rozjechać z macierzą, bo dzielnik to `strategy.job-total`, a pozycja `strategy.job-index`.

### Bramka `PHPUnit Tests` — tabela prawdy
`if:` bramki i jobów roboczych jest TĄ SAMĄ ekspresją co w #330: pominięcie TYLKO gdy
`needs.changes.result == 'success' && needs.changes.outputs.run_tests == 'false'`.
| changes | run_tests | lint / smoke / shards | `PHPUnit Tests` |
|---|---|---|---|
| success | false | skipped | **skipped** (docs-only; „skipped" liczy się jako zaliczony) |
| success | true | wszystkie success | success |
| success | true | którykolwiek failure / cancelled / skipped | **failure** |
| failure / cancelled | puste | wszystkie success | success (testy i tak ruszyły; `changes` zostaje czerwony sam) |
| (workflow anulowany) | — | — | skipped (`!cancelled()`) |

### Dlaczego nie `pest --shard=K/N`
Zbadane w zainstalowanym Pest 4.3.2 (`src/Plugins/Shard.php`): dzieli listę KLAS **po liczbie** (zero wag
czasu — pliki `slow` mogą wylądować razem), a wybrany kawałek podaje z powrotem jako `--filter 'A|B|…'`,
czyli regex dopasowujący **podciąg** (`FooTest` zaznaczyłby też `FooTestExtraTest`), do tego woła goły `php`
do listowania. Wagi czasu przychodzą dopiero w nowszym Peście. Własny splitter jest plikowo-dokładny.

### Pułapki znalezione po drodze
- `phpunit.xml` cytuje `defaultTestSuite="Unit,Feature"` także w komentarzu — naiwny `sed` trafia dwa razy.
  `config` podmienia tylko wiersz-atrybut i **wymaga dokładnie jednego trafienia** (inaczej błąd i brak pliku).
- `artisan test --parallel` na **tylko-do-odczytu** `vendor/` kończy się kodem **255** mimo zielonych testów:
  Pest zapisuje `vendor/pestphp/pest/.temp/test-results`. Dotyczy tylko lokalnego montowania; CI ma `vendor` do zapisu.
- Dla lokalnego sprawdzenia shardów na MySQL użyj `docker run --entrypoint sh` i jednorazowego `mysql:8.0` w
  osobnej sieci; Docker-owy MySQL na dysku WSL jest wielokrotnie wolniejszy niż runner (fsync + migracje na każdy
  worker), więc jego CZASY nie są miarą CI — tylko poprawność.

### Jak zmienić N, dodać i przebalansować
- **N:** zmień długość listy `shard:` w `.github/workflows/test.yml` (wartości to tylko etykiety). Nic więcej.
- **Nowy plik testu:** nic — dostaje średnią wagę, bramka i `vs-phpunit` go widzą.
- **Odśwież wagi z prawdziwego CI** (pierwszy run po tej zmianie, potem co kilka miesięcy lub po rozbiciu dużego pliku):
  ```bash
  gh run download <RUN_ID> -p 'shard-times-*' -D /tmp/shard-times
  { grep '^#' scripts/ci/test-shard-weights.tsv; cat /tmp/shard-times/*/shard-times.tsv | LC_ALL=C sort -t$'\t' -k1,1nr -k2,2; } > /tmp/w.tsv \
    && mv /tmp/w.tsv scripts/ci/test-shard-weights.tsv
  bash scripts/ci/test-shards.sh summary 4    # ~równe sumy?
  bash tests/shell/run.sh
  ```
  Kolumna 1 to sekundy na MySQL 8.0 (z JUnit), kolumna 2 ścieżka. Stare wagi psują tylko balans, nigdy pokrycie.
- **Plik > ~1/N całości = podłoga czasu.** Dziś: `ServiceFormPerTabSaveTest` (63 testy). Rozbicie go na 3 klasy
  (wspólny trait/klasa bazowa) zbija podłogę z ~5,5 min do ~2 min — to zmiana w `tests/`, nie w CI.

### Zapobieganie
`tests/shell/cases/54_ci_phpunit_shards_partition.sh` — PRAWDZIWY splitter na prawdziwym drzewie `tests/` (N=1..8,
porównanie z niezależnym `find`) i na syntetycznym (prefiks klasy `FooTest`/`FooTestExtraTest`, pomocnicze pliki,
brak wagi), generowany config, `verify`, `vs-phpunit`, odmowy (K>N, pusty shard, nazwa z `&`) oraz 11 mutantów skryptu
(gubi ostatni plik, nakłada shardy, wciąga Browser, poszerza sufiks, ślepy `check`/`verify`/`vs-phpunit`…) — każdy musi
zaczerwienić przypadek. `55_ci_test_workflow_gate_wiring.sh` — wykonuje prawdziwy skrypt bramki po całej tabeli
(5×5×5 wyników) i ewaluuje prawdziwe `if:` po (changes × run_tests × cancelled); pilnuje piny SHA, `fail-fast:false`,
braku literalnego N, obrazu `mysql:8.0` == `docker-compose.prod.yml`, braku `--exclude-group` + 10 mutantów.

**Nie zweryfikowane:** prawdziwy przebieg na GitHubie. Nie wiadomo jeszcze: czy `strategy.job-total` / `job-index`
działają w `name:` i `env:` tak, jak opisuje dokumentacja; realne czasy shardów na MySQL runnera (oszacowanie
~3,5 min / ~6,5 min to ekstrapolacja z lokalnych pomiarów, nie pomiar); czy `upload-artifact` przyjmie
`if-no-files-found: ignore`. Wagi w repo to SEED z lokalnego SQLite — pierwszy run da prawdziwe.
