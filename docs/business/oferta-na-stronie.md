# Oferta na stronie — prezentacja produktów, treści i promocji

> **Status: fazy 0–1 WDROŻONE w kodzie (trafią na środowiska z najbliższym wydaniem), fazy 2–8 PLANOWANE.** Ten dokument opisuje, jak właściciel firmy będzie budował
> stronę sprzedającą ofertę: sekcje produktów składane z reguł, linki wybierane z listy, kafle
> kategorii, zaufanie, rekomendacje i promocje z ceną. Każda sekcja ma własny status.
> Plan techniczny i kolejność wdrożenia: [`app/docs/features/oferta-na-stronie/`](../../app/docs/features/oferta-na-stronie/README.md).

**Dla właścicieli:** strona główna ma sprzedawać sama. Zamiast co tydzień ręcznie wybierać,
które produkty pokazać, ustawiasz regułę — „nowości z ostatniego miesiąca", „sprzęt ogrodowy
do 150 zł za dobę", „wszystko w promocji wiosennej" — a sekcja odświeża się sama, gdy dodajesz
produkty, kończysz promocję albo klienci zaczynają coś częściej wynajmować.

## Jak dziś budujesz stronę główną

Stronę główną składasz w panelu: **Strony → strona główna → bloki**. Do dyspozycji są m.in.
Hero, Lista funkcji (przewagi, „Jak to działa"), Siatka treści (produkty, oddziały, wpisy,
promocje), CTA Banner. W siatce produktów wskazujesz konkretne produkty z listy.

W trybie „Ręcznie" po dodaniu nowego produktu dopisz go do siatki, jeśli ma się pojawić na stronie
głównej. Tryb „Automatycznie" (niżej) zdejmuje z Ciebie ten krok.

W przyciskach (Hero, CTA, CTA Banner) wpisujesz ścieżkę w obrębie strony, np. `/wypozyczalnia`,
albo pełny adres zewnętrzny. Ścieżka działa tak samo na stronie testowej i produkcyjnej.
Na kartach produktów wyróżniasz wybrane pozycje przełącznikiem **„Polecane"** w produkcie
(SEO i konwersja → Wyróżnienie na liście).

## 1. Sekcje algorytmiczne — produkty dobierane regułą

> **Status: WDROŻONE (Faza 1)** — dostępne z najbliższym wydaniem.

W bloku **Siatka treści** (typ treści: Produkty) wybierasz **Sposób wyboru → „Automatycznie — według kryteriów"** i ustawiasz:

| Reguła | Przykład | Skąd system bierze dane |
|---|---|---|
| Kategorie | Ogród, Zagęszczarki | kategoria przypisana w produkcie |
| Przedział ceny | 50–150 zł / doba | cena dobowa (wypożyczalnia) lub cena „od" (usługa) |
| Tylko nowości | dodane w ostatnich 30 dniach | data dodania produktu |
| Tylko w promocji | produkty przypisane do trwającej promocji | lista produktów w promocji |
| Tylko polecane | Twój wybór „Polecane" w produkcie | przełącznik w produkcie |
| Tylko dostępne | ze stanem większym od zera | stan magazynowy oddziałów |
| Kolejność | najnowsze, najtańsze, najdroższe, najczęściej wynajmowane, Twoja kolejność | jak wyżej + zamówienia z ostatnich 90 dni |
| Liczba produktów | 4, 8, 12 | — |

**Podpowiedzi o danych.** Pod regułą panel pokazuje, ile produktów do niej pasuje, i mówi wprost,
czego brakuje, żeby sekcja się zapełniła — np. „Żaden produkt nie został dodany w ostatnich
30 dniach", „Brak trwających promocji z przypisanymi produktami — przypisz produkty w Promocje",
„Brak zamówień z ostatnich 90 dni — kolejność »najczęściej wynajmowane« użyje Twojej kolejności".
Sekcja, do której nic nie pasuje, nie pojawia się na stronie — klient nie zobaczy pustej ramki.

**Promocja zyskuje listę produktów.** W **Promocje** przypisujesz produkty objęte promocją.
Od tego momentu reguła „Tylko w promocji" pokazuje je, dopóki promocja trwa — po dacie końca
same znikają z sekcji. Rabat i cena przekreślona to Faza 8.

## 2. Linki wybierane z listy i katalog w menu

> **Status: GOTOWE DO WDROŻENIA (Faza 2).**

W przycisku (Hero, CTA, CTA Banner) i w linku „Zobacz wszystkie” zaczynasz pisać w polu
**„Znajdź w serwisie”** — „Wyp…”, „Zagęsz…” — a panel podpowiada
pasujące strony, katalog, kategorie, produkty i promocje. Wybierasz z listy, adres wpisuje się sam
i nie zależy od domeny. Gdy zmienisz adres strony albo produktu, link prowadzi pod nowy adres bez
poprawiania przycisku. Do strony spoza serwisu, numeru telefonu albo adresu e-mail użyj
**„Wpisz własny adres”**.

Jeśli wskazana strona, produkt albo promocja zostanie wyłączona lub usunięta, przycisk znika ze
strony, a w panelu przy tym polu pojawia się ostrzeżenie z powodem — klient nigdy nie trafi na
pustą stronę.

