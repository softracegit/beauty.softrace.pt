<?php

namespace App\Services\Dashboard;

use App\Models\CalendarEvent;
use App\Models\Sale;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard → Equipa → "Receita por hora e rebooking", por técnica, no período.
 *
 * Receita por hora:
 * - Receita = vendas pagas das marcações pagas (estado "completo") da técnica, pela data da marcação
 *   (as mesmas vendas do "Faturado" do Financeiro; a soma das técnicas dá o Faturado).
 * - Horas = duração dessas mesmas marcações.
 *
 * Rebooking:
 * - Visita = marcação válida (sem canceladas, anuladas nem faltas) que já aconteceu, da técnica.
 * - Saiu com marcação = a cliente tem outra marcação (não anulada) noutro dia, criada até ao fim do dia da visita.
 * - Só conta visitas desde config('year-recap.canais_desde'): antes disso as marcações foram importadas
 *   (Zappy) e a data de criação não é a real.
 */
final class EquipaProdutividadeService
{
    private const EXCLUDED = [
        CalendarEvent::STATUS_CANCELADO,
        CalendarEvent::STATUS_ANULADO,
        CalendarEvent::STATUS_FALTOU,
    ];

    /**
     * @param  list<int>  $storeIds
     * @return array{rows: list<array<string, mixed>>, total: array<string, mixed>, rebooking_desde: ?Carbon}
     */
    public function build(array $storeIds, array $period, Carbon $now): array
    {
        $tz = $now->getTimezone();
        $start = $period['start']->copy()->startOfDay();
        $end = $period['end']->copy()->endOfDay();
        $since = $this->rebookingSince($tz);

        $users = [];
        $blank = ['receita' => 0.0, 'minutos' => 0, 'pagas' => 0, 'visitas' => 0, 'rebooked' => 0];
        if ($storeIds !== []) {
            $this->revenue($storeIds, $start, $end, $users, $blank);
            $this->rebooking($storeIds, $since !== null && $since->gt($start) ? $since : $start, $end, $now, $users, $blank);
        }

        $names = User::query()->whereIn('id', array_filter(array_keys($users)))->pluck('name', 'id');
        $rows = [];
        $sum = $blank;
        foreach ($users as $userId => $c) {
            foreach ($sum as $k => $_) {
                $sum[$k] += $c[$k];
            }
            $rows[] = array_merge(['user_id' => $userId ?: null, 'nome' => $userId ? (string) ($names[$userId] ?? '—') : 'Sem técnica'], $this->finish($c));
        }
        usort($rows, fn ($a, $b) => [$b['receita'], $a['nome']] <=> [$a['receita'], $b['nome']]);

        return [
            'rows' => $rows,
            'total' => $this->finish($sum),
            'rebooking_desde' => $since !== null && $since->gt($start) ? $since : null,
            'rebooking_sem_dados' => $since !== null && $since->gt($end),
        ];
    }

