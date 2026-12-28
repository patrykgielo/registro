# Poprawki po teście `v0.13.0-rc43` na UAT

**Status:** ✅ na UAT od `v0.13.0-rc44` (2026-12-28), PR [#350](https://github.com/patrykgielo/registro/pull/350).

Cztery usterki znalezione w teście na żywo po wdrożeniu faz 0-5
([notatka wydania](../../../../docs/releases/2026-12-27-oferta-na-stronie.md)). Jedna paczka, jeden PR.

## 1. Niewidoczne przyciski: strony hasła i profil klienta

**Przyczyna:** klasy `*-primary-*` w widokach strony. W stylach strony nie ma takiej skali, więc Tailwind nie generuje
klasy i zostaje biały napis bez tła. Mechanizm i wcześniejsza decyzja (mapować na tokeny marki, **nie** dodawać skali
`primary`): [`tenant-branding.md`](../tenant-branding.md), „Sixth pass".

**Zakres:** `x-ios.button` (wszystkie warianty) i `resources/views/profile/**` — jedyne miejsca, które klient wypożyczalni
dziś widzi. Kreator rezerwacji i stare bloki CMS zostają na osobne zadanie.

**Mapowanie:**

| Było | Jest |
|---|---|
| tło przycisku z białym napisem (`bg-primary-500/600`, `hover:bg-primary-700`) | `--brand-fill` z napisem `--brand-on-fill` (kontrast ≥ 4,5:1 dla każdego koloru marki, `BrandContrast`) |
| kolorowy tekst i linki (`text-primary-600/700`) | `--brand-ink` |
| delikatne tło (`bg-primary-50/100`) | `bg-brand-subtle` |
| obwódka i ramka fokusu (`ring-`, `border-primary-*`) | `brand` |

Zmienne `--brand-*` wypisuje `layouts/app.blade.php`. Strony hasła mają własny layout (`x-ios.auth-card`) bez nich, więc każde
użycie ma wartość zapasową, np. `bg-(--brand-fill,var(--color-brand))`.

## 2. Strona produktu na telefonie: cena przed „Podobnymi produktami"

Siatka ma trzy części w kolejności DOM: **zdjęcie z nazwą i opisem → cennik z kalendarzem → treść, parametry, podobne
produkty**. Na telefonie idą jedna pod drugą. Od `lg` cennik stoi w prawej kolumnie na wysokości obu lewych części
(`row-span`), a wiersze to `auto 1fr`, żeby wysoki cennik nie rozsuwał lewej kolumny. Kolejność DOM = kolejność na ekranie
telefonu, bez `order-*`, więc klawiatura i czytnik idą tak samo.

Ścieżka nad produktem zawija się na wąskim ekranie; strona nie przewija się w bok przy 360 px.

## 3. Kaucja w koszyku

Koszyk pokazuje „Kaucja zwrotna (przy odbiorze)" tak jak kasa. Kwotę liczy **jedna** metoda, używana w koszyku, w kasie
i przy zapisie zamówienia. Kaucja nie wchodzi do „Razem"; przy sumie 0 linia się nie pojawia.

## 4. Linki prawne w stopce

Właściciel wskazuje w **Ustawienia systemowe → CMS** stronę z polityką prywatności i stronę z regulaminem. Link pojawia się w stopce
tylko wtedy, gdy strona jest wskazana, należy do tej firmy i jest opublikowana (te same bramki co `LinkResolver`). Bez
wskazania linku nie ma — nigdy `href="#"`.

Ta sama reguła („strona tej firmy") obowiązuje od teraz przy zapisie strony głównej (`cms.homepage_page_id`).

„Potrzebujesz pomocy?" w kreatorze rezerwacji: dzwoni pod numer firmy, a bez numeru się nie pokazuje.
