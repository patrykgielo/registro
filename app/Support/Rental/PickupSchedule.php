<?php

declare(strict_types=1);

namespace App\Support\Rental;

use App\Models\Location;
use App\Support\Storefront\BranchHours;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * When the customer picks the equipment up, and until when the company has to confirm a pay-at-pickup order.
 *
 * An order has pickup days, not hours, so the hour comes from the branch. It is worked out once, when the order is
 * placed, and stored: `orders.pickup_at` and `orders.expires_at`. Owner's decision, 2027-01-01. Every boundary is a
 * clock time on a calendar day, so a clock change moves none of them.
 */
final readonly class PickupSchedule
{
    /** For a day whose hours are not known, and for a day the branch is closed. */
    private const OPENS = '08:00';

    private const CLOSES = '18:00';

    /** Placed later than this on the day before, the order is answered on the pickup day. */
    private const LAST_CALL_THE_DAY_BEFORE = '18:00';

    private const ANSWER_THE_DAY_BEFORE = '20:00';

    private const SHORTEST_HOURS = 2;

    private function __construct(
        public CarbonImmutable $pickupAt,
        private CarbonImmutable $closesAt,
    ) {}

    /** @param CarbonInterface $firstDay the earliest pickup day of the order */
    public static function for(CarbonInterface $firstDay, ?Location $branch): self
    {
        $day = CarbonImmutable::parse($firstDay->format('Y-m-d'), (string) config('app.timezone'));
        $hours = ($branch !== null ? BranchHours::on($branch, $day) : null) ?: ['opens' => self::OPENS, 'closes' => self::CLOSES];

        return new self($day->setTimeFromTimeString($hours['opens']), $day->setTimeFromTimeString($hours['closes']));
    }

    /** @param int $holdHours how long the company keeps an unconfirmed order; counts only for orders placed ahead */
    public function companyDeadline(CarbonInterface $placedAt, int $holdHours): CarbonImmutable
    {
        $placedAt = CarbonImmutable::instance($placedAt);
        $dayBefore = $this->pickupAt->subDay();

        $deadline = $placedAt->lessThanOrEqualTo($dayBefore->setTimeFromTimeString(self::LAST_CALL_THE_DAY_BEFORE))
            ? $placedAt->addHours($holdHours)->min($dayBefore->setTimeFromTimeString(self::ANSWER_THE_DAY_BEFORE))
            : $this->closesAt;

        return $deadline->max($placedAt->addHours(self::SHORTEST_HOURS));
    }
}
