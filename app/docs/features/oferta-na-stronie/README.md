# Oferta na stronie — plan wdrożenia (sekcje algorytmiczne, linki, kategorie, rekomendacje, promocje)

Jak właściciel firmy pokazuje ofertę na stronie: bloki CMS z produktami, linki, menu, kategorie,
karta produktu, zaufanie, rekomendacje i promocje. Opis biznesowy (pl/en):
[`docs/business/oferta-na-stronie.md`](../../../../docs/business/oferta-na-stronie.md).

**Status:** 🟢 Fazy 0–3 zmergowane na `develop` (PR #323, #324 — 2026-12-20; #327 — 2026-12-21; #334 — 2026-12-22) faza 4 (#341–#345 — 2026-12-26/27) oraz faza 5 (#336–#338); na UAT od `v0.13.0-rc43` (2026-12-27, [notatka](../../../../docs/releases/2026-12-27-oferta-na-stronie.md)). Faza 6 jest w trakcie (6A–6D zmergowane), fazy 7–9 są zaplanowane. Źródło: konfiguracja strony
głównej tenanta `firma` w panelu (2026-12-20) i benchmark 207 stron wypożyczalni
(`astro-figma-prototype/design/claude/`, październik 2026).

## Fazy

| Faza | Dokument | Zakres | Status |
|---|---|---|---|
| 0 | [faza-0-poprawki.md](faza-0-poprawki.md) | kolumny bloków, podobne z kategorii, bloki widoczne od razu, mapa strony, uczciwe oznaczenia kart (UOKiK), ścieżki względne w przyciskach, JSON-LD produktu | ✅ zmergowana 2026-12-20 ([PR #323](https://github.com/patrykgielo/registro/pull/323)) |
| 1 | [faza-1-sekcje-algorytmiczne.md](faza-1-sekcje-algorytmiczne.md) | tryb „według reguły" w siatce produktów, produkty w promocjach, popularność z zamówień, sygnały braków danych | ✅ zmergowana 2026-12-20 ([PR #324](https://github.com/patrykgielo/registro/pull/324)); usprawnienia 1.9 i 1.10 przeniesione do Fazy 9 (wydajność); usterka 1.11 (podpowiedzi o danych za nisko) naprawiona 2026-12-22 — wynik na górze bloku, wskazówki przy polach |
| 2 | [faza-2-linki-i-menu.md](faza-2-linki-i-menu.md) · [linki-i-menu.md](linki-i-menu.md) | pole linku z autosugestią (wskazanie `{type,id}` rozwiązywane przy renderze), pozycje menu typu link, komenda `cms:relativize-links`; 2026-12-21: menu jako drzewo (2.6, nagłówek i stopka, 2 poziomy, strony w drzewie) i jedno pole linku z opisem celu (2.7) | ✅ zmergowana 2026-12-21 ([PR #327](https://github.com/patrykgielo/registro/pull/327)); opis techniczny: [linki-i-menu.md](linki-i-menu.md) |
| 3 | [faza-3-terminologia.md](faza-3-terminologia.md) | Produkty/Usługi per typ tenanta; adresy produktów `/wypozyczalnia/{kategoria}/{produkt}` (bez przekierowań — decyzja 2026-12-22) | ✅ zmergowana 2026-12-22 ([PR #334](https://github.com/patrykgielo/registro/pull/334)) |
| 4 | [faza-4-kategorie.md](faza-4-kategorie.md) | dane kategorii (zdjęcie, SEO), strona kategorii, kafle, produkty w zakładkach, katalog, biblioteka sekcji w panelu | ✅ zmergowana 2026-12-27 (4A: [PR #341](https://github.com/patrykgielo/registro/pull/341); 4B: [#342](https://github.com/patrykgielo/registro/pull/342), [#343](https://github.com/patrykgielo/registro/pull/343), [#344](https://github.com/patrykgielo/registro/pull/344), [#345](https://github.com/patrykgielo/registro/pull/345)) |
| 5 | [faza-5-karta-produktu.md](faza-5-karta-produktu.md) | analiza UI i nowa karta produktu | ✅ zmergowana 2026-12-23 ([PR #338](https://github.com/patrykgielo/registro/pull/338)): cztery style kafelków (Miękki, Techniczny, Katalogowy, Budowlany) |
| 6 | [faza-6-zaufanie-i-zapytania.md](faza-6-zaufanie-i-zapytania.md) | Pasek kontaktu, rejestr zapytań, blok oddziałów, opinie | 🟡 w trakcie: 6A–6D zmergowane 2026-12-28/29 ([#357](https://github.com/patrykgielo/registro/pull/357), [#358](https://github.com/patrykgielo/registro/pull/358), [#359](https://github.com/patrykgielo/registro/pull/359), [#360](https://github.com/patrykgielo/registro/pull/360)), 6E (FAQ) zrezygnowano 2026-12-29 |
| 7 | [faza-7-rekomendacje.md](faza-7-rekomendacje.md) | powiązane produkty (ręcznie) + podpowiedzi z historii klienta | 🔵 zaplanowana (dalsza lista) |
| 8 | [faza-8-promocje-cenowe.md](faza-8-promocje-cenowe.md) | rabaty, Omnibus, kody rabatowe, przykładowy koszt, strony zbiorcze | 🔵 zaplanowana — najpierw osobna analiza (lista pytań w dokumencie fazy) |
| 9 | [faza-9-wydajnosc.md](faza-9-wydajnosc.md) | pomiar i pamięć podręczna sekcji ofertowych (popularność liczona z góry, cache wyników bloków) | 🔵 zaplanowana |

Poprawki po teście wydania `v0.13.0-rc43` na UAT (przyciski haseł i profilu, układ strony produktu na telefonie, kaucja
w koszyku, linki prawne w stopce): [poprawki-po-uat-rc43.md](poprawki-po-uat-rc43.md).

Kolejność realizacji: **0 → 1**, potem 2–8 według decyzji właściciela. Każda faza to osobny PR
do `develop` i osobne zadanie-rodzic w ClickUp (lista Application, zadania „Oferta N. …"
z podzadaniami „N.M …").

## Decyzje właściciela (2026-12-20)

- Kolumny listy funkcji: błąd niezależny od szerokości z zakładki „Wygląd" — ustawione 4 kolumny
  mają dawać 4 kolumny na desktopie.
- Autosugestia linków — osobny etap (Faza 2). Ścieżki względne trafiają do Fazy 0, bo bez nich
  strona główna z seedera nie przechodzi walidacji przy pierwszym zapisie.
- „Usługi" → „Produkty" per typ tenanta z analizą adresów — Faza 3. Adresy (2026-12-22): panel
  zostaje pod `/admin/services`, produkty wypożyczalni pod `/wypozyczalnia/{kategoria}/{produkt}`,
  bez przekierowań ze starych adresów (strona nie stoi na produkcji).
- Karta produktu w siatkach — do przeprojektowania albo usunięcia, dalszy etap (Faza 5).
- Ikony Heroicons wybierane po nazwie — **nie jest to błąd**: przy bloku jest legenda/link do
  biblioteki ikon. Wypada z listy.
- Najwyższy priorytet: sekcje algorytmiczne (kategoria, przedział cen, promocja, nowe ≤ 30 dni).
- Rekomender (ręczne powiązania + historia zamówień) — dalsza lista (Faza 7).

## Proces każdej fazy

1. Agent przed kodem (`laravel-senior-architect` / `frontend-ui-architect`), gałąź `feature/*`.
2. Testy + `pint --test`; pełny zestaw przy zmianach formularzy Filament.
3. **Code review → security review → ponowne code review** (po poprawkach).
4. Walidacja w przeglądarce (Chrome) na lokalnym tenancie `firma`, z raportem braków danych.
5. Aktualizacja tego README (status, PR), dokumentu fazy i dokumentu biznesowego (status sekcji).
6. PR do `develop`; zamknięcie zadań ClickUp przy merge'u (reguła `git-workflow.md`).

## Braki danych na lokalnym tenancie `firma` (2026-12-20, odczyt)

| Reguła | Stan danych | Skutek | Co dodać |
|---|---|---|---|
| Nowości (≤ 30 dni) | 50 produktów, wszystkie dodane 2026-11-07 | sekcja pusta | dodać produkty albo wydłużyć okno; import katalogu ustawia datę dodania na dzień importu |
| W promocji | 0 promocji | sekcja pusta | promocja z datami + przypisane produkty (Faza 1) |
| Najczęściej wynajmowane | 0 zamówień | kolejność ręczna jako zapasowa | zamówienia testowe przez sklep |
| Polecane | flaga `is_popular` ustawiana ręcznie | zależy od produktów | zaznaczyć „Polecane" w produktach |
| Kafle kategorii (Faza 4) | 9 kategorii bez zdjęcia i SEO | kafle bez zdjęć | zdjęcia kategorii |
| Karta oddziału | brak adresu, telefonu, godzin | karta pokazuje samą nazwę | uzupełnić w Oddziały |

## Dziennik PR

- **Dokumentacja** — [PR #322](https://github.com/patrykgielo/registro/pull/322), zmergowana 2026-12-20.
- **Faza 0** — [PR #323](https://github.com/patrykgielo/registro/pull/323), zmergowana 2026-12-20 (`220c885`).
  Code review → poprawki (adresy z polskimi znakami, osłona linku w CTA na stronie produktu,
  test liczby zapytań niezależny od silnika) → security review (bez uwag do zmian; trzy błędy
  istniejące wcześniej trafiły do ClickUp) → ponowne code review.
- **Faza 1** — [PR #324](https://github.com/patrykgielo/registro/pull/324), zmergowana 2026-12-20 (`1024f22`); dwie nowe migracje (`promotion_service`, indeksy popularności). Code review →
  poprawki (domyślne wartości kryteriów po przełączeniu trybu — znalezione w Chrome; koszt
  zapytań w edytorze; indeksy pod popularność; drobne) → security review (bez uwag krytycznych,
  wysokich i średnich; trzy utwardzenia wprowadzone, cache popularności i leniwa diagnostyka
  odłożone do ClickUp jako 1.9 i 1.10) → ponowne code review.
  Walidacja w przeglądarce na kopii bazy w tymczasowym kontenerze (bez zapisu do bazy deweloperskiej) — opis w
  [sekcje-algorytmiczne.md](sekcje-algorytmiczne.md).
- **Faza 2** — [PR #327](https://github.com/patrykgielo/registro/pull/327), zmergowana 2026-12-21 (`e8126f2`). Specyfikacja jako
  pierwszy commit, potem implementacja → dopracowanie interfejsu → code review (1 bloker: wskazanie
  zostawało po przejściu na własny adres w menu; poprawione z resztą) → security review (średni:
  przemycenie adresu przez klucz w JSON przycisku; poprawione z 5 utwardzeniami) → ponowne code review
  (wykryło nadpisanie dopracowanego interfejsu przez rundę poprawek — przywrócone). Walidacja
  w przeglądarce na kopii bazy: autosugestia, wybór kategorii, ukrycie przycisku po wyłączeniu
  kategorii z ostrzeżeniem w panelu, pozycja „Wypożyczalnia” w menu, komenda w trybie podglądu.
  **Przebudowa widoku Menu (2026-12-21, w tym samym PR #327):** właściciel odrzucił płaską listę
  pozycji jako nieczytelną; po researchu (WordPress, Shopify, WCAG 2.2 SC 2.5.7) i akceptacji makiety
  menu jest drzewem (nagłówek, stopka, 2 poziomy, nagłówki bez linku) z podglądem jak na stronie,
  a pole linku to jedno pole „Dokąd prowadzi przycisk” (specyfikacja 2.6–2.7). Code review →
  poprawki (serwer, potem interfejs, kolejno) → security review (3 niskie poprawione, 1 przyjęty)
  → ponowne code review: zatwierdzone. Sprawdzone w przeglądarce: dodanie kategorii, podmenu
  strzałkami, zapis, rozwijana lista w nagłówku sklepu obsługiwana klawiaturą.
- **Faza 3** — [PR #334](https://github.com/patrykgielo/registro/pull/334), zmergowana 2026-12-22 (`8007aaf`).
  Decyzja właściciela: produkty wypożyczalni pod `/wypozyczalnia/{kategoria}/{produkt}`, bez
  przekierowań ze starych adresów. Specyfikacja jako pierwszy commit → implementacja → code review
  (bez blokerów; 5 poprawek: adres przy kategorii innej firmy, rezerwacja slugu `produkt` przy
  edycji, dokumentacja, testy liczby zapytań) → security review (bez krytycznych/wysokich/średnich;
  1 niski — kategoria innej firmy przy podmienionym formularzu) → jedna runda poprawek (z etykietami
  „Nazwa usługi" znalezionymi w przeglądarce) → ponowne code review: bez blokerów. Sprawdzone
  w przeglądarce na kopii bazy: nowe adresy, 404 dla starych, okruszki, JSON-LD, mapa strony, panel.
  Po wdrożeniu: `npm run build` (zmieniony skrypt śledzenia).
