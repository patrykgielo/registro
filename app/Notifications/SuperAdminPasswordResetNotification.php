<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Channels\EmailServiceChannel;
use App\Enums\TemplateKey;
use App\Models\User;
use App\Services\Email\EmailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells the platform's owner that a super-admin password was changed through a reset link.
 *
 * Goes to the account and to the operator's address (see AppServiceProvider): whoever can read
 * the account's mailbox can also delete this message from it.
 *
 * Every value is computed in the request that did the reset; a worker knows neither the time of
 * the reset nor the sender's address. Not ShouldBeUnique: each reset is news of its own.
 */
class SuperAdminPasswordResetNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Keeps two resets in one day from being taken for the same message, and a retry for a new one. */
    public string $resetId;

    public function __construct(
        public int $accountId,
        public string $accountEmail,
        public string $resetAt,
        public string $ipAddress,
        public string $resetUrl,
        public string $language,
    ) {
        $this->resetId = (string) Str::uuid();
        $this->onQueue('emails');
    }

    public static function for(User $user, string $ipAddress, string $resetUrl): self
    {
        return new self(
            accountId: $user->id,
            accountEmail: $user->email,
            resetAt: now()->format('d.m.Y H:i'),
            ipAddress: $ipAddress,
            resetUrl: $resetUrl,
            language: $user->preferred_language ?? 'pl',
        );
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [EmailServiceChannel::class];
    }

    public function toEmailService(object $notifiable, EmailService $emailService): void
    {
        $recipient = $notifiable instanceof AnonymousNotifiable
            ? ($notifiable->routes[EmailServiceChannel::class] ?? null)
            : ($notifiable->email ?? null);

        if (! is_string($recipient) || $recipient === '') {
            return;
        }

        try {
            $emailService->sendFromTemplate(
                TemplateKey::SUPER_ADMIN_PASSWORD_RESET->value,
                $this->language,
                $recipient,
                [
                    'account_email' => $this->accountEmail,
                    'reset_at' => $this->resetAt,
                    'ip_address' => $this->ipAddress,
                    'reset_url' => $this->resetUrl,
                    'app_name' => config('app.name', 'Registro'),
                ],
                [
                    'user_id' => $this->accountId,
                    'notification' => 'SuperAdminPasswordResetNotification',
                    'reset_id' => $this->resetId,
                ]
            );
        } catch (Throwable $e) {
            Log::error('SuperAdminPasswordResetNotification failed', [
                'user_id' => $this->accountId,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
