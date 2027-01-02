# Obszar 11: Powiadomienia e-mail i SMS

**Poziom ryzyka:** wysoki ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 30.12.2026.

Każda wiadomość, którą wysyła produkt: klientowi wypożyczalni o zamówieniu, koncie, zwrocie i wizycie,
pracownikom o nowym zamówieniu i zapytaniu, operatorowi o firmach. Z włączonym modułem `communication` (nie ma go w domyślnych modułach
wypożyczalni) firma ustawia serwer poczty i widzi w menu szablony, dziennik wysyłek i przypomnienia;
bez niego nie ma zakładek „Email" i „SMS" ani tych pozycji menu.

## Granice

**Należy:** klasy powiadomień i poczty, wysyłka e-mail i SMS, szablony, dzienniki wysyłek i ich
czyszczenie, listy wstrzymanych adresów i numerów, przypomnienia, kolejka i harmonogram wysyłek,
adresy w wiadomościach, alerty.

| Sąsiad | Gdzie się stykają |
|---|---|
| 1 i 3. Zamówienia | zdarzenia `OrderPaid`, `OrderAcceptedOffline`, `OrderConfirmed`, `OrderCancelled`, `OrderHandedOver`, `OrderReturned`; `app/StateMachines/OrderStatusStateMachine.php`, `app/Services/RentalExtensionService.php`, `app/Services/Payment/Przelewy24Service.php` |
| 9. Konto klienta | `app/Services/ProfileService.php`, `app/Services/Gdpr/AccountDeletionService.php`, `AccountAnonymizer.php`, `app/Models/User.php` (reset hasła, zgody) |
| 10. Zapytania | `app/Actions/Inquiries/SubmitInquiry.php`, `app/Support/Inquiries/` |
| 12. Wizyty | `app/Models/Appointment.php` (zdarzenia wizyty), `app/Http/Controllers/BookingController.php` (odczyt `ReminderConfig`) |
| 13. Ustawienia panelu | `app/Filament/Pages/SystemSettings.php`, `app/Support/Settings/SettingsManager.php` (gorące, karta 13): zakładki „Email" i „SMS" |
| 15. Firmy | `app/Traits/BelongsToOrganization.php`, `app/Support/TenantFeature.php`, powiadomienia o rejestracji, zamknięciu i eksporcie firmy |
| 17. Infrastruktura | usługi `horizon` i `scheduler` w `docker-compose.prod.yml`, `config/horizon.php`, `config/queue.php`, zmienne `MAIL_*` i `SMSAPI_*` |

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `app/Services/Email/EmailService.php` | `sendFromTemplate()`: lista wstrzymanych, zgoda dla wiadomości nietransakcyjnych, szablon, deduplikacja i ponowienie, dziennik |
| `app/Services/Email/SmtpMailer.php`, `app/Support/Settings/MailServer.php` | transport SMTP; serwer i login rozstrzygane razem |
| `app/Services/Sms/SmsService.php`, `SmsApiGateway.php` (w `app/Services/Sms/`) | SMS: włączenie, wstrzymane numery, zgoda, limity, dziennik; bramka SMSAPI |
| `app/Channels/EmailServiceChannel.php`, `app/Notifications/` | kanał i powiadomienia (`toEmailService()`); część klas używa zwykłego kanału `mail` |
| `app/Mail/SmsSpendingAlertMail.php` | alert o zbliżaniu się do limitu SMS |
| `app/Providers/AppServiceProvider.php` **(gorący, karta 17)** | nasłuchy zdarzeń, SMS o wizytach, wybór bramki e-mail |
| `app/Enums/TemplateKey.php` | rejestr kluczy szablonów i ich kanałów |
| `app/Models/EmailTemplate.php`, `SmsTemplate.php` | `resolveActive()`, podstawianie `{{zmiennych}}` |
| `app/Models/EmailSend.php`, `EmailEvent.php`, `EmailSuppression.php`, `SmsSend.php`, `SmsEvent.php`, `SmsSuppression.php`, `ReminderConfig.php`, `ReminderLog.php` (w `app/Models/`) | dzienniki, listy wstrzymanych, przypomnienia |
| `app/Support/TenantUrl.php` | adres witryny i panelu firmy niezależny od żądania |
| `app/Support/Email/EmailBrandedLayout.php`, `TrustedHtml.php`, `resources/views/emails/branded-layout.blade.php` | oprawa z logo i kontaktem firmy; jedyny sposób wstawienia HTML w zmiennej |
| `app/Support/Email/OrderStepsBlock.php`, `GreetingName.php`, `MailboxKey.php`, `app/Notifications/Concerns/ShowsOrderSteps.php`, `app/Support/Rental/OrderJourney.php`, `OrderJourneyWording.php` | kroki zamówienia na początku maila, adres z zamówienia, imię na niepotwierdzony adres |
| `app/Jobs/Reminder/ProcessRemindersJob.php`, `ProcessRentalReturnRemindersJob.php` | przypomnienia o wizytach i o zwrocie sprzętu |
| `app/Jobs/Email/SendAdminDigestJob.php`, `CleanupOldEmailLogsJob.php`, `app/Jobs/Sms/CleanupOldSmsLogsJob.php`, `routes/console.php` | zestawienie dzienne, czyszczenie, harmonogram |
| `app/Http/Controllers/Api/SmsApiWebhookController.php`, `SmsApiIncomingController.php` | status doręczenia i odpowiedzi „STOP" |
| `app/Filament/Resources/` (`EmailTemplateResource.php`, `SmsTemplateResource.php`, `EmailSendResource.php`, `SmsSendResource.php`, `EmailEventResource.php`, `SmsEventResource.php`, `EmailSuppressionResource.php`, `SmsSuppressionResource.php`, `ReminderConfigResource.php`) | ekrany grupy „komunikacja" |
| `database/seeders/EmailTemplateSeeder.php`, `SmsTemplateSeeder.php`, `ReminderConfigSeeder.php` | treści domyślne; zmiany dla działających instalacji idą też migracją danych |

