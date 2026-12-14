<?php

namespace App\Services\Dashboard;

use App\Models\Client;
use App\Models\ClientWalletTransaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard de clientes → «Créditos dos clientes»: quem tem créditos e quem já teve, com o resumo dos movimentos.
 * Os créditos são da cliente na organização (não dependem da loja nem do período do dashboard).
 */
class ClientesCreditosService
{
    /** Linhas de «Já tiveram» (as mais recentes); «Com créditos» mostra todas. */
    public const TIVERAM_LIMIT = 100;

    /**
     * @return array{
     *     com: Collection<int, object>,
     *     tiveram: Collection<int, object>,
     *     tiveram_total: int,
     *     totais: array{saldo_cents: int, clientes_com: int, reembolsado_cents: int}
     * }
     */
    public function build(int $organizationId): array
    {
        $clientIds = Client::query()->forOrganization($organizationId)->select('id');

        $usedTypes = [
            ClientWalletTransaction::TYPE_DEBIT_BOOKING_CHECKOUT,
            ClientWalletTransaction::TYPE_DEBIT_POS_CHECKOUT,
        ];
        $in = fn (array $types) => "'".implode("','", $types)."'";

        $stats = ClientWalletTransaction::query()
            ->whereIn('client_id', $clientIds)
            ->groupBy('client_id')
            ->get([
                'client_id',
                DB::raw('SUM(CASE WHEN amount_cents > 0 THEN amount_cents ELSE 0 END) AS recebido_cents'),
                DB::raw('-SUM(CASE WHEN amount_cents < 0 AND type IN ('.$in($usedTypes).') THEN amount_cents ELSE 0 END) AS usado_cents'),
                DB::raw("-SUM(CASE WHEN type = '".ClientWalletTransaction::TYPE_DEBIT_CREDIT_EXPIRED."' THEN amount_cents ELSE 0 END) AS expirado_cents"),
                DB::raw("-SUM(CASE WHEN type = '".ClientWalletTransaction::TYPE_DEBIT_REFUND."' THEN amount_cents ELSE 0 END) AS reembolsado_cents"),
                DB::raw('MAX(created_at) AS ultimo_movimento'),
                DB::raw('MIN(CASE WHEN remaining_cents > 0 AND expires_at IS NOT NULL THEN expires_at END) AS proxima_expiracao'),
            ])
            ->keyBy('client_id');

        if ($stats->isEmpty()) {
            return [
                'com' => collect(),
                'tiveram' => collect(),
                'tiveram_total' => 0,
                'totais' => ['saldo_cents' => 0, 'clientes_com' => 0, 'reembolsado_cents' => 0],
            ];
        }

        $clients = Client::query()
            ->whereIn('id', $stats->keys())
            ->get(['id', 'name', 'phone', 'email', 'wallet_balance_cents'])
            ->keyBy('id');

        $rows = $stats->map(function ($s) use ($clients) {
            $client = $clients->get((int) $s->client_id);
            if (! $client) {
                return null;
            }

            return (object) [
                'client' => $client,
                'saldo_cents' => max(0, (int) $client->wallet_balance_cents),
                'recebido_cents' => (int) $s->recebido_cents,
                'usado_cents' => (int) $s->usado_cents,
                'expirado_cents' => (int) $s->expirado_cents,
                'reembolsado_cents' => (int) $s->reembolsado_cents,
                'ultimo_movimento' => $s->ultimo_movimento ? \Carbon\Carbon::parse($s->ultimo_movimento) : null,
                'proxima_expiracao' => $s->proxima_expiracao ? \Carbon\Carbon::parse($s->proxima_expiracao) : null,
            ];
        })->filter()->values();

        $com = $rows->filter(fn ($r) => $r->saldo_cents > 0)
            ->sortBy([['saldo_cents', 'desc'], [fn ($a, $b) => strcasecmp((string) $a->client->name, (string) $b->client->name)]])
            ->values();
        $tiveramAll = $rows->filter(fn ($r) => $r->saldo_cents <= 0 && $r->recebido_cents > 0)
            ->sortByDesc(fn ($r) => $r->ultimo_movimento?->getTimestamp() ?? 0)
            ->values();

        return [
            'com' => $com,
            'tiveram' => $tiveramAll->take(self::TIVERAM_LIMIT)->values(),
            'tiveram_total' => $tiveramAll->count(),
            'totais' => [
                'saldo_cents' => (int) $com->sum('saldo_cents'),
                'clientes_com' => $com->count(),
                'reembolsado_cents' => (int) $rows->sum('reembolsado_cents'),
            ],
        ];
    }
}
