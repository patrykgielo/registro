<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Enums\TemplateKey;
use App\Models\EmailSend;
use App\Models\EmailSuppression;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ProfileEmailChangeLimitTest extends TestCase
{
    use CreatesProfileTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTenants();
    }

    private function requestChange(string $email, ?User $customer = null): TestResponse
    {
        if ($customer) {
            $this->actingAs($customer);
        }

        return $this->post($this->host.'/moje-konto/email/zmien', ['email' => $email, 'password' => 'password']);
    }

    private function verificationsSent(): int
    {
        return EmailSend::withoutGlobalScope('organization')
            ->where('template_key', TemplateKey::EMAIL_CHANGE_VERIFICATION->value)
            ->where('status', 'sent')
            ->count();
    }

    private function assertLimited(TestResponse $response, string $typedEmail): void
    {
        $response->assertRedirect($this->securityUrl())->assertSessionHasErrorsIn('changeEmail', ['email']);

        $this->assertSame(__('account.email_change.limit_reached'), session('errors')->getBag('changeEmail')->first('email'));
        $this->assertSame($typedEmail, session()->getOldInput('email'));
        $this->assertNull(session()->getOldInput('password'));
    }

    public function test_one_customer_can_send_three_times_an_hour(): void
    {
        $this->actingAs($this->createCustomer());

        foreach (['a', 'b', 'c'] as $local) {
            $this->requestChange($local.'@example.test')->assertSessionHas('success');
        }

        $this->assertLimited($this->requestChange('d@example.test'), 'd@example.test');
        $this->assertSame(3, $this->verificationsSent());

        $this->travel(61)->minutes();
        $this->requestChange('d@example.test')->assertSessionHas('success');
    }

    public function test_the_dialog_reopens_with_the_typed_address_and_the_message(): void
    {
        $this->actingAs($this->createCustomer());
        foreach (['a', 'b', 'c'] as $local) {
            $this->requestChange($local.'@example.test');
        }

        $this->from($this->securityUrl())->followingRedirects()->requestChange('d@example.test')
            ->assertOk()
            ->assertSee(__('account.email_change.limit_reached'))
            ->assertSee('value="d@example.test"', false)
            ->assertSee('open: true,', false);
    }

    public function test_one_address_gets_three_messages_an_hour_whoever_asks_and_however_it_is_spelled(): void
    {
        foreach (['cel@example.test', 'CEL@example.test', 'Cel@Example.test'] as $spelling) {
            $this->requestChange($spelling, $this->createCustomer())->assertSessionHas('success');
        }

        $this->assertLimited($this->requestChange('cEl@example.test', $this->createCustomer()), 'cEl@example.test');
        $this->assertSame(3, $this->verificationsSent());
    }

    public function test_one_ip_can_send_twenty_times_an_hour(): void
    {
        $customer = null;
        for ($i = 0; $i < 20; $i++) {
            $customer = $i % 3 === 0 ? $this->createCustomer() : $customer;
            $this->requestChange("adres{$i}@example.test", $customer)->assertSessionHas('success');
        }

        $this->assertLimited($this->requestChange('adres20@example.test', $this->createCustomer()), 'adres20@example.test');
        $this->assertSame(20, $this->verificationsSent());
    }

    public function test_requests_that_sent_nothing_do_not_count(): void
    {
        $this->actingAs($this->createCustomer());
        EmailSuppression::create(['email' => 'martwy@example.test', 'reason' => 'bounced', 'suppressed_at' => now()]);

        for ($i = 0; $i < 4; $i++) {
            $this->requestChange('to nie adres')->assertSessionHasErrorsIn('changeEmail', ['email']);
            $this->requestChange('martwy@example.test')->assertSessionHasErrorsIn('changeEmail', ['email']);
        }

        $this->requestChange('nowy@example.test')->assertSessionHas('success');
    }

    public function test_json_request_over_the_limit_is_429_without_telling_which_limit(): void
    {
        $this->actingAs($this->createCustomer());
        foreach (['a', 'b', 'c'] as $local) {
            $this->requestChange($local.'@example.test');
        }

        $this->postJson($this->host.'/moje-konto/email/zmien', ['email' => 'd@example.test', 'password' => 'password'])
            ->assertStatus(429)
            ->assertExactJson(['message' => __('account.email_change.limit_reached')])
            ->assertHeader('Retry-After')
            // The outer password-check limiter's header; never 3 or 20.
            ->assertHeader('X-RateLimit-Limit', '10');
    }
}
