# Obszar 13: Ustawienia panelu, użytkownicy, role, audyt

**Poziom ryzyka:** wysoki ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 30.12.2026.

Administrator wypożyczalni ustawia w panelu, jak działają jego witryna i sklep, dodaje pracowników
i współadministratorów i może przejrzeć dziennik zdarzeń. Te ustawienia i role decydują o tym, co
widzi klient i kto ma dostęp do danych firmy.

## Granice

**Należy:** przechowywanie, odczyt i cache ustawień (firmy i platformy), strona „Ustawienia
systemowe" i wspólny mechanizm zapisu zakładek, konta w panelu i pracownicy, role i uprawnienia,
dostęp do zasobów i stron, dziennik audytu, przełączniki modułów i funkcji firmy.

| Sąsiad | Gdzie się stykają |
|---|---|
| 1. Koszyk i płatności | `SettingsManager`: metody rozliczenia, czas rezerwacji, zgody, PESEL |
| 6. CMS | zakładka „CMS" (strona główna, strony prawne), `app/Support/Cms/LegalLinks.php`, `app/Filament/Pages/MenuEditor.php` |
| 9. Konto klienta | `app/Models/User.php`, `app/Filament/Resources/CustomerResource.php`, przełącznik rejestracji (`app/Http/Middleware/CheckRegistrationEnabled.php`), `app/Services/Gdpr/AccountAnonymizer.php` |
| 11. Powiadomienia | `app/Support/Settings/MailServer.php`, `app/Services/Email/SmtpMailer.php`, zakładki „Email" i „SMS" |
| 12. Wizyty i grafik | zasoby grafiku z `app/Filament/Traits/ScopesStaffToOwnRecords.php` |
| 14. Wygląd | `app/Filament/Pages/DesignHub.php`, `ContactBarSettings.php`; zakładka „Wygląd" i `DesignHub` zapisują te same klucze logo |
| 15. Firmy i platforma | `app/Models/Organization.php`, `app/Filament/Platform/` (przełączniki modułów, role, ustawienia platformy), zakładka „Konto" (wniosek o zamknięcie) |
| 17. Infrastruktura | `app/Providers/AppServiceProvider.php` (gorący, karta 17): rejestracja `SettingsManager`, obserwatorów i nasłuchu logowań |

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `app/Support/Settings/SettingsManager.php` **(gorący)** | odczyt i zapis, `DEFAULTS`, cache |
| `app/Models/Setting.php` | wiersz `organization_id` + `group` + `key`; `organization_id` puste = platforma |
| `app/Filament/Pages/SystemSettings.php` **(gorący)** | zakładki, reguły grup, mapa zakładka → moduł |
| `app/Filament/Traits/HasGroupedSettings.php` | wypełnienie formularza i zapis jednej grupy |
| `app/Support/Settings/MailServer.php` | serwer i login poczty firmy albo platformy |
| `app/Filament/Pages/MaintenanceSettings.php`, `app/Http/Middleware/AdminMaintenanceCheck.php` | tryb konserwacji i dostęp do panelu w jego czasie |
| `app/Filament/Resources/BaseResource.php` | domyślne `can*()` i ich podpięcie pod akcje panelu |
| `app/Filament/Resources/UserResource.php`, `EmployeeResource.php`, `RoleResource.php` | konta, pracownicy, role |
| `app/Filament/Resources/UserResource/Pages/CreateUser.php`, `app/Filament/Resources/EmployeeResource/Pages/CreateEmployee.php` | przypięcie nowego konta do firmy |
| `app/Support/RoleAssignmentGuard.php`, `app/Rules/AssignableRole.php`, `app/Rules/ProtectedRoleName.php` | ochrona roli `super-admin` |
| `database/seeders/RolePermissionSeeder.php` | role i uprawnienia |
| `app/Http/Middleware/ResolveTenant.php`, `app/Models/User.php` | `canAccessPanel()`, `canAccessTenant()` |
| `app/Traits/Auditable.php`, `app/Listeners/LogAuthenticationEvents.php` | zapis do dziennika |
| `app/Models/AuditLog.php`, `app/Casts/EncryptedJsonCast.php` | wpis i szyfrowanie wartości |
| `app/Filament/Resources/AuditLogResource.php`, `app/Filament/Resources/AppointmentResource/RelationManagers/AuditLogsRelationManager.php` | przeglądanie |
| `app/Actions/AuditLog/ExportAuditLogsToCsv.php`, `app/Support/Audit/AuditFieldMasker.php` | eksport CSV |
| `app/Support/TenantFeature.php`, `app/Enums/Industry.php` | bieżąca firma, funkcje, domyślne moduły branży |

