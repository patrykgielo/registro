# Obszar 9: Konto klienta, logowanie, dane osobowe

**Poziom ryzyka:** wysoki ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 30.12.2026.

Klient wypożyczalni zakłada konto, loguje się, odzyskuje hasło i w „Moim koncie" trzyma dane, które
potem wypełniają zamówienie. Sam też pobiera kopię swoich danych i usuwa konto; wypożyczalnia nie
traci przy tym zamówień ani otwartych spraw.

## Granice

**Należy:** rejestracja klienta, logowanie i wylogowanie (także przekierowanie po logowaniu do
panelu), reset i zmiana hasła, ustawienie hasła z linku dla konta założonego przez firmę, zmiana
e-maila, sesje, profil, adresy i pojazdy, zgody na koncie i ich historia, pobranie danych,
anonimizacja konta na żądanie klienta.

| Sąsiad | Gdzie się stykają |
|---|---|
| 1. Koszyk i zamówienie | `app/Http/Controllers/CheckoutController.php` (wypełnienie formularza z konta), `app/Services/Cart/CartService.php` (`saveProfileData()`) |
| 3. Zamówienia i cykl wypożyczenia | `app/Services/TenantObligationService.php`: statusy, które wstrzymują usunięcie konta |
| 8. Oddziały i godziny | `app/Http/Controllers/LocationSelectionController.php`: adres powrotu przez `IntendedDestination::isSafeUrl()` |
| 10. Zapytania i formularze | `app/Models/Inquiry.php` (eksport, anonimizacja), `app/Support/Inquiries/InquiryEmailCopies.php` |
| 11. Powiadomienia | `app/Services/Email/EmailService.php` (wysyłka i zgody marketingowe), `app/Services/Sms/SmsService.php` (zgody SMS), `app/Enums/TemplateKey.php` |
| 12. Wizyty | `app/Http/Controllers/BookingController.php`, `AppointmentController.php`: dopisują puste pola profilu, kreator zapisuje też zgody |
| 13. Użytkownicy, role, audyt | `app/Filament/Resources/CustomerResource.php`, `UserResource.php`, `app/Traits/Auditable.php`, `app/Models/AuditLog.php` |
| 15. Firmy i platforma | `app/Http/Middleware/ResolveTenant.php`, `app/Traits/BelongsToOrganization.php`; dane zamkniętej firmy anonimizuje `app/Services/Lifecycle/OrganizationAnonymizationService.php` |

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `routes/web.php` | trasy logowania, rejestracji, hasła i `/moje-konto`, limity na trasach |
| `app/Http/Controllers/Auth/RegisterController.php` | rejestracja klienta, rola `customer`, dopięcie do firmy |
| `app/Http/Controllers/Auth/LoginController.php`, `ForgotPasswordController.php`, `ResetPasswordController.php`, `SetPasswordController.php` (w `app/Http/Controllers/Auth/`) | logowanie, link resetu, nowe hasło, pierwsze hasło |
| `app/Support/Auth/PostAuthDestination.php`, `IntendedDestination.php`, `CustomerLandingUrl.php` (w `app/Support/Auth/`) | dokąd trafia się po zalogowaniu |
| `app/Http/Responses/LoginResponse.php` | po logowaniu w panelu: wraca tylko na adres z bieżącego panelu, inaczej na jego stronę główną |
| `app/Http/Middleware/AuthenticateSession.php` | kończy sesje po zmianie hasła |
| `app/Http/Middleware/CheckRegistrationEnabled.php` | przełącznik rejestracji firmy |
| `bootstrap/app.php` | kolejność middleware w grupie `web`, zaufane hosty |
| `app/Models/User.php` | tokeny (e-mail, usunięcie, pierwsze hasło), zgody, dostęp do paneli, pola w dzienniku |
| `app/Observers/UserObserver.php` | sesja po zmianie hasła przez inną instancję modelu, sprzątanie przy kasowaniu |
| `app/Http/Controllers/ProfileController.php`, `UserAddressController.php`, `UserVehicleController.php` (w `app/Http/Controllers/`) | „Moje konto" |
| `app/Services/ProfileService.php`, `UserAddressService.php`, `UserVehicleService.php` (w `app/Services/`), `app/Http/Requests/Profile/` | zapisy i walidacja profilu |
| `app/Services/Gdpr/AccountDeletionService.php` | żądanie, potwierdzenie, blokady usunięcia |
| `app/Services/Gdpr/AccountAnonymizer.php` | co znika z konta i z tego, co na nim wisi |
| `app/Services/Gdpr/DataExportService.php` | zawartość pliku z danymi, pole po polu |
| `app/Models/UserAddress.php`, `UserVehicle.php`, `UserConsent.php` (w `app/Models/`) | adresy, pojazdy, historia zgód |
| `app/Listeners/LogAuthenticationEvents.php` | logowania, wylogowania i nieudane próby w dzienniku |
| `resources/views/auth/`, `resources/views/profile/` | ekrany |
| `config/retention.php`, `config/session.php`, `config/auth.php` | okresy, sesje, ważność linku resetu |

