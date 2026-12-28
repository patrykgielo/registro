<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Models\Location;
use App\Models\Organization;
use App\Support\Inquiries\InquiryRecipient;
use App\Support\LocationContext;
use App\Support\Settings\SettingsManager;
use App\Support\TenantFeature;

/**
 * How a customer can reach the company right now. Always one complete source, never a mix: the selected branch,
 * else the active primary branch, else the company data from the settings. A source with neither a phone nor an
 * e-mail address is passed over.
 */
final readonly class ContactDetails
{
    /** Request attribute: the answer per company, so several callers on one page cost one resolution. */
    private const MEMO = 'storefront.contact_details';

    /**
     * @param  array<int, array{label: string, hours: string}>  $hours
     */
    public function __construct(
        public ?string $branchName,
        public ?string $address,
        public ?string $phone,
        public ?string $phoneHref,
        public ?string $email,
        public array $hours,
    ) {}

    /** Null when no source has a phone or an e-mail address. */
    public static function current(): ?self
    {
        $organization = TenantFeature::currentTenant();

        if ($organization === null) {
            return null;
        }

        $attributes = request()->attributes;
        $memo = $attributes->get(self::MEMO, []);

        if (! array_key_exists($organization->id, $memo)) {
            $memo[$organization->id] = self::resolve($organization);
            $attributes->set(self::MEMO, $memo);
        }

        return $memo[$organization->id];
    }

    private static function resolve(Organization $organization): ?self
    {
        $locations = app(LocationContext::class);

        return self::fromBranch($locations->selected())
            ?? self::fromBranch($locations->activeLocations()->firstWhere('primary_slot', 1))
            ?? self::fromCompany($organization);
    }

    private static function fromBranch(?Location $branch): ?self
    {
        if ($branch === null) {
            return null;
        }

        $hours = [];

        foreach ((array) $branch->opening_hours as $row) {
            $label = CategoryBlockData::text($row['label'] ?? null);
            $time = CategoryBlockData::text($row['hours'] ?? null);

            if ($label !== null || $time !== null) {
                $hours[] = ['label' => (string) $label, 'hours' => (string) $time];
            }
        }

        return self::make(
            branchName: CategoryBlockData::text($branch->name),
            address: $branch->formattedAddress(),
            phone: $branch->phone,
            email: $branch->email,
            hours: $hours,
        );
    }

    private static function fromCompany(Organization $organization): ?self
    {
        $settings = app(SettingsManager::class);

        $read = function (string $key) use ($settings, $organization): ?string {
            // Same rule as InquiryRecipient: on a shared stack a global row is the platform's, not this company's.
            $value = filled(config('app.tenant_slug'))
                ? $settings->getForOrganization("contact.{$key}", $organization)
                : $settings->getOwnForOrganization("contact.{$key}", $organization);

            return CategoryBlockData::text($value);
        };

        $locality = trim($read('postal_code').' '.$read('city'));

        return self::make(
            branchName: null,
            address: implode(', ', array_filter([$read('address_line'), $locality])),
            phone: $read('phone'),
            email: $read('email'),
            hours: [],
        );
    }

    /**
     * The first number of a field. "22/123 45 67" is one number and "500 100 200 / 600 100 200" two, so parts
     * are joined until there are digits enough for a whole number. An extension always ends it.
     */
    private static function dialledNumber(string $field): string
    {
        [$withoutExtension] = preg_split('~(?<!\p{L})(?:wew|ext)~iu', $field) ?: [''];
        $number = '';

        foreach (preg_split('~[/,;]|(?<!\p{L})lub(?!\p{L})~iu', $withoutExtension) ?: [] as $part) {
            $number .= preg_replace('/[^\d+]/', '', $part);

            if (preg_match_all('/\d/', $number) >= 7) {
                break;
            }
        }

        return $number;
    }

    /**
     * @param  array<int, array{label: string, hours: string}>  $hours
     */
    private static function make(?string $branchName, string $address, mixed $phone, mixed $email, array $hours): ?self
    {
        $phone = CategoryBlockData::text($phone);
        $digits = self::dialledNumber((string) $phone);

        if (preg_match('/\d/', $digits) !== 1) {
            $phone = null;
        }

        $email = CategoryBlockData::text($email);

        if ($email !== null && ! InquiryRecipient::isRealAddress($email)) {
            $email = null;
        }

        if ($phone === null && $email === null) {
            return null;
        }

        return new self(
            branchName: $branchName,
            address: $address === '' ? null : $address,
            phone: $phone,
            phoneHref: $phone === null ? null : 'tel:'.$digits,
            email: $email,
            hours: $hours,
        );
    }
}
