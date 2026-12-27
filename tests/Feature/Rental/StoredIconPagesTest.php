<?php

declare(strict_types=1);

namespace Tests\Feature\Rental;

use App\Enums\PageLayout;
use App\Models\Page;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A stored icon name the package does not have must not take a public page down. */
class StoredIconPagesTest extends TestCase
{
    use CategoryPageTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCategoryPage();
    }

    public function test_the_category_page(): void
    {
        $this->category->update(['icon' => 'no-such-icon']);
        $this->category('ogrod', ['icon' => 'no-such-icon']);
        $this->product('Wiertarka');

        $this->page()->assertOk()->assertSee('Ogrod');
    }

    #[DataProvider('featureLayouts')]
    public function test_a_feature_list_block(string $layout): void
    {
        Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Atuty',
            'slug' => 'atuty',
            'layout' => PageLayout::DEFAULT,
            'published_at' => now()->subDay(),
            'content' => [['type' => 'feature_list', 'data' => [
                'layout' => $layout,
                'features' => [['icon' => 'no-such-icon', 'title' => 'Dowóz na plac', 'description' => 'Opis']],
            ]]],
        ]);

        $this->get(self::HOST.'/atuty')->assertOk()->assertSee('Dowóz na plac');
    }

    /** @return array<string, array{string}> */
    public static function featureLayouts(): array
    {
        return ['grid' => ['grid'], 'split' => ['split']];
    }
}
