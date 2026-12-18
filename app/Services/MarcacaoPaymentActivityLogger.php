<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use App\Support\ActivityLogContext;
use App\Support\ApplicableFees;
use App\Support\PaymentMethodCatalog;
use Illuminate\Support\Collection;

class MarcacaoPaymentActivityLogger
{
    public function logMarcacaoPaga(CalendarEvent $event, Sale $sale, ?User $causer = null): void
    {
        $this->write($event, 'marcacao_paga', 'Marcação paga', [
            'sale_id' => $sale->id,
            'numero_fatura' => $sale->numero_fatura,
            'total' => (float) $sale->total,
            'valor_pago' => (float) $sale->valor_pago,
            'payment_method' => $sale->payment_method,
            'scope' => $sale->scope,
        ], $causer);
    }

    public function logFaturaGerada(CalendarEvent $event, Sale $sale, ?User $causer = null): void
    {
        if ($sale->isInvoiceDraft()) {
            return;
        }

        $this->write($event, 'fatura_gerada', 'Fatura gerada', [
            'sale_id' => $sale->id,
            'numero_fatura' => $sale->numero_fatura,
            'total' => (float) $sale->total,
            'scope' => $sale->scope,
            'invoice_status' => $sale->invoice_status,
        ], $causer);
    }

    /**
     * @param  iterable<int, Sale>  $sales
     */
    public function logVendaAnulada(
        CalendarEvent $event,
        iterable $sales,
        string $reason,
        bool $finalInvoiceOnly,
        ?User $causer = null,
    ): void {
        $salesCollection = $sales instanceof Collection ? $sales : collect($sales);
        $activeSales = $salesCollection
            ->filter(fn (Sale $sale) => $sale->scope !== Sale::SCOPE_BOOKING_RESERVA)
            ->values();

        if ($activeSales->isEmpty()) {
            return;
        }

        $invoiceLabels = $activeSales
            ->map(fn (Sale $sale) => $sale->invoiceListLabel())
            ->filter()
            ->values()
            ->all();

        $description = $finalInvoiceOnly ? 'Fatura final anulada' : 'Venda anulada';

        $this->write($event, 'venda_anulada', $description, [
            'sale_ids' => $activeSales->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'numero_fatura' => implode(', ', $invoiceLabels),
            'motivo' => trim($reason) !== '' ? trim($reason) : null,
            'final_invoice_only' => $finalInvoiceOnly,
            'nota_credito' => $activeSales->contains(fn (Sale $sale) => $sale->vendus_credit_note_id !== null),
            'vendas_anuladas' => $activeSales->count(),
        ], $causer);
    }

    public function logPrePagamentoRecebido(
        CalendarEvent $event,
        float $amount,
        ?Sale $sale = null,
        ?User $causer = null,
    ): void {
        $properties = [
            'valor' => round($amount, 2),
        ];

        if ($sale instanceof Sale) {
            $properties['sale_id'] = $sale->id;
            $properties['numero_fatura'] = $sale->numero_fatura;
            $properties['payment_method'] = $sale->payment_method;
        }
        // Na receção: quanto fica a faltar (o valor, o método e a fatura já aparecem acima).
        [$total, $due] = $this->totalAndDue($event);
        $properties['alteracoes'] = array_values(array_filter([
            $total > 0 ? 'Total da marcação: '.$this->eur($total) : null,
            'Falta pagar: '.$this->eur($due),
        ]));

        $this->write($event, 'pre_pagamento', 'Pré-pagamento recebido', $properties, $causer);

        if ($sale instanceof Sale) {
            $this->logFaturaGerada($event, $sale, $causer);
        }
    }

