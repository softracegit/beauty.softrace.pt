<?php

namespace App\Services;

use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Service;
use App\Support\ApplicableFees;
use App\Support\SaleTechnicianAttribution;
use App\Support\StoreBusinessTime;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class VendasReportService
{
    public const DATE_CRITERION_EMISSAO = 'emissao';

    public const DATE_CRITERION_MARCACAO = 'marcacao';

    /** Filtro "sem método de pagamento" (vendas antigas / importadas). */
    public const METODO_SEM = 'sem';

    /** Por defeito, data de emissão: cada venda aparece no dia em que foi paga (pré-pagamentos incluídos). */
    public static function defaultDateCriterion(): string
    {
        return self::DATE_CRITERION_EMISSAO;
    }

    public static function resolveDateCriterion(?string $value): string
    {
        if ($value === self::DATE_CRITERION_EMISSAO || $value === self::DATE_CRITERION_MARCACAO) {
            return $value;
        }

        return self::defaultDateCriterion();
    }

    public static function dateCriterionLabel(string $criterion): string
    {
        return match ($criterion) {
            self::DATE_CRITERION_MARCACAO => 'Data da marcação',
            default => 'Data da fatura',
        };
    }

    /**
     * @param  array{desde?: ?string, ate?: ?string, cliente?: mixed, servico?: mixed, tecnico?: mixed, estado?: ?string, data_criterio?: ?string, store_ids?: list<int>|null}  $filters
     */
    public function reportQuery(array $filters): Builder
    {
        $desde = $filters['desde'] ?? null;
        $ate = $filters['ate'] ?? null;
        $cliente = $filters['cliente'] ?? null;
        $servico = $filters['servico'] ?? null;
        $tecnico = $filters['tecnico'] ?? null;
        $estado = (string) ($filters['estado'] ?? '');
        // Método de pagamento (ex.: vindo do donut do Financeiro). METODO_SEM = vendas sem método registado.
        $metodo = (string) ($filters['metodo'] ?? '');
        $dateCriterion = self::resolveDateCriterion($filters['data_criterio'] ?? null);
        $storeIds = $this->normalizeStoreIds($filters['store_ids'] ?? null);

        if (! $desde) {
            $desde = now()->copy()->startOfMonth()->toDateString();
        }
        if (! $ate) {
            $ate = now()->copy()->endOfMonth()->toDateString();
        }

        $q = Sale::query()
            ->whereIn('store_id', $storeIds)
            ->where('status', Sale::STATUS_PAGO)
            // Todas as vendas pagas, também de marcações canceladas ou com falta (a fatura existe; a linha diz o estado).
            ->whereHas('calendarEvent', function (Builder $cq) use ($dateCriterion, $desde, $ate, $storeIds) {
                $cq->whereIn('store_id', $storeIds)
                    ->where('event_type', CalendarEvent::TYPE_MARCACAO);

                if ($dateCriterion === self::DATE_CRITERION_MARCACAO) {
                    $cq->where('status', CalendarEvent::STATUS_COMPLETO)
                        ->whereDate('start_at', '>=', $desde)
                        ->whereDate('start_at', '<=', $ate);
                }
            });

        if (in_array($estado, [Sale::INVOICE_STATUS_FATURADO, Sale::INVOICE_STATUS_RASCUNHO], true)) {
            $q->where('invoice_status', $estado);
        } else {
            $q->whereIn('invoice_status', [Sale::INVOICE_STATUS_FATURADO, Sale::INVOICE_STATUS_RASCUNHO]);
        }

        if ($metodo === self::METODO_SEM) {
            $q->where(fn (Builder $m) => $m->whereNull('payment_method')->orWhere('payment_method', ''));
        } elseif ($metodo !== '') {
            $q->where('payment_method', $metodo);
        }

        if ($dateCriterion === self::DATE_CRITERION_EMISSAO) {
            $q->whereDate('data_emissao', '>=', $desde);
            $q->whereDate('data_emissao', '<=', $ate);
        }

        if ($cliente) {
            $q->where('client_id', $cliente);
        }
        if ($servico) {
            $q->whereHas('items', function (Builder $iq) use ($servico) {
                $iq->where('tipo', SaleItem::TIPO_SERVICO)
                    ->where('service_id', $servico);
            });
        }
        if ($tecnico) {
            $q->where(function (Builder $outer) use ($tecnico, $storeIds): void {
                $outer->whereHas('calendarEvent', fn (Builder $cq) => $cq
                    ->whereIn('store_id', $storeIds)
                    ->where('user_id', $tecnico))
                    ->orWhereHas('items.calendarEventService.event', fn (Builder $cq) => $cq
                        ->whereIn('store_id', $storeIds)
                        ->where('user_id', $tecnico));
            });
        }

        return $q;
    }

    /**
     * @param  list<int>|null  $storeIds
     * @return list<int>
     */
    public function normalizeStoreIds(?array $storeIds): array
    {
        if ($storeIds !== null && $storeIds !== []) {
            return array_values(array_unique(array_map('intval', $storeIds)));
        }

        return [(int) current_store_id()];
    }

    public function sumVendasPagasPorEmissao(Carbon $start, Carbon $end): float
    {
        if ($end->lt($start)) {
            return 0.0;
        }

        $storeIds = $this->normalizeStoreIds(null);

        return round((float) Sale::query()
            ->whereIn('store_id', $storeIds)
            ->where('status', Sale::STATUS_PAGO)
            ->whereDate('data_emissao', '>=', $start->toDateString())
            ->whereDate('data_emissao', '<=', $end->toDateString())
            ->whereHas('calendarEvent', function (Builder $cq) use ($storeIds) {
                $cq->whereIn('store_id', $storeIds)
                    ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                    ->where('status', '!=', CalendarEvent::STATUS_CANCELADO);
            })
            ->sum('total'), 2);
    }

    /** @param  list<int>|null  $storeIds  null = loja atual */
    public function sumVendasPagasPorMarcacao(Carbon $start, Carbon $end, ?array $storeIds = null): float
    {
        if ($end->lt($start)) {
            return 0.0;
        }

        $storeIds = $this->normalizeStoreIds($storeIds);
        $startUtc = StoreBusinessTime::toUtcInstant($start->copy()->startOfDay());
        $endUtc = StoreBusinessTime::toUtcInstant($end->copy()->endOfDay());

        return round((float) Sale::query()
            ->whereIn('store_id', $storeIds)
            ->where('status', Sale::STATUS_PAGO)
            ->whereHas('calendarEvent', function (Builder $cq) use ($startUtc, $endUtc, $storeIds) {
                $cq->whereIn('store_id', $storeIds)
                    ->where('event_type', CalendarEvent::TYPE_MARCACAO)
                    ->where('status', CalendarEvent::STATUS_COMPLETO)
                    ->whereBetween('start_at', [$startUtc, $endUtc]);
            })
            ->sum('total'), 2);
    }

    /**
     * @param  Collection<int, Sale>  $sales
     */
    public function sumTotaisVendasPagas(Collection $sales): float
    {
        return round((float) $sales
            ->filter(fn (Sale $sale) => ! $sale->isAnulado())
            ->sum('total'), 2);
    }

    /**
     * @param  Collection<int, object>  $lines
     * @param  Collection<int, Sale>|null  $sales
     * @return array{total_valor: float, total_valor_com_gorjeta: float, total_gorjeta: float, total_taxas: float, total_absoluto: float, num_vendas: int, total_servicos: int, total_desconto: float, total_divida: float}
     */
    public function totaisRodape(Collection $lines, ?string $dateCriterion = null, ?Collection $sales = null): array
    {
        $totais = $this->totaisRodapeFromLines($lines);

        if ($sales !== null && $sales->isNotEmpty()) {
            $totalFaturas = $this->sumTotaisVendasPagas($sales);
            $totais['total_valor'] = $totalFaturas;
            $totais['total_valor_com_gorjeta'] = $totalFaturas;
            $totais['total_absoluto'] = $totalFaturas;
            $totais['num_vendas'] = $sales->filter(fn (Sale $sale) => ! $sale->isAnulado())->count();
        }

        // Pagos com créditos: dinheiro que já entrou antes (num pré-pagamento de uma marcação cancelada a tempo,
        // também nesta lista). Mostrado à parte para não se ler como dinheiro novo.
        $salesForCredits = $sales ?? $lines->pluck('sale')->filter()->unique('id')->values();
        $totais['total_creditos'] = round((float) $salesForCredits
            ->filter(fn (Sale $sale) => ! $sale->isAnulado() && $sale->payment_method === Sale::PAYMENT_CREDITOS_CARTEIRA)
            ->sum('total'), 2);

        return $totais;
    }

    /**
     * @param  Collection<int, object>  $lines
     * @return array{total_valor: float, total_valor_com_gorjeta: float, total_gorjeta: float, total_taxas: float, total_absoluto: float, num_vendas: int, total_servicos: int, total_desconto: float, total_divida: float}
     */
    private function totaisRodapeFromLines(Collection $lines): array
    {
        $totalValor = 0.0;
        $totalDesconto = 0.0;
        $totalGorjeta = 0.0;
        $totalTaxas = 0.0;
        $totalServicos = 0;
        $activeLines = $lines->filter(fn ($linha): bool => empty($linha->is_anulado));
        foreach ($activeLines as $linha) {
            $totalValor += (float) $linha->valor;
            $totalDesconto += (float) ($linha->desconto ?? 0);
            $totalGorjeta += (float) ($linha->gorjeta ?? 0);
            $totalTaxas += (float) ($linha->taxas ?? 0);
            $isServiceLine = ($linha->tipo_item ?? null) === SaleItem::TIPO_SERVICO
                || ($linha->tipo_item ?? null) === 'resumo';
            if ($isServiceLine) {
                $totalServicos += (int) ($linha->quantidade ?? 0);
            }
        }

        $numVendas = $activeLines->pluck('sale_id')->unique()->count();

        $totalDivida = 0.0;
        $vistoSale = [];
        foreach ($activeLines as $linha) {
            $sid = (int) $linha->sale_id;
            if (isset($vistoSale[$sid])) {
                continue;
            }
            $vistoSale[$sid] = true;
            $totalDivida += (float) ($linha->pendente ?? 0);
        }

        $totalValorComGorjeta = round($totalValor + $totalGorjeta, 2);
        $totalTaxasRounded = round($totalTaxas, 2);

        return [
            'total_valor' => round($totalValor, 2),
            'total_valor_com_gorjeta' => $totalValorComGorjeta,
            'total_gorjeta' => round($totalGorjeta, 2),
            'total_taxas' => $totalTaxasRounded,
            'total_absoluto' => round($totalValorComGorjeta + $totalTaxasRounded, 2),
            'num_vendas' => $numVendas,
            'total_servicos' => $totalServicos,
            'total_desconto' => round($totalDesconto, 2),
            'total_divida' => round($totalDivida, 2),
        ];
    }

    /**
     * Uma linha por técnica/marcação na venda (vendas consolidadas geram várias linhas, mesma fatura).
     *
     * @return Collection<int, object>
     */
    public function resumoCollection(Collection $sales, ?string $vendasServico, ?string $vendasTecnico = null, ?string $dateCriterion = null): Collection
    {
        $servicoFilter = $vendasServico !== null && $vendasServico !== '' ? (int) $vendasServico : null;
        $tecnicoFilter = $vendasTecnico !== null && $vendasTecnico !== '' ? (int) $vendasTecnico : null;
        $dateCriterion = self::resolveDateCriterion($dateCriterion);

        return $sales->flatMap(function (Sale $sale) use ($servicoFilter, $tecnicoFilter, $dateCriterion) {
            $slices = SaleTechnicianAttribution::slicesForSale($sale, $servicoFilter, $tecnicoFilter);
            if ($slices->isEmpty()) {
                return [];
            }

            $client = $sale->client;

            return $slices->map(function (array $slice) use ($sale, $client, $dateCriterion) {
                /** @var Collection<int, SaleItem> $serviceItems */
                $serviceItems = $slice['service_items'];
                $serviceLabels = $serviceItems
                    ->map(fn (SaleItem $item) => $this->serviceLabelForSaleItem($item))
                    ->filter(fn (?string $label) => $label !== null && trim($label) !== '')
                    ->values();

                $event = $this->calendarEventForSlice($sale, (int) $slice['calendar_event_id']);

                $faturaSubtitulo = $this->faturaSubtituloForSale($sale, (bool) $slice['is_consolidated'], $event);

                return (object) [
                    'sale' => $sale,
                    'sale_id' => $sale->id,
                    'sale_status' => $sale->status,
                    'is_anulado' => $sale->isAnulado(),
                    'credit_note_pdf_url' => $sale->hasCreditNote() ? route('sales.credit-note.pdf', $sale) : null,
                    'invoice_status' => $sale->invoice_status ?? Sale::INVOICE_STATUS_FATURADO,
                    'data' => $dateCriterion === self::DATE_CRITERION_MARCACAO
                        ? ($event?->start_at ?? $sale->calendarEvent?->start_at ?? $sale->data_emissao)
                        : $sale->data_emissao,
                    'data_emissao' => $sale->data_emissao,
                    'numero_fatura' => $sale->numero_fatura,
                    'fatura_subtitulo' => $faturaSubtitulo,
                    'cliente' => $client?->name ?? '—',
                    'nif' => $client?->nif ?? '',
                    'tecnico' => $slice['user_name'],
                    ...$this->servicoColunaPayload($this->servicoNomesFromLabels($serviceLabels)),
                    'categoria' => $this->categoriasColunaFromItems($serviceItems),
                    'origem_marcacao' => $event?->marcacaoSourceLabel() ?? '—',
                    'quantidade' => (int) $serviceItems->count(),
                    'valor' => (float) $slice['valor'],
                    'taxas' => (float) $slice['taxas'],
                    'tipo_item' => 'resumo',
                    'desconto' => (float) $slice['desconto'],
                    'gorjeta' => (float) $slice['gorjeta'],
                    'pendente' => $slice['is_anchor'] ? $this->pendenteForSale($sale) : 0.0,
                    'calendar_event_id' => $slice['calendar_event_id'],
                ];
            })->all();
        })->values();
    }

    /**
     * @param  list<int>|null  $storeIds
     */
    public function servicosOpts(?array $storeIds = null): Collection
    {
        $storeIds = $this->normalizeStoreIds($storeIds);

        return Service::query()
            ->join('sale_items', 'services.id', '=', 'sale_items.service_id')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->join('calendar_events', 'sales.calendar_event_id', '=', 'calendar_events.id')
            ->whereIn('sales.store_id', $storeIds)
            ->whereIn('calendar_events.store_id', $storeIds)
            ->where('sale_items.tipo', SaleItem::TIPO_SERVICO)
            ->where('calendar_events.event_type', CalendarEvent::TYPE_MARCACAO)
            ->where('calendar_events.status', '!=', CalendarEvent::STATUS_CANCELADO)
            ->select('services.id', 'services.name')
            ->distinct()
            ->orderBy('services.name')
            ->get();
    }

    /**
     * @param  list<int>|null  $storeIds
     */
    public function clientesOpts(?array $storeIds = null): Collection
    {
        $storeIds = $this->normalizeStoreIds($storeIds);

        return Client::query()
            ->forOrganization(current_organization_id())
            ->whereExists(function ($q) use ($storeIds) {
                $q->selectRaw('1')
                    ->from('sales')
                    ->join('calendar_events', 'calendar_events.id', '=', 'sales.calendar_event_id')
                    ->whereColumn('sales.client_id', 'clients.id')
                    ->whereIn('sales.store_id', $storeIds)
                    ->whereIn('calendar_events.store_id', $storeIds)
                    ->where('calendar_events.event_type', CalendarEvent::TYPE_MARCACAO)
                    ->where('calendar_events.status', '!=', CalendarEvent::STATUS_CANCELADO);
            })
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * @param  Collection<int, SaleItem>  $serviceItems
     */
    private function valorLinhaForSale(Sale $sale, Collection $serviceItems): float
    {
        if ($sale->scope === Sale::SCOPE_CAIXA_LIQUIDACAO) {
            $gorjeta = (float) ($sale->gorjeta ?? 0);
            $taxas = (float) $sale->items
                ->where('tipo', SaleItem::TIPO_TAXA)
                ->sum(fn (SaleItem $item) => (float) $item->subtotal);

            return max(0, round((float) $sale->total - $gorjeta - $taxas, 2));
        }

        return (float) $serviceItems->sum(fn (SaleItem $item) => (float) $item->subtotal);
    }

    private function pendenteForSale(Sale $sale): float
    {
        if ($sale->status === Sale::STATUS_ANULADO) {
            return 0.0;
        }

        if ($sale->scope === Sale::SCOPE_BOOKING_RESERVA) {
            $eventId = (int) ($sale->calendar_event_id ?? 0);
            if ($eventId <= 0 || $this->marcacaoHasActiveCaixaSale($eventId)) {
                return 0.0;
            }

            $event = $sale->calendarEvent;
            if (! $event) {
                return 0.0;
            }
            // Cancelada, anulada ou falta: já não há nada a cobrar na caixa.
            if (in_array($event->status, [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO, CalendarEvent::STATUS_FALTOU], true)) {
                return 0.0;
            }

            if (! $event->relationLoaded('eventServiceItems')) {
                $event->load(['eventServiceItems.extras.extra']);
            }

            $chargeSubtotal = ApplicableFees::chargeSubtotalForCalendarEvent($event, $event->eventServiceItems);

            return ApplicableFees::amountDueCashFromEventId($eventId, $chargeSubtotal);
        }

        return $sale->amountDue();
    }

    private function calendarEventForSlice(Sale $sale, int $eventId): ?CalendarEvent
    {
        if ($eventId <= 0) {
            return null;
        }

        if ((int) ($sale->calendar_event_id ?? 0) === $eventId) {
            return $sale->calendarEvent;
        }

        if ($sale->relationLoaded('settledEvents')) {
            $match = $sale->settledEvents->firstWhere('id', $eventId);
            if ($match instanceof CalendarEvent) {
                return $match;
            }
        }

        return $sale->settledEvents()->find($eventId) ?? CalendarEvent::query()->find($eventId);
    }

    /**
     * @param  Collection<int, SaleItem>  $serviceItems
     */
    private function categoriasColunaFromItems(Collection $serviceItems): string
    {
        $names = $serviceItems
            ->map(function (SaleItem $item): string {
                $category = $item->service?->category?->name
                    ?? $item->calendarEventService?->service?->category?->name;

                return trim((string) ($category ?? ''));
            })
            ->filter(fn (string $name): bool => $name !== '')
            ->unique()
            ->values();

        return $names->isNotEmpty() ? $names->implode(', ') : '—';
    }

    private function marcacaoHasActiveCaixaSale(int $calendarEventId): bool
    {
        if ($calendarEventId <= 0) {
            return false;
        }

        $saleIds = Sale::query()
            ->where('calendar_event_id', $calendarEventId)
            ->pluck('id')
            ->merge(
                DB::table('sale_calendar_events')
                    ->where('calendar_event_id', $calendarEventId)
                    ->pluck('sale_id')
            )
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($saleIds === []) {
            return false;
        }

        return Sale::query()
            ->whereIn('id', $saleIds)
            ->where('status', '!=', Sale::STATUS_ANULADO)
            ->where('scope', Sale::SCOPE_CAIXA_LIQUIDACAO)
            ->exists();
    }

    private function serviceLabelForSaleItem(SaleItem $item): string
    {
        $ces = $item->calendarEventService;
        if ($ces && trim((string) ($ces->option_name ?? '')) !== '') {
            return $ces->lineLabel();
        }

        $descricao = trim((string) $item->descricao);
        if ($descricao !== '') {
            return $descricao;
        }

        if ($item->service) {
            return (string) $item->service->name;
        }

        return (string) ($item->calendarEventService?->service?->name ?? '—');
    }

    private function faturaSubtituloForSale(Sale $sale, bool $isConsolidated, ?CalendarEvent $event = null): ?string
    {
        $subtitulo = match ($sale->scope) {
            Sale::SCOPE_CAIXA_LIQUIDACAO => 'Pagamento em loja',
            Sale::SCOPE_BOOKING_RESERVA => 'Pré-pagamento'.$this->marcacaoEstadoSuffix($event ?? $sale->calendarEvent),
            default => null,
        };

        if (! $isConsolidated) {
            return $subtitulo;
        }

        return $subtitulo !== null
            ? $subtitulo.' · venda consolidada'
            : 'Venda consolidada';
    }

    /**
     * Estado da marcação de um pré-pagamento (para se perceber porque não há «Pagamento em loja» a seguir).
     */
    private function marcacaoEstadoSuffix(?CalendarEvent $event): string
    {
        if (! $event) {
            return '';
        }

        return match ($event->status) {
            CalendarEvent::STATUS_COMPLETO => ' · marcação concluída',
            CalendarEvent::STATUS_FALTOU => ' · a cliente faltou',
            CalendarEvent::STATUS_CANCELADO => ((int) ($event->wallet_credit_amount_cents ?? 0)) > 0
                ? ' · marcação cancelada, passou a créditos'
                : ' · marcação cancelada',
            CalendarEvent::STATUS_ANULADO => ' · marcação anulada',
            default => $event->start_at && $event->start_at->isFuture() ? ' · marcação futura' : '',
        };
    }

    /**
     * @return array{servico: string, servico_nomes: string}
     */
    private function servicoColunaPayload(string $nomes): array
    {
        $nomes = trim($nomes);

        return [
            'servico' => $nomes !== '' ? $nomes : '—',
            'servico_nomes' => $nomes !== '' ? $nomes : '—',
        ];
    }

    private function servicoNomesFromEvent(Sale $sale): ?string
    {
        $event = $sale->calendarEvent;
        if (! $event) {
            return null;
        }

        $names = $event->eventServiceItems
            ->map(fn ($es) => $es->lineLabel())
            ->filter()
            ->values();

        if ($names->isEmpty()) {
            return null;
        }

        return $names->implode(' / ');
    }

    /**
     * @param  Collection<int, string>  $serviceLabels
     */
    private function servicoNomesFromLabels(Collection $serviceLabels): string
    {
        return $serviceLabels
            ->map(fn (string $label): string => preg_replace('/^\s*\d{1,2}:\d{2}\s*-\s*/u', '', $label) ?: $label)
            ->filter(fn (string $label) => trim($label) !== '')
            ->implode(', ');
    }

    private function prepagamentoNomesFromDescricao(string $descricao): string
    {
        $label = trim($descricao);
        if ($label === '') {
            return '';
        }

        $label = preg_replace('/\s*[—–-]\s*pr[eé]-pagamento\s*(\([^)]*\))?\s*$/iu', '', $label) ?? $label;
        $label = trim($label);

        if (preg_match('/^(.+?)\s+-\s+(.+)$/u', $label, $m)) {
            return trim($m[2]);
        }

        return $label;
    }
}
