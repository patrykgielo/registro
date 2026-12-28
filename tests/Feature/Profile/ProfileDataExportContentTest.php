<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Enums\AppointmentStatus;
use App\Enums\ExtensionRequestStatus;
use App\Enums\RentalStatus;
use App\Events\AppointmentCreated;
use App\Models\Appointment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemExtensionRequest;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Rental;
use App\Models\Service;
use App\Models\User;
use App\Models\UserAddress;
use App\Models\UserConsent;
use App\Models\UserVehicle;
use App\Models\VehicleType;
use App\Services\Gdpr\DataExportService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ProfileDataExportContentTest extends TestCase
{
    use CreatesProfileTenants, RefreshDatabase;

    /** Values that must never reach the file, under any key. */
    private const SECRETS = [
        'SECRET-SETUP-TOKEN', 'SECRET-EMAIL-TOKEN', 'SECRET-DELETION-TOKEN', 'SECRET-REMEMBER',
        'SECRET-P24-SESSION', 'SECRET-P24-ORDER', 'SECRET-P24-TOKEN', 'SECRET-WEBHOOK',
        'INTERNAL-ORDER-NOTE', 'INTERNAL-DEPOSIT-NOTE', 'INTERNAL-PAYMENT-NOTE', 'INTERNAL-RENTAL-NOTE',
        'staff-only@example.test', 'PLACE-ID-MARKER', 'COMPONENTS-MARKER',
    ];

    private User $customer;

    private User $staff;

    private Order $order;

    /** One per appointment: a staff member cannot be booked twice for the same slot. */
    private int $appointmentDay = 20;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTenants();
        Notification::fake();
        Event::fake([AppointmentCreated::class]);

        $this->customer = $this->createCustomer([
            'first_name' => 'Zofia',
            'last_name' => 'Eksportowa',
            'email' => 'zofia@example.test',
            'phone_e164' => '+48600100200',
            'customer_type' => 'business',
            'company_name' => 'Firma Zofii',
            'nip' => '5260250274',
            'pesel' => '44051401359',
            'regon' => '123456785',
            'krs' => '0000123456',
            'billing_street' => 'Fakturowa',
            'billing_building_number' => '7',
            'billing_apartment_number' => '2',
            'billing_postal_code' => '00-001',
            'billing_city' => 'Warszawa',
            'street_name' => 'Domowa',
            'street_number' => '3',
            'postal_code' => '30-001',
            'city' => 'Kraków',
            'email_marketing_consent_at' => '2026-01-02 03:04:05',
            'sms_consent_given_at' => '2026-02-03 04:05:06',
            'sms_consent_ip' => '192.0.2.11',
            'sms_consent_user_agent' => 'Przeglądarka SMS',
            'sms_opt_out_method' => 'manual',
            'email_marketing_consent_ip' => '192.0.2.12',
            'email_newsletter_consent_ip' => '192.0.2.13',
            'sms_marketing_consent_ip' => '192.0.2.14',
        ]);
        $this->customer->forceFill([
            'password_setup_token' => 'SECRET-SETUP-TOKEN',
            'pending_email_token' => 'SECRET-EMAIL-TOKEN',
            'deletion_token' => 'SECRET-DELETION-TOKEN',
            'remember_token' => 'SECRET-REMEMBER',
        ])->save();

        $this->staff = User::factory()->create(['email' => 'staff-only@example.test']);
        $this->staff->assignRole('staff');
        $this->order = $this->createOrder($this->tenant, $this->customer, 'ZAM-WLASNE');
    }

    private function createService(Organization $organization, string $name): Service
    {
        return Service::factory()->itemRental()->create(['organization_id' => $organization->id, 'name' => $name]);
    }

    private function createOrder(Organization $organization, User $user, string $number): Order
    {
        $order = Order::factory()->paid()->create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'order_number' => $number,
            'subtotal' => '450.00',
            'total_amount' => '450.00',
            'customer_email' => 'kontakt-'.$number.'@example.test',
            'customer_type' => 'business',
            'customer_pesel' => '44051401359',
            'invoice_requested' => true,
            'invoice_company_name' => 'Faktura '.$number,
            'company_contact_name' => 'Osoba Kontaktowa',
            'signatory_id_number' => 'ABC123456',
            'pickup_person_name' => 'Jan Odbierający',
            'pickup_person_id_number' => 'XYZ654321',
            'deposit_amount' => '100.00',
            'notes' => 'INTERNAL-ORDER-NOTE',
            'ip_address' => '192.0.2.20',
            'deposit_notes' => 'INTERNAL-DEPOSIT-NOTE',
            'p24_session_id' => 'SECRET-P24-SESSION-'.$number,
            'p24_order_id' => 'SECRET-P24-ORDER',
            'p24_token' => 'SECRET-P24-TOKEN',
        ]);

        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'service_id' => $this->createService($organization, 'Sprzęt '.$number)->id,
            'service_name' => 'Pozycja '.$number,
            'quantity' => 1,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-03',
            'rental_days' => 3,
            'unit_price' => '150.00',
            'total_price' => '450.00',
        ]);

        OrderItemExtensionRequest::create([
            'organization_id' => $organization->id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'requested_by_user_id' => $user->id,
            'approved_by_user_id' => $this->staff->id,
            'status' => ExtensionRequestStatus::Pending,
            'original_end_date' => '2026-12-03',
            'requested_end_date' => '2026-12-05',
            'additional_days' => 2,
            'additional_amount' => '300.00',
            'customer_notes' => 'Proszę o dwa dni '.$number,
        ]);

        Payment::create([
            'order_id' => $order->id,
            'organization_id' => $organization->id,
            'p24_session_id' => 'SECRET-P24-SESSION-PAY-'.$number,
            'p24_order_id' => 'SECRET-P24-ORDER',
            'method' => 'p24',
            'amount' => 45000,
            'currency' => 'PLN',
            'status' => 'success',
            'webhook_payload' => ['sign' => 'SECRET-WEBHOOK'],
            'recorded_by' => $this->staff->id,
            'notes' => 'INTERNAL-PAYMENT-NOTE',
        ]);

        return $order;
    }

    private function createRelatedRecords(Organization $organization, User $user, string $marker): void
    {
        UserAddress::create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'address' => 'Adres '.$marker,
            'latitude' => 52.1,
            'longitude' => 21.0,
            'nickname' => 'Dom',
            'place_id' => 'PLACE-ID-MARKER',
            'components' => [['long_name' => 'COMPONENTS-MARKER', 'types' => ['route']]],
        ]);

        $vehicleType = VehicleType::factory()->create(['name' => 'Typ '.$marker, 'slug' => 'typ-'.strtolower($marker)]);

        UserVehicle::create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'vehicle_type_id' => $vehicleType->id,
            'custom_brand' => 'Marka '.$marker,
            'custom_model' => 'Model '.$marker,
            'year' => 2020,
            'nickname' => 'Auto '.$marker,
        ]);

        Appointment::factory()->create([
            'organization_id' => $organization->id,
            // The factory's own vehicle type gets a random slug that can hit a seeded one.
            'vehicle_type_id' => $vehicleType->id,
            'customer_id' => $user->id,
            'staff_id' => $this->staff->id,
            'service_id' => $this->createService($organization, 'Usługa '.$marker)->id,
            'appointment_date' => '2026-11-'.$this->appointmentDay++,
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'status' => AppointmentStatus::Confirmed,
            'notes' => 'Uwaga klienta '.$marker,
            'location_latitude' => 50.5,
            'location_longitude' => 19.25,
            'location_place_id' => 'PLACE-ID-MARKER',
            'location_components' => ['COMPONENTS-MARKER'],
            'service_location_type' => 'customer',
            'notify_email' => true,
            'notify_sms' => false,
        ]);

        Rental::create([
            'organization_id' => $organization->id,
            'customer_id' => $user->id,
            'service_id' => $this->createService($organization, 'Wynajem '.$marker)->id,
            'quantity' => 1,
            'start_date' => '2026-10-01',
            'end_date' => '2026-10-02',
            'status' => RentalStatus::Pending,
            'pricing_unit' => 'daily',
            'unit_price_at_booking' => '50.00',
            'total_price' => '100.00',
            'deposit_amount' => '20.00',
            'notes' => 'INTERNAL-RENTAL-NOTE',
            'cancellation_reason' => 'Awaria sprzetu',
        ]);
    }

    public function test_file_matches_the_records_of_this_customer(): void
    {
        $this->createRelatedRecords($this->tenant, $this->customer, 'WLASNE');
        UserConsent::recordConsent($this->customer, 'sms', 'granted');
        $this->travelTo('2026-12-28 10:15:00');

        $response = $this->actingAs($this->customer)->get($this->host.'/moje-konto/eksport-danych');

        $response->assertOk();
        $response->assertHeader('Content-Disposition', 'attachment; filename="moje-dane-2026-12-28.json"');
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);

        $data = $response->json();

        $this->assertSame('zofia@example.test', $data['account']['email']);
        $this->assertSame('Zofia', $data['account']['first_name']);
        $this->assertSame('+48600100200', $data['account']['phone']);
        $this->assertSame('pl', $data['account']['preferred_language']);
        $this->assertSameJson([
            'customer_type' => 'business',
            'company_name' => 'Firma Zofii',
            'nip' => '5260250274',
            'pesel' => '44051401359',
            'regon' => '123456785',
            'krs' => '0000123456',
        ], $data['company']);
        $this->assertSame('Fakturowa', $data['billing_address']['street']);
        $this->assertSame('2', $data['billing_address']['apartment_number']);
        $this->assertSame('Domowa', $data['saved_address']['street_name']);
        $this->assertStringStartsWith('2026-01-02T03:04:05', $data['marketing_preferences']['email_marketing']['consent_given_at']);
        $this->assertStringStartsWith('2026-02-03T04:05:06', $data['marketing_preferences']['sms']['consent_given_at']);

        $preferences = $data['marketing_preferences'];
        $this->assertSame('192.0.2.11', $preferences['sms']['consent_ip']);
        $this->assertSame('Przeglądarka SMS', $preferences['sms']['consent_user_agent']);
        $this->assertSame('manual', $preferences['sms']['opt_out_method']);
        $this->assertSame('192.0.2.12', $preferences['email_marketing']['consent_ip']);
        $this->assertSame('192.0.2.13', $preferences['email_newsletter']['consent_ip']);
        $this->assertSame('192.0.2.14', $preferences['sms_marketing']['consent_ip']);

        $appointment = $data['appointments'][0];
        $this->assertSame('50.50000000', $appointment['latitude']);
        $this->assertSame('19.25000000', $appointment['longitude']);
        $this->assertSame('customer', $appointment['service_location_type']);
        $this->assertTrue($appointment['notify_email']);
        $this->assertFalse($appointment['notify_sms']);

        $this->assertSame(['Adres WLASNE'], array_column($data['addresses'], 'address'));
        $this->assertSame('Marka WLASNE', $data['vehicles'][0]['brand']);
        $this->assertSame('Model WLASNE', $data['vehicles'][0]['model']);
        $this->assertSame('Typ WLASNE', $data['vehicles'][0]['type']);
        $this->assertSame(2020, $data['vehicles'][0]['year']);

        $this->assertCount(1, $data['appointments']);
        $this->assertSame('confirmed', $data['appointments'][0]['status']);
        $this->assertSame('2026-11-20', $data['appointments'][0]['date']);
        $this->assertSame('10:00', $data['appointments'][0]['start_time']);
        $this->assertSame('Uwaga klienta WLASNE', $data['appointments'][0]['remarks']);
        $this->assertSame('Typ WLASNE', $data['appointments'][0]['vehicle']['type']);

        $this->assertCount(1, $data['rentals']);
        $this->assertSame('Wynajem WLASNE', $data['rentals'][0]['service']);
        $this->assertSame('100.00', $data['rentals'][0]['total_price']);
        $this->assertSame('Awaria sprzetu', $data['rentals'][0]['cancellation_reason']);

        $this->assertCount(1, $data['orders']);
        $order = $data['orders'][0];
        $this->assertSame($this->order->order_number, $order['order_number']);
        $this->assertSame('paid', $order['status']);
        $this->assertSame('450.00', $order['total_amount']);
        $this->assertSame('192.0.2.20', $order['ordered_from_ip']);
        $this->assertSame('100.00', $order['deposit']['amount']);
        $this->assertSame('kontakt-ZAM-WLASNE@example.test', $order['contact']['email']);
        $this->assertSame('Faktura ZAM-WLASNE', $order['invoice']['company_name']);
        $this->assertSame('ABC123456', $order['business']['signatory_id_number']);
        $this->assertSame('Jan Odbierający', $order['pickup_person']['name']);
        $this->assertSame('Pozycja ZAM-WLASNE', $order['items'][0]['service_name']);
        $this->assertSame('450.00', $order['items'][0]['total_price']);
        $this->assertSame('2026-12-01', $order['items'][0]['start_date']);
        $this->assertSame('pending', $order['items'][0]['extension_requests'][0]['status']);
        $this->assertSame('Proszę o dwa dni ZAM-WLASNE', $order['items'][0]['extension_requests'][0]['customer_message']);
        $this->assertSame('450.00', $order['payments'][0]['amount']);
        $this->assertSame('p24', $order['payments'][0]['method']);
        $this->assertSame('success', $order['payments'][0]['status']);

        $this->assertSame('sms', $data['consents'][0]['type']);
        $this->assertSame('granted', $data['consents'][0]['action']);
        $this->assertStringStartsWith('20', $data['consents'][0]['recorded_at']);
    }

    public function test_no_secret_or_internal_value_is_anywhere_in_the_file(): void
    {
        $this->createRelatedRecords($this->tenant, $this->customer, 'WLASNE');
        UserConsent::recordConsent($this->customer, 'sms', 'granted');

        $response = $this->actingAs($this->customer)->get($this->host.'/moje-konto/eksport-danych')->assertOk();
        $content = $response->getContent();

        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }
        $this->assertStringNotContainsString((string) $this->customer->password, $content);

        $keys = [];
        $collect = function (array $node) use (&$collect, &$keys): void {
            foreach ($node as $key => $value) {
                $keys[] = (string) $key;
                if (is_array($value)) {
                    $collect($value);
                }
            }
        };
        $collect($response->json());

        foreach (array_unique($keys) as $key) {
            $this->assertDoesNotMatchRegularExpression(
                '/password|token|secret|p24|webhook|recorded_by|staff|approved_by|^notes$|deposit_notes|organization_id/i',
                $key
            );
        }
    }

    public function test_another_company_and_another_customer_are_not_in_the_file(): void
    {
        $this->createRelatedRecords($this->tenant, $this->customer, 'WLASNE');
        $this->createOrder($this->otherTenant, $this->customer, 'ZAM-OBCA-FIRMA');
        $this->createRelatedRecords($this->otherTenant, $this->customer, 'OBCAFIRMA');

        $stranger = $this->createCustomer(['email' => 'obcy@example.test']);
        $this->createOrder($this->tenant, $stranger, 'ZAM-OBCY-KLIENT');
        $this->createRelatedRecords($this->tenant, $stranger, 'OBCYKLIENT');
        UserConsent::recordConsent($stranger, 'sms', 'granted');

        $response = $this->actingAs($this->customer)->get($this->host.'/moje-konto/eksport-danych')->assertOk();
        $data = $response->json();

        $this->assertSame(['ZAM-WLASNE'], array_column($data['orders'], 'order_number'));
        $this->assertCount(1, $data['addresses']);
        $this->assertCount(1, $data['vehicles']);
        $this->assertCount(1, $data['appointments']);
        $this->assertCount(1, $data['rentals']);
        $this->assertSame([], $data['consents']);

        foreach (['ZAM-OBCA-FIRMA', 'OBCAFIRMA', 'ZAM-OBCY-KLIENT', 'OBCYKLIENT', 'obcy@example.test'] as $marker) {
            $this->assertStringNotContainsString($marker, $response->getContent());
        }
    }

    /** A column that does not exist reads as null and would pass every "is it there" check. */
    public function test_every_attribute_the_export_reads_exists(): void
    {
        $this->createRelatedRecords($this->tenant, $this->customer, 'WLASNE');
        UserConsent::recordConsent($this->customer, 'sms', 'granted');

        $before = Model::preventsAccessingMissingAttributes();
        Model::preventAccessingMissingAttributes();

        try {
            $data = app(DataExportService::class)->exportUserData($this->customer);
        } finally {
            Model::preventAccessingMissingAttributes($before);
        }

        // Every section had a row to map.
        foreach (['addresses', 'vehicles', 'appointments', 'rentals', 'orders', 'consents'] as $section) {
            $this->assertNotEmpty($data[$section], $section);
        }
        $this->assertNotEmpty($data['orders'][0]['items'][0]['extension_requests']);
        $this->assertNotEmpty($data['orders'][0]['payments']);
    }

    public function test_number_of_queries_does_not_grow_with_number_of_records(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(DataExportService::class)->exportUserData($this->customer);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->createRelatedRecords($this->tenant, $this->customer, 'PIERWSZE');
        $withOne = $count();

        foreach (['DRUGIE', 'TRZECIE'] as $marker) {
            $this->createOrder($this->tenant, $this->customer, 'ZAM-'.$marker);
            $this->createRelatedRecords($this->tenant, $this->customer, $marker);
        }

        $this->assertSame($withOne, $count());
    }
}
