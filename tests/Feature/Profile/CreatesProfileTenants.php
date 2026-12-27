<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;

/**
 * Two rental companies on their own hosts, so requests go through the real ResolveTenant.
 */
trait CreatesProfileTenants
{
    private Organization $tenant;

    private Organization $otherTenant;

    private string $host;

    private function createTenants(): void
    {
        config(['app.domain' => 'registro.local']);
        Cache::flush();
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->tenant = Organization::factory()->equipmentRental()->create([
            'name' => 'Wypożyczalnia Profilowa',
            'slug' => 'profil-a',
        ]);
        $this->otherTenant = Organization::factory()->equipmentRental()->create([
            'name' => 'Inna Wypożyczalnia',
            'slug' => 'profil-b',
        ]);
        $this->host = 'http://profil-a.registro.local';
    }

    private function createCustomer(array $attributes = []): User
    {
        $customer = User::factory()->create($attributes);
        $customer->assignRole('customer');

        return $customer;
    }

    private function securityUrl(): string
    {
        return $this->host.'/moje-konto/bezpieczenstwo';
    }
}
