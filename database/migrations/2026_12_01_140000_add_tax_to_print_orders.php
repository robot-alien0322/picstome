<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Eugene fork print store: sales tax collected by Stripe Tax at checkout (total_cents includes it).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('print_orders', function (Blueprint $table) {
            $table->unsignedInteger('tax_cents')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('print_orders', fn (Blueprint $table) => $table->dropColumn('tax_cents'));
    }
};
