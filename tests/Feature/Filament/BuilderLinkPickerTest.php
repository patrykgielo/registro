<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\PageLayout;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Models\Organization;
use App\Models\Page;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Offer phase 2, step 2.1, panel side: the link field stores a pointer next to the address, an old
 * block (plain address only) is untouched, a tampered payload cannot store a foreign or inconsistent
 * pointer, and a pointer to something hidden or deleted never blocks saving the page.
 */
class BuilderLinkPickerTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Organization $other;

    private Page $page;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->other = Organization::factory()->equipmentRental()->create();

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->org->id, ['role' => 'admin']);

        $this->page = Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Linki',
            'slug' => 'linki',
            'layout' => PageLayout::DEFAULT,
            'content' => [
                ['type' => 'hero', 'data' => [
                    'background_type' => 'gradient',
                    'title' => 'Hero',
                    'cta_buttons' => [['text' => 'Katalog', 'url' => 'https://example.com', 'style' => 'primary']],
                ]],
                ['type' => 'cta', 'data' => [
                    'heading' => 'Wezwanie',
                    'button_text' => 'Kliknij',
                    'button_url' => '/wypozyczalnia',
                    'style' => 'primary',
                ]],
                ['type' => 'content_grid', 'data' => [
                    'content_type' => 'services', 'mode' => 'query', 'columns' => '3', 'heading' => 'Siatka',
                    'query' => ['limit' => 6, 'sort' => 'manual', 'new_days' => 30, 'see_all_url' => '/wypozyczalnia'],
                ]],
            ],
        ]);

        session(['tenant_id' => $this->org->id]);
        $this->actingAs($admin);
    }

    private function open(): Testable
    {
        // The resolver memoises per request; a Livewire test shares one container across calls.
        $this->app->forgetScopedInstances();

        return Livewire::test(EditPage::class, ['record' => $this->page->getKey()]);
    }

    /**
     * State path of the data array that holds a block's link field(s), by block type.
     *
     * @return array{0: string, 1: string} [path of the container, name of the url key]
     */
    private function linkContainer(Testable $component, string $blockType): array
    {
        foreach ($component->get('data.content') as $uuid => $block) {
            if ($block['type'] !== $blockType) {
                continue;
            }

            return match ($blockType) {
                'cta' => ["data.content.{$uuid}.data", 'button_url'],
                'content_grid' => ["data.content.{$uuid}.data.query", 'see_all_url'],
                default => ["data.content.{$uuid}.data.cta_buttons.".array_key_first($block['data']['cta_buttons']), 'url'],
            };
        }

        $this->fail("no `{$blockType}` block in the form state");
    }

    /**
     * @return array<int, array{type: string, data: array<string, mixed>}>
     */
    private function saved(): array
    {
        return $this->page->fresh()->content;
    }

    private function category(string $slug, bool $active = true, ?Organization $org = null): RentalCategory
    {
        return RentalCategory::factory()->create([
            'organization_id' => ($org ?? $this->org)->id,
            'name' => 'Kategoria '.$slug,
            'slug' => $slug,
            'is_active' => $active,
        ]);
    }

    public function test_a_block_saved_before_pointers_existed_opens_and_saves_unchanged(): void
    {
        $this->open()->call('save')->assertHasNoErrors();

        $json = json_encode($this->saved(), JSON_UNESCAPED_SLASHES);

        $this->assertStringNotContainsString('_ref', $json, 'an untouched link must not gain a pointer key');
        $this->assertStringContainsString('"https://example.com"', $json);
        $this->assertSame('/wypozyczalnia', $this->saved()[1]['data']['button_url']);
        $this->assertSame('/wypozyczalnia', $this->saved()[2]['data']['query']['see_all_url']);
    }

    public function test_picking_a_target_stores_the_pointer_and_its_current_path(): void
    {
        $category = $this->category('wiertarki');
        $component = $this->open();
        [$base, $key] = $this->linkContainer($component, 'hero');

        $component->set("{$base}.{$key}_ref", "rental_category:{$category->id}")->call('save')->assertHasNoErrors();

        $button = $this->saved()[0]['data']['cta_buttons'][0];
        $this->assertSame('/wypozyczalnia/wiertarki', $button['url']);
        $this->assertEquals(['type' => 'rental_category', 'id' => $category->id], $button['url_ref']);
    }

    public function test_the_same_works_for_the_cta_button_and_the_see_all_link(): void
    {
        $promotion = Promotion::factory()->active()->create(['organization_id' => $this->org->id, 'slug' => 'wiosna']);
        $category = $this->category('wiertarki');
        $component = $this->open();

        [$ctaBase, $ctaKey] = $this->linkContainer($component, 'cta');
        [$gridBase, $gridKey] = $this->linkContainer($component, 'content_grid');

        $component
            ->set("{$ctaBase}.{$ctaKey}_ref", "promotion:{$promotion->id}")
            ->set("{$gridBase}.{$gridKey}_ref", 'catalogue:rentals')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('/promocje/wiosna', $this->saved()[1]['data']['button_url']);
        $this->assertEquals(['type' => 'promotion', 'id' => $promotion->id], $this->saved()[1]['data']['button_url_ref']);
        $this->assertSame('/wypozyczalnia', $this->saved()[2]['data']['query']['see_all_url']);
        $this->assertEquals(['type' => 'catalogue', 'id' => 'rentals'], $this->saved()[2]['data']['query']['see_all_url_ref']);
        $this->assertNotNull($category);
    }

    public function test_clearing_the_pointer_keeps_the_address_and_drops_the_key(): void
    {
        $category = $this->category('wiertarki');
        $component = $this->open();
        [$base, $key] = $this->linkContainer($component, 'hero');

        $component->set("{$base}.{$key}_ref", "rental_category:{$category->id}")->call('save');
        $this->assertArrayHasKey('url_ref', $this->saved()[0]['data']['cta_buttons'][0]);

        $reopened = $this->open();
        [$base, $key] = $this->linkContainer($reopened, 'hero');
        $reopened->assertSet("{$base}.{$key}_ref", "rental_category:{$category->id}")
            ->set("{$base}.{$key}_ref", null)
            ->call('save')
            ->assertHasNoErrors();

        $button = $this->saved()[0]['data']['cta_buttons'][0];
        $this->assertArrayNotHasKey('url_ref', $button);
        $this->assertSame('/wypozyczalnia/wiertarki', $button['url']);
    }

    public function test_a_typed_address_without_a_pointer_still_validates_on_the_url_path(): void
    {
        $component = $this->open();
        [$base, $key] = $this->linkContainer($component, 'hero');

        $component->set("{$base}.{$key}", 'javascript:alert(1)')->call('save')->assertHasErrors(["{$base}.{$key}"]);

        $component->set("{$base}.{$key}", 'https://example.org/a')->call('save')->assertHasNoErrors();
        $this->assertStringNotContainsString('_ref', json_encode($this->saved()[0]));
    }

    public function test_a_pointer_to_another_tenants_object_is_refused_and_nothing_is_saved(): void
    {
        $foreign = $this->category('cudza', org: $this->other);
        $component = $this->open();
        [$base, $key] = $this->linkContainer($component, 'hero');

        $component->set("{$base}.{$key}_ref", "rental_category:{$foreign->id}")->call('save')->assertHasErrors(["{$base}.{$key}_ref"]);

        $this->assertStringNotContainsString('_ref', json_encode($this->saved()));
    }

    public function test_a_malformed_pointer_in_the_payload_is_refused(): void
    {
        $component = $this->open();
        [$base, $key] = $this->linkContainer($component, 'hero');

        $component->set("{$base}.{$key}_ref", 'page:abc')->call('save')->assertHasErrors(["{$base}.{$key}_ref"]);
    }

    public function test_the_server_recomputes_the_address_from_the_pointer(): void
    {
        $category = $this->category('wiertarki');
        $component = $this->open();
        [$base, $key] = $this->linkContainer($component, 'hero');

        $component
            ->set("{$base}.{$key}_ref", "rental_category:{$category->id}")
            ->set("{$base}.{$key}", '/falszywy-adres') // what a tampered payload could send
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('/wypozyczalnia/wiertarki', $this->saved()[0]['data']['cta_buttons'][0]['url']);
    }

    public function test_a_pointer_to_a_hidden_target_does_not_block_saving_and_is_explained(): void
    {
        $hidden = $this->category('ukryta', active: false);
        $component = $this->open();
        [$base, $key] = $this->linkContainer($component, 'hero');

        $component->set("{$base}.{$key}_ref", "rental_category:{$hidden->id}")->call('save')->assertHasNoErrors();
        $this->assertSame($hidden->id, $this->saved()[0]['data']['cta_buttons'][0]['url_ref']['id']);

        $html = $this->open()->html();
        $this->assertStringContainsString('lt-card--warn', $html, 'an orange card, not an error');
        $this->assertStringContainsString('jest nieaktywna', $html);
        $this->assertStringContainsString('przycisk jest teraz ukryty na stronie', $html);
        $this->assertStringContainsString('Wybierz inny cel', $html);

        // Saving any other field of the page is not blocked by it.
        $reopened = $this->open();
        $reopened->fillForm(['title' => 'Nowy tytuł'])->call('save')->assertHasNoErrors();
        $this->assertSame('Nowy tytuł', $this->page->fresh()->title);
    }

    public function test_a_pointer_to_a_deleted_target_does_not_block_saving(): void
    {
        $category = $this->category('znika');
        $component = $this->open();
        [$base, $key] = $this->linkContainer($component, 'hero');
        $component->set("{$base}.{$key}_ref", "rental_category:{$category->id}")->call('save')->assertHasNoErrors();

        $category->delete();

        $reopened = $this->open();
        $reopened->call('save')->assertHasNoErrors();
        $this->assertSame($category->id, $this->saved()[0]['data']['cta_buttons'][0]['url_ref']['id'], 'the stale pointer is kept, not silently dropped');
        $html = $this->open()->html();
        $this->assertStringContainsString('Cel został usunięty', $html);
        $this->assertStringContainsString('Wybierz inny cel', $html);
    }

    public function test_a_picked_target_is_described_by_name_with_the_address_only_as_a_note(): void
    {
        $category = $this->category('wiertarki');
        $component = $this->open();
        [$base, $key] = $this->linkContainer($component, 'hero');
        $component->set("{$base}.{$key}_ref", "rental_category:{$category->id}")->call('save');

        $html = $this->open()->html();

        $this->assertStringContainsString('Kategoria: Kategoria wiertarki', $html);
        $this->assertStringContainsString('0 produktów · adres: /wypozyczalnia/wiertarki', $html, 'the human line first, the address as a note');
        $this->assertStringContainsString('Zmień', $html);
        $this->assertStringContainsString('Otwórz na stronie', $html);
        $this->assertStringContainsString('Dokąd prowadzi przycisk', $html);
    }

    public function test_an_old_block_with_a_plain_address_shows_it_as_an_own_link(): void
    {
        $html = $this->open()->html();

        $this->assertStringContainsString('Własny link: https://example.com', $html);
        $this->assertStringNotContainsString('adres: https://example.com', $html, 'an own address is the main text, not a note');
    }

    /**
     * Calls an exposed method of the visible link control the way the browser does and returns its answer.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function callControl(Testable $component, string $method, array $arguments, string $statePathSuffix = 'cta_buttons'): array
    {
        preg_match_all('/componentKey: (?:&#039;|\')([^\'&]+?)(?:&#039;|\')/', $component->html(), $matches);
        $key = collect($matches[1])->first(fn (string $candidate): bool => str_contains($candidate, $statePathSuffix) && str_ends_with($candidate, '_ref'));

        $this->assertNotNull($key, 'the control carries its component key');

        $component->call('callSchemaComponentMethod', $key, $method, $arguments);

        return $component->effects['returns'][0] ?? [];
    }

    public function test_picking_a_suggestion_in_the_control_stores_the_pointer_and_the_path(): void
    {
        $category = $this->category('wiertarki');
        $component = $this->open();
        [$base, $key] = $this->linkContainer($component, 'hero');

        $answer = $this->callControl($component, 'pick', ['key' => "rental_category:{$category->id}"]);

        $this->assertTrue($answer['ok']);
        $component->assertSet("{$base}.{$key}_ref", "rental_category:{$category->id}")->assertSet("{$base}.{$key}", '/wypozyczalnia/wiertarki');
        $component->call('save')->assertHasNoErrors();
        $this->assertEquals(['type' => 'rental_category', 'id' => $category->id], $this->saved()[0]['data']['cta_buttons'][0]['url_ref']);
    }

    public function test_the_control_refuses_a_target_that_is_not_this_tenants(): void
    {
        $foreign = $this->category('cudza', org: $this->other);
        $component = $this->open();
        [$base, $key] = $this->linkContainer($component, 'hero');

        $answer = $this->callControl($component, 'pick', ['key' => "rental_category:{$foreign->id}"]);

        $this->assertFalse($answer['ok']);
        $this->assertStringNotContainsString('cudza', json_encode($answer));
        $component->assertSet("{$base}.{$key}_ref", null);
    }

    public function test_own_address_drops_the_pointer_and_is_normalised(): void
    {
        $category = $this->category('wiertarki');
        $component = $this->open();
        [$base, $key] = $this->linkContainer($component, 'hero');
        $component->set("{$base}.{$key}_ref", "rental_category:{$category->id}")->call('save');

        $reopened = $this->open();
        [$base, $key] = $this->linkContainer($reopened, 'hero');
        $answer = $this->callControl($reopened, 'useOwnAddress', ['address' => '600 100 200']);

        $this->assertTrue($answer['ok']);
        $reopened->assertSet("{$base}.{$key}_ref", null)->assertSet("{$base}.{$key}", 'tel:600100200');
        $reopened->call('save')->assertHasNoErrors();

        $button = $this->saved()[0]['data']['cta_buttons'][0];
        $this->assertArrayNotHasKey('url_ref', $button, 'switching to an own address removes the pointer');
        $this->assertSame('tel:600100200', $button['url']);
    }

    public function test_an_unsafe_own_address_is_refused_with_a_message(): void
    {
        $component = $this->open();
        [$base, $key] = $this->linkContainer($component, 'hero');

        $answer = $this->callControl($component, 'useOwnAddress', ['address' => 'javascript:alert(1)']);

        $this->assertFalse($answer['ok']);
        $this->assertNotEmpty($answer['message']);
        $component->assertSet("{$base}.{$key}", 'https://example.com');
    }

    public function test_the_control_searches_grouped_suggestions_of_this_tenant(): void
    {
        $this->category('nagrzewnice');
        $this->category('nagrzewnice-cudze', org: $this->other);
        $component = $this->open();

        $answer = $this->callControl($component, 'getLinkResults', ['search' => 'nagrz']);

        $this->assertSame('Kategorie', $answer[0]['label']);
        $this->assertSame(['Kategoria nagrzewnice'], array_column($answer[0]['items'], 'name'));
        $this->assertSame('KAT', $answer[0]['items'][0]['chip']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function typedAddresses(): array
    {
        return [
            'e-mail' => ['biuro@example.com', 'mailto:biuro@example.com'],
            'phone with spaces' => ['+48 600 100 200', 'tel:+48600100200'],
            'bare domain' => ['example.com/oferta', 'https://example.com/oferta'],
            'path stays' => ['/kontakt', '/kontakt'],
            'anchor stays' => ['#cennik', '#cennik'],
            'a full address stays' => ['https://example.org/a', 'https://example.org/a'],
            'text with spaces stays (and is refused later)' => ['to nie adres', 'to nie adres'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('typedAddresses')]
    public function test_a_typed_address_is_turned_into_the_form_the_site_understands(string $typed, string $expected): void
    {
        $this->assertSame($expected, \App\Filament\Forms\Components\LinkTargetField::normaliseAddress($typed));
    }
}
