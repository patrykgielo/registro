# Logowanie do panelu platformy

Panel platformy (`/platform`) otwiera tylko `super-admin`, pod głównym adresem platformy, hasłem
i kodem z telefonu. Ta strona jest dla osoby, która się loguje. Jak to działa w kodzie:
`app/docs/features/password-reset-flow.md` i `app/docs/architecture/panel-isolation.md`.

## Przed wydaniem

1. Zainstaluj na telefonie aplikację z kodami, np. Google Authenticator.
2. Sprawdź, że hasło do panelu działa i że masz dostęp do skrzynki, na którą przychodzi reset hasła.
3. W **Ustawieniach platformy** sprawdź adres operatora. Tam przychodzi wiadomość, gdy ktoś ustawi
   nowe hasło do konta `super-admin`. Wartość po instalacji jest przykładowa i trzeba wpisać swoją.
4. Na serwerze `APP_DOMAIN` i `APP_URL` muszą wskazywać główny adres platformy. Panel odpowiada
   tylko pod `APP_DOMAIN`.

## Od razu po wydaniu: pierwsze logowanie

To część wydania: zrób to od razu, zanim zajmiesz się czymś innym.

1. Wejdź na `https://<główny adres>/platform` i zaloguj się hasłem.
2. Na stronie **Włącz logowanie dwuetapowe** wybierz **Skonfiguruj** i zeskanuj obrazek aplikacją na telefonie.
3. Wpisz sześć cyfr z telefonu i swoje hasło.
4. Zapisz osiem kodów odzyskiwania. Strona pokazuje je raz. Trzymaj je poza telefonem, na przykład
   wydrukowane. Każdy działa raz.
5. Wybierz **Włącz aplikację uwierzytelniającą**, a potem **Kontynuuj**.

Od tej chwili każde nowe logowanie to hasło i kod. To samo konto poproszone jest o kod także
w panelu `/admin` na stronie firmy.

## Gdy coś pójdzie nie tak

| Sytuacja | Co zrobić |
|---|---|
| Nie mam telefonu przy sobie albo go zgubiłem | Na ekranie z kodem wybierz **Użyj kodu odzyskiwania** i wpisz jeden z ośmiu |
| Mam nowy telefon albo kończą się kody odzyskiwania | Menu konta → **Logowanie dwuetapowe** → **Wyłącz**, potem od razu **Skonfiguruj**. Przy wyłączaniu podajesz hasło i kod z telefonu, a bez starego telefonu kod odzyskiwania. Dostajesz nowy komplet ośmiu kodów, stare przestają działać |
| Pięć błędnych kodów | Odczekaj 15 minut |
| Dobry kod jest odrzucany | Włącz w telefonie automatyczne ustawianie czasu |
| Nie mam telefonu ani kodów | Polecenie na serwerze, niżej |

Polecenie usuwa telefon i kody odzyskiwania wskazanego konta. Hasło zostaje. Jeśli hasło mógł poznać
ktoś inny, najpierw ustaw nowe (reset hasła), dopiero potem uruchom polecenie. Następne logowanie
zaczyna ustawianie od początku, więc zrób je od razu. Użycie trafia do dziennika.

```bash
docker compose exec app php artisan registro:reset-second-factor <adres e-mail konta>
```

## Po resecie hasła

Reset nikogo nie loguje, także przeglądarki, w której ustawiasz hasło. Link z wiadomości prowadzi pod główny adres, a po ustawieniu hasła trzeba
się zalogować nowym hasłem i kodem. Wiadomość o zmianie dostaje właściciel konta i operator.

Jeśli przyszła, a to nie Ty zmieniałeś hasło: zmień hasło do skrzynki, ustaw nowe hasło do panelu
i nikomu nie podawaj kodów.
