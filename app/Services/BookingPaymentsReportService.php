<?php

namespace App\Services;

use App\Models\AgendaStripePayment;
use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\Payment;
use App\Models\Sale;
use App\Support\StoreBusinessTime;
use App\Support\StripeCredentials;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Relatórios → Pagamentos Stripe: os pagamentos do booking (pré-pagamentos e pagamentos totais) e os pagamentos
 * Stripe feitos na Agenda (pré-pagamentos da receção e MB WAY na caixa), como a lista de pagamentos do Stripe.
 * Booking: uma linha por tentativa de pagamento, com o que aconteceu depois à marcação.
 * Agenda: uma linha por pagamento concluído ({@see AgendaStripePayment}).
 */
class BookingPaymentsReportService
{
    public const ESTADO_PAGO = 'pago';

    public const ESTADO_FALHADO = 'falhado';

    public const ESTADO_INCOMPLETO = 'incompleto';

    /** Pago, mas a marcação não foi criada sozinha (a tarefa desistiu ao fim de 5 erros): a loja tem de tratar. */
    public const ESTADO_ATENCAO = 'atencao';

    public const TIPO_PRE = 'pre';

    public const TIPO_TOTAL = 'total';

    public const TIPO_CAIXA = 'caixa';

    public const ORIGEM_BOOKING = 'booking';

    public const ORIGEM_AGENDA = 'agenda';

    /** @return array<string, string> */
    public static function estados(): array
    {
        return [
            self::ESTADO_PAGO => 'Pagos',
            self::ESTADO_FALHADO => 'Falhados',
            self::ESTADO_INCOMPLETO => 'Incompletos',
            self::ESTADO_ATENCAO => 'Requer atenção',
        ];
    }

    /** @return array<string, string> */
    public static function tipos(): array
    {
        return [
            self::TIPO_PRE => 'Pré-pagamento',
            self::TIPO_TOTAL => 'Pagamento total',
            self::TIPO_CAIXA => 'Pagamento na caixa',
        ];
    }

    /** @return array<string, string> */
    public static function origens(): array
    {
        return [
            self::ORIGEM_BOOKING => 'Booking',
            self::ORIGEM_AGENDA => 'Agenda',
        ];
    }

    /**
     * Linhas do relatório (booking + Agenda), da mais recente para a mais antiga: {origem, ref_id, data}.
     * Use {@see present()} para as transformar em linhas prontas a mostrar.
     *
     * @param  list<int>  $storeIds
     * @param  array{desde: string, ate: string, estado: ?string, tipo: ?string, pesquisa: ?string, origem?: ?string}  $filters
     */
    public function query(array $storeIds, array $filters, int $tzStoreId): \Illuminate\Database\Query\Builder
    {
        $origem = $filters['origem'] ?? null;
        $tipo = $filters['tipo'] ?? null;
        $estado = $filters['estado'] ?? null;
        $parts = [];
        if ($origem !== self::ORIGEM_AGENDA && $tipo !== self::TIPO_CAIXA) {
            $parts[] = $this->bookingQuery($storeIds, $filters, $tzStoreId)
                ->toBase()
                ->select([DB::raw("'".self::ORIGEM_BOOKING."' as origem"), 'bookings.id as ref_id', 'bookings.created_at as data']);
        }
        // Na Agenda só ficam registados os pagamentos concluídos.
        if ($origem !== self::ORIGEM_BOOKING && ($estado === null || $estado === self::ESTADO_PAGO)) {
            $parts[] = $this->agendaQuery($storeIds, $filters, $tzStoreId)
                ->toBase()
                ->select([DB::raw("'".self::ORIGEM_AGENDA."' as origem"), 'agenda_stripe_payments.id as ref_id', 'agenda_stripe_payments.paid_at as data']);
        }
        if ($parts === []) {
            $parts[] = Booking::query()->whereRaw('1 = 0')->toBase()
                ->select([DB::raw("'".self::ORIGEM_BOOKING."' as origem"), 'bookings.id as ref_id', 'bookings.created_at as data']);
        }
        $union = array_shift($parts);
        foreach ($parts as $part) {
            $union->unionAll($part);
        }

        return DB::query()->fromSub($union, 'pagamentos')->orderByDesc('data')->orderByDesc('ref_id');
    }

