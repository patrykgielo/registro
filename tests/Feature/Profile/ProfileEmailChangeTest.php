<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Enums\TemplateKey;
use App\Models\EmailSend;
use App\Models\EmailSuppression;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProfileEmailChangeTest extends TestCase
{
    use CreatesProfileTenants, RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTenants();
        $this->customer = $this->createCustomer(['email' => 'stary@example.test']);
        $this->actingAs($this->customer);
    }

    private function requestChange(string $newEmail = 'nowy@example.test'): \Illuminate\Testing\TestResponse
    {
        // The real EmailService and the seeded templates, with MAIL_MAILER=array behind them.
        return $this->post($this->host.'/moje-konto/email/zmien', [
            'email' => $newEmail,
            'password' => 'password',
        ]);
    }

    private function sentTo(string $recipient, TemplateKey $template): Collection
    {
        return EmailSend::withoutGlobalScope('organization')
            ->where('recipient_email', $recipient)
            ->where('template_key', $template->value)
            ->where('status', 'sent')
            ->orderBy('id')
            ->get();
    }

    private function confirm(string $token): \Illuminate\Testing\TestResponse
    {
        return $this->get($this->host.'/moje-konto/email/potwierdz/'.$token);
    }

    private function assertNothingPending(): void
    {
        $fresh = $this->customer->fresh();

        $this->assertNull($fresh->pending_email);
        $this->assertNull($fresh->pending_email_token);
        $this->assertNull($fresh->pending_email_expires_at);
    }

    public function test_request_sends_a_link_to_the_new_address_and_a_notice_to_the_old_one(): void
    {
        $this->requestChange()->assertRedirect($this->securityUrl())->assertSessionHas('success');

        $token = $this->customer->fresh()->pending_email_token;
        $verification = $this->sentTo('nowy@example.test', TemplateKey::EMAIL_CHANGE_VERIFICATION)->sole();
        $notice = $this->sentTo('stary@example.test', TemplateKey::EMAIL_CHANGE_REQUESTED)->sole();

        $this->assertStringContainsString($this->host.'/moje-konto/email/potwierdz/'.$token, $verification->body_html);
        $this->assertStringContainsString('24 godziny', $verification->body_html);
        $this->assertStringContainsString($this->securityUrl().'#zmiana-email', $notice->body_html);

        foreach ([$verification, $notice] as $message) {
            $this->assertStringContainsString('Wypożyczalnia Profilowa', $message->subject);
            $this->assertStringNotContainsString('{{', $message->subject.$message->body_html.$message->body_text);
        }
    }

    public function test_requesting_again_sends_again(): void
    {
        $this->requestChange();
        $this->requestChange();

        $this->assertCount(2, $this->sentTo('nowy@example.test', TemplateKey::EMAIL_CHANGE_VERIFICATION));
        $this->assertCount(2, $this->sentTo('stary@example.test', TemplateKey::EMAIL_CHANGE_REQUESTED));
    }

    public function test_verification_that_cannot_be_sent_is_reported_in_the_dialog(): void
    {
        EmailSuppression::create(['email' => 'nowy@example.test', 'reason' => 'bounced', 'suppressed_at' => now()]);

        $this->requestChange()
            ->assertRedirect($this->securityUrl())
            ->assertSessionHasErrorsIn('changeEmail', ['email']);

        $this->assertNothingPending();
    }

    public function test_notice_that_cannot_be_sent_does_not_block_the_change(): void
    {
        EmailSuppression::create(['email' => 'stary@example.test', 'reason' => 'bounced', 'suppressed_at' => now()]);

        $this->requestChange()->assertRedirect($this->securityUrl())->assertSessionHas('success');

        $this->assertSame('nowy@example.test', $this->customer->fresh()->pending_email);
    }

    public function test_pending_change_can_be_cancelled(): void
    {
        $token = $this->customer->requestEmailChange('nowy@example.test');

        $this->post($this->host.'/moje-konto/email/anuluj')
            ->assertRedirect($this->securityUrl())
            ->assertSessionHas('success', __('account.email_change.cancelled'));

        $this->assertNothingPending();
        $this->confirm($token)->assertSessionHas('error');
        $this->assertSame('stary@example.test', $this->customer->fresh()->email);
    }

    public function test_valid_link_changes_the_address(): void
    {
        $token = $this->customer->requestEmailChange('nowy@example.test');

        $this->confirm($token)->assertRedirect($this->securityUrl())->assertSessionHas('success');

        $this->assertSame('nowy@example.test', $this->customer->fresh()->email);
        $this->assertNothingPending();
        $this->assertCount(1, $this->sentTo('stary@example.test', TemplateKey::EMAIL_CHANGE_COMPLETED));
    }

    public function test_wrong_token_is_refused_and_the_request_stays_pending(): void
    {
        $this->customer->requestEmailChange('nowy@example.test');

        $this->confirm('wrong-token')->assertSessionHas('error', __('Link weryfikacyjny jest nieprawidłowy lub wygasł.'));

        $this->assertSame('stary@example.test', $this->customer->fresh()->email);
        $this->assertSame('nowy@example.test', $this->customer->fresh()->pending_email);
    }

    public function test_missing_stored_token_never_matches(): void
    {
        $this->assertFalse($this->customer->confirmEmailChange(''));

        $this->customer->forceFill(['pending_email' => 'nowy@example.test', 'pending_email_token' => null])->save();

        $this->assertFalse($this->customer->confirmEmailChange(''));
        $this->assertSame('stary@example.test', $this->customer->fresh()->email);
    }

    public function test_address_taken_meanwhile_looks_like_an_invalid_link(): void
    {
        $token = $this->customer->requestEmailChange('nowy@example.test');
        User::factory()->create(['email' => 'nowy@example.test']);

        $this->confirm($token)
            ->assertRedirect($this->securityUrl())
            ->assertSessionHas('error', __('Link weryfikacyjny jest nieprawidłowy lub wygasł.'));

        $this->assertSame('stary@example.test', $this->customer->fresh()->email);
        $this->assertNothingPending();
        $this->assertCount(0, $this->sentTo('stary@example.test', TemplateKey::EMAIL_CHANGE_COMPLETED));
    }

    public function test_address_taken_between_the_check_and_the_write_is_not_an_error_page(): void
    {
        $token = $this->customer->requestEmailChange('nowy@example.test');
        $rival = User::factory()->create(['email' => 'rywal@example.test']);

        // Runs after the "is it free" query and before the UPDATE, so the unique index decides.
        User::updating(function (User $user) use ($rival): void {
            if ($user->is($this->customer) && $user->isDirty('email')) {
                DB::table('users')->where('id', $rival->id)->update(['email' => 'nowy@example.test']);
            }
        });

        $this->confirm($token)
            ->assertRedirect($this->securityUrl())
            ->assertSessionHas('error', __('Link weryfikacyjny jest nieprawidłowy lub wygasł.'));

        $this->assertSame('nowy@example.test', $rival->fresh()->email);
        $this->assertSame('stary@example.test', $this->customer->fresh()->email);
        $this->assertNothingPending();
        $this->assertCount(0, $this->sentTo('stary@example.test', TemplateKey::EMAIL_CHANGE_COMPLETED));
    }

    public function test_name_cannot_carry_a_link_to_the_unverified_address(): void
    {
        $this->customer->update(['first_name' => 'Kliknij http://zly.example/a?b=1 lub +48 600 100 200', 'last_name' => 'Nowak']);

        $this->requestChange();

        $verification = $this->sentTo('nowy@example.test', TemplateKey::EMAIL_CHANGE_VERIFICATION)->sole();
        foreach ([$verification->body_html, $verification->body_text] as $body) {
            $this->assertStringContainsString('Kliknij http zly example a b lub', $body);
            foreach (['zly.example', 'http://zly', '600 100', '?b=1'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $body);
            }
        }

        // The customer's own address is not a stranger's inbox.
        $notice = $this->sentTo('stary@example.test', TemplateKey::EMAIL_CHANGE_REQUESTED)->sole();
        $this->assertStringContainsString('zly.example', $notice->body_text);
    }

    public function test_long_name_is_cut_and_a_real_one_is_kept(): void
    {
        $this->customer->update(['first_name' => 'Zoë-Łucja', 'last_name' => "O'Brien ".str_repeat('a', 100)]);

        $this->requestChange();

        $body = (string) $this->sentTo('nowy@example.test', TemplateKey::EMAIL_CHANGE_VERIFICATION)->sole()->body_text;
        $expected = mb_substr("Zoë-Łucja O'Brien ".str_repeat('a', 100), 0, 60);

        $this->assertStringContainsString('Cześć '.$expected.',', $body);
    }

    public function test_name_without_a_single_letter_is_replaced_by_a_neutral_greeting(): void
    {
        $this->customer->update(['first_name' => '12345', 'last_name' => '-']);

        $this->requestChange();

        $body = (string) $this->sentTo('nowy@example.test', TemplateKey::EMAIL_CHANGE_VERIFICATION)->sole()->body_text;
        $this->assertStringContainsString('Cześć Kliencie,', $body);
    }

    public function test_failed_second_request_leaves_the_first_one_usable(): void
    {
        $this->requestChange('pierwszy@example.test');
        $first = $this->customer->fresh()->only(['pending_email', 'pending_email_token', 'pending_email_expires_at']);

        EmailSuppression::create(['email' => 'drugi@example.test', 'reason' => 'bounced', 'suppressed_at' => now()]);
        $this->travel(5)->minutes();
        $this->requestChange('drugi@example.test')->assertSessionHasErrorsIn('changeEmail', ['email']);

        $this->assertEquals($first, $this->customer->fresh()->only(array_keys($first)));
        $this->confirm($first['pending_email_token'])->assertSessionHas('success');
        $this->assertSame('pierwszy@example.test', $this->customer->fresh()->email);
    }
}
