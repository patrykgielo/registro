<?php

declare(strict_types=1);

namespace Tests\Feature\Inquiries;

use App\Models\Organization;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Services\Email\EmailGatewayInterface;
use App\Support\Inquiries\InquiryFormGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;

trait CreatesInquiryTenants
{
    /** @var list<array{to: string, subject: string, html: string, metadata: array<string, mixed>}> */
    private array $sentMails = [];

    private function organization(string $slug): Organization
    {
        return Organization::factory()->equipmentRental()->create(['slug' => $slug, 'owner_id' => User::factory()]);
    }

    /** @param array<string, mixed> $state */
    private function product(Organization $organization, string $slug = 'wycena', array $state = []): Service
    {
        return Service::factory()->itemRental()->create($state + [
            'organization_id' => $organization->id,
            'slug' => $slug,
            'name' => $slug === 'wycena' ? 'Koparka' : 'Koparka '.$slug,
            'is_active' => true,
            'price_on_request' => true,
        ]);
    }

    private function setting(Organization $organization, string $path, mixed $value): void
    {
        [$group, $key] = explode('.', $path, 2);

        Setting::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $organization->id, 'group' => $group, 'key' => $key],
            ['value' => [$value]]
        );
        Cache::flush();
    }

    private function admin(string $role = 'admin'): User
    {
        $user = User::factory()->create(['first_name' => 'Ola', 'last_name' => 'Biuro']);
        $user->assignRole($role);

        return $user;
    }

    /** Call before the first request. */
    private function captureMail(bool $down = false): void
    {
        $this->mock(EmailGatewayInterface::class)->shouldReceive('send')->andReturnUsing(
            function (string $to, string $subject, string $html, ?string $text = null, array $metadata = []) use ($down): bool {
                throw_if($down, \Exception::class, 'smtp down');

                $this->sentMails[] = compact('to', 'subject', 'html', 'metadata');

                return true;
            }
        );
    }

    /** A form rendered long enough ago to have been filled in by a person. */
    private function formToken(int $ageInSeconds = 30): string
    {
        $this->travel(-$ageInSeconds)->seconds();
        $token = app(InquiryFormGuard::class)->token();
        $this->travelBack();

        return $token;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, string>  $headers
     */
    private function submit(string $host, array $overrides = [], string $slug = 'wycena', array $headers = []): TestResponse
    {
        return $this->postJson($host.'/uslugi/'.$slug.'/zapytaj', array_merge([
            'name' => 'Jan Kowalski',
            'email' => 'jan@example.com',
            'phone' => '500100200',
            'message' => 'Ile za tydzień?',
            'form_token' => $this->formToken(),
        ], $overrides), $headers);
    }
}
