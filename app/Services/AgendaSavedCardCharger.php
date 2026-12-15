<?php

namespace App\Services;

use App\Support\StripeCredentials;
use Stripe\PaymentIntent;
use Stripe\Refund;

/**
 * Cobrança do cartão guardado da cliente na caixa da Agenda (sem a cliente no ecrã: off_session).
 * Isolado para poder ser trocado nos testes.
 */
class AgendaSavedCardCharger
{
    /**
     * @param  array<string, string>  $metadata
     *
     * @throws \Stripe\Exception\ApiErrorException
     */
    public function charge(int $storeId, string $customerId, string $paymentMethodId, int $amountCents, string $description, array $metadata, string $idempotencyKey): PaymentIntent
    {
        StripeCredentials::configureSdk($storeId);

        return PaymentIntent::create([
            'amount' => $amountCents,
            'currency' => strtolower((string) config('booking.currency', 'eur')),
            'customer' => $customerId,
            'payment_method' => $paymentMethodId,
            'payment_method_types' => ['card'],
            'confirm' => true,
            'off_session' => true,
            'description' => $description,
            'metadata' => $metadata,
        ], ['idempotency_key' => $idempotencyKey]);
    }

    /** Devolve o pagamento (quando a venda não chegou a ser registada). */
    public function refund(int $storeId, string $paymentIntentId): void
    {
        StripeCredentials::configureSdk($storeId);
        Refund::create(['payment_intent' => $paymentIntentId, 'reason' => 'requested_by_customer']);
    }
}
