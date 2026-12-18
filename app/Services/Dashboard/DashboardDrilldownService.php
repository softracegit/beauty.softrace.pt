<?php

namespace App\Services\Dashboard;

use App\Models\Agent;
use App\Models\BookingSmsActionLink;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Support\ActivityLogMarcacaoOrigin;
use App\Support\BookingLinkOrigin;
use App\Support\MarcacaoMoneyBatch;
use App\Support\MarcacaoTerminalReasons;
use App\Support\MarcacoesReportEstadoFilter;
use App\Support\StoreBusinessTime;
use App\Support\TerminalReasonCatalog;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Dashboards → "números clicáveis": a lista que está por trás de cada número.
 *
 * Cada métrica replica a regra do número que a abre (para a contagem bater certo):
 * - Resumo (`DashboardController::resumoMarcacoesOpsPorPeriodo`): marcacoes_todas, ativas, concluidas, faltas, canceladas;
 *   "Clientes atendidos" (`resumoKpiPorPeriodo`): resumo_atendidos (conta marcações, como o número);
 *   dados em falta (`resumoClientesContactoStats`): sem_telemovel, sem_email, sem_aniversario.
 * - Marcações (`MarcacoesDashboardService`): marcacoes, realizadas, futuras, faltas, canceladas, clientes;
 *   confirmadas / nao_confirmadas (`confirmation`), confirmadas_sms / confirmadas_email (`confirmationChannel`), canal_agenda / canal_booking (`channel`), servico (`services`);
 *   tabela Equipa = as mesmas métricas com o filtro `tecnica`;
 *   secção Cancelamentos e Faltas = cancelamentos (filtros `canal`, `motivo`, `quem`), cancelamentos_24h, cancelamentos_prazo, correcoes, faltas com `motivo`,
 *   faltas_clientes / faltas_repetentes; origem do booking = link_geral, link_tecnica (filtro `agente` = agents.id; 0 = removida), link_sem_registo.
 * - Financeiro: canceladas_* (ReceitaPerdidaService), por_receber (Pendentes, `pipeline`).
 * - Clientes (`ClientesDashboardService`): clientes_atendidos, clientes_novos, clientes_recorrentes.
 * - Equipa: retorno_novos / retorno_voltaram / retorno_aguardar (EquipaRetornoService),
 *   rebooking_visitas (EquipaProdutividadeService) — com `tecnica`.
 * Datas `desde`/`ate` são dias no fuso da loja (inclusivos). Filtros: `tecnica` (user_id; 0 = sem técnica),
 * `servico` + `categoria` (nomes, como no cartão "Serviços mais marcados").
 *
 * Linhas genéricas: date/time/weekday (opcionais), name + client_id, lines (detalhe), pill [label, tone], amount.
 */
final class DashboardDrilldownService
{
    /** Máximo de linhas no offcanvas (o resto fica para o relatório / exportação). */
    public const LIMIT = 50;

    /** Máximo de linhas numa exportação CSV. */
    public const EXPORT_LIMIT = 20000;

    /** @var array<string, array{title: string, unit: string, kind: string}> */
    public const METRICS = [
        'marcacoes_todas' => ['title' => 'Total de marcações', 'unit' => 'marcações', 'kind' => 'events'],
        'marcacoes' => ['title' => 'Marcações', 'unit' => 'marcações', 'kind' => 'events'],
        'ativas' => ['title' => 'Marcações (sem faltas nem canceladas)', 'unit' => 'marcações', 'kind' => 'events'],
        'concluidas' => ['title' => 'Marcações já concluídas', 'unit' => 'marcações', 'kind' => 'events'],
        'realizadas' => ['title' => 'Marcações realizadas', 'unit' => 'marcações', 'kind' => 'events'],
        'futuras' => ['title' => 'Marcações por realizar', 'unit' => 'marcações', 'kind' => 'events'],
        'faltas' => ['title' => 'Faltas', 'unit' => 'faltas', 'kind' => 'events'],
        'canceladas' => ['title' => 'Marcações canceladas', 'unit' => 'canceladas', 'kind' => 'events'],
        'cancelamentos' => ['title' => 'Cancelamentos', 'unit' => 'cancelamentos', 'kind' => 'events'],
        'cancelamentos_24h' => ['title' => 'Canceladas pelo cliente com menos de 24 h', 'unit' => 'cancelamentos', 'kind' => 'events'],
        'cancelamentos_prazo' => ['title' => 'Canceladas pelo cliente dentro do prazo', 'unit' => 'cancelamentos', 'kind' => 'events'],
        'correcoes' => ['title' => 'Correções da agenda', 'unit' => 'correções', 'kind' => 'events'],
        'faltas_clientes' => ['title' => 'Clientes com faltas', 'unit' => 'clientes', 'kind' => 'clients_faltas'],
        'faltas_repetentes' => ['title' => 'Clientes com 2 ou mais faltas', 'unit' => 'clientes', 'kind' => 'clients_faltas'],
        'canceladas_fora_prazo' => ['title' => 'Canceladas fora do prazo', 'unit' => 'canceladas', 'kind' => 'events'],
        'canceladas_com_aviso' => ['title' => 'Canceladas com aviso', 'unit' => 'canceladas', 'kind' => 'events'],
        'canceladas_sem_info' => ['title' => 'Canceladas sem registo do prazo', 'unit' => 'canceladas', 'kind' => 'events'],
        'confirmadas' => ['title' => 'Marcações confirmadas', 'unit' => 'marcações', 'kind' => 'events'],
        'confirmadas_sms' => ['title' => 'Marcações confirmadas por SMS', 'unit' => 'marcações', 'kind' => 'events'],
        'confirmadas_email' => ['title' => 'Marcações confirmadas por email', 'unit' => 'marcações', 'kind' => 'events'],
        'nao_confirmadas' => ['title' => 'Marcações não confirmadas', 'unit' => 'marcações', 'kind' => 'events'],
        'canal_agenda' => ['title' => 'Marcações pela agenda', 'unit' => 'marcações', 'kind' => 'events'],
        'canal_booking' => ['title' => 'Marcações pelo booking', 'unit' => 'marcações', 'kind' => 'events'],
        'link_geral' => ['title' => 'Marcações pelo link geral', 'unit' => 'marcações', 'kind' => 'events'],
        'link_tecnica' => ['title' => 'Marcações pelos links das técnicas', 'unit' => 'marcações', 'kind' => 'events'],
        'link_sem_registo' => ['title' => 'Marcações do booking sem registo do link', 'unit' => 'marcações', 'kind' => 'events'],
        'servico' => ['title' => 'Marcações do serviço', 'unit' => 'marcações', 'kind' => 'events'],
        'resumo_atendidos' => ['title' => 'Clientes atendidos', 'unit' => 'marcações', 'kind' => 'events'],
        'por_receber' => ['title' => 'Por receber', 'unit' => 'marcações', 'kind' => 'por_receber'],
        // Financeiro → barra "Por faturar" do gráfico: como Por receber, mas também as marcações futuras.
        'por_faturar' => ['title' => 'Por faturar', 'unit' => 'marcações', 'kind' => 'por_receber'],
        'clientes' => ['title' => 'Clientes com marcação', 'unit' => 'clientes', 'kind' => 'clients_period'],
        'clientes_atendidos' => ['title' => 'Clientes atendidos', 'unit' => 'clientes', 'kind' => 'clientes_dash'],
        'clientes_novos' => ['title' => 'Clientes novos', 'unit' => 'clientes', 'kind' => 'clientes_dash'],
        'clientes_recorrentes' => ['title' => 'Clientes recorrentes', 'unit' => 'clientes', 'kind' => 'clientes_dash'],
        'sem_telemovel' => ['title' => 'Clientes sem telemóvel', 'unit' => 'clientes', 'kind' => 'missing'],
        'sem_email' => ['title' => 'Clientes sem email', 'unit' => 'clientes', 'kind' => 'missing'],
        'sem_aniversario' => ['title' => 'Clientes sem data de aniversário', 'unit' => 'clientes', 'kind' => 'missing'],
        // Gráficos clicáveis: donut dos estados (Marcações), pico por hora / dia da semana (Ocupação), registados (Clientes).
        'marcacoes_estado' => ['title' => 'Marcações por estado', 'unit' => 'marcações', 'kind' => 'events'],
        'ocupacao_hora' => ['title' => 'Marcações por hora', 'unit' => 'marcações', 'kind' => 'events'],
        'ocupacao_dia' => ['title' => 'Marcações por dia da semana', 'unit' => 'marcações', 'kind' => 'events'],
        'clientes_registados' => ['title' => 'Clientes registados', 'unit' => 'clientes', 'kind' => 'registados'],
        'retorno_novos' => ['title' => 'Clientes novos', 'unit' => 'clientes', 'kind' => 'retorno'],
        'retorno_voltaram' => ['title' => 'Clientes novos que voltaram', 'unit' => 'clientes', 'kind' => 'retorno'],
        'retorno_aguardar' => ['title' => 'Clientes novos a aguardar', 'unit' => 'clientes', 'kind' => 'retorno'],
        'rebooking_visitas' => ['title' => 'Visitas e rebooking', 'unit' => 'visitas', 'kind' => 'rebooking'],
        // Página inicial da receção (PrestadorDashboardService::buildMetrics): sem canceladas nem anuladas.
        'rec_marcacoes' => ['title' => 'Marcações', 'unit' => 'marcações', 'kind' => 'events'],
        'rec_faltas' => ['title' => 'Faltas', 'unit' => 'faltas', 'kind' => 'events'],
        'rec_decorridas' => ['title' => 'Já decorridas', 'unit' => 'marcações', 'kind' => 'events'],
        'rec_atendidos' => ['title' => 'Clientes atendidos', 'unit' => 'clientes', 'kind' => 'clients_completed'],
        // Página do posto (PostoDashboardService): sem canceladas nem anuladas.
        'posto_hoje' => ['title' => 'Marcações hoje', 'unit' => 'marcações', 'kind' => 'events'],
        'posto_por_chegar' => ['title' => 'Por chegar', 'unit' => 'marcações', 'kind' => 'events'],
        'posto_na_loja' => ['title' => 'A decorrer agora', 'unit' => 'marcações', 'kind' => 'events'],
        'posto_concluidas' => ['title' => 'Concluídas', 'unit' => 'marcações', 'kind' => 'events'],
        'posto_faltas' => ['title' => 'Faltas hoje', 'unit' => 'faltas', 'kind' => 'events'],
        'posto_amanha' => ['title' => 'Amanhã por confirmar', 'unit' => 'marcações', 'kind' => 'events'],
        // Equipa (cartões por técnica e total): mesma conta de DashboardController::equipaBuildCardsByPeriod.
        'equipa_marcacoes' => ['title' => 'Marcações', 'unit' => 'marcações', 'kind' => 'events'],
        'equipa_concluidas' => ['title' => 'Marcações concluídas', 'unit' => 'marcações', 'kind' => 'events'],
        'equipa_por_concluir' => ['title' => 'Marcações por concluir', 'unit' => 'marcações', 'kind' => 'events'],
        'posto_canceladas' => ['title' => 'Canceladas hoje', 'unit' => 'canceladas', 'kind' => 'events'],
    ];

