<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Validade dos créditos da carteira (Termos, cláusula 4: crédito de cancelamento válido 12 meses).
     * `remaining_cents` guarda o que ainda não foi gasto de cada crédito; os débitos gastam primeiro o crédito
     * que expira mais cedo. Os créditos de cancelamento que já existiam valem 12 meses a partir desta migração.
     */
    public function up(): void
    {
        Schema::table('client_wallet_transactions', function (Blueprint $table) {
            $table->integer('remaining_cents')->nullable()->after('amount_cents')
                ->comment('Só créditos: valor ainda por gastar');
            $table->timestamp('expires_at')->nullable()->after('remaining_cents')
                ->comment('Só créditos com validade (ex.: cancelamento a tempo)');
            $table->index(['client_id', 'remaining_cents']);
            $table->index('expires_at');
        });

        $months = (int) config('booking.wallet_credit_validity_months', 12);
        $expiresAt = now()->addMonths($months);
        $expiringType = 'credit_cancellation_in_policy';

        // Reconstrói o «por gastar» de cada crédito a partir do histórico (mais antigo primeiro).
        $clientIds = DB::table('client_wallet_transactions')->distinct()->pluck('client_id');
        foreach ($clientIds as $clientId) {
            $rows = DB::table('client_wallet_transactions')
                ->where('client_id', $clientId)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get(['id', 'amount_cents', 'type']);

            $open = [];
            foreach ($rows as $row) {
                $amount = (int) $row->amount_cents;
                if ($amount > 0) {
                    $open[(int) $row->id] = ['remaining' => $amount, 'type' => (string) $row->type];

                    continue;
                }
                $toConsume = -$amount;
                foreach ($open as $id => $credit) {
                    if ($toConsume <= 0) {
                        break;
                    }
                    $take = min($credit['remaining'], $toConsume);
                    $open[$id]['remaining'] -= $take;
                    $toConsume -= $take;
                }
            }

            foreach ($open as $id => $credit) {
                DB::table('client_wallet_transactions')->where('id', $id)->update([
                    'remaining_cents' => max(0, $credit['remaining']),
                    'expires_at' => $credit['type'] === $expiringType && $credit['remaining'] > 0 ? $expiresAt : null,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('client_wallet_transactions', function (Blueprint $table) {
            $table->dropIndex(['client_id', 'remaining_cents']);
            $table->dropIndex(['expires_at']);
            $table->dropColumn(['remaining_cents', 'expires_at']);
        });
    }
};