    /**
     * Pagamentos do booking (sem os pré-pagamentos cobrados na receção: esses estão nos da Agenda, se foram no Stripe).
     *
     * @param  list<int>  $storeIds
     */
    public function bookingQuery(array $storeIds, array $filters, int $tzStoreId): Builder
    {
        [$from, $to] = $this->range($filters, $tzStoreId);

        $q = Booking::query()
            ->whereIn('bookings.store_id', $storeIds)
            ->whereBetween('bookings.created_at', [$from, $to])
            // Só tentativas de pagamento (Stripe ou carteira); as marcações sem pagamento não entram.
            ->where(function (Builder $w): void {
                $w->whereNotNull('bookings.stripe_payment_intent_id')->orWhere('bookings.paid_amount', '>', 0);
            })
            ->where(function (Builder $w): void {
                $w->whereNull('bookings.request_payload')
                    ->orWhereNull('bookings.request_payload->source')
                    ->orWhere('bookings.request_payload->source', '!=', 'agenda_reception');
            });

        $this->applyEstado($q, $filters['estado'] ?? null);

        if (($filters['tipo'] ?? null) === self::TIPO_TOTAL) {
            $q->whereRaw('bookings.paid_amount >= bookings.total_price - 0.009');
        } elseif (($filters['tipo'] ?? null) === self::TIPO_PRE) {
            $q->whereRaw('bookings.paid_amount < bookings.total_price - 0.009');
        }

        $term = trim((string) ($filters['pesquisa'] ?? ''));
        if ($term !== '') {
            $q->where(function (Builder $w) use ($term): void {
                $w->where('bookings.stripe_payment_intent_id', $term)
                    ->orWhereHas('client', fn (Builder $c) => $this->clientSearch($c, $term));
            });
        }

        return $q;
    }

    /**
     * Pagamentos Stripe feitos na Agenda.
     *
     * @param  list<int>  $storeIds
     */
    public function agendaQuery(array $storeIds, array $filters, int $tzStoreId): Builder
    {
        [$from, $to] = $this->range($filters, $tzStoreId);

        $q = AgendaStripePayment::query()
            ->whereIn('agenda_stripe_payments.store_id', $storeIds)
            ->whereBetween('agenda_stripe_payments.paid_at', [$from, $to]);

        $full = '(agenda_stripe_payments.total IS NOT NULL AND agenda_stripe_payments.amount + agenda_stripe_payments.wallet_amount >= agenda_stripe_payments.total - 0.009)';
        match ($filters['tipo'] ?? null) {
            self::TIPO_CAIXA => $q->where('agenda_stripe_payments.kind', AgendaStripePayment::KIND_CAIXA),
            self::TIPO_TOTAL => $q->where('agenda_stripe_payments.kind', AgendaStripePayment::KIND_RESERVA)->whereRaw($full),
            self::TIPO_PRE => $q->where('agenda_stripe_payments.kind', AgendaStripePayment::KIND_RESERVA)->whereRaw('NOT '.$full),
            default => null,
        };

        $term = trim((string) ($filters['pesquisa'] ?? ''));
        if ($term !== '') {
            $q->where(function (Builder $w) use ($term): void {
                $w->where('agenda_stripe_payments.stripe_payment_intent_id', $term)
                    ->orWhereHas('client', fn (Builder $c) => $this->clientSearch($c, $term));
            });
        }

        return $q;
    }

    private function clientSearch(Builder $c, string $term): void
    {
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';
        $digits = preg_replace('/\D/', '', $term);
        $c->where(function (Builder $w) use ($like, $digits): void {
            $w->where('name', 'like', $like)->orWhere('email', 'like', $like);
            if (strlen((string) $digits) >= 3) {
                $w->orWhere('phone', 'like', '%'.$digits.'%');
            }
        });
    }