Gorące także: `lang/pl/**`, `lang/en/**` (zmiana istniejącego klucza).

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Skąd | Test |
|---|---|---|---|
| 1 | Firma czyta i zmienia swoje ustawienia; bez własnego wiersza dziedziczy platformę, nigdy inną firmę | `getForOrganization()`, zasady produktu nr 9 | częściowo: `ContactBarSettingsPageTest::test_one_companys_settings_do_not_touch_another` (tylko pasek kontaktowy), `SettingsManagerGlobalInvalidationTest::test_two_tenants_without_their_own_row_both_see_the_fresh_global_value` i `::test_tenant_override_still_wins_after_a_later_global_write` (dziedziczenie), `SystemSettingsLegalPagesTest::test_another_organizations_page_is_refused`; zapis pozostałych zakładek `SystemSettings` bez testu izolacji |
| 2 | Przeglądarka dostaje tylko grupy widocznych zakładek; ukrytej nie da się zapisać | `filament-settings-pages.md` | `SettingsHiddenGroupsTest::test_the_page_state_holds_only_the_groups_of_visible_tabs`, `::test_a_hidden_tab_cannot_be_saved_by_hand`, `::test_a_group_cannot_be_named_by_the_browser` |
| 3 | Zapis nietkniętej zakładki nie zmienia działania aplikacji | `SettingsManager::DEFAULTS` | `SettingsFormDefaultsTest::test_the_form_shows_the_value_the_application_uses`, `::test_every_default_is_covered_by_the_form_check` (klucze z `DEFAULTS`); zapis: `::test_a_tab_saved_after_the_shop_read_the_settings_keeps_every_default`, `::test_saving_the_booking_tab_keeps_booking_and_registration_on`, `::test_saving_the_sms_tab_keeps_the_sms_switches_on`, `::test_saving_the_general_tab_keeps_the_vat_rate` |
| 4 | Hasło poczty nie wraca do przeglądarki; login platformy nie idzie na serwer podany przez firmę | `MailServer` | `MailPasswordSettingsTest::test_no_stored_login_of_the_platform_and_no_password_reaches_the_browser`, `::test_a_company_server_never_gets_the_platform_login` |
| 5 | Po zmianie wartości platformy firma bez własnego wiersza czyta nową przez `get()` | cache w `SettingsManager` | `SettingsManagerGlobalInvalidationTest::test_a_tenants_inherited_value_is_fresh_after_a_global_write` |
| 6 | Rolę `super-admin` nadaje tylko `super-admin` (także przez nazwę roli) | `RoleAssignmentGuard` | `UserRoleEscalationGuardTest::test_tenant_admin_cannot_self_escalate_via_the_full_livewire_edit_flow`, `RoleResourceEscalationGuardTest::test_non_super_admin_cannot_name_a_role_super_admin_via_the_name_field_validation_rule` (sama reguła), `RoleAssignmentGuardTest` |
| 7 | Administrator firmy widzi w „Użytkownikach" konta swojej firmy, bez kont `super-admin`, i nie usuwa kont tym zasobem | `UserResource` | `UserResourceTenantScopeTest::test_tenant_admin_only_sees_users_belonging_to_their_own_organization`, `UserResourceProtectedAccountScopeTest::test_a_tenant_admin_does_not_see_accounts_holding_the_protected_role`, `UserResourceDeleteGuardTest::test_a_tenant_admin_cannot_actually_delete_a_co_admin` |
| 8 | `admin` i `staff` wchodzą do panelu tylko swojej firmy, a konto utworzone w panelu jest do niej przypięte | `ResolveTenant`, `CreateUser`, `CreateEmployee` | stack współdzielony: `ResolveTenantTest::test_staff_outside_the_resolved_tenant_is_redirected_to_root`, `LivewireTenantReplaySameOriginTest::test_a_staff_member_removed_from_the_organisation_after_the_render_is_refused_on_the_same_origin`; przypięcie: `TenantMemberCreationPivotTest::test_creating_an_employee_attaches_them_to_the_current_tenant`, `::test_creating_a_user_attaches_them_to_the_current_tenant`; stack dedykowany: `ResolveTenantPinnedTest::test_staff_outside_the_pinned_tenant_is_denied_admin_access` (konto `admin`) |
| 9 | O dostępie do akcji zasobu decydują jego `can*()` | `BaseResource` | `ResourceAuthorizationWiringTest::test_authorization_response_matches_can_for_every_resource_for_guest_and_admin`; lista zasobów w teście jest ręczna (bez `InquiryResource` i `LocationResource`), nowy zasób trzeba do niej dopisać. Test porównuje tylko podgląd listy, tworzenie, edycję i usuwanie. |
| 10 | `staff` zarządza tylko własnym grafikiem i wyjątkami | `ScopesStaffToOwnRecords` | `StaffOwnScheduleTest::test_staff_cannot_edit_or_delete_a_colleagues_schedule`, `::test_staff_cannot_create_a_schedule_for_a_colleague_by_tampering_with_user_id` |
| 11 | Dziennik firmy czyta jej administrator (i `super-admin`), nigdy `staff` ani inna firma; panel go nie zmienia | `AuditLogResource`, `BelongsToOrganization` | brak testu |
| 12 | Wartości w dzienniku są zaszyfrowane; eksport maskuje PESEL i numery dokumentów i sam trafia do dziennika | `EncryptedJsonCast`, `ExportAuditLogsToCsv` | `AuditLogEncryptionTest::test_old_values_are_not_stored_as_plaintext_in_the_database`, `ExportAuditLogsToCsvTest::test_export_masks_sensitive_fields_in_csv`, `::test_export_action_fires_audited_export_event` |
| 13 | Po usunięciu konta wpisy dziennika o samym koncie i jego logowaniach tracą wartości, adres IP i nazwę przeglądarki | `AccountAnonymizer::scrubAuditLog()` | `AccountDeletionDataTest::test_no_old_personal_data_is_left_in_the_audit_log` |
| 14 | Na stacku dedykowanym administrator nie zamyka sobie panelu trybem konserwacji | `AdminMaintenanceCheck`, `spatie-roles.md` | `AdminMaintenanceCheckPinnedStackTest::test_an_admin_who_enables_maintenance_can_still_open_the_panel_and_disable_it` |
| 15 | `super-admin` nie wejdzie bez kodu z telefonu podanego w tej sesji do żadnego z paneli (także Livewire), Horizona, eksportu ani protokołów; na stacku dedykowanym nic nie jest wymagane | `SecondFactor`, `RequireSecondFactor` | `SuperAdminSecondFactorTest` |
| 16 | Reset hasła nie loguje `super-admin` ani `admin`; o resecie super-admina dowiadują się konto i operator | `ResetPasswordController`, `AppServiceProvider` | `SuperAdminPasswordResetTest`, `SuperAdminPasswordResetMailTest` |

