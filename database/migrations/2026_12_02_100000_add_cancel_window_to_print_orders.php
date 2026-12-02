<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Eugene fork print store: the client's add-or-cancel window before an order goes to the lab.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('print_orders', function (Blueprint $table) {
            $table->timestamp('cancel_until')->nullable();      // client can add prints or cancel until then
            $table->timestamp('funds_available_at')->nullable(); // when Stripe releases the payment to the bank
            $table->timestamp('held_at')->nullable();            // photographer paused the automatic send
            $table->foreignId('parent_id')->nullable()->constrained('print_orders')->nullOnDelete(); // an add-on to this order
        });
    }

    public function down(): void
    {
        Schema::table('print_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn(['cancel_until', 'funds_available_at', 'held_at']);
        });
    }
};
