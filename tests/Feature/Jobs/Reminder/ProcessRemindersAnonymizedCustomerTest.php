<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs\Reminder;

use App\Enums\TemplateKey;
use App\Jobs\Reminder\ProcessRemindersJob;
use App\Models\Appointment;
use App\Models\EmailSend;
use App\Models\Organization;
use App\Models\ReminderConfig;
use App\Models\Service;
use App\Models\User;
use App\Models\VehicleType;
use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProcessRemindersAnonymizedCustomerTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_deleted_account_gets_no_follow_up(): void
    {
        $this->seed(EmailTemplateSeeder::class);
        $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

        ReminderConfig::query()->delete();
        ReminderConfig::create([
            'name' => 'follow-up',
            'channel' => 'email',
            'trigger_type' => 'after',
            'trigger_hours' => 24,
            'window_buffer_minutes' => 60,
            'template_key' => TemplateKey::APPOINTMENT_FOLLOWUP,
            'enabled' => true,
        ]);

        $customer = $this->completedYesterday('zostaje@example.test', fn (User $user) => null);
        $formerly = $this->completedYesterday('dawny@example.test', fn (User $user) => $user->forceFill([
            'email' => "deleted_{$user->id}_abcdefgh12345678@deleted.local",
        ])->saveQuietly());
        $oldForm = $this->completedYesterday('starszy@example.test', fn (User $user) => $user->forceFill([
            'email' => "deleted_{$user->id}@deleted.local",
        ])->saveQuietly());

        app()->call([new ProcessRemindersJob, 'handle']);

        $this->assertTrue($formerly->customer->isAnonymized());
        $this->assertTrue($oldForm->customer->isAnonymized());
        $this->assertFalse($customer->customer->isAnonymized());
        $this->assertSame(
            ['zostaje@example.test'],
            EmailSend::withoutGlobalScope('organization')
                ->where('template_key', TemplateKey::APPOINTMENT_FOLLOWUP->value)
                ->pluck('recipient_email')->all()
        );
    }

    /** The appointment keeps its own contact details whatever happens to the account. */
    private function completedYesterday(string $email, \Closure $afterwards): Appointment
    {
        $organization = Organization::factory()->create();
        $staff = User::factory()->create();
        $staff->assignRole(Role::firstOrCreate(['name' => 'staff', 'guard_name' => 'web']));
        $customer = User::factory()->create(['email' => $email]);

        $appointment = Appointment::factory()->create([
            'organization_id' => $organization->id,
            'customer_id' => $customer->id,
            'staff_id' => $staff->id,
            'service_id' => Service::factory()->create(['organization_id' => $organization->id])->id,
            'vehicle_type_id' => VehicleType::query()->value('id') ?? VehicleType::factory()->create()->id,
            'status' => 'completed',
        ]);
        // Written directly: the job compares CONCAT(appointment_date, start_time).
        DB::table('appointments')->where('id', $appointment->id)->update([
            'appointment_date' => '2026-06-14',
            'start_time' => '12:00:00',
            'email' => $email,
        ]);
        $afterwards($customer);

        return $appointment->fresh();
    }
}
