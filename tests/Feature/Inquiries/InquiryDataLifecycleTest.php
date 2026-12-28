<?php

declare(strict_types=1);

namespace Tests\Feature\Inquiries;

use App\Models\Inquiry;
use App\Models\Organization;
use App\Models\User;
use App\Services\Gdpr\AccountAnonymizer;
use App\Services\Gdpr\DataExportService;
use App\Services\Lifecycle\OrganizationAnonymizationService;
use App\Services\Lifecycle\OrganizationDataExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Retention, export, deletion and the two data migrations.
 */
class InquiryDataLifecycleTest extends TestCase
{
    use CreatesInquiryTenants;
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = $this->organization('zap');
    }

    /** @param array<string, mixed> $state */
    private function inquiry(array $state = [], ?Organization $organization = null): Inquiry
    {
        return Inquiry::factory()->create($state + ['organization_id' => ($organization ?? $this->org)->id]);
    }

    private function closed(int $monthsAgo, Organization $organization): Inquiry
    {
        return Inquiry::factory()->closed(now()->subMonths($monthsAgo))->create(['organization_id' => $organization->id]);
    }

    private function exists(Inquiry $inquiry): bool
    {
        return Inquiry::withoutGlobalScope('organization')->whereKey($inquiry->id)->exists();
    }

    public function test_each_company_keeps_closed_inquiries_for_its_own_period(): void
    {
        $short = $this->organization('krotko');
        $this->setting($short, 'checkout.inquiry_retention_months', 3);

        $oldDefault = $this->closed(13, $this->org);
        $recentDefault = $this->closed(11, $this->org);
        $oldShort = $this->closed(4, $short);
        $recentShort = $this->closed(2, $short);
        $openAndOld = $this->inquiry(['created_at' => now()->subYears(3)]);

        $this->artisan('inquiries:prune', ['--dry-run' => true])->assertSuccessful()->run();
        $this->assertTrue($this->exists($oldDefault));
        $this->assertTrue($this->exists($oldShort));

        $this->artisan('inquiries:prune', ['--force' => true])->assertSuccessful()->run();

        $this->assertFalse($this->exists($oldDefault));
        $this->assertFalse($this->exists($oldShort));
        $this->assertTrue($this->exists($recentDefault));
        $this->assertTrue($this->exists($recentShort));
        $this->assertTrue($this->exists($openAndOld));
    }

    public function test_a_stored_period_outside_the_bounds_is_clamped(): void
    {
        $this->setting($this->org, 'checkout.inquiry_retention_months', 0);
        $justClosed = $this->inquiry();
        $justClosed->forceFill(['status' => 'closed', 'closed_at' => now()->subDays(2)])->save();

        $this->artisan('inquiries:prune', ['--force' => true])->assertSuccessful()->run();

        $this->assertTrue($this->exists($justClosed));
    }

    public function test_deleting_the_product_keeps_the_inquiry_and_the_product_name(): void
    {
        $service = $this->product($this->org);
        $inquiry = $this->inquiry(['service_id' => $service->id, 'service_name' => $service->name]);

        $service->forceDelete();

        $inquiry->refresh();
        $this->assertNull($inquiry->service_id);
        $this->assertSame('Koparka', $inquiry->service_name);
    }

    public function test_the_export_holds_guest_inquiries_only_for_a_verified_address(): void
    {
        $user = User::factory()->create(['email' => 'jan@example.com', 'email_verified_at' => null]);
        $this->inquiry(['user_id' => $user->id, 'message' => 'zalogowany', 'internal_note' => 'tajne']);
        $this->inquiry(['email' => 'JAN@example.com', 'message' => 'gość']);
        $this->inquiry(['email' => 'ktos@example.com', 'message' => 'cudze']);
        session(['tenant_id' => $this->org->id]);

        $export = app(DataExportService::class)->exportUserData($user);
        $this->assertSame(['zalogowany'], array_column($export['inquiries'], 'message'));
        $this->assertStringNotContainsString('tajne', json_encode($export));

        $user->forceFill(['email_verified_at' => now()])->save();
        $export = app(DataExportService::class)->exportUserData($user);
        $this->assertSame(['zalogowany', 'gość'], array_column($export['inquiries'], 'message'));
    }

    public function test_account_deletion_removes_the_customers_inquiries_everywhere(): void
    {
        $user = User::factory()->create(['email' => 'jan@example.com']);
        $other = User::factory()->create();
        $mine = $this->inquiry(['user_id' => $user->id, 'email' => 'praca@example.com']);
        $guest = $this->inquiry(['email' => 'Jan@example.com'], $this->organization('inna'));
        $someoneElse = $this->inquiry(['email' => 'ktos@example.com']);
        $sentByAnotherAccount = $this->inquiry(['user_id' => $other->id, 'email' => 'jan@example.com']);

        DB::transaction(fn () => app(AccountAnonymizer::class)->anonymize($user));

        $this->assertFalse($this->exists($mine));
        $this->assertFalse($this->exists($guest));
        $this->assertTrue($this->exists($someoneElse));
        $this->assertTrue($this->exists($sentByAnotherAccount));
    }

    public function test_purging_a_company_deletes_its_inquiries_only(): void
    {
        $mine = $this->inquiry();
        $theirs = $this->inquiry(organization: $this->organization('inna'));

        $counts = app(OrganizationAnonymizationService::class)->anonymize($this->org);

        $this->assertSame(1, $counts['inquiries']);
        $this->assertFalse($this->exists($mine));
        $this->assertTrue($this->exists($theirs));
    }

    public function test_the_company_export_includes_its_inquiries(): void
    {
        Storage::fake('local');
        $this->inquiry(['message' => 'moje pytanie']);
        $this->inquiry(['message' => 'cudze pytanie'], $this->organization('inna'));

        $export = app(OrganizationDataExportService::class)->generate($this->org);

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($export)) === true);
        $json = (string) $zip->getFromName('inquiries.json');
        $zip->close();

        $this->assertSame(['moje pytanie'], array_column(json_decode($json, true), 'message'));
    }

    public function test_the_permission_migration_can_run_again_and_reaches_existing_roles(): void
    {
        $migration = require database_path('migrations/2026_12_28_110001_add_inquiries_manage_permission.php');

        $migration->down();
        $this->assertFalse(Role::findByName('admin')->permissions()->where('name', 'inquiries.manage')->exists());

        $migration->up();
        $migration->up();

        $this->assertSame(1, Permission::where('name', 'inquiries.manage')->count());
        $this->assertTrue(Role::findByName('admin')->hasPermissionTo('inquiries.manage'));
        $this->assertTrue(Role::findByName('super-admin')->hasPermissionTo('inquiries.manage'));
        $this->assertFalse(Role::findByName('staff')->hasPermissionTo('inquiries.manage'));
        $this->assertFalse(Role::findByName('customer')->hasPermissionTo('inquiries.manage'));
    }

    public function test_the_template_migration_gives_one_global_row_per_language(): void
    {
        $migration = require database_path('migrations/2026_12_28_110002_seed_inquiry_received_email_templates.php');
        $rows = fn () => DB::table('email_templates')->where('key', 'inquiry-received')->whereNull('organization_id');

        $migration->up();
        $this->assertSame(['en', 'pl'], $rows()->orderBy('language')->pluck('language')->all());

        $migration->down();
        $this->assertSame(0, $rows()->count());

        $migration->up();
        $this->assertSame(2, $rows()->count());
    }
}
