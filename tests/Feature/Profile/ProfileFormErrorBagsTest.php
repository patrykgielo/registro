<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Models\User;
use App\Services\ProfileService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProfileFormErrorBagsTest extends TestCase
{
    use CreatesProfileTenants, RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTenants();
        $this->customer = $this->createCustomer();
        $this->actingAs($this->customer)->from($this->host.'/moje-konto');
    }

    public function test_email_change_errors_land_in_their_bag_and_keep_the_new_address_only(): void
    {
        $response = $this->post($this->host.'/moje-konto/email/zmien', [
            'email' => 'nowy@example.test',
            'password' => 'wrong-password',
        ]);

        $response->assertRedirect($this->securityUrl())
            ->assertSessionHasErrorsIn('changeEmail', ['password']);
        $this->assertFalse(session('errors')->getBag('default')->any());
        $this->assertSame('nowy@example.test', session()->getOldInput('email'));
        $this->assertNull(session()->getOldInput('password'));
    }

    public function test_taken_address_lands_in_the_email_bag(): void
    {
        User::factory()->create(['email' => 'zajety@example.test']);

        $this->post($this->host.'/moje-konto/email/zmien', [
            'email' => 'zajety@example.test',
            'password' => 'password',
        ])->assertRedirect($this->securityUrl())
            ->assertSessionHasErrorsIn('changeEmail', ['email']);
    }

    public function test_password_change_errors_land_in_their_bag_without_old_passwords(): void
    {
        $response = $this->patch($this->host.'/moje-konto/haslo', [
            'current_password' => 'wrong-password',
            'password' => 'N0we-Bardzo-Dlugie-Haslo!',
            'password_confirmation' => 'N0we-Bardzo-Dlugie-Haslo!',
        ]);

        $response->assertRedirect($this->securityUrl())
            ->assertSessionHasErrorsIn('changePassword', ['current_password']);
        $this->assertFalse(session('errors')->getBag('default')->any());

        foreach (['current_password', 'password', 'password_confirmation'] as $field) {
            $this->assertNull(session()->getOldInput($field));
        }
    }

    public function test_account_deletion_errors_land_in_their_bag(): void
    {
        $this->post($this->host.'/moje-konto/usun-konto', [
            'password' => 'wrong-password',
            'confirmation' => '1',
        ])->assertRedirect($this->securityUrl())
            ->assertSessionHasErrorsIn('deleteAccount', ['password']);

        $this->assertNull($this->customer->fresh()->deletion_token);
    }

    public function test_errors_raised_by_the_service_use_the_same_bags(): void
    {
        User::factory()->create(['email' => 'zajety@example.test']);
        $service = app(ProfileService::class);

        $this->assertBag('changeEmail', 'email', fn () => $service->requestEmailChange($this->customer, 'zajety@example.test'));
        $this->assertBag('changePassword', 'current_password', fn () => $service->changePassword($this->customer, 'wrong-password', 'irrelevant'));
    }

    private function assertBag(string $bag, string $field, Closure $call): void
    {
        try {
            $call();
            $this->fail("No validation error for {$bag}.");
        } catch (ValidationException $exception) {
            $this->assertSame($bag, $exception->errorBag);
            $this->assertArrayHasKey($field, $exception->errors());
            $this->assertStringEndsWith('/moje-konto/bezpieczenstwo', (string) $exception->redirectTo);
        }
    }
}
