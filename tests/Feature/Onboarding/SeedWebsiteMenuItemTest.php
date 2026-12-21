<?php

declare(strict_types=1);

namespace Tests\Feature\Onboarding;

use App\Enums\MenuLocation;
use App\Enums\PageLayout;
use App\Models\MenuItem;
use App\Models\Organization;
use App\Models\Page;
use App\Services\NavigationService;
use App\Support\Cms\LinkFields;
use App\Support\Cms\LinkRef;
use App\Support\Cms\MenuTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Offer phase 2, 2.2: a freshly seeded website gets the catalogue as a MENU ITEM (no stand-in page), its
 * buttons point at the catalogue itself, a re-seed does not stack duplicates, and a tenant seeded before
 * this change keeps working with its old stand-in page.
 */
class SeedWebsiteMenuItemTest extends TestCase
{
    use RefreshDatabase;

    private function seedWebsite(Organization $org, bool $force = false): void
    {
        $command = $this->artisan('onboarding:seed-website', ['organization' => (string) $org->id] + ($force ? ['--force' => true] : []));

        if ($force) {
            $command->expectsConfirmation('To NIEODWRACALNE. Kontynuować?', 'yes');
        }

        $command->assertExitCode(0);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, MenuItem>
     */
    private function items(Organization $org)
    {
        return MenuItem::withoutGlobalScope('organization')->where('organization_id', $org->id)->get();
    }

    public function test_a_rental_tenant_gets_a_catalogue_menu_item_and_no_stand_in_page(): void
    {
        $org = Organization::factory()->equipmentRental()->create();

        $this->seedWebsite($org);

        // The catalogue first, then "O nas", which joined the end of the tree through its show_in_menu flag.
        $items = $this->items($org)->sortBy('position')->values();
        $this->assertCount(2, $items);
        $this->assertSame('Wypożyczalnia', $items[0]->label);
        $this->assertSame(MenuLocation::HEADER, $items[0]->location);
        $this->assertSame(0, $items[0]->position);
        $this->assertSame('/wypozyczalnia', $items[0]->url);
        $this->assertEquals(LinkRef::catalogue('rentals')->toArray(), $items[0]->url_ref);
        $this->assertSame('O nas', $items[1]->label);
        $this->assertSame(1, $items[1]->position);

        $this->assertDatabaseMissing('pages', ['organization_id' => $org->id, 'slug' => 'wypozyczalnia']);

        $this->app->forgetScopedInstances();
        $tree = $this->headerTree($org);
        $this->assertSame(['Wypożyczalnia', 'O nas'], array_column($tree, 'label'));
        $this->assertSame(['/wypozyczalnia', '/o-nas'], array_column($tree, 'href'));
    }

    public function test_a_tenant_without_rentals_gets_no_catalogue_item(): void
    {
        $org = Organization::factory()->generalServices()->create();

        $this->seedWebsite($org);

        $this->assertSame(['O nas'], $this->items($org)->pluck('label')->all(), 'only the page entry');
    }

    public function test_the_seeded_buttons_point_at_the_catalogue_itself(): void
    {
        $rentals = Organization::factory()->equipmentRental()->create();
        $services = Organization::factory()->create(['booking_type' => 'time_slot']);

        foreach ([[$rentals, 'rentals', '/wypozyczalnia'], [$services, 'services', '/uslugi']] as [$org, $which, $path]) {
            $this->seedWebsite($org);

            $homepage = Page::withoutGlobalScope('organization')->where('organization_id', $org->id)->where('slug', 'strona-glowna')->firstOrFail();
            $refs = LinkFields::refs($homepage->content);

            $this->assertNotEmpty($refs, "{$which}: hero / banner buttons carry a pointer");
            foreach ($refs as $ref) {
                $this->assertSame("catalogue:{$which}", $ref->key());
            }

            $this->assertSame($path, $homepage->content[0]['data']['cta_buttons'][0]['url'], 'the address stays as the cache');
        }
    }

    public function test_a_forced_reseed_replaces_the_menu_item_instead_of_stacking_it(): void
    {
        $org = Organization::factory()->equipmentRental()->create();
        $other = Organization::factory()->equipmentRental()->create();
        $this->seedWebsite($org);
        $this->seedWebsite($other);
        $firstIds = $this->items($org)->pluck('id')->all();

        $this->seedWebsite($org, force: true);

        $this->assertCount(2, $this->items($org));
        $this->assertSame([], array_intersect($firstIds, $this->items($org)->pluck('id')->all()), 'the entries were replaced, not kept');
        $this->assertCount(2, $this->items($other), 'another tenant\'s menu items are not touched');
    }

    public function test_a_stand_in_page_is_an_entry_of_the_tree_like_any_other(): void
    {
        $org = Organization::factory()->equipmentRental()->create();
        Page::withoutGlobalScope('organization')->create([
            'organization_id' => $org->id, 'title' => 'Wypożyczalnia', 'slug' => 'wypozyczalnia', 'body' => null, 'content' => [],
            'layout' => PageLayout::DEFAULT, 'published_at' => now()->subMinute(), 'show_in_menu' => true,
            'menu_order' => 10, 'menu_label' => 'Wypożyczalnia', 'menu_location' => MenuLocation::HEADER,
        ]);

        $this->app->forgetScopedInstances();
        $this->assertSame(['/wypozyczalnia'], array_column($this->headerTree($org), 'href'), 'the stand-in page still serves the menu');

        // The tree shows exactly what it holds (the owner sees both entries in the editor and removes one).
        MenuItem::factory()->create([
            'organization_id' => $org->id, 'label' => 'Katalog', 'position' => 10,
            'url' => '/wypozyczalnia', 'url_ref' => LinkRef::catalogue('rentals')->toArray(),
        ]);

        $this->app->forgetScopedInstances();
        $this->assertSame(['Wypożyczalnia', 'Katalog'], array_column($this->headerTree($org), 'label'));
        $this->assertDatabaseHas('pages', ['organization_id' => $org->id, 'slug' => 'wypozyczalnia']);
    }

    /**
     * @return array<int, array{label: string, href: string|null, children: array<int, mixed>}>
     */
    private function headerTree(Organization $org): array
    {
        return app(NavigationService::class)->resolveNodes(app(MenuTree::class)->nodes($org, 'header'), $org);
    }
}
