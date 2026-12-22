<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\PageLayout;
use App\Models\Organization;
use App\Models\Page;
use App\Models\PortfolioItem;
use App\Models\Post;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Offer phase 2, 2.3: `cms:relativize-links` - own-domain absolute links become relative paths. A report
 * unless `--apply`, idempotent, per tenant, never a protocol-relative result, never another tenant's data.
 */
class RelativizeCmsLinksCommandTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Organization $other;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local', 'app.tenant_slug' => null, 'app.tenant_hosts' => []]);

        $this->org = Organization::factory()->equipmentRental()->create(['slug' => 'firma']);
        $this->other = Organization::factory()->equipmentRental()->create(['slug' => 'inna']);
    }

    /**
     * @param  array<int, array{type: string, data: array<string, mixed>}>  $blocks
     */
    private function page(Organization $org, array $blocks, string $slug = 'strona'): Page
    {
        return Page::withoutGlobalScope('organization')->create([
            'organization_id' => $org->id, 'title' => 'Strona '.$slug, 'slug' => $slug, 'layout' => PageLayout::DEFAULT,
            'published_at' => now()->subDay(), 'content' => $blocks,
        ]);
    }

    /**
     * @return array<int, array{type: string, data: array<string, mixed>}>
     */
    private function blocks(string $url): array
    {
        return [
            ['type' => 'hero', 'data' => ['title' => 'H', 'cta_buttons' => [['text' => 'A', 'url' => $url, 'style' => 'primary']]]],
            ['type' => 'cta', 'data' => ['heading' => 'C', 'button_url' => $url, 'style' => 'primary']],
            ['type' => 'content_grid', 'data' => ['content_type' => 'services', 'mode' => 'query', 'query' => ['see_all_url' => $url]]],
            ['type' => 'video', 'data' => ['url' => $url]],
        ];
    }

    /**
     * @return array<int, string|null>
     */
    private function urls(Page $page): array
    {
        $content = $page->fresh()->content;

        return [
            $content[0]['data']['cta_buttons'][0]['url'] ?? null,
            $content[1]['data']['button_url'] ?? null,
            $content[2]['data']['query']['see_all_url'] ?? null,
            $content[3]['data']['url'] ?? null,
        ];
    }

    private function cms(array $options): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('cms:relativize-links', $options);
    }

    public function test_it_needs_exactly_one_of_tenant_and_all(): void
    {
        $this->cms([])->assertExitCode(1);
        $this->cms(['--tenant' => 'firma', '--all' => true])->assertExitCode(1);
        $this->cms(['--tenant' => 'nie-ma'])->assertExitCode(1);
    }

    public function test_the_default_is_a_report_that_writes_nothing(): void
    {
        $page = $this->page($this->org, $this->blocks('https://firma.registro.local/wypozyczalnia'));
        $before = $page->fresh()->content;

        $this->cms(['--tenant' => 'firma'])
            ->expectsOutputToContain('TRYB RAPORTU')
            ->expectsOutputToContain('niezapisane (dry-run)')
            ->assertExitCode(0);

        $this->assertSame($before, $page->fresh()->content);
    }

    public function test_apply_rewrites_only_the_link_fields_and_is_idempotent(): void
    {
        $page = $this->page($this->org, $this->blocks('https://firma.registro.local:8444/wypozyczalnia?a=1#b'));

        $this->cms(['--tenant' => 'firma', '--apply' => true])->expectsOutputToContain('ZAPISANO')->assertExitCode(0);

        $this->assertSame(
            ['/wypozyczalnia?a=1#b', '/wypozyczalnia?a=1#b', '/wypozyczalnia?a=1#b', 'https://firma.registro.local:8444/wypozyczalnia?a=1#b'],
            $this->urls($page),
            'query and fragment survive; the video address (not a link field) is untouched',
        );

        $before = $page->fresh()->content;
        $this->cms(['--tenant' => 'firma', '--apply' => true])->expectsOutputToContain('zmiany w polach: 0')->assertExitCode(0);
        $this->assertSame($before, $page->fresh()->content);
    }

    public function test_apply_forgets_the_sitemap_of_the_changed_tenant_only(): void
    {
        $this->page($this->org, $this->blocks('https://firma.registro.local/x'));
        $this->page($this->other, $this->blocks('https://inna.registro.local/x'));
        $untouched = Organization::factory()->equipmentRental()->create(['slug' => 'trzecia']);
        foreach ([$this->org, $this->other, $untouched] as $org) {
            \Illuminate\Support\Facades\Cache::put("sitemap:{$org->id}", 'stale', 600);
        }

        $this->cms(['--tenant' => 'firma', '--apply' => true])->assertExitCode(0);

        $this->assertNull(\Illuminate\Support\Facades\Cache::get("sitemap:{$this->org->id}"));
        $this->assertSame('stale', \Illuminate\Support\Facades\Cache::get("sitemap:{$this->other->id}"));
        $this->assertSame('stale', \Illuminate\Support\Facades\Cache::get("sitemap:{$untouched->id}"));
    }

    public function test_a_report_run_and_a_run_with_nothing_to_change_leave_the_sitemap_alone(): void
    {
        $this->page($this->org, $this->blocks('https://firma.registro.local/x'));
        \Illuminate\Support\Facades\Cache::put("sitemap:{$this->org->id}", 'stale', 600);

        $this->cms(['--tenant' => 'firma'])->assertExitCode(0);
        $this->assertSame('stale', \Illuminate\Support\Facades\Cache::get("sitemap:{$this->org->id}"));

        $this->cms(['--tenant' => 'firma', '--apply' => true])->assertExitCode(0);
        \Illuminate\Support\Facades\Cache::put("sitemap:{$this->org->id}", 'fresh', 600);
        $this->cms(['--tenant' => 'firma', '--apply' => true])->assertExitCode(0);
        $this->assertSame('fresh', \Illuminate\Support\Facades\Cache::get("sitemap:{$this->org->id}"), 'nothing changed the second time');
    }

    public function test_scheme_port_case_and_the_bare_host_are_not_part_of_the_identity(): void
    {
        $blocks = fn (string $url) => [['type' => 'cta', 'data' => ['button_url' => $url]]];
        $pages = [
            '/' => $this->page($this->org, $blocks('HTTPS://FIRMA.Registro.Local'), 'a'),
            '/x' => $this->page($this->org, $blocks('http://firma.registro.local:8445/x'), 'b'),
        ];

        $this->cms(['--tenant' => 'firma', '--apply' => true])->assertExitCode(0);

        foreach ($pages as $expected => $page) {
            $this->assertSame($expected, $page->fresh()->content[0]['data']['button_url']);
        }
    }

    public function test_foreign_look_alike_and_dangerous_values_are_left_alone(): void
    {
        $values = [
            'https://inna.registro.local/x' => 'another tenant of the same platform',
            'https://firma.registro.local.evil.pl/x' => 'own host as a prefix of a foreign one',
            'https://evil.pl/firma.registro.local' => 'own host in the path',
            'https://firma.registro.local@evil.pl/' => 'own host as user info',
            'https://www.firma.registro.local/' => 'a subdomain nobody declared',
            'mailto:biuro@firma.registro.local' => 'not http',
            '/juz-wzgledny' => 'already relative',
        ];

        foreach (array_keys($values) as $i => $url) {
            $page = $this->page($this->org, [['type' => 'cta', 'data' => ['button_url' => $url]]], "p{$i}");
            $pages[$url] = $page;
        }

        $this->cms(['--tenant' => 'firma', '--apply' => true])->assertExitCode(0);

        foreach ($pages as $url => $page) {
            $this->assertSame($url, $page->fresh()->content[0]['data']['button_url'], $values[$url]);
        }
    }

    public function test_a_result_that_would_be_protocol_relative_is_skipped_and_reported(): void
    {
        $page = $this->page($this->org, [['type' => 'cta', 'data' => ['button_url' => 'https://firma.registro.local//evil.pl/x']]]);

        $this->cms(['--tenant' => 'firma', '--apply' => true])
            ->expectsOutputToContain('pominięte: 1 × wynik zaczynałby się od')
            ->assertExitCode(0);

        $this->assertSame('https://firma.registro.local//evil.pl/x', $page->fresh()->content[0]['data']['button_url']);
    }

    public function test_every_content_column_is_covered(): void
    {
        $url = 'https://firma.registro.local/o-nas';
        $block = [['type' => 'cta', 'data' => ['button_url' => $url]]];

        $page = $this->page($this->org, $block);
        $post = Post::create(['organization_id' => $this->org->id, 'title' => 'P', 'slug' => 'p', 'published_at' => now()->subDay(), 'content' => $block]);
        $promotion = Promotion::factory()->active()->create(['organization_id' => $this->org->id, 'content' => $block]);
        $portfolio = PortfolioItem::create(['organization_id' => $this->org->id, 'title' => 'R', 'slug' => 'r', 'published_at' => now()->subDay(), 'content' => $block]);
        $service = Service::factory()->create(['organization_id' => $this->org->id, 'content' => $block]);

        $this->cms(['--tenant' => 'firma', '--apply' => true])->assertExitCode(0);

        foreach ([$page, $post, $promotion, $portfolio, $service] as $record) {
            $this->assertSame('/o-nas', $record->fresh()->content[0]['data']['button_url'], class_basename($record));
        }
    }

    public function test_one_tenant_never_touches_another_tenants_records(): void
    {
        $mine = $this->page($this->org, $this->blocks('https://firma.registro.local/x'));
        $theirs = $this->page($this->other, $this->blocks('https://firma.registro.local/x'));

        $this->cms(['--tenant' => 'firma', '--apply' => true])->assertExitCode(0);

        $this->assertSame('/x', $this->urls($mine)[0]);
        $this->assertSame('https://firma.registro.local/x', $this->urls($theirs)[0], 'the other tenant\'s own page, same address, untouched');
    }

    public function test_all_uses_each_tenants_own_hosts(): void
    {
        $mine = $this->page($this->org, $this->blocks('https://firma.registro.local/a'));
        $theirs = $this->page($this->other, $this->blocks('https://inna.registro.local/b'));
        $crossed = $this->page($this->other, $this->blocks('https://firma.registro.local/c'), 'krzyz');

        $this->cms(['--all' => true, '--apply' => true])->assertExitCode(0);

        $this->assertSame('/a', $this->urls($mine)[0]);
        $this->assertSame('/b', $this->urls($theirs)[0]);
        $this->assertSame('https://firma.registro.local/c', $this->urls($crossed)[0], 'a link from tenant inna to another tenant\'s site is not "own"');
    }

    public function test_a_dedicated_stack_also_knows_its_custom_domain_and_only_for_its_tenant(): void
    {
        config(['app.tenant_slug' => 'firma', 'app.tenant_hosts' => ['wypozyczalnia-klienta.pl', 'firma.registro.local']]);
        $mine = $this->page($this->org, $this->blocks('https://wypozyczalnia-klienta.pl/kontakt'));
        $theirs = $this->page($this->other, $this->blocks('https://wypozyczalnia-klienta.pl/kontakt'));

        $this->cms(['--all' => true, '--apply' => true])->assertExitCode(0);

        $this->assertSame('/kontakt', $this->urls($mine)[0]);
        $this->assertSame('https://wypozyczalnia-klienta.pl/kontakt', $this->urls($theirs)[0]);
    }

    public function test_host_is_refused_with_all_and_when_it_is_not_a_bare_host(): void
    {
        $page = $this->page($this->org, $this->blocks('https://stara-domena.pl/o-nas'));

        $this->cms(['--all' => true, '--host' => ['stara-domena.pl'], '--apply' => true])
            ->expectsOutputToContain('--host działa tylko z --tenant')
            ->assertExitCode(1);

        foreach (['https://stara-domena.pl', 'stara-domena.pl:8444', 'stara-domena.pl/o-nas', 'stara domena.pl', '-stara.pl', 'stara.pl.'] as $bad) {
            $this->cms(['--tenant' => 'firma', '--host' => [$bad], '--apply' => true])
                ->expectsOutputToContain('Niepoprawny host w --host')
                ->assertExitCode(1);
        }

        $this->assertSame('https://stara-domena.pl/o-nas', $this->urls($page)[0], 'nothing was written');
    }

    public function test_apply_writes_one_audit_row_per_changed_record_and_dry_run_none(): void
    {
        $changed = $this->page($this->org, $this->blocks('https://firma.registro.local/a'), 'zmieniona');
        $untouched = $this->page($this->org, $this->blocks('/juz-wzgledny'), 'bez-zmian');

        $ours = fn () => \App\Models\AuditLog::withoutGlobalScope('organization')->where('user_agent', 'artisan cms:relativize-links');

        $this->cms(['--tenant' => 'firma'])->assertExitCode(0);
        $this->assertSame(0, $ours()->count());

        $this->cms(['--tenant' => 'firma', '--apply' => true])->assertExitCode(0);

        $rows = $ours()->get();
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame($this->org->id, $row->organization_id);
        $this->assertSame(Page::class, $row->auditable_type);
        $this->assertSame($changed->id, (int) $row->auditable_id);
        $this->assertSame('updated', $row->event);
        $this->assertSame('artisan cms:relativize-links', $row->user_agent);
        $this->assertSame('https://firma.registro.local/a', array_values($row->old_values)[0]);
        $this->assertSame('/a', array_values($row->new_values)[0]);
        $this->assertNotNull($untouched);

        $this->cms(['--tenant' => 'firma', '--apply' => true])->assertExitCode(0);
        $this->assertSame(1, $ours()->count(), 'idempotent: the second run changes nothing and logs nothing');
    }

    public function test_an_explicit_host_is_honoured(): void
    {
        $page = $this->page($this->org, $this->blocks('https://stara-domena.pl/o-nas'));

        $this->cms(['--tenant' => 'firma', '--host' => ['stara-domena.pl'], '--apply' => true])->assertExitCode(0);

        $this->assertSame('/o-nas', $this->urls($page)[0]);
    }

    public function test_references_are_added_for_reachable_targets_only(): void
    {
        $about = $this->page($this->org, [], 'o-nas');
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'name' => 'Wiertarki', 'slug' => 'wiertarki']);
        $hidden = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ukryta', 'slug' => 'ukryta', 'is_active' => false]);
        $product = Service::factory()->itemRental()->create(['organization_id' => $this->org->id, 'rental_category_id' => null, 'name' => 'Wiertarka', 'slug' => 'wiertarka']);
        $promotion = Promotion::factory()->active()->create(['organization_id' => $this->org->id, 'slug' => 'wiosna']);

        $blocks = [];
        foreach ([
            'https://firma.registro.local/o-nas',
            '/wypozyczalnia',
            '/uslugi',
            '/wypozyczalnia/wiertarki',
            '/wypozyczalnia/produkt/wiertarka',
            '/promocje/wiosna',
            '/wypozyczalnia/ukryta',
            '/nie-ma-takiej',
            '/wypozyczalnia/wiertarki?sort=cena',
            '/',
        ] as $url) {
            $blocks[] = ['type' => 'cta', 'data' => ['button_url' => $url]];
        }
        $page = $this->page($this->org, $blocks);

        $this->cms(['--tenant' => 'firma', '--references' => true, '--apply' => true])->assertExitCode(0);

        $data = array_column($page->fresh()->content, 'data');
        $refs = array_map(fn (array $d) => isset($d['button_url_ref']) ? $d['button_url_ref']['type'].':'.$d['button_url_ref']['id'] : null, $data);

        $this->assertSame([
            'page:'.$about->id,
            'catalogue:rentals',
            'catalogue:services',
            'rental_category:'.$category->id,
            'product:'.$product->id,
            'promotion:'.$promotion->id,
            null, // hidden category: no pointer to a dead target
            null, // unknown path
            null, // a query string is not representable
            null, // "/" always means the home page
        ], $refs);
        $this->assertSame('/o-nas', $data[0]['button_url']);
        $this->assertNotNull($hidden);
    }

    public function test_references_never_overwrite_an_existing_pointer_and_never_cross_tenants(): void
    {
        $this->page($this->other, [], 'o-nas'); // same slug on another tenant
        $own = $this->page($this->org, [], 'o-nas-wlasna');
        $page = $this->page($this->org, [
            ['type' => 'cta', 'data' => ['button_url' => '/o-nas']], // exists only for the other tenant
            ['type' => 'cta', 'data' => ['button_url' => '/o-nas-wlasna', 'button_url_ref' => ['type' => 'promotion', 'id' => 99]]],
        ]);

        $this->cms(['--tenant' => 'firma', '--references' => true, '--apply' => true])->assertExitCode(0);

        $content = $page->fresh()->content;
        $this->assertArrayNotHasKey('button_url_ref', $content[0]['data']);
        $this->assertEquals(['type' => 'promotion', 'id' => 99], $content[1]['data']['button_url_ref']);
        $this->assertNotNull($own);
    }

    public function test_it_does_not_depend_on_the_model_tenant_scope(): void
    {
        $page = $this->page($this->org, $this->blocks('https://firma.registro.local/x'));
        $theirs = $this->page($this->other, $this->blocks('https://firma.registro.local/x'));

        // The real console: the models' tenant scope does nothing at all.
        $original = $this->app['env'];
        $this->app->instance('env', 'production');

        try {
            $this->cms(['--tenant' => 'firma', '--apply' => true])->assertExitCode(0);
        } finally {
            $this->app->instance('env', $original);
        }

        $this->assertSame('/x', $this->urls($page)[0]);
        $this->assertSame('https://firma.registro.local/x', $this->urls($theirs)[0]);
    }
}
