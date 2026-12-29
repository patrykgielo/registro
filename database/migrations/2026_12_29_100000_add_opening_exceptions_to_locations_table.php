<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('locations', function (Blueprint $table) {
            // Rows {date: 'Y-m-d', hours: string|null}; empty hours = closed that day.
            $table->json('opening_exceptions')->nullable()->after('opening_hours');
        });
    }

    public function down(): void
    {
        Schema::table('locations', function (Blueprint $table) {
            $table->dropColumn('opening_exceptions');
        });
    }
};
