# Obszar 10: Zapytania i formularze

**Poziom ryzyka:** średni ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 30.12.2026.

Klient bez konta i bez zamówienia pisze do wypożyczalni: o produkt albo ogólnie, z bloku „Zapytaj o sprzęt” lub przycisku „Zapytaj” na telefonie. Zapytanie zapisuje się w panelu firmy, firma dostaje e-mail i sama odpisuje ze swojej poczty.

## Granice

**Należy:** dwie trasy zapytań i wspólny formularz (okno i blok), walidacja, ochrona przed botami
i limity, rejestr „Zapytania” w panelu, wybór adresata powiadomienia, retencja i usuwanie zapytań,
lista oczekujących na obszar obsługi (`POST /api/service-area/waitlist` i jej zasób w panelu).

| Sąsiad | Gdzie się stykają |
|---|---|
| 4. Katalog i strona produktu | `resources/views/services/show.blade.php` (gorący, karta 4): przyciski i okno zapytania; `app/Support/ContentGrid/ServiceGridQuery.php` (`base()`: o który produkt wolno pytać) |
| 6. CMS | blok `inquiry_form` w `app/Filament/Support/BuilderBlocks.php` (gorący, karta 6), `app/Filament/Sections/SectionLibrary.php`, `resources/views/components/cms/partials/builder-blocks.blade.php` |
| 7. Strona główna, szkielet witryny, SEO | przyciski na telefonie: `resources/views/components/nav/contact-dock.blade.php`, `app/Support/Storefront/ContactChrome.php` |
| 8. Oddziały i godziny | `app/Support/LocationContext.php` (oddział zapisywany przy zapytaniu), dane karty kontaktu |
| 9. Konto klienta i dane osobowe | `app/Services/Gdpr/DataExportService.php`, `AccountAnonymizer.php`, `AccountDeletionService.php` |
| 11. Powiadomienia | `app/Notifications/InquiryReceivedNotification.php`, szablon `inquiry-received`; `app/Notifications/ServiceAreaAvailableNotification.php` |
| 13. Ustawienia, role | `app/Filament/Pages/SystemSettings.php`, `app/Support/Settings/SettingsManager.php` (gorące, karta 13), uprawnienie `inquiries.manage` |
| 15. Firmy i cykl życia | `app/Services/Lifecycle/OrganizationAnonymizationService.php`, `OrganizationDataExportService.php` |
| 17. Infrastruktura | limiter `service-inquiry` w `app/Providers/AppServiceProvider.php` (gorący, karta 17) |

Formularze logowania, koszyka, zamówienia, rezerwacji i konta klienta należą do innych obszarów.

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `routes/web.php` | `POST /uslugi/{service:slug}/zapytaj` (`service.inquiry`), `POST /zapytanie` (`inquiry.store`) |
| `app/Http/Controllers/InquiryFormController.php` | wspólne: moduł firmy, filtr botów, reguły pól, zapis, ścieżka strony źródłowej |
| `app/Http/Controllers/ServiceInquiryController.php`, `InquiryController.php` (w `app/Http/Controllers/`) | produkt z adresu; produkt z listy bloku albo żaden |
| `app/Actions/Inquiries/SubmitInquiry.php` | zapis rekordu, potem powiadomienie |
| `app/Support/Inquiries/InquiryFormGuard.php` | ukryte pole-pułapka i zaszyfrowany czas wyrenderowania formularza |
| `app/Support/Inquiries/InquiryRecipient.php` | adres firmy na powiadomienia |
| `app/Support/Inquiries/InquiryNoticeBudget.php`, `config/inquiries.php` | limity liczby powiadomień |
| `app/Support/Inquiries/InquiryRetention.php`, `InquiryEmailCopies.php` (w `app/Support/Inquiries/`) | okres przechowywania; kopie powiadomień w `email_sends` |
| `app/Support/IpBucket.php` | grupowanie adresów IP dla limitów |
| `app/Models/Inquiry.php`, `app/Enums/InquiryStatus.php` | dane, `changeStatus()`, statusy |
| `app/Models/Organization.php` | `receivesInquiries()`: moduł `rentals` albo `services` |
| `app/Filament/Resources/Inquiries/` | lista, widok, status, notatka, „Odpowiedz e-mailem” |
| `app/Support/Storefront/InquiryFormBlock.php`, `ContactDetails.php` (w `app/Support/Storefront/`) | dane bloku: lista sprzętu i karta kontaktu |
| `resources/views/components/inquiry/form.blade.php`, `modal.blade.php` (w `resources/views/components/inquiry/`), `resources/views/components/content-blocks/inquiry-form.blade.php`, `resources/js/inquiry-form.js` | formularz, okno, blok, wysyłka |
| `app/Console/Commands/PruneInquiriesCommand.php`, `routes/console.php`, `config/retention.php` | codzienne `inquiries:prune` |
| `app/Http/Controllers/ServiceAreaWaitlistController.php`, `app/Models/ServiceAreaWaitlist.php`, `app/Filament/Resources/ServiceAreaWaitlists/`, `routes/api.php` | lista oczekujących |

