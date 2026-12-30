<?php

declare(strict_types=1);

namespace Tests\Feature\Inquiries;

use App\Models\Location;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Support\Storefront\ContactDetails;
use App\Support\Storefront\InquiryFormBlock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Package 6B: what the block and its contact card are given. */
class InquiryFormBlockTest extends TestCase
{
    use CreatesInquiryTenants;
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.tenant_slug' => null]);
        $this->org = $this->organization('zap');
        session(['tenant_id' => $this->org->id]);
    }

    /** Every call stands for a new request. */
    private function contact(): ?ContactDetails
    {
        request()->attributes->remove('storefront.contact_details');
        $this->app->forgetScopedInstances();

        return ContactDetails::current();
    }

    /** @param  array<string, mixed>  $state */
    private function branch(string $name, array $state = [], ?Organization $organization = null): Location
    {
        return Location::factory()->create($state + [
            'organization_id' => ($organization ?? $this->org)->id,
            'name' => $name,
            'phone' => null,
            'email' => null,
        ]);
    }

    private function companyContact(?Organization $organization = null, string $phone = '+48 600 100 200'): void
    {
        $organization ??= $this->org;
        $this->setting($organization, 'contact.phone', $phone);
        $this->setting($organization, 'contact.email', 'firma@example.com');
        $this->setting($organization, 'contact.address_line', 'ul. Polna 1');
        $this->setting($organization, 'contact.postal_code', '00-950');
        $this->setting($organization, 'contact.city', 'Warszawa');
    }

    private function category(string $name, int $order, bool $active = true): RentalCategory
    {
        return RentalCategory::create([
            'organization_id' => $this->org->id,
            'name' => $name,
            'slug' => str()->slug($name),
            'sort_order' => $order,
            'is_active' => $active,
        ]);
    }

    public function test_the_selected_branch_wins_with_its_own_data(): void
    {
        $this->companyContact();
        $this->branch('Główny', ['phone' => '111 111 111']);
        $second = $this->branch('Drugi', [
            'phone' => '+48 (22) 222-22-22',
            'street' => 'Leśna',
            'building' => '7',
            'postal_code' => '30-001',
            'city' => 'Kraków',
            'opening_hours' => [['label' => 'Pon–Pt', 'hours' => '7:00–17:00'], ['label' => '', 'hours' => '']],
        ]);
        session(['selected_location_id' => $second->id]);

        $contact = $this->contact();

        $this->assertSame('Drugi', $contact->branchName);
        $this->assertSame('Leśna 7, 30-001 Kraków', $contact->address);
        $this->assertSame('+48 (22) 222-22-22', $contact->phone);
        $this->assertSame('tel:+48222222222', $contact->phoneHref);
        // Never the company's address next to the branch's phone.
        $this->assertNull($contact->email);
        $this->assertSame(
            [[
                'label' => __('storefront.hours.days.monday').' – '.__('storefront.hours.days_to.friday'),
                'hours' => '7:00–17:00',
                'short' => Str::ucfirst(__('storefront.hours.days_short.monday')).' – '.__('storefront.hours.days_short.friday'),
                'closed' => false,
            ]],
            $contact->hours,
        );
    }

    public function test_a_branch_without_phone_and_email_is_passed_over(): void
    {
        $this->companyContact();
        $primary = $this->branch('Główny', ['email' => 'glowny@example.com']);
        $empty = $this->branch('Pusty');
        session(['selected_location_id' => $empty->id]);

        $contact = $this->contact();
        $this->assertSame('Główny', $contact->branchName);
        $this->assertNull($contact->phone);
        $this->assertNull($contact->phoneHref);

        $primary->update(['email' => 'noreply@example.com']);

        $company = $this->contact();
        $this->assertNull($company->branchName);
        $this->assertSame('ul. Polna 1, 00-950 Warszawa', $company->address);
        $this->assertSame('tel:+48600100200', $company->phoneHref);
        $this->assertSame('firma@example.com', $company->email);
        $this->assertSame([], $company->hours);
    }

    public static function phoneFields(): array
    {
        return [
            'slash' => ['500 100 200 / 600 100 200', 'tel:500100200'],
            'comma' => ['+48 500 100 200, 600 100 200', 'tel:+48500100200'],
            'semicolon' => ['500-100-200;600-100-200', 'tel:500100200'],
            'lub' => ['500 100 200 lub 600 100 200', 'tel:500100200'],
            'extension' => ['22 123 45 67 wew. 12', 'tel:221234567'],
            'extension without a space' => ['22 123 45 67 wew12', 'tel:221234567'],
            'words first' => ['Biuro, 500 100 200', 'tel:500100200'],
            'area code before a slash' => ['22/123 45 67', 'tel:221234567'],
            'area code in brackets before a slash' => ['(22) / 123 45 67', 'tel:221234567'],
            'country and area code before a slash' => ['+48 22/123 45 67', 'tel:+48221234567'],
            'short number' => ['112', 'tel:112'],
            'english extension' => ['22/123 45 67 ext. 12', 'tel:221234567'],
            'extension of a short number' => ['112 wew. 500 100 200', 'tel:112'],
        ];
    }

    #[DataProvider('phoneFields')]
    public function test_the_link_dials_the_first_number(string $field, string $href): void
    {
        $this->setting($this->org, 'contact.phone', $field);

        $contact = $this->contact();

        $this->assertSame($field, $contact->phone);
        $this->assertSame($href, $contact->phoneHref);
    }

    public function test_placeholders_count_as_nothing(): void
    {
        $this->setting($this->org, 'contact.phone', 'brak');
        $this->setting($this->org, 'contact.email', 'hello@example.com');
        $this->setting($this->org, 'contact.address_line', 'ul. Polna 1');

        $this->assertNull($this->contact());
    }

    public function test_another_companys_data_and_the_platforms_rows_stay_out_on_a_shared_stack(): void
    {
        $other = $this->organization('inna');
        $this->companyContact($other);
        $this->branch('Cudzy', ['phone' => '999 999 999'], $other);
        foreach (['phone' => '555 555 555', 'email' => 'platforma@example.com'] as $key => $value) {
            \App\Models\Setting::withoutEvents(fn () => \App\Models\Setting::withoutGlobalScope('organization')->updateOrCreate(
                ['organization_id' => null, 'group' => 'contact', 'key' => $key],
                ['value' => [$value]]
            ));
        }

        $this->assertNull($this->contact());

        // A dedicated stack has one company: there the global row is its own.
        config(['app.tenant_slug' => 'zap']);
        $this->assertSame('platforma@example.com', $this->contact()->email);
    }

    public function test_one_request_resolves_the_contact_once(): void
    {
        $this->companyContact();
        $first = $this->contact();

        // Settings and branches are cached on their own, so only the instance shows the memo.
        $this->assertNotNull($first);
        $this->assertSame($first, ContactDetails::current());
    }

    public function test_the_block_reads_its_data_and_ignores_garbage(): void
    {
        $this->companyContact();

        $block = InquiryFormBlock::fromData(['heading' => ' Zapytaj ', 'subheading' => ['x'], 'background_type' => ['y']]);

        $this->assertSame('Zapytaj', $block->heading);
        $this->assertNull($block->subheading);
        $this->assertTrue($block->showContact);
        $this->assertSame('firma@example.com', $block->contact->email);
        $this->assertSame([], $block->productGroups);

        $off = InquiryFormBlock::fromData(['show_contact' => false]);
        $this->assertFalse($off->showContact);
        $this->assertNull($off->contact);
    }

    public function test_no_tenant_and_no_module_print_nothing(): void
    {
        $this->org->forceFill(['settings' => ['modules' => ['rentals' => false, 'services' => false]]])->save();
        $this->assertNull(InquiryFormBlock::fromData([]));

        session()->forget('tenant_id');
        $this->assertNull(InquiryFormBlock::fromData([]));
    }

    public function test_products_are_grouped_by_category_and_only_visible_own_ones_are_listed(): void
    {
        $second = $this->category('Wiertarki', 2);
        $first = $this->category('Koparki', 1);
        $hidden = $this->category('Ukryta', 0, active: false);

        $drill = $this->product($this->org, 'wiertarka', ['rental_category_id' => $second->id, 'name' => 'Wiertarka']);
        $late = $this->product($this->org, 'b', ['rental_category_id' => $first->id, 'name' => 'Koparka B', 'sort_order' => 2]);
        $early = $this->product($this->org, 'a', ['rental_category_id' => $first->id, 'name' => 'Koparka A', 'sort_order' => 1]);
        $loose = $this->product($this->org, 'luz', ['rental_category_id' => null, 'name' => 'Bez kategorii']);
        $inHidden = $this->product($this->org, 'ukryty', ['rental_category_id' => $hidden->id, 'name' => 'Z ukrytej', 'sort_order' => 9]);
        $this->product($this->org, 'wylaczony', ['is_active' => false]);
        Service::factory()->create(['organization_id' => $this->org->id, 'is_active' => true, 'published_at' => null]);
        $this->product($this->organization('inna'), 'cudzy');

        $groups = InquiryFormBlock::fromData([])->productGroups;

        $this->assertSame(['Koparki', 'Wiertarki', __('services.inquiry.other_products')], array_keys($groups));
        $this->assertSame([$early->id => 'Koparka A', $late->id => 'Koparka B'], $groups['Koparki']);
        $this->assertSame([$drill->id => 'Wiertarka'], $groups['Wiertarki']);
        $this->assertEqualsCanonicalizing(
            [$loose->id => 'Bez kategorii', $inHidden->id => 'Z ukrytej'],
            $groups[__('services.inquiry.other_products')],
        );
    }

    public function test_the_list_disappears_above_two_hundred_products(): void
    {
        $product = $this->product($this->org);
        $row = (array) DB::table('services')->where('id', $product->id)->first();
        unset($row['id']);

        $this->copies($row, 2, InquiryFormBlock::MAX_PRODUCTS);
        $this->assertCount(InquiryFormBlock::MAX_PRODUCTS, array_merge(...array_values(InquiryFormBlock::fromData([])->productGroups)));

        $this->copies($row, InquiryFormBlock::MAX_PRODUCTS + 1, InquiryFormBlock::MAX_PRODUCTS + 1);
        $this->assertSame([], InquiryFormBlock::fromData([])->productGroups);
    }

    /** @param  array<string, mixed>  $row */
    private function copies(array $row, int $from, int $to): void
    {
        foreach (range($from, $to) as $i) {
            DB::table('services')->insert(['slug' => "kopia-{$i}", 'name' => "Kopia {$i}"] + $row);
        }
    }

    public function test_the_number_of_queries_does_not_grow_with_the_catalogue(): void
    {
        $queries = function (): int {
            request()->attributes->remove('storefront.contact_details');
            $this->app->forgetScopedInstances();
            DB::flushQueryLog();
            DB::enableQueryLog();
            InquiryFormBlock::fromData([]);

            return count(DB::getQueryLog());
        };

        $this->companyContact();
        $this->product($this->org, 'pierwszy', ['rental_category_id' => $this->category('Pierwsza', 1)->id]);
        InquiryFormBlock::fromData([]); // warms the settings cache
        $one = $queries();

        foreach (range(2, 6) as $i) {
            $this->product($this->org, "produkt-{$i}", ['rental_category_id' => $this->category("Kategoria {$i}", $i)->id]);
        }

        $this->assertSame($one, $queries());
    }
}
