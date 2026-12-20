<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Covering indexes for the "najczęściej zamawiane" sort of the automatic product grid, which runs
     * on the PUBLIC site on every page view of a block that uses it (no result cache):
     *
     *   orders       WHERE organization_id = ? AND status IN (...) AND created_at >= ?   -> JOIN order_items
     *   appointments WHERE organization_id = ? AND status IN (...) AND created_at >= ?   -> GROUP BY service_id
     *
     * `orders` only had (organization_id, status) and (organization_id, status, paid_at);
     * `appointments` only (organization_id, status, appointment_date) - neither covers the `created_at`
     * window. `order_items(service_id)` and `order_items(order_id)` already exist. Additive and
     * reversible; no data is touched.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['organization_id', 'status', 'created_at'], 'orders_org_status_created_at_index');
        });

        Schema::table('appointments', function (Blueprint $table) {
            $table->index(['organization_id', 'status', 'created_at'], 'appointments_org_status_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex('appointments_org_status_created_at_index');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_org_status_created_at_index');
        });
    }
};
