<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\PageLayout;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Filament\Resources\Posts\Pages\EditPost;
use App\Models\Organization;
use App\Models\Page;
use App\Models\Post;
use App\Models\RentalCategory;
use App\Models\User;
use App\Support\Cms\LinkAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Offer phase 2, 2.5: above the blocks the editor says how many links in the SAVED content lead to
 * hidden or deleted targets - nothing when all is well - and it costs one query per pointer type.
 */
class PageLinkWarningTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->org->id, ['role' => 'admin']);

        session(['tenant_id' => $this->org->id]);
        $this->actingAs($admin);
    }

    private function category(string $slug, bool $active = true): RentalCategory
    {
        // Not the factory: its names come from a small unique pool, too small for twelve categories.
        return RentalCategory::create([
            'organization_id' => $this->org->id, 'name' => 'Kat '.$slug, 'slug' => $slug, 'is_active' => $active,
        ]);
    }

    /**
     * @param  array<int, int>  $categoryIds
     * @return array<int, array{type: string, data: array<string, mixed>}>
     */
    private function blocksPointingAt(array $categoryIds): array
    {
        return [['type' => 'hero', 'data' => [
            'background_type' => 'gradient', 'title' => 'H',
            'cta_buttons' => array_map(fn (int $id) => ['text' => 'B', 'url' => '/x', 'url_ref' => ['type' => 'rental_category', 'id' => $id], 'style' => 'primary'], $categoryIds),
        ]]];
    }

    private function page(array $blocks): Page
    {
        return Page::create([
            'organization_id' => $this->org->id, 'title' => 'Strona', 'slug' => 'strona', 'layout' => PageLayout::DEFAULT, 'content' => $blocks,
        ]);
    }

    public function test_the_editor_counts_unreachable_links_and_names_the_reasons(): void
    {
        $fine = $this->category('ok');
        $hidden = $this->category('ukryta', active: false);
        $deleted = $this->category('znika');
        $page = $this->page($this->blocksPointingAt([$fine->id, $hidden->id, $deleted->id, $deleted->id]));
        $deleted->delete();

        $html = Livewire::test(EditPage::class, ['record' => $page->getKey()])->html();

        $this->assertStringContainsString('data-testid="link-warning"', $html);
        $this->assertStringContainsString('3 linki w tej treści nie wyświetlą się na stronie — prowadzą do ukrytych lub usuniętych celów', $html, 'the count covers the unreachable links only');
        $this->assertStringContainsString('jest nieaktywna', $html);
        $this->assertStringContainsString('cel został usunięty', $html);
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function agreement(): array
    {
        return [
            '1' => [1, '1 link w tej treści nie wyświetli się na stronie — prowadzi do ukrytego lub usuniętego celu'],
            '2' => [2, '2 linki w tej treści nie wyświetlą się na stronie — prowadzą do ukrytych lub usuniętych celów'],
            '4' => [4, '4 linki w tej treści nie wyświetlą się na stronie — prowadzą'],
            '5' => [5, '5 linków w tej treści nie wyświetli się na stronie — prowadzi do ukrytych lub usuniętych celów'],
            '12' => [12, '12 linków w tej treści nie wyświetli się na stronie'],
            '22' => [22, '22 linki w tej treści nie wyświetlą się na stronie'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('agreement')]
    public function test_the_warning_agrees_in_number_with_the_count(int $count, string $expected): void
    {
        $html = view('filament.cms.link-warning', ['count' => $count, 'reasons' => ['kategoria „X” jest nieaktywna']])->render();

        $this->assertStringContainsString($expected, preg_replace('/\s+/', ' ', strip_tags($html)));
    }

    public function test_nothing_is_shown_when_every_link_works(): void
    {
        $fine = $this->category('ok');
        $page = $this->page($this->blocksPointingAt([$fine->id]));

        $this->assertStringNotContainsString('data-testid="link-warning"', Livewire::test(EditPage::class, ['record' => $page->getKey()])->html());
    }

    public function test_a_page_without_pointers_shows_nothing_and_a_new_page_neither(): void
    {
        $page = $this->page([['type' => 'cta', 'data' => ['heading' => 'C', 'button_url' => '/x', 'style' => 'primary']]]);

        $this->assertStringNotContainsString('data-testid="link-warning"', Livewire::test(EditPage::class, ['record' => $page->getKey()])->html());
    }

    public function test_the_other_content_editors_carry_the_warning_too(): void
    {
        $hidden = $this->category('ukryta', active: false);
        $post = Post::create([
            'organization_id' => $this->org->id, 'title' => 'Wpis', 'slug' => 'wpis', 'content' => $this->blocksPointingAt([$hidden->id]),
        ]);

        $this->assertStringContainsString('data-testid="link-warning"', Livewire::test(EditPost::class, ['record' => $post->getKey()])->html());
    }

    public function test_a_pointer_of_another_tenant_counts_as_missing_without_naming_it(): void
    {
        $other = Organization::factory()->equipmentRental()->create();
        $foreign = RentalCategory::factory()->create(['organization_id' => $other->id, 'name' => 'Tajna konkurenta', 'slug' => 'tajna']);
        $page = $this->page($this->blocksPointingAt([$foreign->id]));

        $html = Livewire::test(EditPage::class, ['record' => $page->getKey()])->html();

        $this->assertStringContainsString('cel został usunięty', $html);
        $this->assertStringNotContainsString('Tajna konkurenta', $html);
    }

    public function test_the_audit_costs_one_query_per_type_whatever_the_number_of_links(): void
    {
        $ids = collect(range(1, 12))->map(fn (int $i) => $this->category("kat-{$i}", active: false)->id)->all();
        $blocks = $this->blocksPointingAt($ids);
        $audit = $this->app->make(LinkAudit::class);

        DB::enableQueryLog();
        $result = $audit->unreachable($blocks, $this->org);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(12, $result['count']);
        $this->assertSame(1, $queries);
    }
}
