<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Organization;

/**
 * What this tenant calls the things it sells: "produkt" (a rental business), "usługa" (a time-slot
 * business) or "oferta" (a mixed one) - offer phase 3.
 *
 * ONE source, derived from `organizations.booking_type`: the panel (ServiceResource), the CMS
 * content-type picker (ContentGridResolver), the order-item column and the storefront "browse" links
 * all read it, so they cannot disagree. `Organization::term()` / `Industry::terminology()` (keyed by
 * industry, unused by any screen) are deliberately NOT consulted - two sources would contradict.
 *
 * Texts live in `lang/{pl,en}/terminology.php`, one nested array per text with a `product` / `service` /
 * `offer` entry. The `match` arms below spell every key out literally on purpose:
 * TranslationKeyCoverageTest cannot verify a key assembled from a variable, and such a key would let
 * a missing variant ship unnoticed.
 *
 * No tenant (Platform panel, console) is the `service` variant - exactly what the panel showed before.
 */
final class Terminology
{
    public const PRODUCT = 'product';

    public const SERVICE = 'service';

    public const OFFER = 'offer';

    private function __construct(private readonly string $variant) {}

    public static function forOrganization(?Organization $organization): self
    {
        return self::forBookingType($organization?->booking_type);
    }

    public static function forBookingType(?string $bookingType): self
    {
        return new self(match ($bookingType) {
            'item_rental' => self::PRODUCT,
            'both' => self::OFFER,
            default => self::SERVICE,
        });
    }

    public static function forCurrentTenant(): self
    {
        return self::forOrganization(TenantFeature::currentTenant());
    }

    /** `product` | `service` | `offer` */
    public function variant(): string
    {
        return $this->variant;
    }

    /** Admin panel, one record: "Produkt" / "Usługa" / "Pozycja oferty". */
    public function panelSingular(): string
    {
        return match ($this->variant) {
            self::PRODUCT => __('terminology.panel.singular.product'),
            self::OFFER => __('terminology.panel.singular.offer'),
            default => __('terminology.panel.singular.service'),
        };
    }

    /** Admin panel, the list and its navigation entry: "Produkty" / "Usługi" / "Oferta". */
    public function panelPlural(): string
    {
        return match ($this->variant) {
            self::PRODUCT => __('terminology.panel.plural.product'),
            self::OFFER => __('terminology.panel.plural.offer'),
            default => __('terminology.panel.plural.service'),
        };
    }

    /** CMS content-type picker: "Produkty" / "Usługi" / "Produkty i usługi". */
    public function cmsPlural(): string
    {
        return match ($this->variant) {
            self::PRODUCT => __('terminology.cms.plural.product'),
            self::OFFER => __('terminology.cms.plural.offer'),
            default => __('terminology.cms.plural.service'),
        };
    }

    /** Column header of an order's lines: "Produkt" / "Usługa" / "Pozycja". */
    public function orderItem(): string
    {
        return match ($this->variant) {
            self::PRODUCT => __('terminology.order_item.product'),
            self::OFFER => __('terminology.order_item.offer'),
            default => __('terminology.order_item.service'),
        };
    }

    /** Storefront "browse" button: "Przeglądaj produkty" / "Przeglądaj usługi" / "Przeglądaj ofertę". */
    public function browseLabel(): string
    {
        return match ($this->variant) {
            self::PRODUCT => __('terminology.browse.product'),
            self::OFFER => __('terminology.browse.offer'),
            default => __('terminology.browse.service'),
        };
    }

    /** Empty-cart sentence that points at the catalogue. */
    public function cartEmptyText(): string
    {
        return match ($this->variant) {
            self::PRODUCT => __('terminology.cart_empty.product'),
            self::OFFER => __('terminology.cart_empty.offer'),
            default => __('terminology.cart_empty.service'),
        };
    }

    /**
     * Where "browse the offer" leads (D10): a rental business has its own catalogue; for services and
     * for a mixed business `/uslugi` is the listing that shows everything it sells.
     */
    public function catalogueRoute(): string
    {
        return $this->variant === self::PRODUCT ? 'rental.index' : 'services.index';
    }

    public function catalogueUrl(): string
    {
        return route($this->catalogueRoute());
    }

    /** Admin panel navigation group of the catalogue resource (a rental business keeps it under "Wypożyczenia"). */
    public function navigationGroup(): string
    {
        return $this->variant === self::PRODUCT ? 'rentals' : 'content';
    }

    public function navigationSort(): int
    {
        return $this->variant === self::PRODUCT ? 2 : 1;
    }
}
