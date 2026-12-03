<?php

namespace App\Services\Dashboard;

use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\Store;
use App\Models\User;
use App\Support\MarcacoesReportEstadoFilter;
use App\Support\StoreBusinessTime;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Página do posto (CRM bloqueado): a loja toda, hoje. Para quem cobre a receção umas horas.
 * - Números de hoje (abrem listas `posto_*` no offcanvas): as mesmas consultas de DashboardDrilldownService.
 * - Quadro por técnica: o que está a fazer agora, quando fica livre e o que vem a seguir.
 * - Amanhã por confirmar.
 * Sem valores em €, contactos ou fichas de clientes; cada marcação abre na agenda.
 */
final class PostoDashboardService
{
    public const NEXT_PER_TECNICA = 4;

    public const AMANHA_LIMIT = 8;

    /** @var array<int, true> Clientes em 1.ª visita (calculado em quadro()). */
    private array $primeiras = [];

    public function __construct(private readonly DashboardDrilldownService $drilldown) {}

    /** @return array<string, mixed> */
    public function build(int $storeId): array
    {
        $now = Carbon::instance(StoreBusinessTime::nowForStore($storeId));
        $today = $now->copy()->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $stores = [$storeId];

        $count = fn (string $metric, Carbon $day) => $this->drilldown->eventsQuery($metric, $stores, $day, $day, $now)->count();

        $amanhaQuery = $this->drilldown->eventsQuery('posto_amanha', $stores, $tomorrow, $tomorrow, $now);
        $amanhaTotal = (clone $amanhaQuery)->count();
        $amanha = $amanhaQuery->with(['client:id,name,birth_date', 'user:id,name', 'eventServiceItems.service.category'])
            ->orderBy('start_at')->orderBy('id')
            ->limit(self::AMANHA_LIMIT)
            ->get()
            ->map(fn (CalendarEvent $e) => $this->item($e, $now->getTimezone()));

        return [
            'storeName' => (string) (Store::query()->whereKey($storeId)->value('name') ?? ''),
            'mesLabel' => $today->copy()->locale('pt_PT')->translatedFormat('F Y'),
            'today' => $today->toDateString(),
            'tomorrow' => $tomorrow->toDateString(),
            'kpis' => [
                'posto_hoje' => $count('posto_hoje', $today),
                'posto_por_chegar' => $count('posto_por_chegar', $today),
                'posto_na_loja' => $count('posto_na_loja', $today),
                'posto_concluidas' => $count('posto_concluidas', $today),
                'posto_faltas' => $count('posto_faltas', $today),
                'posto_amanha' => $amanhaTotal,
            ],
            'quadro' => $this->quadro($storeId, $today, $now),
            'amanha' => $amanha,
            'amanhaTotal' => $amanhaTotal,
        ];
    }

    /**
     * Para a página inicial da receção: "Por chegar", "A decorrer agora", "Canceladas hoje" e o quadro do dia (as mesmas regras do posto).
     *
     * @return array{porChegar: int, aDecorrer: int, canceladas: int, quadro: list<array<string, mixed>>}
     */
    public function rececao(int $storeId): array
    {
        $now = Carbon::instance(StoreBusinessTime::nowForStore($storeId));
        $today = $now->copy()->startOfDay();
        $count = fn (string $metric) => $this->drilldown->eventsQuery($metric, [$storeId], $today, $today, $now)->count();

        return [
            'porChegar' => $count('posto_por_chegar'),
            'aDecorrer' => $count('posto_na_loja'),
            'canceladas' => $count('posto_canceladas'),
            'quadro' => $this->quadro($storeId, $today, $now),
        ];
    }

    /**
     * Página inicial da técnica: "O meu dia" (a coluna dela no quadro, com todas as marcações seguintes)
     * e os números de hoje dela, pelas mesmas regras do posto (filtro `tecnica`).
     *
     * @return array{hoje: int, porChegar: int, concluidas: int, dia: array<string, mixed>}
     */
    public function tecnica(int $storeId, int $userId): array
    {
        $now = Carbon::instance(StoreBusinessTime::nowForStore($storeId));
        $today = $now->copy()->startOfDay();
        $count = fn (string $metric) => $this->drilldown->eventsQuery($metric, [$storeId], $today, $today, $now, ['tecnica' => $userId])->count();

        return [
            'hoje' => $count('posto_hoje'),
            'porChegar' => $count('posto_por_chegar'),
            'concluidas' => $count('posto_concluidas'),
            'dia' => $this->quadro($storeId, $today, $now, $userId, null)[0],
        ];
    }

