<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Models\Organization;
use App\Support\TenantUrl;
use Filament\Facades\Filament;
use Tests\TestCase;

class TenantUrlTest extends TestCase
{
    private Organization $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = new Organization(['slug' => 'demo']);
        $this->sharedStack();
    }

    private function sharedStack(string $appUrl = 'https://platform.test'): void
    {
        config(['app.url' => $appUrl, 'app.domain' => 'platform.test', 'app.tenant_slug' => null]);
    }

    private function dedicatedStack(string $appUrl = 'https://demo.example.pl'): void
    {
        config(['app.url' => $appUrl, 'app.domain' => 'demo.example.pl', 'app.tenant_slug' => 'demo']);
    }

    public function test_a_shared_stack_uses_the_companys_subdomain(): void
    {
        $this->assertSame('https://demo.platform.test', TenantUrl::url($this->company));
        $this->assertSame('https://demo.platform.test/moje-zamowienia', TenantUrl::route($this->company, 'orders.index'));
    }

    public function test_a_dedicated_stack_uses_its_own_address_without_doubling_the_subdomain(): void
    {
        $this->dedicatedStack('https://demo.example.pl/');

        $this->assertSame('https://demo.example.pl', TenantUrl::url($this->company));
        $this->assertSame('https://demo.example.pl/moje-zamowienia/7', TenantUrl::route($this->company, 'orders.show', ['order' => 7]));
        $this->assertSame('https://demo.example.pl/admin', TenantUrl::admin($this->company));
    }

    public function test_an_unusual_port_is_kept_and_a_default_one_is_not(): void
    {
        $this->sharedStack('https://platform.test:8444');
        $this->assertSame('https://demo.platform.test:8444/x', TenantUrl::url($this->company, '/x'));

        $this->sharedStack('https://platform.test:443');
        $this->assertSame('https://demo.platform.test/x', TenantUrl::url($this->company, '/x'));
    }

    public function test_without_a_company_it_is_the_platforms_address(): void
    {
        $this->assertSame('https://platform.test/admin', TenantUrl::admin(null));
        $this->assertStringStartsWith('https://platform.test/', TenantUrl::route(null, 'orders.index'));
    }

    public function test_the_panel_address_is_where_the_panel_really_is(): void
    {
        $panel = '/'.Filament::getPanel('admin')->getPath();

        $this->assertSame('https://demo.platform.test'.$panel, TenantUrl::admin($this->company));
        $this->assertSame('https://demo.platform.test'.$panel.'/orders', TenantUrl::admin($this->company, '/orders'));
    }
}
