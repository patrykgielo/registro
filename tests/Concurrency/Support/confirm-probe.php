<?php

declare(strict_types=1);

/*
| Confirms an order (or does another --action) in its own process and keeps the transaction open
| until --hold-until (a unix timestamp) or for --hold-for seconds, so ConfirmAtExpiryRaceTest and
| OrderCancelRaceTest can act on a second MySQL connection in the meantime.
| Kept apart from probe.php: nothing here is a cart action.
*/

$options = getopt('', ['action:', 'order-id:', 'hold-until:', 'hold-for:', 'ready-file:', 'out-file:']);

// Same guard as probe.php: never the dev database.
if (getenv('DB_CONNECTION') !== 'mysql'
    || in_array((string) getenv('DB_HOST'), ['mysql', 'registro-mysql', '127.0.0.1', 'localhost', ''], true)
    || in_array((string) getenv('DB_DATABASE'), ['registro', ''], true)) {
    fwrite(STDERR, "confirm-probe.php: refusing to run outside the throwaway concurrency container.\n");
    exit(3);
}

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$result = ['status' => 'ok'];

file_put_contents($options['ready-file'], 'starting');

try {
    Illuminate\Support\Facades\DB::transaction(function () use ($options): void {
        $orders = app(App\Services\Order\OrderService::class);
        $order = App\Models\Order::findOrFail((int) $options['order-id']);

        match ($options['action'] ?? 'confirm') {
            'confirm' => $orders->confirm($order),
            'pay' => $orders->recordOfflinePayment($order, (float) $order->total_amount, 'cash', null, $order->user_id),
            'cancel' => $orders->cancel($order->cancelledBecause(App\Enums\CancellationReason::Customer), 'race'),
            'approve-extension' => app(App\Services\RentalExtensionService::class)->approve($order->extensionRequests()->sole(), $order->user),
            // The two locks of RentalExtensionService::approve(), with a pause between them.
            'extension-locks' => (function () use ($order, $options): void {
                $order->extensionRequests()->lockForUpdate()->sole();
                file_put_contents($options['ready-file'], 'holding');
                sleep((int) $options['hold-for']);
                App\Models\Order::whereKey($order->id)->lockForUpdate()->sole();
            })(),
        };
        file_put_contents($options['ready-file'], 'holding');

        if ((float) $options['hold-until'] > microtime(true)) {
            time_sleep_until((float) $options['hold-until']);
        }

        sleep((int) ($options['hold-for'] ?? 0));
    });
} catch (Throwable $e) {
    $result = ['status' => 'error', 'class' => $e::class, 'message' => $e->getMessage()];
}

file_put_contents($options['out-file'], json_encode($result));

if ($result['status'] === 'error') {
    file_put_contents($options['ready-file'], 'failed');
}
