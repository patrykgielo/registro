<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\DesignHub;
use App\Filament\Pages\SystemSettings;
use App\Http\Middleware\ResolveTenant;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Organization;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Support\Settings\SettingsManager;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Component;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Saving a tab writes every field of the tab, so a field without a stored row has to show the value
 * the application uses (app/docs/features/system-settings.md, "Defaults").
 */
class SettingsFormDefaultsTest extends TestCase
{
    use RefreshDatabase;

    private const TERMS = 'Akceptuję Regulamin Wypożyczalni i zapoznałem/am się z warunkami najmu sprzętu.';

    private const RODO = 'Wyrażam zgodę na przetwarzanie moich danych osobowych przez {org_name} w celu realizacji umowy najmu zgodnie z art. 6 ust. 1 lit. b) RODO. Dane będą przechowywane przez 5 lat od zakończenia umowy.';

    private const WITHDRAWAL = 'Przyjmuję do wiadomości, że w związku z określeniem terminów wynajmu (art. 38 ust. 1 pkt 12 Ustawy o Prawach Konsumenta) nie przysługuje mi prawo odstąpienia od umowy na odległość.';

    private const DEPOSIT = 'Kaucja pobierana gotówką / kartą przy odbiorze sprzętu. Zwracana po oddaniu sprzętu w stanie nienaruszonym.';

    private const DEFAULTED_KEYS = [
        'general.vat_rate',
        'booking.booking_enabled',
        'auth.registration_enabled',
        'design.use_logo_in_emails',
        'design.use_color_in_emails',
        'sms.enabled',
        'sms.send_booking_confirmation',
        'sms.send_admin_confirmation',
        'checkout.settlement_online_enabled',
        'checkout.settlement_offline_enabled',
        'checkout.offline_reservation_hold_hours',
        'checkout.terms_label',
        'checkout.rodo_label',
        'checkout.withdrawal_label',
        'checkout.deposit_policy_note',
    ];

    private Organization $org;

    private User $admin;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        // 'both', so that the booking switch is not forced off by the company type.
        $this->org = Organization::factory()->equipmentRental()->create(['booking_type' => 'both']);
        $this->org->enableModule('design');
        // Only the settings of visible tabs are filled and saved.
        $this->org->enableModule('bookings');
        $this->org->enableModule('communication');

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->admin->organizations()->attach($this->org->id);

        $this->configureP24(true);

