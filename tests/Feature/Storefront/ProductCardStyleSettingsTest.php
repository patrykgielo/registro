<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Actions\Onboarding\SeedTenantWebsite;
use App\Enums\PageLayout;
use App\Enums\ProductCardStyle;
use App\Filament\Pages\DesignHub;
use App\Filament\Pages\SystemSettings;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Models\Organization;
use App\Models\Page;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Support\Settings\SettingsManager;
use App\Support\Storefront\ProductGridStyle;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Where the product tile style and colour theme come from: block -> site setting -> soft. The setting is
 * edited in "Ustawienia systemu -> Wygląd", the override in the "Siatka treści" block.
 */
class ProductCardStyleSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super-admin', 'admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->org->enableModule('design');

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->org->id, ['role' => 'admin']);

        session(['tenant_id' => $this->org->id]);
        $this->actingAs($admin);
        Filament::setTenant($this->org);
    }

    private function setting(): SettingsManager
    {
        return app(SettingsManager::class);
    }

    // Enum and resolution --------------------------------------------------------------------------

    public function test_an_unknown_or_missing_value_is_soft(): void
    {
        foreach ([null, '', 'inherit', 'Soft', 'miekki'] as $value) {
            $this->assertSame(ProductCardStyle::Soft, ProductCardStyle::resolve($value), var_export($value, true));
        }

        $this->assertSame(ProductCardStyle::Industrial, ProductCardStyle::resolve('industrial'));
    }

    public function test_the_panel_options_cover_every_style(): void
    {
        $this->assertSame(['soft' => 'Miękki', 'technical' => 'Techniczny', 'catalog' => 'Katalogowy', 'industrial' => 'Budowlany'], ProductCardStyle::options());
        $this->assertSame(array_keys(ProductCardStyle::options()), array_keys(ProductCardStyle::descriptions()));
        $this->assertSame([true], array_values(array_unique(array_map(fn (string $text): bool => str_ends_with($text, '.'), ProductCardStyle::descriptions()))));
        $this->assertSame([ProductCardStyle::Technical], array_values(array_filter(ProductCardStyle::cases(), fn (ProductCardStyle $s): bool => $s->showsDeposit())));
    }

    public function test_the_setting_is_read_per_tenant_and_defaults_to_soft(): void
    {
        $this->assertSame(ProductCardStyle::Soft, $this->setting()->productCardStyle());

        $this->setting()->set('appearance.product_card_style', 'catalog');
        $this->assertSame(ProductCardStyle::Catalog, $this->setting()->productCardStyle());

        Filament::setTenant(Organization::factory()->create());
        $this->assertSame(ProductCardStyle::Soft, $this->setting()->productCardStyle());
    }

    public function test_the_block_overrides_the_setting_and_inherit_follows_it(): void
    {
        $this->setting()->set('appearance.product_card_style', 'technical');

        $this->assertSame(ProductCardStyle::Catalog, ProductGridStyle::forBlock(['product_card_style' => 'catalog']));
        $this->assertSame(ProductCardStyle::Soft, ProductGridStyle::forBlock(['product_card_style' => 'soft']), 'an explicit soft is a choice');

        foreach ([[], ['product_card_style' => null], ['product_card_style' => ''], ['product_card_style' => 'inherit'], ['product_card_style' => 'x'], ['product_card_style' => ['x']]] as $data) {
            $this->assertSame(ProductCardStyle::Technical, ProductGridStyle::forBlock($data), json_encode($data));
        }
    }

    /** @param  array<string, mixed>  $data */
    #[DataProvider('themes')]
    public function test_the_colour_theme(array $data, bool $sectionIsDark, string $theme): void
    {
        $this->assertSame($theme, ProductGridStyle::themeForBlock($data, $sectionIsDark));
    }

    /** @return array<string, array{array<string, mixed>, bool, string}> */
    public static function themes(): array
    {
        return [
            'light on a dark section' => [['service_card_variant' => 'default'], true, 'light'],
            'dark on a light section' => [['service_card_variant' => 'dark'], false, 'dark'],
            'auto, dark section' => [['service_card_variant' => 'auto'], true, 'dark'],
            'auto, light section' => [['service_card_variant' => 'auto'], false, 'light'],
            'missing, dark section' => [[], true, 'dark'],
            'missing, light section' => [[], false, 'light'],
        ];
    }

    // System settings ------------------------------------------------------------------------------

    private function row(): ?Setting
    {
        return Setting::withoutGlobalScope('organization')
            ->where('organization_id', $this->org->id)->where('group', 'appearance')->where('key', 'product_card_style')->first();
    }

    public function test_the_appearance_tab_shows_soft_when_nothing_is_stored_and_saves_the_choice(): void
    {
        $page = Livewire::test(SystemSettings::class);
        $page->assertSet('data.appearance.product_card_style', 'soft');

        $page->set('data.appearance.product_card_style', 'industrial')->call('saveAppearanceSettings')->assertHasNoErrors();

        $this->assertSame('industrial', $this->row()?->value[0]);
        $this->assertSame(ProductCardStyle::Industrial, $this->setting()->productCardStyle());
        Livewire::test(SystemSettings::class)->assertSet('data.appearance.product_card_style', 'industrial');
    }

    public function test_the_appearance_tab_refuses_an_unknown_style(): void
    {
        Livewire::test(SystemSettings::class)
            ->set('data.appearance.product_card_style', 'neon')
            ->call('saveAppearanceSettings')
            ->assertHasErrors(['data.appearance.product_card_style']);

        $this->assertNull($this->row());
    }

    public function test_an_unknown_stored_style_opens_as_soft_and_does_not_block_the_tab(): void
    {
        $this->setting()->set('appearance.product_card_style', 'neon');

        Livewire::test(SystemSettings::class)
            ->assertSet('data.appearance.product_card_style', 'soft')
            ->call('saveAppearanceSettings')
            ->assertHasNoErrors();
    }

    public function test_saving_the_brand_identity_keeps_the_style(): void
    {
        $this->setting()->set('appearance.product_card_style', 'technical');

        Livewire::test(DesignHub::class)
            ->set('data.appearance.logo_alt', 'Logo')
            ->call('saveBrandIdentitySettings')
            ->assertHasNoErrors();

        $this->assertSame('technical', $this->row()?->value[0]);
        $this->assertSame('Logo', $this->setting()->get('appearance.logo_alt'));
    }

    // "Siatka treści" block ------------------------------------------------------------------------

    /** @param  array<string, mixed>  $data */
    private function openPage(array $data): Testable
    {
        $page = Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Oferta',
            'slug' => 'oferta',
            'layout' => PageLayout::DEFAULT,
            'content' => [['type' => 'content_grid', 'data' => $data + ['columns' => '3']]],
        ]);

        return Livewire::test(EditPage::class, ['record' => $page->getKey()]);
    }

    private function productId(): int
    {
        return Service::factory()->itemRental()->create(['organization_id' => $this->org->id])->id;
    }

    private function blockPath(Testable $page, string $field): string
    {
        return 'data.content.'.array_key_first($page->get('data.content')).".data.{$field}";
    }

    public function test_a_block_saved_before_the_style_field_loads_and_saves(): void
    {
        $page = $this->openPage(['content_type' => 'services', 'content_items' => [$this->productId()], 'service_card_variant' => 'default']);

        $page->call('save')->assertHasNoFormErrors();

        $data = Page::withoutGlobalScopes()->firstOrFail()->content[0]['data'];
        $this->assertSame('default', $data['service_card_variant']);
        $this->assertContains($data['product_card_style'] ?? null, [null, 'inherit']);
    }

    public function test_the_block_offers_inherit_and_the_four_styles_and_stores_the_choice(): void
    {
        $page = $this->openPage(['content_type' => 'services', 'content_items' => [$this->productId()]]);
        $path = $this->blockPath($page, 'product_card_style');

        $page->assertFormFieldExists(substr($path, strlen('data.')), function (Select $field): bool {
            $this->assertSame(
                ['inherit' => 'Jak na całej stronie', 'soft' => 'Miękki', 'technical' => 'Techniczny', 'catalog' => 'Katalogowy', 'industrial' => 'Budowlany'],
                $field->getOptions(),
            );
            $this->assertSame('inherit', $field->getDefaultState());

            return true;
        });

        $page->set($path, 'catalog')->call('save')->assertHasNoFormErrors();

        $this->assertSame('catalog', Page::withoutGlobalScopes()->firstOrFail()->content[0]['data']['product_card_style']);
    }

    public function test_the_style_fields_are_shown_only_for_products(): void
    {
        $page = $this->openPage(['content_type' => 'posts', 'content_items' => []]);

        foreach (['product_card_style', 'service_card_variant'] as $field) {
            $page->assertFormFieldIsHidden(substr($this->blockPath($page, $field), strlen('data.')));
        }
    }

    public function test_a_new_website_block_inherits_the_site_style(): void
    {
        $block = (new \ReflectionMethod(SeedTenantWebsite::class, 'contentGridBlock'))->invoke(app(SeedTenantWebsite::class), [1]);

        $this->assertSame('inherit', $block['data']['product_card_style']);
    }
}
