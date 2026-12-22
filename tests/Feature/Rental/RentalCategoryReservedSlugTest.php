<?php

declare(strict_types=1);

namespace Tests\Feature\Rental;

use App\Filament\Resources\RentalCategoryResource\Pages\CreateRentalCategory;
use App\Filament\Resources\RentalCategoryResource\Pages\EditRentalCategory;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * D6: `/wypozyczalnia/produkt/{produkt}` is the address of a product WITHOUT a category, so a category
 * slugged "produkt" would make it ambiguous. Rejected in the panel, suffixed where a slug is generated.
 */
class RentalCategoryReservedSlugTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->org = Organization::factory()->equipmentRental()->create();
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->admin->organizations()->attach($this->org->id, ['role' => 'admin']);

        session(['tenant_id' => $this->org->id]);
        $this->actingAs($this->admin);
    }

    public function test_the_panel_rejects_the_reserved_slug_on_create(): void
    {
        Livewire::test(CreateRentalCategory::class)
            ->fillForm(['name' => 'Cokolwiek', 'slug' => 'produkt', 'sort_order' => 0])
            ->call('create')
            ->assertHasFormErrors(['slug']);

        $this->assertDatabaseMissing('rental_categories', ['organization_id' => $this->org->id, 'slug' => 'produkt']);
    }

    public function test_the_panel_rejects_the_reserved_slug_on_edit_case_insensitively(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'slug' => 'narzedzia']);

        Livewire::test(EditRentalCategory::class, ['record' => $category->slug])
            ->fillForm(['slug' => 'Produkt'])
            ->call('save')
            ->assertHasFormErrors(['slug']);

        $this->assertSame('narzedzia', $category->fresh()->slug);
    }

    public function test_the_panel_suggests_a_free_slug_when_the_name_is_produkt(): void
    {
        Livewire::test(CreateRentalCategory::class)
            ->fillForm(['name' => 'Produkt'])
            ->assertFormSet(['slug' => 'produkt-kategoria']);
    }

    public function test_a_similar_slug_is_fine(): void
    {
        Livewire::test(CreateRentalCategory::class)
            ->fillForm(['name' => 'Produkty', 'slug' => 'produkty', 'sort_order' => 0])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('rental_categories', ['organization_id' => $this->org->id, 'slug' => 'produkty']);
    }

    public function test_an_auto_generated_slug_gets_a_suffix(): void
    {
        $category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Produkt']);

        $this->assertSame('produkt-kategoria', $category->slug);
    }

    public function test_an_explicit_reserved_slug_set_in_code_is_suffixed_too(): void
    {
        $category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Cokolwiek', 'slug' => 'produkt']);

        $this->assertSame('produkt-kategoria', $category->slug);
        $this->assertSame('produkt-kategoria', RentalCategory::storableSlug('produkt'));
        $this->assertSame('produkty', RentalCategory::storableSlug('produkty'));
    }

    public function test_the_reserved_slug_is_compared_case_insensitively(): void
    {
        $this->assertSame('produkt-kategoria', RentalCategory::storableSlug('Produkt'));
        $this->assertSame('produkt-kategoria', RentalCategory::storableSlug('PRODUKT'));
        $this->assertSame('produkt-kategoria', RentalCategory::storableSlug(' produkt '));

        $created = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Cokolwiek', 'slug' => 'Produkt']);
        $this->assertSame('produkt-kategoria', $created->slug);
    }

    public function test_the_reserved_slug_is_suffixed_when_a_saved_category_is_renamed_to_it(): void
    {
        $category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Narzędzia', 'slug' => 'narzedzia']);

        $category->update(['slug' => 'produkt']);

        $this->assertSame('produkt-kategoria', $category->fresh()->slug);
    }

    public function test_the_reserved_slug_is_suffixed_on_update_whatever_its_casing(): void
    {
        $category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Ogród', 'slug' => 'ogrod']);

        $category->update(['slug' => 'Produkt']);

        $this->assertSame('produkt-kategoria', $category->fresh()->slug, 'casing is as ambiguous as the plain word');
    }

    public function test_a_row_that_already_holds_the_reserved_slug_is_not_renamed_behind_the_operators_back(): void
    {
        // Existing rows are not migrated (offer phase 3, D6): a category written before the rule existed
        // keeps its slug until its slug is edited - an unrelated save must not move a stored address.
        $category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Narzędzia', 'slug' => 'narzedzia']);
        DB::table('rental_categories')->where('id', $category->id)->update(['slug' => 'produkt']);

        $category = $category->fresh();
        $category->update(['name' => 'Nowa nazwa', 'sort_order' => 3]);

        $this->assertSame('produkt', $category->fresh()->slug);
    }

    public function test_the_panel_asks_for_a_new_slug_when_a_legacy_reserved_row_is_saved(): void
    {
        // The operator's step: open the category, give it another slug. Until then the panel refuses the save.
        $category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Narzędzia', 'slug' => 'narzedzia']);
        DB::table('rental_categories')->where('id', $category->id)->update(['slug' => 'produkt']);

        // (not the name: typing a name re-derives the slug, which would hide the very case under test)
        Livewire::test(EditRentalCategory::class, ['record' => 'produkt'])
            ->fillForm(['sort_order' => 3])
            ->call('save')
            ->assertHasFormErrors(['slug']);

        Livewire::test(EditRentalCategory::class, ['record' => 'produkt'])
            ->fillForm(['slug' => 'narzedzia-reczne'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('narzedzia-reczne', $category->fresh()->slug);
    }
}
