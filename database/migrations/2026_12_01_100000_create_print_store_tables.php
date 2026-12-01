<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Eugene fork: print store (Prodigi). Catalog of lab products, per-team price sheets, per-gallery sheet.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_products', function (Blueprint $table) {
            $table->id();
            $table->string('sku')->unique();
            $table->string('category'); // print | fine_art | canvas | metal
            $table->string('name');
            $table->decimal('width_in', 5, 2);
            $table->decimal('height_in', 5, 2);
            $table->json('attributes')->nullable(); // fixed Prodigi attributes, e.g. {"finish":"lustre"}
            $table->unsignedInteger('item_cost_cents')->nullable();
            $table->unsignedInteger('ship_budget_cents')->nullable(); // one item alone, to the US
            $table->unsignedInteger('ship_standard_cents')->nullable();
            $table->timestamp('costs_synced_at')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('print_price_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('mode')->default('cost_plus'); // cost_plus | fixed
            $table->unsignedInteger('markup_percent')->default(100);
            $table->unsignedInteger('markup_cents')->default(0);
            $table->string('rounding')->default('dollar'); // dollar | cents
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('print_price_sheet_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('print_price_sheet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('print_product_id')->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('price_cents')->nullable(); // fixed price, or an override in cost-plus mode
            $table->timestamps();
            $table->unique(['print_price_sheet_id', 'print_product_id']);
        });

        Schema::table('galleries', function (Blueprint $table) {
            $table->boolean('prints_enabled')->default(false);
            $table->foreignId('print_price_sheet_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('galleries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('print_price_sheet_id');
            $table->dropColumn('prints_enabled');
        });
        Schema::dropIfExists('print_price_sheet_items');
        Schema::dropIfExists('print_price_sheets');
        Schema::dropIfExists('print_products');
    }
};
