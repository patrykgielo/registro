<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\RentalStatus;
use App\Enums\ServiceUnitStatus;
use App\Exceptions\BranchClosedException;
use App\Filament\Resources\Locations\LocationResource;
use App\Filament\Resources\Locations\Pages\CloseLocation;
use App\Filament\Resources\Locations\Pages\EditLocation;
use App\Filament\Resources\Locations\Pages\ListLocations;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\RentalResource;
use App\Filament\Resources\RentalResource\Pages\CreateRental;
use App\Filament\Resources\RentalResource\Pages\EditRental;
use App\Filament\Resources\ServiceResource\Pages\EditService;
use App\Filament\Resources\ServiceResource\RelationManagers\LocationStocksRelationManager;
use App\Filament\Resources\ServiceResource\RelationManagers\UnitsRelationManager;
use App\Models\Location;
use App\Models\Organization;
use App\Models\ServiceLocationStock;
use App\Services\TenantObligationService;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Organizations\Concerns\BuildsBranches;
use Tests\TestCase;

class CloseLocationPageTest extends TestCase
{
    use BuildsBranches;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildCompany();
    }

    private function page(?object $branch = null): Testable
    {
        return Livewire::test(CloseLocation::class, ['record' => ($branch ?? $this->south)->slug]);
    }

    /** What a button press or a hand-made request does: the action by its name. */
    private function press(Testable $page, string $action, array $arguments = []): Testable
    {
        $page->call('mountAction', $action, $arguments);

        // A confirmation window waits for the second click.
        if ($page->instance()->getMountedAction() !== null) {
            $page->call('callMountedAction');
        }

        return $page;
    }

    /** The button that closes is live only when the page finds the branch empty and finished. */
    private function assertCloseOffered(bool $offered, Testable $page): Testable
    {
        $this->assertSame($offered, preg_match('/wire:click="mountAction\([^"]*close/', $page->html()) === 1);

        return $page;
    }

    private function onEditPage(string $action): TestAction
    {
        return TestAction::make($action)->schemaComponent('branch-closing', schema: 'content');
    }

    /** @return array<int, \App\Models\Service> three products kept in the branch being closed */
    private function threeProducts(): array
    {
        return array_map(function (string $name) {
            $product = $this->product($name);
            $this->typed($product, $this->south, 1);

            return $product;
        }, ['Agregat', 'Betoniarka', 'Cykliniarka']);
    }

    private function decide(Testable $page, int $serviceId, mixed $choice): Testable
    {
        $page->set("targets.{$serviceId}", (string) $choice);

        return $this->press($page, 'decide', ['service' => $serviceId]);
    }

    public function test_a_pause_the_model_refuses_is_a_message(): void
    {
        $page = $this->page($this->north);

        // The other branches are switched off between the page's own check and the write.
        Location::saving(function (Location $saving): void {
            DB::table('locations')->where('id', '!=', $saving->id)->update(['is_active' => false]);
        });

        $this->press($page, 'pause')->assertNotified('To jedyny aktywny oddział. Najpierw włącz albo dodaj inny.');

        $this->assertTrue($this->north->refresh()->is_active);
    }

    public function test_move_all_takes_only_a_branch(): void
    {
        $product = $this->product('Betoniarka');
        $this->typed($product, $this->south, 3);

        $page = $this->page()->set('moveAllTarget', 'withdraw');
        $this->press($page, 'moveAll')->assertNotified('Wybierz oddział.');

        $this->assertSame(3, $this->stockAt($product, $this->south));
        $this->assertSame(3, $this->total($product));
    }

    public function test_admin_and_super_admin_open_the_page_and_staff_does_not(): void
    {
        $this->page()->assertOk()->assertSee('Zamknij oddział: Południe');

        $this->actingAs($this->member('super-admin'));
        $this->page()->assertOk();

        $this->actingAs($this->member('staff'));
        $this->page()->assertForbidden();
    }

    public function test_a_branch_name_is_escaped_once(): void
    {
        $this->south->update(['name' => 'Sklep & "Magazyn"']);

        $this->page($this->south->refresh())
            ->assertSeeHtml('Sklep &amp; &quot;Magazyn&quot;')
            ->assertDontSeeHtml('&amp;amp;');

        $this->markClosed($this->south);

        $this->page($this->south)
            ->assertSee('Oddział Sklep & "Magazyn" jest zamknięty')
            ->assertDontSeeHtml('&amp;amp;');
    }

    public function test_the_page_answers_at_its_address(): void
    {
        $this->assertStringEndsWith(
            "/admin/locations/{$this->south->slug}/close",
            LocationResource::getUrl('close', ['record' => $this->south]),
        );
    }

    public function test_another_companys_branch_is_not_found(): void
    {
        $foreignOrg = Organization::factory()->equipmentRental()->create();
        $this->branch('Cudzy główny', [], $foreignOrg);
        $foreign = $this->branch('Cudzy', ['is_active' => false, 'slug' => 'cudzy-oddzial'], $foreignOrg);

        $this->expectException(ModelNotFoundException::class);

        $this->page($foreign);
    }

    public function test_the_edit_page_leads_to_it_from_under_the_form(): void
    {
        $page = Livewire::test(EditLocation::class, ['record' => $this->south->slug])
            ->assertActionExists($this->onEditPage('closeBranch'))
            ->assertActionHasUrl($this->onEditPage('closeBranch'), LocationResource::getUrl('close', ['record' => $this->south]))
            ->assertSeeHtmlInOrder(['wire:submit="save"', 'Zamknięcie zabiera oddział ze strony', 'Zamknij oddział']);

        $this->assertSame([], $page->instance()->getCachedHeaderActions());
    }

    public function test_an_active_branch_is_offered_a_pause_and_nothing_else(): void
    {
        $product = $this->product('Myjka');
        $this->typed($product, $this->north, 2);

        $page = $this->page($this->north)
            ->assertSee('Wstrzymaj nowe zamówienia')
            ->assertDontSee('Myjka');
        $this->assertCloseOffered(false, $page);

        $this->decide($page, $product->id, $this->main->id);
        $this->assertSame(2, $this->stockAt($product, $this->north));

        $this->press($page, 'pause');

        $this->assertFalse($this->north->refresh()->is_active);
        $page->assertSee('Wszystkie zamówienia są zakończone')->assertSee('Myjka');
    }

    public function test_the_primary_branch_is_told_what_to_do_first(): void
    {
        $page = $this->page($this->main)
            ->assertSee('Oddziału głównego nie zamkniesz')
            ->assertDontSee('Wstrzymaj nowe zamówienia');
        $this->assertCloseOffered(false, $page);

        $this->press($page, 'pause');
        $this->press($page, 'close');

        $this->assertTrue($this->main->refresh()->is_active);
        $this->assertNull($this->main->closed_at);
    }

    public function test_unfinished_business_shows_counts_and_ready_lists_only(): void
    {
        $product = $this->product('Zagęszczarka');
        $this->typed($product, $this->south, 2);
        $this->order('confirmed', $this->south);
        $this->order('paid', $this->north, $this->south);
        $this->order('confirmed', null);
        $this->rental('confirmed', $this->south);

        $page = $this->page()
            ->assertSee('Nowe zamówienia są wstrzymane')
            ->assertSee('Niezakończone zamówienia: 2, wypożyczenia: 1')
            ->assertSee('Zamówienia bez przypisanego oddziału w całej firmie: 1')
            ->assertSee(OrderResource::unfinishedOrdersUrl($this->south))
            ->assertSee(RentalResource::unfinishedRentalsUrl($this->south))
            ->assertDontSee('Zagęszczarka');
        $this->assertCloseOffered(false, $page);
    }

    public function test_hand_made_requests_change_nothing_while_business_is_unfinished(): void
    {
        $product = $this->product('Zagęszczarka');
        $this->typed($product, $this->south, 2);
        $this->order('confirmed', $this->south);

        $page = $this->page();

        $this->decide($page, $product->id, $this->north->id);
        $this->decide($page, $product->id, 'withdraw');
        $page->set('moveAllTarget', (string) $this->north->id);
        $this->press($page, 'moveAll');
        $this->press($page, 'close');

        $this->assertSame(2, $this->stockAt($product, $this->south));
        $this->assertSame(2, $this->total($product));
        $this->assertNull($this->south->refresh()->closed_at);
    }

    public function test_the_whole_way_from_equipment_to_a_closed_branch(): void
    {
        $moved = $this->product('Agregat');
        $this->unit($moved, $this->south, 'AG1');
        $this->unit($moved, $this->south, 'AG2', ServiceUnitStatus::Maintenance);
        $withdrawn = $this->product('Betoniarka');
        $this->typed($withdrawn, $this->south, 3);

        $page = $this->page()
            ->assertSee('Wszystkie zamówienia są zakończone')
            ->assertSee('2 szt., w tym 1 w serwisie')
            ->assertSee('3 szt.')
            ->assertSee('Zostało do decyzji: 2');
        $this->assertCloseOffered(false, $page);

        $this->decide($page, $moved->id, $this->north->id)
            ->assertSee('Przeniesiono: Północ')
            ->assertSee('Zostało do decyzji: 1');

        $this->decide($page, $withdrawn->id, 'withdraw')
            ->assertSee('Wycofano z firmy')
            ->assertSee('Oddział jest pusty. Zamknięcie możesz później cofnąć.');
        $this->assertCloseOffered(true, $page);

        $this->press($page, 'close')->assertRedirect(LocationResource::getUrl('index'));

        $this->assertNotNull($this->south->refresh()->closed_at);
        $this->assertSame(1, $this->total($moved));
        $this->assertSame(0, $this->total($withdrawn));
    }

    public function test_a_move_takes_one_click(): void
    {
        $product = $this->product('Betoniarka');
        $this->typed($product, $this->south, 3);

        $page = $this->page()->set("targets.{$product->id}", (string) $this->north->id)
            ->call('mountAction', 'decide', ['service' => $product->id]);

        $this->assertNull($page->instance()->getMountedAction());
        $this->assertSame(3, $this->stockAt($product, $this->north));
    }

    public function test_withdrawing_and_closing_ask_first(): void
    {
        $product = $this->product('Betoniarka');
        $this->typed($product, $this->south, 3);

        $page = $this->page()->set("targets.{$product->id}", 'withdraw')
            ->call('mountAction', 'decide', ['service' => $product->id]);

        $this->assertNotNull($page->instance()->getMountedAction());
        $this->assertSame(3, $this->stockAt($product, $this->south));

        $page->call('callMountedAction');
        $this->assertSame(0, $this->stockAt($product, $this->south));

        $page->call('mountAction', 'close');
        $this->assertNotNull($page->instance()->getMountedAction());
        $this->assertNull($this->south->refresh()->closed_at);
    }

    public function test_nothing_chosen_moves_nothing(): void
    {
        $product = $this->product('Betoniarka');
        $this->typed($product, $this->south, 3);

        $page = $this->page();
        $this->press($page, 'decide', ['service' => $product->id]);
        $this->press($page, 'moveAll');

        $this->assertSame(3, $this->stockAt($product, $this->south));
    }

    public function test_move_all_takes_every_product(): void
    {
        $first = $this->product('Agregat');
        $this->unit($first, $this->south, 'AG1');
        $second = $this->product('Betoniarka');
        $this->typed($second, $this->south, 3);

        $page = $this->page()->set('moveAllTarget', (string) $this->north->id);
        $this->press($page, 'moveAll')->assertSee('Oddział jest pusty');

        $this->assertSame(1, $this->stockAt($first, $this->north));
        $this->assertSame(3, $this->stockAt($second, $this->north));
    }

    public function test_a_double_click_and_a_stale_tab_move_once(): void
    {
        $product = $this->product('Betoniarka');
        $this->typed($product, $this->south, 3);
        $this->typed($product, $this->north, 1);

        $stale = $this->page();
        $page = $this->page();

        $this->decide($page, $product->id, $this->north->id);
        $this->decide($page, $product->id, $this->north->id);
        $this->decide($stale, $product->id, $this->main->id);

        $this->assertSame(4, $this->stockAt($product, $this->north));
        $this->assertSame(0, $this->stockAt($product, $this->main));
        $this->assertSame(4, $this->total($product));
    }

    public function test_a_target_that_changed_after_the_page_opened_is_refused(): void
    {
        $product = $this->product('Betoniarka');
        $this->typed($product, $this->south, 3);

        $page = $this->page();
        $this->north->update(['is_active' => false]);
        $this->decide($page, $product->id, $this->north->id);
        $this->decide($page, $product->id, $this->south->id);

        $this->markClosed($this->north);
        $this->decide($page, $product->id, $this->north->id);

        $this->assertSame(3, $this->stockAt($product, $this->south));
        $this->assertSame(0, $this->stockAt($product, $this->north));
    }

    public function test_a_foreign_product_or_branch_in_the_request_changes_nothing(): void
    {
        $product = $this->product('Betoniarka');
        $this->typed($product, $this->south, 3);

        $foreignOrg = Organization::factory()->equipmentRental()->create();
        $foreignBranch = $this->branch('Cudzy', [], $foreignOrg);
        $foreignProduct = $this->product('Cudzy sprzęt', $foreignOrg);
        $this->typed($foreignProduct, $foreignBranch, 5);

        $page = $this->page();
        $this->decide($page, $foreignProduct->id, $this->north->id);
        $this->decide($page, $product->id, $foreignBranch->id);

        $this->assertSame(3, $this->stockAt($product, $this->south));
        $this->assertSame(0, $this->stockAt($product, $foreignBranch));
        $this->assertSame(5, $this->total($foreignProduct));
        $this->assertSame(1, ServiceLocationStock::withoutGlobalScope('organization')->where('service_id', $foreignProduct->id)->count());
    }

    public function test_a_role_taken_away_stops_the_open_page(): void
    {
        $product = $this->product('Betoniarka');
        $this->typed($product, $this->south, 3);

        $page = $this->page()->set("targets.{$product->id}", (string) $this->north->id);

        $this->admin->syncRoles(['staff']);

        $page->call('mountAction', 'decide', ['service' => $product->id])->assertForbidden();

        $this->assertSame(3, $this->stockAt($product, $this->south));
    }

    public function test_closing_reports_what_came_in_since_the_page_opened(): void
    {
        $page = $this->page();
        $this->assertCloseOffered(true, $page);

        $this->rental('confirmed', $this->south);
        $this->press($page, 'close')->assertNotified('Niezakończone zamówienia: 0, wypożyczenia: 1.');

        $this->assertNull($this->south->refresh()->closed_at);
    }

    public function test_the_list_hides_closed_branches_until_asked(): void
    {
        $this->markClosed($this->south);

        Livewire::test(ListLocations::class)
            ->assertCanSeeTableRecords([$this->main, $this->north])
            ->assertCanNotSeeTableRecords([$this->south])
            ->filterTable('closed', true)
            ->assertCanSeeTableRecords([$this->south])
            ->assertCanNotSeeTableRecords([$this->main, $this->north])
            ->assertSee('Zamknięty')
            ->assertTableActionHidden('promoteToPrimary', $this->south);
    }

    public function test_reopening_from_the_list(): void
    {
        $this->markClosed($this->south);

        Livewire::test(ListLocations::class)
            ->filterTable('closed', true)
            ->callTableAction('reopen', $this->south);

        $this->south->refresh();
        $this->assertNull($this->south->closed_at);
        $this->assertFalse($this->south->is_active);
    }

    public function test_a_closed_branch_cannot_be_switched_on_from_its_form(): void
    {
        $this->markClosed($this->south);

        Livewire::test(EditLocation::class, ['record' => $this->south->slug])
            ->assertFormFieldIsDisabled('is_active')
            ->assertDontSee('Zamknij oddział')
            ->assertSee('Otwórz ponownie')
            ->fillForm(['is_active' => true])
            ->call('save');

        $this->assertFalse($this->south->refresh()->is_active);
        $this->assertNotNull($this->south->closed_at);
    }

    public function test_a_closed_branch_is_not_offered_for_a_rental(): void
    {
        $closed = $this->markClosed($this->branch('Zamknięty'));

        Livewire::test(CreateRental::class)->assertFormFieldExists(
            'location_id',
            fn ($field): bool => ! array_key_exists($closed->id, $field->getOptions())
                && array_key_exists($this->north->id, $field->getOptions()),
        );
    }

    public function test_reviving_a_cancelled_rental_of_a_closed_branch_is_refused_in_plain_words(): void
    {
        $rental = $this->rental('cancelled', $this->south);
        $this->markClosed($this->south);

        Livewire::test(EditRental::class, ['record' => $rental->getRouteKey()])
            ->fillForm([
                'status' => RentalStatus::Confirmed->value,
                'start_date' => now()->addDays(3)->toDateString(),
                'end_date' => now()->addDays(4)->toDateString(),
            ])
            ->call('save')
            ->assertNotified();

        $this->assertSame(RentalStatus::Cancelled, $rental->refresh()->status);
    }

    public function test_the_list_leads_to_closing_where_delete_was(): void
    {
        Livewire::test(ListLocations::class)
            ->assertTableActionVisible('closeBranch', $this->south)
            ->assertTableActionHasUrl('closeBranch', LocationResource::getUrl('close', ['record' => $this->south]), $this->south);

        $this->markClosed($this->south);

        Livewire::test(ListLocations::class)
            ->filterTable('closed', true)
            ->assertTableActionHidden('closeBranch', $this->south);
    }

    public function test_the_order_list_shows_exactly_what_the_page_counted(): void
    {
        $counted = [
            $this->order('confirmed', $this->south),
            $this->order('paid', $this->main, $this->south),
            $this->order('confirmed', $this->south, $this->north),
        ];
        $other = $this->order('confirmed', $this->main, $this->north);
        $finished = $this->order('completed', $this->south);

        $this->page()->assertSee('Niezakończone zamówienia: 3');

        Livewire::test(ListOrders::class)
            ->filterTable('pickup_location_id', $this->south->id)
            ->filterTable('status', TenantObligationService::IN_FLIGHT_ORDER_STATUSES)
            ->assertCanSeeTableRecords($counted)
            ->assertCanNotSeeTableRecords([$other, $finished]);
    }

    public function test_a_decided_product_keeps_its_place(): void
    {
        [, $middle] = $this->threeProducts();

        $page = $this->page();
        $this->decide($page, $middle->id, $this->north->id)
            ->assertSeeHtmlInOrder(['Agregat', 'Betoniarka', 'Przeniesiono: Północ', 'Cykliniarka'])
            ->assertSeeHtml('wire:key="product-'.$middle->id.'"')
            ->assertDontSeeHtml('targets.'.$middle->id);
    }

    public function test_every_decision_is_announced_and_moves_the_focus(): void
    {
        [$first, $middle, $last] = $this->threeProducts();

        $page = $this->page()->assertSeeHtml('role="status"');

        $this->decide($page, $first->id, $this->north->id)
            ->assertNotified('Agregat: przeniesiono (Północ)')
            ->assertDispatched('close-branch-focus', id: "close-branch-target-{$middle->id}");

        $this->decide($page, $last->id, 'withdraw')
            ->assertNotified('Cykliniarka: wycofano z firmy')
            ->assertDispatched('close-branch-focus', id: "close-branch-target-{$middle->id}");

        $this->decide($page, $middle->id, $this->north->id)
            ->assertDispatched('close-branch-focus', id: 'close-branch-submit')
            ->assertSeeHtml('id="close-branch-submit"');
    }

    public function test_moving_everything_is_announced_once(): void
    {
        $this->threeProducts();

        $page = $this->page()->set('moveAllTarget', (string) $this->north->id);

        $this->press($page, 'moveAll')
            ->assertNotified('Przeniesiono: Północ. Liczba produktów: 3.')
            ->assertNotNotified('Agregat: przeniesiono (Północ)')
            ->assertDispatched('close-branch-focus', id: 'close-branch-submit');
    }

    public function test_moving_everything_asks_first(): void
    {
        [$first] = $this->threeProducts();

        $page = $this->page()->set('moveAllTarget', (string) $this->north->id)->call('mountAction', 'moveAll');

        $window = $page->instance()->getMountedAction();
        $this->assertNotNull($window);
        $this->assertSame(
            'Liczba produktów: 3. Trafią do oddziału Północ. Dotyczy to także produktów, przy których w wierszu wybrano coś innego.',
            (string) $window->getModalDescription(),
        );
        $this->assertSame(1, $this->stockAt($first, $this->south));
    }

    public function test_the_withdrawal_window_names_the_product_and_the_count(): void
    {
        $typed = $this->product('Betoniarka');
        $this->typed($typed, $this->south, 3);
        $tracked = $this->product('Agregat');
        $this->unit($tracked, $this->south, 'AG1');

        $window = fn (int $serviceId) => $this->page()
            ->set("targets.{$serviceId}", 'withdraw')
            ->call('mountAction', 'decide', ['service' => $serviceId])
            ->instance()->getMountedAction();

        $this->assertSame('Wycofać z firmy: Betoniarka (3 szt.)?', (string) $window($typed->id)->getModalHeading());
        $this->assertSame(
            'Tego sprzętu nie będzie już można wypożyczyć. Liczba sztuk w tym oddziale spadnie do zera.',
            (string) $window($typed->id)->getModalDescription(),
        );
        $this->assertStringContainsString('Egzemplarze zostaną w historii', (string) $window($tracked->id)->getModalDescription());
    }

    public function test_each_confirm_button_has_its_own_name(): void
    {
        $this->threeProducts();

        $this->page()
            ->assertSeeHtml('aria-label="Zatwierdź: Agregat"')
            ->assertSeeHtml('aria-label="Zatwierdź: Betoniarka"');
    }

    public function test_closing_returns_to_the_list_and_says_so(): void
    {
        $page = $this->page();

        $this->press($page, 'close')
            ->assertRedirect(LocationResource::getUrl('index'))
            ->assertNotified(Notification::make()
                ->success()
                ->title('Oddział Południe jest zamknięty')
                ->body('Nie widać go na stronie ani w codziennej pracy. Stare zamówienia nadal go pokazują.'));

        $closed = $this->page($this->south->refresh())->assertSeeHtml('href="'.LocationResource::getUrl('index').'"');

        $this->assertSame('Oddział zamknięty: Południe', $closed->instance()->getTitle());
    }

    public function test_reopening_asks_and_answers_the_same_everywhere(): void
    {
        $places = [
            'list' => fn () => Livewire::test(ListLocations::class)->filterTable('closed', true)->mountTableAction('reopen', $this->south),
            'edit' => fn () => Livewire::test(EditLocation::class, ['record' => $this->south->slug])->mountAction($this->onEditPage('reopen')),
            'close' => fn () => $this->page()->call('mountAction', 'reopen'),
        ];

        foreach ($places as $place => $open) {
            $this->markClosed($this->south->refresh());

            $page = $open();
            $window = $page->instance()->getMountedAction();
            $this->assertNotNull($window, $place);
            $this->assertStringContainsString('włącz „Aktywna” i dodaj sprzęt', (string) $window->getModalDescription(), $place);
            $this->assertNotNull($this->south->refresh()->closed_at, $place);

            $page->call('callMountedAction')->assertNotified('Oddział Południe otwarty ponownie');

            $this->assertNull($this->south->refresh()->closed_at, $place);
        }
    }

    public function test_the_primary_branch_is_pointed_to_the_list(): void
    {
        $this->page($this->main)
            ->assertSee('Ustaw jako główną')
            ->assertSeeHtml('href="'.LocationResource::getUrl('index').'"')
            ->assertDontSee('aktywnego')
            ->assertDontSeeHtml('close-branch-footer');

        $this->markClosed($this->north);
        $this->markClosed($this->south);

        $this->page($this->main)
            ->assertSee('To jedyny oddział firmy, więc nie można go zamknąć.')
            ->assertDontSee('Ustaw jako główną');
    }

    public function test_a_paused_branch_says_how_to_resume(): void
    {
        $this->page()
            ->assertSee('Aby znów przyjmować zamówienia, włącz „Aktywna” w')
            ->assertSeeHtml('href="'.LocationResource::getUrl('edit', ['record' => $this->south]).'"');

        $this->page($this->north)->assertDontSee('Aby znów przyjmować zamówienia');
    }

    public function test_the_footer_says_why_the_button_is_off(): void
    {
        $this->page($this->north)->assertSee('Najpierw wstrzymaj nowe zamówienia.');
    }

    public function test_the_footer_of_the_only_active_branch_says_what_to_do(): void
    {
        $this->main->update(['is_active' => false]);

        $this->page($this->north)->assertSee('Najpierw włącz albo dodaj inny oddział.');
    }

    public function test_an_empty_branch_says_so(): void
    {
        $this->page()
            ->assertSee('W tym oddziale nie ma sprzętu.')
            ->assertDontSee('O całym sprzęcie');

        $product = $this->product('Betoniarka');
        $this->typed($product, $this->south, 1);
        $page = $this->page();

        $this->decide($page, $product->id, $this->north->id)
            ->assertSee('O całym sprzęcie już zdecydowano.')
            ->assertDontSee('W tym oddziale nie ma sprzętu.');
    }

    public function test_orders_without_a_branch_are_a_side_note(): void
    {
        $this->order('confirmed', null);

        $this->page()->assertSeeHtml('<p class="close-branch-note">Zamówienia bez przypisanego oddziału');
    }

    public function test_a_unit_form_names_its_closed_branch(): void
    {
        $product = $this->product('Agregat');
        $unit = $this->unit($product, $this->south, 'AG1', ServiceUnitStatus::Retired);
        $this->markClosed($this->south);

        $units = Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditService::class])
            ->mountTableAction('edit', $unit);

        $options = $units->instance()->getSchema('mountedActionSchema0')->getFlatFields()['location_id']->getOptions();

        $this->assertSame('Południe (zamknięty)', $options[$this->south->id]);
        $this->assertSame('Północ', $options[$this->north->id]);
    }

    public function test_the_trail_names_the_branch(): void
    {
        $this->assertSame(
            ['Lokalizacje', 'Południe', 'Zamknij oddział'],
            array_values($this->page()->instance()->getBreadcrumbs()),
        );
    }

    public function test_the_units_tab_turns_a_refusal_into_a_message(): void
    {
        $product = $this->product('Agregat');
        $unit = $this->unit($product, $this->south, 'AG1', ServiceUnitStatus::Retired);
        $this->markClosed($this->south);

        Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditService::class])
            ->callTableAction('edit', $unit, data: ['status' => ServiceUnitStatus::Available->value])
            ->assertNotified((new BranchClosedException)->getMessage());

        $this->assertSame(ServiceUnitStatus::Retired, $unit->refresh()->status);
    }

    public function test_the_stock_column_turns_a_refusal_into_a_message(): void
    {
        $product = $this->product('Betoniarka');
        $this->typed($product, $this->south, 0);
        $row = ServiceLocationStock::query()->where('location_id', $this->south->id)->sole();

        $tab = Livewire::test(LocationStocksRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditService::class]);

        // Closed after the tab has read the row and before it writes it.
        ServiceLocationStock::retrieved(fn () => DB::table('locations')
            ->where('id', $this->south->id)
            ->update(['is_active' => false, 'closed_at' => now()]));

        $tab->call('updateTableColumnState', 'quantity', (string) $row->id, 4)
            ->assertNotified((new BranchClosedException)->getMessage());

        $this->assertSame(0, $this->stockAt($product, $this->south));
    }

    public function test_equipment_tabs_leave_the_closed_branch_out(): void
    {
        $product = $this->product('Agregat');
        $this->typed($product, $this->north, 1);
        $this->typed($product, $this->south, 0);
        $this->markClosed($this->south);

        $closedRow = ServiceLocationStock::query()->where('location_id', $this->south->id)->sole();
        $openRow = ServiceLocationStock::query()->where('location_id', $this->north->id)->sole();

        Livewire::test(LocationStocksRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditService::class])
            ->assertCanSeeTableRecords([$openRow])
            ->assertCanNotSeeTableRecords([$closedRow]);

        $units = Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditService::class]);
        $offered = $units->instance()->getTableFiltersForm()->getFlatFields(withHidden: true)['location_id.value']->getOptions();

        $this->assertArrayHasKey($this->north->id, $offered);
        $this->assertArrayNotHasKey($this->south->id, $offered);
    }
}
