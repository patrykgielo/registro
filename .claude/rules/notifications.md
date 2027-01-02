---
paths:
  - "app/Notifications/**"
---

# Notification Rules

## Required Interfaces for Email Notifications

```php
use Illuminate\Contracts\Queue\ShouldQueue;

class AppointmentConfirmation extends Notification implements ShouldQueue
{
    use Queueable;
}
```

## ⚠️ `ShouldBeUnique` na notyfikacji NIC NIE ROBI (Laravel 12.60.2)

**Zweryfikowane 2026-08-12 w źródle frameworka i empirycznie. Deklaracja jest martwa — nie szkodzi, ale nie chroni.**

`NotificationSender::queueNotification()` robi `$this->bus->dispatch(SendQueuedNotifications…)` — bezpośredni `Bus::dispatch` na opakowaniu, które implementuje wyłącznie `ShouldQueue`. Lock zakłada **tylko** `PendingDispatch::__destruct()`, czyli ścieżka `Job::dispatch()`, której notyfikacje nigdy nie używają. `Bus\Dispatcher` w ogóle nie zna tego interfejsu, a `InteractsWithUniqueJobs` służy do ZWALNIANIA locka i sprawdza opakowanie, nie notyfikację.

**Dowód:** 5 odbiorców przez jedno `Notification::send($collection, …)` z `uniqueId()` niezależnym od odbiorcy → **5 dostarczeń**, na prawdziwej kolejce `sync` i prawdziwym cache.

**Co z tego wynika:** 23 klasy w `app/Notifications/` deklarują ten interfejs i żadna nic z niego nie ma. Te wysyłane mailem chroni deduplikacja po `message_key` w `EmailService` (patrz niżej) — **to jest jedyny działający mechanizm**. Notyfikacje niemailowe nie mają żadnego.

**Nie dodawaj `ShouldBeUnique` do nowych notyfikacji** — sugeruje ochronę, której nie ma. Deduplikację rób u źródła: atomowy guard w akcji (`whereNull(...)->update(...)`, flaga stanu) albo `message_key` w `EmailService`.

**Sprostowanie:** wcześniejsza wersja tej reguły opisywała „Incident 2026-06-30 — fan-out bug", w którym `ShouldBeUnique` miał sprawić, że z pięciu super-adminów maila dostaje jeden. **Ten incydent nigdy się nie wydarzył.** `OrganizationClosureRequestedNotification` powstał w commicie `b2d79f9` od razu bez tego interfejsu — nikt nigdy go z niczego nie zdejmował (`git log -S` po całej historii `app/Notifications/`: zero usunięć). Był to przewidywany, nie zaobserwowany tryb awarii, zapisany jako kronika incydentu — i przewidywanie było błędne, bo Laravel 12.60.2 wszedł miesiąc WCZEŚNIEJ (2026-05-23). Jeśli kiedyś realnie zaobserwujesz „tylko 1 z N dostał maila", przyczyna jest gdzie indziej — zacznij od tego, czy kolekcja odbiorców nie jest pusta albo jednoelementowa (`User::role('super-admin')->get()` na stacku tenanta zwraca **pustą** kolekcję).

## Uniqueness (CRITICAL - prevent duplicates)

```php
/**
 * Unique identifier for deduplication
 */
public function uniqueId(): string
{
    return $this->appointment->id . '_confirmation';
}

/**
 * How long the uniqueness lock should last
 */
public function uniqueFor(): int
{
    return 3600; // 1 hour
}
```

## Queue Configuration

```php
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class AppointmentConfirmation extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Appointment $appointment
    ) {
        // Route to specific queue
        $this->onQueue('emails');
    }
}
```

## Constructor Pattern

```php
public function __construct(
    public Appointment $appointment,
    protected ?string $recipientType = 'customer'
) {
    $this->onQueue('emails');
}
```

## EmailService Integration (EmailServiceChannel)

Notifications that use `EmailService::sendFromTemplate()` MUST use the custom
`EmailServiceChannel` instead of Laravel's built-in `'mail'` channel.
This prevents double-sending (EmailService sends + MailChannel sends).

