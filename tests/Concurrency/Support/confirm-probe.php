<?php

declare(strict_types=1);

/*
| Confirms an order in its own process and keeps the transaction open until --hold-until (a unix
| timestamp), so ConfirmAtExpiryRaceTest can act on a second MySQL connection in the meantime.
| Kept apart from probe.php: nothing here is a cart action.
*/

$options = getopt('', ['order-id:', 'hold-until:', 'ready-file:', 'out-file:']);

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
        app(App\Services\Order\OrderService::class)->confirm(App\Models\Order::findOrFail((int) $options['order-id']));
        file_put_contents($options['ready-file'], 'holding');

        if ((float) $options['hold-until'] > microtime(true)) {
            time_sleep_until((float) $options['hold-until']);
        }
    });
} catch (Throwable $e) {
    $result = ['status' => 'error', 'class' => $e::class, 'message' => $e->getMessage()];
}

file_put_contents($options['out-file'], json_encode($result));

if ($result['status'] === 'error') {
    file_put_contents($options['ready-file'], 'failed');
}