Gorące także: `lang/pl/**`, `lang/en/**` (zmiana istniejącego klucza).

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Skąd | Test |
|---|---|---|---|
| 1 | Link w wiadomości prowadzi na witrynę tej firmy, na stacku współdzielonym i dedykowanym | `TenantUrl` | `MessageLinksPointAtTheCompanyTest::test_every_link_leads_to_the_companys_own_site` (wymienione w nim powiadomienia), `::test_no_message_builds_a_link_from_the_request_host` (skanuje tylko `app/Notifications`), `PasswordResetEmailTest::test_the_link_points_at_the_tenant_subdomain`, `InquiryHardeningTest::test_the_panel_link_is_the_company_host_on_a_shared_stack`, `::test_the_panel_link_has_no_subdomain_on_a_dedicated_stack` |
| 2 | Firma nie dostaje szablonu innej firmy | `resolveActive()` | `TemplateResolutionTest::test_email_tenant_a_cannot_resolve_tenant_bs_override`, `::test_sms_tenant_a_cannot_resolve_tenant_bs_override` |
| 3 | Treść szablonu nie jest wykonywana jako kod; w HTML wartości są eskejpowane, temat bez znaków sterujących | modele szablonów, `TrustedHtml` | `EmailTemplateTest::test_render_never_executes_blade_directives_embedded_in_template_body`, `::test_render_still_escapes_a_script_tag_arriving_through_an_unwrapped_value`, `::test_render_subject_strips_control_characters_from_a_substituted_value`, `SmsTemplateTest::test_render_never_executes_blade_directives_embedded_in_template_body` |
| 4 | Każdy klucz użyty przez powiadomienie e-mail ma szablon po polsku i angielsku | `EmailService` rzuca, gdy nie ma ani szablonu, ani widoku `emails.{klucz}-{język}` | `EveryNotificationHasItsTemplateTest::test_every_email_notification_resolves_its_template`, `TemplateLanguageParityTest`; brak niepodstawionych `{{…}}` sprawdzają tylko testy wybranych wiadomości (m.in. `PasswordResetEmailTest`, `RentalCancelledEmailTest`, `AccountDeletionFlowTest`, `ProfileEmailChangeTest`) |
| 5 | Login poczty platformy nie trafia na serwer wpisany przez firmę; hasło nie trafia do przeglądarki | `MailServer`, `system-settings.md` | `MailPasswordSettingsTest::test_a_company_server_never_gets_the_platform_login`, `::test_no_stored_login_of_the_platform_and_no_password_reaches_the_browser` |
| 6 | Wysłany e-mail nie wychodzi drugi raz, nieudany da się ponowić | `message_key`, `isRetryable()` | `EmailRetryTest` |
| 7 | Na wstrzymany adres nic nie wychodzi przez `EmailService` | `EmailSuppression::isSuppressed()` | `ProfileEmailChangeTest::test_verification_that_cannot_be_sent_is_reported_in_the_dialog` (jeden przepływ konta) |
| 8 | Warunki wysyłki SMS z szablonu (włączenie, wstrzymane numery, zgoda, limity) są w `SmsService`; „STOP" wstrzymuje numer | `SmsService`, `SmsApiIncomingController` | **brak testu** |
| 9 | Administrator firmy widzi w dziennikach tylko wiadomości swojej firmy | `BelongsToOrganization` | `EmailSmsEventResourceScopeTest` (tylko zdarzenia); dzienniki wysyłek: brak osobnego testu |
| 10 | Zapytanie klienta trafia tylko na adres tej firmy; w kolejce nie leżą dane klienta | `InquiryRecipient`, `InquiryReceivedNotification` | `InquiryHardeningTest::test_the_platforms_sender_address_never_receives_a_companys_inquiries`, `InquiryFormTest::test_the_queue_holds_the_id_and_none_of_the_customers_data` |
| 11 | Usunięcie konta i zapytań czyści kopie wiadomości z dziennika, cudze zostają | `AccountAnonymizer`, `InquiryEmailCopies` | `AccountDeletionDataTest`, `InquiryHardeningTest::test_pruning_removes_the_stored_notices`, `::test_deleting_in_the_panel_removes_the_stored_notice` |
| 12 | Przypomnienie o zwrocie tylko dla zamówienia `in_progress`: „jutro zwrot" raz na pozycję i datę zwrotu, „po terminie" raz na pozycję | `ProcessRentalReturnRemindersJob` | `ProcessRentalReturnRemindersJobTest` (brak wysyłki sprawdzony dla `completed` i `cancelled`) |
| 13 | Dzienniki wysyłek i zdarzeń żyją 90 dni | zadania czyszczące | **brak testu** |
| 14 | Wiadomość o wniosku o przedłużenie nie wychodzi, gdy transakcja się cofnie | `ShouldQueueAfterCommit` | `RentalExtensionServiceTest::test_request_extension_notification_does_not_leave_the_app_when_the_wrapping_transaction_rolls_back` |
| 15 | Każdy mail o zamówieniu pokazuje jego kroki z chwili utworzenia wiadomości, także w szablonie firmy | `ShowsOrderSteps`, `OrderStepsBlock` | `OrderStepsInMessagesTest`, `OrderJourneyTest` |
| 16 | Mail o zamówieniu do klienta idzie na adres z zamówienia; na adres niepotwierdzony nie wychodzi link ani numer wpisany jako imię | `ShowsOrderSteps::customerAddress()`, `GreetingName` | `OrderStepsInMessagesTest::test_a_name_sent_to_a_typed_address_carries_no_link_and_no_number`, `ProfileEmailChangeTest` |

