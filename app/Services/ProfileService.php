<?php

namespace App\Services;

use App\Enums\TemplateKey;
use App\Models\User;
use App\Services\Email\EmailService;
use App\Support\Settings\SettingsManager;
use App\Support\TenantFeature;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class ProfileService
{
    public function __construct(
        protected EmailService $emailService,
        protected SettingsManager $settings
    ) {}

    /**
     * Update user's personal information (name, phone, address, legal fields).
     */
    public function updatePersonalInfo(User $user, array $data): User
    {
        $user->update([
            'first_name' => $data['first_name'] ?? $user->first_name,
            'last_name' => $data['last_name'] ?? $user->last_name,
            'phone_e164' => $data['phone_e164'] ?? $user->phone_e164,
            // Billing address
            'billing_street' => $data['billing_street'] ?? $user->billing_street,
            'billing_building_number' => $data['billing_building_number'] ?? $user->billing_building_number,
            'billing_apartment_number' => $data['billing_apartment_number'] ?? $user->billing_apartment_number,
            'billing_postal_code' => $data['billing_postal_code'] ?? $user->billing_postal_code,
            'billing_city' => $data['billing_city'] ?? $user->billing_city,
            'nip' => $data['nip'] ?? $user->nip,
            'company_name' => $data['company_name'] ?? $user->company_name,
            // Rental / legal profile fields
            'customer_type' => $data['customer_type'] ?? $user->customer_type,
            'pesel' => $data['pesel'] ?? $user->pesel,
            'regon' => $data['regon'] ?? $user->regon,
            'krs' => $data['krs'] ?? $user->krs,
        ]);

        return $user->fresh();
    }

    /**
     * Request email change - sends verification to NEW email.
     *
     * @return string Token for verification
     *
     * @throws ValidationException If email is already in use
     */
    public function requestEmailChange(User $user, string $newEmail): string
    {
        // Check if email is already in use
        $exists = User::where('email', $newEmail)
            ->where('id', '!=', $user->id)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'email' => [__('Ten adres email jest już używany.')],
            ])->errorBag('changeEmail')->redirectTo(route('profile.security'));
        }

        // Kept so that a failed send does not take an earlier, still valid request with it.
        $previous = $user->only(['pending_email', 'pending_email_token', 'pending_email_expires_at']);

        // Generate token and store pending email
        $token = $user->requestEmailChange($newEmail);

        // Send verification email to NEW email
        try {
            $this->sendEmailChangeMessage($user, TemplateKey::EMAIL_CHANGE_VERIFICATION, $newEmail, $token, [
                // This message goes to whatever address was typed, so the name must not be
                // able to carry a link or a phone number there.
                'customer_name' => $this->nameSafeForUnverifiedAddress($user),
                'verification_url' => route('profile.email.confirm', ['token' => $token]),
                'expires_in' => trans_choice('account.email_change.hours', 24, ['count' => 24], $user->preferred_language),
            ]);
        } catch (\Exception $e) {
            report($e);
            $user->forceFill($previous)->save();

            throw ValidationException::withMessages([
                'email' => [__('account.email_change.send_failed')],
            ])->errorBag('changeEmail')->redirectTo(route('profile.security'));
        }

        // Notice to the OLD address. A failure must not undo a change the customer can still
        // confirm - an old address that no longer receives mail is a reason to change it.
        try {
            $this->sendEmailChangeMessage($user, TemplateKey::EMAIL_CHANGE_REQUESTED, $user->email, $token, [
                'new_email' => $this->maskEmail($newEmail),
                'cancel_url' => route('profile.security').'#zmiana-email',
            ]);
        } catch (\Exception $e) {
            report($e);
        }

        return $token;
    }

    /**
     * Confirm email change with token.
     */
    public function confirmEmailChange(User $user, string $token): bool
    {
        $oldEmail = $user->email;
        $newEmail = $user->pending_email;

        $success = $user->confirmEmailChange($token);

        if ($success) {
            // Send confirmation to old email. The address is already changed at this point.
            try {
                $this->sendEmailChangeMessage($user, TemplateKey::EMAIL_CHANGE_COMPLETED, $oldEmail, $token, [
                    'new_email' => $this->maskEmail($newEmail),
                ]);
            } catch (\Exception $e) {
                report($e);
            }
        }

        return $success;
    }

    /**
     * Letters, marks, spaces, apostrophe and hyphen only, at most 60 characters.
     */
    private function nameSafeForUnverifiedAddress(User $user): string
    {
        $name = (string) preg_replace('/[^\p{L}\p{M} \'’-]+/u', ' ', $user->name);
        $name = trim(mb_substr(trim((string) preg_replace('/ {2,}/', ' ', $name)), 0, 60));

        // Nothing readable left (no letter at all): greet without a name.
        return preg_match('/\p{L}/u', $name) === 1
            ? $name
            : __('account.email_change.fallback_name', [], $user->preferred_language);
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function sendEmailChangeMessage(User $user, TemplateKey $template, string $recipient, string $token, array $variables): void
    {
        $organization = TenantFeature::currentTenant();

        $this->emailService->sendFromTemplate(
            $template->value,
            $user->preferred_language,
            $recipient,
            $variables + [
                'customer_name' => $user->name,
                'app_name' => $this->settings->brandName(),
            ],
            [
                'user_id' => $user->id,
                // Part of the idempotency key: without it a second request for the same
                // recipient counts as a duplicate and nothing is sent. Not the token itself.
                'request' => substr(hash('sha256', $token), 0, 16),
            ],
            organization: $organization
        );
    }

    /**
     * Change user's password.
     *
     * @throws ValidationException If current password is wrong
     */
    public function changePassword(User $user, string $currentPassword, string $newPassword): bool
    {
        if (! Hash::check($currentPassword, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => [__('Obecne hasło jest nieprawidłowe.')],
            ])->errorBag('changePassword')->redirectTo(route('profile.security'));
        }

        $user->update([
            'password' => $newPassword, // Will be hashed by cast
        ]);
        $user->revokeAfterPasswordChange();

        return true;
    }

    /**
     * Update communication preferences (consent toggles).
     */
    public function updateCommunicationPreferences(User $user, array $preferences, ?string $ip = null): User
    {
        // SMS general consent
        if (isset($preferences['sms_consent'])) {
            if ($preferences['sms_consent']) {
                $user->grantSmsConsent($ip);
            } else {
                $user->revokeSmsConsent('manual');
            }
        }

        return $user->fresh();
    }

    /**
     * Request account deletion - sends confirmation email.
     */
    public function requestAccountDeletion(User $user): string
    {
        $token = $user->requestAccountDeletion();

        // Calculate deletion date (7 days grace period)
        $deletionDate = now()->addDays(7)->format('d.m.Y');

        $this->emailService->send(
            to: $user->email,
            templateKey: TemplateKey::ACCOUNT_DELETION_REQUESTED->value,
            variables: [
                'customer_name' => $user->name,
                'deletion_date' => $deletionDate,
                'cancel_url' => route('profile.delete.cancel'),
                'confirm_url' => route('profile.delete.confirm', ['token' => $token]),
            ],
            metadata: [
                'user_id' => $user->id,
                'type' => 'account_deletion',
            ],
            language: $user->preferred_language
        );

        return $token;
    }

    /**
     * Confirm account deletion with token.
     */
    public function confirmAccountDeletion(User $user, string $token): bool
    {
        $email = $user->email;
        $name = $user->name;
        $language = $user->preferred_language;

        $success = $user->confirmAccountDeletion($token);

        if ($success) {
            // Send final confirmation (before anonymization happens)
            $this->emailService->send(
                to: $email,
                templateKey: TemplateKey::ACCOUNT_DELETION_COMPLETED->value,
                variables: [
                    'customer_name' => $name,
                ],
                metadata: [
                    'type' => 'account_deletion_completed',
                ],
                language: $language
            );
        }

        return $success;
    }

    /**
     * Mask email for privacy (show first 2 chars + domain).
     */
    protected function maskEmail(string $email): string
    {
        $parts = explode('@', $email);
        if (count($parts) !== 2) {
            return '***@***.***';
        }

        $local = $parts[0];
        $domain = $parts[1];

        $maskedLocal = substr($local, 0, 2).str_repeat('*', max(3, strlen($local) - 2));

        return $maskedLocal.'@'.$domain;
    }
}
