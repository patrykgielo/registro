<?php

declare(strict_types=1);

namespace App\Support\Inquiries;

use App\Models\Organization;
use App\Support\Settings\SettingsManager;

/** How long a company keeps a closed inquiry. */
final class InquiryRetention
{
    public const SETTING = 'checkout.inquiry_retention_months';

    public function __construct(private readonly SettingsManager $settings) {}

    public function monthsFor(Organization $organization): int
    {
        $own = $this->settings->getOwnForOrganization(self::SETTING, $organization);

        if (! is_numeric($own)) {
            return (int) config('retention.inquiry_months');
        }

        return max(
            (int) config('retention.inquiry_months_min'),
            min((int) config('retention.inquiry_months_max'), (int) $own)
        );
    }
}
