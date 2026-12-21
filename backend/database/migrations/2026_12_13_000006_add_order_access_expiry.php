<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('redemption_orders', function (Blueprint $table): void {
            $table->dateTime('access_token_expires_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('redemption_orders', function (Blueprint $table): void {
            $table->dropIndex(['access_token_expires_at']);
            $table->dropColumn('access_token_expires_at');
        });
    }
};