    /**
     * Uma coluna por técnica: agora (marcação ou pausa), livre até, próximas de hoje.
     *
     * @return list<array<string, mixed>>
     */
    private function quadro(int $storeId, Carbon $today, Carbon $now, ?int $onlyUser = null, ?int $nextLimit = self::NEXT_PER_TECNICA): array
    {
        $tz = $now->getTimezone();
        $dayStartUtc = StoreBusinessTime::toUtcInstant($today->copy()->startOfDay())->format('Y-m-d H:i:s');
        $events = CalendarEvent::query()
            ->where('store_id', $storeId)
            ->when($onlyUser !== null, fn ($q) => $q->where('user_id', $onlyUser))
            ->whereIn('event_type', [CalendarEvent::TYPE_MARCACAO, CalendarEvent::TYPE_TEMPO_PESSOAL])
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO, CalendarEvent::STATUS_FALTOU]))
            ->whereBetween('start_at', [
                $dayStartUtc,
                StoreBusinessTime::toUtcInstant($today->copy()->endOfDay())->format('Y-m-d H:i:s'),
            ])
            ->whereNotNull('user_id')
            ->with(['client:id,name,birth_date', 'eventServiceItems.service.category', 'personalTimeType'])
            ->orderBy('start_at')
            ->get();
        $byUser = $events->groupBy('user_id');
        $this->primeiras = $this->primeirasVisitas($events, $dayStartUtc);

        $agents = Agent::query()
            ->where('store_id', $storeId)
            ->when($onlyUser !== null, fn ($q) => $q->where('user_id', $onlyUser))
            ->activeServiceProviders()
            ->orderBy('agenda_order')
            ->orderBy('name')
            ->get(['id', 'user_id', 'name', 'avatar']);
        $people = $agents->map(fn (Agent $a) => ['user_id' => (int) $a->user_id, 'nome' => (string) $a->name, 'foto' => $this->foto($a->avatar, (int) $a->id)]);
        // Quem tem marcações hoje mas não está na lista de técnicas ativas (ex.: admin que também atende).
        $missing = $byUser->keys()->map(fn ($id) => (int) $id)
            ->when($onlyUser !== null, fn ($c) => $c->push($onlyUser)->unique())
            ->diff($people->pluck('user_id'));
        if ($missing->isNotEmpty()) {
            $names = User::query()->whereIn('id', $missing)->pluck('name', 'id');
            foreach ($missing as $id) {
                $people->push(['user_id' => $id, 'nome' => (string) ($names[$id] ?? '—'), 'foto' => $this->foto(null, $id)]);
            }
        }

        return $people->map(function (array $p) use ($byUser, $now, $tz, $nextLimit) {
            /** @var Collection<int, CalendarEvent> $list */
            $list = $byUser->get($p['user_id'], collect());
            $marcacoes = $list->where('event_type', CalendarEvent::TYPE_MARCACAO);
            $fechada = [CalendarEvent::STATUS_TERMINADO, CalendarEvent::STATUS_COMPLETO];
            $current = $list->first(fn (CalendarEvent $e) => ! in_array($e->status, $fechada, true)
                && $e->start_at->lte($now) && ($e->end_at ?? $e->start_at)->gt($now));
            $upcoming = $list->filter(fn (CalendarEvent $e) => $e->start_at->gt($now))->values();
            $nextMarcacao = $upcoming->firstWhere('event_type', CalendarEvent::TYPE_MARCACAO);

            if ($current !== null) {
                $isPausa = $current->event_type === CalendarEvent::TYPE_TEMPO_PESSOAL;
                $ate = ($current->end_at ?? $current->start_at)->copy()->setTimezone($tz)->format('H:i');
                $estado = $isPausa
                    ? ['label' => 'Em pausa até '.$ate, 'tone' => 'muted']
                    : ['label' => 'Ocupada até '.$ate, 'tone' => 'warning'];
            } elseif ($upcoming->isNotEmpty()) {
                $next = $upcoming->first()->start_at->copy()->setTimezone($tz);
                $min = (int) round($now->diffInMinutes($next, true));
                $estado = ['label' => 'Livre até '.$next->format('H:i').($min > 0 ? ' · '.$this->duracao($min) : ''), 'tone' => 'success'];
            } else {
                $estado = ['label' => 'Livre', 'tone' => 'success'];
            }

            return [
                'user_id' => $p['user_id'],
                'nome' => $p['nome'],
                'foto' => $p['foto'],
                'estado' => $estado,
                'agora' => $current !== null ? $this->item($current, $tz) : null,
                'proximas' => ($nextLimit === null ? $upcoming : $upcoming->take($nextLimit))->map(fn (CalendarEvent $e) => $this->item($e, $tz))->values()->all(),
                'mais' => $nextLimit === null ? 0 : max(0, $upcoming->count() - $nextLimit),
                'total_hoje' => $marcacoes->count(),
                'sem_mais' => $nextMarcacao === null,
            ];
        })
            // Quem tem marcações hoje primeiro; depois as restantes técnicas.
            ->sortBy(fn (array $c) => $c['total_hoje'] > 0 ? 0 : 1)
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function item(CalendarEvent $e, \DateTimeZone|string $tz): array
    {
        $start = $e->start_at->copy()->setTimezone($tz);
        $end = $e->end_at?->copy()->setTimezone($tz);
        $isPausa = $e->event_type === CalendarEvent::TYPE_TEMPO_PESSOAL;
        $status = (string) ($e->status ?? CalendarEvent::STATUS_AGENDADO);

        return [
            'id' => (int) $e->id,
            'hora' => $start->format('H:i'),
            'fim' => $end?->format('H:i'),
            'pausa' => $isPausa,
            'cliente' => $isPausa ? null : ($e->client?->name ?? 'Sem cliente'),
            'tecnica' => $e->relationLoaded('user') ? $e->user?->name : null,
            'servicos' => MarcacoesReportEstadoFilter::eventRowServicesLabel($e),
            'estado' => $isPausa ? 'Pausa' : (CalendarEvent::statuses()[$status] ?? $status),
            'status' => $status,
            'agenda_url' => route('agenda.index', ['event' => $e->id]),
            'primeira' => ! $isPausa && $e->client_id !== null && isset($this->primeiras[(int) $e->client_id]),
            'aniversario' => $fazAnos = ! $isPausa && $this->fazAnos($e->client?->birth_date, $start),
            // "Faz 37 anos" (idade no dia da marcação), como no offcanvas da agenda.
            'aniversario_label' => $fazAnos && $e->client?->birth_date && ($idade = $start->year - (int) $e->client->birth_date->format('Y')) > 0
                ? 'Faz '.$idade.' anos'
                : 'Faz anos',
        ];
    }

    /** A cliente faz anos no dia da marcação (29/02 conta a 28/02 nos anos não bissextos). */
    private function fazAnos(?\DateTimeInterface $birth, Carbon $day): bool
    {
        if ($birth === null) {
            return false;
        }
        $month = (int) $birth->format('n');
        $dayOfMonth = (int) $birth->format('j');
        if ($month === 2 && $dayOfMonth === 29 && ! $day->isLeapYear()) {
            $dayOfMonth = 28;
        }

        return $day->month === $month && $day->day === $dayOfMonth;
    }

    /**
     * Clientes sem nenhuma marcação antes de hoje (canceladas, anuladas e faltas não contam): "1.ª visita".
     *
     * @param  Collection<int, CalendarEvent>  $events
     * @return array<int, true>
     */
    private function primeirasVisitas(Collection $events, string $dayStartUtc): array
    {
        $ids = $events->where('event_type', CalendarEvent::TYPE_MARCACAO)->pluck('client_id')->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $comHistorico = CalendarEvent::query()
            ->whereIn('client_id', $ids)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO, CalendarEvent::STATUS_FALTOU]))
            ->where('start_at', '<', $dayStartUtc)
            ->distinct()
            ->pluck('client_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_fill_keys($ids->diff($comHistorico)->all(), true);
    }

    /** Como no dashboard Equipa: a foto da técnica ou um avatar padrão. */
    private function foto(?string $avatar, int $id): string
    {
        return $avatar
            ? asset('storage/'.$avatar)
            : asset('template/img/avatars/avatar-'.(($id % 9) + 1).'.webp');
    }

    private function duracao(int $min): string
    {
        if ($min < 60) {
            return $min.' min';
        }
        $h = intdiv($min, 60);
        $m = $min % 60;

        return $m > 0 ? $h.'h'.str_pad((string) $m, 2, '0', STR_PAD_LEFT) : $h.'h';
    }
}
