<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\DesignHub;
use App\Filament\Pages\SystemSettings;
use App\Models\Organization;
use App\Models\Setting;
use App\Models\User;
use App\Services\Sms\SmsService;
use App\Support\Settings\SettingsManager;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Component;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The whole form state is sent to the browser, so a settings page may hold only what its user can see
 * (app/docs/features/system-settings.md, "A hidden tab does not exist in the page").
 */
class SettingsHiddenGroupsTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_VALUES = [
        'email.smtp_host' => 'poczta.platforma.test',
        'email.smtp_username' => 'login-platformy',
        'email.smtp_password' => 'haslo-platformy',
        'sms.alert_email' => 'alerty@platforma.test',
        'account.closure_request_email' => 'zamkniecia@platforma.test',
        'prelaunch.message' => 'tekst-platformy',
        // A group the company sees, but a key without a field.
        'contact.internal_note' => 'notatka-platformy',
    ];

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super-admin', 'admin', 'staff'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->org->enableModule('design');
        $this->admin = $this->userWithRole('admin');

        Setting::withoutGlobalScope('organization')->delete();

        foreach (self::PLATFORM_VALUES as $path => $value) {
            app(SettingsManager::class)->setGlobal($path, $value);
        }
    }

    public function test_the_page_state_holds_only_the_groups_of_visible_tabs(): void
    {
        $page = $this->openAs($this->admin, SystemSettings::class);

        $this->assertEqualsCanonicalizing(
            ['general', 'map', 'contact', 'appearance', 'marketing', 'cms', 'integrations', 'checkout', 'rentals'],
            array_keys($page->get('data')),
        );
        $this->assertNoPlatformValues(json_encode($page->snapshot, JSON_THROW_ON_ERROR));
    }

    public function test_the_brand_page_state_holds_only_its_own_groups(): void
    {
        $page = $this->openAs($this->admin, DesignHub::class);

        $this->assertEqualsCanonicalizing(['appearance', 'design'], array_keys($page->get('data')));
        $this->assertNoPlatformValues(json_encode($page->snapshot, JSON_THROW_ON_ERROR));
    }

    /** A field without a rule would open empty, and saving its tab would store the emptiness. */
    public function test_every_field_has_a_rule(): void
    {
        $this->org->update(['booking_type' => 'both']);
        $this->org->enableModule('bookings');
        $this->org->enableModule('communication');

        foreach ([SystemSettings::class, DesignHub::class] as $class) {
            $page = $this->openAs($this->admin, $class)->instance();
            $groups = (new ReflectionMethod($page, 'getSettingsGroups'))->invoke($page);
            $fields = 0;

            foreach ($page->getSchema('form')->getFlatComponents(withHidden: true) as $component) {
                if (! $component instanceof Component || ! $component->hasStatePath()) {
                    continue;
                }

                if (preg_match('/^data\.([a-z_]+)\.([a-z_]+)$/', $component->getStatePath(), $path) !== 1) {
                    continue;
                }

                $this->assertArrayHasKey($path[2], $groups[$path[1]]['rules'], "{$path[1]}.{$path[2]}");
                $fields++;
            }

            $this->assertGreaterThan(5, $fields);
        }
    }

    /** @return array<string, array{string, string, mixed}> */
    public static function hiddenTabSaves(): array
    {
        return [
            'e-mail' => ['saveEmailSettings', 'email.smtp_host', 'obcy.test'],
            'sms' => ['saveSmsSettings', 'sms.alert_email', 'obcy@example.test'],
            'booking' => ['saveBookingSettings', 'booking.booking_enabled', true],
            'registration' => ['saveBookingSettings', 'auth.registration_enabled', false],
        ];
    }

    #[DataProvider('hiddenTabSaves')]
    public function test_a_hidden_tab_cannot_be_saved_by_hand(string $method, string $path, mixed $value): void
    {
        $this->openAs($this->admin, SystemSettings::class)
            ->set("data.{$path}", $value)
            ->call($method)
            ->assertNotified('Te ustawienia nie są dostępne');

        $this->assertSame(0, $this->ownRows());
    }

    public function test_a_group_cannot_be_named_by_the_browser(): void
    {
        $page = $this->openAs($this->admin, SystemSettings::class);

        $this->expectException(MethodNotFoundException::class);

        $page->call('saveSettingsGroup', 'general');
    }

    public function test_the_test_buttons_of_hidden_tabs_send_nothing(): void
    {
        $this->admin->forceFill(['phone_e164' => '+48600100200'])->save();
        Mail::shouldReceive('raw')->never();
        $this->mock(SmsService::class)->shouldNotReceive('sendTestSms');

        $this->openAs($this->admin, SystemSettings::class)
            ->call('testEmailConnection')
            ->assertNotified('Te ustawienia nie są dostępne')
            ->call('testSmsConnection')
            ->assertNotified('Te ustawienia nie są dostępne');
    }

    public function test_staff_cannot_open_the_brand_page(): void
    {
        $this->openAs($this->userWithRole('staff'), DesignHub::class)->assertForbidden();
        $this->assertFalse(DesignHub::shouldRegisterNavigation());

        $this->openAs($this->admin, DesignHub::class)->assertOk();
        $this->assertTrue(DesignHub::shouldRegisterNavigation());
    }

    public function test_the_brand_page_still_needs_its_module(): void
    {
        $this->org->disableModule('design');

        $this->openAs($this->admin, DesignHub::class)->assertForbidden();
    }

    /** The rows come back in no promised order; a company's blank must win from both sides. */
    public function test_a_company_blank_is_not_replaced_by_a_later_platform_row(): void
    {
        $this->actingAs($this->admin);
        Filament::setTenant($this->org);
        $settings = app(SettingsManager::class);
        $settings->set('contact.phone', null);
        $settings->setGlobal('contact.phone', '600 000 000');

        $this->assertNull($settings->group('contact')['phone']);
        $this->assertNull($settings->all()['contact']['phone']);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->organizations()->attach($this->org->id);

        return $user;
    }

    private function openAs(User $user, string $page): \Livewire\Features\SupportTesting\Testable
    {
        $this->actingAs($user);
        Filament::setTenant($this->org->refresh());

        return Livewire::test($page);
    }

    private function ownRows(): int
    {
        return Setting::withoutGlobalScope('organization')->whereNotNull('organization_id')->count();
    }

    private function assertNoPlatformValues(string $haystack): void
    {
        foreach (self::PLATFORM_VALUES as $path => $value) {
            $this->assertStringNotContainsString($value, $haystack, $path);
        }
    }
}
