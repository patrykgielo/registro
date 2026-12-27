<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Models\Organization;
use App\Support\Terminology;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Offer phase 3, 3.1: ONE vocabulary per tenant type, from `organizations.booking_type`, in both
 * languages. Every text has all three variants (a missing one would render the raw key).
 */
class TerminologyTest extends TestCase
{
    /** @return array<string, array{0: ?string, 1: string}> */
    public static function variants(): array
    {
        return [
            'rental business' => ['item_rental', Terminology::PRODUCT],
            'time-slot business' => ['time_slot', Terminology::SERVICE],
            'mixed business' => ['both', Terminology::OFFER],
            'unknown type falls back to service' => ['whatever', Terminology::SERVICE],
            'no type falls back to service' => [null, Terminology::SERVICE],
        ];
    }

    #[DataProvider('variants')]
    public function test_the_variant_follows_the_booking_type(?string $bookingType, string $expected): void
    {
        $this->assertSame($expected, Terminology::forBookingType($bookingType)->variant());
        $this->assertSame($expected, Terminology::forOrganization((new Organization)->forceFill(['booking_type' => $bookingType]))->variant());
    }

    public function test_no_organization_is_the_service_variant(): void
    {
        $this->assertSame(Terminology::SERVICE, Terminology::forOrganization(null)->variant());
        $this->assertSame(Terminology::SERVICE, Terminology::forCurrentTenant()->variant(), 'no tenant resolved in a unit test');
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    public static function polishTexts(): array
    {
        return [
            'item_rental' => ['item_rental', [
                'panelSingular' => 'Produkt', 'panelPlural' => 'Produkty', 'cmsPlural' => 'Produkty', 'orderItem' => 'Produkt',
                'browseLabel' => 'Przeglądaj produkty',
            ]],
            'time_slot' => ['time_slot', [
                'panelSingular' => 'Usługa', 'panelPlural' => 'Usługi', 'cmsPlural' => 'Usługi', 'orderItem' => 'Usługa',
                'browseLabel' => 'Przeglądaj usługi',
            ]],
            'both' => ['both', [
                'panelSingular' => 'Pozycja oferty', 'panelPlural' => 'Oferta', 'cmsPlural' => 'Produkty i usługi', 'orderItem' => 'Pozycja',
                'browseLabel' => 'Przeglądaj ofertę',
            ]],
        ];
    }

    /** @param array<string, string> $expected */
    #[DataProvider('polishTexts')]
    public function test_polish_texts_per_variant(string $bookingType, array $expected): void
    {
        app()->setLocale('pl');
        $terminology = Terminology::forBookingType($bookingType);

        foreach ($expected as $method => $text) {
            $this->assertSame($text, $terminology->{$method}(), "{$bookingType}::{$method}");
        }
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    public static function englishTexts(): array
    {
        return [
            'item_rental' => ['item_rental', [
                'panelSingular' => 'Product', 'panelPlural' => 'Products', 'cmsPlural' => 'Products', 'orderItem' => 'Product',
                'browseLabel' => 'Browse products',
            ]],
            'time_slot' => ['time_slot', [
                'panelSingular' => 'Service', 'panelPlural' => 'Services', 'cmsPlural' => 'Services', 'orderItem' => 'Service',
                'browseLabel' => 'Browse services',
            ]],
            'both' => ['both', [
                'panelSingular' => 'Offer item', 'panelPlural' => 'Offer', 'cmsPlural' => 'Products and services', 'orderItem' => 'Item',
                'browseLabel' => 'Browse our offer',
            ]],
        ];
    }

    /** @param array<string, string> $expected */
    #[DataProvider('englishTexts')]
    public function test_english_texts_per_variant(string $bookingType, array $expected): void
    {
        app()->setLocale('en');
        $terminology = Terminology::forBookingType($bookingType);

        foreach ($expected as $method => $text) {
            $this->assertSame($text, $terminology->{$method}(), "{$bookingType}::{$method}");
        }
    }

    public function test_the_empty_cart_sentence_has_a_variant_in_both_languages(): void
    {
        foreach (['pl', 'en'] as $locale) {
            app()->setLocale($locale);
            $texts = array_map(fn (string $type) => Terminology::forBookingType($type)->cartEmptyText(), ['item_rental', 'time_slot', 'both']);

            $this->assertCount(3, array_unique($texts), "{$locale}: three different sentences");
            foreach ($texts as $text) {
                $this->assertStringNotContainsString('terminology.', $text, "{$locale}: a raw key leaked");
            }
        }
    }

    public function test_the_catalogue_link_follows_the_variant(): void
    {
        $this->assertSame('rental.index', Terminology::forBookingType('item_rental')->catalogueRoute());
        $this->assertSame('services.index', Terminology::forBookingType('time_slot')->catalogueRoute());
        $this->assertSame('services.index', Terminology::forBookingType('both')->catalogueRoute(), '/uslugi lists both kinds');
        $this->assertSame(route('rental.index'), Terminology::forBookingType('item_rental')->catalogueUrl());
    }

    public function test_navigation_placement_keeps_todays_behaviour_for_rental_and_time_slot(): void
    {
        $this->assertSame(['rentals', 2], [Terminology::forBookingType('item_rental')->navigationGroup(), Terminology::forBookingType('item_rental')->navigationSort()]);
        $this->assertSame(['content', 1], [Terminology::forBookingType('time_slot')->navigationGroup(), Terminology::forBookingType('time_slot')->navigationSort()]);
        $this->assertSame(['content', 1], [Terminology::forBookingType('both')->navigationGroup(), Terminology::forBookingType('both')->navigationSort()]);
    }
}