    private function applyEstado(Builder $q, ?string $estado): void
    {
        match ($estado) {
            self::ESTADO_PAGO => $q->where('bookings.payment_status', Booking::PAYMENT_PAID),
            self::ESTADO_FALHADO => $q->where('bookings.payment_status', Booking::PAYMENT_FAILED),
            self::ESTADO_INCOMPLETO => $q->where('bookings.payment_status', Booking::PAYMENT_PENDING),
            self::ESTADO_ATENCAO => $this->scopeAtencao($q),
            default => null,
        };
    }

    private function scopeAtencao(Builder $q): Builder
    {
        return $q->where('bookings.payment_status', Booking::PAYMENT_PAID)
            ->whereNull('bookings.calendar_event_id')
            ->whereNotNull('bookings.finalize_failed_at')
            ->whereNull('bookings.finalize_resolved_at');
    }

    /**
     * Pagamentos que requerem atenção em todas as datas (para o aviso no topo do relatório).
     *
     * @param  list<int>  $storeIds
     */
    public function attentionCount(array $storeIds): int
    {
        return $this->scopeAtencao(Booking::query()->whereIn('bookings.store_id', $storeIds))->count();
    }

    /**
     * Totais do período (sem os filtros de estado/tipo/pesquisa): o que entrou e quantas tentativas falharam.
     *
     * @param  list<int>  $storeIds
     * @return array{recebido: float, carteira: float, pagos: int, pre_n: int, pre_valor: float, total_n: int, total_valor: float, caixa_n: int, caixa_valor: float, comissao: float, comissao_por_obter: int, liquido: float, falhados: int, incompletos: int}
     */
    public function totals(array $storeIds, array $filters, int $tzStoreId): array
    {
        $base = $this->bookingQuery($storeIds, ['desde' => $filters['desde'], 'ate' => $filters['ate']], $tzStoreId);
        $paid = (clone $base)->where('bookings.payment_status', Booking::PAYMENT_PAID)
            ->get(['bookings.id', 'bookings.paid_amount', 'bookings.total_price', 'bookings.wallet_applied_cents', 'bookings.stripe_payment_intent_id']);

        $out = ['recebido' => 0.0, 'carteira' => 0.0, 'pagos' => 0, 'pre_n' => 0, 'pre_valor' => 0.0, 'total_n' => 0, 'total_valor' => 0.0];
        foreach ($paid as $b) {
            $paidAmount = (float) $b->paid_amount;
            $wallet = max(0, (int) $b->wallet_applied_cents) / 100;
            $out['pagos']++;
            $out['recebido'] += max(0.0, $paidAmount - $wallet);
            $out['carteira'] += $wallet;
            if ($this->isFull($b)) {
                $out['total_n']++;
                $out['total_valor'] += $paidAmount;
            } else {
                $out['pre_n']++;
                $out['pre_valor'] += $paidAmount;
            }
        }
        // Comissões do Stripe (obtidas pelo comando booking:sync-stripe-fees; as que faltam contam como «por obter»).
        $fees = Payment::query()
            ->whereIn('booking_id', $paid->pluck('id'))
            ->where('status', Payment::STATUS_SUCCEEDED)
            ->get(['booking_id', 'stripe_fee'])
            ->keyBy('booking_id');
        $out['comissao'] = 0.0;
        $out['comissao_por_obter'] = 0;
        foreach ($paid as $b) {
            if ((string) ($b->stripe_payment_intent_id ?? '') === '') {
                continue; // só créditos: sem Stripe
            }
            $fee = $fees->get($b->id)?->stripe_fee;
            if ($fee === null) {
                $out['comissao_por_obter']++;
            } else {
                $out['comissao'] += (float) $fee;
            }
        }

        // Pagamentos Stripe da Agenda (pré-pagamentos da receção e MB WAY na caixa).
        $out['caixa_n'] = 0;
        $out['caixa_valor'] = 0.0;
        $agenda = $this->agendaQuery($storeIds, ['desde' => $filters['desde'], 'ate' => $filters['ate']], $tzStoreId)
            ->get(['id', 'kind', 'amount', 'wallet_amount', 'total', 'stripe_fee', 'stripe_fee_failed_at']);
        foreach ($agenda as $a) {
            $amount = (float) $a->amount;
            $wallet = (float) $a->wallet_amount;
            $out['pagos']++;
            $out['recebido'] += $amount;
            $out['carteira'] += $wallet;
            if ($a->kind === AgendaStripePayment::KIND_CAIXA) {
                $out['caixa_n']++;
                $out['caixa_valor'] += $amount;
            } elseif ($this->isAgendaFull($a)) {
                $out['total_n']++;
                $out['total_valor'] += $amount + $wallet;
            } else {
                $out['pre_n']++;
                $out['pre_valor'] += $amount + $wallet;
            }
            if ($a->stripe_fee !== null) {
                $out['comissao'] += (float) $a->stripe_fee;
            } elseif ($a->stripe_fee_failed_at === null) {
                $out['comissao_por_obter']++;
            }
        }

        $out['liquido'] = $out['recebido'] - $out['comissao'];
        foreach (['recebido', 'carteira', 'pre_valor', 'total_valor', 'caixa_valor', 'comissao', 'liquido'] as $k) {
            $out[$k] = round($out[$k], 2);
        }
        $out['falhados'] = (clone $base)->where('bookings.payment_status', Booking::PAYMENT_FAILED)->count();
        $out['incompletos'] = (clone $base)->where('bookings.payment_status', Booking::PAYMENT_PENDING)->count();

        return $out;
    }

