<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pagamentos Stripe feitos na Agenda (pré-pagamentos da receção por MB WAY ou cartão guardado e pagamentos
     * MB WAY na caixa), para o relatório Pagamentos Stripe e para obter a comissão do Stripe.
     */
    public function up(): void
    {
        Schema::create('agenda_stripe_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('calendar_event_id')->nullable()->constrained('calendar_events')->nullOnDelete();
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained('sales')->nullOnDelete();
            $table->foreignId('staff_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('stripe_payment_intent_id')->unique();
            $table->string('kind', 16); // reserva | caixa
            $table->string('method', 16); // card | mb_way
            $table->decimal('amount', 10, 2); // cobrado no Stripe
            $table->decimal('wallet_amount', 10, 2)->default(0); // créditos usados no mesmo pré-pagamento
            $table->decimal('total', 10, 2)->nullable(); // total da marcação (pré-pagamento) ou da venda (caixa)
            $table->dateTime('paid_at')->index();
            $table->decimal('stripe_fee', 10, 2)->nullable();
            $table->decimal('stripe_net', 10, 2)->nullable();
            $table->dateTime('stripe_fee_synced_at')->nullable();
            $table->unsignedSmallInteger('stripe_fee_attempts')->default(0);
            $table->dateTime('stripe_fee_failed_at')->nullable();
            $table->timestamps();

            $table->index(['store_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agenda_stripe_payments');
    }
};
