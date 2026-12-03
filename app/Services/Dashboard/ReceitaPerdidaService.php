<?php

namespace App\Services\Dashboard;

use App\Models\CalendarEvent;
use App\Support\MarcacaoMoneyBatch;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Dashboard → Financeiro → "Receita perdida": o que valiam as faltas e as canceladas do período.
 *
 * - Valor de cada marcação = serviços + extras + taxas (mesma conta do "previsto": MarcacaoMoneyBatch::chargeSubtotal).
 * - Sinal retido = o que já tinha sido pago e ficou na loja: faltas e cancelamentos fora do prazo.
 *   Nos cancelamentos com aviso o sinal passa a crédito do cliente, por isso não conta como retido.
 * - Perdido = valor − sinal retido.
 * - Comparação com o período anterior: igual aos outros indicadores (até ao mesmo ponto, se estiver a decorrer).
 */
final class ReceitaPerdidaService
{
    public const GROUP_FALTAS = 'faltas';

    public const GROUP_FORA_PRAZO = 'fora_prazo';

    public const GROUP_COM_AVISO = 'com_aviso';

    public const GROUP_SEM_INFO = 'sem_info';

    public function __construct(private readonly MarcacoesDashboardService $periods) {}

    /**
     * @param  list<int>  $storeIds
     * @return array{total: float, valor: float, retido: float, qtd: int, pct_marcado: ?float, variacao: ?float, grupos: array<string, array{qtd: int, valor: float, retido: float, perdido: float}>}
     */
    public function build(array $storeIds, array $period, Carbon $now, float $previsto): array
    {
        $rows = $this->rows($storeIds, $period['start'], $period['end'], $now);

        $grupos = [];
        foreach ([self::GROUP_FALTAS, self::GROUP_FORA_PRAZO, self::GROUP_COM_AVISO, self::GROUP_SEM_INFO] as $g) {
            $sub = $rows->where('grupo', $g);
            $grupos[$g] = [
                'qtd' => $sub->count(),
                'valor' => round((float) $sub->sum('valor'), 2),
                'retido' => round((float) $sub->sum('retido'), 2),
                'perdido' => round((float) $sub->sum('perdido'), 2),
            ];
        }

        $total = round((float) $rows->sum('perdido'), 2);
        $valor = round((float) $rows->sum('valor'), 2);

        $variacao = null;
        $cmp = $this->periods->comparisonWindow($period, $now);
        if ($cmp !== null) {
            $cur = (float) $rows->filter(fn ($r) => $r->start->lt($cmp['current_end']))->sum('perdido');
            $prev = (float) $this->rows($storeIds, $period['prev_start'], $period['prev_end'], $now)
                ->filter(fn ($r) => $r->start->lt($cmp['prev_end']))->sum('perdido');
            $variacao = $prev > 0 ? round(($cur - $prev) / $prev * 100, 1) : null;
        }

        return [
            'total' => $total,
            'valor' => $valor,
            'retido' => round((float) $rows->sum('retido'), 2),
            'qtd' => $rows->count(),
            // Peso no que estava marcado: perdido ÷ (previsto das marcações ativas + valor das perdidas).
            'pct_marcado' => ($previsto + $valor) > 0 ? round($total / ($previsto + $valor) * 100, 1) : null,
            'variacao' => $variacao,
            'grupos' => $grupos,
        ];
    }

    /**
     * @param  list<int>  $storeIds
     * @return Collection<int, object>
     */
    public function rows(array $storeIds, Carbon $start, Carbon $end, Carbon $now): Collection
    {
        if ($storeIds === []) {
            return collect();
        }
        $tz = $now->getTimezone()->getName();

        $events = CalendarEvent::query()
            ->whereIn('store_id', $storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNull('personal_time_type_id')
            ->whereIn('status', [CalendarEvent::STATUS_FALTOU, CalendarEvent::STATUS_CANCELADO])
            ->whereBetween('start_at', [$this->utc($start->copy()->startOfDay()), $this->utc($end->copy()->endOfDay())])
            ->with(['eventServiceItems.extras.extra'])
            ->get(['id', 'store_id', 'start_at', 'status', 'avisou_dentro_prazo', 'event_type', 'client_id', 'user_id']);

        $out = collect();
        foreach ($events->groupBy('store_id') as $storeId => $storeEvents) {
            $batch = new MarcacaoMoneyBatch($storeEvents->pluck('id')->map(fn ($id) => (int) $id)->all(), (int) $storeId);
            foreach ($storeEvents as $event) {
                $grupo = $this->group($event);
                $valor = max(0.0, $batch->chargeSubtotal($event, $event->eventServiceItems ?? collect()));
                $retido = $grupo === self::GROUP_COM_AVISO
                    ? 0.0
                    : min($valor, max(0.0, $batch->moneyToward((int) $event->id)));

                $out->push((object) [
                    'id' => (int) $event->id,
                    'start' => Carbon::parse($event->start_at)->setTimezone($tz),
                    'grupo' => $grupo,
                    'valor' => round($valor, 2),
                    'retido' => round($retido, 2),
                    'perdido' => round($valor - $retido, 2),
                ]);
            }
        }

        return $out;
    }

    private function group(CalendarEvent $event): string
    {
        if ($event->status === CalendarEvent::STATUS_FALTOU) {
            return self::GROUP_FALTAS;
        }
        if ($event->avisou_dentro_prazo === null) {
            return self::GROUP_SEM_INFO;
        }

        return (bool) $event->avisou_dentro_prazo ? self::GROUP_COM_AVISO : self::GROUP_FORA_PRAZO;
    }

    private function utc(Carbon $local): string
    {
        return $local->copy()->utc()->format('Y-m-d H:i:s');
    }
}
