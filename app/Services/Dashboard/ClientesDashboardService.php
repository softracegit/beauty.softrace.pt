<?php

namespace App\Services\Dashboard;

use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Sale;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Dashboard → Clientes, para um período (mesmo filtro do Marcações / Financeiro / Ocupação).
 *
 * "Atendido" = cliente com pelo menos uma marcação válida no período (exclui canceladas, anuladas e faltas).
 * "Novo" = a 1.ª marcação válida de sempre do cliente cai no período; os restantes atendidos são "recorrentes".
 */
class ClientesDashboardService
{
    private const EXCLUDED = [
        CalendarEvent::STATUS_CANCELADO,
        CalendarEvent::STATUS_ANULADO,
        CalendarEvent::STATUS_FALTOU,
    ];

    public function __construct(private readonly MarcacoesDashboardService $periods) {}

    /**
     * @param  list<int>  $storeIds
     * @param  array<string, mixed>  $period  resultado de MarcacoesDashboardService::resolvePeriod
     */
    public function build(array $storeIds, int $organizationId, array $period, string $grouping, Carbon $now): array
    {
        $tz = $period['start']->getTimezone();
        /** @var Carbon $start */
        $start = $period['start'];
        /** @var Carbon $end */
        $end = $period['end'];

        // Todas as visitas válidas até ao fim do período: dá a 1.ª visita e a visita anterior de cada cliente.
        $visits = CalendarEvent::query()
            ->whereIn('store_id', $storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNotNull('client_id')
            ->whereNotIn('status', self::EXCLUDED)
            ->where('start_at', '<=', $this->utc($end))
            ->orderBy('start_at')
            ->toBase()
            ->get(['client_id', 'start_at'])
            ->map(fn ($r) => (object) [
                'client' => (int) $r->client_id,
                'at' => Carbon::parse($r->start_at, 'UTC')->setTimezone($tz),
            ]);

        /** @var array<int, Carbon> $first */
        $first = [];
        /** @var array<int, Carbon> $last */
        $last = [];
        $inPeriod = [];
        $gaps = [];
        foreach ($visits as $v) {
            $first[$v->client] ??= $v->at;
            if ($v->at->gte($start)) {
                $inPeriod[] = $v;
                $prev = $last[$v->client] ?? null;
                // Visitas no mesmo dia (vários serviços) não contam como novo regresso.
                if ($prev !== null && ! $prev->isSameDay($v->at)) {
                    $gaps[] = $prev->copy()->startOfDay()->diffInDays($v->at->copy()->startOfDay());
                }
            }
            $last[$v->client] = $v->at;
        }
        $inPeriod = collect($inPeriod);

        $isNew = fn (int $client): bool => isset($first[$client]) && $first[$client]->gte($start) && $first[$client]->lte($end);

        $atendidos = $inPeriod->pluck('client')->unique()->values();
        $novos = $atendidos->filter($isNew)->values();
        $recorrentes = $atendidos->count() - $novos->count();
        $marcNovos = $inPeriod->filter(fn ($v) => $isNew($v->client))->count();
        $marcRecorrentes = $inPeriod->count() - $marcNovos;

        $registados = Client::query()
            ->forOrganization($organizationId)
            ->whereBetween('created_at', [$this->utc($start), $this->utc($end)]);

        // Comparação com o período anterior (até ao mesmo ponto, se o período estiver a decorrer).
        $cmp = $this->periods->comparisonWindow($period, $now);
        $variacao = ['atendidos' => null, 'novos' => null, 'registados' => null];
        if ($cmp !== null) {
            $curAtend = $inPeriod->filter(fn ($v) => $v->at->lt($cmp['current_end']))->pluck('client')->unique();
            $prevVisits = $visits->filter(fn ($v) => $v->at->gte($period['prev_start']) && $v->at->lt($cmp['prev_end']));
            $prevAtend = $prevVisits->pluck('client')->unique();
            $curNovos = collect($first)->filter(fn (Carbon $d) => $d->gte($start) && $d->lt($cmp['current_end']))->count();
            $prevNovos = collect($first)->filter(fn (Carbon $d) => $d->gte($period['prev_start']) && $d->lt($cmp['prev_end']))->count();
            $curReg = Client::query()->forOrganization($organizationId)
                ->where('created_at', '>=', $this->utc($start))->where('created_at', '<', $this->utc($cmp['current_end']))->count();
            $prevReg = Client::query()->forOrganization($organizationId)
                ->where('created_at', '>=', $this->utc($period['prev_start']))->where('created_at', '<', $this->utc($cmp['prev_end']))->count();
            $variacao = [
                'atendidos' => $this->variation($curAtend->count(), $prevAtend->count()),
                'novos' => $this->variation($curNovos, $prevNovos),
                'registados' => $this->variation($curReg, $prevReg),
            ];
        }

        $receita = $this->revenueByClient($storeIds, $start, $end);
        $visitasPorCliente = $inPeriod->countBy('client');

        return [
            'kpis' => [
                'atendidos' => $atendidos->count(),
                'marcacoes' => $inPeriod->count(),
                'novos' => $novos->count(),
                'recorrentes' => $recorrentes,
                'pct_recorrentes' => $atendidos->count() > 0 ? (int) round($recorrentes / $atendidos->count() * 100) : null,
                'registados' => (clone $registados)->count(),
                'total_clientes' => Client::query()->forOrganization($organizationId)->count(),
                'intervalo_medio' => $gaps === [] ? null : round(array_sum($gaps) / count($gaps)),
                'visitas_por_cliente' => $atendidos->count() > 0 ? round($inPeriod->count() / $atendidos->count(), 1) : null,
            ],
            'variacao' => $variacao,
            'comparacao' => $cmp === null ? null : $period['prev_label'].($cmp['to_date'] ? ' (até ao mesmo ponto)' : ''),
            'marcacoes_split' => ['novos' => $marcNovos, 'recorrentes' => $marcRecorrentes],
            'series' => $this->series($inPeriod, $first, (clone $registados)->pluck('created_at'), $period, $grouping, $tz),
            'top_marcacoes' => $this->clientsWith($organizationId, $visitasPorCliente->sortDesc()->take(10), $visitasPorCliente, $receita),
            'top_receita' => $this->clientsWith($organizationId, $receita->sortDesc()->take(10), $visitasPorCliente, $receita),
            'registados_lista' => (clone $registados)->orderByDesc('created_at')->limit(10)->get(),
        ];
    }

    /**
     * Receita (vendas pagas) por cliente, de marcações completas no período.
     * Em dois passos: o join sales↔calendar_events com filtro de estado é muito lento em SQLite.
     */
    private function revenueByClient(array $storeIds, Carbon $start, Carbon $end): Collection
    {
        $eventIds = CalendarEvent::query()
            ->whereIn('store_id', $storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where('status', CalendarEvent::STATUS_COMPLETO)
            ->whereBetween('start_at', [$this->utc($start), $this->utc($end)])
            ->pluck('id');

        $out = collect();
        foreach ($eventIds->chunk(900) as $chunk) {
            Sale::query()
                ->whereIn('store_id', $storeIds)
                ->where('status', Sale::STATUS_PAGO)
                ->whereNotNull('client_id')
                ->whereIn('calendar_event_id', $chunk->all())
                ->groupBy('client_id')
                ->selectRaw('client_id, sum(total) as total')
                ->toBase()
                ->get()
                ->each(function ($r) use ($out): void {
                    $id = (int) $r->client_id;
                    $out[$id] = (float) ($out[$id] ?? 0) + (float) $r->total;
                });
        }

        return $out;
    }

    /**
     * @param  Collection<int, int|float>  $ordered  client_id => valor, já ordenado
     * @return Collection<int, object{client: Client, marcacoes: int, receita: float}>
     */
    private function clientsWith(int $organizationId, Collection $ordered, Collection $visits, Collection $revenue): Collection
    {
        $models = Client::query()->forOrganization($organizationId)->whereIn('id', $ordered->keys())->get()->keyBy('id');

        return $ordered->keys()
            ->filter(fn ($id) => $models->has($id))
            ->map(fn ($id) => (object) [
                'client' => $models[$id],
                'marcacoes' => (int) ($visits[$id] ?? 0),
                'receita' => (float) ($revenue[$id] ?? 0),
            ])
            ->values();
    }

    /** @param  array<int, Carbon>  $first */
    private function series(Collection $inPeriod, array $first, Collection $createdAt, array $period, string $grouping, $tz): array
    {
        $buckets = $this->periods->buckets($period['start'], $period['end'], $grouping);
        $atendidos = array_fill_keys(array_column($buckets, 'key'), []);
        $novos = array_fill_keys(array_column($buckets, 'key'), 0);
        $registados = $novos;

        foreach ($inPeriod as $v) {
            $atendidos[$this->periods->bucketKey($v->at, $grouping)][$v->client] = true;
        }
        foreach ($first as $d) {
            if ($d->gte($period['start']) && $d->lte($period['end'])) {
                $k = $this->periods->bucketKey($d, $grouping);
                if (isset($novos[$k])) {
                    $novos[$k]++;
                }
            }
        }
        foreach ($createdAt as $c) {
            $k = $this->periods->bucketKey(Carbon::parse($c, 'UTC')->setTimezone($tz), $grouping);
            if (isset($registados[$k])) {
                $registados[$k]++;
            }
        }

        return [
            'categories' => array_column($buckets, 'label'),
            'ranges' => $this->periods->bucketRanges($period['start'], $period['end'], $grouping),
            'atendidos' => array_values(array_map('count', $atendidos)),
            'novos' => array_values($novos),
            'registados' => array_values($registados),
        ];
    }

    private function variation(int $current, int $previous): ?float
    {
        return $previous > 0 ? round(($current - $previous) / $previous * 100, 1) : null;
    }

    private function utc(Carbon $local): string
    {
        return $local->copy()->utc()->format('Y-m-d H:i:s');
    }
}
