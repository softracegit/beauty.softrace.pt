<?php

namespace App\Services\Dashboard;

use App\Models\Agent;
use App\Models\BookingSmsActionLink;
use App\Models\CalendarEvent;
use App\Support\ActivityLogMarcacaoOrigin;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard → Marcações: tudo sobre a agenda num período (sem valores em €).
 *
 * Regras:
 * - "Marcações" = marcações da agenda não canceladas nem anuladas (inclui faltas e futuras).
 * - Anuladas não contam em lado nenhum (são registos sem efeito).
 * - Faltas % = faltas ÷ marcações já passadas; canceladas % = canceladas ÷ (marcações + canceladas).
 * - Booking = origem "online" ou, sem origem gravada, ligada a uma reserva do booking
 *   (mesma regra de CalendarEvent::resolvedMarcacaoSource()).
 */
final class MarcacoesDashboardService
{
    public const PERIODS = ['hoje', 'amanha', 'semana', 'mes', 'ano', 'intervalo'];

    public const GROUPINGS = ['dia', 'semana', 'mes'];

    /** Máximo de dias num intervalo personalizado (desempenho). */
    public const MAX_RANGE_DAYS = 3 * 366;

    private const CONFIRMED = [
        CalendarEvent::STATUS_CONFIRMADO,
        CalendarEvent::STATUS_CHEGOU,
        CalendarEvent::STATUS_INICIADO,
        CalendarEvent::STATUS_TERMINADO,
        CalendarEvent::STATUS_COMPLETO,
    ];

    private const ONLINE_SOURCES_AS_AGENDA = [
        ActivityLogMarcacaoOrigin::AGENDA,
        ActivityLogMarcacaoOrigin::IMPORT,
        ActivityLogMarcacaoOrigin::SISTEMA,
    ];

    /**
     * Resolve o período pedido (no fuso da loja) e o período anterior equivalente.
     *
     * @return array{key: string, start: Carbon, end: Carbon, prev_start: Carbon, prev_end: Carbon, label: string, prev_label: string, prev_short: string, days: int}
     */
    public function resolvePeriod(string $period, ?string $from, ?string $to, Carbon $today): array
    {
        $period = in_array($period, self::PERIODS, true) ? $period : 'mes';
        $tz = $today->getTimezone();

        switch ($period) {
            case 'hoje':
                $start = $today->copy()->startOfDay();
                $end = $today->copy()->endOfDay();
                $prevStart = $start->copy()->subDay();
                $prevEnd = $end->copy()->subDay();
                $label = 'Hoje';
                $prevLabel = 'ontem';
                $prevShort = 'Ontem';
                break;
            case 'amanha':
                $start = $today->copy()->addDay()->startOfDay();
                $end = $start->copy()->endOfDay();
                $prevStart = $today->copy()->startOfDay();
                $prevEnd = $today->copy()->endOfDay();
                $label = 'Amanhã';
                $prevLabel = 'hoje';
                $prevShort = 'Hoje';
                break;
            case 'semana':
                $start = $today->copy()->startOfWeek(CarbonInterface::MONDAY);
                $end = $start->copy()->endOfWeek(CarbonInterface::SUNDAY);
                $prevStart = $start->copy()->subWeek();
                $prevEnd = $end->copy()->subWeek();
                $label = 'Esta semana';
                $prevLabel = 'a semana anterior';
                $prevShort = 'Semana anterior';
                break;
            case 'ano':
                $start = $today->copy()->startOfYear();
                $end = $today->copy()->endOfYear();
                $prevStart = $start->copy()->subYear();
                $prevEnd = $end->copy()->subYear();
                $label = 'Ano '.$start->year;
                $prevLabel = (string) $prevStart->year;
                $prevShort = (string) $prevStart->year;
                break;
            case 'intervalo':
                $start = $this->parseDate($from, $tz) ?? $today->copy()->startOfMonth();
                $end = $this->parseDate($to, $tz) ?? $today->copy();
                if ($end->lt($start)) {
                    [$start, $end] = [$end, $start];
                }
                $start = $start->startOfDay();
                $end = $end->endOfDay();
                if ($start->diffInDays($end) > self::MAX_RANGE_DAYS) {
                    $start = $end->copy()->subDays(self::MAX_RANGE_DAYS)->startOfDay();
                }
                $days = (int) $start->diffInDays($end->copy()->addSecond());
                $prevEnd = $start->copy()->subSecond();
                $prevStart = $prevEnd->copy()->subDays(max(1, $days) - 1)->startOfDay();
                $label = $start->format('d/m/Y').' – '.$end->format('d/m/Y');
                $prevLabel = 'o período anterior';
                $prevShort = 'Período anterior';
                break;
            case 'mes':
            default:
                $period = 'mes';
                $start = $today->copy()->startOfMonth();
                $end = $today->copy()->endOfMonth();
                $prevStart = $start->copy()->subMonthNoOverflow()->startOfMonth();
                $prevEnd = $prevStart->copy()->endOfMonth();
                $label = mb_convert_case($start->copy()->locale('pt_PT')->translatedFormat('F Y'), MB_CASE_TITLE, 'UTF-8');
                $prevLabel = 'o mês anterior';
                $prevShort = 'Mês anterior';
                break;
        }

        return [
            'key' => $period,
            'start' => $start,
            'end' => $end,
            'prev_start' => $prevStart,
            'prev_end' => $prevEnd,
            'label' => $label,
            'prev_label' => $prevLabel,
            'prev_short' => $prevShort,
            'days' => max(1, (int) round($start->diffInDays($end->copy()->addSecond()))),
        ];
    }

