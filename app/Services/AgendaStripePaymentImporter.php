<?php

namespace App\Services;

use App\Models\AgendaMbwayPendingPayment;
use App\Models\AgendaStripePayment;
use App\Models\CalendarEvent;
use App\Models\Sale;
use App\Models\Store;
use App\Support\StripeCredentials;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Stripe\PaymentIntent;

/**
 * Importa do Stripe os pagamentos feitos na Agenda antes de passarem a ser registados
 * (comando stripe:import-agenda-payments). Procura pelos metadados que a Agenda sempre pôs nos pagamentos:
 * pré-pagamentos da receção (agenda_deposit=1) e MB WAY na caixa (agenda_flow=checkout).
 */
class AgendaStripePaymentImporter
{
    /**
     * @param  Collection<int, Store>  $stores
     * @param  callable(string): void  $log
     * @return array{importados: int, existentes: int, ignorados: int}
     */
    public function import(Collection $stores, Carbon $desde, callable $log): array
    {
        $out = ['importados' => 0, 'existentes' => 0, 'ignorados' => 0];
        // Lojas com a mesma conta Stripe: procura uma vez por conta.
        $byAccount = $stores
            ->filter(fn (Store $s) => StripeCredentials::isReady((int) $s->id))
            ->groupBy(fn (Store $s) => StripeCredentials::secretKey((int) $s->id));

        foreach ($byAccount as $accountStores) {
            $storeIds = $accountStores->pluck('id')->map(fn ($id) => (int) $id)->all();
            $searchStoreId = $storeIds[0];
            $log('Conta Stripe das lojas '.$accountStores->pluck('name')->implode(', ').'…');
            $queries = [
                AgendaStripePayment::KIND_RESERVA => "status:'succeeded' AND metadata['agenda_deposit']:'1' AND created>=".$desde->timestamp,
                AgendaStripePayment::KIND_CAIXA => "status:'succeeded' AND metadata['agenda_flow']:'checkout' AND created>=".$desde->timestamp,
            ];
            foreach ($queries as $kind => $query) {
                foreach ($this->search($searchStoreId, $query) as $intent) {
                    $result = $this->importIntent($intent, $kind, $storeIds);
                    $out[$result]++;
                }
            }
        }

        return $out;
    }

    /**
     * Pesquisa do Stripe (todas as páginas), com a comissão já incluída.
     *
     * @return iterable<PaymentIntent>
     */
    protected function search(int $storeId, string $query): iterable
    {
        StripeCredentials::configureSdk($storeId);
        $params = ['query' => $query, 'limit' => 100, 'expand' => ['data.latest_charge.balance_transaction']];
        do {
            $page = PaymentIntent::search($params);
            foreach ($page->data as $intent) {
                yield $intent;
            }
            $params['page'] = $page->next_page ?? null;
        } while (($page->has_more ?? false) && $params['page']);
    }

