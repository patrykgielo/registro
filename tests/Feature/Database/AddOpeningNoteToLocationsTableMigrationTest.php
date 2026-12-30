<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The additive migration of the hours note runs down and up again. */
class AddOpeningNoteToLocationsTableMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_down_removes_the_column_and_up_adds_it_back(): void
    {
        $migration = require database_path('migrations/2026_12_29_110000_add_opening_note_to_locations_table.php');

        try {
            $migration->down();

            $this->assertFalse(Schema::hasColumn('locations', 'opening_note'));
        } finally {
            // Also on failure: on MySQL the DDL is committed and would break the tests that follow.
            if (! Schema::hasColumn('locations', 'opening_note')) {
                $migration->up();
            }
        }

        $this->assertTrue(Schema::hasColumn('locations', 'opening_note'));
    }
}
