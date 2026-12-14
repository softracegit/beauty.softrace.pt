<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Limite de tentativas das tarefas em segundo plano: criar a marcação de um pagamento sem passo final
     * (booking:finalize-paid-without-appointment) e obter a comissão do Stripe (booking:sync-stripe-fees).
     * Ao fim das tentativas deixam de repetir e o pagamento fica «requer atenção» no relatório Pagamentos Booking.
     */
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->unsignedSmallInteger('finalize_attempts')->default(0);
            $table->dateTime('finalize_failed_at')->nullable();
            $table->string('finalize_error', 255)->nullable();
            $table->dateTime('finalize_resolved_at')->nullable();
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedSmallInteger('stripe_fee_attempts')->default(0);
            $table->dateTime('stripe_fee_failed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['finalize_attempts', 'finalize_failed_at', 'finalize_error', 'finalize_resolved_at']);
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['stripe_fee_attempts', 'stripe_fee_failed_at']);
        });
    }
};