Gorące także: `lang/pl/**`, `lang/en/**` (zmiana istniejącego klucza).

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Skąd | Test |
|---|---|---|---|
| 1 | Zapytanie zostaje zapisane, także gdy firma nie ma adresu, poczta nie działa albo limit powiadomień jest wyczerpany | `SubmitInquiry` | `InquiryFormTest::test_a_company_without_a_real_address_still_gets_the_record`, `::test_a_mail_failure_loses_nothing_and_shows_no_error`, `InquiryHardeningTest::test_notices_over_the_company_cap_are_not_sent_but_everything_is_saved` |
| 2 | Panel pokazuje i otwiera tylko zapytania własnej firmy | `InquiryResource::getEloquentQuery()`, `canManage()` | `InquiryPanelTest::test_the_list_shows_own_inquiries_in_tabs_with_counts`, `::test_another_companys_inquiry_cannot_be_opened` |
| 3 | Pytać można tylko o produkt widoczny na stronie tej firmy; blok odpowiada tak samo na ukryty, cudzy i nieistniejący | `ServiceGridQuery::base()` | `InquiryBlockRouteTest::test_a_hidden_inactive_foreign_or_unknown_product_is_refused_with_one_answer`, `::test_the_product_route_answers_for_a_hidden_service_as_for_an_unknown_one`, `InquiryFormTest::test_another_companys_product_is_not_found` |
| 4 | Na stacku współdzielonym adresat powiadomienia pochodzi tylko z wierszy ustawień firmy zapytania, nie z wiersza globalnego | `InquiryRecipient` | `InquiryHardeningTest::test_the_platforms_sender_address_never_receives_a_companys_inquiries`, `::test_a_dedicated_stack_uses_its_global_sender_address` |
| 5 | W kolejce leży identyfikator i adres w panelu, nie dane klienta | `InquiryReceivedNotification` | `InquiryFormTest::test_the_queue_holds_the_id_and_none_of_the_customers_data` (sprawdza adres e-mail i nazwisko) |
| 6 | Tekst klienta nie staje się kodem ani nagłówkiem: w e-mailu, w panelu i w pliku CSV firmy | reguły pól, widoki | `InquiryFormTest::test_what_the_customer_typed_is_escaped_in_the_mail`, `::test_a_line_break_in_the_name_is_refused`, `InquiryPanelTest::test_the_message_keeps_its_line_breaks_and_stays_escaped`, `InquiryHardeningTest::test_a_backslash_before_a_quote_cannot_open_a_new_csv_cell` (ukośnik przed cudzysłowem), `OrganizationDataExportTest::test_csv_values_starting_with_formula_prefix_are_escaped` (początek formuły, ta sama metoda czyszcząca, inny zbiór danych) |
| 7 | Jeden nadawca nie zalewa firmy formularzami | limiter `service-inquiry` | `InquiryFormTest::test_the_sixth_submit_in_a_minute_from_one_address_is_refused_in_json`, `::test_one_mailbox_is_limited_across_ip_addresses`, `InquiryBlockRouteTest::test_one_address_may_store_ten_an_hour_and_thirty_a_day_for_one_company`, `ThrottleCountersTest` (tylko: licznik nie jest wspólny z innymi trasami); limit 30 prób na godzinę z IP bez osobnego testu |
| 8 | Firma bez modułów `rentals` i `services` nie ma formularza ani tras (nikt nie zobaczyłby zapytania) | `receivesInquiries()` | `InquiryBlockRouteTest::test_a_company_without_both_modules_has_neither_route`, `InquiryBlockRenderTest::test_a_company_without_the_modules_prints_nothing`, `ProductInquiryButtonTest::test_without_the_modules_the_page_asks_for_no_inquiry` |
| 9 | Zapytania obsługuje tylko ktoś z `inquiries.manage`, także przy akcjach na już otwartej stronie | `InquiryResource`, `ViewInquiry::authorizeRecord()` | `InquiryPanelTest::test_without_the_permission_every_page_and_action_is_refused`, `::test_a_permission_taken_away_stops_the_actions_of_an_open_page` (notatka i status; usuwanie z otwartej strony bez osobnego testu) |
| 10 | Retencja usuwa tylko zamknięte zapytania starsze niż okres tej firmy | `PruneInquiriesCommand`, `InquiryRetention` | `InquiryDataLifecycleTest::test_each_company_keeps_closed_inquiries_for_its_own_period`, `::test_a_stored_period_outside_the_bounds_is_clamped` |
| 11 | Kopie powiadomienia w `email_sends` znikają razem z zapytaniem | `InquiryEmailCopies` | `InquiryHardeningTest::test_deleting_in_the_panel_removes_the_stored_notice`, `::test_pruning_removes_the_stored_notices`, `::test_account_deletion_removes_the_stored_notices`, `::test_purging_a_company_removes_the_stored_notices` |
| 12 | Usunięcie konta przez klienta usuwa jego zapytania, czyszczenie zamkniętej firmy usuwa jej zapytania; cudze zostają | `AccountAnonymizer`, `OrganizationAnonymizationService` | `InquiryDataLifecycleTest::test_account_deletion_removes_the_customers_inquiries_everywhere`, `::test_purging_a_company_deletes_its_inquiries_only` |
| 13 | Zapytanie nie trafia do dziennika audytu (druga kopia danych przeżyłaby retencję) | komentarz klasy `Inquiry` | brak testu |
| 14 | Lista oczekujących jest rozdzielona między firmy, a jej zasób otwiera tylko `super-admin`, czyli rola istniejąca na stacku współdzielonym | `BelongsToOrganization`, `ServiceAreaWaitlistResource` | `ServiceAreaWaitlistTenantIsolationTest::test_a_tenants_entries_are_invisible_to_another_tenant`, `::test_submission_without_a_resolved_tenant_is_rejected_and_stores_nothing`, `ServiceAreaWaitlistResourceTest::test_tenant_admin_cannot_view_any_waitlist_entries` |

