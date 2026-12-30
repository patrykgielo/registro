# Karty obszarów

Karta obszaru to mapa jednej części produktu: gdzie się zaczyna i kończy, które pliki są jej
sercem, co nigdy nie może się w niej zepsuć i jaki test tego pilnuje, kto dostarcza treść, którą
widzi klient wypożyczalni. Jedna strona, którą czyta się przed pracą.

## Po co

Agent zaczyna każde zadanie bez pamięci o projekcie. Bez karty pierwsze kilkanaście minut każdej
pracy to ponowne odkrywanie tych samych plików i tych samych pułapek, a to, czego nie odkryje,
psuje po cichu. Karta zamienia to odkrywanie w czytanie.

| Kto | Kiedy czyta kartę |
|---|---|
| Koordynator | pisząc zlecenie: z karty bierze poziom ryzyka, pliki gorące, testy do uruchomienia i dokumenty do aktualizacji ([karta zlecenia](../organizacja-agentow/karta-zlecenia.md)) |
| Wykonawca | przed pierwszą zmianą: granice, niezmienniki, reguły do przeczytania |
| Przeglądający | sprawdzając, czy zmiana nie naruszyła niezmiennika i czy dokumenty obszaru poszły za kodem |
| Opiekun obszaru (`area-steward`) | porównując kartę z kodem: co się rozjechało, który niezmiennik stracił test |

## Lista obszarów

Numery i poziomy ryzyka pochodzą z [progów ryzyka](../organizacja-agentow/progi-ryzyka.md).

| # | Obszar | Poziom | Karta |
|---|---|---|---|
| 1 | Koszyk, zamówienie, płatności | krytyczny | [karta](01-koszyk-zamowienie-platnosci.md) |
| 2 | Dostępność i stany magazynowe | krytyczny | [karta](02-dostepnosc-i-stany.md) |
| 3 | Zamówienia i cykl wypożyczenia | wysoki | [karta](03-zamowienia-i-cykl-wypozyczenia.md) |
| 4 | Katalog i strona produktu | średni | [karta](04-katalog-i-strona-produktu.md) |
| 5 | Formularz produktu i import katalogu | wysoki | [karta](05-formularz-produktu-i-import.md) |
| 6 | CMS: strony, bloki, sekcje, menu | wysoki | [karta](06-cms.md) |
| 7 | Strona główna, szkielet witryny, SEO | średni | [karta](07-strona-glowna-szkielet-seo.md) |
| 8 | Oddziały i godziny | średni | [karta](08-oddzialy-i-godziny.md) |
| 9 | Konto klienta, logowanie, dane osobowe | wysoki | [karta](09-konto-klienta-i-dane-osobowe.md) |
| 10 | Zapytania i formularze | średni | [karta](10-zapytania-i-formularze.md) |
| 11 | Powiadomienia e-mail i SMS | wysoki | [karta](11-powiadomienia.md) |
| 12 | Wizyty i grafik pracowników | średni | [karta](12-wizyty-i-grafik.md) |
| 13 | Ustawienia panelu, użytkownicy, role, audyt | wysoki | [karta](13-ustawienia-uzytkownicy-role-audyt.md) |
| 14 | Wygląd i system projektowy | średni | [karta](14-wyglad-i-system-projektowy.md) |
| 15 | Firmy, platforma, cykl życia firmy | krytyczny | [karta](15-firmy-i-platforma.md) |
| 16 | Analityka | niski | [karta](16-analityka.md) |
| 17 | Infrastruktura i wdrożenia | krytyczny | [karta](17-infrastruktura-i-wdrozenia.md) |

Obszar bez karty nie jest zamknięty dla pracy: zlecenie opisuje wtedy granice i testy samo. Kartę
pisze koordynator albo agent, któremu koordynator zlecił przeczytanie kodu obszaru: z faktów
zebranych w kodzie, nie z pamięci. Zanim karta trafi do repozytorium, sprawdza ją z kodem opiekun
obszaru, czyli ktoś inny niż autor. To, co autor znalazł przy okazji (usterki, rozjechaną
dokumentację, niezmiennik bez testu), trafia do zgłoszeń, nie na kartę.

