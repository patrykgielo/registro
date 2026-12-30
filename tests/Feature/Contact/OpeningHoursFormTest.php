<?php

declare(strict_types=1);

namespace Tests\Feature\Contact;

use App\Filament\Resources\Locations\Pages\CreateLocation;
use App\Filament\Resources\Locations\Pages\EditLocation;
use App\Models\Location;
use App\Models\Organization;
use App\Models\User;
use App\Support\Seo\OpeningHoursParser;
use App\Support\Storefront\BranchHours;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Package 6C: the opening hours editor of the branch form. 2026-12-29 is a Tuesday. */
class OpeningHoursFormTest extends TestCase
{
    use RefreshDatabase;

    private const OFF = ['open' => false, 'unknown' => false, 'from' => '', 'to' => ''];

    private const UNKNOWN = ['open' => false, 'unknown' => true, 'from' => '', 'to' => ''];

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('pl');
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00', 'Europe/Warsaw'));

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->org = Organization::factory()->equipmentRental()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->org->id, ['role' => 'admin']);

        session(['tenant_id' => $this->org->id]);
        $this->actingAs($admin);
    }

    /** @param  array<string, mixed>  $state */
    private function location(array $state = []): Location
    {
        return Location::factory()->create($state + ['organization_id' => $this->org->id, 'phone' => '600 100 200']);
    }

    private function edit(Location $location): Testable
    {
        return Livewire::test(EditLocation::class, ['record' => $location->slug]);
    }

    /** @return list<array{open: bool, unknown: bool, from: string, to: string}> */
    private function week(array $changes = []): array
    {
        return array_replace(array_fill(0, 7, self::OFF), $changes);
    }

    private function raw(Location $location): array
    {
        return (array) Location::withoutGlobalScope('organization')->toBase()->where('id', $location->id)
            ->first(['opening_hours', 'opening_exceptions', 'opening_note']);
    }

    public function test_opening_splits_old_entries_and_writes_nothing_until_saved(): void
    {
        $location = $this->location([
            'opening_hours' => [['label' => 'Pon-Pt', 'hours' => '7-17'], ['label' => 'Sobota', 'hours' => 'na telefon']],
        ]);
        $before = $this->raw($location);

        $page = $this->edit($location)
            ->assertSet('data.opening_hours.0', ['open' => true, 'unknown' => false, 'from' => '7:00', 'to' => '17:00'])
            ->assertSet('data.opening_hours.5', self::UNKNOWN)
            ->assertSet('data.opening_hours.6', self::UNKNOWN)
            ->assertSet('data.opening_note', 'Sobota: na telefon')
            ->assertSee('Części starego wpisu nie dało się rozłożyć na dni.');

        $this->assertSame($before, $this->raw($location));

        // Once saved, nothing is left to warn about.
        $page->call('save')->assertHasNoFormErrors()->assertDontSee('Części starego wpisu');

        $saved = $location->fresh();
        $this->assertSame('Sobota: na telefon', $saved->opening_note);
        $this->assertSame(['Poniedziałek', 'Wtorek', 'Środa', 'Czwartek', 'Piątek'], array_column($saved->opening_hours, 'label'));
        $this->assertSameJson(['label' => 'Poniedziałek', 'hours' => '7:00–17:00'], $saved->opening_hours[0]);
        $this->assertCount(5, OpeningHoursParser::parseSpecifications($saved->opening_hours));

        // Opened again, nothing changes.
        $this->edit($saved)
            ->assertSet('data.opening_note', 'Sobota: na telefon')
            ->assertDontSee('Części starego wpisu');
    }

    public function test_a_branch_without_hours_keeps_none(): void
    {
        $location = $this->location(['opening_hours' => null]);

        $this->edit($location)->fillForm(['street' => 'Nowa 1'])->call('save')->assertHasNoFormErrors();

        $this->assertSame(['opening_hours' => null, 'opening_exceptions' => null, 'opening_note' => null], $this->raw($location));
    }

    public function test_entries_nobody_can_read_are_never_saved_as_a_closed_week(): void
    {
        $location = $this->location(['opening_hours' => [['label' => 'Dni robocze', 'hours' => '7-17']]]);

        $this->edit($location)->call('save')->assertHasNoFormErrors();

        $this->assertNull($location->fresh()->opening_hours);
        $this->assertSame('Dni robocze: 7-17', $location->fresh()->opening_note);
    }

    public function test_saving_another_field_states_nothing_about_unread_days(): void
    {
        $location = $this->location(['opening_hours' => [['label' => 'Dni robocze', 'hours' => '7-17'], ['label' => 'Niedziela', 'hours' => 'Zamknięte']]]);

        $this->edit($location)
            ->assertSee('Brak informacji')
            ->assertSeeHtml('aria-label="Zamknięte: Poniedziałek"')
            ->fillForm(['street' => 'Nowa 1'])
            ->call('save')
            ->assertHasNoFormErrors();

        $first = $this->raw($location);
        $this->assertSameJson([['label' => 'Niedziela', 'hours' => 'Zamknięte']], $location->fresh()->opening_hours);
        $this->assertSame('Dni robocze: 7-17', $first['opening_note']);

        $this->edit($location->fresh())->call('save')->assertHasNoFormErrors();

        $this->assertSame($first, $this->raw($location));
    }

    public function test_days_nobody_read_stay_unknown_after_reopening(): void
    {
        $location = $this->location(['opening_hours' => [['label' => 'Dni robocze', 'hours' => '7-17']]]);

        $this->edit($location)->call('save')->assertHasNoFormErrors();

        $page = $this->edit($location->fresh())
            ->assertSet('data.opening_hours', array_fill(0, 7, self::UNKNOWN))
            ->set('data.opening_hours.0', ['open' => true, 'unknown' => false, 'from' => '7', 'to' => '17'])
            ->call('save')
            ->assertHasNoFormErrors();

        $saved = $location->fresh();
        $this->assertSameJson([['label' => 'Poniedziałek', 'hours' => '7:00–17:00']], $saved->opening_hours);

        // The test date is a Tuesday.
        $hours = BranchHours::for($saved);
        $this->assertNull($hours->state);
        $this->assertSame('Brak informacji', $hours->week[1]['hours']);
        $this->assertFalse($hours->week[1]['closed']);

        $second = $this->raw($location);
        $page->call('save')->assertHasNoFormErrors();
        $this->edit($location->fresh())->call('save')->assertHasNoFormErrors();
        $this->assertSame($second, $this->raw($location));
    }

    public function test_a_note_saved_twice_on_one_page_publishes_no_closed_days(): void
    {
        $location = $this->location(['opening_hours' => null]);

        $this->edit($location)
            ->assertSet('data.opening_hours', $this->week())
            ->fillForm(['opening_note' => 'Po telefonie.'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('data.opening_hours', array_fill(0, 7, self::UNKNOWN))
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($location->fresh()->opening_hours);
    }

    public function test_an_old_holiday_row_is_proposed_as_dates_and_leaves_the_note(): void
    {
        $location = $this->location(['opening_hours' => [
            ['label' => 'Pon-Pt', 'hours' => '7-17'],
            ['label' => 'Sobota', 'hours' => '8-13'],
            ['label' => 'Niedziela i święta', 'hours' => 'Zamknięte'],
        ]]);

        $page = $this->edit($location)->assertSet('data.opening_note', null)->assertDontSee('Części starego wpisu');
        $rows = $page->get('data.opening_exceptions');
        $dates = array_column($rows, 'date');

        $this->assertSame(['date' => '2027-01-01', 'reason' => 'Nowy Rok', 'open' => false, 'from' => '', 'to' => ''], $rows[0]);
        $this->assertContains('2027-01-06', $dates);
        $this->assertContains('2027-05-01', $dates);
        // Easter Sunday: closed every week anyway.
        $this->assertNotContains('2027-03-28', $dates);

        $page->call('save')->assertHasNoFormErrors();

        $saved = $location->fresh();
        $this->assertNull($saved->opening_note);
        $this->assertCount(7, $saved->opening_hours);
        $this->assertSame($dates, array_column($saved->opening_exceptions, 'date'));

        // Opened again, nothing is added twice.
        $this->assertSame($dates, array_column($this->edit($saved)->get('data.opening_exceptions'), 'date'));
    }

    public function test_seven_days_switched_off_stay_stated_as_closed(): void
    {
        $location = $this->location(['opening_hours' => [['label' => 'Pon', 'hours' => '7-17']]]);

        $this->edit($location)->set('data.opening_hours', $this->week())->call('save')->assertHasNoFormErrors();

        $this->assertSame(array_fill(0, 7, 'Zamknięte'), array_column($location->fresh()->opening_hours, 'hours'));
    }

    public function test_a_new_branch_saves_normalised_times_and_sorted_dates(): void
    {
        Livewire::test(CreateLocation::class)
            ->fillForm(['name' => 'Nowy', 'slug' => 'nowy'])
            ->set('data.opening_hours', $this->week([0 => ['open' => true, 'from' => '7', 'to' => '1730']]))
            ->set('data.opening_exceptions', [
                ['date' => '2027-01-06', 'reason' => 'Trzech Króli', 'open' => false, 'from' => '', 'to' => ''],
                ['date' => '2020-01-01', 'reason' => '', 'open' => true, 'from' => 'x', 'to' => ''],
                ['date' => '2026-12-31', 'reason' => 'Sylwester', 'open' => true, 'from' => '7.30', 'to' => '13'],
            ])
            ->set('data.opening_note', 'Po godzinach: telefon.')
            ->call('create')
            ->assertHasNoFormErrors();

        $saved = Location::withoutGlobalScope('organization')->where('slug', 'nowy')->firstOrFail();

        $this->assertSame('7:00–17:30', $saved->opening_hours[0]['hours']);
        $this->assertSame('Zamknięte', $saved->opening_hours[1]['hours']);
        $this->assertSameJson([
            ['date' => '2026-12-31', 'hours' => '7:30–13:00', 'reason' => 'Sylwester'],
            ['date' => '2027-01-06', 'hours' => null, 'reason' => 'Trzech Króli'],
        ], $saved->opening_exceptions);
        $this->assertSame('Po godzinach: telefon.', $saved->opening_note);
    }

    public function test_old_exceptions_without_a_reason_load_and_past_ones_disappear(): void
    {
        $location = $this->location(['opening_exceptions' => [
            ['date' => '2020-05-01', 'hours' => null],
            ['date' => '2027-05-01', 'hours' => '9-13'],
        ]]);

        $this->edit($location)
            ->assertSet('data.opening_exceptions', [['date' => '2027-05-01', 'reason' => '', 'open' => true, 'from' => '9:00', 'to' => '13:00']])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSameJson([['date' => '2027-05-01', 'hours' => '9:00–13:00', 'reason' => null]], $location->fresh()->opening_exceptions);
    }

    /** @return array<string, array{string, mixed, string, string}> */
    public static function rejected(): array
    {
        $row = ['date' => '2027-05-01', 'reason' => '', 'open' => false, 'from' => '', 'to' => ''];
        $off = self::OFF;
        $week = fn (array $day): array => array_replace(array_fill(0, 7, $off), [2 => $day]);

        return [
            'closing first' => ['opening_hours', $week(['open' => true, 'from' => '17', 'to' => '7']), 'opening_hours.2.open', 'Środa: zamknięcie musi być później niż otwarcie.'],
            'equal' => ['opening_hours', $week(['open' => true, 'from' => '7', 'to' => '7:00']), 'opening_hours.2.open', 'Środa: zamknięcie musi być później niż otwarcie.'],
            'no time' => ['opening_hours', $week(['open' => true, 'from' => '', 'to' => '7']), 'opening_hours.2.open', 'Środa: wpisz godzinę otwarcia i zamknięcia'],
            'not a time' => ['opening_hours', $week(['open' => true, 'from' => ['7'], 'to' => '25:00']), 'opening_hours.2.open', 'Środa: wpisz godzinę'],
            'six days' => ['opening_hours', array_fill(0, 6, $off), 'opening_hours', 'Tydzień musi mieć siedem dni.'],
            'not a week' => ['opening_hours', 'zawsze otwarte', 'opening_hours', 'Tydzień musi mieć siedem dni.'],
            'day is a string' => ['opening_hours', array_replace(array_fill(0, 7, $off), [1 => 'x']), 'opening_hours', 'Tydzień musi mieć siedem dni.'],
            'no date' => ['opening_exceptions', [['date' => ''] + $row], 'opening_exceptions.0.open', 'Wpis 1: wybierz datę.'],
            'impossible date' => ['opening_exceptions', [$row, ['date' => '2027-02-30'] + $row], 'opening_exceptions.1.open', 'Wpis 2: wybierz datę.'],
            'repeated' => ['opening_exceptions', [$row, $row], 'opening_exceptions.1.open', '01.05.2027: ta data jest wpisana więcej niż raz.'],
            'long reason' => ['opening_exceptions', [['reason' => str_repeat('a', 61)] + $row], 'opening_exceptions.0.open', 'powód może mieć najwyżej 60 znaków'],
            'reason is a list' => ['opening_exceptions', [['reason' => ['a']] + $row], 'opening_exceptions.0.open', 'powód może mieć'],
            'open without hours' => ['opening_exceptions', [['open' => true] + $row], 'opening_exceptions.0.open', '01.05.2027: wpisz godzinę'],
            'closing first on a date' => ['opening_exceptions', [['open' => true, 'from' => '9', 'to' => '8'] + $row], 'opening_exceptions.0.open', '01.05.2027: zamknięcie musi być później'],
            'row is a string' => ['opening_exceptions', ['x'], 'opening_exceptions', 'Nie udało się odczytać listy dni.'],
            'a key with a dot' => ['opening_exceptions', ['1.5' => $row], 'opening_exceptions', 'Nie udało się odczytać listy dni.'],
            'too many' => ['opening_exceptions', array_fill(0, 61, $row), 'opening_exceptions', 'najwyżej 60 pozycji'],
            'long note' => ['opening_note', str_repeat('a', 1001), 'opening_note', '1000'],
        ];
    }

    #[DataProvider('rejected')]
    public function test_what_the_browser_sends_is_checked(string $field, mixed $state, string $key, string $message): void
    {
        $location = $this->location();
        $before = $this->raw($location);

        $page = $this->edit($location)->set("data.{$field}", $state)->call('save')->assertHasFormErrors([$key]);

        $this->assertStringContainsString($message, $page->errors()->first("data.{$key}"));
        $this->assertSame($before, $this->raw($location));
    }

    public function test_messages_exist_in_english(): void
    {
        app()->setLocale('en');

        $page = $this->edit($this->location())
            ->set('data.opening_hours', $this->week([0 => ['open' => true, 'from' => '9', 'to' => '8']]))
            ->call('save');

        $this->assertSame('Monday: closing has to be later than opening.', $page->errors()->first('data.opening_hours.0.open'));
    }

    public function test_every_control_is_named_after_its_day_and_errors_are_linked(): void
    {
        $page = $this->edit($this->location(['opening_hours' => null]))
            ->assertSeeHtml('aria-label="Poniedziałek: otwarte"')
            ->assertSeeHtml('aria-label="Niedziela, od"')
            ->assertSeeHtml('aria-label="Niedziela, do"')
            ->assertSee('Poniedziałek na wt–pt')
            // Voice control: the accessible name starts with the visible text.
            ->assertSeeHtml('aria-label="Poniedziałek na wt–pt: ')
            ->assertSee('Dodaj święta')
            ->assertSee('Dodaj dzień')
            ->assertSee('Dopisek do godzin')
            ->set('data.opening_hours', $this->week([1 => ['open' => true, 'from' => '', 'to' => '']]))
            ->call('save');

        $html = $page->html();
        $this->assertMatchesRegularExpression('~aria-invalid="true"\s+aria-describedby="([^"]+-error-1)"~', $html);
        preg_match('~aria-describedby="([^"]+-error-1)"~', $html, $match);
        $this->assertStringContainsString('id="'.$match[1].'"', $html);
    }

    /** @return list<array<string, mixed>> */
    private function holidays(Testable $page, array $week, array $dates): array
    {
        return $page->instance()->callSchemaComponentMethod('form.opening_exceptions', 'holidayRows', compact('week', 'dates'));
    }

    public function test_holidays_skip_listed_dates_and_weekdays_that_are_closed_anyway(): void
    {
        $page = $this->edit($this->location());
        $workdays = array_replace($this->week(), array_fill(0, 5, ['open' => true, 'from' => '7', 'to' => '17']));

        $rows = $this->holidays($page, $workdays, ['2027-01-01']);
        $dates = array_column($rows, 'date');

        // 1 January is listed already, 1 May 2027 is a Saturday, Easter a Sunday.
        $this->assertNotContains('2027-01-01', $dates);
        $this->assertNotContains('2027-05-01', $dates);
        $this->assertNotContains('2027-03-28', $dates);
        $this->assertContains('2027-03-29', $dates);
        $this->assertContains('2027-12-24', $dates);
        $this->assertSame($dates, array_values(array_unique($dates)));
        $this->assertSame(['date' => '2027-01-06', 'reason' => 'Trzech Króli', 'open' => false, 'from' => '', 'to' => ''], $rows[0]);

        // Added once, a second click adds nothing.
        $this->assertSame([], $this->holidays($page, $workdays, [...$dates, '2027-01-01']));
        // No day is open yet: nothing is known about closed weekdays.
        $this->assertCount(14, $this->holidays($page, $this->week(), []));
        // A weekday nothing is known about is not a closed one.
        $this->assertContains('2027-01-01', array_column($this->holidays($page, array_replace($workdays, [4 => self::UNKNOWN]), []), 'date'));
    }

    public function test_another_companys_branch_cannot_be_edited(): void
    {
        $other = Organization::factory()->equipmentRental()->create();
        $foreign = Location::factory()->create(['organization_id' => $other->id, 'slug' => 'obca']);

        $this->expectException(ModelNotFoundException::class);

        $this->edit($foreign);
    }

    public function test_the_branch_card_reads_the_saved_form(): void
    {
        $location = $this->location();

        $this->edit($location)
            ->set('data.opening_hours', $this->week([0 => ['open' => true, 'from' => '7', 'to' => '17']]))
            ->call('save')
            ->assertHasNoFormErrors();

        $html = Blade::render('<x-ios.location-card :location="$location" />', ['location' => $location->fresh()]);

        $this->assertStringContainsString('"opens":"07:00"', $html);
        $this->assertStringContainsString('7:00–17:00', $html);
    }
}
