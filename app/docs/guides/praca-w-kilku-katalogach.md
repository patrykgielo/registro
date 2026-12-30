# Praca w kilku katalogach naraz: testy i bramka jakości

Repozytorium bywa rozłożone na kilka katalogów roboczych (`git worktree`), każdy na swojej gałęzi.
Główny stos (`registro-app`) widzi tylko jeden z nich. Żeby Pint i testy sprawdzały kod z innego
katalogu, ten katalog potrzebuje własnego kontenera testowego.

Wszystkie komendy uruchamiasz w WSL, z dowolnej kopii repozytorium, która ma ten skrypt.
`<katalog>` to pełna ścieżka katalogu roboczego (`git worktree list` je wypisuje).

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
