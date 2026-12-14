<?php

namespace App\Services;

use App\Models\AgendaStripePayment;
use App\Models\CalendarEvent;
use App\Models\Sale;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Stripe\PaymentIntent;

/**
 * Regista os pagamentos Stripe feitos na Agenda para o relatório Pagamentos Stripe (e para obter a comissão).
 * Nunca impede o pagamento: um erro aqui só fica no log.
 */
class AgendaStripePaymentRecorder
{
    /** Pré-pagamento cobrado pela receção (MB WAY ou cartão guardado). */
    public function recordReserva(CalendarEvent $event, PaymentIntent $intent, ?Sale $sale, int $stripeCents, int $walletCents, float $total, ?int $staffUserId): void
    {
        $this->record([
            'store_id' => (int) $event->store_id,
            'calendar_event_id' => $event->id,
            'client_id' => $event->client_id,
            'sale_id' => $sale?->id,
            'staff_user_id' => $staffUserId,
            'kind' => AgendaStripePayment::KIND_RESERVA,
            'method' => AgendaStripePayment::methodFromTypes($intent->payment_method_types ?? []),
            'amount' => round($stripeCents / 100, 2),
            'wallet_amount' => round(max(0, $walletCents) / 100, 2),
            'total' => round($total, 2),
        ], $intent);
    }

    /** Pagamento MB WAY na caixa da Agenda. */
    public function recordCaixa(CalendarEvent $anchorEvent, PaymentIntent $intent, ?Sale $sale, ?int $staffUserId): void
    {
        $this->record([
            'store_id' => (int) $anchorEvent->store_id,
            'calendar_event_id' => $anchorEvent->id,
            'client_id' => $sale?->client_id ?? $anchorEvent->client_id,
            'sale_id' => $sale?->id,
            'staff_user_id' => $staffUserId,
            'kind' => AgendaStripePayment::KIND_CAIXA,
            'method' => AgendaStripePayment::methodFromTypes($intent->payment_method_types ?? []),
            'amount' => round(((int) ($intent->amount ?? 0)) / 100, 2),
            'wallet_amount' => 0,
            'total' => $sale ? round((float) $sale->total, 2) : null,
        ], $intent);
    }

    /** @param  array<string, mixed>  $attrs */
    private function record(array $attrs, PaymentIntent $intent): void
    {
        try {
            $pi = (string) ($intent->id ?? '');
            if ($pi === '') {
                return;
            }
            $existing = AgendaStripePayment::query()->where('stripe_payment_intent_id', $pi)->first();
            if ($existing) {
                // Idempotente (browser + webhook): só completa o que faltava.
                if ($existing->sale_id === null && ! empty($attrs['sale_id'])) {
                    $existing->forceFill(['sale_id' => $attrs['sale_id']])->save();
                }

                return;
            }
            $created = (int) ($intent->created ?? 0);
            AgendaStripePayment::query()->create($attrs + [
                'stripe_payment_intent_id' => $pi,
                'paid_at' => $created > 0 ? Carbon::createFromTimestamp($created) : now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('agenda_stripe_payment_record_failed', [
                'payment_intent_id' => $intent->id ?? null,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
