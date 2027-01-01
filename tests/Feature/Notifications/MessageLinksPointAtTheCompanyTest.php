<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\CancellationReason;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemExtensionRequest;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\AdminCreatedUserNotification;
use App\Notifications\AdminOrderCancelledNotification;
use App\Notifications\NewTenantRegisteredNotification;
use App\Notifications\OrderAcceptedOfflineNotification;
use App\Notifications\OrderCancelledNotification;
use App\Notifications\OrderConfirmedNotification;
use App\Notifications\OrderHandedOverNotification;
use App\Notifications\OrderPaidNotification;
use App\Notifications\OrderReturnedNotification;
use App\Notifications\PaymentReconciliationAlertNotification;
use App\Notifications\RentalExtensionApprovedNotification;
use App\Notifications\RentalExtensionRejectedNotification;
use App\Notifications\RentalExtensionRequestedNotification;
use App\Notifications\RentalReturnDueSoonNotification;
use App\Notifications\RentalReturnOverdueNotification;
use App\Notifications\TenantWelcomeNotification;
use App\Services\Email\EmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A queue worker has no request host, so `route()` and `url()` give APP_URL there: the platform's
 * domain on a shared stack. The sync queue of the test environment hides that, hence the messages are
 * built here directly, with no request, for both deployment models.
 */
class MessageLinksPointAtTheCompanyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: array<string, string|null>, 1: string}>
     */
    public static function stacks(): array
    {
        return [
            'shared' => [
                ['app.url' => 'https://platform.test', 'app.domain' => 'platform.test', 'app.tenant_slug' => null],
                'https://firma.platform.test',
            ],
            'dedicated' => [
                ['app.url' => 'https://firma.example.pl', 'app.domain' => 'firma.example.pl', 'app.tenant_slug' => 'firma'],
                'https://firma.example.pl',
            ],
        ];
    }

    /**
     * @param  array<string, string|null>  $config
     */
    #[DataProvider('stacks')]
    public function test_every_link_leads_to_the_companys_own_site(array $config, string $site): void
    {
        config($config);

        $company = Organization::factory()->equipmentRental()->create(['slug' => 'firma']);
        $user = User::factory()->create(['password_setup_token' => 'TOKEN', 'password_setup_expires_at' => now()->addDay()]);
        $order = Order::factory()->paid()->create(['organization_id' => $company->id, 'user_id' => $user->id]);
        $item = OrderItem::factory()->create(['order_id' => $order->id]);

        $extension = (new OrderItemExtensionRequest)->forceFill([
            'id' => 5,
            'order_id' => $order->id,
            'original_end_date' => now()->addDays(2),
            'requested_end_date' => now()->addDays(4),
            'additional_days' => 2,
            'additional_amount' => 100,
        ])->setRelation('order', $order)->setRelation('orderItem', $item);

        $orders = $site.'/moje-zamowienia';

        $expected = [
            [new OrderAcceptedOfflineNotification($order), 'orders_url', $orders],
            [new OrderAcceptedOfflineNotification($order, 'admin'), 'admin_url', $site.'/admin/orders'],
            [new OrderPaidNotification($order), 'orders_url', $orders],
            [new OrderPaidNotification($order, 'admin'), 'admin_url', $site.'/admin/orders'],
            [new OrderConfirmedNotification($order), 'orders_url', $orders],
            [new OrderCancelledNotification($order), 'orders_url', $orders],
            [new AdminOrderCancelledNotification($order, CancellationReason::Customer), 'admin_url', $site.'/admin/orders/'.$order->id],
            [new OrderHandedOverNotification($order), 'orders_url', $orders],
            [new OrderReturnedNotification($order), 'orders_url', $orders],
            [new RentalReturnDueSoonNotification($order, $item), 'orders_url', $orders],
            [new RentalReturnOverdueNotification($order, $item), 'orders_url', $orders],
            [new RentalExtensionApprovedNotification($extension), 'orders_url', $orders.'/'.$order->id],
            [new RentalExtensionRejectedNotification($extension), 'orders_url', $orders.'/'.$order->id],
            [new RentalExtensionRequestedNotification($extension), 'admin_url', $site.'/admin/extension-requests'],
            [new AdminCreatedUserNotification($user, $company), 'setup_url', $site.'/password/setup/TOKEN'],
            [new TenantWelcomeNotification($company), 'admin_url', $site.'/admin'],
            [new TenantWelcomeNotification($company), 'site_url', $site],
            [new NewTenantRegisteredNotification($company, $user), 'site_url', $site],
        ];

        foreach ($expected as [$notification, $variable, $url]) {
            $this->assertSame($url, $this->variablesOf($notification, $user)[$variable] ?? null, $notification::class);
        }

        $this->assertSame(
            $site.'/admin/orders/'.$order->id.'/edit',
            (new PaymentReconciliationAlertNotification($order, 'reconciled'))->toMail($user)->actionUrl
        );
    }

    /**
     * A new message that uses `route()` or `url()` works in tests and in the browser, and is wrong only on
     * a real queue. Build the address with TenantUrl, or pass it in from the request.
     */
    public function test_no_message_builds_a_link_from_the_request_host(): void
    {
        // Written to the platform's operator, about the platform's own panel.
        $platformOnly = ['OrganizationClosureRequestedNotification.php'];
        $offenders = [];

        foreach (glob(app_path('Notifications').'/{,*/}*.php', GLOB_BRACE) as $file) {
            $code = '';

            foreach (token_get_all((string) file_get_contents($file)) as $token) {
                $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
            }

            $code = (string) preg_replace('/\bTenantUrl::(route|url|admin)\(/', '', $code);
            $fromTheRequest = '/(?<!\w)(route|to_route|url|secure_url|asset|(?<!>)action)\(|(?<!\w)URL::|app\.url/';

            if (preg_match($fromTheRequest, $code) === 1 && ! in_array(basename($file), $platformOnly, true)) {
                $offenders[] = basename($file);
            }
        }

        $this->assertSame([], $offenders);
    }

    /**
     * @return array<string, mixed>
     */
    private function variablesOf(object $notification, User $user): array
    {
        $variables = [];

        $service = Mockery::mock(EmailService::class);
        $service->shouldReceive('sendFromTemplate')->once()->andReturnUsing(
            function (string $key, string $language, string $to, array $data) use (&$variables) {
                $variables = $data;

                return Mockery::mock(\App\Models\EmailSend::class);
            }
        );

        $notification->toEmailService($user, $service);

        return $variables;
    }
}
