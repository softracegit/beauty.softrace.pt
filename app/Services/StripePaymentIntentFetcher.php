<?php

namespace App\Services;

use App\Support\StripeCredentials;
use Stripe\PaymentIntent;

/**
 * Lê um PaymentIntent no Stripe com as credenciais da loja (isolado para os testes poderem substituir).
 */
class StripePaymentIntentFetcher
{
    public function retrieve(int $storeId, string $paymentIntentId): PaymentIntent
    {
        StripeCredentials::configureSdk($storeId);

        return PaymentIntent::retrieve($paymentIntentId);
    }

    /**
     * Comissão do Stripe e valor líquido do pagamento (na moeda da conta), a partir da balance transaction da cobrança.
     * Null enquanto o Stripe ainda não a criou (ex.: logo a seguir ao pagamento) ou se o pagamento não foi cobrado.
     *
     * @return array{fee: float, net: float}|null
     */
    public function feeFor(int $storeId, string $paymentIntentId): ?array
    {
        StripeCredentials::configureSdk($storeId);

        $intent = PaymentIntent::retrieve(['id' => $paymentIntentId, 'expand' => ['latest_charge.balance_transaction']]);
        $charge = $intent->latest_charge ?? null;
        $balance = is_object($charge) ? ($charge->balance_transaction ?? null) : null;
        if (! is_object($balance) || ! isset($balance->fee, $balance->net)) {
            return null;
        }

        return ['fee' => round(((int) $balance->fee) / 100, 2), 'net' => round(((int) $balance->net) / 100, 2)];
    }
}