    /** @param  array<int, array<string, mixed>>  $users */
    private function revenue(array $storeIds, Carbon $start, Carbon $end, array &$users, array $blank): void
    {
        $events = DB::table('calendar_events')
            ->whereIn('store_id', $storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where('status', CalendarEvent::STATUS_COMPLETO)
            ->whereBetween('start_at', [$this->utc($start), $this->utc($end)])
            ->get(['id', 'user_id', 'start_at', 'end_at'])
            ->keyBy('id');

        foreach ($events as $e) {
            $key = (int) ($e->user_id ?? 0);
            $users[$key] ??= $blank;
            $users[$key]['pagas']++;
            if ($e->end_at !== null) {
                $min = (int) round(Carbon::parse($e->start_at, 'UTC')->diffInMinutes(Carbon::parse($e->end_at, 'UTC'), true));
                $users[$key]['minutos'] += $min > 0 && $min <= 12 * 60 ? $min : 0;
            }
        }

        // Em dois passos (ids → vendas), como no Financeiro: o join é lento sem índice em sales.calendar_event_id.
        foreach ($events->keys()->chunk(900) as $chunk) {
            DB::table('sales')
                ->whereIn('calendar_event_id', $chunk->all())
                ->whereIn('store_id', $storeIds)
                ->where('status', Sale::STATUS_PAGO)
                ->groupBy('calendar_event_id')
                ->selectRaw('calendar_event_id, SUM(total) as total')
                ->get()
                ->each(function ($r) use ($events, &$users): void {
                    $key = (int) ($events[$r->calendar_event_id]->user_id ?? 0);
                    $users[$key]['receita'] += (float) $r->total;
                });
        }
    }

    /** @param  array<int, array<string, mixed>>  $users */
    private function rebooking(array $storeIds, Carbon $start, Carbon $end, Carbon $now, array &$users, array $blank): void
    {
        foreach ($this->visitRecords($storeIds, $start, $end, $now) as $v) {
            $key = $v['user'];
            $users[$key] ??= $blank;
            $users[$key]['visitas']++;
            if ($v['rebooked']) {
                $users[$key]['rebooked']++;
            }
        }
    }

    /**
     * Detalhe do rebooking (offcanvas do dashboard Equipa): visitas de uma técnica (0 = sem técnica, null = todas),
     * com a mesma janela do número (desde canais_desde).
     *
     * @param  list<int>  $storeIds
     * @return list<array{id: int, client: int, user: int, start: Carbon, rebooked: bool}>
     */
    public function visits(array $storeIds, array $period, Carbon $now, ?int $userKey = null): array
    {
        $start = $period['start']->copy()->startOfDay();
        $end = $period['end']->copy()->endOfDay();
        $since = $this->rebookingSince($now->getTimezone());
        $from = $since !== null && $since->gt($start) ? $since : $start;

        return array_values(array_filter(
            $this->visitRecords($storeIds, $from, $end, $now),
            fn (array $v) => $userKey === null || $v['user'] === $userKey,
        ));
    }

    /** @return list<array{id: int, client: int, user: int, start: Carbon, rebooked: bool}> */
    private function visitRecords(array $storeIds, Carbon $start, Carbon $end, Carbon $now): array
    {
        if ($storeIds === [] || $start->gt($end)) {
            return [];
        }
        $tz = $now->getTimezone();
        $nowUtc = $this->utc($now);

        $visits = DB::table('calendar_events')
            ->whereIn('store_id', $storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNull('personal_time_type_id')
            ->whereNotNull('client_id')
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', self::EXCLUDED))
            ->whereBetween('start_at', [$this->utc($start), $this->utc($end)])
            ->where('start_at', '<', $nowUtc)
            ->get(['id', 'client_id', 'user_id', 'start_at']);
        if ($visits->isEmpty()) {
            return [];
        }

        // Marcações (não anuladas) destas clientes que começam depois do início do período: candidatas a "próxima".
        $later = [];
        foreach ($visits->pluck('client_id')->unique()->chunk(900) as $chunk) {
            DB::table('calendar_events')
                ->whereIn('store_id', $storeIds)
                ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                ->whereIn('client_id', $chunk->all())
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', CalendarEvent::STATUS_ANULADO))
                ->where('start_at', '>', $this->utc($start))
                ->get(['client_id', 'start_at', 'created_at'])
                ->each(function ($r) use (&$later, $tz): void {
                    if ($r->created_at === null) {
                        return;
                    }
                    $later[(int) $r->client_id][] = [
                        'day' => Carbon::parse($r->start_at, 'UTC')->setTimezone($tz)->toDateString(),
                        'created' => Carbon::parse($r->created_at, 'UTC'),
                    ];
                });
        }

        $out = [];
        foreach ($visits as $v) {
            $local = Carbon::parse($v->start_at, 'UTC')->setTimezone($tz);
            $day = $local->toDateString();
            $dayEndUtc = $local->copy()->endOfDay()->utc();
            $rebooked = false;
            foreach ($later[(int) $v->client_id] ?? [] as $n) {
                if ($n['day'] > $day && $n['created']->lte($dayEndUtc)) {
                    $rebooked = true;
                    break;
                }
            }
            $out[] = ['id' => (int) $v->id, 'client' => (int) $v->client_id, 'user' => (int) ($v->user_id ?? 0), 'start' => $local, 'rebooked' => $rebooked];
        }

        return $out;
    }

    private function rebookingSince(\DateTimeZone $tz): ?Carbon
    {
        $raw = trim((string) config('year-recap.canais_desde', ''));
        if ($raw === '') {
            return null;
        }
        try {
            return Carbon::parse($raw, $tz)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function finish(array $c): array
    {
        $horas = $c['minutos'] / 60;

        return [
            'receita' => round($c['receita'], 2),
            'minutos' => $c['minutos'],
            'pagas' => $c['pagas'],
            'receita_hora' => $horas > 0 ? round($c['receita'] / $horas, 2) : null,
            'visitas' => $c['visitas'],
            'rebooked' => $c['rebooked'],
            'taxa_rebooking' => $c['visitas'] > 0 ? (int) round($c['rebooked'] / $c['visitas'] * 100) : null,
        ];
    }

    private function utc(Carbon $local): string
    {
        return $local->copy()->utc()->format('Y-m-d H:i:s');
    }
}
