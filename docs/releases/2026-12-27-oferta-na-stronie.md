# Oferta na stronie — fazy 0-5

**Data:** 2026-12-27
**Zakres:** PR [#323](https://github.com/patrykgielo/registro/pull/323),
[#324](https://github.com/patrykgielo/registro/pull/324),
[#327](https://github.com/patrykgielo/registro/pull/327),
[#334](https://github.com/patrykgielo/registro/pull/334),
[#336](https://github.com/patrykgielo/registro/pull/336)–[#345](https://github.com/patrykgielo/registro/pull/345)

## Gdzie ten kod jest

| Środowisko | Stan |
|---|---|
| `develop` | **tak** |
| `staging` | **tak** — pierwszy tag z tą pracą: `v0.13.0-rc43` (2026-12-27) |
| UAT (`registrolabs.com`) | **tak** — od `v0.13.0-rc43` |
| Produkcja | maszyna PreProd niekupiona |

---

## Co to zmienia dla właściciela wypożyczalni

- **Sekcje układają się same.** Sekcja z produktami może pokazywać sprzęt według reguły:
  kategoria, przedział cen, nowości, najczęściej wynajmowane, w promocji.
- **Link wybiera się z listy.** Pole podpowiada strony, kategorie i produkty; po zmianie adresu
  strony link nadal prowadzi w dobre miejsce.
- **Menu ma własny ekran** (Treść → Menu): nagłówek i stopka, dwa poziomy, podgląd przed zapisem.
- **Kategorie mają własną treść:** zdjęcie, opis nad listą, tekst pod listą i pola dla wyszukiwarek.
- **Strona buduje się z biblioteki sekcji** z miniaturami, w tym kafle kategorii w trzech układach
  i produkty w zakładkach.
- **Kafelek produktu ma cztery style:** Miękki, Techniczny, Katalogowy, Budowlany.

## Co zobaczy klient

- Strona wypożyczalni zaczyna się od kategorii, z wyszukiwarką w całym katalogu.
- Kategoria ma sortowanie i filtr „Dostępne dziś”.
- Adres produktu zawiera kategorię: `/wypozyczalnia/{kategoria}/{produkt}`.

---

## Co może zaskoczyć

**Kafelki są projektowane pod zdjęcia.** Bez zdjęcia widać szare pole z ikoną. Zacznij od zdjęć
kategorii i kilku najważniejszych produktów.

**Stare adresy `/uslugi/{produkt}` dla sprzętu z wypożyczalni nie działają.** Nie ma przekierowań
(decyzja właściciela produktu z 2026-12-22). Linki rozesłane wcześniej trzeba wysłać na nowo.

**Otwarte karty panelu trzeba odświeżyć po wdrożeniu.** Formularz wczytany przed wdrożeniem
pochodzi z poprzedniej wersji.

**Pozycja menu prowadząca do dawnej strony „Wypożyczalnia” działa dalej,** ale lepiej wskazać
w niej katalog wypożyczalni. Pustą stronę można potem usunąć.

---

## Czego to jeszcze NIE robi

- Nie ma pytań i odpowiedzi, paska kontaktu, rejestru zapytań ani opinii (faza 6).
- Nie podpowiada produktów na podstawie historii klienta (faza 7).
- Promocja oznacza produkt, ale **nie zmienia jego ceny** (faza 8).

---

## Kroki operatora

1. `php artisan migrate` — robi to skrypt wdrożenia. Dziewięć migracji w `v0.13.0-rc43`.
2. `php artisan products:detect-cutouts` — raz, rozpoznaje zdjęcia na białym tle.
3. `php artisan cms:relativize-links --tenant=<slug>` — raport linków wpisanych z pełnym adresem.
   Zapis dopiero z `--apply`, po przejrzeniu raportu.

## Weryfikacja na UAT (2026-12-27)

- Testy we wdrożeniu: 3386 przeszło, 13 pominiętych.
- 31 publicznych adresów bez błędu serwera; wyszukiwarka, sortowanie i widok telefonu sprawdzone
  w przeglądarce.
- Panel: zapis produktu, podgląd menu i biblioteka sekcji sprawdzone ręcznie.
- Koszyk i kasa: cena po progu dni liczona poprawnie. **Zamówienia nie złożono**, więc e-maile
  po zamówieniu nie były sprawdzane w tej wersji.

## Dokumentacja

- Techniczna: [`app/docs/features/oferta-na-stronie/`](../../app/docs/features/oferta-na-stronie/README.md)
- Biznesowa: [`docs/business/oferta-na-stronie.md`](../business/oferta-na-stronie.md)
