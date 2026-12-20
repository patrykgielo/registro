<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Enums\PageLayout;
use App\Models\Organization;
use App\Models\Page;
use App\Models\PortfolioItem;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Link values older than the validation (imports, rows edited in the database) must not reach an
 * href as `javascript:` - the renderers neutralise them to "#" and leave good values untouched.
 */
class CmsLinkRenderGuardTest extends TestCase
{
    use RefreshDatabase;

    private const EVIL = 'javascript:alert(1)';

    /** @return array<int, array{type: string, data: array<string, mixed>}> */
    private function blocks(string $url): array
    {
        return [
            ['type' => 'hero', 'data' => [
                'title' => 'Hero',
                'cta_buttons' => [['text' => 'Hero button', 'url' => $url, 'style' => 'primary']],
            ]],
            ['type' => 'cta_banner', 'data' => [
                'heading' => 'Banner',
                'cta_buttons' => [['text' => 'Banner button', 'url' => $url, 'style' => 'primary']],
            ]],
            ['type' => 'cta', 'data' => [
                'heading' => 'Cta',
                'button_text' => 'Cta button',
                'button_url' => $url,
                'style' => 'primary',
            ]],
        ];
    }

    public function test_hero_and_cta_banner_components_neutralise_a_javascript_url(): void
    {
        $html = Blade::render(
            '<x-content-blocks.hero :data="$hero" /><x-content-blocks.cta-banner :data="$banner" />',
            ['hero' => $this->blocks(self::EVIL)[0]['data'], 'banner' => $this->blocks(self::EVIL)[1]['data']],
        );

        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertSame(2, substr_count($html, 'href="#"'));
    }

    public function test_hero_and_cta_banner_components_keep_a_good_path(): void
    {
        $html = Blade::render(
            '<x-content-blocks.hero :data="$hero" /><x-content-blocks.cta-banner :data="$banner" />',
            ['hero' => $this->blocks('/wypozyczalnia')[0]['data'], 'banner' => $this->blocks('/wypozyczalnia')[1]['data']],
        );

        $this->assertSame(2, substr_count($html, 'href="/wypozyczalnia"'));
    }

    public function test_the_shared_content_block_partial_guards_the_cta_button(): void
    {
        $block = $this->blocks(self::EVIL)[2];

        $html = view('partials.content-block', ['block' => $block])->render();

        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('href="#"', $html);

        $good = view('partials.content-block', ['block' => $this->blocks('/wypozyczalnia')[2]])->render();
        $this->assertStringContainsString('href="/wypozyczalnia"', $good);
    }

    public function test_the_builder_blocks_partial_guards_the_cta_button(): void
    {
        $evil = Blade::render('<x-cms.partials.builder-blocks :blocks="$blocks" />', ['blocks' => [$this->blocks(self::EVIL)[2]]]);
        $this->assertStringNotContainsString('javascript:', $evil);
        $this->assertStringContainsString('href="#"', $evil);

        $good = Blade::render('<x-cms.partials.builder-blocks :blocks="$blocks" />', ['blocks' => [$this->blocks('/wypozyczalnia')[2]]]);
        $this->assertStringContainsString('href="/wypozyczalnia"', $good);
    }

    public function test_a_stored_javascript_url_is_neutralised_on_a_public_page_and_a_portfolio_item(): void
    {
        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);

        $org = Organization::factory()->create(['slug' => 'guard', 'owner_id' => User::factory()]);

        Page::create([
            'organization_id' => $org->id,
            'title' => 'Strona',
            'slug' => 'strona-testowa',
            'layout' => PageLayout::DEFAULT,
            'published_at' => now()->subDay(),
            'content' => $this->blocks(self::EVIL),
        ]);
        PortfolioItem::create([
            'organization_id' => $org->id,
            'title' => 'Realizacja',
            'slug' => 'realizacja',
            'published_at' => now()->subDay(),
            'content' => [$this->blocks(self::EVIL)[2]],
        ]);

        foreach (['strona-testowa', 'portfolio/realizacja'] as $path) {
            $response = $this->get("http://guard.registro.local/{$path}");

            $response->assertOk();
            $this->assertStringNotContainsString('javascript:alert', $response->getContent(), $path);
        }
    }

    public function test_the_product_page_cta_block_is_guarded_too(): void
    {
        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);

        $org = Organization::factory()->create(['slug' => 'guardsvc', 'owner_id' => User::factory()]);

        foreach (['zly' => self::EVIL, 'dobry' => '/wypozyczalnia'] as $slug => $url) {
            // The CTA block renders in the time_slot product layout (the rental layout has no block loop).
            Service::factory()->create([
                'organization_id' => $org->id,
                'slug' => $slug,
                'is_active' => true,
                'published_at' => now()->subDay(),
                'content' => [$this->blocks($url)[2]],
            ]);
        }

        $evil = $this->get('http://guardsvc.registro.local/uslugi/zly');
        $evil->assertOk();
        $this->assertStringNotContainsString('javascript:alert', $evil->getContent());
        $this->assertStringContainsString('Cta button', $evil->getContent());

        $good = $this->get('http://guardsvc.registro.local/uslugi/dobry');
        $good->assertOk();
        $this->assertStringContainsString('href="/wypozyczalnia"', $good->getContent());
    }
}
