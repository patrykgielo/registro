# Reset hasła — jedna ścieżka dla klienta, admina i super-admina

Jedna ścieżka dla wszystkich ról (`routes/web.php`: `password.request`, `password.email`,
`password.reset`, `password.update`), pod `ResolveTenant`:

1. `ForgotPasswordController` → broker Laravela → `User::sendPasswordResetNotification()` →
   zdarzenie `PasswordResetRequested`.
2. Listener w `AppServiceProvider` liczy **w żądaniu** link (host tenanta) i nazwę marki, po czym
   wysyła `PasswordResetNotification` (kolejka `emails`) → `EmailService::sendFromTemplate('password-reset')`
   → wiersz w `email_sends`, szablon, supresje, ponawianie.
3. `ResetPasswordController` ustawia hasło. Klienta i pracownika (`staff`) loguje i kieruje przez
   `PostAuthDestination`: `staff` → `/admin` (na hoście tenanta) albo subdomena pierwszej organizacji
   (z domeny głównej); klient → `IntendedDestination`/`CustomerLandingUrl`. **`admin` i `super-admin`
   nie są logowani**: trafiają na ekran logowania (`PostAuthDestination::signInPageFor()`).

Każda prośba wysyła własny link: metadane wiadomości niosą skrót tokenu (`reset_id`), bo równe metadane
`EmailService` bierze za powtórkę i nie wysyła nic.

Pole adresu w formularzu nowego hasła jest `readonly`, nigdy `disabled`: wyłączonego pola przeglądarka nie
wysyła, a wtedy nie da się ustawić hasła. Strażnik: `AdminPasswordResetEntryTest::test_the_form_sends_every_field_the_reset_needs`
(testy wysyłające `POST` wprost tego nie widzą).

## Admin firmy i super-admin: reset NIE loguje

Reset dowodzi kontroli nad **skrzynką**, nie nad kontem. Stock `ResetsPasswords::resetPassword()` kończy się
`guard()->login()`, więc przejęcie skrzynki super-admina = przejęcie całej platformy (token wystarczał, bez znajomości
starego hasła), a od #286 link do resetu jest też na ekranie `/platform/login`.

`ResetPasswordController::resetPassword()` dla ról `super-admin` i `admin` (`mustSignInAgain()`) ustawia hasło, rotuje `remember_token`, wysyła
`PasswordReset` i **nie woła `login()`** (zalogować i wylogować byłoby gorzej: okno + zdarzenia `Login`/`Logout`).
Odsyła na ekran logowania (super-admin: platforma; admin: panel jego firmy) z komunikatem `passwords.reset_sign_in` — jako flash `status` **i** jako
`Filament\Notifications\Notification` (login Filamenta nie renderuje flasha `status`, bez notyfikacji komunikat
byłby ustawiony i niewidoczny). Zdarzenie trafia do `audit_logs` (`password_reset`, `auditable_type=authentication`,
`new_values = {role, signed_in:false}`, bez hasła i tokenu).

Gdy telefon jest ustawiony, samo hasło super-admina niczego nie otwiera: potrzebny jest jeszcze kod (niżej). O nowym haśle
super-admina dowiadują się właściciel konta i operator (`SuperAdminPasswordResetNotification`, szablon
`super-admin-password-reset`; adres operatora: `platform.new_tenant_notification_email`, a gdy pusty,
`account.closure_request_email`). Link resetu dla super-admina prowadzi zawsze pod adres platformy, także gdy
prośba wyszła ze strony firmy. Kolejka nie zna żądania, więc adres IP, czas i linki liczy listener.

Decyzja „czy logować” zapada w `sendResetResponse()` z roli użytkownika odczytanej z żądania (`broker()->getUser()`),
a nie z pola kontrolera: Laravel cache'uje instancję kontrolera na trasie, więc stan z jednego resetu przeżyłby do
następnego w tym samym procesie.

