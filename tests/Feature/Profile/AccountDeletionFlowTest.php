<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Enums\TemplateKey;
use App\Models\AuditLog;
use App\Models\EmailSuppression;
use App\Models\User;
use App\Models\UserAddress;
use App\Services\Gdpr\AccountDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class AccountDeletionFlowTest extends TestCase
{
    use CreatesDeletionFixtures, RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTenants();
        $this->customer = $this->createCustomer(['email' => 'klient@example.test', 'first_name' => 'Zenobia']);
        $this->actingAs($this->customer);
    }

    private function assertRefusedAsInvalid(string $token): void
    {
        foreach ([['get', $this->confirmUrl($token)], ['get', $this->reviewUrl()], ['post', $this->reviewUrl()]] as [$method, $url]) {
            $this->{$method}($url)
                ->assertRedirect($this->securityUrl())
                ->assertSessionHas('error', __('account.deletion.invalid_link'));
        }
    }

    public function test_full_flow_from_request_to_anonymized_account(): void
    {
        $this->requestDeletion()
            ->assertRedirect($this->securityUrl())
            ->assertSessionHas('success', __('account.deletion.link_sent'));

        $token = $this->mailedToken('klient@example.test');
        $requested = $this->sentTo('klient@example.test', TemplateKey::ACCOUNT_DELETION_REQUESTED)->sole();

        $this->assertSame(hash('sha256', $token), $this->customer->fresh()->deletion_token);
        $this->assertStringContainsString($this->confirmUrl($token), $requested->body_html);
        $this->assertStringContainsString($this->securityUrl().'#usuniecie-konta', $requested->body_html);
        $this->assertStringContainsString('24 godziny', $requested->body_html);
        $this->assertStringContainsString('Zenobia', $requested->body_html);
        $this->assertStringNotContainsString('{{', $requested->subject.$requested->body_html.$requested->body_text);

        $before = $this->customer->fresh()->getAttributes();

        $this->get($this->confirmUrl($token))
            ->assertRedirect($this->reviewUrl())
            ->assertSessionHas('account_deletion_token', $token);

        $page = $this->get($this->reviewUrl())
            ->assertOk()
            ->assertViewIs('profile.pages.delete-account-confirm')
            ->assertViewMissing('token')
            ->assertDontSee($token)
            ->assertSee('action="'.$this->reviewUrl().'"', false)
            ->assertViewHas('deletion', fn (array $deletion): bool => $deletion['state'] === 'pending'
                && $deletion['blockers'] === []
                && $deletion['other_companies'] === false
                && $deletion['expires_at']->isFuture());
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));

        $this->assertSame($before, $this->customer->fresh()->getAttributes());

        $this->post($this->reviewUrl())
            ->assertRedirect($this->host)
            ->assertSessionHas('success', __('account.deletion.deleted'))
            ->assertSessionMissing('account_deletion_token');

        $this->assertGuest();

        $fresh = $this->customer->fresh();
        $this->assertMatchesRegularExpression("/^deleted_{$fresh->id}_[a-z0-9]{16}@deleted\\.local$/", $fresh->email);
        $this->assertTrue($fresh->isAnonymized());
        $this->assertNull($fresh->deletion_token);

        $completed = $this->sentTo('klient@example.test', TemplateKey::ACCOUNT_DELETION_COMPLETED)->sole();
        $this->assertStringContainsString('Wypożyczalnia Profilowa', $completed->subject);
        $this->assertStringNotContainsString('{{', $completed->subject.$completed->body_html.$completed->body_text);
        $this->assertStringNotContainsString('Zenobia', $completed->body_html);

        // The earlier message no longer holds the address or the link.
        $this->assertCount(0, $this->sentTo('klient@example.test', TemplateKey::ACCOUNT_DELETION_REQUESTED));

        $this->assertDatabaseHas('audit_logs', [
            'event' => AuditLog::EVENT_ACCOUNT_ANONYMIZED,
            'auditable_id' => $this->customer->id,
        ]);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'logout']);
    }

    public function test_guest_is_sent_to_login(): void
    {
        auth()->logout();

        $this->get($this->confirmUrl(str_repeat('a', 64)))->assertRedirect($this->host.'/login');
        $this->get($this->reviewUrl())->assertRedirect($this->host.'/login');
        $this->post($this->reviewUrl())->assertRedirect($this->host.'/login');
    }

    public function test_wrong_token_is_refused(): void
    {
        $this->requestDeletion();

        $this->assertRefusedAsInvalid(str_repeat('a', 64));
        $this->assertStillExists($this->customer, 'klient@example.test');
    }

    public function test_link_stops_working_after_24_hours_and_a_new_one_can_be_asked_for(): void
    {
        $this->requestDeletion();
        $token = $this->mailedToken('klient@example.test');

        $this->travel(23)->hours();
        $this->get($this->confirmUrl($token))->assertRedirect($this->reviewUrl());
        $this->get($this->reviewUrl())->assertOk();

        $this->travel(2)->hours();
        $this->assertFalse($this->customer->fresh()->hasPendingDeletion());
        $this->assertRefusedAsInvalid($token);
        $this->assertStillExists($this->customer, 'klient@example.test');

        $this->get($this->securityUrl())
            ->assertViewHas('deletion', fn (array $deletion): bool => $deletion['state'] === 'available'
                && $deletion['expires_at'] === null);
    }

    public function test_another_customers_token_is_refused(): void
    {
        $this->requestDeletion();
        $token = $this->mailedToken('klient@example.test');

        $other = $this->createCustomer(['email' => 'inny@example.test']);
        $this->actingAs($other);

        $this->assertRefusedAsInvalid($token);
        $this->assertStillExists($this->customer, 'klient@example.test');
        $this->assertStillExists($other, 'inny@example.test');
    }

    public function test_link_works_once(): void
    {
        $this->requestDeletion();
        $token = $this->mailedToken('klient@example.test');
        $this->confirmThroughLink($token)->assertRedirect($this->host);

        $this->actingAs($this->customer->fresh());

        $this->assertRefusedAsInvalid($token);
        $this->assertSame(1, AuditLog::withoutGlobalScope('organization')->where('event', AuditLog::EVENT_ACCOUNT_ANONYMIZED)->count());
    }

    public function test_asking_again_sends_again_and_replaces_the_link(): void
    {
        $this->requestDeletion();
        $first = $this->mailedToken('klient@example.test');
        $this->requestDeletion();
        $second = $this->mailedToken('klient@example.test');

        $this->assertNotSame($first, $second);
        $this->assertCount(2, $this->sentTo('klient@example.test', TemplateKey::ACCOUNT_DELETION_REQUESTED));
        $this->assertRefusedAsInvalid($first);
        $this->get($this->confirmUrl($second))->assertRedirect($this->reviewUrl());
    }

    public function test_cancelled_request_cannot_be_confirmed(): void
    {
        $this->requestDeletion();
        $token = $this->mailedToken('klient@example.test');

        $this->post($this->host.'/moje-konto/usun-konto/anuluj')
            ->assertRedirect($this->securityUrl())
            ->assertSessionHas('success', __('account.deletion.cancelled'));

        $this->assertNull($this->customer->fresh()->deletion_requested_at);
        $this->assertRefusedAsInvalid($token);
    }

    public function test_suppressed_address_is_told_to_contact_the_company(): void
    {
        EmailSuppression::create(['email' => 'klient@example.test', 'reason' => 'bounced', 'suppressed_at' => now()]);
        $this->tenant->forceFill(['name' => 'Wypożyczalnia Profilowa'])->save();
        $contact = app(AccountDeletionService::class)->contactLine();

        $response = $this->requestDeletion()->assertRedirect($this->securityUrl());

        $this->assertNotSame('', $contact);
        $response->assertSessionHas('error', __('account.deletion.suppressed', [
            'contact' => app(AccountDeletionService::class)->contactLine(),
        ]));
        $this->assertNull($this->customer->fresh()->deletion_token);
    }

    public function test_request_that_cannot_be_mailed_leaves_nothing_behind(): void
    {
        $this->mockMailGateway();
        $this->mailDown = true;

        $this->requestDeletion()
            ->assertRedirect($this->securityUrl())
            ->assertSessionHas('error', __('account.deletion.send_failed'))
            ->assertSessionDoesntHaveErrors(errorBag: 'deleteAccount');

        $this->assertNull($this->customer->fresh()->deletion_requested_at);
        $this->assertNull($this->customer->fresh()->deletion_token);
    }

    public function test_failed_second_mail_keeps_the_first_link_valid(): void
    {
        $this->mockMailGateway();
        $this->requestDeletion();
        $token = $this->mailedToken('klient@example.test');
        $this->mailDown = true;

        $this->requestDeletion()->assertSessionHas('error', __('account.deletion.send_failed'));

        $this->assertTrue($this->customer->fresh()->deletionTokenMatches($token));
    }

    public function test_only_sent_mails_count_against_the_limit(): void
    {
        $this->mockMailGateway();
        $this->mailDown = true;

        foreach (range(1, 4) as $attempt) {
            $this->requestDeletion()->assertSessionHas('error', __('account.deletion.send_failed'));
        }

        $this->mailDown = false;

        foreach (range(1, 3) as $attempt) {
            $this->requestDeletion()->assertSessionHas('success');
        }

        $this->requestDeletion()->assertSessionHasErrorsIn('deleteAccount', ['password' => __('account.deletion.limit_reached')]);
        $this->assertCount(3, $this->sentTo('klient@example.test', TemplateKey::ACCOUNT_DELETION_REQUESTED));
    }

    public function test_final_message_that_cannot_be_sent_does_not_undo_the_deletion(): void
    {
        $this->requestDeletion();
        $token = $this->mailedToken('klient@example.test');
        EmailSuppression::create(['email' => 'klient@example.test', 'reason' => 'bounced', 'suppressed_at' => now()]);

        $this->confirmThroughLink($token)
            ->assertRedirect($this->host)
            ->assertSessionHas('success', __('account.deletion.deleted'));

        $this->assertGuest();
        $this->assertStringEndsWith('@deleted.local', $this->customer->fresh()->email);
    }

    public function test_failure_inside_the_transaction_changes_nothing(): void
    {
        UserAddress::create([
            'organization_id' => $this->tenant->id,
            'user_id' => $this->customer->id,
            'address' => 'ul. Testowa 1',
            'latitude' => 52.1,
            'longitude' => 21.0,
        ]);
        $this->requestDeletion();
        $token = $this->mailedToken('klient@example.test');
        $before = $this->customer->fresh()->getAttributes();

        AuditLog::creating(function (AuditLog $log): void {
            if ($log->event === AuditLog::EVENT_ACCOUNT_ANONYMIZED) {
                throw new \RuntimeException('boom');
            }
        });

        $this->confirmThroughLink($token)->assertServerError();

        $this->assertSame($before, $this->customer->fresh()->getAttributes());
        $this->assertDatabaseHas('user_addresses', ['user_id' => $this->customer->id]);
        $this->assertCount(1, $this->sentTo('klient@example.test', TemplateKey::ACCOUNT_DELETION_REQUESTED));
        $this->assertCount(0, $this->sentTo('klient@example.test', TemplateKey::ACCOUNT_DELETION_COMPLETED));
        $this->assertAuthenticatedAs($this->customer);
    }

    public function test_something_opened_after_the_request_blocks_the_confirmation(): void
    {
        $this->requestDeletion();
        $token = $this->mailedToken('klient@example.test');
        $this->createOrder($this->customer, ['status' => 'paid']);

        $this->get($this->confirmUrl($token))->assertRedirect($this->reviewUrl());
        $this->get($this->reviewUrl())
            ->assertOk()
            ->assertViewHas('deletion', fn (array $deletion): bool => $deletion['state'] === 'blocked');

        $this->post($this->reviewUrl())
            ->assertRedirect($this->securityUrl())
            ->assertSessionHas('error', __('account.deletion.blocked'));

        // The refused attempt took the token out of the session.
        $this->post($this->reviewUrl())->assertSessionHas('error', __('account.deletion.invalid_link'));
        $this->assertStillExists($this->customer, 'klient@example.test');
    }

    public function test_deletion_works_when_the_plain_placeholder_address_is_taken(): void
    {
        $this->createCustomer(['email' => "deleted_{$this->customer->id}@deleted.local"]);
        $token = $this->customer->requestAccountDeletion();

        $this->confirmThroughLink($token)->assertSessionHas('success', __('account.deletion.deleted'));

        $this->assertTrue($this->customer->fresh()->isAnonymized());
    }

    public function test_password_change_cancels_a_pending_deletion(): void
    {
        $token = $this->customer->requestAccountDeletion();

        $this->patch($this->host.'/moje-konto/haslo', [
            'current_password' => 'password',
            'password' => 'Nowe-Haslo-123!',
            'password_confirmation' => 'Nowe-Haslo-123!',
        ])->assertSessionHas('success');

        $this->assertNull($this->customer->fresh()->deletion_token);
        $this->assertRefusedAsInvalid($token);
    }

    public function test_password_reset_cancels_a_pending_deletion(): void
    {
        $this->customer->requestAccountDeletion();
        auth()->logout();

        $this->post($this->host.'/password/reset', [
            'token' => Password::broker()->createToken($this->customer),
            'email' => 'klient@example.test',
            'password' => 'Nowe-Haslo-123!',
            'password_confirmation' => 'Nowe-Haslo-123!',
        ])->assertSessionHasNoErrors();

        $this->assertNull($this->customer->fresh()->deletion_token);
    }

    public function test_password_setup_cancels_a_pending_deletion(): void
    {
        $this->customer->requestAccountDeletion();
        $token = $this->customer->initiatePasswordSetup();
        auth()->logout();

        $this->post($this->host.'/password/setup', [
            'token' => $token,
            'password' => 'Nowe-Haslo-123!',
            'password_confirmation' => 'Nowe-Haslo-123!',
        ])->assertSessionHasNoErrors();

        $this->assertNull($this->customer->fresh()->deletion_token);
    }

    public function test_completed_email_change_cancels_a_pending_deletion(): void
    {
        $emailToken = $this->customer->requestEmailChange('nowy@example.test');
        $this->customer->requestAccountDeletion();

        $this->get($this->host.'/moje-konto/email/potwierdz/'.$emailToken)->assertSessionHas('success');

        $this->assertSame('nowy@example.test', $this->customer->fresh()->email);
        $this->assertNull($this->customer->fresh()->deletion_token);
    }
}
