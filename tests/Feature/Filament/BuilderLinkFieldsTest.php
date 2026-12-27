<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\PageLayout;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Filament\Support\BuilderBlocks;
use App\Models\Organization;
use App\Models\Page;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The block link fields (hero / cta_banner button url, cta button_url) take a path, an absolute URL,
 * an anchor, mailto: or tel: - not only an absolute URL (Filament's `->url()` also forces type="url",
 * which makes the browser itself reject `/wypozyczalnia`). `javascript:` and friends are refused.
 */
class BuilderLinkFieldsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Page $page;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();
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
                ['type' => 'cta_banner', 'data' => [
                    'heading' => 'Banner',
                    'cta_buttons' => [['text' => 'Zadzwoń', 'url' => 'https://example.com', 'style' => 'primary']],
                ]],
                ['type' => 'cta', 'data' => [
                    'heading' => 'Wezwanie',
                    'button_text' => 'Kliknij',
                    'button_url' => 'https://example.com',
                    'style' => 'primary',
                ]],
            ],
        ]);

        session(['tenant_id' => $this->org->id]);
        $this->actingAs($admin);
    }

    private function open(): Testable
    {
        return Livewire::test(EditPage::class, ['record' => $this->page->getKey()]);
    }

    /**
     * State path of a block's link field, found by block type (Builder item keys are generated).
     */
    private function linkPath(Testable $component, string $blockType): string
    {
        foreach ($component->get('data.content') as $uuid => $block) {
            if ($block['type'] !== $blockType) {
                continue;
            }

            if ($blockType === 'cta') {
                return "data.content.{$uuid}.data.button_url";
            }

            $buttonKey = array_key_first($block['data']['cta_buttons']);

            return "data.content.{$uuid}.data.cta_buttons.{$buttonKey}.url";
        }

        $this->fail("no `{$blockType}` block in the form state");
    }

    /** @return array<string, array{0: string}> */
    public static function linkBlocks(): array
    {
        return ['hero' => ['hero'], 'cta_banner' => ['cta_banner'], 'cta' => ['cta']];
    }

    #[DataProvider('linkBlocks')]
    public function test_a_relative_path_is_saved_without_errors(string $blockType): void
    {
        $component = $this->open();
        $path = $this->linkPath($component, $blockType);

        $component->set($path, '/wypozyczalnia')->call('save')->assertHasNoErrors();

        $this->assertStringContainsString('"/wypozyczalnia"', json_encode($this->page->fresh()->content, JSON_UNESCAPED_SLASHES));
    }

    #[DataProvider('linkBlocks')]
    public function test_a_javascript_url_is_rejected_on_the_right_path(string $blockType): void
    {
        $component = $this->open();
        $path = $this->linkPath($component, $blockType);

        $component->set($path, 'javascript:alert(1)')->call('save')->assertHasErrors([$path]);

        $this->assertStringNotContainsString('javascript:', json_encode($this->page->fresh()->content));
    }

    public function test_the_link_inputs_are_not_type_url(): void
    {
        $html = $this->open()->html();

        $this->assertStringNotContainsString('type="url"', $html, 'a type="url" input makes the browser refuse `/wypozyczalnia`');
        $this->assertStringContainsString('role="combobox"', $html, 'the one visible control is the search box');
    }

    public function test_the_link_field_helper_builds_a_text_input_with_the_rule(): void
    {
        $field = BuilderBlocks::linkField('url', 'URL');

        $type = $field->getType();
        $this->assertSame('text', $type instanceof \BackedEnum ? $type->value : $type);
        $this->assertSame(2048, $field->getMaxLength());
    }
}
