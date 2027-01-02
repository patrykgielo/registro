<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\EmailSend;
use App\Models\EmailTemplate;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\PasswordResetNotification;
use App\Support\Settings\SettingsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The owner hears about every reset of a super-admin password, in a mailbox the person who
 * did it may not control.
 */
class SuperAdminPasswordResetMailTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = 'http://registro.local';

    private const TENANT = 'http://demo.registro.local';

    private const OPERATOR = 'operator@example.com';

    private const KEY = 'super-admin-password-reset';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([ThrottleRequests::class]);
        $settings = app(SettingsManager::class);
        $settings->setGlobal('platform.new_tenant_notification_email', '');
        $settings->setGlobal('account.closure_request_email', self::OPERATOR);
    }

    private function user(string $role, string $language = 'pl'): User
    {
        $user = User::factory()->create(['preferred_language' => $language]);
        $user->assignRole($role);

        return $user;
    }

    private function reset(User $user, string $password = 'NoweHaslo123!', string $host = self::ROOT): TestResponse
    {
        return $this->post($host.'/password/reset', [
            'token' => Password::broker()->createToken($user),
            'email' => $user->email,
            'password' => $password,
            'password_confirmation' => $password,
        ]);
    }

    /** @return \Illuminate\Support\Collection<int, EmailSend> */
    private function sent()
    {
        return EmailSend::withoutGlobalScopes()->where('template_key', self::KEY)->get();
    }

    public function test_the_account_and_the_operator_are_both_told(): void
    {
        $super = $this->user('super-admin');
        $this->travelTo('2027-01-02 14:35:00');

        $this->reset($super);

        $sent = $this->sent();
        $this->assertEqualsCanonicalizing([$super->email, self::OPERATOR], $sent->pluck('recipient_email')->all());

        foreach ($sent as $mail) {
            $this->assertStringContainsString($super->email, $mail->subject);

            foreach ([$mail->body_html, $mail->body_text] as $body) {
                $this->assertStringContainsString('02.01.2027 14:35', $body);
                $this->assertStringContainsString('127.0.0.1', $body);
                $this->assertStringContainsString(rtrim(config('app.url'), '/').'/password/reset', $body);
                $this->assertStringNotContainsString('{{', $body);
                $this->assertStringNotContainsString('NoweHaslo123!', $body);
            }
        }
    }

    public function test_one_address_gets_one_message(): void
    {
        $super = $this->user('super-admin');
        app(SettingsManager::class)->setGlobal('account.closure_request_email', mb_strtoupper($super->email));

        $this->reset($super);

        $this->assertCount(1, $this->sent());
    }

    public function test_the_address_for_new_companies_comes_first(): void
    {
        app(SettingsManager::class)->setGlobal('platform.new_tenant_notification_email', 'first@example.com');
        $super = $this->user('super-admin');

        $this->reset($super);

        $this->assertEqualsCanonicalizing([$super->email, 'first@example.com'], $this->sent()->pluck('recipient_email')->all());
    }

    public function test_a_second_reset_in_the_same_minute_is_announced_too(): void
    {
        $super = $this->user('super-admin');
        $this->travelTo('2027-01-02 14:35:00');

        $this->reset($super);
        $this->reset($super->fresh(), 'InneHaslo456!');

        $this->assertCount(4, $this->sent());
    }

    public function test_the_message_follows_the_language_of_the_account(): void
    {
        $this->reset($this->user('super-admin', 'en'));

        $this->assertStringContainsString('password was changed', $this->sent()->first()->subject);
    }

    public function test_a_company_admin_and_a_customer_trigger_no_such_message(): void
    {
        $this->reset($this->user('admin'));
        $this->post('/logout');
        $this->reset($this->user('customer'));

        $this->assertCount(0, $this->sent());
    }

    public function test_a_failing_mail_does_not_break_the_finished_reset(): void
    {
        $super = $this->user('super-admin');
        EmailTemplate::withoutGlobalScopes()->where('key', self::KEY)->delete();

        $this->reset($super)->assertRedirect(self::ROOT.'/platform/login');

        $this->assertTrue(Hash::check('NoweHaslo123!', $super->fresh()->password));
    }

    public function test_the_reset_link_of_a_super_admin_points_at_the_main_address_even_from_a_company_site(): void
    {
        Organization::factory()->create(['slug' => 'demo']);
        $super = $this->user('super-admin');
        $customer = $this->user('customer');
        Notification::fake();

        $this->post(self::TENANT.'/password/email', ['email' => $super->email]);
        $this->post(self::TENANT.'/password/email', ['email' => $customer->email]);

        Notification::assertSentTo($super, PasswordResetNotification::class,
            fn (PasswordResetNotification $n) => str_starts_with($n->resetUrl, rtrim(config('app.url'), '/').'/password/reset/'));
        Notification::assertSentTo($customer, PasswordResetNotification::class,
            fn (PasswordResetNotification $n) => str_starts_with($n->resetUrl, self::TENANT.'/password/reset/'));
    }

    public function test_an_installation_that_already_exists_gets_the_template_from_the_migration(): void
    {
        $migration = require database_path('migrations/2027_01_02_220000_seed_super_admin_password_reset_email_template.php');
        $columns = ['key', 'language', 'subject', 'html_body', 'text_body', 'variables'];
        $rows = fn () => DB::table('email_templates')->whereNull('organization_id')->where('key', self::KEY)
            ->orderBy('language')->get($columns)
            ->map(fn ($row) => ['variables' => json_decode($row->variables, true)] + (array) $row)->all();

        $seeded = $rows();
        $this->assertCount(2, $seeded);

        $migration->down();
        $this->assertCount(0, $rows());

        $migration->up();
        $this->assertEquals($seeded, $rows(), 'the migration and EmailTemplateSeeder carry different texts');
    }

    public function test_the_template_is_added_once_also_when_it_is_already_there(): void
    {
        $rows = fn () => DB::table('email_templates')->where('key', self::KEY)->whereNull('organization_id');
        $this->assertSame(2, $rows()->count());
        $rows()->where('language', 'pl')->update(['subject' => 'Changed by the operator']);

        (require database_path('migrations/2027_01_02_220000_seed_super_admin_password_reset_email_template.php'))->up();

        $this->assertSame(2, $rows()->count());
        $this->assertSame('Changed by the operator', $rows()->where('language', 'pl')->value('subject'));
    }
}
