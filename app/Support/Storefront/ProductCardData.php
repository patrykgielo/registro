<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Enums\ProductCardStyle;
use App\Enums\ServiceType;
use App\Models\Service;
use Illuminate\Support\Str;

/**
 * Everything one product tile prints, computed from an already loaded Service: no queries here (the tile
 * renders once per card). `publicUrl()` reads the `category` relation - callers eager-load it.
 */
final readonly class ProductCardData
{
    private const KIND_MAX_LENGTH = 36;

    private const MODEL_MAX_LENGTH = 45;

    private const DESCRIPTION_LIMIT = 100;

    private const UNBREAKABLE_UNIT_MAX_LENGTH = 8;

    /**
     * SQL twin of the headline daily rate ({@see dailyRate()}), for MIN() over many products. NULL when the
     * card would print no amount: price on request, or no positive daily rate. A test holds the two together.
     */
    public const DAILY_RATE_SQL = 'CASE WHEN services.price_on_request = 0 AND services.price_per_day > 0 THEN '
        .'CASE WHEN services.price_threshold_days = 1 AND services.price_per_day_long > 0 '
        .'AND services.price_per_day_long < services.price_per_day '
        .'THEN services.price_per_day_long ELSE services.price_per_day END END';

    /**
     * @param  list<array{label: ?string, value: string}>  $rows
     * @param  ?array{prefix: string, amount: string, suffix: string}  $longRate
     */
    public function __construct(
        public string $url,
        public ?string $kind,
        public string $model,
        public ?string $photoUrl,
        public bool $photoIsCutout,
        public array $rows,
        public ?string $excerpt,
        public ?string $priceAmount,
        public ?string $priceUnit,
        public ?string $pricePrefix,
        public ?array $longRate,
        public bool $onRequest,
        public bool $isFeatured,
    ) {}

    public static function fromService(Service $service, ProductCardStyle $style): self
    {
        $isRental = $service->service_type === ServiceType::ItemRental;
        $onRequest = (bool) $service->price_on_request;

        [$kind, $model] = $isRental
            ? self::splitName((string) $service->name, $service->brand)
            : [null, trim((string) $service->name)];

        $rows = self::rows($service, $style, $isRental);
        // Decided before the deposit row: the deposit alone must not hide the short description.
        $excerpt = $rows === [] ? self::excerpt($service) : null;

        if ($isRental && ! $onRequest && $style->showsDeposit() && (float) $service->deposit_amount > 0) {
            $rows[] = ['label' => __('storefront.card.deposit'), 'value' => Money::format((float) $service->deposit_amount)];
        }

        [$amount, $unit, $prefix] = $onRequest ? [null, null, null] : self::price($service, $isRental);

        $photoUrl = filled($service->featured_image) ? asset('storage/'.$service->featured_image) : null;

        return new self(
            url: $service->publicUrl(),
            kind: $kind,
            model: $model,
            photoUrl: $photoUrl,
            photoIsCutout: $photoUrl !== null && $service->featured_image_is_cutout === true,
            rows: $rows,
            excerpt: $excerpt,
            priceAmount: $amount,
            priceUnit: $unit,
            pricePrefix: $prefix,
            longRate: $isRental && ! $onRequest ? self::longRate($service) : null,
            onRequest: $onRequest,
            isFeatured: (bool) $service->is_popular,
        );
    }

    /**
     * "Młot wyburzeniowy Bosch GSH 11" + brand "Bosch" -> kind + model. No split (model = whole name)
     * when the brand is not a whole word of the name or either part would not fit its line.
     *
     * @return array{0: ?string, 1: string}
     */
    private static function splitName(string $name, ?string $brand): array
    {
        $name = trim($name);
        $brand = trim((string) $brand);
        $whole = '/(?<![\p{L}\p{N}])'.preg_quote($brand, '/').'(?![\p{L}\p{N}])/iu';

        if ($brand === '' || preg_match($whole, $name, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return [null, $name];
        }

        $offset = $match[0][1]; // bytes, on a character boundary
        $kind = (string) preg_replace('/[\s\p{Pd},:;|\/]+$/u', '', substr($name, 0, $offset));
        $model = trim(substr($name, $offset));

        if ($kind === '' || mb_strlen($kind) > self::KIND_MAX_LENGTH || mb_strlen($model) > self::MODEL_MAX_LENGTH) {
            return [null, $name];
        }

        return [$kind, $model];
    }

    /**
     * The seller's choice first (starred specs, then points that do not repeat a filled spec), otherwise the first
     * specs. A time-slot service: duration, then its points. At most Service::TILE_POINTS_LIMIT rows.
     *
     * @return list<array{label: ?string, value: string}>
     */
    private static function rows(Service $service, ProductCardStyle $style, bool $isRental): array
    {
        $specs = $isRental && is_array($service->metadata['specs'] ?? null) ? $service->metadata['specs'] : [];

        $starred = [];
        $valid = [];
        $specLabels = [];

        foreach ($specs as $spec) {
            if (! is_array($spec)) {
                continue;
            }

            $label = self::text($spec['label'] ?? null);
            $value = self::text($spec['value'] ?? null);

            if ($label === '' || $value === '') {
                continue;
            }

            // Only a filled parameter says it already; next to an empty one the point must stay.
            $specLabels[self::labelKey($label)] = true;

            $unit = self::text($spec['unit'] ?? null);
            $row = ['label' => $label, 'value' => self::withUnit($value, $unit)];
            $valid[] = $row;

            if (($spec['highlight'] ?? false) === true) {
                $starred[] = $row;
            }
        }

        $rows = $starred;

        if (! $isRental && (int) $service->duration_minutes > 0) {
            $rows[] = ['label' => __('storefront.card.duration'), 'value' => (string) $service->formatted_duration];
        }

        foreach (is_array($service->features) ? $service->features : [] as $feature) {
            $feature = self::text($feature);

            if ($feature === '') {
                continue;
            }

            $row = self::featureRow($feature);

            if ($row['label'] !== null && isset($specLabels[self::labelKey($row['label'])])) {
                continue;
            }

            $rows[] = $row;
        }

        if ($rows === []) {
            $rows = array_slice($valid, 0, $style->defaultParameterCount());
        }

        return array_slice($rows, 0, Service::TILE_POINTS_LIMIT);
    }

    /** A short unit stays on the line of its number; a long one may wrap, or it would overflow the tile. */
    private static function withUnit(string $value, string $unit): string
    {
        if ($unit === '') {
            return $value;
        }

        return $value.(mb_strlen($unit) <= self::UNBREAKABLE_UNIT_MAX_LENGTH ? "\u{00A0}" : ' ').$unit;
    }

    /** @return array{label: ?string, value: string} */
    private static function featureRow(string $feature): array
    {
        $parts = explode(': ', $feature, 2);

        if (count($parts) === 2 && trim($parts[0]) !== '' && trim($parts[1]) !== '') {
            return ['label' => trim($parts[0]), 'value' => trim($parts[1])];
        }

        return ['label' => null, 'value' => $feature];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function labelKey(string $label): string
    {
        return mb_strtolower(Str::squish($label));
    }

    private static function excerpt(Service $service): ?string
    {
        $excerpt = trim((string) $service->excerpt);

        if ($excerpt !== '') {
            return $excerpt;
        }

        // The space keeps the words of neighbouring blocks apart once the tags are gone.
        $text = strip_tags(str_replace('<', ' <', (string) $service->description));
        $text = Str::squish(html_entity_decode($text, ENT_QUOTES | ENT_HTML5));

        return $text === '' ? null : Str::limit($text, self::DESCRIPTION_LIMIT);
    }

    /**
     * Zero means "no price", as in ServiceGridQuery.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string} amount, unit, prefix
     */
    private static function price(Service $service, bool $isRental): array
    {
        if ($isRental) {
            $daily = self::dailyRate($service);

            return $daily > 0 ? [Money::format($daily), __('storefront.card.gross_per_day'), null] : [null, null, null];
        }

        if ((float) $service->price_from > 0) {
            return [Money::format((float) $service->price_from), null, __('storefront.card.from')];
        }

        return (float) $service->price > 0 ? [Money::format((float) $service->price), null, null] : [null, null, null];
    }

    /**
     * The rate a one-day rental pays. With a threshold of 1 that is already the lower long rate
     * (RentalAvailabilityService::calculatePricing compares with >=).
     */
    private static function dailyRate(Service $service): float
    {
        $daily = (float) $service->price_per_day;
        $long = $service->longDailyRate();

        return $long !== null && (int) $service->price_threshold_days <= 1 && $long < $daily ? $long : $daily;
    }

    /** @return ?array{prefix: string, amount: string, suffix: string} */
    private static function longRate(Service $service): ?array
    {
        $daily = (float) $service->price_per_day;
        $long = $service->longDailyRate();
        $days = (int) $service->price_threshold_days;

        if ($long === null || $long >= $daily || $days <= 1) { // one day: it is the price itself
            return null;
        }

        return [
            'prefix' => trans_choice('storefront.card.from_days', $days, ['days' => $days]),
            'amount' => Money::format($long),
            'suffix' => __('storefront.card.per_day'),
        ];
    }
}
