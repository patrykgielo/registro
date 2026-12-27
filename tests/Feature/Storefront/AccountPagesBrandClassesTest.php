<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Models\Organization;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The password pages (x-ios.button) and the customer profile used `*-primary-*` classes. design-tokens.css has no
 * `primary` colour scale, so Tailwind generated nothing: white labels with no background (app/docs/features/
 * tenant-branding.md, "Sixth pass").
 */
class AccountPagesBrandClassesTest extends TestCase
{
    use RefreshDatabase;

    /** The lookbehind keeps the legitimate `text-text-primary` token out. */
    private const DEAD_CLASS = '/(?<![\w-])(bg|text|border|from|to|via|ring|accent|outline|fill|stroke|divide|placeholder|decoration|shadow|caret)-primary(-[0-9]+)?(\/[0-9]+)?\b/';

    private const BRAND_BACKGROUND = 'bg-(--brand-fill,var(--color-brand))';

    private const BRAND_LABEL = 'text-(--brand-on-fill,var(--color-text-inverse))';

    private const HOST = 'http://konto.registro.local';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);

        // auto detailing: the only profile with the vehicle page
        $this->org = Organization::factory()->autoDetailing()->create(['slug' => 'konto', 'owner_id' => User::factory()]);
    }

    private function assertBrandSubmitButton(string $html, string $label): void
    {
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="utf-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $classes = [];

        /** @var DOMElement $button */
        foreach ((new DOMXPath($document))->query('//button[@type="submit"]') as $button) {
            if (trim($button->textContent) === $label) {
                $classes[] = $button->getAttribute('class');
            }
        }

        $this->assertNotEmpty($classes, "no submit button labelled '{$label}'");

        foreach ($classes as $class) {
            $this->assertStringContainsString(self::BRAND_BACKGROUND, $class, "'{$label}' has no background");
            $this->assertStringContainsString(self::BRAND_LABEL, $class, "'{$label}' has no label colour");
        }
    }

    private function assertNoDeadClass(string $html): void
    {
        $this->assertDoesNotMatchRegularExpression(self::DEAD_CLASS, $html);
    }

    private function page(string $path): string
    {
        $html = $this->get(self::HOST.$path)->assertOk()->getContent();

        $this->assertNoDeadClass($html);

        return $html;
    }

    public function test_guest_password_pages_have_a_visible_submit_button(): void
    {
        $this->assertBrandSubmitButton($this->page('/password/reset'), __('account.forgot.submit'));
        $this->assertBrandSubmitButton($this->page('/password/reset/token'), __('account.reset.submit'));

        $user = User::factory()->create();
        $token = $user->initiatePasswordSetup();

        $this->assertBrandSubmitButton($this->page('/password/setup/'.$token), __('account.setup.submit'));

        // no submit button here, only the link back to the login page
        $this->assertStringContainsString(__('account.expired.back'), $this->page('/password/setup/unknown'));
    }

    public function test_the_password_confirmation_page_has_a_visible_submit_button(): void
    {
        $this->actingAs(User::factory()->create());

        $this->assertBrandSubmitButton($this->page('/password/confirm'), __('account.confirm.submit'));
    }

    public function test_the_verification_view_has_a_visible_submit_button(): void
    {
        // No verification routes are registered, so the view cannot be requested: give its form a target.
        Route::post('/test-resend')->name('verification.resend');
        Route::getRoutes()->refreshNameLookups();

        $html = view('auth.verify')->render();

        $this->assertNoDeadClass($html);
        $this->assertBrandSubmitButton($html, __('account.verify.resend'));
    }

    public function test_every_profile_page_has_visible_submit_buttons(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $index = $this->page('/moje-konto');
        $this->assertStringContainsString(self::BRAND_BACKGROUND, $index, 'the initial in the avatar circle');

        $this->assertBrandSubmitButton($this->page('/moje-konto/dane-osobowe'), __('Zapisz zmiany'));
        $this->assertBrandSubmitButton($this->page('/moje-konto/pojazd'), __('Dodaj pojazd'));
        $this->assertBrandSubmitButton($this->page('/moje-konto/adres'), __('Dodaj adres'));
        $this->assertBrandSubmitButton($this->page('/moje-konto/powiadomienia'), __('Zapisz preferencje'));

        $security = $this->page('/moje-konto/bezpieczenstwo');
        $this->assertBrandSubmitButton($security, __('Zmień hasło'));
        $this->assertBrandSubmitButton($security, __('Wyślij link weryfikacyjny'));

        $user->addresses()->create(['organization_id' => $this->org->id, 'address' => 'Rynek 1, Wrocław', 'latitude' => 51.11, 'longitude' => 17.03]);

        $this->assertBrandSubmitButton($this->page('/moje-konto/adres'), __('Zapisz zmiany'));
    }

    /** States a page render does not reach (saved vehicle, unused button variants) are covered at source level. */
    public function test_the_fixed_views_hold_no_dead_primary_class(): void
    {
        $files = [
            resource_path('views/components/ios/button.blade.php'),
            ...array_map(fn ($file): string => $file->getPathname(), File::allFiles(resource_path('views/profile'))),
        ];

        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression(self::DEAD_CLASS, File::get($file), $file);
        }
    }
}
