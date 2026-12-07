<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-time purchase of a printed store QR code and a hanger sign.
 * Bought together with a subscription package or on its own later.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('store_qr_kit_orders')) {
            return;
        }

        Schema::create('store_qr_kit_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number', 40)->unique();
            $table->unsignedBigInteger('store_id')->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('BDT');
            // pending_payment -> paid -> printing -> shipped -> delivered | cancelled
            $table->string('status', 30)->default('pending_payment')->index();
            $table->string('payment_status', 20)->default('unpaid')->index();
            // 'package' when bought with a subscription, 'standalone' otherwise.
            $table->string('source', 20)->default('standalone');
            $table->unsignedBigInteger('online_payment_id')->nullable()->index();
            $table->string('contact_name')->nullable();
            $table->string('contact_phone', 30)->nullable();
            $table->text('delivery_address')->nullable();
            $table->text('note')->nullable();
            $table->text('admin_note')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_qr_kit_orders');
    }
};