    /**
     * Pré-pagamento ou pagamento total feito pela cliente no booking: quanto pagou, como, créditos usados
     * e o que falta pagar na loja.
     */
    public function logBookingPrePagamento(CalendarEvent $event, Booking $booking, ?Sale $sale = null): void
    {
        $paid = round((float) $booking->paid_amount, 2);
        $total = round((float) $booking->total_price, 2);
        $wallet = round(max(0, (int) $booking->wallet_applied_cents) / 100, 2);
        $isFull = $total > 0 && $paid >= $total - 0.009;
        $labels = PaymentMethodCatalog::labels((int) $event->store_id);

        // No booking o cartão é escrito pela cliente na altura: não é «Cartão guardado».
        $method = $sale?->payment_method
            ? ($sale->payment_method === Sale::PAYMENT_CARTAO ? 'Cartão (Stripe)' : ($labels[$sale->payment_method] ?? $sale->payment_method))
            : null;
        if ($method === null && $wallet > 0 && $paid - $wallet <= 0.009) {
            $method = 'Créditos';
        }
        $percent = (int) $booking->deposit_percent_used;

        $lines = [
            'Pago: '.$this->eur($paid).($isFull ? ' (pagamento total)' : ' de '.$this->eur($total).($percent > 0 && $percent < 100 ? ' ('.$percent.'%)' : '')),
        ];
        if ($method !== null) {
            $lines[] = 'Método: '.$method;
        }
        if ($wallet > 0) {
            $lines[] = 'Créditos usados: '.$this->eur($wallet).' · no Stripe: '.$this->eur(max(0, $paid - $wallet));
        }
        $lines[] = 'Falta pagar na loja: '.$this->eur(max(0, $total - $paid));
        if ($sale?->numero_fatura) {
            $lines[] = 'Fatura: '.$sale->numero_fatura;
        }

        $properties = ['alteracoes' => $lines];
        $causer = $this->resolveCauser(null, null);
        if (! $causer instanceof User) {
            $properties['synthetic_causer_label'] = $this->clientLabel($event->client, 'booking online');
        }

        $this->write($event, 'pre_pagamento', $isFull ? 'Pagamento total no booking' : 'Pré-pagamento no booking', $properties, $causer);
    }

    /**
     * Cancelamento: quem cancelou, motivo, prazo e o que aconteceu ao pré-pagamento (créditos ou retido).
     */
    public function logCancelamento(
        CalendarEvent $event,
        bool $hasPaidDeposit,
        int $depositCents,
        int $creditedCents,
        ?string $deadlineFormatted = null,
    ): void {
        $lines = [];
        if ($event->cancelled_by) {
            $lines[] = 'Cancelado por: '.($event->cancelled_by === CalendarEvent::CANCELLED_BY_STORE ? 'Loja' : 'Cliente');
        }
        $reason = trim((string) ($event->cancellation_reason ?? ''));
        if ($reason !== '') {
            $lines[] = 'Motivo: '.$reason;
        }
        $notes = trim((string) ($event->cancellation_notes ?? ''));
        if ($notes !== '') {
            $lines[] = 'Notas: '.$notes;
        }

        $limit = $deadlineFormatted ? ' (limite '.$deadlineFormatted.')' : '';
        $lines[] = match (true) {
            $event->incident_waived_at !== null => 'Prazo: não se aplica (o motivo não conta como falta)',
            $event->cancelled_by === CalendarEvent::CANCELLED_BY_STORE => 'Prazo: não se aplica (cancelado pela loja)',
            (bool) $event->notice_overridden => 'Prazo: corrigido pela receção — a cliente avisou dentro do prazo'.$limit,
            (bool) $event->avisou_dentro_prazo => 'Prazo: avisou dentro do prazo'.$limit,
            default => 'Prazo: fora do prazo'.$limit,
        };
        $lines[] = 'Conta como falta: '.((bool) $event->avisou_dentro_prazo ? 'Não' : 'Sim');

        if ($hasPaidDeposit && $depositCents > 0) {
            $lines[] = 'Pré-pagamento: '.$this->eur($depositCents / 100);
            $lines[] = $creditedCents > 0
                ? 'Créditos devolvidos à cliente: '.$this->eur($creditedCents / 100)
                : 'Pré-pagamento retido pela loja: '.$this->eur($depositCents / 100);
        } else {
            $lines[] = 'Sem pré-pagamento';
        }

        $properties = ['alteracoes' => $lines];
        $causer = $this->resolveCauser(null, null);
        if (! $causer instanceof User) {
            $properties['synthetic_causer_label'] = $this->clientLabel($event->client, null);
        }

        $this->write($event, 'cancelamento', 'Cancelamento: pagamento e créditos', $properties, $causer);
    }