    /**
     * Linhas prontas a mostrar/exportar, pela ordem de {@see query()}.
     *
     * @param  iterable<object{origem: string, ref_id: int}>  $refs
     * @return Collection<int, object>
     */
    public function present(iterable $refs): Collection
    {
        $refs = collect($refs);
        $bookingIds = $refs->where('origem', self::ORIGEM_BOOKING)->pluck('ref_id')->map(fn ($id) => (int) $id)->all();
        $agendaIds = $refs->where('origem', self::ORIGEM_AGENDA)->pluck('ref_id')->map(fn ($id) => (int) $id)->all();
        $bookings = $bookingIds === [] ? collect() : $this->presentBookings(Booking::query()->whereIn('id', $bookingIds)->get())->keyBy(fn ($r) => $r->booking->id);
        $agenda = $agendaIds === [] ? collect() : $this->presentAgenda(AgendaStripePayment::query()->whereIn('id', $agendaIds)->get())->keyBy(fn ($r) => $r->agenda->id);

        return $refs->map(fn ($ref) => $ref->origem === self::ORIGEM_AGENDA
            ? $agenda->get((int) $ref->ref_id)
            : $bookings->get((int) $ref->ref_id))
            ->filter()
            ->values();
    }

    /**
     * @param  iterable<AgendaStripePayment>  $payments
     * @return Collection<int, object>
     */
    public function presentAgenda(iterable $payments): Collection
    {
        $payments = new \Illuminate\Database\Eloquent\Collection(collect($payments)->all());
        $payments->load([
            'client:id,name,phone',
            'calendarEvent:id,status,start_at,store_id,wallet_credit_amount_cents,avisou_dentro_prazo',
            'calendarEvent.eventServiceItems.service:id,name',
            'sale:id,calendar_event_id,numero_fatura,payment_method,status,invoice_status,vendus_document_id',
            'staff:id,name',
        ]);
        $testModeByStore = [];

        return $payments->map(function (AgendaStripePayment $a) use (&$testModeByStore) {
            $event = $a->calendarEvent;
            $amount = (float) $a->amount;
            $wallet = (float) $a->wallet_amount;
            $isCaixa = $a->kind === AgendaStripePayment::KIND_CAIXA;
            $isFull = ! $isCaixa && $this->isAgendaFull($a);
            $storeId = (int) $a->store_id;
            $testModeByStore[$storeId] ??= str_starts_with(StripeCredentials::secretKey($storeId), 'sk_test');
            $pi = (string) $a->stripe_payment_intent_id;
            $total = $a->total !== null ? (float) $a->total : $amount + $wallet;
            $percent = ! $isCaixa && ! $isFull && $total > 0 ? (int) round(($amount + $wallet) / $total * 100) : null;
            [, , $nota] = $event ? $this->estadoMarcacao($event) : [null, null, null];

            return (object) [
                'origem' => self::ORIGEM_AGENDA,
                'origem_label' => 'Agenda',
                'booking' => null,
                'agenda' => $a,
                'detail_url' => route('relatorios.booking-pagamentos.detalhe-agenda', ['payment' => $a->id]),
                'created_at' => $a->paid_at,
                'client' => $a->client,
                'event' => $event,
                'servicos' => $event ? $event->eventServiceItems->map(fn ($i) => $i->service?->name)->filter()->unique()->implode(', ') : '',
                'tipo' => $isCaixa ? self::TIPO_CAIXA : ($isFull ? self::TIPO_TOTAL : self::TIPO_PRE),
                'tipo_label' => $isCaixa ? 'Pagamento na caixa' : ($isFull ? 'Pagamento total' : 'Pré-pagamento'.($percent ? ' · '.$percent.'%' : '')),
                'percent' => $percent,
                'valor' => $isCaixa ? $amount : $amount + $wallet,
                'total' => $total,
                'stripe_valor' => $amount,
                'carteira' => $wallet,
                'metodo' => $a->method === AgendaStripePayment::METHOD_CARD ? 'Cartão guardado' : 'MBWay',
                'estado' => self::ESTADO_PAGO,
                'estado_label' => 'Pago',
                'estado_nota' => $nota,
                'fatura' => $a->sale?->numero_fatura,
                'sale' => $a->sale,
                'staff' => $a->staff?->name,
                'comissao' => $a->stripe_fee !== null ? (float) $a->stripe_fee : null,
                'liquido' => $a->stripe_net !== null ? (float) $a->stripe_net : null,
                'comissao_pendente' => $a->stripe_fee === null && $a->stripe_fee_failed_at === null,
                'comissao_falhou' => $a->stripe_fee === null && $a->stripe_fee_failed_at !== null,
                'payment_intent' => $pi,
                'stripe_url' => 'https://dashboard.stripe.com/'.($testModeByStore[$storeId] ? 'test/' : '').'payments/'.$pi,
            ];
        })->values();
    }

