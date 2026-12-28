<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Real, separate sessions: every "browser" is its own cookie jar against the database session
 * store, and guards and session objects are thrown away between requests.
 */
class SessionInvalidationTest extends TestCase
{
    use CreatesDeletionFixtures, RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database']);
        $this->withoutVite();
        $this->createTenants();
        $this->customer = $this->createCustomer(['email' => 'klient@example.test']);
    }

    /**
     * @param  array<string, string>  $browser
     */
    private function visit(array &$browser, string $method, string $url, array $data = [], array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        // A singleton that still points at the previous request's guard.
        $this->app->forgetInstance('auth.driver');
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        // The redirector keeps the session store it was built with.
        $this->app['redirect']->setSession($this->app['session.store']);
        $this->app->forgetInstance(StartSession::class);
        $this->app['cookie']->flushQueuedCookies();
        $this->defaultCookies = $browser;
        $this->flushHeaders()->withHeaders($headers);

        $response = in_array($method, ['get', 'getJson'], true) ? $this->{$method}($url) : $this->{$method}($url, $data);

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'XSRF-TOKEN') {
                continue;
            }

            if ($cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() < time()) {
                unset($browser[$cookie->getName()]);
            } else {
                $browser[$cookie->getName()] = $response->getCookie($cookie->getName())->getValue();
            }
        }

        return $response;
    }

    /**
     * @return array<string, string>
     */
    private function signIn(string $email = 'klient@example.test', bool $remember = false): array
    {
        $browser = [];
        $this->visit($browser, 'post', $this->host.'/login', [
            'email' => $email,
            'password' => 'password',
        ] + ($remember ? ['remember' => 'on'] : []))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSignedIn($browser);

        return $browser;
    }

    private function assertSignedIn(array &$browser): void
    {
        $this->visit($browser, 'get', $this->securityUrl())->assertOk();
    }

    private function assertSignedOut(array &$browser): void
    {
        $this->visit($browser, 'get', $this->securityUrl())->assertRedirect($this->host.'/login');
        $this->assertGuest();
    }

    /**
     * The session ran out; only the "remember me" cookie is left.
     */
    private function withoutSession(array $browser): array
    {
        unset($browser[config('session.cookie')]);

        return $browser;
    }

    private function changePassword(array &$browser): void
    {
        $this->visit($browser, 'patch', $this->host.'/moje-konto/haslo', [
            'current_password' => 'password',
            'password' => 'Nowe-Haslo-123!',
            'password_confirmation' => 'Nowe-Haslo-123!',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    public function test_password_change_ends_the_other_sessions_only(): void
    {
        $mine = $this->signIn();
        $theirs = $this->signIn();

        $this->changePassword($mine);

        $this->assertSignedIn($mine);
        $this->assertSignedOut($theirs);
    }

    public function test_remember_me_keeps_working_for_the_person_who_changed_the_password(): void
    {
        $mine = $this->signIn(remember: true);
        $theirs = $this->signIn(remember: true);
        $theirsExpired = $this->withoutSession($theirs);

        $this->changePassword($mine);

        $mine = $this->withoutSession($mine);
        $this->assertSignedIn($mine);
        $this->assertSignedOut($theirsExpired);
        $this->assertSignedOut($theirs);
    }

    public function test_stale_session_on_a_public_page_becomes_a_guest_and_sees_the_page(): void
    {
        $mine = $this->signIn();
        $theirs = $this->signIn(remember: true);
        $this->changePassword($mine);

        $this->visit($theirs, 'get', $this->host.'/')->assertOk();
        $this->assertGuest();

        $this->assertSignedOut($theirs);
    }

    public function test_stale_session_gets_401_for_json_that_needs_a_login_and_419_for_livewire(): void
    {
        Route::middleware('web')->post('/__test/whoami', fn () => response()->json(['id' => Auth::id()]));
        $mine = $this->signIn();
        $json = $this->signIn();
        $public = $this->signIn();
        $livewire = $this->signIn();
        $this->changePassword($mine);

        $this->visit($json, 'getJson', $this->securityUrl())->assertUnauthorized();
        $this->visit($public, 'postJson', $this->host.'/__test/whoami')->assertOk()->assertExactJson(['id' => null]);
        $this->visit($livewire, 'post', $this->host.Livewire::getUpdateUri(), ['components' => []], ['X-Livewire' => 'true'])
            ->assertStatus(419);
    }

    public function test_password_reset_ends_other_sessions(): void
    {
        $theirs = $this->signIn();
        $guest = [];

        $this->visit($guest, 'post', $this->host.'/password/reset', [
            'token' => Password::broker()->createToken($this->customer),
            'email' => 'klient@example.test',
            'password' => 'Nowe-Haslo-123!',
            'password_confirmation' => 'Nowe-Haslo-123!',
        ])->assertSessionHasNoErrors();

        $this->assertSignedIn($guest);
        $this->assertSignedOut($theirs);
    }

    public function test_password_setup_ends_other_sessions(): void
    {
        $theirs = $this->signIn();
        $token = $this->customer->initiatePasswordSetup();
        $guest = [];

        $this->visit($guest, 'post', $this->host.'/password/setup', [
            'token' => $token,
            'password' => 'Nowe-Haslo-123!',
            'password_confirmation' => 'Nowe-Haslo-123!',
        ])->assertSessionHasNoErrors();

        $this->assertSignedOut($theirs);
    }

    /**
     * A panel form saves through another model instance, inside a `web` request
     * (/livewire/update). This route stands in for it.
     */
    private function panelLikePasswordRoute(): string
    {
        Route::middleware('web')->post('/__test/password/{id}', function (int $id) {
            User::findOrFail($id)->update(['password' => 'Nowe-Haslo-123!']);

            return response()->noContent();
        });

        return $this->host.'/__test/password/'.$this->customer->id;
    }

    public function test_changing_ones_own_password_from_a_panel_form_keeps_that_session(): void
    {
        $url = $this->panelLikePasswordRoute();
        $mine = $this->signIn(remember: true);
        $theirs = $this->signIn();

        $this->visit($mine, 'post', $url)->assertNoContent();

        $this->assertSignedIn($mine);
        $expired = $this->withoutSession($mine);
        $this->assertSignedIn($expired);
        $this->assertSignedOut($theirs);
    }

    public function test_password_set_by_someone_else_keeps_their_session_and_ends_the_owners(): void
    {
        $url = $this->panelLikePasswordRoute();
        $owner = $this->signIn();
        $this->createCustomer(['email' => 'pracownik@example.test']);
        $actor = $this->signIn('pracownik@example.test');

        $this->visit($actor, 'post', $url)->assertNoContent();

        $this->assertSignedIn($actor);
        $this->assertSignedOut($owner);
    }

    public function test_automatic_rehash_at_login_keeps_the_new_session(): void
    {
        $oldHash = $this->customer->password;
        Hash::driver('bcrypt')->setRounds(Hash::info($oldHash)['options']['cost'] + 1);

        $mine = $this->signIn();

        $this->assertNotSame($oldHash, $this->customer->fresh()->password);
        $this->assertSignedIn($mine);
    }

    public function test_deleting_the_account_ends_every_session(): void
    {
        $mine = $this->signIn(remember: true);
        $theirs = $this->signIn(remember: true);
        $token = $this->customer->requestAccountDeletion();

        $this->visit($mine, 'get', $this->confirmUrl($token))->assertRedirect($this->reviewUrl());
        $this->visit($mine, 'post', $this->reviewUrl())->assertRedirect($this->host)->assertSessionHas('success');

        $this->assertDatabaseMissing('sessions', ['user_id' => $this->customer->id]);
        $this->visit($theirs, 'get', $this->host.'/')->assertOk();
        $this->assertGuest();
        $this->assertSignedOut($mine);
        $this->assertSignedOut($theirs);
    }

    /** The redis driver on the server has no rows to delete: only the password hash ends a session. */
    public function test_other_session_ends_even_if_its_row_survives(): void
    {
        $theirs = $this->signIn();
        $rows = DB::table('sessions')->where('user_id', $this->customer->id)->get();
        $this->assertCount(1, $rows);
        $token = $this->customer->requestAccountDeletion();
        $mine = $this->signIn();

        $this->visit($mine, 'get', $this->confirmUrl($token))->assertRedirect($this->reviewUrl());
        $this->visit($mine, 'post', $this->reviewUrl())->assertRedirect($this->host);
        DB::table('sessions')->insertOrIgnore($rows->map(fn (object $row): array => (array) $row)->all());

        $this->assertSignedOut($theirs);
    }

    public function test_panel_and_storefront_share_one_session(): void
    {
        $this->customer->syncRoles([Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web'])]);
        $this->customer->organizations()->attach($this->tenant->id, ['role' => 'admin']);

        $mine = $this->signIn();
        $theirs = $this->signIn();

        $this->visit($mine, 'get', $this->host.'/admin')->assertOk();
        $this->assertSignedIn($mine);
        $this->visit($mine, 'get', $this->host.'/admin')->assertOk();
        $this->visit($theirs, 'get', $this->host.'/admin')->assertOk();

        $this->changePassword($mine);

        $this->visit($mine, 'get', $this->host.'/admin')->assertOk();
        $this->assertSignedIn($mine);
        $this->visit($theirs, 'get', $this->host.'/admin')->assertRedirect($this->host.'/admin/login');
    }
}
