<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\CalendarEventService;
use App\Models\CalendarEventServiceExtra;
use App\Models\Client;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use App\Services\Dashboard\ClientesDashboardService;
use App\Services\Dashboard\FinanceiroDashboardService;
use App\Services\Dashboard\MarcacoesDashboardService;
use App\Services\FinancialDashboardService;
use App\Services\MarcacaoGlueSuggestionsService;
use App\Services\PrestadorDashboardService;
use App\Support\CrmPrivacyLock;
use App\Support\CurrentStore;
use App\Support\MarcacaoMoneyBatch;
use App\Support\StoreBusinessTime;
use App\Support\StoreContextPreference;
use App\Support\WeeklyScheduleWindow;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class DashboardController extends Controller
{
    /** @var list<int>|null */
    private ?array $dashboardStoreIds = null;

    public function __construct(
        private readonly FinancialDashboardService $financialDashboard,
    ) {}

    /**
     * Dashboard Resumo (página inicial do dashboard).
     */
    /** Tabs do Resumo (trocam sem recarregar; o "Ano" e o intervalo personalizado são pedidos ao servidor). */
    public const RESUMO_PERIODS = ['ontem', 'hoje', 'amanha', 'semana', 'mes', 'ano'];

    public function resumo(Request $request, PrestadorDashboardService $prestadorDashboard, MarcacoesDashboardService $periods)
    {
        $user = auth()->user();
        $storeId = current_store_id();

        if ($user instanceof User && $user->isPrestador()) {
            return view('dashboard.prestador', $prestadorDashboard->build($user, $storeId));
        }

        if ($user instanceof User && $user->isRececao()) {
            return view('dashboard.prestador', $prestadorDashboard->buildForStore($storeId, $user));
        }

        if (app(CrmPrivacyLock::class)->isActive()) {
            return view('dashboard.prestador', $prestadorDashboard->buildForStore($storeId, $user));
        }

        $filter = $this->resolveDashboardStoreContext($request);
        $storeId = $this->primaryDashboardStoreId();

        $today = StoreBusinessTime::nowForStore($storeId)->startOfDay();
        $currentYear = $today->year;
        $previousYear = $currentYear - 1;

        $store = Store::query()->find($storeId) ?? current_store()->get();
        $prestadorAgents = $this->ocupacaoPrestadorAgents();
        $prestadorUserIds = $prestadorAgents->pluck('user_id')->filter()->map(fn ($id): int => (int) $id)->values();

        // Período ativo (guardado na sessão do Resumo); as tabs vêm todas calculadas.
        [$periodo, $desde, $ate] = $this->dashboardPeriodInput($request, 'resumo', [...self::RESUMO_PERIODS, 'intervalo'], 'hoje');
        // "Ano" é pesado (≈ +1 s): só é calculado quando é o período ativo; as outras tabs vêm já prontas.
        $bounds = [];
        foreach (self::RESUMO_PERIODS as $key) {
            if ($key !== 'ano' || $periodo === 'ano') {
                $bounds[$key] = $this->resumoPeriodBounds($key, $today);
            }
        }
        $intervalo = $periods->resolvePeriod('intervalo', $desde, $ate, $today->copy());
        if ($periodo === 'intervalo') {
            $bounds['intervalo'] = [$intervalo['start']->copy()->startOfDay(), $intervalo['end']->copy()->endOfDay()];
        }

        $kpiPorPeriodo = $this->resumoKpiPorPeriodo($today, $store, $prestadorAgents, $prestadorUserIds, $bounds);

        $monthLabels = [];
        for ($month = 1; $month <= 12; $month++) {
            $monthLabels[] = Carbon::create($currentYear, $month, 1)
                ->locale('pt_PT')
                ->translatedFormat('M');
        }

        [$vendasAnoAtual, $vendasAnoAnterior] = $this->resumoVendasAnuaisPorMes($currentYear, $previousYear, $today);
        [$atendidosAnoAtual, $atendidosAnoAnterior] = $this->resumoAtendidosAnuaisPorMes($currentYear, $previousYear, $today);

        $clientesContacto = $this->resumoClientesContactoStats();
        $vendasMesCorrente = $this->resumoVendasDiariasDoMes($today);
        $opsPorPeriodo = $this->resumoMarcacoesOpsPorPeriodo($bounds);

        // A barra de período mostra no De/até o intervalo escolhido (ou o mês, por omissão).
        $rangeShown = $periodo === 'intervalo' ? $intervalo : $periods->resolvePeriod('mes', null, null, $today->copy());

        return view('dashboard.resumo', array_merge([
            'activePeriod' => $periodo,
            'period' => ['key' => $periodo, 'start' => $rangeShown['start'], 'end' => $rangeShown['end'], 'label' => $intervalo['label']],
            'groupingRequested' => 'auto',
            'intervaloLabel' => $periodo === 'intervalo' ? $intervalo['label'] : null,
            'kpiPorPeriodo' => $kpiPorPeriodo,
            'opsPorPeriodo' => $opsPorPeriodo,
            'monthLabels' => $monthLabels,
            'vendasAnoAtual' => $vendasAnoAtual,
            'vendasAnoAnterior' => $vendasAnoAnterior,
            'atendidosAnoAtual' => $atendidosAnoAtual,
            'atendidosAnoAnterior' => $atendidosAnoAnterior,
            'currentYear' => $currentYear,
            'previousYear' => $previousYear,
            'clientesContacto' => $clientesContacto,
            'vendasMesCorrente' => $vendasMesCorrente,
            'marcacoesEstaSemana' => $opsPorPeriodo['semana']['ativas'] ?? 0,
            'faltasEstaSemana' => $opsPorPeriodo['semana']['faltas'] ?? 0,
            'marcacoesEsteMes' => $opsPorPeriodo['mes']['ativas'] ?? 0,
            'faltasEsteMes' => $opsPorPeriodo['mes']['faltas'] ?? 0,
            'reportDateWeekStart' => $opsPorPeriodo['semana']['desde'] ?? $today->toDateString(),
            'reportDateWeekEnd' => $opsPorPeriodo['semana']['ate'] ?? $today->toDateString(),
            'reportDateMonthStart' => $opsPorPeriodo['mes']['desde'] ?? $today->toDateString(),
            'reportDateMonthEnd' => $opsPorPeriodo['mes']['ate'] ?? $today->toDateString(),
        ], $this->dashStoreViewData($filter)));
    }

    /**
     * Dashboard Financeiro (receitas, rankings e pré-visualização de comissões/despesas).
     */
    public function financeiro(Request $request, MarcacoesDashboardService $periods, FinanceiroDashboardService $service)
    {
        if ($redirect = $this->redirectPrestadorFromAdminDashboard()) {
            return $redirect;
        }

        $filter = $this->resolveDashboardStoreContext($request);
        $now = StoreBusinessTime::nowForStore($this->primaryDashboardStoreId());

        [$periodo, $desde, $ate] = $this->dashboardPeriodInput($request, 'financeiro');
        $period = $periods->resolvePeriod(
            $periodo,
            $desde,
            $ate,
            $now->copy()->startOfDay(),
        );
        $grouping = $periods->resolveGrouping($request->query('agrupar'), $period['days']);

        return view('dashboard.financeiro', array_merge([
            'period' => $period,
            'grouping' => $grouping,
            'groupingRequested' => in_array($request->query('agrupar'), MarcacoesDashboardService::GROUPINGS, true) ? $request->query('agrupar') : 'auto',
            'fin' => $service->build($filter['store_ids'], $period, $grouping, $now),
        ], $this->dashStoreViewData($filter)));
    }

    /** Equipa do Financeiro (receita, comissões e margem), carregada à parte por ser o cálculo mais pesado. */
    public function financeiroEquipa(Request $request, MarcacoesDashboardService $periods, FinanceiroDashboardService $service)
    {
        if ($redirect = $this->redirectPrestadorFromAdminDashboard()) {
            return $redirect;
        }

        $filter = $this->resolveDashboardStoreContext($request);
        $now = StoreBusinessTime::nowForStore($this->primaryDashboardStoreId());
        [$periodo, $desde, $ate] = $this->dashboardPeriodInput($request, 'financeiro');
        $period = $periods->resolvePeriod(
            $periodo,
            $desde,
            $ate,
            $now->copy()->startOfDay(),
        );

        return view('dashboard.partials.financeiro-equipa', [
            'team' => $service->team($filter['store_ids'], $period, $now),
        ]);
    }

    /**
     * Dashboard Equipa — carga por técnica (marcações, horas, tempo pessoal).
     */
    public function equipa(Request $request, MarcacoesDashboardService $periods)
    {
        if ($redirect = $this->redirectPrestadorFromAdminDashboard()) {
            return $redirect;
        }

        $filter = $this->resolveDashboardStoreContext($request);
        $storeId = $this->primaryDashboardStoreId();
        $store = Store::query()->find($storeId) ?? current_store()->get();
        $today = StoreBusinessTime::nowForStore($storeId)->startOfDay();
        $storeSchedule = $store->normalizedWeeklySchedule();

        // Mesmo filtro de período dos outros dashboards (por omissão: mês; guarda o último escolhido na sessão).
        [$periodo, $desde, $ate] = $this->dashboardPeriodInput($request, 'equipa');
        $period = $periods->resolvePeriod(
            $periodo,
            $desde,
            $ate,
            $today->copy(),
        );

        $agents = Agent::query()
            ->whereIn('store_id', $filter['store_ids'])
            ->activeServiceProviders()
            ->with(['user', 'store'])
            ->orderBy('agenda_order')
            ->orderBy('name')
            ->get();

        $bounds = ['periodo' => [$period['start']->copy()->startOfDay(), $period['end']->copy()->endOfDay()]];
        $cards = $this->equipaBuildCardsByPeriod($agents, $bounds, $storeSchedule, $filter['store_ids'])['periodo'] ?? [];

        $totais = [
            'marcacoes' => array_sum(array_column($cards, 'marcacoes')),
            'concluidas' => array_sum(array_column($cards, 'concluidas')),
            'minutos_marcacao' => array_sum(array_column($cards, 'minutos_marcacao')),
            'minutos_capacidade' => array_sum(array_column($cards, 'minutos_capacidade')),
            'minutos_vagas' => array_sum(array_column($cards, 'minutos_vagas')),
            'minutos_pessoal' => array_sum(array_column($cards, 'minutos_pessoal')),
        ];
        $totais['preenchimento'] = $totais['minutos_capacidade'] > 0
            ? (int) round(min(100, $totais['minutos_marcacao'] / $totais['minutos_capacidade'] * 100))
            : null;
        $totais['horas_marcacao'] = $this->equipaFormatMinutes($totais['minutos_marcacao']);
        $totais['horas_capacidade'] = $this->equipaFormatMinutes($totais['minutos_capacidade']);
        $totais['horas_vagas'] = $this->equipaFormatMinutes($totais['minutos_vagas']);
        $totais['horas_pessoal'] = $this->equipaFormatMinutes($totais['minutos_pessoal']);

        return view('dashboard.equipa', array_merge([
            'period' => $period,
            'groupingRequested' => 'auto',
            'cards' => $cards,
            'totais' => $totais,
        ], $this->dashStoreViewData($filter)));
    }

    /**
     * @param  Collection<int, Agent>  $agents
     * @param  array<string, array{0: Carbon, 1: Carbon}>  $bounds
     * @param  array<string, array{enabled?: bool, start?: string|null, end?: string|null}>  $storeSchedule
     * @param  list<int>  $storeIds
     * @return array<string, list<array<string, mixed>>>
     */
    private function equipaBuildCardsByPeriod(
        Collection $agents,
        array $bounds,
        array $storeSchedule,
        array $storeIds,
    ): array {
        $periodKeys = array_keys($bounds);
        $emptyPeriods = array_fill_keys($periodKeys, []);

        if ($agents->isEmpty()) {
            return $emptyPeriods;
        }

        $coverStart = null;
        $coverEnd = null;
        foreach ($bounds as [$start, $end]) {
            if ($coverStart === null || $start->lt($coverStart)) {
                $coverStart = $start->copy();
            }
            if ($coverEnd === null || $end->gt($coverEnd)) {
                $coverEnd = $end->copy();
            }
        }

        [$coverStartUtc, $coverEndUtc] = $this->ocupacaoUtcQueryBounds($coverStart, $coverEnd);
        /** @var array<string, array{0: Carbon, 1: Carbon}> $boundsUtc */
        $boundsUtc = [];
        foreach ($bounds as $period => [$start, $end]) {
            $boundsUtc[$period] = $this->ocupacaoUtcQueryBounds($start, $end);
        }

        $userIds = $agents->pluck('user_id')->filter()->map(fn ($id): int => (int) $id)->values();
        if ($userIds->isEmpty()) {
            return $emptyPeriods;
        }

        $excluded = [
            CalendarEvent::STATUS_CANCELADO,
            CalendarEvent::STATUS_ANULADO,
            CalendarEvent::STATUS_FALTOU,
        ];

        $marcacoes = $this->calendarEventsQuery($storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNotIn('status', $excluded)
            ->whereIn('user_id', $userIds)
            ->whereBetween('start_at', [$coverStartUtc, $coverEndUtc])
            ->with([
                'eventServiceItems:id,calendar_event_id,duration',
                'eventServiceItems.extras:id,calendar_event_service_id,duration',
            ])
            ->get(['id', 'user_id', 'start_at', 'status']);

        $pessoal = $this->calendarEventsQuery($storeIds)
            ->where('event_type', CalendarEvent::TYPE_TEMPO_PESSOAL)
            ->where(function ($q): void {
                $q->whereNull('status')
                    ->orWhereNotIn('status', [
                        CalendarEvent::STATUS_CANCELADO,
                        CalendarEvent::STATUS_ANULADO,
                    ]);
            })
            ->whereIn('user_id', $userIds)
            ->whereBetween('start_at', [$coverStartUtc, $coverEndUtc])
            ->get(['id', 'user_id', 'start_at', 'end_at']);

        /** @var array<string, array<int, array{marcacoes: int, minutos_marcacao: int, minutos_pessoal: int}>> $agg */
        $agg = [];
        foreach ($periodKeys as $period) {
            foreach ($userIds as $uid) {
                $agg[$period][$uid] = [
                    'marcacoes' => 0,
                    'concluidas' => 0,
                    'minutos_marcacao' => 0,
                    'minutos_pessoal' => 0,
                ];
            }
        }

        $statusConcluidos = [
            CalendarEvent::STATUS_TERMINADO,
            CalendarEvent::STATUS_COMPLETO,
        ];

        foreach ($marcacoes as $event) {
            $startAt = $event->start_at;
            $uid = (int) ($event->user_id ?? 0);
            if ($startAt === null || $uid <= 0 || ! isset($agg[$periodKeys[0]][$uid])) {
                continue;
            }
            $minutes = 0;
            foreach ($event->eventServiceItems ?? [] as $item) {
                $minutes += (int) ($item->duration ?? 0);
                foreach ($item->extras ?? [] as $extra) {
                    $minutes += (int) ($extra->duration ?? 0);
                }
            }
            $status = (string) ($event->status ?? CalendarEvent::STATUS_AGENDADO);
            $isConcluida = in_array($status, $statusConcluidos, true);
            foreach ($boundsUtc as $period => [$pStart, $pEnd]) {
                if ($startAt->betweenIncluded($pStart, $pEnd)) {
                    $agg[$period][$uid]['marcacoes']++;
                    $agg[$period][$uid]['minutos_marcacao'] += $minutes;
                    if ($isConcluida) {
                        $agg[$period][$uid]['concluidas']++;
                    }
                }
            }
        }

        foreach ($pessoal as $event) {
            $startAt = $event->start_at;
            $endAt = $event->end_at;
            $uid = (int) ($event->user_id ?? 0);
            if ($startAt === null || $uid <= 0 || ! isset($agg[$periodKeys[0]][$uid])) {
                continue;
            }
            $minutes = 0;
            if ($endAt !== null) {
                $minutes = max(0, (int) $startAt->diffInMinutes($endAt));
            }
            foreach ($boundsUtc as $period => [$pStart, $pEnd]) {
                if ($startAt->betweenIncluded($pStart, $pEnd)) {
                    $agg[$period][$uid]['minutos_pessoal'] += $minutes;
                }
            }
        }

        $capacityByPeriodByAgent = [];
        foreach ($bounds as $period => [$start, $end]) {
            foreach ($agents as $agent) {
                $uid = (int) ($agent->user_id ?? 0);
                if ($uid <= 0) {
                    continue;
                }
                $agentSchedule = $agent->store?->normalizedWeeklySchedule() ?? $storeSchedule;
                // Capacidade = horário da técnica ∩ loja (sem −1 h almoço; isso só na taxa de ocupação).
                $capacityByPeriodByAgent[$period][$uid] = $this->ocupacaoCapacityMinutesForAgents(
                    $start,
                    $end,
                    collect([$agent]),
                    $agentSchedule,
                    false
                );
            }
        }

        $out = [];
        foreach ($periodKeys as $period) {
            $out[$period] = $agents->map(function (Agent $agent) use ($agg, $period, $capacityByPeriodByAgent): array {
                $uid = (int) ($agent->user_id ?? 0);
                $capacity = (int) ($capacityByPeriodByAgent[$period][$uid] ?? 0);
                $row = $agg[$period][$uid] ?? [
                    'marcacoes' => 0,
                    'concluidas' => 0,
                    'minutos_marcacao' => 0,
                    'minutos_pessoal' => 0,
                ];
                $minMarcacao = (int) $row['minutos_marcacao'];
                $minPessoal = (int) $row['minutos_pessoal'];
                $minVagas = max(0, $capacity - $minMarcacao - $minPessoal);
                $marcacoesCount = (int) $row['marcacoes'];
                $concluidas = (int) $row['concluidas'];
                $porConcluir = max(0, $marcacoesCount - $concluidas);
                $minMedio = $marcacoesCount > 0 ? (int) round($minMarcacao / $marcacoesCount) : 0;

                $pctMarcacao = $capacity > 0 ? (int) round(($minMarcacao / $capacity) * 100) : 0;
                $pctPessoal = $capacity > 0 ? (int) round(($minPessoal / $capacity) * 100) : 0;
                $pctVagas = $capacity > 0 ? (int) round(($minVagas / $capacity) * 100) : 0;
                $minExcesso = max(0, $minMarcacao + $minPessoal - $capacity);
                // Barra = fatias da capacidade (máx. 100%). Se excede, o excesso não entra na barra.
                $barPctMarcacao = min(100, $pctMarcacao);
                $barPctPessoal = min(max(0, 100 - $barPctMarcacao), $pctPessoal);
                $barPctVagas = max(0, 100 - $barPctMarcacao - $barPctPessoal);
                // Preenchimento = % de capacidade ocupada por marcações (alinhado ao segmento verde).
                $preenchimento = (float) $barPctMarcacao;

                $avatarUrl = $agent->avatar
                    ? asset('storage/'.$agent->avatar)
                    : asset('template/img/avatars/avatar-'.((($agent->id % 9) + 1)).'.webp');

                return [
                    'agent_id' => (int) $agent->id,
                    'user_id' => $uid,
                    'name' => $agent->name ?: ($agent->user?->name ?? '—'),
                    'color' => $agent->color ?: '#6c757d',
                    'avatar_url' => $avatarUrl,
                    'marcacoes' => $marcacoesCount,
                    'concluidas' => $concluidas,
                    'por_concluir' => $porConcluir,
                    'minutos_marcacao' => $minMarcacao,
                    'minutos_pessoal' => $minPessoal,
                    'minutos_vagas' => $minVagas,
                    'minutos_excesso' => $minExcesso,
                    'minutos_capacidade' => $capacity,
                    'minutos_medio' => $minMedio,
                    'horas_marcacao' => $this->equipaFormatMinutes($minMarcacao),
                    'horas_pessoal' => $this->equipaFormatMinutes($minPessoal),
                    'horas_vagas' => $this->equipaFormatMinutes($minVagas),
                    'horas_excesso' => $this->equipaFormatMinutes($minExcesso),
                    'horas_capacidade' => $this->equipaFormatMinutes($capacity),
                    'horas_medio' => $this->equipaFormatMinutes($minMedio),
                    'pct_marcacao' => $pctMarcacao,
                    'pct_pessoal' => $pctPessoal,
                    'pct_vagas' => $pctVagas,
                    'bar_pct_marcacao' => $barPctMarcacao,
                    'bar_pct_pessoal' => $barPctPessoal,
                    'bar_pct_vagas' => $barPctVagas,
                    'excede_capacidade' => $minExcesso > 0,
                    'preenchimento' => $preenchimento,
                ];
            })->values()->all();
        }

        return $out;
    }

    private function equipaFormatMinutes(int $minutes): string
    {
        $minutes = max(0, $minutes);
        if ($minutes < 60) {
            return $minutes.' min';
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return $m > 0 ? $h.'h '.$m.'min' : $h.'h';
    }

    /** Formato compacto tipo 29h30min (subtítulo dos KPI de ocupação). */
    private function ocupacaoFormatDurationLabel(int $minutes): string
    {
        $minutes = max(0, $minutes);
        if ($minutes < 60) {
            return $minutes.'min';
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return $m > 0 ? $h.'h'.$m.'min' : $h.'h';
    }

    /**
     * Dashboard Marcações.
     */
    public function marcacoes(Request $request, MarcacoesDashboardService $service)
    {
        if ($redirect = $this->redirectPrestadorFromAdminDashboard()) {
            return $redirect;
        }

        $filter = $this->resolveDashboardStoreContext($request);
        $storeIds = $filter['store_ids'];
        $now = StoreBusinessTime::nowForStore($this->primaryDashboardStoreId());

        [$periodo, $desde, $ate] = $this->dashboardPeriodInput($request, 'marcacoes');
        $period = $service->resolvePeriod(
            $periodo,
            $desde,
            $ate,
            $now->copy()->startOfDay(),
        );
        $grouping = $service->resolveGrouping($request->query('agrupar'), $period['days']);
        $dash = $service->build($storeIds, $period, $grouping, $now);

        return view('dashboard.index', array_merge([
            'period' => $period,
            'grouping' => $grouping,
            'groupingRequested' => in_array($request->query('agrupar'), MarcacoesDashboardService::GROUPINGS, true) ? $request->query('agrupar') : 'auto',
            'dash' => $dash,
        ], $this->dashStoreViewData($filter)));
    }

    /**
     * @return array{0: Carbon, 1: Carbon} Limites inclusivos no fuso da loja.
     */
    private function resumoPeriodBounds(string $period, Carbon $today): array
    {
        return match ($period) {
            'ontem' => [
                $today->copy()->subDay()->startOfDay(),
                $today->copy()->subDay()->endOfDay(),
            ],
            'amanha' => [
                $today->copy()->addDay()->startOfDay(),
                $today->copy()->addDay()->endOfDay(),
            ],
            'semana' => [
                $today->copy()->startOfWeek(),
                $today->copy()->endOfWeek()->endOfDay(),
            ],
            'mes' => [
                $today->copy()->startOfMonth(),
                $today->copy()->endOfMonth()->endOfDay(),
            ],
            'ano' => [
                $today->copy()->startOfYear(),
                $today->copy()->endOfYear()->endOfDay(),
            ],
            default => [
                $today->copy()->startOfDay(),
                $today->copy()->endOfDay(),
            ],
        };
    }

    /**
     * Contagens de marcações por tab do Resumo (total / concluídas / faltas / canceladas).
     *
     * @return array<string, array{total: int, concluidas: int, faltas: int, canceladas: int, ativas: int, desde: string, ate: string}>
     */
    private function resumoMarcacoesOpsPorPeriodo(array $bounds): array
    {
        $periods = array_keys($bounds);

        $first = reset($bounds);
        $coverStart = $first[0]->copy();
        $coverEnd = $first[1]->copy();
        foreach ($bounds as [$start, $end]) {
            if ($start->lt($coverStart)) {
                $coverStart = $start->copy();
            }
            if ($end->gt($coverEnd)) {
                $coverEnd = $end->copy();
            }
        }

        [$coverStartUtc, $coverEndUtc] = $this->ocupacaoUtcQueryBounds($coverStart, $coverEnd);
        /** @var array<string, array{0: Carbon, 1: Carbon}> $boundsUtc */
        $boundsUtc = [];
        foreach ($bounds as $period => [$start, $end]) {
            $boundsUtc[$period] = $this->ocupacaoUtcQueryBounds($start, $end);
        }

        $nowUtc = StoreBusinessTime::nowUtcForStore($this->primaryDashboardStoreId());

        $empty = [
            'total' => 0,
            'concluidas' => 0,
            'faltas' => 0,
            'canceladas' => 0,
            'ativas' => 0,
        ];
        $stats = [];
        foreach ($periods as $period) {
            [$start, $end] = $bounds[$period];
            $stats[$period] = array_merge($empty, [
                'desde' => $start->toDateString(),
                'ate' => $end->toDateString(),
            ]);
        }

        $events = $this->calendarEventsQuery()
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereBetween('start_at', [$coverStartUtc, $coverEndUtc])
            ->get(['id', 'start_at', 'end_at', 'status']);

        foreach ($events as $event) {
            $status = (string) ($event->status ?? CalendarEvent::STATUS_AGENDADO);
            if ($status === CalendarEvent::STATUS_ANULADO) {
                continue;
            }

            $startAt = $event->start_at;
            if ($startAt === null) {
                continue;
            }

            $isFalta = $status === CalendarEvent::STATUS_FALTOU;
            $isCancelada = $status === CalendarEvent::STATUS_CANCELADO;
            $isAtiva = ! $isFalta && ! $isCancelada;
            $passed = ($event->end_at !== null && $event->end_at->lte($nowUtc))
                || ($event->end_at === null && $startAt->lt($nowUtc));
            $isConcluida = in_array($status, [
                CalendarEvent::STATUS_TERMINADO,
                CalendarEvent::STATUS_COMPLETO,
            ], true) || ($isAtiva && $passed);

            foreach ($boundsUtc as $period => [$pStart, $pEnd]) {
                if (! $startAt->betweenIncluded($pStart, $pEnd)) {
                    continue;
                }

                $stats[$period]['total']++;
                if ($isFalta) {
                    $stats[$period]['faltas']++;
                } elseif ($isCancelada) {
                    $stats[$period]['canceladas']++;
                } else {
                    $stats[$period]['ativas']++;
                    if ($isConcluida) {
                        $stats[$period]['concluidas']++;
                    }
                }
            }
        }

        return $stats;
    }

    /**
     * KPIs dos 5 períodos numa passagem (evita 5× pipeline / vendas / ocupação).
     *
     * @param  Collection<int, Agent>  $prestadorAgents
     * @param  Collection<int, int>  $prestadorUserIds
     * @return array<string, array{vendas_previsto: float, vendas_feitas: float, vendas_por_fazer: float, clientes_atendidos: int, taxa_ocupacao: float, horas_preenchidas: string, horas_uteis: string, ocupacao_label: string}>
     */
    private function resumoKpiPorPeriodo(
        Carbon $today,
        Store $store,
        Collection $prestadorAgents,
        Collection $prestadorUserIds,
        array $bounds,
    ): array {
        $periods = array_keys($bounds);

        $first = reset($bounds);
        $coverStart = $first[0]->copy();
        $coverEnd = $first[1]->copy();
        foreach ($bounds as [$start, $end]) {
            if ($start->lt($coverStart)) {
                $coverStart = $start->copy();
            }
            if ($end->gt($coverEnd)) {
                $coverEnd = $end->copy();
            }
        }

        [$coverStartUtc, $coverEndUtc] = $this->ocupacaoUtcQueryBounds($coverStart, $coverEnd);
        /** @var array<string, array{0: Carbon, 1: Carbon}> $boundsUtc */
        $boundsUtc = [];
        foreach ($bounds as $period => [$start, $end]) {
            $boundsUtc[$period] = $this->ocupacaoUtcQueryBounds($start, $end);
        }

        $storeId = $this->primaryDashboardStoreId();
        $nowUtc = StoreBusinessTime::nowUtcForStore($storeId);

        $pipelineEvents = $this->calendarEventsQuery()
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNotIn('status', [
                CalendarEvent::STATUS_CANCELADO,
                CalendarEvent::STATUS_ANULADO,
                CalendarEvent::STATUS_FALTOU,
            ])
            ->whereBetween('start_at', [$coverStartUtc, $coverEndUtc])
            ->with(['eventServiceItems.extras.extra'])
            ->get(['id', 'store_id', 'start_at', 'event_type', 'status']);

        $moneyBatch = new MarcacaoMoneyBatch(
            $pipelineEvents->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            $storeId,
        );

        $pipelineByPeriod = array_fill_keys($periods, ['previsto' => 0.0, 'por_fazer' => 0.0]);
        foreach ($pipelineEvents as $event) {
            $startAt = $event->start_at;
            if ($startAt === null) {
                continue;
            }
            $serviceItems = $event->eventServiceItems ?? collect();
            $subtotal = $moneyBatch->chargeSubtotal($event, $serviceItems);
            $due = $moneyBatch->amountDue((int) $event->id, $subtotal);
            $previsto = max(0.0, $subtotal);
            $porFazer = max(0.0, $due);
            foreach ($boundsUtc as $period => [$pStart, $pEnd]) {
                if ($startAt->betweenIncluded($pStart, $pEnd)) {
                    $pipelineByPeriod[$period]['previsto'] += $previsto;
                    $pipelineByPeriod[$period]['por_fazer'] += $porFazer;
                }
            }
        }

        $vendasByPeriod = array_fill_keys($periods, 0.0);
        $sales = Sale::query()
            ->whereIn('store_id', $this->dashboardStoreIds())
            ->where('status', Sale::STATUS_PAGO)
            ->whereHas('calendarEvent', function ($cq) use ($coverStartUtc, $coverEndUtc): void {
                $cq->whereIn('store_id', $this->dashboardStoreIds())
                    ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                    ->where('status', CalendarEvent::STATUS_COMPLETO)
                    ->whereBetween('start_at', [$coverStartUtc, $coverEndUtc]);
            })
            ->with(['calendarEvent:id,start_at'])
            ->get(['id', 'total', 'calendar_event_id']);

        foreach ($sales as $sale) {
            $startAt = $sale->calendarEvent?->start_at;
            if ($startAt === null) {
                continue;
            }
            $total = (float) $sale->total;
            foreach ($boundsUtc as $period => [$pStart, $pEnd]) {
                if ($startAt->betweenIncluded($pStart, $pEnd)) {
                    $vendasByPeriod[$period] += $total;
                }
            }
        }

        $atendidosByPeriod = array_fill_keys($periods, 0);
        $atendidos = $this->calendarEventsQuery()
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where('status', '!=', CalendarEvent::STATUS_CANCELADO)
            ->whereNotNull('client_id')
            ->whereBetween('start_at', [$coverStartUtc, $coverEndUtc])
            ->alreadyPassed($nowUtc)
            ->get(['id', 'start_at']);

        foreach ($atendidos as $event) {
            $startAt = $event->start_at;
            if ($startAt === null) {
                continue;
            }
            foreach ($boundsUtc as $period => [$pStart, $pEnd]) {
                if ($startAt->betweenIncluded($pStart, $pEnd)) {
                    $atendidosByPeriod[$period]++;
                }
            }
        }

        $numTecnicos = $prestadorAgents->count();
        $ocupacaoByPeriod = array_fill_keys($periods, 0.0);
        $filledMinutesByPeriod = array_fill_keys($periods, 0);
        $capacityMinutesByPeriod = array_fill_keys($periods, 0);
        if ($numTecnicos > 0) {
            $ocupacaoEvents = $this->calendarEventsQuery()
                ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                ->where('status', '!=', CalendarEvent::STATUS_CANCELADO)
                ->whereIn('user_id', $prestadorUserIds)
                ->whereBetween('start_at', [$coverStartUtc, $coverEndUtc])
                ->with(['eventServiceItems:id,calendar_event_id,duration', 'eventServiceItems.extras:id,calendar_event_service_id,duration'])
                ->get(['id', 'start_at']);

            foreach ($ocupacaoEvents as $event) {
                $startAt = $event->start_at;
                if ($startAt === null) {
                    continue;
                }
                $minutes = 0;
                foreach ($event->eventServiceItems ?? [] as $item) {
                    $minutes += (int) ($item->duration ?? 0);
                    foreach ($item->extras ?? [] as $extra) {
                        $minutes += (int) ($extra->duration ?? 0);
                    }
                }
                if ($minutes <= 0) {
                    continue;
                }
                foreach ($boundsUtc as $period => [$pStart, $pEnd]) {
                    if ($startAt->betweenIncluded($pStart, $pEnd)) {
                        $filledMinutesByPeriod[$period] += $minutes;
                    }
                }
            }

            foreach ($periods as $period) {
                [$start, $end] = $bounds[$period];
                $capacityMinutes = $this->ocupacaoCapacityAcrossStores(
                    $start,
                    $end,
                    $prestadorAgents,
                    true
                );
                $capacityMinutesByPeriod[$period] = $capacityMinutes;
                if ($capacityMinutes <= 0) {
                    continue;
                }
                $ocupacaoByPeriod[$period] = round(
                    min(100, ($filledMinutesByPeriod[$period] / $capacityMinutes) * 100),
                    1
                );
            }
        }

        $out = [];
        foreach ($periods as $period) {
            $horasPreenchidas = $this->ocupacaoFormatDurationLabel((int) round($filledMinutesByPeriod[$period]));
            $horasUteis = $this->ocupacaoFormatDurationLabel((int) $capacityMinutesByPeriod[$period]);
            $out[$period] = [
                'vendas_previsto' => round($pipelineByPeriod[$period]['previsto'], 2),
                'vendas_feitas' => round($vendasByPeriod[$period], 2),
                'vendas_por_fazer' => round($pipelineByPeriod[$period]['por_fazer'], 2),
                'clientes_atendidos' => $atendidosByPeriod[$period],
                'taxa_ocupacao' => $ocupacaoByPeriod[$period],
                'horas_preenchidas' => $horasPreenchidas,
                'horas_uteis' => $horasUteis,
                'ocupacao_label' => $horasPreenchidas.' / '.$horasUteis,
            ];
        }

        return $out;
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resumoMonthBounds(int $year, int $month, Carbon $today): array
    {
        $tz = $today->timezoneName;
        $start = Carbon::create($year, $month, 1, 0, 0, 0, $tz)->startOfMonth();

        return [$start, $start->copy()->endOfMonth()->endOfDay()];
    }

    private function resumoVendasEntre(Carbon $start, Carbon $end): float
    {
        return $this->receitaMarcacoesEntre($start, $end);
    }

    /**
     * Pipeline de vendas do período (marcações activas, data da marcação).
     *
     * @return array{previsto: float, por_fazer: float}
     */
    private function resumoVendasPipelineEntre(Carbon $start, Carbon $end): array
    {
        if ($end->lt($start)) {
            return ['previsto' => 0.0, 'por_fazer' => 0.0];
        }

        $storeId = $this->primaryDashboardStoreId();
        [$startUtc, $endUtc] = $this->ocupacaoUtcQueryBounds($start, $end);

        $events = $this->calendarEventsQuery()
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNotIn('status', [
                CalendarEvent::STATUS_CANCELADO,
                CalendarEvent::STATUS_ANULADO,
                CalendarEvent::STATUS_FALTOU,
            ])
            ->whereBetween('start_at', [$startUtc, $endUtc])
            ->with([
                'eventServiceItems.extras.extra',
            ])
            ->get();

        return MarcacaoMoneyBatch::sumPipelineTotals($events);
    }

    /**
     * Vendas pagas por dia no mês corrente (data da marcação).
     *
     * @return array{labels: array<int, string>, data: array<int, float>, month_label: string}
     */
    private function resumoVendasDiariasDoMes(Carbon $today): array
    {
        $start = $today->copy()->startOfMonth();
        $end = $today->copy()->endOfMonth()->endOfDay();
        $tz = $start->timezoneName;
        $storeIds = $this->dashboardStoreIds();
        $startUtc = StoreBusinessTime::toUtcInstant($start->copy()->startOfDay());
        $endUtc = StoreBusinessTime::toUtcInstant($end->copy()->endOfDay());

        $sales = Sale::query()
            ->whereIn('store_id', $storeIds)
            ->where('status', Sale::STATUS_PAGO)
            ->whereHas('calendarEvent', function ($cq) use ($storeIds, $startUtc, $endUtc): void {
                $cq->whereIn('store_id', $storeIds)
                    ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                    ->where('status', CalendarEvent::STATUS_COMPLETO)
                    ->whereBetween('start_at', [$startUtc, $endUtc]);
            })
            ->with('calendarEvent')
            ->get();

        $byDay = [];
        foreach ($sales as $sale) {
            $startAt = $sale->calendarEvent?->start_at;
            if ($startAt === null) {
                continue;
            }

            $day = (int) $startAt->timezone($tz)->day;
            $byDay[$day] = ($byDay[$day] ?? 0.0) + (float) $sale->total;
        }

        $daysInMonth = (int) $start->daysInMonth;
        $labels = [];
        $data = [];
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $labels[] = (string) $day;
            $data[] = round($byDay[$day] ?? 0.0, 2);
        }

        return [
            'labels' => $labels,
            'data' => $data,
            'month_label' => $start->copy()->locale('pt_PT')->translatedFormat('F Y'),
        ];
    }

    private function resumoClientesAtendidosEntre(Carbon $start, Carbon $end): int
    {
        if ($end->lt($start)) {
            return 0;
        }

        $storeId = $this->primaryDashboardStoreId();
        $nowUtc = StoreBusinessTime::nowUtcForStore($storeId);
        [$startUtc, $endUtc] = $this->ocupacaoUtcQueryBounds($start, $end);

        return (int) $this->calendarEventsQuery()
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where('status', '!=', CalendarEvent::STATUS_CANCELADO)
            ->whereNotNull('client_id')
            ->whereBetween('start_at', [$startUtc, $endUtc])
            ->alreadyPassed($nowUtc)
            ->count();
    }

    /**
     * @param  Collection<int, Agent>  $prestadorAgents
     * @param  Collection<int, int>  $prestadorUserIds
     */
    private function resumoTaxaOcupacaoEntre(
        Carbon $start,
        Carbon $end,
        Store $store,
        Collection $prestadorAgents,
        Collection $prestadorUserIds,
    ): float {
        if ($prestadorAgents->isEmpty()) {
            return 0;
        }

        $capacityMinutes = $this->ocupacaoCapacityAcrossStores(
            $start,
            $end,
            $prestadorAgents,
            true
        );
        if ($capacityMinutes <= 0) {
            return 0;
        }

        $filledMinutes = $this->ocupacaoFilledMinutesBetween($start, $end, $prestadorUserIds);

        return round(min(100, ($filledMinutes / $capacityMinutes) * 100), 1);
    }

    /**
     * @return array{total: int, com_telemovel: int, com_email: int, com_aniversario: int}
     */
    private function resumoClientesContactoStats(): array
    {
        $row = Client::forOrganization(current_organization_id())
            ->selectRaw("COUNT(*) as total")
            ->selectRaw("SUM(CASE WHEN phone IS NOT NULL AND phone != '' THEN 1 ELSE 0 END) as com_telemovel")
            ->selectRaw("SUM(CASE WHEN email IS NOT NULL AND email != '' THEN 1 ELSE 0 END) as com_email")
            ->selectRaw('SUM(CASE WHEN birth_date IS NOT NULL THEN 1 ELSE 0 END) as com_aniversario')
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'com_telemovel' => (int) ($row->com_telemovel ?? 0),
            'com_email' => (int) ($row->com_email ?? 0),
            'com_aniversario' => (int) ($row->com_aniversario ?? 0),
        ];
    }

    /**
     * @return array{0: list<float>, 1: list<float>}
     */
    private function resumoVendasAnuaisPorMes(int $currentYear, int $previousYear, Carbon $today): array
    {
        return [
            $this->resumoVendasPorMesDoAno($currentYear, $today),
            $this->resumoVendasPorMesDoAno($previousYear, $today),
        ];
    }

    /**
     * @return list<float>
     */
    private function resumoVendasPorMesDoAno(int $year, Carbon $today): array
    {
        [$start, $end] = $this->resumoMonthBounds($year, 1, $today);
        $end = $this->resumoMonthBounds($year, 12, $today)[1];
        $tz = $today->timezoneName;

        $startUtc = StoreBusinessTime::toUtcInstant($start->copy()->startOfDay());
        $endUtc = StoreBusinessTime::toUtcInstant($end->copy()->endOfDay());

        $sales = Sale::query()
            ->whereIn('store_id', $this->dashboardStoreIds())
            ->where('status', Sale::STATUS_PAGO)
            ->whereHas('calendarEvent', function ($cq) use ($startUtc, $endUtc): void {
                $cq->whereIn('store_id', $this->dashboardStoreIds())
                    ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                    ->where('status', CalendarEvent::STATUS_COMPLETO)
                    ->whereBetween('start_at', [$startUtc, $endUtc]);
            })
            ->with(['calendarEvent:id,start_at'])
            ->get(['id', 'total', 'calendar_event_id']);

        $byMonth = array_fill(1, 12, 0.0);
        foreach ($sales as $sale) {
            $startAt = $sale->calendarEvent?->start_at;
            if ($startAt === null) {
                continue;
            }
            $month = (int) $startAt->timezone($tz)->month;
            if ($month >= 1 && $month <= 12) {
                $byMonth[$month] += (float) $sale->total;
            }
        }

        $out = [];
        for ($m = 1; $m <= 12; $m++) {
            $out[] = round($byMonth[$m], 2);
        }

        return $out;
    }

    /**
     * @return array{0: list<int>, 1: list<int>}
     */
    private function resumoAtendidosAnuaisPorMes(int $currentYear, int $previousYear, Carbon $today): array
    {
        return [
            $this->resumoAtendidosPorMesDoAno($currentYear, $today),
            $this->resumoAtendidosPorMesDoAno($previousYear, $today),
        ];
    }

    /**
     * @return list<int>
     */
    private function resumoAtendidosPorMesDoAno(int $year, Carbon $today): array
    {
        $storeId = $this->primaryDashboardStoreId();
        $nowUtc = StoreBusinessTime::nowUtcForStore($storeId);
        [$start] = $this->resumoMonthBounds($year, 1, $today);
        $end = $this->resumoMonthBounds($year, 12, $today)[1];
        [$startUtc, $endUtc] = $this->ocupacaoUtcQueryBounds($start, $end);
        $tz = $today->timezoneName;

        $events = $this->calendarEventsQuery()
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where('status', '!=', CalendarEvent::STATUS_CANCELADO)
            ->whereNotNull('client_id')
            ->whereBetween('start_at', [$startUtc, $endUtc])
            ->alreadyPassed($nowUtc)
            ->get(['id', 'start_at']);

        $byMonth = array_fill(1, 12, 0);
        foreach ($events as $event) {
            if ($event->start_at === null) {
                continue;
            }
            $month = (int) $event->start_at->timezone($tz)->month;
            if ($month >= 1 && $month <= 12) {
                $byMonth[$month]++;
            }
        }

        $out = [];
        for ($m = 1; $m <= 12; $m++) {
            $out[] = $byMonth[$m];
        }

        return $out;
    }

    /**
     * Receita total entre duas datas baseada em vendas pagas de marcações concluídas.
     */
    private function receitaMarcacoesEntre(Carbon $start, Carbon $end): float
    {
        if ($end->lt($start)) {
            return 0.0;
        }

        $storeIds = $this->dashboardStoreIds();
        $startUtc = StoreBusinessTime::toUtcInstant($start->copy()->startOfDay());
        $endUtc = StoreBusinessTime::toUtcInstant($end->copy()->endOfDay());

        return round((float) Sale::query()
            ->whereIn('store_id', $storeIds)
            ->where('status', Sale::STATUS_PAGO)
            ->whereHas('calendarEvent', function ($cq) use ($storeIds, $startUtc, $endUtc): void {
                $cq->whereIn('store_id', $storeIds)
                    ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                    ->where('status', CalendarEvent::STATUS_COMPLETO)
                    ->whereBetween('start_at', [$startUtc, $endUtc]);
            })
            ->sum('total'), 2);
    }

    /**
     * Dashboard de Imóveis
     */
    public function imoveis()
    {
        if ($redirect = $this->redirectPrestadorFromAdminDashboard()) {
            return $redirect;
        }

        return view('dashboard.imoveis');
    }

    /**
     * Dashboard de Negócios
     */
    public function negocios()
    {
        if ($redirect = $this->redirectPrestadorFromAdminDashboard()) {
            return $redirect;
        }

        return view('dashboard.negocios');
    }

    /**
     * Dashboard de Clientes (métricas baseadas em marcações de serviços)
     */
    public function clientes(Request $request, MarcacoesDashboardService $periods, ClientesDashboardService $service)
    {
        if ($redirect = $this->redirectPrestadorFromAdminDashboard()) {
            return $redirect;
        }

        $filter = $this->resolveDashboardStoreContext($request);
        $now = StoreBusinessTime::nowForStore($this->primaryDashboardStoreId());

        [$periodo, $desde, $ate] = $this->dashboardPeriodInput($request, 'clientes');
        $period = $periods->resolvePeriod(
            $periodo,
            $desde,
            $ate,
            $now->copy()->startOfDay(),
        );
        $grouping = $periods->resolveGrouping($request->query('agrupar'), $period['days']);

        return view('dashboard.clientes', array_merge([
            'period' => $period,
            'grouping' => $grouping,
            'groupingRequested' => in_array($request->query('agrupar'), MarcacoesDashboardService::GROUPINGS, true) ? $request->query('agrupar') : 'auto',
            'cli' => $service->build($filter['store_ids'], (int) current_organization_id(), $period, $grouping, $now),
        ], $this->dashStoreViewData($filter)));
    }

    /**
     * Regras para cálculo de slots (ocupação): duração do slot em minutos.
     */
    private const SLOT_DURATION_MINUTES = 90;

    /** Média de pausa de almoço por técnico/dia (horas úteis = horário da loja − isto). */
    private const OCUPACAO_LUNCH_BREAK_MINUTES = 60;

    /**
     * Dashboard de Ocupação (taxa de ocupação, picos, dias, duração média).
     */
    public function ocupacao(Request $request, MarcacaoGlueSuggestionsService $glueSuggestions, MarcacoesDashboardService $periods)
    {
        if ($redirect = $this->redirectPrestadorFromAdminDashboard()) {
            return $redirect;
        }

        $filter = $this->resolveDashboardStoreContext($request);
        $storeIds = $filter['store_ids'];
        $storeId = $this->primaryDashboardStoreId();
        $gluePeriod = (string) $request->get('glue_period', 'hoje');
        // Cola de vagas: loja primária (agregação multi-loja não aplicável ao serviço actual).
        $glueSuggestionsData = $glueSuggestions->build($storeId, $gluePeriod);

        $store = Store::query()->find($storeId) ?? current_store()->get();
        $tz = $store->bookingTimezone();
        $today = StoreBusinessTime::nowForStore($storeId)->startOfDay();

        // Mesmo filtro de período do Marcações e do Financeiro.
        [$periodo, $desde, $ate] = $this->dashboardPeriodInput($request, 'ocupacao');
        $period = $periods->resolvePeriod(
            $periodo,
            $desde,
            $ate,
            $today->copy(),
        );
        // O período escolhido (as secções abaixo dos indicadores usam-no).
        $periodStart = $period['start']->copy()->setTimezone($tz)->startOfDay();
        $periodEnd = $period['end']->copy()->setTimezone($tz)->endOfDay();
        [$periodStartUtc, $periodEndUtc] = $this->ocupacaoUtcQueryBounds($periodStart, $periodEnd);
        // Indicadores fixos: hoje, esta semana e este mês (como no Financeiro).
        $startOfWeek = $today->copy()->startOfWeek(Carbon::MONDAY);
        $endOfWeek = $startOfWeek->copy()->endOfWeek(Carbon::SUNDAY);
        $startOfCurrentMonth = $today->copy()->startOfMonth();
        $endOfCurrentMonth = $today->copy()->endOfMonth();

        $prestadorAgents = $this->ocupacaoPrestadorAgents();
        $prestadorUserIds = $prestadorAgents->pluck('user_id')->filter()->map(fn ($id): int => (int) $id)->values();
        $numTecnicos = $prestadorAgents->count();
        $storeSchedule = $store->normalizedWeeklySchedule();

        $endOfToday = $today->copy()->endOfDay();
        $capacityMinutesHoje = $this->ocupacaoCapacityAcrossStores($today, $endOfToday, $prestadorAgents, true);
        $capacityMinutesMonth = $this->ocupacaoCapacityAcrossStores($startOfCurrentMonth, $endOfCurrentMonth, $prestadorAgents, true);
        $capacityMinutesWeek = $this->ocupacaoCapacityAcrossStores($startOfWeek, $endOfWeek, $prestadorAgents, true);
        $capacityMinutesPeriodo = $this->ocupacaoCapacityAcrossStores($periodStart, $periodEnd, $prestadorAgents, true);
        $filledMinutesHoje = $this->ocupacaoFilledMinutesBetween($today, $endOfToday, $prestadorUserIds);
        $filledMinutesMonth = $this->ocupacaoFilledMinutesBetween($startOfCurrentMonth, $endOfCurrentMonth, $prestadorUserIds);
        $filledMinutesWeek = $this->ocupacaoFilledMinutesBetween($startOfWeek, $endOfWeek, $prestadorUserIds);
        $filledMinutesPeriodo = $this->ocupacaoFilledMinutesBetween($periodStart, $periodEnd, $prestadorUserIds);
        $taxaOcupacaoPeriodo = $capacityMinutesPeriodo > 0
            ? round(min(100, ($filledMinutesPeriodo / $capacityMinutesPeriodo) * 100), 1)
            : 0;
        $horasOcupacaoPeriodo = $this->ocupacaoFormatDurationLabel((int) round($filledMinutesPeriodo))
            .' / '.$this->ocupacaoFormatDurationLabel($capacityMinutesPeriodo);

        $taxaOcupacaoHoje = $capacityMinutesHoje > 0
            ? round(min(100, ($filledMinutesHoje / $capacityMinutesHoje) * 100), 1)
            : 0;
        $taxaOcupacaoMes = $capacityMinutesMonth > 0
            ? round(min(100, ($filledMinutesMonth / $capacityMinutesMonth) * 100), 1)
            : 0;
        $taxaOcupacaoSemana = $capacityMinutesWeek > 0
            ? round(min(100, ($filledMinutesWeek / $capacityMinutesWeek) * 100), 1)
            : 0;

        $horasOcupacaoHoje = $this->ocupacaoFormatDurationLabel((int) round($filledMinutesHoje))
            .' / '.$this->ocupacaoFormatDurationLabel($capacityMinutesHoje);
        $horasOcupacaoSemana = $this->ocupacaoFormatDurationLabel((int) round($filledMinutesWeek))
            .' / '.$this->ocupacaoFormatDurationLabel($capacityMinutesWeek);
        $horasOcupacaoMes = $this->ocupacaoFormatDurationLabel((int) round($filledMinutesMonth))
            .' / '.$this->ocupacaoFormatDurationLabel($capacityMinutesMonth);

        $marcacoesBase = $this->ocupacaoMarcacoesBase($prestadorUserIds)
            ->whereBetween('start_at', [$periodStartUtc, $periodEndUtc]);

        $porHora = array_fill(0, 24, 0);
        $diasNomes = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
        $porDiaSemana = [];
        foreach (range(0, 6) as $d) {
            $porDiaSemana[$d] = [
                'nome' => $diasNomes[$d],
                'total' => 0,
            ];
        }
        foreach ((clone $marcacoesBase)->pluck('start_at') as $startAt) {
            if (! $startAt) {
                continue;
            }
            $localStart = $startAt->copy()->timezone($tz);
            $porHora[$localStart->hour]++;
            $porDiaSemana[$localStart->dayOfWeek]['total']++;
        }

        $duracaoMediaGeral = CalendarEventService::query()
            ->whereHas('event', function ($q) use ($prestadorUserIds, $periodStartUtc, $periodEndUtc, $storeIds) {
                $q->whereIn('store_id', $storeIds)
                    ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                    ->where('status', '!=', CalendarEvent::STATUS_CANCELADO)
                    ->whereBetween('start_at', [$periodStartUtc, $periodEndUtc])
                    ->whereIn('user_id', $prestadorUserIds);
            })
            ->selectRaw('calendar_event_id, sum(duration) as total_min')
            ->groupBy('calendar_event_id')
            ->get()
            ->avg('total_min');

        $duracaoMediaPorServico = CalendarEventService::query()
            ->whereHas('event', function ($q) use ($prestadorUserIds, $periodStartUtc, $periodEndUtc, $storeIds) {
                $q->whereIn('store_id', $storeIds)
                    ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                    ->where('status', '!=', CalendarEvent::STATUS_CANCELADO)
                    ->whereBetween('start_at', [$periodStartUtc, $periodEndUtc])
                    ->whereIn('user_id', $prestadorUserIds);
            })
            ->join('services', 'calendar_event_services.service_id', '=', 'services.id')
            ->selectRaw('services.id, services.name as service_name, count(*) as qtd, avg(calendar_event_services.duration) as media_min')
            ->groupBy('services.id', 'services.name')
            ->orderByDesc('qtd')
            ->limit(10)
            ->get();

        $ocupacaoPorTecnico = $this->ocupacaoPorTecnico($periodStart, $periodEnd, $store, $prestadorAgents, $prestadorUserIds);
        $slotsMaisVazios = $this->ocupacaoSlotsMaisVazios($periodStart, $periodEnd, $store, $prestadorUserIds, $numTecnicos);

        $totalMarcacoesMes = (clone $marcacoesBase)->count();
        $horasTrabalhoMes = $totalMarcacoesMes > 0 && $duracaoMediaGeral
            ? round(($totalMarcacoesMes * $duracaoMediaGeral) / 60, 1)
            : 0;

        $avgUsefulHoursPerOpenDayPerTech = $this->ocupacaoAvgUsefulHoursPerOpenDay($prestadorAgents, $storeSchedule);

        $shortWeekdayLabels = [
            'mon' => 'Seg',
            'tue' => 'Ter',
            'wed' => 'Qua',
            'thu' => 'Qui',
            'fri' => 'Sex',
            'sat' => 'Sáb',
            'sun' => 'Dom',
        ];
        $storeOpenDaysLabel = collect($storeSchedule)
            ->filter(fn ($day) => (bool) ($day['enabled'] ?? false))
            ->keys()
            ->map(fn (string $key) => $shortWeekdayLabels[$key] ?? $key)
            ->implode(', ');

        $periodLabel = $period['label'];
        $groupingRequested = 'auto';
        $storeHoursLabel = $store->hoursDisplayLabel();
        $ocupacaoTimezoneLabel = $tz;

        return view('dashboard.ocupacao', array_merge(compact(
            'taxaOcupacaoHoje',
            'taxaOcupacaoMes',
            'taxaOcupacaoSemana',
            'horasOcupacaoHoje',
            'horasOcupacaoSemana',
            'horasOcupacaoMes',
            'numTecnicos',
            'porHora',
            'porDiaSemana',
            'duracaoMediaGeral',
            'duracaoMediaPorServico',
            'ocupacaoPorTecnico',
            'slotsMaisVazios',
            'totalMarcacoesMes',
            'horasTrabalhoMes',
            'taxaOcupacaoPeriodo',
            'horasOcupacaoPeriodo',
            'period',
            'groupingRequested',
            'periodLabel',
            'storeHoursLabel',
            'storeOpenDaysLabel',
            'avgUsefulHoursPerOpenDayPerTech',
            'ocupacaoTimezoneLabel',
            'glueSuggestionsData',
            'gluePeriod',
        ), $this->dashStoreViewData($filter)));
    }

    /**
     * @return array{0: Carbon, 1: Carbon} Instantes UTC para comparação com start_at na BD.
     */
    private function ocupacaoUtcQueryBounds(Carbon $startLocal, Carbon $endLocal): array
    {
        return [
            StoreBusinessTime::toUtcInstant($startLocal),
            StoreBusinessTime::toUtcInstant($endLocal),
        ];
    }

    private function ocupacaoPrestadorUserIds(): Collection
    {
        return $this->ocupacaoPrestadorAgents()
            ->pluck('user_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->values();
    }

    /**
     * @return Collection<int, Agent>
     */
    private function ocupacaoPrestadorAgents(): Collection
    {
        return Agent::query()
            ->whereIn('store_id', $this->dashboardStoreIds())
            ->where('status', Agent::STATUS_ACTIVE)
            ->whereHas('user', fn ($q) => $q->whereIn('role', User::serviceProviderRoles()))
            ->with('store')
            ->get(['id', 'user_id', 'store_id', 'name', 'weekly_schedule']);
    }

    /**
     * Capacidade em minutos no intervalo: horário de cada técnica ∩ loja.
     * Com $subtractLunch, desconta a pausa média de almoço por técnica/dia aberto.
     *
     * @param  Collection<int, Agent>  $agents
     * @param  array<string, mixed>  $storeSchedule
     */
    private function ocupacaoCapacityMinutesForAgents(
        Carbon $start,
        Carbon $end,
        Collection $agents,
        array $storeSchedule,
        bool $subtractLunch = false,
    ): int {
        if ($agents->isEmpty()) {
            return 0;
        }

        $total = 0;
        $d = $start->copy()->startOfDay();
        while ($d->lte($end)) {
            $dayKey = WeeklyScheduleWindow::carbonIsoToWeekdayKey($d->dayOfWeekIso);
            foreach ($agents as $agent) {
                $window = WeeklyScheduleWindow::resolveMinutesWindow(
                    $agent->weekly_schedule,
                    $dayKey,
                    $storeSchedule
                );
                if ($window === null) {
                    continue;
                }
                $minutes = max(0, (int) $window[1] - (int) $window[0]);
                if ($subtractLunch && $minutes > 0) {
                    $minutes = max(0, $minutes - self::OCUPACAO_LUNCH_BREAK_MINUTES);
                }
                $total += $minutes;
            }
            $d->addDay();
        }

        return $total;
    }

    /**
     * Média de horas úteis/dia aberto (horário técnica ∩ loja − almoço).
     *
     * @param  Collection<int, Agent>  $agents
     * @param  array<string, mixed>  $storeSchedule
     */
    private function ocupacaoAvgUsefulHoursPerOpenDay(Collection $agents, array $storeSchedule): float
    {
        $samples = [];
        foreach ($agents as $agent) {
            foreach (Agent::WEEKDAY_KEYS as $dayKey) {
                $window = WeeklyScheduleWindow::resolveMinutesWindow(
                    $agent->weekly_schedule,
                    $dayKey,
                    $storeSchedule
                );
                if ($window === null) {
                    continue;
                }
                $minutes = max(0, (int) $window[1] - (int) $window[0]);
                if ($minutes <= 0) {
                    continue;
                }
                $samples[] = max(0, $minutes - self::OCUPACAO_LUNCH_BREAK_MINUTES);
            }
        }

        if ($samples === []) {
            return 0.0;
        }

        return round((array_sum($samples) / count($samples)) / 60, 1);
    }

    private function ocupacaoIsoWeekdayToScheduleKey(int $iso): string
    {
        return WeeklyScheduleWindow::carbonIsoToWeekdayKey($iso);
    }

    private function ocupacaoMarcacoesBase(Collection $prestadorUserIds)
    {
        $query = $this->calendarEventsQuery()
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where('status', '!=', CalendarEvent::STATUS_CANCELADO);

        if ($prestadorUserIds->isEmpty()) {
            return $query->whereRaw('0 = 1');
        }

        return $query->whereIn('user_id', $prestadorUserIds);
    }

    private function ocupacaoFilledMinutesBetween(Carbon $startLocal, Carbon $endLocal, Collection $prestadorUserIds): float
    {
        if ($prestadorUserIds->isEmpty()) {
            return 0;
        }

        [$startUtc, $endUtc] = $this->ocupacaoUtcQueryBounds($startLocal, $endLocal);

        $eventIds = $this->calendarEventsQuery()->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where('status', '!=', CalendarEvent::STATUS_CANCELADO)
            ->whereIn('user_id', $prestadorUserIds)
            ->whereBetween('start_at', [$startUtc, $endUtc])
            ->pluck('id');

        if ($eventIds->isEmpty()) {
            return 0;
        }

        $totalMinutes = CalendarEventService::whereIn('calendar_event_id', $eventIds)->sum('duration');
        $cesIds = CalendarEventService::whereIn('calendar_event_id', $eventIds)->pluck('id');
        $extraMinutes = CalendarEventServiceExtra::whereIn('calendar_event_service_id', $cesIds)->sum('duration');

        return (float) ((int) $totalMinutes + (int) $extraMinutes);
    }

    /**
     * Slots recorrentes (dia da semana + janela horária) com menor taxa de ocupação no período.
     *
     * @return \Illuminate\Support\Collection<int, object{
     *     day_label: string,
     *     time_label: string,
     *     slot_label: string,
     *     total_slots: int,
     *     filled_slots: int,
     *     empty_slots: int,
     *     taxa_ocupacao: float,
     *     taxa_vazio: float,
     *     sort: int
     * }>
     */
    private function ocupacaoSlotsMaisVazios(
        Carbon $startLocal,
        Carbon $endLocal,
        Store $store,
        Collection $prestadorUserIds,
        int $numTecnicos,
        int $limit = 12,
    ): Collection {
        $templates = $this->ocupacaoSlotTemplates($store);
        if ($templates === [] || $numTecnicos <= 0) {
            return collect();
        }

        $tz = $store->bookingTimezone();
        [$startUtc, $endUtc] = $this->ocupacaoUtcQueryBounds($startLocal, $endLocal);

        $agg = [];
        foreach ($templates as $key => $tpl) {
            $agg[$key] = array_merge($tpl, [
                'capacity_minutes' => 0,
                'filled_minutes' => 0,
            ]);
        }

        $periodStart = $startLocal->copy()->timezone($tz)->startOfDay();
        $periodEnd = $endLocal->copy()->timezone($tz)->endOfDay();
        $d = $periodStart->copy();
        while ($d->lte($periodEnd)) {
            $dayKey = $this->ocupacaoIsoWeekdayToScheduleKey($d->dayOfWeekIso);
            foreach ($templates as $key => $tpl) {
                if ($tpl['day_key'] !== $dayKey) {
                    continue;
                }
                $agg[$key]['capacity_minutes'] += self::SLOT_DURATION_MINUTES * $numTecnicos;
            }
            $d->addDay();
        }

        $events = $this->calendarEventsQuery()
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where('status', '!=', CalendarEvent::STATUS_CANCELADO)
            ->whereIn('user_id', $prestadorUserIds)
            ->whereBetween('start_at', [$startUtc, $endUtc])
            ->get(['start_at', 'end_at']);

        foreach ($events as $event) {
            if (! $event->start_at) {
                continue;
            }
            $eventStart = $event->start_at->copy()->timezone($tz);
            $eventEnd = $event->end_at?->copy()->timezone($tz) ?? $eventStart->copy()->addMinutes(self::SLOT_DURATION_MINUTES);

            $dayCursor = $eventStart->copy()->startOfDay();
            while ($dayCursor->lte($eventEnd) && $dayCursor->lte($periodEnd)) {
                if ($dayCursor->gte($periodStart)) {
                    $dayKey = $this->ocupacaoIsoWeekdayToScheduleKey($dayCursor->dayOfWeekIso);
                    foreach ($templates as $key => $tpl) {
                        if ($tpl['day_key'] !== $dayKey) {
                            continue;
                        }
                        $slotStart = $dayCursor->copy()->addMinutes($tpl['start_min']);
                        $slotEnd = $dayCursor->copy()->addMinutes($tpl['end_min']);
                        $overlap = $this->ocupacaoOverlapMinutes($eventStart, $eventEnd, $slotStart, $slotEnd);
                        if ($overlap > 0) {
                            $agg[$key]['filled_minutes'] += $overlap;
                        }
                    }
                }
                $dayCursor->addDay();
            }
        }

        return collect($agg)
            ->map(function (array $row) use ($numTecnicos) {
                $capacityMinutes = (int) ($row['capacity_minutes'] ?? 0);
                if ($capacityMinutes <= 0) {
                    return null;
                }

                $filledMinutes = min($capacityMinutes, (int) ($row['filled_minutes'] ?? 0));
                $totalSlots = (int) ceil($capacityMinutes / self::SLOT_DURATION_MINUTES);
                $filledSlots = (int) min($totalSlots, ceil($filledMinutes / self::SLOT_DURATION_MINUTES));
                $emptySlots = max(0, $totalSlots - $filledSlots);
                $taxaOcupacao = round(min(100, ($filledMinutes / $capacityMinutes) * 100), 1);

                return (object) [
                    'day_label' => $row['day_label'],
                    'time_label' => $row['time_label'],
                    'slot_label' => $row['day_label'].' '.$row['time_label'],
                    'total_slots' => $totalSlots,
                    'filled_slots' => $filledSlots,
                    'empty_slots' => $emptySlots,
                    'taxa_ocupacao' => $taxaOcupacao,
                    'taxa_vazio' => round(100 - $taxaOcupacao, 1),
                    'sort' => $row['sort'],
                ];
            })
            ->filter()
            ->sortBy([
                ['taxa_ocupacao', 'asc'],
                ['sort', 'asc'],
            ])
            ->take($limit)
            ->values();
    }

    /**
     * @return array<string, array{key: string, day_key: string, day_label: string, start_min: int, end_min: int, time_label: string, sort: int}>
     */
    private function ocupacaoSlotTemplates(Store $store): array
    {
        $schedule = $store->normalizedWeeklySchedule();
        $shortWeekdayLabels = [
            'mon' => 'Seg',
            'tue' => 'Ter',
            'wed' => 'Qua',
            'thu' => 'Qui',
            'fri' => 'Sex',
            'sat' => 'Sáb',
            'sun' => 'Dom',
        ];
        $templates = [];

        foreach (Agent::WEEKDAY_KEYS as $index => $dayKey) {
            $day = $schedule[$dayKey] ?? ['enabled' => false, 'start' => '09:00', 'end' => '20:00'];
            if (! ($day['enabled'] ?? false)) {
                continue;
            }

            $startMin = Agent::timeStringToMinutes($day['start'] ?? '09:00');
            $endMin = Agent::timeStringToMinutes($day['end'] ?? '20:00');
            $slotCount = (int) floor(max(0, $endMin - $startMin) / self::SLOT_DURATION_MINUTES);

            for ($i = 0; $i < $slotCount; $i++) {
                $slotStart = $startMin + ($i * self::SLOT_DURATION_MINUTES);
                $slotEnd = $slotStart + self::SLOT_DURATION_MINUTES;
                $key = $dayKey.'_'.$slotStart;
                $templates[$key] = [
                    'key' => $key,
                    'day_key' => $dayKey,
                    'day_label' => $shortWeekdayLabels[$dayKey] ?? $dayKey,
                    'start_min' => $slotStart,
                    'end_min' => $slotEnd,
                    'time_label' => $this->ocupacaoMinutesToTime($slotStart).'–'.$this->ocupacaoMinutesToTime($slotEnd),
                    'sort' => ($index * 10_000) + $slotStart,
                ];
            }
        }

        return $templates;
    }

    private function ocupacaoMinutesToTime(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    private function ocupacaoOverlapMinutes(Carbon $aStart, Carbon $aEnd, Carbon $bStart, Carbon $bEnd): int
    {
        $start = max($aStart->getTimestamp(), $bStart->getTimestamp());
        $end = min($aEnd->getTimestamp(), $bEnd->getTimestamp());
        if ($end <= $start) {
            return 0;
        }

        return (int) floor(($end - $start) / 60);
    }

    /**
     * @param  Collection<int, Agent>  $prestadorAgents
     * @param  Collection<int, int>  $prestadorUserIds
     */
    private function ocupacaoPorTecnico(
        Carbon $startLocal,
        Carbon $endLocal,
        Store $store,
        Collection $prestadorAgents,
        Collection $prestadorUserIds,
    ): Collection {
        if ($prestadorAgents->isEmpty()) {
            return collect();
        }

        [$startUtc, $endUtc] = $this->ocupacaoUtcQueryBounds($startLocal, $endLocal);
        $storeSchedule = $store->normalizedWeeklySchedule();
        $agentsByUserId = $prestadorAgents->keyBy(fn (Agent $a): int => (int) $a->user_id);

        $filledByUser = CalendarEventService::query()
            ->join('calendar_events', 'calendar_event_services.calendar_event_id', '=', 'calendar_events.id')
            ->whereIn('calendar_events.store_id', $this->dashboardStoreIds())
            ->where('calendar_events.event_type', CalendarEvent::TYPE_MARCACAO)
            ->where('calendar_events.status', '!=', CalendarEvent::STATUS_CANCELADO)
            ->whereBetween('calendar_events.start_at', [$startUtc, $endUtc])
            ->whereIn('calendar_events.user_id', $prestadorUserIds)
            ->selectRaw('calendar_events.user_id, sum(calendar_event_services.duration) as total_min')
            ->groupBy('calendar_events.user_id')
            ->get()
            ->keyBy('user_id');

        $users = User::whereIn('id', $prestadorUserIds)->get()->keyBy('id');

        return $prestadorUserIds->map(function ($userId) use ($filledByUser, $agentsByUserId, $storeSchedule, $startLocal, $endLocal, $users) {
            $userId = (int) $userId;
            $agent = $agentsByUserId->get($userId);
            $agentSchedule = $agent instanceof Agent
                ? ($agent->store?->normalizedWeeklySchedule() ?? $storeSchedule)
                : $storeSchedule;
            $capacityMinutes = $agent instanceof Agent
                ? $this->ocupacaoCapacityMinutesForAgents(
                    $startLocal,
                    $endLocal,
                    collect([$agent]),
                    $agentSchedule,
                    true
                )
                : 0;
            $row = $filledByUser->get($userId);
            $totalMin = $row ? (int) $row->total_min : 0;
            $taxa = $capacityMinutes > 0
                ? round(min(100, ($totalMin / $capacityMinutes) * 100), 1)
                : 0;

            return (object) [
                'user_id' => $userId,
                'name' => $agent?->name ?: ($users->get($userId)?->name ?? 'N/A'),
                'filled_hours' => $this->ocupacaoFormatDurationLabel($totalMin),
                'total_hours' => $this->ocupacaoFormatDurationLabel($capacityMinutes),
                'filled_minutes' => $totalMin,
                'total_minutes' => $capacityMinutes,
                'taxa' => $taxa,
            ];
        })->sortByDesc('taxa')->values();
    }

    /**
     * Método antigo para páginas do template (mantido para compatibilidade)
     */
    public function page($page)
    {
        $allowedPages = [
            'index',
            'apps-calendar',
            'apps-chat',
            'apps-email',
            'apps-hr-add-leave',
            'apps-hr-attendance',
            'apps-hr-employee-leave',
            'apps-hr-employee-list',
            'apps-hr-holidays',
            'apps-hr-leave',
            'apps-hr-main-attendance',
            'apps-hr-payroll-employee-salary',
            'apps-hr-payroll-payslip',
            'apps-hr-performance',
            'apps-kanban',
            'apps-prodcast-audience-analytics',
            'apps-prodcast-episode-manage',
            'apps-prodcast-list',
            'apps-real-estate-add-property',
            'apps-real-estate-agents',
            'apps-real-estate-clinets',
            'apps-real-estate-property-details',
            'apps-real-estate-property-list',
            'auth-email-verify',
            'auth-forgot-password',
            'auth-reset-password',
            'auth-signin',
            'auth-signout',
            'auth-signup',
            'auth-two-step-verify',
            'chart-apex-line',
            'chart-js-chart',
            'coming-soon',
            'dashboard-fitness',
            'dashboard-prodcast',
            'dashboard-real-estate',
            'echart-chart',
            'error',
            'google-maps',
            'icons-bootstrap',
            'icons-lucide',
            'icons-remix',
            'maps-leaflet',
            'maps-vector',
            'not-authorize',
            'pages-billing-subscription',
            'pages-blog-create',
            'pages-blog-details',
            'pages-blog-list',
            'pages-faqs',
            'pages-pricing',
            'pages-privacy-policy',
            'pages-profile',
            'pages-starter',
            'pages-terms-conditions',
            'pages-timeline',
            'ui-accordions',
            'ui-advance-swiper',
            'ui-alerts',
            'ui-avatars',
            'ui-badges',
            'ui-block',
            'ui-breadcrumbs',
            'ui-button-group',
            'ui-buttons',
            'ui-card',
            'ui-carousel',
            'ui-cookie',
            'ui-date-picker',
            'ui-draggable-cards',
            'ui-dropdowns',
            'ui-floating-labels',
            'ui-form-advanced',
            'ui-form-checkboxs-radios',
            'ui-form-editor',
            'ui-form-elements',
            'ui-form-file-uploads',
            'ui-form-input-group',
            'ui-form-input-masks',
            'ui-form-input-spin',
            'ui-form-layout',
            'ui-form-range',
            'ui-form-select',
            'ui-form-validation',
            'ui-form-wizards',
            'ui-images-figures',
            'ui-links',
            'ui-list',
            'ui-media-player',
            'ui-modal',
            'ui-offcanvas',
            'ui-pagination',
            'ui-placeholders',
            'ui-popover',
            'ui-progress',
            'ui-ratings',
            'ui-ribbons',
            'ui-scrollspy',
            'ui-separator',
            'ui-sortable-js',
            'ui-spinner',
            'ui-sweetalert2',
            'ui-tables-basic',
            'ui-tables-datatables',
            'ui-tables-gridjs',
            'ui-tables-listjs',
            'ui-tabs',
            'ui-tagify',
            'ui-toast',
            'ui-tooltips',
            'ui-tour',
            'ui-treeview',
            'ui-typography',
            'ui-utilities',
            'under-maintenance',
        ];

        if (in_array($page, $allowedPages) && view()->exists($page)) {
            return view($page);
        }

        abort(404);
    }

    private function redirectPrestadorFromAdminDashboard(): ?\Illuminate\Http\RedirectResponse
    {
        $user = auth()->user();
        if ($user instanceof User && ($user->isPrestador() || $user->isRececao())) {
            return redirect()->route('dashboard');
        }

        return null;
    }

    /**
     * @return array{store_id: ?int, scope: string, store_ids: list<int>}
     */
    private function resolveDashboardStoreContext(Request $request): array
    {
        $user = auth()->user();
        $filter = StoreContextPreference::resolveFilter($user, $request, true);
        if ($filter['store_id'] !== null) {
            StoreContextPreference::persist($request, $filter['store_id']);
            $store = Store::query()->find($filter['store_id']);
            if ($store) {
                app(CurrentStore::class)->set($store);
            }
        } else {
            StoreContextPreference::persistAll($request);
        }
        $this->dashboardStoreIds = $filter['store_ids'];

        return $filter;
    }

    /**
     * @return list<int>
     */
    private function dashboardStoreIds(): array
    {
        return $this->dashboardStoreIds ?? [(int) current_store_id()];
    }

    private function primaryDashboardStoreId(): int
    {
        return (int) ($this->dashboardStoreIds()[0] ?? current_store_id());
    }

    /**
     * @param  list<int>|null  $storeIds
     */
    private function calendarEventsQuery(?array $storeIds = null): Builder
    {
        return CalendarEvent::query()->whereIn('store_id', $storeIds ?? $this->dashboardStoreIds());
    }

    /** Guarda a tab ativa do Resumo (as tabs trocam no browser, sem recarregar). */
    public function resumoPeriodo(Request $request)
    {
        $periodo = (string) $request->input('periodo', '');
        if (in_array($periodo, self::RESUMO_PERIODS, true)) {
            $request->session()->put(self::DASHBOARD_PERIOD_SESSION_KEY.'.resumo', [$periodo, null, null]);
        }

        return response()->noContent();
    }

    /** Sessão: último período escolhido em cada dashboard (dashboard.periodo.<dashboard>). */
    private const DASHBOARD_PERIOD_SESSION_KEY = 'dashboard.periodo';

    /**
     * Período pedido (periodo, desde, ate). Sem "periodo" no URL usa o último guardado na sessão
     * para esse dashboard; por omissão, o mês corrente (no Resumo, hoje).
     *
     * @param  list<string>  $allowed  períodos aceites (o Resumo também tem "ontem")
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private function dashboardPeriodInput(Request $request, string $dashboard, array $allowed = MarcacoesDashboardService::PERIODS, string $default = 'mes'): array
    {
        $key = self::DASHBOARD_PERIOD_SESSION_KEY.'.'.$dashboard;
        $periodo = (string) $request->query('periodo', '');
        if (in_array($periodo, $allowed, true)) {
            $input = [
                $periodo,
                $periodo === 'intervalo' ? $request->query('desde') : null,
                $periodo === 'intervalo' ? $request->query('ate') : null,
            ];
            $request->session()->put($key, $input);

            return $input;
        }

        $saved = $request->session()->get($key);
        if (is_array($saved) && in_array($saved[0] ?? null, $allowed, true)) {
            return [(string) $saved[0], $saved[1] ?? null, $saved[2] ?? null];
        }

        return [$default, null, null];
    }

    /**
     * @param  array{store_id: ?int, scope: string, store_ids: list<int>}  $filter
     * @return array{dashStoreFilter: array, dashStoreSelected: int|string}
     */
    private function dashStoreViewData(array $filter): array
    {
        return [
            'dashStoreFilter' => $filter,
            'dashStoreSelected' => $filter['store_id'] ?? StoreContextPreference::SCOPE_ALL,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resumoOpsKpisAcrossStores(PrestadorDashboardService $prestadorDashboard, ?User $user): array
    {
        $storeIds = $this->dashboardStoreIds();
        $sumKeys = ['marcacoesHoje', 'faltasHoje', 'marcacoesEstaSemana', 'marcacoesEsteMes'];
        $merged = null;

        foreach ($storeIds as $sid) {
            $part = $prestadorDashboard->buildForStore((int) $sid, $user);
            if ($merged === null) {
                $merged = $part;

                continue;
            }
            foreach ($sumKeys as $key) {
                $merged[$key] = (int) ($merged[$key] ?? 0) + (int) ($part[$key] ?? 0);
            }
        }

        return $merged ?? $prestadorDashboard->buildForStore($this->primaryDashboardStoreId(), $user);
    }

    /**
     * @param  Collection<int, Agent>  $agents
     */
    private function ocupacaoCapacityAcrossStores(
        Carbon $start,
        Carbon $end,
        Collection $agents,
        bool $subtractLunch = false,
    ): int {
        if ($agents->isEmpty()) {
            return 0;
        }

        $total = 0;
        $byStore = $agents->groupBy(fn (Agent $a): int => (int) $a->store_id);
        foreach ($byStore as $sid => $storeAgents) {
            $store = $storeAgents->first()?->store
                ?? Store::query()->find((int) $sid);
            if (! $store instanceof Store) {
                continue;
            }
            $total += $this->ocupacaoCapacityMinutesForAgents(
                $start,
                $end,
                $storeAgents,
                $store->normalizedWeeklySchedule(),
                $subtractLunch
            );
        }

        return $total;
    }

}