## Testy obszaru

```bash
docker compose exec -T app php artisan test --parallel --filter='SuperAdmin|PasswordReset|Settings|RoleAssignment|RoleResource|UserResource|UserRoleEscalation|ResourceAuthorizationWiring|LocationResourceAuthorization|StaffOwnSchedule|StaffDeleteGuard|TenantMemberCreationPivot|ResolveTenant|LivewireTenantReplay|Audit|AccountDeletion|AdminMaintenanceCheck|CheckRegistrationEnabled|OrganizationModule|TenantFeature|ContactChrome'
docker compose exec -T app php artisan test --parallel --filter='PanelWalkthrough|FilamentSaveTransactions|Localisation'
```

- Obszar wysoki: przed PR-em pełny zestaw.
- Większość klas leży w `tests/Feature/Filament/`, `tests/Feature/AuditLog/`, `tests/Unit/Support/Settings/`
  i `tests/Feature/Support/Settings/`.

## Kto dostarcza treść

| Co widzi klient lub pracownik | Skąd |
|---|---|
| Nazwa, kontakt, logo, teksty zgód, uwaga o kaucji | administrator firmy (`admin`, `super-admin`) w ustawieniach; część ma wartości domyślne (`SettingsManager::DEFAULTS`) |
| Ustawienia zakładane z firmą | `app/Actions/Onboarding/SeedOrganizationDefaults.php`, `SeedTenantWebsite.php` |
| Wartości platformy | seedery i migracje; na stacku współdzielonym także panel platformy |
| Konta pracowników i współadministratorów | administrator firmy; „Użytkownicy" domyślnie wysyłają link do ustawienia hasła (można zamiast tego wpisać hasło), „Pracownicy" przyjmują hasło w formularzu |
| Pierwszy administrator firmy | provisioning (`app/Actions/Onboarding/ProvisionTenantOrganization.php`) |
| Właściciel platformy (`super-admin`, stack współdzielony) | polecenie `registro:create-owner` |
| Moduły i funkcje firmy | domyślne z branży; wyjątki ustawia operator w panelu platformy, który istnieje tylko na stacku współdzielonym |
| Wpisy dziennika | system |

## Reguły do przeczytania

