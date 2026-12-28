<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Whoever asked for an email change under the old password holds a working link to it, so a new
 * password has to end that request - and the "remember me" cookies issued before.
 */
class ProfilePasswordChangeTest extends TestCase
{
    use CreatesProfileTenants, RefreshDatabase;

    private const NEW_PASSWORD = 'N0we-Bardzo-Dlugie-Haslo!';

    private User $customer;

    private string $emailToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTenants();
        $this->customer = $this->createCustomer(['email' => 'klient@example.test']);
        $this->emailToken = $this->customer->requestEmailChange('przejecie@example.test');
        $this->customer->forceFill(['remember_token' => 'stary-remember'])->save();
    }

    private function assertRevoked(): void
    {
        $fresh = $this->customer->fresh();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $fresh->password), 'password was not changed');
        $this->assertNull($fresh->pending_email);
        $this->assertNull($fresh->pending_email_token);
        $this->assertNull($fresh->pending_email_expires_at);
        $this->assertNotSame('stary-remember', $fresh->remember_token);
        $this->assertFalse($fresh->confirmEmailChange($this->emailToken));
        $this->assertSame('klient@example.test', $fresh->email);
    }

    private function changeInProfile(): \Illuminate\Testing\TestResponse
    {
        return $this->patch($this->host.'/moje-konto/haslo', [
            'current_password' => 'password',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);
    }

    public function test_change_in_the_profile(): void
    {
        $recaller = Auth::guard('web')->getRecallerName();

        $this->actingAs($this->customer);
        $this->changeInProfile()->assertSessionHas('success')->assertCookieMissing($recaller);

        $this->assertRevoked();
        $this->assertAuthenticatedAs($this->customer);
        $this->get($this->securityUrl())->assertOk();
    }

    public function test_change_in_the_profile_reissues_the_remember_cookie_of_this_browser(): void
    {
        $recaller = Auth::guard('web')->getRecallerName();

        $this->actingAs($this->customer)->withCookie($recaller, $this->customer->id.'|stary-remember|x');
        $response = $this->changeInProfile()->assertSessionHas('success');

        $this->assertRevoked();
        $this->assertStringContainsString(
            '|'.$this->customer->fresh()->remember_token.'|',
            (string) $response->getCookie($recaller)?->getValue()
        );
    }

    public function test_reset_by_email(): void
    {
        $this->resetByEmail();

        $this->assertRevoked();
    }

    public function test_reset_by_email_of_a_super_admin(): void
    {
        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        $this->customer->assignRole('super-admin');

        $this->resetByEmail();

        $this->assertRevoked();
        $this->assertGuest();
    }

    public function test_first_password_setup(): void
    {
        $token = $this->customer->initiatePasswordSetup();

        $this->post($this->host.'/password/setup', [
            'token' => $token,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertRevoked();
    }

    private function resetByEmail(): void
    {
        $this->post($this->host.'/password/reset', [
            'token' => Password::broker()->createToken($this->customer),
            'email' => $this->customer->email,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ])->assertSessionHasNoErrors()->assertRedirect();
    }
}
