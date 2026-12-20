<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Enums\MenuLocation;
use App\Models\MenuItem;
use App\Models\Organization;
use App\Support\Cms\LinkRef;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MenuItemTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_casts_and_exposes_its_pointer(): void
    {
        $item = MenuItem::factory()->pointingAt(new LinkRef('page', 3), '/o-nas')->both()->create();

        $item = $item->fresh();

        $this->assertSame(MenuLocation::BOTH, $item->location);
        $this->assertEquals(['type' => 'page', 'id' => 3], $item->url_ref);
        $this->assertSame('page:3', $item->pointer()?->key());
        $this->assertTrue($item->is_active);
        $this->assertNull(MenuItem::factory()->external()->create()->pointer());
    }

    public function test_the_organization_cannot_be_mass_assigned(): void
    {
        $item = new MenuItem(['organization_id' => 999, 'label' => 'X']);

        $this->assertNull($item->organization_id, 'the tenant is never taken from request data');
        $this->assertSame('X', $item->label);
    }

    public function test_it_is_scoped_to_the_current_tenant(): void
    {
        $a = Organization::factory()->create();
        $b = Organization::factory()->create();
        MenuItem::factory()->create(['organization_id' => $a->id, 'label' => 'A']);
        MenuItem::factory()->create(['organization_id' => $b->id, 'label' => 'B']);

        session(['tenant_id' => $a->id]);

        $this->assertSame(['A'], MenuItem::query()->pluck('label')->all());
    }

    public function test_it_is_removed_with_its_organization(): void
    {
        $org = Organization::factory()->create();
        $item = MenuItem::factory()->create(['organization_id' => $org->id]);

        \Illuminate\Support\Facades\DB::table('organizations')->where('id', $org->id)->delete();

        $this->assertDatabaseMissing('menu_items', ['id' => $item->id]);
    }
}
