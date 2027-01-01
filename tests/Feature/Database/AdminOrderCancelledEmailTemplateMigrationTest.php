<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\EmailTemplate;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Existing stacks get the template from the migration, new ones from EmailTemplateSeeder. The two
 * must say the same.
 */
class AdminOrderCancelledEmailTemplateMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION_PATH = 'database/migrations/2027_01_01_200000_seed_admin_order_cancelled_email_template.php';

    private const KEY = 'admin-order-cancelled';

    /** @return array<string, array<string, mixed>> */
    private function sharedRows(): array
    {
        return EmailTemplate::withoutGlobalScope('organization')
            ->where('key', self::KEY)
            ->whereNull('organization_id')
            ->get()
            ->keyBy('language')
            ->map->only(['subject', 'html_body', 'text_body', 'variables', 'active'])
            ->sortKeys()
            ->all();
    }

    public function test_the_migration_writes_what_the_seeder_writes_and_keeps_a_company_version(): void
    {
        $this->seed(\Database\Seeders\EmailTemplateSeeder::class);
        $seeded = $this->sharedRows();
        $this->assertSame(['en', 'pl'], array_keys($seeded));
        $own = EmailTemplate::withoutGlobalScope('organization')->create([
            'organization_id' => Organization::factory()->create()->id,
            'key' => self::KEY,
            'language' => 'pl',
            'subject' => 'Own subject',
            'html_body' => '<p>Own</p>',
            'text_body' => 'Own',
            'variables' => ['customer_name'],
            'active' => true,
        ]);

        $this->artisan('migrate:rollback', ['--path' => self::MIGRATION_PATH])->assertSuccessful();
        $this->assertSame([], $this->sharedRows());
        $this->assertSame('Own subject', $own->fresh()->subject);

        $this->artisan('migrate', ['--path' => self::MIGRATION_PATH])->assertSuccessful();
        $this->assertSame($seeded, $this->sharedRows());
    }
}
