<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\ResolveTenant;
use App\Models\Organization;
use App\Models\Service;
use App\Models\User;
use App\Models\VehicleType;
use App\Support\Settings\SettingsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The names a company gives its places and vehicle types may hold an apostrophe; the step's scripts get them unchanged.
 */
class BookingWizardLocationTypeTest extends TestCase
{
    use RefreshDatabase;

    private const PLACE = "Klient's \"dom\"";

    public function test_the_names_reach_the_scripts_of_the_step_unchanged(): void
    {
        $node = (new ExecutableFinder)->find('node');

        if ($node === null) {
            $this->markTestSkipped('node is not available');
        }

        $org = Organization::factory()->autoDetailing()->create();
        $this->app->bind(ResolveTenant::class, fn () => new class($org)
        {
            public function __construct(private Organization $org) {}

            public function handle($request, $next)
            {
                $request->attributes->set('tenant', $this->org);

                return $next($request);
            }
        });

        app('request')->attributes->set('tenant', $org);
        app(SettingsManager::class)->set('booking_wizard.service_location_types', [['name' => self::PLACE, 'icon' => null, 'description' => null]]);
        app('request')->attributes->remove('tenant');
        VehicleType::query()->update(['name' => "Van's"]); // the types come from a migration
        $service = Service::factory()->create(['organization_id' => $org->id]);

        $html = $this->actingAs(User::factory()->create())
            ->withSession(['booking' => [
                'service_id' => $service->id,
                'date' => now()->addDays(5)->toDateString(),
                'time_slot' => '10:00',
                'service_location_type' => self::PLACE,
            ]])
            ->get(route('booking.step', 3))
            ->assertOk()
            ->getContent();

        $document = new \DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        $xpath = new \DOMXPath($document);
        $shown = $xpath->query("//*[contains(@x-show, 'selectedLocationType ===')]/@x-show")->item(0)?->nodeValue;
        $this->assertNotNull($shown);
        $this->assertSame(1, preg_match('/@click="(\$dispatch\(\'select-vehicle-type\'[^"]*)"/', $html, $dispatch));
        $this->assertSame(1, preg_match('/selectedLocationType: (.+),$/m', $html, $start));

        $process = new Process([$node]);
        $process->setInput(
            "const selectedLocationType = {$start[1]};\n"
            ."let sent; const \$dispatch = (name, detail) => { sent = detail.name; };\n"
            .html_entity_decode($dispatch[1], ENT_QUOTES).";\n"
            ."console.log(JSON.stringify([selectedLocationType, {$shown}, sent]));\n"
        );
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->assertSame([self::PLACE, true, "Van's"], json_decode($process->getOutput(), true));
    }
}