    /**
     * @param  iterable<Booking>  $bookings
     * @return Collection<int, object>
     */
    public function presentBookings(iterable $bookings): Collection
    {
        $bookings = new \Illuminate\Database\Eloquent\Collection(collect($bookings)->all());
        $bookings->load([
            'client:id,name,phone',
            'calendarEvent:id,status,start_at,store_id,wallet_credit_amount_cents,avisou_dentro_prazo',
            'calendarEvent.eventServiceItems.service:id,name',
            'payments',
        ]);

        $eventIds = $bookings->pluck('calendar_event_id')->filter()->unique()->values();
        $sales = $eventIds->isEmpty() ? collect() : Sale::query()
            ->whereIn('calendar_event_id', $eventIds)
            ->where('scope', Sale::SCOPE_BOOKING_RESERVA)
            ->orderBy('id')
            ->get(['id', 'calendar_event_id', 'numero_fatura', 'payment_method', 'status', 'invoice_status', 'vendus_document_id'])
            ->groupBy('calendar_event_id');
        $methodLabels = Sale::paymentMethods();
        $testModeByStore = [];

        return $bookings->map(function (Booking $b) use ($sales, $methodLabels, &$testModeByStore) {
            $event = $b->calendarEvent;
            $sale = $event ? ($sales->get($event->id)?->firstWhere('status', '!=', Sale::STATUS_ANULADO) ?? $sales->get($event->id)?->last()) : null;
            $paid = (float) $b->paid_amount;
            $wallet = max(0, (int) $b->wallet_applied_cents) / 100;
            $isFull = $this->isFull($b);
            $pi = (string) ($b->stripe_payment_intent_id ?? '');
            $storeId = (int) $b->store_id;
            $testModeByStore[$storeId] ??= str_starts_with(StripeCredentials::secretKey($storeId), 'sk_test');

            [$estado, $estadoLabel, $estadoNota] = $this->estado($b, $event);
            $succeeded = $b->payments->first(fn (Payment $p) => $p->status === Payment::STATUS_SUCCEEDED);

            $method = '—';
            if ($b->payment_status === Booking::PAYMENT_PAID) {
                if ($sale && $sale->payment_method) {
                    $method = $sale->payment_method === Sale::PAYMENT_CARTAO
                        ? 'Cartão (Stripe)'
                        : ($methodLabels[$sale->payment_method] ?? $sale->payment_method);
                } elseif ($pi === '' && $wallet > 0) {
                    $method = 'Créditos';
                }
            }

            return (object) [
                'origem' => self::ORIGEM_BOOKING,
                'origem_label' => 'Booking',
                'booking' => $b,
                'agenda' => null,
                'detail_url' => route('relatorios.booking-pagamentos.detalhe', ['booking' => $b->id]),
                'percent' => ! $isFull && (int) $b->deposit_percent_used > 0 && (int) $b->deposit_percent_used < 100 ? (int) $b->deposit_percent_used : null,
                'staff' => null,
                'created_at' => $b->created_at,
                'client' => $b->client,
                'event' => $event,
                'servicos' => $event ? $event->eventServiceItems->map(fn ($i) => $i->service?->name)->filter()->unique()->implode(', ') : '',
                'tipo' => $isFull ? self::TIPO_TOTAL : self::TIPO_PRE,
                'tipo_label' => $isFull ? 'Pagamento total' : 'Pré-pagamento'.((int) $b->deposit_percent_used > 0 && (int) $b->deposit_percent_used < 100 ? ' · '.(int) $b->deposit_percent_used.'%' : ''),
                'valor' => $paid,
                'total' => (float) $b->total_price,
                'stripe_valor' => max(0.0, round($paid - $wallet, 2)),
                'carteira' => $wallet,
                'metodo' => $method,
                'estado' => $estado,
                'estado_label' => $estadoLabel,
                'estado_nota' => $estadoNota,
                'fatura' => $sale?->numero_fatura,
                'sale' => $sale,
                // Comissão do Stripe: null = ainda por obter (ou pagamento só com créditos / não pago).
                'comissao' => $succeeded?->stripe_fee !== null ? (float) $succeeded->stripe_fee : null,
                'liquido' => $succeeded?->stripe_net !== null ? (float) $succeeded->stripe_net : null,
                'comissao_pendente' => $b->payment_status === Booking::PAYMENT_PAID && $pi !== '' && $succeeded?->stripe_fee === null && $succeeded?->stripe_fee_failed_at === null,
                'comissao_falhou' => $succeeded?->stripe_fee === null && $succeeded?->stripe_fee_failed_at !== null,
                'payment_intent' => $pi !== '' ? $pi : null,
                'stripe_url' => $pi !== '' ? 'https://dashboard.stripe.com/'.($testModeByStore[$storeId] ? 'test/' : '').'payments/'.$pi : null,
            ];
        })->values();
    }

