<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Models\Organization;
use App\Models\Page;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

/**
 * The catch-all `/{slug}` rejects an address whose FIRST segment is a word from `Page::SYSTEM_PATH_SEGMENTS`,
 * and only that: an address that merely starts with such a word is an ordinary page, and the storefront's
 * own words stay matched.
 */
class PageReservedSlugRouteTest extends TestCase
{
    use RefreshDatabase;

    /** Written out on purpose: these must stay rejected even if somebody shortens the list in the model. */
    private const SYSTEM_PATHS = [
        'admin', 'platform', 'api', 'livewire', 'filament', 'horizon', 'storage', 'sanctum', 'health',
        'register', 'customer', 'get-started',
    ];

    public function test_a_page_whose_address_only_starts_with_a_reserved_word_opens_for_its_company_only(): void
    {
        config(['app.domain' => 'registro.local']);
        Cache::flush();

        $owner = Organization::factory()->create(['slug' => 'slug-owner']);
        Organization::factory()->create(['slug' => 'slug-other']);

        $slugs = ['platformy-robocze', 'administracja', 'apiterapia'];

        foreach ($slugs as $slug) {
            Page::create([
                'organization_id' => $owner->id,
                'title' => "Tytul strony {$slug}",
                'slug' => $slug,
                'published_at' => now()->subDay(),
            ]);
        }

        foreach ($slugs as $slug) {
            $this->get("http://slug-owner.registro.local/{$slug}")
                ->assertOk()
                ->assertSee("Tytul strony {$slug}");

            $this->get("http://slug-other.registro.local/{$slug}")->assertNotFound();
            $this->get("http://registro.local/{$slug}")->assertNotFound();
        }
    }

    public function test_the_route_rejects_every_system_word_as_a_first_segment_and_nothing_longer(): void
    {
        $violations = [];

        foreach (Page::SYSTEM_PATH_SEGMENTS as $word) {
            foreach ([$word, "{$word}/x", "{$word}/x/y"] as $path) {
                if ($this->pageRouteMatches($path)) {
                    $violations[] = "served, should be rejected: {$path}";
                }
            }

            foreach (["{$word}x", "{$word}-x", "{$word}-x/y", "x/{$word}", ucfirst($word)] as $path) {
                if (! $this->pageRouteMatches($path)) {
                    $violations[] = "rejected, should be served: {$path}";
                }
            }
        }

        $this->assertSame([], $violations);
    }

    public function test_the_route_still_matches_the_storefront_words_it_does_not_own(): void
    {
        $storefront = array_diff(Page::RESERVED_SLUGS, Page::SYSTEM_PATH_SEGMENTS);
        $this->assertContains('kontakt', $storefront);
        $this->assertContains('logout', $storefront);

        $violations = [];

        foreach ($storefront as $word) {
            foreach ([$word, "{$word}/x"] as $path) {
                if (! $this->pageRouteMatches($path)) {
                    $violations[] = $path;
                }
            }
        }

        $this->assertSame([], $violations);
    }

    public function test_the_reserved_words_include_every_system_word_once(): void
    {
        $this->assertSame(array_values(array_unique(Page::RESERVED_SLUGS)), Page::RESERVED_SLUGS);
        $this->assertSame([], array_diff(Page::SYSTEM_PATH_SEGMENTS, Page::RESERVED_SLUGS));
    }

    public function test_system_paths_and_everything_below_them_are_rejected(): void
    {
        $violations = [];

        foreach (self::SYSTEM_PATHS as $word) {
            foreach ([$word, "{$word}/x", "{$word}/x/y"] as $path) {
                if ($this->pageRouteMatches($path)) {
                    $violations[] = $path;
                }
            }
        }

        $this->assertSame([], $violations);
    }

    public function test_no_registered_route_is_answered_by_the_page_route(): void
    {
        // Without routes registered AFTER the catch-all (storage today) this test would prove nothing.
        $names = array_map(fn ($route) => $route->getName(), Route::getRoutes()->getRoutes());
        $this->assertLessThan(count($names) - 1, array_search('page.show', $names, true));

        $this->assertSame([], $this->routesAnsweredByThePageRoute());

        // What a package adding routes later looks like: registered after the catch-all, so it is shadowed.
        Route::get('a-later-package/assets/{file}', fn () => '');

        $this->assertSame(['GET /a-later-package/assets/x'], $this->routesAnsweredByThePageRoute());
    }

    private function pageRouteMatches(string $path): bool
    {
        return Route::getRoutes()->getByName('page.show')->matches(Request::create('/'.$path));
    }

    /**
     * Asks the router, for every registered route, who answers a sample address of that route.
     *
     * @return array<int, string>
     */
    private function routesAnsweredByThePageRoute(): array
    {
        $shadowed = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->getName() === 'page.show') {
                continue;
            }

            $method = $route->methods()[0];
            $path = '/'.ltrim((string) preg_replace('/\{[^}]+\}/', 'x', $route->uri()), '/');

            try {
                $answeredBy = Route::getRoutes()->match(Request::create($path, $method))->getName();
            } catch (HttpExceptionInterface) {
                continue;
            }

            if ($answeredBy === 'page.show') {
                $shadowed[] = "{$method} {$path}";
            }
        }

        return $shadowed;
    }
}
