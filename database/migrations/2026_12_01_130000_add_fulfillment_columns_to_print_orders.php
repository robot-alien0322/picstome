<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Eugene fork print store: refunds, print files and client emails for order fulfillment.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('print_orders', function (Blueprint $table) {
            $table->string('stripe_refund_id')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('shipped_email_at')->nullable();
            $table->timestamp('status_checked_at')->nullable();
        });

        Schema::table('print_order_items', function (Blueprint $table) {
            $table->string('print_file_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('print_order_items', fn (Blueprint $table) => $table->dropColumn('print_file_path'));
        Schema::table('print_orders', fn (Blueprint $table) => $table->dropColumn(['stripe_refund_id', 'refunded_at', 'cancelled_at', 'shipped_email_at', 'status_checked_at']));
    }
};