    /**
     * «Anular pagamento» (admin): o que foi anulado, créditos devolvidos, reembolso no Stripe e o que tem de ser devolvido à mão.
     *
     * @param  list<string>  $lines
     */
    public function logPagamentoAnulado(CalendarEvent $event, array $lines, ?User $causer): void
    {
        $this->write($event, 'pagamento_anulado', 'Pagamento anulado', ['alteracoes' => array_values($lines)], $causer);
    }

    /** Reembolso em € dos créditos da cliente (dashboard de clientes → Créditos dos clientes). */
    public function logReembolsoCreditos(Client $client, int $amountCents, string $methodLabel, ?string $note, int $balanceAfterCents): void
    {
        $lines = [
            'Valor devolvido: '.$this->eur($amountCents / 100),
            'Método: '.$methodLabel,
            'Créditos que ficam: '.$this->eur($balanceAfterCents / 100),
        ];
        if ($note !== null && trim($note) !== '') {
            $lines[] = 'Nota: '.trim($note);
        }

        $logger = activity()
            ->performedOn($client)
            ->event('creditos_reembolso')
            ->withProperties(['alteracoes' => $lines]);
        $causer = $this->resolveCauser(null, null);
        if ($causer instanceof User) {
            $logger->causedBy($causer);
        }
        $logger->log('Reembolso de créditos');
    }

    /** @return array{0: float, 1: float} total da marcação e o que falta pagar */
    private function totalAndDue(CalendarEvent $event): array
    {
        try {
            $event->loadMissing('eventServiceItems.extras.extra');
            $total = (float) ApplicableFees::chargeSubtotalForCalendarEvent($event, $event->eventServiceItems);

            return [round($total, 2), round(max(0, ApplicableFees::amountDueCashFromEventId((int) $event->id, $total)), 2)];
        } catch (\Throwable) {
            return [0.0, 0.0];
        }
    }

    private function eur(float $value): string
    {
        return number_format($value, 2, ',', ' ').' €';
    }

    private function clientLabel(?Client $client, ?string $channel): string
    {
        $name = trim((string) ($client?->name ?? ''));
        $suffix = $channel !== null ? ' (cliente · '.$channel.')' : ' (cliente)';

        return ($name !== '' ? $name : 'Cliente').$suffix;
    }

    /**
     * @param  Collection<int, CalendarEvent>  $events
     */
    public function logCheckoutCompleted(Collection $events, Sale $sale, ?User $causer = null): void
    {
        $causer = $this->resolveCauser(null, $causer);

        foreach ($events as $event) {
            $this->logMarcacaoPaga($event, $sale, $causer);
            $this->logFaturaGerada($event, $sale, $causer);
        }
    }

    public function logFaturaGeradaForSale(Sale $sale, ?User $causer = null): void
    {
        if ($sale->isInvoiceDraft()) {
            return;
        }

        $causer = $this->resolveCauser(null, $causer);

        foreach ($this->eventsForSale($sale) as $event) {
            $this->logFaturaGerada($event, $sale, $causer);
        }
    }

    /**
     * @return Collection<int, CalendarEvent>
     */
    public function eventsForSale(Sale $sale): Collection
    {
        $sale->loadMissing('settledEvents');

        if ($sale->settledEvents->isNotEmpty()) {
            return $sale->settledEvents->values();
        }

        $primary = $sale->calendarEvent;
        if ($primary instanceof CalendarEvent) {
            return collect([$primary]);
        }

        return collect();
    }

    public function resolveCauser(?int $userId = null, ?User $explicit = null): ?User
    {
        if ($explicit instanceof User) {
            return $explicit;
        }

        $authUser = auth()->user();
        if ($authUser instanceof User) {
            return $authUser;
        }

        if ($userId !== null && $userId > 0) {
            return User::query()->find($userId);
        }

        return null;
    }

    private function write(CalendarEvent $event, string $eventName, string $description, array $properties, ?User $causer = null): void
    {
        $line = ActivityLogContext::marcacaoLine($event);
        if ($line !== null) {
            $properties['contexto'] = $line;
        }

        $logger = activity()
            ->performedOn($event)
            ->event($eventName)
            ->withProperties($properties);

        $causer = $this->resolveCauser(null, $causer);
        if ($causer instanceof User) {
            $logger->causedBy($causer);
        }

        $logger->log($description);
    }
}