## Plik gorący ma jedną kartę

[Pliki gorące](../organizacja-agentow/pliki-gorace.md) często leżą na styku obszarów. Każdy ma
przypisany jeden obszar-właściciela (jego karta może jeszcze nie istnieć); karty pozostałych
obszarów wymieniają go jako miejsce styku.

| Plik gorący | Obszar |
|---|---|
| `app/Filament/Resources/ServiceResource.php` | 5 |
| `app/Models/Service.php` | 5 |
| `app/Filament/Support/BuilderBlocks.php` | 6 |
| `resources/views/components/content-blocks/content-grid.blade.php` | 6 |
| `resources/views/services/show.blade.php` | 4 |
| `resources/css/app.css` | 14 |
| `app/Filament/Pages/SystemSettings.php`, `app/Support/Settings/SettingsManager.php` | 13 |
| `resources/views/orders/show.blade.php` | 3 |
| `app/Providers/AppServiceProvider.php`, `docker/nginx/**`, `composer.lock`, `package-lock.json` | 17 |

`lang/**`, `.claude/rules/**` i `app/docs/README.md` przecinają wszystkie obszary i nie mają karty.

Poziom ryzyka zmiany w pliku wspólnym wynika z tego, czego zmiana dotyka, nie z karty-właściciela:
zmiana liczenia dostępności w `app/Models/Service.php` to obszar 2, czyli poziom krytyczny.

## Z czego składa się karta

Każda karta ma te same części, w tej kolejności:

1. **Nagłówek:** numer i nazwa, poziom ryzyka, data stanu karty, dwa zdania o tym, co obszar robi dla wypożyczalni i jej klienta.
2. **Granice:** co należy, oraz tabela sąsiadów z plikami, w których obszary się stykają.
3. **Kluczowe pliki:** ścieżka i rola. Pliki gorące są oznaczone.
4. **Niezmienniki:** co nigdy nie może się zepsuć, skąd to wiadomo, który test tego pilnuje. Niezmiennik bez testu jest wpisany uczciwie jako „brak osobnego testu".
5. **Testy obszaru:** polecenie do skopiowania i informacja, czy zmiana wymaga pełnego zestawu.
6. **Kto dostarcza treść:** dla wszystkiego, co widzi klient: kto to wpisuje, wgrywa albo skąd bierze to system.
7. **Reguły do przeczytania:** pliki z `.claude/rules/` z jednym zdaniem, co z nich wynika dla tego obszaru.
8. **Dokumentacja do aktualizacji przy zmianie:** strony techniczne i biznesowe.
9. **Jak to działa: rzeczy nieoczywiste:** mechanika, której nie widać z nazwy pliku, a która decyduje o poprawności zmiany.

## Czego na karcie nie ma

- **Usterek, braków i pomysłów.** Trafiają do zgłoszeń. Karta opisuje, jak obszar działa i czego pilnować, nie co jest do naprawy. Repozytorium jest publiczne.
- **Słabości bezpieczeństwa.** Nienaprawionej słabości nie zapisuje się w żadnym pliku repozytorium.
- **Historii.** Dlaczego kod wygląda tak, a nie inaczej, mówią reguły i dokumenty decyzji; karta do nich odsyła.
- **Numerów linii.** Starzeją się przy pierwszej zmianie; karta podaje plik i nazwę metody.

## Utrzymanie

- **Zmiana, która czyni kartę nieprawdziwą, poprawia kartę w tym samym PR-ze:** nowy plik kluczowy, nowy niezmiennik, zmiana granicy, nowe źródło treści.
- **Po każdym scaleniu** koordynator zadaje trzy pytania z dokumentu [Jak agenci się uczą](../organizacja-agentow/uczenie-sie.md); odpowiedź „dowiedzieliśmy się czegoś o obszarze" kończy się poprawką karty.
- **Raz w miesiącu** i przed większą pracą opiekun obszaru porównuje kartę z kodem i dokumentacją. Proponuje poprawki karty i zgłoszenia; sam niczego nie zmienia.
- **Data stanu karty** zmienia się przy każdej poprawce treści.