```php
use App\Channels\EmailServiceChannel;
use App\Services\Email\EmailService;

public function via(object $notifiable): array
{
    return [EmailServiceChannel::class];
}

public function toEmailService(object $notifiable, EmailService $emailService): void
{
    $emailService->sendFromTemplate(
        TemplateKey::APPOINTMENT_CREATED->value,
        $notifiable->preferred_language ?? 'pl',
        $notifiable->email,
        ['customer_name' => $notifiable->name],
        ['notification' => 'AppointmentCreatedNotification']
    );
}
```

**When to use which channel:**
- `EmailServiceChannel::class` — notifications with DB templates, tracking, idempotency
- `'mail'` — simple one-off notifications (e.g., DataExportCompletedNotification)

## Multi-channel Support

```php
public function via(object $notifiable): array
{
    return [EmailServiceChannel::class];
}
```

## Naming Convention

- `{Entity}{Action}` - AppointmentConfirmation, BookingCancelled
- Customer variant: `AppointmentConfirmationCustomer`
- Admin variant: `AppointmentConfirmationAdmin`

## DocBlock Documentation

```php
/**
 * Notification sent to customer after successful booking
 *
 * Channels: email, sms (if consent)
 * Queue: emails
 * Unique for: 1 hour per appointment
 */
class AppointmentConfirmation extends Notification
```

## Strict Types

```php
<?php

declare(strict_types=1);

namespace App\Notifications;
```

## Testing Notifications

```php
// W testach
Notification::fake();

// Wykonaj akcję
$this->service->createAppointment($data);

// Asercje
Notification::assertSentTo(
    $user,
    AppointmentConfirmation::class
);
```

## Klucz bez szablonu = ZERO maila, nie gorszy mail

`EmailService::sendFromTemplate()` **rzuca**, gdy szablonu nie ma. Klient nie dostaje nic, wiersz
ląduje w `failed_jobs`, nikt tego nie widzi.

**Znalezione na żywo 2026-08-23:** `RENTAL_CANCELLED` był w enumie i w pełni podpięty (hook
`updated` na `Rental` → `RentalCancelled` → `SendRentalCancelledNotification`), a szablon nie
istniał w **żadnym seederze ani migracji**. Każde anulowanie wypożyczenia rzucało — na każdym
środowisku, także świeżym. Na UAT leżały dwie awarie `OrderCancelledNotification` tego samego
kształtu (16 i 19 sierpnia).

**Dodając powiadomienie mailowe:** dopisz szablon do `EmailTemplateSeeder` w **obu** językach
(`pl` i `en` — notyfikacje czytają `preferred_language ?? 'pl'`, więc użytkownik z `en` trafia na
angielski wiersz).

Strażnik: `tests/Feature/Notifications/EveryNotificationHasItsTemplateTest` — **wykrywa**
powiadomienia zamiast je wyliczać, więc nowa klasa jest objęta bez pamiętania o tym teście.
Sprawdza istnienie, **nie** renderowanie: nieznane `{{tokeny}}` zostają dosłownie, więc niepełny
payload dociera do klienta jako tekst. Na to jest osobny wzorzec per powiadomienie —
`RentalCancelledEmailTest`, `PasswordResetEmailTest::test_no_placeholder_survives_rendering`.

**Szablon dodany po instalacji nie dociera na wdrożone środowisko sam z siebie.**
`deploy-init.sh` sieje `EmailTemplateSeeder`, ale to skrypt pierwszej instalacji;
`deploy-update.sh` i `apply.sh` nie sieją szablonów w ogóle. To akcja operatora. Seeder jest
idempotentny, ale kluczuje po wierszu GLOBALNYM — ponowne zasianie nadpisze ręczne zmiany
globalnych szablonów z panelu (nadpisania tenanta to osobne wiersze, nietknięte).

## Idempotencja EmailService — nieudana wysyłka NIE jest stanem końcowym