## Testy obszaru

```bash
docker compose exec -T app php artisan test --parallel tests/Feature/Notifications
docker compose exec -T app php artisan test --parallel tests/Feature/Email
docker compose exec -T app php artisan test --parallel tests/Feature/Inquiries
docker compose exec -T app php artisan test --parallel tests/Feature/Jobs
docker compose exec -T app php artisan test --parallel --filter='PasswordResetEmail|TenantRegistrationEmail|UserRegisteredEmailBranding|EmailTemplate|SmsTemplate|TemplateResolution|TemplateLanguageParity|MailPasswordSettings|AccountDeletion|ProfileEmailChange|EmailSmsEventResourceScope|RentalExtensionService|ClosureRequest|TemplateMigration'
docker compose exec -T app php artisan test --parallel --filter='PanelWalkthrough|ResourceAuthorizationWiring|TemplateKey'
```

- Obszar wysoki: przed PR-em pełny zestaw testów.
- W testach bramką e-mail jest `FakeEmailGateway`, więc `SmtpMailer` nie jest domyślnie wywoływany.
- Testowa kolejka działa w żądaniu i ukrywa brak hosta i firmy w workerze. Zmianę w wiadomości
  sprawdza się także budując ją bez żądania (wzór: `MessageLinksPointAtTheCompanyTest`), dla obu modeli.