**Stack dedykowany (`TENANT_SLUG` ustawione):** panel platformy tam nie istnieje (`bootstrap/providers.php` go nie
rejestruje), więc super-admin po resecie — nadal bez logowania i z wpisem w `audit_logs` — trafia na login panelu
**admina** (`/admin/login` na hoście tenanta), z tym samym komunikatem. Wersja z #293 wołała `getLoginUrl()` na `null`
i kończyła się 500 po zmianie hasła. Test: `SuperAdminPasswordResetPinnedStackTest`. Ścieżka stacku współdzielonego
bez zmian.

Jedyna ścieżka resetu to `password.*` (Filament `->passwordReset()` jest wyłączony, patrz niżej), więc nie ma drugiej
do pilnowania.

## Kod z telefonu dla super-admina

Kroki dla logującego się: `app/docs/deployment/logowanie-do-platformy.md`.

Wbudowane 2FA Filamenta pyta o kod **tylko na ekranie logowania swojego panelu**, a jego middleware sprawdza
wyłącznie, czy kod jest skonfigurowany. Wejście przez `/login`, `/admin/login` albo ciasteczko „zapamiętaj mnie"
dawałoby sesję bez pytania. Dlatego sesja pamięta, że kod został podany:

| Element | Rola |
|---|---|
| `App\Support\Auth\SecondFactor` | czy konto musi podać kod i czy ta sesja go podała. Znacznik zależy od konta i od sekretu, więc zmiana telefonu go unieważnia |
| `App\Http\Middleware\RequireSecondFactor` | oba panele, także `POST /livewire/update` (middleware trwałe) |
| `App\Filament\Auth\SecondFactorChallenge` | `/platform/second-factor`, `/admin/second-factor`: pyta otwartą sesję |
| `App\Filament\Platform\Auth\Login` | logowanie platformy; po sprawdzeniu kodu stawia znacznik |
| `App\Support\Auth\PlatformAppAuthentication` | dostawca Filamenta: okno jednej minuty w obie strony i **jedno pole naraz**. Filament sprawdza kod i kod odzyskiwania razem, więc po błędnym kodzie dobry kod odzyskiwania był odrzucany i zużywany |
| `App\Support\Auth\SecondFactorLimiter` | 5 prób na 15 minut na konto, wspólne dla obu ekranów. Liczy przed sprawdzeniem kodu. Licznik leży w pamięci podręcznej, dlatego na stacku współdzielonym czyści ją z panelu tylko `super-admin` (`CacheClearWidget`) |
| `App\Filament\Platform\Auth\SetUpSecondFactor` | strona ustawienia telefonu z własnymi tekstami |

Reset hasła `admin` i `super-admin` kończy też sesję przeglądarki, w której go zrobiono; pozostałe kończy
`AuthenticateSession`.

Poza panelami o to samo pytają: Horizon, pobranie eksportu firmy i protokoły zamówień. **Nowe miejsce, które daje
coś roli `super-admin` poza panelem, musi zawołać `SecondFactor::isSatisfiedFor($user)`.**

Stack dedykowany: `isRequiredFor()` zwraca `false`, nic się tam nie zmienia. Zdarzenia w `audit_logs`:
`second_factor_enabled`, `_disabled`, `_failed`, `_reset`, `_recovery_used`.

Nowych kodów odzyskiwania nie wydaje osobny przycisk: Filament robi to za samo hasło. Nowy komplet daje
wyłączenie (hasło i kod) i ponowne ustawienie. Ominięcie strony przerwy technicznej nie wymaga kodu. Testy: `SuperAdminSecondFactorTest`,
`SuperAdminPasswordResetMailTest`; w testach wchodzących do panelu jako super-admin użyj
`Tests\Support\PassesSecondFactor`.

## Wejście z paneli (ClickUp 86cbb28m7, 2026-10-04)

Przepływ istniał, brakowało **wejścia**: `AdminPanelProvider` / `PlatformPanelProvider` wołają `->login()`
bez linku. Teraz oba rejestrują `renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER, …)`
(Filament v4: `Filament\View\PanelsRenderHook`, renderowany przez `Login::content()`), który wstawia
`resources/views/filament/auth/forgot-password-link.blade.php` — link `route('password.request')` z kluczem
`account.login.forgot` (ten sam, co na loginie klienta).