    /** Listas da página do posto (CRM bloqueado): hoje e amanhã, loja atual, sem ficha nem contactos nem CSV. */
    /** Estados que tiram a marcação de "por chegar" / "a decorrer" (já fechada, falta ou cancelada). */
    private const POSTO_FECHADAS = [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_FALTOU, CalendarEvent::STATUS_TERMINADO, CalendarEvent::STATUS_COMPLETO];

    /**
     * Técnica (página inicial): só listas das suas marcações (filtro `tecnica` = ela), sem contactos nem CSV.
     */
    public const TECNICA_METRICS = ['posto_hoje', 'posto_por_chegar', 'posto_concluidas', 'rec_marcacoes', 'rebooking_visitas', 'retorno_novos'];

    public const POSTO_METRICS = ['posto_hoje', 'posto_por_chegar', 'posto_na_loja', 'posto_concluidas', 'posto_faltas', 'posto_amanha'];

    /** Listas que a receção pode abrir (só a loja atual; sem valores em €). */
    public const RECECAO_METRICS = ['rec_marcacoes', 'rec_faltas', 'rec_decorridas', 'rec_atendidos', 'posto_por_chegar', 'posto_na_loja', 'posto_canceladas'];

    /** Cancelamentos e faltas por motivo: a lista mostra o motivo gravado. */
    private const CANCELAMENTO_METRICS = ['cancelamentos', 'cancelamentos_24h', 'cancelamentos_prazo', 'correcoes'];

    private const CONFIRMED = [
        CalendarEvent::STATUS_CONFIRMADO,
        CalendarEvent::STATUS_CHEGOU,
        CalendarEvent::STATUS_INICIADO,
        CalendarEvent::STATUS_TERMINADO,
        CalendarEvent::STATUS_COMPLETO,
    ];

    private const NOT_VISITS = [
        CalendarEvent::STATUS_CANCELADO,
        CalendarEvent::STATUS_ANULADO,
        CalendarEvent::STATUS_FALTOU,
    ];

    /** Motivos das lojas da lista atual (lido em eventsQuery, só nas métricas com motivo). */
    private ?TerminalReasonCatalog $reasonCatalog = null;

    public function __construct(
        private readonly EquipaRetornoService $retorno,
        private readonly EquipaProdutividadeService $produtividade,
    ) {}

    /**
     * Atributos HTML para tornar um elemento clicável (abre o offcanvas partilhado `drilldown-offcanvas`).
     * Ex.: <td {!! DashboardDrilldownService::attrs('faltas', $from, $to, 'Faltas · Ana', ['tecnica' => 12]) !!}>
     */
    public static function attrs(string $metric, \DateTimeInterface $from, \DateTimeInterface $to, string $title, array $extra = []): string
    {
        $url = route('dashboard.detalhe.marcacoes', array_merge([
            'metrica' => $metric,
            'desde' => $from->format('Y-m-d'),
            'ate' => $to->format('Y-m-d'),
        ], array_filter($extra, fn ($v) => $v !== null && $v !== '')));

        return 'data-dd-url="'.e($url).'" data-dd-title="'.e($title).'"';
    }

    public static function isValidMetric(string $metric): bool
    {
        return array_key_exists($metric, self::METRICS);
    }

    public static function kind(string $metric): string
    {
        return self::METRICS[$metric]['kind'] ?? 'events';
    }

