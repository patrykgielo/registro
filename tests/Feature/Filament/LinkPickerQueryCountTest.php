<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\PageLayout;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Models\Organization;
use App\Models\Page;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Offer phase 2: a page with many pointers must not cost many queries in the editor. The cost of a
 * pointer is "one query per pointer TYPE per request" (the resolver is warmed from the form state), so
 * six linked blocks cost about the same as one - on open and on save.
 */
class LinkPickerQueryCountTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    /** @var array<int, array<string, mixed>>|null */
    private ?array $targetsCache = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->org->id, ['role' => 'admin']);

        session(['tenant_id' => $this->org->id]);
        $this->actingAs($admin);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function targets(): array
    {
        if ($this->targetsCache !== null) {
            return $this->targetsCache;
        }

        $targets = [];

        foreach (range(1, 12) as $i) {
            $category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => "Kat {$i}", 'slug' => "kat-{$i}", 'is_active' => $i % 3 !== 0]);
            $targets[] = ['type' => 'rental_category', 'id' => $category->id];
        }

        $product = Service::factory()->itemRental()->create(['organization_id' => $this->org->id, 'rental_category_id' => null, 'name' => 'P', 'slug' => 'p']);
        $promotion = Promotion::factory()->active()->create(['organization_id' => $this->org->id, 'slug' => 'wiosna']);
        $targets[] = ['type' => 'product', 'id' => $product->id];
        $targets[] = ['type' => 'promotion', 'id' => $promotion->id];

        return $this->targetsCache = $targets;
    }

    /**
     * @param  array<int, array<string, mixed>>  $refs  one per button; null = a button without a pointer
     * @return array<int, array{type: string, data: array<string, mixed>}>
     */
    private function blocks(int $count, array $refs, bool $withPointers): array
    {
        $blocks = [];

        for ($i = 0; $i < $count; $i++) {
            $buttons = [];
            foreach ([0, 1] as $slot) {
                $button = ['text' => 'B', 'url' => '/x', 'style' => 'primary'];

                if ($withPointers) {
                    $button['url_ref'] = $refs[($i * 2 + $slot) % count($refs)];
                }

                $buttons[] = $button;
            }

            $blocks[] = ['type' => 'hero', 'data' => ['background_type' => 'gradient', 'title' => 'H'.$i, 'cta_buttons' => $buttons]];
        }

        return $blocks;
    }

    /**
     * @return array{open: int, save: int}
     */
    private function measure(int $blocks, bool $withPointers): array
    {
        $refs = $this->targets();
        Page::where('slug', 'strona')->delete();
        $page = Page::create([
            'organization_id' => $this->org->id, 'title' => 'Strona', 'slug' => 'strona', 'layout' => PageLayout::DEFAULT,
            'content' => $this->blocks($blocks, $refs, $withPointers),
        ]);

        // One uncounted pass first: framework / settings caches are warm for every measurement alike.
        Livewire::test(EditPage::class, ['record' => $page->getKey()])->call('save');

        $this->app->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $component = Livewire::test(EditPage::class, ['record' => $page->getKey()]);
        $open = $this->countWithoutTenantLookups(DB::getQueryLog());

        DB::flushQueryLog();
        $component->call('save')->assertHasNoErrors();
        $save = $this->countWithoutTenantLookups(DB::getQueryLog());
        DB::disableQueryLog();

        return ['open' => $open, 'save' => $save];
    }

    /**
     * Queries of the editor without the tenant lookups: `TenantFeature::currentTenant()` reads the tenant
     * from the SESSION in a Livewire unit test (the test-only fallback) - one `organizations` query per
     * call - whereas a real request carries it as a request attribute. Not what this test is about.
     *
     * @param  array<int, array{query: string}>  $log
     */
    private function countWithoutTenantLookups(array $log): int
    {
        return count(array_filter($log, fn (array $q): bool => preg_match('/from [`"]organizations[`"]/', $q['query']) !== 1));
    }

    public function test_the_editor_cost_of_pointers_does_not_grow_with_the_number_of_linked_blocks(): void
    {
        $plain1 = $this->measure(1, false);
        $linked1 = $this->measure(1, true);
        $plain6 = $this->measure(6, false);
        $linked6 = $this->measure(6, true);

        foreach (['open', 'save'] as $phase) {
            $extra1 = $linked1[$phase] - $plain1[$phase];
            $extra6 = $linked6[$phase] - $plain6[$phase];

            $this->assertLessThanOrEqual(12, $extra6, "{$phase}: six linked blocks may cost only a small constant over the same blocks without pointers");
            $this->assertLessThanOrEqual($extra1 + 6, $extra6, "{$phase}: the pointer cost must not grow with the number of blocks");
        }
    }
}
