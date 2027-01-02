<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Filament\Auth\SecondFactorChallenge;
use App\Filament\Platform\Auth\Login;
use App\Filament\Platform\Auth\SetUpSecondFactor;
use App\Filament\Platform\Pages\SignInSecurity;
use App\Filament\Widgets\CacheClearWidget;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Organization;
use App\Models\User;
use App\Support\Auth\PlatformAppAuthentication;
use App\Support\Auth\SecondFactor;
use App\Support\Auth\SecondFactorLimiter;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FAQRCode\Google2FA;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\PassesSecondFactor;
use Tests\TestCase;

/**
 * A super-admin's password does not open anything on its own.
 *
 * Filament asks for the code only on the panel's login page, so most of this file is about the
 * other ways to an authenticated session.
 */
class SuperAdminSecondFactorTest extends TestCase
{
    use PassesSecondFactor;
    use RefreshDatabase;

    private const ROOT = 'http://registro.local';

    private const TENANT = 'http://demo.registro.local';

    private const SET_UP = self::ROOT.'/platform/multi-factor-authentication/set-up';

    private const RECOVERY_CODE = 'aaaaaaaaaa-bbbbbbbbbb';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->withoutMiddleware([ThrottleRequests::class]);
    }

    private function superAdmin(bool $withCode = true): User
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');

        if ($withCode) {
            $this->setUpSecondFactorFor($user);
            $user->forceFill(['app_authentication_recovery_codes' => [Hash::make(self::RECOVERY_CODE)]])->save();
        }

        return $user;
    }

    private function tenant(): Organization
    {
        return Organization::factory()->itemRental()->create(['slug' => 'demo']);
    }

    private function currentCode(string $secret = self::SECOND_FACTOR_SECRET): string
    {
        return app(Google2FA::class)->getCurrentOtp($secret);
    }

    private function wrongCode(): string
    {
        return $this->currentCode() === '000000' ? '000001' : '000000';
    }

    private function usePanel(string $id): void
    {
        Filament::setCurrentPanel(Filament::getPanel($id));

        // See PanelLoginLivewireTest: Livewire::test() builds requests without a session store.
        $this->app->rebinding('request', function ($app, $request): void {
            $request->setLaravelSession($app['session.store']);
        });
    }

    /** @return int number of audit rows of this kind for the user */
    private function audited(User $user, string $event): int
    {
        return AuditLog::withoutGlobalScope('organization')->where('user_id', $user->id)->where('event', $event)->count();
    }

    // ── Ways in ─────────────────────────────────────────────────

    public function test_without_a_code_set_up_only_the_set_up_page_opens(): void
    {
        $this->actingAs($this->superAdmin(withCode: false));

        foreach (['/platform', '/platform/organizations', '/platform/ustawienia', '/platform/logowanie', '/platform/second-factor'] as $path) {
            $this->get(self::ROOT.$path)->assertRedirect(self::SET_UP);
        }

        $this->get(self::SET_UP)->assertOk();
    }

    public function test_a_password_sign_in_on_the_public_login_page_does_not_open_the_platform(): void
    {
        $super = $this->superAdmin();

        $this->post(self::ROOT.'/login', ['email' => $super->email, 'password' => 'password'])
            ->assertRedirect(self::ROOT.'/platform');
        $this->assertAuthenticatedAs($super);

        foreach (['/platform', '/platform/organizations', '/platform/logowanie'] as $path) {
            $this->get(self::ROOT.$path)->assertRedirect(self::ROOT.'/platform/second-factor');
        }

        // Nor the set-up page, where a second phone could be added.
        $this->get(self::SET_UP)->assertRedirect(self::ROOT.'/platform/second-factor');
        $this->get(self::ROOT.'/platform/second-factor')->assertOk();
    }

    public function test_a_remember_me_cookie_does_not_open_the_platform(): void
    {
        $super = $this->superAdmin();

        $login = $this->post(self::ROOT.'/login', [
            'email' => $super->email, 'password' => 'password', 'remember' => 'on',
        ]);
        $name = auth('web')->getRecallerName();
        $cookie = $login->getCookie($name);
        $this->assertNotNull($cookie, 'no remember-me cookie was set');

        // A new browser session that has only that cookie.
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $this->withCookie($name, $cookie->getValue())
            ->get(self::ROOT.'/platform')
            ->assertRedirect(self::ROOT.'/platform/second-factor');
        $this->assertAuthenticatedAs($super);
    }

    public function test_a_super_admin_needs_the_code_in_a_company_panel_too(): void
    {
        $this->tenant();

        $this->actingAs($this->superAdmin())
            ->get(self::TENANT.'/admin/users')
            ->assertRedirect(self::TENANT.'/admin/second-factor');
        $this->get(self::TENANT.'/admin/second-factor')->assertOk();
    }

    public function test_a_super_admin_without_a_code_is_sent_from_a_company_panel_to_the_platform(): void
    {
        $this->tenant();

        $this->actingAs($this->superAdmin(withCode: false))
            ->get(self::TENANT.'/admin/users')
            ->assertRedirect(self::SET_UP);
        $this->get(self::TENANT.'/admin/second-factor')->assertRedirect(self::SET_UP);
    }

    #[DataProvider('companyRoles')]
    public function test_people_of_a_company_are_not_asked_for_a_code(string $role): void
    {
        $org = $this->tenant();
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->organizations()->attach($org->id, ['role' => 'owner']);

        $this->actingAs($user)->get(self::TENANT.'/admin')->assertOk();
    }

    public static function companyRoles(): array
    {
        return ['admin' => ['admin'], 'staff' => ['staff']];
    }

    public function test_signing_out_works_without_the_code(): void
    {
        $this->actingAs($this->superAdmin())->post(self::ROOT.'/platform/logout');

        $this->assertGuest();
    }

    public function test_a_dedicated_installation_asks_nobody_for_a_code(): void
    {
        config(['app.tenant_slug' => 'demo']);

        $this->assertTrue(SecondFactor::isSatisfiedFor($this->superAdmin(withCode: false)));
    }

    // ── The platform's own login page ───────────────────────────

    public function test_the_login_page_asks_for_the_code_and_then_opens_the_platform(): void
    {
        $super = $this->superAdmin();
        $this->usePanel('platform');

        $component = Livewire::test(Login::class)
            ->set('data.email', $super->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertNoRedirect();
        $this->assertGuest();

        $component->set('data.multiFactor.app.code', $this->wrongCode())->call('authenticate')->assertHasErrors();
        $this->assertGuest();
        $this->assertSame(1, $this->audited($super, AuditLog::EVENT_SECOND_FACTOR_FAILED));

        $component->set('data.multiFactor.app.code', $this->currentCode())
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getUrl());

        $this->assertAuthenticatedAs($super);
        $this->get(self::ROOT.'/platform')->assertOk();
    }

    public function test_each_step_says_what_to_do_without_the_phone_and_without_the_codes(): void
    {
        $this->usePanel('platform');
        $this->actingAs($this->superAdmin());

        Livewire::test(SecondFactorChallenge::class)
            ->assertSee(__('platform.second_factor.subheading'))
            ->assertDontSee(__('platform.second_factor.recovery_help'))
            ->set('data.useRecoveryCode', true)
            ->assertSee(__('platform.second_factor.recovery_help'));
    }

    public function test_a_wrong_code_is_recorded_whatever_else_was_changed_in_the_form(): void
    {
        $super = $this->superAdmin();
        $this->usePanel('platform');

        Livewire::test(Login::class)
            ->set('data.email', $super->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertSee(__('platform.second_factor.heading'))
            ->assertSee(__('platform.second_factor.submit'))
            ->set('data.remember', true)
            ->set('data.multiFactor.app.code', $this->wrongCode())
            ->call('authenticate')
            ->assertHasErrors();

        $this->assertSame(1, $this->audited($super, AuditLog::EVENT_SECOND_FACTOR_FAILED));
    }

    public function test_signing_in_on_a_company_panel_opens_it_only_after_the_code(): void
    {
        $this->tenant();
        $super = $this->superAdmin();
        $this->usePanel('admin');

        Livewire::test(Filament::getPanel('admin')->getLoginRouteAction())
            ->set('data.email', $super->email)
            ->set('data.password', 'password')
            ->call('authenticate');

        $this->assertAuthenticatedAs($super);
        $this->get(self::TENANT.'/admin')->assertRedirect(self::TENANT.'/admin/second-factor');
    }

    public function test_a_company_page_left_open_cannot_be_used_once_the_confirmation_is_gone(): void
    {
        $this->tenant();
        $super = $this->superAdmin();
        $snapshot = $this->pageSnapshot($this->actingAsVerifiedSuperAdmin($super)->get(self::TENANT.'/admin/users')->assertOk());

        $this->livewireUpdate($snapshot, self::TENANT)->assertOk();

        $this->withSession([SecondFactor::SESSION_KEY => 'stale']);
        $this->livewireUpdate($snapshot, self::TENANT)->assertRedirect(self::TENANT.'/admin/second-factor');
    }

    public function test_the_login_page_lets_an_account_without_a_code_in_only_as_far_as_the_set_up(): void
    {
        $super = $this->superAdmin(withCode: false);
        $this->usePanel('platform');

        Livewire::test(Login::class)
            ->set('data.email', $super->email)
            ->set('data.password', 'password')
            ->call('authenticate');

        $this->assertAuthenticatedAs($super);
        $this->assertFalse(SecondFactor::isPassedBy($super));
        $this->get(self::ROOT.'/platform')->assertRedirect(self::SET_UP);
    }

    // ── The page that asks a session that is already open ───────

    #[DataProvider('panels')]
    public function test_the_right_code_opens_the_panel(string $panel, string $home): void
    {
        $this->tenant();
        $super = $this->superAdmin();
        $this->usePanel($panel);
        $this->actingAs($super);

        Livewire::test(SecondFactorChallenge::class)
            ->set('data.code', $this->currentCode())
            ->call('verify')
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getUrl());

        $this->get($home)->assertOk();
    }

    public static function panels(): array
    {
        return [
            'platform' => ['platform', self::ROOT.'/platform'],
            'company' => ['admin', self::TENANT.'/admin'],
        ];
    }

    public function test_a_wrong_code_opens_nothing_and_is_recorded(): void
    {
        $super = $this->superAdmin();
        $this->usePanel('platform');
        $this->actingAs($super);

        Livewire::test(SecondFactorChallenge::class)
            ->set('data.code', $this->wrongCode())
            ->call('verify')
            ->assertHasErrors(['data.code'])
            ->assertNoRedirect();

        $this->get(self::ROOT.'/platform')->assertRedirect(self::ROOT.'/platform/second-factor');
        $this->assertSame(1, $this->audited($super, AuditLog::EVENT_SECOND_FACTOR_FAILED));
    }

    public function test_an_empty_answer_opens_nothing(): void
    {
        $super = $this->superAdmin();
        $this->usePanel('platform');
        $this->actingAs($super);

        Livewire::test(SecondFactorChallenge::class)->call('verify')->assertHasErrors();
        Livewire::test(SecondFactorChallenge::class)->set('data.useRecoveryCode', true)->call('verify')->assertHasErrors();

        $this->assertFalse(SecondFactor::isPassedBy($super));
    }

    public function test_the_same_code_is_accepted_once(): void
    {
        $super = $this->superAdmin();
        $this->usePanel('platform');
        $this->actingAs($super);
        $code = $this->currentCode();

        Livewire::test(SecondFactorChallenge::class)->set('data.code', $code)->call('verify')->assertHasNoErrors();
        SecondFactor::forget();
        Livewire::test(SecondFactorChallenge::class)->set('data.code', $code)->call('verify')->assertHasErrors(['data.code']);

        $this->assertFalse(SecondFactor::isPassedBy($super));
    }

    public function test_a_recovery_code_works_once(): void
    {
        $super = $this->superAdmin();
        $this->usePanel('platform');
        $this->actingAs($super);

        $answer = fn () => Livewire::test(SecondFactorChallenge::class)
            ->set('data.useRecoveryCode', true)
            ->set('data.recoveryCode', self::RECOVERY_CODE)
            ->call('verify');

        $answer()->assertHasNoErrors()->assertRedirect(Filament::getUrl());
        $this->assertTrue(SecondFactor::isPassedBy($super));
        $this->assertSame(1, $this->audited($super, AuditLog::EVENT_SECOND_FACTOR_RECOVERY_USED));

        // It was the last one: an account with none left gets "wrong code", not an error page.
        SecondFactor::forget();
        $this->actingAs($super->fresh());
        $answer()->assertHasErrors(['data.recoveryCode']);
        $this->assertFalse(SecondFactor::isPassedBy($super));
    }

    public function test_a_recovery_code_is_accepted_after_a_wrong_phone_code_and_not_wasted(): void
    {
        $super = $this->superAdmin();
        $this->usePanel('platform');
        $this->actingAs($super);

        Livewire::test(SecondFactorChallenge::class)
            ->set('data.code', $this->wrongCode())
            ->call('verify')
            ->assertHasErrors(['data.code'])
            ->set('data.useRecoveryCode', true)
            ->set('data.recoveryCode', self::RECOVERY_CODE)
            ->call('verify')
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getUrl());

        $this->assertTrue(SecondFactor::isPassedBy($super));
    }

    public function test_a_recovery_code_is_not_used_up_while_the_phone_code_is_the_one_being_asked_for(): void
    {
        $super = $this->superAdmin();
        $this->usePanel('platform');
        $this->actingAs($super);

        Livewire::test(SecondFactorChallenge::class)
            ->set('data.code', $this->wrongCode())
            ->set('data.recoveryCode', self::RECOVERY_CODE)
            ->call('verify')
            ->assertHasErrors(['data.code']);

        $this->assertCount(1, $super->fresh()->getAppAuthenticationRecoveryCodes());
        $this->assertFalse(SecondFactor::isPassedBy($super));
    }

    /** Only one field is asked for at a time, so what the hidden one holds must never count as an answer. */
    public function test_something_left_in_the_hidden_field_is_not_an_answer(): void
    {
        $super = $this->superAdmin();
        $this->usePanel('platform');
        $this->actingAs($super);

        foreach ([['useRecoveryCode' => true, 'code' => 'anything', 'recoveryCode' => ''], ['useRecoveryCode' => false, 'code' => '', 'recoveryCode' => 'anything']] as $data) {
            Livewire::test(SecondFactorChallenge::class)->set('data', $data)->call('verify')->assertHasErrors();
            $this->assertFalse(SecondFactor::isPassedBy($super));
        }
    }

    public function test_after_five_wrong_codes_even_the_right_one_waits_fifteen_minutes(): void
    {
        $super = $this->superAdmin();
        $this->usePanel('platform');
        $this->actingAs($super);

        for ($i = 0; $i < 5; $i++) {
            Livewire::test(SecondFactorChallenge::class)->set('data.code', $this->wrongCode())->call('verify');
        }

        $this->travel(14)->minutes();
        Livewire::test(SecondFactorChallenge::class)->set('data.code', $this->currentCode())->call('verify')->assertNoRedirect();
        $this->assertFalse(SecondFactor::isPassedBy($super));

        // The login page counts against the same five.
        auth()->logout();
        $login = Livewire::test(Login::class)->set('data.email', $super->email)->set('data.password', 'password')->call('authenticate');
        $login->set('data.multiFactor.app.code', $this->currentCode())->call('authenticate');
        $this->assertGuest();

        $this->travel(2)->minutes();
        $login->set('data.multiFactor.app.code', $this->currentCode())->call('authenticate')->assertHasNoErrors();
        $this->assertAuthenticatedAs($super);
    }

    public function test_the_login_page_names_the_wait_that_really_applies(): void
    {
        $super = $this->superAdmin();
        $this->usePanel('platform');
        $login = Livewire::test(Login::class)->set('data.email', $super->email)->set('data.password', 'password')->call('authenticate');

        // All in one minute, so Filament's own shorter limit is used up as well.
        for ($i = 0; $i < 6; $i++) {
            $login->set('data.multiFactor.app.code', $this->wrongCode())->call('authenticate');
        }

        $login->assertNotified(__('platform.second_factor.too_many', ['minutes' => 15]));
    }

    public function test_attempts_sent_at_the_same_moment_are_counted_before_they_are_answered(): void
    {
        $super = $this->superAdmin();
        $limiter = app(SecondFactorLimiter::class);

        // Nobody calls hitRateLimiter() in between: each question is itself the count.
        $answers = array_map(fn () => $limiter->isRateLimited($super), range(1, 7));

        $this->assertSame([false, false, false, false, false, true, true], $answers);
    }

    public function test_a_company_admin_cannot_reset_the_count_by_clearing_the_cache(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $super = $this->superAdmin();
        $limiter = app(SecondFactorLimiter::class);
        array_map(fn () => $limiter->isRateLimited($super), range(1, 5));

        $this->actingAs($admin);
        $this->assertFalse(CacheClearWidget::canView());

        foreach (['clearApplicationCache', 'clearConfigCache', 'clearAllCaches'] as $method) {
            try {
                app(CacheClearWidget::class)->{$method}();
                $this->fail("{$method} ran for a company admin");
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }

        $this->assertTrue($limiter->isRateLimited($super));
    }

    public function test_the_cache_is_the_operators_to_clear_or_the_companys_on_its_own_server(): void
    {
        $this->actingAs($this->superAdmin());
        $this->assertTrue(CacheClearWidget::canView());

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        config(['app.tenant_slug' => 'acme']);
        $this->actingAs($admin);
        $this->assertTrue(CacheClearWidget::canView());
    }

    // ── What the confirmation is worth ──────────────────────────

    public function test_the_confirmation_ends_when_the_phone_or_the_person_changes(): void
    {
        $super = $this->superAdmin();
        $this->actingAsVerifiedSuperAdmin($super);
        $this->assertTrue(SecondFactor::isPassedBy($super));

        $this->assertFalse(SecondFactor::isPassedBy($this->superAdmin()), 'another account with the same secret');

        $super->forceFill(['app_authentication_secret' => 'KRSXG5CTMVRXEZLU'])->save();
        $this->assertFalse(SecondFactor::isPassedBy($super));

        $super->forceFill(['app_authentication_secret' => null])->save();
        $this->assertFalse(SecondFactor::isPassedBy($super));
    }

    public function test_a_page_left_open_cannot_be_used_once_the_confirmation_is_gone(): void
    {
        $super = $this->superAdmin();
        $page = $this->actingAsVerifiedSuperAdmin($super)->get(self::ROOT.'/platform/organizations')->assertOk();
        $snapshot = $this->pageSnapshot($page);

        $this->livewireUpdate($snapshot)->assertOk();

        $this->withSession([SecondFactor::SESSION_KEY => 'stale']);
        $this->livewireUpdate($snapshot)->assertRedirect(self::ROOT.'/platform/second-factor');
    }

    public function test_a_set_up_page_left_open_cannot_replace_the_owners_phone(): void
    {
        // Somebody with the password opens the set-up page first, the owner sets the phone up after.
        $super = $this->superAdmin(withCode: false);
        $snapshot = $this->pageSnapshot($this->actingAs($super)->get(self::SET_UP)->assertOk());
        $this->livewireUpdate($snapshot)->assertOk();

        $this->setUpSecondFactorFor($super);

        $this->livewireUpdate($snapshot)->assertRedirect(self::ROOT.'/platform/second-factor');
        $this->assertSame(self::SECOND_FACTOR_SECRET, $super->fresh()->getAppAuthenticationSecret());
    }

    public function test_setting_the_phone_up_opens_the_platform_in_that_session(): void
    {
        $super = $this->superAdmin(withCode: false);
        $this->usePanel('platform');
        $this->actingAs($super);

        $component = Livewire::test(SetUpSecondFactor::class)
            ->mountAction(TestAction::make('setUpAppAuthentication')->schemaComponent('app', schema: 'content'));
        $encrypted = decrypt($component->instance()->mountedActions[0]['arguments']['encrypted']);
        $this->assertCount(8, $encrypted['recoveryCodes']);

        $component->setActionData(['code' => $this->currentCode($encrypted['secret']), 'password' => 'password'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $fresh = $super->fresh();
        $this->assertSame($encrypted['secret'], $fresh->getAppAuthenticationSecret());
        $this->assertCount(8, $fresh->getAppAuthenticationRecoveryCodes());
        $this->assertSame(1, $this->audited($super, AuditLog::EVENT_SECOND_FACTOR_ENABLED));

        $this->actingAs($fresh)->get(self::ROOT.'/platform')->assertOk();
    }

    public function test_the_phone_cannot_be_turned_off_or_get_new_recovery_codes_with_the_password_alone(): void
    {
        $super = $this->superAdmin();
        $this->usePanel('platform');
        $this->actingAsVerifiedSuperAdmin($super);
        $action = fn (string $name) => TestAction::make($name)->schemaComponent('app', schema: 'content');

        $page = Livewire::test(SignInSecurity::class)
            ->assertActionDoesNotExist($action('regenerateAppAuthenticationRecoveryCodes'))
            ->mountAction($action('disableAppAuthentication'))
            ->setActionData(['password' => 'password'])
            ->callMountedAction()
            ->assertHasActionErrors(['code']);
        $this->assertTrue(SecondFactor::isSetUpFor($super->fresh()));

        $page->setActionData(['password' => 'password', 'code' => $this->currentCode()])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $this->assertFalse(SecondFactor::isSetUpFor($super->fresh()));
    }

    public function test_a_recovery_code_turns_the_phone_off_also_after_a_wrong_phone_code(): void
    {
        $super = $this->superAdmin();
        $this->usePanel('platform');
        $this->actingAsVerifiedSuperAdmin($super);

        $page = Livewire::test(SignInSecurity::class)
            ->mountAction(TestAction::make('disableAppAuthentication')->schemaComponent('app', schema: 'content'))
            ->setActionData(['password' => 'password', 'code' => $this->wrongCode()])
            ->callMountedAction()
            ->assertHasActionErrors(['code']);

        // A wrong password with a good recovery code leaves the code unused.
        $page->setActionData(['password' => 'wrong', 'useRecoveryCode' => true, 'recoveryCode' => self::RECOVERY_CODE])
            ->callMountedAction()
            ->assertHasActionErrors(['password']);
        $this->assertCount(1, $super->fresh()->getAppAuthenticationRecoveryCodes());

        $page->setActionData(['password' => 'password'])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $this->assertFalse(SecondFactor::isSetUpFor($super->fresh()));
    }

    public function test_turning_the_phone_off_leads_straight_back_to_the_set_up(): void
    {
        $super = $this->superAdmin();
        $this->actingAsVerifiedSuperAdmin($super);

        PlatformAppAuthentication::make()->saveSecret($super, null);

        $this->assertSame(1, $this->audited($super, AuditLog::EVENT_SECOND_FACTOR_DISABLED));
        $this->actingAs($super->fresh())->get(self::ROOT.'/platform')->assertRedirect(self::SET_UP);
    }

    public function test_the_sign_in_security_page_opens_for_a_confirmed_session(): void
    {
        $this->actingAsVerifiedSuperAdmin($this->superAdmin())
            ->get(self::ROOT.'/platform/logowanie')
            ->assertOk()
            ->assertSee(__('platform.sign_in_security.phone_heading'))
            ->assertSee(__('filament-panels::auth/multi-factor/app/actions/disable.label'))
            // The password alone would be enough for it, see PlatformAppAuthentication.
            ->assertDontSee(__('filament-panels::auth/multi-factor/app/actions/regenerate-recovery-codes.label'));

        $this->get(self::ROOT.'/platform')->assertSee(SignInSecurity::getUrl(panel: 'platform'), escape: false);
    }

    public function test_the_secret_is_stored_encrypted_and_never_serialised(): void
    {
        $super = $this->superAdmin();
        $raw = $super->getRawOriginal('app_authentication_secret');

        $this->assertStringNotContainsString(self::SECOND_FACTOR_SECRET, $raw);
        $this->assertArrayNotHasKey('app_authentication_secret', $super->toArray());
        $this->assertArrayNotHasKey('app_authentication_recovery_codes', $super->toArray());
        $this->assertFalse($super->isFillable('app_authentication_secret'));

        $trail = AuditLog::withoutGlobalScope('organization')->get()->map(fn (AuditLog $row) => json_encode([$row->old_values, $row->new_values]))->implode('');
        $this->assertStringNotContainsString('app_authentication', $trail);
    }

    // ── Other doors a super-admin role opens ────────────────────

    public function test_horizon_needs_the_code(): void
    {
        $super = $this->superAdmin();

        $this->actingAs($super);
        $this->assertFalse(Gate::forUser($super)->allows('viewHorizon'));

        $this->actingAsVerifiedSuperAdmin($super);
        $this->assertTrue(Gate::forUser($super)->allows('viewHorizon'));
    }

    public function test_a_company_data_export_needs_the_code(): void
    {
        $org = $this->tenant();
        $url = self::ROOT."/platform/organizations/{$org->id}/data-export";
        $super = $this->superAdmin();

        $this->actingAs($super)->get($url)->assertForbidden();
        // Let through to the next check: no file was named.
        $this->actingAsVerifiedSuperAdmin($super)->get($url)->assertNotFound();
    }

    public function test_an_order_protocol_needs_the_code(): void
    {
        $org = $this->tenant();
        $order = Order::factory()->create(['organization_id' => $org->id]);
        $super = $this->superAdmin();

        $route = collect(app('router')->getRoutes())->first(fn ($r) => str_contains((string) $r->getActionName(), 'OrderProtocolController@handover'));
        $url = self::TENANT.'/'.str_replace(['{order}', '{order:order_number}'], [(string) $order->getRouteKey(), (string) $order->order_number], $route->uri());

        $this->mock(\App\Services\Order\OrderProtocolPdfService::class)
            ->shouldReceive('handoverProtocol')->once()->andReturn(response('pdf'));

        $this->actingAs($super)->get($url)->assertNotFound();
        $this->actingAsVerifiedSuperAdmin($super)->get($url)->assertOk();
    }

    // ── Losing the phone ────────────────────────────────────────

    public function test_the_server_command_removes_the_code_and_records_it(): void
    {
        $super = $this->superAdmin();
        $rememberToken = $super->remember_token;

        $this->artisan('registro:reset-second-factor', ['email' => $super->email, '--force' => true])->assertSuccessful();

        $fresh = $super->fresh();
        $this->assertNull($fresh->getAppAuthenticationSecret());
        $this->assertNull($fresh->getAppAuthenticationRecoveryCodes());
        $this->assertNotSame($rememberToken, $fresh->remember_token);
        $this->assertSame(1, $this->audited($super, AuditLog::EVENT_SECOND_FACTOR_RESET));
        $this->actingAs($fresh)->get(self::ROOT.'/platform')->assertRedirect(self::SET_UP);
    }

    public function test_the_server_command_changes_nothing_without_a_yes_or_a_known_account(): void
    {
        $super = $this->superAdmin();

        $this->artisan('registro:reset-second-factor', ['email' => $super->email])
            ->expectsConfirmation("Remove the phone code and the recovery codes of {$super->email}?", 'no')
            ->assertFailed();
        $this->artisan('registro:reset-second-factor', ['email' => 'nobody@example.com', '--force' => true])->assertFailed();

        $this->assertTrue(SecondFactor::isSetUpFor($super->fresh()));
    }

    // ── Livewire over HTTP, as a browser sends it ───────────────

    private function pageSnapshot(TestResponse $page): string
    {
        preg_match_all('/wire:snapshot="(.*?)"/s', (string) $page->getContent(), $matches);

        foreach ($matches[1] as $raw) {
            $decoded = htmlspecialchars_decode($raw, ENT_QUOTES);

            if (! str_starts_with(json_decode($decoded, true)['memo']['name'] ?? '', 'filament.livewire.')) {
                return $decoded;
            }
        }

        $this->fail('no page snapshot found');
    }

    private function livewireUpdate(string $snapshot, string $host = self::ROOT): TestResponse
    {
        return $this->postJson($host.'/livewire/update', [
            'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => []]],
        ], ['X-Livewire' => 'true']);
    }
}
