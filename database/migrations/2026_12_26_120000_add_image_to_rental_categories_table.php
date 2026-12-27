<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_categories', function (Blueprint $table) {
            $table->string('image')->nullable()->after('icon');
            // null = not judged (no photo, or a format the detector cannot read).
            $table->boolean('image_is_cutout')->nullable()->after('image');
        });
    }

    public function down(): void
    {
        Schema::table('rental_categories', function (Blueprint $table) {
            $table->dropColumn(['image', 'image_is_cutout']);
        });
    }
};
