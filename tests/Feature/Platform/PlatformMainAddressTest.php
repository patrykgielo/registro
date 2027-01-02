<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\Organization;
use App\Models\User;
use App\Notifications\OrganizationClosureRequestedNotification;
use App\Support\Auth\PostAuthDestination;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PassesSecondFactor;
use Tests\TestCase;

/**
 * The platform panel answers on the platform's own address and nowhere else.
 */
class PlatformMainAddressTest extends TestCase
{
    use PassesSecondFactor;
    use RefreshDatabase;

    private function superAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');

        return $user;
    }

    #[DataProvider('pages')]
    public function test_it_does_not_exist_on_a_company_address(string $path): void
    {
        Organization::factory()->create(['slug' => 'demo']);

        $this->get('http://demo.registro.local'.$path)->assertNotFound();
        $this->actingAsVerifiedSuperAdmin($this->superAdmin())
            ->get('http://demo.registro.local'.$path)->assertNotFound();
    }

    public static function pages(): array
    {
        return [
            'panel' => ['/platform'],
            'login' => ['/platform/login'],
            'companies' => ['/platform/organizations'],
            'set-up' => ['/platform/multi-factor-authentication/set-up'],
            'data export' => ['/platform/organizations/1/data-export'],
        ];
    }

    public function test_it_answers_on_the_main_address_with_and_without_a_port(): void
    {
        $this->get('http://registro.local/platform/login')->assertOk();
        $this->get('https://registro.local:8444/platform')->assertRedirect('https://registro.local:8444/platform/login');

        $this->actingAsVerifiedSuperAdmin($this->superAdmin())
            ->get('https://registro.local:8444/platform')->assertOk();
    }

    public function test_a_super_admin_signing_in_on_a_company_site_is_sent_to_the_main_address(): void
    {
        Organization::factory()->create(['slug' => 'demo']);
        $super = $this->superAdmin();

        $this->post('https://demo.registro.local:8444/login', ['email' => $super->email, 'password' => 'password'])
            ->assertRedirect('https://registro.local:8444/platform');
    }

    public function test_without_a_platform_panel_a_super_admin_goes_to_the_only_panel_there_is(): void
    {
        Filament::shouldReceive('getPanel')->with('platform')->andReturnNull();
        $request = Request::create('http://demo.registro.local/login');
        $request->setLaravelSession(session()->driver());

        $this->assertSame('/admin', PostAuthDestination::for($request, $this->superAdmin()));
    }

    public function test_the_closure_request_mail_links_to_the_main_address(): void
    {
        $org = Organization::factory()->create(['slug' => 'demo']);
        \Illuminate\Support\Facades\URL::forceRootUrl('https://demo.registro.local:8444');

        $mail = (new OrganizationClosureRequestedNotification($org))->toMail(new \stdClass);

        $this->assertSame('registro.local', parse_url($mail->actionUrl, PHP_URL_HOST));
        $this->assertStringEndsWith("/platform/organizations/{$org->id}/edit", $mail->actionUrl);
    }
}
