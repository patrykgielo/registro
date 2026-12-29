<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Models\CartItem;
use App\Models\OrderItem;

/**
 * How the unit price of a cart or order line is worded.
 *
 * `unit_price` is the price of one DAY or of one WEEK; only `price_snapshot['unit']` tells which
 * (RentalAvailabilityService::calculatePricing()). A line without it is a daily one. Nothing here
 * reads the product's current rates: a line is described by what was stored with it.
 */
final class RentalLinePrice
{
    private const DAILY = 'daily';

    private const WEEKLY = 'weekly';

    /** "245,00 zł/tydzień". Safe on an order line, also after an approved extension. */
    public static function rate(CartItem|OrderItem $item): string
    {
        return self::money((float) $item->unit_price, self::unit($item));
    }

    /**
     * "245,00 zł/tydzień × 1 tydzień + 55,00 zł/dzień × 2 dni"; above one piece the whole sum is multiplied:
     * "(… + …) × 3 szt.". Cart lines only: an approved extension changes rental_days and total_price of an
     * order line but not unit_price, so they no longer multiply.
     */
    public static function breakdown(CartItem $item): string
    {
        $parts = self::parts($item);
        $sum = implode(' + ', array_map(
            fn (array $part): string => self::money($part['amount'], $part['unit'])
                .($part['count'] === null ? '' : ' × '.self::duration($part['unit'], $part['count'])),
            $parts,
        ));
        $pieces = self::pieces($item, $parts);

        if ($pieces === null) {
            return $sum;
        }

        return (count($parts) > 1 ? "({$sum})" : $sum)." × {$pieces}\u{00A0}".__('common.pcs');
    }

    /** The breakdown as a sentence: screen readers read "×" and "/" badly or not at all. */
    public static function spokenBreakdown(CartItem $item): string
    {
        $parts = self::parts($item);
        $sum = implode(__('rentals.line_price.plus'), array_map(function (array $part): string {
            $replace = ['amount' => self::amount($part['amount']), 'currency' => __('common.currency')];
            $rate = $part['unit'] === self::WEEKLY
                ? __('rentals.line_price.per_week', $replace)
                : __('rentals.line_price.per_day', $replace);

            return $part['count'] === null
                ? $rate
                : __('rentals.line_price.times', ['rate' => $rate, 'duration' => self::duration($part['unit'], $part['count'])]);
        }, $parts));
        $pieces = self::pieces($item, $parts);

        if ($pieces === null) {
            return $sum;
        }

        $spokenPieces = trans_choice('rentals.line_price.pieces', $pieces);

        return count($parts) > 1
            ? __('rentals.line_price.times_all', ['sum' => $sum, 'pieces' => $spokenPieces])
            : __('rentals.line_price.times', ['rate' => $sum, 'duration' => $spokenPieces]);
    }

    /**
     * The same words for the product page, which prints the breakdown of the picked dates in the browser
     * (availabilityCalendar in services/show.blade.php). `forms` are the plural forms, still with ":count".
     *
     * @return array<string, mixed>
     */
    public static function scriptWording(): array
    {
        $currency = ['currency' => __('common.currency')];

        return [
            'week' => [
                'per' => __('common.currency_per_week'),
                'spoken' => __('rentals.line_price.per_week', $currency),
                'forms' => explode('|', __('common.weeks')),
            ],
            'day' => [
                'per' => __('common.currency_per_day'),
                'spoken' => __('rentals.line_price.per_day', $currency),
                'forms' => explode('|', __('common.days')),
            ],
            'times' => __('rentals.line_price.times'),
            'plus' => __('rentals.line_price.plus'),
        ];
    }

    private static function unit(CartItem|OrderItem $item): string
    {
        return ($item->price_snapshot['unit'] ?? null) === self::WEEKLY ? self::WEEKLY : self::DAILY;
    }

    /**
     * The terms of the line's price; `count` is null when there is nothing to multiply by.
     *
     * A weekly total is weeks x weekly rate + leftover days x daily rate, for each piece. The daily rate
     * is not stored (it may be the long-rental one), so it is worked out in grosze from the line's own
     * amounts. If they do not give whole grosze, only the unit price is shown rather than wrong arithmetic.
     *
     * @return list<array{amount: float, unit: string, count: int|null}>
     */
    private static function parts(CartItem $item): array
    {
        $unitPrice = (float) $item->unit_price;
        $days = (int) $item->rental_days;

        if (self::unit($item) === self::DAILY) {
            return [['amount' => $unitPrice, 'unit' => self::DAILY, 'count' => $days > 1 ? $days : null]];
        }

        $rateOnly = [['amount' => $unitPrice, 'unit' => self::WEEKLY, 'count' => null]];
        $weeks = intdiv($days, 7);
        $leftDays = $days % 7;
        $quantity = (int) $item->quantity;
        $lineTotal = self::grosze($item->total_price);

        if ($weeks < 1 || $quantity < 1 || $lineTotal % $quantity !== 0) {
            return $rateOnly;
        }

        $leftTotal = intdiv($lineTotal, $quantity) - $weeks * self::grosze($item->unit_price);
        $weekly = [['amount' => $unitPrice, 'unit' => self::WEEKLY, 'count' => $weeks]];

        if ($leftDays === 0) {
            return $leftTotal === 0 ? $weekly : $rateOnly;
        }

        if ($leftTotal <= 0 || $leftTotal % $leftDays !== 0) {
            return $rateOnly;
        }

        return [...$weekly, ['amount' => intdiv($leftTotal, $leftDays) / 100, 'unit' => self::DAILY, 'count' => $leftDays]];
    }

    /**
     * What to multiply the terms by: null for one piece, and when only the weekly rate is shown because the
     * line's amounts do not add up (the only weekly term without a count).
     *
     * @param  list<array{amount: float, unit: string, count: int|null}>  $parts
     */
    private static function pieces(CartItem $item, array $parts): ?int
    {
        $quantity = (int) $item->quantity;
        $rateAlone = self::unit($item) === self::WEEKLY && $parts[0]['count'] === null;

        return $quantity > 1 && ! $rateAlone ? $quantity : null;
    }

    private static function grosze(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private static function amount(float $amount): string
    {
        return number_format($amount, 2, ',', ' ');
    }

    private static function money(float $amount, string $unit): string
    {
        $per = $unit === self::WEEKLY ? __('common.currency_per_week') : __('common.currency_per_day');

        return self::amount($amount)."\u{00A0}".$per;
    }

    private static function duration(string $unit, int $count): string
    {
        return $unit === self::WEEKLY ? trans_choice('common.weeks', $count) : trans_choice('common.days', $count);
    }
}
