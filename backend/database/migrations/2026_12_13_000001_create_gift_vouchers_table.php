<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gift_vouchers', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('public_code', 32)->unique();
            $table->char('code_digest', 64)->unique();
            $table->unsignedSmallInteger('hmac_key_version')->default(1);
            $table->unsignedBigInteger('sale_id')->nullable()->index();
            $table->unsignedBigInteger('print_batch_id')->nullable()->index();
            $table->unsignedBigInteger('product_id')->index();
            $table->string('status', 24)->default('printing')->index();
            $table->longText('entitlement_snapshot');
            $table->dateTime('expires_at')->nullable()->index();
            $table->dateTime('activated_at')->nullable();
            $table->dateTime('redeemed_at')->nullable();
            $table->unsignedBigInteger('replacement_for_id')->nullable()->index();
            $table->unsignedBigInteger('current_redemption_order_id')->nullable()->index();
            $table->timestamps();

            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gift_vouchers');
    }
};
