<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Models\Organization;
use App\Models\PortfolioItem;
use App\Models\Post;
use App\Models\Promotion;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Cards of posts, promotions and portfolio items show text, never the editor's markup. */
class ContentCardTextTest extends TestCase
{
    use RefreshDatabase;

    private const BODY = '<h2>Nowość</h2><p>&lt;100 kg &amp; niski <strong>pobór</strong>.</p>';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);

        $this->org = Organization::create([
            'name' => 'Demo Rental',
            'slug' => 'demo',
            'booking_type' => 'item_rental',
            'owner_id' => User::factory()->create()->id,
        ]);
    }

    /** @return array<string, array{0: class-string<Model>}> */
    public static function modelProvider(): array
    {
        return ['post' => [Post::class], 'promotion' => [Promotion::class], 'portfolio' => [PortfolioItem::class]];
    }

    /** @param  class-string<Model>  $class */
    #[DataProvider('modelProvider')]
    public function test_a_card_without_a_short_description_shows_the_body_as_text(string $class): void
    {
        $item = $class::create(['organization_id' => $this->org->id, 'title' => 'Tytuł', 'slug' => 'tytul', 'body' => self::BODY]);

        $this->assertSame('Nowość &lt;100 kg &amp; niski pobór.', $this->cardText($item));
    }

    public function test_a_blank_short_description_falls_back_to_the_body(): void
    {
        $this->assertSame('Treść wpisu', $this->cardText($this->makePost(['excerpt' => '', 'body' => '<p>Treść wpisu</p>'])));
    }

    public function test_a_short_description_is_shown_as_typed_and_escaped(): void
    {
        $post = $this->makePost(['excerpt' => 'Waga <100 kg, <b>tanio</b>', 'body' => '<p>Inna treść</p>']);

        $this->assertSame('Waga &lt;100 kg, &lt;b&gt;tanio&lt;/b&gt;', $this->cardText($post));
    }

    public function test_typed_markup_in_the_body_is_never_live_on_the_card(): void
    {
        $post = $this->makePost(['body' => '<p>&lt;img src=x onerror=alert(1)&gt;</p>']);

        $this->assertSame('&lt;img src=x onerror=alert(1)&gt;', $this->cardText($post));
    }

    public function test_the_portfolio_description_for_search_engines_is_plain_text(): void
    {
        PortfolioItem::create([
            'organization_id' => $this->org->id,
            'title' => 'Hala',
            'slug' => 'hala',
            'body' => '<p>Hala &lt;500 m² &quot;Pod klucz&quot;.</p><p>Gotowe.</p>',
            'published_at' => now()->subDay(),
        ]);

        $this->get('http://demo.registro.local/portfolio/hala')
            ->assertOk()
            ->assertSee('<meta name="description" content="Hala &lt;500 m² &quot;Pod klucz&quot;. Gotowe.">', false);
    }

    /** @param  array<string, mixed>  $attributes */
    private function makePost(array $attributes): Post
    {
        return Post::create(['organization_id' => $this->org->id, 'title' => 'Wpis', 'slug' => 'wpis'] + $attributes);
    }

    private function cardText(Model $item): string
    {
        $html = Blade::render('<x-cms.card :item="$item" url="/x" />', ['item' => $item->fresh()]);

        $this->assertSame(1, preg_match('~<p class="text-sm[^>]*>(.*?)</p>~s', $html, $match));

        return trim($match[1]);
    }
}
