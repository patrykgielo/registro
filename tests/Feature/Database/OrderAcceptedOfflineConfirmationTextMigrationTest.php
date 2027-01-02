<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Existing stacks never run EmailTemplateSeeder again, so the migration has to bring their
 * "pay at pickup" message to the text the seeder gives a new stack.
 */
class OrderAcceptedOfflineConfirmationTextMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'order-accepted-offline';

    private function migration(): object
    {
        return require database_path('migrations/2027_01_01_100000_update_order_accepted_offline_email_templates.php');
    }

    /** Changes the wording of the same passage later, so going back starts with it. */
    private function laterMigration(): object
    {
        return require database_path('migrations/2027_01_02_200000_address_customers_formally_in_order_email_templates.php');
    }

    private function globalRow(string $language): object
    {
        return DB::table('email_templates')
            ->where('key', self::KEY)
            ->where('language', $language)
            ->whereNull('organization_id')
            ->first();
    }

    public function test_existing_global_rows_get_the_seeders_text_and_go_back(): void
    {
        $migrated = collect(['pl', 'en'])->mapWithKeys(fn (string $language) => [$language => $this->globalRow($language)]);

        $this->laterMigration()->down();
        $this->migration()->down();
        $this->assertStringContainsString('Rezerwacja ważna do:', $this->globalRow('pl')->html_body);
        $this->assertStringContainsString('Reservation valid until:', $this->globalRow('en')->text_body);

        $this->migration()->up();
        $this->laterMigration()->up();
        $this->seed(\Database\Seeders\EmailTemplateSeeder::class);

        foreach ($migrated as $language => $row) {
            $this->assertSame($row->html_body, $this->globalRow($language)->html_body);
            $this->assertSame($row->text_body, $this->globalRow($language)->text_body);
        }
    }

    public function test_a_companys_own_template_and_a_hand_edited_passage_stay(): void
    {
        $this->laterMigration()->down();
        $this->migration()->down();
        $old = $this->globalRow('pl');
        $own = [...(array) $old, 'organization_id' => Organization::factory()->create()->id];
        unset($own['id']);
        $ownId = DB::table('email_templates')->insertGetId($own);
        DB::table('email_templates')->where('id', $this->globalRow('en')->id)->update(['html_body' => 'Our own text {{hold_until}}']);

        $this->migration()->up();

        $this->assertSame($old->html_body, DB::table('email_templates')->where('id', $ownId)->value('html_body'));
        $this->assertSame('Our own text {{hold_until}}', $this->globalRow('en')->html_body);
    }
}
