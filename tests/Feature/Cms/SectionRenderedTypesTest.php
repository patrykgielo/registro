<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Enums\PageLayout;
use App\Enums\ServiceType;
use App\Filament\Sections\SectionEditor;
use App\Models\Organization;
use App\Models\Page;
use App\Models\PortfolioItem;
use App\Models\Post;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The section library offers a card only where the public page prints its block. SectionEditor states
 * that as lists; this test renders every block type on every kind of public page and compares.
 */
class SectionRenderedTypesTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://demo.registro.local';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);

        $this->org = Organization::create([
            'name' => 'Demo Rental',
            'slug' => 'demo',
            'booking_type' => 'both',
            'owner_id' => User::factory()->create()->id,
        ]);
    }

    public static function cmsPages(): array
    {
        return [
            'page, default layout' => ['page', PageLayout::DEFAULT, SectionEditor::Page],
            'page, full width' => ['page', PageLayout::FULL_WIDTH, SectionEditor::Page],
            'page, minimal' => ['page', PageLayout::MINIMAL, SectionEditor::Page],
            'page, home' => ['page', PageLayout::HOME, SectionEditor::Page],
            'post' => ['post', PageLayout::DEFAULT, SectionEditor::Post],
            'promotion' => ['promotion', PageLayout::DEFAULT, SectionEditor::Promotion],
            'portfolio' => ['portfolio', PageLayout::DEFAULT, SectionEditor::Portfolio],
        ];
    }

    #[DataProvider('cmsPages')]
    public function test_the_public_page_prints_exactly_the_listed_block_types(string $kind, PageLayout $layout, SectionEditor $editor): void
    {
        $attributes = [
            'organization_id' => $this->org->id,
            'title' => 'Strona testowa',
            'slug' => 'testowa',
            'content' => $this->everyBlock(),
        ];

        [$model, $url] = match ($kind) {
            'page' => [Page::class, '/testowa'],
            'post' => [Post::class, '/aktualnosci/testowa'],
            'promotion' => [Promotion::class, '/promocje/testowa'],
            'portfolio' => [PortfolioItem::class, '/portfolio/testowa'],
        };

        $model::create($attributes + match ($kind) {
            'page' => ['layout' => $layout, 'published_at' => now()->subDay()],
            'promotion' => ['active' => true],
            default => ['published_at' => now()->subDay()],
        });

        $this->assertPrints($url, $editor->renderedTypes($kind === 'page' ? $layout->value : null));
    }

    #[DataProvider('productTypes')]
    public function test_the_product_page_prints_exactly_the_listed_block_types(ServiceType $type, string $url): void
    {
        $factory = Service::factory();
        $factory = $type === ServiceType::ItemRental ? $factory->itemRental() : $factory;

        $factory->create([
            'organization_id' => $this->org->id,
            'name' => 'Produkt testowy',
            'slug' => 'testowy',
            'is_active' => true,
            'published_at' => now()->subDay(),
            'features' => ['Kask', 'Instrukcja'],
            'content' => $this->everyBlock(),
        ] + ($type === ServiceType::ItemRental ? ['rental_category_id' => null] : []));

        $this->assertPrints($url, SectionEditor::Product->renderedTypes($type->value));
    }

    public static function productTypes(): array
    {
        return [
            'rental' => [ServiceType::ItemRental, '/wypozyczalnia/produkt/testowy'],
            'time slot' => [ServiceType::TimeSlot, '/uslugi/testowy'],
        ];
    }

    /** @param  array<int, string>  $expected */
    private function assertPrints(string $url, array $expected): void
    {
        $this->app->forgetScopedInstances();

        $html = $this->get(self::HOST.$url)->assertOk()->getContent();
        // Meta tags in <head> are built from the content and are not what a visitor sees.
        $body = substr($html, (int) strpos($html, '<body'));

        $printed = array_values(array_filter(
            array_column($this->everyBlock(), 'type'),
            fn (string $type): bool => str_contains($body, "zz{$type}zz"),
        ));

        $this->assertEqualsCanonicalizing($expected, $printed);
    }

    /**
     * One block of every type, each carrying its own marker.
     *
     * @return array<int, array{type: string, data: array<string, mixed>}>
     */
    private function everyBlock(): array
    {
        $product = Service::query()->withoutGlobalScopes()->where('slug', 'w-siatce')->value('id')
            ?? Service::factory()->itemRental()->create([
                'organization_id' => $this->org->id,
                'rental_category_id' => null,
                'name' => 'Produkt w siatce',
                'slug' => 'w-siatce',
            ])->id;

        // The two category blocks render nothing without a category that has a product.
        if (! RentalCategory::query()->withoutGlobalScopes()->where('slug', 'kategoria')->exists()) {
            $category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Kategoria', 'slug' => 'kategoria', 'is_active' => true]);
            Service::factory()->itemRental()->create([
                'organization_id' => $this->org->id,
                'rental_category_id' => $category->id,
                'name' => 'Produkt w kategorii',
                'slug' => 'w-kategorii',
            ]);
        }

        $mark = fn (string $type): string => "zz{$type}zz";

        $blocks = [
            'text_block' => ['content' => '<p>'.$mark('text_block').'</p>'],
            'image' => ['image' => 'pages/images/a.jpg', 'alt' => $mark('image'), 'size' => 'medium'],
            'gallery' => ['images' => ['pages/galleries/'.$mark('gallery').'.jpg'], 'columns' => '3'],
            'video' => ['url' => 'https://www.youtube.com/embed/'.$mark('video')],
            'quote' => ['quote' => $mark('quote')],
            'cta' => ['heading' => $mark('cta'), 'style' => 'primary', 'button_text' => 'Dalej', 'button_url' => '/x'],
            'two_columns' => ['left_column' => '<p>'.$mark('two_columns').'</p>', 'right_column' => '<p>b</p>'],
            'three_columns' => ['column_1' => '<p>'.$mark('three_columns').'</p>', 'column_2' => '<p>b</p>', 'column_3' => '<p>c</p>'],
            'hero' => ['title' => $mark('hero'), 'background_type' => 'gradient', 'cta_buttons' => []],
            'content_grid' => ['content_type' => 'services', 'mode' => 'manual', 'content_items' => [$product], 'columns' => '3', 'heading' => $mark('content_grid')],
            'category_tiles' => ['heading' => $mark('category_tiles')],
            'product_tabs' => ['heading' => $mark('product_tabs')],
            'inquiry_form' => ['heading' => $mark('inquiry_form')],
            'feature_list' => ['heading' => $mark('feature_list'), 'layout' => 'grid', 'columns' => '3', 'features' => [['icon' => 'check-circle', 'title' => 'Atut', 'description' => 'Opis']]],
            'cta_banner' => ['heading' => $mark('cta_banner'), 'cta_buttons' => []],
            'custom_html' => ['html' => '<p>'.$mark('custom_html').'</p>'],
            'service_features' => ['heading' => $mark('service_features'), 'layout' => 'simple'],
        ];

        return array_map(
            fn (string $type, array $data): array => ['type' => $type, 'data' => $data],
            array_keys($blocks),
            array_values($blocks),
        );
    }
}
