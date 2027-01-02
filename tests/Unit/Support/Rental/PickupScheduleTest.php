<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Rental;

use App\Models\Location;
use App\Support\Rental\PickupSchedule;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** 2027-01-13 is a Wednesday. 2027-01-06 (Wednesday) is a statutory holiday. */
class PickupScheduleTest extends TestCase
{
    private const WEEK = [
        ['label' => 'Pon-Pt', 'hours' => '7-17'],
        ['label' => 'Sobota', 'hours' => '9:00-13:00'],
        ['label' => 'Niedziela', 'hours' => 'Zamknięte'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'Europe/Warsaw']);
    }

    private function branch(mixed $week = self::WEEK, mixed $exceptions = null): Location
    {
        $branch = new Location;
        $branch->opening_hours = $week;
        $branch->opening_exceptions = $exceptions;

        return $branch;
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'Europe/Warsaw');
    }

    /** @return array<string, array{string, mixed, mixed, string}> */
    public static function pickupTimes(): array
    {
        return [
            'an ordinary day' => ['2027-01-13', self::WEEK, null, '07:00'],
            'another weekday has its own hours' => ['2027-01-16', self::WEEK, null, '09:00'],
            'a day the branch is closed' => ['2027-01-17', self::WEEK, null, '08:00'],
            'an exception for the date wins' => ['2027-01-13', self::WEEK, [['date' => '2027-01-13', 'hours' => '11:00-14:00']], '11:00'],
            'closed by an exception' => ['2027-01-13', self::WEEK, [['date' => '2027-01-13', 'hours' => null]], '08:00'],
            'a holiday nobody described' => ['2027-01-06', self::WEEK, null, '08:00'],
            'a holiday with its own hours' => ['2027-01-06', [...self::WEEK, ['label' => 'Święta', 'hours' => '10-12']], null, '10:00'],
            'no hours at all' => ['2027-01-13', null, null, '08:00'],
            'hours nobody can read' => ['2027-01-13', [['label' => 'Pon-Pt', 'hours' => 'od rana']], null, '08:00'],
            'the day clocks go forward' => ['2027-03-28', [['label' => 'Niedziela', 'hours' => '9-12']], [['date' => '2027-03-28', 'hours' => '9-12']], '09:00'],
            'the day clocks go back' => ['2027-10-31', [['label' => 'Niedziela', 'hours' => '9-12']], null, '09:00'],
        ];
    }

    #[DataProvider('pickupTimes')]
    public function test_pickup_is_the_opening_of_the_branch_that_day(string $day, mixed $week, mixed $exceptions, string $time): void
    {
        $schedule = PickupSchedule::for($this->at($day), $this->branch($week, $exceptions));

        $this->assertSame("{$day} {$time}", $schedule->pickupAt->format('Y-m-d H:i'));
    }

    public function test_an_order_without_a_branch_is_picked_up_from_eight(): void
    {
        $this->assertSame('2027-01-13 08:00', PickupSchedule::for($this->at('2027-01-13'), null)->pickupAt->format('Y-m-d H:i'));
    }

    /** @return array<string, array{string, int, string}> placed, hours set by the company, deadline; pickup on 13 January, open 7-17 */
    public static function deadlines(): array
    {
        return [
            'far ahead: the hours the company set' => ['2027-01-08 10:15', 48, '2027-01-10 10:15'],
            'far ahead, another setting' => ['2027-01-08 10:15', 72, '2027-01-11 10:15'],
            'the set hours would end after the evening before' => ['2027-01-11 10:15', 48, '2027-01-12 20:00'],
            'the longest setting never reaches the pickup day' => ['2027-01-08 10:15', 168, '2027-01-12 20:00'],
            'last moment of the rule for the day before' => ['2027-01-12 18:00', 48, '2027-01-12 20:00'],
            'a minute later the branch decides in the morning' => ['2027-01-12 18:01', 48, '2027-01-13 17:00'],
            'late in the evening' => ['2027-01-12 23:40', 48, '2027-01-13 17:00'],
            'for today, before opening' => ['2027-01-13 05:00', 48, '2027-01-13 17:00'],
            'for today, after opening' => ['2027-01-13 11:00', 48, '2027-01-13 17:00'],
            'for today, just before closing' => ['2027-01-13 16:30', 48, '2027-01-13 18:30'],
            'for today, after closing' => ['2027-01-13 23:00', 48, '2027-01-14 01:00'],
            'a short setting does not end before the branch opens' => ['2027-01-12 19:00', 4, '2027-01-13 17:00'],
            'the company always has two hours' => ['2027-01-08 10:15', 1, '2027-01-08 12:15'],
        ];
    }

    #[DataProvider('deadlines')]
    public function test_the_company_answers_before_the_pickup(string $placed, int $hours, string $deadline): void
    {
        $schedule = PickupSchedule::for($this->at('2027-01-13'), $this->branch());

        $this->assertSame($deadline, $schedule->companyDeadline($this->at($placed), $hours)->format('Y-m-d H:i'));
    }

    public function test_without_known_hours_an_order_for_today_waits_until_six_in_the_evening(): void
    {
        $placed = $this->at('2027-01-17 11:00');

        foreach ([null, $this->branch(null), $this->branch()] as $branch) {
            $deadline = PickupSchedule::for($this->at('2027-01-17'), $branch)->companyDeadline($placed, 48);

            $this->assertSame('2027-01-17 18:00', $deadline->format('Y-m-d H:i'));
        }
    }

    /** The evening before is read from the calendar, not counted back in hours. */
    public function test_a_clock_change_does_not_move_the_evening_before(): void
    {
        foreach (['2027-03-28' => '2027-03-27', '2027-10-31' => '2027-10-30'] as $pickup => $dayBefore) {
            $deadline = PickupSchedule::for($this->at($pickup), null)->companyDeadline($this->at("{$dayBefore} 09:00"), 48);

            $this->assertSame("{$dayBefore} 20:00", $deadline->format('Y-m-d H:i'));
        }
    }
}