Gorące: `app/Providers/AppServiceProvider.php` (karta 17; limity `profile-*`, nasłuchy logowania i
e-maili), `app/Support/Settings/SettingsManager.php` i `app/Filament/Pages/SystemSettings.php`
(karta 13), `lang/pl/**`, `lang/en/**` (zmiana istniejącego klucza).

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Skąd | Test |
|---|---|---|---|
| 1 | Każda kolumna `users` ma decyzję: czyszczona, zastępowana albo zostaje | `AccountAnonymizer` | `AccountDeletionDataTest::test_every_users_column_has_a_decision`, `::test_cleared_columns_are_empty_and_kept_ones_unchanged` |
| 2 | Usunięcie czyści dane klienta we wszystkich firmach w bazie, cudzych nie rusza, a we wpisach dziennika o koncie i logowaniach nie zostają wartości, adres IP ani przeglądarka | `AccountAnonymizer` | `AccountDeletionDataTest::test_data_of_both_companies_is_removed_and_other_peoples_stays`, `::test_no_old_personal_data_is_left_in_the_audit_log` |
| 3 | Samo wejście w link niczego nie usuwa; link działa raz, 24 godziny, tylko dla zalogowanego właściciela | `ProfileController`, `User` | `AccountDeletionFlowTest::test_full_flow_from_request_to_anonymized_account`, `::test_link_works_once`, `::test_link_stops_working_after_24_hours_and_a_new_one_can_be_asked_for`, `::test_another_customers_token_is_refused` |
| 4 | Otwarta sprawa wstrzymuje usunięcie przy żądaniu i przy potwierdzeniu; konto firmowe nie usuwa się samo | `AccountDeletionService` | `AccountDeletionBlockersTest`, `AccountDeletionFlowTest::test_something_opened_after_the_request_blocks_the_confirmation` |
| 5 | Plik z danymi ma tylko dane tego klienta w tej firmie (poza kontem i zgodami), bez haseł, tokenów i notatek obsługi | `DataExportService` | `ProfileDataExportContentTest::test_another_company_and_another_customer_are_not_in_the_file`, `::test_no_secret_or_internal_value_is_anywhere_in_the_file`, `InquiryDataLifecycleTest::test_the_export_holds_guest_inquiries_only_for_a_verified_address` (innej firmy w zapytaniach nie bada) |
| 6 | Zmiana hasła w „Moim koncie", reset z e-maila i pierwsze ustawienie hasła kończą inne sesje i „zapamiętaj mnie" oraz anulują oczekującą zmianę e-maila i żądanie usunięcia | `revokeAfterPasswordChange()`, `AuthenticateSession` | `SessionInvalidationTest`, `ProfilePasswordChangeTest`, `AccountDeletionFlowTest::test_password_change_cancels_a_pending_deletion`, `::test_password_reset_cancels_a_pending_deletion`, `::test_password_setup_cancels_a_pending_deletion` |
| 7 | Po logowaniu nie da się wylądować na obcym adresie; nagłówek `Referer` nie wyznacza celu | `IntendedDestination`, `LoginResponse` | `PostLoginRedirectTest`, `AdminPanelLoginResponseTest` |
| 8 | Prośba o link resetu odpowiada tak samo dla adresu z kontem i bez | `ForgotPasswordController` | `PasswordResetEnumerationTest::test_existing_unknown_and_throttled_addresses_are_indistinguishable` |
| 9 | Reset hasła nie loguje `super-admina` ani `admina` firmy | `ResetPasswordController` | `SuperAdminPasswordResetTest::test_a_super_admin_is_not_signed_in_by_a_password_reset`, `SuperAdminPasswordResetPinnedStackTest` |
| 10 | Rejestracja na stronie nie tworzy konta klienta bez firmy ani przy wyłączonej rejestracji | `RegisterController`, `CheckRegistrationEnabled` | `RegisterRequiresTenantTest` |
| 11 | Gdy klient zmienia e-mail w „Moim koncie", adres zmienia się dopiero po linku z nowego adresu, otwartym przez zalogowanego właściciela | `User::confirmEmailChange()` | `ProfileEmailChangeTest::test_valid_link_changes_the_address`, `::test_wrong_token_is_refused_and_the_request_stays_pending`; próby z innego konta nie ma w teście |
| 12 | Klient zmienia i usuwa tylko swój adres i pojazd | `UserAddressController`, `UserVehicleController` | brak testu |
| 13 | Zamówienie nadpisuje profil tylko po zaznaczeniu „zapisz do profilu"; rezerwacja wizyty dopisuje wyłącznie puste pola | `convertToOrder()`, `BookingController`, `AppointmentController` | zamówienie: brak testu; wizyta: `ProfileSynchronizationTest::test_second_booking_does_not_overwrite_existing_profile_data` (kreatora rezerwacji nie bada) |
| 14 | Adres IP przy zgodach nie pochodzi z nagłówka podanego przez klienta; nagłówkom ufa się tylko od pośrednika z `TRUSTED_PROXIES_CIDR` | `security.md` | `ClientIpTrustTest` (bada `TrustProxies`, nie sam zapis zgody) |

