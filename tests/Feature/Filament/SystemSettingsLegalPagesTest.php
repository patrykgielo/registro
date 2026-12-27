<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\PageLayout;
use App\Filament\Pages\SystemSettings;
use App\Models\Organization;
use App\Models\Page;
use App\Models\Setting;
use App\Models\User;
use App\Support\Cms\LegalLinks;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Settings -> CMS: the privacy policy and terms pages. Tenant binding is Filament::setTenant(), see the docblock
 * of SystemSettingsCheckoutTabSaveTest.
 */
class SystemSettingsLegalPagesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Page $home;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->org = Organization::factory()->equipmentRental()->create();

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->org->id);
        $this->actingAs($admin);
        Filament::setTenant($this->org);

        // The CMS tab requires a homepage.
        $this->home = $this->page($this->org, 'start');
        $this->row($this->org, 'homepage_page_id', $this->home->id);
    }

    private function page(Organization $org, string $slug, array $attributes = []): Page
    {
        return Page::withoutGlobalScope('organization')->create($attributes + [
            'organization_id' => $org->id,
            'title' => 'Strona '.$slug,
            'slug' => $slug,
            'layout' => PageLayout::DEFAULT,
            'published_at' => now()->subDay(),
        ]);
    }

    private function row(?Organization $org, string $key, mixed $value): void
    {
        Setting::withoutEvents(fn () => Setting::withoutGlobalScope('organization')->create([
            'organization_id' => $org?->id,
            'group' => 'cms',
            'key' => $key,
            'value' => [$value],
        ]));
    }

    private function stored(string $key): mixed
    {
        $row = Setting::withoutGlobalScope('organization')
            ->where('organization_id', $this->org->id)
            ->where('group', 'cms')
            ->where('key', $key)
            ->first();

        return $row === null ? null : ($row->value[0] ?? null);
    }

    public function test_both_pages_are_saved_and_loaded_back(): void
    {
        $privacy = $this->page($this->org, 'prywatnosc');
        $terms = $this->page($this->org, 'regulamin');

        Livewire::test(SystemSettings::class)
            ->set('data.cms.'.LegalLinks::PRIVACY, $privacy->id)
            ->set('data.cms.'.LegalLinks::TERMS, $terms->id)
            ->call('saveCmsSettings')
            ->assertHasNoErrors();

        $this->assertSame($privacy->id, (int) $this->stored(LegalLinks::PRIVACY));
        $this->assertSame($terms->id, (int) $this->stored(LegalLinks::TERMS));

        Livewire::test(SystemSettings::class)
            ->assertSet('data.cms.'.LegalLinks::PRIVACY, $privacy->id)
            ->assertSet('data.cms.'.LegalLinks::TERMS, $terms->id);
    }

    public function test_both_can_be_cleared_and_saving_with_empty_fields_works(): void
    {
        Livewire::test(SystemSettings::class)
            ->call('saveCmsSettings')
            ->assertHasNoErrors();

        $this->assertNull($this->stored(LegalLinks::PRIVACY));

        $privacy = $this->page($this->org, 'prywatnosc');

        Livewire::test(SystemSettings::class)
            ->set('data.cms.'.LegalLinks::PRIVACY, $privacy->id)
            ->set('data.cms.'.LegalLinks::TERMS, $privacy->id)
            ->call('saveCmsSettings')
            ->set('data.cms.'.LegalLinks::PRIVACY, null)
            ->set('data.cms.'.LegalLinks::TERMS, '')
            ->call('saveCmsSettings')
            ->assertHasNoErrors();

        $this->assertEmpty($this->stored(LegalLinks::PRIVACY));
        $this->assertEmpty($this->stored(LegalLinks::TERMS));
        $this->assertNull(app(LegalLinks::class)->chosenPageId(LegalLinks::PRIVACY, $this->org));
        $this->assertNull(app(LegalLinks::class)->chosenPageId(LegalLinks::TERMS, $this->org));
    }

    public function test_another_organizations_page_is_refused(): void
    {
        $foreign = $this->page(Organization::factory()->equipmentRental()->create(), 'obca');

        foreach (LegalLinks::KEYS as $key) {
            Livewire::test(SystemSettings::class)
                ->set('data.cms.'.$key, $foreign->id)
                ->call('saveCmsSettings')
                ->assertHasErrors(['data.cms.'.$key]);

            $this->assertNull($this->stored($key));
        }
    }

    public function test_another_organizations_page_is_refused_as_homepage(): void
    {
        $foreign = $this->page(Organization::factory()->equipmentRental()->create(), 'obca-glowna');

        Livewire::test(SystemSettings::class)
            ->set('data.cms.homepage_page_id', $foreign->id)
            ->call('saveCmsSettings')
            ->assertHasErrors(['data.cms.homepage_page_id']);

        $this->assertSame($this->home->id, (int) $this->stored('homepage_page_id'));
    }

    public function test_an_own_unpublished_page_still_saves_as_homepage(): void
    {
        $draft = $this->page($this->org, 'nowa-glowna', ['published_at' => null]);

        Livewire::test(SystemSettings::class)
            ->set('data.cms.homepage_page_id', $draft->id)
            ->call('saveCmsSettings')
            ->assertHasNoErrors();

        $this->assertSame($draft->id, (int) $this->stored('homepage_page_id'));
    }

    public function test_the_select_offers_only_this_organizations_pages_and_marks_drafts(): void
    {
        $draft = $this->page($this->org, 'szkic', ['title' => 'Szkic regulaminu', 'published_at' => null]);
        $this->page(Organization::factory()->equipmentRental()->create(), 'obca', ['title' => 'Cudzy dokument']);

        $expected = [$draft->id => 'Szkic regulaminu (nieopublikowana)', $this->home->id => 'Strona start'];

        $settings = Livewire::test(SystemSettings::class)->instance();
        $selects = collect($settings->form->getFlatComponents(withHidden: true))
            ->filter(fn ($component): bool => $component instanceof Select)
            ->keyBy(fn (Select $select): string => $select->getStatePath());

        foreach (LegalLinks::KEYS as $key) {
            $select = $selects->get('data.cms.'.$key);

            $this->assertNotNull($select);
            $this->assertTrue($select->isSearchable());
            $this->assertEquals($expected, $select->getOptions());
        }
    }

    public function test_a_global_row_is_not_shown_to_a_tenant_that_never_chose(): void
    {
        $this->row(null, LegalLinks::PRIVACY, $this->home->id);

        Livewire::test(SystemSettings::class)
            ->assertSet('data.cms.'.LegalLinks::PRIVACY, null)
            ->assertSet('data.cms.'.LegalLinks::TERMS, null);
    }

    public function test_an_unpublished_choice_says_the_link_is_hidden(): void
    {
        $draft = $this->page($this->org, 'szkic', ['published_at' => null]);
        $this->row($this->org, LegalLinks::PRIVACY, $draft->id);

        Livewire::test(SystemSettings::class)->assertSee('Po zapisaniu link „Polityka prywatności” nie będzie widoczny w stopce');
    }

    public function test_a_deleted_choice_does_not_block_saving_the_tab(): void
    {
        $gone = $this->page($this->org, 'usunieta');
        $this->row($this->org, LegalLinks::PRIVACY, $gone->id);
        $gone->delete();

        Livewire::test(SystemSettings::class)
            ->assertSet('data.cms.'.LegalLinks::PRIVACY, null)
            ->call('saveCmsSettings')
            ->assertHasNoErrors();
    }
}