    /**
     * @param  list<int>  $storeIds
     * @param  array{tecnica?: ?int, servico?: ?string, categoria?: ?string, org?: ?int}  $filters
     * @return array{metric: string, kind: string, title: string, unit: string, total: int, rows: Collection<int, array<string, mixed>>, truncated: bool, has_amounts: bool}
     */
    public function build(string $metric, array $storeIds, Carbon $from, Carbon $to, Carbon $now, int $limit = self::LIMIT, array $filters = []): array
    {
        $def = self::METRICS[$metric];
        [$total, $rows] = match ($def['kind']) {
            'clients_period' => $this->clientsPeriod($storeIds, $from, $to, $limit, $filters),
            'clients_completed' => $this->clientsGrouped($this->recBase($storeIds, $from, $to)
                ->whereIn('status', [CalendarEvent::STATUS_COMPLETO, CalendarEvent::STATUS_TERMINADO]), $storeIds, $limit),
            'clients_faltas' => $this->clientsGrouped(
                $this->eventsQuery('faltas', $storeIds, $from, $to, $now, $filters),
                $storeIds, $limit, $metric === 'faltas_repetentes' ? 2 : 1, ['falta', 'faltas'],
            ),
            'clientes_dash' => $this->clientesDash($metric, $storeIds, $from, $to, $limit),
            'missing' => $this->missing($metric, $storeIds, (int) ($filters['org'] ?? 0), $now, $limit),
            'registados' => $this->registados($storeIds, (int) ($filters['org'] ?? 0), $from, $to, $limit),
            'retorno' => $this->retornoRows($metric, $storeIds, $from, $to, $now, $limit, $filters),
            'rebooking' => $this->rebookingRows($storeIds, $from, $to, $now, $limit, $filters),
            'por_receber' => $this->porReceber($storeIds, $from, $to, $now, $limit, $filters, $metric === 'por_faturar'),
            default => $this->events($metric, $storeIds, $from, $to, $now, $limit, $filters),
        };

        $rows = $this->marcarHoje($rows, $now, in_array($def['kind'], ['events', 'rebooking', 'por_receber'], true));

        return [
            'metric' => $metric,
            'kind' => $def['kind'],
            'title' => $def['title'],
            'unit' => $def['unit'],
            'total' => $total,
            'rows' => $rows,
            'truncated' => $total > $rows->count(),
            'has_amounts' => $def['kind'] === 'por_receber',
        ];
    }

    /**
     * Linhas para exportação (CSV), já como texto.
     *
     * @param  list<int>  $storeIds
     * @return array{header: list<string>, rows: iterable<list<string>>}
     */
    public function exportRows(string $metric, array $storeIds, Carbon $from, Carbon $to, Carbon $now, array $filters = []): array
    {
        if (self::kind($metric) === 'events') {
            $query = $this->eventsQuery($metric, $storeIds, $from, $to, $now, $filters)
                ->orderBy('start_at')->orderBy('id')
                ->with(['client:id,name', 'user:id,name', 'onlineBooking', 'eventServiceItems.service.category'])
                ->limit(self::EXPORT_LIMIT);

            $comMotivo = $this->mostraMotivo($metric, $filters);
            $rows = (function () use ($query, $comMotivo) {
                foreach ($query->lazy(500) as $event) {
                    $r = $this->eventRow($event);
                    yield array_merge(
                        [(string) $event->id, $r['date'], $r['time'], $r['name'] ?? '—', $r['user_name'] ?? '—', $r['services'], $r['pill']['label'], $r['origin']],
                        // Texto livre (pode vir da cliente): sem deixar o Excel lê-lo como fórmula.
                        $comMotivo ? [preg_replace('/^(?=[=+\-@\t\r])/', "'", $this->motivoTexto($event)), $this->canalTexto($event), $this->quemTexto($event)] : [],
                    );
                }
            })();

            return [
                'header' => array_merge(
                    // ID: para acertos na BD a partir do CSV.
                    ['ID', 'Data', 'Hora', 'Cliente', 'Técnica', 'Serviços', 'Estado', 'Origem'],
                    $comMotivo ? ['Motivo', 'Cancelada em', 'Cancelada por'] : [],
                ),
                'rows' => $rows,
            ];
        }

        $data = $this->build($metric, $storeIds, $from, $to, $now, self::EXPORT_LIMIT, $filters);
        $withDate = $data['rows']->contains(fn ($r) => ($r['date'] ?? null) !== null);
        $header = array_merge($withDate ? ['Data', 'Hora'] : [], ['Cliente', 'Detalhe', 'Estado'], $data['has_amounts'] ? ['Valor em falta'] : []);

        return [
            'header' => $header,
            'rows' => $data['rows']->map(fn (array $r) => array_merge(
                $withDate ? [$r['date'] ?? '', $r['time'] ?? ''] : [],
                [$r['name'] ?? '—', implode(' · ', $r['lines']), $r['pill']['label'] ?? ''],
                $data['has_amounts'] ? [$r['amount_raw'] !== null ? number_format($r['amount_raw'], 2, ',', '') : ''] : [],
            )),
        ];
    }

    /**
     * Filtros do relatório de marcações que mais se aproximam da métrica (link "Abrir no relatório").
     * Null quando o relatório não tem filtro equivalente (a lista do offcanvas e o CSV são a referência).
     *
     * @return array<string, string|int>|null
     */
    public function reportParams(string $metric, Carbon $from, Carbon $to, Carbon $now, array $filters = []): ?array
    {
        if (self::kind($metric) !== 'events' && $metric !== 'clientes') {
            return null;
        }
        if (in_array($metric, ['servico', 'confirmadas', 'confirmadas_sms', 'confirmadas_email', 'nao_confirmadas', 'canal_agenda', 'canal_booking', 'resumo_atendidos'], true)
            || in_array($metric, self::CANCELAMENTO_METRICS, true) || str_starts_with($metric, 'link_') || ! empty($filters['motivo'])) {
            return null;
        }

        $desde = $from->toDateString();
        $ate = $to->toDateString();
        $today = $now->toDateString();

        // Sem equivalente exato no relatório (posto e Equipa contam de outra forma): sem link.
        if (in_array($metric, ['rec_decorridas', 'rec_atendidos'], true) || str_starts_with($metric, 'posto_') || str_starts_with($metric, 'equipa_')
            || str_starts_with($metric, 'ocupacao_') || in_array($metric, ['marcacoes_estado', 'por_faturar'], true)) {
            return null;
        }

        $estado = match ($metric) {
            'marcacoes_todas' => MarcacoesReportEstadoFilter::SEM_ANULADAS,
            'marcacoes', 'clientes', 'rec_marcacoes' => MarcacoesReportEstadoFilter::VALIDAS,
            'faltas', 'rec_faltas' => CalendarEvent::STATUS_FALTOU,
            'canceladas', 'canceladas_fora_prazo', 'canceladas_com_aviso', 'canceladas_sem_info' => CalendarEvent::STATUS_CANCELADO,
            default => MarcacoesReportEstadoFilter::ATIVAS,
        };

        if (in_array($metric, ['concluidas', 'realizadas'], true) && $ate > $today) {
            $ate = max($desde, $today);
        }
        if ($metric === 'futuras' && $desde < $today) {
            $desde = min($ate, $today);
        }

        $params = ['marcacoes_desde' => $desde, 'marcacoes_ate' => $ate, 'marcacoes_estado' => $estado];
        if (! empty($filters['tecnica'])) {
            $params['marcacoes_tecnico'] = (int) $filters['tecnica'];
        }

        return $params;
    }

