<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\PasswordResetNotification;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * A password reset must not be a way into the platform.
 *
 * Laravel's ResetsPasswords::resetPassword() ends in guard()->login(), and the
 * reset link goes to whoever controls the mailbox. For a super-admin that meant
 * "owns the mailbox" == "owns every tenant": the token alone opened /platform,
 * with no knowledge of the old password. A reset proves control of the inbox, not
 * of the account, so the super-admin is never signed in by it — they sign in with
 * the password they just chose, through the normal login (throttled, audited).
 *
 * A company's admin follows the same rule. Customers and staff are still signed in
 * (PasswordResetRedirectTest pins where they land); this file pins the split.
 */
class SuperAdminPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = 'http://registro.local';

    private const TENANT = 'http://demo.registro.local';

    private const NEW_PASSWORD = 'NoweHaslo123!';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);
    }

    private function tenant(): Organization
    {
        return Organization::create([
            'name' => 'Demo Rental',
            'slug' => 'demo',
            'booking_type' => 'item_rental',
            'owner_id' => User::factory()->create()->id,
        ]);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** Token from the notification Laravel really sends, not one minted by the test. */
    private function requestResetToken(User $user, string $host): string
    {
        Notification::fake();

        $this->post($host.'/password/email', ['email' => $user->email])->assertStatus(302);

        $token = null;
        Notification::assertSentTo($user, PasswordResetNotification::class,
            function (PasswordResetNotification $notification) use (&$token) {
                $token = $notification->token;

                return true;
            });

        $this->assertIsString($token, 'no reset token reached the notification');

        return $token;
    }

    private function completeReset(User $user, string $token, string $host): \Illuminate\Testing\TestResponse
    {
        return $this->post($host.'/password/reset', [
            'token' => $token,
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, AuditLog> */
    private function auditRows(User $user, string $event)
    {
        return AuditLog::withoutGlobalScope('organization')
            ->where('user_id', $user->id)
            ->where('event', $event)
            ->get();
    }

    public function test_a_super_admin_is_not_signed_in_by_a_password_reset(): void
    {
        $super = $this->userWithRole('super-admin');
        $token = $this->requestResetToken($super, self::ROOT);

        $response = $this->completeReset($super, $token, self::ROOT);

        // the reset itself worked...
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $super->fresh()->password));

        // ...but it did not authenticate anyone, and it did not do so and then undo it
        $this->assertGuest();
        $response->assertRedirect(self::ROOT.'/platform/login');
        $this->assertCount(0, $this->auditRows($super, AuditLog::EVENT_LOGIN),
            'a login event was recorded: login() ran for a super-admin');
        $this->assertCount(0, $this->auditRows($super, AuditLog::EVENT_LOGOUT),
            'a logout event was recorded: the user was signed in and then signed out');
    }

    public function test_the_session_does_not_open_the_platform_after_a_super_admin_reset(): void
    {
        $super = $this->userWithRole('super-admin');
        $token = $this->requestResetToken($super, self::ROOT);
        $this->completeReset($super, $token, self::ROOT);

        $this->get(self::ROOT.'/platform')->assertRedirect(self::ROOT.'/platform/login');
    }

    public function test_the_super_admin_lands_on_the_platform_login_with_a_sign_in_message(): void
    {
        $super = $this->userWithRole('super-admin');
        $token = $this->requestResetToken($super, self::ROOT);

        $this->completeReset($super, $token, self::ROOT)
            ->assertSessionHas('status', __('passwords.reset_sign_in'));

        // The Filament login page has no slot for a plain flash `status`; the message has to
        // reach the user as a Filament notification or it is set and never seen.
        // Filament 4.17 delivers pending notifications only on a full page load, which a real
        // browser marks with `Sec-Fetch-Dest: document`.
        $this->withHeaders(['Sec-Fetch-Dest' => 'document'])
            ->get(self::ROOT.'/platform/login')
            ->assertOk()
            ->assertSee(__('passwords.reset_sign_in'));
    }

    public function test_the_new_password_then_signs_the_super_admin_in_normally(): void
    {
        $super = $this->userWithRole('super-admin');
        $token = $this->requestResetToken($super, self::ROOT);
        $this->completeReset($super, $token, self::ROOT);

        // a real credential check against the stored hash, not actingAs()
        $this->assertFalse(Auth::attempt(['email' => $super->email, 'password' => 'password']),
            'the old password still works after the reset');
        $this->assertTrue(Auth::attempt(['email' => $super->email, 'password' => self::NEW_PASSWORD]));
        $this->assertAuthenticatedAs($super);
        // The password alone goes no further than setting the phone code up.
        $this->get(self::ROOT.'/platform')
            ->assertRedirect(self::ROOT.'/platform/multi-factor-authentication/set-up');
    }

    public function test_the_password_reset_event_is_still_dispatched_for_a_super_admin(): void
    {
        $super = $this->userWithRole('super-admin');
        $token = $this->requestResetToken($super, self::ROOT);

        // Only this event is faked: the audit listener and everything else stay real.
        Event::fake([PasswordReset::class]);
        $this->completeReset($super, $token, self::ROOT);

        Event::assertDispatched(PasswordReset::class, fn (PasswordReset $e) => $e->user->is($super));
    }

    public function test_the_remember_token_is_rotated_so_old_remember_me_cookies_die(): void
    {
        $super = $this->userWithRole('super-admin');
        $super->forceFill(['remember_token' => 'old-remember-token'])->save();
        $token = $this->requestResetToken($super, self::ROOT);

        $this->completeReset($super, $token, self::ROOT);

        $rotated = $super->fresh()->remember_token;
        $this->assertNotSame('old-remember-token', $rotated);
        $this->assertSame(60, strlen((string) $rotated));
    }

    public function test_a_reset_token_cannot_be_replayed(): void
    {
        $super = $this->userWithRole('super-admin');
        $token = $this->requestResetToken($super, self::ROOT);
        $this->completeReset($super, $token, self::ROOT);
        $hashAfterFirst = $super->fresh()->password;

        $second = $this->post(self::ROOT.'/password/reset', [
            'token' => $token,
            'email' => $super->email,
            'password' => 'AnotherHaslo456!',
            'password_confirmation' => 'AnotherHaslo456!',
        ]);

        $second->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame($hashAfterFirst, $super->fresh()->password, 'a spent token changed the password');
        $this->assertCount(1, $this->auditRows($super, AuditLog::EVENT_PASSWORD_RESET));
    }

    public function test_a_super_admin_reset_does_not_leak_into_the_next_reset_in_the_same_app(): void
    {
        // Laravel caches the controller instance on the Route, so any per-instance flag set by
        // the first reset is still there for the second. Reviewer's probe: the customer ended up
        // signed in but redirected to /platform/login.
        $this->tenant();
        $super = $this->userWithRole('super-admin');
        $customer = $this->userWithRole('customer');

        $this->completeReset($super, $this->requestResetToken($super, self::TENANT), self::TENANT);
        $this->assertGuest();

        $response = $this->completeReset($customer, $this->requestResetToken($customer, self::TENANT), self::TENANT);

        $this->assertAuthenticatedAs($customer);
        $this->assertStringNotContainsString('/platform', (string) $response->headers->get('Location'));
        $this->assertCount(0, $this->auditRows($customer, AuditLog::EVENT_PASSWORD_RESET));
    }

    public function test_a_super_admin_reset_is_written_to_the_audit_log(): void
    {
        $super = $this->userWithRole('super-admin');
        $token = $this->requestResetToken($super, self::ROOT);

        $this->completeReset($super, $token, self::ROOT);

        $rows = $this->auditRows($super, AuditLog::EVENT_PASSWORD_RESET);
        $this->assertCount(1, $rows);

        $row = $rows->first();
        $this->assertSame('authentication', $row->auditable_type);
        $this->assertSame($super->id, (int) $row->auditable_id);
        $this->assertNotEmpty($row->ip_address);
        $this->assertFalse($row->new_values['signed_in']);
        $this->assertSame('super-admin', $row->new_values['role']);
    }

    public function test_the_audit_row_never_carries_the_password_or_the_token(): void
    {
        $super = $this->userWithRole('super-admin');
        $token = $this->requestResetToken($super, self::ROOT);
        $this->completeReset($super, $token, self::ROOT);

        $json = json_encode($this->auditRows($super, AuditLog::EVENT_PASSWORD_RESET)->first()->new_values);
        $this->assertStringNotContainsString(self::NEW_PASSWORD, $json);
        $this->assertStringNotContainsString($token, $json);
    }

    public function test_a_failed_reset_leaves_no_audit_row_and_no_session(): void
    {
        $super = $this->userWithRole('super-admin');
        $this->requestResetToken($super, self::ROOT);

        $this->completeReset($super, 'not-the-token', self::ROOT);

        $this->assertGuest();
        $this->assertCount(0, $this->auditRows($super, AuditLog::EVENT_PASSWORD_RESET));
        $this->assertFalse(Hash::check(self::NEW_PASSWORD, $super->fresh()->password));
    }

    public function test_a_super_admin_resetting_from_a_tenant_host_is_not_signed_in_either(): void
    {
        $this->tenant();
        $super = $this->userWithRole('super-admin');
        $token = $this->requestResetToken($super, self::TENANT);

        $response = $this->completeReset($super, $token, self::TENANT);

        $this->assertGuest();
        $response->assertRedirect(self::ROOT.'/platform/login');
        $this->assertCount(1, $this->auditRows($super, AuditLog::EVENT_PASSWORD_RESET));
    }

    public function test_a_super_admin_who_is_also_a_tenant_admin_is_not_signed_in(): void
    {
        // The role check must not be defeated by holding a second, weaker role.
        $org = $this->tenant();
        $super = $this->userWithRole('super-admin');
        $super->assignRole('admin');
        $super->organizations()->attach($org->id, ['role' => 'owner']);
        $token = $this->requestResetToken($super, self::TENANT);

        $this->completeReset($super, $token, self::TENANT);

        $this->assertGuest();
    }

    public function test_a_customer_is_still_signed_in_immediately(): void
    {
        $this->tenant();
        $customer = $this->userWithRole('customer');
        $token = $this->requestResetToken($customer, self::TENANT);

        $response = $this->completeReset($customer, $token, self::TENANT);

        $this->assertAuthenticatedAs($customer);
        $response->assertStatus(302);
        $this->assertStringNotContainsString('/platform', (string) $response->headers->get('Location'));
        // assertNotEmpty, not a count: LogAuthenticationEvents is both subscribed explicitly and
        // auto-discovered (handle* methods), so every login is audited twice today — pre-existing.
        $this->assertNotEmpty($this->auditRows($customer, AuditLog::EVENT_LOGIN));
        $this->assertCount(0, $this->auditRows($customer, AuditLog::EVENT_PASSWORD_RESET),
            'the sign-in rule is for admins; customers get no extra audit row');
    }

    public function test_a_company_admin_signs_in_again_in_their_own_panel(): void
    {
        $org = $this->tenant();
        $admin = $this->userWithRole('admin');
        $admin->organizations()->attach($org->id, ['role' => 'owner']);
        $token = $this->requestResetToken($admin, self::TENANT);

        $this->completeReset($admin, $token, self::TENANT)
            ->assertRedirect(self::TENANT.'/admin/login')
            ->assertSessionHas('status', __('passwords.reset_sign_in'));

        $this->assertGuest();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $admin->fresh()->password));
        $this->assertCount(0, $this->auditRows($admin, AuditLog::EVENT_LOGIN));
        $this->assertSame('admin', $this->auditRows($admin, AuditLog::EVENT_PASSWORD_RESET)->sole()->new_values['role']);

        $this->withHeaders(['Sec-Fetch-Dest' => 'document'])
            ->get(self::TENANT.'/admin/login')
            ->assertOk()
            ->assertSee(__('passwords.reset_sign_in'));
    }

    public function test_a_company_admin_resetting_on_the_main_address_is_sent_to_their_company(): void
    {
        $org = $this->tenant();
        $admin = $this->userWithRole('admin');
        $admin->organizations()->attach($org->id, ['role' => 'owner']);
        $token = $this->requestResetToken($admin, self::ROOT);

        $this->completeReset($admin, $token, self::ROOT)->assertRedirect(self::TENANT.'/admin/login');

        $this->assertGuest();
    }

    public function test_an_admin_without_a_company_is_not_sent_to_an_error(): void
    {
        $admin = $this->userWithRole('admin');
        $token = $this->requestResetToken($admin, self::ROOT);

        $target = (string) $this->completeReset($admin, $token, self::ROOT)->headers->get('Location');

        $this->assertGuest();
        $this->get($target)->assertOk();
    }

    public function test_the_browser_that_was_already_signed_in_signs_in_again_too(): void
    {
        $this->tenant();

        foreach (['super-admin' => self::ROOT, 'admin' => self::TENANT] as $role => $host) {
            $user = User::factory()->create();
            $user->assignRole($role);

            if ($role === 'admin') {
                $user->organizations()->attach(Organization::where('slug', 'demo')->first()->id, ['role' => 'owner']);
            }

            $this->actingAs($user)->post($host.'/password/reset', [
                'token' => Password::broker()->createToken($user),
                'email' => $user->email,
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])->assertRedirectContains('/login')->assertSessionHas('status');

            $this->assertGuest();
        }
    }

    public function test_staff_are_still_signed_in_and_land_in_the_panel(): void
    {
        $org = $this->tenant();
        $staff = $this->userWithRole('staff');
        $staff->organizations()->attach($org->id, ['role' => 'staff']);
        $token = $this->requestResetToken($staff, self::TENANT);

        $this->completeReset($staff, $token, self::TENANT)->assertRedirect('/admin');

        $this->assertAuthenticatedAs($staff);
        $this->get(self::TENANT.'/admin')->assertOk();
    }
}
