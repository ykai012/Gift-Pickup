<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stores', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->string('province', 40)->nullable();
            $table->string('city', 40)->nullable();
            $table->string('district', 40)->nullable();
            $table->string('address', 300)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('opening_hours', 120)->nullable();
            $table->string('status', 16)->default('active')->index();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('sku', 48)->unique();
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('price_cents');
            $table->unsignedSmallInteger('validity_days')->nullable();
            $table->boolean('supports_pickup')->default(true);
            $table->boolean('supports_shipping')->default(true);
            $table->string('status', 16)->default('active')->index();
            $table->timestamps();
        });

        Schema::create('sales', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('sale_no', 40)->unique();
            $table->unsignedBigInteger('store_id')->index();
            $table->unsignedBigInteger('staff_id')->nullable()->index();
            $table->string('status', 24)->default('pending_payment')->index();
            $table->string('payment_method', 24)->nullable();
            $table->unsignedBigInteger('discount_cents')->default(0);
            $table->unsignedBigInteger('paid_amount_cents')->default(0);
            $table->string('receipt_no', 80)->nullable()->index();
            $table->dateTime('paid_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sale_items', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sale_id')->index();
            $table->unsignedBigInteger('product_id')->index();
            $table->string('product_name_snapshot', 160);
            $table->unsignedBigInteger('unit_price_cents');
            $table->unsignedInteger('quantity');
            $table->longText('entitlement_snapshot');
            $table->timestamps();
        });

        Schema::create('voucher_print_batches', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('batch_no', 40)->unique();
            $table->unsignedBigInteger('sale_id')->index();
            $table->unsignedBigInteger('staff_id')->nullable()->index();
            $table->string('device_id', 80);
            $table->string('idempotency_key', 80)->unique();
            $table->string('status', 24)->default('ready')->index();
            $table->unsignedInteger('voucher_count');
            $table->dateTime('printed_at')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voucher_print_batches');
        Schema::dropIfExists('sale_items');
        Schema::dropIfExists('sales');
        Schema::dropIfExists('products');
        Schema::dropIfExists('stores');
    }
};