## Testy obszaru

```bash
docker compose exec -T app php artisan test --parallel tests/Feature/Inquiries
docker compose exec -T app php artisan test --parallel --filter='InquiryBlockEditor|ServiceAreaWaitlist|AccountDeletionData|OrganizationDataExport'
docker compose exec -T app php artisan test --parallel tests/Feature/Localisation
```

Zmiana w formularzu produktu albo w bloku CMS wymaga pełnego zestawu.

## Kto dostarcza treść

| Co | Skąd |
|---|---|
| Imię i nazwisko, e-mail, telefon, termin, wiadomość, wybrany sprzęt | klient w formularzu |
| Nagłówek i podtytuł bloku, przełącznik karty kontaktu | administrator wypożyczalni (`admin`, `super-admin`) w edytorze sekcji stron, wpisów, promocji i realizacji (moduł `website`); na stronie produktu tego bloku nie ma |
| Lista „Sprzęt” w bloku | katalog firmy: widoczne produkty według kategorii |
| Karta kontaktu | jedno źródło w kolejności: wybrany oddział, oddział główny, dane kontaktowe firmy z ustawień |
| „Cena do potwierdzenia” (przycisk „Zapytaj o cenę”) | przełącznik w formularzu produktu wypożyczalnianego, zakładka „Cena i magazyn” (obszar 5) |
| Link do polityki prywatności przy formularzu | strona wskazana w ustawieniach, zakładka `cms` (moduł `website`); bez wyboru albo gdy strona nie jest publicznie dostępna, linku nie ma |
| Adres na powiadomienia i okres retencji | administrator wypożyczalni: Ustawienia, zakładka „Checkout”, „Zapytania klientów” (`checkout.inquiry_email`, `checkout.inquiry_retention_months`) |
| Adres nadawcy (zapasowy adres powiadomień) | ustawienia e-mail firmy (zakładka z modułu `communication`); na stacku dedykowanym liczy się też wartość globalna |
| Przyciski na telefonie „Zadzwoń” / „Zapytaj” | przełącznik „Przyciski na telefonie” na stronie panelu „Pasek kontaktu” (w menu przy module `website`), domyślnie włączony |
| Status i notatka wewnętrzna zapytania | administrator wypożyczalni w widoku zapytania |
| Teksty formularza i komunikatów | `lang/{pl,en}/services.php`, `storefront.php`; panel po polsku w kodzie |
| Treść e-maila do firmy | szablon `inquiry-received` (obszar 11), po polsku |
| Zgłoszenia na listę oczekujących | przychodzą przez API |

