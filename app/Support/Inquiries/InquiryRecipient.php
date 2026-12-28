<?php

declare(strict_types=1);

namespace App\Support\Inquiries;

use App\Models\Organization;
use App\Support\Settings\SettingsManager;

/**
 * Where a company's inquiry notices go: its own inquiry address, else the e-mail sender address.
 * A "noreply" sender or a built-in placeholder counts as no address at all.
 */
final class InquiryRecipient
{
    public function __construct(private readonly SettingsManager $settings) {}

    public function for(Organization $organization): ?string
    {
        $candidates = [
            // The company's own row only: a shared one would be someone else's inbox.
            $this->settings->getOwnForOrganization('checkout.inquiry_email', $organization),
            // On a shared stack the global row is the platform's address, not this company's. A
            // dedicated stack has one company, so there the global row is its own.
            filled(config('app.tenant_slug'))
                ? $this->settings->getForOrganization('email.from_address', $organization)
                : $this->settings->getOwnForOrganization('email.from_address', $organization),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && self::isRealAddress(trim($candidate))) {
                return trim($candidate);
            }
        }

        return null;
    }

    /** False for a "noreply" address or a built-in placeholder: nobody reads those. */
    public static function isRealAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        $address = mb_strtolower($address);
        [$local] = explode('@', $address, 2);

        return preg_match('/^(no|do[-_.]?not)[-_.]?reply$/', $local) !== 1
            && $address !== 'hello@example.com';
    }
}
