<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ProfilePasswordCheckLimitTest extends TestCase
{
    use CreatesProfileTenants, RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTenants();
        $this->customer = $this->createCustomer();
        $this->actingAs($this->customer);
    }

    private function changeEmail(string $password, string $email = 'nowy@example.test'): TestResponse
    {
        return $this->post($this->host.'/moje-konto/email/zmien', ['email' => $email, 'password' => $password]);
    }

    private function changePassword(string $current): TestResponse
    {
        return $this->patch($this->host.'/moje-konto/haslo', [
            'current_password' => $current,
            'password' => 'N0we-Bardzo-Dlugie-Haslo!',
            'password_confirmation' => 'N0we-Bardzo-Dlugie-Haslo!',
        ]);
    }

    private function deleteAccount(string $password): TestResponse
    {
        return $this->post($this->host.'/moje-konto/usun-konto', ['password' => $password, 'confirmation' => '1']);
    }

    private function guessWrong(int $times): void
    {
        $forms = ['changeEmail', 'changePassword', 'deleteAccount'];

        for ($i = 0; $i < $times; $i++) {
            match ($forms[$i % 3]) {
                'changeEmail' => $this->changeEmail('wrong-password'),
                'changePassword' => $this->changePassword('wrong-password'),
                'deleteAccount' => $this->deleteAccount('wrong-password'),
            };

            $this->assertNotSame(
                __('account.password_check.limit_reached'),
                session('errors')->getBag($forms[$i % 3])->first(),
                'Blocked after '.$i.' wrong passwords.'
            );
        }
    }

    private function assertLimited(TestResponse $response, string $bag, string $field): void
    {
        $response->assertRedirect($this->securityUrl())->assertSessionHasErrorsIn($bag, [$field]);

        $this->assertSame(__('account.password_check.limit_reached'), session('errors')->getBag($bag)->first($field));
    }

    public function test_ten_wrong_passwords_block_all_three_forms_even_with_the_right_one(): void
    {
        $this->guessWrong(10);

        $this->assertLimited($this->changeEmail('password'), 'changeEmail', 'password');
        $this->assertLimited($this->changePassword('password'), 'changePassword', 'current_password');
        $this->assertLimited($this->deleteAccount('password'), 'deleteAccount', 'password');

        $fresh = $this->customer->fresh();
        $this->assertNull($fresh->pending_email);
        $this->assertNull($fresh->deletion_token);
        $this->assertTrue(Hash::check('password', $fresh->password));

        $this->travel(16)->minutes();
        $this->changePassword('password')->assertSessionHas('success');
    }

    public function test_only_wrong_passwords_count(): void
    {
        $this->guessWrong(9);

        // Right password, something else wrong or nothing wrong at all.
        // Two sends only: a third would hit the separate limit on email changes.
        for ($i = 0; $i < 2; $i++) {
            $this->changeEmail('password', 'to nie adres')->assertSessionHasErrorsIn('changeEmail', ['email']);
            $this->changeEmail('password', "adres{$i}@example.test")->assertSessionHas('success');
        }
        $this->changeEmail('');

        $this->changeEmail('wrong-password');
        $this->assertSame(__('Podane hasło jest nieprawidłowe.'), session('errors')->getBag('changeEmail')->first('password'));

        $this->assertLimited($this->changeEmail('wrong-password'), 'changeEmail', 'password');
    }

    public function test_budget_is_per_customer(): void
    {
        $this->guessWrong(10);

        $this->actingAs($this->createCustomer());
        $this->changePassword('password')->assertSessionHas('success');
    }

    public function test_json_request_over_the_limit_is_429(): void
    {
        $this->guessWrong(10);

        $this->patchJson($this->host.'/moje-konto/haslo', ['current_password' => 'x'])
            ->assertStatus(429)
            ->assertExactJson(['message' => __('account.password_check.limit_reached')]);
    }
}
