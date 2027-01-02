<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Enums\TemplateKey;
use App\Models\AnalyticsEvent;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\EmailEvent;
use App\Models\EmailSend;
use App\Models\OrderItem;
use App\Models\OrderItemExtensionRequest;
use App\Models\Organization;
use App\Models\Rental;
use App\Models\Service;
use App\Models\ServiceAreaWaitlist;
use App\Models\SmsSend;
use App\Models\User;
use App\Models\UserAddress;
use App\Models\UserConsent;
use App\Models\UserVehicle;
use App\Models\VehicleType;
use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AccountDeletionDataTest extends TestCase
{
    use CreatesDeletionFixtures, RefreshDatabase;

    /** Every column of `users` needs a decision: a new one fails the schema test below. */
    private const CLEARED = [
        'email_verified_at', 'phone_e164', 'street_name', 'street_number', 'city', 'postal_code', 'access_notes',
        'billing_street', 'billing_building_number', 'billing_apartment_number', 'billing_postal_code', 'billing_city',
        'nip', 'company_name', 'customer_type', 'pesel', 'regon', 'krs',
        'sms_consent_given_at', 'sms_consent_ip', 'sms_consent_user_agent',
        'email_marketing_consent_at', 'email_marketing_consent_ip',
        'email_newsletter_consent_at', 'email_newsletter_consent_ip',
        'sms_marketing_consent_at', 'sms_marketing_consent_ip',
        'pending_email', 'pending_email_token', 'pending_email_expires_at',
        'password_setup_token', 'password_setup_expires_at',
        'deletion_requested_at', 'deletion_token',
        'app_authentication_secret', 'app_authentication_recovery_codes',
    ];

    private const REPLACED = ['first_name', 'last_name', 'email', 'password', 'remember_token'];

    private const KEPT = [
        'id', 'created_at', 'updated_at', 'preferred_language', 'max_vehicles', 'max_addresses',
        'sms_opted_out_at', 'sms_opt_out_method', 'email_marketing_opted_out_at',
        'email_newsletter_opted_out_at', 'sms_marketing_opted_out_at',
    ];

    private const PERSONAL = [
        'email' => 'zenobia@example.test',
        'first_name' => 'Zenobia',
        'last_name' => 'Wyjatkowska',
        'phone_e164' => '+48500100200',
        'street_name' => 'Osobliwa',
        'access_notes' => 'kod do bramy 4477',
        'billing_street' => 'Fakturowa-Unikat',
        'billing_city' => 'Miastowo',
        'nip' => '5260250274',
        'company_name' => 'Zenobia Trans Unikat',
        'pesel' => '44051401359',
        'regon' => '123456785',
        'krs' => '0000123456',
        'sms_consent_ip' => '203.0.113.77',
        'sms_consent_user_agent' => 'Przegladarka-Unikat',
    ];

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTenants();
        $this->customer = $this->createCustomer(self::PERSONAL);
    }

    private function deleteThroughTheSite(): void
    {
        $token = $this->customer->requestAccountDeletion();
        $this->actingAs($this->customer->fresh());

        $this->confirmThroughLink($token)->assertRedirect($this->host)->assertSessionHas('success');
    }

    private function emailSend(Organization $organization, string $recipient, ?array $metadata, ?TemplateKey $template = null): EmailSend
    {
        $send = EmailSend::create([
            'organization_id' => $organization->id,
            'template_key' => $template?->value ?? 'order-paid',
            'language' => 'pl',
            'recipient_email' => $recipient,
            'subject' => 'Temat dla Zenobia',
            'body_html' => '<p>Zenobia Wyjatkowska</p>',
            'body_text' => 'Zenobia Wyjatkowska',
            'status' => 'sent',
            'metadata' => $metadata,
            'error_message' => 'rejected '.$recipient,
            'message_key' => Str::random(32),
        ]);

        EmailEvent::create([
            'organization_id' => $organization->id,
            'email_send_id' => $send->id,
            'event_type' => 'delivered',
            'occurred_at' => now(),
            'event_data' => ['recipient' => $recipient],
        ]);

        return $send;
    }

    private function smsSend(string $phone, ?array $metadata): SmsSend
    {
        return SmsSend::create([
            'organization_id' => $this->tenant->id,
            'template_key' => 'appointment-created',
            'language' => 'pl',
            'phone_to' => $phone,
            'message_body' => 'Czesc Zenobia',
            'status' => 'sent',
            'metadata' => $metadata,
            'message_key' => Str::random(32),
        ]);
    }

    private function cart(Organization $organization, string $status): Cart
    {
        $cart = Cart::factory()->create([
            'organization_id' => $organization->id,
            'user_id' => $this->customer->id,
            'status' => $status,
        ]);
        $cart->forceFill(['customer_email' => self::PERSONAL['email']])->save();

        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'service_id' => Service::factory()->itemRental()->create(['organization_id' => $organization->id])->id,
        ]);

        return $cart;
    }

    public function test_every_users_column_has_a_decision(): void
    {
        $decided = [...self::CLEARED, ...self::REPLACED, ...self::KEPT];
        $columns = Schema::getColumnListing('users');

        sort($decided);
        sort($columns);

        $this->assertSame($columns, $decided, 'Decide in AccountAnonymizer whether the new users column is cleared or kept.');
    }

    public function test_cleared_columns_are_empty_and_kept_ones_unchanged(): void
    {
        $filled = [];
        foreach ([...self::CLEARED, 'sms_opted_out_at', 'email_marketing_opted_out_at', 'email_newsletter_opted_out_at', 'sms_marketing_opted_out_at'] as $column) {
            $filled[$column] = match (true) {
                str_ends_with($column, '_at') => '2026-01-02 03:04:05',
                $column === 'customer_type' => 'business',
                $column === 'pesel' => self::PERSONAL['pesel'],
                default => 'x'.substr(md5($column), 0, 8),
            };
        }
        DB::table('users')->where('id', $this->customer->id)
            ->update($filled + self::PERSONAL + ['sms_opt_out_method' => 'manual', 'remember_token' => 'stary-token']);
        $before = (array) DB::table('users')->find($this->customer->id);

        $this->deleteThroughTheSite();

        $after = (array) DB::table('users')->find($this->customer->id);

        foreach (self::CLEARED as $column) {
            $this->assertNull($after[$column], $column);
        }
        foreach (self::REPLACED as $column) {
            $this->assertNotSame($before[$column], $after[$column], $column);
            $this->assertNotEmpty($after[$column], $column);
        }
        foreach (array_diff(self::KEPT, ['updated_at']) as $column) {
            $this->assertSame($before[$column], $after[$column], $column);
        }
    }

    public function test_no_old_personal_data_is_left_in_the_audit_log(): void
    {
        $this->customer->update(['first_name' => 'Zenobia-Nowa', 'billing_city' => 'Miastowo-Nowe']);
        $this->customer->update(['first_name' => 'Zenobia', 'billing_city' => 'Miastowo']);
        AuditLog::create([
            'auditable_type' => 'authentication',
            'auditable_id' => $this->customer->id,
            'event' => AuditLog::EVENT_LOGIN,
            'new_values' => ['guard' => 'web'],
            'user_id' => $this->customer->id,
            'ip_address' => self::PERSONAL['sms_consent_ip'],
            'user_agent' => self::PERSONAL['sms_consent_user_agent'],
        ]);

        $this->actingAs($this->customer->fresh());
        $this->requestDeletion()->assertSessionHas('success');
        $this->confirmThroughLink($this->mailedToken(self::PERSONAL['email']))->assertSessionHas('success');

        $rows = AuditLog::withoutGlobalScope('organization')->get();
        $dump = $rows->map(fn (AuditLog $row): string => json_encode([
            $row->old_values, $row->new_values, $row->ip_address, $row->user_agent,
        ], JSON_UNESCAPED_UNICODE))->implode("\n");

        foreach (self::PERSONAL as $column => $value) {
            $this->assertStringNotContainsString($value, $dump, $column);
        }

        $account = $rows->whereIn('auditable_type', [User::class, 'authentication'])->where('auditable_id', $this->customer->id);
        $this->assertGreaterThan(3, $account->count());
        foreach ($account as $row) {
            $this->assertNull($row->old_values);
            $this->assertNull($row->new_values);
            $this->assertNull($row->ip_address);
            $this->assertNull($row->user_agent);
        }
        $this->assertCount(1, $rows->where('event', AuditLog::EVENT_ACCOUNT_ANONYMIZED));
    }

    public function test_data_of_both_companies_is_removed_and_other_peoples_stays(): void
    {
        $other = $this->createCustomer(['email' => 'sasiad@example.test', 'phone_e164' => '+48600100200']);
        $vehicleType = VehicleType::factory()->create();
        $converted = [];
        $removedCarts = [];

        foreach ([$this->tenant, $this->otherTenant] as $organization) {
            UserAddress::create([
                'organization_id' => $organization->id, 'user_id' => $this->customer->id,
                'address' => 'Osobliwa 1', 'latitude' => 52.1, 'longitude' => 21.0,
            ]);
            UserVehicle::create([
                'organization_id' => $organization->id, 'user_id' => $this->customer->id,
                'vehicle_type_id' => $vehicleType->id, 'custom_brand' => 'Syrena',
            ]);
            $converted[] = $this->cart($organization, 'converted');
            $removedCarts[] = $this->cart($organization, $organization->is($this->tenant) ? 'active' : 'abandoned');
        }

        $order = $this->createOrder($this->customer, ['cart_id' => $converted[0]->id]);

        $waitlist = new ServiceAreaWaitlist([
            'email' => 'Zenobia@Example.test', 'requested_address' => 'Osobliwa 1',
            'requested_latitude' => 52.1, 'requested_longitude' => 21.0,
        ]);
        $waitlist->organization_id = $this->otherTenant->id;
        $waitlist->save();

        UserConsent::create([
            'user_id' => $this->customer->id, 'consent_type' => 'sms', 'action' => 'granted',
            'ip_address' => '203.0.113.77', 'user_agent' => 'Przegladarka-Unikat',
        ]);
        $event = AnalyticsEvent::create([
            'organization_id' => $this->tenant->id, 'user_id' => $this->customer->id,
            'event' => 'page_view', 'occurred_at' => now(), 'received_at' => now(),
        ]);
        DB::table('password_reset_tokens')->insert(['email' => self::PERSONAL['email'], 'token' => 'x', 'created_at' => now()]);

        $scrubbed = [
            'own address, other case' => $this->emailSend($this->otherTenant, 'Zenobia@example.test', ['order_id' => 999999]),
            'metadata user' => $this->emailSend($this->tenant, 'niepotwierdzony@example.test', ['user_id' => $this->customer->id]),
            'earlier address' => $this->emailSend($this->tenant, 'dawny@example.test', ['order_id' => $order->id, 'recipient_type' => 'customer']),
            'earlier address, no type' => $this->emailSend($this->tenant, 'dawny@example.test', ['order_id' => $order->id]),
        ];
        $kept = [
            'company copy' => $this->emailSend($this->tenant, 'biuro@example.test', ['order_id' => $order->id, 'recipient_type' => 'admin']),
            'other customer' => $this->emailSend($this->tenant, 'sasiad@example.test', ['user_id' => $other->id]),
        ];

        $smsScrubbed = [
            $this->smsSend('+48111111111', ['user_id' => $this->customer->id]),
            $this->smsSend(self::PERSONAL['phone_e164'], null),
        ];
        $smsKept = [
            $this->smsSend('+48600100200', ['user_id' => $other->id]),
            $this->smsSend(self::PERSONAL['phone_e164'], ['user_id' => $other->id]),
        ];

        $this->actingAs($this->customer->fresh());
        $this->assertTrue($this->get($this->securityUrl())->viewData('deletion')['other_companies']);

        $this->deleteThroughTheSite();

        $this->assertDatabaseMissing('user_addresses', ['user_id' => $this->customer->id]);
        $this->assertDatabaseMissing('user_vehicles', ['user_id' => $this->customer->id]);
        foreach ($removedCarts as $cart) {
            $this->assertDatabaseMissing('carts', ['id' => $cart->id]);
            $this->assertDatabaseMissing('cart_items', ['cart_id' => $cart->id]);
        }
        foreach ($converted as $cart) {
            $this->assertDatabaseHas('carts', ['id' => $cart->id, 'customer_email' => null]);
            $this->assertDatabaseHas('cart_items', ['cart_id' => $cart->id]);
        }
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'cart_id' => $converted[0]->id]);
        $this->assertDatabaseMissing('service_area_waitlist', ['id' => $waitlist->id]);
        $this->assertDatabaseHas('user_consents', ['user_id' => $this->customer->id, 'ip_address' => null, 'user_agent' => null]);
        $this->assertDatabaseHas('analytics_events', ['id' => $event->id, 'user_id' => null]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => self::PERSONAL['email']]);

        $placeholder = $this->customer->fresh()->email;
        foreach ($scrubbed as $label => $send) {
            $row = DB::table('email_sends')->find($send->id);
            $this->assertSame($placeholder, $row->recipient_email, $label);
            $this->assertStringNotContainsString('Zenobia', $row->subject.$row->body_html.$row->body_text, $label);
            $this->assertNull($row->metadata, $label);
            $this->assertNull($row->error_message, $label);
            $this->assertSame($send->message_key, $row->message_key, $label);
            $this->assertNull(DB::table('email_events')->where('email_send_id', $send->id)->value('event_data'), $label);
        }
        foreach ($kept as $label => $send) {
            $this->assertDatabaseHas('email_sends', ['id' => $send->id, 'recipient_email' => $send->recipient_email, 'subject' => 'Temat dla Zenobia']);
        }
        foreach ($smsScrubbed as $send) {
            $this->assertDatabaseHas('sms_sends', ['id' => $send->id, 'phone_to' => 'deleted', 'message_body' => '[anonymized]', 'metadata' => null]);
        }
        foreach ($smsKept as $send) {
            $this->assertDatabaseHas('sms_sends', ['id' => $send->id, 'message_body' => 'Czesc Zenobia']);
        }
    }

    public function test_messages_to_a_number_another_account_also_has_stay(): void
    {
        $this->createCustomer(['phone_e164' => self::PERSONAL['phone_e164']]);
        $send = $this->smsSend(self::PERSONAL['phone_e164'], null);

        $this->deleteThroughTheSite();

        $this->assertDatabaseHas('sms_sends', ['id' => $send->id, 'phone_to' => self::PERSONAL['phone_e164']]);
    }

    public function test_messages_about_rentals_and_appointments_to_an_earlier_address_are_scrubbed(): void
    {
        $service = fn (): int => Service::factory()->create(['organization_id' => $this->tenant->id])->id;
        $rental = Rental::factory()->create([
            'organization_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'service_id' => Service::factory()->itemRental()->create(['organization_id' => $this->tenant->id])->id,
            'status' => 'returned',
        ]);
        $staff = User::factory()->create();
        $staff->assignRole(Role::firstOrCreate(['name' => 'staff', 'guard_name' => 'web']));
        $appointment = Appointment::factory()->create([
            'organization_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'staff_id' => $staff->id,
            'service_id' => $service(),
            'vehicle_type_id' => VehicleType::factory()->create()->id,
            'status' => 'completed',
        ]);

        $sends = [
            'rental' => $this->emailSend($this->tenant, 'dawny@example.test', ['rental_id' => $rental->id]),
            'appointment' => $this->emailSend($this->tenant, 'dawny@example.test', ['appointment_id' => $appointment->id]),
        ];
        $sms = [
            'rental' => $this->smsSend('+48222222222', ['rental_id' => $rental->id]),
            'appointment' => $this->smsSend('+48333333333', ['appointment_id' => $appointment->id]),
        ];
        foreach ($sms as $send) {
            DB::table('sms_events')->insert([
                'organization_id' => $this->tenant->id,
                'sms_send_id' => $send->id,
                'event_type' => 'delivered',
                'event_data' => json_encode(['number' => $send->phone_to]),
                'occurred_at' => now(),
            ]);
        }

        $this->deleteThroughTheSite();

        foreach ($sends as $label => $send) {
            $this->assertDatabaseHas('email_sends', ['id' => $send->id, 'body_html' => '[anonymized]', 'metadata' => null]);
            $this->assertDatabaseMissing('email_sends', ['id' => $send->id, 'recipient_email' => 'dawny@example.test']);
        }
        foreach ($sms as $label => $send) {
            $this->assertDatabaseHas('sms_sends', ['id' => $send->id, 'phone_to' => 'deleted']);
            $this->assertDatabaseHas('sms_events', ['sms_send_id' => $send->id, 'event_data' => null]);
        }
    }

    public function test_another_persons_visit_messages_to_the_same_number_stay(): void
    {
        $sends = array_map(
            fn (string $field): SmsSend => $this->smsSend(self::PERSONAL['phone_e164'], [$field => 999999]),
            ['appointment_id', 'order_id', 'rental_id']
        );
        $staff = User::factory()->create();
        $staff->assignRole(Role::firstOrCreate(['name' => 'staff', 'guard_name' => 'web']));
        $theirs = Appointment::factory()->create([
            'organization_id' => $this->tenant->id,
            'customer_id' => User::factory()->create()->id,
            'staff_id' => $staff->id,
            'service_id' => Service::factory()->create(['organization_id' => $this->tenant->id])->id,
            'vehicle_type_id' => VehicleType::factory()->create()->id,
        ]);
        $sends[] = $this->smsSend(self::PERSONAL['phone_e164'], ['appointment_id' => $theirs->id]);

        $this->deleteThroughTheSite();

        foreach ($sends as $send) {
            $this->assertDatabaseHas('sms_sends', [
                'id' => $send->id,
                'phone_to' => self::PERSONAL['phone_e164'],
                'message_body' => 'Czesc Zenobia',
            ]);
        }
    }

    public function test_extension_decisions_sent_to_an_earlier_address_are_scrubbed_and_the_companys_copy_stays(): void
    {
        $order = $this->createOrder($this->customer);
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'service_id' => Service::factory()->itemRental()->create(['organization_id' => $this->tenant->id])->id,
        ]);
        $request = OrderItemExtensionRequest::create([
            'organization_id' => $this->tenant->id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'status' => 'approved',
            'original_end_date' => today()->subDays(3),
            'requested_end_date' => today()->subDay(),
            'additional_days' => 2,
        ]);
        $metadata = ['extension_request_id' => $request->id];
        $decisions = [
            $this->emailSend($this->tenant, 'dawny@example.test', $metadata, TemplateKey::RENTAL_EXTENSION_APPROVED),
            $this->emailSend($this->tenant, 'dawny@example.test', $metadata, TemplateKey::RENTAL_EXTENSION_REJECTED),
        ];
        $company = $this->emailSend($this->tenant, 'biuro@example.test', $metadata, TemplateKey::RENTAL_EXTENSION_REQUESTED);
        $foreign = $this->emailSend($this->tenant, 'obcy@example.test', ['extension_request_id' => $request->id + 1], TemplateKey::RENTAL_EXTENSION_APPROVED);

        $this->deleteThroughTheSite();

        foreach ($decisions as $send) {
            $this->assertDatabaseHas('email_sends', ['id' => $send->id, 'body_html' => '[anonymized]', 'metadata' => null]);
        }
        foreach ([$company, $foreign] as $send) {
            $this->assertDatabaseHas('email_sends', ['id' => $send->id, 'recipient_email' => $send->recipient_email, 'subject' => 'Temat dla Zenobia']);
        }
    }

    public function test_migrated_templates_match_the_seeder(): void
    {
        $read = fn (): array => DB::table('email_templates')
            ->where('key', 'like', 'account-deletion-%')
            ->orderBy('key')->orderBy('language')
            ->get(['key', 'language', 'subject', 'html_body', 'text_body', 'variables'])
            ->map(fn (object $row): array => ['variables' => json_decode($row->variables, true)] + (array) $row)
            ->all();

        $migrated = $read();
        $this->seed(EmailTemplateSeeder::class);

        $this->assertCount(4, $migrated);
        $this->assertEquals($read(), $migrated);
        foreach ($migrated as $template) {
            $this->assertNotContains('deletion_date', $template['variables']);
        }
    }

    public function test_template_migration_leaves_edited_templates_and_reverses(): void
    {
        $migration = require database_path('migrations/2026_12_28_100000_update_account_deletion_email_templates.php');
        $row = fn (string $key, string $language): object => DB::table('email_templates')
            ->where(['key' => $key, 'language' => $language])->whereNull('organization_id')->first();
        $new = $row('account-deletion-completed', 'pl')->html_body;

        $migration->down();
        $old = $row('account-deletion-completed', 'pl')->html_body;
        $this->assertNotSame($new, $old);

        DB::table('email_templates')->where(['key' => 'account-deletion-completed', 'language' => 'en'])
            ->update(['html_body' => '<p>Edited by hand</p>']);
        $migration->up();

        $this->assertSame($new, $row('account-deletion-completed', 'pl')->html_body);
        $this->assertSame('<p>Edited by hand</p>', $row('account-deletion-completed', 'en')->html_body);
    }
}
