<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\ResolveTenant;
use App\Models\Organization;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Potrzebujesz pomocy?" in the booking wizard calls the company, or is not there at all.
 */
class BookingWizardHelpLinkTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->autoDetailing()->create();
        $org = $this->org;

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

        $this->actingAs(User::factory()->create());
    }

    public function test_the_help_link_calls_the_company_phone(): void
    {
        Setting::withoutEvents(fn () => Setting::withoutGlobalScope('organization')->create([
            'organization_id' => $this->org->id,
            'group' => 'contact',
            'key' => 'phone',
            'value' => ['+48 600 100 200'],
        ]));

        $html = $this->get(route('booking.step', 1))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<a href="tel:\+48600100200" class="booking-wizard__help [^"]*">\s*Potrzebujesz pomocy\?/', $html);
    }

    public function test_without_a_phone_there_is_no_help_link(): void
    {
        $this->get(route('booking.step', 1))
            ->assertOk()
            ->assertDontSee('booking-wizard__help', false)
            ->assertDontSee('Potrzebujesz pomocy?', false);
    }
}
