# Praca w kilku katalogach naraz: testy i bramka jakości

Repozytorium bywa rozłożone na kilka katalogów roboczych (`git worktree`), każdy na swojej gałęzi.
Główny stos (`registro-app`) widzi tylko jeden z nich. Żeby Pint i testy sprawdzały kod z innego
katalogu, ten katalog potrzebuje własnego kontenera testowego.

Wszystkie komendy uruchamiasz w WSL, z dowolnej kopii repozytorium, która ma ten skrypt.
`<katalog>` to pełna ścieżka katalogu roboczego (`git worktree list` je wypisuje).

## Utworzenie katalogu

```bash
git -C <główny-katalog> fetch origin
git -C <główny-katalog> worktree add -b feature/<nazwa> <katalog> origin/develop
```

Przyjęty wzór ścieżki to `<główny-katalog>-<krótka-nazwa>`, obok głównego katalogu. Polecenie
tworzy nowy katalog i nową gałąź; plików ani gałęzi głównego katalogu nie zmienia. Jeden katalog
ma jednego piszącego.

## Uruchomienie

```bash
bash scripts/local/worktree-stack.sh up <katalog>
```

Powstaje jeden kontener o nazwie `gatewt-<katalog>-<skrót ścieżki>`. Skrypt wypisuje tę nazwę.

- Montuje wskazany katalog jako `/var/www`.
- Nie publikuje portów, nie ma bazy (testy idą na SQLite) i nie widzi usług głównego stosu po nazwie.
- Ma dostęp do sieci, bo część testów sprawdza domenę adresu e-mail w DNS. Bez internetu te testy
  padną i bramka zablokuje.
- `vendor/` i `public/build/` bierze **tylko do odczytu** z głównego katalogu (inne źródło:
  `REGISTRO_WT_DEPS=<katalog>`). Jeśli katalog ma własne, używa własnych.
- Potrzebuje obrazu zbudowanego dla głównego stosu (inna nazwa: `REGISTRO_WT_IMAGE`).
- `up` tworzy w `vendor/` głównego katalogu puste katalogi `pestphp/pest/.temp` i
  `pestphp/pest-plugin-browser/.temp`, jeśli ich tam nie ma. Niczego więcej tam nie zapisuje.

Drugie `up` na tym samym katalogu niczego nie psuje. Głównego katalogu nie trzeba tak uruchamiać:
obsługuje go główny stos (`bash scripts/local/up.sh`).

Uruchomienie testów ręcznie:

```bash
docker exec -w /var/www <nazwa> ./vendor/bin/pint --test
docker exec -w /var/www <nazwa> php artisan test --parallel --exclude-group=slow
```

Zasoby: jeśli gałąź dodaje nowy plik wejściowy Vite, pożyczony `public/build/` go nie zna i testy
stron, które go używają, padną. Katalog potrzebuje wtedy własnego `public/build/` (skrypt użyje go
przy następnym `up`). Budowania zasobów w osobnym katalogu ten przewodnik nie opisuje.

## Czerwony przebieg: nowe testy na starym kodzie

Poprawka błędu ma dowód dopiero wtedy, gdy jej test nie przechodzi na kodzie sprzed poprawki.
W katalogu, w którym ktoś pracuje, nie wolno cofać plików (`git stash`, `git checkout`), więc robi
to skrypt, w kopii:

```bash
bash scripts/local/red-run.sh <katalog> tests/Feature/<plik>Test.php [kolejne pliki testów]
```

1. Kopiuje katalog do tymczasowego miejsca **wewnątrz jego kontenera testowego**.
2. **Przebieg kontrolny:** uruchamia podane testy w kopii na obecnym kodzie. Muszą przejść. Test,
   który w kopii pada z własnego powodu (nie ma tam `.git` ani `node_modules`, inna ścieżka), nie
   może uchodzić za dowód.
