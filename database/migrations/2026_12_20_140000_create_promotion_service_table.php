<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which products a promotion covers ("W promocji" sections, offer phase 1).
     *
     * Marks products only - there is no price or discount here (a later phase).
     *
     * No `organization_id` on purpose: the tenant follows from `promotions.organization_id`.
     * The pivot cannot express "both sides belong to the same tenant" by itself, so the
     * guarantee is enforced above it: the Promotion form validates the ids through the
     * tenant-scoped Service model, and ServiceGridQuery requires BOTH
     * `promotions.organization_id` and `services.organization_id` to equal the block's tenant
     * (a row linking tenant A's promotion to tenant B's product therefore changes nothing).
     *
     * Both foreign keys cascade: restricting on `service_id` would make a product covered by a
     * promotion impossible to delete (the same trap `service_location_stocks` fell into), and
     * the link is not accounting data - orders still protect a product through
     * `order_items.service_id`.
     */
    public function up(): void
    {
        Schema::create('promotion_service', function (Blueprint $table) {
            $table->foreignId('promotion_id')
                ->constrained('promotions', 'id', 'promotion_service_promotion_id_foreign')
                ->cascadeOnDelete();
            $table->foreignId('service_id')
                ->constrained('services', 'id', 'promotion_service_service_id_foreign')
                ->cascadeOnDelete();

            $table->primary(['promotion_id', 'service_id'], 'promotion_service_primary');
            $table->index('service_id', 'promotion_service_service_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotion_service');
    }
};
