<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\AgendaStripePayment;
use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\Sale;
use App\Support\ActivityLogDisplay;
use App\Support\ApplicableFees;
use App\Support\PaymentMethodCatalog;
use App\Support\StripeCredentials;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Agenda → botão «Pago» → «Ver pagamento»: o que foi pago na marcação, como, faturas e histórico.
 * Só leitura.
 */
class MarcacaoPaymentDetailsService
{
    private const HISTORY_EVENTS = ['pre_pagamento', 'marcacao_paga', 'fatura_gerada', 'venda_anulada', 'pagamento_anulado', 'cancelamento'];

    /**
     * @return array{total: float, pago: float, falta: float, vendas: Collection<int, object>, booking: ?object, historico: Collection<int, object>}
     */
    public function forEvent(CalendarEvent $event): array
    {
        $storeId = (int) $event->store_id;
        $event->loadMissing('eventServiceItems.extras.extra');
        $total = round((float) ApplicableFees::chargeSubtotalForCalendarEvent($event, $event->eventServiceItems), 2);
        $pago = round((float) ApplicableFees::marcacaoMoneyTowardSubtotal((int) $event->id, false), 2);
        $falta = round(max(0, ApplicableFees::amountDueCashFromEventId((int) $event->id, $total)), 2);

        $labels = PaymentMethodCatalog::labels($storeId) + Sale::paymentMethods($storeId);
        $stripeTest = str_starts_with(StripeCredentials::secretKey($storeId), 'sk_test');
        $stripeUrl = fn (?string $pi) => $pi ? 'https://dashboard.stripe.com/'.($stripeTest ? 'test/' : '').'payments/'.$pi : null;

        // Vendas da marcação, incluindo as que pagaram várias marcações de uma vez.
        $pivotSaleIds = DB::table('sale_calendar_events')->where('calendar_event_id', $event->id)->pluck('sale_id')->all();
        $sales = Sale::query()
            ->where(fn ($q) => $q->where('calendar_event_id', $event->id)->orWhereIn('id', $pivotSaleIds))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $otherEventsBySale = DB::table('sale_calendar_events')
            ->whereIn('sale_id', $sales->pluck('id')->all())
            ->where('calendar_event_id', '!=', $event->id)
            ->select('sale_id', DB::raw('count(*) as n'))
            ->groupBy('sale_id')
            ->pluck('n', 'sale_id');
        $stripeBySale = AgendaStripePayment::query()
            ->with('staff:id,name')
            ->whereIn('sale_id', $sales->pluck('id')->all())
            ->get()
            ->keyBy('sale_id');
        $booking = Booking::query()->where('calendar_event_id', $event->id)->first();

        $vendas = $sales->map(function (Sale $s) use ($labels, $otherEventsBySale, $stripeBySale, $booking, $stripeUrl) {
            $stripe = $stripeBySale->get($s->id);
            $pi = $stripe?->stripe_payment_intent_id;
            if (! $pi && $s->scope === Sale::SCOPE_BOOKING_RESERVA && $booking?->stripe_payment_intent_id) {
                $pi = $booking->stripe_payment_intent_id;
            }

            return (object) [
                'id' => $s->id,
                'data' => $s->created_at,
                'tipo' => match ($s->scope) {
                    Sale::SCOPE_BOOKING_RESERVA => 'Pré-pagamento',
                    Sale::SCOPE_CAIXA_LIQUIDACAO => 'Pagamento na loja',
                    default => 'Venda',
                },
                'metodo' => $s->scope === Sale::SCOPE_BOOKING_RESERVA && $s->payment_method === Sale::PAYMENT_CARTAO
                    ? 'Cartão (Stripe)'
                    : ($labels[$s->payment_method] ?? ($s->payment_method ?: '—')),
                'valor' => round((float) ($s->valor_pago ?? $s->total ?? 0), 2),
                'gorjeta' => round((float) ($s->gorjeta ?? 0), 2),
                'fatura' => $s->numero_fatura,
                'anulada' => $s->status === Sale::STATUS_ANULADO,
                'pagamento_anulado' => $s->payment_reversed_at !== null,
                'anulada_em' => $s->cancelled_at,
                'motivo_anulacao' => $s->cancellation_reason,
                'rascunho' => $s->isInvoiceDraft(),
                'outras_marcacoes' => (int) ($otherEventsBySale[$s->id] ?? 0),
                'cobrado_por' => $stripe?->staff?->name,
                'stripe_pi' => $pi,
                'stripe_url' => $stripeUrl($pi),
                'pdf_url' => $s->vendus_document_id ? route('sales.vendus.pdf', $s) : ($s->numero_fatura ? route('sales.pdf', $s) : null),
            ];
        });

        $bookingInfo = null;
        if ($booking && (float) $booking->paid_amount > 0) {
            $wallet = round(max(0, (int) $booking->wallet_applied_cents) / 100, 2);
            $paid = round((float) $booking->paid_amount, 2);
            $bookingInfo = (object) [
                'pago' => $paid,
                'creditos' => $wallet,
                'stripe' => round(max(0, $paid - $wallet), 2),
                'data' => $booking->created_at,
                'stripe_pi' => $booking->stripe_payment_intent_id,
                'stripe_url' => $stripeUrl($booking->stripe_payment_intent_id),
            ];
        }

        $historico = Activity::query()
            ->where('subject_type', $event->getMorphClass())
            ->where('subject_id', $event->id)
            ->whereIn('event', self::HISTORY_EVENTS)
            ->with('causer')
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(fn (Activity $a) => (object) [
                'data' => $a->created_at,
                'titulo' => $a->description,
                'quem' => ActivityLogDisplay::causerLabel($a),
                'linhas' => array_values(array_filter((array) ($a->properties['alteracoes'] ?? []), 'is_string')),
            ]);

        return [
            'total' => $total,
            'pago' => $pago,
            'falta' => $falta,
            'vendas' => $vendas,
            'booking' => $bookingInfo,
            'historico' => $historico,
        ];
    }
}