3. W kopii przywraca wersję bazową każdego zmienionego pliku spoza `tests/`; pliki, które zmiana
   dodała, usuwa. Testy zostają takie, jakie są teraz.
4. Uruchamia te same testy drugi raz i usuwa kopię.

Skrypt nie zapisuje niczego w katalogu roboczym i na końcu sprawdza, że nic się tam w trakcie nie
zmieniło (nazwy i treść zmienionych plików, przed i po). Baza to wspólny przodek z
`origin/develop`, także dla pracy jeszcze niezacommitowanej; inną podaje `--base <ref>`.
Argumentami mogą być tylko ścieżki pod `tests/`. Poprawka musi już być w katalogu: skrypt
porównuje kod z poprawką z kodem bez niej.

| Wynik | Kod wyjścia | Znaczenie |
|---|---|---|
| `RESULT RED` | 0 | zielono na obecnym kodzie, co najmniej jeden test nie przeszedł na starym; linia podaje obie liczby |
| `RESULT NOT RED` | 1 | wszystko przeszło także na starym kodzie: te testy nie dowodzą poprawki |
| `NO RESULT` | 2 | nic nie pobiegło, przebieg kontrolny nie był zielony albo przebieg się wywrócił; komunikat mówi dlaczego |

`NO RESULT` dostaniesz też wtedy, gdy katalog nie ma działającego kontenera, ma
`bootstrap/cache/config.php`, kopia nie testowałaby na SQLite, kopia jest niepełna, poza `tests/`
nic się nie zmieniło, żaden test nie przeszedł (na przykład wszystkie zostały pominięte), przebieg
został przerwany albo ktoś zmienił katalog w trakcie. Test, który pada tylko dlatego, że
brakuje nowej klasy albo stałej, też jest „czerwony": przeczytaj komunikaty błędów, nie samą
liczbę. To polecenie wolno uruchomić także weryfikatorowi.

## Podgląd w przeglądarce

Kontener testowy nie ma bazy ani strony. Żeby obejrzeć zmianę z osobnego katalogu w przeglądarce:

```bash
bash scripts/local/worktree-preview.sh up <katalog> [--port 8448]
bash scripts/local/worktree-preview.sh status
bash scripts/local/worktree-preview.sh down <katalog>
```

`up` stawia cztery kontenery (`prevwt-<nazwa>-<skrót>-db`, `-redis`, `-php`, `-web`) i wypisuje
adresy:

- `http://localhost:<port>/` to strona platformy,
- `http://<firma>.localhost:<port>/` to strona i panel firmy. Przeglądarka sama kieruje
  `*.localhost` na ten komputer, niczego nie trzeba dopisywać do pliku hosts.

Co warto wiedzieć:

- **Baza jest kopią**, zrobioną w chwili `up` z bazy deweloperskiej, którą skrypt tylko czyta.
  Wszystko, co zapiszesz w panelu, zostaje w kopii i znika przy `down`. Na końcu `up` skrypt pyta
  samą aplikację, którą bazę ma w konfiguracji, i nie zostawia podglądu, który wskazuje gdzie indziej.
- **Podgląd nie ma wyjścia na zewnątrz.** Baza, Redis i PHP stoją na sieci wewnętrznej, na której
  ten komputer nie ma adresu: bez internetu, bez dostępu do usług działających na tym komputerze
  i do głównego stosu (zmierzone). Sama sieć „wewnętrzna” to za mało: bez tej drugiej opcji
  kontener sięga każdej usługi, która nasłuchuje tu na wszystkich interfejsach. Docker,
  który tej opcji nie obsługuje, takiej sieci nie da, więc skrypt sprawdza wynik i wtedy
  odmawia. Kopia zawiera prawdziwe adresy klientów, a aplikacja bierze serwer poczty
  z ustawień w bazie, nie z `MAIL_MAILER`, więc bez tego zamówienie złożone w podglądzie
  wysłałoby prawdziwą wiadomość. Skutek: e-mail, SMS i każde inne połączenie wychodzące
  nie opuszczają podglądu, a **krok, który wysyła wiadomość,
  kończy się błędem wysyłki**. Treść wiadomości sprawdzaj testem, nie podglądem. Kolejki wykonują
  się od razu.
