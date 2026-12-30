<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\SystemSettings;
use App\Models\Organization;
use App\Models\User;
use App\Support\Settings\SettingsManager;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An untouched save of the Checkout tab must not switch off "pay at pickup" for a company with no
 * `checkout.settlement_offline_enabled` row.
 *
 * Why it can: the form is filled with an array, so Filament ignores a field's `->default()`, and
 * Toggle's boolean cast turns a missing value into `false` before any hydration hook runs. The page
 * therefore fills the form with SettingsManager::allWithDefaults(). The other defaulted keys are
 * covered by SettingsFormDefaultsTest.
 */
class SystemSettingsCheckoutOfflineDefaultTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_saving_checkout_tab_without_touching_offline_toggle_keeps_offline_settlement_enabled(): void
    {
        config([
            'przelewy24.merchant_id' => null,
            'przelewy24.reports_key' => null,
            'przelewy24.crc' => null,
        ]);

        $org = Organization::factory()->equipmentRental()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($org->id);

        $this->actingAs($admin);

        // Filament::setTenant(), NOT $this->app['request']->attributes->set('tenant', ...):
        // Livewire::test() rebinds the `request` container singleton to a new Request instance
        // when mounting a full-page component, which drops any attribute set on the pre-mount
        // request before TenantFeature::currentTenant()'s request-fallback branch ever runs.
        // Filament::setTenant() writes to the `filament` container-scoped singleton instead,
        // which survives that swap. See SystemSettingsCheckoutTabSaveTest's docblock for the
        // full empirical trace.
        Filament::setTenant($org);

        // The organization has NO `checkout.settlement_offline_enabled` row at all —
        // exactly the state every tenant is in until someone explicitly toggles it.
        $this->assertDatabaseMissing('settings', [
            'organization_id' => $org->id,
            'group' => 'checkout',
            'key' => 'settlement_offline_enabled',
        ]);

        Livewire::test(SystemSettings::class)
            ->call('saveCheckoutSettings')
            ->assertHasNoErrors();

        $settingsManager = app(SettingsManager::class);

        $this->assertTrue($settingsManager->isOfflineSettlementEnabled());
        $this->assertContains('offline', $settingsManager->availableSettlementMethods());
    }
}
