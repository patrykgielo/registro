<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Models\Organization;
use App\Models\User;
use App\Models\UserAddress;
use App\Models\UserVehicle;
use App\Models\VehicleType;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * The buttons of the customer profile called JavaScript that did not exist, the dialogs were printed before the
 * doctype and their validation errors showed up under another form (app/docs/features/profil-klienta-email-i-dane.md).
 * Feature tests do not run JavaScript, so this pins what the server sends.
 */
class ProfileSecurityPageTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://konto.registro.local';

    private const SECURITY = self::HOST.'/moje-konto/bezpieczenstwo';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);

        // auto detailing: the only profile with vehicles
        Organization::factory()->autoDetailing()->create(['slug' => 'konto', 'owner_id' => User::factory()]);

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    private function dom(string $html): DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="utf-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function page(string $url): string
    {
        return $this->get($url)->assertOk()->getContent();
    }

    private function element(DOMXPath $dom, string $query): DOMElement
    {
        $nodes = $dom->query($query);
        $this->assertSame(1, $nodes->length, "expected exactly one element for {$query}");

        return $nodes->item(0);
    }

    private function isOpenOnLoad(DOMXPath $dom, string $dialog): bool
    {
        $state = $this->element($dom, "//*[@id='{$dialog}']/ancestor::*[@x-data][1]")->getAttribute('x-data');
        $this->assertMatchesRegularExpression('/open: (true|false),/', $state);

        return str_contains($state, 'open: true,');
    }

    private function passwordForm(DOMXPath $dom): string
    {
        return $this->element($dom, "//input[@id='current_password']/ancestor::form")->textContent;
    }

    private function submitFromSecurityPage(string $method, string $path, array $data): DOMXPath
    {
        $response = $this->from(self::SECURITY)->followingRedirects()->{$method}(self::HOST.$path, $data);

        return $this->dom($response->assertOk()->getContent());
    }

    private function givePendingEmailChange(): void
    {
        $this->user->forceFill([
            'pending_email' => 'nowy@example.com',
            'pending_email_token' => 'token',
            'pending_email_expires_at' => now()->addDay(),
        ])->save();
    }

    public function test_the_security_page_starts_with_the_doctype(): void
    {
        $this->assertStringStartsWith('<!DOCTYPE html>', ltrim($this->page(self::SECURITY)));
    }

    public function test_every_inline_handler_on_the_profile_pages_calls_a_function_the_page_defines(): void
    {
        $organizationId = Organization::where('slug', 'konto')->value('id');

        UserAddress::create([
            'organization_id' => $organizationId,
            'user_id' => $this->user->id,
            'address' => 'ul. Testowa 1, Warszawa',
            'latitude' => 52.2297,
            'longitude' => 21.0122,
        ]);
        UserVehicle::create([
            'organization_id' => $organizationId,
            'user_id' => $this->user->id,
            'vehicle_type_id' => VehicleType::query()->value('id'),
            'custom_brand' => 'Testowa',
            'custom_model' => 'Model',
            'year' => 2020,
        ]);
        $this->givePendingEmailChange();

        $called = [];
        $undefined = [];

        foreach (['', '/dane-osobowe', '/pojazd', '/adres', '/powiadomienia', '/bezpieczenstwo'] as $path) {
            $html = $this->page(self::HOST.'/moje-konto'.$path);

            foreach ($this->dom($html)->query("//@*[starts-with(name(), 'on')]") as $handler) {
                // bare calls only: `this.form.submit()` is a method of an element, not a function of the page
                preg_match_all('/(?<![.\w$])([A-Za-z_$][\w$]*)\s*\(/', $handler->nodeValue, $matches);

                foreach (array_diff($matches[1], ['if', 'confirm', 'alert']) as $name) {
                    $called[$name] = true;

                    if (! preg_match('/function\s+'.preg_quote($name, '/').'\s*\(/', $html)) {
                        $undefined[] = "/moje-konto{$path}: {$handler->nodeName}=\"{$handler->nodeValue}\"";
                    }
                }
            }
        }

        $this->assertSame([], $undefined, "handlers calling functions that do not exist:\n".implode("\n", $undefined));
        $this->assertArrayHasKey('confirmDeleteAddress', $called, 'the address page was not walked with an address');
        $this->assertArrayHasKey('confirmDeleteVehicle', $called, 'the vehicle page was not walked with a vehicle');
    }

    public function test_change_email_on_the_personal_page_links_to_the_email_section(): void
    {
        $personal = $this->dom($this->page(self::HOST.'/moje-konto/dane-osobowe'));

        $this->element($personal, "//a[@href='".self::SECURITY."#zmiana-email']");

        $this->element($this->dom($this->page(self::SECURITY)), "//*[@id='zmiana-email']");
    }

    public function test_the_data_export_is_a_plain_link_to_the_file(): void
    {
        $dom = $this->dom($this->page(self::SECURITY));

        $link = $this->element($dom, "//a[@href='".self::HOST."/moje-konto/eksport-danych']");

        $this->assertStringContainsString(__('Pobierz moje dane (JSON)'), $link->textContent);
        // over the limit the route redirects to this page, which must not be saved as the file
        $this->assertFalse($link->hasAttribute('download'));
    }

    public function test_the_export_list_names_vehicles_only_when_the_tenant_has_them(): void
    {
        $withVehicles = $this->page(self::SECURITY);

        $this->assertStringContainsString(__('profile.export.item_vehicles'), $withVehicles);
        $this->assertStringContainsString(__('profile.export.intro_with_vehicles'), $withVehicles);

        Organization::factory()->equipmentRental()->create(['slug' => 'sprzet', 'owner_id' => User::factory()]);
        $this->app->forgetScopedInstances();

        $without = $this->page('http://sprzet.registro.local/moje-konto/bezpieczenstwo');

        $this->assertStringNotContainsString(__('profile.export.item_vehicles'), $without);
        $this->assertStringContainsString(__('profile.export.intro'), $without);
        $this->assertStringContainsString(__('profile.export.item_bookings'), $without);
    }

    public function test_both_dialogs_are_named_closed_and_have_a_trigger(): void
    {
        $dom = $this->dom($this->page(self::SECURITY));

        foreach (['change-email', 'delete-account'] as $name) {
            $dialog = $this->element($dom, "//*[@id='{$name}-dialog']");

            $this->assertSame('dialog', $dialog->getAttribute('role'));
            $this->assertSame('true', $dialog->getAttribute('aria-modal'));
            $this->element($dom, "//*[@id='".$dialog->getAttribute('aria-labelledby')."']");
            $this->element($dom, "//*[@id='{$name}-dialog']//button[@aria-label='".__('profile.dialog.close')."']");
            $this->element($dom, "//button[@id='{$name}-trigger']");
            $this->assertFalse($this->isOpenOnLoad($dom, "{$name}-dialog"));
        }
    }

    public function test_a_wrong_password_for_the_email_change_is_reported_in_its_dialog(): void
    {
        $dom = $this->submitFromSecurityPage('post', '/moje-konto/email/zmien', [
            'email' => 'nowy@example.com',
            'password' => 'wrong-password',
        ]);

        $this->assertTrue($this->isOpenOnLoad($dom, 'change-email-dialog'));
        $this->assertFalse($this->isOpenOnLoad($dom, 'delete-account-dialog'));

        $error = $this->element($dom, "//*[@id='change-email-dialog']//*[@id='modal_password-error']");
        $this->assertNotSame('', trim($error->textContent));

        $password = $this->element($dom, "//input[@id='modal_password']");
        $this->assertSame('true', $password->getAttribute('aria-invalid'));
        $this->assertSame('modal_password-error', $password->getAttribute('aria-describedby'));
        $this->assertTrue($password->hasAttribute('autofocus'));
        $this->assertSame('', $password->getAttribute('value'));

        $this->assertSame('nowy@example.com', $this->element($dom, "//input[@id='modal_email']")->getAttribute('value'));
        $this->assertStringNotContainsString(trim($error->textContent), $this->passwordForm($dom));
    }

    public function test_a_taken_email_address_is_reported_at_the_address_field(): void
    {
        User::factory()->create(['email' => 'zajety@example.com']);

        $dom = $this->submitFromSecurityPage('post', '/moje-konto/email/zmien', [
            'email' => 'zajety@example.com',
            'password' => 'password',
        ]);

        $this->assertTrue($this->isOpenOnLoad($dom, 'change-email-dialog'));
        $this->element($dom, "//*[@id='change-email-dialog']//*[@id='modal_email-error']");
        $this->assertSame('true', $this->element($dom, "//input[@id='modal_email']")->getAttribute('aria-invalid'));
    }

    public function test_a_wrong_password_for_the_account_deletion_is_reported_in_its_dialog(): void
    {
        $dom = $this->submitFromSecurityPage('post', '/moje-konto/usun-konto', [
            'password' => 'wrong-password',
            'confirmation' => '1',
        ]);

        $this->assertTrue($this->isOpenOnLoad($dom, 'delete-account-dialog'));
        $this->assertFalse($this->isOpenOnLoad($dom, 'change-email-dialog'));

        $error = $this->element($dom, "//*[@id='delete-account-dialog']//*[@id='delete_password-error']");
        $this->assertSame('true', $this->element($dom, "//input[@id='delete_password']")->getAttribute('aria-invalid'));
        $this->assertStringNotContainsString(trim($error->textContent), $this->passwordForm($dom));
    }

    public function test_a_wrong_current_password_is_reported_under_the_password_form_only(): void
    {
        $dom = $this->submitFromSecurityPage('patch', '/moje-konto/haslo', [
            'current_password' => 'wrong-password',
            'password' => 'Nowe-Haslo-123!',
            'password_confirmation' => 'Nowe-Haslo-123!',
        ]);

        $error = $this->element($dom, "//*[@id='current_password-error']");
        $this->assertStringContainsString(trim($error->textContent), $this->passwordForm($dom));
        $this->assertSame('true', $this->element($dom, "//input[@id='current_password']")->getAttribute('aria-invalid'));

        $this->assertFalse($this->isOpenOnLoad($dom, 'change-email-dialog'));
        $this->assertFalse($this->isOpenOnLoad($dom, 'delete-account-dialog'));
    }

    public function test_a_pending_email_change_can_be_cancelled_from_the_notice(): void
    {
        $action = self::HOST.'/moje-konto/email/anuluj';

        $this->assertSame(0, $this->dom($this->page(self::SECURITY))->query("//form[@action='{$action}']")->length);

        $this->givePendingEmailChange();

        $dom = $this->dom($this->page(self::SECURITY));
        $form = $this->element($dom, "//*[@id='zmiana-email']//form[@action='{$action}']");

        $this->assertSame('POST', strtoupper($form->getAttribute('method')));
        $this->element($dom, "//form[@action='{$action}']//input[@name='_token']");
        $this->element($dom, "//form[@action='{$action}']//button[@type='submit']");
    }
}
