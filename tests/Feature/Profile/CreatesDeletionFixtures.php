<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Enums\TemplateKey;
use App\Models\EmailSend;
use App\Models\Order;
use App\Models\User;
use App\Services\Email\EmailGatewayInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Testing\TestResponse;

trait CreatesDeletionFixtures
{
    use CreatesProfileTenants;

    private bool $mailDown = false;

    /** Call before the first request: EmailService and the controller keep what they got. */
    private function mockMailGateway(): void
    {
        $this->mock(EmailGatewayInterface::class)->shouldReceive('send')->andReturnUsing(function (): bool {
            throw_if($this->mailDown, \Exception::class, 'smtp down');

            return true;
        });
    }

    private function requestDeletion(): TestResponse
    {
        return $this->post($this->host.'/moje-konto/usun-konto', [
            'password' => 'password',
            'confirmation' => '1',
        ]);
    }

    private function confirmUrl(string $token): string
    {
        return $this->host.'/moje-konto/usun-konto/potwierdz/'.$token;
    }

    private function reviewUrl(): string
    {
        return $this->host.'/moje-konto/usun-konto/potwierdz';
    }

    private function confirmThroughLink(string $token): TestResponse
    {
        $this->get($this->confirmUrl($token))->assertRedirect($this->reviewUrl());

        return $this->post($this->reviewUrl());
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

    private function mailedToken(string $recipient): string
    {
        $body = $this->sentTo($recipient, TemplateKey::ACCOUNT_DELETION_REQUESTED)->last()->body_html;
        preg_match('#/moje-konto/usun-konto/potwierdz/([A-Za-z0-9]{64})#', $body, $matches);

        return $matches[1];
    }

    private function createOrder(User $user, array $attributes = []): Order
    {
        return Order::factory()->create($attributes + [
            'organization_id' => $this->tenant->id,
            'user_id' => $user->id,
            'status' => 'completed',
        ]);
    }

    private function assertStillExists(User $user, string $email): void
    {
        $this->assertSame($email, $user->fresh()->email);
    }
}
