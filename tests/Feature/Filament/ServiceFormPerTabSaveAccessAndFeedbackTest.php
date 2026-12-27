<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ServiceResource\Pages\EditService;
use App\Models\Organization;
use App\Models\Service;
use App\Models\User;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Which tab saves are accepted or refused (key forms, hidden / unknown tabs, spoofed type, tenant, lost access),
 * what a rejected or halted save leaves behind, and what a successful one tells the user.
 *
 * Fixtures: `ServiceFormPerTabSaveTestCase`.
 */
class ServiceFormPerTabSaveAccessAndFeedbackTest extends ServiceFormPerTabSaveTestCase
{
    // ---------------------------------------------------------------------------------------------
    // Sequences, access, validation
    // ---------------------------------------------------------------------------------------------

    public function test_a_tab_is_accepted_under_its_relative_absolute_and_short_key(): void
    {
        $service = $this->baseline('rental');

        foreach (['seo-i-konwersja::data::tab' => 'A', 'form.seo-i-konwersja::data::tab' => 'B', 'seo-i-konwersja' => 'C'] as $key => $title) {
            $this->openEdit($service)->set('data.meta_title', $title)->call('saveTab', $key)->assertHasNoFormErrors();
            $this->assertSame($title, $this->reload($service)->meta_title, "key `{$key}` was not accepted");
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function refusedKeys(): array
    {
        return [
            'hidden for a time_slot: price tab of a rental' => ['time_slot', 'cena-i-magazyn::data::tab'],
            'hidden for a time_slot: specs' => ['time_slot', 'specyfikacja'],
            'hidden for a rental: duration tab' => ['rental', 'cena-i-czas-trwania::data::tab'],
            'unknown' => ['rental', 'nie-ma-takiej::data::tab'],
            'empty' => ['rental', ''],
            'a key of the form, not of a tab' => ['rental', 'formularz-produktu::data::tabs'],
        ];
    }

    #[DataProvider('refusedKeys')]
    public function test_a_hidden_or_unknown_tab_is_refused_with_403_and_nothing_is_written(string $type, string $key): void
    {
        $service = $this->baseline($type);
        $before = $this->rawRow($service);
        $stocks = $this->stockRows($service);

        $this->applyEdits($this->openEdit($service), $this->editSets($type))
            ->call('saveTab', $key)
            ->assertStatus(403);

        $this->assertSame($before, $this->rawRow($service));
        $this->assertSame($stocks, $this->stockRows($service));
    }

    public function test_the_tabs_inside_builder_blocks_are_not_tabs_of_the_form(): void
    {
        // Every block carries its own Treść / Wygląd / Zaawansowane tabs; their keys contain the (client-known) block uuid.
        $service = $this->baseline('rental');
        $component = $this->openEdit($service);
        $block = array_key_first($component->get('data.content'));
        $before = $this->rawRow($service);
        $component->set('data.excerpt', 'Nie zapisane');

        $component->call('saveTab', "tresc::data.content.{$block}.data::tab")->assertStatus(403);

        $this->assertSame($before, $this->rawRow($service));
        $this->assertSame(
            [$this->key('podstawowe'), $this->key('cena-i-magazyn'), $this->key('specyfikacja'), $this->key('tresc'), $this->key('seo-i-konwersja')],
            array_keys($this->openEdit($service)->instance()->getTabSaveMap()),
        );
    }

    public function test_only_the_save_tab_entry_point_is_reachable_from_the_browser(): void
    {
        $service = $this->baseline('rental');

        // One component per call: after an aborted request the test component has no valid snapshot left (a second call 404s).
        $this->openEdit($service)->call('saveFormComponentOnly', 'x')->assertStatus(403);
        $this->openEdit($service)->call('getTabSaveMap')->assertStatus(403);
        $this->openEdit($service)->call('saveTab', $this->key('tresc'))->assertStatus(200);
    }

    public function test_an_invalid_seo_field_does_not_block_saving_the_content_tab(): void
    {
        $service = $this->baseline('rental');
        $before = $this->rawRow($service);

        $component = $this->openEdit($service)
            ->set('data.meta_title', str_repeat('a', 61))
            ->set('data.excerpt', 'Poprawny opis');

        $component->call('saveTab', $this->key('tresc'))->assertHasNoFormErrors();

        $row = $this->rawRow($service);
        $this->assertSame('Poprawny opis', $row['excerpt']);
        $this->assertSame($before['meta_title'], $row['meta_title']);
    }

    public function test_a_tab_with_an_error_writes_nothing_and_reports_it_on_that_tab(): void
    {
        $service = $this->baseline('rental');
        $before = $this->rawRow($service);

        $component = $this->openEdit($service)
            ->set('data.meta_title', str_repeat('a', 61))
            ->set('data.meta_description', 'Poprawny meta opis')
            ->set('data.name', 'Inna nazwa');

        $component->call('saveTab', $this->key('seo-i-konwersja'));

        $this->assertTrue($this->hasErrorOn($component, 'data.meta_title'));
        $component->assertDispatched('form-validation-error');
        $component->assertNotDispatched('service-form-tab-saved');
        $component->assertNotNotified('Zapisano: SEO i konwersja');
        $this->assertSame($before, $this->rawRow($service), 'a valid field of the same tab must not be written either');
    }

    public function test_known_behaviour_a_successful_tab_save_clears_the_error_marks_of_the_other_tabs(): void
    {
        // Livewire's validate() resets the error bag for the whole page, so the red field of an unsaved tab turns
        // normal after another tab saved (the value is still invalid and still unsaved). Stage 5b/6 must not read
        // "no error mark" as "valid"; pinned so that changing it is a decision.
        $service = $this->baseline('rental');
        $component = $this->openEdit($service)->set('data.meta_title', str_repeat('a', 61));
        $component->call('saveTab', $this->key('seo-i-konwersja'));
        $this->assertTrue($this->hasErrorOn($component, 'data.meta_title'));

        $component->call('saveTab', $this->key('tresc'))->assertHasNoFormErrors();
    }

    // ---------------------------------------------------------------------------------------------
    // Feedback: notification, browser event, Halt
    // ---------------------------------------------------------------------------------------------

    public function test_a_successful_tab_save_notifies_and_announces_itself_to_the_browser(): void
    {
        $service = $this->baseline('rental');

        $this->openEdit($service)
            ->set('data.meta_title', 'Nowy')
            ->call('saveTab', $this->key('seo-i-konwersja'))
            ->assertNotified('Zapisano: SEO i konwersja')
            ->assertDispatched('service-form-tab-saved', function (string $event, array $params): bool {
                return $params['tab'] === 'seo-i-konwersja::data::tab'
                    && is_string($params['savedAt'])
                    && strtotime($params['savedAt']) !== false;
            });
    }

    public function test_the_notification_names_the_saved_tab(): void
    {
        $service = $this->baseline('time_slot');

        $this->openEdit($service)->call('saveTab', $this->key('cena-i-czas-trwania'))->assertNotified('Zapisano: Cena i czas trwania');
    }

    public function test_a_halted_tab_save_is_silent_and_writes_nothing(): void
    {
        $service = $this->baseline('rental');
        $before = $this->rawRow($service);

        Livewire::test(HaltingEditService::class, ['record' => $service->getRouteKey()])
            ->set('data.meta_title', 'Nigdy nie zapisane')
            ->call('saveTab', $this->key('seo-i-konwersja'))
            ->assertNotNotified('Zapisano: SEO i konwersja')
            ->assertNotDispatched('service-form-tab-saved');

        $this->assertSame($before, $this->rawRow($service));
    }

    // ---------------------------------------------------------------------------------------------
    // Legacy rows, spoofed type, misconfiguration, access
    // ---------------------------------------------------------------------------------------------

    public function test_a_spoofed_service_type_cannot_unlock_the_other_types_tab_on_a_tab_save(): void
    {
        $rental = $this->baseline('rental', 'r');
        $rentalBefore = $this->rawRow($rental);
        $this->openEdit($rental)
            ->set('data.service_type', 'time_slot')
            ->set('data.price_from', 5)
            ->set('data.duration_hours', 3)
            ->call('saveTab', $this->key('cena-i-czas-trwania'))
            ->assertStatus(403);
        $this->assertSame($rentalBefore, $this->rawRow($rental), 'a rental spoofed as time_slot wrote the time-slot tab');

        $slot = $this->baseline('time_slot', 's');
        $slotBefore = $this->rawRow($slot);
        $this->openEdit($slot)
            ->set('data.service_type', 'item_rental')
            ->set('data.price_per_day', 5)
            ->call('saveTab', $this->key('cena-i-magazyn'))
            ->assertStatus(403);
        $this->assertSame($slotBefore, $this->rawRow($slot), 'a time_slot spoofed as item_rental wrote the rental tab');
    }

    public function test_a_spoofed_service_type_cannot_unlock_the_other_types_fields_on_the_full_save(): void
    {
        $rental = $this->baseline('rental');
        $before = $this->rawRow($rental);

        $this->saveForm(
            $this->openEdit($rental)->set('data.service_type', 'time_slot')->set('data.price_from', 5)->set('data.name', 'Nazwa po spoofie'),
        )->assertHasNoFormErrors();

        $after = $this->rawRow($rental);
        $this->assertSame('Nazwa po spoofie', $after['name']);
        $this->assertSame($before['price_from'], $after['price_from'], 'the full save wrote a time-slot-only field of a rental');
        $this->assertSame($before['service_type'], $after['service_type']);
    }

    public function test_an_ownership_override_naming_no_tab_fails_loudly(): void
    {
        $service = $this->baseline('rental');
        $before = $this->rawRow($service);
        $page = Livewire::test(MisnamedOwnerEditService::class, ['record' => $service->getRouteKey()])->instance();

        foreach ([fn () => $page->saveTab($this->key('podstawowe')), fn () => $page->getTabSaveMap()] as $call) {
            try {
                $call();
                $this->fail('a misnamed owner must not pass silently');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('cena-i-czas', $exception->getMessage());
            }
        }

        $this->assertSame($before, $this->rawRow($service));
    }

    public function test_a_tab_save_is_refused_for_a_record_of_another_tenant(): void
    {
        $foreign = Service::factory()->create([
            'organization_id' => Organization::factory()->equipmentRental()->create()->id,
            'name' => 'Cudza usługa',
            'slug' => 'cudza-usluga',
        ]);
        $before = $this->rawRow($foreign);

        try {
            Livewire::test(EditService::class, ['record' => $foreign->getRouteKey()])->call('saveTab', $this->key('seo-i-konwersja'));
            $this->fail('another tenant\'s record must not open');
        } catch (ModelNotFoundException|HttpException) {
            // refused at mount: the tenant scope hides the record
        }

        $this->assertSame($before, $this->rawRow($foreign));
    }

    public function test_a_tab_save_is_refused_once_the_user_lost_access_to_the_resource(): void
    {
        $service = $this->baseline('rental');
        $before = $this->rawRow($service);
        $component = $this->openEdit($service)->set('data.meta_title', 'Nowy');

        $staff = User::factory()->create();
        $staff->assignRole('staff');
        $staff->organizations()->attach($this->tenant->id, ['role' => 'staff']);
        $this->actingAs($staff);

        $component->call('saveTab', $this->key('seo-i-konwersja'))->assertStatus(403);

        $this->assertSame($before, $this->rawRow($service));
    }
}

/** Test double: an edit page whose `beforeSave` hook halts, like a hook that refuses the save would. */
class HaltingEditService extends EditService
{
    protected function beforeSave(): void
    {
        throw new Halt;
    }
}

/** Test double: an owner slug that matches no tab (a renamed label). */
class MisnamedOwnerEditService extends EditService
{
    protected function tabPathOwnershipOverrides(): array
    {
        return ['duration_minutes' => 'cena-i-czas'];
    }
}