    /**
     * @param  list<int>  $storeIds
     * @return Builder<CalendarEvent>
     */
    public function eventsQuery(string $metric, array $storeIds, Carbon $from, Carbon $to, Carbon $now, array $filters = []): Builder
    {
        $nowUtc = $this->utcNow($now);
        if ($this->mostraMotivo($metric, $filters) || ($metric === 'faltas' && ! empty($filters['motivo']))) {
            $this->reasonCatalog = TerminalReasonCatalog::forStores($storeIds);
        }
        $notIn = function (Builder $q, array $statuses): void {
            $q->where(fn ($w) => $w->whereNull('status')->orWhereNotIn('status', $statuses));
        };

        if (in_array($metric, ['rec_marcacoes', 'rec_faltas', 'rec_decorridas'], true)) {
            $query = $this->recBase($storeIds, $from, $to);
            if ($metric === 'rec_faltas') {
                $query->where('status', CalendarEvent::STATUS_FALTOU);
            } elseif ($metric === 'rec_decorridas') {
                $query->where('status', '!=', CalendarEvent::STATUS_FALTOU)->alreadyPassed($now->copy()->utc());
            }

            return $this->applyTecnica($query, $filters);
        }

        if ($metric === 'resumo_atendidos') {
            // Mesma regra do número do Resumo: marcações (não clientes) não canceladas que já passaram.
            $query = CalendarEvent::query()
                ->whereIn('store_id', $storeIds === [] ? [0] : $storeIds)
                ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                ->where('status', '!=', CalendarEvent::STATUS_CANCELADO)
                ->whereNotNull('client_id')
                ->whereBetween('start_at', $this->utcRange($from, $to))
                ->alreadyPassed(Carbon::parse($nowUtc, 'UTC'));

            return $this->applyTecnica($query, $filters);
        }

        $query = $this->baseQuery($storeIds, $from, $to);

        switch ($metric) {
            case 'posto_hoje':
                $notIn($query, [CalendarEvent::STATUS_CANCELADO]);
                break;
            // Por chegar / A decorrer / Concluídas: pelo horário (quase ninguém marca "chegou" ou "iniciado").
            // Com as faltas, somam sempre as marcações de hoje.
            case 'posto_por_chegar':
                $notIn($query, self::POSTO_FECHADAS);
                $query->where('start_at', '>', $nowUtc);
                break;
            case 'posto_na_loja':
                $notIn($query, self::POSTO_FECHADAS);
                $query->where('start_at', '<=', $nowUtc)
                    ->where(fn ($e) => $e->where('end_at', '>', $nowUtc)->orWhere(fn ($n) => $n->whereNull('end_at')->where('start_at', '=', $nowUtc)));
                break;
            case 'posto_concluidas':
                $query->where(fn ($q) => $q
                    ->whereIn('status', [CalendarEvent::STATUS_TERMINADO, CalendarEvent::STATUS_COMPLETO])
                    ->orWhere(fn ($w) => $w
                        ->where(fn ($st) => $st->whereNull('status')->orWhereNotIn('status', self::POSTO_FECHADAS))
                        ->where(fn ($t) => $t
                            ->where(fn ($e) => $e->whereNotNull('end_at')->where('end_at', '<=', $nowUtc))
                            ->orWhere(fn ($e) => $e->whereNull('end_at')->where('start_at', '<', $nowUtc)))));
                break;
            case 'posto_canceladas':
                $query->where('status', CalendarEvent::STATUS_CANCELADO);
                break;
            case 'marcacoes_estado':
                // Donut dos estados (MarcacoesDashboardService::statuses): sem estado conta como "agendado".
                $estado = (string) ($filters['estado'] ?? '');
                $estado === CalendarEvent::STATUS_AGENDADO
                    ? $query->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', ['', CalendarEvent::STATUS_AGENDADO]))
                    : $query->where('status', $estado);
                break;
            case 'ocupacao_hora':
            case 'ocupacao_dia':
                // Ocupação (pico por hora / dias mais ocupados): sem canceladas (o != deixa de fora as sem estado),
                // só técnicas ativas; a hora / o dia contam pela hora local de início.
                $query->where('status', '!=', CalendarEvent::STATUS_CANCELADO);
                if ($this->tecnica($filters) === null) {
                    $query->whereIn('user_id', Agent::query()->whereIn('store_id', $storeIds === [] ? [0] : $storeIds)
                        ->where('status', Agent::STATUS_ACTIVE)
                        ->whereHas('user', fn ($u) => $u->whereIn('role', \App\Models\User::serviceProviderRoles()))
                        ->whereNotNull('user_id')->pluck('user_id')->all() ?: [0]);
                }
                $tz = $this->tz($storeIds);
                $alvo = (int) ($metric === 'ocupacao_hora' ? ($filters['hora'] ?? -1) : ($filters['dia'] ?? -1));
                $ids = (clone $query)->get(['id', 'start_at'])
                    ->filter(function (CalendarEvent $e) use ($tz, $metric, $alvo): bool {
                        $local = $e->start_at?->copy()->setTimezone($tz);

                        return $local !== null && ($metric === 'ocupacao_hora' ? $local->hour : $local->dayOfWeek) === $alvo;
                    })
                    ->pluck('id')->all();
                $query->whereIn('id', $ids ?: [0]);
                break;
            case 'equipa_marcacoes':
            case 'equipa_concluidas':
            case 'equipa_por_concluir':
                // Como no Equipa: sem canceladas, anuladas e faltas (o NOT IN também deixa de fora as sem estado),
                // só técnicas ativas das lojas (ou a técnica do filtro).
                $query->whereNotIn('status', [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO, CalendarEvent::STATUS_FALTOU]);
                $fechadas = [CalendarEvent::STATUS_TERMINADO, CalendarEvent::STATUS_COMPLETO];
                if ($metric === 'equipa_concluidas') {
                    $query->whereIn('status', $fechadas);
                } elseif ($metric === 'equipa_por_concluir') {
                    $query->whereNotIn('status', $fechadas);
                }
                if ($this->tecnica($filters) === null) {
                    $query->whereIn('user_id', Agent::query()->whereIn('store_id', $storeIds === [] ? [0] : $storeIds)
                        ->activeServiceProviders()->whereNotNull('user_id')->pluck('user_id')->all() ?: [0]);
                }
                break;
            case 'posto_faltas':
                $query->where('status', CalendarEvent::STATUS_FALTOU);
                break;
            case 'posto_amanha':
                $query->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', [CalendarEvent::STATUS_AGENDADO, CalendarEvent::STATUS_NOTIFICADO]));
                break;
            case 'marcacoes_todas':
                break;
            case 'marcacoes':
                $notIn($query, [CalendarEvent::STATUS_CANCELADO]);
                break;
            case 'ativas':
                $notIn($query, [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_FALTOU]);
                break;
            case 'concluidas':
                // Regra do Resumo: terminada/paga, ou ativa e já passou (fim ≤ agora; sem fim → início < agora).
                $notIn($query, [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_FALTOU]);
                $query->where(function ($q) use ($nowUtc): void {
                    $q->whereIn('status', [CalendarEvent::STATUS_TERMINADO, CalendarEvent::STATUS_COMPLETO])
                        ->orWhere(fn ($w) => $w->whereNotNull('end_at')->where('end_at', '<=', $nowUtc))
                        ->orWhere(fn ($w) => $w->whereNull('end_at')->where('start_at', '<', $nowUtc));
                });
                break;
            case 'realizadas':
                // Regra do dashboard Marcações: já começou e não é falta.
                $notIn($query, [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_FALTOU]);
                $query->where('start_at', '<', $nowUtc);
                break;
            case 'futuras':
                $notIn($query, [CalendarEvent::STATUS_CANCELADO]);
                $query->where('start_at', '>=', $nowUtc);
                break;
            case 'faltas':
                $query->where('status', CalendarEvent::STATUS_FALTOU);
                if (! empty($filters['motivo'])) {
                    $this->whereEvent($query, fn (CalendarEvent $e) => $this->motivoKey($e) === $filters['motivo']);
                }
                break;
            case 'canceladas':
                $query->where('status', CalendarEvent::STATUS_CANCELADO);
                break;
            case 'cancelamentos':
            case 'cancelamentos_24h':
            case 'cancelamentos_prazo':
            case 'correcoes':
                // Mesma regra de MarcacoesDashboardService::cancellations.
                $query->where('status', CalendarEvent::STATUS_CANCELADO);
                $this->whereEvent($query, fn (CalendarEvent $e) => $this->contaCancelamento($e, $metric, $filters));
                break;
            case 'canceladas_fora_prazo':
                $query->where('status', CalendarEvent::STATUS_CANCELADO)->where('avisou_dentro_prazo', false);
                break;
            case 'canceladas_com_aviso':
                $query->where('status', CalendarEvent::STATUS_CANCELADO)->where('avisou_dentro_prazo', true);
                break;
            case 'canceladas_sem_info':
                $query->where('status', CalendarEvent::STATUS_CANCELADO)->whereNull('avisou_dentro_prazo');
                break;
            case 'confirmadas':
                $query->whereIn('status', self::CONFIRMED);
                break;
            case 'confirmadas_sms':
            case 'confirmadas_email':
                $query->whereIn('status', self::CONFIRMED)->where(
                    'client_confirmed_channel',
                    $metric === 'confirmadas_sms' ? BookingSmsActionLink::CHANNEL_SMS : BookingSmsActionLink::CHANNEL_EMAIL,
                );
                break;
            case 'nao_confirmadas':
                $notIn($query, array_merge([CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_FALTOU], self::CONFIRMED));
                break;
            case 'canal_agenda':
            case 'canal_booking':
            case 'link_geral':
            case 'link_tecnica':
            case 'link_sem_registo':
                $notIn($query, [CalendarEvent::STATUS_CANCELADO]);
                $online = function ($q): void {
                    // Mesma regra de MarcacoesDashboardService::isOnline.
                    $q->where('marcacao_source', ActivityLogMarcacaoOrigin::ONLINE)
                        ->orWhere(function ($w): void {
                            $w->where(fn ($s) => $s->whereNull('marcacao_source')->orWhereNotIn('marcacao_source', [
                                ActivityLogMarcacaoOrigin::AGENDA, ActivityLogMarcacaoOrigin::IMPORT, ActivityLogMarcacaoOrigin::SISTEMA, ActivityLogMarcacaoOrigin::ONLINE,
                            ]))->whereExists(fn ($b) => $b->selectRaw('1')->from('bookings')->whereColumn('bookings.calendar_event_id', 'calendar_events.id'));
                        });
                };
                $metric === 'canal_agenda' ? $query->whereNot($online) : $query->where($online);
                if ($metric === 'link_geral') {
                    $query->where('booking_link', BookingLinkOrigin::GERAL);
                } elseif ($metric === 'link_sem_registo') {
                    $query->whereNull('booking_link');
                } elseif ($metric === 'link_tecnica') {
                    $query->where('booking_link', BookingLinkOrigin::TECNICA);
                    if (isset($filters['agente'])) {
                        (int) $filters['agente'] === 0
                            ? $query->whereNull('booking_link_agent_id')
                            : $query->where('booking_link_agent_id', (int) $filters['agente']);
                    }
                }
                break;
            case 'servico':
                // Mesma regra do cartão "Serviços mais marcados" (sem canceladas nem anuladas; estado preenchido).
                $query->whereNotNull('status')->whereNotIn('status', [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO]);
                $name = (string) ($filters['servico'] ?? '');
                $category = $filters['categoria'] ?? null;
                // Junção igual à do cartão (inclui serviços/categorias apagados com soft delete).
                $query->whereExists(function ($q) use ($name, $category): void {
                    $q->selectRaw('1')
                        ->from('calendar_event_services as ces')
                        ->join('services as s', 's.id', '=', 'ces.service_id')
                        ->leftJoin('categories as c', 'c.id', '=', 's.category_id')
                        ->whereColumn('ces.calendar_event_id', 'calendar_events.id')
                        ->where('s.name', $name);
                    $category !== null && $category !== '' ? $q->where('c.name', $category) : $q->whereNull('c.name');
                });
                break;
            default:
                throw new \InvalidArgumentException('Métrica desconhecida: '.$metric);
        }

        return $this->applyTecnica($query, $filters);
    }

