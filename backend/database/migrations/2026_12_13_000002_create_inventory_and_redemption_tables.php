<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_balances', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedInteger('on_hand')->default(0);
            $table->unsignedInteger('reserved')->default(0);
            $table->timestamps();
            $table->unique(['store_id', 'product_id']);
        });

        Schema::create('inventory_ledger', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('event_key', 100)->unique();
            $table->unsignedBigInteger('store_id')->index();
            $table->unsignedBigInteger('product_id')->index();
            $table->string('event_type', 24);
            $table->bigInteger('delta_on_hand');
            $table->bigInteger('delta_reserved');
            $table->string('reference_type', 32);
            $table->unsignedBigInteger('reference_id');
            $table->unsignedBigInteger('staff_id')->nullable();
            $table->string('reason_code', 40)->nullable();
            $table->timestamps();
        });

        Schema::create('redemption_orders', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('order_no', 48)->unique();
            $table->string('idempotency_key', 80)->unique();
            $table->char('request_fingerprint', 64);
            $table->char('access_token_digest', 64);
            $table->unsignedBigInteger('voucher_id')->index();
            $table->unsignedBigInteger('product_id')->index();
            $table->unsignedBigInteger('fulfillment_store_id')->index();
            $table->unsignedBigInteger('pickup_store_id')->nullable()->index();
            $table->string('delivery_method', 16);
            $table->text('recipient_name');
            $table->text('recipient_phone');
            $table->text('shipping_address')->nullable();
            $table->string('status', 32)->default('pending_preparation')->index();
            $table->unsignedInteger('package_weight_grams')->nullable();
            $table->unsignedBigInteger('surcharge_due_cents')->default(0);
            $table->unsignedBigInteger('surcharge_paid_cents')->default(0);
            $table->char('pickup_code_digest', 64)->nullable();
            $table->unsignedSmallInteger('pickup_code_key_version')->nullable();
            $table->string('carrier_code', 32)->nullable();
            $table->string('tracking_number', 80)->nullable();
            $table->dateTime('prepared_at')->nullable();
            $table->dateTime('shipped_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();
            $table->index(['delivery_method', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('redemption_orders');
        Schema::dropIfExists('inventory_ledger');
        Schema::dropIfExists('inventory_balances');
    }
};
