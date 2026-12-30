<?php

declare(strict_types=1);

namespace Tests\Feature\Inquiries;

use App\Channels\EmailServiceChannel;
use App\Enums\Industry;
use App\Filament\Pages\SystemSettings;
use App\Filament\Resources\Inquiries\InquiryResource;
use App\Filament\Resources\Inquiries\Pages\ListInquiries;
use App\Filament\Resources\Inquiries\Pages\ViewInquiry;
use App\Models\EmailSend;
use App\Models\Inquiry;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\InquiryReceivedNotification;
use App\Services\Gdpr\AccountAnonymizer;
use App\Services\Lifecycle\OrganizationAnonymizationService;
use App\Services\Lifecycle\OrganizationDataExportService;
use App\Support\IpBucket;
use App\Support\Settings\SettingsManager;
use Database\Seeders\EmailTemplateSeeder;
use Filament\Actions\DeleteAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Package 6A, what the code and security reviews asked for.
 */
class InquiryHardeningTest extends TestCase
{
    use CreatesInquiryTenants;
    use RefreshDatabase;

    private const HOST = 'http://zap.registro.local';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local', 'app.tenant_slug' => null]);
        $this->org = $this->organization('zap');
        $this->setting($this->org, 'checkout.inquiry_email', 'biuro@example.com');
        $this->product($this->org);
    }

    private function storedCount(?Organization $organization = null): int
    {
        return Inquiry::withoutGlobalScope('organization')
            ->where('organization_id', ($organization ?? $this->org)->id)
            ->count();
    }

    private function visitingFrom(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    /** An inquiry whose notice to the company is already stored in email_sends. */
    private function notified(array $state = [], ?Organization $organization = null): Inquiry
    {
        $inquiry = Inquiry::factory()->create($state + ['organization_id' => ($organization ?? $this->org)->id]);

        Notification::route(EmailServiceChannel::class, 'biuro@example.com')
            ->notifyNow(new InquiryReceivedNotification($inquiry->id, 'https://zap.registro.local/admin/inquiries/'.$inquiry->id));

        return $inquiry;
    }

    /** @return list<int> Inquiry ids that still have a stored notice. */
    private function copies(): array
    {
        return EmailSend::withoutGlobalScope('organization')
            ->where('template_key', 'inquiry-received')
            ->get()
            ->map(fn (EmailSend $send): int => (int) $send->metadata['inquiry_id'])
            ->sort()->values()->all();
    }

    private function signIn(Organization $organization): User
    {
        $admin = $this->admin();
        session(['tenant_id' => $organization->id]);
        $this->actingAs($admin);

        return $admin;
    }

    public function test_the_panel_link_is_the_company_host_on_a_shared_stack(): void
    {
        $this->captureMail();

        $this->submit(self::HOST)->assertOk();

        $id = Inquiry::withoutGlobalScope('organization')->sole()->id;
        $this->assertStringContainsString('href="http://zap.registro.local/admin/inquiries/'.$id.'"', $this->sentMails[0]['html']);
    }

    public function test_the_panel_link_has_no_subdomain_on_a_dedicated_stack(): void
    {
        config(['app.tenant_slug' => 'zap', 'app.tenant_hosts' => ['firma.example.pl'], 'app.domain' => 'firma.example.pl']);
        $this->captureMail();

        $this->submit('https://firma.example.pl')->assertOk();

        $id = Inquiry::withoutGlobalScope('organization')->sole()->id;
        $this->assertStringContainsString('href="https://firma.example.pl/admin/inquiries/'.$id.'"', $this->sentMails[0]['html']);
    }

    public function test_the_platforms_sender_address_never_receives_a_companys_inquiries(): void
    {
        app(SettingsManager::class)->setGlobal('email.from_address', 'platforma@example.com');
        $this->setting($this->org, 'checkout.inquiry_email', '');
        $this->captureMail();

        $this->submit(self::HOST)->assertOk();

        $this->assertSame(1, $this->storedCount());
        $this->assertSame([], $this->sentMails);

        $this->signIn($this->org);
        Livewire::test(ListInquiries::class)->assertSee('Powiadomienia o zapytaniach nie są wysyłane');
    }

    public function test_a_dedicated_stack_uses_its_global_sender_address(): void
    {
        config(['app.tenant_slug' => 'zap', 'app.tenant_hosts' => ['zap.registro.local']]);
        app(SettingsManager::class)->setGlobal('email.from_address', 'firma@example.com');
        $this->setting($this->org, 'checkout.inquiry_email', '');
        $this->captureMail();

        $this->submit(self::HOST)->assertOk();

        $this->assertSame('firma@example.com', $this->sentMails[0]['to']);
    }

    public function test_refused_attempts_do_not_use_up_the_mailbox_limit(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->visitingFrom("10.1.0.{$i}")->submit(self::HOST, ['name' => ''])->assertStatus(422);
        }

        $this->visitingFrom('10.1.0.9')->submit(self::HOST)->assertOk();
        $this->assertSame(1, $this->storedCount());
    }

    public function test_the_mailbox_limit_of_one_company_does_not_touch_another(): void
    {
        $other = $this->organization('inna');
        $this->product($other, 'cudzy');

        for ($i = 1; $i <= 5; $i++) {
            $this->visitingFrom("10.2.0.{$i}")->submit(self::HOST)->assertOk();
        }
        $this->visitingFrom('10.2.0.8')->submit(self::HOST)->assertStatus(429);

        $this->visitingFrom('10.2.0.9')->submit('http://inna.registro.local', slug: 'cudzy')->assertOk();
        $this->assertSame(1, $this->storedCount($other));
    }

    public function test_an_ipv6_subscriber_is_counted_by_its_64(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->visitingFrom("2001:db8:1:2::{$i}")->submit(self::HOST, ['email' => "osoba{$i}@example.com"])->assertOk();
        }

        $this->visitingFrom('2001:db8:1:2:ffff::9')->submit(self::HOST, ['email' => 'osoba6@example.com'])->assertStatus(429);
        $this->visitingFrom('2001:db8:1:3::1')->submit(self::HOST, ['email' => 'osoba7@example.com'])->assertOk();

        $this->assertNotSame(IpBucket::for('::ffff:10.0.0.1'), IpBucket::for('::ffff:10.0.0.2'));
        $this->assertSame('10.0.0.1', IpBucket::for('10.0.0.1'));
    }

    public function test_notices_over_the_company_cap_are_not_sent_but_everything_is_saved(): void
    {
        config(['inquiries.notice_caps.organization_per_hour' => 2]);
        Log::spy();
        $this->captureMail();

        for ($i = 1; $i <= 4; $i++) {
            $this->submit(self::HOST, ['email' => "osoba{$i}@example.com"])->assertOk()->assertExactJson(['success' => true]);
        }

        $this->assertSame(4, $this->storedCount());
        $this->assertCount(2, $this->sentMails);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []): bool => str_starts_with($message, 'Inquiry notices capped')
                && $context === ['organization_id' => $this->org->id, 'window' => "org:{$this->org->id}:hour"])
            ->once();
    }

    public function test_the_daily_cap_applies_too(): void
    {
        config(['inquiries.notice_caps.organization_per_day' => 1]);
        $this->captureMail();

        $this->submit(self::HOST)->assertOk();
        $this->submit(self::HOST, ['email' => 'drugi@example.com'])->assertOk();

        $this->assertSame(2, $this->storedCount());
        $this->assertCount(1, $this->sentMails);
    }

    public function test_the_stack_cap_covers_all_companies(): void
    {
        config(['inquiries.notice_caps.stack_per_hour' => 1]);
        $other = $this->organization('inna');
        $this->setting($other, 'checkout.inquiry_email', 'inna@example.com');
        $this->product($other, 'cudzy');
        $this->captureMail();

        $this->submit(self::HOST)->assertOk();
        $this->submit('http://inna.registro.local', slug: 'cudzy')->assertOk();

        $this->assertSame(1, $this->storedCount($other));
        $this->assertSame(['biuro@example.com'], array_column($this->sentMails, 'to'));
    }

    public function test_the_stored_notice_belongs_to_the_company_even_when_a_worker_sends_it(): void
    {
        $this->captureMail();
        $this->notified();

        $this->assertSame($this->org->id, EmailSend::withoutGlobalScope('organization')->sole()->organization_id);
    }

    public function test_a_failed_send_is_assigned_to_the_company_too(): void
    {
        $this->captureMail(down: true);

        try {
            $this->notified();
            $this->fail('The send was expected to fail.');
        } catch (\Exception) {
        }

        $this->assertSame($this->org->id, EmailSend::withoutGlobalScope('organization')->sole()->organization_id);
    }

    public function test_deleting_in_the_panel_removes_the_stored_notice(): void
    {
        $this->captureMail();
        $deleted = $this->notified();
        $kept = $this->notified();
        $this->signIn($this->org);

        Livewire::test(ViewInquiry::class, ['record' => $deleted->id])->callAction(DeleteAction::class);

        $this->assertSame([$kept->id], $this->copies());
    }

    public function test_pruning_removes_the_stored_notices(): void
    {
        $this->captureMail();
        $this->notified(['status' => 'closed', 'closed_at' => now()->subMonths(13)]);
        $kept = $this->notified();

        $this->artisan('inquiries:prune', ['--dry-run' => true])->assertSuccessful()->run();
        $this->assertCount(2, $this->copies());

        $this->artisan('inquiries:prune', ['--force' => true])->assertSuccessful()->run();

        $this->assertSame([$kept->id], $this->copies());
    }

    public function test_account_deletion_removes_the_stored_notices(): void
    {
        $this->captureMail();
        $user = User::factory()->create(['email' => 'jan@example.com']);
        $this->notified(['user_id' => $user->id]);
        $this->notified(['email' => 'jan@example.com']);
        $kept = $this->notified(['email' => 'ktos@example.com']);

        DB::transaction(fn () => app(AccountAnonymizer::class)->anonymize($user));

        $this->assertSame([$kept->id], $this->copies());
    }

    public function test_purging_a_company_removes_the_stored_notices(): void
    {
        $this->captureMail();
        $this->notified();
        $kept = $this->notified(organization: $this->organization('inna'));

        app(OrganizationAnonymizationService::class)->anonymize($this->org);

        $this->assertSame([$kept->id], $this->copies());
    }

    public function test_the_subject_holds_no_customer_name_and_a_short_product_name(): void
    {
        $this->captureMail();
        $this->notified(['name' => 'Jan Kowalski', 'service_name' => str_repeat('Koparka gąsienicowa ', 12)]);

        $subject = $this->sentMails[0]['subject'];
        $this->assertStringContainsString('Koparka', $subject);
        $this->assertStringNotContainsString('Kowalski', $subject);
        $this->assertLessThan(120, mb_strlen($subject));
    }

    public function test_the_seeder_and_the_migration_give_the_same_subjects(): void
    {
        $subjects = function (callable $write): array {
            DB::table('email_templates')->where('key', 'inquiry-received')->delete();
            $write();

            return DB::table('email_templates')->where('key', 'inquiry-received')->orderBy('language')->pluck('subject')->all();
        };

        $migrated = $subjects(fn () => (require database_path('migrations/2026_12_28_110002_seed_inquiry_received_email_templates.php'))->up());
        $seeded = $subjects(fn () => $this->seed(EmailTemplateSeeder::class));

        $this->assertSame($migrated, $seeded);
        $this->assertSame(['New inquiry: {{product_short}}', 'Nowe zapytanie: {{product_short}}'], $seeded);
    }

    public function test_date_messages_carry_a_date_not_an_english_word(): void
    {
        foreach (['pl' => 'data od', 'en' => 'start of the period'] as $locale => $attribute) {
            app()->setLocale($locale);

            $response = $this->submit(self::HOST, [
                'date_from' => today()->subDay()->toDateString(),
                'date_to' => today()->subDay()->toDateString(),
            ])->assertStatus(422);

            foreach (['date_from', 'date_to'] as $field) {
                $message = $response->json("errors.{$field}.0");
                $this->assertStringNotContainsString('today', $message);
                $this->assertStringContainsString(today()->toDateString(), $message);
            }
            $this->assertStringContainsString($attribute, $response->json('errors.date_from.0'));
        }
    }

    public function test_a_failed_notice_is_retried_with_a_pause(): void
    {
        Queue::fake();

        $this->submit(self::HOST)->assertOk();

        Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->backoff() === [60, 300, 900]);
    }

    public function test_an_address_with_a_quoted_local_part_is_refused(): void
    {
        foreach (['"jan kowalski"@example.com', '"x;=cmd"@example.com'] as $email) {
            $this->submit(self::HOST, ['email' => $email])->assertStatus(422)->assertJsonValidationErrors('email');
        }

        $this->assertSame(0, $this->storedCount());
    }

    public function test_a_backslash_before_a_quote_cannot_open_a_new_csv_cell(): void
    {
        Storage::fake('local');
        $payload = 'x\\";=HYPERLINK("http://example.com")';
        Inquiry::factory()->create(['organization_id' => $this->org->id, 'message' => $payload]);

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path(app(OrganizationDataExportService::class)->generate($this->org))) === true);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', (string) $zip->getFromName('inquiries.csv')));
        rewind($stream);
        $zip->close();

        $header = fgetcsv($stream, null, ';', '"', '');
        $row = fgetcsv($stream, null, ';', '"', '');
        fclose($stream);

        $this->assertSame(count($header), count($row));
        $this->assertSame($payload, $row[array_search('message', $header, true)]);
    }

    public function test_the_product_filter_asks_for_each_product_once(): void
    {
        $this->signIn($this->org);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        Livewire::test(ListInquiries::class);

        // SQLite quotes identifiers with double quotes, MySQL with backticks.
        $queries = str_replace(['"', '`'], '', $queries);
        $options = array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'service_id is not null')));
        $this->assertNotSame([], $options);
        foreach ($options as $sql) {
            $this->assertStringContainsString('select distinct', $sql);
        }
    }

    public function test_the_date_inputs_stack_on_a_narrow_phone(): void
    {
        $path = \App\Models\Service::withoutGlobalScope('organization')->where('slug', 'wycena')->sole()->publicUrl(false);

        $this->get(self::HOST.$path)->assertOk()->assertSee('grid grid-cols-1 gap-x-3 gap-y-4 @sm:grid-cols-2', false);
    }

    public function test_a_company_without_the_rentals_module_still_sees_its_inquiries(): void
    {
        $services = Organization::factory()->create([
            'slug' => 'detal', 'industry' => Industry::AutoDetailing, 'booking_type' => 'time_slot', 'owner_id' => User::factory(),
        ]);
        $this->assertFalse($services->hasModule('rentals'));
        $this->product($services, 'na-wycene');

        $this->submit('http://detal.registro.local', slug: 'na-wycene')->assertOk();
        $this->assertSame(1, $this->storedCount($services));

        $this->signIn($services);
        $this->assertTrue(InquiryResource::shouldRegisterNavigation());
        Livewire::test(SystemSettings::class)->assertSee('E-mail dla zapytań');
    }

    public function test_a_company_that_cannot_receive_inquiries_has_no_menu_entry(): void
    {
        $this->org->forceFill(['settings' => ['modules' => ['rentals' => false, 'services' => false]]])->save();
        $this->signIn($this->org->fresh());

        $this->assertFalse(InquiryResource::shouldRegisterNavigation());
    }
}
