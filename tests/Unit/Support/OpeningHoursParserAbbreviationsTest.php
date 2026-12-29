<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Seo\OpeningHoursParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Package 6C: short day names, abbreviation dots, lists of days; all of it also widens what reaches JSON-LD. */
class OpeningHoursParserAbbreviationsTest extends TestCase
{
    private const WORKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];

    /** @return array<string, array{string, list<string>}> */
    public static function labels(): array
    {
        return [
            'Nd' => ['Nd', ['Sunday']],
            'Nd with a dot' => ['nd.', ['Sunday']],
            'dots in a range' => ['Pon.-Pt.', self::WORKDAYS],
            'dots around a spaced dash' => ['Pon. – Pt.', self::WORKDAYS],
            'dot and "do"' => ['Pon. do Pt', self::WORKDAYS],
            'weekend with Nd' => ['Sob.-Nd.', ['Saturday', 'Sunday']],
            'Pn' => ['Pn.', ['Monday']],
            'So' => ['So', ['Saturday']],
            'Pn range' => ['Pn-Pt', self::WORKDAYS],
            'Pn range with dots and en dash' => ['Pn.–Pt.', self::WORKDAYS],
            'list with a comma' => ['Wt, Czw', ['Tuesday', 'Thursday']],
            'list with "i"' => ['Wtorek i czwartek', ['Tuesday', 'Thursday']],
            'list in any order, once each' => ['Pt, Pon-Wt, wt', ['Monday', 'Tuesday', 'Friday']],
            'Sunday and holidays' => ['Niedziela i święta', ['Sunday']],
            'holidays first' => ['Święta i niedziele', ['Sunday']],
            'Nd and holidays' => ['Nd. i święta', ['Sunday']],
        ];
    }

    /** @param list<string> $days */
    #[DataProvider('labels')]
    public function test_the_label_is_understood(string $label, array $days): void
    {
        $this->assertSame($days, OpeningHoursParser::days($label));
        $this->assertCount(count($days), OpeningHoursParser::parseSpecifications([['label' => $label, 'hours' => '8-16']]));
    }

    public function test_holiday_only_labels_are_told_apart(): void
    {
        foreach (['Święta', 'w święta', 'Dni świąteczne', 'W dni świąteczne'] as $label) {
            $this->assertTrue(OpeningHoursParser::isHolidayLabel($label), $label);
        }

        foreach (['Niedziela i święta', 'Dni robocze', '', 'Weekend'] as $label) {
            $this->assertFalse(OpeningHoursParser::isHolidayLabel($label), $label);
        }
    }

    /** @return array<string, array{string, ?array{opens: string, closes: string}}> */
    public static function hourForms(): array
    {
        return [
            'dots' => ['7.00-17.00', ['opens' => '07:00', 'closes' => '17:00']],
            'dots, spaced en dash' => ['8.30 – 16.00', ['opens' => '08:30', 'closes' => '16:00']],
            'one side with a colon' => ['7:00-17.00', ['opens' => '07:00', 'closes' => '17:00']],
            'minutes out of range' => ['7.70-17.00', null],
            'one digit of minutes' => ['7.0-17', null],
        ];
    }

    /** @param array{opens: string, closes: string}|null $expected */
    #[DataProvider('hourForms')]
    public function test_a_dot_separates_minutes_too(string $hours, ?array $expected): void
    {
        $this->assertSame($expected, OpeningHoursParser::timeRange($hours));
    }

    /** @return array<string, array{string}> */
    public static function stillUnclear(): array
    {
        return [
            'dots only' => ['.-.'],
            'wrap around' => ['Nd.-Pon.'],
            'no separator' => ['Pon.Pt.'],
            'list with an unknown item' => ['Pon, ferie'],
            'trailing comma' => ['Pon,'],
            'holidays only' => ['Dni świąteczne'],
            'words' => ['Dni rob.'],
        ];
    }

    #[DataProvider('stillUnclear')]
    public function test_the_rest_stays_unclear(string $label): void
    {
        $this->assertNull(OpeningHoursParser::days($label));
    }
}
