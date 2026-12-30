# Pliki gorące

Plik gorący to taki, który zmienia się w wielu zadaniach naraz. Gdy dwie prace ruszają go
równolegle, jedna nadpisuje drugą albo scalenie kończy się konfliktem w środku dużego pliku.

## Zasada

**Plik gorący ma jednego właściciela naraz.** Zlecenie wymienia w punkcie 4
[karty](karta-zlecenia.md), które pliki gorące wolno zmienić. Wykonawca, który musi zmienić inny
plik z tej listy, zatrzymuje się i zgłasza to w punkcie 6 raportu.

Bieżący przydział (kto teraz trzyma który plik) jest stanem chwilowym. Prowadzi go koordynator
poza repozytorium.

## Lista startowa

| Plik | Dlaczego gorący |
|---|---|
| `app/Filament/Resources/ServiceResource.php` | formularz produktu: każda zmiana produktu w panelu |
| `app/Filament/Support/BuilderBlocks.php` | każdy nowy lub zmieniany blok strony |
| `app/Filament/Pages/SystemSettings.php` | ustawienia firmy i platformy |
| `app/Models/Service.php` | produkt: ceny, dostępność, katalog |
| `app/Support/Settings/SettingsManager.php` | odczyt ustawień: wiadomości, poczta, wygląd |
| `app/Providers/AppServiceProvider.php` | limity, poczta, rejestracje usług |
| `resources/views/services/show.blade.php` | strona produktu |
| `resources/views/orders/show.blade.php` | strona zamówienia |
| `resources/views/components/content-blocks/content-grid.blade.php` | siatka treści: produkty, promocje, aktualności |
| `resources/css/app.css` | wspólne style; tu trafiają też klasy budowane w PHP (`@source inline()`), więc zlecenia interfejsu często muszą go wymienić |
| `docker/nginx/**` | konfiguracja serwera dla wszystkich firm |
| `composer.lock`, `package-lock.json` | każda aktualizacja pakietów |
| `lang/pl/**`, `lang/en/**` | dopisywanie kluczy jest bezpieczne; **zmiana istniejącego klucza** wymaga właściciela pliku |
| `.claude/rules/**`, `app/docs/README.md` | dopisanie nowej sekcji albo wpisu jest bezpieczne; **zmiana istniejącej treści** wymaga właściciela pliku |

## Utrzymanie listy

Listę odświeża koordynator po pomiarze: pliki najczęściej zmieniane w scalonych PR-ach
z ostatnich tygodni. Plik, który przestał się zmieniać, schodzi z listy. Plik, na którym doszło
do konfliktu albo nadpisania, wchodzi na nią od razu.

## Prace, które wykluczają się w całości

Niektóre zmiany dotykają tak wielu plików, że nic innego nie powinno iść równolegle w tym samym
miejscu:

- aktualizacja głównej wersji panelu administracyjnego: w tym czasie nikt inny nie zmienia `app/Filament/**`;
- zmiana formatu cen i dat we wszystkich widokach: na końcu, gdy nic innego nie jest otwarte;
- usuwanie całych modułów: nie równolegle z pracą nad formularzem produktu.