- **Host:** `route()` liczy się przy renderze strony. Panel admina ma `ResolveTenant` w middleware
  (`URL::forceRootUrl` na hosta tenanta), więc link idzie na `demo.domena/password/reset`, nie na root.
  Panel platformy działa na domenie głównej i tam zostaje.
- **Panel klienta:** brak — klient loguje się przez `/login` (`auth/login.blade.php`), który ma ten link od zawsze.

### Dlaczego NIE `->passwordReset()` Filamenta

`RequestPasswordReset` tworzy własne `Filament\Auth\Notifications\ResetPassword` bezpośrednio
(`app(ResetPasswordNotification::class, …)`), z pominięciem `User::sendPasswordResetNotification()`.
Skutek: mail poza `EmailService` (brak `email_sends`, supresji, ponawiania), poza szablonem
`password-reset` edytowalnym przez tenanta, poza brandingiem i naszymi tłumaczeniami — dokładnie to,
co `PasswordResetEmailTest` zamyka od 2026-08. Link do istniejącego przepływu jest mniejszą zmianą.

## Odpowiedź jest zawsze taka sama (wyliczanie kont)

`POST /password/email` odpowiada **identycznie** dla istniejącego adresu, nieistniejącego i „throttled"
(`ForgotPasswordController` nadpisuje `sendResetLinkResponse` i `sendResetLinkFailedResponse`): ten sam
kod HTTP (302 / 200 dla JSON), ten sam klucz sesji `status` = `passwords.link_requested` („Jeśli konto o tym
adresie istnieje, wysłaliśmy na nie link…" / „If an account exists for that address, we have emailed…"),
brak błędów walidacji. Stock `laravel/ui` rozróżniał te trzy przypadki; `users.email` jest globalnie unikalny
i `User` nie ma zakresu tenanta, więc z dowolnego hosta (a teraz także z `/admin/login` i `/platform/login`,
które tu linkują) dało się sprawdzić istnienie **dowolnego** konta, w tym admina i super-admina. „Throttled"
też jest złożone w jedną odpowiedź: cooldown brokera (60 s na konto) odpala tylko dla adresu, który istnieje,
więc drugie żądanie zdradziłoby konto. Limit per IP na trasie (`throttle:3,1,password-email`) bez zmian.

- **Koszt UX (świadomy):** kto pomyli się w adresie, dostaje „jeśli konto istnieje…" zamiast „nie ma takiego
  użytkownika".
- **Pozostałość:** mail jest wysyłany synchronicznie w żądaniu, więc dla istniejącego adresu odpowiedź trwa
  wyraźnie dłużej niż dla nieznanego — różnica czasowa zostaje. Zamknięcie jej wymaga kolejkowania wysyłki
  (lub stałego opóźnienia) i jest poza zakresem tej zmiany.

## Testy

`tests/Feature/Auth/AdminPasswordResetEntryTest.php` — prawdziwy `ResolveTenant`, prawdziwe hosty:
link na loginie admina (host tenanta) i platformy (root), pełny przebieg admina (login → formularz → mail
w `email_sends` → tokenizowany URL → nowe hasło → `/admin/login`, bez sesji) i super-admina (→ `/platform/login`, bez sesji).
Brak wyliczania kont: `PasswordResetEnumerationTest` (istniejący, powtórzony = throttled i nieznany dają ten sam
status, `Location`, klucz sesji i brak błędów; wariant JSON; wysyłka tylko do realnych kont).
Link w mailu: `PasswordResetEmailTest`; miejsce docelowe: `PasswordResetRedirectTest`.
Super-admin i admin bez logowania, audyt, klient i `staff` bez zmian: `SuperAdminPasswordResetTest`.

Znane, zastane: własna wersja szablonu `password-reset` tenanta nie obowiązuje wysyłkom z kolejki
(`EmailTemplate::resolveActive()` czyta tenanta z otoczenia) — patrz `.claude/rules/auth-redirects.md`.