    /** @return array{0: int, 1: Collection<int, array<string, mixed>>} */
    private function events(string $metric, array $storeIds, Carbon $from, Carbon $to, Carbon $now, int $limit, array $filters): array
    {
        $query = $this->eventsQuery($metric, $storeIds, $from, $to, $now, $filters);
        $total = (clone $query)->count();
        // Listas do dia (futuras e posto): pela ordem da agenda.
        $asc = $metric === 'futuras' || str_starts_with($metric, 'posto_');
        $rows = $query->orderBy('start_at', $asc ? 'asc' : 'desc')->orderBy('id')
            ->with(['client:id,name', 'user:id,name', 'onlineBooking', 'eventServiceItems.service.category'])
            ->limit($limit)
            ->get()
            ->map(function (CalendarEvent $e) use ($metric, $filters): array {
                $row = $this->eventRow($e);
                if ($this->mostraMotivo($metric, $filters)) {
                    $row['lines'][] = 'Motivo: '.Str::limit($this->motivoTexto($e), 200);
                    if ($e->status === CalendarEvent::STATUS_CANCELADO && $metric !== 'correcoes') {
                        $row['lines'][] = 'Cancelada em: '.$this->canalTexto($e).' · por: '.$this->quemTexto($e);
                    }
                }

                return $row;
            });

        return [$total, $rows];
    }

    private function mostraMotivo(string $metric, array $filters): bool
    {
        return in_array($metric, self::CANCELAMENTO_METRICS, true) || ($metric === 'faltas' && ! empty($filters['motivo']));
    }

    /** @return array{key: string, label: string, correction: bool} */
    private function motivoDe(CalendarEvent $e): array
    {
        return MarcacaoTerminalReasons::motivo(
            (string) $e->status,
            $e->cancellation_reason,
            $e->terminal_reason_id !== null ? (int) $e->terminal_reason_id : null,
            $this->reasonCatalog,
        );
    }

    private function motivoKey(CalendarEvent $e): string
    {
        return $this->motivoDe($e)['key'];
    }

    /** O texto gravado; sem texto, a etiqueta do grupo («Sem motivo registado»). */
    private function motivoTexto(CalendarEvent $e): string
    {
        $motivo = $this->motivoDe($e);

        return $motivo['key'] === MarcacaoTerminalReasons::MOTIVO_OUTROS ? Str::squish((string) $e->cancellation_reason) : $motivo['label'];
    }

    /** @return array{canal: string, key: string, label: string} */
    private function linhaDe(CalendarEvent $e): array
    {
        return MarcacaoTerminalReasons::linhaCancelamento(
            $e->cancellation_channel,
            $e->cancelled_by,
            $e->cancellation_reason,
            $e->terminal_reason_id !== null ? (int) $e->terminal_reason_id : null,
            $this->reasonCatalog,
        );
    }

    /** Onde foi feito o cancelamento, para a lista e o CSV. */
    private function canalTexto(CalendarEvent $e): string
    {
        if ($e->status !== CalendarEvent::STATUS_CANCELADO) {
            return '';
        }

        return match ($e->cancellation_channel) {
            CalendarEvent::CANCEL_CHANNEL_CONTA => 'Booking (área de cliente)',
            CalendarEvent::CANCEL_CHANNEL_SMS => 'Booking (link do SMS/email)',
            default => MarcacaoTerminalReasons::CANAIS[$this->linhaDe($e)['canal']],
        };
    }

    private function quemTexto(CalendarEvent $e): string
    {
        if ($e->status !== CalendarEvent::STATUS_CANCELADO) {
            return '';
        }

        return match (MarcacaoTerminalReasons::quemCancelou($e->cancelled_by, $e->cancellation_reason)) {
            CalendarEvent::CANCELLED_BY_CLIENT => 'Cliente',
            CalendarEvent::CANCELLED_BY_STORE => 'Loja',
            default => 'Sem registo',
        };
    }