    /** Agrupamento automático pelo tamanho do período (o utilizador pode escolher outro). */
    public function resolveGrouping(?string $requested, int $days): string
    {
        if (in_array($requested, self::GROUPINGS, true)) {
            // Por dia num período de 3 anos dá barras ilegíveis: limita.
            if ($requested === 'dia' && $days > 120) {
                return 'semana';
            }

            return $requested;
        }

        if ($days <= 45) {
            return 'dia';
        }

        return $days <= 180 ? 'semana' : 'mes';
    }

    /**
     * @param  list<int>  $storeIds
     * @return array<string, mixed>
     */
    public function build(array $storeIds, array $period, string $grouping, Carbon $now): array
    {
        $tz = $now->getTimezone()->getName();
        $rows = $this->rows($storeIds, $period['start'], $period['end'], $tz);
        $prevRows = $this->rows($storeIds, $period['prev_start'], $period['prev_end'], $tz);

        $kpis = $this->kpis($rows, $now);
        $cmp = $this->comparisonWindow($period, $now);
        if ($cmp === null) {
            $variation = ['total' => null, 'faltas' => null, 'canceladas' => null, 'clientes' => null];
        } else {
            // Período a decorrer: compara só até ao mesmo ponto do período anterior (justo).
            $cur = $this->kpis($rows->filter(fn ($r) => $r->start->lt($cmp['current_end'])), $now);
            $prev = $this->kpis($prevRows->filter(fn ($r) => $r->start->lt($cmp['prev_end'])), $now);
            $variation = [
                'total' => $this->variation($cur['total'], $prev['total']),
                'faltas' => $this->variation($cur['faltas'], $prev['faltas']),
                'canceladas' => $this->variation($cur['canceladas'], $prev['canceladas']),
                'clientes' => $this->variation($cur['clientes'], $prev['clientes']),
            ];
        }

        return [
            'kpis' => $kpis,
            'comparacao' => $cmp === null ? null : $period['prev_label'].($cmp['to_date'] ? ' (até ao mesmo ponto)' : ''),
            'variacao' => $variation,
            'series' => $this->series($rows, $prevRows, $period, $grouping),
            'confirmacao' => $this->confirmation($rows),
            'confirmacao_canal' => $this->confirmationChannel($rows),
            'canal' => $this->channel($rows),
            'estados' => $this->statuses($rows),
            'heatmap' => $this->heatmap($rows),
            'equipa' => $this->team($rows, $storeIds, $now),
            'servicos' => $this->services($storeIds, $period, $cmp),
            'faltas_clientes' => $this->noShowClients($rows),
            'cancelamentos' => $this->cancellations($rows),
            'por_confirmar' => $this->toConfirm($storeIds, $now),
        ];
    }

