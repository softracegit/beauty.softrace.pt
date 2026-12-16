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

    /** Nome de cada tipo de movimento, como aparece à equipa. */
    public static function typeLabel(string $type): string
    {
        return match ($type) {
            ClientWalletTransaction::TYPE_CREDIT_CANCELLATION_IN_POLICY => 'Cancelamento dentro do prazo',
            ClientWalletTransaction::TYPE_DEBIT_BOOKING_CHECKOUT => 'Usado no booking',
            ClientWalletTransaction::TYPE_DEBIT_POS_CHECKOUT => 'Usado na loja',
            ClientWalletTransaction::TYPE_CREDIT_MANUAL_TOPUP => 'Carregamento',
            ClientWalletTransaction::TYPE_CREDIT_CASHBACK => 'Cashback',
            ClientWalletTransaction::TYPE_CREDIT_ADMIN_ADJUSTMENT => 'Ajuste (acrescentado)',
            ClientWalletTransaction::TYPE_DEBIT_ADMIN_ADJUSTMENT => 'Ajuste (retirado)',
            ClientWalletTransaction::TYPE_DEBIT_CREDIT_EXPIRED => 'Expirou',
            ClientWalletTransaction::TYPE_DEBIT_REFUND => 'Reembolsado em €',
            ClientWalletTransaction::TYPE_CREDIT_PAYMENT_REVERSED => 'Devolvido (pagamento anulado)',
            default => 'Movimento',
        };
    }

    /**
     * Ficha da cliente → cartão «Créditos»: saldo, totais, último movimento e todos os movimentos
     * (com a marcação que deu origem a cada um, quando existe).
     *
     * @return array{saldo_cents: int, recebido_cents: int, usado_cents: int, reembolsado_cents: int, expirado_cents: int, proxima_expiracao: ?\Carbon\Carbon, ultimo: ?object, movimentos: Collection<int, object>}
     */
    public function forClient(Client $client): array
    {
        $usedTypes = [
            ClientWalletTransaction::TYPE_DEBIT_BOOKING_CHECKOUT,
            ClientWalletTransaction::TYPE_DEBIT_POS_CHECKOUT,
        ];
        $transactions = ClientWalletTransaction::query()
            ->where('client_id', $client->id)
            ->with(['calendarEvent:id,start_at,store_id,status', 'calendarEvent.eventServiceItems.service:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $movimentos = $transactions->map(function (ClientWalletTransaction $t) {
            $event = $t->calendarEvent;
            $label = self::typeLabel((string) $t->type);
            if ($t->type === ClientWalletTransaction::TYPE_DEBIT_REFUND && filled($t->description)) {
                $label = (string) $t->description;
            }

            return (object) [
                'id' => $t->id,
                'data' => $t->created_at,
                'label' => $label,
                'nota' => is_array($t->metadata) ? ($t->metadata['note'] ?? null) : null,
                'valor_cents' => (int) $t->amount_cents,
                'saldo_cents' => (int) $t->balance_after_cents,
                'event' => $event,
                'servicos' => $event ? $event->eventServiceItems->map(fn ($i) => $i->service?->name)->filter()->unique()->implode(', ') : '',
                'agenda_url' => $event ? route('agenda.index').'?event='.$event->id.'&date='.$event->start_at?->format('Y-m-d') : null,
            ];
        })->values();

        $sum = fn (callable $filter) => (int) $transactions->filter($filter)->sum('amount_cents');
        $proxima = $transactions
            ->filter(fn ($t) => (int) $t->remaining_cents > 0 && $t->expires_at !== null)
            ->min('expires_at');

        return [
            'saldo_cents' => max(0, (int) $client->wallet_balance_cents),
            // Um pagamento anulado devolve créditos que já tinham sido usados: conta como «não usado», não como recebido.
            'recebido_cents' => $sum(fn ($t) => (int) $t->amount_cents > 0 && $t->type !== ClientWalletTransaction::TYPE_CREDIT_PAYMENT_REVERSED),
            'usado_cents' => -$sum(fn ($t) => (int) $t->amount_cents < 0 && in_array($t->type, $usedTypes, true))
                - $sum(fn ($t) => $t->type === ClientWalletTransaction::TYPE_CREDIT_PAYMENT_REVERSED),
            'reembolsado_cents' => -$sum(fn ($t) => $t->type === ClientWalletTransaction::TYPE_DEBIT_REFUND),
            'expirado_cents' => -$sum(fn ($t) => $t->type === ClientWalletTransaction::TYPE_DEBIT_CREDIT_EXPIRED),
            'proxima_expiracao' => $proxima ? \Carbon\Carbon::parse($proxima) : null,
            'ultimo' => $movimentos->first(),
            'movimentos' => $movimentos,
        ];
    }
}