        // No stored row at all: the state of a company that never saved anything.
        Setting::withoutGlobalScope('organization')->delete();
    }

    public function test_a_tab_saved_after_the_shop_read_the_settings_keeps_every_default(): void
    {
        $this->shopReadsSettings();

        $this->saveCheckoutTab();

        $settings = app(SettingsManager::class);

        $this->assertTrue($settings->isOfflineSettlementEnabled(), 'pay on pickup must stay on');
        $this->assertTrue($settings->isOnlineSettlementEnabled(), 'online payment must stay on');
        $this->assertSame(48, $settings->offlineReservationHoldHours());
    }

    public function test_the_checkout_page_shows_the_default_consent_texts_after_an_untouched_save(): void
    {
        $this->fillCart();

        $before = $this->checkoutPageText();
        $this->saveCheckoutTab();
        $after = $this->checkoutPageText();

        foreach ([self::TERMS, $this->rodoFor($this->org), self::WITHDRAWAL, self::DEPOSIT] as $text) {
            $this->assertStringContainsString($text, $before);
            $this->assertStringContainsString($text, $after);
        }

        $this->assertStringContainsString('{org_name}', (string) $this->storedValue('rodo_label'));
    }

    public function test_saving_the_booking_tab_keeps_booking_and_registration_on(): void
    {
        $this->shopReadsSettings();

        $this->actingAsAdmin();
        Livewire::test(SystemSettings::class)
            ->set('data.booking.business_hours_start', '09:00')
            ->set('data.booking.business_hours_end', '18:00')
            ->set('data.booking.slot_interval_minutes', 30)
            ->set('data.booking.advance_booking_hours', 24)
            ->set('data.booking.cancellation_hours', 24)
            ->set('data.booking.max_service_duration_minutes', 480)
            ->call('saveBookingSettings')
            ->assertHasNoErrors();

        $this->assertTrue(app(SettingsManager::class)->isBookingEnabled());
        $this->assertTrue(app(SettingsManager::class)->isRegistrationEnabled());
    }

    public function test_saving_the_sms_tab_keeps_the_sms_switches_on(): void
    {
        $this->actingAsAdmin();
        Livewire::test(SystemSettings::class)
            ->set('data.sms.service', 'pl')
            ->set('data.sms.sender_name', 'Firma')
            ->set('data.sms.daily_limit', 500)
            ->set('data.sms.monthly_limit', 10000)
            ->set('data.sms.alert_threshold', 80)
            ->set('data.sms.alert_email', 'alerty@example.test')
            ->call('saveSmsSettings')
            ->assertHasNoErrors();

        $sms = app(SettingsManager::class)->group('sms');

        $this->assertTrue($sms['enabled']);
        $this->assertTrue($sms['send_booking_confirmation']);
        $this->assertTrue($sms['send_admin_confirmation']);
        $this->assertFalse($sms['test_mode']);
    }

    public function test_the_editors_are_given_html_for_defaults_and_for_plain_stored_texts(): void
    {
        // A platform row as SettingSeeder writes it, a company row, and two keys left to the defaults.
        Setting::withoutEvents(fn () => Setting::create([
            'organization_id' => null, 'group' => 'checkout', 'key' => 'terms_label', 'value' => ['Regulamin platformy.'],
        ]));
        $this->store('checkout', 'deposit_policy_note', 'Kaucja <a href="/kaucja">tutaj</a>.');
        $this->actingAsAdmin();

        $checkout = (new ReflectionMethod(SystemSettings::class, 'formData'))->invoke(new SystemSettings)['checkout'];

        $this->assertSame('<p>Regulamin platformy.</p>', $checkout['terms_label']);
        $this->assertSame('<p>Kaucja <a href="/kaucja">tutaj</a>.</p>', $checkout['deposit_policy_note']);
        $this->assertSame('<p>'.self::RODO.'</p>', $checkout['rodo_label']);
        $this->assertSame('<p>'.self::WITHDRAWAL.'</p>', $checkout['withdrawal_label']);
    }

    public function test_saving_the_general_tab_keeps_the_vat_rate(): void
    {
        $this->saveGeneralTab();

        $this->assertSame(23, app(SettingsManager::class)->vatRate());
    }

    public function test_a_vat_rate_saved_blank_is_read_as_the_default(): void
    {
        $this->store('general', 'vat_rate', null);

        $this->assertSame(23, $this->asTenant(fn () => app(SettingsManager::class)->vatRate()));

        $this->saveGeneralTab();

        $this->assertSame(23, app(SettingsManager::class)->vatRate());
    }

    public function test_a_vat_rate_of_zero_stays_zero(): void
    {
        $this->store('general', 'vat_rate', 0);

        $this->saveGeneralTab();

        $this->assertSame(0, app(SettingsManager::class)->vatRate());
    }

    public function test_the_deposit_note_is_not_a_paragraph_inside_a_paragraph(): void
    {
        $this->store('checkout', 'deposit_policy_note', '<p>Kaucja w gotówce.</p>');
        $this->fillCart();
        $this->actingAs($this->customer);

        $html = $this->get(route('checkout.show'))->assertOk()->getContent();

        $this->assertStringContainsString('<p>Kaucja w gotówce.</p>', $html);
        $this->assertDoesNotMatchRegularExpression('/<p\b[^>]*>\s*<p\b/', $html);
    }

    /** @return array<string, array{0: string}> */
    public static function blankTexts(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'empty paragraph' => ['<p></p>'],
            'whitespace' => ["  \n "],
            'non-breaking spaces' => ["<p>&nbsp;\u{00A0}</p><p><br></p>"],
        ];
    }

    #[DataProvider('blankTexts')]
    public function test_rows_saved_blank_are_read_and_shown_as_the_default(mixed $blank): void
    {
        foreach (['terms_label', 'rodo_label', 'withdrawal_label'] as $key) {
            $this->store('checkout', $key, $blank);
        }
        $this->store('checkout', 'offline_reservation_hold_hours', null);
        $this->store('checkout', 'deposit_policy_note', '<p></p>');
        $this->fillCart();

        $this->assertSame(48, $this->asTenant(fn () => app(SettingsManager::class)->offlineReservationHoldHours()));

        $page = $this->checkoutPageText();
        foreach ([self::TERMS, $this->rodoFor($this->org), self::WITHDRAWAL] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        $this->assertStringNotContainsString(self::DEPOSIT, $page);

        $this->saveCheckoutTab();

        $this->assertStringContainsString(self::TERMS, $this->plain((string) $this->storedValue('terms_label')));
        $this->assertStringContainsString(self::RODO, $this->plain((string) $this->storedValue('rodo_label')));
        $this->assertStringContainsString(self::WITHDRAWAL, $this->plain((string) $this->storedValue('withdrawal_label')));
        $this->assertSame(48, (int) $this->storedValue('offline_reservation_hold_hours'));
        // The note is optional: a company that wants none keeps none.
        $this->assertSame('', trim($this->plain((string) $this->storedValue('deposit_policy_note'))));
    }

    public function test_a_stored_off_is_respected(): void
    {
        $this->store('checkout', 'settlement_online_enabled', false);
        $this->store('checkout', 'settlement_offline_enabled', false);
        $this->store('booking', 'booking_enabled', false);
        $this->store('auth', 'registration_enabled', false);
        $this->store('design', 'use_logo_in_emails', false);
        $this->store('design', 'use_color_in_emails', false);

        $this->saveCheckoutTab();
        Livewire::test(DesignHub::class)
            // Required by the same group and unrelated to the two switches.
            ->set('data.design.font_family', 'inter')
            ->call('saveEmailBrandingSettings')
            ->assertHasNoErrors();

        $settings = app(SettingsManager::class);

        $this->assertFalse($settings->isOfflineSettlementEnabled());
        $this->assertFalse($settings->isOnlineSettlementEnabled());
        $this->assertFalse($settings->isBookingEnabled());
        $this->assertFalse($settings->isRegistrationEnabled());
        $this->assertFalse($settings->useLogoInEmails());
        $this->assertFalse($settings->useColorInEmails());
    }

    public function test_the_online_switch_stays_on_when_p24_is_not_configured(): void
    {
        $this->configureP24(false);

        $this->saveCheckoutTab();

        $this->assertTrue((bool) $this->storedValue('settlement_online_enabled'));
        $this->assertFalse(app(SettingsManager::class)->isOnlineSettlementEnabled());
    }

    /** @return array<string, array{0: class-string, 1: string}> */
    public static function defaultedFields(): array
    {
        $fields = [];

        foreach (self::DEFAULTED_KEYS as $path) {
            $page = str_starts_with($path, 'design.') ? DesignHub::class : SystemSettings::class;
            $fields[$path] = [$page, $path];
        }

        return $fields;
    }

    public function test_every_default_is_covered_by_the_form_check(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(SettingsManager::DEFAULTS), self::DEFAULTED_KEYS);
    }

    #[DataProvider('defaultedFields')]
    public function test_the_form_shows_the_value_the_application_uses(string $page, string $path): void
    {
        $this->actingAsAdmin();

        $shown = $this->formValue(Livewire::test($page), $path);
        $settings = app(SettingsManager::class);

        $used = match ($path) {
            'general.vat_rate' => $settings->vatRate(),
            'booking.booking_enabled' => $settings->isBookingEnabled(),
            'auth.registration_enabled' => $settings->isRegistrationEnabled(),
            'design.use_logo_in_emails' => $settings->useLogoInEmails(),
            'design.use_color_in_emails' => $settings->useColorInEmails(),
            // SmsService, ProcessRemindersJob and AppServiceProvider read the group.
            'sms.enabled' => $settings->group('sms')['enabled'] ?? SettingsManager::DEFAULTS[$path],
            'sms.send_booking_confirmation' => $settings->group('sms')['send_booking_confirmation'] ?? SettingsManager::DEFAULTS[$path],
            'sms.send_admin_confirmation' => $settings->group('sms')['send_admin_confirmation'] ?? SettingsManager::DEFAULTS[$path],
            'checkout.settlement_online_enabled' => $settings->isOnlineSettlementEnabled(),
            'checkout.settlement_offline_enabled' => $settings->isOfflineSettlementEnabled(),
            'checkout.offline_reservation_hold_hours' => $settings->offlineReservationHoldHours(),
            'checkout.terms_label' => $settings->consentText('terms_label'),
            'checkout.rodo_label' => $settings->consentText('rodo_label'),
            'checkout.withdrawal_label' => $settings->consentText('withdrawal_label'),
            'checkout.deposit_policy_note' => $settings->depositPolicyNote(),
        };

        if (is_string($used)) {
            $this->assertSame($this->plain($used), $this->plain((string) $shown));
        } else {
            $this->assertEquals($used, $shown);
        }
    }

    private function formValue(Testable $page, string $path): mixed
    {
        foreach ($page->instance()->form->getFlatComponents(withHidden: true) as $component) {
            if ($component instanceof Component && $component->hasStatePath() && $component->getStatePath() === "data.{$path}") {
                return $component->getState();
            }
        }

        $this->fail("No field for {$path}");
    }

    private function configureP24(bool $configured): void
    {
        config([
            'przelewy24.merchant_id' => $configured ? 12345 : null,
            'przelewy24.reports_key' => $configured ? 'key' : null,
            'przelewy24.crc' => $configured ? 'crc' : null,
        ]);
    }

    private function actingAsAdmin(): void
    {
        $this->actingAs($this->admin);
        // Survives Livewire::test()'s request swap, unlike a request attribute.
        Filament::setTenant($this->org);
    }

    private function saveCheckoutTab(): void
    {
        $this->actingAsAdmin();

        Livewire::test(SystemSettings::class)
            ->call('saveCheckoutSettings')
            ->assertHasNoErrors();
    }

    private function saveGeneralTab(): void
    {
        $this->actingAsAdmin();

        Livewire::test(SystemSettings::class)
            // Required, and without any row there is nothing to fill it with.
            ->set('data.general.app_name', 'Firma')
            ->call('saveGeneralSettings')
            ->assertHasNoErrors();
    }

    private function asTenant(callable $callback): mixed
    {
        $this->actingAsAdmin();

        return $callback();
    }

    private function shopReadsSettings(): void
    {
        $this->asTenant(function (): void {
            $settings = app(SettingsManager::class);
            $settings->availableSettlementMethods();
            $settings->offlineReservationHoldHours();
            $settings->isBookingEnabled();
            $settings->isRegistrationEnabled();
        });
    }

    private function store(string $group, string $key, mixed $value): void
    {
        Setting::withoutEvents(fn () => Setting::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->org->id, 'group' => $group, 'key' => $key],
            ['value' => [$value]],
        ));
    }

    private function storedValue(string $key): mixed
    {
        $row = Setting::withoutGlobalScope('organization')
            ->where('organization_id', $this->org->id)
            ->where('group', 'checkout')
            ->where('key', $key)
            ->firstOrFail();

        return $row->value[0] ?? null;
    }

    private function fillCart(): void
    {
        $customer = User::factory()->create();
        $cart = Cart::factory()->active()->create(['user_id' => $customer->id, 'organization_id' => $this->org->id]);
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'deposit_amount' => 200,
            'quantity_total' => 5,
        ]);
        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'service_id' => $service->id,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'quantity' => 1,
            'rental_days' => 3,
            'unit_price' => 100.00,
            'total_price' => 300.00,
        ]);

        $this->customer = $customer;

        $org = $this->org;
        $this->app->bind(ResolveTenant::class, fn () => new class($org)
        {
            public function __construct(private Organization $org) {}

            public function handle($request, $next)
            {
                $request->attributes->set('tenant', $this->org);

                return $next($request);
            }
        });
    }

    private function checkoutPageText(): string
    {
        $this->actingAs($this->customer);

        return $this->plain($this->get(route('checkout.show'))->assertOk()->getContent());
    }

    private function rodoFor(Organization $org): string
    {
        return str_replace('{org_name}', $org->name, self::RODO);
    }

    private function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);

        return trim((string) preg_replace('/[\s\x{00a0}]+/u', ' ', $text));
    }
}
