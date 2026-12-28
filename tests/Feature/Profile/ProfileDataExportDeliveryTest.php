<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Models\AuditLog;
use App\Services\Gdpr\DataExportService;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * What a download costs and leaves behind: the file does not depend on the notice, only a delivered
 * file is counted, and each delivery is in the audit log.
 */
class ProfileDataExportDeliveryTest extends TestCase
{
    use CreatesProfileTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTenants();
    }

    private function export(): \Illuminate\Testing\TestResponse
    {
        return $this->get($this->host.'/moje-konto/eksport-danych');
    }

    public function test_failing_notice_does_not_cost_the_customer_the_file(): void
    {
        $this->mock(Dispatcher::class, function (MockInterface $mock): void {
            $mock->shouldReceive('send')->andThrow(new RuntimeException('queue is down'));
        });
        Exceptions::fake();
        $customer = $this->createCustomer();

        $this->actingAs($customer)->export()
            ->assertOk()
            ->assertJsonPath('account.email', $customer->email);

        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'queue is down');
    }

    public function test_failed_downloads_are_not_counted(): void
    {
        Notification::fake();
        $fail = true;
        $this->mock(DataExportService::class, function (MockInterface $mock) use (&$fail): void {
            $mock->shouldReceive('exportUserData')->andReturnUsing(function () use (&$fail): array {
                if ($fail) {
                    throw new RuntimeException('export failed');
                }

                return [];
            });
        });
        $this->actingAs($this->createCustomer());

        for ($i = 0; $i < 4; $i++) {
            $this->export()->assertStatus(500);
        }

        $fail = false;
        for ($i = 0; $i < 3; $i++) {
            $this->export()->assertOk();
        }
        $this->export()->assertRedirect($this->securityUrl());
    }

    public function test_each_delivered_file_is_in_the_audit_log_without_its_content(): void
    {
        Notification::fake();
        $customer = $this->createCustomer(['first_name' => 'Audytowana', 'email' => 'audyt@example.test']);
        $this->actingAs($customer);

        for ($i = 0; $i < 3; $i++) {
            $this->export()->assertOk();
        }
        // Over the limit: nothing was delivered, so nothing is logged.
        $this->export()->assertRedirect();

        $entries = AuditLog::withoutGlobalScope('organization')->where('event', AuditLog::EVENT_EXPORTED)->get();

        $this->assertCount(3, $entries);
        $entry = $entries->first();
        $this->assertSame($customer::class, $entry->auditable_type);
        $this->assertEquals($customer->id, $entry->auditable_id);
        $this->assertEquals($customer->id, $entry->user_id);
        $this->assertEquals($this->tenant->id, $entry->organization_id);
        $this->assertNull($entry->old_values);
        $this->assertSame(['export' => 'personal_data'], $entry->new_values);
    }
}