    /**
     * Detalhe de um pagamento (painel lateral do relatório): a linha da tabela, as tentativas no Stripe
     * e a loja da marcação.
     *
     * @return array{row: object, tentativas: Collection<int, Payment>, loja: ?string}
     */
    public function detail(Booking $booking): array
    {
        $row = $this->presentBookings([$booking])->first();
        $booking->loadMissing(['calendarEvent.store:id,name']);

        return [
            'row' => $row,
            'tentativas' => $booking->payments->sortBy('created_at')->values(),
            'loja' => $booking->calendarEvent?->store?->name,
        ];
    }

    /**
     * Detalhe de um pagamento Stripe da Agenda (painel lateral).
     *
     * @return array{row: object, tentativas: Collection<int, Payment>, loja: ?string}
     */
    public function detailAgenda(AgendaStripePayment $payment): array
    {
        $row = $this->presentAgenda([$payment])->first();
        $payment->loadMissing(['store:id,name']);

        return ['row' => $row, 'tentativas' => collect(), 'loja' => $payment->store?->name];
    }

    private function isAgendaFull(AgendaStripePayment $a): bool
    {
        $total = $a->total !== null ? (float) $a->total : 0.0;

        return $a->kind === AgendaStripePayment::KIND_RESERVA && $total > 0
            && (float) $a->amount + (float) $a->wallet_amount >= $total - 0.009;
    }