- **Kopia się nie odświeża.** Nowy stan bazy albo nowe migracje: `down`, potem `up`. Migracje
  gałęzi uruchamiasz w kopii: `docker exec prevwt-…-php php artisan migrate`.
- **Logowanie:** działają konta z bazy deweloperskiej. Agent loguje się tylko kontem testowym
  założonym w kopii; hasła nie podaje w raporcie.
- **Zdjęcia** pochodzą z głównego katalogu, tylko do odczytu. Żeby sprawdzić przesyłanie plików,
  skopiuj je do `<katalog>/storage/app/public/` przed `up`: katalog, który ma własne pliki, używa
  własnych.
- **Style i skrypty** są pożyczone z głównego katalogu, tak jak w kontenerze testowym. Zmiana
  w Blade, CSS albo JS wymaga własnego `public/build/` w katalogu.
- Podgląd i kontener testowy używają tych samych pustych katalogów `vendor/` i `public/build/`
  jako punktów montowania. `down` jednego zostawia je, dopóki istnieje drugi; usuwa je ostatni.
- `down` usuwa wyłącznie te cztery kontenery (z ich wolumenami) i tę sieć, po nazwie, i tylko gdy
  noszą w etykiecie ten katalog. Po zakończeniu sprawdź `status` i policz kontenery
  (`docker ps -a -q | wc -l`) przed i po.
- `up`, który się nie powiódł albo został przerwany, sam usuwa to, co utworzył, i nic więcej.
  Kopiowanie bazy trwa około pół minuty: uruchamiaj `up` z limitem czasu co najmniej kilku minut.

## Co robi bramka

Bramka uruchamia się, gdy kończy pracę agent `laravel-senior-architect` albo `frontend-ui-architect`.

1. **Szuka katalogu, w którym pracował ten agent.** Czyta jego własny zapis sesji. Dowód bywa:
   - **mocny**: agent zapisał tam plik narzędziem do edycji (Edit, Write). Wtedy sprawdzane są tylko
     takie katalogi.
   - **pośredni**: nic takiego nigdzie nie ma. Katalog wskazują komendy agenta albo jego katalog
     roboczy. Sprawdzane są **wszystkie** tak wskazane katalogi ze zmianami, także te, które agent
     tylko czytał.
2. Szuka działającego kontenera, który montuje ten katalog: jego `gatewt-...` albo `registro-app`.
3. Jeśli w katalogu są niezacommitowane pliki PHP, uruchamia w tym kontenerze Pint i testy.
4. Jeśli katalog ma `bootstrap/cache/config.php`, **nie uruchamia niczego**: zapisana konfiguracja
   wygrywa z ustawieniami testów, więc testy mogłyby pisać do prawdziwej bazy. Usuń ten plik.

Gdy zapis sesji nie mówi, gdzie agent pracował, bramka bierze katalog z najnowszymi zmianami
i pisze to wprost (`FALLBACK`). To też dowód pośredni.

Przy dowodzie pośrednim porażka nadal blokuje, ale komunikat nazywa katalog i każe agentowi nie
poprawiać plików, których nie pisał: jeśli to nie jego praca, ma to napisać w raporcie i skończyć.

### Wynik bramki w pliku

Komunikaty bramki widzi osoba przy ekranie, a zablokowany agent dostaje je sam. Sesja, która
zleciła pracę, nie widzi nic. Dlatego bramka dopisuje swoje wyniki do pliku w **głównym
katalogu**, także gdy praca była w innym:

```bash
tail -n 5 <główny-katalog>/storage/logs/subagent-quality-gate.log
```

