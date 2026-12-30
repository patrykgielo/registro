<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Organization;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RemoveCopiedPlatformMailLoginsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER = ['smtp_host' => 'poczta.platforma.test', 'smtp_port' => 587, 'smtp_encryption' => 'tls'];

    protected function setUp(): void
    {
        parent::setUp();

        Setting::withoutGlobalScope('organization')->delete();
        config(['mail.platform.smtp_host' => 'env.platforma.test', 'mail.platform.smtp_password' => 'haslo-env']);

        $this->store(null, [...self::SERVER, 'smtp_username' => 'login', 'smtp_password' => 'haslo-platformy']);
    }

    public function test_a_full_copy_of_the_platform_is_removed(): void
    {
        $rows = $this->migrated([...self::SERVER, 'smtp_username' => 'login', 'smtp_password' => 'haslo-platformy', 'from_name' => 'Firma']);

        $this->assertSame(['from_name'], $rows);
    }

    public function test_a_copied_password_is_removed_from_a_company_server(): void
    {
        $rows = $this->migrated(['smtp_host' => 'obcy.test', 'smtp_port' => 465, 'smtp_username' => 'login', 'smtp_password' => 'haslo-platformy']);

        $this->assertSame(['smtp_host', 'smtp_port'], $rows);
    }

    public function test_a_copy_of_the_environment_password_is_removed(): void
    {
        $this->assertSame([], $this->migrated(['smtp_username' => 'login', 'smtp_password' => 'haslo-env']));
    }

    public function test_a_login_the_company_entered_is_kept(): void
    {
        $own = [...self::SERVER, 'smtp_username' => 'firma', 'smtp_password' => 'haslo-firmy'];

        $this->assertEqualsCanonicalizing(array_keys($own), $this->migrated($own));
    }

    public function test_the_platform_rows_are_kept(): void
    {
        $this->migrated(['smtp_password' => 'haslo-platformy']);

        $this->assertSame(5, DB::table('settings')->whereNull('organization_id')->count());
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<string> the company's keys that are left
     */
    private function migrated(array $values): array
    {
        $organization = Organization::factory()->create();
        DB::table('settings')->where('organization_id', $organization->id)->delete();
        $this->store($organization->id, $values);

        (require database_path('migrations/2026_12_30_100000_remove_copied_platform_mail_logins.php'))->up();

        return DB::table('settings')->where('organization_id', $organization->id)->orderBy('key')->pluck('key')->all();
    }

    /** @param  array<string, mixed>  $values */
    private function store(?int $organizationId, array $values): void
    {
        foreach ($values as $key => $value) {
            DB::table('settings')->insert([
                'organization_id' => $organizationId,
                'group' => 'email',
                'key' => $key,
                'value' => json_encode([$value]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
