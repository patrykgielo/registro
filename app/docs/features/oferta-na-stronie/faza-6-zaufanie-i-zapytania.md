# Faza 6 — Zaufanie i zapytania

**Status:** 🔵 zaplanowana.

## Cel biznesowy

Benchmark 207 stron wypożyczalni: telefon i godziny w nagłówku są w PL standardem, FAQ i opinie
są wśród 12 elementów konwersji, a formularz zapytania z obietnicą czasu odpowiedzi to norma
u liderów. Registro wygrywa dostępnością online, ale przegrywa na zaufaniu.

## Stan dziś (zmierzony)
Brak encji FAQ i bloku FAQ; brak paska kontaktu; zapytanie z produktu (`/uslugi/{slug}/zapytaj`,
`routes/web.php:137`) wysyłane tylko mailem, bez rekordu w panelu; karta oddziału w siatce
pokazuje dane, które oddział ma uzupełnione (lokalnie `firma`: brak adresu, telefonu, godzin);
brak modelu opinii (pola ocen ręczne — wyłączone z widoku w Fazie 0.5).

## Zakres
- **6.1 FAQ:** model `Faq` (pytanie, odpowiedź, zakres: ogólne/kategoria/produkt, kolejność,
  aktywne); blok „FAQ" (akordeon, wybór zakresu); sekcja FAQ na stronie kategorii i produktu;
  JSON-LD `FAQPage` tylko dla widocznych pytań.
- **6.2 Pasek kontaktu:** telefon, godziny dziś („czynne do 17:00") z oddziału głównego lub
  wybranego; na mobile przyklejony przycisk „Zadzwoń / Zapytaj"; ustawienia w panelu (włącz,
  pozycja). Sygnał danych: oddział bez telefonu/godzin → komunikat w panelu.
- **6.3 Rejestr zapytań:** model `Inquiry` (produkt opcjonalnie, dane kontaktowe, treść, status
  nowe/w toku/zamknięte, czas pierwszej odpowiedzi), zasób w panelu, powiadomienie jak dziś,
  retencja danych zgodna z RODO; blok „Zapytaj o sprzęt"; limit szybkości i antyspam
  (honeypot) jak w istniejących formularzach.
- **6.4 Blok oddziałów:** adres, godziny, telefon, mapa (istniejący picker mapy z Lokalizacji,
  Faza 1), link „Wyznacz trasę".
- **6.5 Opinie:** (a) import opinii Google (Places API — koszt i limity do zbadania) albo
  (b) własne opinie po zakończonym wynajmie (zaproszenie mailem, weryfikacja zamówienia,
  moderacja). Ocena na karcie i `aggregateRating` w JSON-LD wyłącznie z tych danych.

## Testy (minimum)
FAQPage zawiera tylko aktywne pytania; zapytanie tworzy rekord i wysyła mail; antyspam;
izolacja tenanta; opinia bez zakończonego zamówienia odrzucona.

## Poza zakresem
Czat na żywo, integracja z CRM.