```
2026-12-30T19:11:02+0100 PASSED -- <katalog> in '<kontener>': Pint OK; tests fast (excluding group 'slow') (Tests: 5377 passed ...)
2026-12-30T19:24:40+0100 SKIPPED -- the changes are in <katalog> and no running container mounts it ...
2026-12-30T19:31:07+0100 BLOCKED -- <katalog>: Pint style check failed
```

Po powrocie agenta przeczytaj linie dla jego katalogu **z czasem późniejszym niż start tego
agenta**. Starsza linia `PASSED` dotyczy wcześniejszego zatrzymania, nie tego. Sprawdź też, czy
po niej nie ma linii `NOT VERIFIED -- second stop`: ta nie podaje katalogu, a dotyczy każdego.

| Linia | Znaczenie |
|---|---|
| `PASSED -- <katalog> …` | Pint i testy sprawdziły tę pracę. Linia `PASSED WITH A RESERVATION` zaraz po niej: testy biegły na innym zestawie pakietów. |
| `BLOCKED -- <katalog>: …` | bramka zatrzymała agenta; poprawia i kończy drugi raz |
| `NOT VERIFIED -- second stop after a block` | drugie zatrzymanie po blokadzie: bramka **nie sprawdza go ponownie**. Linia nie podaje katalogu i unieważnia każde wcześniejsze `PASSED` tego agenta, także dla innego katalogu |
| `SKIPPED …`, `NOT VERIFIED …`, `skipped: …` | nic nie sprawdziło tej pracy; powód jest w linii |
| `nothing to check` | żaden katalog nie miał niezapisanych zmian |
| brak linii z właściwym czasem | bramka się nie uruchomiła albo została przerwana z zewnątrz |

Wszystko poza `PASSED` z właściwym czasem znaczy: testy uruchom sam. Po `BLOCKED` i drugim
zatrzymaniu też, bo poprawki agenta nikt już nie sprawdził. Plik jest poza gitem; bramka niczego
nie tworzy, jeśli główny katalog nie ma `storage/logs/`, a nieudany zapis nie zmienia jej wyniku.
To notatka pomocnicza, nie dowód: dowodem są testy uruchomione przez ciebie albo w CI.

## Znane ograniczenia

- Agent, który zapisał jeden katalog narzędziem do edycji, a drugi tylko przez powłokę, ma
  sprawdzony tylko pierwszy.
- Agent piszący wyłącznie przez powłokę, który czyta zmiany z innego katalogu, dostaje sprawdzone
  oba. Cudze błędy mogą go zablokować (z uwagą o dowodzie pośrednim).
- Wznowiony agent ma w zapisie także wcześniejszą pracę, więc bywa sprawdzany więcej niż jeden
  katalog.
- Zapis do notatek agenta (`.claude/agent-memory/`) nie liczy się jako praca w katalogu.
- `cwd` sesji głównej nie liczy się, dopóki cokolwiek innego wskazuje katalog.
- Ścieżka z odwróconym ukośnikiem przed spacją (`.../app\ z\ spacja`) może wskazać zły katalog.
- Zapis `$ZMIENNA/app` (katalog główny) oraz `cd <katalog nadrzędny> && cd <katalog>` nie są
  rozpoznawane. Gdy nic innego nie wskazuje katalogu, bramka przechodzi na `FALLBACK` i to pisze;
  gdy wskazuje inny, ten nierozpoznany nie jest sprawdzany i komunikat o nim nie wspomina.
- Dwa katalogi w jednej bramce są sprawdzane po kolei w jednym limicie 540 s; drugi może dostać
  `NOT VERIFIED`.

## Zatrzymanie

```bash
bash scripts/local/worktree-stack.sh down <katalog>
bash scripts/local/worktree-stack.sh status      # co teraz działa
```

`down` usuwa tylko kontener utworzony dla tego katalogu. Zrób to przed usunięciem katalogu
(`git worktree remove`); po usunięciu też zadziała, jeśli podasz tę samą ścieżkę. Po restarcie
komputera kontenery są zatrzymane: zrób `up` jeszcze raz.

