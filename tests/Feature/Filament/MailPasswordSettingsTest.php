<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\SystemSettings;
use App\Models\Organization;
use App\Models\Setting;
use App\Models\User;
use App\Services\Email\SmtpMailer;
use App\Support\Settings\MailServer;
use App\Support\Settings\SettingsManager;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Throwable;

/** app/docs/features/system-settings.md, "The mail server and its password". */
class MailPasswordSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM = [
        'smtp_host' => 'poczta.platforma.test',
        'smtp_port' => 587,
        'smtp_encryption' => 'tls',
        'smtp_username' => 'login-platformy',
        'smtp_password' => 'haslo-platformy',
        'from_name' => 'Platforma',
        'from_address' => 'poczta@platforma.test',
        'retry_attempts' => 3,
        'backoff_seconds' => 60,
    ];

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->org->enableModule('communication');

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->org->id);

        Setting::withoutGlobalScope('organization')->delete();

        foreach (self::PLATFORM as $key => $value) {
            app(SettingsManager::class)->setGlobal("email.{$key}", $value);
        }

        $this->actingAs($admin);
        Filament::setTenant($this->org);

        config(['mail.platform' => [
            'smtp_host' => 'env.platforma.test',
            'smtp_port' => 2525,
            'smtp_encryption' => 'tls',
            'smtp_username' => 'login-env',
            'smtp_password' => 'haslo-env',
        ]]);
    }

    public function test_no_stored_login_of_the_platform_and_no_password_reaches_the_browser(): void
    {
        $page = $this->page()->assertSee('Używane jest konto pocztowe platformy.');

        $this->assertNull($page->get('data.email.smtp_password'));
        $this->assertNull($page->get('data.email.smtp_username'));
        $this->assertStringNotContainsString('haslo-platformy', $page->html());
        $this->assertStringNotContainsString('login-platformy', $page->html());

        $this->storeOwnLogin();
        $page = $this->page()->assertSee('Hasło jest zapisane. Zostaw puste, aby go nie zmieniać.');

        $this->assertSame('login-firmy', $page->get('data.email.smtp_username'));
        $this->assertStringNotContainsString('haslo-firmy', $page->html());
    }

    public function test_the_hint_says_when_no_password_is_stored(): void
    {
        app(SettingsManager::class)->setGlobal('email.smtp_password', null);
        config(['mail.platform.smtp_password' => null]);

        $this->page()->assertSee('Hasło nie jest zapisane.');
    }

    public function test_a_blank_field_keeps_the_stored_password(): void
    {
        $this->storeOwnLogin();

        $this->page()->set('data.email.from_name', 'Firma')->call('saveEmailSettings')->assertHasNoErrors();

        $this->assertSame('Firma', $this->own('from_name'));
        $this->assertSame('haslo-firmy', $this->own('smtp_password'));
        $this->assertSame(['poczta.firma.test', 'login-firmy', 'haslo-firmy'], $this->mailLogin());
    }

    public function test_an_untouched_save_keeps_the_company_on_the_platform_account(): void
    {
        $this->page()->call('saveEmailSettings')->assertHasNoErrors();

        foreach (MailServer::KEYS as $key) {
            $this->assertNull($this->own($key), $key);
        }

        app(SettingsManager::class)->setGlobal('email.smtp_host', 'nowa.platforma.test');
        app(SettingsManager::class)->setGlobal('email.smtp_username', 'nowy-login');
        app(SettingsManager::class)->setGlobal('email.smtp_password', 'nowe-haslo');

        $this->assertSame(['nowa.platforma.test', 'nowy-login', 'nowe-haslo'], $this->mailLogin());
    }

    public function test_a_typed_password_is_stored_and_leaves_the_page(): void
    {
        $page = $this->page()
            ->set('data.email.smtp_host', 'poczta.firma.test')
            ->set('data.email.smtp_username', 'login-firmy')
            ->set('data.email.smtp_password', 'nowe-haslo')
            ->call('saveEmailSettings')
            ->assertHasNoErrors();

        $this->assertSame('nowe-haslo', $this->own('smtp_password'));
        $this->assertNull($page->get('data.email.smtp_password'));
        $this->assertSame(['poczta.firma.test', 'login-firmy', 'nowe-haslo'], $this->mailLogin());
    }

    /** @return array<string, array{string, string}> */
    public static function newDestinations(): array
    {
        return [
            'server' => ['smtp_host', 'obcy.test'],
            'username' => ['smtp_username', 'inny-login'],
        ];
    }

    #[DataProvider('newDestinations')]
    public function test_a_new_server_or_username_needs_the_password_again(string $key, string $value): void
    {
        $this->storeOwnLogin();
        $before = $this->mailLogin();

        $page = $this->page()
            ->set("data.email.{$key}", $value)
            ->call('saveEmailSettings')
            ->assertHasErrors(['data.email.smtp_password']);

        $this->assertSame($before, $this->mailLogin(), 'nothing of a refused tab is stored');

        $page->set('data.email.smtp_password', 'nowe-haslo')
            ->call('saveEmailSettings')
            ->assertHasNoErrors();

        $this->assertSame('nowe-haslo', $this->mailLogin()[2]);
    }

    public function test_a_login_must_be_complete(): void
    {
        $this->page()
            ->set('data.email.smtp_username', 'login-firmy')
            ->call('saveEmailSettings')
            ->assertHasErrors(['data.email.smtp_password']);

        $this->page()
            ->set('data.email.smtp_password', 'haslo-firmy')
            ->call('saveEmailSettings')
            ->assertHasErrors(['data.email.smtp_username']);

        $this->assertSame('haslo-platformy', $this->mailLogin()[2]);
    }

    public function test_a_save_that_fails_halfway_stores_nothing(): void
    {
        $this->storeOwnLogin();

        Setting::saving(function (Setting $setting): void {
            throw_if($setting->key === 'smtp_password', new RuntimeException('disk full'));
        });

        try {
            $this->page()
                ->set('data.email.smtp_host', 'obcy.test')
                ->set('data.email.smtp_password', 'cokolwiek')
                ->call('saveEmailSettings');
            $this->fail('The password write should have thrown.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('disk full', $e->getMessage());
        }

        $this->assertSame(['poczta.firma.test', 'login-firmy', 'haslo-firmy'], $this->mailLogin());
    }

    public function test_an_own_login_on_the_platform_server_does_not_follow_the_platform_to_another_one(): void
    {
        $this->page()
            ->set('data.email.smtp_username', 'login-firmy')
            ->set('data.email.smtp_password', 'haslo-firmy')
            ->call('saveEmailSettings')
            ->assertHasNoErrors();

        app(SettingsManager::class)->setGlobal('email.smtp_host', 'nowa.platforma.test');

        $this->assertSame(['poczta.platforma.test', 'login-firmy', 'haslo-firmy'], $this->mailLogin());
    }

    public function test_an_own_server_keeps_the_port_it_shares_with_the_platform(): void
    {
        $this->page()->set('data.email.smtp_host', 'poczta.firma.test')->call('saveEmailSettings')->assertHasNoErrors();

        app(SettingsManager::class)->setGlobal('email.smtp_port', 465);
        app(SettingsManager::class)->setGlobal('email.smtp_encryption', 'ssl');

        $this->assertSame(['poczta.firma.test', null, null], $this->mailLogin());
        $this->assertSame([587, 'tls'], [config('mail.mailers.smtp.port'), config('mail.mailers.smtp.encryption')]);
    }

    public function test_entering_the_platform_server_and_no_login_returns_to_the_platform_account(): void
    {
        $this->storeOwnLogin();

        $this->page()
            ->set('data.email.smtp_host', 'poczta.platforma.test')
            ->set('data.email.smtp_username', '')
            ->call('saveEmailSettings')
            ->assertHasNoErrors();

        $this->assertSame(['poczta.platforma.test', 'login-platformy', 'haslo-platformy'], $this->mailLogin());
    }

    public function test_a_blank_username_removes_the_company_password(): void
    {
        $this->storeOwnLogin();

        $this->page()
            ->set('data.email.smtp_host', 'bez-logowania.test')
            ->set('data.email.smtp_username', '')
            ->call('saveEmailSettings')
            ->assertHasNoErrors();

        $this->assertNull($this->own('smtp_password'));
        $this->assertSame(['bez-logowania.test', null, null], $this->mailLogin());
    }

    public function test_a_company_server_never_gets_the_platform_login(): void
    {
        // Only the server row: the mailer must hold even when the form did not write the rest.
        app(SettingsManager::class)->set('email.smtp_host', 'obcy.test');

        $this->assertSame(['obcy.test', null, null], $this->mailLogin());
    }

    public function test_the_platform_server_keeps_the_platform_login(): void
    {
        $this->assertSame(['poczta.platforma.test', 'login-platformy', 'haslo-platformy'], $this->mailLogin());

        app(SettingsManager::class)->set('email.smtp_host', ' Poczta.Platforma.test');
        $this->assertSame('haslo-platformy', $this->mailLogin()[2]);

        app(SettingsManager::class)->set('email.smtp_username', 'login-bez-hasla');
        $this->assertSame(['login-platformy', 'haslo-platformy'], array_slice($this->mailLogin(), 1), 'half a login is no login');
    }

    public function test_the_environment_is_the_platform_when_it_stored_nothing(): void
    {
        Setting::withoutGlobalScope('organization')->delete();

        $this->assertSame(['env.platforma.test', 'login-env', 'haslo-env'], $this->mailLogin());

        app(SettingsManager::class)->set('email.smtp_host', 'env.platforma.test');
        $this->assertSame(['env.platforma.test', 'login-env', 'haslo-env'], $this->mailLogin());

        app(SettingsManager::class)->set('email.smtp_host', 'obcy.test');
        $this->assertSame(['obcy.test', null, null], $this->mailLogin());
    }

    /** A provisioned installation: the seeded server row, no login row, and the real account in MAIL_*. */
    public function test_a_company_on_the_environment_server_gets_its_login_beside_another_platform_row(): void
    {
        app(SettingsManager::class)->setGlobal('email.smtp_username', null);
        app(SettingsManager::class)->setGlobal('email.smtp_password', null);
        app(SettingsManager::class)->set('email.smtp_host', 'env.platforma.test');

        $this->assertSame(['env.platforma.test', 'login-env', 'haslo-env'], $this->mailLogin());
    }

    private function page(): Testable
    {
        return Livewire::test(SystemSettings::class);
    }

    private function storeOwnLogin(): void
    {
        foreach (['smtp_host' => 'poczta.firma.test', 'smtp_username' => 'login-firmy', 'smtp_password' => 'haslo-firmy'] as $key => $value) {
            app(SettingsManager::class)->set("email.{$key}", $value);
        }
    }

    private function own(string $key): mixed
    {
        return app(SettingsManager::class)->getOwnForOrganization("email.{$key}", $this->org);
    }

    /** @return array{?string, ?string, ?string} host, username and password the mailer would use */
    private function mailLogin(): array
    {
        (new ReflectionMethod(SmtpMailer::class, 'configureSmtp'))->invoke(app(SmtpMailer::class));

        return [
            config('mail.mailers.smtp.host'),
            config('mail.mailers.smtp.username'),
            config('mail.mailers.smtp.password'),
        ];
    }
}
