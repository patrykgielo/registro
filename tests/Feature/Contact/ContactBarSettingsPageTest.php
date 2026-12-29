<?php

declare(strict_types=1);

namespace Tests\Feature\Contact;

use App\Filament\Pages\ContactBarSettings;
use App\Models\Location;
use App\Models\Organization;
use App\Models\Setting;
use App\Models\User;
use App\Support\LocationContext;
use App\Support\Settings\SettingsManager;
use App\Support\Storefront\ContactBarColours;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Package 6C: the panel page "Pasek kontaktu" — access, saved values, preview. */
class ContactBarSettingsPageTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('pl');
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00', 'Europe/Warsaw'));

        foreach (['super-admin', 'admin', 'staff'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->actAs($this->org);
    }

    private function actAs(Organization $organization, string $role = 'admin'): void
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->organizations()->attach($organization->id);

        $this->actingAs($user);
        // Not a request attribute: Livewire::test() swaps the request.
        Filament::setTenant($organization);
    }

    private function settings(): SettingsManager
    {
        return app(SettingsManager::class);
    }

    private function page(): Testable
    {
        // Each mount stands for a new request. Not forgetScopedInstances(): Filament's tenant is scoped too.
        request()->attributes->remove('storefront.contact_chrome');
        app()->forgetInstance(LocationContext::class);

        return Livewire::test(ContactBarSettings::class);
    }

    private function store(Organization $organization, string $key, mixed $value): void
    {
        Setting::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $organization->id, 'group' => 'contact_bar', 'key' => $key],
            ['value' => [$value]]
        );
        Cache::flush();
    }

    private function rows(): int
    {
        return Setting::withoutGlobalScope('organization')->where('group', 'contact_bar')->count();
    }

    public function test_the_owner_may_open_the_page_and_a_role_without_rights_may_not(): void
    {
        $this->assertTrue(ContactBarSettings::canAccess());
        $this->assertTrue(ContactBarSettings::shouldRegisterNavigation());
        $this->page()->assertOk();

        $this->actAs($this->org, 'staff');

        $this->assertFalse(ContactBarSettings::canAccess());
        $this->page()->assertForbidden();
    }

    public function test_a_company_without_rows_sees_the_defaults_also_after_the_storefront_cached_them(): void
    {
        foreach ([1, 2] as $pass) {
            $this->page()
                ->assertSet('data.enabled', true)
                ->assertSet('data.phone_buttons_enabled', true)
                ->assertSet('data.colour', 'dark');

            // What a storefront request does between the two passes: cache the defaults.
            $this->assertTrue($this->settings()->isContactBarEnabled());
            $this->assertTrue($this->settings()->isContactDockEnabled());
            $this->assertSame('dark', $this->settings()->contactBarColour());
            $this->assertNull($this->settings()->contactBarCustomColour());
        }

        $this->assertSame(0, $this->rows());
    }

    public function test_every_value_is_saved_and_read_back(): void
    {
        $this->assertTrue($this->settings()->isContactBarEnabled());

        $this->page()
            ->fillForm(['enabled' => false, 'phone_buttons_enabled' => false, 'colour' => 'custom'])
            ->fillForm(['custom_colour' => '#FF8800'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Zapisano ustawienia paska kontaktu');

        Cache::flush();

        $this->assertFalse($this->settings()->isContactBarEnabled());
        $this->assertFalse($this->settings()->isContactDockEnabled());
        $this->assertSame('custom', $this->settings()->contactBarColour());
        $this->assertSame('#ff8800', $this->settings()->contactBarCustomColour());
        $this->assertSame(4, $this->rows());
        $this->assertSame(4, Setting::withoutGlobalScope('organization')
            ->where(['organization_id' => $this->org->id, 'group' => 'contact_bar'])->count());

        $this->page()
            ->assertSet('data.enabled', false)
            ->assertSet('data.phone_buttons_enabled', false)
            ->assertSet('data.colour', 'custom')
            ->assertSet('data.custom_colour', '#ff8800')
            ->fillForm(['enabled' => true, 'colour' => 'light'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($this->settings()->isContactBarEnabled());
        $this->assertSame('light', $this->settings()->contactBarColour());
        // The colour picked earlier is not lost while another choice is in force.
        $this->assertSame('#ff8800', $this->settings()->contactBarCustomColour());
    }

    /** @return array<string, array{?string}> */
    public static function badColours(): array
    {
        return [
            'empty' => [null],
            'name' => ['red'],
            'short form' => ['#fff'],
            'not hex' => ['#12345g'],
            'injection' => ['#123456; background: url(//evil)'],
        ];
    }

    #[DataProvider('badColours')]
    public function test_an_invalid_custom_colour_is_rejected_and_nothing_is_saved(?string $colour): void
    {
        $this->page()
            ->fillForm(['colour' => 'custom'])
            ->fillForm(['custom_colour' => $colour, 'enabled' => false])
            ->call('save')
            ->assertHasFormErrors(['custom_colour']);

        $this->assertSame(0, $this->rows());
    }

    public function test_an_unknown_choice_is_rejected(): void
    {
        $this->page()
            ->set('data.colour', 'rainbow')
            ->call('save')
            ->assertHasFormErrors(['colour']);

        $this->assertSame(0, $this->rows());
    }

    public function test_injected_stored_values_fall_back_to_dark(): void
    {
        $dark = ContactBarColours::for('dark', null, '#000000')->cssVariables();

        $this->store($this->org, 'colour', 'dark"; background: url(//evil)');
        $this->assertSame('dark', $this->settings()->contactBarColour());
        $this->assertSame($dark, ContactBarColours::current()->cssVariables());

        $this->store($this->org, 'colour', 'custom');
        $this->store($this->org, 'custom_colour', '#fff;} body{display:none');
        $this->assertNull($this->settings()->contactBarCustomColour());
        $this->assertSame($dark, ContactBarColours::current()->cssVariables());

        $this->page()->assertDontSee('display:none}', false)->assertDontSee('body{display', false);
    }

    public function test_one_companys_settings_do_not_touch_another(): void
    {
        $this->page()
            ->fillForm(['enabled' => false, 'colour' => 'light'])
            ->call('save')
            ->assertHasNoFormErrors();

        $other = Organization::factory()->equipmentRental()->create();
        $this->actAs($other);

        $this->assertTrue($this->settings()->isContactBarEnabled());
        $this->assertSame('dark', $this->settings()->contactBarColour());
        $this->page()->assertSet('data.enabled', true)->assertSet('data.colour', 'dark');
    }

    public function test_without_a_company_nothing_is_written(): void
    {
        Filament::setTenant(null, isQuiet: true);

        // Said out loud, not a button that does nothing.
        $this->page()->call('save')->assertNotified('Nie zapisano: nie wybrano firmy');

        $this->assertSame(0, $this->rows());
    }

    public function test_the_preview_shows_real_data_and_follows_the_unsaved_form(): void
    {
        Location::factory()->create([
            'organization_id' => $this->org->id,
            'phone' => '611 222 333',
            'opening_hours' => [['label' => 'Pon-Pt', 'hours' => '7-17']],
        ]);

        $this->page()
            ->assertSee('611 222 333')
            ->assertSee('Otwarte do 17:00')
            ->assertDontSee('Przykładowe dane')
            ->assertSee('--bar-bg: #14171c', false)
            ->assertSee('data-preview="buttons"', false)
            ->assertSee('Lokalizacje')
            ->set('data.colour', 'light')
            ->assertSee('--bar-bg: #f0f1f4', false)
            ->set('data.colour', 'custom')
            ->assertSee('Wybierz własny kolor')
            ->set('data.custom_colour', '#ffff00')
            ->assertSee('--bar-bg: #ffff00', false)
            ->set('data.phone_buttons_enabled', false)
            ->assertDontSee('data-preview="buttons"', false)
            ->assertSee('Przyciski na telefonie są wyłączone.')
            ->set('data.enabled', false)
            ->assertSee('Pasek jest wyłączony')
            ->assertDontSee('data-preview="computer"', false)
            ->assertDontSee('data-preview="phone"', false);

        $this->assertSame(0, $this->rows());
    }

    public function test_the_preview_takes_hours_and_number_from_wherever_the_storefront_does(): void
    {
        Location::factory()->create([
            'organization_id' => $this->org->id,
            'phone' => null,
            'email' => null,
            'opening_hours' => [['label' => 'Pon-Pt', 'hours' => '7-17']],
        ]);
        Setting::withoutGlobalScope('organization')->create(
            ['organization_id' => $this->org->id, 'group' => 'contact', 'key' => 'phone', 'value' => ['500 100 200']]
        );
        Cache::flush();

        $this->page()
            ->assertSee('500 100 200')
            ->assertSee('Otwarte do 17:00')
            ->assertDontSee('Przykładowe dane');
    }

    public function test_the_settings_and_the_preview_are_two_columns_of_one_grid(): void
    {
        $this->page()
            ->assertSee('class="contact-bar-settings"', false)
            ->assertSee('class="contact-bar-preview"', false)
            ->assertSee('@media (min-width: 64rem)', false)
            ->assertSeeInOrder(['wire:submit="save"', 'Na komputerze', 'Na telefonie'], false);
    }

    public function test_the_preview_marks_sample_data(): void
    {
        $this->page()
            ->assertSee('Przykładowe dane')
            ->assertSee('600 100 200')
            ->assertSee('data-preview="computer"', false)
            ->assertSee('data-preview="phone"', false);
    }

    public function test_the_preview_shows_one_button_with_the_branch_and_its_state(): void
    {
        foreach (['Centrum' => '611 222 333', 'Przystań' => '622 333 444'] as $name => $phone) {
            Location::factory()->create([
                'organization_id' => $this->org->id,
                'name' => $name,
                'phone' => $phone,
                'sort_order' => $name === 'Centrum' ? 1 : 2,
                'opening_hours' => [['label' => 'Pon-Pt', 'hours' => '7-17']],
            ]);
        }

        $html = $this->page()->assertDontSee('Przykładowe dane')->html();

        // On a computer the branch, its state and then the number; on a phone the state before the name.
        $this->assertMatchesRegularExpression('~data-preview="computer".*?>Centrum</span>.*?>Otwarte do 17:00</span>.*?>611 222 333</span>~su', $html);
        $this->assertMatchesRegularExpression('~data-preview="phone".*?>Otwarte do 17:00</span>.*?>Centrum</span>~su', $html);
    }
}
