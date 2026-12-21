<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menu entries become a TREE per location (offer phase 2, step 2.6).
     *
     *  - `parent_id`: the entry this one hangs under (NULL = top level). Depth (at most 2: an entry and its
     *    children) and "same organization, same location as the parent" are enforced by
     *    `App\Support\Cms\MenuTree`, which is the only writer; the FK only guarantees the parent exists.
     *    `cascadeOnDelete`: removing a parent removes its children - the service re-parents or deletes
     *    children explicitly before it ever removes a parent, so this only fires for a raw delete.
     *  - `sort` is renamed `position`: it is no longer a number on a scale shared with `pages.menu_order`,
     *    but the index among SIBLINGS (0, 1, 2 ...). Ties are broken by id.
     *  - `kind`: `link` or `heading` (a title without a link, e.g. a footer column header).
     *
     * The old index led with `sort` and `is_active`; the tree is read by (organization, location) and
     * ordered by (parent, position), so it is replaced.
     */
    public function up(): void
    {
        // The old index may only go once another index starts with `organization_id` again: MySQL refuses
        // to drop the index its foreign key on `organization_id` relies on (error 1553), SQLite does not care.
        Schema::table('menu_items', function (Blueprint $table) {
            $table->renameColumn('sort', 'position');
        });

        Schema::table('menu_items', function (Blueprint $table) {
            $table->string('kind', 16)->default('link');
            $table->unsignedBigInteger('parent_id')->nullable();

            $table->foreign('parent_id', 'menu_items_parent_id_foreign')
                ->references('id')->on('menu_items')
                ->cascadeOnDelete();
            $table->index(['organization_id', 'location', 'parent_id', 'position'], 'menu_items_tree_index');
        });

        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropIndex('menu_items_org_active_location_sort_index');
        });
    }

    public function down(): void
    {
        // Same constraint the other way round: the old index first, then the tree index goes.
        Schema::table('menu_items', function (Blueprint $table) {
            $table->index(['organization_id', 'is_active', 'location', 'position'], 'menu_items_org_active_location_sort_index');
        });

        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropForeign('menu_items_parent_id_foreign');
            $table->dropIndex('menu_items_tree_index');
        });

        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropColumn(['parent_id', 'kind']);
        });

        Schema::table('menu_items', function (Blueprint $table) {
            $table->renameColumn('position', 'sort');
        });
    }
};
