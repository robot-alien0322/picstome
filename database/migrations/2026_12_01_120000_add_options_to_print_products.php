<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Eugene fork print store: client-chosen options (e.g. frame color) and the real print area of a product
// (a matted frame shows a smaller window than the frame size).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('print_products', function (Blueprint $table) {
            $table->json('options')->nullable(); // {"color": ["black", "white", "natural"]}
            $table->json('print_area')->nullable(); // {"w": px, "h": px} from Prodigi, at 300 ppi
        });

        Schema::table('print_order_items', function (Blueprint $table) {
            $table->json('options')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('print_order_items', fn (Blueprint $table) => $table->dropColumn('options'));
        Schema::table('print_products', fn (Blueprint $table) => $table->dropColumn(['options', 'print_area']));
    }
};