    /** @param  array{motivo?: ?string, quem?: ?string}  $filters */
    private function contaCancelamento(CalendarEvent $e, string $metric, array $filters): bool
    {
        if ($this->motivoDe($e)['correction'] !== ($metric === 'correcoes')) {
            return false;
        }
        // Correções: motivo da agenda. Cancelamentos: canal (Booking / Agenda / Sem registo) e motivo dentro do canal.
        $linha = $metric === 'correcoes' ? null : $this->linhaDe($e);
        if (! empty($filters['canal']) && ($linha['canal'] ?? null) !== $filters['canal']) {
            return false;
        }
        if (! empty($filters['motivo']) && ($linha['key'] ?? $this->motivoKey($e)) !== $filters['motivo']) {
            return false;
        }
        $quem = MarcacaoTerminalReasons::quemCancelou($e->cancelled_by, $e->cancellation_reason);
        if (! empty($filters['quem']) && ($quem ?? 'sem_registo') !== $filters['quem']) {
            return false;
        }
        if (in_array($metric, ['cancelamentos', 'correcoes'], true)) {
            return true;
        }
        if ($quem !== CalendarEvent::CANCELLED_BY_CLIENT) {
            return false;
        }
        if ($metric === 'cancelamentos_prazo') {
            return $e->avisou_dentro_prazo === true && $e->incident_waived_at === null;
        }
        $hours = MarcacoesDashboardService::noticeHours(
            Carbon::instance($e->start_at),
            $e->cancellation_evaluated_at !== null ? Carbon::instance($e->cancellation_evaluated_at) : null,
            (bool) $e->notice_overridden,
        );

        return $hours !== null && $hours < 24;
    }

    /** Regras que dependem do texto livre do motivo: filtra em PHP e devolve a consulta só com esses ids. */
    private function whereEvent(Builder $query, \Closure $keep): void
    {
        $ids = (clone $query)
            ->get(['id', 'status', 'start_at', 'cancellation_reason', 'terminal_reason_id', 'cancelled_by', 'cancellation_channel', 'avisou_dentro_prazo', 'cancellation_evaluated_at', 'notice_overridden', 'incident_waived_at'])
            ->filter($keep)->pluck('id')->all();
        $query->whereIn('id', $ids ?: [0]);
    }

