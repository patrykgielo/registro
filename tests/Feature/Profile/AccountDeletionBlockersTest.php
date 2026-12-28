<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Enums\TemplateKey;
use App\Models\Appointment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemExtensionRequest;
use App\Models\Organization;
use App\Models\Rental;
use App\Models\Service;
use App\Models\User;
use App\Models\VehicleType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AccountDeletionBlockersTest extends TestCase
{
    use CreatesDeletionFixtures, RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTenants();
        $this->customer = $this->createCustomer(['email' => 'klient@example.test']);
        $this->actingAs($this->customer);
    }

    private function service(Organization $organization): Service
    {
        return Service::factory()->itemRental()->create(['organization_id' => $organization->id]);
    }

    private function createRental(Organization $organization, string $status): Rental
    {
        return Rental::factory()->create([
            'organization_id' => $organization->id,
            'customer_id' => $this->customer->id,
            'service_id' => $this->service($organization)->id,
            'status' => $status,
        ]);
    }

    private function createAppointment(string $status, int $daysAhead): Appointment
    {
        $staff = User::factory()->create();
        $staff->assignRole(Role::firstOrCreate(['name' => 'staff', 'guard_name' => 'web']));

        return Appointment::factory()->create([
            'organization_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'staff_id' => $staff->id,
            'vehicle_type_id' => VehicleType::query()->value('id') ?? VehicleType::factory()->create()->id,
            'service_id' => Service::factory()->create(['organization_id' => $this->tenant->id])->id,
            'status' => $status,
            'appointment_date' => today()->addDays($daysAhead)->toDateString(),
        ]);
    }

    private function createExtensionRequest(Order $order): void
    {
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'service_id' => $this->service($this->tenant)->id,
        ]);

        OrderItemExtensionRequest::create([
            'organization_id' => $order->organization_id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'status' => 'pending',
            'original_end_date' => today()->addDay(),
            'requested_end_date' => today()->addDays(3),
            'additional_days' => 2,
        ]);
    }

    private function assertBlockedWith(array $labels): array
    {
        $deletion = $this->get($this->securityUrl())->assertOk()->viewData('deletion');

        $this->assertSame('blocked', $deletion['state']);
        $this->assertSame($labels, array_column($deletion['blockers'], 'label'));

        $this->requestDeletion()
            ->assertRedirect($this->securityUrl())
            ->assertSessionHas('error', __('account.deletion.blocked'));

        $this->assertNull($this->customer->fresh()->deletion_token);
        $this->assertCount(0, $this->sentTo('klient@example.test', TemplateKey::ACCOUNT_DELETION_REQUESTED));

        return $deletion['blockers'];
    }

    private function assertNotBlocked(): void
    {
        $this->assertSame('available', $this->get($this->securityUrl())->viewData('deletion')['state']);
        $this->requestDeletion()->assertSessionHas('success');
    }

    public static function openOrderStatuses(): array
    {
        return [['pending_payment'], ['paid'], ['confirmed'], ['in_progress']];
    }

    #[DataProvider('openOrderStatuses')]
    public function test_unfinished_order_blocks(string $status): void
    {
        $order = $this->createOrder($this->customer, ['status' => $status]);

        $blockers = $this->assertBlockedWith([__('account.deletion.blockers.order', ['number' => $order->order_number])]);

        $this->assertSame($this->host.'/moje-zamowienia/'.$order->getRouteKey(), $blockers[0]['url']);
    }

    public static function finishedOrders(): array
    {
        return [
            'completed' => [['status' => 'completed']],
            'refunded' => [['status' => 'refunded']],
            'cancelled, deposit never taken' => [['status' => 'cancelled', 'deposit_status' => 'pending']],
            'completed, deposit returned' => [['status' => 'completed', 'deposit_status' => 'returned']],
            'completed, deposit kept' => [['status' => 'completed', 'deposit_status' => 'forfeited']],
        ];
    }

    #[DataProvider('finishedOrders')]
    public function test_finished_order_does_not_block(array $attributes): void
    {
        $this->createOrder($this->customer, $attributes);

        $this->assertNotBlocked();
    }

    public function test_pending_extension_request_on_a_finished_order_does_not_block(): void
    {
        $this->createExtensionRequest($this->createOrder($this->customer));

        $this->assertNotBlocked();
    }

    public function test_collected_deposit_blocks_whatever_the_order_status(): void
    {
        $order = $this->createOrder($this->customer, ['status' => 'cancelled', 'deposit_status' => 'collected']);

        $this->assertBlockedWith([__('account.deletion.blockers.deposit', ['number' => $order->order_number])]);
    }

    public function test_pending_extension_request_is_named(): void
    {
        $order = $this->createOrder($this->customer, ['status' => 'in_progress']);
        $this->createExtensionRequest($order);

        $this->assertBlockedWith([
            __('account.deletion.blockers.order', ['number' => $order->order_number]),
            __('account.deletion.blockers.extension', ['number' => $order->order_number]),
        ]);
    }

    public static function openRentalStatuses(): array
    {
        return [['held'], ['pending'], ['confirmed'], ['active']];
    }

    #[DataProvider('openRentalStatuses')]
    public function test_rental_entered_by_staff_blocks(string $status): void
    {
        $rental = $this->createRental($this->tenant, $status);

        $blockers = $this->assertBlockedWith([__('account.deletion.blockers.rental', [
            'start' => $rental->start_date->format('d.m.Y'),
            'end' => $rental->end_date->format('d.m.Y'),
        ])]);

        $this->assertNull($blockers[0]['url']);
    }

    public function test_closed_rentals_do_not_block(): void
    {
        foreach (['returned', 'cancelled', 'expired'] as $status) {
            $this->createRental($this->tenant, $status);
        }

        $this->assertNotBlocked();
    }

    public function test_appointment_from_today_on_blocks(): void
    {
        $this->createAppointment('confirmed', 0);

        $this->assertBlockedWith([__('account.deletion.blockers.appointment', ['date' => today()->format('d.m.Y')])]);
    }

    public function test_past_or_closed_appointments_do_not_block(): void
    {
        $this->createAppointment('pending', -1);
        $this->createAppointment('confirmed', -30);
        $this->createAppointment('cancelled', 5);
        $this->createAppointment('completed', 5);

        $this->assertNotBlocked();
    }

    public function test_matters_in_another_company_are_described_without_details(): void
    {
        $this->createOrder($this->customer, ['organization_id' => $this->otherTenant->id, 'status' => 'paid', 'order_number' => 'OBCE-1']);
        $this->createOrder($this->customer, ['organization_id' => $this->otherTenant->id, 'deposit_status' => 'collected', 'order_number' => 'OBCE-2']);
        $this->createRental($this->otherTenant, 'active');

        $blockers = $this->assertBlockedWith([__('account.deletion.blockers.other_company')]);

        $this->assertNull($blockers[0]['url']);
        $this->assertStringNotContainsString('OBCE', $blockers[0]['label']);
        $this->assertStringNotContainsString($this->otherTenant->name, $blockers[0]['label']);
        $this->assertTrue($this->get($this->securityUrl())->viewData('deletion')['other_companies']);
    }

    public static function companyAccounts(): array
    {
        return [['role:super-admin'], ['role:admin'], ['role:staff'], ['owner']];
    }

    #[DataProvider('companyAccounts')]
    public function test_company_accounts_cannot_delete_themselves(string $kind): void
    {
        [$type, $value] = explode(':', $kind.':');

        match ($type) {
            'role' => $this->customer->assignRole(Role::firstOrCreate(['name' => $value, 'guard_name' => 'web'])),
            'owner' => $this->otherTenant->forceFill(['owner_id' => $this->customer->id])->save(),
        };

        $deletion = $this->get($this->securityUrl())->assertOk()->viewData('deletion');
        $this->assertSame('business', $deletion['state']);
        $this->assertSame([], $deletion['blockers']);

        $this->requestDeletion()
            ->assertRedirect($this->securityUrl())
            ->assertSessionHas('error', __('account.deletion.business'));

        $token = $this->customer->requestAccountDeletion();
        $this->confirmThroughLink($token)->assertSessionHas('error', __('account.deletion.business'));

        $this->assertStillExists($this->customer, 'klient@example.test');
        $this->assertCount(0, $this->sentTo('klient@example.test', TemplateKey::ACCOUNT_DELETION_REQUESTED));
    }

    public static function membershipLabels(): array
    {
        return [['customer'], ['staff'], ['admin'], ['owner']];
    }

    /** The label is display only: customers got `staff` from CreateUser, former employees keep it. */
    #[DataProvider('membershipLabels')]
    public function test_membership_label_alone_does_not_make_a_company_account(string $label): void
    {
        $this->customer->organizations()->attach($this->tenant->id, ['role' => $label]);

        $this->assertNotBlocked();
        $this->confirmThroughLink($this->mailedToken('klient@example.test'))
            ->assertSessionHas('success', __('account.deletion.deleted'));
    }
}
