<?php

namespace App\Services\Dashboard;

use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Services\FinancialDashboardService;
use App\Support\MarcacaoMoneyBatch;
use App\Support\PaymentMethodCatalog;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard → Financeiro: tudo o que tem a ver com vendas, num período.
 *
 * Regras (iguais ao Resumo e ao relatório de vendas):
 * - Faturado = vendas pagas de marcações concluídas + pré-pagamentos das marcações ainda não concluídas,
 *   pela DATA DA MARCAÇÃO (no gráfico: verde = concluídas, azul = pré-pagamentos, amarelo = por faturar).
 * - Previsto = valor das marcações ativas do período (serviços, extras e taxas),
 *   sem canceladas, anuladas nem faltas; "por faturar" = o que falta pagar delas.
 * - Variações: num período a decorrer, compara até ao mesmo ponto do período anterior.
 */
final class FinanceiroDashboardService
{
    public function __construct(
        private readonly MarcacoesDashboardService $periods,
        private readonly FinancialDashboardService $financial,
    ) {}

    /**
     * @param  list<int>  $storeIds
     * @return array<string, mixed>
     */
    public function build(array $storeIds, array $period, string $grouping, Carbon $now): array
    {
        $rows = $this->salesRows($storeIds, $period['start'], $period['end'], $now);
        $prevRows = $this->salesRows($storeIds, $period['prev_start'], $period['prev_end'], $now);
        $pipeline = $this->pipeline($storeIds, $period['start'], $period['end'], $now);

        $cmp = $this->periods->comparisonWindow($period, $now);
        $variation = null;
        if ($cmp !== null) {
            $cur = (float) $rows->filter(fn ($r) => $r->start->lt($cmp['current_end']))->sum('total');
            $prev = (float) $prevRows->filter(fn ($r) => $r->start->lt($cmp['prev_end']))->sum('total');
            $variation = $prev > 0 ? round(($cur - $prev) / $prev * 100, 1) : null;
        }

        $prePagamento = round((float) $pipeline['events']->sum('pre_pagamento'), 2);
        $faturado = round((float) $rows->sum('total') + $prePagamento, 2);
        // Os créditos usados no booking contam no valor, mas não são faturas.
        $numFaturas = $rows->filter(fn ($r) => empty($r->is_credit))->count();

        return [
            'resumo' => $this->summaryStrip($storeIds, $now),
            'kpis' => [
                'faturado' => $faturado,
                'pre_pagamento' => $prePagamento,
                'previsto' => $pipeline['previsto'],
                'por_faturar' => $pipeline['por_faturar'],
                'num_faturas' => $numFaturas,
                // Ticket médio só das marcações concluídas (as faturas de pré-pagamento são parciais).
                'ticket_medio' => $numFaturas > 0 ? round((float) $rows->sum('total') / $numFaturas, 2) : null,
                'clientes' => $rows->pluck('client_id')->filter()->unique()->count(),
                'descontos' => round((float) $rows->sum('desconto'), 2),
            ],
            'variacao' => $variation,
            'comparacao' => $cmp === null ? null : $period['prev_label'].($cmp['to_date'] ? ' (até ao mesmo ponto)' : ''),
            'series' => $this->series($rows, $prevRows, $pipeline['events'], $period, $grouping),
            'metodos' => $this->paymentMethods($rows, $storeIds),
            'servicos' => $this->services($storeIds, $period['start'], $period['end']),
            'categorias' => $this->categories($storeIds, $period['start'], $period['end']),
            'clientes_top' => $this->topClients($rows),
            'pendentes' => $pipeline['pendentes'],
        ];
    }

