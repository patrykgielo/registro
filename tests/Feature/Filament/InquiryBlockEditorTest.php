<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\PageLayout;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Filament\Sections\SectionEditor;
use App\Filament\Sections\SectionLibrary;
use App\Filament\Support\BuilderBlockSummary;
use App\Models\Page;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The "Zapytaj o sprzęt" card and block in the page editor. */
class InquiryBlockEditorTest extends TestCase
{
    use RefreshDatabase;
    use ServiceFormTestSupport;

    private const HINT = 'Brak telefonu i e-maila';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.tenant_slug' => null]);
        $this->setUpServiceFormTenant();
    }

    /** @return array<string, array{bool, bool, bool}> rentals, services, offered */
    public static function modules(): array
    {
        return [
            'both' => [true, true, true],
            'rentals only' => [true, false, true],
            'services only' => [false, true, true],
            'neither' => [false, false, false],
        ];
    }

    #[DataProvider('modules')]
    public function test_the_card_needs_one_of_the_two_modules(bool $rentals, bool $services, bool $offered): void
    {
        $this->tenant->forceFill(['settings' => ['modules' => ['rentals' => $rentals, 'services' => $services]]])->save();

        $cards = SectionLibrary::available(SectionEditor::Page, PageLayout::DEFAULT->value);

        $this->assertSame($offered, isset($cards['inquiry']));
    }

    public function test_the_product_page_does_not_print_it(): void
    {
        $this->assertFalse(SectionEditor::Product->renders('inquiry_form', 'item_rental'));
        $this->assertFalse(SectionEditor::Product->renders('inquiry_form', 'time_slot'));
        $this->assertTrue(SectionEditor::Post->renders('inquiry_form'));
        $this->assertSame('inquiry', SectionLibrary::matching('inquiry_form', [])?->key);
        $this->assertSame(
            'Zapytaj o sprzęt — Masz pytanie?',
            BuilderBlockSummary::plain('inquiry_form', 'Zapytaj o sprzęt', ['heading' => 'Masz pytanie?']),
        );
    }

    public function test_the_editor_says_when_the_contact_card_has_nothing_to_show(): void
    {
        $page = Page::create([
            'organization_id' => $this->tenant->id,
            'title' => 'Strona',
            'slug' => 'strona',
            'layout' => PageLayout::DEFAULT,
            'content' => [['type' => 'inquiry_form', 'data' => ['show_contact' => true]]],
        ]);

        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSee(self::HINT);

        Setting::withoutGlobalScope('organization')->create([
            'organization_id' => $this->tenant->id,
            'group' => 'contact',
            'key' => 'phone',
            'value' => ['600 100 200'],
        ]);
        Cache::flush();
        request()->attributes->remove('storefront.contact_details');

        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertDontSee(self::HINT);
    }
}
