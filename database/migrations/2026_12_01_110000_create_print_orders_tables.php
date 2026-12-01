<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Eugene fork: print store orders. One order per Stripe checkout; one Prodigi order per approved order.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_orders', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('gallery_id')->nullable()->constrained()->nullOnDelete();
            // pending_payment -> paid -> (approved ->) submitted -> shipped | cancelled | failed
            $table->string('status')->default('pending_payment')->index();
            $table->string('customer_name')->nullable();
            $table->string('customer_email')->nullable();
            $table->string('customer_phone')->nullable();
            $table->json('shipping_address')->nullable();
            $table->string('shipping_method')->default('Budget');
            $table->unsignedInteger('items_cents');
            $table->unsignedInteger('shipping_cents');
            $table->unsignedInteger('total_cents');
            $table->unsignedInteger('lab_cost_cents')->nullable(); // Prodigi quote (items + shipping) at checkout
            $table->string('stripe_session_id')->nullable()->index();
            $table->string('stripe_payment_intent')->nullable();
            $table->string('prodigi_order_id')->nullable()->index();
            $table->string('prodigi_status')->nullable();
            $table->json('tracking')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('print_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('print_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('photo_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('print_product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sku');
            $table->json('attributes')->nullable();
            $table->string('description');
            $table->unsignedInteger('copies');
            $table->unsignedInteger('unit_price_cents');
            $table->json('crop'); // {x, y, w, h} as fractions of the photo
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_order_items');
        Schema::dropIfExists('print_orders');
    }
};