    /**
     * Marcações do período (exceto anuladas), já no fuso da loja.
     *
     * @param  list<int>  $storeIds
     * @return Collection<int, object>
     */
    private function rows(array $storeIds, Carbon $start, Carbon $end, string $tz): Collection
    {
        if ($storeIds === []) {
            return collect();
        }

        return DB::table('calendar_events')
            ->whereIn('store_id', $storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNull('personal_time_type_id')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', CalendarEvent::STATUS_ANULADO))
            ->whereBetween('start_at', [$this->utc($start), $this->utc($end)])
            ->select([
                'id', 'start_at', 'end_at', 'status', 'user_id', 'client_id', 'marcacao_source',
                'cancellation_evaluated_at', 'avisou_dentro_prazo', 'client_confirmed_channel',
            ])
            ->selectRaw('EXISTS (SELECT 1 FROM bookings WHERE bookings.calendar_event_id = calendar_events.id) as has_booking')
            ->orderBy('start_at')
            ->get()
            ->map(function (object $r) use ($tz): object {
                $start = Carbon::parse($r->start_at, 'UTC')->setTimezone($tz);
                $minutes = 0;
                if ($r->end_at !== null) {
                    $minutes = (int) round(Carbon::parse($r->end_at, 'UTC')->diffInMinutes(Carbon::parse($r->start_at, 'UTC'), true));
                    $minutes = $minutes > 0 && $minutes <= 12 * 60 ? $minutes : 0;
                }
                $status = (string) ($r->status ?? '');

                return (object) [
                    'id' => (int) $r->id,
                    'start' => $start,
                    'minutes' => $minutes,
                    'status' => $status,
                    'user_id' => $r->user_id !== null ? (int) $r->user_id : null,
                    'client_id' => $r->client_id !== null ? (int) $r->client_id : null,
                    'cancelled' => $status === CalendarEvent::STATUS_CANCELADO,
                    'no_show' => $status === CalendarEvent::STATUS_FALTOU,
                    'confirmed_channel' => $r->client_confirmed_channel,
                    'online' => $this->isOnline($r->marcacao_source, (bool) $r->has_booking),
                    'cancelled_at' => $r->cancellation_evaluated_at !== null ? Carbon::parse($r->cancellation_evaluated_at, 'UTC')->setTimezone($tz) : null,
                    'within_notice' => $r->avisou_dentro_prazo === null ? null : (bool) $r->avisou_dentro_prazo,
                ];
            });
    }

    /**
     * Janela de comparação: período fechado → tudo; a decorrer → até agora (e o mesmo tempo no anterior);
     * ainda por começar (ex.: amanhã) → sem comparação.
     *
     * @return array{current_end: Carbon, prev_end: Carbon, to_date: bool}|null
     */
    public function comparisonWindow(array $period, Carbon $now): ?array
    {
        if ($now->lt($period['start'])) {
            return null;
        }
        if ($now->gt($period['end'])) {
            return ['current_end' => $period['end']->copy()->addSecond(), 'prev_end' => $period['prev_end']->copy()->addSecond(), 'to_date' => false];
        }

        $elapsed = (int) $period['start']->diffInSeconds($now);

        return [
            'current_end' => $now->copy(),
            'prev_end' => $period['prev_start']->copy()->addSeconds($elapsed),
            'to_date' => true,
        ];
    }

    private function isOnline(?string $source, bool $hasBooking): bool
    {
        $source = $source !== null ? trim($source) : '';
        if ($source === ActivityLogMarcacaoOrigin::ONLINE) {
            return true;
        }
        if (in_array($source, self::ONLINE_SOURCES_AS_AGENDA, true)) {
            return false;
        }

        return $hasBooking;
    }

    /** @param  Collection<int, object>  $rows */
    private function kpis(Collection $rows, Carbon $now): array
    {
        $valid = $rows->reject(fn ($r) => $r->cancelled);
        $past = $valid->filter(fn ($r) => $r->start->lt($now));
        $noShows = $valid->where('no_show', true)->count();
        $cancelled = $rows->where('cancelled', true)->count();
        $total = $valid->count();
        $done = $past->where('no_show', false)->count();
        $durations = $valid->pluck('minutes')->filter(fn ($m) => $m > 0);

        return [
            'total' => $total,
            'realizadas' => $done,
            'futuras' => $total - $past->count(),
            'faltas' => $noShows,
            'pct_faltas' => $past->count() > 0 ? round($noShows / $past->count() * 100, 1) : 0.0,
            'canceladas' => $cancelled,
            'pct_canceladas' => ($total + $cancelled) > 0 ? round($cancelled / ($total + $cancelled) * 100, 1) : 0.0,
            'clientes' => $valid->pluck('client_id')->filter()->unique()->count(),
            'duracao_media' => $durations->isNotEmpty() ? (int) round($durations->avg()) : null,
            'horas' => round($past->where('no_show', false)->sum('minutes') / 60, 1),
            'pct_online' => $total > 0 ? (int) round($valid->where('online', true)->count() / $total * 100) : 0,
        ];
    }

    private function variation(int|float $current, int|float $previous): ?float
    {
        if ($previous <= 0) {
            return null;
        }

        return round(($current - $previous) / $previous * 100, 1);
    }

    /**
     * Séries por dia/semana/mês: total, realizadas, faltas, canceladas, online — e o período anterior (total)
     * alinhado pela posição (1.º dia com 1.º dia, …).
     *
     * @param  Collection<int, object>  $rows
     * @param  Collection<int, object>  $prevRows
     */
    private function series(Collection $rows, Collection $prevRows, array $period, string $grouping): array
    {
        $buckets = $this->buckets($period['start'], $period['end'], $grouping);
        $prevBuckets = $this->buckets($period['prev_start'], $period['prev_end'], $grouping);

        $metrics = ['total', 'realizadas', 'faltas', 'canceladas', 'online'];
        $data = array_fill_keys($metrics, array_fill(0, count($buckets), 0));
        $prev = array_fill_keys($metrics, array_fill(0, count($buckets), 0));

        $fill = function (Collection $source, array $bucketList, array &$target) use ($grouping): void {
            $index = [];
            foreach ($bucketList as $i => $b) {
                $index[$b['key']] = $i;
            }
            foreach ($source as $r) {
                $i = $index[$this->bucketKey($r->start, $grouping)] ?? null;
                if ($i === null || ! array_key_exists($i, $target['total'])) {
                    continue;
                }
                if ($r->cancelled) {
                    $target['canceladas'][$i]++;

                    continue;
                }
                $target['total'][$i]++;
                if ($r->no_show) {
                    $target['faltas'][$i]++;
                } else {
                    $target['realizadas'][$i]++;
                }
                if ($r->online) {
                    $target['online'][$i]++;
                }
            }
        };

        $fill($rows, $buckets, $data);
        $fill($prevRows, $prevBuckets, $prev);

        return [
            'grouping' => $grouping,
            'categories' => array_map(fn ($b) => $b['label'], $buckets),
            'ranges' => $this->bucketRanges($period['start'], $period['end'], $grouping),
            'data' => $data,
            'prev' => $prev,
        ];
    }

    /** @return list<array{key: string, label: string}> */
    public function buckets(Carbon $start, Carbon $end, string $grouping): array
    {
        $out = [];
        $cursor = match ($grouping) {
            'mes' => $start->copy()->startOfMonth(),
            'semana' => $start->copy()->startOfWeek(CarbonInterface::MONDAY),
            default => $start->copy()->startOfDay(),
        };
        $guard = 0;
        while ($cursor->lte($end) && $guard++ < 2000) {
            $out[] = [
                'key' => $this->bucketKey($cursor, $grouping),
                'label' => match ($grouping) {
                    'mes' => mb_convert_case($cursor->copy()->locale('pt_PT')->translatedFormat('M y'), MB_CASE_TITLE, 'UTF-8'),
                    'semana' => $cursor->format('d/m'),
                    default => $cursor->format('d/m'),
                },
            ];
            match ($grouping) {
                'mes' => $cursor->addMonthNoOverflow()->startOfMonth(),
                'semana' => $cursor->addWeek(),
                default => $cursor->addDay(),
            };
        }

        return $out;
    }

    /**
     * Intervalo de datas de cada barra (o mesmo de buckets()), cortado ao período: para o clique abrir a lista dessa barra.
     *
     * @return list<array{0: string, 1: string}> [desde, ate] em Y-m-d
     */
    public function bucketRanges(Carbon $start, Carbon $end, string $grouping): array
    {
        $out = [];
        foreach ($this->buckets($start, $end, $grouping) as $b) {
            $from = match ($grouping) {
                'mes' => Carbon::parse($b['key'].'-01', $start->getTimezone()),
                default => Carbon::parse($b['key'], $start->getTimezone()),
            };
            $to = match ($grouping) {
                'mes' => $from->copy()->endOfMonth(),
                'semana' => $from->copy()->addDays(6),
                default => $from->copy(),
            };
            $out[] = [max($from->toDateString(), $start->toDateString()), min($to->toDateString(), $end->toDateString())];
        }

        return $out;
    }

    public function bucketKey(Carbon $date, string $grouping): string
    {
        return match ($grouping) {
            'mes' => $date->format('Y-m'),
            'semana' => $date->copy()->startOfWeek(CarbonInterface::MONDAY)->format('Y-m-d'),
            default => $date->format('Y-m-d'),
        };
    }

    /** @param  Collection<int, object>  $rows */
    private function confirmation(Collection $rows): array
    {
        $relevant = $rows->reject(fn ($r) => $r->cancelled || $r->no_show);
        $confirmed = $relevant->filter(fn ($r) => in_array($r->status, self::CONFIRMED, true))->count();
        $total = $relevant->count();
        $pct = $total > 0 ? (int) round($confirmed / $total * 100) : 0;

        return [
            'confirmadas' => $confirmed,
            'nao_confirmadas' => $total - $confirmed,
            'total' => $total,
            'pct_confirmadas' => $pct,
            'pct_nao_confirmadas' => $total > 0 ? 100 - $pct : 0,
        ];
    }

    /**
     * Das confirmadas, por onde a cliente confirmou (link da SMS ou do email).
     * Sem canal: confirmadas pela equipa, terminadas sem confirmação ou anteriores a este registo.
     *
     * @param  Collection<int, object>  $rows
     */
    private function confirmationChannel(Collection $rows): array
    {
        $confirmed = $rows->filter(fn ($r) => in_array($r->status, self::CONFIRMED, true));
        $sms = $confirmed->where('confirmed_channel', BookingSmsActionLink::CHANNEL_SMS)->count();
        $email = $confirmed->where('confirmed_channel', BookingSmsActionLink::CHANNEL_EMAIL)->count();
        $total = $sms + $email;
        $pct = $total > 0 ? (int) round($sms / $total * 100) : 0;

        return [
            'sms' => $sms,
            'email' => $email,
            'total' => $total,
            'sem_canal' => $confirmed->count() - $total,
            'pct_sms' => $pct,
            'pct_email' => $total > 0 ? 100 - $pct : 0,
        ];
    }

    /** @param  Collection<int, object>  $rows */
    private function channel(Collection $rows): array
    {
        $valid = $rows->reject(fn ($r) => $r->cancelled);
        $total = $valid->count();
        $booking = $valid->where('online', true)->count();
        $pct = $total > 0 ? (int) round($booking / $total * 100) : 0;

        return [
            'agenda' => $total - $booking,
            'booking' => $booking,
            'total' => $total,
            'pct_agenda' => $total > 0 ? 100 - $pct : 0,
            'pct_booking' => $pct,
        ];
    }

    /** @param  Collection<int, object>  $rows */
    private function statuses(Collection $rows): array
    {
        $labels = CalendarEvent::statuses();
        $counts = $rows->countBy(fn ($r) => $r->status !== '' ? $r->status : CalendarEvent::STATUS_AGENDADO);
        $out = [];
        foreach ($labels as $status => $label) {
            if ((int) ($counts[$status] ?? 0) > 0) {
                $out[] = ['status' => $status, 'label' => $label, 'total' => (int) $counts[$status]];
            }
        }

        return $out;
    }

    /**
     * Mapa de calor dia da semana × hora de início (marcações não canceladas).
     *
     * @param  Collection<int, object>  $rows
     * @return array{hours: list<int>, days: list<string>, values: list<list<int>>, max: int}
     */
    private function heatmap(Collection $rows): array
    {
        $valid = $rows->reject(fn ($r) => $r->cancelled);
        $days = ['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'];
        if ($valid->isEmpty()) {
            return ['hours' => [], 'days' => $days, 'values' => [], 'max' => 0];
        }

        $hours = $valid->map(fn ($r) => (int) $r->start->format('G'));
        $minH = max(0, min(9, (int) $hours->min()));
        $maxH = min(23, max(19, (int) $hours->max()));
        $hourList = range($minH, $maxH);

        $values = array_fill(0, 7, array_fill(0, count($hourList), 0));
        foreach ($valid as $r) {
            $d = $r->start->dayOfWeekIso - 1;
            $h = (int) $r->start->format('G') - $minH;
            if (isset($values[$d][$h])) {
                $values[$d][$h]++;
            }
        }
        $max = 0;
        foreach ($values as $row) {
            $max = max($max, max($row));
        }

        return ['hours' => $hourList, 'days' => $days, 'values' => $values, 'max' => $max];
    }

    /**
     * Equipa: só técnicas ativas nas lojas do filtro; as restantes ficam em "inativas".
     *
     * @param  Collection<int, object>  $rows
     * @param  list<int>  $storeIds
     */
    private function team(Collection $rows, array $storeIds, Carbon $now): array
    {
        $byUser = $rows->whereNotNull('user_id')->groupBy('user_id');
        $activeAgents = Agent::query()
            ->whereIn('store_id', $storeIds)
            ->where('status', Agent::STATUS_ACTIVE)
            ->get(['user_id', 'name'])
            ->keyBy('user_id');
        $names = DB::table('agents')->whereIn('user_id', $byUser->keys()->all())->pluck('name', 'user_id');
        $userNames = DB::table('users')->whereIn('id', $byUser->keys()->all())->pluck('name', 'id');

        $active = [];
        $inactive = [];
        foreach ($byUser as $userId => $list) {
            $userId = (int) $userId;
            $valid = $list->reject(fn ($r) => $r->cancelled);
            $past = $valid->filter(fn ($r) => $r->start->lt($now));
            $noShows = $valid->where('no_show', true)->count();
            $cancelled = $list->where('cancelled', true)->count();
            $total = $valid->count();
            $row = [
                'user_id' => $userId,
                'nome' => trim((string) ($names[$userId] ?? $userNames[$userId] ?? '—')),
                'total' => $total,
                'faltas' => $noShows,
                'pct_faltas' => $past->count() > 0 ? round($noShows / $past->count() * 100, 1) : 0.0,
                'canceladas' => $cancelled,
                'pct_canceladas' => ($total + $cancelled) > 0 ? round($cancelled / ($total + $cancelled) * 100, 1) : 0.0,
                'horas' => round($past->where('no_show', false)->sum('minutes') / 60, 1),
                'clientes' => $valid->pluck('client_id')->filter()->unique()->count(),
            ];
            if ($activeAgents->has($userId)) {
                $active[] = $row;
            } elseif ($total > 0 || $cancelled > 0) {
                $inactive[] = $row;
            }
        }

        $sort = fn (array $a, array $b) => [$b['total'], $a['nome']] <=> [$a['total'], $b['nome']];
        usort($active, $sort);
        usort($inactive, $sort);

        return ['ativas' => $active, 'inativas' => $inactive];
    }

    /**
     * Serviços mais marcados no período (contagem) e variação face ao período anterior.
     *
     * @param  list<int>  $storeIds
     */
    private function services(array $storeIds, array $period, ?array $cmp): array
    {
        $count = function (Carbon $start, Carbon $end) use ($storeIds): Collection {
            if ($storeIds === []) {
                return collect();
            }

            return DB::table('calendar_event_services')
                ->join('calendar_events', 'calendar_events.id', '=', 'calendar_event_services.calendar_event_id')
                ->join('services', 'services.id', '=', 'calendar_event_services.service_id')
                ->leftJoin('categories', 'categories.id', '=', 'services.category_id')
                ->whereIn('calendar_events.store_id', $storeIds)
                ->where('calendar_events.event_type', CalendarEvent::TYPE_MARCACAO)
                ->whereNull('calendar_events.personal_time_type_id')
                ->whereNotIn('calendar_events.status', [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO])
                ->whereBetween('calendar_events.start_at', [$this->utc($start), $this->utc($end)])
                ->groupBy('services.name', 'categories.name')
                ->selectRaw('services.name as servico, categories.name as categoria, count(*) as total')
                ->orderByDesc('total')
                ->get();
        };

        $current = $count($period['start'], $period['end']);
        $grandTotal = (int) $current->sum('total');
        $key = fn ($r) => $r->servico.'|'.$r->categoria;

        // Variação com a mesma janela dos indicadores (até ao mesmo ponto, se o período decorre).
        $curCmp = collect();
        $prevCmp = collect();
        if ($cmp !== null) {
            $curCmp = ($cmp['to_date'] ? $count($period['start'], $cmp['current_end']) : $current)->keyBy($key);
            $prevCmp = $count($period['prev_start'], $cmp['prev_end']->copy()->subSecond())->keyBy($key);
        }

        return $current->take(10)->map(function ($r) use ($curCmp, $prevCmp, $grandTotal, $key, $cmp) {
            $total = (int) $r->total;
            $variation = null;
            $isNew = false;
            if ($cmp !== null) {
                $prev = (int) ($prevCmp[$key($r)]->total ?? 0);
                $variation = $this->variation((int) ($curCmp[$key($r)]->total ?? 0), $prev);
                $isNew = $prev === 0;
            }

            return [
                'servico' => (string) $r->servico,
                'categoria' => $r->categoria !== null ? (string) $r->categoria : null,
                'total' => $total,
                'pct' => $grandTotal > 0 ? round($total / $grandTotal * 100, 1) : 0.0,
                'variacao' => $variation,
                'novo' => $isNew,
            ];
        })->values()->all();
    }

    /**
     * Clientes com faltas no período (mais faltas primeiro).
     *
     * @param  Collection<int, object>  $rows
     */
    private function noShowClients(Collection $rows): array
    {
        $noShows = $rows->where('no_show', true)->whereNotNull('client_id');
        if ($noShows->isEmpty()) {
            return [];
        }

        $byClient = $noShows->groupBy('client_id')
            ->map(fn ($list, $clientId) => [
                'client_id' => (int) $clientId,
                'faltas' => $list->count(),
                'ultima' => $list->max('start'),
            ])
            ->sortByDesc(fn ($r) => sprintf('%05d-%s', $r['faltas'], $r['ultima']->format('YmdHi')))
            ->take(8);

        $totals = $rows->reject(fn ($r) => $r->cancelled)->whereNotNull('client_id')->countBy('client_id');
        $names = DB::table('clients')->whereIn('id', $byClient->keys()->all())->pluck('name', 'id');

        return $byClient->map(fn ($r) => $r + [
            'nome' => trim((string) ($names[$r['client_id']] ?? '—')),
            'marcacoes' => (int) ($totals[$r['client_id']] ?? $r['faltas']),
        ])->values()->all();
    }

    /** @param  Collection<int, object>  $rows */
    private function cancellations(Collection $rows): array
    {
        $cancelled = $rows->where('cancelled', true);
        $withDate = $cancelled->filter(fn ($r) => $r->cancelled_at !== null);
        $hours = $withDate->map(fn ($r) => max(0, $r->cancelled_at->diffInMinutes($r->start, false)) / 60);
        $evaluated = $cancelled->filter(fn ($r) => $r->within_notice !== null);

        return [
            'total' => $cancelled->count(),
            'antecedencia_media_horas' => $hours->isNotEmpty() ? round($hours->avg(), 1) : null,
            'em_cima_da_hora' => $hours->filter(fn ($h) => $h < 24)->count(),
            'pct_dentro_prazo' => $evaluated->isNotEmpty()
                ? (int) round($evaluated->where('within_notice', true)->count() / $evaluated->count() * 100)
                : null,
        ];
    }

    /**
     * Marcações por confirmar nas próximas 48 horas (independente do período).
     *
     * @param  list<int>  $storeIds
     */
    private function toConfirm(array $storeIds, Carbon $now): array
    {
        if ($storeIds === []) {
            return [];
        }

        $tz = $now->getTimezone()->getName();

        return CalendarEvent::query()
            ->whereIn('store_id', $storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNull('personal_time_type_id')
            ->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', [CalendarEvent::STATUS_AGENDADO, CalendarEvent::STATUS_NOTIFICADO]))
            ->whereBetween('start_at', [$this->utc($now), $this->utc($now->copy()->addHours(48))])
            ->with(['client:id,name,phone', 'user:id,name', 'user.agent:id,user_id,name'])
            ->orderBy('start_at')
            ->limit(30)
            ->get(['id', 'start_at', 'client_id', 'user_id', 'status'])
            ->map(fn (CalendarEvent $e) => [
                'id' => (int) $e->id,
                'inicio' => Carbon::parse($e->start_at)->setTimezone($tz),
                'cliente' => (string) ($e->client?->name ?? '—'),
                'client_id' => $e->client_id,
                'telefone' => (string) ($e->client?->phone ?? ''),
                'tecnica' => (string) ($e->user?->agent?->name ?: ($e->user?->name ?? '—')),
                'estado' => CalendarEvent::statuses()[$e->status ?? CalendarEvent::STATUS_AGENDADO] ?? 'Agendado',
            ])
            ->all();
    }

    private function parseDate(?string $value, \DateTimeZone $tz): ?Carbon
    {
        if ($value === null || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value, $tz)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function utc(Carbon $local): string
    {
        return $local->copy()->utc()->format('Y-m-d H:i:s');
    }
}
