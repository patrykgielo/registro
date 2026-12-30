<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Filament\Resources\Pages\Pages\CreatePage;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Models\Organization;
use App\Models\Page;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The page form refuses every reserved word, and every address below a system segment, which the
 * catch-all route `/{slug}` will not serve.
 */
class PageReservedSlugFormTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = 'Ten slug jest zarezerwowany przez system. Wybierz inny.';

    private const ALLOWED = ['platformy-robocze', 'administracja', 'apiterapia', 'oferta/admin', 'kontakt/mapa'];

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->organization = Organization::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->organization->id, ['role' => 'admin']);
        session(['tenant_id' => $this->organization->id]);
        $this->actingAs($admin);
    }

    public function test_creating_a_page_refuses_reserved_addresses_and_only_those(): void
    {
        $violations = [];

        foreach ($this->refused() as $slug) {
            $message = Livewire::test(CreatePage::class)
                ->fillForm(['title' => 'Strona', 'slug' => $slug])
                ->call('create')
                ->errors()
                ->first('data.slug');

            if ($message !== self::MESSAGE) {
                $violations[] = $slug;
            }
        }

        $this->assertSame([], $violations, 'accepted by the create form');
        $this->assertDatabaseCount('pages', 0);

        foreach (self::ALLOWED as $slug) {
            Livewire::test(CreatePage::class)
                ->fillForm(['title' => 'Strona', 'slug' => $slug])
                ->call('create')
                ->assertHasNoFormErrors();

            $this->assertDatabaseHas('pages', ['organization_id' => $this->organization->id, 'slug' => $slug]);
        }
    }

    public function test_editing_a_page_refuses_reserved_addresses_and_only_those(): void
    {
        $page = Page::create([
            'organization_id' => $this->organization->id,
            'title' => 'Strona',
            'slug' => 'strona',
        ]);
        $violations = [];

        foreach ($this->refused() as $slug) {
            $message = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
                ->fillForm(['slug' => $slug])
                ->call('save')
                ->errors()
                ->first('data.slug');

            if ($message !== self::MESSAGE) {
                $violations[] = $slug;
            }
        }

        $this->assertSame([], $violations, 'accepted by the edit form');
        $this->assertSame('strona', $page->refresh()->slug);

        foreach (self::ALLOWED as $slug) {
            Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
                ->fillForm(['slug' => $slug])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame($slug, $page->refresh()->slug);
        }
    }

    /**
     * Every word of the list, plus addresses below a system word and other letter cases. The four words only
     * the route used to know are written out, so that dropping one from the list fails here.
     *
     * @return array<int, string>
     */
    private function refused(): array
    {
        return array_values(array_unique([
            ...Page::RESERVED_SLUGS,
            'platform', 'sanctum', 'customer', 'get-started',
            'platform/cennik', 'admin/', 'Admin', 'API/x',
        ]));
    }
}
