<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Storefront;

use App\Support\Seo\OpeningHoursParser;
use App\Support\Storefront\OpeningHoursEditor;
use App\Support\Storefront\PolishHolidays;
use App\Support\Storefront\WeeklyHours;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OpeningHoursEditorTest extends TestCase
{
    private const OFF = ['open' => false, 'unknown' => false, 'from' => '', 'to' => ''];

    private const UNKNOWN = ['open' => false, 'unknown' => true, 'from' => '', 'to' => ''];

    private function on(string $from, string $to): array
    {
        return ['open' => true, 'unknown' => false, 'from' => $from, 'to' => $to];
    }

    public function test_old_entries_split_into_days(): void
    {
        $state = OpeningHoursEditor::weekState([
            ['label' => 'Pon-Pt', 'hours' => '7-17'],
            ['label' => 'Sobota', 'hours' => '8:00-13:00'],
        ]);

        $weekday = $this->on('7:00', '17:00');

        $this->assertSame([$weekday, $weekday, $weekday, $weekday, $weekday, $this->on('8:00', '13:00'), self::UNKNOWN], $state);
    }

    public function test_what_cannot_be_split_stays_in_the_note_with_its_day(): void
    {
        $stored = [
            ['label' => 'Pon-Pt', 'hours' => '7-17'],
            ['label' => 'Wt', 'hours' => '12-20'],
            ['label' => 'Sobota', 'hours' => '8-12, 14-18'],
            ['label' => 'Dni wolne', 'hours' => 'na telefon'],
            ['label' => 'Niedziela i święta', 'hours' => 'Zamknięte'],
        ];

        $state = OpeningHoursEditor::weekState($stored);

        // Tuesday has two rows: neither is believed, both are kept.
        $this->assertSame([true, false, true, true, true, false, false], array_column($state, 'open'));
        $this->assertSame([false, true, false, false, false, true, false], array_column($state, 'unknown'));
        $this->assertSame(
            "Własny dopisek\nPon-Pt: 7-17\nWt: 12-20\nSobota: 8-12, 14-18\nDni wolne: na telefon\nNiedziela i święta: Zamknięte",
            WeeklyHours::from($stored)->noteWithLeftovers('Własny dopisek'),
        );
    }

    public function test_the_stored_week_is_seven_rows_the_old_readers_understand(): void
    {
        $stored = [['label' => 'Pn.-Pt.', 'hours' => '7.00-17.00'], ['label' => 'So', 'hours' => '8-13'], ['label' => 'Nd', 'hours' => 'nieczynne']];

        $rows = OpeningHoursEditor::storedWeek(OpeningHoursEditor::weekState($stored), $stored);

        $this->assertSame(['Poniedziałek', 'Wtorek', 'Środa', 'Czwartek', 'Piątek', 'Sobota', 'Niedziela'], array_column($rows, 'label'));
        $this->assertSame(['7:00–17:00', '8:00–13:00', 'Zamknięte'], array_values(array_unique(array_column($rows, 'hours'))));
        $this->assertCount(6, OpeningHoursParser::parseSpecifications($rows));
        // Round trip.
        $this->assertSame($rows, OpeningHoursEditor::storedWeek(OpeningHoursEditor::weekState($rows), $rows));
    }

    public function test_nothing_is_published_as_closed_all_week_out_of_ignorance(): void
    {
        $blank = OpeningHoursEditor::weekState(null);

        $this->assertSame(array_fill(0, 7, self::OFF), $blank);
        $this->assertNull(OpeningHoursEditor::storedWeek($blank, null));

        $unread = [['label' => 'Dni robocze', 'hours' => '7-17']];
        $state = OpeningHoursEditor::weekState($unread);
        $this->assertSame(array_fill(0, 7, self::UNKNOWN), $state);
        $this->assertNull(OpeningHoursEditor::storedWeek($state, $unread));

        // Marked closed by hand, that day alone is stated.
        $state[6]['unknown'] = false;
        $this->assertSame([['label' => 'Niedziela', 'hours' => 'Zamknięte']], OpeningHoursEditor::storedWeek($state, $unread));
    }

    public function test_a_note_without_rows_leaves_the_days_unknown(): void
    {
        $note = 'Dni robocze: 7-17';
        $state = OpeningHoursEditor::weekState(null, $note);

        $this->assertSame(array_fill(0, 7, self::UNKNOWN), $state);
        $this->assertNull(OpeningHoursEditor::storedWeek($state, null, $note));

        $state[0] = $this->on('7:00', '17:00');
        $monday = [['label' => 'Poniedziałek', 'hours' => '7:00–17:00']];

        $this->assertSame($monday, OpeningHoursEditor::storedWeek($state, null, $note));
        $this->assertSame($monday, OpeningHoursEditor::storedWeek(OpeningHoursEditor::weekState($monday, $note), $monday, $note));
        // A note of spaces is no note.
        $this->assertSame(array_fill(0, 7, self::OFF), OpeningHoursEditor::weekState(null, "  \n "));
    }

    public function test_seven_days_closed_on_a_branch_that_had_hours_stay_stated(): void
    {
        $rows = (array) OpeningHoursEditor::storedWeek(array_fill(0, 7, self::OFF), [['label' => 'Pon', 'hours' => '7-17']]);

        $this->assertCount(7, $rows);
        $this->assertSame(['Zamknięte'], array_values(array_unique(array_column($rows, 'hours'))));
    }

    /** @return array<string, array{list<array{label: string, hours: string}>, list<array{string, string}>, string}> stored, days saved, note */
    public static function halfReadEntries(): array
    {
        $row = fn (string $label, string $hours): array => ['label' => $label, 'hours' => $hours];

        return [
            'working days and Sunday' => [[$row('Dni robocze', '7-17'), $row('Niedziela', 'Zamknięte')], [['Niedziela', 'Zamknięte']], 'Dni robocze: 7-17'],
            'working days and Saturday' => [[$row('Dni robocze', '7-17'), $row('Sobota', '8-12')], [['Sobota', '8:00–12:00']], 'Dni robocze: 7-17'],
            'from to in words' => [[$row('Pon-Pt', 'od 7 do 17')], [], 'Pon-Pt: od 7 do 17'],
            'round the clock' => [[$row('Pon-Pt', '0-24')], [], 'Pon-Pt: 0-24'],
            'two ranges' => [[$row('Pon-Pt', '8-12, 14-18')], [], 'Pon-Pt: 8-12, 14-18'],
            'two rows for a day' => [[$row('Pon', '7-17'), $row('Pon', '9-15'), $row('Wt', '7-17')], [['Wtorek', '7:00–17:00']], "Pon: 7-17\nPon: 9-15"],
            'label with a colon' => [[$row('Pon - Pt:', '7-17')], [], 'Pon - Pt: 7-17'],
        ];
    }

    /**
     * Saving for an unrelated reason: what was not read stays unsaid, and a second save changes nothing.
     */
    #[DataProvider('halfReadEntries')]
    public function test_a_day_that_was_not_read_gets_no_row(array $stored, array $saved, string $note): void
    {
        $save = fn (mixed $week, mixed $text): array => [
            OpeningHoursEditor::storedWeek(OpeningHoursEditor::weekState($week, $text), $week, $text),
            WeeklyHours::from($week)->noteWithLeftovers($text, holidaysAsExceptions: true),
        ];

        [$week, $text] = $save($stored, null);

        $this->assertSame($saved === [] ? null : $saved, $week === null ? null : array_map(fn (array $row): array => [$row['label'], $row['hours']], $week));
        $this->assertSame($note, $text);
        $this->assertSame([$week, $text], $save($week, $text));
    }

    /** @return array<string, array{mixed, ?string}> */
    public static function times(): array
    {
        return [
            'hour' => ['7', '7:00'],
            'dot' => ['7.30', '7:30'],
            'digits' => ['730', '7:30'],
            'four digits' => ['1730', '17:30'],
            'colon' => ['7:30', '7:30'],
            'leading zero' => ['07:00', '7:00'],
            'comma and spaces' => [' 9,15 ', '9:15'],
            'integer' => [8, '8:00'],
            'midnight end' => ['24:00', null],
            'minutes' => ['7:60', null],
            'words' => ['siódma', null],
            'empty' => ['', null],
            'array' => [['7'], null],
            'null' => [null, null],
            'trailing newline' => ["7\n8", null],
            'longer than any time' => ['     07:00 ', null],
            'a long run of spaces' => [str_repeat(' ', 100000).'x', null],
        ];
    }

    #[DataProvider('times')]
    public function test_times_are_normalised(mixed $typed, ?string $time): void
    {
        $this->assertSame($time, OpeningHoursEditor::time($typed));
    }

    public function test_past_exceptions_are_left_out_and_the_rest_sorted(): void
    {
        $stored = OpeningHoursEditor::storedExceptions([
            ['date' => '2027-01-06', 'reason' => '  Trzech Króli ', 'open' => false, 'from' => '8', 'to' => '12'],
            ['date' => '2026-12-28', 'open' => false],
            ['date' => '2026-12-31', 'reason' => '', 'open' => true, 'from' => '7', 'to' => '1300'],
        ], '2026-12-29');

        $this->assertSame([
            ['date' => '2026-12-31', 'hours' => '7:00–13:00', 'reason' => null],
            ['date' => '2027-01-06', 'hours' => null, 'reason' => 'Trzech Króli'],
        ], $stored);
        $this->assertSame(
            [
                ['date' => '2026-12-31', 'reason' => '', 'open' => true, 'from' => '7:00', 'to' => '13:00'],
                ['date' => '2027-01-06', 'reason' => 'Trzech Króli', 'open' => false, 'from' => '', 'to' => ''],
            ],
            OpeningHoursEditor::exceptionState($stored, '2026-12-29'),
        );
    }

    public function test_a_hostile_state_stores_nothing_made_up(): void
    {
        $this->assertNull(OpeningHoursEditor::storedWeek('x', null));
        $this->assertNull(OpeningHoursEditor::storedWeek([['open' => 'yes', 'from' => ['7'], 'to' => 9]], null));
        $this->assertNull(OpeningHoursEditor::storedExceptions('x', '2026-12-29'));
        $this->assertNull(OpeningHoursEditor::storedExceptions(
            ['x', ['date' => '2027-02-30'], ['date' => ['2027-01-01']], ['date' => '2027-01-01', 'open' => true, 'from' => '9', 'to' => '8']],
            '2026-12-29',
        ));
    }

    public function test_easter_and_the_moving_holidays(): void
    {
        foreach ([2026 => '04-05', 2027 => '03-28', 2028 => '04-16', 2038 => '04-25'] as $year => $day) {
            $this->assertSame("{$year}-{$day}", array_search('easter', PolishHolidays::inYear($year), true));
        }

        $holidays = PolishHolidays::inYear(2027);

        $this->assertSame('easter_monday', $holidays['2027-03-29']);
        $this->assertSame('pentecost', $holidays['2027-05-16']);
        $this->assertSame('corpus_christi', $holidays['2027-05-27']);
        $this->assertSame('christmas_eve', $holidays['2027-12-24']);
        $this->assertCount(14, $holidays);
    }

    public function test_the_next_twelve_months_cross_new_year(): void
    {
        $next = PolishHolidays::nextTwelveMonths(CarbonImmutable::parse('2026-12-29'));

        $this->assertSame('2027-01-01', array_key_first($next));
        $this->assertSame('2027-12-26', array_key_last($next));
        $this->assertCount(14, $next);

        // Today counts.
        $this->assertArrayHasKey('2027-01-01', PolishHolidays::nextTwelveMonths(CarbonImmutable::parse('2027-01-01')));
        $this->assertArrayNotHasKey('2028-01-01', PolishHolidays::nextTwelveMonths(CarbonImmutable::parse('2027-01-01')));
    }
}