- `Notification::fake()` nie sprawdza kolejności względem transakcji (`notifications.md`).

## Kto dostarcza treść

| Co | Skąd |
|---|---|
| Treści domyślne e-mail i SMS (pl, en) | platforma: seedery i migracje danych, wiersze bez firmy |
| Własne treści firmy | administrator wypożyczalni (uprawnienie `communication.manage_templates`, role `admin` i `super-admin`); wiersz firmy o tym samym kluczu i języku ma pierwszeństwo |
| Logo, kolor, nazwa, stopka kontaktowa | ustawienia wyglądu i kontaktu firmy |
| Serwer, login, nadawca poczty | administrator wypożyczalni w ustawieniach; bez własnych wartości platforma (`MAIL_*`). Własne wartości obejmują tylko wysyłkę, przy której firma jest znana (`SmtpMailer`) |
| Włączenie SMS, nazwa nadawcy, limity, adres alertu | administrator wypożyczalni; token bramki jest zmienną środowiskową instalacji |
| Przypomnienia o wizytach (kiedy, kanałem, którym szablonem) | administrator wypożyczalni w panelu (`ReminderConfigResource`); `ReminderConfigSeeder` uruchamia się ręcznie |
| Przypomnienia o zwrocie | system: dzień przed `end_date` i po terminie; czas i kanał są w kodzie |
| Adres na zapytania | ustawienie `checkout.inquiry_email` firmy, inaczej adres nadawcy (reguły w `InquiryRecipient`) |
| Dane w wiadomości | zamówienie, wizyta, zapytanie, konto klienta |
| Język | `preferred_language` odbiorcy (domyślnie `pl`); zapytanie do firmy, informacja o nowej firmie i o dostępności obszaru zawsze po polsku |
| Teksty wiadomości spoza szablonów (kanał `mail`) | `lang/{pl,en}/` albo tekst w klasie powiadomienia |

## Reguły do przeczytania

