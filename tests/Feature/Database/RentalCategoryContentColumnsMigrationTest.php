<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The additive migration of offer phase 4A runs down and up again. */
class RentalCategoryContentColumnsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const COLUMNS = ['body', 'meta_title', 'meta_description'];

    public function test_down_removes_the_columns_and_up_adds_them_back(): void
    {
        $migration = require database_path('migrations/2026_12_26_100000_add_content_and_seo_fields_to_rental_categories_table.php');

        try {
            $migration->down();

            foreach (self::COLUMNS as $column) {
                $this->assertFalse(Schema::hasColumn('rental_categories', $column), $column);
            }
        } finally {
            // Also on failure: on MySQL the DDL is committed and would break the tests that follow.
            if (! Schema::hasColumn('rental_categories', 'body')) {
                $migration->up();
            }
        }

        foreach (self::COLUMNS as $column) {
            $this->assertTrue(Schema::hasColumn('rental_categories', $column), $column);
        }
    }
}