    /** Pendentes do Financeiro: marcações já feitas com valor em falta (mesma conta do `pipeline`). */
    private function porReceber(array $storeIds, Carbon $from, Carbon $to, Carbon $now, int $limit, array $filters, bool $incluirFuturas = false): array
    {
        $events = $this->applyTecnica(CalendarEvent::query()
            ->whereIn('store_id', $storeIds === [] ? [0] : $storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNull('personal_time_type_id')
            ->whereNotIn('status', self::NOT_VISITS)
            ->whereBetween('start_at', $this->utcRange($from, $to))
            ->when(! $incluirFuturas, fn ($q) => $q->where('start_at', '<', $this->utcNow($now))), $filters)
            ->with(['eventServiceItems.extras.extra', 'eventServiceItems.service.category', 'client:id,name', 'user:id,name', 'onlineBooking'])
            ->get();

        $due = collect();
        foreach ($events->groupBy('store_id') as $storeId => $storeEvents) {
            $batch = new MarcacaoMoneyBatch($storeEvents->pluck('id')->map(fn ($id) => (int) $id)->all(), (int) $storeId);
            foreach ($storeEvents as $e) {
                $subtotal = max(0.0, $batch->chargeSubtotal($e, $e->eventServiceItems ?? collect()));
                $value = max(0.0, $batch->amountDue((int) $e->id, $subtotal));
                if ($value > 0.009) {
                    $due->push([$e, round($value, 2)]);
                }
            }
        }
        $due = $due->sortByDesc(fn ($p) => $p[0]->start_at)->values();

        $rows = $due->take($limit)->map(function (array $p) {
            [$e, $value] = $p;
            $row = $this->eventRow($e);
            $row['amount_raw'] = $value;
            $row['amount'] = number_format($value, 2, ',', ' ').' €';

            return $row;
        })->values();

        return [$due->count(), $rows];
    }

    /**
     * Base da página inicial da receção (mesma leitura de PrestadorDashboardService::baseQuery + whereBetween
     * com as datas da loja, tal como lá).
     */
    private function recBase(array $storeIds, Carbon $from, Carbon $to): Builder
    {
        return CalendarEvent::query()
            ->whereIn('store_id', $storeIds === [] ? [0] : $storeIds)
            ->countableForDashboard()
            ->whereBetween('start_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()]);
    }

    /**
     * Clientes de uma consulta de marcações, com nº de marcações e 1.ª/última (mais marcações primeiro).
     *
     * @param  array{0: string, 1: string}  $unit  singular e plural da etiqueta
     */
    private function clientsGrouped(Builder $events, array $storeIds, int $limit, int $min = 1, array $unit = ['marcação', 'marcações']): array
    {
        $grouped = $events->whereNotNull('client_id')
            ->toBase()
            ->select('client_id')
            ->selectRaw('COUNT(*) as marcacoes, MIN(start_at) as primeira, MAX(start_at) as ultima')
            ->groupBy('client_id')
            ->when($min > 1, fn ($q) => $q->havingRaw('COUNT(*) >= ?', [$min]));

        $total = (int) DB::query()->fromSub($grouped, 'c')->count();
        $tz = $this->tz($storeIds);
        $list = $grouped->orderByDesc('marcacoes')->orderByDesc('ultima')->limit($limit)->get();
        $names = DB::table('clients')->whereIn('id', $list->pluck('client_id'))->pluck('name', 'id');

        $rows = $list->map(function (object $g) use ($names, $tz, $unit) {
            $first = $this->day($g->primeira, $tz);
            $last = $this->day($g->ultima, $tz);

            return $this->row([
                'client_id' => (int) $g->client_id,
                'name' => (string) ($names[$g->client_id] ?? '—'),
                'lines' => [$first === $last ? $last : $first.' → '.$last],
                'pill' => ['label' => $g->marcacoes.' '.$unit[(int) $g->marcacoes === 1 ? 0 : 1], 'tone' => 'muted'],
                'marcacoes' => (int) $g->marcacoes,
            ]);
        })->values();

        return [$total, $rows];
    }

    /** "Clientes" do dashboard Marcações: clientes com marcação válida (sem canceladas) no período. */
    private function clientsPeriod(array $storeIds, Carbon $from, Carbon $to, int $limit, array $filters): array
    {
        $grouped = $this->applyTecnica($this->baseQuery($storeIds, $from, $to)
            ->where(fn ($w) => $w->whereNull('status')->orWhere('status', '!=', CalendarEvent::STATUS_CANCELADO))
            ->whereNotNull('client_id'), $filters)
            ->toBase()
            ->select('client_id')
            ->selectRaw('COUNT(*) as marcacoes, MIN(start_at) as primeira, MAX(start_at) as ultima')
            ->groupBy('client_id');

        $total = (int) DB::query()->fromSub($grouped, 'c')->count();
        $tz = $this->tz($storeIds);
        $list = $grouped->orderByDesc('marcacoes')->orderByDesc('ultima')->limit($limit)->get();
        $names = DB::table('clients')->whereIn('id', $list->pluck('client_id'))->pluck('name', 'id');

        $rows = $list->map(function (object $g) use ($names, $tz) {
            $first = $this->day($g->primeira, $tz);
            $last = $this->day($g->ultima, $tz);

            return $this->row([
                'client_id' => (int) $g->client_id,
                'name' => (string) ($names[$g->client_id] ?? '—'),
                'lines' => [$first === $last ? $last : $first.' → '.$last],
                'pill' => ['label' => $g->marcacoes.' '.((int) $g->marcacoes === 1 ? 'marcação' : 'marcações'), 'tone' => 'muted'],
                'marcacoes' => (int) $g->marcacoes,
            ]);
        })->values();

        return [$total, $rows];
    }

    /** Dashboard Clientes: atendidos / novos / recorrentes (mesma leitura de ClientesDashboardService::build). */
    private function clientesDash(string $metric, array $storeIds, Carbon $from, Carbon $to, int $limit): array
    {
        $tz = $this->tz($storeIds);
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();

        $first = [];
        $inPeriod = [];
        CalendarEvent::query()
            ->whereIn('store_id', $storeIds === [] ? [0] : $storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNotNull('client_id')
            ->whereNotIn('status', self::NOT_VISITS)
            ->where('start_at', '<=', $end->copy()->utc()->format('Y-m-d H:i:s'))
            ->orderBy('start_at')
            ->toBase()
            ->get(['client_id', 'start_at'])
            ->each(function ($r) use (&$first, &$inPeriod, $tz, $start): void {
                $client = (int) $r->client_id;
                $at = Carbon::parse($r->start_at, 'UTC')->setTimezone($tz);
                $first[$client] ??= $at;
                if ($at->gte($start)) {
                    $inPeriod[$client]['n'] = ($inPeriod[$client]['n'] ?? 0) + 1;
                    $inPeriod[$client]['last'] = $at;
                }
            });

        $isNew = fn (int $client): bool => isset($first[$client]) && $first[$client]->gte($start) && $first[$client]->lte($end);
        $ids = collect(array_keys($inPeriod))->filter(fn (int $c) => match ($metric) {
            'clientes_novos' => $isNew($c),
            'clientes_recorrentes' => ! $isNew($c),
            default => true,
        })->sortByDesc(fn (int $c) => [$inPeriod[$c]['n'], $inPeriod[$c]['last']->getTimestamp()])->values();

        $page = $ids->take($limit);
        $names = DB::table('clients')->whereIn('id', $page->all())->pluck('name', 'id');
        $rows = $page->map(function (int $c) use ($inPeriod, $first, $names, $isNew) {
            $n = $inPeriod[$c]['n'];

            return $this->row([
                'client_id' => $c,
                'name' => (string) ($names[$c] ?? '—'),
                'lines' => [
                    $n.' '.($n === 1 ? 'marcação' : 'marcações').' no período · última '.$inPeriod[$c]['last']->format('d/m/Y'),
                    '1.ª visita '.$first[$c]->format('d/m/Y'),
                ],
                'pill' => $isNew($c) ? ['label' => 'Nova', 'tone' => 'info'] : ['label' => 'Recorrente', 'tone' => 'muted'],
            ]);
        })->values();

        return [$ids->count(), $rows];
    }

    /** Clientes → evolução: fichas criadas no período (mesma regra de ClientesDashboardService: organização + created_at). */
    private function registados(array $storeIds, int $organizationId, Carbon $from, Carbon $to, int $limit): array
    {
        $tz = $this->tz($storeIds);
        $query = Client::query()->forOrganization($organizationId)->whereBetween('created_at', $this->utcRange($from, $to));
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get(['id', 'name', 'created_at'])
            ->map(fn (Client $c) => $this->row([
                'client_id' => (int) $c->id,
                'name' => (string) $c->name,
                'lines' => ['Registada a '.$c->created_at?->copy()->setTimezone($tz)->format('d/m/Y')],
            ]))->values();

        return [$total, $rows];
    }

    /** Resumo → clientes com telemóvel / email / aniversário por preencher (mesma regra de resumoClientesContactoStats). */
    private function missing(string $metric, array $storeIds, int $organizationId, Carbon $now, int $limit): array
    {
        $query = Client::query()->forOrganization($organizationId);
        match ($metric) {
            'sem_telemovel' => $query->where(fn ($q) => $q->whereNull('phone')->orWhere('phone', '')),
            'sem_email' => $query->where(fn ($q) => $q->whereNull('email')->orWhere('email', '')),
            default => $query->whereNull('birth_date'),
        };
        $total = (clone $query)->count();

        // Quem veio há menos tempo primeiro: são as fichas que vale mais a pena completar.
        $lastVisit = CalendarEvent::query()
            ->selectRaw('MAX(start_at)')
            ->whereColumn('calendar_events.client_id', 'clients.id')
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNotIn('status', self::NOT_VISITS)
            ->where('start_at', '<', $this->utcNow($now)); // só visitas que já aconteceram
        $tz = $this->tz($storeIds);
        $rows = $query->select(['clients.id', 'clients.name', 'clients.phone', 'clients.email'])
            ->selectSub($lastVisit, 'ultima')
            ->orderByRaw('ultima IS NULL')
            ->orderByDesc('ultima')
            ->orderBy('clients.name')
            ->limit($limit)
            ->get()
            ->map(function (Client $c) use ($metric, $tz) {
                $contact = match ($metric) {
                    'sem_telemovel' => trim((string) $c->email) !== '' ? (string) $c->email : 'Sem email',
                    default => trim((string) $c->phone) !== '' ? (string) $c->phone : 'Sem telemóvel',
                };

                return $this->row([
                    'client_id' => (int) $c->id,
                    'name' => (string) $c->name,
                    'lines' => [$contact, $c->ultima ? 'Última visita '.$this->day($c->ultima, $tz) : 'Sem visitas'],
                ]);
            })->values();

        return [$total, $rows];
    }

    /** Equipa → retorno dos clientes novos (EquipaRetornoService::clients). Não voltou primeiro. */
    private function retornoRows(string $metric, array $storeIds, Carbon $from, Carbon $to, Carbon $now, int $limit, array $filters): array
    {
        $estado = ['retorno_voltaram' => 'voltou', 'retorno_aguardar' => 'aguardar'][$metric] ?? null;
        $records = collect($this->retorno->clients($storeIds, ['start' => $from->copy()->startOfDay(), 'end' => $to->copy()->endOfDay()], $now, $this->tecnica($filters), $estado));
        $order = ['nao_voltou' => 0, 'aguardar' => 1, 'voltou' => 2];
        $records = $records->sortBy([fn ($a, $b) => $order[$a['estado']] <=> $order[$b['estado']], fn ($a, $b) => $b['first'] <=> $a['first']])->values();

        $page = $records->take($limit);
        $clients = DB::table('clients')->whereIn('id', $page->pluck('client'))->get(['id', 'name', 'phone'])->keyBy('id');
        $semContactos = ! empty($filters['sem_contactos']);
        $rows = $page->map(function (array $r) use ($clients, $semContactos) {
            $c = $clients->get($r['client']);
            $pill = match ($r['estado']) {
                'voltou' => ['label' => 'Voltou a '.$r['next']->format('d/m'), 'tone' => 'success'],
                'aguardar' => ['label' => 'A aguardar até '.$r['deadline']->format('d/m'), 'tone' => 'muted'],
                default => ['label' => 'Não voltou', 'tone' => 'danger'],
            };
            $lines = ['1.ª visita '.$r['first']->format('d/m/Y')];
            if ($r['estado'] === 'voltou') {
                $lines[0] .= $r['mesma'] ? ' · voltou à mesma técnica' : ' · voltou com outra técnica';
            }
            if ($c && trim((string) $c->phone) !== '' && ! $semContactos) {
                $lines[] = (string) $c->phone;
            }

            return $this->row([
                'client_id' => $r['client'],
                'name' => (string) ($c->name ?? '—'),
                'lines' => $lines,
                'pill' => $pill,
            ]);
        })->values();

        return [$records->count(), $rows];
    }

    /** Equipa → visitas da técnica e se a cliente saiu com marcação (EquipaProdutividadeService::visits). */
    private function rebookingRows(array $storeIds, Carbon $from, Carbon $to, Carbon $now, int $limit, array $filters): array
    {
        $visits = collect($this->produtividade->visits($storeIds, ['start' => $from->copy()->startOfDay(), 'end' => $to->copy()->endOfDay()], $now, $this->tecnica($filters)))
            ->sortBy([fn ($a, $b) => $a['rebooked'] <=> $b['rebooked'], fn ($a, $b) => $b['start'] <=> $a['start']])
            ->values();

        $page = $visits->take($limit);
        $events = CalendarEvent::query()->whereIn('id', $page->pluck('id'))
            ->with(['client:id,name', 'user:id,name', 'onlineBooking', 'eventServiceItems.service.category'])
            ->get()->keyBy('id');
        $rows = $page->map(function (array $v) use ($events) {
            $e = $events->get($v['id']);
            $row = $e ? $this->eventRow($e) : $this->row(['name' => '—']);
            $row['pill'] = $v['rebooked']
                ? ['label' => 'Saiu com marcação', 'tone' => 'success']
                : ['label' => 'Sem próxima marcação', 'tone' => 'warning'];

            return $row;
        })->filter()->values();

        return [$visits->count(), $rows];
    }

    /**
     * Marcações do intervalo (exceto anuladas e tempos pessoais).
     *
     * @param  list<int>  $storeIds
     * @return Builder<CalendarEvent>
     */
    private function baseQuery(array $storeIds, Carbon $from, Carbon $to): Builder
    {
        return CalendarEvent::query()
            ->whereIn('store_id', $storeIds === [] ? [0] : $storeIds)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->whereNull('personal_time_type_id')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', CalendarEvent::STATUS_ANULADO))
            ->whereBetween('start_at', $this->utcRange($from, $to));
    }

    private function applyTecnica(Builder $query, array $filters): Builder
    {
        $tecnica = $this->tecnica($filters);
        if ($tecnica === null) {
            return $query;
        }

        return $tecnica === 0 ? $query->whereNull('user_id') : $query->where('user_id', $tecnica);
    }

    private function tecnica(array $filters): ?int
    {
        $value = $filters['tecnica'] ?? null;

        return $value === null || $value === '' ? null : (int) $value;
    }

    /**
     * Ícones "só hoje": mão = a 1.ª marcação válida da cliente é hoje (sem canceladas, anuladas e faltas);
     * bolo = faz anos hoje ("Faz X anos"). Mesmas regras da agenda e do quadro do dia. Duas consultas por lista.
     * - Listas de marcações ($soMarcacoesDeHoje): só nas marcações de hoje; nas de outros dias, nada.
     * - Listas de clientes (Clientes, Equipa → retorno, dados em falta): em qualquer linha com cliente.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function marcarHoje(Collection $rows, Carbon $now, bool $soMarcacoesDeHoje = true): Collection
    {
        $hoje = $now->format('d/m/Y');
        $conta = fn (array $r) => ! empty($r['client_id']) && (! $soMarcacoesDeHoje || ($r['date'] ?? null) === $hoje);
        $ids = $rows->filter($conta)
            ->pluck('client_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($ids === []) {
            return $rows;
        }
        [$dayStartUtc, $dayEndUtc] = $this->utcRange($now, $now);
        $comHistorico = CalendarEvent::query()
            ->whereIn('client_id', $ids)
            ->where('event_type', CalendarEvent::TYPE_MARCACAO)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO, CalendarEvent::STATUS_FALTOU]))
            ->groupBy('client_id')
            ->selectRaw('client_id, MIN(start_at) as first_at')
            ->pluck('first_at', 'client_id');
        $births = DB::table('clients')->whereIn('id', $ids)->whereNotNull('birth_date')->pluck('birth_date', 'id');
        $leap = $now->isLeapYear();

        return $rows->map(function (array $r) use ($conta, $comHistorico, $births, $dayStartUtc, $dayEndUtc, $now, $leap) {
            if (! $conta($r)) {
                return $r;
            }
            $cid = (int) $r['client_id'];
            $first = $comHistorico[$cid] ?? null;
            $r['primeira'] = $first !== null && (string) $first >= $dayStartUtc && (string) $first <= $dayEndUtc;
            if (isset($births[$cid])) {
                $b = Carbon::parse((string) $births[$cid]);
                $day = $b->month === 2 && $b->day === 29 && ! $leap ? 28 : $b->day;
                if ($b->month === $now->month && $day === $now->day) {
                    $idade = $now->year - $b->year;
                    $r['aniversario_label'] = $idade > 0 ? 'Faz '.$idade.' anos' : 'Faz anos';
                }
            }

            return $r;
        });
    }

    /** @return array<string, mixed> */
    private function eventRow(CalendarEvent $e): array
    {
        $tz = StoreBusinessTime::timezoneForStore((int) $e->store_id);
        $start = $e->start_at?->copy()->setTimezone($tz);
        $status = (string) ($e->status ?? CalendarEvent::STATUS_AGENDADO);
        $services = MarcacoesReportEstadoFilter::eventRowServicesLabel($e);
        $origin = $e->marcacaoSourceLabel() ?? '—';

        return $this->row([
            'id' => (int) $e->id,
            'date' => $start?->format('d/m/Y') ?? '—',
            'time' => $start?->format('H:i') ?? '',
            'weekday' => $start ? mb_convert_case($start->copy()->locale('pt_PT')->translatedFormat('D'), MB_CASE_TITLE, 'UTF-8') : '',
            'client_id' => $e->client_id !== null ? (int) $e->client_id : null,
            'name' => $e->client?->name,
            'lines' => [$services, ($e->user?->name ?? '—').' · '.$origin],
            'pill' => ['label' => CalendarEvent::statuses()[$status] ?? $status, 'tone' => CalendarEvent::statusTone($status)],
            'user_name' => $e->user?->name,
            'agenda_url' => route('agenda.index', ['event' => $e->id]),
            'services' => $services,
            'status' => $status,
            'origin' => $origin,
        ]);
    }

    /** @return array<string, mixed> */
    private function row(array $values): array
    {
        return $values + [
            'id' => null, 'date' => null, 'time' => null, 'weekday' => null, 'client_id' => null, 'name' => null,
            'lines' => [], 'pill' => null, 'amount' => null, 'amount_raw' => null, 'agenda_url' => null,
            'primeira' => false, 'aniversario_label' => null,
        ];
    }

    private function tz(array $storeIds): string
    {
        return StoreBusinessTime::timezoneForStore((int) ($storeIds[0] ?? 0));
    }

    private function day(?string $utc, string $tz): string
    {
        return $utc ? Carbon::parse($utc, 'UTC')->setTimezone($tz)->format('d/m/Y') : '—';
    }

    /** @return array{0: string, 1: string} */
    private function utcRange(Carbon $from, Carbon $to): array
    {
        return [
            StoreBusinessTime::toUtcInstant($from->copy()->startOfDay())->format('Y-m-d H:i:s'),
            StoreBusinessTime::toUtcInstant($to->copy()->endOfDay())->format('Y-m-d H:i:s'),
        ];
    }

    private function utcNow(Carbon $now): string
    {
        return StoreBusinessTime::toUtcInstant($now)->format('Y-m-d H:i:s');
    }
}