    /**
     * Pagamentos da caixa (cartão guardado / MB WAY) de uma marcação que o CRM não registou:
     * procura-os no Stripe pela marcação e cria as linhas em falta. Devolve quantos importou.
     */
    public function importCaixaForEvent(CalendarEvent $event): int
    {
        $count = 0;
        $query = "status:'succeeded' AND metadata['agenda_anchor_event_id']:'".(int) $event->id."'";
        foreach ($this->search((int) $event->store_id, $query) as $intent) {
            $meta = $intent->metadata ?? null;
            if (($meta['agenda_flow'] ?? '') !== 'checkout') {
                continue;
            }
            if ($this->importIntent($intent, AgendaStripePayment::KIND_CAIXA, [(int) $event->store_id]) === 'importados') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  list<int>  $storeIds
     * @return 'importados'|'existentes'|'ignorados'
     */
    public function importIntent(PaymentIntent $intent, string $kind, array $storeIds): string
    {
        $pi = (string) ($intent->id ?? '');
        if ($pi === '') {
            return 'ignorados';
        }
        if (AgendaStripePayment::query()->where('stripe_payment_intent_id', $pi)->exists()) {
            return 'existentes';
        }

        $meta = $intent->metadata ?? null;
        $eventId = (int) ($kind === AgendaStripePayment::KIND_RESERVA
            ? ($meta['event_id'] ?? 0)
            : ($meta['agenda_anchor_event_id'] ?? $meta['agenda_event_id'] ?? 0));
        $event = $eventId > 0 ? CalendarEvent::query()->find($eventId) : null;
        if (! $event instanceof CalendarEvent || ! in_array((int) $event->store_id, $storeIds, true)) {
            return 'ignorados';
        }

        $paidAt = Carbon::createFromTimestamp((int) ($intent->created ?? 0) ?: time());
        $method = AgendaStripePayment::methodFromTypes($intent->payment_method_types ?? []);
        $sale = $this->findSale($pi, $event, $kind, $method, $paidAt);
        $amount = round(((int) ($intent->amount ?? 0)) / 100, 2);

        $attrs = [
            'store_id' => (int) $event->store_id,
            'calendar_event_id' => $event->id,
            'client_id' => $sale?->client_id ?? $event->client_id,
            'sale_id' => $sale?->id,
            'staff_user_id' => $this->staffUserId($pi),
            'stripe_payment_intent_id' => $pi,
            'kind' => $kind,
            'method' => $method,
            'amount' => $amount,
            'paid_at' => $paidAt,
        ];
        if ($kind === AgendaStripePayment::KIND_RESERVA) {
            $attrs['wallet_amount'] = round(max(0, (int) ($meta['wallet_apply_cents'] ?? 0)) / 100, 2);
            $attrs['total'] = round(app(AgendaDepositService::class)->subtotalFromEvent($event), 2);
        } else {
            $attrs['total'] = $sale ? round((float) $sale->total, 2) : null;
        }

        $balance = $intent->latest_charge->balance_transaction ?? null;
        if (is_object($balance) && isset($balance->fee, $balance->net)) {
            $attrs['stripe_fee'] = round(((int) $balance->fee) / 100, 2);
            $attrs['stripe_net'] = round(((int) $balance->net) / 100, 2);
            $attrs['stripe_fee_synced_at'] = now();
        }

        AgendaStripePayment::query()->create($attrs);

        return 'importados';
    }

    /** A venda do pagamento: a do MB WAY pendente, ou a da marcação com o mesmo método mais próxima da hora. */
    private function findSale(string $pi, CalendarEvent $event, string $kind, string $method, Carbon $paidAt): ?Sale
    {
        $saleId = AgendaMbwayPendingPayment::query()->where('stripe_payment_intent_id', $pi)->value('sale_id');
        if ($saleId && ($sale = Sale::query()->find($saleId))) {
            return $sale;
        }

        return Sale::query()
            ->where('calendar_event_id', $event->id)
            ->where('payment_method', $method === AgendaStripePayment::METHOD_CARD ? Sale::PAYMENT_CARTAO : Sale::PAYMENT_MBWAY)
            ->when(
                $kind === AgendaStripePayment::KIND_RESERVA,
                fn ($q) => $q->where('scope', Sale::SCOPE_BOOKING_RESERVA),
                fn ($q) => $q->where(fn ($w) => $w->whereNull('scope')->orWhere('scope', '!=', Sale::SCOPE_BOOKING_RESERVA)),
            )
            ->whereBetween('created_at', [$paidAt->copy()->subDay(), $paidAt->copy()->addDay()])
            ->get()
            ->sortBy(fn (Sale $s) => abs($s->created_at->diffInSeconds($paidAt)))
            ->first();
    }

    private function staffUserId(string $pi): ?int
    {
        $id = AgendaMbwayPendingPayment::query()->where('stripe_payment_intent_id', $pi)->value('staff_user_id');

        return $id ? (int) $id : null;
    }
}
