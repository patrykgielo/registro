<?php

declare(strict_types=1);

namespace Tests\Feature\Inquiries;

use App\Models\Organization;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Package 6B: which button and which form a product page carries. */
class ProductInquiryButtonTest extends TestCase
{
    use CreatesInquiryTenants;
    use RefreshDatabase;

    private const HOST = 'http://zap.registro.local';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->org = $this->organization('zap');
    }

    private function open(Service $service, bool $signedIn): string
    {
        if ($signedIn) {
            $this->actingAs(User::factory()->create());
        }

        return $this->get(self::HOST.$service->publicUrl(false))->assertOk()->getContent();
    }

    private function assertOneModal(string $html, Service $service, string $title, bool $messageRequired): void
    {
        $this->assertSame(1, substr_count($html, 'id="inquiry-modal-title"'));
        $this->assertSame(1, substr_count($html, 'x-data="inquiryForm('));
        $this->assertMatchesRegularExpression('~id="inquiry-modal-title">\s*'.preg_quote(e($title), '~').'\s*</h2>~', $html);
        $this->assertStringContainsString('action="'.self::HOST.'/uslugi/'.$service->slug.'/zapytaj"', $html);
        $this->assertSame(1, preg_match('~<textarea[^>]*name="message"[^>]*>~s', $html, $textarea));
        $this->assertSame($messageRequired, str_contains($textarea[0], 'required'));
        $this->assertStringNotContainsString('name="service_id"', substr($html, (int) strpos($html, 'x-data="inquiryForm(')));
    }

    /** @return array<string, array{string, bool}> */
    public static function productKinds(): array
    {
        return [
            'priced rental' => ['rental', false],
            'rental, price on request' => ['rental', true],
            'time slot' => ['time_slot', false],
        ];
    }

    #[DataProvider('productKinds')]
    public function test_without_the_modules_the_page_asks_for_no_inquiry(string $kind, bool $priceOnRequest): void
    {
        $this->setting($this->org, 'contact.phone', '+48 600 100 200');
        $service = $kind === 'rental'
            ? $this->product($this->org, 'bez-modulu', ['price_on_request' => $priceOnRequest, 'price_per_day' => 120])
            : Service::factory()->create([
                'organization_id' => $this->org->id,
                'slug' => 'bez-modulu',
                'is_active' => true,
                'published_at' => now()->subDay(),
                'price' => 200,
            ]);
        $this->org->forceFill(['settings' => ['modules' => ['rentals' => false, 'services' => false]]])->save();

        $html = $this->open($service, false);

        $this->assertStringNotContainsString('open-inquiry-modal', $html);
        $this->assertStringNotContainsString('inquiryForm(', $html);
        $this->assertStringNotContainsString('inquiry-modal-title', $html);
        $this->assertStringNotContainsString(__('services.show.have_question'), $html);
        $this->assertStringNotContainsString(__('services.show.ask_price'), $html);
        if ($priceOnRequest) {
            $this->assertStringContainsString('href="tel:+48 600 100 200"', $html);
        }
    }

    public static function visitors(): array
    {
        return ['guest' => [false], 'signed in' => [true]];
    }

    #[DataProvider('visitors')]
    public function test_a_priced_rental_product_offers_a_question_with_a_required_message(bool $signedIn): void
    {
        $product = $this->product($this->org, 'cennik', ['price_on_request' => false, 'price_per_day' => 120]);

        $html = $this->open($product, $signedIn);

        $this->assertSame(1, substr_count($html, __('services.show.have_question')));
        $this->assertStringNotContainsString(__('services.show.ask_price'), $html);
        $this->assertOneModal($html, $product, __('services.show.ask_about_product'), true);
    }

    #[DataProvider('visitors')]
    public function test_a_priced_time_slot_service_offers_the_same(bool $signedIn): void
    {
        $service = Service::factory()->create([
            'organization_id' => $this->org->id,
            'slug' => 'przeglad',
            'is_active' => true,
            'published_at' => now()->subDay(),
            'price' => 200,
        ]);

        $html = $this->open($service, $signedIn);

        $this->assertSame(1, substr_count($html, __('services.show.have_question')));
        $this->assertOneModal($html, $service, __('services.show.ask_about_product'), true);
    }

    #[DataProvider('visitors')]
    public function test_price_on_request_keeps_its_button_and_an_optional_message(bool $signedIn): void
    {
        $product = $this->product($this->org);

        $html = $this->open($product, $signedIn);

        $this->assertStringNotContainsString(__('services.show.have_question'), $html);
        $this->assertStringContainsString("\$dispatch('open-inquiry-modal')", $html);
        $this->assertOneModal($html, $product, __('services.show.ask_price'), false);
    }
}
