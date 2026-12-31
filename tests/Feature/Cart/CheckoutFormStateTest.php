<?php

declare(strict_types=1);

namespace Tests\Feature\Cart;

use App\Http\Middleware\ResolveTenant;
use App\Jobs\IngestAnalyticsEventsJob;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Organization;
use App\Models\Service;
use App\Models\User;
use App\Support\Settings\SettingsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The checkout form starts with the customer's saved data (ClickUp 123k99d4v0h). Whatever characters it holds, the
 * form's script has to receive the same text.
 */
class CheckoutFormStateTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([ThrottleRequests::class]);
        Queue::fake([IngestAnalyticsEventsJob::class]);

        $this->org = Organization::factory()->equipmentRental()->create();
        $org = $this->org;

        app('request')->attributes->set('tenant', $org);
        app(SettingsManager::class)->set('checkout.settlement_offline_enabled', true);
        app('request')->attributes->remove('tenant');

        $this->app->bind(ResolveTenant::class, fn () => new class($org)
        {
            public function __construct(private Organization $org) {}

            public function handle($request, $next)
            {
                $request->attributes->set('tenant', $this->org);

                return $next($request);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function customerWithCart(array $profile = []): User
    {
        $user = User::factory()->create($profile);
        $cart = Cart::factory()->active()->create(['organization_id' => $this->org->id, 'user_id' => $user->id]);

        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'service_id' => Service::factory()->itemRental()->create([
                'organization_id' => $this->org->id,
                'quantity_total' => 5,
                'price_per_day' => 100,
                'price_per_week' => null,
                'deposit_amount' => 150,
            ])->id,
            'quantity' => 1,
            'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(12)->toDateString(),
            'rental_days' => 3,
            'unit_price' => 100.00,
            'total_price' => 300.00,
            'price_snapshot' => ['unit' => 'daily', 'unit_price' => 100.0, 'total' => 300.0],
        ]);

        return $user;
    }

    /**
     * Reads the form's x-data the way the browser does (entities decoded, then run as a script).
     *
     * @return array{state: array<string, mixed>, ran: bool}
     */
    private function formState(string $html): array
    {
        $node = (new ExecutableFinder)->find('node');

        if ($node === null) {
            $this->markTestSkipped('node is not available');
        }

        $document = new \DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        $form = (new \DOMXPath($document))->query('//form[@data-checkout-form]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $form);

        $process = new Process([$node]);
        $process->setInput(
            'const state = '.$form->getAttribute('x-data').";\n"
            ."console.log(JSON.stringify({ state, ran: globalThis.ran === true }));\n"
        );
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'The form script does not run: '.$process->getErrorOutput());

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function values(): array
    {
        return [
            'apostrophe' => ["O'Brien"],
            'quotation marks' => ['Firma "Dźwig" & Syn'],
            'backslash at the end' => ['Budowa\\'],
            'tags' => ['</script><b>x</b>'],
            'a piece of script' => ["'+(globalThis.ran=true)+'"],
            'a piece of script in a template string' => ['${globalThis.ran=true}'],
            'already encoded apostrophe' => ['&#039;+(globalThis.ran=true)+&#039;'],
        ];
    }

    #[DataProvider('values')]
    public function test_the_saved_data_reaches_the_form_unchanged(string $value): void
    {
        $user = $this->customerWithCart([
            'first_name' => $value,
            'last_name' => $value,
            'street_name' => $value,
            'city' => $value,
            'company_name' => $value,
        ]);

        $html = $this->actingAs($user)->get(route('checkout.show'))->assertOk()->getContent();
        $form = $this->formState($html);

        $this->assertFalse($form['ran']);

        foreach (['firstName', 'lastName', 'street', 'city', 'companyName'] as $field) {
            $this->assertSame($value, $form['state'][$field], $field);
        }
    }

    #[DataProvider('values')]
    public function test_the_data_typed_before_a_refusal_comes_back_unchanged(string $value): void
    {
        $user = $this->customerWithCart(['first_name' => 'Anna']);
        $typed = [
            'customer_first_name' => 'firstName',
            'customer_apartment' => 'apartment',
            'invoice_company_name' => 'companyName',
            'invoice_street' => 'billingStreet',
            'company_contact_name' => 'companyContactName',
            'signatory_id_number' => 'signatoryIdNumber',
            'pickup_person_name' => 'pickupPersonName',
            'pickup_person_id_number' => 'pickupPersonIdNumber',
            'customer_type' => 'customerType',
            'settlement_method' => 'settlementMethod',
        ];

        // No consents: the form comes back
        $html = $this->actingAs($user)
            ->from(route('checkout.show'))
            ->followingRedirects()
            ->post(route('checkout.submit'), array_fill_keys(array_keys($typed), $value))
            ->assertOk()
            ->getContent();
        $form = $this->formState($html);

        $this->assertFalse($form['ran']);

        foreach ($typed as $input => $field) {
            $this->assertSame($value, $form['state'][$field], $input);
        }

        $this->assertTrue($form['state']['differentPickupPerson']);
        $this->assertFalse($form['state']['termsAccepted']);
    }

    public function test_a_field_sent_empty_comes_back_as_empty_text(): void
    {
        $user = $this->customerWithCart(['first_name' => 'Anna']);

        $html = $this->actingAs($user)
            ->from(route('checkout.show'))
            ->followingRedirects()
            ->post(route('checkout.submit'), ['customer_first_name' => '', 'customer_city' => ['x'], 'terms_accepted' => '1'])
            ->assertOk()
            ->getContent();
        $form = $this->formState($html);

        $this->assertSame('', $form['state']['firstName']);
        $this->assertSame('', $form['state']['city']);
        $this->assertTrue($form['state']['termsAccepted']);
        $this->assertFalse($form['state']['differentPickupPerson']);
    }

    /**
     * A field missing here is an undefined variable in the form's script.
     */
    public function test_the_form_has_every_field_with_its_starting_value(): void
    {
        $user = $this->customerWithCart([
            'customer_type' => 'business', 'first_name' => 'Anna', 'last_name' => 'Nowak', 'email' => 'anna@example.test',
            'phone_e164' => '+48500100200', 'pesel' => '44051401359', 'street_name' => 'Polna', 'street_number' => '7a',
            'city' => 'Łódź', 'postal_code' => '90-001', 'company_name' => 'Dźwig', 'nip' => '5260001246',
            'regon' => '012100784', 'krs' => '0000028860', 'billing_street' => 'Leśna', 'billing_building_number' => '12',
            'billing_city' => 'Poznań', 'billing_postal_code' => '60-001',
        ]);

        $form = $this->formState($this->actingAs($user)->get(route('checkout.show'))->assertOk()->getContent());

        $this->assertEquals([
            'customerType' => 'business', 'settlementMethod' => $form['state']['settlementMethod'], 'firstName' => 'Anna',
            'lastName' => 'Nowak', 'email' => 'anna@example.test', 'phone' => '+48500100200', 'pesel' => '44051401359',
            'street' => 'Polna', 'building' => '7a', 'apartment' => '', 'city' => 'Łódź', 'postalCode' => '90-001',
            'companyName' => 'Dźwig', 'nip' => '5260001246', 'regon' => '012100784', 'krs' => '0000028860',
            'billingStreet' => 'Leśna', 'billingBuilding' => '12', 'billingCity' => 'Poznań', 'billingPostal' => '60-001',
            'companyContactName' => '', 'signatoryIdNumber' => '', 'pickupPersonName' => '', 'pickupPersonIdNumber' => '',
            'invoice' => false, 'differentPickupPerson' => false, 'termsAccepted' => false, 'rodoAccepted' => false,
            'withdrawalExclusionAccepted' => false, 'saveToProfile' => false, 'depositTotal' => 150,
            'consentSubmitAttempted' => false, 'consentErrors' => [],
        ], $form['state']);
    }

    public function test_the_form_starts_with_the_profile_and_the_first_payment_method(): void
    {
        $user = $this->customerWithCart(['first_name' => 'Anna', 'customer_type' => 'business']);

        $form = $this->formState($this->actingAs($user)->get(route('checkout.show'))->assertOk()->getContent());

        $this->assertSame('Anna', $form['state']['firstName']);
        $this->assertSame('business', $form['state']['customerType']);
        $this->assertContains($form['state']['settlementMethod'], ['online', 'offline']);
        $this->assertSame([], $form['state']['consentErrors']);
    }
}
