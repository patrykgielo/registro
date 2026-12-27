<?php

declare(strict_types=1);

namespace Tests\Feature\Onboarding;

use App\Filament\Resources\Pages\Pages\EditPage;
use App\Models\Organization;
use App\Models\Page;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The homepage generated at onboarding stores relative button links (`/wypozyczalnia`, `/uslugi`,
 * `/o-nas`). Opening it in the panel and pressing "Zapisz" without touching a field must work - it
 * used to fail on the first edit because the link fields accepted only absolute URLs.
 */
class SeededHomepageIsSavableTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string}> */
    public static function tenantTypes(): array
    {
        return [
            'rentals' => ['rental'],
            'appointments' => ['appointments'],
            'both' => ['both'],
        ];
    }

    #[DataProvider('tenantTypes')]
    public function test_the_seeded_homepage_saves_unchanged(string $type): void
    {
        $org = match ($type) {
            'rental' => Organization::factory()->equipmentRental()->create(),
            'appointments' => Organization::factory()->autoDetailing()->create(),
            'both' => Organization::factory()->create(['booking_type' => 'both']),
        };

        if ($type !== 'appointments') {
            Service::factory()->itemRental()->create(['organization_id' => $org->id, 'slug' => 'wiertarka']);
        }

        $this->artisan('onboarding:seed-website', ['organization' => (string) $org->id])->assertExitCode(0);

        $homepage = Page::withoutGlobalScope('organization')
            ->where('organization_id', $org->id)
            ->where('slug', 'strona-glowna')
            ->firstOrFail();

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($org->id, ['role' => 'admin']);
        session(['tenant_id' => $org->id]);
        $this->actingAs($admin);

        Livewire::test(EditPage::class, ['record' => $homepage->getKey()])
            ->call('save')
            ->assertHasNoErrors();
    }
}