- `.claude/rules/filament-settings-pages.md`: nie `form->getState()`; pole bez reguły zapisze pustkę; default w `SettingsManager`, nie na polu.
- `.claude/rules/spatie-roles.md`: `firstOrCreate` przed `assignRole()`; bramka tylko na `super-admin` nie ma na stacku dedykowanym nikogo.
- `.claude/rules/filament-resources.md`: autoryzacja przez `can*()`; `->options()` na wyborze roli to tylko interfejs, listę egzekwuje reguła walidacji.
- `.claude/rules/architecture-models.md`: stack współdzielony i dedykowany; kolejka nie zna firmy.
- `.claude/rules/models.md`, `middleware.md`, `tests.md`, `localisation.md`.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/features/system-settings.md`, `app/docs/features/password-reset-flow.md`,
`app/docs/deployment/logowanie-do-platformy.md`, `app/docs/security/patterns/resource-authorization.md`,
`role-escalation-guard.md`, `livewire-tenant-isolation.md` (w `app/docs/security/patterns/`),
`docs/features/settings-system/README.md`, `docs/features/settings-manager.md`,
`docs/features/role-based-access/README.md`, `docs/features/audit-logging/README.md`,
`docs/features/maintenance-mode/`, `docs/business/admin-business-overview.md` i `.en.md`.

## Jak to działa: rzeczy nieoczywiste

- **Dwa magazyny.** Tabela `settings` to ustawienia z panelu; kolumna JSON `organizations.settings` to m.in. `modules.*` i `features.*`.
- **Firma bieżąca** pochodzi z żądania (`TenantFeature::currentTenant()`). W kolejce i konsoli jej nie ma: czytaj przez `getForOrganization()`, a `set()` bez firmy pisze wiersz platformy.
- **Zapis zakładki utrwala jej pola** jako wiersze firmy; te klucze przestają iść za platformą. Wyjątek to poczta: puste hasło przy wpisanym użytkowniku zostawia zapisane, a bez własnego użytkownika `resetToPlatform()` usuwa wiersze logowania (na serwerze platformy: całego serwera), które dalej idą za platformą.
- **Cache trwa godzinę.** `get()` trzyma osobno wiersz firmy i platformy; `group()` ma osobny wpis ze scalonym wynikiem; `all()` czyta bazę.
- **Nowe pole ustawień:** pole, reguła w `getSettingsGroups()`, wpis w `DEFAULTS`, gdy brak wiersza nie znaczy „wyłączone". Test strony przez `Livewire::test()` wymaga `Filament::setTenant()`.
- **Zakładka zależy od modułu** (`TAB_MODULE_MAP`, `GROUP_TABS`). Przełącznik rejestracji leży w zakładce „Booking", więc idzie za modułem `bookings`.
- **Domyślne moduły branży wypożyczalni** to `services`, `rentals`, `website`; `staff`, `customers`, `communication` i `design` wymagają wpisu w firmie. `DesignHub` sprawdza moduł `design` w `canAccess()`.
- **Moduł na zasobie** (`$module`) steruje wpisem w menu (`shouldRegisterNavigation()`); wejście rozstrzygają `can*()`.
- **Role są globalne** (bez „teams"): konto ma jedną listę ról, a przynależność do firm jest w `organization_user`. Kolumna `role` w tym pivocie jest tylko opisowa.
- **Większość bramek pyta o rolę, nie uprawnienie.** Uprawnienia przez `can()` sprawdzają zasoby komunikacji i zapytań; edycja uprawnień roli nie zmienia bramek opartych na rolach. `$permission` na `SystemSettings` nie zastępuje `canAccess()`.
- **`staff` w panelu** ma dostęp do wizyt oraz własnego grafiku, wyjątków i urlopów; strony ustawień są dla `admin` i `super-admin`.
- **Na stacku dedykowanym nie ma `super-admin` ani panelu platformy,** więc zasoby tylko dla tej roli (np. „Role", usuwanie w „Użytkownikach") są tam niedostępne.
- **Seeder ról działa przy instalacji** (`scripts/deploy-init.sh`, provisioning; `registro:create-owner` tylko, gdy brak roli `super-admin`) i przez `syncPermissions()` zastępuje zestaw uprawnień. Nowe uprawnienie dla istniejącej instalacji wymaga migracji.
- **Dziennik obejmuje modele z cechą `Auditable`** (`User`, `Location`, `Appointment`, `Order`, `OrderItem`, `ServiceUnit`, `ServiceLocationStock`) i wpisy dodawane jawnie (logowania, reset hasła, eksporty, anonimizacja, polecenie linków CMS). Zapis przez query builder lub `saveQuietly()` nie odpala cechy.
- **Firma wpisu dziennika** pochodzi z bieżącej firmy; bez niej `organization_id` jest puste i wpisu nie widać w panelu firmy, chyba że kod podał firmę jawnie.
- **`audit_logs` szyfruje `APP_KEY`.** Starsze wiersze jawnym JSON-em nadal się czytają i zostawiają ostrzeżenie w logu.