`EmailService::sendFromTemplate()` deduplikuje po `message_key = md5(template:recipient:metadata)`.
Do 2026-08-03 zwracał istniejący rekord **niezależnie od statusu** — więc nieudana wysyłka blokowała
własne ponowienie na zawsze.

Najgorsze było sprzężenie z kolejką: serwis **rzuca** wyjątek po nieudanej wysyłce (celowo, żeby job
padł i Laravel go ponowił), ale **ponowienie trafiało w dedupe i kończyło się „sukcesem"** bez
wysłania czegokolwiek. Mechanizm odzyskiwania kolejki po cichu połykał maila — dlatego
`failed_jobs` było 0 przy nieudanych wysyłkach na produkcji.

Zasada, którą teraz egzekwuje `isRetryable()`:

| status | ponawiać? | dlaczego |
|---|---|---|
| `sent` | nie | stan końcowy, po to jest idempotencja |
| `bounced` | nie | werdykt odbiorcy; ponowienie psuje reputację nadawcy |
| `failed` | **tak** | zawiódł transport, odbiorca nie miał nic do powiedzenia |
| `pending` > 15 min | **tak** | wysyłka jest synchroniczna, więc to proces, który padł między utworzeniem wiersza a zapisem wyniku |

`email_sends.message_key` ma UNIQUE, więc ponowienie **aktualizuje istniejący wiersz**, nigdy nie
wstawia drugiego. Przy okazji czyści `error_message` i `sent_at`, żeby stary błąd nie przeżył
udanej próby.

**Pisząc nową ścieżkę wysyłki: nie kopiuj `if ($existing) return $existing;`.** Użyj
`isRetryable()`.

## `notify()` wewnątrz `DB::transaction()` → `ShouldQueueAfterCommit` (Incident 2026-08)

**Problem:** `config/queue.php` ma `'after_commit' => false` na WSZYSTKICH połączeniach (projektowy default). Notyfikacja bez `ShouldQueueAfterCommit` wywołana wewnątrz `DB::transaction()` jest wysyłana **natychmiast** — zanim transakcja się zatwierdzi. Jeśli coś PO `notify()` w tej samej transakcji padnie (np. masowy `update()`, kolejny zapis), odbiorca dostaje maila o czymś, czego nie ma w bazie.

**Fix:** notyfikacja implementuje `Illuminate\Contracts\Queue\ShouldQueueAfterCommit`:

```php
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

class SomeNotification extends Notification implements ShouldQueue, ShouldQueueAfterCommit
{
    use Queueable;
}
```

To odkłada dispatch joba `SendQueuedNotifications` do faktycznego commitu najbardziej zewnętrznej transakcji — a przy rollbacku job jest po cichu odrzucany. Zero zmian w miejscu wywołania `notify()`.

**Dlaczego to, a nie wyniesienie `notify()` poza transakcję:** jeśli transakcja jest szeroka (wiele locków, sprawdzeń dostępności, korekt finansowych) i treść powiadomienia zależy od danych mutowanych w jej środku, wyniesienie `notify()` wymaga odtwarzania stanu po commicie w każdym miejscu z osobna i nie chroni przyszłego `notify()` dodanego w tej samej transakcji później. `ShouldQueueAfterCommit` jest deklaratywne na klasie notyfikacji — chroni każde miejsce wywołania, obecne i przyszłe. Global `'after_commit' => true` w `config/queue.php` byłby zbyt szeroki — cichy zasięg na wszystko, co ktoś kiedykolwiek zakolejkuje, łącznie z rzeczami nigdy nie testowanymi pod tym kątem.

**Wzorzec odwrotny (nadal poprawny):** gdy transakcja jest wąska i nie zależy od niej treść powiadomienia — trzymaj `notify()` jawnie POZA `DB::transaction()`, tak jak `StartOrganizationOffboarding` (transakcja obejmuje wyłącznie zapis `lifecycle_state`, `notify()` jest już poza nią). Nie trzeba dodawać `ShouldQueueAfterCommit` tam, gdzie kod i tak już nie wysyła nic z wnętrza transakcji.

### Testowanie — `Notification::fake()` i `Queue::fake()` NIE dowodzą niczego tutaj

