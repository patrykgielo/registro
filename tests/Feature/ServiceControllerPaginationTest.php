<?php

namespace Tests\Feature;

use App\Http\Middleware\ResolveTenant;
use App\Models\Organization;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Paginator;
use Tests\TestCase;

/**
 * ServiceController::index() switched from ->get() to ->paginate(24) as part
 * of the query-optimization PR — covers both the controller (paginator
 * instance, correct per-page count) and the view (pagination links rendered
 * only when there are more than 24 active services).
 */
class ServiceControllerPaginationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();
        $this->app['request']->attributes->set('tenant', $this->org);
    }

    /**
     * Bind a test double for ResolveTenant — same pattern used throughout the project.
     */
    private function actingAsTenant(Organization $org): static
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

        return $this;
    }

    public function test_index_paginates_to_24_per_page_and_renders_links_when_more_than_24_services(): void
    {
        Service::factory()->count(30)->create([
            'organization_id' => $this->org->id,
            'is_active' => true,
            'published_at' => now()->subDay(),
        ]);

        $response = $this->actingAsTenant($this->org)->get(route('services.index'));

        $response->assertOk();

        /** @var \Illuminate\Contracts\Pagination\LengthAwarePaginator $services */
        $services = $response->viewData('services');

        $this->assertInstanceOf(\Illuminate\Pagination\LengthAwarePaginator::class, $services);
        $this->assertCount(24, $services->items());
        $this->assertSame(30, $services->total());
        $this->assertTrue($services->hasPages());

        $response->assertSee('page=2', false);
    }

    public function test_index_does_not_render_pagination_links_when_24_or_fewer_services(): void
    {
        Service::factory()->count(5)->create([
            'organization_id' => $this->org->id,
            'is_active' => true,
            'published_at' => now()->subDay(),
        ]);

        $response = $this->actingAsTenant($this->org)->get(route('services.index'));

        $response->assertOk();

        /** @var \Illuminate\Contracts\Pagination\LengthAwarePaginator $services */
        $services = $response->viewData('services');

        $this->assertFalse($services->hasPages());
        $response->assertDontSee('page=2', false);
    }
}
