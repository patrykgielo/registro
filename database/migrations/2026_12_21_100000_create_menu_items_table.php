<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menu entries that are not CMS pages (offer phase 2, step 2.2): the catalogue, a category, a product,
     * an external address. Pages flagged `show_in_menu` keep working exactly as before and are merged with
     * these by `NavigationService`; nothing is migrated.
     *
     * `url` + `url_ref` are the same pair a CMS block stores (`App\Support\Cms\LinkRef`): the pointer
     * `{type, id}` is resolved at render time, `url` is the address for a hand-typed link and the cache
     * for a pointer. There is no foreign key to the target (it is polymorphic): a deleted target shows
     * up as an unreachable entry in the panel, it does not block anything.
     *
     * `sort` shares the scale of `pages.menu_order` (lower = higher in the menu) - the two sources are
     * merged on that one number. `organization_id` cascades like the CMS content tables: a menu entry is
     * not a legal record. No uniqueness: two entries may share a label.
     */
    public function up(): void
    {
        Schema::create('menu_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'menu_items_organization_id_foreign')
                ->cascadeOnDelete();
            $table->string('location', 16)->default('header');
            $table->string('label', 100);
            $table->string('url', 2048)->nullable();
            $table->json('url_ref')->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['organization_id', 'is_active', 'location', 'sort'], 'menu_items_org_active_location_sort_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_items');
    }
};