    /**
     * Vendas pagas de marcações concluídas no intervalo (data da marcação, no fuso da loja).
     *
     * @param  list<int>  $storeIds
     * @return Collection<int, object>
     */
    private function salesRows(array $storeIds, Carbon $start, Carbon $end, Carbon $now): Collection
    {
        if ($storeIds === []) {
            return collect();
        }
        $tz = $now->getTimezone()->getName();

        // Em dois passos (marcações concluídas → as suas vendas pagas): um join direto escolhe
        // um plano muito lento quando sales.calendar_event_id não tem índice (ex.: SQLite).
        $events = DB::table('calendar_events')
            ->whereIn('store_id', $storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereBetween('start_at', [$this->utc($start->copy()->startOfDay()), $this->utc($end->copy()->endOfDay())])
            ->get(['id', 'start_at', 'status'])
            ->filter(fn ($e) => $e->status === CalendarEvent::STATUS_COMPLETO)
            ->keyBy('id');

        $out = collect();
        foreach ($events->keys()->chunk(1000) as $chunk) {
            $sales = DB::table('sales')
                ->whereIn('calendar_event_id', $chunk->all())
                ->whereIn('store_id', $storeIds)
                ->where('status', Sale::STATUS_PAGO)
                ->get(['id', 'total', 'desconto', 'client_id', 'payment_method', 'store_id', 'calendar_event_id']);
            foreach ($sales as $r) {
                $out->push((object) [
                    'id' => (int) $r->id,
                    'total' => (float) $r->total,
                    'desconto' => (float) ($r->desconto ?? 0),
                    'client_id' => $r->client_id !== null ? (int) $r->client_id : null,
                    'payment_method' => (string) ($r->payment_method ?? ''),
                    'store_id' => (int) $r->store_id,
                    'start' => Carbon::parse($events[$r->calendar_event_id]->start_at, 'UTC')->setTimezone($tz),
                ]);
            }

            // Créditos usados no booking: dinheiro já pago antes (num pré-pagamento de uma marcação cancelada a tempo)
            // que não está em nenhuma fatura desta marcação. Conta como recebido dela, para Faturado + Por faturar = Previsto.
            $walletBookings = DB::table('bookings')
                ->whereIn('calendar_event_id', $chunk->all())
                ->where('payment_status', \App\Models\Booking::PAYMENT_PAID)
                ->where('wallet_applied_cents', '>', 0)
                ->get(['id', 'calendar_event_id', 'client_id', 'store_id', 'wallet_applied_cents']);
            foreach ($walletBookings as $b) {
                $out->push((object) [
                    'id' => 0,
                    'total' => round(((int) $b->wallet_applied_cents) / 100, 2),
                    'desconto' => 0.0,
                    'client_id' => $b->client_id !== null ? (int) $b->client_id : null,
                    'payment_method' => Sale::PAYMENT_CREDITOS_CARTEIRA,
                    'store_id' => (int) $b->store_id,
                    'start' => Carbon::parse($events[$b->calendar_event_id]->start_at, 'UTC')->setTimezone($tz),
                    'is_credit' => true,
                ]);
            }
        }

        return $out;
    }

    /**
     * Marcações ativas do intervalo, com o valor previsto e o que falta pagar de cada uma.
     *
     * @param  list<int>  $storeIds
     * @return array{previsto: float, por_faturar: float, events: Collection<int, object>, pendentes: array<string, mixed>}
     */
    private function pipeline(array $storeIds, Carbon $start, Carbon $end, Carbon $now): array
    {
        $empty = [
            'previsto' => 0.0, 'por_faturar' => 0.0, 'events' => collect(),
            'pendentes' => ['passadas_qtd' => 0, 'passadas_valor' => 0.0, 'sinais_qtd' => 0, 'sinais_valor' => 0.0],
        ];
        if ($storeIds === []) {
            return $empty;
        }
        $tz = $now->getTimezone()->getName();

        $events = CalendarEvent::query()
            ->whereIn('store_id', $storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNull('personal_time_type_id')
            ->whereNotIn('status', [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO, CalendarEvent::STATUS_FALTOU])
            ->whereBetween('start_at', [$this->utc($start->copy()->startOfDay()), $this->utc($end->copy()->endOfDay())])
            ->with(['eventServiceItems.extras.extra'])
            ->get();

        $out = collect();
        foreach ($events->groupBy('store_id') as $storeId => $storeEvents) {
            $batch = new MarcacaoMoneyBatch($storeEvents->pluck('id')->map(fn ($id) => (int) $id)->all(), (int) $storeId);
            foreach ($storeEvents as $event) {
                $subtotal = max(0.0, $batch->chargeSubtotal($event, $event->eventServiceItems ?? collect()));
                $due = max(0.0, $batch->amountDue((int) $event->id, $subtotal));
                $startLocal = Carbon::parse($event->start_at)->setTimezone($tz);
                $out->push((object) [
                    'id' => (int) $event->id,
                    'start' => $startLocal,
                    'previsto' => $subtotal,
                    'por_faturar' => $due,
                    // Já pago de marcações ainda não concluídas (as concluídas contam nas vendas pagas).
                    'pre_pagamento' => $event->status !== CalendarEvent::STATUS_COMPLETO
                        ? max(0.0, $batch->moneyToward((int) $event->id))
                        : 0.0,
                    'sinal' => $startLocal->gte($now) ? $batch->bookingPaidAmount((int) $event->id) : 0.0,
                ]);
            }
        }

        $passadas = $out->filter(fn ($e) => $e->start->lt($now) && $e->por_faturar > 0.009);
        $sinais = $out->filter(fn ($e) => $e->sinal > 0.009);

        return [
            'previsto' => round((float) $out->sum('previsto'), 2),
            'por_faturar' => round((float) $out->sum('por_faturar'), 2),
            'events' => $out,
            'pendentes' => [
                'passadas_qtd' => $passadas->count(),
                'passadas_valor' => round((float) $passadas->sum('por_faturar'), 2),
                'sinais_qtd' => $sinais->count(),
                'sinais_valor' => round((float) $sinais->sum('sinal'), 2),
            ],
        ];
    }

    /**
     * Faturado de hoje, desta semana e deste mês (sempre visível, independente do filtro),
     * com o previsto de cada um.
     *
     * @param  list<int>  $storeIds
     */
    private function summaryStrip(array $storeIds, Carbon $now): array
    {
        $today = $now->copy()->startOfDay();
        $weekStart = $today->copy()->startOfWeek(CarbonInterface::MONDAY);
        $monthStart = $today->copy()->startOfMonth();
        // [rótulo, início, fim, início do anterior, texto da comparação]
        $ranges = [
            'hoje' => ['Hoje', $today->copy(), $today->copy()->endOfDay(), $today->copy()->subDay(), 'ontem à mesma hora'],
            'semana' => ['Esta semana', $weekStart, $weekStart->copy()->endOfWeek(CarbonInterface::SUNDAY), $weekStart->copy()->subWeek(), 'a semana anterior até ao mesmo dia'],
            'mes' => ['Este mês', $monthStart, $monthStart->copy()->endOfMonth(), $monthStart->copy()->subMonthNoOverflow(), 'o mês anterior até ao mesmo dia'],
        ];
        $from = min($weekStart, $monthStart);
        $to = max($ranges['semana'][2], $ranges['mes'][2]);

        $rows = $this->salesRows($storeIds, $from, $to, $now);
        $prevRows = $this->salesRows($storeIds, min($ranges['semana'][3], $ranges['mes'][3]), $now, $now);
        $pipeline = $this->pipeline($storeIds, $from, $to, $now)['events'];

        $out = [];
        foreach ($ranges as $key => [$label, $start, $end, $prevStart, $cmpLabel]) {
            $inRange = fn ($r) => $r->start->gte($start) && $r->start->lte($end);
            $faturado = (float) $rows->filter($inRange)->sum('total') + (float) $pipeline->filter($inRange)->sum('pre_pagamento');
            // Comparação justa: até agora vs o mesmo tempo decorrido no período anterior.
            $prevEnd = $prevStart->copy()->addSeconds((int) $start->diffInSeconds($now));
            $anterior = (float) $prevRows->filter(fn ($r) => $r->start->gte($prevStart) && $r->start->lt($prevEnd))->sum('total');
            $faturadoAteAgora = (float) $rows->filter(fn ($r) => $r->start->gte($start) && $r->start->lt($now))->sum('total');

            $out[$key] = [
                'label' => $label,
                'faturado' => round($faturado, 2),
                'previsto' => round((float) $pipeline->filter($inRange)->sum('previsto'), 2),
                'variacao' => $anterior > 0 ? round(($faturadoAteAgora - $anterior) / $anterior * 100, 1) : null,
                'comparacao' => $cmpLabel,
            ];
        }

        return $out;
    }

    private function series(Collection $rows, Collection $prevRows, Collection $events, array $period, string $grouping): array
    {
        $buckets = $this->periods->buckets($period['start'], $period['end'], $grouping);
        $prevBuckets = $this->periods->buckets($period['prev_start'], $period['prev_end'], $grouping);
        $n = count($buckets);

        $sumInto = function (Collection $source, array $bucketList, string $field) use ($grouping, $n): array {
            $index = [];
            foreach ($bucketList as $i => $b) {
                $index[$b['key']] = $i;
            }
            $values = array_fill(0, $n, 0.0);
            foreach ($source as $r) {
                $i = $index[$this->periods->bucketKey($r->start, $grouping)] ?? null;
                if ($i !== null && $i < $n) {
                    $values[$i] += (float) $r->{$field};
                }
            }

            return array_map(fn ($v) => round($v, 2), $values);
        };

        return [
            'grouping' => $grouping,
            'categories' => array_map(fn ($b) => $b['label'], $buckets),
            'ranges' => $this->periods->bucketRanges($period['start'], $period['end'], $grouping),
            'faturado' => $sumInto($rows, $buckets, 'total'),
            'pre_pagamento' => $sumInto($events, $buckets, 'pre_pagamento'),
            'por_faturar' => $sumInto($events, $buckets, 'por_faturar'),
            'anterior' => $sumInto($prevRows, $prevBuckets, 'total'),
        ];
    }

    /** @param  list<int>  $storeIds */
    private function paymentMethods(Collection $rows, array $storeIds): array
    {
        $labels = PaymentMethodCatalog::labels($storeIds[0] ?? null);
        $total = (float) $rows->sum('total');

        return $rows->groupBy('payment_method')
            ->map(fn ($list, $method) => [
                'metodo' => $method,
                'nome' => $labels[$method] ?? ($method !== '' ? ucfirst(str_replace('_', ' ', (string) $method)) : 'Sem método'),
                'qtd' => $list->count(),
                'valor' => round((float) $list->sum('total'), 2),
                'pct' => $total > 0 ? round($list->sum('total') / $total * 100, 1) : 0.0,
            ])
            ->sortByDesc('valor')
            ->values()
            ->all();
    }

    /** @param  list<int>  $storeIds */
    private function serviceItemsQuery(array $storeIds, Carbon $start, Carbon $end)
    {
        return DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('calendar_events', 'calendar_events.id', '=', 'sales.calendar_event_id')
            ->join('services', 'services.id', '=', 'sale_items.service_id')
            ->leftJoin('categories', 'categories.id', '=', 'services.category_id')
            ->whereIn('sales.store_id', $storeIds)
            ->whereIn('calendar_events.store_id', $storeIds)
            ->where('sales.status', Sale::STATUS_PAGO)
            ->where('sale_items.tipo', SaleItem::TIPO_SERVICO)
            ->where('calendar_events.event_type', CalendarEvent::TYPE_MARCACAO)
            ->where('calendar_events.status', CalendarEvent::STATUS_COMPLETO)
            ->whereBetween('calendar_events.start_at', [$this->utc($start->copy()->startOfDay()), $this->utc($end->copy()->endOfDay())]);
    }

    /** @param  list<int>  $storeIds */
    private function services(array $storeIds, Carbon $start, Carbon $end): array
    {
        if ($storeIds === []) {
            return [];
        }

        $rows = $this->serviceItemsQuery($storeIds, $start, $end)
            ->groupBy('services.name', 'categories.name')
            ->selectRaw('services.name as servico, categories.name as categoria, sum(sale_items.subtotal) as receita, count(*) as qtd')
            ->orderByDesc('receita')
            ->limit(10)
            ->get();

        return $rows->map(fn ($r) => [
            'servico' => (string) $r->servico,
            'categoria' => $r->categoria !== null ? (string) $r->categoria : null,
            'receita' => round((float) $r->receita, 2),
            'qtd' => (int) $r->qtd,
            'preco_medio' => (int) $r->qtd > 0 ? round((float) $r->receita / (int) $r->qtd, 2) : null,
        ])->all();
    }

    /** @param  list<int>  $storeIds */
    private function categories(array $storeIds, Carbon $start, Carbon $end): array
    {
        if ($storeIds === []) {
            return [];
        }

        $rows = $this->serviceItemsQuery($storeIds, $start, $end)
            ->groupBy('categories.name')
            ->selectRaw('categories.name as categoria, sum(sale_items.subtotal) as receita')
            ->orderByDesc('receita')
            ->get();
        $total = (float) $rows->sum('receita');

        return $rows->map(fn ($r) => [
            'categoria' => $r->categoria !== null ? (string) $r->categoria : 'Sem categoria',
            'receita' => round((float) $r->receita, 2),
            'pct' => $total > 0 ? round((float) $r->receita / $total * 100, 1) : 0.0,
        ])->all();
    }

    private function topClients(Collection $rows): array
    {
        $byClient = $rows->whereNotNull('client_id')->groupBy('client_id')
            ->map(fn ($list, $id) => [
                'client_id' => (int) $id,
                'valor' => round((float) $list->sum('total'), 2),
                'visitas' => $list->count(),
            ])
            ->sortByDesc('valor')
            ->take(8);
        $names = DB::table('clients')->whereIn('id', $byClient->keys()->all())->pluck('name', 'id');

        return $byClient->map(fn ($r) => $r + ['nome' => trim((string) ($names[$r['client_id']] ?? '—'))])->values()->all();
    }

    /**
     * Receita e comissão por técnica (só ativas; as restantes à parte), e totais de comissões/margem.
     * É o cálculo mais pesado (mesmas regras do relatório de comissões): a página carrega-o à parte
     * e fica em cache (períodos fechados 6 h; a decorrer 5 min).
     *
     * @param  list<int>  $storeIds
     */
    public function team(array $storeIds, array $period, Carbon $now): array
    {
        $start = $period['start'];
        $end = $period['end'];
        $key = sprintf('dash-fin-equipa:v1:%s:%s:%s', implode('-', $storeIds), $start->toDateString(), $end->toDateString());
        $ttl = $end->lt($now->copy()->startOfDay()) ? now()->addHours(6) : now()->addMinutes(5);

        return Cache::remember($key, $ttl, function () use ($storeIds, $start, $end, $now): array {
            $faturado = (float) $this->salesRows($storeIds, $start, $end, $now)->sum('total');

            return $this->computeTeam($storeIds, $start, $end, $faturado);
        });
    }

    /** @param  list<int>  $storeIds */
    private function computeTeam(array $storeIds, Carbon $start, Carbon $end, float $faturado): array
    {
        $byUser = [];
        foreach ($storeIds as $storeId) {
            foreach ($this->financial->teamForRange((int) $storeId, $start->copy()->startOfDay(), $end->copy()->endOfDay()) as $row) {
                $id = (int) $row->user_id;
                $byUser[$id] ??= ['user_id' => $id, 'nome' => $row->nome, 'receita' => 0.0, 'comissao' => 0.0, 'num_faturas' => 0, 'taxa' => $row->taxa];
                $byUser[$id]['receita'] += (float) $row->receita;
                $byUser[$id]['comissao'] += (float) $row->comissao;
                $byUser[$id]['num_faturas'] += (int) $row->num_faturas;
            }
        }

        $active = Agent::query()->whereIn('store_id', $storeIds)->where('status', Agent::STATUS_ACTIVE)->pluck('name', 'user_id');
        $ativas = [];
        $inativas = [];
        foreach ($byUser as $id => $row) {
            $row['receita'] = round($row['receita'], 2);
            $row['comissao'] = round($row['comissao'], 2);
            $row['ticket_medio'] = $row['num_faturas'] > 0 ? round($row['receita'] / $row['num_faturas'], 2) : null;
            if ($active->has($id)) {
                $row['nome'] = (string) ($active[$id] ?: $row['nome']);
                $ativas[] = $row;
            } else {
                $inativas[] = $row;
            }
        }
        $sort = fn ($a, $b) => $b['receita'] <=> $a['receita'];
        usort($ativas, $sort);
        usort($inativas, $sort);

        $totals = $storeIds === []
            ? ['comissoes' => 0.0, 'historico' => false]
            : $this->financial->commissionTotalsForRange($storeIds, $start->copy()->startOfDay(), $end->copy()->endOfDay());

        return [
            'ativas' => $ativas,
            'inativas' => $inativas,
            'comissoes' => $totals['comissoes'],
            'margem' => round($faturado - $totals['comissoes'], 2),
            'historico' => $totals['historico'],
        ];
    }

    private function utc(Carbon $local): string
    {
        return $local->copy()->utc()->format('Y-m-d H:i:s');
    }
}
