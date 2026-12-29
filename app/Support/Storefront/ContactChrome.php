<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Models\Location;
use App\Models\Organization;
use App\Support\LocationContext;
use App\Support\Settings\SettingsManager;
use App\Support\TenantFeature;

/**
 * Which contact elements the storefront chrome prints, and with what: the bar above the header and the buttons on a
 * phone. Unlike ContactDetails (one complete source, for the card) the number is looked up on its own, so a missing
 * field in one place never takes it off the screen. Hours and address are always one branch's own.
 */
final readonly class ContactChrome
{
    private const MEMO = 'storefront.contact_chrome';

    /** Content and offer pages only: nothing may cover the cart, checkout, booking, account or sign-in. */
    private const DOCK_ROUTES = [
        'home',
        'page.show',
        'post.category',
        'post.show',
        'promotion.show',
        'portfolio.category',
        'portfolio.show',
        'services.index',
        'service.show',
        'rental.index',
        'rental.category',
        'rental.product',
        'rental.product.uncategorised',
    ];

    /** @param list<ChromeBranch> $branches */
    public function __construct(
        /** First number that can be dialled: selected branch, primary branch, company. */
        public ?string $phone = null,
        public ?string $phoneHref = null,
        public array $branches = [],
        /** The one the bar's button shows: the selected branch, else the primary one. */
        public ?ChromeBranch $branch = null,
        /** Several branches: the list and "choose this branch" are shown. */
        public bool $switcher = false,
        /** Only for a company without branches. */
        public ?string $companyAddress = null,
        public bool $showBar = false,
        public bool $showBarOnPhone = false,
        public bool $showSwitcherInHeader = false,
        public bool $canCall = false,
        public bool $canAsk = false,
        public bool $showDock = false,
    ) {}

    public static function current(): self
    {
        $organization = TenantFeature::currentTenant();

        if ($organization === null) {
            return new self;
        }

        $attributes = request()->attributes;
        $memo = $attributes->get(self::MEMO, []);

        if (! isset($memo[$organization->id])) {
            $memo[$organization->id] = self::resolve($organization);
            $attributes->set(self::MEMO, $memo);
        }

        return $memo[$organization->id];
    }

    /**
     * Whether the bar has anything to print. A phone screen has room for the button only.
     *
     * @return array{computer: bool, phone: bool}
     */
    public static function barContent(?string $phone, ?string $companyAddress, bool $button): array
    {
        return [
            'computer' => $button || $phone !== null || $companyAddress !== null,
            'phone' => $button,
        ];
    }

    private static function resolve(Organization $organization): self
    {
        $settings = app(SettingsManager::class);
        $locations = app(LocationContext::class);

        $active = $locations->activeLocations();
        $switcher = $locations->selectionRequired();
        $selected = $locations->selected();
        $primary = $active->firstWhere('primary_slot', 1);
        $company = ContactDetails::companyValues($organization);

        $branches = $active
            ->map(fn (Location $location): ChromeBranch => self::branch($location, $selected, $primary, $company['phone'], $switcher))
            ->values()
            ->all();

        $shown = $selected ?? $primary;
        $branch = $shown === null ? null : collect($branches)->firstWhere('id', $shown->id);

        [$phone, $phoneHref] = self::phone([$selected?->phone, $primary?->phone, $company['phone']]);

        $companyAddress = $branches === [] ? $company['address'] : null;

        $content = self::barContent($phone, $companyAddress, $switcher || ($branch?->hasPanel ?? false));
        $showBar = $settings->isContactBarEnabled() && $content['computer'];

        $canCall = $phoneHref !== null;
        $canAsk = $organization->receivesInquiries();

        return new self(
            phone: $phone,
            phoneHref: $phoneHref,
            branches: $branches,
            branch: $branch,
            switcher: $switcher,
            companyAddress: $companyAddress,
            showBar: $showBar,
            showBarOnPhone: $showBar && $content['phone'],
            showSwitcherInHeader: $switcher && ! $showBar,
            canCall: $canCall,
            canAsk: $canAsk,
            showDock: ($canCall || $canAsk)
                && in_array(request()->route()?->getName(), self::DOCK_ROUTES, true)
                && $settings->isContactDockEnabled(),
        );
    }

    private static function branch(Location $location, ?Location $selected, ?Location $primary, ?string $companyPhone, bool $switcher): ChromeBranch
    {
        [$phone, $phoneHref] = self::phone([$location->phone, $primary?->phone, $companyPhone]);
        $hours = BranchHours::for($location);
        $address = $location->formattedAddress() ?: null;
        $lines = array_values(array_filter([
            trim($location->street.' '.$location->building),
            trim($location->postal_code.' '.$location->city),
        ], fn (string $line): bool => $line !== ''));

        return new ChromeBranch(
            id: (int) $location->id,
            name: (string) CategoryBlockData::text($location->name),
            selected: $selected?->id === $location->id,
            address: $address,
            routeUrl: $address === null ? null : 'https://www.google.com/maps/dir/?api=1&destination='.rawurlencode($address),
            phone: $phone,
            phoneHref: $phoneHref,
            hours: $hours,
            hasPanel: $switcher || $address !== null || $hours->week !== [] || $hours->state !== null
                || $hours->soon !== [] || $hours->note !== null,
            addressLines: $lines,
        );
    }

    /**
     * @param  array<int, mixed>  $sources  in order of preference
     * @return array{?string, ?string} the number as written and its tel: link
     */
    private static function phone(array $sources): array
    {
        foreach ($sources as $source) {
            $number = CategoryBlockData::text($source);
            $href = ContactDetails::dialHref($number);

            if ($href !== null) {
                return [$number, $href];
            }
        }

        return [null, null];
    }
}
