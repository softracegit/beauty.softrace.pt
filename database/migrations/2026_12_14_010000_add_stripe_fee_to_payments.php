<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Comissão do Stripe e valor líquido de cada pagamento do booking (preenchidos pelo comando booking:sync-stripe-fees). */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->decimal('stripe_fee', 10, 2)->nullable();
            $table->decimal('stripe_net', 10, 2)->nullable();
            $table->dateTime('stripe_fee_synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['stripe_fee', 'stripe_net', 'stripe_fee_synced_at']);
        });
    }
};
