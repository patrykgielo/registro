<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\Promotions\Pages\CreatePromotion;
use App\Filament\Resources\Promotions\Pages\EditPromotion;
use App\Filament\Resources\Promotions\Pages\ListPromotions;
use App\Filament\Resources\Promotions\PromotionResource;
use App\Models\Organization;
use App\Models\Promotion;
use App\Models\Service;
use App\Models\User;
use App\Support\ContentGrid\ServiceGridCriteria;
use App\Support\ContentGrid\ServiceGridQuery;
use App\Support\ContentGridResolver;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * "Produkty objęte promocją" in the promotion form (offer phase 1, step 1.2): same-tenant products
 * only, and a save that does not touch the field must not wipe the links.
 */
class PromotionServicesRelationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->admin->organizations()->attach($this->org->id, ['role' => 'admin']);

        $this->actAs($this->org);
    }

    private function actAs(Organization $org): void
    {
        session(['tenant_id' => $org->id]);
        $this->actingAs($this->admin);
    }

    private function product(string $name, ?Organization $org = null, array $attributes = []): Service
    {
        return Service::factory()->itemRental()->create([
            'organization_id' => ($org ?? $this->org)->id,
            'rental_category_id' => null,
            'name' => $name,
            'slug' => str($name)->slug()->toString(),
        ] + $attributes);
    }

    private function promotion(array $attributes = []): Promotion
    {
        return Promotion::factory()->active()->create(['organization_id' => $this->org->id] + $attributes);
    }

    /**
     * @return array<int, int>
     */
    private function linked(Promotion $promotion): array
    {
        return DB::table('promotion_service')->where('promotion_id', $promotion->id)->orderBy('service_id')->pluck('service_id')->all();
    }

    public function test_assigning_own_products_saves_the_pivot(): void
    {
        $a = $this->product('Produkt A');
        $b = $this->product('Produkt B');
        $c = $this->product('Produkt C');
        $promotion = $this->promotion();

        Livewire::test(EditPromotion::class, ['record' => $promotion->getKey()])
            ->fillForm(['services' => [$a->id, $b->id, $c->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([$a->id, $b->id, $c->id], $this->linked($promotion));
    }

    public function test_the_products_can_be_chosen_while_creating_a_promotion(): void
    {
        $a = $this->product('Produkt A');

        Livewire::test(CreatePromotion::class)
            ->fillForm([
                'title' => 'Nowa promocja',
                'slug' => 'nowa-promocja',
                'body' => '<p>Opis</p>',
                'active' => true,
                'services' => [$a->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = Promotion::where('slug', 'nowa-promocja')->firstOrFail();
        $this->assertSame([$a->id], $this->linked($created));
    }

    public function test_another_tenants_product_is_refused_and_the_pivot_is_untouched(): void
    {
        $mine = $this->product('Mój produkt');
        $foreign = $this->product('Cudzy produkt', Organization::factory()->create());
        $promotion = $this->promotion();
        $promotion->services()->attach($mine->id);

        Livewire::test(EditPromotion::class, ['record' => $promotion->getKey()])
            ->fillForm(['services' => [$mine->id, $foreign->id]])
            ->call('save')
            ->assertHasFormErrors(['services']);

        $this->assertSame([$mine->id], $this->linked($promotion), 'a foreign id never reaches the pivot');
    }

    public function test_a_foreign_id_alone_is_refused_too(): void
    {
        $foreign = $this->product('Cudzy produkt', Organization::factory()->create());
        $promotion = $this->promotion();

        Livewire::test(EditPromotion::class, ['record' => $promotion->getKey()])
            ->fillForm(['services' => [$foreign->id]])
            ->call('save')
            ->assertHasFormErrors(['services']);

        $this->assertSame([], $this->linked($promotion));
    }

    public function test_saving_without_touching_the_field_keeps_the_links(): void
    {
        $a = $this->product('Produkt A');
        $b = $this->product('Produkt B');
        $promotion = $this->promotion();
        $promotion->services()->attach([$a->id, $b->id]);

        Livewire::test(EditPromotion::class, ['record' => $promotion->getKey()])
            ->fillForm(['meta_title' => 'Inny tytuł'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Inny tytuł', $promotion->fresh()->meta_title);
        $this->assertSame([$a->id, $b->id], $this->linked($promotion));
    }

    public function test_removing_a_product_from_the_field_unlinks_it(): void
    {
        $a = $this->product('Produkt A');
        $b = $this->product('Produkt B');
        $promotion = $this->promotion();
        $promotion->services()->attach([$a->id, $b->id]);

        Livewire::test(EditPromotion::class, ['record' => $promotion->getKey()])
            ->fillForm(['services' => [$a->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([$a->id], $this->linked($promotion));
    }

    public function test_a_product_deactivated_after_it_was_assigned_does_not_block_the_save(): void
    {
        $a = $this->product('Produkt A');
        $b = $this->product('Produkt B');
        $promotion = $this->promotion();
        $promotion->services()->attach([$a->id, $b->id]);
        $b->update(['is_active' => false]);

        Livewire::test(EditPromotion::class, ['record' => $promotion->getKey()])
            ->fillForm(['meta_title' => 'Po dezaktywacji'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Po dezaktywacji', $promotion->fresh()->meta_title);
        $this->assertSame([$a->id, $b->id], $this->linked($promotion), 'the inactive product stays linked');
    }

    public function test_an_inactive_product_is_offered_and_marked(): void
    {
        $inactive = $this->product('Wygaszony', null, ['is_active' => false]);
        $active = $this->product('Aktywny');
        $promotion = $this->promotion();

        Livewire::test(EditPromotion::class, ['record' => $promotion->getKey()])
            ->assertFormFieldExists('services', function (Select $field) use ($inactive, $active): bool {
                $options = $field->getOptions();

                $this->assertSame('Wygaszony'.ContentGridResolver::NOT_VISIBLE_SUFFIX, $options[$inactive->id] ?? null);
                $this->assertSame('Aktywny', $options[$active->id] ?? null);

                return true;
            });
    }

    public function test_another_tenants_product_is_not_among_the_options(): void
    {
        $foreign = $this->product('Cudzy produkt', Organization::factory()->create());
        $promotion = $this->promotion();

        Livewire::test(EditPromotion::class, ['record' => $promotion->getKey()])
            ->assertFormFieldExists('services', function (Select $field) use ($foreign): bool {
                $this->assertArrayNotHasKey($foreign->id, $field->getOptions());

                return true;
            });
    }

    public function test_the_section_is_not_offered_to_a_tenant_without_the_services_module(): void
    {
        $noModule = Organization::factory()->create([
            'booking_type' => 'time_slot',
            'industry' => null,
            'settings' => ['modules' => ['services' => false, 'website' => true]],
        ]);
        $this->admin->organizations()->attach($noModule->id, ['role' => 'admin']);
        $this->actAs($noModule);

        $product = $this->product('Produkt', $noModule);
        $promotion = Promotion::factory()->active()->create(['organization_id' => $noModule->id]);
        $promotion->services()->attach($product->id);

        $component = Livewire::test(EditPromotion::class, ['record' => $promotion->getKey()]);

        $this->assertStringNotContainsString('Produkty objęte promocją', $component->html());

        $component->fillForm(['meta_title' => 'Bez modułu'])->call('save')->assertHasNoFormErrors();
        $this->assertSame([$product->id], $this->linked($promotion), 'a hidden field must not wipe the links');
    }

    public function test_the_section_is_offered_to_a_tenant_with_the_module(): void
    {
        $promotion = $this->promotion();

        $component = Livewire::test(EditPromotion::class, ['record' => $promotion->getKey()]);

        $component->assertSee('Produkty objęte promocją');
        $component->assertSee('Cen nie zmieniamy.');
    }

    public function test_the_products_column_counts_the_links(): void
    {
        $withThree = $this->promotion(['title' => 'Z trzema']);
        $withThree->services()->attach([
            $this->product('A')->id,
            $this->product('B')->id,
            $this->product('C')->id,
        ]);
        $empty = $this->promotion(['title' => 'Pusta']);

        Livewire::test(ListPromotions::class)
            ->assertCanRenderTableColumn('services_count')
            ->assertTableColumnStateSet('services_count', 3, record: $withThree)
            ->assertTableColumnStateSet('services_count', 0, record: $empty)
            ->assertTableColumnFormattedStateSet('services_count', 'brak', record: $empty)
            ->assertTableColumnFormattedStateSet('services_count', '3', record: $withThree);
    }

    public function test_three_products_on_an_active_promotion_are_seen_by_the_grid_filter(): void
    {
        $products = [$this->product('A'), $this->product('B'), $this->product('C')];
        $this->product('Spoza promocji');
        $promotion = $this->promotion();

        Livewire::test(EditPromotion::class, ['record' => $promotion->getKey()])
            ->fillForm(['services' => array_map(fn (Service $s) => $s->id, $products)])
            ->call('save')
            ->assertHasNoFormErrors();

        $found = ServiceGridQuery::resolve(ServiceGridCriteria::fromBlockData(['only_promo' => true]), $this->org);

        $this->assertEqualsCanonicalizing(['A', 'B', 'C'], $found->pluck('name')->all());
    }

    public function test_the_own_products_rule_falls_back_to_the_promotions_own_tenant_when_none_is_resolved(): void
    {
        $mine = $this->product('Mój');
        $foreign = $this->product('Cudzy', Organization::factory()->create());
        $promotion = $this->promotion();

        // No session tenant: the explicit organisation must come from the record being edited.
        session()->forget('tenant_id');

        $run = function (array $ids) use ($promotion): ?string {
            $message = null;
            PromotionResource::ownProductsRule($promotion)('services', $ids, function (string $m) use (&$message): void {
                $message = $m;
            });

            return $message;
        };

        $this->assertNull($run([$mine->id]));
        $this->assertNotNull($run([$mine->id, $foreign->id]));
        $this->assertNotNull($run([$foreign->id]));
    }

    public function test_the_own_products_rule_fails_closed_without_any_organisation(): void
    {
        $mine = $this->product('Mój');
        session()->forget('tenant_id');

        $message = null;
        PromotionResource::ownProductsRule(null)('services', [$mine->id], function (string $m) use (&$message): void {
            $message = $m;
        });

        $this->assertNotNull($message, 'no tenant and no record: nothing can be proven to be ours');
    }

    public function test_the_own_products_rule_rejects_non_scalar_ids_without_an_exception(): void
    {
        $mine = $this->product('Mój');
        $promotion = $this->promotion();

        foreach ([[[$mine->id]], [['id' => $mine->id]], [$mine->id, ['x']], ['1; DROP TABLE services'], [1.5], [null]] as $payload) {
            $message = null;
            PromotionResource::ownProductsRule($promotion)('services', $payload, function (string $m) use (&$message): void {
                $message = $m;
            });

            $this->assertNotNull($message, 'payload '.json_encode($payload));
        }

        // Digit strings are what a browser sends: still fine.
        $message = null;
        PromotionResource::ownProductsRule($promotion)('services', [(string) $mine->id], function (string $m) use (&$message): void {
            $message = $m;
        });
        $this->assertNull($message);
    }
}
