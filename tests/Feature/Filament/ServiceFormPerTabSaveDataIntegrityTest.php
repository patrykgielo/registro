<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ServiceResource\Pages\EditService;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\ServiceLocationStock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * What the per-tab save does to the data it must NOT lose or invent: parity with one full save, the metadata merge,
 * the duration / stock / category / upload / Builder-block rules, legacy rows, and a failed save leaving no residue.
 *
 * Fixtures: `ServiceFormPerTabSaveTestCase`.
 */
class ServiceFormPerTabSaveDataIntegrityTest extends ServiceFormPerTabSaveTestCase
{
    /** JSON columns compared by content (MySQL reorders object keys), everything else as stored. */
    private function decoded(mixed $raw): mixed
    {
        $json = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($json) ? $this->ksortDeep($json) : $raw;
    }

    // ---------------------------------------------------------------------------------------------
    // The core guarantee
    // ---------------------------------------------------------------------------------------------

    #[DataProvider('types')]
    public function test_saving_every_tab_one_by_one_equals_one_full_save(string $type): void
    {
        $tabs = $type === 'rental' ? self::RENTAL_TABS : self::SLOT_TABS;
        $one = $this->baseline($type, 'a');
        $twin = $this->baseline($type, 'b');

        $byTab = $this->applyEdits($this->openEdit($one), $this->editSets($type, 'x'));
        foreach ($tabs as $tab) {
            $byTab->call('saveTab', $this->key($tab))->assertHasNoFormErrors();
        }

        $this->saveForm($this->applyEdits($this->openEdit($twin), $this->editSets($type, 'y')))->assertHasNoFormErrors();

        $ignore = ['id', 'slug', 'name', 'created_at'];
        $this->assertSame(
            $this->decodedRow($this->rawRow($twin), $ignore),
            $this->decodedRow($this->rawRow($one), $ignore),
            'tab-by-tab saving must end in the same row as one full save',
        );
        $this->assertSame($this->stockRows($twin), $this->stockRows($one));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $ignore
     * @return array<string, mixed>
     */
    private function decodedRow(array $row, array $ignore): array
    {
        $row = array_diff_key($row, array_flip($ignore));

        return array_map(fn (mixed $value): mixed => $this->decoded($value), $row);
    }

    // ---------------------------------------------------------------------------------------------
    // Metadata (stage-1 merge) through a tab save
    // ---------------------------------------------------------------------------------------------

    public function test_the_specs_tab_keeps_every_other_metadata_key(): void
    {
        $service = $this->baseline('rental');
        $component = $this->openEdit($service)->set('data.metadata.specs', [['label' => 'Waga', 'value' => '5', 'unit' => 'kg']]);

        $component->call('saveTab', $this->key('specyfikacja'))->assertHasNoFormErrors();

        $this->assertSame(
            $this->ksortDeep([
                'specs' => [['label' => 'Waga', 'value' => '5', 'unit' => 'kg']],
                'image_sources' => [['file' => 'services/featured/a.jpg', 'credit' => 'Jan Kowalski']],
                'extra_key' => 'keep me',
            ]),
            $this->ksortDeep($this->reload($service)->metadata),
        );
    }

    public function test_clearing_the_specs_through_the_tab_still_clears_them_and_keeps_the_rest(): void
    {
        $service = $this->baseline('rental');

        $this->openEdit($service)->set('data.metadata.specs', [])->call('saveTab', $this->key('specyfikacja'))->assertHasNoFormErrors();

        $metadata = $this->reload($service)->metadata;
        $this->assertSame([], $metadata['specs']);
        $this->assertSame('keep me', $metadata['extra_key']);
        $this->assertArrayHasKey('image_sources', $metadata);
    }

    public function test_a_tab_that_does_not_send_metadata_never_touches_it_not_even_a_null(): void
    {
        $service = $this->baseline('rental');
        DB::table('services')->where('id', $service->id)->update(['metadata' => null]);

        $this->openEdit($service)->set('data.excerpt', 'Inny opis')->call('saveTab', $this->key('tresc'))->assertHasNoFormErrors();

        $this->assertNull(DB::table('services')->where('id', $service->id)->value('metadata'));
        $this->assertSame('Inny opis', $this->reload($service)->excerpt);
    }

    // ---------------------------------------------------------------------------------------------
    // Fix 1: duration_minutes belongs to "Cena i czas trwania"
    // ---------------------------------------------------------------------------------------------

    public function test_the_duration_is_saved_with_cena_i_czas_trwania_and_not_with_podstawowe(): void
    {
        $service = $this->baseline('time_slot');
        $component = $this->openEdit($service)
            ->set('data.duration_hours', 2)
            ->set('data.duration_mins', 30)
            ->set('data.name', 'Inna nazwa');
        $component->assertSet('data.duration_minutes', 150);

        $component->call('saveTab', $this->key('podstawowe'))->assertHasNoFormErrors();

        $this->assertSame('Inna nazwa', $this->reload($service)->name);
        $this->assertSame(60, $this->reload($service)->duration_minutes, 'a duration edited in another tab must not be persisted by Podstawowe');

        $component->call('saveTab', $this->key('cena-i-czas-trwania'))->assertHasNoFormErrors();

        $this->assertSame(150, $this->reload($service)->duration_minutes);
        $component->assertSet('data.duration_minutes', 150);
    }

    public function test_cena_i_czas_trwania_without_a_duration_edit_keeps_the_stored_duration(): void
    {
        $service = $this->baseline('time_slot');

        $this->openEdit($service)->set('data.price', 777)->call('saveTab', $this->key('cena-i-czas-trwania'))->assertHasNoFormErrors();

        $this->assertSame(60, $this->reload($service)->duration_minutes);
        $this->assertSame('777.00', (string) $this->reload($service)->price);
    }

    public function test_the_full_save_still_writes_the_duration_edited_in_the_other_tab(): void
    {
        $service = $this->baseline('time_slot');

        $this->saveForm($this->openEdit($service)->set('data.duration_hours', 2)->set('data.duration_mins', 15))->assertHasNoFormErrors();

        $this->assertSame(135, $this->reload($service)->duration_minutes, 'the ownership override must not apply to the full save()');
    }

    // ---------------------------------------------------------------------------------------------
    // Fix 2: stock routing only when quantity_total was part of the saved data
    // ---------------------------------------------------------------------------------------------

    public function test_a_tab_without_the_quantity_field_leaves_the_stock_rows_alone(): void
    {
        $service = $this->baseline('rental');
        $inactive = $this->setStock($service, $this->primary, 4);
        $inactive->forceFill(['is_active' => false])->save();
        $before = $this->stockRows($service);
        $this->assertFalse($before[0]['is_active']);

        foreach (['podstawowe', 'specyfikacja', 'tresc', 'seo-i-konwersja'] as $tab) {
            $this->openEdit($service)->set('data.sort_order', 11)->call('saveTab', $this->key($tab))->assertHasNoFormErrors();
        }

        $this->assertSame($before, $this->stockRows($service), 'only the tab that sends quantity_total may route it into stock (the routing re-activates the row)');
    }

    public function test_a_tab_without_the_quantity_field_does_not_create_the_missing_primary_stock_row(): void
    {
        $service = $this->baseline('rental');
        ServiceLocationStock::withoutGlobalScope('organization')->where('service_id', $service->id)->delete();

        $this->openEdit($service)->set('data.excerpt', 'Inny')->call('saveTab', $this->key('tresc'))->assertHasNoFormErrors();

        $this->assertSame([], $this->stockRows($service));
    }

    public function test_an_inline_stock_edit_made_while_the_form_was_open_survives_a_tab_save_that_is_not_about_stock(): void
    {
        $service = $this->baseline('rental');
        $component = $this->openEdit($service)->set('data.excerpt', 'Inny');

        // The mirror is deliberately NOT recalculated: the stock row is the only carrier of the edit, so a routing
        // of `quantity_total` (4) into it would visibly revert it to 4.
        ServiceLocationStock::withoutGlobalScope('organization')->where('service_id', $service->id)->update(['quantity' => 9]);

        $component->call('saveTab', $this->key('tresc'))->assertHasNoFormErrors();

        $this->assertSame(9, $this->stockRows($service)[0]['quantity']);
        $this->assertSame(4, $this->reload($service)->quantity_total);
    }

    public function test_the_tab_that_does_send_the_quantity_still_routes_it_into_stock(): void
    {
        $service = $this->baseline('rental');

        $this->openEdit($service)->set('data.quantity_total', 11)->call('saveTab', $this->key('cena-i-magazyn'))->assertHasNoFormErrors();

        $this->assertSame([['location_id' => $this->primary->id, 'quantity' => 11, 'is_active' => true]], $this->stockRows($service));
        $this->assertSame(11, $this->reload($service)->quantity_total);
    }

    // ---------------------------------------------------------------------------------------------
    // Derived price, category, uploads, blocks
    // ---------------------------------------------------------------------------------------------

    public function test_a_rental_price_follows_the_stored_daily_rate_until_cena_i_magazyn_is_saved(): void
    {
        $service = $this->baseline('rental');
        $component = $this->openEdit($service)->set('data.price_per_day', 150)->set('data.name', 'Inna nazwa');

        $component->call('saveTab', $this->key('podstawowe'))->assertHasNoFormErrors();

        $row = $this->reload($service);
        $this->assertSame('100.00', (string) $row->price_per_day);
        $this->assertSame('100.00', (string) $row->price, 'price tracks the STORED price_per_day, not the unsaved edit');

        $component->call('saveTab', $this->key('cena-i-magazyn'))->assertHasNoFormErrors();

        $row = $this->reload($service);
        $this->assertSame('150.00', (string) $row->price_per_day);
        $this->assertSame('150.00', (string) $row->price);
    }

    public function test_changing_and_clearing_the_category_persist_through_the_tab(): void
    {
        $service = $this->baseline('rental');
        $other = $this->category('Sprzęt ogrodniczy');

        $component = $this->openEdit($service)->set('data.rental_category_id', $other->id);
        $component->call('saveTab', $this->key('cena-i-magazyn'))->assertHasNoFormErrors();
        $this->assertSame($other->id, $this->reload($service)->rental_category_id);

        $component = $this->openEdit($service)->set('data.rental_category_id', null);
        $component->call('saveTab', $this->key('cena-i-magazyn'))->assertHasNoFormErrors();
        $this->assertNull($this->reload($service)->rental_category_id);
    }

    public function test_after_a_cross_tenant_category_failure_the_next_tab_save_does_not_write_the_category(): void
    {
        $service = $this->baseline('rental');
        $original = $this->reload($service)->rental_category_id;
        $foreign = RentalCategory::factory()->for(Organization::factory()->equipmentRental()->create(), 'organization')->create(['name' => 'Obca', 'slug' => 'obca']);

        $component = $this->openEdit($service)
            ->set('data.rental_category_id', $foreign->id)
            ->set('data.brand', 'Nie zapisana marka')
            ->set('data.name', 'Nazwa z drugiej zakładki');

        $component->call('saveTab', $this->key('cena-i-magazyn'));
        $this->assertTrue($this->hasErrorOn($component, 'data.rental_category_id'));
        $this->assertSame($original, $this->reload($service)->rental_category_id);
        $this->assertSame('Bosch', $this->reload($service)->brand, 'a rejected tab persists none of its fields');

        $component->call('saveTab', $this->key('podstawowe'))->assertHasNoFormErrors();

        $row = $this->reload($service);
        $this->assertSame('Nazwa z drugiej zakładki', $row->name);
        $this->assertSame($original, $row->rental_category_id, 'the rejected category must not ride along with another tab');
        $this->assertSame('Bosch', $row->brand);
    }

    public function test_an_upload_is_not_stored_until_its_own_tab_is_saved(): void
    {
        $service = $this->baseline('rental');
        DB::table('services')->where('id', $service->id)->update(['featured_image' => null]); // a first upload (replacing keeps the old path under set())
        $filesBefore = Storage::disk('public')->allFiles('services/featured');
        $component = $this->openEdit($service)
            ->set('data.featured_image', UploadedFile::fake()->image('hero.jpg', 1920, 1080))
            ->set('data.excerpt', 'Inny');

        $component->call('saveTab', $this->key('tresc'))->assertHasNoFormErrors();

        $this->assertNull($this->reload($service)->featured_image);
        $this->assertSame($filesBefore, Storage::disk('public')->allFiles('services/featured'), 'the upload must stay in temporary storage');

        $component->call('saveTab', $this->key('podstawowe'))->assertHasNoFormErrors();

        $stored = (string) $this->reload($service)->featured_image;
        $this->assertMatchesRegularExpression('#^services/featured/[^/]+\.jpg$#', $stored);
        Storage::disk('public')->assertExists($stored);
    }

    public function test_builder_blocks_round_trip_through_the_content_tab_like_a_full_save(): void
    {
        $cta = [['text' => 'Zadzwoń', 'url' => 'https://example.com/kontakt', 'style' => 'primary']];
        $blocks = [
            ['type' => 'text_block', 'data' => ['content' => '<p>Tekst</p>']],
            ['type' => 'image', 'data' => ['image' => 'services/images/x.jpg', 'alt' => 'Opis zdjęcia']],
            ['type' => 'gallery', 'data' => ['images' => ['services/galleries/a.jpg', 'services/galleries/b.jpg']]],
            ['type' => 'hero', 'data' => ['background_type' => 'gradient', 'title' => 'Tytuł', 'cta_buttons' => $cta, 'overlay_opacity' => 0]],
            ['type' => 'cta_banner', 'data' => ['heading' => 'Nagłówek', 'cta_buttons' => $cta, 'background_orbs' => false]],
            ['type' => 'service_features', 'data' => ['heading' => 'Co zawiera usługa', 'layout' => 'grid']],
            ['type' => 'text_block', 'data' => ['content' => '<p>x</p>', 'unbound_key' => 'keep me']],
            ['type' => 'a_block_type_nobody_registered', 'data' => ['foo' => 'bar', 'nested' => ['a' => 1]]],
        ];
        $viaTab = $this->rentalService(['name' => 'Blocks tab', 'slug' => 'blocks-tab', 'content' => $blocks]);
        $viaSave = $this->rentalService(['name' => 'Blocks save', 'slug' => 'blocks-save', 'content' => $blocks]);

        $this->openEdit($viaTab)->call('saveTab', $this->key('tresc'))->assertHasNoFormErrors();
        $this->saveUnchanged($viaSave);

        $after = $this->reload($viaTab)->content;
        $this->assertBlocksKeepTheirData($blocks, $after);
        $this->assertSame($this->ksortDeep($this->reload($viaSave)->content), $this->ksortDeep($after), 'a tab save and a full save must leave the same blocks');

        $stored = $this->rawRow($viaTab);
        $this->openEdit($viaTab)->call('saveTab', $this->key('tresc'))->assertHasNoFormErrors();
        $this->assertSame($stored, $this->rawRow($viaTab), 'the second save is a true no-op');
    }

    // ---------------------------------------------------------------------------------------------
    // Sequences, access, validation
    // ---------------------------------------------------------------------------------------------

    public function test_two_consecutive_tab_saves_on_one_page_both_persist(): void
    {
        $service = $this->baseline('rental');
        $component = $this->openEdit($service)->set('data.name', 'Pierwsza zmiana')->set('data.meta_title', 'Druga zmiana');

        $component->call('saveTab', $this->key('podstawowe'))->assertHasNoFormErrors();
        $component->call('saveTab', $this->key('seo-i-konwersja'))->assertHasNoFormErrors();

        $row = $this->reload($service);
        $this->assertSame('Pierwsza zmiana', $row->name);
        $this->assertSame('Druga zmiana', $row->meta_title);
    }

    // ---------------------------------------------------------------------------------------------
    // Fix 3: a failed save must not leave its values on the in-memory record
    // ---------------------------------------------------------------------------------------------

    public function test_a_failed_tab_save_does_not_leak_its_values_into_the_next_save_on_the_same_page(): void
    {
        $service = $this->baseline('rental');
        $component = $this->openEdit($service)->set('data.meta_title', 'BOOM')->set('data.name', 'Nazwa z drugiej zakładki');

        $thrown = false;
        Service::updating(function (Service $row) use (&$thrown): void {
            if (! $thrown && $row->meta_title === 'BOOM') {
                $thrown = true;

                throw new RuntimeException('simulated failure before the UPDATE');
            }
        });

        // Livewire re-reads the model on every request, so the leak only exists within ONE request: call the page object twice.
        $page = $component->instance();

        try {
            $page->saveTab($this->key('seo-i-konwersja'));
            $this->fail('the simulated failure did not surface');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertFalse($page->getRecord()->isDirty(), 'the failed tab left its values on the in-memory record');

        $page->saveTab($this->key('podstawowe'));

        $row = $this->reload($service);
        $this->assertSame('Nazwa z drugiej zakładki', $row->name);
        $this->assertSame('Meta początkowy', $row->meta_title, 'the failed tab leaked into the next save');
        $this->assertSame('BOOM', $page->data['meta_title'], 'the form still holds the failed tab\'s edit');
    }

    public function test_after_a_failure_that_comes_after_the_update_the_record_matches_the_database_and_the_next_save_does_not_rewrite_it(): void
    {
        // EditService saves in a transaction, so the failed tab's UPDATE is rolled back. `saved` fires before Eloquent
        // syncs the original, so the record is dirty AND ahead of its "original" at the moment of the throw; the trait
        // reloads it from the DB, which is the truth (here: the row as it was before the failed save).
        // The rollback itself is proven in FilamentSaveTransactionsTest; this test is about memory matching the DB.
        $service = $this->baseline('rental');
        $component = $this->openEdit($service)->set('data.meta_title', 'BOOM')->set('data.name', 'Nazwa z drugiej zakładki');

        $thrown = false;
        Service::saved(function (Service $row) use (&$thrown): void {
            if (! $thrown && $row->meta_title === 'BOOM') {
                $thrown = true;

                throw new RuntimeException('simulated failure after the UPDATE');
            }
        });

        $page = $component->instance();

        try {
            $page->saveTab($this->key('seo-i-konwersja'));
            $this->fail('the simulated failure did not surface');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame('Meta początkowy', $this->reload($service)->meta_title, 'the transaction did not roll the failed tab save back');
        $this->assertFalse($page->getRecord()->isDirty());
        $this->assertSame('Meta początkowy', $page->getRecord()->meta_title, 'the in-memory record must match the database after a failure');

        $updates = [];
        DB::listen(function ($query) use (&$updates): void {
            // Engine-agnostic: SQLite quotes `update "services"`, MySQL (CI) `` update `services` ``.
            if (preg_match('/^update\s+[`"]?services[`"]?\s/i', $query->sql) === 1) {
                $updates[] = $query->sql;
            }
        });

        $page->saveTab($this->key('podstawowe'));

        $this->assertSame('Nazwa z drugiej zakładki', $this->reload($service)->name);
        $this->assertCount(1, $updates);
        $this->assertStringNotContainsString('meta_title', $updates[0], 'the next tab save rewrote the failed tab\'s column');
    }

    // ---------------------------------------------------------------------------------------------
    // Legacy rows, spoofed type, misconfiguration, access
    // ---------------------------------------------------------------------------------------------

    #[DataProvider('types')]
    public function test_a_tab_save_normalises_a_legacy_row_exactly_like_a_full_save(string $type): void
    {
        // Model `saving` hooks (NormalizesEmptyJsonToNull, SyncsRentalPriceWithDailyRate) act on the WHOLE model, so a row
        // written before them is normalised by ANY save - also by one for another tab. Same result as a full save.
        $legacy = function (string $suffix) use ($type): Service {
            $service = $this->baseline($type, $suffix);
            DB::table('services')->where('id', $service->id)->update(
                ['features' => '[]', 'body' => '<p></p>'] + ($type === 'rental' ? ['price' => 77] : []),
            );

            return $service;
        };
        $ignore = ['id', 'slug', 'name', 'created_at'];

        $full = $legacy('full');
        $this->saveForm($this->openEdit($full))->assertHasNoFormErrors();
        $expected = $this->decodedRow($this->rawRow($full), $ignore);

        $this->assertNull($expected['features'], 'precondition: a full save normalises the legacy features');
        $this->assertNull($expected['body']);
        if ($type === 'rental') {
            $this->assertEquals(100, $expected['price']);
        }

        foreach ($type === 'rental' ? self::RENTAL_TABS : self::SLOT_TABS as $tab) {
            $row = $legacy("tab-{$tab}");
            $this->openEdit($row)->call('saveTab', $this->key($tab))->assertHasNoFormErrors();

            $this->assertSame($expected, $this->decodedRow($this->rawRow($row), $ignore), "saving `{$tab}` on a legacy row differs from a full save");
        }
    }
}
