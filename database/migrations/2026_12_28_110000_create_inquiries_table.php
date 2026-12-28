<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inquiries', function (Blueprint $table) {
            $table->id();

            // Not a legal record: it goes with the organization.
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();

            // Deleting a product, branch, customer or staff member must not delete the question.
            $table->foreignId('service_id')->nullable()->constrained()->nullOnDelete();
            $table->string('service_name')->nullable();
            $table->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->string('name', 100);
            $table->string('email');
            $table->string('phone', 20)->nullable();
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            $table->text('message')->nullable();
            $table->string('source_path')->nullable();

            $table->string('status', 20)->default('new');
            $table->text('internal_note')->nullable();
            $table->timestamp('first_status_change_at')->nullable();
            $table->foreignId('first_status_changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            // Panel list and navigation badge.
            $table->index(['organization_id', 'status', 'created_at'], 'inquiries_org_status_created_index');
            // Retention.
            $table->index(['organization_id', 'status', 'closed_at'], 'inquiries_org_status_closed_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inquiries');
    }
};