## Testy obszaru

```bash
docker compose exec -T app php artisan test --parallel tests/Feature/Auth
docker compose exec -T app php artisan test --parallel tests/Feature/Profile
docker compose exec -T app php artisan test --parallel --filter='ProfileSynchronization|ClientIpTrust|CheckRegistrationEnabled|RootDomainTenantIsolation|MessageLinksPointAtTheCompany|EveryNotificationHasItsTemplate|InquiryDataLifecycle|InquiryHardening'
docker compose exec -T app php artisan test --parallel tests/Feature/Localisation
```

Poziom wysoki: przed PR-em pełny zestaw.

## Kto dostarcza treść

| Co | Skąd |
|---|---|
| Imię, nazwisko, telefon, nazwa firmy, NIP, adres do faktury, adresy, pojazdy (przy funkcji `vehicles`) | klient w „Moim koncie"; PESEL, REGON, KRS i typ klienta dopisuje tylko zamówienie z „zapisz do profilu"; panel (administrator, obszar 13) nie ma pól danych firmy ani PESEL |
| Zgoda SMS | klient w „Powiadomieniach" albo w kreatorze rezerwacji |
| Zgody marketingowe e-mail i SMS | dziś nikt: kolumny i metody są, ekranu dla klienta nie ma |
| Treść regulaminu i polityki prywatności linkowanych przy rejestracji | strony firmy o adresach `regulamin` i `polityka-prywatnosci` (obszar 6) |
| Marka, logo, kontakt do wypożyczalni w wiadomościach i przy usuwaniu konta | ustawienia firmy |
| Treść e-maili | szablony systemowe; edycja w panelu to obszar 11 |
| Teksty ekranów i komunikatów | `lang/{pl,en}/account.php`, `profile.php`, `auth.php`, `passwords.php`, klucze w plikach JSON |
| Włączenie rejestracji | domyślnie włączona; przełącznik w karcie ustawień „Booking" (moduł `bookings`) |
| Obowiązek PESEL w zamówieniu | administrator wypożyczalni (rola `admin` albo `super-admin`) w ustawieniach |

## Reguły do przeczytania

