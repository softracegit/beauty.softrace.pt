<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * «Anular pagamento» (Agenda, só admin): a venda anulada deixa de contar como «já pago»
     * (ao contrário de «anular só a fatura», em que o dinheiro foi recebido e só falta o documento).
     * Pagamentos Stripe da Agenda reembolsados.
     */
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dateTime('payment_reversed_at')->nullable()->after('cancellation_reason');
        });
        Schema::table('agenda_stripe_payments', function (Blueprint $table) {
            $table->dateTime('refunded_at')->nullable()->after('stripe_fee_failed_at');
            $table->decimal('refunded_amount', 10, 2)->nullable()->after('refunded_at');
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn('payment_reversed_at');
        });
        Schema::table('agenda_stripe_payments', function (Blueprint $table) {
            $table->dropColumn(['refunded_at', 'refunded_amount']);
        });
    }
};