Menu nagłówka i stopki budujesz w **Treść → Menu**: dodajesz pozycję, wpisujesz etykietę,
wybierasz cel tym samym polem z podpowiedziami (katalog, kategoria, produkt, promocja, strona albo
adres zewnętrzny), miejsce (nagłówek, stopka albo oba) i kolejność. Strony z zaznaczonym „Pokaż
w menu” zostają w menu jak dotąd; lista „Menu” pokazuje podgląd całości.

## 3. Nazewnictwo dopasowane do branży

> **Status: PLANOWANE (Faza 3).**

W wypożyczalni wszędzie, gdzie mowa o ofercie, widzisz **„Produkty"**, w firmie usługowej —
**„Usługi"**, w firmie łączącej oba modele — nazwę obejmującą oba. Dotyczy panelu, wyboru typu
treści w blokach i tego, co widzi klient: okruszków nawigacji i adresów stron produktów.

## 4. Kategorie jako wizytówka oferty

> **Status: PLANOWANE (Faza 4).**

Kategoria dostaje zdjęcie, opis i pola SEO. Nowy blok **„Kategorie"** pokazuje kafle ze zdjęciem,
nazwą i ceną „od X zł / dobę" liczoną z najtańszego produktu. Blok **„Rzędy kategorii"** stawia
kilka kategorii jedna pod drugą, każdą z rzędem produktów. Strona kategorii dostaje wyszukiwarkę,
filtr dostępności i sortowanie po cenie.

## 5. Nowa karta produktu w sekcjach

> **Status: PLANOWANE (Faza 5).**

Karta produktu w siatkach zostanie zaprojektowana od nowa: zdjęcie produktu na pierwszym planie,
nazwa, cena i najwyżej kilka kluczowych parametrów, odznaki „Nowość" i „Promocja". Mniej danych,
więcej czytelności — kartę ma się dać ocenić w sekundę.

## 6. Zaufanie i zapytania

> **Status: PLANOWANE (Faza 6).**

- **Blok FAQ** — pytania ogólne oraz przypięte do kategorii lub produktu (kaucja, dokumenty,
  transport); Google widzi je jako FAQ.
- **Pasek kontaktu** — telefon i godziny z danych oddziału w nagłówku; na telefonie przyklejony
  przycisk „Zadzwoń / Zapytaj".
- **Zapytania w panelu** — każde zapytanie z formularza jako zgłoszenie ze statusem i czasem
  odpowiedzi; blok „Zapytaj o sprzęt" do postawienia na dowolnej stronie.
- **Blok oddziałów** — adres, godziny, telefon i mapa. Uzupełnij te dane w **Oddziały**, żeby
  karta oddziału na stronie je pokazała.
- **Opinie** — wyłącznie prawdziwe: z Google albo od klientów po zakończonym wynajmie. Ocena na
  karcie produktu pochodzi tylko z tych danych.

## 7. Rekomendacje — „to się przyda razem"

> **Status: PLANOWANE (Faza 7).** Dwa uzupełniające się źródła.

1. **Powiązane produkty ustawiane przez Ciebie.** W produkcie wskazujesz, co wynajmuje się razem
   (zagęszczarka → płyta wibracyjna, paliwo, rękawice). Klient widzi je na stronie produktu i w
   koszyku jako „Przyda się też".
2. **Podpowiedzi z historii zalogowanego klienta.** Jeśli klient wynajmował u Ciebie np. wiosną
   wertykulator, system podpowie mu sprzęt z kategorii, które inni klienci zamawiają razem z nim
   (walec ogrodowy, glebogryzarka) — i to, co sam zamawiał w podobnym okresie.

Gdy żadne źródło nie ma danych, strona produktu pokazuje podobne produkty z tej samej kategorii.

## 8. Promocje z ceną i kody rabatowe

> **Status: PLANOWANE (Faza 8).**

Promocja staje się mechanizmem cenowym: rabat procentowy lub kwotowy, okres, wybrane produkty
lub kategorie, cena przekreślona na karcie i w koszyku. Przy obniżce strona pokaże najniższą cenę
z 30 dni przed obniżką (wymóg dyrektywy Omnibus). Do tego kody rabatowe w koszyku, przykładowy
koszt wynajmu na stronie produktu („3 dni = X zł + kaucja Y zł"), strony zbiorcze promocji i
aktualności oraz newsletter.

## Kolejność wdrożenia

| Faza | Co dostajesz |
|---|---|
| 0 | Poprawki prezentacji: układ kolumn, podobne produkty z tej samej kategorii, linki względne w przyciskach, mapa strony z katalogiem, uczciwe oznaczenia na kartach |
| 1 | Sekcje algorytmiczne + produkty w promocjach + podpowiedzi o danych |
| 2 | Linki z autosugestią, pozycje menu typu link |
| 3 | Nazewnictwo per branża |
| 4 | Kategorie ze zdjęciem i SEO, kafle i rzędy kategorii |
| 5 | Nowa karta produktu |
| 6 | FAQ, pasek kontaktu, zapytania w panelu, oddziały, opinie |
| 7 | Rekomendacje: ręczne powiązania i historia klienta |
| 8 | Promocje z ceną, kody rabatowe, przykładowy koszt |