Oba fake'i **całkowicie omijają** ścieżkę `SendQueuedNotifications` → `Queue::push()` → `shouldDispatchAfterCommit()`:
- `NotificationFake::send()` woła `sendNow()` bezpośrednio, synchronicznie, niezależnie od `ShouldQueue`/`ShouldQueueAfterCommit` i stanu transakcji.
- `QueueFake::push()` zapisuje joba do wewnętrznej tablicy bez sprawdzania `shouldDispatchAfterCommit()`.

Test z `Notification::fake()` + `assertNothingSent()` po wymuszonym rollbacku przejdzie (lub padnie) **identycznie z fixem i bez niego** — nie ma mocy dowodowej.

**Właściwy sposób:** nie fake'uj Notification/Queue. Zamockuj prawdziwą granicę systemową (np. `EmailGatewayInterface` albo, gdy w teście jest realnie rozwiązany tenant i seed'owane szablony są global/NULL-org — patrz `email_templates` w `MEMORY.md` — jeden poziom wyżej: `EmailService`), i:
1. **Negatywny test:** owiń wywołanie w zewnętrzną `DB::transaction()`, rzuć wyjątek PO wywołaniu serwisu → assert, że mock NIGDY nie został wywołany (`shouldNotReceive`) + `assertDatabaseMissing`.
2. **Pozytywny test (kontrola):** to samo bez wymuszonego rollbacku → assert, że mock BYŁ wywołany dokładnie raz.
3. **Zweryfikuj mutacją:** cofnij `ShouldQueueAfterCommit`, potwierdź że negatywny test PADA (mock wywołany 1 raz zamiast 0) — inaczej test nie ma mocy dowodowej.

