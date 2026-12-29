<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Models\Location;
use App\Models\Organization;
use App\Models\Page;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Inquiries\CreatesInquiryTenants;
use Tests\TestCase;

/**
 * Package 6D: how the content grid lays out branch cards, which card is the customer's own, and the exceptions on the
 * inquiry form's contact card. Markup only; Feature tests run no CSS. Today is Tuesday 2026-12-29, 10:00.
 */
class BranchCardsBlockTest extends TestCase
{
    use CreatesInquiryTenants;
    use RefreshDatabase;

    private const HOST = 'http://zap.registro.local';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local', 'app.tenant_slug' => null]);
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00', 'Europe/Warsaw'));
        $this->org = $this->organization('zap');
    }

    /** @param  array<string, mixed>  $state */
    private function branch(string $name, array $state = []): Location
    {
        return Location::factory()->create($state + [
            'organization_id' => $this->org->id,
            'name' => $name,
            'phone' => '600 100 200',
            'email' => 'oddzial@example.com',
            'photo' => null,
            'opening_hours' => [['label' => 'Pon-Pt', 'hours' => '7:00-17:00']],
            'opening_exceptions' => null,
        ]);
    }

    /** @param  array<int, array<string, mixed>>  $content */
    private function page(array $content, ?Location $selected = null): DOMXPath
    {
        Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Oddziały',
            'slug' => 'oddzialy',
            'published_at' => now()->subDay(),
            'content' => $content,
        ]);

        if ($selected !== null) {
            $this->withSession(['selected_location_id' => $selected->id]);
        }

        $html = $this->get(self::HOST.'/oddzialy')->assertOk()->getContent();

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    /**
     * @param  list<Location>  $branches
     * @return array<string, mixed>
     */
    private function block(array $branches, string $columns = '3'): array
    {
        return ['type' => 'content_grid', 'data' => [
            'content_type' => 'locations',
            'content_items' => array_map(fn (Location $branch): string => (string) $branch->id, $branches),
            'columns' => $columns,
        ]];
    }

    private function has(string $class): string
    {
        return "contains(concat(' ', normalize-space(@class), ' '), ' {$class} ')";
    }

    /** @return list<DOMElement> */
    private function cards(DOMXPath $dom): array
    {
        return array_values(iterator_to_array($dom->query('//article['.$this->has('branch-card').']')));
    }

    /** @return list<string> the classes of the element that holds the cards */
    private function gridClasses(DOMXPath $dom): array
    {
        return explode(' ', $this->cards($dom)[0]->parentNode->getAttribute('class'));
    }

    private function text(DOMElement $node): string
    {
        return trim((string) preg_replace('~\s+~u', ' ', $node->textContent));
    }

    public function test_one_branch_gets_the_wide_card(): void
    {
        $dom = $this->page([$this->block([$this->branch('Jedyny')], '4')]);

        $card = $this->cards($dom)[0];
        $this->assertStringContainsString('branch-card--wide', $card->getAttribute('class'));
        $this->assertSame('branch-wide', $card->parentNode->getAttribute('class'));
        $this->assertNotContains('grid', $this->gridClasses($dom));
    }

    public function test_two_branches_stand_in_two_columns_whatever_the_block_says(): void
    {
        $dom = $this->page([$this->block([$this->branch('A'), $this->branch('B')], '4')]);

        $classes = $this->gridClasses($dom);
        $this->assertContains('md:grid-cols-2', $classes);
        $this->assertContains('branch-grid--two', $classes);
        $this->assertNotContains('lg:grid-cols-4', $classes);
        $this->assertStringNotContainsString('branch-card--wide', $this->cards($dom)[0]->getAttribute('class'));
    }

    public function test_three_branches_follow_the_columns_of_the_block(): void
    {
        $dom = $this->page([$this->block([$this->branch('A'), $this->branch('B'), $this->branch('C')], '4')]);

        $classes = $this->gridClasses($dom);
        $this->assertContains('lg:grid-cols-4', $classes);
        $this->assertNotContains('branch-grid--two', $classes);
        $this->assertCount(3, $this->cards($dom));
    }

    public function test_cards_are_equal_when_all_or_none_of_the_branches_have_a_photo(): void
    {
        $dom = $this->page([$this->block([
            $this->branch('A', ['photo' => 'locations/a.jpg']),
            $this->branch('B', ['photo' => 'locations/b.jpg']),
        ])]);

        $this->assertContains('branch-grid--aligned', $this->gridClasses($dom));
        $this->assertNotContains('items-start', $this->gridClasses($dom));
    }

    public function test_cards_without_any_photo_are_equal_too(): void
    {
        $dom = $this->page([$this->block([$this->branch('A'), $this->branch('B')])]);

        $this->assertContains('branch-grid--aligned', $this->gridClasses($dom));
    }

    public function test_cards_keep_natural_heights_when_only_some_have_a_photo(): void
    {
        $dom = $this->page([$this->block([$this->branch('A', ['photo' => 'locations/a.jpg']), $this->branch('B')])]);

        $this->assertContains('items-start', $this->gridClasses($dom));
        $this->assertNotContains('branch-grid--aligned', $this->gridClasses($dom));
    }

    public function test_only_the_selected_branch_is_marked_as_the_customers_own(): void
    {
        $first = $this->branch('A');
        $second = $this->branch('B');

        $cards = $this->cards($this->page([$this->block([$first, $second])], $second));

        $this->assertStringNotContainsString(__('storefront.branch.yours'), $this->text($cards[0]));
        $this->assertStringContainsString(__('storefront.branch.yours'), $this->text($cards[1]));
    }

    public function test_no_card_is_marked_while_nothing_is_selected(): void
    {
        $cards = $this->cards($this->page([$this->block([$this->branch('A'), $this->branch('B')])]));

        foreach ($cards as $card) {
            $this->assertStringNotContainsString(__('storefront.branch.yours'), $this->text($card));
        }
    }

    public function test_a_company_with_one_branch_marks_nothing(): void
    {
        $only = $this->branch('Jedyny');

        $cards = $this->cards($this->page([$this->block([$only])], $only));

        $this->assertStringNotContainsString(__('storefront.branch.yours'), $this->text($cards[0]));
    }

    public function test_the_inquiry_card_lists_the_exceptions_under_the_hours_as_the_branch_card_does(): void
    {
        $branch = $this->branch('A', ['opening_exceptions' => [
            ['date' => '2026-12-31', 'hours' => '7:00–13:00', 'reason' => 'Sylwester'],
            ['date' => '2027-01-01', 'hours' => '', 'reason' => 'Nowy Rok'],
        ]]);

        $dom = $this->page([$this->block([$branch]), ['type' => 'inquiry_form', 'data' => []]]);

        $aside = $dom->query('//aside[.//dl]')->item(0);
        $onAside = $dom->query('.//table['.$this->has('branch-exceptions').']', $aside);
        $onCard = $dom->query('.//table['.$this->has('branch-exceptions').']', $this->cards($dom)[0]);
        $this->assertSame(1, $onAside->length);
        $this->assertSame($this->text($onCard->item(0)), $this->text($onAside->item(0)));
        $this->assertStringContainsString('Sylwester czw. 31 grudnia 7:00–13:00', $this->text($onAside->item(0)));
        $this->assertStringContainsString('Nowy Rok pt. 1 stycznia '.__('storefront.hours.closed'), $this->text($onAside->item(0)));
        // Under the week, not above it
        $this->assertSame(1, $dom->query('.//dl/following-sibling::table['.$this->has('branch-exceptions').']', $aside)->length);
    }

    public function test_an_address_cannot_add_fields_to_the_inquiry_cards_mail_link(): void
    {
        $this->branch('A', ['email' => 'x?bcc=a@b.com']);

        $dom = $this->page([['type' => 'inquiry_form', 'data' => []]]);

        $link = $dom->query('//aside//a[starts-with(@href, "mailto:")]');
        $this->assertSame(1, $link->length);
        $this->assertSame('mailto:x%3Fbcc%3Da@b.com', $link->item(0)->getAttribute('href'));
    }

    public function test_the_inquiry_card_has_no_exception_list_without_exceptions(): void
    {
        $this->branch('A');

        $dom = $this->page([['type' => 'inquiry_form', 'data' => []]]);

        $this->assertSame(1, $dom->query('//aside[.//dl]')->length);
        $this->assertSame(0, $dom->query('//table['.$this->has('branch-exceptions').']')->length);
    }
}