    /** @return array{0: string, 1: string, 2: ?string} estado, rótulo, nota */
    private function estado(Booking $b, ?CalendarEvent $event): array
    {
        if ($b->payment_status === Booking::PAYMENT_FAILED) {
            $msg = $b->payments->first(fn (Payment $p) => $p->status === Payment::STATUS_FAILED)?->failure_message;

            return [self::ESTADO_FALHADO, 'Falhado', $msg && $msg !== 'payment_failed' ? $msg : null];
        }
        if ($b->payment_status !== Booking::PAYMENT_PAID) {
            return [self::ESTADO_INCOMPLETO, 'Incompleto', 'A cliente não concluiu o pagamento.'];
        }
        if (! $event) {
            if ($b->finalize_resolved_at !== null) {
                return [self::ESTADO_PAGO, 'Pago', 'Marcação não criada automaticamente · resolvido à mão a '.$b->finalize_resolved_at->format('d/m/Y').'.'];
            }
            if ($b->finalize_failed_at !== null) {
                return [self::ESTADO_ATENCAO, 'Requer atenção', 'A marcação não foi criada automaticamente. Crie-a na Agenda (ou devolva o valor) e marque como resolvido.'
                    .($b->finalize_error ? ' Erro: '.$b->finalize_error : '')];
            }

            return [self::ESTADO_PAGO, 'Pago', 'Marcação a ser criada (uns minutos depois do pagamento).'];
        }

        return $this->estadoMarcacao($event);
    }

    /** @return array{0: string, 1: string, 2: ?string} estado, rótulo, nota (o que aconteceu depois à marcação) */
    private function estadoMarcacao(CalendarEvent $event): array
    {
        $nota = match ($event->status) {
            CalendarEvent::STATUS_CANCELADO => ((int) ($event->wallet_credit_amount_cents ?? 0)) > 0
                ? 'Marcação cancelada · '.number_format(((int) $event->wallet_credit_amount_cents) / 100, 2, ',', ' ').' € passaram a créditos'
                : ($event->avisou_dentro_prazo === false ? 'Marcação cancelada fora do prazo · sem créditos' : 'Marcação cancelada'),
            CalendarEvent::STATUS_FALTOU => 'A cliente faltou',
            CalendarEvent::STATUS_COMPLETO => 'Marcação concluída',
            default => null,
        };

        return [self::ESTADO_PAGO, 'Pago', $nota];
    }

    private function isFull(Booking $b): bool
    {
        $total = (float) $b->total_price;

        return $total > 0 && (float) $b->paid_amount >= $total - 0.009;
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function range(array $filters, int $tzStoreId): array
    {
        $tz = StoreBusinessTime::timezoneForStore($tzStoreId);

        return [
            Carbon::createFromFormat('Y-m-d', $filters['desde'], $tz)->startOfDay()->utc(),
            Carbon::createFromFormat('Y-m-d', $filters['ate'], $tz)->endOfDay()->utc(),
        ];
    }
}
