<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Models\Location;
use App\Models\Organization;
use App\Models\Page;
use App\Models\RentalCategory;
use App\Models\User;
use App\Support\Storefront\BranchRoute;
use App\Support\Storefront\ContactBarColours;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Inquiries\CreatesInquiryTenants;
use Tests\TestCase;

/**
 * Package 6C, markup only: the contact bar with its hours panel and sheet, the phone dock, one inquiry dialog per
 * page. Opening, focus, sticky behaviour and colours on screen are not covered: Feature tests run no CSS and no
 * JavaScript. Today is Tuesday 2026-12-29, 10:00.
 */
class ContactBarRenderTest extends TestCase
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
    private function branch(array $state = []): Location
    {
        return Location::factory()->create($state + [
            'organization_id' => $this->org->id,
            'name' => 'Oddział Północ',
            'street' => 'Leśna',
            'building' => '7',
            'postal_code' => '30-001',
            'city' => 'Kraków',
            'phone' => '600 100 200',
            'email' => 'polnoc@example.com',
            'opening_hours' => [['label' => 'Pon-Pt', 'hours' => '7:00-17:00']],
        ]);
    }

    /** @param  array<string, mixed>  $state */
    private function secondBranch(array $state = []): Location
    {
        return $this->branch($state + ['name' => 'Oddział Południe', 'phone' => '700 300 400', 'street' => 'Polna']);
    }

    private function html(string $path = '/', ?Location $selected = null): string
    {
        if ($selected !== null) {
            $this->withSession(['selected_location_id' => $selected->id]);
        }

        return $this->get(self::HOST.$path)->assertOk()->getContent();
    }

    /** @param  array<int, array<string, mixed>>  $content */
    private function page(array $content = []): string
    {
        Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Kontakt',
            'slug' => 'napisz',
            'published_at' => now()->subDay(),
            'content' => $content,
        ]);

        return $this->html('/napisz');
    }

    private function dom(string $html): DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    /** @return list<DOMElement> */
    private function all(DOMXPath $dom, string $query, ?DOMNode $context = null): array
    {
        return array_values(iterator_to_array($dom->query($query, $context)));
    }

    private function one(DOMXPath $dom, string $query, ?DOMNode $context = null): DOMElement
    {
        $found = $this->all($dom, $query, $context);
        $this->assertCount(1, $found, $query);

        return $found[0];
    }

    private function text(DOMNode $node): string
    {
        return trim((string) preg_replace('~\s+~u', ' ', $node->textContent));
    }

    private function hasClass(string $class): string
    {
        return "contains(concat(' ', normalize-space(@class), ' '), ' {$class} ')";
    }

    private function barNode(DOMXPath $dom): DOMElement
    {
        return $this->one($dom, '//div['.$this->hasClass('site-contact-bar').']');
    }

    private function assertNoBar(string $html): void
    {
        $this->assertCount(0, $this->all($this->dom($html), '//div['.$this->hasClass('site-contact-bar').']'));
    }

    /** The computer's button. */
    private function trigger(DOMXPath $dom): DOMElement
    {
        return $this->one($dom, '//button[@aria-controls="contact-pop"]');
    }

    private function phoneTrigger(DOMXPath $dom): DOMElement
    {
        return $this->one($dom, '//button[@aria-controls="contact-sheet"]');
    }

    /** The panel ("contact-pop") or the sheet ("contact-sheet"). */
    private function panel(DOMXPath $dom, string $id = 'contact-pop'): DOMElement
    {
        return $this->one($dom, "//*[@id=\"{$id}\"]");
    }

    private function hoursOf(DOMXPath $dom, Location $branch, string $id = 'contact-pop'): DOMElement
    {
        return $this->one($dom, ".//*[@data-hours=\"{$branch->id}\"]", $this->panel($dom, $id));
    }

    private function actionsOf(DOMXPath $dom, Location $branch, string $id = 'contact-pop'): DOMElement
    {
        return $this->one($dom, ".//*[@data-actions=\"{$branch->id}\"]", $this->panel($dom, $id));
    }

    private function listButton(DOMXPath $dom, Location $branch, string $id = 'contact-pop'): DOMElement
    {
        return $this->one($dom, ".//button[@data-branch=\"{$branch->id}\"]", $this->panel($dom, $id));
    }

    /** @return list<array{string, string}> day cell and hours cell of each row */
    private function week(DOMXPath $dom, DOMElement $hours): array
    {
        return array_map(
            fn (DOMElement $row): array => [
                $this->text($this->one($dom, './th[@scope="row"]', $row)),
                $this->text($this->one($dom, './td', $row)),
            ],
            $this->all($dom, './/table//tr', $hours),
        );
    }

    private function assertUniqueIds(DOMXPath $dom): void
    {
        $ids = array_map(fn (DOMElement $node): string => $node->getAttribute('id'), $this->all($dom, '//*[@id]'));

        $this->assertSame([], array_values(array_diff_assoc($ids, array_unique($ids))), 'duplicated ids');
    }

    private function htmlTag(string $html): string
    {
        $this->assertSame(1, preg_match('~^<!DOCTYPE html>\s*<html[^>]*>~', $html, $match), 'document starts with the doctype');

        return $match[0];
    }

    private function header(string $html): string
    {
        $this->assertSame(1, preg_match('~<header.*?</header>~s', $html, $match));

        return $match[0];
    }

    /** The dock itself, without the dialog printed after it. */
    private function dock(string $html): ?string
    {
        return preg_match('~x-data="contactDock".*?</div>~s', $html, $match) === 1 ? $match[0] : null;
    }

    private function assertDialogs(int $expected, string $html): void
    {
        $this->assertSame($expected, substr_count($html, 'id="inquiry-modal-title"'));
        $this->assertSame($expected, substr_count($html, 'x-on:open-inquiry-modal.window="open = true"'));
    }

    // ── The bar and its panel ──

    public function test_one_branch_one_button_the_number_and_the_week(): void
    {
        $branch = $this->branch();

        $html = $this->html();
        $dom = $this->dom($html);
        $trigger = $this->trigger($dom);

        $this->assertSame('button', $trigger->getAttribute('type'));
        $this->assertSame('false', $trigger->getAttribute('aria-expanded'));
        $this->assertStringContainsString(':aria-expanded="open"', $html);
        $this->assertStringContainsString('Oddział Północ', $this->text($trigger));
        $this->assertStringContainsString('Otwarte do 17:00', $this->text($trigger));
        $this->assertFalse($trigger->hasAttribute('aria-label'), 'the accessible name is the visible text');
        $this->assertSame('true', $this->one($dom, './/span[@data-open]', $trigger)->getAttribute('data-open'));

        $number = $this->one($dom, './/a[@href="tel:600100200" and @data-bar-control]', $this->barNode($dom));
        $this->assertSame(__('storefront.contact_bar.call_label', ['phone' => '600 100 200']), $number->getAttribute('aria-label'));

        $panel = $this->panel($dom);
        $this->assertSame('group', $panel->getAttribute('role'));
        $this->assertSame(__('storefront.contact_bar.panel_title'), $panel->getAttribute('aria-label'));
        $this->assertTrue($panel->hasAttribute('x-cloak'), 'nothing half open without JavaScript');
        $this->assertCount(0, $this->all($dom, './/button[@data-branch]', $panel), 'one branch: no list');
        $this->assertCount(0, $this->all($dom, './/form', $panel));
        $this->assertSame(
            ['Leśna 7', '30-001 Kraków'],
            array_map($this->text(...), $this->all($dom, './/p/span/span['.$this->hasClass('block').']', $this->actionsOf($dom, $branch))),
        );

        $route = $this->one($dom, './/a[@target="_blank"]', $panel);
        $this->assertStringStartsWith('https://www.google.com/maps/dir/?api=1&destination=', $route->getAttribute('href'));
        $this->assertSame('noopener noreferrer', $route->getAttribute('rel'));
        $this->assertStringContainsString(__('storefront.contact_bar.route'), $this->text($route));

        $week = $this->week($dom, $this->hoursOf($dom, $branch));
        $this->assertCount(7, $week);
        $this->assertSame([__('storefront.hours.days.monday'), '7:00–17:00'], $week[0]);
        $this->assertSame([__('storefront.hours.days.tuesday').' ('.__('storefront.contact_bar.today').')', '7:00–17:00'], $week[1]);
        $this->assertSame([__('storefront.hours.days.sunday'), __('storefront.hours.no_information')], $week[6]);
        $today = $this->one($dom, './/tr['.$this->hasClass('is-today').']', $this->hoursOf($dom, $branch));
        $this->assertStringStartsWith(__('storefront.hours.days.tuesday'), $this->text($today));
        // "No information" is as quiet as "closed": Friday is New Year's Day with no entry, then the weekend
        $this->assertSame(
            [false, false, false, false, true, true, true],
            array_map(
                fn (DOMElement $row): bool => str_contains($row->getAttribute('class'), 'is-muted'),
                $this->all($dom, './/table//tr', $this->hoursOf($dom, $branch)),
            ),
        );

        $this->assertStringContainsString('has-contact-bar has-contact-bar-phone has-contact-dock', $this->htmlTag($html));
        $this->assertUniqueIds($dom);
    }

    public function test_on_a_phone_the_bar_is_one_button_that_opens_a_modal_sheet(): void
    {
        $branch = $this->branch();

        $html = $this->html();
        $dom = $this->dom($html);
        $button = $this->phoneTrigger($dom);

        $this->assertSame('dialog', $button->getAttribute('aria-haspopup'));
        $this->assertSame('false', $button->getAttribute('aria-expanded'));
        $this->assertStringContainsString('Otwarte do 17:00', $this->text($button));
        $this->assertStringContainsString('Oddział Północ', $this->text($button));
        $this->assertStringContainsString(__('storefront.contact_bar.show_hours'), $this->text($button));
        // Only the name may be cut off
        $this->assertSame(['Oddział Północ'], array_map($this->text(...), $this->all($dom, './/span['.$this->hasClass('truncate').']', $button)));

        $sheet = $this->panel($dom, 'contact-sheet');
        $this->assertSame('dialog', $sheet->getAttribute('role'));
        $this->assertSame('true', $sheet->getAttribute('aria-modal'));
        $this->assertSame(__('storefront.contact_bar.panel_title'), $sheet->getAttribute('aria-label'));
        $this->assertStringContainsString('x-trap.inert.noscroll="open"', $html);
        $this->assertStringContainsString('x-effect="sheet = open"', $html);
        $close = $this->one($dom, './/button[@aria-label="'.__('services.show.close_dialog').'"]', $sheet);
        $this->assertStringContainsString('h-11 w-11', $close->getAttribute('class'));
        $this->assertSame(1, preg_match('~<template x-teleport="body">\s*<div\s+x-data="\{ open: false \}"\s+x-on:open-contact-sheet~', $html));

        $call = $this->one($dom, './/a[@href="tel:600100200"]', $sheet);
        $this->assertStringContainsString(__('storefront.dock.call'), $this->text($call));
        $this->assertCount(0, $this->all($dom, './/a[@href="tel:600100200"]', $this->panel($dom)), 'the computer has the number in the bar');
        // The same content as the computer's panel
        $this->assertSame($this->week($dom, $this->hoursOf($dom, $branch)), $this->week($dom, $this->hoursOf($dom, $branch, 'contact-sheet')));
        $this->assertUniqueIds($dom);
    }

    public function test_several_branches_are_listed_and_choosing_is_a_form(): void
    {
        $north = $this->branch();
        $south = $this->secondBranch(['opening_hours' => [['label' => 'Pon-Pt', 'hours' => '12:00-16:00']]]);

        $html = $this->html();
        $dom = $this->dom($html);

        foreach (['contact-pop', 'contact-sheet'] as $id) {
            $this->assertSame('true', $this->listButton($dom, $north, $id)->getAttribute('aria-pressed'), 'the primary one is viewed');
            $this->assertSame('false', $this->listButton($dom, $south, $id)->getAttribute('aria-pressed'));
            $this->assertSame('button', $this->listButton($dom, $south, $id)->getAttribute('type'), 'looking submits nothing');
            $this->assertStringContainsString('Zamknięte · dziś od 12:00', $this->text($this->listButton($dom, $south, $id)));
            $this->assertSame('', $this->hoursOf($dom, $north, $id)->getAttribute('style'));
            $this->assertStringContainsString('display: none', $this->hoursOf($dom, $south, $id)->getAttribute('style'));
            $this->assertStringContainsString('display: none', $this->actionsOf($dom, $south, $id)->getAttribute('style'));
            $this->assertStringContainsString('Polna 7', $this->text($this->actionsOf($dom, $south, $id)));
            $form = $this->one($dom, './/form', $this->actionsOf($dom, $south, $id));
            $this->assertSame(self::HOST.'/lokalizacja/wybierz', $form->getAttribute('action'));
            $this->assertSame((string) $south->id, $this->one($dom, './/input[@name="location_id"]', $form)->getAttribute('value'));
            $this->assertCount(1, $this->all($dom, './/input[@name="_token"]', $form));
            $this->assertCount(1, $this->all($dom, './/input[@name="redirect_to"]', $form));
            $this->assertStringContainsString(__('storefront.contact_bar.choose'), $this->text($form));
        }

        $this->assertSame(
            __('storefront.contact_bar.call_label', ['phone' => '700 300 400']),
            $this->one($dom, './/a[@href="tel:700300400"]', $this->actionsOf($dom, $south, 'contact-sheet'))->getAttribute('aria-label'),
        );
        $this->assertStringContainsString('x-data="contactBar('.$north->id.')"', $html);
        $this->assertStringNotContainsString('menuitemradio', $this->header($html));
        // The mobile drawer keeps its own list
        $this->assertSame(2, substr_count($html, 'role="menuitemradio"'));
        $this->assertUniqueIds($dom);
    }

    public function test_the_selected_branch_is_marked_and_not_offered_again(): void
    {
        $north = $this->branch();
        $south = $this->secondBranch();

        $dom = $this->dom($this->html(selected: $south));

        $this->assertStringContainsString('Oddział Południe', $this->text($this->trigger($dom)));
        $this->assertSame('true', $this->listButton($dom, $south)->getAttribute('aria-pressed'));
        $this->assertStringContainsString('('.__('storefront.contact_bar.selected').')', $this->text($this->listButton($dom, $south)));
        $this->assertStringNotContainsString('('.__('storefront.contact_bar.selected').')', $this->text($this->listButton($dom, $north)));
        $this->assertCount(0, $this->all($dom, './/form', $this->actionsOf($dom, $south)));
        $this->assertCount(1, $this->all($dom, './/form', $this->actionsOf($dom, $north)));
        $this->one($dom, './/a[@href="tel:700300400" and @data-bar-control]', $this->barNode($dom));
    }

    public function test_with_none_selected_the_primary_is_shown_and_every_branch_can_be_chosen(): void
    {
        $north = $this->branch();
        $south = $this->secondBranch();

        $dom = $this->dom($this->html());

        $this->assertStringContainsString('Oddział Północ', $this->text($this->trigger($dom)));
        $this->assertStringNotContainsString('('.__('storefront.contact_bar.selected').')', $this->text($this->panel($dom)));
        $this->assertCount(1, $this->all($dom, './/form', $this->actionsOf($dom, $north)));
        $this->assertCount(1, $this->all($dom, './/form', $this->actionsOf($dom, $south)));
    }

    public function test_without_a_primary_branch_the_button_asks_to_choose_one(): void
    {
        $this->branch();
        $this->secondBranch();
        Location::query()->update(['primary_slot' => null]);

        $dom = $this->dom($this->html());

        $this->assertSame(__('storefront.nav.choose_branch'), $this->text($this->trigger($dom)));
        $this->assertStringStartsWith(__('storefront.nav.choose_branch'), $this->text($this->phoneTrigger($dom)));
        $this->assertCount(0, $this->all($dom, './/span[@data-open]', $this->trigger($dom)));
        // The first one listed is on screen
        $list = $this->all($dom, './/button[@data-branch]', $this->panel($dom));
        $this->assertSame(['true', 'false'], array_map(fn (DOMElement $button): string => $button->getAttribute('aria-pressed'), $list));
    }

    public function test_a_branch_without_hours_has_no_state_and_no_table(): void
    {
        $branch = $this->branch(['opening_hours' => null]);

        $dom = $this->dom($this->html());

        $this->assertSame('Oddział Północ', $this->text($this->trigger($dom)));
        $this->assertCount(0, $this->all($dom, './/span[@data-open]', $this->barNode($dom)));
        $this->assertCount(0, $this->all($dom, './/table', $this->panel($dom)));
        $this->assertSame(__('storefront.contact_bar.no_hours'), $this->text($this->hoursOf($dom, $branch)));
    }

    public function test_unreadable_hours_are_listed_as_typed_without_a_state(): void
    {
        $branch = $this->branch(['opening_hours' => [['label' => 'Dni robocze', 'hours' => 'po telefonie']]]);

        $dom = $this->dom($this->html());

        $this->assertSame('Oddział Północ', $this->text($this->trigger($dom)));
        $this->assertSame([['Dni robocze', 'po telefonie']], $this->week($dom, $this->hoursOf($dom, $branch)));
        $this->assertCount(0, $this->all($dom, './/tr['.$this->hasClass('is-today').']', $this->panel($dom)));
        $this->assertCount(0, $this->all($dom, './/tr['.$this->hasClass('is-muted').']', $this->panel($dom)), 'typed text is not muted');
    }

    public function test_a_holiday_nobody_decided_about_keeps_the_button_and_the_week(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-01 10:00', 'Europe/Warsaw'));
        $branch = $this->branch();

        $html = $this->html();
        $dom = $this->dom($html);

        $this->assertSame('Oddział Północ', $this->text($this->trigger($dom)));
        $this->assertStringStartsWith('Oddział Północ', $this->text($this->phoneTrigger($dom)));
        $this->assertCount(0, $this->all($dom, './/span[@data-open]', $this->barNode($dom)));
        // Both still open
        $this->assertStringContainsString('@click="open = ! open"', $html);
        $this->assertStringContainsString('@click="openSheet($el)"', $html);

        foreach (['contact-pop', 'contact-sheet'] as $id) {
            $hours = $this->hoursOf($dom, $branch, $id);

            $this->assertCount(0, $this->all($dom, './/p['.$this->hasClass('contact-state').']', $hours));
            $week = $this->week($dom, $hours);
            $this->assertCount(7, $week);
            $this->assertSame(
                [__('storefront.hours.days.friday').' ('.__('storefront.contact_bar.today').') Nowy Rok', __('storefront.hours.no_information')],
                $week[4],
            );
            $today = $this->one($dom, './/tr['.$this->hasClass('is-today').']', $hours);
            $this->assertStringContainsString('is-muted', $today->getAttribute('class'));
        }
    }

    public function test_exceptions_show_their_reason_this_week_and_later(): void
    {
        $branch = $this->branch([
            'opening_exceptions' => [
                ['date' => '2027-01-01', 'hours' => null, 'reason' => 'Nowy Rok'],
                ['date' => '2027-01-06', 'hours' => null, 'reason' => 'Trzech Króli'],
            ],
        ]);

        $dom = $this->dom($this->html());
        $hours = $this->hoursOf($dom, $branch);

        $friday = $this->week($dom, $hours)[4];
        $this->assertSame(__('storefront.hours.days.friday').' Nowy Rok', $friday[0]);
        $this->assertSame(__('storefront.hours.closed'), $friday[1]);
        $this->assertStringContainsString(__('storefront.contact_bar.soon'), $this->text($hours));
        $later = $this->one($dom, './/ul/li', $hours);
        $this->assertStringContainsString('Trzech Króli', $this->text($later));
        $this->assertStringContainsString(__('storefront.hours.closed'), $this->text($later));
    }

    public function test_the_note_is_printed_under_the_week(): void
    {
        $branch = $this->branch(['opening_note' => 'W soboty po umówieniu.']);

        $dom = $this->dom($this->html());

        foreach (['contact-pop', 'contact-sheet'] as $id) {
            $this->assertStringEndsWith('W soboty po umówieniu.', $this->text($this->hoursOf($dom, $branch, $id)));
        }
    }

    public function test_a_branch_without_an_address_and_coordinates_has_no_directions(): void
    {
        $branch = $this->branch(['street' => null, 'building' => null, 'postal_code' => null, 'city' => null, 'latitude' => null, 'longitude' => null]);

        $dom = $this->dom($this->html());

        $this->assertCount(0, $this->all($dom, './/a[@target="_blank"]', $this->barNode($dom)));
        $this->assertSame('', $this->text($this->actionsOf($dom, $branch)));
        $this->assertCount(7, $this->week($dom, $this->hoursOf($dom, $branch)));
    }

    public function test_coordinates_alone_give_the_bar_the_same_directions_as_the_card(): void
    {
        $branch = $this->branch(['street' => null, 'building' => null, 'postal_code' => null, 'city' => null, 'latitude' => 50.0614, 'longitude' => 19.9366]);

        $dom = $this->dom($this->html());
        $link = $this->one($dom, './/a[@target="_blank"]', $this->actionsOf($dom, $branch));

        $this->assertSame(BranchRoute::url($branch->refresh()), $link->getAttribute('href'));
    }

    public function test_a_branch_with_nothing_to_show_prints_no_button(): void
    {
        $this->branch(['street' => null, 'building' => null, 'postal_code' => null, 'city' => null, 'opening_hours' => null, 'latitude' => null, 'longitude' => null]);

        $html = $this->html();
        $dom = $this->dom($html);

        $this->assertCount(0, $this->all($dom, './/button', $this->barNode($dom)));
        $this->assertStringNotContainsString('contact-sheet', $html);
        $this->one($dom, './/a[@href="tel:600100200"]', $this->barNode($dom));
        $this->assertStringContainsString('max-md:hidden', $this->barNode($dom)->getAttribute('class'));
    }

    public function test_a_company_without_branches_prints_its_address_and_number(): void
    {
        $this->setting($this->org, 'contact.phone', '500 100 200');
        $this->setting($this->org, 'contact.address_line', 'Rynek 1');

        $html = $this->html();
        $dom = $this->dom($html);
        $bar = $this->barNode($dom);

        $this->assertCount(0, $this->all($dom, './/button', $bar));
        $this->assertStringContainsString('Rynek 1', $this->text($bar));
        $this->one($dom, './/a[@href="tel:500100200"]', $bar);
        $this->assertStringContainsString('max-md:hidden', $bar->getAttribute('class'));
        $this->assertStringNotContainsString('has-contact-bar-phone', $this->htmlTag($html));
    }

    public function test_no_number_anywhere_means_no_call_link(): void
    {
        $branch = $this->branch(['phone' => null]);

        $html = $this->html();
        $dom = $this->dom($html);

        $this->assertStringNotContainsString('href="tel:', $html);
        $this->assertCount(1, $this->all($dom, './/a', $this->actionsOf($dom, $branch, 'contact-sheet')), 'directions only');
        $this->assertStringNotContainsString(__('storefront.dock.call'), (string) $this->dock($html));
        $this->assertStringContainsString('Otwarte do 17:00', $this->text($this->trigger($dom)));
    }

    public function test_a_branch_with_only_an_email_keeps_the_call_buttons_with_the_company_number(): void
    {
        $this->branch(['phone' => null]);
        $chosen = $this->secondBranch(['phone' => null, 'email' => 'poludnie@example.com']);
        $this->setting($this->org, 'contact.phone', '500 100 200');
        $product = $this->product($this->org);

        $html = $this->html($product->publicUrl(false), $chosen);
        $dom = $this->dom($html);

        $this->one($dom, './/a[@href="tel:500100200" and @data-bar-control]', $this->barNode($dom));
        $this->one($dom, './/a[@href="tel:500100200"]', $this->actionsOf($dom, $chosen, 'contact-sheet'));
        $this->assertStringContainsString('href="tel:500100200"', (string) $this->dock($html));
        $this->assertStringContainsString(__('services.show.or_call', ['phone' => '500 100 200']), $html);
    }

    public function test_branch_texts_are_escaped(): void
    {
        $name = '<img src=x onerror=alert(1)>';
        $reason = '"><script>alert(2)</script>';
        $note = '<script>alert(3)</script>';
        $this->branch([
            'name' => $name,
            'street' => '<img src=y>',
            'opening_note' => $note,
            'opening_exceptions' => [
                ['date' => '2027-01-01', 'hours' => null, 'reason' => $reason],
                ['date' => '2027-01-06', 'hours' => null, 'reason' => $reason],
            ],
        ]);
        $this->secondBranch();

        $html = $this->html();
        $dom = $this->dom($html);

        $this->assertStringNotContainsString('<img src=', $html);
        $this->assertStringNotContainsString('<script>alert(', $html);
        $this->assertCount(0, $this->all($dom, './/img | .//script', $this->barNode($dom)));
        $text = $this->text($this->panel($dom));
        foreach ([$name, $reason, $note, '<img src=y>'] as $value) {
            $this->assertStringContainsString($value, $text);
        }
    }

    public function test_every_bar_colour_is_variables_on_the_root_and_the_panel_stays_light(): void
    {
        $this->branch();

        // choice => [custom colour, what hover moves the background towards]
        $cases = [
            'dark' => [null, 'var(--bar-text) 14%'],
            'light' => [null, 'var(--bar-text) 7%'],
            'brand' => [null, '#000000 22%'],
            'custom' => ['#336699', '#000000 22%'],
        ];

        foreach ($cases as $choice => [$custom, $towards]) {
            $this->setting($this->org, 'contact_bar.colour', $choice);
            if ($custom !== null) {
                $this->setting($this->org, 'contact_bar.custom_colour', $custom);
            }
            $this->app->forgetScopedInstances();

            $dom = $this->dom($this->html());
            $bar = $this->barNode($dom);

            $this->assertStringStartsWith('--bar-bg: #', $bar->getAttribute('style'), $choice);
            $this->assertStringContainsString("--bar-hover: color-mix(in oklab, var(--bar-bg), {$towards});", $bar->getAttribute('style'), $choice);
            $this->assertStringContainsString('bg-(--bar-bg)', $bar->getAttribute('class'));
            $this->assertStringContainsString('contact-panel', $this->panel($dom)->getAttribute('class'));
            $this->assertStringNotContainsString('--bar-', $this->panel($dom)->getAttribute('class'));
        }

        $this->assertStringContainsString(ContactBarColours::for('custom', '#336699', '#000000')->cssVariables(), $bar->getAttribute('style'));
    }

    public function test_the_dot_says_open_or_not(): void
    {
        $this->branch();
        $this->travelTo(CarbonImmutable::parse('2026-12-29 20:00', 'Europe/Warsaw'));

        $dom = $this->dom($this->html());

        $this->assertSame('false', $this->one($dom, './/span[@data-open]', $this->trigger($dom))->getAttribute('data-open'));
        $this->assertStringContainsString('Zamknięte, otwieramy jutro o 7:00', $this->text($this->trigger($dom)));
        $this->assertStringContainsString('Zamknięte · jutro od 7:00', $this->text($this->phoneTrigger($dom)));
    }

    public function test_a_disabled_bar_returns_the_switcher_to_the_header(): void
    {
        $this->branch();
        $this->secondBranch();
        $this->setting($this->org, 'contact_bar.enabled', false);

        $html = $this->html();

        $this->assertNoBar($html);
        $this->assertStringNotContainsString('contact-pop', $html);
        $this->assertStringNotContainsString('contact-sheet', $html);
        $this->assertStringContainsString('role="menuitemradio"', $this->header($html));
        $this->assertStringContainsString(__('storefront.nav.choose_branch'), $this->header($html));
        $this->assertSame(4, substr_count($html, 'role="menuitemradio"'));
        $this->assertStringNotContainsString('has-contact-bar', $this->htmlTag($html));
    }

    public function test_a_company_without_any_contact_gets_no_bar(): void
    {
        $html = $this->html();

        $this->assertNoBar($html);
        $this->assertStringNotContainsString('has-contact-bar', $this->htmlTag($html));
    }

    public function test_without_a_company_nothing_is_printed(): void
    {
        $this->branch();

        $html = $this->get('http://registro.local/')->assertOk()->getContent();

        $this->assertNoBar($html);
        $this->assertNull($this->dock($html));
        $this->assertStringNotContainsString('inquiryForm(', $html);
        $this->assertStringNotContainsString('has-contact', $this->htmlTag($html));
    }

    public function test_the_header_takes_no_space_twice(): void
    {
        $html = $this->html();

        $this->assertStringContainsString('class="site-top"', $html);
        $this->assertStringNotContainsString('<div class="h-16"></div>', $html);
    }

    // ── Cards ──

    public function test_the_cards_print_the_grouped_week_and_the_note(): void
    {
        $branch = $this->branch(['opening_note' => 'W soboty po umówieniu.']);

        $html = $this->page([
            ['type' => 'content_grid', 'data' => ['content_type' => 'locations', 'content_items' => [$branch->id]]],
            ['type' => 'inquiry_form', 'data' => []],
        ]);
        $dom = $this->dom($html);
        $range = __('storefront.hours.day_range', ['from' => __('storefront.hours.days.monday'), 'to' => __('storefront.hours.days_to.friday')]);

        $card = $this->one($dom, '//article['.$this->hasClass('branch-card').']');
        $this->assertStringContainsString($range, $this->text($card));
        $this->assertStringContainsString('7:00–17:00', $this->text($card));
        $this->assertStringContainsString('W soboty po umówieniu.', $this->text($card));
        // Structured data keeps reading the stored rows
        $this->assertStringContainsString('openingHoursSpecification', $this->text($this->one($dom, './/script', $card)));

        $aside = $this->one($dom, '//aside[.//dl]');
        $this->assertStringContainsString($range, $this->text($this->one($dom, './/dl', $aside)));
        $this->assertStringContainsString('W soboty po umówieniu.', $this->text($aside));
        $today = strpos($this->text($aside), 'Otwarte do 17:00');
        $this->assertNotFalse($today);
        $this->assertLessThan(strpos($this->text($aside), $range), $today, 'the state comes above the week');
    }

    // ── Dock and dialogs ──

    public function test_the_general_dialog_on_a_page_without_a_form(): void
    {
        $this->branch();
        $this->product($this->org);

        $html = $this->html();
        $dock = (string) $this->dock($html);

        $this->assertStringContainsString('href="tel:600100200"', $dock);
        $this->assertStringContainsString(__('storefront.dock.call'), $dock);
        $this->assertStringContainsString('@click="openDialog($el)"', $dock);
        $this->assertDialogs(1, $html);
        $this->assertStringContainsString('action="'.self::HOST.'/zapytanie"', $html);
        $this->assertStringContainsString(e(__('storefront.ask_modal.title')), $html);
        $this->assertStringContainsString(__('storefront.ask_modal.intro'), $html);
        $this->assertStringNotContainsString('name="service_id"', $html);
        $this->assertSame(1, preg_match('~<textarea[^>]*name="message"[^>]*>~s', $html, $textarea));
        $this->assertStringContainsString('required', $textarea[0]);
    }

    public function test_without_javascript_only_the_dialog_button_is_hidden(): void
    {
        $this->branch();

        $dock = (string) $this->dock($this->html());

        $this->assertSame(1, preg_match('~<button[^>]*openDialog[^>]*>~', $dock, $button));
        $this->assertStringContainsString('x-cloak', $button[0]);
        $this->assertSame(1, substr_count($dock, 'x-cloak'));
    }

    public function test_the_product_page_keeps_its_own_dialog_only(): void
    {
        $this->branch();
        $product = $this->product($this->org);

        $html = $this->html($product->publicUrl(false));

        $this->assertDialogs(1, $html);
        $this->assertStringContainsString('@click="openDialog($el)"', (string) $this->dock($html));
        $this->assertStringContainsString('action="'.self::HOST.'/uslugi/'.$product->slug.'/zapytaj"', $html);
        $this->assertStringNotContainsString(self::HOST.'/zapytanie"', $html);
        $this->assertUniqueIds($this->dom($html));
    }

    public function test_the_category_page_has_the_dock(): void
    {
        $this->branch();
        RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Koparki', 'slug' => 'koparki', 'is_active' => true]);

        $html = $this->html('/wypozyczalnia/koparki');

        $this->assertNotNull($this->dock($html));
        $this->assertDialogs(1, $html);
    }

    public function test_a_page_with_inquiry_blocks_leads_to_the_first_and_prints_no_dialog(): void
    {
        $this->branch();

        $html = $this->page([
            ['type' => 'inquiry_form', 'data' => ['heading' => 'Pierwszy']],
            ['type' => 'inquiry_form', 'data' => ['heading' => 'Drugi']],
        ]);

        preg_match_all('~<div id="(inquiry-block-[a-z0-9]+-form)"~', $html, $forms);
        $this->assertCount(2, $forms[1]);

        $dock = (string) $this->dock($html);
        $this->assertStringContainsString('href="#'.$forms[1][0].'"', $dock);
        $this->assertStringContainsString("toForm('".$forms[1][0]."')", $dock);
        $this->assertStringNotContainsString('openDialog', $dock);
        $this->assertStringNotContainsString('x-cloak', $dock, 'the link works without JavaScript');
        $this->assertDialogs(0, $html);
    }

    public function test_without_the_inquiry_modules_only_the_call_button_is_left(): void
    {
        $this->branch();
        $this->org->forceFill(['settings' => ['modules' => ['rentals' => false, 'services' => false]]])->save();

        $html = $this->html();
        $dock = (string) $this->dock($html);

        $this->assertStringContainsString('href="tel:600100200"', $dock);
        $this->assertStringNotContainsString(__('storefront.dock.ask'), $dock);
        $this->assertDialogs(0, $html);
        $this->assertStringNotContainsString('inquiryForm(', $html);
    }

    public function test_the_cart_has_no_dock(): void
    {
        $this->branch();
        $this->actingAs(User::factory()->create());

        $html = $this->html('/koszyk');

        $this->barNode($this->dom($html));
        $this->assertNull($this->dock($html));
        $this->assertDialogs(0, $html);
        $this->assertStringNotContainsString('has-contact-dock', $html);
    }

    public function test_disabled_phone_buttons_print_no_dock(): void
    {
        $this->branch();
        $this->setting($this->org, 'contact_bar.phone_buttons_enabled', false);

        $html = $this->html();

        $this->assertNull($this->dock($html));
        $this->assertDialogs(0, $html);
        $this->barNode($this->dom($html));
    }

    public function test_two_numbers_in_one_field_dial_the_first(): void
    {
        $this->setting($this->org, 'contact.phone', '500 100 200 / 600 100 200');
        $product = $this->product($this->org);

        $html = $this->html($product->publicUrl(false));

        // Bar, "call" button of the product, dock and footer
        $this->assertSame(4, substr_count($html, 'href="tel:500100200"'));
        $this->assertSame(0, preg_match('~href="tel:[^"]*[ /]~', $html));
        $this->assertStringContainsString('500 100 200 / 600 100 200', $html);
    }

    public function test_a_footer_phone_without_digits_is_text_not_a_link(): void
    {
        $this->setting($this->org, 'contact.phone', 'infolinia');

        $html = $this->html();

        $this->assertSame(1, preg_match('~<footer.*?</footer>~s', $html, $footer));
        $this->assertStringContainsString('infolinia', $footer[0]);
        $this->assertStringNotContainsString('href="tel:', $html);
    }
}
