<?php

declare(strict_types=1);

namespace Tests\Feature\Inquiries;

use App\Models\Location;
use App\Models\Organization;
use App\Models\Page;
use App\Models\RentalCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Package 6B: what the "inquiry_form" block prints on a page. Real Host header through the real ResolveTenant. */
class InquiryBlockRenderTest extends TestCase
{
    use CreatesInquiryTenants;
    use RefreshDatabase;

    private const HOST = 'http://zap.registro.local';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local', 'app.tenant_slug' => null]);
        $this->org = $this->organization('zap');
    }

    /** @param  array<string, mixed>  ...$blocks  data of each inquiry block */
    private function page(array ...$blocks): string
    {
        Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Kontakt',
            'slug' => 'napisz',
            'published_at' => now()->subDay(),
            'content' => array_map(fn (array $data): array => ['type' => 'inquiry_form', 'data' => $data], $blocks),
        ]);

        return $this->get(self::HOST.'/napisz')->assertOk()->getContent();
    }

    /** The block's own markup: header and footer print the company's phone too. */
    private function block(string $html): string
    {
        $this->assertSame(1, preg_match('~<section[^>]*inquiry-section.*?</section>~s', $html, $match), 'block not printed');

        return $match[0];
    }

    /** @param  array<string, mixed>  $state */
    private function branch(array $state = []): void
    {
        Location::factory()->create($state + [
            'organization_id' => $this->org->id,
            'name' => 'Oddział Północ',
            'street' => 'Leśna',
            'building' => '7',
            'postal_code' => '30-001',
            'city' => 'Kraków',
            'phone' => '+48 22 222 22 22',
            'email' => 'polnoc@example.com',
            'opening_hours' => [['label' => 'Pon-Pt', 'hours' => '7:00-17:00'], ['label' => 'Sobota', 'hours' => '8:00-12:00']],
        ]);
    }

    private function textarea(string $html): string
    {
        $this->assertSame(1, preg_match('~<textarea[^>]*name="message"[^>]*>~s', $html, $match));

        return $match[0];
    }

    public function test_the_form_posts_to_the_productless_route_and_requires_a_message(): void
    {
        $block = $this->block($this->page(['heading' => 'Zapytaj o sprzęt']));

        $this->assertStringContainsString('action="'.self::HOST.'/zapytanie"', $block);
        $this->assertStringContainsString('method="post"', $block);
        $this->assertStringContainsString('aria-required="true"', $this->textarea($block));
        $this->assertStringContainsString(__('services.inquiry.send_another'), $block);
        $this->assertStringContainsString(__('services.inquiry.privacy_notice'), $block);
    }

    public function test_two_blocks_on_one_page_share_no_id(): void
    {
        $this->product($this->org);
        $this->branch();

        $html = $this->page(['heading' => 'Pierwszy'], []);

        $this->assertSame(2, substr_count($html, 'action="'.self::HOST.'/zapytanie"'));
        preg_match_all('~\sid="(inquiry-[^"]+)"~', $html, $ids);
        $this->assertGreaterThan(20, count($ids[1]));
        $this->assertSame($ids[1], array_values(array_unique($ids[1])));
        preg_match_all('~(?:for|aria-describedby|aria-labelledby)="(inquiry-[^"]+)"~', $html, $references);
        $this->assertSame([], array_values(array_diff($references[1], $ids[1])), 'every reference has its target');
    }

    public function test_the_equipment_field_lists_products_by_category(): void
    {
        $category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Koparki', 'slug' => 'koparki', 'is_active' => true]);
        $product = $this->product($this->org, 'mini', ['rental_category_id' => $category->id, 'name' => 'Minikoparka']);

        $block = $this->block($this->page([]));

        $this->assertStringContainsString('<optgroup label="Koparki">', $block);
        $this->assertStringContainsString('<option value="'.$product->id.'">Minikoparka</option>', $block);
        $this->assertStringContainsString(__('services.inquiry.any_equipment'), $block);
    }

    public function test_without_products_there_is_no_equipment_field(): void
    {
        $block = $this->block($this->page([]));

        $this->assertStringNotContainsString('<select', $block);
        $this->assertStringNotContainsString('name="service_id"', $block);
    }

    private function fieldClasses(string $block, string $field): string
    {
        $pattern = '~<div class="([^"]*)">\s*<label for="inquiry-[a-z0-9]+-'.$field.'"~';
        $this->assertSame(1, preg_match($pattern, $block, $match), $field);

        return $match[1];
    }

    public function test_the_fields_stand_in_pairs_when_the_form_is_wide_enough(): void
    {
        $this->product($this->org);

        $block = $this->block($this->page([]));

        $this->assertMatchesRegularExpression('~<form[^>]*class="@container ~s', $block);
        $this->assertStringContainsString('grid grid-cols-1 gap-x-3 gap-y-4 @sm:grid-cols-2', $block);
        foreach (['name', 'email', 'phone', 'service_id'] as $field) {
            $this->assertSame('col-span-full @lg:col-span-1', $this->fieldClasses($block, $field), $field);
        }
        foreach (['date_from', 'date_to'] as $field) {
            $this->assertSame('min-w-0', $this->fieldClasses($block, $field), $field);
        }
        preg_match_all('~name="(name|email|phone|service_id|date_from|date_to|message)"~', $block, $order);
        $this->assertSame(['name', 'email', 'phone', 'service_id', 'date_from', 'date_to', 'message'], $order[1]);
    }

    public function test_without_the_equipment_field_the_phone_takes_the_whole_row(): void
    {
        $block = $this->block($this->page([]));

        $this->assertSame('col-span-full', $this->fieldClasses($block, 'phone'));
        $this->assertSame('col-span-full @lg:col-span-1', $this->fieldClasses($block, 'email'));
    }

    private function noscript(string $block): string
    {
        $this->assertSame(1, preg_match('~<noscript>.*?</noscript>~s', $block, $match));

        return $match[0];
    }

    public function test_nothing_can_be_sent_before_the_script_runs(): void
    {
        $this->branch();

        $block = $this->block($this->page([]));

        $this->assertMatchesRegularExpression('~<button\s+type="submit"\s+disabled\s+:disabled="loading"~', $block);
        $noscript = $this->noscript($block);
        $this->assertStringContainsString(__('services.inquiry.needs_javascript'), $noscript);
        $this->assertStringContainsString('href="tel:+48222222222"', $noscript);
    }

    public function test_without_a_known_phone_the_noscript_line_carries_no_link(): void
    {
        $noscript = $this->noscript($this->block($this->page([])));

        $this->assertStringContainsString(__('services.inquiry.needs_javascript'), $noscript);
        $this->assertStringNotContainsString('<a ', $noscript);
    }

    public function test_the_card_prints_the_branch_rows(): void
    {
        $this->branch();

        $block = $this->block($this->page([]));

        foreach ([
            __('services.inquiry.card_call'), 'href="tel:+48222222222"', '+48 22 222 22 22', 'Oddział Północ', 'Leśna 7, 30-001 Kraków',
            __('storefront.hours.day_range', ['from' => __('storefront.hours.days.monday'), 'to' => __('storefront.hours.days_to.friday')]),
            '7:00–17:00', 'Sobota', '8:00–12:00', 'href="mailto:polnoc@example.com"',
        ] as $expected) {
            $this->assertStringContainsString($expected, $block);
        }
    }

    public function test_an_email_only_card_has_no_call_title_and_no_empty_rows(): void
    {
        $this->setting($this->org, 'contact.email', 'firma@example.com');

        $block = $this->block($this->page([]));

        $this->assertStringContainsString(__('services.inquiry.card_contact'), $block);
        $this->assertStringNotContainsString(__('services.inquiry.card_call'), $block);
        $this->assertStringNotContainsString('tel:', $block);
        $this->assertStringNotContainsString('<address', $block);
        $this->assertStringNotContainsString('<dl', $block);
    }

    public function test_without_contact_data_or_with_the_card_off_the_form_stands_alone(): void
    {
        $block = $this->block($this->page([]));

        $this->assertStringNotContainsString('<aside', $block);
        $this->assertStringContainsString('max-w-[680px]', $block);
    }

    public function test_the_card_can_be_switched_off(): void
    {
        $this->branch();

        $block = $this->block($this->page(['show_contact' => false]));

        $this->assertStringNotContainsString('<aside', $block);
        $this->assertStringNotContainsString('tel:', $block);
    }

    public function test_stored_junk_prints_the_form_instead_of_failing(): void
    {
        $block = $this->block($this->page([
            'heading' => ['x'],
            'subheading' => ['y' => ['z']],
            'show_contact' => ['no'],
            'background_type' => 'solid',
            'background_color' => ['#000'],
            'css_classes' => ['a'],
            'vertical_padding' => ['lg'],
        ]));

        $this->assertStringContainsString('action="'.self::HOST.'/zapytanie"', $block);
    }

    public function test_text_typed_by_people_is_escaped_and_stays_out_of_the_script(): void
    {
        $evil = '"\'><img src=x onerror=alert(1)>';
        $category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Kat '.$evil, 'slug' => 'kat', 'is_active' => true]);
        $this->product($this->org, 'zly', ['rental_category_id' => $category->id, 'name' => 'Produkt '.$evil]);
        $this->branch([
            'name' => 'Oddział '.$evil,
            'street' => 'Ulica '.$evil,
            'opening_hours' => [['label' => 'Dzień '.$evil, 'hours' => 'Godzina '.$evil]],
        ]);

        $block = $this->block($this->page(['heading' => 'Tytuł '.$evil, 'subheading' => 'Opis '.$evil]));

        $this->assertStringNotContainsString('<img src=x', $block);
        foreach (['Tytuł', 'Opis', 'Kat', 'Produkt', 'Oddział', 'Ulica', 'Dzień', 'Godzina'] as $text) {
            $this->assertStringContainsString($text.' &quot;&#039;&gt;', $block, $text);
        }
        preg_match_all('~x-data="([^"]*)"~', $block, $scripts);
        $this->assertStringNotContainsString('onerror', implode('', $scripts[1]));
    }

    public function test_a_company_without_the_modules_prints_nothing(): void
    {
        $this->org->forceFill(['settings' => ['modules' => ['rentals' => false, 'services' => false]]])->save();

        $this->assertStringNotContainsString('inquiry-section', $this->page([]));
    }
}