## Reguły do przeczytania

- `.claude/rules/controllers.md`: `throttle:N,M` zawsze z trzecim argumentem albo nazwany limiter.
- `.claude/rules/blade-components.md`: ustawienia przez `app(SettingsManager::class)`, nie ma helpera `settings()`.
- `.claude/rules/models.md`: modele firmowe i zachowanie zakresu, gdy firma nie jest rozpoznana.
- `.claude/rules/console-commands.md`: polecenie nie ma firmy w kontekście, każde zapytanie zawęża ją jawnie.
- `.claude/rules/spatie-roles.md`: `super-admin` nie istnieje na stacku dedykowanym.
- `.claude/rules/architecture-models.md`: kolejka, adresy i ustawienia różnią się między stackami.
- `.claude/rules/localisation.md`: teksty klienta po polsku i angielsku.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/features/oferta-na-stronie/faza-6-zaufanie-i-zapytania.md` (6A, 6B),
`app/docs/compliance/data-retention-policy.md`, `app/docs/features/usuwanie-konta-klienta.md`,
`app/docs/features/section-library.md`, `app/docs/features/tenant-lifecycle.md`,
`docs/business/customer-journey-inquiry.md` i `.en.md`.

## Jak to działa: rzeczy nieoczywiste

- **Firma zapytania** to firma z żądania: na stacku współdzielonym z hosta, na dedykowanym przypięta przez `TENANT_SLUG`.
- **Jeden formularz, dwie trasy.** Okno produktu wysyła na `service.inquiry`, blok i ogólne okno z telefonu na `inquiry.store`. Obie mają ten sam limiter, więc dzielą licznik.
- **Wiadomość bywa nieobowiązkowa** tylko przy produkcie „na zapytanie”; przy produkcie z ceną i w `inquiry.store` jest wymagana.
- **Bot dostaje odpowiedź „wysłano” i nic się nie zapisuje** (wypełniona pułapka albo wysłanie szybciej niż po 3 s). Brak albo zły `form_token` to błąd 422 „odśwież stronę”. Znacznik formularza nie wygasa; po wygaśnięciu sesji wysyłka kończy się prośbą o odświeżenie strony (419).
- **Limity formularza:** 5 na minutę i 30 na godzinę na IP (liczy się każda próba, IPv6 po /64); 10 na godzinę i 30 na dobę na IP w danej firmie oraz 5 na godzinę na adres e-mail w firmie (liczą się zapisane zapytania, znacznik `InquiryFormController::STORED`).
- **Limity powiadomień:** firma 20 na godzinę i 100 na dobę, cała instalacja 200 i 1000. Pominięta wiadomość nie jest wysyłana później; zapytanie zostaje w panelu, a do logu trafia jeden wpis na okno limitu, nie na każdą wiadomość.
- **Adresat:** `checkout.inquiry_email` z wiersza firmy, potem `email.from_address`. Na stacku współdzielonym tylko z wiersza firmy, na dedykowanym liczy się też globalny. Adres „noreply” i `hello@example.com` liczą się jak brak; lista w panelu pokazuje wtedy ostrzeżenie.
- **E-mail dostaje firma** (z `Reply-To` klienta); klient widzi potwierdzenie na ekranie.
- **Link do panelu powstaje w żądaniu klienta,** bo w kolejce nie ma hosta firmy. W temacie domyślnego szablonu nie ma nazwiska klienta.
- **Wiersz w `email_sends` przypisuje do firmy osobny krok** (`InquiryEmailCopies::assign()`), także po nieudanej wysyłce.
- **Usuwanie zapytań:** pojedyncze w widoku (zbiorczego nie ma), `inquiries:prune`, usunięcie konta, czyszczenie firmy. Zdarzenie `deleted` modelu czyści kopie e-maili, ale kasowanie zapytaniem go nie wywołuje: trzeba wołać `InquiryEmailCopies::delete()` przed usunięciem wierszy.
- **Usunięcie konta** usuwa zapytania wysłane z konta oraz wysłane jako gość z tego adresu, we wszystkich firmach; wysłane z innego konta zostają. Listę oczekujących czyści po adresie e-mail.
- **Plik z danymi klienta** ma zapytania wysłane po zalogowaniu, a wysłane jako gość tylko przy potwierdzonym adresie; obejmuje firmę, na której stronie klient pobiera plik, bez notatki wewnętrznej.
- **Usunięcie produktu, oddziału albo użytkownika** zeruje powiązanie; nazwa produktu zostaje w `service_name`.
- **Statusy:** `new`, `in_progress`, `closed` („Nowe”, „W toku”, „Zamknięte”), przejścia w dowolną stronę. Pierwsza zmiana zapisuje, kto i kiedy; `closed_at` jest ustawiane przy zamknięciu i czyszczone po ponownym otwarciu. Retencja liczy od `closed_at`.
- **Panel nie ma formularza tworzenia ani edycji zapytań.** Menu „Zapytania” zależy od `receivesInquiries()`, nie od jednego modułu.
- **Lista „Sprzęt” znika** powyżej `InquiryFormBlock::MAX_PRODUCTS` (200); ogólne okno z telefonu nie ma jej wcale.
- **Przycisk „Zapytaj” na telefonie** otwiera okno produktu, przewija do bloku albo otwiera ogólne okno, zależnie od tego, co strona już wydrukowała.
- **Lista oczekujących** to osobny mechanizm: statusy `pending`, `contacted`, `area_added`, `declined`, zmieniane w tabeli albo w formularzu edycji. Przyjmuje tylko adres poza aktywnymi obszarami (firma bez obszarów odrzuca każdy) i raz na parę e-mail i współrzędne w firmie. Menu w panelu zależy od modułu `service_area`.
