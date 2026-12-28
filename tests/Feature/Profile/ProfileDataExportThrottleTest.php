<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ProfileDataExportThrottleTest extends TestCase
{
    use CreatesProfileTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTenants();
        Notification::fake();
    }

    private function export(): \Illuminate\Testing\TestResponse
    {
        return $this->get($this->host.'/moje-konto/eksport-danych');
    }

    private function browseCatalogue(int $times): void
    {
        for ($i = 1; $i <= $times; $i++) {
            $status = $this->get($this->host.'/wypozyczalnia')->getStatusCode();
            $this->assertSame(200, $status, "Catalogue view {$i} returned {$status}.");
        }
    }

    public function test_fourth_download_within_an_hour_goes_back_to_security_page_with_a_message(): void
    {
        $this->actingAs($this->createCustomer());

        for ($i = 0; $i < 3; $i++) {
            $this->export()->assertOk();
        }

        $this->export()
            ->assertRedirect($this->securityUrl())
            ->assertSessionHas('error', __('account.data_export.limit_reached'));

        $this->travel(61)->minutes();
        $this->export()->assertOk();
    }

    public function test_json_request_over_the_limit_stays_429(): void
    {
        $this->actingAs($this->createCustomer());

        for ($i = 0; $i < 3; $i++) {
            $this->export()->assertOk();
        }

        $this->getJson($this->host.'/moje-konto/eksport-danych')
            ->assertStatus(429)
            ->assertJson(['message' => __('account.data_export.limit_reached')]);
    }

    public function test_limit_is_per_customer(): void
    {
        $this->actingAs($this->createCustomer());
        for ($i = 0; $i < 3; $i++) {
            $this->export()->assertOk();
        }

        $this->actingAs($this->createCustomer());
        $this->export()->assertOk();
    }

    public function test_download_works_after_browsing_the_catalogue(): void
    {
        $this->actingAs($this->createCustomer());

        $this->browseCatalogue(10);

        $this->export()->assertOk();
    }

    public function test_catalogue_keeps_working_after_a_download(): void
    {
        $this->actingAs($this->createCustomer());

        $this->export()->assertOk();
        $this->browseCatalogue(40);

        // Past the catalogue's one-minute window. With a counter shared with the download, the
        // window would still be the download's and these views would add to the ones above.
        $this->travel(2)->minutes();
        $this->browseCatalogue(40);
    }
}
