<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Is the featured image a product on a white background? Computed when the image changes
 * (`products:detect-cutouts` fills existing rows). NULL = unknown.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->boolean('featured_image_is_cutout')->nullable()->after('featured_image');
        });
    }

    public function down(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->dropColumn('featured_image_is_cutout');
        });
    }
};
