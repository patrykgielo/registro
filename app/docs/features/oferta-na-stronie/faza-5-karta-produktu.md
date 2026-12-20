# Faza 5 — Karta produktu w siatkach: analiza UI i przeprojektowanie

**Status:** 🔵 zaplanowana (dalszy etap, decyzja właściciela 2026-12-20).

## Cel biznesowy

Obecna karta (`resources/views/components/ios/service-card.blade.php`) jest nieczytelna:
zdjęcie tylko jako przyciemnione tło, na pierwszym planie ogólna ikona, dużo danych, brak `<img>`
z ALT (zdjęcie niewidoczne dla Google). Właściciel: „do przerobienia na coś nowoczesnego albo
do wyrzucenia". Karta ma się dać ocenić w sekundę.

## Zakres
- **5.1 Analiza UI** (`web-research-specialist` → `frontend-ui-architect`): benchmark kart
  z `astro-figma-prototype/design/claude/rental-web/` (17-offer-sections), wzorce e-commerce,
  hierarchia informacji: zdjęcie → nazwa → cena (doba / od) → 2–3 kluczowe parametry
  (`metadata.specs` z `highlight`) → dostępność → CTA. Wynik: makieta + decyzja „nowa karta
  vs usunięcie" przed kodem.
- **5.2 Komponent** `x-product-card` (nowy) z wariantami: siatka, rząd, kompakt (koszyk,
  rekomendacje); `<img>` z `alt`, `loading="lazy"`, `srcset`; odznaki „Nowość" (z Fazy 1),
  „Promocja" (z Fazy 1/8), „Polecane"; stan dostępności z `availableQuantity` (dziś siatka
  CMS go nie przekazuje — zbiorcze pobranie przez `RentalAvailabilityService::availabilityForServices()`).
- **5.3 Migracja** wszystkich miejsc użycia `x-ios.service-card` (siatka CMS, `/uslugi`,
  `/wypozyczalnia`, podobne, rekomendacje); stary komponent usunięty.
- **5.4 Dostępność i jakość:** WCAG 2.2 AA (kontrast, focus, cała karta jako jeden link bez
  zagnieżdżonych linków), CLS przez stałe proporcje zdjęcia, test wizualny na mobile.

## Testy (minimum)
Render z ALT i ceną dla obu typów; produkt bez zdjęcia — placeholder z ALT nazwy; „na zapytanie";
brak zagnieżdżonych `<a>`; snapshot HTML kluczowych wariantów.

## Poza zakresem
Strona szczegółu produktu (osobny projekt).
