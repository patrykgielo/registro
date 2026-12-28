<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Enums\PageLayout;
use App\Models\Organization;
use App\Models\Page;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The one block renderer of the pages: stored content is untrusted, narrow blocks get a container on the home layout. */
class BuilderBlocksDispatcherTest extends TestCase
{
    use RefreshDatabase;

    private const CONTAINER = '<div class="container mx-auto px-4 pt-8">';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $org = Organization::create(['name' => 'Demo', 'slug' => 'demo', 'booking_type' => 'both', 'owner_id' => User::factory()->create()->id]);
        session(['tenant_id' => $org->id]);
    }

    /** @return array<string, array{PageLayout}> */
    public static function layouts(): array
    {
        return array_combine(
            array_column(PageLayout::cases(), 'value'),
            array_map(fn (PageLayout $layout): array => [$layout], PageLayout::cases()),
        );
    }

    #[DataProvider('layouts')]
    public function test_broken_blocks_do_not_break_the_page(PageLayout $layout): void
    {
        $broken = ['text', ['data' => []], ['type' => ['x'], 'data' => []], ['type' => 'nobody', 'data' => []]];

        foreach (['image', 'gallery', 'video', 'cta', 'quote', 'two_columns', 'three_columns', 'category_tiles', 'product_tabs', 'inquiry_form'] as $type) {
            $broken[] = ['type' => $type];
            $broken[] = ['type' => $type, 'data' => 'x'];
            $broken[] = ['type' => $type, 'data' => []];
        }

        $broken[] = ['type' => 'gallery', 'data' => ['images' => [['x']]]];
        $broken[] = ['type' => 'quote', 'data' => ['quote' => 'Zdanie po błędach']];

        Page::create([
            'organization_id' => session('tenant_id'),
            'title' => 'Strona',
            'slug' => 'strona',
            'layout' => $layout,
            'published_at' => now()->subDay(),
            'content' => $broken,
        ]);

        $this->get('http://demo.registro.local/strona')->assertOk()->assertSee('Zdanie po błędach');
    }

    public function test_only_the_narrow_blocks_of_a_page_without_a_container_get_one(): void
    {
        $blocks = [
            ['type' => 'quote', 'data' => ['quote' => 'Zdanie']],
            ['type' => 'text_block', 'data' => ['content' => '<p>Akapit</p>']],
        ];

        $render = fn (string $attributes): string => (string) $this->blade(
            "<x-cms.partials.builder-blocks :blocks=\"\$blocks\" {$attributes} />",
            ['blocks' => $blocks],
        );

        $this->assertSame(1, substr_count($render('contained'), self::CONTAINER));
        $this->assertStringNotContainsString(self::CONTAINER, $render(''));
        $this->assertStringNotContainsString(self::CONTAINER, $render('full-width'));
    }

    /** @return array<string, array{string, string, array<string, mixed>}> */
    public static function lists(): array
    {
        $image = ['image' => 'pages/a.jpg'];
        $quote = ['quote' => 'Zdanie'];
        $cta = ['heading' => 'Ramka', 'button_url' => '/x'];
        $cases = [
            'alt' => ['image', 'alt', $image],
            'caption of an image' => ['image', 'caption', $image],
            'image' => ['image', 'image', []],
            'columns' => ['gallery', 'columns', ['images' => ['pages/a.jpg']]],
            'gallery files' => ['gallery', 'images', []],
            'caption of a video' => ['video', 'caption', ['url' => 'https://www.youtube.com/embed/abc']],
            'author' => ['quote', 'author', $quote],
            'author title' => ['quote', 'author_title', $quote + ['author' => 'Jan']],
            'button text' => ['cta', 'button_text', $cta],
            'button address' => ['cta', 'button_url', ['heading' => 'Ramka']],
            'description' => ['cta', 'description', $cta],
            'column of two' => ['two_columns', 'left_column', ['right_column' => '<p>x</p>']],
            'column of three' => ['three_columns', 'column_2', ['column_1' => '<p>x</p>']],
        ];

        foreach (['hero', 'content_grid', 'feature_list', 'cta_banner', 'text_block', 'category_tiles', 'product_tabs', 'inquiry_form'] as $type) {
            foreach (['background_color', 'css_classes', 'css_id', 'gradient_from', 'background_image'] as $key) {
                $cases["{$key} of {$type}"] = [$type, $key, [
                    'background_type' => $key === 'background_image' ? 'image' : ($key === 'gradient_from' ? 'gradient' : 'solid'),
                    'features' => [['title' => 'Atut']],
                    'content' => '<p>x</p>',
                ]];
            }
        }

        return $cases;
    }

    /** @param  array<string, mixed>  $data */
    #[DataProvider('lists')]
    public function test_a_list_where_a_text_belongs_does_not_break_the_page(string $type, string $key, array $data): void
    {
        $category = RentalCategory::create(['organization_id' => session('tenant_id'), 'name' => 'Młoty', 'slug' => 'mloty', 'is_active' => true]);
        Service::factory()->itemRental()->create(['organization_id' => session('tenant_id'), 'rental_category_id' => $category->id, 'slug' => 'mlot']);
        $data[$key] = [['x' => ['y']]];

        Page::create([
            'organization_id' => session('tenant_id'),
            'title' => 'Strona',
            'slug' => 'strona',
            'layout' => PageLayout::DEFAULT,
            'published_at' => now()->subDay(),
            'content' => [['type' => $type, 'data' => $data]],
        ]);

        $this->get('http://demo.registro.local/strona')->assertOk();
    }

    #[DataProvider('layouts')]
    public function test_a_block_that_prints_nothing_leaves_no_wrapper(PageLayout $layout): void
    {
        Page::create([
            'organization_id' => session('tenant_id'),
            'title' => 'Strona',
            'slug' => 'strona',
            'layout' => $layout,
            'published_at' => now()->subDay(),
            'content' => [
                ['type' => 'image', 'data' => ['image' => '']],
                ['type' => 'image', 'data' => ['alt' => 'x']],
                ['type' => 'gallery', 'data' => ['images' => []]],
                ['type' => 'video', 'data' => []],
                ['type' => 'quote', 'data' => ['quote' => '']],
                ['type' => 'two_columns', 'data' => []],
                ['type' => 'three_columns', 'data' => ['column_1' => '']],
                ['type' => 'category_tiles', 'data' => []],
                ['type' => 'product_tabs', 'data' => []],
                ['type' => 'nobody', 'data' => []],
                ['type' => 'quote', 'data' => ['quote' => 'Jedyne zdanie']],
            ],
        ]);

        $html = $this->get('http://demo.registro.local/strona')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-track-section='));
        // The position stays the one of the stored block.
        $this->assertStringContainsString('data-track-section="quote-10"', $html);
        $this->assertSame($layout === PageLayout::HOME ? 1 : 0, substr_count($html, self::CONTAINER));
    }

    public function test_a_video_address_that_is_not_http_is_not_put_in_a_frame(): void
    {
        $blocks = [
            ['type' => 'video', 'data' => ['url' => 'javascript://%0aalert(1)']],
            ['type' => 'video', 'data' => ['url' => 'data:text/html,x']],
            ['type' => 'video', 'data' => ['url' => 'https://www.youtube.com/embed/abc']],
        ];

        $html = (string) $this->blade('<x-cms.partials.builder-blocks :blocks="$blocks" />', ['blocks' => $blocks]);

        $this->assertSame(1, substr_count($html, '<iframe'));
        $this->assertStringContainsString('src="https://www.youtube.com/embed/abc"', $html);
    }

    public function test_the_home_layout_prints_the_blocks_it_used_to_drop_inside_a_container(): void
    {
        Page::create([
            'organization_id' => session('tenant_id'),
            'title' => 'Start',
            'slug' => 'start',
            'layout' => PageLayout::HOME,
            'published_at' => now()->subDay(),
            'content' => [['type' => 'quote', 'data' => ['quote' => 'Zdanie na stronie głównej']]],
        ]);

        $this->get('http://demo.registro.local/start')->assertOk()
            ->assertSeeInOrder([self::CONTAINER, 'Zdanie na stronie głównej'], false);
    }
}
