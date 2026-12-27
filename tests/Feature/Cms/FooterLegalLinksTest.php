<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Enums\PageLayout;
use App\Http\Middleware\ResolveTenant;
use App\Models\Organization;
use App\Models\Page;
use App\Models\Setting;
use App\Support\Cms\LegalLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Privacy policy / terms links in the storefront footer: only for a page the current tenant chose and that is
 * publicly reachable. Never a dead `href="#"`.
 */
class FooterLegalLinksTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Organization $other;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);

        $this->org = Organization::factory()->equipmentRental()->create(['slug' => 'legal-links']);
        $this->other = Organization::factory()->equipmentRental()->create(['slug' => 'legal-links-other']);
    }

    private function actingAsTenant(Organization $org): void
    {
        $this->app->bind(ResolveTenant::class, function () use ($org) {
            return new class($org)
            {
                public function __construct(private Organization $org) {}

                public function handle($request, $next)
                {
                    $request->attributes->set('tenant', $this->org);

                    return $next($request);
                }
            };
        });
    }

    private function page(Organization $org, string $slug, array $attributes = []): Page
    {
        return Page::withoutGlobalScope('organization')->create($attributes + [
            'organization_id' => $org->id,
            'title' => 'Strona '.$slug,
            'slug' => $slug,
            'layout' => PageLayout::DEFAULT,
            'published_at' => now()->subDay(),
        ]);
    }

    private function choose(?Organization $org, string $key, mixed $pageId): void
    {
        Setting::withoutEvents(fn () => Setting::withoutGlobalScope('organization')->create([
            'organization_id' => $org?->id,
            'group' => 'cms',
            'key' => $key,
            'value' => [$pageId],
        ]));
    }

    private function footerOf(Organization $org): string
    {
        $this->actingAsTenant($org);
        $html = $this->get("http://{$org->slug}.registro.local/")->assertOk()->getContent();

        return $this->footer($html);
    }

    private function footer(string $html): string
    {
        $this->assertSame(1, preg_match('/<footer\b.*<\/footer>/s', $html, $match), 'no footer rendered');

        return $match[0];
    }

    private function assertNoLegalLinks(string $footer): void
    {
        $this->assertStringNotContainsString(__('storefront.footer.privacy'), $footer);
        $this->assertStringNotContainsString(__('storefront.footer.terms'), $footer);
        $this->assertStringNotContainsString('href="#"', $footer);
        $this->assertStringNotContainsString('gap-6 text-sm', $footer, 'empty link container left behind');
    }

    public function test_nothing_set_means_no_links_and_no_dead_href(): void
    {
        $this->assertNoLegalLinks($this->footerOf($this->org));
    }

    public function test_chosen_published_pages_are_linked_with_relative_paths(): void
    {
        $this->choose($this->org, LegalLinks::PRIVACY, $this->page($this->org, 'prywatnosc')->id);
        $this->choose($this->org, LegalLinks::TERMS, $this->page($this->org, 'regulamin')->id);

        $footer = $this->footerOf($this->org);

        $this->assertMatchesRegularExpression('/href="\/prywatnosc"[^>]*>\s*'.preg_quote(__('storefront.footer.privacy'), '/').'/u', $footer);
        $this->assertMatchesRegularExpression('/href="\/regulamin"[^>]*>\s*'.preg_quote(__('storefront.footer.terms'), '/').'/u', $footer);
    }

    public function test_only_the_chosen_link_is_shown(): void
    {
        $this->choose($this->org, LegalLinks::TERMS, $this->page($this->org, 'regulamin')->id);

        $footer = $this->footerOf($this->org);

        $this->assertStringContainsString('href="/regulamin"', $footer);
        $this->assertStringNotContainsString(__('storefront.footer.privacy'), $footer);
    }

    public function test_a_draft_a_deleted_or_a_foreign_page_gives_no_link(): void
    {
        $draft = $this->page($this->org, 'szkic', ['published_at' => null]);
        $this->choose($this->org, LegalLinks::PRIVACY, $draft->id);
        $foreign = $this->page($this->other, 'obcy-regulamin');
        $this->choose($this->org, LegalLinks::TERMS, $foreign->id);

        $this->assertNoLegalLinks($this->footerOf($this->org));

        Setting::withoutGlobalScope('organization')->where('group', 'cms')->delete();
        \Illuminate\Support\Facades\Cache::flush();
        $gone = $this->page($this->org, 'usunieta');
        $this->choose($this->org, LegalLinks::PRIVACY, $gone->id);
        $gone->delete();
        $this->app->forgetScopedInstances();

        $this->assertNoLegalLinks($this->footerOf($this->org));
    }

    public function test_a_global_row_is_not_inherited_by_a_tenant_that_never_chose(): void
    {
        $this->choose(null, LegalLinks::PRIVACY, $this->page($this->org, 'prywatnosc')->id);

        $this->assertNoLegalLinks($this->footerOf($this->org));
    }

    public function test_one_tenants_choice_does_not_show_for_another(): void
    {
        $this->choose($this->org, LegalLinks::PRIVACY, $this->page($this->org, 'prywatnosc')->id);

        $this->assertStringContainsString('href="/prywatnosc"', $this->footerOf($this->org));
        $this->app->forgetScopedInstances();
        $this->assertNoLegalLinks($this->footerOf($this->other));
    }

    public function test_a_host_without_a_tenant_renders_the_footer_without_links(): void
    {
        $this->choose(null, LegalLinks::PRIVACY, $this->page($this->org, 'prywatnosc')->id);

        $html = view('components.nav.footer', ['contact' => []])->render();

        $this->assertNoLegalLinks($this->footer($html));
    }

    public function test_an_unusable_stored_value_is_ignored(): void
    {
        $this->choose($this->org, LegalLinks::PRIVACY, 'not-a-page');
        $this->choose($this->org, LegalLinks::TERMS, -3);

        $this->assertNoLegalLinks($this->footerOf($this->org));
    }

    public function test_nothing_set_costs_no_page_query_and_two_links_cost_one(): void
    {
        $legal = app(LegalLinks::class);
        $pageQueries = function () use ($legal): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $legal->footer($this->org);
            DB::disableQueryLog();

            // MySQL quotes identifiers with backticks, SQLite with double quotes.
            return count(array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains(str_replace('`', '"', $q['query']), 'from "pages"')));
        };

        $this->assertSame(0, $pageQueries());

        $this->choose($this->org, LegalLinks::PRIVACY, $this->page($this->org, 'prywatnosc')->id);
        $this->choose($this->org, LegalLinks::TERMS, $this->page($this->org, 'regulamin')->id);
        \Illuminate\Support\Facades\Cache::flush();
        $this->app->forgetScopedInstances();
        $legal = app(LegalLinks::class);

        $this->assertSame(1, $pageQueries());
    }
}
