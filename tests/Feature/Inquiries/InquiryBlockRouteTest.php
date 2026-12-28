<?php

declare(strict_types=1);

namespace Tests\Feature\Inquiries;

use App\Filament\Resources\Inquiries\Pages\ListInquiries;
use App\Filament\Resources\Inquiries\Pages\ViewInquiry;
use App\Models\Inquiry;
use App\Models\Organization;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Package 6B: the route without a product, and what a question about a priced product adds.
 */
class InquiryBlockRouteTest extends TestCase
{
    use CreatesInquiryTenants;
    use RefreshDatabase;

    private const HOST = 'http://zap.registro.local';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local', 'app.tenant_slug' => null]);
        $this->org = $this->organization('zap');
        $this->setting($this->org, 'checkout.inquiry_email', 'biuro@example.com');
    }

    /** @param  array<string, mixed>  $overrides */
    private function ask(array $overrides = []): TestResponse
    {
        return $this->postJson(self::HOST.'/zapytanie', array_merge([
            'name' => 'Jan Kowalski',
            'email' => 'jan@example.com',
            'message' => 'Czym skuć płytki?',
            'form_token' => $this->formToken(),
        ], $overrides));
    }

    private function stored(): Inquiry
    {
        return Inquiry::withoutGlobalScope('organization')->sole();
    }

    private function assertNothingStored(): void
    {
        $this->assertSame(0, Inquiry::withoutGlobalScope('organization')->count());
    }

    public function test_a_general_question_is_saved_and_the_company_is_told(): void
    {
        $this->captureMail();

        // An empty string is what the "I don't know" option sends.
        $this->ask(['service_id' => ''])->assertOk()->assertExactJson(['success' => true]);

        $inquiry = $this->stored();
        $this->assertSame($this->org->id, $inquiry->organization_id);
        $this->assertNull($inquiry->service_id);
        $this->assertNull($inquiry->service_name);

        $mail = $this->sentMails[0];
        $this->assertSame('jan@example.com', $mail['metadata']['reply_to']);
        $this->assertSame('Nowe zapytanie: pytanie ogólne', $mail['subject']);
        $this->assertStringContainsString('<strong>pytanie ogólne</strong>', $mail['html']);
        $this->assertStringNotContainsStringIgnoringCase('cena', $mail['subject'].$mail['html']);
    }

    public function test_a_chosen_product_of_the_company_is_attached(): void
    {
        $product = $this->product($this->org, 'z-cena', ['price_on_request' => false]);

        $this->ask(['service_id' => (string) $product->id])->assertOk();

        $this->assertSame($product->id, $this->stored()->service_id);
        $this->assertSame('Koparka z-cena', $this->stored()->service_name);
    }

    private function service(string $slug, mixed $publishedAt): Service
    {
        return Service::factory()->create([
            'organization_id' => $this->org->id,
            'slug' => $slug,
            'is_active' => true,
            'published_at' => $publishedAt,
        ]);
    }

    public function test_a_hidden_inactive_foreign_or_unknown_product_is_refused_with_one_answer(): void
    {
        $draft = $this->service('szkic', null);
        $scheduled = $this->service('zaplanowana', now()->addWeek());
        $inactive = $this->product($this->org, 'wylaczony', ['is_active' => false]);
        $foreign = $this->product($this->organization('inna'), 'cudzy');

        $answers = [];

        foreach ([$draft->id, $scheduled->id, $inactive->id, $foreign->id, 999999] as $i => $id) {
            $response = $this->ask(['service_id' => $id, 'email' => "osoba{$i}@example.com"])
                ->assertStatus(422)->assertJsonValidationErrors('service_id');
            $answers[] = $response->json('errors.service_id');
        }

        $this->assertSame(array_fill(0, 5, $answers[0]), $answers);
        $this->assertNothingStored();
    }

    public function test_a_published_service_may_be_named(): void
    {
        $service = $this->service('przeglad', now()->subDay());

        $this->ask(['service_id' => $service->id])->assertOk();

        $this->assertSame($service->id, $this->stored()->service_id);
    }

    public function test_the_product_route_answers_for_a_hidden_service_as_for_an_unknown_one(): void
    {
        $this->service('szkic', null);
        $this->service('zaplanowana', now()->addWeek());
        $unknown = $this->submit(self::HOST, slug: 'nie-ma')->assertNotFound()->json('message');

        foreach (['szkic', 'zaplanowana'] as $slug) {
            $answer = $this->submit(self::HOST, slug: $slug)->assertNotFound()->json('message');
            $this->assertSame(str_replace('nie-ma', $slug, $unknown), $answer);
        }

        $this->assertNothingStored();
    }

    public function test_one_address_may_store_ten_an_hour_and_thirty_a_day_for_one_company(): void
    {
        $this->organization('druga');
        $token = $this->formToken();
        $sent = 0;
        $send = function (string $ip = '10.0.0.1', string $host = self::HOST) use ($token, &$sent): TestResponse {
            $sent++;

            return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson($host.'/zapytanie', [
                'name' => 'Jan Kowalski',
                'email' => "osoba{$sent}@example.com",
                'message' => 'Czym skuć płytki?',
                'form_token' => $token,
            ]);
        };
        $refused = ['message' => __('services.inquiry.too_many')];

        for ($hour = 1; $hour <= 3; $hour++) {
            // Two batches, because of the five attempts a minute.
            for ($batch = 1; $batch <= 2; $batch++) {
                for ($i = 1; $i <= 5; $i++) {
                    $send()->assertOk();
                }
                $this->travel(2)->minutes();
            }

            $send()->assertStatus(429)->assertExactJson($refused);
            // Another address, and the same one writing to another company, are counted apart.
            $send('10.0.0.2')->assertOk();
            $send(host: 'http://druga.registro.local')->assertOk();
            $this->travel(61)->minutes();
        }

        // The hour is over, the day is not.
        $send()->assertStatus(429)->assertExactJson($refused)->assertHeader('Retry-After');
        $this->assertSame(36, Inquiry::withoutGlobalScope('organization')->count());
    }

    public function test_a_product_id_that_is_not_a_number_is_refused(): void
    {
        $this->ask(['service_id' => 'abc'])->assertStatus(422)->assertJsonValidationErrors('service_id');
        $this->ask(['service_id' => ['1']])->assertStatus(422)->assertJsonValidationErrors('service_id');

        $this->assertNothingStored();
    }

    public function test_the_message_is_required_without_a_product(): void
    {
        $this->ask(['message' => '   '])->assertStatus(422)->assertJsonValidationErrors('message');

        $this->assertNothingStored();
    }

    public function test_a_priced_product_takes_an_inquiry_only_with_a_message(): void
    {
        $this->product($this->org, 'z-cena', ['price_on_request' => false]);

        $this->submit(self::HOST, ['message' => ''], 'z-cena')->assertStatus(422)->assertJsonValidationErrors('message');
        $this->assertNothingStored();

        $this->submit(self::HOST, ['message' => 'Czy dowozicie?'], 'z-cena')->assertOk();
        $this->assertSame('Koparka z-cena', $this->stored()->service_name);
    }

    public function test_the_message_stays_optional_for_a_price_on_request_product(): void
    {
        $this->product($this->org);

        $this->submit(self::HOST, ['message' => ''])->assertOk();

        $this->assertNull($this->stored()->message);
    }

    public function test_a_company_without_both_modules_has_neither_route(): void
    {
        $this->product($this->org);
        $this->org->forceFill(['settings' => ['modules' => ['rentals' => false, 'services' => false]]])->save();

        $this->ask()->assertNotFound();
        $this->submit(self::HOST)->assertNotFound();

        $this->assertNothingStored();
    }

    public function test_either_module_is_enough(): void
    {
        $this->org->forceFill(['settings' => ['modules' => ['rentals' => false, 'services' => true]]])->save();

        $this->ask()->assertOk();

        $this->stored();
    }

    public function test_bots_get_the_answer_of_a_person_and_store_nothing(): void
    {
        $this->ask(['contact_confirm_url' => 'http://spam.example', 'service_id' => 999999])
            ->assertOk()->assertExactJson(['success' => true]);
        $this->ask(['form_token' => $this->formToken(0)])->assertOk()->assertExactJson(['success' => true]);
        $this->ask(['form_token' => 'abc'])->assertStatus(422)->assertJsonValidationErrors('form_token');

        $this->assertNothingStored();
    }

    public function test_both_forms_share_the_limit_of_one_address(): void
    {
        $this->product($this->org);

        for ($i = 1; $i <= 3; $i++) {
            $this->ask(['email' => "osoba{$i}@example.com"])->assertOk();
        }

        for ($i = 4; $i <= 5; $i++) {
            $this->submit(self::HOST, ['email' => "osoba{$i}@example.com"])->assertOk();
        }

        $this->ask(['email' => 'osoba6@example.com'])
            ->assertStatus(429)->assertExactJson(['message' => __('services.inquiry.too_many')]);
    }

    public function test_both_forms_count_the_stored_inquiries_of_one_mailbox(): void
    {
        $this->product($this->org);

        for ($i = 1; $i <= 3; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])->ask()->assertOk();
        }

        for ($i = 4; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])->submit(self::HOST)->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])->ask()->assertStatus(429);
    }

    public function test_the_panel_copes_with_an_inquiry_without_a_product(): void
    {
        $inquiry = Inquiry::factory()->create([
            'organization_id' => $this->org->id,
            'service_id' => null,
            'service_name' => null,
            'email' => 'jan@example.com',
        ]);
        $this->actingAs($this->admin());
        session(['tenant_id' => $this->org->id]);

        Livewire::test(ListInquiries::class)
            ->assertCanSeeTableRecords([$inquiry])
            ->assertSee('Nie wskazano');

        Livewire::test(ViewInquiry::class, ['record' => $inquiry->id])
            ->assertSee('Nie wskazano')
            ->assertActionHasUrl('reply', 'mailto:jan@example.com?subject='.rawurlencode('Odpowiedź na Twoje zapytanie'));
    }
}