**RefreshDatabase + `DB::transaction()` w teście — działa poprawnie, ale nieoczywiście:** `RefreshDatabase` podmienia `db.transactions` na `Illuminate\Foundation\Testing\DatabaseTransactionsManager` (nie bazową klasę), która traktuje poziom **1** (własną owijającą transakcję testu) jako efektywny root — `afterCommitCallbacksShouldBeExecuted($level) { return $level === 1; }`. Dzięki temu `DB::transaction()` wywołane wewnątrz testu poprawnie odpala `ShouldQueueAfterCommit` callbacki od razu po swoim (pozornie tylko nested/SAVEPOINT) commicie — nie trzeba żadnego specjalnego triku. Bez tego callbacki nigdy by nie odpaliły podczas testu (znane, udokumentowane ograniczenie Laravela poza kontekstem testowym — zob. laravel/framework#35857, #48451, #48472). Ref: `RentalExtensionServiceTest::test_request_extension_notification_does_not_leave_the_app_when_the_wrapping_transaction_rolls_back()` i sąsiednie testy.

## `event()` w afterTransitionHooks() nie jest transakcyjny (pre-existing, 2026-08-12)

`OrderStatusStateMachine::transitionTo()` (kod vendora) zapisuje `status` + `state_histories`,
DOPIERO POTEM woła `afterTransitionHooks()` jako **osobny, późniejszy zapis** — nie w tej samej
transakcji DB. `event(new OrderConfirmed/OrderHandedOver/OrderReturned/OrderCancelled(...))`
w tych hookach kolejkuje job (`SendQueuedNotifications`) **synchronicznie** — push do brokera
(Redis) dzieje się inline, w tym samym stack call co hook. Gdy broker jest nieosiągalny, push
rzuca wyjątek, który wypada z `afterTransitionHooks()` prosto do `try/catch` w
`OrderResource`/`EditOrder` — admin widzi "Nie można zmienić statusu", mimo że status + kolumna
znacznika czasu **już się zapisały** chwilę wcześniej. Pre-existing dla `confirm`/`cancel`,
`feature/handover-return-emails` tylko podwaja powierzchnię (dwie kolejne dyspozycje eventów w
tym samym niezatransakcjonowanym miejscu), nie wprowadza problemu. Pełny opis:
`app/docs/features/cart-order-system.md` → "Known limitation — status write and timestamp write
are not atomic".

## Wstawianie markupu do html_body — `TrustedHtml` (2026-08-14)

`EmailTemplate::render()` HTML-escapuje KAŻDĄ podstawianą wartość domyślnie — `html_body` edytuje
tenant-admin, więc żadna zmienna nie może przemycić własnego znacznika. Jeśli Twoja notyfikacja
buduje fragment markupu do wstawienia (np. tabelę pozycji zamówienia), owiń go w
`App\Support\Email\TrustedHtml` w miejscu, gdzie string jest gotowy:

```php
use App\Support\Email\TrustedHtml;

return ['items_list_html' => new TrustedHtml($itemsListHtml)];
```

**Zaufanie jest per-WARTOŚĆ, nie per-nazwa zmiennej** — nie ma listy dozwolonych kluczy w
`EmailTemplate` do zsynchronizowania. Ten sam klucz przekazany jako zwykły string (np. przez inną
notyfikację) nadal jest escapowany. `renderSubject()`/`renderText()` zawsze `strip_tags()`ują
`TrustedHtml` — temat i wersja tekstowa nie mają legalnego zastosowania dla znaczników.

**Warunek bezpieczeństwa leży PRZED konstruktorem, nie w nim:** każde pole interpolowane w
środku owijanego stringa (np. nazwa usługi ustawiana przez tenant-admina) musi być
`htmlspecialchars()`-owane w Twoim kodzie PRZED sklejeniem z resztą markupu — `TrustedHtml` samo
w sobie niczego nie sanityzuje, tylko wyłącza escaping wynikowego stringa jako całości. Wzorzec:
`OrderPaidNotification::buildRentalVariables()`.

## `renderSubject()` neutralizuje control characters w wynikowym stringu (2026-08-14)

`EmailTemplate::renderSubject()` (`escape: false`, patrz `TrustedHtml` wyżej — subject nigdy nie
przechodzi przez `e()`) nie chroniło przed CR/LF. Wartość podstawiana za `{{token}}` (np. imię
klienta z checkoutu, walidowane tylko `['nullable','string','max:100']`) mogła zawierać
`\r\nBcc: ofiara@example.com` i lądowała w temacie maila bajt w bajt — klasyczny wektor header
injection, ścieżka osiągalna przez klienta bez udziału admina.

**Dziś nieeksploatowalne, ale łata jest zasadna:** Symfony Mime neutralizuje to samo (regex
`tokenNeedsEncoding()` łapie `\r\n`, `QpMimeHeaderEncoder` koduje jako `=?utf-8?Q?...?=` w
złożonym Subject). Ale to obrona pożyczona — żyje w warstwie transportu (`SmtpMailer`), nie tam,
gdzie kod wie, że wartość jest linią tematu. `EmailGatewayInterface` istnieje właśnie po to, żeby
transport był wymienialny; dostawca HTTP-API albo `mail()` fallback nie odziedziczy encodingu
Symfony.

`EmailTemplate::sanitizeSubject()` (private) neutralizuje na **finalnym wyrenderowanym stringu**,
nie per-wartość — to samo pokrywa newline wklejony bezpośrednio w SZABLON tematu przez
tenant-admina (per-wartość fix by to pominął). Usuwa cały zakres C0 control chars + DEL
(`[\x00-\x1F\x7F]`, w tym `\r`, `\n`, `\t`) — bezpieczne bez `/u`, bo to pojedyncze bajty ASCII,
nigdy nie występujące wewnątrz wielobajtowej sekwencji UTF-8 (polskie znaki diakrytyczne
nietknięte). Run kolejnych control chars kolapsuje do JEDNEJ spacji (`"a\r\n\r\nb"` → `"a b"`,
nie `"a    b"`), całość `trim()`owana.

**`renderText()` celowo NIE dostał tej samej obróbki** — `text_body` to `text/plain`, gdzie
newline jest legalną treścią (podział akapitów), nie wektorem ataku na nagłówek.

**Poza zakresem tej zmiany:** walidacja `SubmitCheckoutRequest` (`customer_first_name`/
`customer_last_name` nadal `['nullable','string','max:100']`, bez ograniczenia control chars) —
osobna decyzja, nierozstrzygnięta.

## Dodanie zmiennej do buildera NIE wymaga migracji szablonu

`EmailTemplate::substitutePlaceholders()` zamienia WYŁĄCZNIE tokeny `{{key}}` faktycznie
obecne w treści (`preg_replace_callback` na `$template`, nie na `$data`) — klucz w tablicy
zmiennych, którego żaden zasiany szablon nie referencuje, jest po prostu ignorowany, zero
efektu ubocznego. Bezpiecznie dokładać nowe zmienne do buildera (`buildRentalVariables()` i
podobne) **pod przyszłą edycję treści**, bez migracji zmieniającej `html_body`/`text_body`
istniejących wierszy — migracja szablonu jest potrzebna dopiero, gdy nowy token ma faktycznie
pojawić się w treści (Faza 6 krok 6.5: `pickup_location_name`/`pickup_location_address`
dodane do `BuildsOrderRentalEmailVariables` bez dotykania żadnego wiersza `email_templates`).

## Branded layout — kontrakt (2026-09-20)

Drugi, bezpośredni użytkownik widoku: `DataExportCompletedNotification` (kanał `mail`, zmienne marki policzone w żądaniu).
Zmieniasz zmienne layoutu = popraw oba miejsca.

`EmailService::sendFromTemplate()` przyjmuje opcjonalny `?Organization $organization`. Gdy
podany, `App\Support\Email\EmailBrandedLayout::wrap()` owija wyrenderowany `html_body` w
`resources/views/emails/branded-layout.blade.php` (logo/kolor marki w nagłówku, dane
kontaktowe w stopce) **PRZED** zapisem do `email_sends.body_html` i wysyłką — żaden
zapisany `email_templates.html_body`/`text_body` nie jest dotykany, nadpisanie tenanta
nadal renderuje się bez zmian, tylko wewnątrz wspólnej powłoki.

**Zawsze przekazuj `$order->organization` (albo analogiczny jawny tenant), NIGDY nie
polegaj na ambiencie** — `EmailService` biegnie w workerze Horizon bez requestu, więc
`SettingsManager::get()`/`headerLogo()`/`brandColor()` (wszystkie oparte o
`TenantFeature::currentTenant()`) zwrócą wartości dla ŻADNEGO tenanta. Użyj
`SettingsManager::emailBrandingFor(?Organization)` — wariant jawny, wzorowany na
`getForOrganization()`/`contactDetailsFor()`.

**`$organization === null` NIE znaczy "brandingiem platformy"** — code review złapał
dokładnie ten regres (2026-09-20, przed shipem): `wrap()` był bezwarunkowy, więc KAŻDY
caller bez jawnego tenanta (wtedy: 20 z 28 miejsc) dostawał `emailBrandingFor(null)` →
`config('app.name')` = "Registro" wpisane w widoczny nagłówek/stopkę maila do klienta
tenanta. Fix: `EmailService::sendFromTemplate()` woła `wrap()` TYLKO gdy
`$organization !== null`; w przeciwnym razie treść leci nieowinięta, bajt w bajt jak przed
istnieniem tego parametru (`tests/Feature/Notifications/UnbrandedSendsAreByteIdenticalTest.php`
pinuje to dosłownie). Test-strażnik nie może asertować wyłącznie `subject` —
`PasswordResetEmailTest::test_the_email_carries_the_tenants_name_not_the_platforms()`
przeszedł przez ten regres niezauważenie, dopóki nie dopisano asercji na `body_html`.

**`$organization` to OSTATNI parametr, zawsze jako named argument (`organization: $x`)**
— nie przed `$type`. Wcześniejsza kolejność (`$organization` przed `$type`) pozwoliłaby
przyszłemu pozycyjnemu `$type` po cichu związać się z `$organization` (typy się nie zgadzają
dopiero w runtime — `string` vs `?Organization` — ale błąd łapie się dopiero przy
pierwszym callerze, który faktycznie poda `$type`). Wszystkie 20+ miejsc wywołujących
`sendFromTemplate()` z tenantem używają `organization: ...`, nigdy pozycyjnie.

**Rodziny callerów — kto dostaje branding, kto zostaje goły, i dlaczego:**

| Sposób ustalenia tenanta | Przykłady | Mechanizm |
|---|---|---|
| Relacja modelu (`BelongsToOrganization`) | `Appointment*`, `RentalCancelled`, `ProcessRemindersJob` | `$model->organization` |
| Przez zagnieżdżony model | `RentalExtension{Approved,Rejected,Requested}` | `$req->order->organization` |
| Właściwość konstruktora, która JEST organizacją | `TenantWelcomeNotification` | `$this->organization` |
| Wątek zdarzenia (Event → Notification) | `UserRegistered`→`UserRegisteredNotification`, `AdminCreatedUser`→`AdminCreatedUserNotification` | tenant znany SYNCHRONICZNIE w miejscu dispatch (request/panel Filament), niesiony przez event |

**Świadomie BEZ brandingu (`organization` zawsze `null`), z udokumentowanym powodem
w klasie/joba:**
- `PasswordResetNotification` — brak bezpiecznego sposobu ustalenia tenanta bez ambientu
  (patrz jej własny docblock).
- `ServiceAreaAvailableNotification` — wciąż bez brandingu, choć `service_area_waitlist` MA
  już `organization_id` (od 2026-11-07; wcześniej brakowało go przez literówkę
  `service_area_waitlists` w migracji). Przełączenie na `$this->waitlist->organization` zmienia
  wygląd maila (i `UnbrandedSendsAreByteIdenticalTest`) — osobne zadanie.
- `NewTenantRegisteredNotification` — odbiorcą jest operator PLATFORMY, nie tenant;
  branding cudzym logo byłby odwrotnością intencji.
- `SendAdminDigestJob` — agregat WSZYSTKICH tenantów naraz, brak jednej organizacji.
- `TestEmail`/`TestEmailFlowCommand` — narzędzia dev, brak `--tenant`.
- `registro:password-setup-link` (CLI) — użytkownik może należeć do WIELU organizacji,
  brak bezpiecznego wyboru jednej (w przeciwieństwie do 2 miejsc Filamentowych
  dispatchujących ten sam `AdminCreatedUser`, które MAJĄ rozwiązany tenant panelu).

**`EmailTemplate::resolveActive()` ma ten sam opcjonalny parametr** — nadpisanie szablonu
przez tenanta wcześniej NIGDY nie działało w prawdziwym workerze kolejki (dokumentowane
jako świadome ograniczenie w `PasswordResetNotification`'s docblock), bo też opierało się
wyłącznie o ambient `currentTenant()`. Każdy caller `sendFromTemplate()`, który już ma
`Organization` pod ręką (do brandingu albo z innego powodu), automatycznie odblokowuje
poprawne nadpisanie szablonu dla tego samego wywołania — zero dodatkowego kodu.

**`html_body` bywa PEŁNYM dokumentem** (tenant-editable) — `wrap()` wykrywa `<html` w treści
i NIE owija drugi raz (uniknięcie `<html>` w `<html>`).

## Mail o zamówieniu: kroki i adres (2027-01-02)

Każda notyfikacja o `Order` używa traitu `ShowsOrderSteps`: `rememberSteps($order)` w konstruktorze (worker czyta zamówienie
od nowa, a ono mogło pójść dalej), `steps: $this->stepsFor(OrderParty::…)` przy wysyłce, `customerAddress()` zamiast
`$notifiable->email` i `customerName()` zamiast sklejania imienia. Pilnuje tego `OrderStepsInMessagesTest`. Nowy krok
zamówienia to wpis w `OrderJourney::stepsOf()` i jego zdania w `lang/{pl,en}/order_steps.php`, nie tekst w szablonie. Do klienta
zawsze bezosobowo („prosimy o…”), nigdy na „Ty” ani „Państwo”; wyjątek: klient bez nazwiska, `orders.nameless_customer` (`FormalOrderEmailTemplatesMigrationTest`). Właściwość dodana do notyfikacji musi mieć wartość
domyślną: wiadomości z kolejki sprzed wdrożenia jej nie mają. Opis: `app/docs/features/order-notifications.md`.

## Nowy odbiorca istniejącej notyfikacji = sprawdź czy szablon niesie potrzebne dane

`OrderAcceptedOfflineNotification` (customer-only) dostał `$recipientType='admin'` reużywający
`admin-new-order` (ten sam klucz co `OrderPaidNotification`'s admin branch) zamiast nowego
klucza — bo treść "nowe zamówienie wymaga Twojej uwagi" jest prawdziwa niezależnie od metody
rozliczenia. Nowy klucz miałby sens tylko, gdyby istniejący ZAKŁADAŁ coś nieprawdziwego dla
nowego kontekstu (dokładnie to uzasadnia `order-accepted-offline` vs `order-paid` po stronie
klienta — "zostało opłacone" byłoby fałszem). Reużywając klucza dla nowego wywołania: sprawdź,
czy treść szablonu ma WSZYSTKIE tokeny, których potrzebuje NOWY caller — `admin-new-order`
nie miał `{{items_list_html}}`/`{{pickup_address}}`, więc migracja danych wzbogaciła treść
(exact-match wzorzec z `2026_08_14_100000_fix_order_paid_pickup_html_separator.php`), zanim
nowy caller zaczął wysyłać te zmienne.

## Istniejące Notifications (reference)

**EmailServiceChannel (DB templates + tracking):**
- `AppointmentCreatedNotification` - potwierdzenie rezerwacji
- `AppointmentCancelledNotification` - anulowanie
- `AppointmentRescheduledNotification` - zmiana terminu
- `UserRegisteredNotification` - rejestracja
- `PasswordResetNotification` - reset hasła
- `AdminCreatedUserNotification` - setup hasła dla admin-created users
- `OrderAcceptedOfflineNotification`, `OrderPaidNotification`, `OrderConfirmedNotification`,
  `OrderHandedOverNotification`, `OrderReturnedNotification`, `OrderCancelledNotification` -
  cykl życia zamówienia (wynajem); pierwsze dwa mają `$recipientType` (customer/admin), patrz
  `app/docs/features/order-notifications.md`
- `RentalReturnDueSoonNotification`, `RentalReturnOverdueNotification` - przypomnienia o zwrocie
  sprzętu (dzień przed `order_items.end_date` / po nim), wysyłane przez
  `ProcessRentalReturnRemindersJob` (osobny job, NIE `reminder_configs`/`ReminderLog` —
  `order_items.end_date` to kolumna typu `date`, appointmenty potrzebują godzinowego
  bufora, wynajem nie). Dedup przez `EmailService`'s `message_key`, jak reszta Order
  notifications, nie osobna tabela logów. Patrz `app/docs/features/rental-return-reminders.md`
  po pełne uzasadnienie decyzji projektowej.

**Standard MailChannel (MailMessage):**
- `DataExportCompletedNotification` - eksport danych RODO

## `EmailService`: ta sama wiadomość drugi raz nie wychodzi

Klucz idempotencji to szablon + odbiorca + metadane. Wiadomość, którą użytkownik może wywołać ponownie (link weryfikacyjny,
potwierdzenie), dostaje w metadanych coś unikalnego dla żądania, inaczej drugie wysłanie jest po cichu pomijane. Tak do 2027-01-02 działał reset hasła: link przychodził
raz w życiu konta (`PasswordResetEmailTest::test_every_request_sends_its_own_link_not_only_the_first_one_ever`). Metody
`EmailService::send()` nie ma: używaj `sendFromTemplate()`. Wołanie nieistniejącej przetrwało miesiące, bo ścieżki nikt nie testował.

Kto wysyła na adres podany przez użytkownika, ten dodaje limit i czyści pola, które ten użytkownik sam wpisał (imię z linkiem
= phishing z poczty wypożyczalni). Wzór: `ProfileService`, limiter `profile-email-change`.