- `.claude/rules/auth-redirects.md`: cel po logowaniu, `url.intended` wspólny z panelem, reset `super-admina`, login i reset w panelach.
- `.claude/rules/security.md`: ochrona na formularzu i na jego akcji, `TrustProxies`.
- `.claude/rules/middleware.md`: `AuthenticateSession`, firma z atrybutu żądania, domena główna.
- `.claude/rules/notifications.md`: wiadomości z kolejki.
- `.claude/rules/models.md`: zakres firmy, także gdy firma nie jest rozpoznana.
- `.claude/rules/tests.md`: różnice SQLite i MySQL.
- `.claude/rules/localisation.md`: teksty po polsku i angielsku.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/features/usuwanie-konta-klienta.md`, `profil-klienta-email-i-dane.md`,
`post-login-return.md`, `password-reset-flow.md`, `checkout-legal-compliance.md` (w
`app/docs/features/`), `app/docs/compliance/data-retention-policy.md`,
`docs/features/customer-profile/README.md`, `docs/business/customer-journey-rental.md`,
`guest-vs-authenticated.md`, `onboarding-registration.md` (i ich `.en.md`).

## Jak to działa: rzeczy nieoczywiste

- **Konto jest jedno na bazę, nie na firmę.** `users` i `user_consents` nie mają zakresu firmy (e-mail unikalny w całej bazie). Adresy, pojazdy, zamówienia i rezerwacje mają. Na stacku wspólnym zmiana profilu, hasła czy zgody działa więc u każdej firmy, a limit adresów i pojazdów liczy się osobno w każdej.
- **Usunięcie konta celowo zdejmuje zakres firmy** (`withoutGlobalScope`), pobieranie danych celowo go nie zdejmuje.
- **Anonimizacja nie kasuje wiersza użytkownika.** Zamówienia, wypożyczenia, wizyty i koszyki zamienione w zamówienie zostają; czasy sprzeciwu wobec marketingu też. Zapis idzie przez `saveQuietly()`, żeby dziennik audytu nie dostał starych wartości. Nowe miejsce z danymi klienta dopisuje się do `AccountAnonymizer` i do `DataExportService` osobno.
- **Po usunięciu konta wylogowuje `logoutCurrentDevice()`,** nie `logout()`: zwykłe wylogowanie dopisałoby wpis z adresem IP.
- **Przy potwierdzeniu najpierw blokowane są koszyki, potem wiersz użytkownika,** w tej samej kolejności co przy składaniu zamówienia. Wiadomość końcowa idzie po zatwierdzeniu.
- **Lista klientów w panelu** pokazuje tylko konta z rolą `customer`, które mają w tej firmie zamówienie, wypożyczenie albo wizytę. Widzą ją `admin` i `super-admin`.
- **Na kasowaniu wierszy `sessions` nie można polegać:** na produkcji sterownikiem jest Redis. Sesje kończy porównanie skrótu hasła przy każdym żądaniu, a kasowanie wierszy jest tylko dodatkiem; panele mają odpowiednik Filamenta z tym samym kluczem sesji.
- **Stary gość na stronie publicznej po prostu staje się niezalogowany;** logowania żąda dopiero `auth`, a Livewire dostaje 419.
- **`url.intended` ma dwóch czytelników** (storefront i panel) i drugi klucz `url.intended_at`; czyści się oba. Porównanie adresu to prefiks własnego origin, nie `parse_url()`.
- **Cel po logowaniu zależy od roli:** `super-admin` na `/platform`, `admin` i `staff` do panelu swojej firmy, klient tam, skąd przyszedł, a bez tego zależnie od typu firmy (`booking_type`) i włącznika rezerwacji. Panel platformy istnieje tylko na stacku wspólnym; na dedykowanym reset `super-admina` odsyła na logowanie `/admin`.
- **Link resetu i nazwę marki liczy synchroniczny nasłuch w żądaniu;** kolejkowana wiadomość dostaje je gotowe, bo worker nie zna firmy ani hosta.
- **Link pierwszego hasła** to osobny mechanizm (kolumny na `users`, `User::PASSWORD_SETUP_TTL_HOURS`), a po ustawieniu hasła trzeba się zalogować.
- **Domena główna:** logowanie działa, rejestracja odsyła na logowanie. „Moje konto" wymaga firmy (`RequireTenant`).
- **Weryfikacja e-maila przy rejestracji nie jest włączona** (brak tras, `MustVerifyEmail` zakomentowane). Zapytania wysłane jako gość trafiają do pliku z danymi tylko przy ustawionym `email_verified_at`.
- **Limity formularzy profilu liczą wynik, nie próbę** (`after()`): wysłaną wiadomość, złe obecne hasło, oddany plik. Znacznik ustawia się na `request()`, nie na `FormRequest`. Trzy formularze dzielą jeden budżet błędnych haseł.
- **Logowanie ma dwa limity:** nieudane próby na parę e-mail i IP oraz próby na IP na trasie.
- **Wartości w `audit_logs` są szyfrowane kluczem aplikacji.** Pola śledzone dla użytkownika wymienia `User::$auditInclude`; nowe pole spoza listy nie trafia do dziennika.
- **SQLite nie sprawdza blokad,** więc testy nie dowodzą zachowania przy równoległym zamówieniu i usunięciu.
