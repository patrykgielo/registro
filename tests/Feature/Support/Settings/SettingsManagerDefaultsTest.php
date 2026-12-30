<?php

declare(strict_types=1);

namespace Tests\Feature\Support\Settings;

use App\Models\Organization;
use App\Support\Settings\SettingsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** The cache remembers "no row", never the default of whoever asked first. */
class SettingsManagerDefaultsTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_callers_with_different_defaults_each_get_their_own(): void
    {
        $settings = app(SettingsManager::class);

        $this->assertSame('first', $settings->getGlobal('demo.missing', 'first'));
        $this->assertSame('second', $settings->getGlobal('demo.missing', 'second'));
        $this->assertNull($settings->get('demo.missing'));
    }

    public function test_a_global_value_set_later_is_seen_by_tenants(): void
    {
        $org = Organization::factory()->equipmentRental()->create();
        $settings = app(SettingsManager::class);

        $this->assertSame('none', $settings->getForOrganization('demo.later', $org, 'none'));

        $settings->setGlobal('demo.later', 'set by the platform');

        $this->assertSame('set by the platform', $settings->getForOrganization('demo.later', $org, 'none'));
    }

    public function test_a_global_value_written_through_set_without_a_tenant_is_seen_too(): void
    {
        $settings = app(SettingsManager::class);

        $this->assertSame('none', $settings->getGlobal('demo.console', 'none'));

        $settings->set('demo.console', 'written');

        $this->assertSame('written', $settings->getGlobal('demo.console', 'none'));
    }

    public function test_a_no_row_mark_cached_by_the_previous_version_is_still_understood(): void
    {
        $org = Organization::factory()->equipmentRental()->create();
        Cache::put("settings:tenant:{$org->id}:demo:marked", "\0__settings_tenant_row_miss__\0", 3600);

        $this->assertSame('fallback', app(SettingsManager::class)->getForOrganization('demo.marked', $org, 'fallback'));
    }

    public function test_a_default_cached_by_the_previous_version_is_ignored(): void
    {
        // The key the old code used, holding some caller's default for up to an hour after a deploy.
        Cache::put('settings:tenant:global:checkout:settlement_offline_enabled', false, 3600);

        $this->assertTrue(app(SettingsManager::class)->isOfflineSettlementEnabled());
    }
}
