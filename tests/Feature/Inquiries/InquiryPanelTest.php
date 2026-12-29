<?php

declare(strict_types=1);

namespace Tests\Feature\Inquiries;

use App\Enums\InquiryStatus;
use App\Filament\Resources\Inquiries\InquiryResource;
use App\Filament\Resources\Inquiries\Pages\ListInquiries;
use App\Filament\Resources\Inquiries\Pages\ViewInquiry;
use App\Models\Inquiry;
use App\Models\Organization;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class InquiryPanelTest extends TestCase
{
    use CreatesInquiryTenants;
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = $this->organization('zap');
        $this->setting($this->org, 'checkout.inquiry_email', 'biuro@example.com');
        $this->admin = $this->admin();

        session(['tenant_id' => $this->org->id]);
        $this->actingAs($this->admin);
    }

    /** @param array<string, mixed> $state */
    private function inquiry(array $state = [], ?Organization $organization = null): Inquiry
    {
        return Inquiry::factory()->create($state + ['organization_id' => ($organization ?? $this->org)->id]);
    }

    public function test_the_list_shows_own_inquiries_in_tabs_with_counts(): void
    {
        $new = $this->inquiry();
        $working = Inquiry::factory()->inProgress()->create(['organization_id' => $this->org->id]);
        $closed = Inquiry::factory()->closed()->create(['organization_id' => $this->org->id]);
        $foreign = $this->inquiry(organization: $this->organization('inna'));

        $list = Livewire::test(ListInquiries::class)
            ->assertCanSeeTableRecords([$new, $working, $closed])
            ->assertCanNotSeeTableRecords([$foreign]);

        $tabs = $list->instance()->getTabs();
        $this->assertSame('1', (string) $tabs['new']->getBadge());
        $this->assertSame('1', (string) $tabs['in_progress']->getBadge());

        $list->set('activeTab', 'closed')
            ->assertCanSeeTableRecords([$closed])
            ->assertCanNotSeeTableRecords([$new, $working]);
    }

    public function test_search_covers_customer_and_product(): void
    {
        // Both e-mails are set: a random one can contain the searched surname.
        $anna = $this->inquiry(['name' => 'Anna Nowak', 'email' => 'anna@example.com', 'service_name' => 'Koparka']);
        $piotr = $this->inquiry(['name' => 'Piotr Lis', 'email' => 'piotr@example.com', 'service_name' => 'Rusztowanie']);

        Livewire::test(ListInquiries::class)
            ->searchTable('Nowak')
            ->assertCanSeeTableRecords([$anna])
            ->assertCanNotSeeTableRecords([$piotr])
            ->searchTable('Ruszto')
            ->assertCanSeeTableRecords([$piotr])
            ->assertCanNotSeeTableRecords([$anna]);
    }

    public function test_the_list_warns_only_when_no_real_address_is_set(): void
    {
        Livewire::test(ListInquiries::class)->assertDontSee('Powiadomienia o zapytaniach nie są wysyłane');

        $this->setting($this->org, 'checkout.inquiry_email', '');
        $this->setting($this->org, 'email.from_address', 'noreply@registro.local');

        Livewire::test(ListInquiries::class)
            ->assertSee('Powiadomienia o zapytaniach nie są wysyłane')
            ->assertSee('Ustaw adres');
    }

    public function test_the_view_page_shows_the_inquiry_and_a_safe_reply_link(): void
    {
        $inquiry = $this->inquiry(['email' => 'jan+a&b@example.com', 'service_name' => 'Koparka & spółka']);

        Livewire::test(ViewInquiry::class, ['record' => $inquiry->id])
            ->assertSee($inquiry->name)
            ->assertSee('Widzi ją tylko Twój zespół')
            ->assertSee('Zapisz notatkę')
            ->assertSeeHtml('wire:model="note"')
            ->assertSeeHtml('wire:model.live="status"')
            ->assertActionHasUrl('reply', 'mailto:jan%2Ba%26b@example.com?subject='.rawurlencode('Odpowiedź na zapytanie: Koparka & spółka'));
    }

    public function test_the_message_keeps_its_line_breaks_and_stays_escaped(): void
    {
        $inquiry = $this->inquiry(['message' => "Pierwsza <b>linia</b>\nDruga linia"]);

        Livewire::test(ViewInquiry::class, ['record' => $inquiry->id])
            ->assertSeeHtml("Pierwsza &lt;b&gt;linia&lt;/b&gt;<br />\nDruga linia")
            ->assertDontSeeHtml('<b>linia</b>')
            ->assertDontSeeHtml('white-space: pre-line');
    }

    public function test_status_changes_record_the_first_change_and_the_closing(): void
    {
        $inquiry = $this->inquiry();
        $page = Livewire::test(ViewInquiry::class, ['record' => $inquiry->id]);

        $this->travel(2)->hours();
        $page->set('status', 'in_progress');
        $inquiry->refresh();
        $this->assertSame(InquiryStatus::InProgress, $inquiry->status);
        $this->assertSame($this->admin->id, $inquiry->first_status_changed_by);
        $this->assertNull($inquiry->closed_at);
        $first = $inquiry->first_status_change_at->toDateTimeString();

        $this->travel(1)->hours();
        $page->set('status', 'closed');
        $inquiry->refresh();
        $this->assertNotNull($inquiry->closed_at);
        $this->assertSame($first, $inquiry->first_status_change_at->toDateTimeString());

        $page->set('status', 'new');
        $this->assertNull($inquiry->refresh()->closed_at);
        $this->assertSame(InquiryStatus::New, $inquiry->status);

        $page->set('status', 'nonsense')->assertSet('status', 'new');
        $this->assertSame(InquiryStatus::New, $inquiry->refresh()->status);
    }

    public function test_the_internal_note_is_saved(): void
    {
        $inquiry = $this->inquiry();

        Livewire::test(ViewInquiry::class, ['record' => $inquiry->id])
            ->set('note', 'Zadzwonić po 15')
            ->callAction(TestAction::make('saveNote')->schemaComponent(schema: 'infolist'))
            ->assertHasNoErrors();

        $this->assertSame('Zadzwonić po 15', $inquiry->refresh()->internal_note);
    }

    public function test_one_inquiry_can_be_deleted_and_there_is_no_bulk_or_edit(): void
    {
        $inquiry = $this->inquiry();

        $this->assertFalse(InquiryResource::canDeleteAny());
        $this->assertFalse(InquiryResource::canCreate());
        $this->assertFalse(InquiryResource::canEdit($inquiry));
        $this->assertSame(['index', 'view'], array_keys(InquiryResource::getPages()));

        Livewire::test(ViewInquiry::class, ['record' => $inquiry->id])->callAction(DeleteAction::class);

        $this->assertDatabaseMissing('inquiries', ['id' => $inquiry->id]);
    }

    public function test_another_companys_inquiry_cannot_be_opened(): void
    {
        $foreign = $this->inquiry(organization: $this->organization('inna'));

        $this->assertFalse(InquiryResource::canView($foreign));
        $this->assertFalse(InquiryResource::canDelete($foreign));
        $this->expectException(ModelNotFoundException::class);

        Livewire::test(ViewInquiry::class, ['record' => $foreign->id]);
    }

    public function test_the_badge_counts_own_new_inquiries(): void
    {
        $this->inquiry();
        $this->inquiry();
        Inquiry::factory()->inProgress()->create(['organization_id' => $this->org->id]);
        $this->inquiry(organization: $this->organization('inna'));

        $this->assertSame('2', InquiryResource::getNavigationBadge());
    }

    public function test_without_the_permission_every_page_and_action_is_refused(): void
    {
        $inquiry = $this->inquiry();
        $staff = $this->admin('staff');
        $this->actingAs($staff);

        $this->assertFalse(InquiryResource::canViewAny());
        $this->assertFalse(InquiryResource::canView($inquiry));
        $this->assertFalse(InquiryResource::canDelete($inquiry));
        $this->assertNull(InquiryResource::getNavigationBadge());

        Livewire::test(ListInquiries::class)->assertForbidden();
        Livewire::test(ViewInquiry::class, ['record' => $inquiry->id])->assertForbidden();
    }

    public function test_a_permission_taken_away_stops_the_actions_of_an_open_page(): void
    {
        $inquiry = $this->inquiry();
        $page = Livewire::test(ViewInquiry::class, ['record' => $inquiry->id]);

        $this->admin->syncRoles(['staff']);

        $page->set('note', 'x')->call('saveNote');
        $this->assertNull($inquiry->refresh()->internal_note);

        $page->set('status', 'closed');
        $this->assertSame(InquiryStatus::New, $inquiry->refresh()->status);
    }
}
