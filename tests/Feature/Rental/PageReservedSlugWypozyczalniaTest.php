<?php

declare(strict_types=1);

namespace Tests\Feature\Rental;

use App\Filament\Resources\Pages\Pages\CreatePage;
use App\Models\Organization;
use App\Models\Page;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** `/wypozyczalnia` is a route, registered before the CMS catch-all: a page with that slug would be shadowed. */
class PageReservedSlugWypozyczalniaTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_page_cannot_take_the_slug_of_the_rental_catalogue(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $org = Organization::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($org->id, ['role' => 'admin']);
        session(['tenant_id' => $org->id]);
        $this->actingAs($admin);

        $this->assertContains('wypozyczalnia', Page::RESERVED_SLUGS);

        Livewire::test(CreatePage::class)
            ->fillForm(['title' => 'Wypożyczalnia', 'slug' => 'wypozyczalnia'])
            ->call('create')
            ->assertHasFormErrors(['slug']);

        $this->assertDatabaseMissing('pages', ['organization_id' => $org->id, 'slug' => 'wypozyczalnia']);
    }
}
