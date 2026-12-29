<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Storefront;

use App\Models\Location;
use App\Support\Storefront\BranchHours;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** 2026-12-29 is a Tuesday; the week around it crosses New Year. */
class BranchHoursTest extends TestCase
{
    private const WEEK = [
        ['label' => 'Pon-Pt', 'hours' => '7-17'],
        ['label' => 'Sobota', 'hours' => '8:00-13:00'],
        ['label' => 'Niedziela', 'hours' => 'Zamknięte'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'Europe/Warsaw']);
        app()->setLocale('pl');
    }

    private function hours(string $now, mixed $week = self::WEEK, mixed $exceptions = null, ?string $note = null): BranchHours
    {
        $branch = new Location;
        $branch->opening_hours = $week;
        $branch->opening_exceptions = $exceptions;
        $branch->opening_note = $note;

        return BranchHours::for($branch, CarbonImmutable::parse($now, 'Europe/Warsaw'));
    }

    /** @return array{?string, ?string, ?bool} */
    private function state(BranchHours $hours): array
    {
        return [$hours->state, $hours->stateShort, $hours->open];
    }

    /** @return list<array{date: string, hours: null}> closed on every date of the range */
    private function closedDays(string $from, string $to): array
    {
        $rows = [];

        for ($day = CarbonImmutable::parse($from); $day <= CarbonImmutable::parse($to); $day = $day->addDay()) {
            $rows[] = ['date' => $day->format('Y-m-d'), 'hours' => null];
        }

        return $rows;
    }

    /** @return array<string, array{string, string, string, bool}> */
    public static function states(): array
    {
        return [
            'inside' => ['2026-12-29 10:00', 'Otwarte do 17:00', 'Otwarte do 17:00', true],
            'opening minute' => ['2026-12-29 07:00', 'Otwarte do 17:00', 'Otwarte do 17:00', true],
            'last minute' => ['2026-12-29 16:59', 'Otwarte do 17:00', 'Otwarte do 17:00', true],
            'before opening' => ['2026-12-29 06:59', 'Zamknięte, otwieramy dziś o 7:00', 'Zamknięte · dziś od 7:00', false],
            'closing minute' => ['2026-12-29 17:00', 'Zamknięte, otwieramy jutro o 7:00', 'Zamknięte · jutro od 7:00', false],
            'over a closed Sunday' => ['2027-01-02 15:00', 'Zamknięte, otwieramy w poniedziałek o 7:00', 'Zamknięte · pon. od 7:00', false],
            'on a closed day' => ['2027-01-03 10:00', 'Zamknięte, otwieramy jutro o 7:00', 'Zamknięte · jutro od 7:00', false],
        ];
    }

    #[DataProvider('states')]
    public function test_the_state_of_the_week(string $now, string $state, string $short, bool $open): void
    {
        $this->assertSame([$state, $short, $open], $this->state($this->hours($now)));
    }

    public function test_from_a_week_ahead_the_date_is_named_and_after_two_weeks_nothing(): void
    {
        // Closed 29.12-03.01: open again Monday, six days ahead.
        $this->assertSame('Zamknięte, otwieramy w poniedziałek o 7:00', $this->hours('2026-12-29 10:00', self::WEEK, $this->closedDays('2026-12-29', '2027-01-03'))->state);

        // Seven days ahead is the same weekday again.
        $seven = $this->hours('2026-12-29 10:00', self::WEEK, $this->closedDays('2026-12-29', '2027-01-04'));
        $this->assertSame(['Zamknięte, otwieramy 5 stycznia o 7:00', 'Zamknięte · 5 stycznia od 7:00', false], $this->state($seven));

        $this->assertSame('Zamknięte, otwieramy 12 stycznia o 7:00', $this->hours('2026-12-29 10:00', self::WEEK, $this->closedDays('2026-12-29', '2027-01-11'))->state);

        $beyond = $this->hours('2026-12-29 10:00', self::WEEK, $this->closedDays('2026-12-29', '2027-01-12'));
        $this->assertSame(['Zamknięte', 'Zamknięte', false], $this->state($beyond));
    }

    public function test_a_day_without_information_on_the_way_leaves_the_next_opening_unnamed(): void
    {
        $week = [['label' => 'Pon-Pt', 'hours' => '7-17']];

        $this->assertSame(['Zamknięte', 'Zamknięte', false], $this->state($this->hours('2027-01-08 19:00', $week)));
        // Today itself unknown: nothing at all.
        $this->assertSame([null, null, null], $this->state($this->hours('2027-01-09 10:00', $week)));
    }

    /** @return array<string, array{mixed}> */
    public static function unreadableWeeks(): array
    {
        return [
            'days not understood' => [[['label' => 'Dni robocze', 'hours' => '7-17']]],
            'one row of two' => [[['label' => 'Pon-Pt', 'hours' => '7-17'], ['label' => 'Sobota', 'hours' => 'na telefon']]],
            'no label' => [[['label' => '', 'hours' => '7-17']]],
            'two ranges' => [[['label' => 'Wt', 'hours' => '8-12, 14-18']]],
            'closing before opening' => [[['label' => 'Wt', 'hours' => '17-7']]],
            'two rows for a day' => [[['label' => 'Pon-Pt', 'hours' => '7-17'], ['label' => 'Wt, Czw', 'hours' => '12-20']]],
        ];
    }

    #[DataProvider('unreadableWeeks')]
    public function test_a_week_not_wholly_understood_is_shown_as_typed_without_a_state(mixed $week): void
    {
        $hours = $this->hours('2026-12-29 10:00', $week, null, 'Dopisek');

        $this->assertFalse($hours->readable);
        $this->assertSame([null, null, null], $this->state($hours));
        $this->assertSame(array_column($week, 'label'), array_column($hours->week, 'day'));
        $this->assertSame(array_column($week, 'hours'), array_column($hours->week, 'hours'));
        $this->assertSame([false], array_values(array_unique(array_column($hours->week, 'today'))));
        $this->assertSame(
            array_map(fn (array $row): array => $row + ['short' => $row['label'], 'closed' => false], $week),
            $hours->grouped,
        );
        $this->assertSame('Dopisek', $hours->note);
    }

    /** @return array<string, array{mixed}> */
    public static function noHours(): array
    {
        return [
            'null' => [null],
            'empty' => [[]],
            'not an array' => ['7-17'],
            'garbage rows' => [['x', 5, null, ['label' => ['a'], 'hours' => 7]]],
        ];
    }

    #[DataProvider('noHours')]
    public function test_without_hours_there_is_nothing(mixed $week): void
    {
        $hours = $this->hours('2026-12-29 10:00', $week);

        $this->assertSame([null, null, null], $this->state($hours));
        $this->assertSame([], $hours->week);
        $this->assertSame([], $hours->grouped);
        $this->assertNull($hours->note);
    }

    public function test_an_exception_always_wins(): void
    {
        $closed = [['date' => '2026-12-29', 'hours' => null]];
        $open = [['date' => '2027-01-03', 'hours' => '10-14', 'reason' => 'Niedziela handlowa']];

        $this->assertSame(['Zamknięte, otwieramy jutro o 7:00', 'Zamknięte · jutro od 7:00', false], $this->state($this->hours('2026-12-29 10:00', self::WEEK, $closed)));
        $this->assertSame('Otwarte do 14:00', $this->hours('2027-01-03 11:00', self::WEEK, $open)->state);
        // Also over a week that cannot be read; the next opening is then unknown.
        $this->assertSame('Zamknięte', $this->hours('2026-12-29 10:00', [['label' => '', 'hours' => '7-17']], $closed)->state);
        // Unreadable hours, or two answers for one date, are no answer.
        $this->assertNull($this->hours('2026-12-29 10:00', self::WEEK, [['date' => '2026-12-29', 'hours' => 'do południa']])->state);
        $this->assertNull($this->hours('2026-12-29 10:00', self::WEEK, [...$closed, ...$closed])->state);
    }

    public function test_an_exception_for_today_gives_a_state_over_an_unreadable_week(): void
    {
        $hours = $this->hours('2026-12-29 10:00', [['label' => 'Dni robocze', 'hours' => '7-17']], [['date' => '2026-12-29', 'hours' => '8-12']]);

        $this->assertFalse($hours->readable);
        $this->assertSame(['Otwarte do 12:00', 'Otwarte do 12:00', true], $this->state($hours));
    }

    /** @return array<string, array{string, int, string}> a holiday on an open weekday, its row in the week, its name */
    public static function holidaysOnOpenDays(): array
    {
        return [
            'New Year' => ['2027-01-01 10:00', 4, 'Nowy Rok'],
            'Epiphany' => ['2027-01-06 10:00', 2, 'Trzech Króli'],
            'Easter Monday' => ['2027-03-29 10:00', 0, 'Poniedziałek Wielkanocny'],
        ];
    }

    #[DataProvider('holidaysOnOpenDays')]
    public function test_a_holiday_without_a_holiday_row_is_unknown(string $now, int $row, string $name): void
    {
        $hours = $this->hours($now);

        $this->assertSame([null, null, null], $this->state($hours));
        $this->assertSame(['Brak informacji', false, true, $name], [
            $hours->week[$row]['hours'], $hours->week[$row]['closed'], $hours->week[$row]['today'], $hours->week[$row]['reason'],
        ]);
        // The cards show the ordinary week.
        $this->assertSame('Poniedziałek – piątek', $hours->grouped[0]['label']);
        $this->assertSame('7:00–17:00', $hours->grouped[0]['hours']);
    }

    #[DataProvider('holidaysOnOpenDays')]
    public function test_an_old_holiday_row_decides_on_a_holiday(string $now, int $row, string $name): void
    {
        $closed = $this->hours($now, [...self::WEEK, ['label' => 'Święta', 'hours' => 'Zamknięte']]);

        $this->assertFalse($closed->open);
        $this->assertSame(['Zamknięte', true, $name], [$closed->week[$row]['hours'], $closed->week[$row]['closed'], $closed->week[$row]['reason']]);

        $short = $this->hours($now, [...self::WEEK, ['label' => 'Święta', 'hours' => '10-14']]);

        $this->assertSame('Otwarte do 14:00', $short->state);
        $this->assertSame('10:00–14:00', $short->week[$row]['hours']);
    }

    public function test_the_evening_before_a_holiday(): void
    {
        // 1 January is unknown without a row, so the next opening cannot be named.
        $this->assertSame(['Zamknięte', 'Zamknięte', false], $this->state($this->hours('2026-12-31 18:00')));
        $this->assertSame('Zamknięte', $this->hours('2027-01-05 19:00')->state);

        $week = [['label' => 'Pon-Pt', 'hours' => '7-17'], ['label' => 'Sobota', 'hours' => '8-13'], ['label' => 'Niedziela i święta', 'hours' => 'Zamknięte']];

        $this->assertSame('Zamknięte, otwieramy w sobotę o 8:00', $this->hours('2026-12-31 18:00', $week)->state);
    }

    public function test_a_closed_weekday_stays_closed_on_a_holiday_and_an_exception_wins(): void
    {
        // Easter Sunday.
        $sunday = $this->hours('2027-03-28 10:00', [...self::WEEK, ['label' => 'Święta', 'hours' => '10-14']]);

        $this->assertFalse($sunday->open);
        $this->assertSame(['Zamknięte', true, null], [$sunday->week[6]['hours'], $sunday->week[6]['closed'], $sunday->week[6]['reason']]);

        $exception = [['date' => '2027-01-01', 'hours' => '9-12', 'reason' => 'Dyżur']];
        $hours = $this->hours('2027-01-01 10:00', [...self::WEEK, ['label' => 'Święta', 'hours' => 'Zamknięte']], $exception);

        $this->assertSame('Otwarte do 12:00', $hours->state);
        $this->assertSame('Dyżur', $hours->week[4]['reason']);
    }

    public function test_a_holiday_row_nobody_can_read_or_that_disagrees_decides_nothing(): void
    {
        $unread = $this->hours('2027-01-01 10:00', [...self::WEEK, ['label' => 'Święta', 'hours' => 'po uzgodnieniu']]);
        $two = $this->hours('2027-01-01 10:00', [...self::WEEK, ['label' => 'Święta', 'hours' => '10-14'], ['label' => 'Dni świąteczne', 'hours' => 'Zamknięte']]);

        $this->assertNull($unread->state);
        $this->assertNull($two->state);
    }

    public function test_the_current_week_has_the_exceptions_applied_across_new_year(): void
    {
        $hours = $this->hours('2026-12-31 09:00', self::WEEK, [
            ['date' => '2026-12-31', 'hours' => '7:00–13:00', 'reason' => 'Sylwester'],
            // An old row without a reason.
            ['date' => '2027-01-01', 'hours' => null],
        ]);

        $this->assertTrue($hours->readable);
        $this->assertSame(
            ['Poniedziałek', 'Wtorek', 'Środa', 'Czwartek', 'Piątek', 'Sobota', 'Niedziela'],
            array_column($hours->week, 'day'),
        );
        $this->assertSame(['day' => 'Czwartek', 'hours' => '7:00–13:00', 'closed' => false, 'today' => true, 'reason' => 'Sylwester'], $hours->week[3]);
        $this->assertSame(['day' => 'Piątek', 'hours' => 'Zamknięte', 'closed' => true, 'today' => false, 'reason' => null], $hours->week[4]);
        $this->assertSame([], $hours->soon);
    }

    public function test_soon_lists_three_exceptions_after_this_week_within_three_weeks(): void
    {
        $exceptions = [
            ['date' => '2027-01-03', 'hours' => null, 'reason' => 'w tym tygodniu'],
            ['date' => '2027-01-20', 'hours' => null, 'reason' => 'za daleko'],
            ['date' => '2027-01-06', 'hours' => null, 'reason' => 'Trzech Króli'],
            ['date' => '2027-01-04', 'hours' => '9-12'],
            ['date' => '2027-01-18', 'hours' => null],
            ['date' => '2027-01-19', 'hours' => null, 'reason' => 'czwarty'],
        ];

        $this->assertSame([
            ['date' => '4 stycznia', 'reason' => null, 'hours' => '9:00–12:00', 'closed' => false],
            ['date' => '6 stycznia', 'reason' => 'Trzech Króli', 'hours' => 'Zamknięte', 'closed' => true],
            ['date' => '18 stycznia', 'reason' => null, 'hours' => 'Zamknięte', 'closed' => true],
        ], $this->hours('2026-12-29 10:00', self::WEEK, $exceptions)->soon);
    }

    public function test_an_unreadable_week_keeps_this_weeks_exceptions_in_sight(): void
    {
        $soon = $this->hours('2026-12-29 10:00', [['label' => 'Dni robocze', 'hours' => '7-17']], [['date' => '2026-12-31', 'hours' => null]])->soon;

        $this->assertSame(['31 grudnia'], array_column($soon, 'date'));
    }

    public function test_equal_neighbouring_days_are_grouped_without_exceptions(): void
    {
        $hours = $this->hours('2026-12-29 10:00', self::WEEK, [['date' => '2026-12-29', 'hours' => null]]);

        $this->assertSame([
            ['label' => 'Poniedziałek – piątek', 'hours' => '7:00–17:00', 'short' => 'Pon. – pt.', 'closed' => false],
            ['label' => 'Sobota', 'hours' => '8:00–13:00', 'short' => 'Sobota', 'closed' => false],
            ['label' => 'Niedziela', 'hours' => 'Zamknięte', 'short' => 'Niedziela', 'closed' => true],
        ], $hours->grouped);

        // A day nothing is known about breaks the run.
        $this->assertSame(
            ['Poniedziałek', 'Środa – czwartek'],
            array_column($this->hours('2026-12-29 10:00', [['label' => 'Pon, Śr, Czw', 'hours' => '7-17']])->grouped, 'label'),
        );
    }

    public function test_what_no_day_can_stand_for_joins_the_note(): void
    {
        $week = [['label' => 'Pon-Sob', 'hours' => '7-17'], ['label' => 'Niedziela i święta', 'hours' => 'Zamknięte'], ['label' => 'W święta', 'hours' => '9-12']];

        $hours = $this->hours('2026-12-29 10:00', $week, null, "Po godzinach: telefon.\n");

        $this->assertTrue($hours->readable);
        $this->assertSame('Otwarte do 17:00', $hours->state);
        $this->assertSame("Po godzinach: telefon.\nNiedziela i święta: Zamknięte\nW święta: 9-12", $hours->note);
    }

    public function test_the_day_is_the_one_in_the_application_time_zone(): void
    {
        $branch = new Location;
        $branch->opening_hours = self::WEEK;
        $branch->opening_exceptions = [['date' => '2026-12-30', 'hours' => null]];

        $this->assertSame(
            'Zamknięte, otwieramy jutro o 7:00',
            BranchHours::for($branch, CarbonImmutable::parse('2026-12-29 23:30', 'UTC'))->state,
        );
    }

    public function test_the_short_label_of_a_range_has_a_capital_first_letter(): void
    {
        $rows = $this->hours('2026-12-29 10:00', [['label' => 'Śr-Pt', 'hours' => '7-17']])->grouped;

        $this->assertSame(['Śr. – pt.'], array_column($rows, 'short'));
    }

    public function test_a_row_shown_as_typed_keeps_its_label_and_is_never_closed(): void
    {
        $rows = $this->hours('2026-12-29 10:00', [['label' => 'Dni robocze', 'hours' => 'Zamknięte']])->grouped;

        $this->assertSame([['label' => 'Dni robocze', 'hours' => 'Zamknięte', 'short' => 'Dni robocze', 'closed' => false]], $rows);
    }

    public function test_upcoming_lists_three_exceptions_from_today_within_three_weeks(): void
    {
        $exceptions = [
            ['date' => '2026-12-28', 'hours' => null, 'reason' => 'wczoraj'],
            ['date' => '2027-01-06', 'hours' => null, 'reason' => 'Trzech Króli'],
            ['date' => '2026-12-29', 'hours' => '9-12', 'reason' => 'dziś'],
            ['date' => '2027-01-01', 'hours' => null],
            ['date' => '2027-01-07', 'hours' => null, 'reason' => 'czwarty'],
        ];

        $this->assertSame([
            ['date' => 'wt. 29 grudnia', 'reason' => 'dziś', 'hours' => '9:00–12:00', 'closed' => false],
            ['date' => 'pt. 1 stycznia', 'reason' => null, 'hours' => 'Zamknięte', 'closed' => true],
            ['date' => 'śr. 6 stycznia', 'reason' => 'Trzech Króli', 'hours' => 'Zamknięte', 'closed' => true],
        ], $this->hours('2026-12-29 10:00', self::WEEK, $exceptions)->upcoming);
    }

    public function test_upcoming_ends_twenty_one_days_ahead(): void
    {
        $exceptions = [['date' => '2027-01-19', 'hours' => null], ['date' => '2027-01-20', 'hours' => null]];

        $this->assertSame(['wt. 19 stycznia'], array_column($this->hours('2026-12-29 10:00', self::WEEK, $exceptions)->upcoming, 'date'));
    }

    public function test_corrupt_stored_values_leave_nothing_upcoming(): void
    {
        $hours = $this->hours('2026-12-29 10:00', 'abc', [['date' => ['x'], 'hours' => ['y']], 'row', ['date' => '2026-02-30']]);

        $this->assertSame([], $hours->upcoming);
        $this->assertSame([], $hours->grouped);
    }

    public function test_it_speaks_english(): void
    {
        app()->setLocale('en');

        $hours = $this->hours('2027-01-02 15:00', self::WEEK, [['date' => '2027-01-06', 'hours' => null]]);

        $this->assertSame(['Closed, we open on Monday at 7:00', 'Closed · Mon from 7:00'], [$hours->state, $hours->stateShort]);
        $this->assertSame('Monday – Friday', $hours->grouped[0]['label']);
        $this->assertSame('6 January', $hours->soon[0]['date']);
        $this->assertSame('Wed 6 January', $hours->upcoming[0]['date']);
        $this->assertSame('Mon – Fri', $hours->grouped[0]['short']);
    }
}
