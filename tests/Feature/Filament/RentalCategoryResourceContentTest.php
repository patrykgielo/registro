<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\RentalCategoryResource\Pages\CreateRentalCategory;
use App\Filament\Resources\RentalCategoryResource\Pages\EditRentalCategory;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Offer phase 4A: the category page content and SEO fields in the panel. */
class RentalCategoryResourceContentTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->org = Organization::factory()->equipmentRental()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->org->id, ['role' => 'admin']);

        session(['tenant_id' => $this->org->id]);
        $this->actingAs($admin);
    }

    public function test_the_content_and_seo_fields_are_saved_on_create_and_edit(): void
    {
        Livewire::test(CreateRentalCategory::class)
            ->fillForm([
                'name' => 'Agregaty',
                'slug' => 'agregaty',
                'body' => '<h2>Jak wybrac</h2><p>Sprawdz <strong>moc</strong>.</p>',
                'meta_title' => 'Wynajem agregatow',
                'meta_description' => 'Agregaty na doby.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $category = RentalCategory::where('slug', 'agregaty')->firstOrFail();

        $this->assertStringContainsString('<strong>moc</strong>', $category->body);
        $this->assertSame('Wynajem agregatow', $category->meta_title);
        $this->assertSame('Agregaty na doby.', $category->meta_description);

        // Opening and saving without a change keeps them.
        Livewire::test(EditRentalCategory::class, ['record' => $category->slug])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($category->body, $category->fresh()->body);
        $this->assertSame('Wynajem agregatow', $category->fresh()->meta_title);
    }

    public function test_the_seo_fields_are_limited_to_60_and_160_characters(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id]);

        Livewire::test(EditRentalCategory::class, ['record' => $category->slug])
            ->fillForm(['meta_title' => str_repeat('a', 61), 'meta_description' => str_repeat('b', 161)])
            ->call('save')
            ->assertHasFormErrors(['meta_title' => 'max', 'meta_description' => 'max']);

        Livewire::test(EditRentalCategory::class, ['record' => $category->slug])
            ->fillForm(['meta_title' => str_repeat('a', 60), 'meta_description' => str_repeat('b', 160)])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_an_editor_without_readable_content_stores_null(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id]);
        $page = fn () => Livewire::test(EditRentalCategory::class, ['record' => $category->slug]);

        // Saving without a change must not turn NULL into `<p></p>`.
        $page()->call('save')->assertHasNoFormErrors();
        $this->assertNull($category->fresh()->body);

        $page()->fillForm(['body' => '<p>Poradnik.</p>'])->call('save')->assertHasNoFormErrors();
        $this->assertStringContainsString('Poradnik.', $category->fresh()->body);

        $page()->fillForm(['body' => '<p></p>'])->call('save')->assertHasNoFormErrors();
        $this->assertNull($category->fresh()->body);
    }

    public function test_content_starting_with_a_less_than_sign_survives_saving_twice(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id]);
        $html = '<p>&lt;100 kg bez prawa jazdy</p><p>Drugi akapit</p>';

        Livewire::test(EditRentalCategory::class, ['record' => $category->slug])
            ->fillForm(['body' => $html])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($html, $category->fresh()->body);

        // Reopening and saving again must not encode it a second time.
        Livewire::test(EditRentalCategory::class, ['record' => $category->slug])->call('save')->assertHasNoFormErrors();
        $this->assertSame($html, $category->fresh()->body);
    }
}