Gdy gałąź jest scalona, katalog i gałąź lokalną usuwa się tak (pierwsze polecenie odmówi, jeśli
w katalogu zostały niezapisane zmiany):

```bash
git -C <główny-katalog> worktree remove <katalog>
git -C <główny-katalog> branch -d feature/<nazwa>
```

## Komunikaty bramki

| Komunikat | Znaczenie | Co zrobić |
|---|---|---|
| `SKIPPED ... no running container mounts it` | Pint i testy **nie biegły** | Wykonać komendę podaną w komunikacie |
| `SKIPPED ... Docker daemon cannot be reached` | Docker nie działa, nic nie sprawdzono | Uruchomić Dockera |
| `SKIPPED ... has a cached configuration` | Zapisana konfiguracja, testy celowo nie biegły | Usunąć plik z komunikatu |
| `skipped: no uncommitted PHP in ...` | W wybranym katalogu nie ma czego sprawdzać | Nic |
| `chosen on INDIRECT evidence` | Katalog wybrany z poszlak (zob. wyżej) | Sprawdzić, czy to ta praca |
| `SKIPPED ... has no uncommitted change` | Katalog tego agenta jest czysty (np. zacommitował). Innych nie sprawdzano | Sprawdzić ręcznie, jeśli zmiana nie była testowana |
| `NOT VERIFIED` | Przebieg nie zmieścił się w 540 s. To nie jest wynik pozytywny | Uruchomić testy ręcznie |
| `PASSED WITH A RESERVATION` | Testy przeszły, ale na pakietach z innego `composer.lock` | Zob. niżej |
| `BLOCKED` | Pint albo testy nie przeszły, w komunikacie jest katalog | Poprawić |

## Inny composer.lock

Pożyczony `vendor/` pochodzi z gałęzi głównego katalogu. Gdy `composer.lock` w Twoim katalogu jest
inny, testy sprawdzają nie te pakiety: nowy pakiet da błąd „class not found", a zmiana wersji może
przejść niezauważona. `up` o tym ostrzega. Katalog dostaje wtedy własny `vendor/`:

```bash
bash scripts/local/worktree-stack.sh down <katalog>
cp -a <główny-katalog>/vendor <katalog>/
bash scripts/local/worktree-stack.sh up <katalog>
docker exec -w /var/www <nazwa> composer install --no-scripts
docker exec -w /var/www <nazwa> php artisan package:discover
```

## Gdy obok pracuje drugi przebieg

Zobacz zmierzone czasy niżej. Więcej równoczesnych przebiegów wydłuża każdy z nich.

Zmierzone na maszynie deweloperskiej (2026-12-30), limit bramki 540 s:

| Przebieg | Czas |
|---|---|
| Pint pierwszy raz w nowym kontenerze | 57 s |
| Szybki zestaw testów, jeden kontener | 171–191 s |
| Cała bramka, **dwie naraz** w dwóch kontenerach | 444 s i 445 s |

Dwa przebiegi naraz mieszczą się w limicie z zapasem ok. 95 s. Trzeciego przebiegu naraz i pełnego
zestawu (z grupą `slow`) w dwóch katalogach naraz nie mierzono; jeśli zabraknie czasu, bramka powie
`NOT VERIFIED`.

## Haki gita

- `pre-commit` przy dodanej migracji używa kontenera katalogu, w którym robisz commit. Bez niego
  odrzuca commit i podaje komendę startową.
- `post-checkout` i `post-merge` uruchamiają `php artisan migrate` **tylko w głównym katalogu**.
  W pozostałych nie ruszają bazy deweloperskiej.
- Haki gita działają z plików danej gałęzi. Katalog na starszej gałęzi ma starsze haki, dopóki nie
  dostanie tej zmiany z `develop`.
