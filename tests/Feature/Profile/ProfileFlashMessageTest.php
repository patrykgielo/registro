<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileFlashMessageTest extends TestCase
{
    use CreatesProfileTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTenants();
        // Only auto detailing has the vehicle page.
        Organization::factory()->autoDetailing()->create(['slug' => 'profil-auto']);
        $this->actingAs($this->createCustomer());
    }

    public function test_each_profile_page_shows_a_flash_message_exactly_once(): void
    {
        foreach (['dane-osobowe', 'pojazd', 'adres', 'powiadomienia', 'bezpieczenstwo'] as $page) {
            foreach (['success', 'error'] as $level) {
                $html = $this->withSession([$level => 'KOMUNIKAT-TESTOWY'])
                    ->get('http://profil-auto.registro.local/moje-konto/'.$page)
                    ->assertOk()
                    ->getContent();

                $this->assertSame(1, substr_count($html, 'KOMUNIKAT-TESTOWY'), "{$page}: {$level}");
                $this->flushSession();
                $this->actingAs($this->createCustomer());
            }
        }
    }

    public function test_message_after_a_real_action_appears_once(): void
    {
        $html = $this->followingRedirects()
            ->post($this->host.'/moje-konto/email/anuluj')
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($html, e(__('account.email_change.cancelled'))));
    }
}