- `.claude/rules/notifications.md`: `ShouldBeUnique` na powiadomieniu nie działa; idempotencja `EmailService`; `ShouldQueueAfterCommit`; `TrustedHtml`; oprawa firmowa.
- `.claude/rules/events-listeners.md`: rejestracja nasłuchów w `AppServiceProvider`.
- `.claude/rules/architecture-models.md`: stack współdzielony i dedykowany chcą przeciwnego kodu w powiadomieniach i jobach.
- `.claude/rules/models.md`: modele firmowe i zakres bez rozpoznanej firmy.
- `.claude/rules/spatie-roles.md`: odbiorca wybierany po roli `super-admin` nie istnieje na stacku dedykowanym.
- `.claude/rules/filament-settings-pages.md`, `.claude/rules/filament-resources.md`, `.claude/rules/localisation.md`, `.claude/rules/tests.md`.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/features/order-notifications.md`, `email-template-tenant-resolution.md`,
`rental-return-reminders.md`, `password-reset-flow.md`, `system-settings.md`,
`profil-klienta-email-i-dane.md`, `usuwanie-konta-klienta.md` (w `app/docs/features/`),
`app/docs/features/sms-system/`, `app/docs/compliance/data-retention-policy.md`,
`docs/features/email-system/`, `docs/features/sms-system/`; gdy zmienia się to, co dostaje klient
albo pracownik, także `docs/business/` (ścieżki wynajmu, zakupu, zapytania, rezerwacji) z `.en.md`.

## Jak to działa: rzeczy nieoczywiste

- **W workerze i harmonogramie nie ma bieżącej firmy,** na obu modelach. Firmę bierze się z danych wiadomości (`$order->organization`) i przekazuje jawnie. `SettingsManager::get()`, `appName()` i `brandName()` czytają wtedy wartości bez firmy.
- **Zakres globalny modeli firmowych jest w konsoli wyłączony:** zapytanie w zadaniu widzi wiersze wszystkich firm, więc zawężenie do firmy trzeba zapisać jawnie.
- **`organization:` w `sendFromTemplate()`** decyduje o nadpisaniu szablonu i oprawie; bez niego treść idzie goła, z globalnego szablonu (gdy brak firmy w kontekście). `organization_id` wiersza dziennika, serwer poczty i nadawcę wyznacza kontekst wykonania, nie ten parametr. Powiadomienie o zapytaniu przypisuje wiersz do firmy osobno.
- **SMS nie ma parametru firmy:** nadpisanie szablonu i ustawienia działają według kontekstu. SMS o wizytach wysyła nasłuch od razu, przypomnienia wysyła zadanie z harmonogramu.
- **Adresy:** w kolejce `route()` daje `APP_URL`, czyli na stacku współdzielonym domenę platformy. Używaj `TenantUrl` albo policz adres w żądaniu i przekaż (reset hasła, link do zapytania, pobranie danych).
- **Klucz deduplikacji** to szablon, odbiorca i metadane. Wiadomość ponawiana przez użytkownika potrzebuje w metadanych czegoś unikalnego dla żądania. Deduplikacja żyje tak długo jak wiersz dziennika.
- **Ponowienie po nieudanej wysyłce** (`isRetryable()`) dotyczy e-maila; `SmsService` deduplikuje po samym kluczu.
- **Przypomnienia o wizytach** pamiętają wysyłkę w `reminder_logs`, o zwrocie w `email_sends`. Zwrot po terminie jest dopasowywany co dzień, a przed powtórką chroni klucz bez daty.
- **Zwykły kanał `mail`** omija szablony z bazy, listę wstrzymanych i dziennik.
- **Listy wstrzymanych nie mają firmy:** wpis działa na całą instalację. Ich ekrany otwiera tylko `super-admin`.
- **Lista szablonów w panelu** jest w zakresie firmy: pokazuje wiersze firmy, nie wzorce globalne.
- **Kto dostaje:** nowe zamówienie i wniosek o przedłużenie idą do właściciela firmy (`owner`); odbiorcę alertu o płatności P24 wybiera `Przelewy24Service`; o nowej firmie na adres `platform.new_tenant_notification_email`, a gdy pusty, na `account.closure_request_email`; o wniosku o zamknięcie firmy na ten drugi; alert SMS na `sms.alert_email`; odbiorców zestawienia dziennego wybiera `SendAdminDigestJob`.
- **`OrderService::cancel(..., notify: false)`** anuluje bez wiadomości (kompensacja po błędzie płatności).
- **Push do kolejki w przejściu stanu zamówienia** dzieje się po zapisie statusu, poza transakcją (`notifications.md`).
- **Jeden nadzorca Horizona** obsługuje kolejki `analytics`, `emails`, `reminders`, `default`. Po zmianie kodu worker trzeba zrestartować.
- **Nowy szablon dla działającej instalacji** wymaga migracji danych: seeder biegnie przy pierwszej instalacji.
- **Przypomnienia o wizytach porównują `CONCAT(appointment_date, ' ', start_time)`:** zmianę tego zapytania sprawdza się na SQLite i MySQL.
