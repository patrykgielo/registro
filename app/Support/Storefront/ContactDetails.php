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
     * @param  array<int, array{label: string, hours: string, short: string, closed: bool}>  $hours
     * @param  list<array{date: string, reason: ?string, hours: string, closed: bool}>  $upcoming  the branch's next
     *                                                                                             date exceptions
     */
    public function __construct(
        public ?string $branchName,
        public ?string $address,
        public ?string $phone,
        public ?string $phoneHref,
        public ?string $email,
        public array $hours,
        /** The branch's state now ("Open until 17:00"); null for company data and when the hours are unclear. */
        public ?string $today = null,
        /** The branch's note about its hours. */
        public ?string $note = null,
        public array $upcoming = [],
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

    /** "mailto:..." with all but "@" encoded: "?" or "&" in an address must not add a subject or a hidden copy. */
    public static function mailHref(?string $email): ?string
    {
        return filled($email) ? 'mailto:'.str_replace('%40', '@', rawurlencode($email)) : null;
    }

    /** "tel:..." for the first number of a field, or null when it has none. */
    public static function dialHref(?string $phone): ?string
    {
        $number = self::dialledNumber((string) CategoryBlockData::text($phone));

        return preg_match('/\d/', $number) === 1 ? 'tel:'.$number : null;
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

        $hours = BranchHours::for($branch);

        return self::make(
            branchName: CategoryBlockData::text($branch->name),
            address: $branch->formattedAddress(),
            phone: $branch->phone,
            email: $branch->email,
            hours: $hours->grouped,
            today: $hours->state,
            note: $hours->note,
            upcoming: $hours->upcoming,
        );
    }

    private static function fromCompany(Organization $organization): ?self
    {
        $company = self::companyValues($organization);

        return self::make(
            branchName: null,
            address: (string) $company['address'],
            phone: $company['phone'],
            email: $company['email'],
            hours: [],
        );
    }

    /**
     * The company data from the settings, unfiltered.
     *
     * @return array{phone: ?string, email: ?string, address: ?string}
     */
    public static function companyValues(Organization $organization): array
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
        $address = implode(', ', array_filter([$read('address_line'), $locality]));

        return [
            'phone' => $read('phone'),
            'email' => $read('email'),
            'address' => $address === '' ? null : $address,
        ];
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
     * @param  array<int, array{label: string, hours: string, short: string, closed: bool}>  $hours
     * @param  list<array{date: string, reason: ?string, hours: string, closed: bool}>  $upcoming
     */
    private static function make(?string $branchName, string $address, mixed $phone, mixed $email, array $hours, ?string $today = null, ?string $note = null, array $upcoming = []): ?self
    {
        $phone = CategoryBlockData::text($phone);
        $phoneHref = self::dialHref($phone);

        if ($phoneHref === null) {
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
            phoneHref: $phoneHref,
            email: $email,
            hours: $hours,
            today: $today,
            note: $note,
            upcoming: $upcoming,
        );
    }
}
