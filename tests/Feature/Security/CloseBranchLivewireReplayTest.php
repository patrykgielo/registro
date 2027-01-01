<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Organizations\Concerns\BuildsBranches;
use Tests\TestCase;

/**
 * The closing page writes stock from `/livewire/update`, not from its own URL. An administrator who
 * lost access to the company after opening it must change nothing there. Same set-up as
 * LivewireTenantReplaySameOriginTest.
 */
class CloseBranchLivewireReplayTest extends TestCase
{
    use BuildsBranches;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);
        $this->buildCompany();
    }

    public function test_a_removed_administrator_moves_nothing_with_an_open_page(): void
    {
        $product = $this->product('Agregat');
        $this->typed($product, $this->south, 2);

        $host = "https://{$this->org->slug}.registro.local";
        $page = $this->get("{$host}/admin/locations/{$this->south->slug}/close")->assertOk();
        $snapshot = $this->pageSnapshot($page->getContent());

        $this->admin->organizations()->detach($this->org->id);

        $this->actingAs($this->admin->fresh());
        $this->move($host, $snapshot, $product->id)->assertRedirect();

        $this->assertSame(2, $this->stockAt($product, $this->south));
        $this->assertSame(0, $this->stockAt($product, $this->north));

        // The control: the very same request moves the equipment once the access is back.
        $this->admin->organizations()->attach($this->org->id, ['role' => 'admin']);

        $this->actingAs($this->admin->fresh());
        $this->move($host, $snapshot, $product->id)->assertOk();

        $this->assertSame(0, $this->stockAt($product, $this->south));
        $this->assertSame(2, $this->stockAt($product, $this->north));
    }

    private function move(string $host, string $snapshot, int $serviceId): TestResponse
    {
        return $this->postJson("{$host}/livewire/update", [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => ["targets.{$serviceId}" => (string) $this->north->id],
                'calls' => [['path' => '', 'method' => 'mountAction', 'params' => ['decide', ['service' => $serviceId]]]],
            ]],
        ], ['X-Livewire' => true]);
    }

    private function pageSnapshot(string $html): string
    {
        preg_match_all('/wire:snapshot="(.*?)"/s', $html, $matches);

        foreach ($matches[1] as $raw) {
            $decoded = htmlspecialchars_decode($raw, ENT_QUOTES);

            if (! str_starts_with(json_decode($decoded, true)['memo']['name'] ?? '', 'filament.livewire.')) {
                return $decoded;
            }
        }

        $this->fail('The page snapshot is not in the rendered HTML.');
    }
}
